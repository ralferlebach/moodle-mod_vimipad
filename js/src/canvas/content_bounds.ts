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
 * The space that a map takes up, with everything of it that can be seen.
 *
 * Not only the boxes of the nodes: curves swing out, arrowheads are wider than their line, a
 * label can be longer than the line it belongs to, and the title of a container can be longer
 * than the container.
 *
 * @module     mod_vimipad/canvas/content_bounds
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {CanvasGeometry} from './connection_route';
import {parseGeometry} from './container_geometry';
import {isLocked} from './element_lock';
import {LineStyle} from './form_config';
import {drawRelation} from './relation_path';
import {relationTypeStyle} from '../relation_types';
import {Point, VimiContainer, VimiNode, VimiRelation} from '../types';

/** A rectangle in canvas coordinates. */
export interface Bounds {
    x: number;
    y: number;
    w: number;
    h: number;
}

/** Everything needed to know what is drawn where. */
export interface DrawnMap {
    nodes: VimiNode[];
    relations: VimiRelation[];
    containers?: VimiContainer[];
    geometry: CanvasGeometry;
    line: LineStyle;
    tree: boolean;
    /** The backbone of a fishbone. */
    spine?: {from: Point; to: Point} | null;
}

/** The font size of the label of a relation, as in styles.css. */
export const LABEL_FONT = 11;

/** The height of a label with its outline. */
export const LABEL_HEIGHT = 17;

/** The font size of the title of a container. */
const TITLE_FONT = 13;

/** How far the padlock of a locked element reaches beyond its corner. */
const BADGE = 16;

/**
 * About how wide a text is, on the safe side.
 *
 * @param text The text.
 * @param font The font size.
 * @returns The width in canvas units.
 */
export function textWidth(text: string, font: number): number {
    let em = 0;
    for (const letter of text) {
        // Letters of East Asian scripts and emoji fill a square.
        em += (letter.codePointAt(0) ?? 0) >= 0x2e80 ? 1.05 : 0.6;
    }
    return em * font + 4;
}

/**
 * The box of the label of a relation.
 *
 * @param label The text.
 * @param at Its place, as drawRelation() tells it.
 * @returns The box.
 */
export function labelBounds(label: string, at: Point): Bounds {
    const w = textWidth(label, LABEL_FONT);
    // The baseline is a little above the point, and most of a letter stands above the baseline.
    return {x: at.x - w / 2, y: at.y - 4 - LABEL_HEIGHT + 4, w, h: LABEL_HEIGHT};
}

/**
 * The smallest rectangle around everything that is drawn.
 *
 * @param map The map.
 * @returns The rectangle, or null if there is nothing.
 */
export function drawnBounds(map: DrawnMap): Bounds | null {
    let left = Infinity;
    let top = Infinity;
    let right = -Infinity;
    let bottom = -Infinity;
    const take = (x: number, y: number, w = 0, h = 0, more = 0): void => {
        if (![x, y, w, h].every(Number.isFinite)) {
            return;
        }
        left = Math.min(left, x - more);
        top = Math.min(top, y - more);
        right = Math.max(right, x + w + more);
        bottom = Math.max(bottom, y + h + more);
    };

    for (const node of map.nodes) {
        const at = map.geometry.positionOf(node.stableid);
        const {w, h} = map.geometry.sizeOf(node.stableid, node.label);
        take(at.x - w / 2, at.y - h / 2, w, h, isLocked(node.metadatajson) ? BADGE : 2);
    }
    for (const container of map.containers ?? []) {
        const box = parseGeometry(container.geometryjson);
        if (box) {
            take(box.x, box.y, box.w, box.h, isLocked(container.metadatajson) ? BADGE : 2);
            if (container.label) {
                take(box.x + 10, box.y, textWidth(container.label, TITLE_FONT), 24);
            }
        }
    }
    for (const rel of map.relations) {
        const drawing = drawRelation(rel, map.nodes, map.geometry, map.line, map.tree);
        // An arrowhead is seven times as wide as its line.
        const more = 1.5 * (relationTypeStyle(rel.type)?.weight ?? 1) * 3.5 + 1;
        drawing.points.forEach(p => take(p.x, p.y, 0, 0, more));
        if (rel.label) {
            const box = labelBounds(rel.label, drawing.label);
            take(box.x, box.y, box.w, box.h);
        }
    }
    if (map.spine) {
        take(map.spine.from.x, map.spine.from.y, 0, 0, 3);
        take(map.spine.to.x, map.spine.to.y, 0, 0, 3);
    }
    return left === Infinity ? null : {x: left, y: top, w: right - left, h: bottom - top};
}
