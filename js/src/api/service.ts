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
 * Typed client for the mod_vimipad external functions.
 *
 * The transport is injected so the same client works whether it is driven by
 * Moodle's core/ajax (production) or a stub (tests). This mirrors the
 * swappable-persistence-adapter decision that lets satellite plugins reuse the
 * editor.
 *
 * @module     mod_vimipad/api/service
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {ConstraintStatus, JournalEntry, Lease, PolledOperation, ServiceTransport, VimiContainer, VimiNode, VimiRelation, WorkspaceState} from '../types';
import {FilmFrame, RecordedStep} from '../graph/film';
import {AdaptiveConfig} from '../collab/adaptive';
import {PollClient} from '../collab/poll_client';
import {LockClient} from '../collab/lock_client';
import {PushConfig} from '../collab/push_client';

export interface ApplyResult {
    revision: number;
    stableid: string;
}

/** Whether a change takes back an earlier one or repeats it. */
export type ChangeOrigin = 'edit' | 'undo' | 'redo';

/** The longest wait for an answer, in milliseconds. The same as in amd/src/init.js. */
const REQUEST_TIMEOUT = 60000;

/** Web-service methods that mutate state; blocked in read-only mode. */
const WRITE_METHODS = new Set<string>([
    'mod_vimipad_apply_operation',
    'mod_vimipad_save_layout',
    'mod_vimipad_create_snapshot',
    'mod_vimipad_import_map',
    'mod_vimipad_import_map_all_groups',
    'mod_vimipad_add_journal_entry',
    'mod_vimipad_acquire_lock',
    'mod_vimipad_renew_lock',
    'mod_vimipad_release_lock',
]);

/**
 * Wrap a transport so every state-mutating call is rejected. Reads and polling
 * pass through unchanged, so a foreign map can still be viewed live.
 *
 * @param transport The underlying transport.
 * @returns A transport that blocks writes.
 */
function readonlyGuard(transport: ServiceTransport): ServiceTransport {
    return (methodname: string, args: Record<string, unknown>): Promise<unknown> => {
        if (WRITE_METHODS.has(methodname)) {
            return Promise.reject(new Error('vimipad:readonly'));
        }
        return transport(methodname, args);
    };
}

/** A state of a map that has a name of its own. */
export interface NamedState {
    key: string;
    submission: boolean;
    number: number;
    time: number;
    name: string;
}

/** Where something is in the history of a map. */
interface Place {
    revision: number;
    layoutid: number;
}

/** What the first portion of a history says about all of it. */
interface HistoryBegin extends FilmFrame {
    contentgap: boolean;
    states: NamedState[];
}

/** A portion of a history, as the server sends it. */
interface HistoryPortion {
    begin: HistoryBegin | null;
    after: Place;
    until: Place;
    steps: RecordedStep[];
    next: Place | null;
    /** The people, in the order in which they began. Empty for somebody who is not to be named. */
    actors: string[];
}

/** A history that is complete. */
export interface History extends HistoryBegin {
    steps: RecordedStep[];
    actors: string[];
}

export class ApiClient {
    private readonly transport: ServiceTransport;
    private readonly cmid: number;
    private readonly readonly: boolean;

    /**
     * Whether the caller opts into template-lock enforcement against its own
     * edits (the lock-mode preview toggle). Sent with every mutating call so
     * the server can bind a managing user to the locks a learner would see.
     * Only ever tightens enforcement server-side.
     */
    private enforceLocks = false;

    /** Our own layouts: those on their way, and all so far. */
    private readonly layoutSaves = {running: 0, started: 0};

    /**
     * @param transport The call transport.
     * @param cmid The course module id.
     * @param readonly If true, all mutating calls are blocked (foreign view).
     */
    constructor(transport: ServiceTransport, cmid: number, readonly = false) {
        this.readonly = readonly;
        this.transport = readonly ? readonlyGuard(transport) : transport;
        this.cmid = cmid;
    }

    /**
     * Set whether template locks are enforced against this caller's own edits.
     *
     * Mirrors the lock-mode toggle in the editor. When on, a managing user is
     * bound by the same move/colour/text locks a learner would be, so they can
     * preview and run the activity with locks live.
     *
     * @param enforce True to enforce locks against own edits.
     */
    setEnforceLocks(enforce: boolean): void {
        this.enforceLocks = enforce;
    }

    /**
     * Whether this client is in read-only mode (viewing a foreign map).
     *
     * @returns True if writes are blocked.
     */
    isReadonly(): boolean {
        return this.readonly;
    }

