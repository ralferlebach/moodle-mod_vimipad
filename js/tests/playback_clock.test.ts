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
 * The clock of the player, with a time that the test makes.
 *
 * @module     mod_vimipad/tests/playback_clock
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {browserTime, Pause, pauseFor, PAUSES, PlaybackClock, SPEEDS, TimeSource} from '../src/graph/playback_clock';

const HOUR = 3600;
const DAY = 24 * HOUR;

/** A time that goes on only when it is told to. */
class MadeTime implements TimeSource {
    at = 0;
    private timers: {id: number; due: number; callback: () => void}[] = [];
    private count = 0;
    now = (): number => this.at;
    set = (callback: () => void, ms: number): number => {
        this.timers.push({id: ++this.count, due: this.at + ms, callback});
        return this.count;
    };
    clear = (id: number): void => { this.timers = this.timers.filter(timer => timer.id !== id); };
    get waiting(): number { return this.timers.length; }

    /** Let time go by, with every timer at its moment. */
    go(ms: number): void {
        const end = this.at + ms;
        for (;;) {
            const next = [...this.timers].sort((a, b) => a.due - b.due || a.id - b.id)[0];
            if (!next || next.due > end) {
                break;
            }
            this.clear(next.id);
            this.at = next.due;
            next.callback();
        }
        this.at = end;
    }
}

/** A clock with the pictures it has shown. */
const film = (times: number[]): {clock: PlaybackClock; time: MadeTime; seen: number[]; running: () => boolean} => {
    const time = new MadeTime();
    const seen: number[] = [];
    const clock = new PlaybackClock(times, at => { if (seen[seen.length - 1] !== at) { seen.push(at); } }, time);
    return {clock, time, seen, running: () => clock.playing};
};

describe('intervals up to a minute', () => {
    test.each(SPEEDS.flatMap(speed => [1, 30, 59, 60].map(seconds => [speed, seconds] as const)))(
        'at %i×, %i s are played in proportion', (speed, seconds) => {
            const {clock, time, seen} = film([100, 100 + seconds]);
            clock.setSpeed(speed);
            clock.setPause(3);
            clock.play();
            time.go(seconds * 1000 / speed - 1);
            expect(seen).toEqual([0]);
            time.go(1);
            expect(seen).toEqual([0, 1]);
            expect(clock.playing).toBe(false);
        });
});

describe('anything longer is a pause that no speed changes', () => {
    const flexible: [number, number][] = [
        [61, 0], [HOUR - 1, 0], [HOUR, 1], [HOUR + 1, 1], [DAY - 1, 1], [DAY, 2], [DAY + 1, 2],
        [7 * DAY - 1, 2], [7 * DAY, 3], [7 * DAY + 1, 3], [400 * DAY, 3],
    ];
    const cases = SPEEDS.flatMap(speed => [
        ...([0, 1, 3] as const).flatMap(pause => [61, HOUR, 8 * DAY].map(gap => [speed, pause as Pause, gap, pause as number] as const)),
        ...flexible.map(([gap, seconds]) => [speed, 'flexible' as Pause, gap, seconds] as const),
    ]);
    test.each(cases)('at %i× with %s, %i s become %i s', (speed, pause, gap, seconds) => {
        const {clock, time, seen} = film([0, gap]);
        clock.setSpeed(speed);
        clock.setPause(pause);
        clock.play();
        if (seconds > 0) {
            time.go(seconds * 1000 - 1);
            expect(seen).toEqual([0]);
            time.go(1);
        } else {
            time.go(0);
        }
        expect(seen).toEqual([0, 1]);
    });

    test('the table on its own', () => {
        expect(flexible.map(([gap]) => pauseFor(gap, 'flexible'))).toEqual(flexible.map(([, seconds]) => seconds));
        expect(PAUSES).toEqual([0, 1, 3, 'flexible']);
        expect(SPEEDS).toEqual([1, 2, 4, 8, 16, 32]);
    });
});

