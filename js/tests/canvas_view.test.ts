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
 * The canvas as a user handles it: select, drag, resize, connect, rename,
 * delete, draw containers, pan and zoom - and what must not happen when a
 * template lock, a collaborator or a read-only view stands in the way.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import React from 'react';
import {forms} from './support/reference';
import {CanvasView} from '../src/components/CanvasView';
import {EditorState} from '../src/store/reducer';
import {Stage, installBrowser} from './support/stage';

type Props = React.ComponentProps<typeof CanvasView>;

const MOVE_LOCK = '{"locked":true,"locks":{"move":true}}';

const map = (over: Partial<EditorState> = {}): EditorState => ({
    workspaceid: 1, revision: 1, locked: 0, profile: 'conceptmap', layoutjson: '', canmanage: true,
    nodes: [
        {stableid: 'a', type: 'concept', label: 'Water', metadatajson: ''},
        {stableid: 'b', type: 'concept', label: 'Ice', metadatajson: ''},
    ],
    relations: [{stableid: 'r', sourceid: 'a', targetid: 'b', type: 'related', label: 'freezes to', direction: 1}],
    containers: [{
        stableid: 'c', type: 'group', label: 'Phases', geometryjson: '{"x":900,"y":100,"w":300,"h":200}', metadatajson: '',
    }],
    ...over,
});

const layout = {a: {x: 600, y: 400}, b: {x: 1000, y: 700}};
const sizes = {a: {w: 120, h: 60}, b: {w: 120, h: 60}};

let stage: Stage;
let calls: Record<string, jest.Mock>;

const props = (over: Partial<Props> = {}): Props => ({
    state: map(), layout, sizes, profile: 'conceptmap', disabled: false, t: (key: string) => key,
    canManage: true, canLock: true, ...calls, ...over,
} as unknown as Props);

const show = (over: Partial<Props> = {}): Promise<void> => stage.render(React.createElement(CanvasView, props(over)));
const node = (label: string): Element => {
    const found = stage.all<SVGGElement>('.vimipad-canvas-node').find(el => el.textContent?.includes(label));
    if (!found) {
        throw new Error(`no node ${label}`);
    }
    return found;
};
const canvas = 'svg.vimipad-canvas';
const line = '.vimipad-canvas-relation [stroke="transparent"]';
const background = '.vimipad-canvas-ground';
const dock = '.vimipad-node-dock';
const viewbox = (): number[] => (stage.one(canvas).getAttribute('viewBox') ?? '').split(' ').map(Number);

beforeEach(() => {
    installBrowser();
    stage = new Stage();
    calls = Object.fromEntries([
        'onNodeMoved', 'onNodeResized', 'onDeleteNode', 'onDeleteRelation', 'onRenameNode', 'onRenameRelation',
        'onSelectionChange', 'onChangeStyle', 'onDuplicateNode', 'onCreateRelation', 'onChangeDirection',
        'onChangeRelationType', 'onUndo', 'onRedo', 'onTidy', 'onExportSvg', 'onExportPng', 'onExportPdf',
        'onCreateContainer', 'onDeleteContainer', 'onFinishDrawContainer', 'onUpdateContainer',
        'onUpdateContainerStyle', 'onRenameContainer', 'onToggleDrawContainer', 'onToggleLockMode',
        'onSetElementLock',
    ].map(name => [name, jest.fn()]));
    calls.beginEdit = jest.fn(async () => true);
    calls.endEdit = jest.fn(async () => undefined);
});

afterEach(async () => {
    await stage.close();
    jest.restoreAllMocks();
});

