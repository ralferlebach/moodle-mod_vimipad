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
 * Optional real-time push client (Mercure/SSE).
 *
 * When an administrator has configured a Mercure hub, this subscribes to the
 * per-workspace topic and, on each "new revision" event, wakes an immediate
 * poll so changes arrive without waiting for the poll interval. It is purely an
 * accelerator: if the hub is unavailable or push is off, nothing happens and the
 * normal poll loop remains the transport (the fallback). The event only carries
 * a revision number; the actual operations are still fetched through the
 * server-authoritative get_operations path, so no trust is placed in the hub.
 *
 * Server→client only — the client never publishes — so SSE (EventSource) is
 * sufficient and no WebSocket is used.
 *
 * A connection that is lost is made again without loading the page, by this client alone: the
 * browser's own repetition would use the old token for ever. Each attempt first asks Moodle for a
 * new one, which only somebody gets who may still read the map. The attempts come at growing and
 * random distances, so that a hub that starts again is not met by everybody at once. Until then
 * the poll loop goes on as before.
 *
 * @module     mod_vimipad/collab/push_client
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/** The subset of CollabConfig this client needs. */
export interface PushConfig {
    pushenabled?: number;
    pushendpoint?: string;
    pushtopic?: string;
    pushtoken?: string;
}

/**
 * Whether the given config has everything needed to attempt a push connection.
 *
 * @param config The collaboration config.
 * @returns True if push is enabled and a hub, topic and token are present.
 */
export function pushAvailable(config: PushConfig | undefined): boolean {
    return !!config
        && config.pushenabled === 1
        && !!config.pushendpoint
        && !!config.pushtopic
        && !!config.pushtoken;
}

/** Minimal EventSource shape, so tests can inject a fake. */
export interface EventSourceLike {
    onopen?: ((ev: unknown) => void) | null;
    onmessage: ((ev: {data: string}) => void) | null;
    onerror: ((ev: unknown) => void) | null;
    close(): void;
}

/** Factory for an EventSource (overridable in tests / when unsupported). */
export type EventSourceFactory = (url: string) => EventSourceLike;

/** The wait before the first attempt to connect again, in milliseconds. It doubles each time. */
export const FIRST_WAIT = 2000;

/** The longest wait between two attempts, in milliseconds. */
export const LONGEST_WAIT = 60000;

/** How long a connection has to last until the next loss counts as a first one, in milliseconds. */
export const STEADY = 30000;

/** What a client needs to connect again, and what tests replace. */
export interface PushOptions {
    /** Ask Moodle for a new token. Without it, a lost connection stays lost. */
    renew?: () => Promise<PushConfig>;
    /** Called when there is a connection again: something may have been announced meanwhile. */
    onReconnect?: () => void;
    /** Whether nobody is looking, so that an attempt can wait. */
    paused?: () => boolean;
    now?: () => number;
    schedule?: (fn: () => void, ms: number) => number;
    cancel?: (handle: number) => void;
    random?: () => number;
}

/** Default factory using the browser EventSource with credentials. */
function defaultFactory(url: string): EventSourceLike {
    // withCredentials lets the mercureAuthorization cookie reach the hub when it
    // is a separate (same-site) origin with CORS credentials enabled.
    const Ctor = (globalThis as unknown as {
        EventSource: new (u: string, init?: {withCredentials: boolean}) => EventSourceLike;
    }).EventSource;
    return new Ctor(url, {withCredentials: true});
}

/**
 * Subscribe to a workspace's push topic and wake a poll on each event.
 *
 * There is at most one of these at a time: a connection, an attempt that waits, or a request for a token.
 */
export class PushClient {
    private es: EventSourceLike | null = null;
    private lastRevision = 0;

    /** Goes up whenever something ends, so that late answers and events of the past are known as such. */
    private turn = 0;

    private handle: number | null = null;
    private running = false;
    private suspended = false;
    private attempts = 0;
    private openedAt: number | null = null;

    /**
     * @param config The collaboration config (must satisfy pushAvailable).
     * @param onWake Called with the announced revision to trigger an immediate poll.
     * @param factory EventSource factory (defaults to the browser's).
     * @param setCookie Cookie setter (defaults to document.cookie); testable.
     * @param options How to connect again.
     */
    constructor(
        private readonly config: PushConfig,
        private readonly onWake: (revision: number) => void,
        private readonly factory: EventSourceFactory = defaultFactory,
        private readonly setCookie: (value: string) => void =
            (v) => { (globalThis as unknown as {document?: {cookie: string}}).document!.cookie = v; },
        private readonly options: PushOptions = {}
    ) {}

    /**
     * Open the subscription. No-op (and safe) if push is unavailable or the
     * environment lacks EventSource; the poll loop then remains the sole path.
     *
     * @returns void
     */
    public start(): void {
        if (!this.running && pushAvailable(this.config)) {
            this.running = true;
            this.connect(this.config, false);
        }
    }

