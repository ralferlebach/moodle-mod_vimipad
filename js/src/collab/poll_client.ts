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
 * Collaboration poll client.
 *
 * Drives the polling loop: it asks the server for changes since the revision it
 * last saw, forwards new operations and presence (leases) to callbacks, and
 * adapts the interval from measured round-trip time and whether anything
 * changed. Timers and transport are injected so the loop is unit testable; the
 * pure interval maths live in ./adaptive.
 *
 * @module     mod_vimipad/collab/poll_client
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {AdaptiveConfig, nextInterval} from './adaptive';
import {Lease, PolledOperation, PollResult, ServiceTransport} from '../types';

/**
 * The least time between two requests that hints bring about, in milliseconds. The first hint is followed at
 * once. If many people write at the same moment, one more request fetches all the rest together.
 */
export const HINT_GAP = 1000;

/**
 * The same as a multiple of the time that the last answer took. A server that answers slowly has too much to do
 * already: nobody keeps it busy for more than a fifth of the time because of hints.
 */
export const HINT_STRAIN = 4;

/** Options for constructing a PollClient. */
export interface PollClientOptions {
    cmid: number;
    workspaceid: number;
    transport: ServiceTransport;
    adaptive: AdaptiveConfig;
    onOperations?: (operations: PolledOperation[]) => void;
    onPresence?: (leases: Lease[]) => void;
    /** Called with the current layout JSON each poll (positions + sizes). */
    onLayout?: (layoutjson: string) => void;
    /** Called each poll with workspace-level state (lock status, active profile). */
    onWorkspaceState?: (state: {locked: number; profile: string}) => void;
    onError?: (error: Error) => void;
    /** Tells whether a layout of our own was saved meanwhile, see ApiClient.layoutMark(). */
    layoutMark?: () => number | null;
    /** Whether nobody is looking, so that there is no need to ask. */
    paused?: () => boolean;
    /** Clock, injectable for tests. Defaults to Date.now. */
    now?: () => number;
    /** Timer scheduler, injectable for tests. Defaults to setTimeout. */
    schedule?: (fn: () => void, ms: number) => number;
    /** Timer canceller, injectable for tests. Defaults to clearTimeout. */
    cancel?: (handle: number) => void;
}

/**
 * Polls poll_changes on an adaptive interval and dispatches results.
 */
export class PollClient {
    /** @type {PollClientOptions} */
    private readonly opts: PollClientOptions;

    /** @type {number} The highest revision the client has applied. */
    private revision = 0;

    /** @type {number} The layout modification time the client last received. */
    private layoutTime = 0;

    /** @type {number} The current polling interval in milliseconds. */
    private interval: number;

    /** @type {boolean} Whether the loop is running. */
    private running = false;

    /** @type {number|null} The pending timer handle, null while a request of the loop is under way. */
    private handle: number | null = null;

    /** When the pending timer is due. */
    private due = 0;

    /** The newest revision that a hint has told of since the last request began, or 0. */
    private announced = 0;

    /** When the next request because of a hint may begin. */
    private open = 0;

    /** Whether the server has more than it could send in the last answer. */
    private backlog = false;

    /**
     * @param options The client options.
     */
    constructor(options: PollClientOptions) {
        this.opts = options;
        this.interval = options.adaptive.base;
    }

    /**
     * Set the known revision (e.g. after the initial workspace load).
     *
     * @param revision The revision.
     * @returns void
     */
    public setRevision(revision: number): void {
        this.revision = revision;
    }

    /**
     * The highest revision applied so far.
     *
     * @returns The revision.
     */
    public getRevision(): number {
        return this.revision;
    }

    /**
     * The current polling interval in milliseconds.
     *
     * @returns The interval.
     */
    public getInterval(): number {
        return this.interval;
    }

    /**
     * Override the current interval (used by tests and manual control).
     *
     * @param ms The interval in milliseconds.
     * @returns void
     */
    public setInterval(ms: number): void {
        this.interval = ms;
    }

