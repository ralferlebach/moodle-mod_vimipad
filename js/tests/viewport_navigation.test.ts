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
 * What part of the map is seen: fitting, the regular size, zooming, moving, and dragging something
 * beyond the edge of the picture.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import React, {act} from 'react';
import {CanvasView} from '../src/components/CanvasView';
import {
    armSides, edgeSpeed, fitView, FIT_MARGIN, Frame, regularView, ViewBox, VIEW_ASPECT, withinWorld, zoomView,
} from '../src/canvas/viewport';
import {drawnBounds} from '../src/canvas/content_bounds';
import {placeMap} from '../src/canvas/map_geometry';
import {withinReach} from '../src/graph/autolayout';
import {installBrowser, Stage} from './support/stage';
import {forms, maps, reader} from './support/reference';

type Props = React.ComponentProps<typeof CanvasView>;

/** A frame on the screen, with a toolbar over its upper edge. */
const frame = (width: number, height: number, bar = 0, left = 0, top = 0): Frame => ({
    left, top: top + bar, right: left + width, bottom: top + height,
    cx: left + width / 2, cy: top + height / 2, unit: Math.min(width, height / VIEW_ASPECT),
});

/** Where a point of the map is on the screen. Written down on its own, not taken from the code. */
const onScreen = (view: ViewBox, at: Frame, x: number, y: number): {x: number; y: number} => {
    const scale = at.unit / view.w;
    return {x: at.cx + (x - view.x - view.w / 2) * scale, y: at.cy + (y - view.y - view.h / 2) * scale};
};

const FRAMES: [string, Frame][] = [
    ['landscape', frame(1200, 800, 44)], ['portrait', frame(360, 640, 44)], ['a flat strip', frame(1400, 300, 40)],
    ['full screen', frame(2560, 1080, 44)], ['scrolled', frame(900, 600, 44, -120, -300)],
];
const CONTENT: [string, ViewBox][] = [
    ['around the origin', {x: -300, y: -200, w: 600, h: 400}], ['very far away', {x: -900000, y: 700000, w: 5000, h: 90}],
    ['as large as can be', {x: -1000000, y: -1000000, w: 2000000, h: 2000000}], ['tall', {x: 40, y: -5000, w: 60, h: 9000}],
    ['a single node', {x: -10, y: 700, w: 70, h: 40}],
];

describe.each(FRAMES)('in a frame: %s', (_name, at) => {
    test.each(CONTENT)('a map %s is seen as a whole, in the middle of the free space', (_what, all) => {
        const view = fitView(all, at);
        const a = onScreen(view, at, all.x, all.y);
        const b = onScreen(view, at, all.x + all.w, all.y + all.h);
        expect(a.x).toBeGreaterThanOrEqual(at.left + FIT_MARGIN - 0.01);
        expect(a.y).toBeGreaterThanOrEqual(at.top + FIT_MARGIN - 0.01);
        expect(b.x).toBeLessThanOrEqual(at.right - FIT_MARGIN + 0.01);
        expect(b.y).toBeLessThanOrEqual(at.bottom - FIT_MARGIN + 0.01);
        expect(Math.abs((a.x + b.x) / 2 - (at.left + at.right) / 2)).toBeLessThan(0.5);
        expect(Math.abs((a.y + b.y) / 2 - (at.top + at.bottom) / 2)).toBeLessThan(0.5);
        // The proportions are those of the map.
        expect(Math.abs((b.x - a.x) * all.h - (b.y - a.y) * all.w)).toBeLessThan(1);
    });

    test.each([0.2, 1, 7])('100 %% keeps the middle where it is, seen at a scale of %d', scale => {
        const before: ViewBox = {x: -4321.5, y: 987, w: at.unit / scale, h: at.unit / scale * VIEW_ASPECT};
        const after = regularView(before, at);
        const middle = onScreen(after, at, before.x + before.w / 2, before.y + before.h / 2);
        expect(Math.hypot(middle.x - at.cx, middle.y - at.cy)).toBeLessThan(1);
        // One unit of the map is one CSS pixel.
        expect(onScreen(after, at, 101, 0).x - onScreen(after, at, 1, 0).x).toBeCloseTo(100, 6);
    });
});

