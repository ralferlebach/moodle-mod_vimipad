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
 * Regression tests for #19: revision views must show the recorded node sizes.
 *
 * The editor stores positions and sizes in one layout record. Both historical
 * views used to read the positions only, so manually enlarged nodes shrank and
 * connectors ended on boundaries that were never there.
 *
 * @module     mod_vimipad/tests/revision_sizes
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import React from 'react';
import {createRoot, Root} from 'react-dom/client';
import {act} from 'react';
import {RevisionPlayer} from '../src/components/RevisionPlayer';
import {RevisionViewer} from '../src/components/RevisionViewer';
import {ApiClient} from '../src/api/service';
import {decodeHistory, layoutAt} from '../src/graph/layout_history';

(globalThis as unknown as {IS_REACT_ACT_ENVIRONMENT: boolean}).IS_REACT_ACT_ENVIRONMENT = true;

const t = (key: string): string => key;
const POS = {n1: {x: 600, y: 500}, n2: {x: 1200, y: 500}};

/** Encode a layout record with fixed positions and the given sizes. */
const layout = (size?: Record<string, {w: number; h: number}>): string =>
    JSON.stringify(size ? {v: 1, pos: POS, size} : POS);

const OPS: [string, Record<string, unknown>][] = [
    ['node_create', {stableid: 'n1', type: 'concept', label: 'One'}],
    ['node_create', {stableid: 'n2', type: 'concept', label: 'Two'}],
    ['relation_create', {stableid: 'r1', sourceid: 'n1', targetid: 'n2', type: 'link', label: '', direction: 1}],
    ['node_update', {stableid: 'n2', label: 'Two a'}],
    ['node_update', {stableid: 'n2', label: 'Two b'}],
    ['node_update', {stableid: 'n2', label: 'Two'}],
];

const LIVE = {
    workspaceid: 1, revision: 6, locked: 1, profile: 'conceptmap',
    nodes: [
        {stableid: 'n1', type: 'concept', label: 'One'},
        {stableid: 'n2', type: 'concept', label: 'Two'},
    ],
    relations: [{stableid: 'r1', type: 'link', sourceid: 'n1', targetid: 'n2', label: '', direction: 1}],
    containers: [],
};

/** A transport serving the op-log, a layout history and the live map. */
function makeApi(
    history: {revision: number; layoutjson: string}[], livelayout: string, ops = OPS
): ApiClient {
    const operations = ops.map(([operationtype, payload], i) => ({
        revision: i + 1, operationtype, payloadjson: JSON.stringify(payload),
    }));
    return new ApiClient(async (method: string): Promise<unknown> => {
        switch (method) {
            case 'mod_vimipad_get_operations':
                return {workspaceid: 1, fromrevision: 1, torevision: 6, operations, hasmore: false, nextrevision: 0};
            case 'mod_vimipad_get_layout_history':
                return {history};
            case 'mod_vimipad_get_revision_state':
            case 'mod_vimipad_get_workspace':
                return {...LIVE, layoutjson: livelayout};
            default:
                return {};
        }
    }, 42, true);
}

