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
 * Tests for the optional Mercure push client: it wakes a poll on each new
 * revision event and is a safe no-op when push is not configured.
 *
 * @module     mod_vimipad/tests/push_client
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {FIRST_WAIT, LONGEST_WAIT, PushClient, PushConfig, pushAvailable, PushOptions, EventSourceLike, STEADY}
    from '../src/collab/push_client';

class FakeES implements EventSourceLike {
    public onopen: ((ev: unknown) => void) | null = null;
    public onmessage: ((ev: {data: string}) => void) | null = null;
    public onerror: ((ev: unknown) => void) | null = null;
    public closed = false;
    public constructor(public readonly url: string) {}
    public emit(data: string): void {
        this.onmessage?.({data});
    }
    public close(): void {
        this.closed = true;
    }
}

const full = {pushenabled: 1, pushendpoint: 'https://hub.example/.well-known/mercure',
    pushtopic: 'vimipad/workspace/7', pushtoken: 'tok'};

describe('pushAvailable', () => {
    test('requires enabled + endpoint + topic + token', () => {
        expect(pushAvailable(full)).toBe(true);
        expect(pushAvailable({...full, pushenabled: 0})).toBe(false);
        expect(pushAvailable({...full, pushendpoint: ''})).toBe(false);
        expect(pushAvailable({...full, pushtopic: ''})).toBe(false);
        expect(pushAvailable({...full, pushtoken: ''})).toBe(false);
        expect(pushAvailable(undefined)).toBe(false);
    });
});

describe('PushClient', () => {
    test('subscribes to the topic, sets the auth cookie, and wakes on new revisions', () => {
        let made: FakeES | null = null;
        const cookies: string[] = [];
        const woken: number[] = [];
        const client = new PushClient(
            full,
            (r) => woken.push(r),
            (url) => { made = new FakeES(url); return made; },
            (v) => cookies.push(v)
        );
        client.start();

        expect(made).not.toBeNull();
        const es = made as unknown as FakeES;
        expect(es.url).toContain('topic=vimipad%2Fworkspace%2F7');
        expect(cookies[0]).toContain('mercureAuthorization=tok');

        es.emit(JSON.stringify({revision: 5}));
        es.emit(JSON.stringify({revision: 5})); // not newer -> ignored
        es.emit(JSON.stringify({revision: 8}));
        es.emit(JSON.stringify({revision: 3})); // stale -> ignored
        expect(woken).toEqual([5, 8]);

        client.stop();
        expect(es.closed).toBe(true);
    });

    test('is a no-op when push is unavailable (factory never called)', () => {
        let called = false;
        const client = new PushClient(
            {...full, pushenabled: 0},
            () => undefined,
            () => { called = true; return new FakeES('x'); },
            () => undefined
        );
        client.start();
        expect(called).toBe(false);
    });

    test('malformed event data does not wake or throw', () => {
        let made: FakeES | null = null;
        const woken: number[] = [];
        const client = new PushClient(full, (r) => woken.push(r),
            (url) => { made = new FakeES(url); return made; }, () => undefined);
        client.start();
        (made as unknown as FakeES).emit('not json');
        expect(woken).toEqual([]);
    });
});

