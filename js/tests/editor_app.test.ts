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
 * The editor around the canvas: every edit reaches the server, can be taken
 * back completely and done again, and a refusal leaves the screen as the
 * server has it. The server is the value transport, which applies operations
 * with the same reducer the editor uses.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import React, {act} from 'react';
import {ApiClient} from '../src/api/service';
import {EditorApp} from '../src/components/EditorApp';
import {centerInBox} from '../src/canvas/container_geometry';
import {decodeLayout} from '../src/canvas/layout_codec';
import {ownSize} from '../src/canvas/map_geometry';
import {boxOf, Item, overlap} from '../src/graph/tidy/space';
import {Point, WorkspaceState} from '../src/types';
import {createValueTransport, ValueTransportHandle} from '../src/value_transport';
import {forms} from './support/reference';
import {Stage, installBrowser} from './support/stage';

const downloads = {svg: jest.fn(), png: jest.fn(), pdf: jest.fn()};
jest.mock('../src/canvas/svg_export', () => ({
    ...jest.requireActual('../src/canvas/svg_export'),
    downloadCanvasSvg: (...args: unknown[]) => downloads.svg(...args.slice(2)),
    downloadCanvasPng: (...args: unknown[]) => downloads.png(...args.slice(2)),
    downloadCanvasPdf: (...args: unknown[]) => downloads.pdf(...args.slice(2)),
}));

type Props = Partial<React.ComponentProps<typeof EditorApp>>;
type Call = {method: string; args: Record<string, unknown>};

const LOCKED = '{"locked":true,"locks":{"move":true,"color":false,"text":false}}';
const STYLED = '{"shape":"ellipse","fill":"#d0ebff","locked":true,"locks":{"move":false,"color":false,"text":true}}';

const VALUE = {
    profile: 'conceptmap', revision: 5,
    layoutjson: '{"v":1,"pos":{"a":{"x":600,"y":400},"b":{"x":1000,"y":700}},"size":{"a":{"w":120,"h":60}}}',
    nodes: [
        {stableid: 'a', type: 'concept', label: 'Water', content: '<p>wet</p>', metadatajson: '{"shape":"rect"}'},
        {stableid: 'b', type: 'concept', label: 'Ice'},
    ],
    relations: [{
        stableid: 'r', sourceid: 'a', targetid: 'b', type: 'related', label: 'freezes to', direction: 2, metadatajson: LOCKED,
    }],
    containers: [{
        stableid: 'c', type: 'group', label: 'Phases', geometryjson: '{"x":900,"y":100,"w":300,"h":200}', metadatajson: STYLED,
    }],
};

let stage: Stage;
let server: ValueTransportHandle;
let calls: Call[];
let extra: Partial<WorkspaceState>;
let failing: Record<string, string>;
let replies: Record<string, unknown>;

/** Start the editor on a value, with what the test adds to the workspace. */
const start = async (over: Props = {}, value: object = VALUE, readonly = false): Promise<void> => {
    server = createValueTransport(JSON.stringify(value), {readonly});
    const api = new ApiClient(async (method, args) => {
        calls.push({method, args});
        if (failing[method]) {
            throw new Error(failing[method]);
        }
        if (method in replies) {
            return replies[method];
        }
        const reply = await server.transport(method, args);
        return method === 'mod_vimipad_get_workspace' ? {...reply as object, ...extra} : reply;
    }, 7, readonly);
    await stage.render(React.createElement(EditorApp, {api, t: (key: string) => key, ...over}));
};

const sent = (method: string): Record<string, unknown>[] =>
    calls.filter(call => call.method === `mod_vimipad_${method}`).map(call => call.args);
const operations = (): [string, Record<string, unknown>][] => sent('apply_operation')
    .map(args => [String(args.operationtype), JSON.parse(String(args.payloadjson))]);
const content = (): string => {
    const {nodes, relations, containers, layoutjson} = server.getState();
    const sorted = <T extends {stableid: string}>(list: T[] = []): T[] =>
        [...list].sort((one, other) => one.stableid.localeCompare(other.stableid));
    return JSON.stringify([sorted(nodes), sorted(relations), sorted(containers), JSON.parse(layoutjson || '{}')]);
};
const nodeOf = (label: string): Element => {
    const found = stage.all<SVGGElement>('.vimipad-canvas-node').find(el => el.textContent?.includes(label));
    if (!found) {
        throw new Error(`no node ${label}`);
    }
    return found;
};
const select = async (target: Element | string, x: number, y: number): Promise<void> => {
    await stage.pointer(target, 'pointerdown', x, y);
    await stage.pointer('svg.vimipad-canvas', 'pointerup', x, y);
};
const line = '.vimipad-canvas-relation [stroke="transparent"]';
const title = '.vimipad-container-title';
const dock = '.vimipad-node-dock';
/** Tidy up by the menu. */
const tidy = async (which = 'gentle-all'): Promise<void> => {
    await stage.click(stage.named('editor:tidy'));
    await stage.click(`.vimipad-tidy-${which}`);
    await stage.wait(5);
};
const alert = (): string => stage.all('.alert-danger').map(el => el.textContent).join();

beforeEach(() => {
    installBrowser();
    stage = new Stage();
    calls = [];
    failing = {};
    replies = {};
    extra = {canmanage: true};
    Object.values(downloads).forEach(mock => mock.mockReset());
    (window as unknown as {M?: unknown}).M = {cfg: {wwwroot: 'https://example.test', userId: 3}};
});

afterEach(async () => {
    await stage.close();
    delete (window as unknown as {M?: unknown}).M;
    delete (globalThis as unknown as {fetch?: unknown}).fetch;
});