test('no step is left out, whatever the speed and the pauses', () => {
    // Steps of the same second, a clock that went backwards, breaks of every kind.
    const times = [0, 0, 0, 5, 4, 65, 126, 126, HOUR * 2, DAY * 3, DAY * 30, DAY * 30];
    for (const speed of SPEEDS) {
        for (const pause of PAUSES) {
            const {clock, time, seen, running} = film(times);
            clock.setSpeed(speed);
            clock.setPause(pause);
            clock.play();
            for (let i = 0; i < 400 && running(); i++) {
                time.go(500);
            }
            expect(seen).toEqual(times.map((_, i) => i));
            expect(time.waiting).toBe(0);
        }
    }
});

test('a stopped film goes on where it was, and only the rest of the interval is left', () => {
    const {clock, time, seen} = film([0, 10, 20]);
    clock.play();
    time.go(4000);
    clock.stop();
    expect(time.waiting).toBe(0);
    time.go(HOUR * 1000);
    expect(seen).toEqual([0]);
    clock.play();
    time.go(5999);
    expect(seen).toEqual([0]);
    time.go(1);
    expect(seen).toEqual([0, 1]);
});

test('another speed holds for the rest of the interval, without a jump', () => {
    const {clock, time, seen} = film([0, 60, 120]);
    clock.play();
    time.go(30000);
    clock.setSpeed(2);
    time.go(14999);
    expect(seen).toEqual([0]);
    time.go(1);
    expect(seen).toEqual([0, 1]);
    clock.setSpeed(32);
    time.go(1875);
    expect(seen).toEqual([0, 1, 2]);
    // Any number of changes takes no time and adds none.
    const other = film([0, 32]);
    other.clock.play();
    for (let i = 0; i < 100; i++) {
        other.clock.setSpeed(SPEEDS[i % 6]);
    }
    other.clock.setSpeed(1);
    other.time.go(31999);
    expect(other.seen).toEqual([0]);
    other.time.go(1);
    expect(other.seen).toEqual([0, 1]);
});

test('a speed does nothing to a pause, and another choice counts what has gone by', () => {
    const {clock, time, seen} = film([0, DAY * 8, DAY * 16]);
    clock.play();
    time.go(1500);
    clock.setSpeed(32);
    time.go(1499);
    expect(seen).toEqual([0]);
    time.go(1);
    expect(seen).toEqual([0, 1]);
    time.go(500);
    clock.setPause(1);
    time.go(499);
    expect(seen).toEqual([0, 1]);
    time.go(1);
    expect(seen).toEqual([0, 1, 2]);
});

test('a jump begins a new interval, forwards and backwards', () => {
    const {clock, time, seen, running} = film([0, 10, 20, 30]);
    clock.play();
    time.go(9999);
    clock.goTo(2);
    time.go(9999);
    expect(seen).toEqual([0, 2]);
    clock.goTo(0);
    time.go(9999);
    expect(seen).toEqual([0, 2, 0]);
    time.go(1);
    expect(seen).toEqual([0, 2, 0, 1]);
    clock.goTo(99);
    expect(seen.pop()).toBe(3);
    expect(running()).toBe(false);
    clock.goTo(-5);
    expect(seen.pop()).toBe(0);
    expect(running()).toBe(false);
});

test('at the end it begins again', () => {
    const {clock, time, seen} = film([0, 1]);
    clock.play();
    time.go(1000);
    clock.play();
    expect(seen).toEqual([0, 1, 0]);
    clock.play();
    expect(time.waiting).toBe(1);
    clock.dispose();
    time.go(5000);
    expect(seen).toEqual([0, 1, 0]);
});

test('a still picture does not run', () => {
    const {clock, seen} = film([5]);
    clock.play();
    expect(clock.playing).toBe(false);
    expect(seen).toEqual([]);
});

test('a timer that comes too early waits for the rest', () => {
    const {clock, time, seen} = film([0, 1]);
    const set = time.set;
    time.set = (callback, ms) => set(callback, ms / 2);
    clock.play();
    time.go(990);
    expect(seen).toEqual([0]);
    time.go(10);
    expect(seen).toEqual([0, 1]);
});

test('the time of the browser', () => {
    jest.useFakeTimers();
    const rang = jest.fn();
    browserTime.clear(browserTime.set(rang, 10));
    browserTime.set(rang, 20);
    const before = browserTime.now();
    jest.advanceTimersByTime(20);
    expect(rang).toHaveBeenCalledTimes(1);
    expect(browserTime.now() - before).toBe(20);
    jest.useRealTimers();
});