    /**
     * Resolve and load a workspace state.
     *
     * @param groupid Optional group id (group mode).
     * @param targetuserid Optional owner user to view read-only (0 = self).
     */
    async getWorkspace(groupid = 0, targetuserid = 0): Promise<WorkspaceState> {
        // Fetch workspace metadata plus element counts first (a small, fast
        // response), then page the nodes/relations/containers separately. This
        // keeps any single request bounded in size, memory and return-validation
        // cost, however large the map is.
        const meta = await this.transport('mod_vimipad_get_workspace', {
            cmid: this.cmid,
            groupid,
            targetuserid,
            includeelements: false,
        }) as WorkspaceState & {counts?: {nodes: number; relations: number; containers: number}};

        // The empty-workspace path (and any backend that ignores the flag) returns
        // no counts; then the inline arrays it did return are authoritative.
        if (!meta.counts) {
            return meta as WorkspaceState;
        }

        const [nodes, relations, containers] = await Promise.all([
            this.pageElements(meta.workspaceid, 'nodes', meta.counts.nodes),
            this.pageElements(meta.workspaceid, 'relations', meta.counts.relations),
            this.pageElements(meta.workspaceid, 'containers', meta.counts.containers),
        ]);

        return {
            ...meta,
            nodes: nodes as VimiNode[],
            relations: relations as VimiRelation[],
            containers: containers as VimiContainer[],
        } as WorkspaceState;
    }

    /**
     * Fetch every element of one kind by paging get_workspace_elements. Stops as
     * soon as the server reports no more rows, so a stale count cannot loop it.
     *
     * @param workspaceid The workspace id.
     * @param kind Element kind: nodes, relations or containers.
     * @param total The reported total, used to bound the page loop.
     */
    private async pageElements(
        workspaceid: number,
        kind: 'nodes' | 'relations' | 'containers',
        total: number
    ): Promise<unknown[]> {
        const pagesize = 500;
        const out: unknown[] = [];
        let afterid = 0;
        // Keyset paging: request rows with id greater than the last one seen, so
        // a concurrent edit on an earlier page cannot make us skip or repeat a
        // row. The total only bounds the loop defensively against a server bug.
        for (let guard = 0; guard <= total + pagesize; guard += pagesize) {
            const page = await this.transport('mod_vimipad_get_workspace_elements', {
                cmid: this.cmid,
                workspaceid,
                kind,
                afterid,
                limit: pagesize,
            }) as {hasmore: boolean; nextafterid: number; [key: string]: unknown};
            const chunk = (page[kind] as unknown[]) ?? [];
            out.push(...chunk);
            if (!page.hasmore || !page.nextafterid || page.nextafterid <= afterid) {
                break;
            }
            afterid = page.nextafterid;
        }
        return out;
    }

    /**
     * Reconstruct a workspace state at a past revision (read-only).
     *
     * @param workspaceid The workspace id.
     * @param revision The revision to reconstruct.
     */
    async getRevisionState(workspaceid: number, revision: number): Promise<WorkspaceState> {
        const result = await this.transport('mod_vimipad_get_revision_state', {
            cmid: this.cmid,
            workspaceid,
            revision,
        });
        return result as WorkspaceState;
    }

    /**
     * Fetch how a map came about between two of its states, portion by portion.
     *
     * The first answer says where the last state is, and the further calls hand that in again:
     * the film ends there, whatever is done to the map in the meantime.
     *
     * @param workspaceid The workspace id.
     * @param from The first state: start, now, the key of a state, or r and a revision.
     * @param to The last state.
     * @param proceed Asked after every portion whether to go on.
     * @returns The history, or null if it was given up.
     */
    async getHistory(
        workspaceid: number,
        from: string,
        to: string,
        proceed: (loaded: number) => boolean = () => true
    ): Promise<History | null> {
        const args = {cmid: this.cmid, workspaceid, from, to};
        const first = await this.transport('mod_vimipad_get_history', args) as HistoryPortion;
        if (first.begin === null) {
            throw new Error('incomplete history');
        }
        const steps = [...first.steps];
        let {next, actors} = first;
        while (next !== null) {
            if (!proceed(steps.length)) {
                return null;
            }
            // Each portion begins where the one before has ended.
            // eslint-disable-next-line no-await-in-loop
            const more = await this.transport('mod_vimipad_get_history', {
                ...args,
                afterrevision: next.revision, afterlayoutid: next.layoutid,
                untilrevision: first.until.revision, untillayoutid: first.until.layoutid,
            }) as HistoryPortion;
            steps.push(...more.steps);
            next = more.steps.length > 0 ? more.next : null;
            actors = more.actors;
        }
        return proceed(steps.length) ? {...first.begin, steps, actors} : null;
    }

    /**
     * Fetch the current map's non-blocking constraint status for edit-time
     * hints. A read; available even in read-only mode.
     *
     * @param workspaceid The workspace id.
     * @returns The constraint status (configured/satisfied + messages).
     */
    async getConstraintStatus(workspaceid: number): Promise<ConstraintStatus> {
        const result = await this.transport('mod_vimipad_get_constraint_status', {
            cmid: this.cmid,
            workspaceid,
        });
        return result as ConstraintStatus;
    }