/** Every kind of edit: how it is made, and what it sends. */
const EDITS: [string, string, () => Promise<unknown>][] = [
    ['a new node', 'node_create', async () => {
        await stage.type('#vimipad-node-label', ' Steam ');
        await stage.click('.vimipad-control:nth-child(1) button');
    }],
    ['a new relation from the form', 'relation_create', async () => {
        await stage.type('#vimipad-rel-source', 'b');
        await stage.type('.vimipad-control:nth-child(2) input', 'melts to');
        await stage.type('#vimipad-rel-target', 'a');
        await stage.click('.vimipad-control:nth-child(2) button');
    }],
    ['a relation drawn from a dock', 'relation_create', async () => {
        await stage.pointer(nodeOf('Ice'), 'pointerover', 1000, 700);
        await stage.pointer(stage.one('.vimipad-canvas-connector'), 'pointerdown', 1000, 680);
        await stage.pointer('svg.vimipad-canvas', 'pointermove', 600, 400);
        await stage.pointer('svg.vimipad-canvas', 'pointerup', 600, 400);
    }],
    ['a copied node', 'node_create', async () => {
        await select(nodeOf('Water'), 600, 400);
        await stage.click(stage.named('editor:fmt_duplicate', dock));
    }],
    ['a deleted node, with its relation', 'node_delete', async () => {
        await select(nodeOf('Water'), 600, 400);
        await stage.click(stage.named('editor:fmt_delete', dock));
    }],
    ['a deleted relation', 'relation_delete', async () => {
        await stage.pointer(line, 'pointerdown');
        await stage.click(stage.named('editor:fmt_delete', dock));
    }],
    ['a deleted container', 'container_delete', async () => {
        await select(title, 950, 110);
        await stage.click(stage.named('editor:fmt_delete', dock));
    }],
    ['a renamed node', 'node_update', async () => {
        await select(nodeOf('Water'), 600, 400);
        await stage.click(stage.named('editor:fmt_text', dock));
        stage.one('.vimipad-canvas-edit').textContent = ' Liquid ';
        await stage.fire('.vimipad-canvas-edit', new Event('input', {bubbles: true}));
        await stage.click(stage.named('editor:confirm', '.vimipad-text-menu'));
    }],
    ['a restyled node', 'node_update', async () => {
        await select(nodeOf('Water'), 600, 400);
        await stage.click(stage.named('editor:fmt_shape', dock));
        await stage.click(stage.named('editor:fmt_ellipse', dock));
    }],
    ['a first style for a node', 'node_update', async () => {
        await select(nodeOf('Ice'), 1000, 700);
        await stage.click(stage.named('editor:fmt_shape', dock));
        await stage.click(stage.named('editor:fmt_ellipse', dock));
    }],
    ['a locked node', 'node_update', async () => {
        await select(nodeOf('Ice'), 1000, 700);
        await stage.click(stage.named('editor:templatelocks', dock));
        await stage.click(stage.all('.vimipad-lock-submenu button')[0]);
    }],
    ['a locked relation', 'relation_update', async () => {
        await stage.pointer(line, 'pointerdown');
        await stage.click(stage.named('editor:templatelocks', dock));
        await stage.click(stage.all('.vimipad-lock-submenu button')[1]);
    }],
    ['a locked container', 'container_update', async () => {
        await select(title, 950, 110);
        await stage.click(stage.named('editor:templatelocks', dock));
        await stage.click(stage.all('.vimipad-lock-submenu button')[1]);
    }],
    ['a renamed relation', 'relation_update', async () => {
        await stage.fire('.vimipad-canvas-label', new MouseEvent('dblclick', {bubbles: true}));
        await stage.type('.vimipad-canvas-relation-edit', ' becomes ');
        await stage.click(stage.named('editor:confirm', '.vimipad-text-menu'));
    }],
    ['a drawn container', 'container_create', async () => {
        await stage.click(stage.named('editor:drawcontainer'));
        await stage.drag('.vimipad-container-draw rect', [100, 100], [400, 300]);
    }],
    ['a moved container', 'container_update', () => stage.drag(title, [950, 110], [1000, 130])],
    ['a renamed container', 'container_update', async () => {
        await stage.fire(title, new MouseEvent('dblclick', {bubbles: true}));
        await stage.type('.vimipad-container-rename', 'States');
        await stage.key('.vimipad-container-rename', 'Enter');
    }],
    ['a restyled container', 'container_update', async () => {
        await select(title, 950, 110);
        await stage.click(stage.named('editor:fmt_shape', dock));
        await stage.click(stage.named('editor:fmt_rect', dock));
    }],
];

describe('every edit', () => {
    test.each(EDITS)('%s: is sent, undone completely and done again', async (_name, type, edit) => {
        await start();
        const before = content();
        await edit();
        expect(alert()).toBe('');
        expect(operations().map(([sentType]) => sentType)).toEqual([type]);
        const after = content();
        expect(after).not.toBe(before);
        await stage.click(stage.named('editor:undo'));
        const strip = (text: string): string => text.replace(/,?"(content|metadatajson)":""/g, '');
        expect(strip(content())).toBe(strip(before));
        await stage.click(stage.named('editor:redo'));
        expect(strip(content())).toBe(strip(after));
        expect(sent('apply_operation').map(args => args.baserevision)).toEqual(
            sent('apply_operation').map((_, i) => 5 + i));
    });

    test.each(EDITS)('%s: a refusal shows the reason and reloads what the server has', async (_name, _type, edit) => {
        await start();
        failing.mod_vimipad_apply_operation = 'locked by the teacher';
        const before = content();
        await edit();
        expect(sent('get_workspace')).toHaveLength(2);
        expect(content()).toBe(before);
        expect(alert()).toBe('locked by the teacher');
        expect(stage.named<HTMLButtonElement>('editor:undo').disabled).toBe(true);
    });

    test('a map without containers takes its first one', async () => {
        const {containers, ...bare} = VALUE;
        expect(containers).toHaveLength(1);
        extra = {canmanage: true, containers: undefined};
        await start({}, bare);
        await EDITS.find(([name]) => name === 'a drawn container')?.[2]();
        expect(stage.all(title)).toHaveLength(1);
        await stage.click(stage.named('editor:undo'));
        expect(stage.all(title)).toHaveLength(0);
    });
});

describe('edits that change nothing', () => {
    test('are not sent', async () => {
        await start();
        await stage.click('.vimipad-control:nth-child(1) button');
        await stage.click('.vimipad-control:nth-child(2) button');
        await stage.type('#vimipad-rel-source', 'a');
        await stage.click('.vimipad-control:nth-child(2) button');
        await stage.type('#vimipad-rel-target', 'a');
        await stage.click('.vimipad-control:nth-child(2) button');
        await stage.fire(title, new MouseEvent('dblclick', {bubbles: true}));
        await stage.key('.vimipad-container-rename', 'Enter');
        await select(nodeOf('Water'), 600, 400);
        await stage.click(stage.named('editor:fmt_text', dock));
        stage.one('.vimipad-canvas-edit').textContent = '  ';
        await stage.fire('.vimipad-canvas-edit', new Event('input', {bubbles: true}));
        await stage.click(stage.named('editor:confirm', '.vimipad-text-menu'));
        expect(operations()).toEqual([]);
    });

    test('are not offered for undo', async () => {
        await start();
        await stage.fire('.vimipad-canvas-label', new MouseEvent('dblclick', {bubbles: true}));
        await stage.click(stage.named('editor:confirm', '.vimipad-text-menu'));
        expect(stage.named<HTMLButtonElement>('editor:undo').disabled).toBe(true);
    });
});

describe('directions and types', () => {
    test('a relation without a lock is turned and retyped, and back', async () => {
        extra = {canmanage: true, formconfig: {
            relationtypes: ['link', 'support', 'attack'], allowedshapes: [], line: 'straight', bifurcation: 'individual',
        } as unknown as WorkspaceState['formconfig']};
        await start({}, {...VALUE, relations: [{...VALUE.relations[0], direction: 1, metadatajson: ''}]});
        await stage.pointer(line, 'pointerdown');
        await stage.click(stage.named('editor:dir_right', dock));
        expect(stage.named<HTMLButtonElement>('editor:undo').disabled).toBe(true);
        await stage.click(stage.named('editor:dir_left', dock));
        await stage.click(stage.named('editor:reltype_attack', dock));
        await stage.click(stage.named('editor:reltype_attack', dock));
        expect(server.getState().relations[0]).toMatchObject({direction: -1, type: 'attack'});
        await stage.click(stage.named('editor:undo'));
        await stage.click(stage.named('editor:undo'));
        expect(server.getState().relations[0]).toMatchObject({direction: 1, type: 'related'});
    });

    test('the list turns a relation round and points it elsewhere', async () => {
        const nodes = [...VALUE.nodes, {stableid: 'd', type: 'concept', label: 'Steam'}];
        await start({initialView: 'list'}, {...VALUE, nodes, relations: [{...VALUE.relations[0], direction: 1}]});
        const ends = (): string[] => [server.getState().relations[0].sourceid, server.getState().relations[0].targetid];
        await stage.click(stage.named('editor:reverse'));
        expect(ends()).toEqual(['b', 'a']);
        await stage.click(stage.named('editor:reledit'));
        await stage.type(stage.named('editor:object', 'table'), 'd');
        expect(ends()).toEqual(['b', 'd']);
        await stage.type(stage.named('editor:subject', 'table'), 'a');
        expect(ends()).toEqual(['a', 'd']);
        for (const _ of [1, 2, 3]) {
            await stage.key(document, 'z', {ctrlKey: true});
        }
        expect(ends()).toEqual(['a', 'b']);
    });
});