describe('nodes', () => {
    test('a drag takes the lease, moves the node and gives the lease back', async () => {
        await show();
        await stage.drag(node('Water'), [600, 400], [700, 450]);
        expect(calls.onNodeMoved).toHaveBeenCalledTimes(1);
        expect(calls.onNodeMoved).toHaveBeenCalledWith('a', {x: 700, y: 450});
        expect(calls.beginEdit).toHaveBeenCalledWith('node', 'a');
        expect(calls.endEdit).toHaveBeenCalledWith('node', 'a');
    });

    test('a click selects without moving', async () => {
        await show();
        await stage.pointer(node('Water'), 'pointerdown', 600, 400);
        await stage.pointer(node('Water'), 'pointerup', 600, 400);
        expect(calls.onNodeMoved).not.toHaveBeenCalled();
        expect(calls.onSelectionChange).toHaveBeenLastCalledWith({kind: 'node', id: 'a'});
        expect(node('Water').getAttribute('class')).toContain('selected');
    });

    test('a refused lease drops the drag', async () => {
        calls.beginEdit = jest.fn(async () => false);
        await show();
        await stage.drag(node('Water'), [600, 400], [700, 450]);
        expect(calls.onNodeMoved).not.toHaveBeenCalled();
    });

    test.each(['pointercancel', 'lostpointercapture'])('%s ends a drag without a move', async type => {
        await show();
        await stage.drag(node('Water'), [600, 400], [700, 450], type);
        await stage.pointer(canvas, 'pointermove', 900, 900);
        await stage.pointer(canvas, 'pointerup', 900, 900);
        expect(calls.onNodeMoved).not.toHaveBeenCalled();
        expect(calls.endEdit).toHaveBeenCalledWith('node', 'a');
    });

    test('Escape takes a drag and a resize back', async () => {
        await show();
        await stage.pointer(node('Water'), 'pointerdown', 600, 400);
        await stage.pointer(canvas, 'pointermove', 700, 450);
        await stage.key(document, 'x');
        await stage.key(document, 'Escape');
        await stage.pointer(canvas, 'pointerup', 700, 450);
        expect(calls.onNodeMoved).not.toHaveBeenCalled();

        await stage.pointer(stage.all('.vimipad-canvas-node-selected rect[fill="transparent"]')[0], 'pointerdown', 540, 370);
        await stage.key(document, 'Escape');
        await stage.pointer(canvas, 'pointerup', 500, 300);
        expect(calls.onNodeResized).not.toHaveBeenCalled();
        expect(calls.endEdit).toHaveBeenCalledTimes(2);
    });

    test('works without collaboration: no lease to take or to return', async () => {
        delete calls.beginEdit;
        delete calls.endEdit;
        await show();
        await stage.drag(node('Water'), [600, 400], [650, 420]);
        expect(calls.onNodeMoved).toHaveBeenCalledWith('a', {x: 650, y: 420});
        const handle = (): Element => stage.all('.vimipad-canvas-node-selected rect[fill="transparent"]')[3];
        await stage.pointer(handle(), 'pointerdown', 660, 430);
        await stage.pointer(canvas, 'pointermove', 700, 460);
        await stage.pointer(canvas, 'pointerup', 700, 460);
        expect(calls.onNodeResized).toHaveBeenCalledWith('a', {w: 200, h: 120});
        await stage.pointer(handle(), 'pointerdown', 660, 430);
        await stage.pointer(canvas, 'pointercancel');
        await stage.pointer(handle(), 'pointerdown', 660, 430);
        await stage.key(document, 'Escape');
        await stage.drag(node('Water'), [600, 400], [650, 420], 'pointercancel');
        await stage.pointer(node('Ice'), 'pointerdown', 1000, 700);
        await stage.key(document, 'Escape');
        expect(calls.onNodeResized).toHaveBeenCalledTimes(1);
        expect(calls.onNodeMoved).toHaveBeenCalledTimes(1);
    });

    test('a corner handle resizes about the centre', async () => {
        await show();
        await stage.pointer(node('Water'), 'pointerover', 600, 400);
        await stage.pointer(stage.all('.vimipad-canvas-node rect[fill="transparent"]')[3], 'pointerdown', 660, 430);
        await stage.pointer(canvas, 'pointermove', 750, 500);
        await stage.pointer(canvas, 'pointerup', 750, 500);
        expect(calls.onNodeResized).toHaveBeenCalledWith('a', {w: 300, h: 200});
        expect(calls.endEdit).toHaveBeenCalledWith('node', 'a');
    });

    test('a refused lease or a lost pointer ends a resize without a change', async () => {
        calls.beginEdit = jest.fn(async () => false);
        await show();
        await stage.pointer(node('Water'), 'pointerdown', 600, 400);
        await stage.pointer(canvas, 'pointerup', 600, 400);
        const handle = (): Element => stage.all('.vimipad-canvas-node-selected rect[fill="transparent"]')[0];
        await stage.drag(handle(), [540, 370], [400, 300]);
        calls.beginEdit = jest.fn(async () => true);
        await show();
        await stage.drag(handle(), [540, 370], [400, 300], 'pointercancel');
        expect(calls.onNodeResized).not.toHaveBeenCalled();
    });

    test('the pointer leaving a node hides its affordances', async () => {
        await show();
        await stage.pointer(node('Water'), 'pointerover', 600, 400);
        expect(stage.all('.vimipad-canvas-connector')).toHaveLength(4);
        await stage.pointer(node('Water'), 'pointerout', 0, 0, 1, {relatedTarget: document.body});
        expect(stage.all('.vimipad-canvas-connector')).toHaveLength(0);
    });

    test('a dock is dragged onto another node to connect them, not onto itself or into nothing', async () => {
        await show();
        for (const target of [[1000, 700], [600, 400], [100, 100]] as [number, number][]) {
            await stage.pointer(node('Water'), 'pointerover', 600, 400);
            await stage.pointer(stage.one('.vimipad-canvas-connector'), 'pointerdown', 600, 370);
            await stage.pointer(canvas, 'pointermove', ...target);
            expect(stage.all('.vimipad-canvas-connectline')).toHaveLength(1);
            await stage.pointer(canvas, 'pointerup', ...target);
            expect(stage.all('.vimipad-canvas-connectline')).toHaveLength(0);
        }
        expect(calls.onCreateRelation.mock.calls).toEqual([['a', 'b']]);
    });

    test('a double click edits the label; a click outside commits it', async () => {
        await show();
        await stage.pointer(node('Water'), 'pointerdown', 600, 400);
        await stage.pointer(node('Water'), 'pointerup', 600, 400);
        await stage.pointer(node('Water'), 'pointerdown', 600, 400);
        const field = stage.one('.vimipad-canvas-edit');
        expect(field.textContent).toBe('Water');
        field.innerHTML = 'Liquid<div>water</div>';
        await stage.fire(field, new Event('input', {bubbles: true}));
        await stage.fire(field, new Event('focusout', {bubbles: true}));
        await stage.key(field, 'a');
        await stage.pointer(field, 'pointerdown', 600, 400);
        expect(calls.onRenameNode).not.toHaveBeenCalled();
        await stage.pointer(background, 'pointerdown', 100, 100);
        expect(calls.onRenameNode).toHaveBeenCalledWith('a', 'Liquid\nwater');
        expect(stage.all('.vimipad-canvas-edit')).toHaveLength(0);
    });

    test('Escape leaves the label as it was', async () => {
        await show();
        await stage.pointer(node('Water'), 'pointerdown', 600, 400);
        await stage.pointer(node('Water'), 'pointerdown', 600, 400);
        await stage.key('.vimipad-canvas-edit', 'Escape');
        expect(stage.all('.vimipad-canvas-edit')).toHaveLength(0);
        expect(calls.onRenameNode).not.toHaveBeenCalled();
    });

    test('Delete removes the selection, Escape clears it, other keys do nothing', async () => {
        await show();
        await stage.key(canvas, 'Delete');
        await stage.pointer(node('Water'), 'pointerdown', 600, 400);
        await stage.pointer(canvas, 'pointerup', 600, 400);
        await stage.key(canvas, 'x');
        await stage.key(canvas, 'Escape');
        await stage.key(canvas, 'Delete');
        expect(calls.onDeleteNode).not.toHaveBeenCalled();
        await stage.pointer(node('Ice'), 'pointerdown', 1000, 700);
        await stage.key(canvas, 'Backspace');
        expect(calls.onDeleteNode).toHaveBeenCalledWith('b');
    });

    test('the dock of a node styles, duplicates, edits, locks and deletes it', async () => {
        await show();
        await stage.pointer(node('Water'), 'pointerdown', 600, 400);
        await stage.pointer(canvas, 'pointerup', 600, 400);
        await stage.click(stage.named('editor:fmt_shape', dock));
        await stage.click(stage.named('editor:fmt_ellipse', dock));
        expect(JSON.parse(calls.onChangeStyle.mock.calls[0][1])).toMatchObject({shape: 'ellipse'});
        await stage.click(stage.named('editor:fmt_duplicate', dock));
        expect(calls.onDuplicateNode).toHaveBeenCalledWith('a');
        await stage.click(stage.named('editor:templatelocks', dock));
        await stage.click(stage.all('.vimipad-lock-submenu button')[0]);
        expect(calls.onSetElementLock.mock.calls[0].slice(0, 2)).toEqual(['node', 'a']);
        await stage.click(stage.named('editor:fmt_delete', dock));
        expect(calls.onDeleteNode).toHaveBeenCalledWith('a');
        await stage.click(stage.named('editor:fmt_text', dock));
        await stage.click(stage.named('editor:fmt_bold', '.vimipad-text-menu'));
        expect(JSON.parse(calls.onChangeStyle.mock.calls[1][1])).toMatchObject({text: {bold: true}});
        await stage.click(stage.named('editor:confirm', '.vimipad-text-menu'));
        expect(calls.onRenameNode).toHaveBeenCalledWith('a', 'Water');
    });

    test('a node without a stored place or size still has both', async () => {
        await show({layout: {}, sizes: {}});
        expect(node('Water').getAttribute('transform')).toBe('translate(1200, 800)');
    });
});

