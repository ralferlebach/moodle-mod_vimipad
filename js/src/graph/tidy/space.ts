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
 * What tidying up works with: rectangles, and the nearest free place for one of them.
 *
 * @module     mod_vimipad/graph/tidy/space
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {ContainerBox} from '../../canvas/container_geometry';
import {Point} from '../../types';

/** A rectangle by its middle. */
export interface Item {
    id: string;
    x: number;
    y: number;
    w: number;
    h: number;
}

/** The distance that is made when something has to move. */
export const GAP = 26;

/** The distance that is left alone. Below it, two things count as touching. */
export const NEAR = 8;

/**
 * The box of an item.
 *
 * @param item The item.
 * @param more How much larger, on every side.
 * @returns The box.
 */
export function boxOf(item: Item, more = 0): ContainerBox {
    return {x: item.x - item.w / 2 - more, y: item.y - item.h / 2 - more, w: item.w + 2 * more, h: item.h + 2 * more};
}

/**
 * Whether two boxes share more than an edge.
 *
 * @param a One box.
 * @param b The other.
 * @param gap The distance that has to be between them.
 * @returns True if they do.
 */
export function overlap(a: ContainerBox, b: ContainerBox, gap = 0): boolean {
    return a.x < b.x + b.w + gap - 0.01 && b.x < a.x + a.w + gap - 0.01
        && a.y < b.y + b.h + gap - 0.01 && b.y < a.y + a.h + gap - 0.01;
}

/**
 * Whether a box contains another one.
 *
 * @param outer The larger box.
 * @param inner The smaller one.
 * @returns True if it does.
 */
export function contains(outer: ContainerBox, inner: ContainerBox): boolean {
    return inner.x >= outer.x - 0.01 && inner.y >= outer.y - 0.01
        && inner.x + inner.w <= outer.x + outer.w + 0.01 && inner.y + inner.h <= outer.y + outer.h + 0.01;
}

/**
 * The smallest box around some boxes.
 *
 * @param boxes The boxes, at least one.
 * @returns The box.
 */
export function around(boxes: ContainerBox[]): ContainerBox {
    const x = Math.min(...boxes.map(b => b.x));
    const y = Math.min(...boxes.map(b => b.y));
    return {
        x, y, w: Math.max(...boxes.map(b => b.x + b.w)) - x, h: Math.max(...boxes.map(b => b.y + b.h)) - y,
    };
}

/** Where an item may go. */
export interface Search {
    /** What it must not touch. */
    obstacles: ContainerBox[];
    /** Whether a place is right for other reasons: the order of a time line, the side of a branch. */
    allowed?: (at: Point) => boolean;
    /** The box it has to stay in. */
    within?: ContainerBox;
    /** Coordinates that are worth trying besides the edges of the obstacles. */
    hints?: Point[];
    /** Places to try within a round shape, where no edge leads to the answer. */
    grid?: ContainerBox;
}

/**
 * The free place nearest to where an item should be.
 *
 * The nearest point outside of some rectangles lies on the edge of one of them, straight above,
 * below or beside the point, or where two edges meet. So it is enough to try these.
 *
 * @param item The item, where it should be.
 * @param search What there is to consider.
 * @returns The place, or null if there is none.
 */
export function nearestFree(item: Item, search: Search): Point | null {
    const {obstacles, within} = search;
    const free = (x: number, y: number, gap: number): boolean => {
        const box = boxOf({...item, x, y});
        return (!within || contains(within, box))
            && !obstacles.some(other => overlap(box, other, gap))
            && (search.allowed?.({x, y}) ?? true);
    };
    // What stands well stays.
    if (free(item.x, item.y, NEAR)) {
        return {x: item.x, y: item.y};
    }
    const hw = item.w / 2;
    const hh = item.h / 2;
    for (const gap of [GAP, NEAR]) {
        const xs = [item.x];
        const ys = [item.y];
        for (const o of obstacles) {
            xs.push(Math.floor(o.x - hw - gap), Math.ceil(o.x + o.w + hw + gap));
            ys.push(Math.floor(o.y - hh - gap), Math.ceil(o.y + o.h + hh + gap));
        }
        if (within) {
            xs.push(Math.ceil(within.x + hw), Math.floor(within.x + within.w - hw));
            ys.push(Math.ceil(within.y + hh), Math.floor(within.y + within.h - hh));
        }
        (search.hints ?? []).forEach(hint => { xs.push(hint.x); ys.push(hint.y); });
        if (search.grid) {
            const {x, y, w, h} = search.grid;
            const step = Math.max(6, Math.min(w, h) / 40);
            for (let i = 0; i * step <= w; i++) {
                xs.push(Math.round(x + i * step));
            }
            for (let i = 0; i * step <= h; i++) {
                ys.push(Math.round(y + i * step));
            }
        }
        const near = (values: number[], to: number): number[] =>
            [...new Set(values)].sort((a, b) => Math.abs(a - to) - Math.abs(b - to) || a - b);
        const cx = near(xs, item.x);
        const cy = near(ys, item.y);
        let best: Point | null = null;
        let least = Infinity;
        for (const x of cx) {
            if ((x - item.x) ** 2 >= least) {
                break;
            }
            for (const y of cy) {
                const distance = (x - item.x) ** 2 + (y - item.y) ** 2;
                if (distance >= least) {
                    break;
                }
                if (free(x, y, gap)) {
                    best = {x, y};
                    least = distance;
                }
            }
        }
        if (best) {
            return best;
        }
    }
    return null;
}
