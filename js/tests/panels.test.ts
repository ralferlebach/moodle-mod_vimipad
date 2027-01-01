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
 * The small controls around the map: menus, colour field, journal, hints, list.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import React from 'react';
import {ApiClient} from '../src/api/service';
import {ConnectDirectedGlyph, ConnectTargetGlyph, ConnectUndirectedGlyph, StruckIcon} from '../src/canvas/icons';
import {ColorField} from '../src/components/ColorField';
import {ConstraintBanner} from '../src/components/ConstraintBanner';
import {JournalPanel} from '../src/components/JournalPanel';
import {NodeFormatToolbar, STOCKFLOW_PALETTE} from '../src/components/NodeFormatToolbar';
import {RelationListView} from '../src/components/RelationListView';
import {RelationMenu} from '../src/components/RelationMenu';
import {TextEditMenu} from '../src/components/TextEditMenu';
import {EditorState} from '../src/store/reducer';
import {ConstraintStatus} from '../src/types';
import {Stage} from './support/stage';

const t = (key: string): string => key;
let stage: Stage;

beforeEach(() => { stage = new Stage(); });
afterEach(async () => { await stage.close(); });

describe('colour field', () => {
    const show = async (props: Partial<React.ComponentProps<typeof ColorField>> = {}): Promise<jest.Mock> => {
        const onChange = jest.fn();
        await stage.render(React.createElement(ColorField, {
            value: '#dc3545', fallback: '#ffffff', disabled: false, icon: 'x', label: 'fill', onChange, t, ...props,
        }));
        return onChange;
    };
    const button = 'button[aria-label="fill"]';
    const actions = (): HTMLButtonElement[] => stage.all('.vimipad-color-popover button:not(.vimipad-swatch)');

    test('a chosen colour counts only when confirmed', async () => {
        const onChange = await show({value: undefined});
        await stage.click(button);
        expect(stage.one<HTMLInputElement>('input[type="color"]').value).toBe('#ffffff');
        await stage.type('input[type="color"]', '#123456');
        await stage.click(button);
        expect(stage.all('.vimipad-color-popover')).toHaveLength(0);
        await stage.click(button);
        await stage.click('.vimipad-swatch[aria-label="#0d6efd"]');
        await stage.pointer('.vimipad-color-popover', 'pointerdown');
        expect(onChange).not.toHaveBeenCalled();
        const confirm = actions().find(el => el.getAttribute('aria-label') === 'editor:confirm' || el.title === 'editor:confirm');
        await stage.click(confirm as Element);
        expect(onChange.mock.calls).toEqual([['#0d6efd']]);
    });

    test('reset is offered where there is something to go back to', async () => {
        const onReset = jest.fn();
        await show();
        await stage.click(button);
        const without = actions().length;
        await show({onReset});
        expect(actions()).toHaveLength(without + 1);
        for (const label of actions().map(el => el.getAttribute('aria-label'))) {
            if (stage.all('.vimipad-color-popover').length === 0) {
                await stage.click(button);
            }
            await stage.click(`.vimipad-color-popover button[aria-label="${label}"]`);
        }
        expect(onReset).toHaveBeenCalledTimes(1);
    });
});

