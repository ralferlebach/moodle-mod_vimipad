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
 * The reference maps for the unit tests, and the record of what was compared with them.
 *
 * With VIMIPAD_MATRIX set to a directory, every comparison adds a line to a file there. The
 * matrix of the results is made from these lines, see tests/fixtures/representation/matrix.mjs.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {appendFileSync, readFileSync} from 'fs';
import {join} from 'path';
import {FormConfig, VimiContainer, VimiNode, VimiRelation} from '../../src/types';

const folder = join(__dirname, '../../../tests/fixtures/representation');

/** What has to be seen of one element. */
export type Facts = Record<string, unknown>;

/** The facts of a whole map. */
export interface Seen {
    nodes: Record<string, Facts>;
    relations: Record<string, Facts>;
    containers: Record<string, Facts>;
}

/** A map as it is stored, and as it has to look. */
export interface ReferenceMap {
    id: string;
    profile: string;
    stored: {
        profile: string; revision: number; nodes: VimiNode[]; relations: VimiRelation[]; containers: VimiContainer[];
        layout: {v: number; pos: Record<string, {x: number; y: number}>; size: Record<string, {w: number; h: number}>};
    };
    expect: Seen;
}

/** See tests/fixtures/representation/reader.js. */
export interface Reader {
    read: (svg: Element, ids: Record<string, string[]>) => Seen;
    compare: (expected: Seen, actual: Seen) => string[];
    idsOf: (stored: ReferenceMap['stored']) => Record<string, string[]>;
    distance: (at: number[], points: number[][]) => number;
}

/** The contracts of the installed forms, as the server sends them. */
export const forms = JSON.parse(readFileSync(join(folder, 'forms.json'), 'utf8')) as Record<string, FormConfig>;

/** All reference maps. */
export const maps = JSON.parse(readFileSync(join(folder, 'maps.json'), 'utf8')) as ReferenceMap[];

// eslint-disable-next-line @typescript-eslint/no-require-imports
export const reader = require(join(folder, 'reader.js')) as Reader;

/** Note that a map has been compared on one way to the screen. */
export function record(path: string, map: ReferenceMap, deviations: string[]): void {
    const target = process.env.VIMIPAD_MATRIX;
    if (target) {
        appendFileSync(join(target, 'jest.jsonl'), JSON.stringify({
            suite: 'jest representation.test.ts', path, map: map.id, form: map.profile, deviations,
        }) + '\n');
    }
}
