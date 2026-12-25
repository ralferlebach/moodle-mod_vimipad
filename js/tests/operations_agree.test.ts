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
 * Three places apply operations: the open editor (from the poll feed), the replay
 * of past revisions, and the value of a database field or a quiz answer. Whatever
 * the order and however little an operation says, all three end with the same map.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {operationToAction} from '../src/collab/apply_remote';
import {Operation, ReplayEngine, reconstructAt} from '../src/graph/reconstruct';
import {EditorState, labelFor, reduce} from '../src/store/reducer';
import {createValueTransport, withMintedStableId} from '../src/value_transport';

const EMPTY: EditorState = {
    workspaceid: 1, revision: 0, locked: 0, profile: 'conceptmap', layoutjson: '', nodes: [], relations: [],
};

const LOG: [string, object | string][] = [
    ['node_create', {stableid: 'a', type: 'concept', label: 'Water', content: '<p>x</p>', metadatajson: '{"fill":"#d0ebff"}'}],
    ['node_create', {stableid: 'b', type: 'concept', label: 'Ice'}],
    ['node_create', {stableid: 'c'}],
    ['relation_create', {stableid: 'r', sourceid: 'a', targetid: 'b', type: 'flow', label: 'cools', direction: 2, metadatajson: '{"locked":true}'}],
    ['relation_create', {stableid: 's', sourceid: 'b', targetid: 'c', type: 'related'}],
    ['container_create', {stableid: 'k', type: 'group', label: 'Phases', geometryjson: '{"x":1}', metadatajson: '{}'}],
    ['container_create', {stableid: 'l'}],
    ['node_update', {stableid: 'a', label: 'Liquid'}],
    ['node_update', {stableid: 'b', type: 'stock', content: 'cold', metadatajson: '{"fill":"#dc3545"}'}],
    ['node_update', {stableid: 'gone', label: 'nobody'}],
    ['relation_update', {stableid: 'r', label: 'freezes', direction: -1}],
    ['relation_update', {stableid: 's', type: 'support', metadatajson: '{"locked":true}'}],
    ['relation_update', {stableid: 'gone', label: 'nothing'}],
    ['relation_retarget', {stableid: 'r', newsource: 'c'}],
    ['relation_retarget', {stableid: 'r', newtarget: 'a'}],
    ['relation_retarget', {stableid: 'gone', newtarget: 'a'}],
    ['container_update', {stableid: 'k', label: 'States', geometryjson: '{"x":2}'}],
    ['container_update', {stableid: 'k', type: 'set', metadatajson: '{"fill":"#ffffff"}'}],
    ['container_update', {stableid: 'gone', label: 'nothing'}],
    ['membership_add', {containerstableid: 'k', itemstableid: 'a', itemtype: 'node'}],
    ['node_update', 'not json'],
    ['container_delete', {stableid: 'l'}],
    ['container_delete', {stableid: 'gone'}],
    ['relation_delete', {stableid: 's'}],
    ['relation_delete', {stableid: 'gone'}],
    ['node_delete', {stableid: 'gone'}],
    ['node_delete', {stableid: 'a'}],
    ['node_create', {stableid: 'a', type: 'concept', label: 'Water again'}],
];
const log: Operation[] = LOG.map(([operationtype, payload], i) => ({
    revision: i + 1, operationtype, payloadjson: typeof payload === 'string' ? payload : JSON.stringify(payload),
}));

/** The fields the three must agree on, with the defaults of an unset one. */
const shape = (state: {nodes: object[]; relations: object[]; containers?: object[]}): unknown => {
    const clean = (list: object[] = []): object[] => list.map(entry => Object.fromEntries(
        Object.entries(entry).filter(([key, value]) => key !== 'contentformat' && value !== '' && value !== undefined),
    )).sort((x, y) => String(x.stableid).localeCompare(String(y.stableid)));
    return [clean(state.nodes), clean(state.relations), clean(state.containers)];
};

/** Fields only a create without a type fills in, differently by history. */
const typed = log.map(op => op.operationtype === 'relation_create' || !op.operationtype.endsWith('_create') ? op : {
    ...op, payloadjson: JSON.stringify({type: op.operationtype.startsWith('node') ? 'concept' : 'group', ...JSON.parse(op.payloadjson)}),
});