describe('what stands in the way of an edit', () => {
    test('a collaborator holding the node', async () => {
        await show({isLockedByOther: (type: string, id: string) => type === 'node' && id === 'a'});
        expect(node('Water').getAttribute('class')).toContain('locked');
        expect(node('Water').textContent).toContain('editor:beingedited');
        await stage.drag(node('Water'), [600, 400], [700, 450]);
        expect(calls.onNodeMoved).not.toHaveBeenCalled();
        expect(stage.all(dock)).toHaveLength(0);
    });

    test('a template lock, for everybody it binds', async () => {
        const state = map({
            nodes: [{stableid: 'a', type: 'concept', label: 'Water', metadatajson: MOVE_LOCK}],
            relations: [], containers: [],
        });
        await show({state, canManage: false});
        await stage.drag(node('Water'), [600, 400], [700, 450]);
        await show({state, lockMode: true});
        await stage.drag(node('Water'), [600, 400], [700, 450]);
        expect(calls.onNodeMoved).not.toHaveBeenCalled();
        expect(stage.all('.vimipad-lock-badges > *')).toHaveLength(1);
        await show({state});
        await stage.pointer(document.body, 'pointerdown');
        await stage.wait(360);
        await stage.drag(node('Water'), [600, 400], [700, 450]);
        expect(calls.onNodeMoved).toHaveBeenCalledTimes(1);
    });

    test('a read-only view: selecting works, changing does not', async () => {
        await show({disabled: true});
        await stage.drag(node('Water'), [600, 400], [700, 450]);
        await stage.pointer(node('Water'), 'pointerdown', 600, 400);
        await stage.key(canvas, 'Delete');
        await stage.fire('.vimipad-canvas-label', new MouseEvent('dblclick', {bubbles: true}));
        await stage.fire('.vimipad-container-title', new MouseEvent('dblclick', {bubbles: true}));
        await stage.drag('.vimipad-container-title', [950, 110], [1000, 150]);
        expect(calls.onSelectionChange).toHaveBeenCalledWith({kind: 'node', id: 'a'});
        ['onNodeMoved', 'onDeleteNode', 'onRenameRelation', 'onUpdateContainer', 'onRenameContainer', 'beginEdit']
            .forEach(name => expect(calls[name]).not.toHaveBeenCalled());
        expect(stage.all(dock)).toHaveLength(0);
        expect(stage.all('input')).toHaveLength(0);
    });

    test('a view without handlers offers nothing it cannot do', async () => {
        calls = {onNodeMoved: jest.fn()};
        await show({canManage: false, canLock: false});
        await stage.pointer(node('Water'), 'pointerdown', 600, 400);
        await stage.pointer(canvas, 'pointerup', 600, 400);
        expect(stage.all(dock)).toHaveLength(0);
        await stage.key(canvas, 'Delete');
        expect(stage.all('[aria-label="editor:tidy"]')).toHaveLength(0);
        await stage.pointer(line, 'pointerdown');
        await stage.key(canvas, 'Delete');
        await stage.pointer(line, 'pointerdown');
        await stage.click(stage.named('editor:fmt_text', dock));
        await stage.pointer(document.body, 'pointerdown');
        await stage.pointer('.vimipad-container-title', 'pointerdown', 950, 110);
        await stage.pointer('.vimipad-container-title', 'pointermove', 990, 150);
        await stage.pointer('.vimipad-container-title', 'pointerup', 990, 150);
        await stage.click(stage.named('editor:export'));
        for (const item of ['SVG', 'PNG', 'PDF']) {
            await stage.click(stage.all('.vimipad-export-item').find(el => el.textContent === item) as Element);
            await stage.click(stage.named('editor:export'));
        }
        expect(stage.all(dock)).toHaveLength(0);
    });
});