describe('a new or copied node gets a free place', () => {
    const node = (stableid: string, label: string, metadatajson = ''): object => ({stableid, type: 'concept', label, metadatajson});
    const LONG = 'A very long label that needs far more room than any other one here';
    /** The boxes on the screen: the frame that every node has, at its place. */
    const boxes = (): Item[] => server.getState().nodes.map(({stableid, label}) => {
        const [x, y] = (stage.one(`[data-vimipad-id="${stableid}"]`).getAttribute('transform') ?? '').match(/-?[\d.]+/g)!.map(Number);
        const {w, h} = decodeLayout(server.getState().layoutjson).sizes[stableid] ?? ownSize(label);
        return {id: label, x, y, w, h};
    });
    /** The pairs of nodes that lie on each other. */
    const piles = (): string[] => boxes().flatMap((one, i, all) =>
        all.slice(i + 1).filter(other => overlap(boxOf(one), boxOf(other))).map(other => `${one.id} / ${other.id}`));
    const add = async (label: string): Promise<void> => {
        await stage.type('#vimipad-node-label', label);
        await stage.click('.vimipad-control:nth-child(1) button');
    };
    const copy = async (label: string): Promise<void> => {
        // The last one: another press on the same node would be a double click.
        const own = stage.all('.vimipad-canvas-node').filter(el => el.textContent?.includes(label));
        await select(own[own.length - 1], 600, 400);
        await stage.click(stage.named('editor:fmt_duplicate', dock));
    };
    const map = (nodes: object[], pos: object, more: object = {}): object =>
        ({profile: 'conceptmap', revision: 1, nodes, relations: [], containers: [], layoutjson: JSON.stringify({v: 1, pos, size: {}}), ...more});

    test('a new node beside the one that has the usual place', async () => {
        await start({}, map([node('a', 'Water')], {a: {x: 1200, y: 630}}));
        await add('Ice');
        expect(piles()).toEqual([]);
        expect(nodeOf('Water').getAttribute('transform')).toBe('translate(1200, 630)');
    });

    test('a copy where the usual distance leads onto another node', async () => {
        await start({}, map([node('a', 'Water'), node('b', 'Ice')], {a: {x: 600, y: 400}, b: {x: 640, y: 440}}));
        const before = piles();
        await copy('Water');
        expect(piles()).toEqual(before);
    });

    describe.each(Object.keys(forms))('in the form %s', profile => {
        const at = (x: number, y: number, w: number, h: number): string => JSON.stringify({x, y, w, h});
        const metadatajson = '{"locked":true}';
        const value = {
            ...map([node('n1', 'Roomy', metadatajson), node('n2', 'Tight', metadatajson), node('n3', 'Free')],
                {n1: {x: 600, y: 400}, n2: {x: 200, y: 200}, n3: {x: 1000, y: 700}}),
            profile, relations: [{stableid: 'r', sourceid: 'n1', targetid: 'n3', type: '', label: 'on', direction: 1, metadatajson}],
            containers: [
                {stableid: 'c', type: 'group', label: 'Room', geometryjson: at(450, 250, 400, 300), metadatajson},
                {stableid: 'd', type: 'group', label: '', geometryjson: at(130, 160, 140, 80), metadatajson},
            ],
        };
        const around = ({x, y}: Point): string[] => server.getState().containers!
            .filter(({geometryjson}) => centerInBox({x, y}, JSON.parse(geometryjson!))).map(({stableid}) => stableid);
        beforeEach(async () => {
            extra = {formconfig: forms[profile]};
            await start({}, value);
        });

        test('a copy stays with its original, a new node belongs to nothing, and nothing else changes', async () => {
            const {nodes, relations, containers} = server.getState();
            const [before, places] = [content(), boxes()];
            await copy('Roomy');
            await add('New');
            const made = boxes().slice(3);
            expect(made.map(({id}) => id)).toEqual(['Roomy', 'New']);
            expect(made.map(around)).toEqual([['c'], []]);
            expect(piles()).toEqual([]);
            expect(boxes().slice(0, 3)).toEqual(places);
            expect(server.getState()).toMatchObject({relations, containers});
            expect(server.getState().nodes.slice(0, 3)).toEqual(nodes);
            expect(operations().map(([type]) => type)).toEqual(['node_create', 'node_create']);
            await stage.click(stage.named('editor:undo'));
            await stage.click(stage.named('editor:undo'));
            expect(content()).toBe(before);
            await stage.click(stage.named('editor:redo'));
            await stage.click(stage.named('editor:redo'));
            expect(boxes().slice(3)).toEqual(made);

            // The same after loading it again.
            const stored = server.getValue();
            await stage.close();
            stage = new Stage();
            await start({}, JSON.parse(stored));
            expect(boxes()).toEqual([...places, ...made]);
        });

        test('in a full container there is a message, and no copy, revision or step to undo', async () => {
            const [before, {revision}] = [content(), server.getState()];
            await copy('Tight');
            expect(alert()).toBe('editor:noroom');
            expect([content(), server.getState().revision]).toEqual([before, revision]);
            expect([...sent('apply_operation'), ...sent('save_layout'), ...sent('apply_arrangement')]).toEqual([]);
            expect(stage.named('editor:undo')).toHaveProperty('disabled', true);
        });
    });

    test('no copy if the containers of the original are full: a message, and nothing has happened', async () => {
        const containers = [
            {stableid: 'c', type: 'group', label: '', geometryjson: '{"x":500,"y":350,"w":200,"h":100}', metadatajson: ''},
            {stableid: 'd', type: 'group', label: '', geometryjson: '{"x":100,"y":100,"w":900,"h":700}', metadatajson: ''},
        ];
        await start({}, map([node('a', 'Water')], {a: {x: 600, y: 400}}, {containers}));
        const [before, picture] = [content(), stage.one('svg.vimipad-canvas').getAttribute('viewBox')];
        await copy('Water');
        expect(alert()).toBe('editor:noroom');
        expect(content()).toBe(before);
        expect([...sent('apply_operation'), ...sent('save_layout')]).toEqual([]);
        expect(stage.named('editor:undo')).toHaveProperty('disabled', true);
        expect(stage.one('svg.vimipad-canvas').getAttribute('viewBox')).toBe(picture);

        // With more room it works.
        await stage.close();
        stage = new Stage();
        await start({}, map([node('a', 'Water')], {a: {x: 600, y: 400}}, {containers: [
            {...containers[0], geometryjson: '{"x":500,"y":350,"w":300,"h":200}'}, containers[1],
        ]}));
        await copy('Water');
        expect(alert()).toBe('');
        const [, {x, y}] = boxes();
        expect(x > 500 && x < 800 && y > 350 && y < 550).toBe(true);
        expect(piles()).toEqual([]);
        await stage.click(stage.named('editor:undo'));
        expect(boxes()).toHaveLength(1);
        await stage.click(stage.named('editor:redo'));
        expect(boxes()[1]).toMatchObject({x, y});
    });

    test('many new nodes and copies, with long labels, leave everybody in place', async () => {
        await start({}, map([node('a', LONG)], {a: {x: 1200, y: 800}}));
        for (let i = 0; i < 4; i++) {
            const before = boxes();
            await add(i % 2 ? LONG : `Node ${i}`);
            await copy(LONG);
            expect(piles()).toEqual([]);
            expect(boxes().slice(0, before.length)).toEqual(before);
        }
    });

    test('nodes that nobody has placed yet stay where they are shown, and one step takes it all back', async () => {
        for (const profile of ['conceptmap', 'tree']) {
            await start({}, map([node('a', 'Water'), node('b', 'Ice'), node('c', 'Snow')], {a: {x: 700, y: 500}}, {profile}));
            const [before, shown] = [content(), boxes()];
            await add('Steam');
            expect(piles()).toEqual([]);
            expect(boxes().slice(0, 3)).toEqual(shown);
            const after = content();
            await stage.click(stage.named('editor:undo'));
            expect(boxes()).toEqual(shown);
            expect(JSON.parse(content())[0]).toEqual(JSON.parse(before)[0]);
            await stage.click(stage.named('editor:redo'));
            expect(content()).toBe(after);
            await stage.close();
            stage = new Stage();
        }
    });

    test.each(['tree', 'fishbone'])('a form that arranges itself goes on doing so until something is placed (%s)', async profile => {
        await start({}, map([], {}, {profile}));
        await add('Root');
        await add('Branch');
        expect(server.getState().layoutjson).not.toContain('node_');
        expect(piles()).toEqual([]);
        // Its columns are too narrow for this one.
        await add(LONG);
        expect(piles()).toEqual([]);
    });

    test('a full view: the node goes outside of it, and the picture follows', async () => {
        const nodes = Array.from({length: 99}, (_, i) => node(`n${i}`, `Node ${i}`));
        const at = (i: number): object => ({x: -5000 + (i % 11) * 110, y: -3000 + Math.floor(i / 11) * 100});
        await start({}, map(nodes, Object.fromEntries(nodes.map((_, i) => [`n${i}`, at(i)]))));
        const view = (): number[] => (stage.one('svg.vimipad-canvas').getAttribute('viewBox') ?? '').split(' ').map(Number);
        const before = view();
        await add(LONG);
        expect(piles()).toEqual([]);
        const {x, y, w, h} = boxes()[99];
        const [left, top, width, height] = view();
        expect([left, top]).not.toEqual(before.slice(0, 2));
        expect([width, height]).toEqual(before.slice(2));
        expect(x - w / 2 >= left && y - h / 2 >= top && x + w / 2 <= left + width && y + h / 2 <= top + height).toBe(true);
        // Outside of it, but no further away than necessary.
        expect(Math.hypot(x + 4450, y + 2600)).toBeLessThan(1500);
    });

    test('in the list, without a canvas, a node gets its place as well', async () => {
        await start({initialView: 'list'}, map([node('a', 'Water')], {a: {x: 1200, y: 630}}));
        await stage.type('#vimipad-node-label', 'Ice');
        await stage.click('.vimipad-control:nth-child(1) button');
        const {pos} = JSON.parse(server.getState().layoutjson);
        expect(Object.keys(pos)).toHaveLength(2);
        expect(Object.values(pos)[1]).not.toEqual({x: 1200, y: 630});
    });
});