test('the editor, the replay and the stored value agree after every single operation', async () => {
    let state = EMPTY;
    const {transport, getState} = createValueTransport('');
    const engine = new ReplayEngine(typed, typed.length);
    for (const op of typed) {
        const action = operationToAction({...op, userid: 1});
        state = action ? reduce(state, action) : state;
        await transport('mod_vimipad_apply_operation', {operationtype: op.operationtype, payloadjson: op.payloadjson});
        expect(shape(state)).toEqual(shape(reconstructAt(typed, op.revision)));
        expect(shape(engine.stateAt(op.revision))).toEqual(shape(reconstructAt(typed, op.revision)));
        expect(shape(getState())).toEqual(shape(state));
    }
    expect(state.nodes.map(node => labelFor(state, node.stableid))).toEqual(['Ice', '', 'Water again']);
    expect(labelFor(state, 'gone')).toBe('gone');
});

test('the replay goes back as well as forward, however long the log', () => {
    const long = Array.from({length: 400}, (_, i): Operation => ({
        revision: i + 1, operationtype: 'node_create', payloadjson: JSON.stringify({stableid: `n${i}`}),
    }));
    const engine = new ReplayEngine(long, 400);
    for (const revision of [400, 3, 250, 3, 0, 399, ...Array.from({length: 120}, (_, i) => i * 3)]) {
        expect(engine.stateAt(revision).nodes).toHaveLength(revision);
    }
});

test('a create without an id is dropped by the feed and given one by the value', async () => {
    for (const operationtype of ['node_create', 'relation_create', 'container_create']) {
        expect(operationToAction({operationtype, payloadjson: '{}', revision: 1, userid: 1})).toBeNull();
        expect(JSON.parse(withMintedStableId(operationtype, '{"stableid":""}')).stableid).toMatch(/^(node|rel|cont)_[0-9a-f]{12}$/);
        expect(withMintedStableId(operationtype, 'broken')).toBe('broken');
    }
    const crypto = globalThis.crypto;
    Object.defineProperty(globalThis, 'crypto', {configurable: true, value: undefined});
    expect(JSON.parse(withMintedStableId('node_create', '{}')).stableid).toMatch(/^node_[0-9a-f]{12}$/);
    Object.defineProperty(globalThis, 'crypto', {configurable: true, value: crypto});
    const {transport} = createValueTransport('{"nodes":[]}');
    await expect(transport('mod_vimipad_apply_operation', {stableid: 'a', payloadjson: 'broken'}))
        .resolves.toMatchObject({stableid: 'a'});
    await expect(transport('mod_vimipad_apply_operation', {})).resolves.toMatchObject({stableid: ''});
});

test('a value answers what the editor asks a server', async () => {
    const changes: string[] = [];
    const {transport} = createValueTransport('{"profile":5,"nodes":"x","relations":[{"direction":"east"},{}]}', {
        onChange: value => { changes.push(value); }, profile: 'mindmap',
    });
    await expect(transport('mod_vimipad_get_workspace', {})).resolves.toMatchObject({
        profile: 'mindmap', nodes: [], relations: [{direction: 0}, {direction: 0}],
    });
    await expect(transport('mod_vimipad_get_constraint_status', {})).resolves.toMatchObject({satisfied: true});
    await expect(transport('mod_vimipad_get_journal_entries', {})).resolves.toEqual({entries: []});
    await expect(transport('mod_vimipad_poll_changes', {})).resolves.toMatchObject({operations: []});
    await expect(transport('mod_vimipad_unheard_of', {})).resolves.toEqual({});
    await transport('mod_vimipad_save_layout', {});
    await transport('mod_vimipad_save_layout', {mode: 'merge'});
    expect(changes.map(value => JSON.parse(value).layoutjson)).toEqual(['', '{"v":1,"pos":{},"size":{}}']);
    for (const broken of ['5', 'null', 'x', ' ']) {
        await expect(createValueTransport(broken).transport('mod_vimipad_get_workspace', {}))
            .resolves.toMatchObject({profile: 'conceptmap', nodes: []});
    }
});

test('the state of a map without containers takes their operations', () => {
    expect(reduce(EMPTY, {kind: 'updateContainer', stableid: 'k', label: 'x'}).containers).toEqual([]);
    expect(reduce(EMPTY, {kind: 'deleteContainer', stableid: 'k'}).containers).toEqual([]);
    expect(reduce(EMPTY, {kind: 'unheardof'} as never)).toBe(EMPTY);
    expect(reduce(EMPTY, {...EMPTY, revision: 9}).revision).toBe(9);
    expect(reduce(EMPTY, {kind: 'setProfile', profile: 'conceptmap'})).toBe(EMPTY);
    expect(reduce(EMPTY, {kind: 'setProfile', profile: 'tree'}).profile).toBe('tree');
});