describe('relations', () => {
    test('select, turn, retype, lock and delete through the dock', async () => {
        await show({formconfig: {relationtypes: ['link', 'support', 'attack']} as Props['formconfig']});
        await stage.pointer(line, 'pointerdown', 800, 550);
        expect(calls.onSelectionChange).toHaveBeenLastCalledWith({kind: 'relation', id: 'r'});
        await stage.click(stage.named('editor:dir_both', dock));
        expect(calls.onChangeDirection).toHaveBeenCalledWith('r', 2);
        await stage.click(stage.named('editor:reltype_attack', dock));
        expect(calls.onChangeRelationType).toHaveBeenCalledWith('r', 'attack');
        await stage.click(stage.named('editor:templatelocks', dock));
        await stage.click(stage.all('.vimipad-lock-submenu button')[1]);
        expect(calls.onSetElementLock.mock.calls[0].slice(0, 2)).toEqual(['relation', 'r']);
        await stage.click(stage.named('editor:fmt_delete', dock));
        expect(calls.onDeleteRelation).toHaveBeenCalledWith('r');
        await stage.key(canvas, 'Delete');
        expect(calls.onDeleteRelation).toHaveBeenCalledTimes(2);
    });

    test('the label is edited in place, by double click or through the dock', async () => {
        await show();
        await stage.fire('.vimipad-canvas-label', new MouseEvent('dblclick', {bubbles: true}));
        await stage.type('.vimipad-canvas-relation-edit', 'becomes');
        await stage.pointer('.vimipad-canvas-relation-edit', 'pointerdown');
        await stage.key('.vimipad-canvas-relation-edit', 'Backspace');
        await stage.fire('.vimipad-canvas-relation-edit', new Event('focusout', {bubbles: true}));
        await stage.click(stage.named('editor:confirm', '.vimipad-text-menu'));
        expect(calls.onRenameRelation).toHaveBeenCalledWith('r', 'becomes');
        expect(calls.onDeleteRelation).not.toHaveBeenCalled();
        await stage.pointer(line, 'pointerdown');
        await stage.click(stage.named('editor:fmt_text', dock));
        expect(stage.one<HTMLInputElement>('.vimipad-canvas-relation-edit').value).toBe('freezes to');
    });

    test('several relations of one pair run apart, in every line style', async () => {
        const relations = [
            {stableid: 'r1', sourceid: 'a', targetid: 'b', type: 'support', label: 'one', direction: 2},
            {stableid: 'r2', sourceid: 'b', targetid: 'a', type: 'attack', label: 'two', direction: -1, metadatajson: MOVE_LOCK},
            {stableid: 'r3', sourceid: 'a', targetid: 'gone', type: 'related', label: '', direction: 0},
            {stableid: 'r4', sourceid: 'gone', targetid: 'a', type: 'related', label: ''} as never,
        ];
        for (const form of ['straight', 'curved', 'orthogonal']) {
            await show({state: map({relations}), formconfig: {line: form, bifurcation: 'individual'} as Props['formconfig']});
            const drawn = stage.all(line).map(el => el.getAttribute('d')
                ?? ['x1', 'y1', 'x2', 'y2'].map(name => el.getAttribute(name)).join(' '));
            expect(new Set(drawn).size).toBe(4);
            const visible = stage.all('.vimipad-canvas-relation :not([stroke="transparent"])[stroke-width="1.5"]');
            expect(visible.length).toBeGreaterThan(0);
            await stage.pointer(stage.all(line)[0], 'pointerdown');
        }
        expect(stage.all('.vimipad-lock-badges > *')).toHaveLength(1);
        await show({state: map({relations}), profile: 'tree', formconfig: {line: 'orthogonal', bifurcation: 'shared'} as Props['formconfig']});
        expect(stage.all(line)).toHaveLength(4);
    });

    test('a fishbone draws its spine once and ends each bone on it', async () => {
        const bone = (id: string, from: string, to: string): EditorState['relations'][0] =>
            ({stableid: id, sourceid: from, targetid: to, type: 'related', label: id, direction: 1});
        const concept = (id: string): EditorState['nodes'][0] => ({stableid: id, type: 'concept', label: id});
        const state = map({
            profile: 'fishbone', containers: [],
            nodes: ['effect', 'people', 'method', 'training'].map(concept),
            relations: [bone('r1', 'people', 'effect'), bone('r2', 'method', 'effect'), bone('r3', 'training', 'people')],
        });
        const places = {
            effect: {x: 1500, y: 800}, people: {x: 1000, y: 500}, method: {x: 1000, y: 1100}, training: {x: 700, y: 500},
        };
        await show({state, profile: 'fishbone', layout: places});
        expect(stage.all('.vimipad-fishbone-spine')).toHaveLength(1);
        const spine = Number(stage.one('.vimipad-fishbone-spine').getAttribute('y1'));
        const ends = stage.all(line).map(el => Number(el.getAttribute('y2') ?? (el.getAttribute('d') ?? '').split(/[ ,]/).pop()));
        expect(ends.slice(0, 2)).toEqual([spine, spine]);
        await show({state: map({nodes: [], relations: [], containers: []}), profile: 'fishbone'});
        expect(stage.all('.vimipad-fishbone-spine')).toHaveLength(0);
    });
});