    /**
     * Apply a single operation against a known base revision.
     *
     * @param workspaceid The workspace id.
     * @param baserevision The revision the client is based on.
     * @param operationtype The operation type.
     * @param payload The operation payload.
     * @param origin Whether it takes back or repeats an earlier change.
     * @param layout Places and sizes that change with it, as JSON. Both are stored or neither.
     */
    async applyOperation(
        workspaceid: number,
        baserevision: number,
        operationtype: string,
        payload: Record<string, unknown>,
        origin: ChangeOrigin = 'edit',
        layout = ''
    ): Promise<ApplyResult> {
        const apply = (more: Record<string, unknown> = {}): Promise<unknown> => this.transport('mod_vimipad_apply_operation', {
            cmid: this.cmid,
            workspaceid,
            baserevision,
            operationtype,
            payloadjson: JSON.stringify(payload),
            enforcelocks: this.enforceLocks,
            origin,
            ...more,
        });
        return await (layout === '' ? apply() : this.savingLayout(() => apply({layoutjson: layout}))) as ApplyResult;
    }

    /**
     * Persist the (non-revisioned) layout of the workspace.
     *
     * @param workspaceid The workspace id.
     * @param layoutjson The layout JSON payload.
     * @param viewportjson Optional viewport JSON payload.
     */
    async saveLayout(
        workspaceid: number,
        layoutjson: string,
        viewportjson = '',
        mode: 'replace' | 'merge' = 'replace',
        origin: ChangeOrigin = 'edit'
    ): Promise<void> {
        await this.savingLayout(() => this.transport('mod_vimipad_save_layout', {
            cmid: this.cmid,
            workspaceid,
            layoutjson,
            viewportjson,
            mode,
            enforcelocks: this.enforceLocks,
            origin,
        }));
    }

    /**
     * Give the map a new arrangement, all of it or nothing.
     *
     * @param workspaceid The workspace id.
     * @param baserevision The revision it was worked out from.
     * @param baselayoutjson The layout it was worked out from.
     * @param layoutjson The new layout.
     * @param containers The containers that change.
     * @param origin Whether it takes back or repeats an earlier one.
     * @returns The revision afterwards.
     */
    async applyArrangement(
        workspaceid: number,
        baserevision: number,
        baselayoutjson: string,
        layoutjson: string,
        containers: {stableid: string; geometryjson: string}[],
        origin: ChangeOrigin = 'edit'
    ): Promise<{revision: number}> {
        return await this.savingLayout(() => this.transport('mod_vimipad_apply_arrangement', {
            cmid: this.cmid,
            workspaceid,
            baserevision,
            baselayoutjson,
            layoutjson,
            containers,
            enforcelocks: this.enforceLocks,
            origin,
        })) as {revision: number};
    }

    /** Send a request that carries a layout of our own, see layoutMark(). */
    private async savingLayout(send: () => Promise<unknown>): Promise<unknown> {
        this.layoutSaves.running++;
        this.layoutSaves.started++;
        try {
            return await send();
        } finally {
            this.layoutSaves.running--;
        }
    }

    /**
     * How many of our own layouts have been saved, or null while one is on its way.
     *
     * A layout from the server is only news if this was the same number before and after
     * asking for it. Otherwise it can be older than what the person has just done.
     *
     * @returns The number, or null.
     */
    layoutMark(): number | null {
        return this.layoutSaves.running > 0 ? null : this.layoutSaves.started;
    }

    /**
     * Submit the workspace as an immutable snapshot for grading.
     *
     * @param workspaceid The workspace id.
     * @param statetoken What the user has seen, where all members of a group have to agree.
     * @returns The created snapshot id and its status.
     */
    async createSnapshot(workspaceid: number, statetoken = ''): Promise<{snapshotid: number; status: number; pending: number}> {
        const result = await this.transport('mod_vimipad_create_snapshot', {
            cmid: this.cmid,
            workspaceid,
            statetoken,
        });
        return result as {snapshotid: number; status: number; pending: number};
    }

    /**
     * Import a JSON export document into a workspace.
     *
     * @param workspaceid The workspace id.
     * @param json The JSON export document.
     * @returns The imported element counts and the new revision.
     */
    async importMap(
        workspaceid: number,
        json: string,
        mode: 'append' | 'replace' = 'append'
    ): Promise<{nodes: number; relations: number; revision: number}> {
        const result = await this.transport('mod_vimipad_import_map', {
            cmid: this.cmid,
            workspaceid,
            json,
            mode,
        });
        return result as {nodes: number; relations: number; revision: number};
    }

