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
 * What reaches the browser: downloads, service calls, push, leases, debug output.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {ApiClient, createFetchTransport} from '../src/api/service';
import {
    computeContentBounds, downloadCanvasPdf, downloadCanvasPng, downloadCanvasSvg, extractMapData,
} from '../src/canvas/svg_export';
import {LockClient} from '../src/collab/lock_client';
import {PollClient} from '../src/collab/poll_client';
import {PushClient} from '../src/collab/push_client';
import {vdbg} from '../src/debug';

type Global = Record<string, unknown>;
const world = globalThis as unknown as Global;

describe('downloads', () => {
    const bounds = {x: 0, y: 0, w: 100, h: 50};
    const saved: {name: string; blob: Blob}[] = [];
    const revoked: string[] = [];
    let images: {onload: () => void; onerror: () => void; src: string}[];
    let context: Record<string, unknown> | null;
    let blob: Partial<Blob> | null;
    const blobs = new Map<string, Blob>();
    const original = world.Image;

    beforeEach(() => {
        saved.length = 0;
        revoked.length = 0;
        images = [];
        context = {fillRect: jest.fn(), drawImage: jest.fn()};
        blob = new Blob(['picture']);
        Object.assign(blob, {arrayBuffer: async () => new Uint8Array([1, 2, 3]).buffer});
        URL.createObjectURL = (made: Blob | MediaSource) => {
            const url = `blob:${blobs.size}`;
            blobs.set(url, made as Blob);
            return url;
        };
        URL.revokeObjectURL = url => { revoked.push(url); };
        world.Image = class { constructor() { images.push(this as never); } };
        jest.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(function(this: HTMLAnchorElement) {
            saved.push({name: this.download, blob: blobs.get(this.href) as Blob});
        });
        jest.spyOn(HTMLCanvasElement.prototype, 'getContext').mockImplementation(() => context as never);
        jest.spyOn(HTMLCanvasElement.prototype, 'toBlob').mockImplementation(done => done(blob as Blob));
    });
    afterEach(() => {
        jest.restoreAllMocks();
        world.Image = original;
    });

    const svg = (): SVGSVGElement => {
        const host = document.createElement('div');
        host.innerHTML = '<svg tabindex="0"><g class="vimipad-canvas-handle"></g><text>Water</text></svg>';
        return host.firstChild as SVGSVGElement;
    };

    test('an SVG is saved as it is, and its address is given back', () => {
        downloadCanvasSvg(svg(), bounds, 'map.svg', '{}');
        expect(saved.map(file => [file.name, file.blob.type])).toEqual([['map.svg', 'image/svg+xml;charset=utf-8']]);
        expect(revoked).toHaveLength(1);
    });

    test('a PNG and a PDF are painted at double size', async () => {
        downloadCanvasPng(svg(), bounds, 'map.png');
        images[0].onload();
        expect((context as {fillRect: jest.Mock}).fillRect).toHaveBeenCalledWith(0, 0, 200, 100);
        downloadCanvasPdf(svg(), bounds, 'map.pdf');
        images[1].onload();
        await Promise.resolve();
        await Promise.resolve();
        expect(saved.map(file => file.name)).toEqual(['map.png', 'map.pdf']);
        expect(saved[1].blob.type).toBe('application/pdf');
        expect(revoked).toHaveLength(4);
    });

    test.each([['PNG', downloadCanvasPng], ['PDF', downloadCanvasPdf]])(
        'a %s that cannot be painted saves nothing and leaves nothing behind', (_name, download) => {
            download(svg(), bounds, 'map');
            images[0].onerror();
            download(svg(), bounds, 'map');
            context = null;
            images[1].onload();
            context = {fillRect: jest.fn(), drawImage: jest.fn()};
            blob = null;
            download(svg(), bounds, 'map');
            images[2].onload();
            expect(saved).toEqual([]);
            expect(revoked).toHaveLength(3);
        });

    test('bounds skip what has no place; a broken file carries no map', () => {
        const nodes = [{stableid: 'a', type: 'concept', label: 'A'}, {stableid: 'b', type: 'concept', label: 'B'}];
        const boxes = [{stableid: 'c', type: 'group', label: '', geometryjson: 'broken'}];
        expect(computeContentBounds(nodes, {a: {x: 100, y: 100}}, {}, 10, bounds, boxes)).toEqual({x: 30, y: 68, w: 140, h: 64});
        expect(extractMapData('<svg')).toBeNull();
        expect(extractMapData('<svg xmlns="http://www.w3.org/2000/svg"><metadata id="vimipad-data"> </metadata></svg>')).toBeNull();
        const parser = jest.spyOn(DOMParser.prototype, 'parseFromString').mockImplementation(() => { throw new Error('no'); });
        expect(extractMapData('<svg/>')).toBeNull();
        parser.mockRestore();
    });
});