describe('text menu', () => {
    test('every control changes its own field and keeps the rest, the lock included', async () => {
        const onChangeStyle = jest.fn();
        const metadata = '{"fill":"#d0ebff","locked":true,"locks":{"move":true,"color":true,"text":false}}';
        await stage.render(React.createElement(TextEditMenu, {
            metadatajson: metadata, disabled: false, onChangeStyle, onConfirm: jest.fn(), t,
        }));
        await stage.type('select', 'serif');
        await stage.type('select', '');
        for (const name of ['smaller', 'bigger', 'bold', 'italic', 'underline']) {
            await stage.click(stage.named(`editor:fmt_${name}`));
        }
        for (const name of ['textcolor', 'highlight']) {
            await stage.click(stage.named(`editor:fmt_${name}`));
            await stage.click('.vimipad-swatch[aria-label="#dc3545"]');
            await stage.click('.vimipad-color-popover [aria-label="editor:confirm"]');
        }
        const changes = onChangeStyle.mock.calls.map(([json]) => JSON.parse(json));
        changes.forEach(change => expect(change).toMatchObject(JSON.parse(metadata)));
        expect(changes.map(change => change.text)).toEqual([
            {font: 'serif'}, undefined, {size: expect.any(Number)}, {size: expect.any(Number)},
            {bold: true}, {italic: true}, {underline: true}, {color: '#dc3545'}, {background: '#dc3545'},
        ]);
        expect(changes[2].text.size).toBeLessThan(changes[3].text.size);
    });

    test('what is set shows as pressed, and a second press takes it off', async () => {
        const onChangeStyle = jest.fn();
        await stage.render(React.createElement(TextEditMenu, {
            metadatajson: '{"text":{"bold":true,"italic":true,"underline":true,"font":"mono"}}',
            disabled: false, onChangeStyle, onConfirm: jest.fn(), t,
        }));
        expect(stage.all('[aria-pressed="true"]')).toHaveLength(3);
        await stage.click(stage.named('editor:fmt_bold'));
        expect(JSON.parse(onChangeStyle.mock.calls[0][0]).text).toEqual({font: 'mono', italic: true, underline: true});
    });
});

describe('format dock', () => {
    const show = async (metadatajson: string, over: object = {}): Promise<jest.Mock> => {
        const onChangeStyle = jest.fn();
        await stage.render(React.createElement(NodeFormatToolbar, {
            target: {metadatajson}, profile: 'conceptmap', disabled: false, onChangeStyle, onDelete: jest.fn(), t, ...over,
        }));
        return onChangeStyle;
    };

    test('a colour leaves the template lock in place; back to default takes only what is not locked', async () => {
        const onChangeStyle = await show(
            '{"shape":"ellipse","fill":"#d0ebff","text":{"bold":true},"locked":true,"locks":{"move":true,"color":false,"text":true}}',
        );
        await stage.click(stage.named('editor:fmt_fill'));
        await stage.click('.vimipad-swatch[aria-label="#dc3545"]');
        await stage.click('.vimipad-color-popover [aria-label="editor:confirm"]');
        const lock = {locked: true, locks: {move: true, color: false, text: true}};
        expect(JSON.parse(onChangeStyle.mock.calls[0][0])).toEqual({
            shape: 'ellipse', fill: '#dc3545', text: {bold: true}, ...lock,
        });
        await stage.click(stage.named('editor:fmt_fill'));
        const reset = stage.all('.vimipad-color-popover button:not(.vimipad-swatch)')
            .find(el => !['editor:confirm', 'editor:cancel'].includes(el.getAttribute('aria-label') ?? ''));
        await stage.click(reset as Element);
        expect(JSON.parse(onChangeStyle.mock.calls[1][0])).toEqual({shape: 'ellipse', text: {bold: true}, ...lock});
    });

    test('a system dynamics map offers roles, not shapes', async () => {
        const onChangeStyle = await show('{"shape":"stock","systemtype":"stock"}', {profile: 'stockflow'});
        await stage.click(stage.named('editor:fmt_text'));
        await stage.click(stage.named('editor:fmt_shape'));
        expect(stage.named('editor:sys_stock').getAttribute('aria-pressed')).toBe('true');
        expect(stage.all('.vimipad-node-dock-panel button')).toHaveLength(STOCKFLOW_PALETTE.length);
        await stage.click(stage.named('editor:sys_sink'));
        expect(JSON.parse(onChangeStyle.mock.calls[0][0])).toEqual({shape: 'cloudsink', systemtype: 'sink'});
        await stage.click(stage.named('editor:fmt_shape'));
        expect(stage.all('.vimipad-node-dock-panel')).toHaveLength(0);
    });

    test('a relation gets neither shape nor fill, a locked label no text button', async () => {
        await show('{"locked":true,"locks":{"move":false,"color":false,"text":true}}', {
            kind: 'relation', lockGroups: ['move', 'text'], onToggleLockGroup: jest.fn(), defaultPanel: 'lock',
        });
        expect(stage.all('.vimipad-node-dock-row button').map(el => el.getAttribute('aria-label')))
            .toEqual(['editor:fmt_delete', 'editor:templatelocks']);
        expect(stage.all('.vimipad-lock-submenu button')).toHaveLength(2);
    });

    test('a relation of an unknown type still has its place in the picker', async () => {
        const onChangeType = jest.fn();
        await stage.render(React.createElement(RelationMenu, {
            stableid: 'r', direction: 0, disabled: false, canLock: false, relationTypes: ['custom'],
            onEditText: jest.fn(), onChangeType, t,
        }));
        await stage.click(stage.named('editor:reltype_custom'));
        expect(onChangeType).toHaveBeenCalledWith('r', 'custom');
        expect(stage.one('[aria-label="editor:reltype_custom"] span').style.background.toLowerCase()).toBe('currentcolor');
    });
});

