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
 * The view of the canvas: what part of the map is seen, and how large.
 *
 * All of it is private to the person who looks. Nothing here changes the map or is stored.
 *
 * - free space, the space key with a drag, the middle mouse button and one finger move the picture;
 * - the wheel zooms around the pointer, two fingers zoom and move at once around their middle;
 * - what is dragged to an edge takes the picture along;
 * - with the canvas in focus, the arrow keys move, + and - zoom, 0 is the regular size and 1 fits.
 *
 * @module     mod_vimipad/hooks/use_viewport
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import React, {useCallback, useEffect, useRef, useState} from 'react';
import {CANVAS_HEIGHT, CANVAS_WIDTH, MAX_COORDINATE} from '../graph/canvas_size';
import {Bounds} from '../canvas/content_bounds';
import {
    armSides, edgeSpeed, fitView, Frame, Point, regularView, screenToViewBox, Sides, ViewBox, VIEW_ASPECT, viewWith,
    visiblePart, withinWorld, zoomView,
} from '../canvas/viewport';

/** How wide the first view of a map is that is to be edited. */
const FIRST_VIEW_W = 1100;

/** How far one press of an arrow key goes, in CSS pixels. */
const KEY_STEP = 60;

/** A frame to reckon with while the drawing is hidden. It is reckoned again when it is shown. */
const HIDDEN: Frame = {
    left: 0, top: 0, right: FIRST_VIEW_W, bottom: FIRST_VIEW_W * VIEW_ASPECT,
    cx: FIRST_VIEW_W / 2, cy: FIRST_VIEW_W * VIEW_ASPECT / 2, unit: FIRST_VIEW_W,
};

/** What the size of the picture follows when the frame changes. */
type Mode = 'fit' | 'regular' | 'free';

interface Options {
    svgRef: React.RefObject<SVGSVGElement | null>;
    wrapRef: React.RefObject<HTMLElement | null>;
    /** What there is to see, or null for an empty map. */
    bounds: () => Bounds | null;
    /** Show the whole map whenever this changes, until somebody navigates. Undefined: never by itself. */
    follow: unknown;
    /** End whatever is being dragged: a second finger has come down, or the window has lost the focus. */
    onInterrupt: () => void;
}

/** What others may ask of the canvas. */
export interface CanvasHandle {
    /** What is seen of the map and not covered by a toolbar, or null while the drawing is hidden. */
    visible: () => ViewBox | null;
    /** Move the picture as far as needed to show a part of the map. */
    reveal: (part: ViewBox) => void;
}

/** What the canvas does with its view. */
export interface Viewport extends CanvasHandle {
    view: ViewBox;
    /** Client pixels to canvas units. */
    toWorld: (clientX: number, clientY: number) => Point;
    fit: () => void;
    regular: () => void;
    /** Whether the space key is held, so that a drag moves the picture. */
    panning: boolean;
    /** The handlers of the SVG that come before all others. */
    onPointerDownCapture: (event: React.PointerEvent) => void;
    /** Begin to move the picture. */
    startPan: (event: React.PointerEvent) => void;
    /** Returns true if the pointer moves the picture and nothing else is to be done. */
    onPointerMove: (event: React.PointerEvent) => boolean;
    onPointerUp: (event: React.PointerEvent) => boolean;
    /** Returns true if the key was one for the view. */
    onKeyDown: (event: React.KeyboardEvent) => boolean;
    /** Something is dragged: take the picture along at the edges, and tell where the pointer is on the map. */
    dragTo: (client: Point, tick: (client: Point) => void) => void;
    /** Nothing is dragged any more. */
    dragEnd: () => void;
}

/** Whether a key belongs to the element that has the focus. */
function takesKeys(el: Element | null): boolean {
    return el !== null && (/^(INPUT|TEXTAREA|SELECT|BUTTON|A|SUMMARY)$/.test(el.tagName)
        || (el as HTMLElement).isContentEditable === true);
}

/**
 * The view of the canvas and everything that moves it.
 *
 * @param options See there.
 * @returns The view and its handlers.
 */