describe('places and sizes', () => {
    test.each(['conceptmap', 'fishbone'])('moving one node leaves those alone that nobody has placed yet (%s)', async profile => {
        const {layoutjson: _, ...value} = {...VALUE, profile, relations: []};
        value.nodes = ['Water', 'Ice', 'Steam'].map((label, i) => ({stableid: 'abc'[i], type: 'concept', label}));
        await start({}, value);
        const shown = (): (string | null)[] => ['Water', 'Ice', 'Steam'].map(label => nodeOf(label).getAttribute('transform'));
        const before = shown();
        await stage.pointer(nodeOf('Water'), 'pointerdown', 600, 400);
        await stage.pointer('svg.vimipad-canvas', 'pointermove', 660, 460);
        await stage.pointer('svg.vimipad-canvas', 'pointerup', 660, 460);
        expect(shown()[0]).not.toBe(before[0]);
        expect(shown().slice(1)).toEqual(before.slice(1));
        await stage.click(stage.named('editor:undo'));
        expect(shown()).toEqual(before);
        // It is one step, for others and in the history.
        expect(sent('save_layout')).toHaveLength(2);
    });

    test('a move and a resize are saved and undone', async () => {
        await start();
        const places = (): Record<string, unknown> => JSON.parse(String(sent('save_layout').pop()?.layoutjson));
        await stage.drag(nodeOf('Water'), [600, 400], [700, 450]);
        expect(sent('save_layout').pop()).toMatchObject({mode: 'merge'});
        expect(JSON.stringify(places())).toContain('700');
        expect(nodeOf('Water').getAttribute('transform')).toBe('translate(700, 450)');
        await stage.pointer(stage.all('.vimipad-canvas-node-selected rect[fill="transparent"]')[3], 'pointerdown', 760, 480);
        await stage.pointer('svg.vimipad-canvas', 'pointermove', 800, 500);
        await stage.pointer('svg.vimipad-canvas', 'pointerup', 800, 500);
        expect(JSON.stringify(places())).toContain('200');
        await stage.click(stage.named('editor:undo'));
        await stage.click(stage.named('editor:undo'));
        expect(nodeOf('Water').getAttribute('transform')).toBe('translate(600, 400)');
        await stage.click(stage.named('editor:redo'));
        expect(nodeOf('Water').getAttribute('transform')).toBe('translate(700, 450)');
        expect(operations()).toEqual([]);
    });

    test('a failed save is reported, for a move, a resize, a tidy-up and an undo', async () => {
        extra = {canmanage: true, formconfig: forms.conceptmap};
        await start();
        await stage.drag(nodeOf('Ice'), [1000, 700], [1050, 700]);
        failing.mod_vimipad_save_layout = 'no room';
        await stage.drag(nodeOf('Water'), [600, 400], [700, 450]);
        expect(alert()).toBe('no room');
        await stage.pointer(stage.all('.vimipad-canvas-node-selected rect[fill="transparent"]')[3], 'pointerdown', 760, 480);
        await stage.pointer('svg.vimipad-canvas', 'pointerup', 800, 500);
        expect(alert()).toBe('no room');
        delete failing.mod_vimipad_save_layout;
        await stage.drag(nodeOf('Ice'), [1050, 700], [1080, 700]);
        failing.mod_vimipad_save_layout = 'no room';
        const loads = sent('get_workspace').length;
        await stage.click(stage.named('editor:undo'));
        expect(sent('get_workspace')).toHaveLength(loads + 1);
        failing.mod_vimipad_apply_arrangement = 'outdated';
        await tidy('rebuild-all');
        expect(alert()).toBe('outdated');
        expect(sent('get_workspace')).toHaveLength(loads + 2);
    });

    test('a copy keeps label, style and size and stands beside the original', async () => {
        await start();
        for (const label of ['Water', 'Ice']) {
            await select(nodeOf(label), 600, 400);
            await stage.click(stage.named('editor:fmt_duplicate', dock));
        }
        const copies = server.getState().nodes.slice(2);
        expect(copies.map(({label, metadatajson}) => [label, metadatajson])).toEqual([
            ['Water', '{"shape":"rect"}'], ['Ice', ''],
        ]);
        const layout = JSON.parse(server.getState().layoutjson);
        // Above it: to the right and below runs the relation.
        expect(layout.pos[copies[0].stableid]).toEqual({x: 640, y: 314});
        expect(layout.size[copies[0].stableid]).toEqual({w: 120, h: 60});
        // Node and place came together, and a refusal leaves neither behind.
        expect(sent('save_layout')).toEqual([]);
        failing.mod_vimipad_apply_operation = 'full';
        const before = content();
        await select(nodeOf('Water'), 600, 400);
        await stage.click(stage.named('editor:fmt_duplicate', dock));
        expect(alert()).toBe('full');
        expect(content()).toBe(before);
    });

    test('a copy of a locked node is locked only for whom may lift the lock', async () => {
        const value = {...VALUE, nodes: [{...VALUE.nodes[0], metadatajson: LOCKED}]};
        for (const [rights, locked] of [[{canmanage: true}, true], [{lockmodeforlearners: true}, true], [{}, false]] as const) {
            extra = {...rights};
            await start({}, value);
            await select(nodeOf('Water'), 600, 400);
            await stage.click(stage.named('editor:fmt_duplicate', dock));
            expect(server.getState().nodes[1].metadatajson).toBe(locked ? LOCKED : '{}');
            await stage.close();
            stage = new Stage();
        }
    });

    test('tidying up is one step for places, boxes and ways, and can be undone', async () => {
        const containers = [
            {stableid: 'c', type: 'group', label: 'Small', geometryjson: '{"x":550,"y":370,"w":90,"h":60}', metadatajson: ''},
            {stableid: 'd', type: 'group', label: 'Fixed', geometryjson: '{"x":900,"y":600,"w":300,"h":200}', metadatajson: LOCKED},
        ];
        const value = {...VALUE, containers, nodes: [...VALUE.nodes, {stableid: 'e', type: 'concept', label: 'Fog', metadatajson: LOCKED}],
            layoutjson: '{"v":1,"pos":{"a":{"x":600,"y":400},"b":{"x":1000,"y":700},"e":{"x":620,"y":410}},"size":{}}'};
        extra = {canmanage: false, formconfig: forms.conceptmap};
        await start({arrangeIterations: 40}, value);
        const before = content();
        await tidy();
        expect(alert()).toBe('');
        expect(operations()).toEqual([]);
        expect(sent('save_layout')).toEqual([]);
        const [call] = sent('apply_arrangement');
        expect(call).toMatchObject({baserevision: 5, origin: 'edit', baselayoutjson: value.layoutjson});
        expect((call.containers as {stableid: string}[]).map(c => c.stableid)).toEqual(['c']);
        const layout = JSON.parse(server.getState().layoutjson).pos;
        expect(layout.b).toMatchObject({x: 1000, y: 700});
        expect(layout.e).toMatchObject({x: 620, y: 410});
        const done = content();
        await stage.click(stage.named('editor:undo'));
        expect(content()).toEqual(before);
        await stage.click(stage.named('editor:redo'));
        expect(content()).toEqual(done);
        expect(sent('apply_arrangement').map(args => args.origin)).toEqual(['edit', 'undo', 'redo']);
    });

    test('a tidy map is told so, and a second press while tidying up is ignored', async () => {
        extra = {canmanage: true, formconfig: forms.conceptmap};
        await start();
        await tidy();
        expect(sent('apply_arrangement')).toEqual([]);
        expect(stage.one('.vimipad-sr-only[role="status"]').textContent).toContain('editor:tidynothing');
        await stage.click(stage.named('editor:tidy'));
        const button = stage.one<HTMLButtonElement>('.vimipad-tidy-rebuild-all');
        await act(async () => {
            button.click();
            button.click();
        });
        await stage.wait(5);
        expect(sent('apply_arrangement').length).toBeLessThanOrEqual(1);
        expect(stage.named<HTMLButtonElement>('editor:undo').disabled).toBe(sent('apply_arrangement').length === 0);
    });

    test('what does not go together is named, and nothing is sent', async () => {
        const nodes = ['One', 'Two', 'Three'].map((label, i) => ({stableid: `n${i}`, type: 'concept', label}));
        extra = {canmanage: false, formconfig: forms.affinity};
        await start({}, {profile: 'affinity', revision: 1, nodes, relations: [],
            containers: [{stableid: 'c', type: 'group', label: 'Tight', geometryjson: '{"x":0,"y":0,"w":120,"h":80}', metadatajson: LOCKED}],
            layoutjson: JSON.stringify({v: 1, pos: {n0: {x: 60, y: 50}, n1: {x: 62, y: 52}, n2: {x: 300, y: 300}}, size: {}})});
        await tidy();
        // Everything in the locked box is locked with it, and so it is left as it is.
        expect(alert()).toBe('');
        extra = {canmanage: true, formconfig: {...forms.affinity, layout: {fishbone: false}}};
        await stage.close();
        stage = new Stage();
        await start();
        await stage.click(stage.named('editor:tidy'));
        expect(stage.one('.vimipad-tidy-menu').textContent).toBe('editor:tidynorules');
        expect(sent('apply_arrangement')).toEqual([]);
    });

    test('a part is chosen by clicks, by a frame and by the keyboard, and only it is tidied up', async () => {
        const nodes = ['a', 'b', 'c', 'd'].map(id => ({stableid: id, type: 'concept', label: id}));
        extra = {canmanage: true, formconfig: forms.conceptmap};
        await start({}, {...VALUE, nodes, relations: [], containers: [],
            layoutjson: JSON.stringify({v: 1, pos: {a: {x: 100, y: 100}, b: {x: 110, y: 105}, c: {x: 600, y: 600}, d: {x: 610, y: 600}}, size: {}})});
        const chosen = (): number => stage.all('.vimipad-canvas-node-selected').length;
        const shift = (target: Element | string, type: string, x: number, y: number): Promise<Event> =>
            stage.fire(target, new MouseEvent(type, {bubbles: true, cancelable: true, clientX: x, clientY: y, shiftKey: true}), {pointerId: 1});
        // What was selected before Escape is not selected any more, for the next click neither.
        await select(nodeOf('d'), 610, 600);
        expect(chosen()).toBe(1);
        await stage.key('svg.vimipad-canvas', 'Escape');
        await shift(nodeOf('a'), 'pointerdown', 100, 100);
        expect(chosen()).toBe(1);
        await shift(nodeOf('b'), 'pointerdown', 110, 105);
        expect(chosen()).toBe(2);
        await shift(nodeOf('a'), 'pointerdown', 100, 100);
        expect(chosen()).toBe(1);
        await stage.key('svg.vimipad-canvas', 'Escape');
        expect(chosen()).toBe(0);
        await stage.key('svg.vimipad-canvas', 'a', {ctrlKey: true});
        expect(chosen()).toBe(4);
        await stage.key('svg.vimipad-canvas', 'Escape');
        await stage.click(stage.named('editor:selectseveral'));
        // With the tool a plain click adds, right from the first one.
        for (const id of ['c', 'd', 'd', 'c']) {
            await select(nodeOf(id), 600, 600);
        }
        expect(chosen()).toBe(0);
        await stage.pointer('.vimipad-canvas-ground', 'pointerdown', 0, 0);
        await stage.pointer('svg.vimipad-canvas', 'pointermove', 300, 300);
        expect(stage.all('.vimipad-canvas-lasso')).toHaveLength(1);
        await stage.pointer('svg.vimipad-canvas', 'pointerup', 300, 300);
        expect(chosen()).toBe(2);
        await stage.click(stage.named('editor:tidy'));
        expect(stage.one('.vimipad-tidy-gentle-selection').textContent).toBe('editor:tidyselection');
        await stage.click('.vimipad-tidy-gentle-selection');
        await stage.wait(5);
        const {pos} = JSON.parse(server.getState().layoutjson);
        expect([pos.c, pos.d]).toEqual([{x: 600, y: 600}, {x: 610, y: 600}]);
        expect(Math.abs(pos.a.x - pos.b.x) > 70 || Math.abs(pos.a.y - pos.b.y) > 40).toBe(true);
        await stage.pointer('.vimipad-canvas-ground', 'pointerdown', 900, 900);
        await stage.pointer('svg.vimipad-canvas', 'pointerup', 900, 900);
    });

    test('without a selection there is nothing to press for it', async () => {
        extra = {canmanage: true, formconfig: forms.conceptmap};
        await start();
        await stage.click(stage.named('editor:tidy'));
        expect(stage.one<HTMLButtonElement>('.vimipad-tidy-rebuild-selection').disabled).toBe(true);
        expect(stage.one('.vimipad-tidy-menu').textContent).toContain('editor:selecthint');
        await stage.key('.vimipad-tidy-menu', 'ArrowDown');
        expect(document.activeElement?.className).toBe('vimipad-tidy-gentle-all');
        await stage.key(document.activeElement as Element, 'ArrowDown');
        expect(document.activeElement?.className).toBe('vimipad-tidy-rebuild-all');
        await stage.key(document.activeElement as Element, 'Escape');
        expect(stage.all('.vimipad-tidy-menu')).toHaveLength(0);
        expect(document.activeElement?.getAttribute('aria-label')).toBe('editor:tidy');
    });
});