describe('containers', () => {
    const title = '.vimipad-container-title';

    test('are drawn with the tool, from any corner; a mere click draws nothing', async () => {
        await show({drawingContainer: true});
        const overlay = '.vimipad-container-draw rect';
        await stage.pointer(overlay, 'pointermove', 5, 5);
        await stage.pointer(overlay, 'pointerup', 5, 5);
        expect(calls.onFinishDrawContainer).not.toHaveBeenCalled();
        await stage.drag(overlay, [800, 700], [500, 400]);
        expect(JSON.parse(calls.onCreateContainer.mock.calls[0][0])).toMatchObject({x: 500, y: 400, w: 300, h: 300});
        await stage.drag(overlay, [800, 700], [800, 700]);
        expect(calls.onCreateContainer).toHaveBeenCalledTimes(1);
        expect(calls.onFinishDrawContainer).toHaveBeenCalledTimes(2);
    });

    test('are moved by the title and resized at a corner', async () => {
        await show();
        await stage.drag(title, [950, 110], [1000, 130]);
        expect(JSON.parse(calls.onUpdateContainer.mock.calls[0][1])).toMatchObject({x: 950, y: 120, w: 300, h: 200});
        await stage.pointer(stage.all('.vimipad-container-resize')[3], 'pointerdown', 1200, 300);
        await stage.pointer(stage.all('.vimipad-container-resize')[3], 'pointermove', 1250, 340);
        await stage.pointer(stage.all('.vimipad-container-resize')[3], 'pointerup', 1250, 340);
        expect(JSON.parse(calls.onUpdateContainer.mock.calls[1][1])).toMatchObject({x: 900, y: 100, w: 350, h: 240});
    });

    test('are renamed in place; the keys of the field stay in the field', async () => {
        await show();
        await stage.pointer(title, 'pointerdown', 950, 110);
        await stage.pointer(title, 'pointerup', 950, 110);
        const field = '.vimipad-container-rename';
        const open = (): Promise<Event> => stage.fire(title, new MouseEvent('dblclick', {bubbles: true}));
        await open();
        const backspace = await stage.key(field, 'Backspace');
        expect(backspace.defaultPrevented).toBe(false);
        expect(calls.onSelectionChange).toHaveBeenLastCalledWith({kind: 'container', id: 'c'});
        await stage.type(field, ' States ');
        await stage.pointer(field, 'pointerdown');
        await stage.key(field, 'Enter');
        expect(calls.onRenameContainer).toHaveBeenLastCalledWith('c', 'States');
        await open();
        const before = calls.onRenameContainer.mock.calls.length;
        await stage.key(field, 'Escape');
        expect(stage.all(field)).toHaveLength(0);
        await open();
        await stage.fire(field, new Event('focusout', {bubbles: true}));
        expect(calls.onRenameContainer.mock.calls.length).toBeGreaterThanOrEqual(before);
        expect(calls.onRenameContainer).toHaveBeenLastCalledWith('c', 'Phases');
    });

    test('have a dock that styles, locks, renames and deletes them', async () => {
        await show();
        await stage.pointer(title, 'pointerdown', 950, 110);
        await stage.pointer(title, 'pointerup', 950, 110);
        await stage.click(stage.named('editor:fmt_shape', dock));
        await stage.click(stage.named('editor:fmt_rect', dock));
        expect(calls.onUpdateContainerStyle.mock.calls[0][0]).toBe('c');
        await stage.click(stage.named('editor:templatelocks', dock));
        await stage.click(stage.all('.vimipad-lock-submenu button')[0]);
        expect(calls.onSetElementLock.mock.calls[0].slice(0, 2)).toEqual(['container', 'c']);
        await stage.click(stage.named('editor:fmt_delete', dock));
        expect(calls.onDeleteContainer).toHaveBeenCalledWith('c');
        await stage.click(stage.named('editor:fmt_text', dock));
        expect(stage.all('.vimipad-container-rename')).toHaveLength(1);
        expect(stage.all(dock)).toHaveLength(0);
    });

    test('show their style and lock, and stay put for whom the lock binds', async () => {
        const containers = [
            {stableid: 'c', type: 'group', label: 'Phases', geometryjson: '{"x":900,"y":100,"w":300,"h":200}',
                metadatajson: '{"locked":true,"locks":{"move":true},"shape":"ellipse","fill":"#d0ebff",'
                    + '"text":{"bold":true,"italic":true,"color":"#dc3545"}}'},
            {stableid: 'd', type: 'group', label: '', geometryjson: '{"x":100,"y":100,"w":100,"h":80}'},
            {stableid: 'e', type: 'group', label: 'nowhere', geometryjson: '', metadatajson: '{"locked":true}'},
        ];
        await show({state: map({containers, canmanage: false}), canManage: false, canLock: false});
        expect(stage.one('.vimipad-canvas-container ellipse').getAttribute('fill')).toBe('#d0ebff');
        expect(stage.one('.vimipad-container-label').style.fontWeight).toBe('700');
        expect(stage.all('.vimipad-lock-badges > *')).toHaveLength(1);
        await stage.drag(stage.all(title)[0], [950, 110], [1000, 130]);
        expect(calls.onUpdateContainer).not.toHaveBeenCalled();
        await show({state: map({containers}), lockMode: true});
        await stage.drag(stage.all(title)[0], [950, 110], [1000, 130]);
        expect(calls.onUpdateContainer).not.toHaveBeenCalled();
        await stage.drag(stage.all(title)[1], [150, 110], [160, 130]);
        expect(calls.onUpdateContainer).toHaveBeenCalledTimes(1);
    });
});

