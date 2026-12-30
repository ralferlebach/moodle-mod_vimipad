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
 * Where the tag stands that says who has made a step.
 *
 * @module     mod_vimipad/canvas/attribution
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {Bounds} from './content_bounds';

/** Who has touched what, for the canvas. */
export interface Attribution {
    /** The name and the time. */
    text: string;
    color: string;
    places: {id: string; bounds: Bounds; gone: boolean}[];
    /** What must not be covered. */
    obstacles: Bounds[];
}

/** Dark enough for white letters, and told apart by people who see colours differently. */
const COLORS = ['#0b5cad', '#b34700', '#00705a', '#8e2a8b', '#7a5c00', '#b3123c', '#3d4a9e', '#4a6b12'];

/**
 * The colour of a person. It depends on nothing but who was the how manyth to work on the map.
 *
 * @param actor The number of the person, from 0.
 * @returns The colour.
 */
export function colorOf(actor: number): string {
    // Beyond the list, the golden angle keeps neighbours apart.
    return COLORS[actor] ?? `hsl(${Math.round(actor * 137.508) % 360}, 75%, 27%)`;
}

/** How much two boxes cover each other. */
function overlap(a: Bounds, b: Bounds): number {
    return Math.max(0, Math.min(a.x + a.w, b.x + b.w) - Math.max(a.x, b.x))
        * Math.max(0, Math.min(a.y + a.h, b.y + b.h) - Math.max(a.y, b.y));
}

/**
 * Find a place for the tag next to what was touched, where it covers as little as possible.
 *
 * @param places What was touched. There is at least one.
 * @param obstacles What must not be covered.
 * @param w The width of the tag.
 * @param h Its height.
 * @param gap The distance to keep.
 * @returns The box of the tag.
 */
export function placeTag(places: Bounds[], obstacles: Bounds[], w: number, h: number, gap: number): Bounds {
    const left = Math.min(...places.map(box => box.x));
    const top = Math.min(...places.map(box => box.y));
    const right = Math.max(...places.map(box => box.x + box.w));
    const bottom = Math.max(...places.map(box => box.y + box.h));
    const middle = (top + bottom - h) / 2;
    const center = (left + right - w) / 2;
    let best = {x: left, y: top - gap - h, w, h};
    let least = Infinity;
    for (let away = 0; away < 12 && least > 0; away++) {
        const more = gap + away * (h + gap);
        for (const [x, y] of [
            [left, top - more - h], [right - w, top - more - h], [center, top - more - h],
            [left, bottom + more], [right - w, bottom + more], [center, bottom + more],
            [right + more, middle], [left - more - w, middle],
        ]) {
            const box = {x, y, w, h};
            const covered = [...places, ...obstacles].reduce((sum, other) => sum + overlap(box, other), 0);
            if (covered < least) {
                least = covered;
                best = box;
            }
        }
    }
    return best;
}