describe('keyboard', () => {
    test('undo and redo work from the page, not from a text field or on a locked map', async () => {
        await start();
        await stage.type('#vimipad-node-label', 'Steam');
        await stage.click('.vimipad-control:nth-child(1) button');
        const count = (): number => server.getState().nodes.length;
        await stage.key(document, 'z');
        await stage.key(document, 'k', {ctrlKey: true});
        const field = stage.one<HTMLInputElement>('#vimipad-node-label');
        field.focus();
        await stage.key(field, 'z', {ctrlKey: true});
        expect(count()).toBe(3);
        field.blur();
        await stage.key(document, 'z', {ctrlKey: true});
        expect(count()).toBe(2);
        await stage.key(document, 'z', {ctrlKey: true});
        await stage.key(document, 'Z', {metaKey: true, shiftKey: true});
        expect(count()).toBe(3);
        await stage.key(document, 'z', {metaKey: true});
        await stage.key(document, 'y', {ctrlKey: true});
        await stage.key(document, 'y', {ctrlKey: true});
        expect(count()).toBe(3);
    });

    test('a map locked by the teacher takes no key and shows why', async () => {
        extra = {locked: 1};
        replies.mod_vimipad_poll_changes = {
            revision: 5, locked: 1, profile: 'conceptmap', operations: [], hasmore: false, layoutjson: '', leases: [],
        };
        await start();
        await stage.key(document, 'z', {ctrlKey: true});
        expect(operations()).toEqual([]);
        expect(stage.one('.alert-warning').textContent).toContain('editor:locked');
        expect(stage.one<HTMLFieldSetElement>('fieldset.vimipad-control').disabled).toBe(true);
    });
});