test('a small map is enlarged, a tiny one not without end', () => {
    const at = frame(1200, 800);
    expect(at.unit / fitView({x: 0, y: 0, w: 400, h: 200}, at).w).toBeGreaterThan(1.5);
    expect(at.unit / fitView({x: 0, y: 0, w: 1, h: 1}, at).w).toBe(4);
});

test('zooming keeps the point beneath the pointer, in both directions and at the limits', () => {
    const at = frame(1200, 800);
    let view: ViewBox = {x: -700, y: -300, w: 1100, h: 1100 * VIEW_ASPECT};
    const spot = {x: -650, y: 100};
    const {x, y} = onScreen(view, at, spot.x, spot.y);
    for (const factor of [...Array(40).fill(1.1), ...Array(90).fill(1 / 1.1)]) {
        view = zoomView(view, spot, factor, 4800);
        const now = onScreen(view, at, spot.x, spot.y);
        expect(Math.hypot(now.x - x, now.y - y)).toBeLessThan(0.01);
    }
    expect(view.w).toBe(50);
    expect(zoomView({x: 0, y: 0, w: 4700, h: 3133}, spot, 9, 4800).w).toBe(4800);
});

test('nobody gets lost beyond what can be stored', () => {
    const view = withinWorld({x: 5e9, y: -5e9, w: 900, h: 600}, 1000000);
    expect(view.x + 450).toBe(1000000);
    expect(view.y + 300).toBe(-1000000);
    expect(withinReach({x: NaN, y: -3e7})).toEqual({x: 0, y: -1000000});
    expect(withinReach({x: -12, y: -7.5})).toEqual({x: -12, y: -7.5});
});

describe('the edges of the picture', () => {
    const seen = {left: 0, top: 0, right: 1000, bottom: 600};
    const all = {left: true, top: true, right: true, bottom: true};

    test.each([
        ['left', [5, 300], [-1, 0]], ['right', [995, 300], [1, 0]], ['top', [500, 5], [0, -1]],
        ['bottom', [500, 595], [0, 1]], ['top left', [3, 3], [-1, -1]], ['top right', [997, 3], [1, -1]],
        ['bottom left', [3, 597], [-1, 1]], ['bottom right', [1030, 640], [1, 1]], ['the middle', [500, 300], [0, 0]],
    ])('%s', (_name, [x, y], [dx, dy]) => {
        const speed = edgeSpeed({x, y}, seen, all);
        expect([Math.sign(speed.x), Math.sign(speed.y)]).toEqual([dx, dy]);
    });

    test('are quicker further out, but not without end', () => {
        const at = (x: number): number => edgeSpeed({x, y: 300}, seen, all).x;
        expect(at(975)).toBeLessThan(at(995));
        expect(at(1100)).toBe(at(9000));
    });

    test('do not run away with what has been taken hold of there', () => {
        const none = {left: false, top: false, right: false, bottom: false};
        const start = {x: 990, y: 300};
        expect(armSides(none, start, {x: 993, y: 302}, seen).right).toBe(false);
        expect(armSides(none, start, {x: 999, y: 300}, seen).right).toBe(true);
        expect(armSides(armSides(none, start, {x: 900, y: 300}, seen), start, {x: 991, y: 300}, seen).right).toBe(true);
    });
});

describe('what there is to see', () => {
    test.each(maps.map(map => [map.id, map] as const))('%s: nothing that is drawn lies outside', (_id, map) => {
        const {nodes, relations, containers, layout} = map.stored;
        const placed = placeMap({
            nodes, relations, containers, profile: map.profile, formconfig: forms[map.profile],
            positions: layout.pos, sizes: layout.size,
        });
        const all = drawnBounds(placed)!;
        const inside = (x: number, y: number): boolean =>
            x >= all.x && x <= all.x + all.w && y >= all.y && y <= all.y + all.h;
        for (const n of Object.values(map.expect.nodes) as {x: number; y: number; w: number; h: number}[]) {
            expect(inside(n.x - n.w / 2, n.y - n.h / 2) && inside(n.x + n.w / 2, n.y + n.h / 2)).toBe(true);
        }
        for (const c of Object.values(map.expect.containers) as {x: number; y: number; w: number; h: number}[]) {
            expect(inside(c.x, c.y) && inside(c.x + c.w, c.y + c.h)).toBe(true);
        }
        // And there is not much more than that, so that the margin stays small.
        const boxes = [...Object.values(map.expect.nodes), ...Object.values(map.expect.containers)];
        expect(all.w).toBeLessThan(Math.max(...boxes.map(b => Number(b.x) + Number(b.w)))
            - Math.min(...boxes.map(b => Number(b.x) - Number(b.w))) + 200);
    });

    test('an empty map has none', () => {
        expect(drawnBounds(placeMap({nodes: [], relations: [], profile: 'flow', positions: {}, sizes: {}}))).toBeNull();
    });
});