    /**
     * Import an export document into the maps of all groups of the activity.
     *
     * @param json The JSON or XML export document.
     * @param mode Whether to add to the maps or replace them.
     * @returns The number of groups reached and the total node count.
     */
    async importMapAllGroups(
        json: string,
        mode: 'append' | 'replace' = 'append'
    ): Promise<{groups: number; nodes: number}> {
        const result = await this.transport('mod_vimipad_import_map_all_groups', {cmid: this.cmid, json, mode});
        return result as {groups: number; nodes: number};
    }

    /**
     * Fetch the current user's own journal entries for a workspace.
     *
     * @param workspaceid The workspace id.
     * @returns The entries, newest first.
     */
    async getJournalEntries(workspaceid: number): Promise<{entries: JournalEntry[]}> {
        const result = await this.transport('mod_vimipad_get_journal_entries', {
            cmid: this.cmid,
            workspaceid,
        });
        return result as {entries: JournalEntry[]};
    }

    /**
     * Add a journal entry to the current user's own journal.
     *
     * @param workspaceid The workspace id.
     * @param entrytext The entry text.
     * @param visibility 0 private, 1 teacher-visible.
     * @returns The new entry id.
     */
    async addJournalEntry(
        workspaceid: number,
        entrytext: string,
        priv: boolean
    ): Promise<{id: number}> {
        const result = await this.transport('mod_vimipad_add_journal_entry', {
            cmid: this.cmid,
            workspaceid,
            entrytext,
            private: priv ? 1 : 0,
        });
        return result as {id: number};
    }

    /**
     * The course module id this client is bound to.
     *
     * @returns The cmid.
     */
    getCmid(): number {
        return this.cmid;
    }

    /**
     * Create a poll client bound to this client's transport and cmid.
     *
     * @param workspaceid The workspace id.
     * @param adaptive The adaptive interval configuration.
     * @param handlers Operation/presence/error callbacks.
     * @returns A configured PollClient.
     */
    createPollClient(
        workspaceid: number,
        adaptive: AdaptiveConfig,
        handlers: {
            onOperations?: (operations: PolledOperation[]) => void;
            onPresence?: (leases: Lease[]) => void;
            onLayout?: (layoutjson: string) => void;
            onWorkspaceState?: (state: {locked: number; profile: string}) => void;
            onError?: (error: Error) => void;
            paused?: () => boolean;
        }
    ): PollClient {
        return new PollClient({
            cmid: this.cmid,
            workspaceid,
            transport: this.transport,
            adaptive,
            layoutMark: () => this.layoutMark(),
            ...handlers,
        });
    }

    /**
     * Ask for a new token to subscribe to the hints about a map.
     *
     * @param workspaceid The workspace id.
     * @returns The hub, the topic and the token.
     */
    async renewPush(workspaceid: number): Promise<PushConfig> {
        return await this.transport('mod_vimipad_get_push_subscription', {cmid: this.cmid, workspaceid}) as PushConfig;
    }

    /**
     * Create a lock client bound to this client's transport and cmid.
     *
     * @param workspaceid The workspace id.
     * @param onError Optional error callback.
     * @returns A configured LockClient.
     */
    createLockClient(workspaceid: number, onError?: (error: Error) => void): LockClient {
        return new LockClient({
            cmid: this.cmid,
            workspaceid,
            transport: this.transport,
            onError,
        });
    }
}

/**
 * Build the default fetch-based transport that speaks Moodle's AJAX protocol.
 *
 * Used when the host page does not inject core/ajax. Reads wwwroot and sesskey
 * from the global M.cfg object.
 *
 * @returns A ServiceTransport bound to Moodle's service.php endpoint.
 */
export function createFetchTransport(): ServiceTransport {
    return async (methodname: string, args: Record<string, unknown>): Promise<unknown> => {
        const cfg = (window as unknown as {M?: {cfg?: {wwwroot: string; sesskey: string}}}).M?.cfg;
        if (!cfg) {
            throw new Error('Moodle configuration is not available');
        }
        const url = `${cfg.wwwroot}/lib/ajax/service.php?sesskey=${encodeURIComponent(cfg.sesskey)}`
            + `&info=${encodeURIComponent(methodname)}`;
        const limit = new AbortController();
        const timer = window.setTimeout(() => limit.abort(), REQUEST_TIMEOUT);
        const response = await fetch(url, {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify([{index: 0, methodname, args}]),
            signal: limit.signal,
        }).finally(() => window.clearTimeout(timer));
        const payload = await response.json();
        const first = Array.isArray(payload) ? payload[0] : payload;
        if (!first || first.error) {
            throw new Error(first && first.exception ? first.exception.message : 'Request failed');
        }
        return first.data;
    };
}
