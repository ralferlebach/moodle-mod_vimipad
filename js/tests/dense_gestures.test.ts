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
 * Drags whose events come closer together than the canvas is drawn: the last movement and the release
 * can both arrive before React has rendered the one before.
 *
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import React from 'react';
import {CanvasView} from '../src/components/CanvasView';
import {EditorState} from '../src/store/reducer';
import {Stage, installBrowser} from './support/stage';

type Props = React.ComponentProps<typeof CanvasView>;
type At = [number, number];

const state: EditorState = {
    workspaceid: 1, revision: 1, locked: 0, profile: 'conceptmap', layoutjson: '', canmanage: true,
    nodes: [
        {stableid: 'a', type: 'concept', label: 'Water', metadatajson: ''},
        {stableid: 'b', type: 'concept', label: 'Ice', metadatajson: ''},
    ],
    relations: [],
    containers: [{
        stableid: 'c', type: 'group', label: 'Phases', geometryjson: '{"x":900,"y":100,"w":300,"h":200}', metadatajson: '',
    }],
};
const canvas = 'svg.vimipad-canvas';
const drawing = '.vimipad-container-draw rect';

let stage: Stage;
let calls: Record<string, jest.Mock>;

const show = (over: Partial<Props> = {}): Promise<void> => stage.render(React.createElement(CanvasView, {
    state, layout: {a: {x: 600, y: 400}, b: {x: 1000, y: 700}}, sizes: {a: {w: 120, h: 60}, b: {w: 120, h: 60}},
    profile: 'conceptmap', disabled: false, t: (key: string) => key, canManage: true, canLock: true, ...calls, ...over,
} as unknown as Props));
const node = (label: string): Element =>
    stage.all('.vimipad-canvas-node').find(el => el.textContent?.includes(label)) as Element;
const handle = async(): Promise<Element> => {
    await stage.pointer(node('Water'), 'pointerdown', 600, 400);
    await stage.pointer(canvas, 'pointerup', 600, 400);
    calls.beginEdit.mockClear();
    calls.endEdit.mockClear();
    return stage.all('.vimipad-canvas-node-selected rect[fill="transparent"]')[3];
};
/** Whether every lease that has been asked for has been given back. */
const nothingHeld = (): void => expect(calls.endEdit.mock.calls).toEqual(calls.beginEdit.mock.calls);

beforeEach(() => {
    installBrowser();
    stage = new Stage();
    calls = Object.fromEntries([
        'onNodeMoved', 'onNodeResized', 'onCreateRelation', 'onSelectionChange', 'onTidy', 'onCreateContainer',
        'onFinishDrawContainer', 'onUpdateContainer', 'onToggleDrawContainer',
    ].map(name => [name, jest.fn()]));
    calls.beginEdit = jest.fn(async () => true);
    calls.endEdit = jest.fn(async () => undefined);
});

afterEach(() => stage.close());