describe('view', () => {
    test('one finger pans, two pinch, and lifting them ends the gesture', async () => {
        await show();
        const [x, y, w] = viewbox();
        await stage.pointer(background, 'pointerdown', 600, 400);
        await stage.pointer(canvas, 'pointermove', 500, 300);
        expect(viewbox()[0]).toBeGreaterThan(x);
        expect(viewbox()[1]).toBeGreaterThan(y);
        await stage.pointer(background, 'pointerdown', 700, 400, 2);
        await stage.pointer(canvas, 'pointermove', 900, 400, 2);
        expect(viewbox()[2]).toBeLessThan(w);
        await stage.pointer(canvas, 'pointerup', 900, 400, 2);
        await stage.pointer(canvas, 'pointermove', 100, 100);
        await stage.pointer(canvas, 'pointerup', 500, 300);
        const still = viewbox();
        await stage.pointer(canvas, 'pointermove', 100, 100);
        expect(viewbox()).toEqual(still);
        expect(calls.onNodeMoved).not.toHaveBeenCalled();
    });

    test('positions are right without a screen matrix, too', async () => {
        installBrowser(false);
        await show();
        const [x, y, w, h] = viewbox();
        const scale = Math.min(1200 / w, 800 / h);
        expect(x + y + h).toBeGreaterThan(0);
        // A drag of a hundred units, wherever the node has been taken hold of.
        await stage.drag(node('Water'), [600, 400], [600 + 100 * scale, 400]);
        const {x: left, y: top} = calls.onNodeMoved.mock.calls[0][1];
        expect(Math.abs(left - (layout.a.x + 100))).toBeLessThan(1);
        expect(Math.abs(top - layout.a.y)).toBeLessThan(1);
    });

    test('a read-only view frames the map, also a tall one', async () => {
        const tall = {a: {x: 1000, y: 100}, b: {x: 1000, y: 1500}};
        await show({disabled: true, layout: tall});
        const [, y, , h] = viewbox();
        expect(y).toBeLessThanOrEqual(100);
        expect(y + h).toBeGreaterThanOrEqual(1500);
        await stage.close();
        stage = new Stage();
        const {containers, ...bare} = map({nodes: [], relations: []});
        expect(containers).toHaveLength(1);
        await show({disabled: true, state: bare as EditorState});
        // An empty map in its regular size, around the place of its first node.
        expect(viewbox()).toEqual([600, 400, 1200, 800]);
    });

    test('the toolbar calls its actions and shows their state', async () => {
        await show({canUndo: true, canRedo: true, formconfig: forms.conceptmap});
        await stage.click(stage.named('editor:undo'));
        await stage.click(stage.named('editor:redo'));
        await stage.click(stage.named('editor:tidy'));
        await stage.click('.vimipad-tidy-gentle-all');
        await stage.click(stage.named('editor:drawcontainer'));
        await stage.click(stage.named('editor:lockmode'));
        await stage.click(stage.named('editor:export'));
        await stage.click(stage.all('.vimipad-export-item')[0]);
        expect(stage.all('.vimipad-export-menu')).toHaveLength(0);
        for (const item of [1, 2]) {
            await stage.click(stage.named('editor:export'));
            await stage.click(stage.all('.vimipad-export-item')[item]);
        }
        ['onUndo', 'onRedo', 'onTidy', 'onToggleDrawContainer', 'onToggleLockMode',
            'onExportSvg', 'onExportPng', 'onExportPdf'].forEach(name => expect(calls[name]).toHaveBeenCalledTimes(1));
        await show({drawingContainer: true, lockMode: true, embedded: true, arrangeBusy: true});
        expect(stage.named('editor:drawcontainerdone').getAttribute('aria-pressed')).toBe('true');
        expect(stage.named<HTMLButtonElement>('editor:tidy').disabled).toBe(true);
        expect(stage.all('.vimipad-export')).toHaveLength(0);
    });

    test('a map to look at offers looking around, and no change', async () => {
        await show({disabled: true, canUndo: true, formconfig: forms.conceptmap});
        const names = (): (string | null)[] => stage.all('button').map(button => button.getAttribute('aria-label'));
        const changes = ['editor:undo', 'editor:redo', 'editor:selectseveral', 'editor:tidy', 'editor:drawcontainer'];
        expect(names().filter(name => changes.includes(name ?? ''))).toEqual([]);
        expect(names()).toEqual(expect.arrayContaining(['editor:fitview', 'editor:regularsize']));
        // While a change is on its way nothing disappears.
        await show({disabled: true, busy: true, formconfig: forms.conceptmap});
        expect(names().filter(name => changes.includes(name ?? ''))).toEqual(changes);
    });

    test('full view falls back to an overlay, which Escape leaves', async () => {
        await show();
        const wrap = stage.one('.vimipad-canvas-wrap');
        await stage.click(stage.named('editor:fullview'));
        expect(wrap.className).toContain('expanded');
        await stage.key(document, 'x');
        await stage.key(document, 'Escape');
        expect(wrap.className).not.toContain('expanded');
        await stage.click(stage.named('editor:fullview'));
        await stage.click(stage.named('editor:normalview'));
        expect(wrap.className).not.toContain('expanded');
    });

    test('full view uses the browser where it may', async () => {
        await show();
        const wrap = stage.one('.vimipad-canvas-wrap') as HTMLElement;
        let current: Element | null = null;
        Object.defineProperty(document, 'fullscreenElement', {configurable: true, get: () => current});
        const exit = jest.fn(async () => { current = null; });
        Object.defineProperty(document, 'exitFullscreen', {configurable: true, value: exit});
        wrap.requestFullscreen = jest.fn(async () => { current = wrap; });
        await stage.click(stage.named('editor:fullview'));
        await stage.fire(document, new Event('fullscreenchange'));
        await stage.click(stage.named('editor:normalview'));
        await stage.fire(document, new Event('fullscreenchange'));
        expect(exit).toHaveBeenCalledTimes(1);
        expect(wrap.className).not.toContain('expanded');
        wrap.requestFullscreen = jest.fn(async () => { throw new Error('refused'); });
        await stage.click(stage.named('editor:fullview'));
        expect(wrap.className).toContain('expanded');
        delete (document as unknown as Record<string, unknown>).fullscreenElement;
    });
});
