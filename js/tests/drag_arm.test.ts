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
 * Unit tests for canvas/drag_arm.ts: who holds something, and what is done when it is let go of.
 *
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {DragArm, DragSteps, PointerAt} from '../src/canvas/drag_arm';

const at = (clientX: number, clientY = 0, pointerId = 1): PointerAt => ({pointerId, clientX, clientY});

/** A drag with a lease whose answer the test gives, and a log of what happens. */
function take(threshold = 0): {arm: DragArm; log: string[]; steps: DragSteps; answer: (granted: boolean) => Promise<void>} {
    const log: string[] = [];
    let resolve: (granted: boolean) => void = () => undefined;
    const lease = new Promise<boolean>(done => { resolve = done; });
    const steps: DragSteps = {
        follow: ({x}) => log.push(`follow ${x}`), drop: () => log.push('drop'), click: () => log.push('click'),
        clear: () => log.push('clear'),
        lease: {acquire: () => { log.push('acquire'); return lease; }, release: () => log.push('release')},
    };
    const arm = new DragArm({dragTo: (client, tick) => tick(client), dragEnd: () => undefined});
    arm.begin(at(0), null, steps, threshold);
    return {arm, log, steps, answer: async granted => { resolve(granted); await lease; }};
}

test('a drag that is stored: once, and before the lease is given back', async () => {
    const {arm, log, answer} = take();
    await answer(true);
    arm.move(at(5));
    arm.release(at(7));
    arm.cancel(1);
    arm.move(at(9));
    arm.release(at(9));
    expect(log).toEqual(['acquire', 'follow 5', 'follow 7', 'drop', 'release', 'clear']);
});

test('a release before the answer: stored after it, or not at all', async () => {
    const granted = take();
    granted.arm.release(at(7));
    expect(granted.log).toEqual(['acquire', 'follow 7']);
    await granted.answer(true);
    expect(granted.log).toEqual(['acquire', 'follow 7', 'drop', 'release', 'clear']);
    const refused = take();
    refused.arm.release(at(7));
    await refused.answer(false);
    expect(refused.log).toEqual(['acquire', 'follow 7', 'clear']);
});

test('a refusal during the drag ends it, and nothing follows the pointer any more', async () => {
    const {arm, log, answer} = take();
    arm.move(at(5));
    await answer(false);
    arm.move(at(6));
    arm.release(at(6));
    expect(log).toEqual(['acquire', 'follow 5', 'clear']);
});

test('a click and a drag that is taken back give the lease back, whenever it comes', async () => {
    const click = take(3);
    click.arm.move(at(2));
    click.arm.release(at(2));
    await click.answer(true);
    expect(click.log).toEqual(['acquire', 'click', 'clear', 'release', 'clear']);
    const cancelled = take();
    await cancelled.answer(true);
    cancelled.arm.move(at(5));
    cancelled.arm.cancel(2);
    cancelled.arm.cancel();
    expect(cancelled.log).toEqual(['acquire', 'follow 5', 'release', 'clear']);
});

test('one pointer at a time, unless the other one can never let go', () => {
    const arm = new DragArm({dragTo: (client, tick) => tick(client), dragEnd: () => undefined});
    const steps = (log: string[]): DragSteps => ({
        follow: () => log.push('follow'), drop: () => log.push('drop'), clear: () => log.push('clear'),
    });
    const [first, second, third]: string[][] = [[], [], []];
    const target = document.body.appendChild(document.createElement('i'));
    expect(arm.begin(at(0), target, steps(first))).toBe(true);
    expect(arm.begin(at(0, 0, 2), document.body, steps(second))).toBe(false);
    arm.move(at(9, 9, 2));
    arm.release(at(9, 9, 2));
    expect([first, second]).toEqual([[], []]);
    // Somebody else has deleted what the first one holds.
    target.remove();
    expect(arm.begin(at(0, 0, 2), document.body, steps(second))).toBe(true);
    expect(first).toEqual(['clear']);
    // The same pointer comes down again: its release has gone missing.
    expect(arm.begin(at(0, 0, 2), document.body, steps(third))).toBe(true);
    arm.release(at(4, 0, 2));
    expect([second, third]).toEqual([['clear'], ['follow', 'drop', 'clear']]);
});