describe('historical node sizes (#19)', () => {
    let container!: HTMLDivElement;
    let root!: Root;

    beforeEach(() => {
        container = document.createElement('div');
        document.body.appendChild(container);
        root = createRoot(container);
    });

    afterEach(() => {
        act(() => root.unmount());
        container.remove();
    });

    const settle = async(): Promise<void> => {
        for (let i = 0; i < 12; i++) {
            // eslint-disable-next-line no-await-in-loop
            await act(async() => { await Promise.resolve(); });
        }
    };

    const mount = async(element: React.ReactElement): Promise<void> => {
        await act(async() => { root.render(element); });
        await settle();
    };

    const scrub = async(revision: number): Promise<void> => {
        const input = container.querySelector('.vimipad-revision-scrubber') as HTMLInputElement;
        await act(async() => {
            Object.getOwnPropertyDescriptor(window.HTMLInputElement.prototype, 'value')
                ?.set?.call(input, String(revision));
            input.dispatchEvent(new Event('input', {bubbles: true}));
        });
        await settle();
    };

    /** The drawn size of the node carrying a label. */
    const drawn = (label: string): string => {
        const group = Array.from(container.querySelectorAll('g.vimipad-canvas-node'))
            .find(g => (g.textContent ?? '').includes(label));
        const shape = group?.querySelector('rect');
        return `${shape?.getAttribute('width')}x${shape?.getAttribute('height')}`;
    };

    /** Where the connector leaves its source node. */
    const startX = (): number => {
        const path = container.querySelector('g.vimipad-canvas-relation path, g.vimipad-canvas-relation line');
        const d = path?.getAttribute('d');
        return d ? parseFloat(d.replace(/^M\s*/, '')) : parseFloat(path?.getAttribute('x1') ?? 'NaN');
    };

    const player = (api: ApiClient): React.ReactElement =>
        React.createElement(RevisionPlayer, {api, workspaceid: 1, maxRevision: 6, t});

    test('the single revision view uses the recorded size', async() => {
        const api = makeApi([], layout({n1: {w: 240, h: 120}}));
        await mount(React.createElement(RevisionViewer, {api, workspaceid: 1, revision: 6, t}));
        expect(drawn('One')).toBe('240x120');
    });

    test('playback changes the size at the revision it was recorded', async() => {
        const api = makeApi([
            {revision: 2, layoutjson: layout({n1: {w: 120, h: 60}})},
            {revision: 5, layoutjson: layout({n1: {w: 240, h: 120}})},
        ], layout({n1: {w: 240, h: 120}}));
        await mount(player(api));
        await scrub(4);
        expect(drawn('One')).toBe('120x60');
        await scrub(5);
        expect(drawn('One')).toBe('240x120');
        await scrub(6);
        expect(drawn('One')).toBe('240x120');
    });

    test('scrubbing while the history is still loading keeps the chosen step', async() => {
        const api = makeApi([
            {revision: 2, layoutjson: layout({n1: {w: 120, h: 60}})},
            {revision: 5, layoutjson: layout({n1: {w: 240, h: 120}})},
        ], layout({n1: {w: 240, h: 120}}));
        await act(async() => { root.render(player(api)); });
        await scrub(4);
        await settle();
        expect(container.querySelector('.vimipad-revision-counter')?.textContent).toContain('4 / 6');
        expect(drawn('One')).toBe('120x60');
    });

    test('a node without a recorded size, and a legacy layout, use the automatic size', async() => {
        await mount(player(makeApi([{revision: 2, layoutjson: layout()}], layout())));
        await scrub(4);
        const automatic = drawn('Two');
        expect(automatic).toMatch(/^\d+(\.\d+)?x\d+(\.\d+)?$/);

        act(() => root.unmount());
        root = createRoot(container);
        await mount(player(makeApi([{revision: 2, layoutjson: layout({n1: {w: 240, h: 120}})}], layout())));
        await scrub(4);
        expect(drawn('One')).toBe('240x120');
        expect(drawn('Two')).toBe(automatic);
    });

    test('the live fallback for an incomplete history keeps the live sizes', async() => {
        // Without the create operations the replay cannot reproduce the map. The
        // stale history entry must not win over the live layout either.
        const api = makeApi(
            [{revision: 2, layoutjson: layout({n1: {w: 120, h: 60}})}],
            layout({n1: {w: 240, h: 120}}),
            []
        );
        await mount(player(api));
        expect(container.querySelector('.vimipad-revision-incomplete')).not.toBeNull();
        expect(drawn('One')).toBe('240x120');
    });

    test('the connector leaves the resized boundary, not the automatic one', async() => {
        await mount(player(makeApi([{revision: 2, layoutjson: layout({n1: {w: 400, h: 120}})}], layout())));
        await scrub(6);
        // The centre is at 600 and the node is 400 wide.
        expect(startX()).toBeGreaterThanOrEqual(799);
        expect(startX()).toBeLessThanOrEqual(812);
    });

    test('the read-only viewport frames the true extent', async() => {
        const width = (): number =>
            Number((container.querySelector('svg.vimipad-canvas') as SVGElement).getAttribute('viewBox')?.split(' ')[2]);
        const huge = {n1: {w: 900, h: 700}, n2: {w: 900, h: 700}};
        await mount(player(makeApi([{revision: 2, layoutjson: layout()}, {revision: 5, layoutjson: layout(huge)}], layout())));
        await scrub(4);
        const before = width();
        await scrub(5);
        expect(width()).toBeGreaterThan(before);
    });

    test('positions and sizes always come from the same record', () => {
        const history = decodeHistory([
            {revision: 5, layoutjson: '{"v":1,"pos":{"a":{"x":5,"y":5}},"size":{}}'},
            {revision: 2, layoutjson: '{"v":1,"pos":{"a":{"x":2,"y":2}},"size":{"a":{"w":20,"h":20}}}'},
        ]);
        expect(layoutAt(history, 1)).toEqual({positions: {}, sizes: {}});
        expect(layoutAt(history, 4)).toEqual({positions: {a: {x: 2, y: 2}}, sizes: {a: {w: 20, h: 20}}});
        expect(layoutAt(history, 9)).toEqual({positions: {a: {x: 5, y: 5}}, sizes: {}});
    });
});
