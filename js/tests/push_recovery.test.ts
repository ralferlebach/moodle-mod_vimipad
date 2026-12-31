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
 * The editor with a hub that comes and goes: two people, their polling, their
 * pushes, and one server. Everything but the server, the hub and the clock is
 * what the page uses.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import React, {act} from 'react';
import {createRoot, Root} from 'react-dom/client';
import {ApiClient} from '../src/api/service';
import {useCollaboration} from '../src/collab/use_collaboration';
import {CollabConfig, PolledOperation} from '../src/types';

(globalThis as unknown as {IS_REACT_ACT_ENVIRONMENT: boolean}).IS_REACT_ACT_ENVIRONMENT = true;

/** The timer asks every ten seconds, so whatever comes sooner has come by a hint. */
const INTERVAL = 10000;

/** Hub and Moodle. */
class World {
    revisions: Record<number, number> = {7: 0, 8: 0};
    hub = true;
    refused = new Set<string>();
    tokens = 0;
    connections: {topic: string; token: string; source: Source}[] = [];
    private readonly log: Record<number, PolledOperation[]> = {7: [], 8: []};

    change(workspaceid = 7): number {
        const revision = ++this.revisions[workspaceid];
        this.log[workspaceid].push({revision, operationtype: 'node_create', payloadjson: '{}', userid: 9});
        this.connections.filter(({topic}) => topic === `map/${workspaceid}`)
            .forEach(({source}) => source.onmessage?.({data: JSON.stringify({revision})}));
        return revision;
    }

    stop(): void {
        this.hub = false;
        [...this.connections].forEach(({source}) => source.onerror?.({}));
        // Whoever has not closed its own connection would still be here.
        expect(this.connections).toEqual([]);
    }

    push(workspaceid: number): object {
        return {pushenabled: 1, pushendpoint: 'https://hub.test/hub', pushtopic: `map/${workspaceid}`, pushtoken: `token${++this.tokens}`};
    }

    transport = (who: string) => async(method: string, args: Record<string, unknown>): Promise<unknown> => {
        if (this.refused.has(who)) {
            throw Object.assign(new Error('No access'), {errorcode: 'nopermissions'});
        }
        const id = Number(args.workspaceid);
        if (method === 'mod_vimipad_get_push_subscription') {
            return this.push(id);
        }
        const operations = this.log[id].filter(({revision}) => revision > Number(args.sincerevision));
        return {revision: this.revisions[id], locked: 0, profile: 'conceptmap', operations, hasmore: false, layoutjson: '', leases: []};
    };
}

let world: World;

class Source {
    onopen: ((ev: unknown) => void) | null = null;
    onmessage: ((ev: {data: string}) => void) | null = null;
    onerror: ((ev: unknown) => void) | null = null;

    constructor(url: string) {
        const token = document.cookie.match(/mercureAuthorization=(\w+)/)?.[1] ?? '';
        setTimeout(() => {
            if (world.hub) {
                world.connections.push({topic: decodeURIComponent(url.split('topic=')[1]), token, source: this});
                this.onopen?.({});
            } else {
                this.onerror?.({});
            }
        }, 5);
    }

    close(): void {
        world.connections = world.connections.filter(({source}) => source !== this);
    }
}

/** Somebody with the map open. */
class Person {
    applied: number[] = [];
    errors: string[] = [];
    private readonly host = document.createElement('div');
    private readonly root: Root = createRoot(this.host);
    private readonly api: ApiClient;

    constructor(who: string, private readonly push = true) {
        this.api = new ApiClient(world.transport(who), 3);
    }

    async open(workspaceid: number): Promise<void> {
        const collab = {
            pollinterval: INTERVAL, pollmin: INTERVAL, pollmax: INTERVAL, polladaptive: 0, leasetimeout: 30,
            ...(this.push ? world.push(workspaceid) : {pushenabled: 0, pushendpoint: ''}),
        } as CollabConfig;
        const Editor = (): React.ReactElement => {
            useCollaboration(this.api, workspaceid, 1, collab, ops => { this.applied.push(...ops.map(({revision}) => revision)); },
                undefined, undefined, error => { this.errors.push(error.message); }, world.revisions[workspaceid]);
            return React.createElement('div');
        };
        await act(async() => { this.root.render(React.createElement(Editor, {key: workspaceid})); });
    }

    async close(): Promise<void> {
        await act(async() => { this.root.unmount(); });
    }
}

