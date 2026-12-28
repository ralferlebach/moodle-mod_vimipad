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
 * Selecting the historical layout that applies to a playback frame.
 *
 * Positions and sizes are recorded together, so they are also selected
 * together: a frame that took its positions from one entry and its sizes from
 * another would show a geometry the map never had. Pure and unit tested.
 *
 * @module     mod_vimipad/graph/layout_history
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {decodeLayout, Layout} from '../canvas/layout_codec';

/** A recorded layout and the revision from which it applied. */
export interface HistoricalLayout extends Layout {
    revision: number;
}

/**
 * Decode the raw layout history, keeping both positions and sizes.
 *
 * @param raw The entries as delivered by the server.
 * @returns The decoded entries in ascending revision order.
 */
export function decodeHistory(raw: {revision: number; layoutjson: string}[]): HistoricalLayout[] {
    return raw
        .map(entry => ({revision: entry.revision, ...decodeLayout(entry.layoutjson)}))
        .sort((a, b) => a.revision - b.revision);
}

/**
 * The layout in force at a revision: the newest entry not younger than it.
 *
 * @param history The decoded history in ascending revision order.
 * @param revision The revision shown.
 * @returns The applicable layout, or empty maps if none was recorded yet.
 */
export function layoutAt(history: HistoricalLayout[], revision: number): Layout {
    let applicable: Layout = {positions: {}, sizes: {}};
    for (const entry of history) {
        if (entry.revision > revision) {
            break;
        }
        applicable = entry;
    }
    return {positions: applicable.positions, sizes: applicable.sizes};
}