    /**
     * End the subscription until resume(), because Moodle has refused to say more about the map.
     *
     * @returns void
     */
    public suspend(): void {
        if (this.running && !this.suspended) {
            this.suspended = true;
            this.end();
            this.forgetToken();
        }
    }

    /**
     * Moodle answers again. Connects once more after suspend(), with a new token, and does nothing otherwise.
     *
     * @returns void
     */
    public resume(): void {
        if (this.running && this.suspended) {
            this.suspended = false;
            this.later();
        }
    }

    /**
     * End the subscription for good.
     *
     * @returns void
     */
    public stop(): void {
        if (this.running) {
            this.running = false;
            this.end();
            this.forgetToken();
        }
    }

    /**
     * Connect with a token.
     *
     * @param config The hub, the topic and the token.
     * @param again Whether there was a connection before.
     * @returns void
     */
    private connect(config: PushConfig, again: boolean): void {
        this.keepToken(config.pushtoken as string);
        const url = `${config.pushendpoint}?topic=${encodeURIComponent(config.pushtopic as string)}`;
        const {turn} = this;
        const current = (): boolean => turn === this.turn;
        let es: EventSourceLike;
        try {
            es = this.factory(url);
        } catch {
            // No EventSource in this browser, and there will not be one later either.
            this.running = false;
            return;
        }
        this.es = es;
        this.openedAt = null;
        es.onopen = () => {
            if (current() && this.openedAt === null) {
                this.openedAt = this.now();
                if (again) {
                    this.options.onReconnect?.();
                }
            }
        };
        es.onmessage = (ev) => {
            if (current()) {
                this.onEvent(ev.data);
            }
        };
        es.onerror = () => {
            if (current()) {
                this.end();
                this.later();
            }
        };
    }

    /**
     * Mercure reads the token from the `mercureAuthorization` cookie. The browser sends it to this
     * host name only, whatever the port, so the hub has to be there as well; a subdomain does not get it.
     *
     * @param token The token.
     * @param more Further attributes of the cookie.
     * @returns void
     */
    private keepToken(token: string, more = ''): void {
        try {
            const secure = (globalThis as unknown as {location?: {protocol: string}})
                .location?.protocol === 'https:' ? '; secure' : '';
            this.setCookie(`mercureAuthorization=${token}; path=/; samesite=lax${secure}${more}`);
        } catch {
            // Non-browser or restricted context: fall through; connect may still
            // work for an anonymous hub, otherwise it simply errors.
        }
    }

    /** The token is of no more use to this page, and nobody who uses the browser next should have it. */
    private forgetToken(): void {
        this.keepToken('', '; max-age=0');
    }

    /** Try to connect again after a while. */
    private later(): void {
        if (!this.options.renew) {
            this.running = false;
            return;
        }
        const wait = Math.min(LONGEST_WAIT, FIRST_WAIT * 2 ** this.attempts);
        this.attempts++;
        // Anywhere in the second half of the wait: together with the first half it always gets longer.
        const ms = Math.round(wait * (1 + (this.options.random ?? Math.random)()) / 2);
        const schedule = this.options.schedule ?? ((fn, time) => window.setTimeout(fn, time));
        this.handle = schedule(() => {
            this.handle = null;
            if (this.options.paused?.()) {
                this.later();
            } else {
                void this.again(this.options.renew as () => Promise<PushConfig>);
            }
        }, ms);
    }

    /**
     * One attempt: a new token, and a connection with it.
     *
     * @param renew Asks for the token.
     * @returns When there is an answer.
     */
    private async again(renew: () => Promise<PushConfig>): Promise<void> {
        const {turn} = this;
        let config: PushConfig;
        try {
            config = await renew();
        } catch {
            // Moodle does not answer, or refuses. The poll loop tells the person if there is anything to tell.
            if (turn === this.turn) {
                this.later();
            }
            return;
        }
        if (turn !== this.turn) {
            return;
        }
        if (pushAvailable(config)) {
            this.connect(config, true);
        } else {
            // Push has been switched off.
            this.running = false;
        }
    }

    /**
     * Handle one SSE payload: `{"revision": N}`. Wakes a poll when N advances.
     *
     * @param data The raw event data.
     * @returns void
     */
    private onEvent(data: string): void {
        let revision = 0;
        try {
            revision = Number((JSON.parse(data) as {revision?: number}).revision) || 0;
        } catch {
            return;
        }
        if (revision > this.lastRevision) {
            this.lastRevision = revision;
            this.onWake(revision);
        }
    }

    /** Close the connection, and forget whatever is on its way. */
    private end(): void {
        this.turn++;
        if (this.openedAt !== null && this.now() - this.openedAt >= STEADY) {
            this.attempts = 0;
        }
        this.openedAt = null;
        if (this.handle !== null) {
            (this.options.cancel ?? clearTimeout)(this.handle);
            this.handle = null;
        }
        const {es} = this;
        this.es = null;
        try {
            es?.close();
        } catch {
            // It is of no more interest.
        }
    }

    private now(): number {
        return (this.options.now ?? Date.now)();
    }
}
