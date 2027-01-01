// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Mapping between client (screen) pixels and viewBox units.
 *
 * The canvas <svg> carries a viewBox but no preserveAspectRatio, so the browser
 * applies the default "xMidYMid meet": the viewBox is scaled *uniformly* to fit
 * inside the element and then centred, which leaves letterbox margins on the
 * axis with spare room.
 *
 * Assuming instead that the viewBox is stretched to fill the element (i.e.
 * dividing by the element's width and height separately) gives both a wrong
 * offset and a wrong scale, and a different error per axis — pointer positions
 * drift away from the cursor and drags move at the wrong speed. With a 1138x213
 * element and an 826x551 viewBox the scale is off by a factor of ~3.6.
 *
 * @module     mod_vimipad/canvas/viewport
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/** A point in either coordinate space. */
export interface Point {
    x: number;
    y: number;
}

/** The rendered box of the SVG element, in client pixels. */
export interface ElementRect {
    left: number;
    top: number;
    width: number;
    height: number;
}

/** A viewBox: origin plus extent, in viewBox units. */
export interface ViewBox {
    x: number;
    y: number;
    w: number;
    h: number;
}

/**
 * The uniform scale the browser applies for preserveAspectRatio="… meet":
 * viewBox units multiplied by this give client pixels.
 *
 * @param view The viewBox.
 * @param rect The element's client rect.
 * @returns The scale factor (0 when either extent is degenerate).
 */
export function meetScale(view: ViewBox, rect: ElementRect): number {
    if (view.w <= 0 || view.h <= 0) {
        return 0;
    }
    return Math.min(rect.width / view.w, rect.height / view.h);
}

/**
 * The letterbox offset in client pixels introduced by centring ("xMidYMid").
 *
 * @param view The viewBox.
 * @param rect The element's client rect.
 * @returns The left/top offset of the rendered content within the element.
 */
export function meetOffset(view: ViewBox, rect: ElementRect): Point {
    const scale = meetScale(view, rect);
    return {
        x: (rect.width - view.w * scale) / 2,
        y: (rect.height - view.h * scale) / 2,
    };
}

/**
 * Convert a client point into viewBox coordinates, honouring the uniform scale
 * and the centring offset.
 *
 * This is the fallback used when the browser cannot supply a screen CTM (and in
 * tests); the live code prefers getScreenCTM(), which additionally accounts for
 * any CSS transform on an ancestor.
 *
 * @param client The client point (e.g. from a pointer event).
 * @param rect The element's client rect.
 * @param view The viewBox.
 * @returns The point in viewBox coordinates.
 */
export function screenToViewBox(client: Point, rect: ElementRect, view: ViewBox): Point {
    const scale = meetScale(view, rect);
    if (scale <= 0) {
        return {x: view.x, y: view.y};
    }
    const offset = meetOffset(view, rect);
    return {
        x: view.x + (client.x - rect.left - offset.x) / scale,
        y: view.y + (client.y - rect.top - offset.y) / scale,
    };
}

/** Height of a view in relation to its width. The SVG has the same proportions, unless it fills the screen. */
export const VIEW_ASPECT = 2 / 3;

/** The narrowest view, about twenty times the regular size on a usual page. */
const MIN_VIEW_W = 50;

/** The widest view. Both ends of the largest possible map fit into it. */
const MAX_VIEW_W = 8000000;

/** How much a small map is enlarged at most to fill its frame. */
const MAX_FIT_SCALE = 4;

/** Free space around a map that has been fitted, in CSS pixels. */
export const FIT_MARGIN = 16;

/** The part of the screen in which a map is seen. */
export interface Frame {
    /** The middle of the drawing, in client pixels. */
    cx: number;
    cy: number;
    /** How many client pixels the width of a view takes, whichever view it is. */
    unit: number;
    /** The free part of it, in client pixels: what no toolbar covers. */
    left: number;
    top: number;
    right: number;
    bottom: number;
}

/**
 * A view of a certain width around a point.
 *
 * @param centre The point in the middle.
 * @param w The width, in canvas units.
 * @returns The view.
 */
function viewAround(centre: Point, w: number): ViewBox {
    const width = Math.max(MIN_VIEW_W, Math.min(MAX_VIEW_W, w));
    const h = width * VIEW_ASPECT;
    return {x: centre.x - width / 2, y: centre.y - h / 2, w: width, h};
}

/**
 * The view in which a whole map is seen, in the middle of the free space.
 *
 * @param bounds What has to be seen.
 * @param frame Where it is seen.
 * @returns The view.
 */
export function fitView(bounds: ViewBox, frame: Frame): ViewBox {
    const width = Math.max(1, frame.right - frame.left - 2 * FIT_MARGIN);
    const height = Math.max(1, frame.bottom - frame.top - 2 * FIT_MARGIN);
    const scale = Math.min(width / Math.max(1, bounds.w), height / Math.max(1, bounds.h), MAX_FIT_SCALE);
    // The middle of the map goes to the middle of the free space, which is not that of the view.
    return viewAround({
        x: bounds.x + bounds.w / 2 + (frame.cx - (frame.left + frame.right) / 2) / scale,
        y: bounds.y + bounds.h / 2 + (frame.cy - (frame.top + frame.bottom) / 2) / scale,
    }, frame.unit / scale);
}

/**
 * The view with letters and nodes in their regular size: one canvas unit is one CSS pixel.
 *
 * @param view The present view. What is in its middle stays there.
 * @param frame Where it is seen.
 * @returns The view.
 */
export function regularView(view: ViewBox, frame: Frame): ViewBox {
    return viewAround({x: view.x + view.w / 2, y: view.y + view.h / 2}, frame.unit);
}

/**
 * The part of the map that is seen in the free space, with a margin.
 *
 * @param view The view.
 * @param frame Where it is seen.
 * @returns The part, in canvas units.
 */
export function visiblePart(view: ViewBox, frame: Frame): ViewBox {
    const scale = frame.unit / view.w;
    const margin = Math.min(FIT_MARGIN, (frame.right - frame.left) / 4, (frame.bottom - frame.top) / 4);
    return {
        x: view.x + view.w / 2 + (frame.left + margin - frame.cx) / scale,
        y: view.y + view.h / 2 + (frame.top + margin - frame.cy) / scale,
        w: (frame.right - frame.left - 2 * margin) / scale,
        h: (frame.bottom - frame.top - 2 * margin) / scale,
    };
}

/**
 * The view moved just as far as it takes to see a part of the map, in the same size.
 *
 * @param view The present view.
 * @param frame Where it is seen.
 * @param part What is to be seen. If it is too large, its middle is.
 * @returns The view, or the same one if there is no need to move it.
 */
export function viewWith(view: ViewBox, frame: Frame, part: ViewBox): ViewBox {
    const seen = visiblePart(view, frame);
    const shift = (from: number, size: number, start: number, room: number): number => {
        if (size > room) {
            return from + size / 2 - start - room / 2;
        }
        return Math.min(0, from - start) + Math.max(0, from + size - start - room);
    };
    const dx = shift(part.x, part.w, seen.x, seen.w);
    const dy = shift(part.y, part.h, seen.y, seen.h);
    return dx === 0 && dy === 0 ? view : {...view, x: view.x + dx, y: view.y + dy};
}

/**
 * Zoom while one point stays where it is on the screen.
 *
 * @param view The present view.
 * @param at The point, in canvas units.
 * @param factor How much wider the view gets.
 * @param widest The widest view to go to.
 * @returns The view.
 */
export function zoomView(view: ViewBox, at: Point, factor: number, widest = MAX_VIEW_W): ViewBox {
    const w = Math.max(MIN_VIEW_W, Math.min(Math.max(widest, view.w), view.w * factor));
    const by = w / view.w;
    return {x: at.x - (at.x - view.x) * by, y: at.y - (at.y - view.y) * by, w, h: view.h * by};
}

/**
 * How far a view may be moved: its middle stays within what can be stored.
 *
 * @param view The view.
 * @param reach The largest coordinate.
 * @returns The view, moved back if necessary.
 */
export function withinWorld(view: ViewBox, reach: number): ViewBox {
    const keep = (from: number, size: number): number =>
        Math.max(-reach - size / 2, Math.min(reach - size / 2, from));
    return {...view, x: keep(view.x, view.w), y: keep(view.y, view.h)};
}

/** How close to the edge of the picture something is dragged before the picture moves, in CSS pixels. */
export const EDGE = 36;

/** The speed at the very edge, in CSS pixels per second. */
const EDGE_SPEED = 800;

/**
 * How fast the picture moves while something is dragged to its edge.
 *
 * @param at The pointer.
 * @param frame The visible part of the drawing: left, top, right, bottom.
 * @param armed The sides that take part, see EdgeWatch.
 * @returns The speed in CSS pixels per second, per axis.
 */
export function edgeSpeed(at: Point, frame: Pick<Frame, 'left' | 'top' | 'right' | 'bottom'>, armed: Sides): Point {
    const push = (depth: number, on: boolean): number =>
        on && depth > 0 ? Math.min(1.5, depth / EDGE) * EDGE_SPEED : 0;
    return {
        x: push(at.x - (frame.right - EDGE), armed.right) - push(frame.left + EDGE - at.x, armed.left),
        y: push(at.y - (frame.bottom - EDGE), armed.bottom) - push(frame.top + EDGE - at.y, armed.top),
    };
}

/** The four sides of the picture. */
export interface Sides {
    left: boolean;
    top: boolean;
    right: boolean;
    bottom: boolean;
}

/**
 * Which sides move the picture. What is taken hold of close to an edge must not run away at
 * once, so a side only joins in when the pointer comes from further inside or goes towards it.
 *
 * @param before The sides so far.
 * @param start Where the drag began.
 * @param at Where the pointer is.
 * @param frame The visible part of the drawing.
 * @returns The sides.
 */
export function armSides(
    before: Sides, start: Point, at: Point, frame: Pick<Frame, 'left' | 'top' | 'right' | 'bottom'>
): Sides {
    const towards = 8;
    return {
        left: before.left || at.x > frame.left + EDGE || start.x - at.x > towards,
        right: before.right || at.x < frame.right - EDGE || at.x - start.x > towards,
        top: before.top || at.y > frame.top + EDGE || start.y - at.y > towards,
        bottom: before.bottom || at.y < frame.bottom - EDGE || at.y - start.y > towards,
    };
}