describe('a node', () => {
    test.each(['mouse', 'touch', 'pen'])('is stored where the pointer has let go of it, once: %s', async pointerType => {
        await show();
        // It is taken hold of beside its middle, and that is how it is carried.
        await stage.pointer(node('Water'), 'pointerdown', 620, 405, 1, {pointerType});
        await stage.burst(canvas, [
            ['pointermove', 710, 450], ['pointermove', 720, 455], ['pointerup', 720, 455], ['lostpointercapture', 720, 455],
        ], {pointerType});
        expect(calls.onNodeMoved.mock.calls).toEqual([['a', {x: 700, y: 450}]]);
        nothingHeld();
    });

    test('also if all of it happens at once, or if only the last movement is far enough', async () => {
        await show();
        await stage.burst(node('Water'), [['pointerdown', 600, 400], ['pointermove', 640, 400], ['pointerup', 640, 400]]);
        await stage.pointer(node('Ice'), 'pointerdown', 1000, 700);
        await stage.burst(canvas, [['pointermove', 1001, 700], ['pointermove', 1050, 710], ['pointerup', 1050, 710]]);
        expect(calls.onNodeMoved.mock.calls).toEqual([['a', {x: 640, y: 400}], ['b', {x: 1050, y: 710}]]);
    });

    test('also if the last step comes with the release only', async () => {
        await show();
        await stage.pointer(node('Water'), 'pointerdown', 600, 400);
        await stage.burst(canvas, [['pointermove', 690, 445], ['pointerup', 700, 450]]);
        expect(calls.onNodeMoved.mock.calls).toEqual([['a', {x: 700, y: 450}]]);
    });

    test('in the view that is current, even if that has not been drawn yet', async () => {
        await show();
        const [x, y, w] = (stage.one(canvas).getAttribute('viewBox') ?? '').split(' ').map(Number);
        await stage.pointer(node('Water'), 'pointerdown', 600, 400);
        await stage.burst(canvas, [['pointermove', 700, 450], ['wheel', 0, 0], ['pointerup', 720, 460]]);
        const [x2, y2, w2] = (stage.one(canvas).getAttribute('viewBox') ?? '').split(' ').map(Number);
        expect(w2).not.toBe(w);
        const {x: atx, y: aty} = calls.onNodeMoved.mock.calls[0][1];
        expect(Math.abs(atx - (x2 + (720 - x) * w2 / w))).toBeLessThanOrEqual(0.5);
        expect(Math.abs(aty - (y2 + (460 - y) * w2 / w))).toBeLessThanOrEqual(0.5);
    });

    test.each<[string, [string, number, number, number?][]]>([
        ['a click', [['pointerup', 600, 400]]],
        ['a click with an unsteady hand', [['pointermove', 601, 401], ['pointerup', 602, 400]]],
        ['a cancelled drag', [['pointermove', 700, 450], ['pointercancel', 0, 0], ['pointerup', 700, 450]]],
        ['a lost pointer', [['pointermove', 700, 450], ['lostpointercapture', 0, 0], ['pointermove', 800, 500], ['pointerup', 800, 500]]],
    ])('stays after %s', async (_name, steps) => {
        await show();
        await stage.pointer(node('Water'), 'pointerdown', 600, 400);
        await stage.burst(canvas, steps);
        expect(calls.onNodeMoved).not.toHaveBeenCalled();
        nothingHeld();
        expect(node('Water').getAttribute('transform')).toBe('translate(600, 400)');
    });

    test('stays if a second finger comes down in the same moment', async () => {
        await show();
        const pointerType = 'touch';
        await stage.pointer(node('Water'), 'pointerdown', 600, 400, 1, {pointerType});
        await stage.burst(node('Water'), [
            ['pointermove', 700, 450], ['pointerdown', 700, 600, 2], ['pointermove', 720, 450], ['pointerup', 720, 450],
            ['pointerup', 700, 600, 2],
        ], {pointerType});
        expect(calls.onNodeMoved).not.toHaveBeenCalled();
        nothingHeld();
    });

    test('follows the pointer that carries it, not another one', async () => {
        await show();
        await stage.pointer(node('Water'), 'pointerdown', 600, 400, 1, {pointerType: 'pen'});
        // A hand rests on the screen, on another node.
        await stage.pointer(node('Ice'), 'pointerdown', 1000, 700, 2, {pointerType: 'touch'});
        await stage.pointer(canvas, 'pointermove', 1040, 740, 2, {pointerType: 'touch'});
        await stage.pointer(canvas, 'pointerup', 1040, 740, 2, {pointerType: 'touch'});
        await stage.burst(canvas, [['pointermove', 690, 445], ['pointermove', 700, 450], ['pointerup', 700, 450]]);
        expect(calls.onNodeMoved.mock.calls).toEqual([['a', {x: 700, y: 450}]]);
        nothingHeld();
    });
});

describe('a lease that is refused', () => {
    let answer: (granted: boolean) => void;
    beforeEach(() => {
        calls.beginEdit = jest.fn(() => new Promise<boolean>(resolve => { answer = resolve; }));
    });
    const settle = (granted: boolean): Promise<void> => {
        answer(granted);
        return stage.wait(0);
    };

    test('takes the node back, before and after it is let go of', async () => {
        await show();
        await stage.pointer(node('Water'), 'pointerdown', 600, 400);
        await stage.pointer(canvas, 'pointermove', 700, 450);
        await settle(false);
        expect(node('Water').getAttribute('transform')).toBe('translate(600, 400)');
        await stage.burst(canvas, [['pointermove', 720, 450], ['pointerup', 720, 450]]);
        await stage.pointer(node('Ice'), 'pointerdown', 1000, 700);
        await stage.burst(canvas, [['pointermove', 1050, 700], ['pointerup', 1050, 700]]);
        expect(node('Ice').getAttribute('transform')).toBe('translate(1050, 700)');
        await settle(false);
        expect(node('Ice').getAttribute('transform')).toBe('translate(1000, 700)');
        expect(calls.onNodeMoved).not.toHaveBeenCalled();
    });

    test('keeps the size', async () => {
        await show();
        await stage.pointer(node('Water'), 'pointerdown', 600, 400);
        await stage.pointer(canvas, 'pointerup', 600, 400);
        await settle(true);
        const corner = stage.all('.vimipad-canvas-node-selected rect[fill="transparent"]')[3];
        await stage.pointer(corner, 'pointerdown', 660, 430);
        await stage.burst(canvas, [['pointermove', 740, 460], ['pointerup', 750, 500]]);
        await settle(false);
        await stage.pointer(corner, 'pointerdown', 660, 430);
        await stage.pointer(canvas, 'pointermove', 740, 460);
        await settle(false);
        await stage.pointer(canvas, 'pointerup', 750, 500);
        expect(calls.onNodeResized).not.toHaveBeenCalled();
    });

    test('and one that is granted after the release: the node is stored then', async () => {
        await show();
        await stage.pointer(node('Water'), 'pointerdown', 600, 400);
        await stage.burst(canvas, [['pointermove', 690, 445], ['pointermove', 700, 450], ['pointerup', 700, 450]]);
        expect(calls.onNodeMoved).not.toHaveBeenCalled();
        expect(node('Water').getAttribute('transform')).toBe('translate(700, 450)');
        await settle(true);
        expect(calls.onNodeMoved.mock.calls).toEqual([['a', {x: 700, y: 450}]]);
        nothingHeld();
    });
});