    /**
     * Perform a single poll: fetch, dispatch, and adapt the interval.
     *
     * Never throws; transport failures go to onError so the loop survives.
     *
     * @returns A promise that resolves when the poll completes.
     */
    public async pollOnce(): Promise<void> {
        const clock = this.opts.now ?? Date.now;
        const started = clock();
        const mark = this.opts.layoutMark?.() ?? null;
        try {
            const raw = await this.opts.transport('mod_vimipad_poll_changes', {
                cmid: this.opts.cmid,
                workspaceid: this.opts.workspaceid,
                sincerevision: this.revision,
                layoutsince: this.layoutTime,
            });
            const poll = raw as PollResult;
            const rttMs = clock() - started;

            // Should two requests be under way at the same time after all, what the other
            // one has brought already is not applied again: an older change would undo a later one.
            const operations = poll.operations.filter(operation => operation.revision > this.revision);
            const hasOperations = operations.length > 0;
            if (hasOperations && this.opts.onOperations) {
                this.opts.onOperations(operations);
            }
            if (this.opts.onPresence) {
                this.opts.onPresence(poll.leases);
            }
            // Forward the layout (positions + sizes) only when it changed since
            // the last poll; the server sends an empty string when unchanged, so
            // an unchanged layout is not re-applied every tick. An answer that crossed
            // with a layout of our own is left out: it would undo on the screen what the
            // person has just moved. The next poll brings the layout as it is then.
            if (!this.opts.layoutMark || (mark !== null && this.opts.layoutMark() === mark)) {
                const outdated = typeof poll.layouttime === 'number' && poll.layouttime < this.layoutTime;
                if (poll.layoutjson && !outdated && this.opts.onLayout) {
                    this.opts.onLayout(poll.layoutjson);
                }
                if (typeof poll.layouttime === 'number' && poll.layouttime > this.layoutTime) {
                    this.layoutTime = poll.layouttime;
                }
            }
            // Forward workspace-level state (lock/profile) so a submission lock or
            // a display-type change reaches collaborators without a reload.
            if (this.opts.onWorkspaceState) {
                this.opts.onWorkspaceState({locked: poll.locked, profile: poll.profile});
            }

            // Advance the revision. With batched operations, advance only to the
            // last received operation so a later batch is not skipped; otherwise
            // catch up to the workspace's current revision.
            if (hasOperations) {
                this.revision = operations[operations.length - 1].revision;
            } else if (poll.operations.length === 0 && poll.revision > this.revision) {
                this.revision = poll.revision;
            }

            this.backlog = poll.hasmore === true;
            if (poll.hasmore) {
                // A backlog remains beyond this batch; poll again promptly.
                this.interval = this.opts.adaptive.min;
            } else {
                const changed = hasOperations || poll.leases.length > 0;
                this.interval = nextInterval(this.opts.adaptive, this.interval, {changed, rttMs});
            }
        } catch (e) {
            if (this.opts.onError) {
                this.opts.onError(e as Error);
            }
            // Back off on error the same way as a slow poll.
            this.interval = nextInterval(this.opts.adaptive, this.interval, {changed: false, rttMs: this.interval});
        }
    }

    /**
     * Start the polling loop.
     *
     * @returns void
     */
    public start(): void {
        if (this.running) {
            return;
        }
        this.running = true;
        this.loop();
    }

    /**
     * Stop the polling loop.
     *
     * @returns void
     */
    public stop(): void {
        this.running = false;
        this.unschedule();
    }

    /**
     * Ask now instead of waiting for the interval, unless a request is under way anyway.
     *
     * @returns void
     */
    public wake(): void {
        if (this.handle !== null) {
            this.unschedule();
            this.interval = this.opts.adaptive.base;
            this.loop();
        }
    }

    /**
     * There is something new, as the push service says. It is fetched at once, unless we have it already or are
     * fetching it: there is one request at a time, and because of hints there are fewer the slower the server
     * is, see HINT_GAP and HINT_STRAIN. The timer begins anew after it.
     *
     * @param revision The announced revision. Without it, something may have been missed.
     * @returns void
     */
    public hint(revision = Infinity): void {
        if (!this.running || revision <= this.revision) {
            return;
        }
        this.announced = Math.max(this.announced, revision);
        if (this.handle !== null) {
            this.follow();
        }
    }

    /** Fetch what has been announced, as soon as the last such request is long enough ago. */
    private follow(): void {
        const now = (this.opts.now ?? Date.now)();
        const wait = this.open - now;
        if (wait <= 0) {
            this.unschedule();
            this.loop();
        } else if (this.handle === null || now + wait < this.due) {
            this.schedule(wait);
        }
    }

    /**
     * Internal loop step: poll, then schedule the next poll after the interval.
     *
     * @returns void
     */
    private loop(): void {
        this.handle = null;
        if (this.opts.paused?.()) {
            this.interval = this.opts.adaptive.max;
            this.announced = 0;
            this.next();
            return;
        }
        const clock = this.opts.now ?? Date.now;
        const began = clock();
        const hinted = this.announced > this.revision;
        // The answer contains whatever has been announced until now. Only what comes in the meantime counts again.
        this.announced = 0;
        void this.pollOnce().then(() => {
            if (hinted) {
                const now = clock();
                this.open = Math.max(began + HINT_GAP, now + HINT_STRAIN * (now - began));
                // The next change will be announced as well, so there is no reason for the timer to hurry.
                if (!this.backlog) {
                    this.interval = Math.max(this.interval, this.opts.adaptive.base);
                }
            }
            this.next();
        });
    }

    /**
     * Schedule the next step, unless the client was stopped meanwhile.
     *
     * @returns void
     */
    private next(): void {
        if (!this.running) {
            return;
        }
        if (this.announced > this.revision) {
            this.follow();
        } else {
            this.schedule(this.interval);
        }
    }

    /**
     * Set the one timer.
     *
     * @param ms The time until the next step.
     * @returns void
     */
    private schedule(ms: number): void {
        this.unschedule();
        this.due = (this.opts.now ?? Date.now)() + ms;
        this.handle = (this.opts.schedule ?? ((fn, time) => window.setTimeout(fn, time)))(() => this.loop(), ms);
    }

    /** Take the timer back. */
    private unschedule(): void {
        if (this.handle !== null) {
            (this.opts.cancel ?? clearTimeout)(this.handle);
            this.handle = null;
        }
    }
}