export function useViewport(options: Options): Viewport {
    const {svgRef, wrapRef, follow} = options;
    const bounds = useRef(options.bounds);
    bounds.current = options.bounds;
    const interrupt = useRef(options.onInterrupt);
    interrupt.current = options.onInterrupt;

    const [view, setView] = useState<ViewBox>({
        x: (CANVAS_WIDTH - FIRST_VIEW_W) / 2, y: (CANVAS_HEIGHT - FIRST_VIEW_W * VIEW_ASPECT) / 2,
        w: FIRST_VIEW_W, h: FIRST_VIEW_W * VIEW_ASPECT,
    });
    // Several steps can happen between two renders, so the present view is kept here as well.
    const now = useRef(view);
    const mode = useRef<Mode>('free');
    const navigated = useRef(false);

    const show = useCallback((next: ViewBox): void => {
        if (![next.x, next.y, next.w, next.h].every(Number.isFinite)) {
            return;
        }
        now.current = withinWorld(next, MAX_COORDINATE);
        setView(now.current);
    }, []);

    /** Somebody has chosen what to see. */
    const navigate = useCallback((next: ViewBox, keeps: Mode = 'free'): void => {
        navigated.current = true;
        mode.current = keeps;
        show(next);
    }, [show]);

    const toWorld = useCallback((clientX: number, clientY: number): Point => {
        const svg = svgRef.current;
        if (!svg) {
            return {x: 0, y: 0};
        }
        // Prefer the browser's own matrix: it accounts for borders, for the letterbox of
        // preserveAspectRatio and for any CSS transform on an ancestor.
        const ctm = typeof svg.getScreenCTM === 'function' ? svg.getScreenCTM() : null;
        if (!ctm) {
            return screenToViewBox({x: clientX, y: clientY}, svg.getBoundingClientRect(), now.current);
        }
        const pt = svg.createSVGPoint();
        pt.x = clientX;
        pt.y = clientY;
        const local = pt.matrixTransform(ctm.inverse());
        // The matrix belongs to the view that is on the screen. A newer one may not be drawn yet.
        const [x, y, w, h] = (svg.getAttribute('viewBox') ?? '').split(' ').map(Number);
        const {current} = now;
        return {
            x: current.x + (local.x - x) * current.w / w,
            y: current.y + (local.y - y) * current.h / h,
        };
    }, [svgRef]);

    /** Where the drawing is on the screen, or null as long as it is hidden. */
    const frame = useCallback((): Frame | null => {
        const svg = svgRef.current;
        const rect = svg?.getBoundingClientRect();
        if (!svg || !rect || rect.width < 1 || rect.height < 1) {
            return null;
        }
        const border = svg.clientLeft || 0;
        const inner = {
            left: rect.left + border, top: rect.top + border, right: rect.right - border, bottom: rect.bottom - border,
        };
        // The toolbars lie over the upper edge, on a narrow screen one of them over the lower edge.
        let {top, bottom} = inner;
        const third = (inner.bottom - inner.top) / 3;
        wrapRef.current?.querySelectorAll('.vimipad-canvas-actions').forEach(bar => {
            const box = bar.getBoundingClientRect();
            if (box.height > 0 && box.bottom > top && box.bottom < inner.top + third) {
                top = box.bottom;
            } else if (box.height > 0 && box.top < bottom && box.top > inner.bottom - third) {
                bottom = box.top;
            }
        });
        return {
            ...inner, top, bottom, cx: (inner.left + inner.right) / 2, cy: (inner.top + inner.bottom) / 2,
            unit: Math.min(inner.right - inner.left, (inner.bottom - inner.top) / VIEW_ASPECT),
        };
    }, [svgRef, wrapRef]);

    const showAll = useCallback((): void => {
        const at = frame() ?? HIDDEN;
        const all = bounds.current();
        // An empty map is shown where its first node is going to be.
        show(all ? fitView(all, at) : regularView({
            x: 0, y: 0, w: CANVAS_WIDTH, h: CANVAS_HEIGHT,
        }, at));
    }, [frame, show]);

    const fit = useCallback((): void => {
        navigated.current = true;
        mode.current = 'fit';
        showAll();
    }, [showAll]);

    const regular = useCallback((): void => {
        const at = frame();
        if (at) {
            navigate(regularView(now.current, at), 'regular');
        }
    }, [frame, navigate]);

    const visible = useCallback((): ViewBox | null => {
        const at = frame();
        return at && visiblePart(now.current, at);
    }, [frame]);

    const reveal = useCallback((part: ViewBox): void => {
        const at = frame() ?? HIDDEN;
        const next = viewWith(now.current, at, part);
        if (next !== now.current) {
            navigate(next);
        }
    }, [frame, navigate]);

    // A map that is only read is shown as a whole, until the reader decides otherwise. One that
    // is to be edited opens at its usual place, unless there is something outside of it.
    const following = follow !== undefined;
    useEffect(() => {
        if (following && !navigated.current) {
            mode.current = 'fit';
            showAll();
        }
    }, [following, follow, showAll]);
    useEffect(() => {
        const all = bounds.current();
        const {x, y, w, h} = now.current;
        if (!following && all && (all.x < x || all.y < y || all.x + all.w > x + w || all.y + all.h > y + h)) {
            showAll();
        }
        // Only once, when the map opens.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    useEffect(() => {
        const svg = svgRef.current;
        if (!svg || typeof ResizeObserver === 'undefined') {
            return undefined;
        }
        const observer = new ResizeObserver(() => {
            const at = frame();
            if (at && mode.current === 'fit') {
                showAll();
            } else if (at && mode.current === 'regular') {
                show(regularView(now.current, at));
            }
        });
        observer.observe(svg);
        return () => observer.disconnect();
    }, [svgRef, frame, show, showAll]);

    // The wheel is registered natively, so that preventDefault is honoured.
    useEffect(() => {
        const svg = svgRef.current;
        if (!svg) {
            return undefined;
        }
        const onWheel = (event: WheelEvent): void => {
            event.preventDefault();
            const all = bounds.current();
            navigate(zoomView(
                now.current, toWorld(event.clientX, event.clientY), event.deltaY > 0 ? 1.1 : 1 / 1.1,
                Math.max(2 * CANVAS_WIDTH, 3 * (all?.w ?? 0), 3 * (all?.h ?? 0) / VIEW_ASPECT)
            ));
        };
        svg.addEventListener('wheel', onWheel, {passive: false});
        return () => svg.removeEventListener('wheel', onWheel);
    }, [svgRef, navigate, toWorld]);

    // With the space key held, a drag moves the picture, also when it begins on a node.
    const over = useRef(false);
    const space = useRef(false);
    const [panning, setPanning] = useState(false);
    useEffect(() => {
        const svg = svgRef.current;
        const enter = (): void => { over.current = true; };
        const leave = (): void => { over.current = false; };
        const down = (event: KeyboardEvent): void => {
            const focus = document.activeElement;
            if (event.key !== ' ' || takesKeys(focus) || !(over.current || focus === svg)) {
                return;
            }
            // Otherwise the page would scroll.
            event.preventDefault();
            space.current = true;
            setPanning(true);
        };
        const up = (event?: KeyboardEvent): void => {
            if (space.current && (!event || event.key === ' ')) {
                space.current = false;
                setPanning(false);
            }
        };
        const blur = (): void => {
            up();
            pointers.current.clear();
            interrupt.current();
        };
        svg?.addEventListener('pointerenter', enter);
        svg?.addEventListener('pointerleave', leave);
        document.addEventListener('keydown', down);
        document.addEventListener('keyup', up);
        window.addEventListener('blur', blur);
        return () => {
            svg?.removeEventListener('pointerenter', enter);
            svg?.removeEventListener('pointerleave', leave);
            document.removeEventListener('keydown', down);
            document.removeEventListener('keyup', up);
            window.removeEventListener('blur', blur);
        };
    }, [svgRef]);

    // The pointers that move the picture, by id. One moves it, two zoom it as well.
    const pointers = useRef<Map<number, Point>>(new Map());
    // Every finger on the canvas, wherever it has come down.
    const fingers = useRef<Map<number, Point>>(new Map());
    // Where a pointer has come down last.
    const pressed = useRef<Point>({x: 0, y: 0});

    const startPan = useCallback((event: React.PointerEvent): void => {
        svgRef.current?.setPointerCapture?.(event.pointerId);
        pointers.current.set(event.pointerId, {x: event.clientX, y: event.clientY});
    }, [svgRef]);

    const onPointerDownCapture = useCallback((event: React.PointerEvent): void => {
        const at = {x: event.clientX, y: event.clientY};
        pressed.current = at;
        if (event.pointerType === 'touch') {
            fingers.current.set(event.pointerId, at);
            if (fingers.current.size >= 2) {
                // Two fingers are for the picture, whatever is beneath them.
                event.stopPropagation();
                interrupt.current();
                fingers.current.forEach((p, id) => {
                    svgRef.current?.setPointerCapture?.(id);
                    pointers.current.set(id, p);
                });
                return;
            }
        }
        if (event.button === 1 || (space.current && event.button <= 0)) {
            event.stopPropagation();
            // The middle button would begin to scroll the page.
            event.preventDefault();
            startPan(event);
        }
    }, [svgRef, startPan]);

    const onPointerMove = useCallback((event: React.PointerEvent): boolean => {
        const at = {x: event.clientX, y: event.clientY};
        if (fingers.current.has(event.pointerId)) {
            fingers.current.set(event.pointerId, at);
        }
        const before = pointers.current.get(event.pointerId);
        if (!before) {
            return false;
        }
        const others = [...pointers.current.entries()].filter(([id]) => id !== event.pointerId).map(([, p]) => p);
        pointers.current.set(event.pointerId, at);
        const other = others[0];
        if (!other) {
            const from = toWorld(before.x, before.y);
            const to = toWorld(at.x, at.y);
            const {current} = now;
            if (from.x !== to.x || from.y !== to.y) {
                navigate({...current, x: current.x + from.x - to.x, y: current.y + from.y - to.y},
                    mode.current === 'regular' ? 'regular' : 'free');
            }
            return true;
        }
        // The point between the fingers stays between them, and so does its surrounding.
        const middle = (p: Point): Point => toWorld((p.x + other.x) / 2, (p.y + other.y) / 2);
        const spread = (p: Point): number => Math.hypot(p.x - other.x, p.y - other.y);
        const from = middle(before);
        const to = middle(at);
        const {current} = now;
        const moved = {...current, x: current.x + from.x - to.x, y: current.y + from.y - to.y};
        const wider = spread(at) > 0 && spread(before) > 0 ? spread(before) / spread(at) : 1;
        navigate(zoomView(moved, from, wider));
        return true;
    }, [navigate, toWorld]);

    const onPointerUp = useCallback((event: React.PointerEvent): boolean => {
        fingers.current.delete(event.pointerId);
        return pointers.current.delete(event.pointerId);
    }, []);

    // What is dragged to the edge takes the picture along, at a speed that depends on time only.
    const edge = useRef<{
        start: Point; client: Point; armed: Sides; tick: (client: Point) => void; frame: number; last: number;
    } | null>(null);
    const dragEnd = useCallback((): void => {
        if (edge.current) {
            cancelAnimationFrame(edge.current.frame);
            edge.current = null;
        }
    }, []);
    const step = useCallback((time: number): void => {
        const drag = edge.current;
        const at = frame();
        if (!drag || !at) {
            return;
        }
        drag.frame = 0;
        // Only as much of the drawing as is on the screen: a tall one can reach beyond the window.
        const seen = {
            left: Math.max(at.left, 0), top: Math.max(at.top, 0),
            right: Math.min(at.right, window.innerWidth), bottom: Math.min(at.bottom, window.innerHeight),
        };
        drag.armed = armSides(drag.armed, drag.start, drag.client, seen);
        const speed = edgeSpeed(drag.client, seen, drag.armed);
        if (speed.x === 0 && speed.y === 0) {
            drag.last = 0;
            return;
        }
        // A pause of the browser is no reason for a jump.
        const seconds = drag.last > 0 ? Math.min(50, time - drag.last) / 1000 : 0;
        drag.last = time;
        const {current} = now;
        const units = current.w / at.unit;
        navigate({...current, x: current.x + speed.x * seconds * units, y: current.y + speed.y * seconds * units},
            mode.current === 'regular' ? 'regular' : 'free');
        drag.tick(drag.client);
        drag.frame = requestAnimationFrame(step);
    }, [frame, navigate]);
    const dragTo = useCallback((client: Point, tick: (client: Point) => void): void => {
        if (!edge.current) {
            const off = {left: false, top: false, right: false, bottom: false};
            edge.current = {start: pressed.current, client, armed: off, tick, frame: 0, last: 0};
        }
        edge.current.client = client;
        edge.current.tick = tick;
        tick(client);
        if (edge.current.frame === 0) {
            edge.current.frame = requestAnimationFrame(step);
        }
    }, [step]);
    useEffect(() => dragEnd, [dragEnd]);

    const onKeyDown = useCallback((event: React.KeyboardEvent): boolean => {
        // Keys of a field inside the canvas, and those of the browser, are not ours.
        if (event.target !== svgRef.current || event.ctrlKey || event.metaKey || event.altKey) {
            return false;
        }
        const at = frame();
        const {current} = now;
        const centre = {x: current.x + current.w / 2, y: current.y + current.h / 2};
        const by = (event.shiftKey ? 4 : 1) * KEY_STEP * current.w / (at?.unit ?? current.w);
        const keeps = mode.current === 'regular' ? 'regular' : 'free';
        const keys: Record<string, () => void> = {
            ArrowLeft: () => navigate({...current, x: current.x - by}, keeps),
            ArrowRight: () => navigate({...current, x: current.x + by}, keeps),
            ArrowUp: () => navigate({...current, y: current.y - by}, keeps),
            ArrowDown: () => navigate({...current, y: current.y + by}, keeps),
            '+': () => navigate(zoomView(current, centre, 1 / 1.2)),
            '=': () => navigate(zoomView(current, centre, 1 / 1.2)),
            '-': () => navigate(zoomView(current, centre, 1.2)),
            0: regular,
            1: fit,
        };
        const action = keys[event.key];
        if (action) {
            event.preventDefault();
            action();
        }
        return action !== undefined;
    }, [svgRef, frame, navigate, regular, fit]);

    return {
        view, toWorld, fit, regular, panning, onPointerDownCapture, startPan, onPointerMove, onPointerUp, onKeyDown,
        dragTo, dragEnd, visible, reveal,
    };
}