describe('everything else that is dragged', () => {
    test('a corner of a node', async () => {
        await show();
        await stage.pointer(await handle(), 'pointerdown', 660, 430);
        await stage.burst(canvas, [['pointermove', 740, 460], ['pointermove', 750, 500], ['pointerup', 750, 500]]);
        expect(calls.onNodeResized.mock.calls).toEqual([['a', {w: 300, h: 200}]]);
        nothingHeld();
    });

    test('a corner that is only pressed, or whose drag is cancelled', async () => {
        await show();
        const corner = await handle();
        await stage.pointer(corner, 'pointerdown', 660, 430);
        await stage.pointer(canvas, 'pointerup', 660, 430);
        await stage.pointer(corner, 'pointerdown', 660, 430);
        await stage.burst(canvas, [['pointermove', 750, 500], ['pointercancel', 0, 0], ['pointerup', 750, 500]]);
        expect(calls.onNodeResized).not.toHaveBeenCalled();
        nothingHeld();
    });

    test('a new relation', async () => {
        await show();
        await stage.pointer(node('Water'), 'pointerover', 600, 400);
        await stage.pointer(stage.one('.vimipad-canvas-connector'), 'pointerdown', 600, 370);
        await stage.burst(canvas, [['pointermove', 800, 500], ['pointermove', 1000, 700], ['pointerup', 1000, 700]]);
        await stage.pointer(node('Water'), 'pointerover', 600, 400);
        await stage.pointer(stage.one('.vimipad-canvas-connector'), 'pointerdown', 600, 370);
        await stage.burst(canvas, [['pointermove', 1000, 700], ['pointercancel', 0, 0], ['pointerup', 1000, 700]]);
        expect(calls.onCreateRelation.mock.calls).toEqual([['a', 'b']]);
    });

    test('a frame around several elements', async () => {
        await show();
        await stage.fire('.vimipad-canvas-ground', new MouseEvent('pointerdown', {
            bubbles: true, cancelable: true, clientX: 500, clientY: 300, shiftKey: true,
        }), {pointerId: 1});
        await stage.burst(canvas, [['pointermove', 700, 500], ['pointermove', 1100, 800], ['pointerup', 1100, 800]]);
        expect(stage.all('.vimipad-canvas-node-marked, .vimipad-canvas-node-selected')).toHaveLength(2);
    });

    const container: [string, string, At, At[], object][] = [
        ['moved', '.vimipad-container-title', [950, 110], [[980, 120], [1050, 150]], {x: 1000, y: 140, w: 300, h: 200}],
        ['resized', '.vimipad-container-resize:last-of-type', [1200, 300], [[1220, 310], [1300, 350]], {x: 900, y: 100, w: 400, h: 250}],
    ];
    test.each(container)('a container that is %s', async (_name, selector, from, [first, last], box) => {
        await show();
        await stage.pointer('.vimipad-container-title', 'pointerdown', 950, 110);
        await stage.pointer('.vimipad-container-title', 'pointerup', 950, 110);
        expect(calls.onUpdateContainer).not.toHaveBeenCalled();
        const grip = stage.all(selector).pop() as Element;
        await stage.pointer(grip, 'pointerdown', ...from);
        await stage.burst(grip, [['pointermove', ...first], ['pointermove', ...last], ['pointerup', ...last], ['lostpointercapture', ...last]]);
        expect(calls.onUpdateContainer).toHaveBeenCalledTimes(1);
        expect(JSON.parse(calls.onUpdateContainer.mock.calls[0][1])).toEqual(box);
        await stage.pointer(grip, 'pointerdown', ...from);
        await stage.burst(grip, [['pointermove', ...last], ['pointercancel', 0, 0], ['pointerup', ...last]]);
        expect(calls.onUpdateContainer).toHaveBeenCalledTimes(1);
    });

    test('a container that is drawn', async () => {
        await show({drawingContainer: true});
        await stage.pointer(drawing, 'pointerdown', 300, 300);
        await stage.burst(drawing, [['pointermove', 400, 400], ['pointermove', 520, 480], ['pointerup', 520, 480]]);
        expect(calls.onCreateContainer).toHaveBeenCalledTimes(1);
        expect(JSON.parse(calls.onCreateContainer.mock.calls[0][0])).toEqual({x: 300, y: 300, w: 220, h: 180});
        await stage.pointer(drawing, 'pointerdown', 300, 300);
        await stage.burst(drawing, [['pointermove', 520, 480], ['pointercancel', 0, 0], ['pointerup', 520, 480]]);
        expect(calls.onCreateContainer).toHaveBeenCalledTimes(1);
    });
});