describe('for those who do not see the canvas', () => {
    const spoken = (): string => stage.one('.vimipad-sr-only[role="status"]').textContent?.trim() ?? '';
    const names = (key: string): string => /added|changed|deleted|concept$/.test(key) ? `${key}: {$a}` : key;
    /** A control that is switched off loses the focus in a browser, without an event. jsdom leaves it. */
    const lose = (el: HTMLElement): void => {
        const fieldset = el.closest('fieldset') as HTMLFieldSetElement;
        const silence = (event: Event): void => event.stopImmediatePropagation();
        window.addEventListener('focusout', silence, true);
        fieldset.disabled = false;
        el.blur();
        fieldset.disabled = true;
        window.removeEventListener('focusout', silence, true);
    };
    /** Let the server answer an edit only when the test says so. */
    const slow = (): (() => Promise<void>) => {
        let answer: () => void = () => undefined;
        const transport = server.transport;
        server.transport = async (method, args) => {
            if (method === 'mod_vimipad_apply_operation') {
                await new Promise<void>(resolve => { answer = resolve; });
            }
            return transport(method, args);
        };
        return async () => {
            await act(async () => { answer(); });
        };
    };

    test('every edit of the list is said in words', async () => {
        const nodes = [...VALUE.nodes, {stableid: 'd', type: 'concept', label: '$& Steam'}];
        await start({initialView: 'list', t: names}, {...VALUE, nodes, relations: []});
        await stage.type('#vimipad-node-label', 'Fog');
        await stage.click('.vimipad-control:nth-child(1) button');
        expect(spoken()).toBe('editor:added: Fog');
        await stage.type('#vimipad-rel-source', 'a');
        await stage.type('.vimipad-control:nth-child(2) input', 'becomes');
        await stage.type('#vimipad-rel-target', 'd');
        await stage.click('.vimipad-control:nth-child(2) button');
        expect(spoken()).toBe('editor:added: Water becomes $& Steam');
        await stage.click(stage.named('editor:reverse'));
        expect(spoken()).toBe('editor:changed: $& Steam becomes Water');
        await stage.click(stage.named('editor:reledit'));
        const label = stage.one<HTMLInputElement>('tbody input');
        label.value = 'cools';
        await stage.fire(label, new Event('focusout', {bubbles: true}));
        expect(spoken()).toBe('editor:changed: cools');
        await stage.click(stage.named('editor:deleterelation'));
        expect(spoken()).toBe('editor:deleted: $& Steam cools Water');
        await stage.click(stage.named('editor:renameconcept: Ice'));
        stage.one<HTMLInputElement>('.vimipad-concept-rename').value = 'Frost';
        await stage.key('.vimipad-concept-rename', 'Enter');
        expect(spoken()).toBe('editor:changed: Frost');
        await stage.click(stage.named('editor:deleteconcept: Frost'));
        expect(spoken()).toBe('editor:deleted: Frost');
        expect(server.getState().nodes.map(node => node.label)).toEqual(['Water', '$& Steam', 'Fog']);
    });

    test('a refused edit is not said to be done', async () => {
        await start({initialView: 'list', t: names});
        failing.mod_vimipad_apply_operation = 'locked by the teacher';
        await stage.click(stage.named('editor:deleteconcept: Ice'));
        expect(spoken()).toBe('');
        expect(alert()).toBe('locked by the teacher');
    });

    describe('undo and redo', () => {
        const button = (name: string): HTMLButtonElement => stage.named<HTMLButtonElement>(`editor:${name}`);
        const shown = (): string[] => ['Ice', 'Water'].filter(label =>
            stage.all('.vimipad-canvas-node').some(el => el.textContent?.includes(label)));
        const stored = (): string[] => server.getState().nodes.map(node => node.label).sort();
        /** Delete a concept with its relation: undoing that takes two operations. */
        const deleted = async (): Promise<void> => {
            await start({initialView: 'list', showViewToggle: true, t: names});
            await stage.click(stage.named('editor:deleteconcept: Ice'));
            expect(spoken()).toBe('editor:deleted: Ice');
            await stage.click(stage.all('.vimipad-view-toggle button')[0]);
        };
        /** Let the server refuse an operation after it has done some. */
        const refuseAfter = (done: number): void => {
            const transport = server.transport;
            server.transport = async (method, args) => {
                if (method === 'mod_vimipad_apply_operation' && done-- <= 0) {
                    throw new Error('refused');
                }
                return transport(method, args);
            };
        };

        test('are said when they are done', async () => {
            await deleted();
            await stage.click(button('undo'));
            expect(spoken()).toBe('editor:undo');
            expect(stored()).toEqual(['Ice', 'Water']);
            expect(shown()).toEqual(stored());
            await stage.click(button('redo'));
            expect(spoken()).toBe('editor:redo');
            expect(stored()).toEqual(['Water']);
            expect(shown()).toEqual(stored());
            expect(alert()).toBe('');
        });

        test.each([
            ['undo', 'nothing', 0, ['Water']],
            ['undo', 'a part', 1, ['Ice', 'Water']],
            ['redo', 'nothing', 0, ['Ice', 'Water']],
        ])('%s: a refusal after %s was done is not said to be done', async (name, _what, done, left) => {
            await deleted();
            if (name === 'redo') {
                await stage.click(button('undo'));
            }
            const before = spoken();
            refuseAfter(done);
            await stage.click(button(name));
            expect(spoken()).toBe(before);
            expect(stage.one('[role="alert"]').textContent).toBe('refused');
            expect(sent('get_workspace')).toHaveLength(2);
            expect(stored()).toEqual(left);
            expect(shown()).toEqual(left);
            expect([button('undo').disabled, button('redo').disabled]).toEqual([true, true]);
        });

        test.each(['undo', 'redo'])('%s: a refusal leaves no wrong entry if loading fails as well', async name => {
            await deleted();
            if (name === 'redo') {
                await stage.click(button('undo'));
            }
            refuseAfter(0);
            failing.mod_vimipad_get_workspace = 'offline';
            await stage.click(button(name));
            expect(alert()).toBe('refused');
            expect([button('undo').disabled, button('redo').disabled]).toEqual([true, true]);
        });
    });

    test('the focus comes back to the control after the answer of the server', async () => {
        await start({initialView: 'list', t: names});
        const finish = slow();
        const button = stage.one<HTMLButtonElement>('.vimipad-control:nth-child(1) button');
        await stage.type('#vimipad-node-label', 'Fog');
        button.focus();
        await stage.click(button);
        expect(button.matches(':disabled')).toBe(true);
        lose(button);
        expect(document.activeElement).toBe(document.body);
        await finish();
        expect(document.activeElement).toBe(button);
    });

    test('after renaming with Enter the focus is at the button again', async () => {
        await start({initialView: 'list', t: names});
        const finish = slow();
        await stage.click(stage.named('editor:renameconcept: Ice'));
        stage.one<HTMLInputElement>('.vimipad-concept-rename').value = 'Frost';
        await stage.key('.vimipad-concept-rename', 'Enter');
        expect(stage.named<HTMLButtonElement>('editor:renameconcept: Ice').disabled).toBe(true);
        await finish();
        expect(document.activeElement).toBe(stage.named('editor:renameconcept: Frost'));
    });

    test('after a deletion the focus is at the heading of the list', async () => {
        await start({initialView: 'list', t: names});
        const button = stage.named('editor:deleteconcept: Ice');
        button.focus();
        await stage.click(button);
        expect(button.isConnected).toBe(false);
        expect(document.activeElement).toBe(stage.one('.vimipad-listview-heading'));
    });

    test('the focus stays away or where somebody has moved it', async () => {
        await start({initialView: 'list', t: names});
        const button = stage.one<HTMLButtonElement>('.vimipad-control:nth-child(1) button');
        const outside = document.body.appendChild(document.createElement('button'));
        for (const place of [document.body, outside]) {
            const finish = slow();
            await stage.type('#vimipad-node-label', 'Fog');
            button.focus();
            place === outside ? outside.focus() : button.blur();
            await stage.click(button);
            await finish();
            expect(document.activeElement).toBe(place);
        }
        outside.remove();
    });
});

