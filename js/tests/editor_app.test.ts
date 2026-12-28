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
import {WorkspaceState} from '../src/types';
import {createValueTransport, ValueTransportHandle} from '../src/value_transport';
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

describe('places and sizes', () => {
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

    test('a failed save is reported, for a move, a resize, a copy, a tidy-up and an undo', async () => {
        await start();
        await stage.drag(nodeOf('Ice'), [1000, 700], [1050, 700]);
        failing.mod_vimipad_save_layout = 'no room';
        await stage.drag(nodeOf('Water'), [600, 400], [700, 450]);
        expect(alert()).toBe('no room');
        await stage.pointer(stage.all('.vimipad-canvas-node-selected rect[fill="transparent"]')[3], 'pointerdown', 760, 480);
        await stage.pointer('svg.vimipad-canvas', 'pointerup', 800, 500);
        expect(alert()).toBe('no room');
        await stage.click(stage.named('editor:fmt_duplicate', dock));
        expect(alert()).toBe('no room');
        await stage.click(stage.named('editor:undo'));
        expect(sent('get_workspace')).toHaveLength(2);
        await stage.click(stage.named('editor:rearrange'));
        expect(sent('get_workspace')).toHaveLength(3);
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
        expect(layout.pos[copies[0].stableid]).toEqual({x: 640, y: 440});
        expect(layout.size[copies[0].stableid]).toEqual({w: 120, h: 60});
        failing.mod_vimipad_apply_operation = 'full';
        await select(nodeOf('Water'), 600, 400);
        await stage.click(stage.named('editor:fmt_duplicate', dock));
        expect(server.getState().nodes).toHaveLength(4);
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

    test('tidying up saves places, fits the boxes that are not locked, and can be undone', async () => {
        const containers = [
            {stableid: 'c', type: 'group', label: 'Small', geometryjson: '{"x":550,"y":370,"w":90,"h":60}', metadatajson: ''},
            {stableid: 'd', type: 'group', label: 'Fixed', geometryjson: '{"x":900,"y":600,"w":300,"h":200}', metadatajson: LOCKED},
        ];
        const value = {...VALUE, containers, nodes: [...VALUE.nodes, {stableid: 'e', type: 'concept', label: 'Fog', metadatajson: LOCKED}],
            layoutjson: '{"v":1,"pos":{"a":{"x":600,"y":400},"b":{"x":1000,"y":700},"e":{"x":620,"y":410}},"size":{}}'};
        extra = {canmanage: false};
        await start({arrangeIterations: 40}, value);
        const before = content();
        await stage.click(stage.named('editor:rearrange'));
        const changed = operations();
        expect(changed.length).toBeGreaterThan(0);
        expect(new Set(changed.map(([, payload]) => payload.stableid))).toEqual(new Set(['c']));
        const layout = JSON.parse(server.getState().layoutjson).pos;
        expect(layout.b).toMatchObject({x: 1000, y: 700});
        expect(layout.e).toMatchObject({x: 620, y: 410});
        await stage.click(stage.named('editor:undo'));
        expect(JSON.parse(content())[2]).toEqual(JSON.parse(before)[2]);
        await stage.click(stage.named('editor:redo'));
        expect(server.getState().containers?.[0].geometryjson).toBe(changed[changed.length - 1][1].geometryjson);
    });

    test('a second press while tidying up is ignored', async () => {
        await start();
        const button = stage.named<HTMLButtonElement>('editor:rearrange');
        await act(async () => {
            button.click();
            button.click();
        });
        expect(sent('save_layout')).toHaveLength(1);
    });

    test('tidying up a fishbone keeps what is pinned', async () => {
        const nodes = ['effect', 'people', 'method'].map(id => ({
            stableid: id, type: 'concept', label: id, metadatajson: id === 'people' ? LOCKED : '',
        }));
        const relations = ['people', 'method'].map(id => ({
            stableid: `r${id}`, sourceid: id, targetid: 'effect', type: 'related', label: '', direction: 1,
        }));
        extra = {canmanage: false, containers: undefined};
        await start({}, {profile: 'fishbone', revision: 1, nodes, relations, containers: [],
            layoutjson: '{"v":1,"pos":{"people":{"x":300,"y":333}},"size":{}}'});
        await stage.click(stage.named('editor:rearrange'));
        const layout = JSON.parse(server.getState().layoutjson).pos;
        expect(layout.people).toMatchObject({x: 300, y: 333});
        expect(layout.effect.x).toBeGreaterThan(layout.method.x);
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