describe('service calls without Moodle\'s own loader', () => {
    const answer = (payload: unknown): jest.Mock => {
        const mock = jest.fn(async () => ({json: async () => payload}));
        world.fetch = mock;
        return mock;
    };
    beforeEach(() => { (window as unknown as Global).M = {cfg: {wwwroot: 'https://example.test', sesskey: 'a&b'}}; });
    afterEach(() => { delete (window as unknown as Global).M; delete world.fetch; });

    test('go to the Ajax service with the session key', async () => {
        const mock = answer([{error: false, data: {ok: 1}}]);
        await expect(createFetchTransport()('mod_vimipad_x', {cmid: 1})).resolves.toEqual({ok: 1});
        expect(mock.mock.calls[0][0]).toBe('https://example.test/lib/ajax/service.php?sesskey=a%26b&info=mod_vimipad_x');
        expect(mock.mock.calls[0][1].signal.aborted).toBe(false);
        expect(JSON.parse(mock.mock.calls[0][1].body)).toEqual([{index: 0, methodname: 'mod_vimipad_x', args: {cmid: 1}}]);
    });

    test('do not wait for ever', async () => {
        jest.useFakeTimers();
        const mock = jest.fn((_url: string, options: {signal: AbortSignal}) => new Promise((_done, failed) => {
            options.signal.addEventListener('abort', () => failed(new Error('aborted')));
        }));
        (globalThis as unknown as {fetch: unknown}).fetch = mock;
        const call = expect(createFetchTransport()('mod_vimipad_x', {})).rejects.toThrow('aborted');
        jest.advanceTimersByTime(60000);
        await call;
        jest.useRealTimers();
    });

    test('report a refusal in the words of the server, or at least that there was one', async () => {
        const call = (): Promise<unknown> => createFetchTransport()('x', {});
        answer([{error: true, exception: {message: 'No access'}}]);
        await expect(call()).rejects.toThrow('No access');
        answer({error: true});
        await expect(call()).rejects.toThrow('Request failed');
        answer([]);
        await expect(call()).rejects.toThrow('Request failed');
        delete (window as unknown as Global).M;
        await expect(call()).rejects.toThrow('configuration');
    });
});

test('the client pages elements, asks for journals, snapshots and history, and limits operations', async () => {
    const calls: [string, Record<string, unknown>][] = [];
    const api = new ApiClient(async (method, args) => {
        calls.push([method.replace('mod_vimipad_', ''), args]);
        return method.endsWith('elements') ? {hasmore: false, nextafterid: 0}
            : {workspaceid: 1, counts: {nodes: 1, relations: 0, containers: 0}, history: [], entries: []};
    }, 7);
    expect(await api.getWorkspace()).toMatchObject({nodes: [], relations: [], containers: []});
    await api.getJournalEntries(1);
    await api.createSnapshot(1);
    await api.getOperations(1, 9, 2, 50);
    expect(calls.pop()).toEqual(['get_operations', {cmid: 7, workspaceid: 1, torevision: 9, fromrevision: 2, limit: 50}]);
    expect(calls.pop()).toEqual(['create_snapshot', {cmid: 7, workspaceid: 1, statetoken: ''}]);
    await api.createSnapshot(1, 'ab12');
    expect(calls.pop()).toEqual(['create_snapshot', {cmid: 7, workspaceid: 1, statetoken: 'ab12'}]);
});