describe('loading and views', () => {
    test('a failed load says so', async () => {
        failing.mod_vimipad_get_workspace = 'no access';
        await start();
        expect(alert()).toBe('no access');
    });

    test('a read-only map has no controls, but a switch between map and list', async () => {
        await start({showViewToggle: true, embedded: true}, VALUE, true);
        expect(stage.one('.alert-info').textContent).toBe('editor:readonly');
        expect(stage.all('.vimipad-controls-row, .vimipad-journal-control')).toHaveLength(0);
        await stage.click(stage.all('.vimipad-view-toggle button')[1]);
        expect(stage.all('.vimipad-relation-list')).toHaveLength(1);
        expect(stage.one('.vimipad-node-chips').textContent).toBe('WaterIce');
        expect(stage.all('.vimipad-node-chips button')).toHaveLength(0);
        await stage.click(stage.all('.vimipad-view-toggle button')[0]);
        expect(stage.all('svg.vimipad-canvas')).toHaveLength(1);
    });

    test('lock mode binds the teacher to the locks a learner sees', async () => {
        await start({}, {...VALUE, containers: [{...VALUE.containers[0], metadatajson: LOCKED}]});
        await stage.click(stage.named('editor:lockmode'));
        await stage.drag(title, [950, 110], [1000, 130]);
        expect(operations()).toEqual([]);
        await stage.drag(nodeOf('Ice'), [1000, 700], [1050, 700]);
        expect(sent('save_layout').pop()).toMatchObject({enforcelocks: true});
    });
});