const pass = (ms: number): Promise<void> => act(async() => { await jest.advanceTimersByTimeAsync(ms); });
const global = globalThis as unknown as Record<string, unknown>;
let people: Person[];
const join = async(who: string, workspaceid = 7, push = true): Promise<Person> => {
    const person = new Person(who, push);
    people.push(person);
    await person.open(workspaceid);
    await pass(10);
    return person;
};

beforeEach(() => {
    jest.useFakeTimers();
    world = new World();
    people = [];
    global.EventSource = Source;
});

afterEach(async() => {
    for (const person of people) {
        await person.close();
    }
    expect(world.connections).toEqual([]);
    // React has something left to do. Nobody who has left asks or tries for anything any more.
    await pass(100);
    expect(jest.getTimerCount()).toBe(0);
    jest.useRealTimers();
    delete global.EventSource;
});

test('two people keep their maps through several breakdowns, and get hints again without loading the page', async() => {
    const [one, other] = [await join('one'), await join('other')];
    expect(world.connections).toHaveLength(2);
    world.change();
    await pass(5);
    expect([one.applied, other.applied]).toEqual([[1], [1]]);

    for (let round = 0; round < 3; round++) {
        world.stop();
        const before = one.applied.length;
        const missed = world.change();
        await pass(100);
        expect(one.applied).toHaveLength(before);
        await pass(INTERVAL);
        expect(one.applied).toEqual(other.applied);
        expect(one.applied[one.applied.length - 1]).toBe(missed);
        world.hub = true;
        // What happens right before there is a connection again is asked for as soon as there is one.
        const late = world.change();
        await pass(60000);
        expect(world.connections).toHaveLength(2);
        expect(one.applied[one.applied.length - 1]).toBe(late);
        const hinted = world.change();
        await pass(5);
        expect([one, other].map(({applied}) => applied[applied.length - 1])).toEqual([hinted, hinted]);
    }
    const all = Array.from({length: world.revisions[7]}, (_, i) => i + 1);
    expect([one.applied, other.applied]).toEqual([all, all]);
    expect(new Set(world.connections.map(({token}) => token)).size).toBe(2);
});

test('while the hub is away, nobody asks for a token more than about once a minute', async() => {
    await join('one');
    world.stop();
    await pass(130000);
    const before = world.tokens;
    await pass(600000);
    expect(world.tokens - before).toBeGreaterThanOrEqual(9);
    expect(world.tokens - before).toBeLessThanOrEqual(21);
});

test('whoever may no longer read the map gets no hints either, and gets them again with the right', async() => {
    const one = await join('one');
    await join('other');
    world.refused.add('one');
    await pass(INTERVAL);
    expect(one.errors).toContain('No access');
    expect(world.connections).toHaveLength(1);
    const tokens = world.tokens;
    await pass(300000);
    expect(world.tokens).toBe(tokens);
    expect(world.connections).toHaveLength(1);
    world.refused.clear();
    world.change();
    await pass(INTERVAL + 5000);
    expect(world.connections).toHaveLength(2);
    expect(one.applied).toEqual([1]);
});

test('refused in the middle of a breakdown: no connection with the old token', async() => {
    await join('one');
    world.stop();
    world.refused.add('one');
    world.hub = true;
    await pass(300000);
    expect(world.connections).toEqual([]);
});

test('with another group there is one connection, to its map', async() => {
    const one = await join('one');
    await one.open(8);
    await pass(10);
    expect(world.connections.map(({topic}) => topic)).toEqual(['map/8']);
    world.stop();
    await one.open(7);
    world.hub = true;
    await pass(60000);
    expect(world.connections.map(({topic}) => topic)).toEqual(['map/7']);
    world.change(8);
    await pass(INTERVAL);
    expect(one.applied).toEqual([]);
});

test('a page that is left lets go of the connection, and has one again when it comes back', async() => {
    await join('one');
    await act(async() => { window.dispatchEvent(new Event('pagehide')); });
    expect(world.connections).toEqual([]);
    expect(document.cookie).not.toContain('token');
    await pass(INTERVAL + 5000);
    expect(world.connections).toHaveLength(1);
});

test('without push there is polling alone, whatever the hub does', async() => {
    const one = await join('one', 7, false);
    world.change();
    await pass(INTERVAL);
    expect(one.applied).toEqual([1]);
    await pass(100000);
    expect([world.connections, world.tokens]).toEqual([[], 0]);
});