describe('journal field', () => {
    const calls: unknown[][] = [];
    const show = (reply: () => Promise<unknown>, over: object = {}, readonly = false): Promise<void> => {
        calls.length = 0;
        const api = new ApiClient(async (_method, args) => { calls.push([args.entrytext, args.private]); return reply(); }, 1, readonly);
        return stage.render(React.createElement(JournalPanel, {api, workspaceid: 2, allowPrivate: true, revision: 4, t, ...over}));
    };

    test('saves a trimmed entry, private if asked, and says so until the next word', async () => {
        await show(async () => ({id: 1}));
        await stage.type('textarea', '  Snow is ice.  ');
        await stage.click('input[type="checkbox"]');
        await stage.click('.vimipad-journal-save');
        expect(calls).toEqual([['Snow is ice.', 1]]);
        expect(stage.one<HTMLTextAreaElement>('textarea').value).toBe('');
        expect(stage.all('.vimipad-journal-saved')).toHaveLength(1);
        await stage.type('textarea', ' ');
        expect(stage.all('.vimipad-journal-saved')).toHaveLength(0);
        expect(stage.one<HTMLButtonElement>('.vimipad-journal-save').disabled).toBe(true);
    });

    test('a failure keeps the text', async () => {
        await show(async () => { throw new Error('offline'); }, {allowPrivate: false});
        expect(stage.all('input[type="checkbox"]')).toHaveLength(0);
        await stage.type('textarea', 'Snow');
        await stage.click('.vimipad-journal-save');
        expect(calls).toEqual([['Snow', 0]]);
        expect(stage.one('.alert-danger').textContent).toBe('offline');
        expect(stage.one<HTMLTextAreaElement>('textarea').value).toBe('Snow');
    });

    test('is absent without a map and in a read-only view', async () => {
        await show(async () => ({}), {workspaceid: 0});
        expect(stage.host.innerHTML).toBe('');
        await show(async () => ({}), {}, true);
        expect(stage.host.innerHTML).toBe('');
    });
});

test('hints appear only while something is missing', async () => {
    const status = (over: Partial<ConstraintStatus>): ConstraintStatus => ({
        configured: true, satisfied: false, messages: ['Add "Ice".'], requiredmissing: ['Ice'],
        forbiddenpresent: [], typeviolations: [], ...over,
    });
    await stage.render(React.createElement(ConstraintBanner, {status: status({}), t}));
    expect(stage.host.textContent).toContain('Add "Ice".');
    for (const none of [null, status({configured: false})]) {
        await stage.render(React.createElement(ConstraintBanner, {status: none, t}));
        expect(stage.host.textContent).not.toContain('Add');
    }
});

test('glyphs take their size', async () => {
    await stage.render(React.createElement('div', null,
        React.createElement(ConnectDirectedGlyph), React.createElement(ConnectUndirectedGlyph, {size: 30}),
        React.createElement(ConnectTargetGlyph), React.createElement(StruckIcon, {name: 'fa-x'})));
    expect(stage.all('svg[width]').map(el => el.getAttribute('width')).slice(0, 3)).toEqual(['20', '30', '20']);
});