describe('collaboration', () => {
    test('changes of others appear, without costing the next edit its revision', async () => {
        extra = {canmanage: true, collab: {pollinterval: 15, pollmin: 15, pollmax: 15, polladaptive: 0,
            leasetimeout: 30, pushenabled: 0, pushendpoint: ''}};
        const at = (revision: number, operationtype: string, payload: object): object =>
            ({revision, operationtype, payloadjson: JSON.stringify(payload), userid: 9});
        replies.mod_vimipad_poll_changes = {
            revision: 8, locked: 0, profile: 'conceptmap', hasmore: false,
            layoutjson: '{"v":1,"pos":{"n":{"x":300,"y":300}},"size":{"n":{"w":90,"h":40}}}',
            operations: [
                at(6, 'node_create', {stableid: 'n', type: 'concept', label: 'Snow'}),
                at(7, 'membership_add', {}),
                at(8, 'relation_create', {stableid: 's', sourceid: 'n', targetid: 'b', type: 'related', metadatajson: LOCKED}),
            ],
            leases: [{targettype: 'node', targetstableid: 'a', userid: 9, timeexpires: 0}],
        };
        await start();
        await stage.wait(60);
        expect(nodeOf('Snow').getAttribute('transform')).toBe('translate(300, 300)');
        expect(stage.all(line)).toHaveLength(2);
        expect(stage.all('.vimipad-lock-badges > *')).toHaveLength(3);
        expect(nodeOf('Water').getAttribute('class')).toContain('locked');
        replies.mod_vimipad_poll_changes = {...replies.mod_vimipad_poll_changes as object, operations: [], locked: 1};
        await stage.wait(60);
        expect(stage.one('.alert-warning').textContent).toContain('editor:locked');
        delete replies.mod_vimipad_poll_changes;
        failing.mod_vimipad_poll_changes = 'connection lost';
        await stage.wait(60);
        expect(alert()).toBe('connection lost');
    });
});

describe('export', () => {
    const choose = async (item: number): Promise<void> => {
        await stage.click(stage.named('editor:export'));
        await stage.click(stage.all('.vimipad-export-item')[item]);
    };

    test('an SVG carries the map, if the server gives it out', async () => {
        const fetching = jest.fn(async () => ({ok: true, text: async () => '{"nodes":[]}'}) as unknown);
        (globalThis as unknown as {fetch: unknown}).fetch = fetching;
        await start();
        await choose(0);
        expect(fetching.mock.calls[0]).toEqual([
            'https://example.test/mod/vimipad/export.php?cmid=7&workspaceid=1&format=json', {credentials: 'same-origin'},
        ]);
        expect(downloads.svg).toHaveBeenLastCalledWith('vimipad-conceptmap.svg', '{"nodes":[]}');
        fetching.mockImplementation(async () => ({ok: false}));
        await choose(0);
        expect(downloads.svg).toHaveBeenLastCalledWith('vimipad-conceptmap.svg', undefined);
        fetching.mockImplementation(async () => { throw new Error('offline'); });
        await choose(0);
        expect(downloads.svg).toHaveBeenLastCalledWith('vimipad-conceptmap.svg', undefined);
        await choose(1);
        await choose(2);
        expect(downloads.png).toHaveBeenCalledWith('vimipad-conceptmap.png');
        expect(downloads.pdf).toHaveBeenCalledWith('vimipad-conceptmap.pdf');
    });

    test('a map without containers is exported as well', async () => {
        extra = {containers: undefined};
        delete (window as unknown as {M?: unknown}).M;
        await start();
        for (const item of [0, 1, 2]) {
            await choose(item);
        }
        expect([downloads.svg, downloads.png, downloads.pdf].map(mock => mock.mock.calls.length)).toEqual([1, 1, 1]);
    });
});

describe('import', () => {
    const input = '.vimipad-hidden-input';
    const offer = async (name: string, text: string | Error): Promise<void> => {
        const file = {name, text: async () => { if (text instanceof Error) { throw text; } return text; }};
        Object.defineProperty(stage.one(input), 'files', {configurable: true, value: [file]});
        await stage.fire(input, new Event('change', {bubbles: true}));
    };

    beforeEach(() => {
        replies.mod_vimipad_import_map = {nodes: 1, relations: 0, revision: 6};
        replies.mod_vimipad_import_map_all_groups = {groups: 3, nodes: 9};
    });

    test('a file is added to the map or replaces it', async () => {
        await start({initialView: 'tools'});
        const click = jest.spyOn(HTMLInputElement.prototype, 'click').mockImplementation(() => undefined);
        await stage.click('.vimipad-tools button');
        expect(click).toHaveBeenCalled();
        click.mockRestore();
        await offer('map.json', '{"nodes":[]}');
        await stage.click('.vimipad-import-replace input');
        await offer('map.xml', '<map/>');
        expect(sent('import_map').map(({json, mode}) => [json, mode])).toEqual([
            ['{"nodes":[]}', 'append'], ['<map/>', 'replace'],
        ]);
        expect(stage.all<HTMLAnchorElement>('.vimipad-tools a').map(a => a.href)).toEqual([
            'https://example.test/mod/vimipad/export.php?cmid=7&workspaceid=1&format=json',
            'https://example.test/mod/vimipad/export.php?cmid=7&workspaceid=1&format=xml',
        ]);
    });

    test('an SVG is read for its map; one without, no file and an unreadable one import nothing', async () => {
        await start({initialView: 'tools'});
        await offer('drawing.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>');
        expect(alert()).toBe('editor:importnovimidata');
        await offer('map.SVG', '<svg xmlns="http://www.w3.org/2000/svg"><metadata id="vimipad-data">{"n":1}</metadata></svg>');
        Object.defineProperty(stage.one(input), 'files', {configurable: true, value: []});
        await stage.fire(input, new Event('change', {bubbles: true}));
        await offer('gone.json', new Error('unreadable'));
        expect(alert()).toBe('unreadable');
        expect(sent('import_map').map(({json}) => json)).toEqual(['{"n":1}']);
    });

    test('all groups: adding goes ahead, replacing asks first', async () => {
        await start({initialView: 'tools', importGroups: 3});
        await stage.click('.vimipad-import-allgroups input');
        await offer('map.json', '{}');
        expect(sent('import_map_all_groups')).toMatchObject([{json: '{}', mode: 'append'}]);
        expect(stage.one('.vimipad-import-done').textContent).toBe('editor:importalldone');
        await stage.click('.vimipad-import-replace input');
        await offer('map.json', '{"n":2}');
        expect(sent('import_map_all_groups')).toHaveLength(1);
        await stage.click('.vimipad-import-confirm .btn-secondary');
        expect(stage.all('.vimipad-import-confirm')).toHaveLength(0);
        await offer('map.json', '{"n":3}');
        failing.mod_vimipad_import_map_all_groups = 'one group is locked';
        await stage.click('.vimipad-import-confirm .btn-danger');
        expect(sent('import_map_all_groups')[1]).toMatchObject({json: '{"n":3}', mode: 'replace'});
        expect(alert()).toBe('one group is locked');
        expect(sent('import_map')).toEqual([]);
    });
});
