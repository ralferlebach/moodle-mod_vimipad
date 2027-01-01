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
 * Tests for client-side incremental reconstruction (mirrors the server).
 *
 * @module     mod_vimipad/tests/reconstruct
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {reconstructAt, Operation} from '../src/graph/reconstruct';

/** Build an operation with an auto-incrementing revision. */
function ops(...items: Array<[string, Record<string, unknown>]>): Operation[] {
    return items.map(([operationtype, payload], i) => ({
        revision: i + 1,
        operationtype,
        payloadjson: JSON.stringify(payload),
    }));
}

const A = 'node_aaaaaaaaaaaa';
const B = 'node_bbbbbbbbbbbb';
const C = 'node_cccccccccccc';
const R = 'rel_aaaaaaaaaaaa';
const K = 'cont_aaaaaaaaaaaa';

describe('incremental reconstruction', () => {
    test('reconstructs nodes, relations and containers', () => {
        const log = ops(
            ['node_create', {stableid: A, type: 'concept', label: 'A'}],
            ['node_create', {stableid: B, type: 'concept', label: 'B'}],
            ['relation_create', {stableid: R, sourceid: A, targetid: B, type: 'link', label: 'r', direction: 1}],
            ['container_create', {stableid: K, type: 'group', label: 'C', geometryjson: '{"x":0,"y":0,"w":10,"h":10}'}],
        );
        const state = reconstructAt(log, 4);
        expect(state.nodes.length).toBe(2);
        expect(state.relations.length).toBe(1);
        expect(state.containers.length).toBe(1);
    });

    test('a node update is applied', () => {
        const log = ops(
            ['node_create', {stableid: A, type: 'concept', label: 'A'}],
            ['node_update', {stableid: A, label: 'A-renamed'}],
        );
        const state = reconstructAt(log, 2);
        expect(state.nodes[0].label).toBe('A-renamed');
    });

    test('deleting a node also drops relations touching it', () => {
        const log = ops(
            ['node_create', {stableid: A, type: 'concept', label: 'A'}],
            ['node_create', {stableid: B, type: 'concept', label: 'B'}],
            ['relation_create', {stableid: R, sourceid: A, targetid: B, type: 'link', label: 'r', direction: 1}],
            ['node_delete', {stableid: A}],
        );
        const state = reconstructAt(log, 4);
        expect(state.nodes.length).toBe(1);
        expect(state.relations.length).toBe(0);
    });

    test('a relation with a missing endpoint does not survive', () => {
        // Relation created against a node that is never created.
        const log = ops(
            ['node_create', {stableid: A, type: 'concept', label: 'A'}],
            ['relation_create', {stableid: R, sourceid: A, targetid: C, type: 'link', label: 'r', direction: 1}],
        );
        const state = reconstructAt(log, 2);
        expect(state.relations.length).toBe(0);
    });

    test('relation retarget moves the endpoint', () => {
        const log = ops(
            ['node_create', {stableid: A, type: 'concept', label: 'A'}],
            ['node_create', {stableid: B, type: 'concept', label: 'B'}],
            ['node_create', {stableid: C, type: 'concept', label: 'C'}],
            ['relation_create', {stableid: R, sourceid: A, targetid: B, type: 'link', label: 'r', direction: 1}],
            ['relation_retarget', {stableid: R, newtarget: C}],
        );
        const state = reconstructAt(log, 5);
        expect(state.relations.length).toBe(1);
        expect(state.relations[0].targetid).toBe(C);
    });
});