describe('on the canvas', () => {
    const map = maps.find(entry => entry.id === 'far')!;
    let stage: Stage;
    let frames: ((time: number) => void)[];
    const canvas = 'svg.vimipad-canvas';
    const viewbox = (): number[] => (stage.one(canvas).getAttribute('viewBox') ?? '').split(' ').map(Number);
    const moved = jest.fn();
    const boxed = jest.fn();
    const drawnBox = jest.fn();

    const show = (over: Partial<Props> = {}): Promise<void> => stage.render(React.createElement(CanvasView, {
        state: {
            workspaceid: 1, revision: 1, locked: 0, profile: 'conceptmap', layoutjson: '', relations: [],
            nodes: [{stableid: 'a', type: 'concept', label: 'Water'}],
            containers: [{stableid: 'c', type: 'group', label: 'Box', geometryjson: '{"x":700,"y":500,"w":200,"h":100}'}],
            canmanage: true,
        },
        layout: {a: {x: 1200, y: 800}}, sizes: {a: {w: 100, h: 40}}, profile: 'conceptmap', formconfig: forms.conceptmap,
        disabled: false, canManage: true, t: (key: string) => key, onNodeMoved: moved, onUpdateContainer: boxed,
        onCreateContainer: drawnBox, onNodeResized: jest.fn(), ...over,
    } as unknown as Props));

    /** Let the browser draw some frames, sixteen milliseconds apart. */
    let clock = 1000;
    const tick = async (count: number): Promise<void> => {
        for (let i = 0; i < count; i++) {
            const due = frames;
            frames = [];
            clock += 16;
            await act(async () => { due.forEach(callback => callback(clock)); });
        }
    };

    beforeEach(() => {
        // Without a matrix the view is reckoned from the rectangle: 1200 by 800 pixels.
        installBrowser(false);
        frames = [];
        jest.spyOn(window, 'requestAnimationFrame').mockImplementation(callback => frames.push(callback));
        jest.spyOn(window, 'cancelAnimationFrame').mockImplementation(id => { delete frames[id - 1]; });
        Object.defineProperty(window, 'innerWidth', {value: 1200, configurable: true});
        Object.defineProperty(window, 'innerHeight', {value: 800, configurable: true});
        stage = new Stage();
        [moved, boxed, drawnBox].forEach(mock => mock.mockClear());
    });
    afterEach(async () => {
        await stage.close();
        jest.restoreAllMocks();
    });

    const node = '.vimipad-canvas-node';

    test.each([
        ['left', [2, 400], [-1, 0]], ['right', [1198, 400], [1, 0]], ['top', [600, 2], [0, -1]], ['bottom', [600, 798], [0, 1]],
        ['a corner', [2, 2], [-1, -1]],
    ])('a node dragged to the edge takes the picture along: %s', async (_side, [x, y], [dx, dy]) => {
        await show();
        const [x0, y0, w] = viewbox();
        await stage.pointer(node, 'pointerdown', 620, 405);
        await stage.pointer(canvas, 'pointermove', x, y);
        await tick(60);
        const [x1, y1] = viewbox();
        expect([Math.sign(Math.round(x1 - x0)), Math.sign(Math.round(y1 - y0))]).toEqual([dx, dy]);
        await stage.pointer(canvas, 'pointerup', x, y);
        const still = viewbox();
        await tick(30);
        expect(viewbox()).toEqual(still);
        // It has been held 20 pixels right of and 5 below its middle, and it still is.
        const units = w / 1200;
        const at = moved.mock.calls[0][1];
        expect(Math.abs(at.x - (still[0] + (x - 20) * units))).toBeLessThan(1);
        expect(Math.abs(at.y - (still[1] + (y - 5) * units))).toBeLessThan(1);
        expect(moved).toHaveBeenCalledTimes(1);
    });

    test('a map can be drawn beyond the origin', async () => {
        await show({drawingContainer: true});
        await stage.pointer('.vimipad-container-draw rect', 'pointerdown', 300, 300);
        await stage.pointer('.vimipad-container-draw rect', 'pointermove', 1, 1);
        await tick(300);
        await stage.pointer('.vimipad-container-draw rect', 'pointerup', 1, 1);
        const box = JSON.parse(drawnBox.mock.calls[0][0]);
        expect(box.x).toBeLessThan(-1000);
        expect(box.y).toBeLessThan(-1000);
    });

    test('a container goes along as well', async () => {
        await show();
        await stage.pointer('.vimipad-container-title', 'pointerdown', 80, 90);
        await stage.pointer('.vimipad-container-title', 'pointermove', 1, 90);
        await tick(120);
        await stage.pointer('.vimipad-container-title', 'pointerup', 1, 90);
        expect(JSON.parse(boxed.mock.calls[0][1])).toMatchObject({y: 500, w: 200, h: 100});
        expect(JSON.parse(boxed.mock.calls[0][1]).x).toBeLessThan(0);
    });

    test.each([
        ['the pointer is taken away', () => stage.pointer(canvas, 'pointercancel', 1, 400)],
        ['the window loses the focus', () => stage.fire(window, new Event('blur'))],
        ['Escape is pressed', () => stage.fire(document, new KeyboardEvent('keydown', {key: 'Escape'}))],
    ])('the picture stops and nothing is moved when %s', async (_how, end) => {
        await show();
        await stage.pointer(node, 'pointerdown', 600, 400);
        await stage.pointer(canvas, 'pointermove', 1, 400);
        await tick(10);
        await end();
        const still = viewbox();
        await tick(20);
        expect(viewbox()).toEqual(still);
        await stage.pointer(canvas, 'pointerup', 1, 400);
        expect(moved).not.toHaveBeenCalled();
    });

    test('space and the middle button move the picture, also from a node, and nothing else', async () => {
        await show();
        const [x0, y0, w] = viewbox();
        stage.one(canvas).focus();
        await stage.fire(document, new KeyboardEvent('keydown', {key: ' ', cancelable: true}));
        expect(stage.one(canvas).getAttribute('class')).toContain('panning');
        await stage.pointer(node, 'pointerdown', 600, 400);
        await stage.pointer(canvas, 'pointermove', 500, 370);
        await stage.pointer(canvas, 'pointerup', 500, 370);
        await stage.fire(document, new KeyboardEvent('keyup', {key: ' '}));
        const units = w / 1200;
        expect(viewbox()[0]).toBeCloseTo(x0 + 100 * units, 3);
        expect(viewbox()[1]).toBeCloseTo(y0 + 30 * units, 3);
        await stage.fire(node, new MouseEvent('pointerdown', {
            button: 1, bubbles: true, cancelable: true, clientX: 500, clientY: 370,
        }), {pointerId: 4});
        await stage.pointer(canvas, 'pointermove', 600, 400, 4);
        await stage.pointer(canvas, 'pointerup', 600, 400, 4);
        expect(viewbox()[0]).toBeCloseTo(x0, 3);
        expect(moved).not.toHaveBeenCalled();
        expect(stage.all('.vimipad-canvas-node-selected')).toHaveLength(0);
    });

    test('space writes a space where somebody is writing', async () => {
        await show();
        const input = document.createElement('input');
        document.body.appendChild(input);
        input.focus();
        await stage.fire(canvas, new Event('pointerenter'));
        const event = await stage.fire(document, new KeyboardEvent('keydown', {key: ' ', cancelable: true}));
        expect(event.defaultPrevented).toBe(false);
        input.remove();
    });

    test('two fingers move and zoom at once, also when the first one has taken hold of a node', async () => {
        await show();
        const touch = (target: string, type: string, x: number, y: number, id: number): Promise<Event> =>
            stage.fire(target, new MouseEvent(type, {bubbles: true, cancelable: true, clientX: x, clientY: y}),
                {pointerId: id, pointerType: 'touch'});
        const [x0, y0, w0, h0] = viewbox();
        const world = (x: number, y: number, [vx, vy, w, h]: number[]): number[] => [vx + x / 1200 * w, vy + y / 800 * h];
        await touch(node, 'pointerdown', 600, 400, 1);
        await touch(canvas, 'pointermove', 610, 410, 1);
        await touch('.vimipad-canvas-ground', 'pointerdown', 800, 410, 2);
        const [bx, by] = world(705, 410, [x0, y0, w0, h0]);
        await touch(canvas, 'pointermove', 510, 510, 1);
        await touch(canvas, 'pointermove', 900, 510, 2);
        const now = viewbox();
        expect(now[2] / w0).toBeCloseTo(190 / 390, 5);
        const [ax, ay] = world(705, 510, now);
        expect(Math.abs(ax - bx)).toBeLessThan(0.01);
        expect(Math.abs(ay - by)).toBeLessThan(0.01);
        // The other finger goes on moving the picture.
        await touch(canvas, 'pointerup', 900, 510, 2);
        await touch(canvas, 'pointermove', 410, 510, 1);
        expect(viewbox()[0]).toBeCloseTo(now[0] + 100 * now[2] / 1200, 3);
        await touch(canvas, 'pointerup', 410, 510, 1);
        expect(moved).not.toHaveBeenCalled();
    });

    test('the keys of the canvas, and only there', async () => {
        await show();
        const svg = stage.one(canvas);
        const press = (key: string, extra = {}): Promise<Event> =>
            stage.fire(svg, new KeyboardEvent('keydown', {key, bubbles: true, cancelable: true, ...extra}));
        const [x0, y0, w0] = viewbox();
        await press('ArrowLeft');
        await press('ArrowUp', {shiftKey: true});
        expect(viewbox()[0]).toBeLessThan(x0);
        expect(y0 - viewbox()[1]).toBeCloseTo(4 * (x0 - viewbox()[0]), 3);
        await press('ArrowRight');
        await press('ArrowDown', {shiftKey: true});
        expect(viewbox()[0]).toBeCloseTo(x0, 6);
        await press('+');
        await press('=');
        await press('-');
        expect(viewbox()[2]).toBeCloseTo(w0 / 1.2, 3);
        await press('0');
        expect(viewbox()[2]).toBe(1200);
        await press('1');
        expect(viewbox()[2]).toBeLessThan(1200);
        const fitted = viewbox();
        await press('ArrowLeft', {ctrlKey: true});
        await stage.fire('.vimipad-canvas-fit', new KeyboardEvent('keydown', {key: 'ArrowLeft', bubbles: true}));
        expect(viewbox()).toEqual(fitted);
    });

    test('a reader sees the whole map, wherever it is, and may navigate', async () => {
        const {nodes, relations, containers, layout} = map.stored;
        const state = {
            workspaceid: 1, revision: 1, locked: 1, profile: 'conceptmap', layoutjson: '', nodes, relations, containers,
        };
        await show({state, layout: layout.pos, sizes: layout.size, disabled: true} as unknown as Partial<Props>);
        const [x, y, w, h] = viewbox();
        expect(x).toBeLessThan(-48150);
        expect(y).toBeLessThan(-31060);
        expect(x + w).toBeGreaterThan(52050);
        expect(y + h).toBeGreaterThan(29520);
        await stage.click(stage.named('editor:regularsize'));
        const [rx, ry, rw, rh] = viewbox();
        expect(rw).toBe(1200);
        expect(Math.hypot(rx + rw / 2 - x - w / 2, ry + rh / 2 - y - h / 2)).toBeLessThan(1);
        await stage.click(stage.named('editor:fitview'));
        expect(viewbox()).toEqual([x, y, w, h]);
        expect(reader.compare(map.expect, reader.read(stage.one(canvas), reader.idsOf(map.stored)))).toEqual([]);
    });

    test('an operation on its way does not change the picture', async () => {
        await show();
        const before = viewbox();
        await show({disabled: true, busy: true});
        expect(viewbox()).toEqual(before);
    });

    test('a map to be edited that has something outside of the usual place opens as a whole', async () => {
        await show({layout: {a: {x: -5000, y: 90000}}});
        expect(viewbox()[1] + viewbox()[3]).toBeGreaterThan(90020);
    });
});
