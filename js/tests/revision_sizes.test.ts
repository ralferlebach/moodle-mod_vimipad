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
 * Revision views show the recorded node sizes, not only the positions.
 *
 * The editor stores both in one layout record. Without the sizes, connectors would
 * end on boundaries that were never there.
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
import {RecordedMap} from './support/history';

(globalThis as unknown as {IS_REACT_ACT_ENVIRONMENT: boolean}).IS_REACT_ACT_ENVIRONMENT = true;

const t = (key: string): string => key;
const POS = {n1: {x: 600, y: 500}, n2: {x: 1200, y: 500}};

/** Encode a layout record with fixed positions and the given sizes. */
const layout = (size?: Record<string, {w: number; h: number}>): string =>
    JSON.stringify(size ? {v: 1, pos: POS, size} : POS);

const LIVE = {
    workspaceid: 1, revision: 6, locked: 1, profile: 'conceptmap',
    nodes: [
        {stableid: 'n1', type: 'concept', label: 'One'},
        {stableid: 'n2', type: 'concept', label: 'Two'},
    ],
    relations: [{stableid: 'r1', type: 'link', sourceid: 'n1', targetid: 'n2', label: '', direction: 1}],
    containers: [],
};

/** A server with the live map. */
const live = (livelayout: string): ApiClient =>
    new ApiClient(async () => ({...LIVE, layoutjson: livelayout}), 42, true);

type Sizes = Record<string, {w: number; h: number}>;

/** A server with a map to which two layouts were saved, one before and one after another change. */
const recorded = (first?: Sizes, second?: Sizes): ApiClient => new ApiClient(new RecordedMap().add(
    {type: 'node_create', data: LIVE.nodes[0]}, {type: 'node_create', data: LIVE.nodes[1]},
    {data: {pos: POS, size: first}}, {type: 'relation_create', data: LIVE.relations[0]},
    {type: 'node_update', data: {stableid: 'n2', label: 'Two'}}, {data: {pos: POS, size: second ?? first}},
).transport, 42, true);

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
        React.createElement(RevisionPlayer, {api, workspaceid: 1, from: 'start', to: 'now', t});

    test('the single revision view uses the recorded size', async() => {
        const api = live(layout({n1: {w: 240, h: 120}}));
        await mount(React.createElement(RevisionViewer, {api, workspaceid: 1, revision: 6, t}));
        expect(drawn('One')).toBe('240x120');
    });

    test('playback changes the size where it was recorded, and the connector with it', async() => {
        await mount(player(recorded({n1: {w: 120, h: 60}}, {n1: {w: 400, h: 120}})));
        await scrub(4);
        expect(drawn('One')).toBe('120x60');
        // The centre is at 600 and the node is 120 wide.
        expect(startX()).toBeGreaterThanOrEqual(659);
        expect(startX()).toBeLessThanOrEqual(672);
        await scrub(5);
        expect(drawn('One')).toBe('400x120');
        expect(startX()).toBeGreaterThanOrEqual(799);
        expect(startX()).toBeLessThanOrEqual(812);
    });

    test('a node without a recorded size uses the automatic one', async() => {
        await mount(player(recorded()));
        await scrub(5);
        const automatic = drawn('Two');
        expect(automatic).toMatch(/^\d+(\.\d+)?x\d+(\.\d+)?$/);
        act(() => root.unmount());
        root = createRoot(container);
        await mount(player(recorded({n1: {w: 240, h: 120}})));
        await scrub(5);
        expect(drawn('One')).toBe('240x120');
        expect(drawn('Two')).toBe(automatic);
    });

    test('the picture stands still for a whole film, with room for its largest extent', async() => {
        const view = (): string | null | undefined => container.querySelector('svg.vimipad-canvas')?.getAttribute('viewBox');
        await mount(player(recorded({}, {n1: {w: 900, h: 700}, n2: {w: 900, h: 700}})));
        const before = view();
        expect(Number(before?.split(' ')[2])).toBeGreaterThanOrEqual(1500);
        for (const at of [1, 3, 5]) {
            // eslint-disable-next-line no-await-in-loop
            await scrub(at);
            expect(view()).toBe(before);
        }
    });
});
