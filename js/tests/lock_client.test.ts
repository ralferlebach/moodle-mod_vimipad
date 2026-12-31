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

import {LockClient} from '../src/collab/lock_client';

describe('LockClient', () => {
    test('acquire calls the acquire_lock function and reports success', async () => {
        const transport = jest.fn(async () => ({acquired: true, userid: 1, timeexpires: 100}));
        const client = new LockClient({cmid: 1, workspaceid: 2, transport});
        const ok = await client.acquire('node', 'n1');
        expect(ok).toBe(true);
        expect(transport).toHaveBeenCalledWith('mod_vimipad_acquire_lock',
            {cmid: 1, workspaceid: 2, targettype: 'node', targetstableid: 'n1'});
    });

    test('acquire reports failure when the element is held by someone else', async () => {
        const transport = jest.fn(async () => ({acquired: false, userid: 99, timeexpires: 100}));
        const client = new LockClient({cmid: 1, workspaceid: 2, transport});
        expect(await client.acquire('node', 'n1')).toBe(false);
    });

    test('release calls the release_lock function', async () => {
        const transport = jest.fn(async () => ({status: true}));
        const client = new LockClient({cmid: 1, workspaceid: 2, transport});
        await client.release('node', 'n1');
        expect(transport).toHaveBeenCalledWith('mod_vimipad_release_lock',
            {cmid: 1, workspaceid: 2, targettype: 'node', targetstableid: 'n1'});
    });

    test('renew calls the renew_lock function', async () => {
        const transport = jest.fn(async () => ({acquired: true, userid: 1, timeexpires: 200}));
        const client = new LockClient({cmid: 1, workspaceid: 2, transport});
        expect(await client.renew('node', 'n1')).toBe(true);
        expect(transport).toHaveBeenCalledWith('mod_vimipad_renew_lock',
            {cmid: 1, workspaceid: 2, targettype: 'node', targetstableid: 'n1'});
    });

    test('a held lock is renewed by the heartbeat tick', async () => {
        const transport = jest.fn(async () => ({acquired: true, userid: 1, timeexpires: 200}));
        const client = new LockClient({cmid: 1, workspaceid: 2, transport});
        await client.acquire('node', 'n1');
        transport.mockClear();
        await client.heartbeat();
        expect(transport).toHaveBeenCalledWith('mod_vimipad_renew_lock',
            {cmid: 1, workspaceid: 2, targettype: 'node', targetstableid: 'n1'});
    });

    test('after release the heartbeat no longer renews', async () => {
        const transport = jest.fn(async () => ({acquired: true, userid: 1, timeexpires: 200, status: true}));
        const client = new LockClient({cmid: 1, workspaceid: 2, transport});
        await client.acquire('node', 'n1');
        await client.release('node', 'n1');
        transport.mockClear();
        await client.heartbeat();
        expect(transport).not.toHaveBeenCalled();
    });

    test('tracks whether the client currently holds a given element', async () => {
        const transport = jest.fn(async () => ({acquired: true, userid: 1, timeexpires: 200}));
        const client = new LockClient({cmid: 1, workspaceid: 2, transport});
        expect(client.holds('node', 'n1')).toBe(false);
        await client.acquire('node', 'n1');
        expect(client.holds('node', 'n1')).toBe(true);
    });

    test('swallows errors and treats acquire failure as not held', async () => {
        const transport = jest.fn(async () => { throw new Error('network'); });
        let errored = false;
        const client = new LockClient({
            cmid: 1, workspaceid: 2, transport,
            onError: () => { errored = true; },
        });
        expect(await client.acquire('node', 'n1')).toBe(false);
        expect(errored).toBe(true);
        expect(client.holds('node', 'n1')).toBe(false);
    });
});

test('a short press: the lease is given back only after it has been given', async () => {
    const order: string[] = [];
    const answers: (() => void)[] = [];
    const client = new LockClient({cmid: 1, workspaceid: 2, transport: (method, args) => {
        order.push(`${method.replace('mod_vimipad_', '')} ${args.targetstableid}`);
        return new Promise(resolve => { answers.push(() => resolve({acquired: true, userid: 1, timeexpires: 9})); });
    }});
    const taken = client.acquire('node', 'a');
    const given = client.release('node', 'a');
    const other = client.release('node', 'b');
    // Two requests can arrive in any order. A lease that is asked for last would stay, and be renewed for ever.
    expect(order).toEqual(['acquire_lock a', 'release_lock b']);
    const again = client.acquire('node', 'a');
    answers[0]();
    await taken;
    await Promise.resolve();
    expect(order).toEqual(['acquire_lock a', 'release_lock b', 'release_lock a']);
    expect(client.holdsAny()).toBe(false);
    answers[2]();
    await given;
    await Promise.resolve();
    expect(order).toHaveLength(4);
    answers[3]();
    expect(await again).toBe(true);
    expect(client.holds('node', 'a')).toBe(true);
    answers[1]();
    await other;
});
