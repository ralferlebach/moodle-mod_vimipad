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
 * The clock of the revision player.
 *
 * The steps of a film come at the intervals at which they were made. Intervals of up to a minute
 * are the pace of the work, and the speed applies to them. Anything longer is a break: a pause
 * of the chosen length takes its place, whatever the speed.
 *
 * The clock goes from one step to the very next one, also where no time is between them, so that
 * neither a speed nor a shortened pause can leave one out. The time comes from the host, so that
 * a test needs no waiting.
 *
 * @module     mod_vimipad/graph/playback_clock
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/** The speeds, as multiples of the original pace. */
export const SPEEDS = [1, 2, 4, 8, 16, 32] as const;

/** One of the speeds. */
export type Speed = (typeof SPEEDS)[number];

/** What takes the place of a break: so many seconds, or as many as the break deserves. */
export const PAUSES = [0, 1, 3, 'flexible'] as const;

/** One of the choices for breaks. */
export type Pause = (typeof PAUSES)[number];

/** The longest interval, in seconds, that is still played at the original pace. */
export const LONGEST_INTERVAL = 60;

const HOUR = 3600;
const DAY = 24 * HOUR;

/**
 * How long the pause for a break is.
 *
 * @param seconds How long the break was. Only the time that went by counts, not the calendar.
 * @param pause The choice.
 * @returns The pause in seconds.
 */
export function pauseFor(seconds: number, pause: Pause): number {
    if (pause !== 'flexible') {
        return pause;
    }
    if (seconds < HOUR) {
        return 0;
    }
    if (seconds < DAY) {
        return 1;
    }
    return seconds < 7 * DAY ? 2 : 3;
}

/** Where the clock gets its time from. */
export interface TimeSource {
    now: () => number;
    set: (callback: () => void, ms: number) => number;
    clear: (id: number) => void;
}

/** The time of the browser. */
export const browserTime: TimeSource = {
    now: () => performance.now(),
    set: (callback, ms) => window.setTimeout(callback, ms),
    clear: id => window.clearTimeout(id),
};

/** Shows the steps of a film at the right moment. */
export class PlaybackClock {
    private at = 0;
    private speed: Speed = 1;
    private pause: Pause = 'flexible';
    private timer: number | null = null;
    /** When the time that has gone by was last added up. */
    private since = 0;
    /** How much of the present wait is over: original time for an interval, real time for a break. */
    private over = 0;

    /**
     * Set the clock up. It does not run yet.
     *
     * @param times When every picture came about, in seconds.
     * @param onChange Called with the picture to show, and whether the film runs.
     * @param time The source of the time.
     */
    constructor(
        private readonly times: number[],
        private readonly onChange: (at: number, playing: boolean) => void,
        private readonly time: TimeSource = browserTime
    ) {
    }

    /** Whether the film runs. */
    get playing(): boolean {
        return this.timer !== null;
    }

    /** Run, from the start if the end has been reached. */
    play(): void {
        if (this.playing || this.times.length < 2) {
            return;
        }
        if (this.at >= this.times.length - 1) {
            this.at = 0;
            this.over = 0;
        }
        this.since = this.time.now();
        this.wait();
        this.onChange(this.at, true);
    }

    /** Stop. The rest of the present wait is kept for when it goes on. */
    stop(): void {
        this.halt();
        this.onChange(this.at, false);
    }

    /**
     * Go to a picture. A film that runs goes on from there.
     *
     * @param at The picture.
     */
    goTo(at: number): void {
        const running = this.playing;
        this.halt();
        this.at = Math.max(0, Math.min(Math.round(at), this.times.length - 1));
        this.over = 0;
        if (running && this.at < this.times.length - 1) {
            this.wait();
        }
        this.onChange(this.at, this.playing);
    }

    /**
     * Change the speed. What is left of the present interval is played at the new one.
     *
     * @param speed The speed.
     */
    setSpeed(speed: Speed): void {
        this.adjust(() => { this.speed = speed; });
    }

    /**
     * Change what takes the place of breaks.
     *
     * @param pause The choice.
     */
    setPause(pause: Pause): void {
        this.adjust(() => { this.pause = pause; });
    }

    /** Stop for good, without telling anybody. */
    dispose(): void {
        this.halt();
    }

    /** Change a setting while time goes by. */
    private adjust(change: () => void): void {
        const running = this.playing;
        this.halt();
        change();
        if (running) {
            this.wait();
        }
    }

    /** Add up the time that has gone by and take the timer away. */
    private halt(): void {
        if (this.timer !== null) {
            this.time.clear(this.timer);
            this.timer = null;
            this.count();
        }
    }

    private count(): void {
        const now = this.time.now();
        this.over += Math.max(0, now - this.since) * (this.interval() <= LONGEST_INTERVAL ? this.speed : 1);
        this.since = now;
    }

    /** The original time until the next picture, in seconds. Clocks of servers can go backwards. */
    private interval(): number {
        return Math.max(0, this.times[this.at + 1] - this.times[this.at]);
    }

    /** How long it still takes until the next picture, in milliseconds. */
    private left(): number {
        const interval = this.interval();
        return interval <= LONGEST_INTERVAL
            ? (interval * 1000 - this.over) / this.speed
            : pauseFor(interval, this.pause) * 1000 - this.over;
    }

    private wait(): void {
        this.since = this.time.now();
        this.timer = this.time.set(() => this.tick(), Math.max(0, this.left()));
    }

    private tick(): void {
        this.count();
        // Timers can be early by a fraction of a millisecond.
        if (this.left() > 0.5) {
            this.wait();
            return;
        }
        this.timer = null;
        this.at++;
        this.over = 0;
        if (this.at < this.times.length - 1) {
            this.wait();
        }
        this.onChange(this.at, this.playing);
    }
}