describe('leases', () => {
    test('a renewal or release that fails is reported, and an unheld lease is dropped', async () => {
        const errors: string[] = [];
        const client = (reply: () => unknown, onError?: (e: Error) => void): LockClient =>
            new LockClient({cmid: 1, workspaceid: 1, transport: async () => reply(), onError});
        const fail = (): never => { throw new Error('offline'); };
        const reporting = client(fail, e => errors.push(e.message));
        await expect(reporting.renew('node', 'a')).resolves.toBe(false);
        await reporting.release('node', 'a');
        expect(errors).toEqual(['offline', 'offline']);
        const silent = client(fail);
        await expect(silent.renew('node', 'a')).resolves.toBe(false);
        await expect(silent.release('node', 'a')).resolves.toBeUndefined();
        await expect(client(() => ({acquired: false})).renew('node', 'a')).resolves.toBe(false);
        await expect(client(() => ({acquired: true})).renew('node', 'a')).resolves.toBe(true);
    });
});

describe('polling', () => {
    const adaptive = {base: 10, min: 5, max: 100, adaptive: true};

    test('starts once, stops for good, also while a request is out', async () => {
        let release: (value: unknown) => void = () => undefined;
        const transport = jest.fn(() => new Promise(resolve => { release = resolve; }));
        const schedule = jest.fn(() => 1);
        const client = new PollClient({cmid: 1, workspaceid: 1, transport, adaptive, schedule, cancel: jest.fn()});
        client.start();
        client.start();
        expect(transport).toHaveBeenCalledTimes(1);
        client.stop();
        release({revision: 1, locked: 0, profile: '', operations: [], layoutjson: '', leases: []});
        await new Promise(resolve => setTimeout(resolve, 0));
        expect(schedule).not.toHaveBeenCalled();
    });

    test('an error without a listener only slows it down; a backlog speeds it up', async () => {
        let reply = async (): Promise<unknown> => { throw new Error('offline'); };
        const client = new PollClient({cmid: 1, workspaceid: 1, transport: () => reply(), adaptive});
        await client.pollOnce();
        expect(client.getInterval()).toBeGreaterThan(10);
        reply = async () => ({revision: 9, locked: 0, profile: '', layoutjson: '', layouttime: 5, leases: [], hasmore: true,
            operations: [{revision: 3, operationtype: 'x', payloadjson: '{}', userid: 1}]});
        await client.pollOnce();
        expect([client.getInterval(), client.getRevision()]).toEqual([5, 3]);
    });
});

describe('push', () => {
    const config = {pushenabled: 1, pushendpoint: 'https://hub.test/mercure', pushtopic: 't', pushtoken: 'tok'};
    afterEach(() => { delete world.EventSource; });

    test('the browser\'s own event source is used with its cookie, and an error ends it quietly', () => {
        const made: {url: string; init: unknown; close: jest.Mock; onerror: () => void}[] = [];
        world.EventSource = class {
            close = jest.fn();
            onerror = (): void => undefined;
            constructor(public url: string, public init: unknown) { made.push(this); }
        };
        const client = new PushClient(config, jest.fn());
        client.start();
        expect(document.cookie).toContain('mercureAuthorization=tok');
        expect(made[0]).toMatchObject({url: 'https://hub.test/mercure?topic=t', init: {withCredentials: true}});
        made[0].onerror();
        expect(made[0].close).toHaveBeenCalled();
        client.stop();
    });

    test('a browser without event sources, or without cookies, falls back to polling', () => {
        const wake = jest.fn();
        const client = new PushClient(config, wake, undefined, () => { throw new Error('no cookies'); });
        expect(() => client.start()).not.toThrow();
        expect(wake).not.toHaveBeenCalled();
    });

    test('an event without a revision wakes nobody', () => {
        const wake = jest.fn();
        const source = {onmessage: null as ((ev: {data: string}) => void) | null, onerror: null, close: jest.fn()};
        new PushClient(config, wake, () => source, () => undefined).start();
        source.onmessage?.({data: '{}'});
        expect(wake).not.toHaveBeenCalled();
    });
});

test('debug output is off unless asked for', () => {
    const log = jest.spyOn(console, 'log').mockImplementation(() => undefined);
    vdbg('quiet');
    (window as unknown as Global).VIMIPAD_DEBUG = true;
    vdbg('loud', 1);
    delete (window as unknown as Global).VIMIPAD_DEBUG;
    expect(log.mock.calls.map(call => call.slice(2))).toEqual([['loud', 1]]);
    log.mockRestore();
});