describe('a connection that is lost', () => {
    let time: number;
    let timers: Map<number, {fn: () => void; at: number}>;
    let made: FakeES[];
    let cookies: string[];
    let woken: number[];
    let asked: number;
    let answer: () => Promise<PushConfig>;
    let back: number;
    let client: PushClient;

    /** Let the time pass until the next timer, and tell how long that was. */
    const next = async (): Promise<number> => {
        expect(timers.size).toBe(1);
        const [[handle, {fn, at}]] = [...timers];
        const waited = at - time;
        timers.delete(handle);
        time = at;
        fn();
        for (let i = 0; i < 5; i++) {
            await Promise.resolve();
        }
        return waited;
    };
    const open = (): FakeES[] => made.filter(es => !es.closed);
    const begin = (more: PushOptions = {}, config: PushConfig = full): void => {
        let handles = 0;
        client = new PushClient(config, r => woken.push(r), url => {
            made.push(new FakeES(url));
            return made[made.length - 1];
        }, v => cookies.push(v), {
            renew: () => { asked++; return answer(); }, onReconnect: () => { back++; },
            now: () => time, random: () => 1,
            schedule: (fn, ms) => { timers.set(++handles, {fn, at: time + ms}); return handles; },
            cancel: handle => { timers.delete(handle); },
            ...more,
        });
        client.start();
    };

    beforeEach(() => {
        [time, timers, made, cookies, woken, asked, back] = [0, new Map(), [], [], [], 0, 0];
        answer = async () => ({...full, pushtoken: `token${asked}`});
    });

    test('is made again with a new token, and what was missed is asked for once', async () => {
        begin();
        made[0].onopen?.({});
        expect(back).toBe(0);
        made[0].emit('{"revision":5}');
        time = 1000;
        made[0].onerror?.({});
        // The browser reports it more than once.
        made[0].onerror?.({});
        expect(open()).toEqual([]);
        expect(await next()).toBe(FIRST_WAIT);
        expect(asked).toBe(1);
        expect(open()).toHaveLength(1);
        expect(cookies[cookies.length - 1]).toContain('mercureAuthorization=token1');
        expect(back).toBe(0);
        made[1].onopen?.({});
        made[1].onopen?.({});
        expect(back).toBe(1);
        // The hub repeats what it has said, then comes something new. The old connection has no say any more.
        made[1].emit('{"revision":5}');
        made[0].emit('{"revision":9}');
        made[1].emit('{"revision":6}');
        expect(woken).toEqual([5, 6]);
        expect(timers.size).toBe(0);
    });

    test('the distances grow up to a limit and are scattered', async () => {
        begin();
        const waits: number[] = [];
        for (let i = 0; i < 9; i++) {
            open()[0].onerror?.({});
            expect(open()).toEqual([]);
            waits.push(await next());
            expect(open()).toHaveLength(1);
        }
        expect(waits).toEqual([2, 4, 8, 16, 32, 60, 60, 60, 60].map(s => s * 1000));
        expect(waits[8]).toBe(LONGEST_WAIT);
        client.stop();

        made = [];
        begin({random: () => 0});
        open()[0].onerror?.({});
        expect(await next()).toBe(FIRST_WAIT / 2);
    });

    test('a connection that has lasted begins with a short wait again, one that breaks at once does not', async () => {
        begin();
        for (const [lasted, wait] of [[0, 2000], [STEADY - 1, 4000], [STEADY, 2000], [0, 4000]]) {
            open()[0].onopen?.({});
            time += lasted;
            open()[0].onerror?.({});
            expect(await next()).toBe(wait);
        }
    });

    test('without an answer of Moodle there is no connection with the old token, but another attempt', async () => {
        begin();
        answer = async () => { throw new Error('offline'); };
        made[0].onerror?.({});
        await next();
        await next();
        expect([asked, made.length, timers.size]).toEqual([2, 1, 1]);
        answer = async () => ({...full, pushtoken: 'late'});
        await next();
        expect(open()).toHaveLength(1);
    });

    test('once push is switched off, or without a way to a new token, that was it', async () => {
        begin();
        answer = async () => ({pushenabled: 0, pushendpoint: '', pushtopic: '', pushtoken: ''});
        made[0].onerror?.({});
        await next();
        client.resume();
        expect([made.length, timers.size]).toEqual([1, 0]);
        begin({renew: undefined});
        made[1].onerror?.({});
        expect([open().length, timers.size]).toEqual([0, 0]);
    });

    test('push that is off is never asked for', () => {
        begin({}, {...full, pushenabled: 0});
        client.suspend();
        client.resume();
        client.stop();
        expect([made.length, timers.size, cookies.length]).toEqual([0, 0, 0]);
    });

    test('whoever is refused by Moodle loses the connection and the token until Moodle answers again', async () => {
        begin();
        made[0].onopen?.({});
        client.suspend();
        client.suspend();
        expect(open()).toEqual([]);
        expect(cookies[cookies.length - 1]).toMatch(/^mercureAuthorization=;.*max-age=0$/);
        expect(timers.size).toBe(0);
        client.resume();
        client.resume();
        expect(timers.size).toBe(1);
        await next();
        expect(open()).toHaveLength(1);
        // Refused while an attempt waits, or while Moodle is thinking about it.
        made[1].onerror?.({});
        client.suspend();
        expect(timers.size).toBe(0);
        client.resume();
        let say = (_: PushConfig): void => undefined;
        answer = () => new Promise(resolve => { say = resolve; });
        await next();
        client.suspend();
        say(full);
        await Promise.resolve();
        await Promise.resolve();
        expect(open()).toEqual([]);
    });

    test('nothing goes on after the end, wherever it was', async () => {
        begin();
        client.start();
        expect(made).toHaveLength(1);
        made[0].onerror?.({});
        client.stop();
        expect(timers.size).toBe(0);
        client.resume();
        client.stop();
        expect(timers.size).toBe(0);

        begin();
        let fail = (): void => undefined;
        answer = () => new Promise((_, reject) => { fail = () => reject(new Error('gone')); });
        open()[0].onerror?.({});
        await next();
        client.stop();
        fail();
        await Promise.resolve();
        await Promise.resolve();
        expect([open().length, timers.size]).toEqual([0, 0]);
        made[1].onopen?.({});
        made[1].emit('{"revision":99}');
        expect(woken).toEqual([]);
    });

    test('behind another tab an attempt waits without asking', async () => {
        let hidden = true;
        begin({paused: () => hidden});
        made[0].onerror?.({});
        await next();
        await next();
        expect([asked, timers.size]).toEqual([0, 1]);
        hidden = false;
        await next();
        expect([asked, open().length]).toEqual([1, 1]);
    });

    test('a browser without event sources does not try again', () => {
        const none = new PushClient(full, () => undefined, () => { throw new Error('none'); }, () => undefined, {
            renew: async () => full, schedule: () => { throw new Error('no timer wanted'); },
        });
        expect(() => { none.start(); none.suspend(); none.resume(); }).not.toThrow();
    });
});
