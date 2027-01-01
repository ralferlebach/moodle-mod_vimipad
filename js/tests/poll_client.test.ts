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

import {ApiClient} from '../src/api/service';
import {PollClient} from '../src/collab/poll_client';
import {PollResult} from '../src/types';

/** Build a poll result with sensible defaults. */
const result = (over: Partial<PollResult> = {}): PollResult => ({
    revision: 0,
    locked: 0,
    profile: 'conceptmap',
    operations: [],
    layoutjson: '',
    leases: [],
    ...over,
});

describe('PollClient', () => {
    test('calls poll_changes with the current known revision', async () => {
        const calls: Array<Record<string, unknown>> = [];
        const transport = jest.fn(async (_m: string, args: Record<string, unknown>) => {
            calls.push(args);
            return result({revision: 3});
        });
        const client = new PollClient({
            cmid: 1, workspaceid: 2, transport,
            adaptive: {min: 1000, max: 10000, base: 1000, adaptive: true},
        });
        client.setRevision(3);
        await client.pollOnce();
        expect(transport).toHaveBeenCalledWith('mod_vimipad_poll_changes',
            {cmid: 1, workspaceid: 2, sincerevision: 3, layoutsince: 0});
    });

    test('emits operations from the poll to the onOperations callback', async () => {
        const ops = [{revision: 4, operationtype: 'node_create', payloadjson: '{}', userid: 9}];
        const transport = jest.fn(async () => result({revision: 4, operations: ops}));
        const received: unknown[] = [];
        const client = new PollClient({
            cmid: 1, workspaceid: 2, transport,
            adaptive: {min: 1000, max: 10000, base: 1000, adaptive: true},
            onOperations: (o) => received.push(...o),
        });
        await client.pollOnce();
        expect(received).toHaveLength(1);
        expect(client.getRevision()).toBe(4);
    });

    test('two requests at the same time, by the timer and by a hint, apply every change once and in order', async () => {
        const op = (revision: number): {revision: number; operationtype: string; payloadjson: string; userid: number} => ({revision, operationtype: 'node_update', payloadjson: '{}', userid: 9});
        const answers: ((value: unknown) => void)[] = [];
        const received: number[][] = [];
        const layouts: string[] = [];
        const client = new PollClient({
            cmid: 1, workspaceid: 2, transport: () => new Promise(resolve => { answers.push(resolve); }),
            adaptive: {min: 500, max: 10000, base: 1000, adaptive: true},
            onOperations: operations => received.push(operations.map(({revision}) => revision)),
            onLayout: json => layouts.push(json),
        });
        client.setRevision(3);
        const [timer, hint, late] = [client.pollOnce(), client.pollOnce(), client.pollOnce()];
        answers[1](result({revision: 5, operations: [op(4), op(5)], layoutjson: 'new', layouttime: 20}));
        await hint;
        // The one that has been asked first answers last, and knows less.
        answers[0](result({revision: 4, operations: [op(4)], layoutjson: 'old', layouttime: 10}));
        await timer;
        expect(client.getRevision()).toBe(5);
        answers[2](result({revision: 9, operations: [op(4), op(5), op(6)], hasmore: true}));
        await late;
        expect(received).toEqual([[4, 5], [6]]);
        expect(layouts).toEqual(['new']);
        expect(client.getRevision()).toBe(6);
    });

    test('with a batch backlog, advances only to the last op and polls at min', async () => {
        const ops = [
            {revision: 11, operationtype: 'node_create', payloadjson: '{}', userid: 9},
            {revision: 12, operationtype: 'node_create', payloadjson: '{}', userid: 9},
        ];
        // The workspace is at revision 30 but only ops up to 12 were returned.
        const transport = jest.fn(async () => result({revision: 30, operations: ops, hasmore: true}));
        const client = new PollClient({
            cmid: 1, workspaceid: 2, transport,
            adaptive: {min: 500, max: 10000, base: 1000, adaptive: true},
        });
        client.setRevision(10);
        await client.pollOnce();
        // Must not skip ahead to 30; the next poll continues from the last op.
        expect(client.getRevision()).toBe(12);
        expect(client.getInterval()).toBe(500);
    });

    test('emits presence (leases) to the onPresence callback', async () => {
        const leases = [{targettype: 'node', targetstableid: 'n1', userid: 7, timeexpires: 999}];
        const transport = jest.fn(async () => result({leases}));
        let seen: unknown[] = [];
        const client = new PollClient({
            cmid: 1, workspaceid: 2, transport,
            adaptive: {min: 1000, max: 10000, base: 1000, adaptive: true},
            onPresence: (l) => { seen = l; },
        });
        await client.pollOnce();
        expect(seen).toEqual(leases);
    });

    test('emits workspace state (lock/profile) to onWorkspaceState', async () => {
        const transport = jest.fn(async () => result({locked: 1, profile: 'mindmap'}));
        let seen: {locked: number; profile: string} | null = null;
        const client = new PollClient({
            cmid: 1, workspaceid: 2, transport,
            adaptive: {min: 1000, max: 10000, base: 1000, adaptive: true},
            onWorkspaceState: (s) => { seen = s; },
        });
        await client.pollOnce();
        expect(seen).toEqual({locked: 1, profile: 'mindmap'});
    });

    test('emits the layout json to the onLayout callback', async () => {
        const layoutjson = JSON.stringify({v: 1, pos: {n1: {x: 5, y: 6}}, size: {n1: {w: 90, h: 40}}});
        const transport = jest.fn(async () => result({layoutjson}));
        let seen = '';
        const client = new PollClient({
            cmid: 1, workspaceid: 2, transport,
            adaptive: {min: 1000, max: 10000, base: 1000, adaptive: true},
            onLayout: (l) => { seen = l; },
        });
        await client.pollOnce();
        expect(seen).toBe(layoutjson);
    });

    test('skips an unchanged layout and passes layoutsince back', async () => {
        let call = 0;
        const transport = jest.fn(async (_m: string, _args: Record<string, unknown>) => {
            call++;
            return call === 1
                ? result({layoutjson: '{"v":1}', layouttime: 555})
                : result({layoutjson: '', layouttime: 555});
        });
        const layouts: string[] = [];
        const client = new PollClient({
            cmid: 1, workspaceid: 2, transport,
            adaptive: {min: 1000, max: 10000, base: 1000, adaptive: true},
            onLayout: (l) => layouts.push(l),
        });
        await client.pollOnce();
        await client.pollOnce();
        // Only the first (changed) layout is applied; the second poll sends the
        // known layout time so the server can skip re-sending it.
        expect(layouts).toEqual(['{"v":1}']);
        expect(transport).toHaveBeenLastCalledWith('mod_vimipad_poll_changes',
            {cmid: 1, workspaceid: 2, sincerevision: 0, layoutsince: 555});
    });

    test('lengthens the interval after an empty poll', async () => {
        const transport = jest.fn(async () => result());
        const client = new PollClient({
            cmid: 1, workspaceid: 2, transport,
            adaptive: {min: 1000, max: 10000, base: 1000, adaptive: true},
        });
        const before = client.getInterval();
        await client.pollOnce();
        expect(client.getInterval()).toBeGreaterThan(before);
    });

    test('shortens the interval after a poll with changes', async () => {
        const transport = jest.fn(async () => result({operations: [
            {revision: 1, operationtype: 'node_create', payloadjson: '{}', userid: 1},
        ]}));
        const client = new PollClient({
            cmid: 1, workspaceid: 2, transport,
            adaptive: {min: 1000, max: 10000, base: 4000, adaptive: true},
        });
        client.setInterval(4000);
        await client.pollOnce();
        expect(client.getInterval()).toBeLessThan(4000);
    });

    test('does not advance revision when the poll returns an older one', async () => {
        const transport = jest.fn(async () => result({revision: 2}));
        const client = new PollClient({
            cmid: 1, workspaceid: 2, transport,
            adaptive: {min: 1000, max: 10000, base: 1000, adaptive: true},
        });
        client.setRevision(5);
        await client.pollOnce();
        expect(client.getRevision()).toBe(5);
    });

    test('swallows transport errors so the loop can continue', async () => {
        const transport = jest.fn(async () => { throw new Error('network'); });
        let errored = false;
        const client = new PollClient({
            cmid: 1, workspaceid: 2, transport,
            adaptive: {min: 1000, max: 10000, base: 1000, adaptive: true},
            onError: () => { errored = true; },
        });
        await expect(client.pollOnce()).resolves.toBeUndefined();
        expect(errored).toBe(true);
    });

    describe('while the person is moving things', () => {
        const adaptive = {min: 1000, max: 10000, base: 1000, adaptive: true};
        const old = JSON.stringify({v: 1, pos: {}, size: {n1: {w: 167, h: 98}}});

        /** An API whose requests are answered by hand. */
        const byHand = (): {api: ApiClient; answer: Record<string, (value?: unknown) => void>; calls: Record<string, unknown>[]} => {
            const answer: Record<string, (value?: unknown) => void> = {};
            const calls: Record<string, unknown>[] = [];
            const api = new ApiClient((method, args) => new Promise(resolve => {
                calls.push({method, ...args});
                answer[method.replace('mod_vimipad_', '')] = resolve;
            }), 1);
            return {api, answer, calls};
        };

        test.each([
            ['saved while the question was on its way', async(save: () => Promise<void>, poll: () => Promise<void>, answer: Record<string, (value?: unknown) => void>) => {
                const polled = poll();
                const saved = save();
                answer.save_layout();
                await saved;
                return polled;
            }],
            ['asked while the layout was being saved', async(save: () => Promise<void>, poll: () => Promise<void>, answer: Record<string, (value?: unknown) => void>) => {
                const saved = save();
                const polled = poll();
                answer.save_layout();
                await saved;
                return polled;
            }],
            ['answered before the layout is saved', async(save: () => Promise<void>, poll: () => Promise<void>) => {
                const polled = poll();
                void save();
                return polled;
            }],
        ])('an old layout does not undo it: %s', async(_, order) => {
            const {api, answer, calls} = byHand();
            const seen: string[] = [];
            const client = api.createPollClient(2, adaptive, {onLayout: json => seen.push(json)});
            const polled = order(() => api.saveLayout(2, '{}'), () => client.pollOnce(), answer);
            answer.poll_changes(result({layoutjson: old, layouttime: 5}));
            await polled;
            expect(seen).toEqual([]);

            // The next answer counts again, and it is asked for from the start.
            answer.save_layout();
            await Promise.resolve();
            await Promise.resolve();
            const next = client.pollOnce();
            expect(calls[calls.length - 1]).toMatchObject({layoutsince: 0});
            answer.poll_changes(result({layoutjson: old, layouttime: 6}));
            await next;
            expect(seen).toEqual([old]);
        });

        test('a layout that could not be saved counts as well', async() => {
            const api = new ApiClient(() => Promise.reject(new Error('offline')), 1);
            await expect(api.saveLayout(2, '{}')).rejects.toThrow('offline');
            expect(api.layoutMark()).toBe(1);
        });
    });

    describe('hints', () => {
        /** A server whose answers take a while, and a client that hears of its changes. */
        const world = (took = 100): {
            client: PollClient; requests: number[]; seen: number[]; change: (told?: boolean) => void; fail: {now: boolean};
        } => {
            let revision = 0;
            const [requests, seen]: number[][] = [[], []];
            const began = Date.now();
            const fail = {now: false};
            const client = new PollClient({
                cmid: 1, workspaceid: 2, adaptive: {min: 10000, max: 10000, base: 10000, adaptive: true},
                transport: async(_method, args) => {
                    requests.push(Date.now() - began);
                    // The server reads what there is when it gets to it, not when it answers.
                    const answer = result({revision, operations: Array.from({length: revision - Number(args.sincerevision)}, (_, i) =>
                        ({revision: Number(args.sincerevision) + i + 1, operationtype: 'node_create', payloadjson: '{}', userid: 9}))});
                    await new Promise(resolve => setTimeout(resolve, took));
                    if (fail.now) {
                        throw new Error('away');
                    }
                    return answer;
                },
                onOperations: operations => seen.push(...operations.map(operation => operation.revision)),
                onError: () => undefined,
            });
            client.start();
            return {client, requests, seen, fail, change: (told = true) => {
                revision++;
                if (told) {
                    client.hint(revision);
                }
            }};
        };
        const pass = (ms: number): Promise<void> => jest.advanceTimersByTimeAsync(ms);
        beforeEach(() => { jest.useFakeTimers(); });
        afterEach(() => { jest.useRealTimers(); });

        test('one brings the change at once, and the timer begins anew', async() => {
            const {client, requests, seen, change} = world();
            await pass(4000);
            change();
            await pass(100);
            expect([requests, seen]).toEqual([[0, 4000], [1]]);
            // Ten seconds after that answer, not after the one before.
            await pass(9900);
            expect(requests).toHaveLength(2);
            await pass(200);
            expect(requests).toEqual([0, 4000, 14100]);
            client.stop();
        });

        test('many at the same time bring two requests, one after the other, and every change once', async() => {
            const {client, requests, seen, change} = world();
            await pass(4000);
            for (let i = 0; i < 20; i++) {
                change();
                await pass(30);
            }
            await pass(1000);
            expect(requests).toEqual([0, 4000, 5000]);
            expect(seen).toEqual(Array.from({length: 20}, (_, i) => i + 1));
            client.stop();
        });

        test.each([[100, 1000], [700, 3500]])('changes that go on are fetched at a distance: answers after %i ms, every %i ms', async(took, every) => {
            const {client, requests, seen, change} = world(took);
            await pass(4000);
            for (let i = 0; i < 90; i++) {
                change();
                await pass(100);
            }
            await pass(4000);
            const own = requests.slice(1);
            expect(own[0]).toBe(4000);
            // Four times as long as the answer took, but never less than a second.
            own.slice(1).forEach((at, i) => expect(at - own[i]).toBe(every));
            // The last one is not forgotten.
            expect(seen).toEqual(Array.from({length: 90}, (_, i) => i + 1));
            client.stop();
        });

        test('with hints the timer does not hurry, but a backlog is fetched quickly', async() => {
            const answers = [result({}), result({revision: 9, operations: [{revision: 1, operationtype: 'x', payloadjson: '{}', userid: 9}], hasmore: true}),
                result({revision: 9, operations: [{revision: 9, operationtype: 'x', payloadjson: '{}', userid: 9}]})];
            const client = new PollClient({
                cmid: 1, workspaceid: 2, transport: async() => answers.shift() ?? result({revision: 9}),
                adaptive: {min: 1000, max: 10000, base: 3000, adaptive: true},
            });
            client.start();
            await pass(100);
            client.hint(9);
            await pass(10);
            expect(client.getInterval()).toBe(1000);
            await pass(1000);
            expect(client.getRevision()).toBe(9);
            client.hint(10);
            await pass(1000);
            expect(client.getInterval()).toBeGreaterThanOrEqual(3000);
            client.stop();
        });

        test('one that tells nothing new brings no request, neither before nor after an answer', async() => {
            const {client, requests, seen, change} = world();
            await pass(4000);
            change();
            await pass(200);
            client.hint(1);
            // The request that is under way brings this one already.
            await pass(3000);
            change(false);
            client.wake();
            client.hint(2);
            await pass(3000);
            expect(requests).toEqual([0, 4000, 7200]);
            expect(seen).toEqual([1, 2]);
            client.stop();
        });

        test('one during a request that knows nothing of it yet brings another one right after it', async() => {
            const {client, requests, seen, change} = world(300);
            await pass(100);
            change();
            await pass(500);
            expect([requests, seen]).toEqual([[0, 300], [1]]);
            client.stop();
        });

        test('without a revision it asks in any case, as after a breakdown of the hub', async() => {
            const {client, requests, change} = world();
            await pass(4000);
            change(false);
            client.hint();
            await pass(200);
            expect(requests).toEqual([0, 4000]);
            client.stop();
            client.hint();
            await pass(20000);
            expect(requests).toHaveLength(2);
        });

        test('after a failure the timer goes on, without asking again and again', async() => {
            const {client, requests, seen, change, fail} = world();
            await pass(4000);
            fail.now = true;
            change();
            await pass(5000);
            expect(requests).toEqual([0, 4000]);
            fail.now = false;
            await pass(6000);
            expect(requests).toHaveLength(3);
            expect(seen).toEqual([1]);
            client.stop();
        });
    });

    describe('behind another tab', () => {
        test('it does not ask, and asks at once when it is seen again', async() => {
            const transport = jest.fn(async() => result());
            const timers: Array<() => void> = [];
            const cancel = jest.fn();
            let hidden = true;
            const client = new PollClient({
                cmid: 1, workspaceid: 2, transport,
                adaptive: {min: 1000, max: 10000, base: 1500, adaptive: true},
                paused: () => hidden, schedule: fn => timers.push(fn), cancel,
            });
            client.start();
            timers[0]();
            expect(transport).not.toHaveBeenCalled();
            expect(client.getInterval()).toBe(10000);

            hidden = false;
            client.wake();
            expect(cancel).toHaveBeenCalledWith(2);
            expect(transport).toHaveBeenCalledTimes(1);
            // The request is under way: waking it again asks for nothing.
            client.wake();
            expect(transport).toHaveBeenCalledTimes(1);
            await new Promise(process.nextTick);
            expect(timers).toHaveLength(3);
            client.stop();
        });
    });
});