describe('list of relations', () => {
    const state = (relations: object[]): EditorState => ({
        workspaceid: 1, revision: 1, locked: 0, profile: 'conceptmap', layoutjson: '',
        nodes: [
            {stableid: 'a', type: 'concept', label: 'Water', metadatajson: '{"systemtype":"stock"}'},
            {stableid: 'b', type: 'concept', label: 'Ice'}, {stableid: 'd', type: 'concept', label: 'Steam'},
        ],
        relations,
    } as EditorState);
    const relation = {stableid: 'r', sourceid: 'a', targetid: 'b', type: 'related', label: '', direction: 1};
    let calls: Record<string, jest.Mock>;
    const show = (relations: object[], over: object = {}): Promise<void> => {
        calls = {onDeleteRelation: jest.fn(), onRetarget: jest.fn(), onRenameRelation: jest.fn(), onChangeType: jest.fn()};
        return stage.render(React.createElement(RelationListView, {
            state: state(relations), disabled: false, enforced: true, t, ...calls, ...over,
        } as unknown as React.ComponentProps<typeof RelationListView>));
    };
    /** A drag event with a data store, which jsdom lacks. */
    const dragged = (type: string, data: Record<string, string>): [Event, Record<string, unknown>] => [
        new Event(type, {bubbles: true, cancelable: true}),
        {dataTransfer: {
            types: Object.keys(data), getData: (mime: string) => data[mime] ?? '',
            setData: (mime: string, value: string) => { data[mime] = value; },
        }},
    ];

    test('an empty map says so, and concepts are listed before they are connected', async () => {
        await show([], {state: {...state([]), nodes: []}});
        expect(stage.host.textContent).toBe('editor:norelations');
        await show([]);
        expect(stage.all('.vimipad-node-chips li').map(el => el.textContent)).toEqual(['[Stock] Water', 'Ice', 'Steam']);
        expect(stage.host.textContent).toContain('editor:norelations');
        expect(stage.all('table')).toHaveLength(0);
    });

    describe('concepts', () => {
        const name = (key: string): string => `${key}: {$a}`;
        const rename = 'editor:renameconcept: Ice';
        let onRenameNode: jest.Mock;
        let onDeleteNode: jest.Mock;
        const list = (over: object = {}, lock?: string): Promise<void> => {
            const map = state([]);
            map.nodes = map.nodes.map(node => node.label === 'Ice' && lock ? {...node, metadatajson: lock} : node);
            return show([], {state: map, onRenameNode, onDeleteNode, t: name, ...over});
        };
        const field = (): HTMLInputElement => stage.one<HTMLInputElement>('.vimipad-concept-rename');
        beforeEach(() => {
            onRenameNode = jest.fn();
            onDeleteNode = jest.fn();
        });

        test('are only shown without the right to change them', async () => {
            await list({onRenameNode: undefined, onDeleteNode: undefined});
            expect(stage.all('.vimipad-node-chips button')).toHaveLength(0);
        });

        test('are renamed with the keyboard, and the focus returns to the button', async () => {
            await list();
            await stage.click(stage.named(rename));
            expect(document.activeElement).toBe(field());
            expect(field().getAttribute('aria-label')).toBe(rename);
            field().value = ' Frost ';
            expect((await stage.key(field(), 'x')).defaultPrevented).toBe(false);
            expect((await stage.key(field(), 'Enter')).defaultPrevented).toBe(true);
            expect(onRenameNode.mock.calls).toEqual([['b', ' Frost ']]);
            expect(document.activeElement).toBe(stage.named(rename));
            await stage.click(stage.named(rename));
            field().value = 'Snow';
            await stage.key(field(), 'Escape');
            expect(document.activeElement).toBe(stage.named(rename));
            expect(onRenameNode).toHaveBeenCalledTimes(1);
        });

        test('keep a new name when the field is left, but no empty or equal one', async () => {
            await list();
            for (const value of ['', 'Ice', 'Hail']) {
                await stage.click(stage.named(rename));
                field().value = value;
                await stage.fire(field(), new Event('focusout', {bubbles: true}));
                expect(stage.all('.vimipad-concept-rename')).toHaveLength(0);
            }
            expect(onRenameNode.mock.calls).toEqual([['b', 'Hail']]);
        });

        test('are deleted', async () => {
            await list();
            await stage.click(stage.named('editor:deleteconcept: Ice'));
            expect(onDeleteNode.mock.calls).toEqual([['b']]);
        });

        test.each([
            ['text', '{"locked":true,"locks":{"move":false,"color":false,"text":true}}', [true, true]],
            ['place', '{"locked":true,"locks":{"move":true,"color":false,"text":false}}', [false, true]],
        ])('with a lock on the %s keep what is locked', async (_what, lock, off) => {
            const buttons = (): boolean[] => ['editor:renameconcept: Ice', 'editor:deleteconcept: Ice']
                .map(label => stage.named<HTMLButtonElement>(label).disabled);
            await list({}, lock);
            expect(buttons()).toEqual(off);
            await list({enforced: false}, lock);
            expect(buttons()).toEqual([false, false]);
        });

        test('close the field when a lock arrives', async () => {
            await list();
            await stage.click(stage.named(rename));
            await list({}, '{"locked":true,"locks":{"move":true,"color":true,"text":true}}');
            expect(stage.all('.vimipad-concept-rename')).toHaveLength(0);
        });
    });

    test('a concept dragged onto an end becomes that end, also in the return row', async () => {
        await show([{...relation, direction: 2}]);
        const data: Record<string, string> = {};
        expect(stage.one('.vimipad-node-chips li').textContent).toBe('[Stock] Water');
        await stage.fire(stage.all('.vimipad-node-chips li')[2], ...dragged('dragstart', data));
        const cells = stage.all('tbody td').filter(el => ['Water', 'Ice'].includes(el.textContent ?? ''));
        expect(cells.map(el => el.textContent)).toEqual(['Water', 'Ice', 'Ice', 'Water']);
        for (const cell of cells) {
            const over = await stage.fire(cell, ...dragged('dragover', data));
            expect(over.defaultPrevented).toBe(true);
            await stage.fire(cell, ...dragged('drop', data));
        }
        expect(calls.onRetarget.mock.calls).toEqual([
            ['r', {sourceid: 'd'}], ['r', {targetid: 'd'}], ['r', {targetid: 'd'}], ['r', {sourceid: 'd'}],
        ]);
        const foreign = await stage.fire(cells[0], ...dragged('dragover', {'text/plain': 'x'}));
        expect(foreign.defaultPrevented).toBe(false);
        await stage.fire(cells[0], ...dragged('drop', {'text/plain': 'x'}));
        expect(calls.onRetarget).toHaveBeenCalledTimes(4);
    });

    test('a row is edited in place', async () => {
        await show([relation], {relationTypes: ['link', 'support', 'attack']});
        await stage.type('.vimipad-reltype-select', 'attack');
        expect(calls.onChangeType).toHaveBeenCalledWith('r', 'attack');
        await stage.click(stage.named('editor:reledit'));
        const input = stage.one<HTMLInputElement>('tbody input');
        await stage.fire(input, new Event('focusout', {bubbles: true}));
        input.value = 'becomes';
        await stage.fire(input, new Event('focusout', {bubbles: true}));
        expect(calls.onRenameRelation.mock.calls).toEqual([['r', 'becomes']]);
        await stage.click(stage.named('editor:confirm'));
        expect(stage.all('tbody input')).toHaveLength(0);
        await stage.click(stage.named('editor:deleterelation'));
        expect(calls.onDeleteRelation).toHaveBeenCalledWith('r');
    });

    test('a lock set while a row is open closes its fields', async () => {
        await show([{...relation, type: 'support'}], {relationTypes: ['support']});
        await stage.click(stage.named('editor:reledit'));
        await show([{...relation, metadatajson: '{"locked":true}'}], {relationTypes: ['support']});
        const fields = stage.all<HTMLInputElement>('tbody select, tbody input');
        expect(fields.map(el => el.disabled)).toEqual([true, true, true, true]);
        const input = stage.one<HTMLInputElement>('tbody input');
        input.value = 'forced';
        await stage.fire(input, new Event('focusout', {bubbles: true}));
        expect(calls.onRenameRelation).not.toHaveBeenCalled();
    });
});
