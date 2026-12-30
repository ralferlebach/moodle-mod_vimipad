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
 * A server with the history of one map, for the tests of the player.
 *
 * It answers get_history as the PHP does: the map at both ends, the place of the end, and the
 * steps in portions. The states come from a fold of their own, so that the player is compared
 * with something it has not worked out itself.
 *
 * @module     mod_vimipad/tests/support/history
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {RecordedStep} from '../../src/graph/film';
import {FormConfig} from '../../src/types';

type Element = Record<string, unknown> & {stableid: string};
type Parts = Record<string, Record<string, unknown>>;

/** What a test says about a step. What it leaves out is usual. */
export interface Given {
    /** An operation, or nothing for a layout. */
    type?: string;
    /** The payload, or the layout. */
    data: object;
    actor?: number;
    time?: number;
    origin?: string;
    batch?: number;
    /** Only for a layout: a change to the one before. */
    delta?: boolean;
}

const KINDS: Record<string, 'nodes' | 'relations' | 'containers'> = {
    node: 'nodes', relation: 'relations', container: 'containers',
};

/** One map with all its steps. */
export class RecordedMap {
    readonly steps: (RecordedStep & {layoutid: number})[] = [];
    readonly states: Record<string, {revision: number; layoutid: number}> = {};
    readonly names: {key: string; submission: boolean; number: number; time: number; name: string}[] = [];
    readonly calls: Record<string, unknown>[] = [];
    portion = 400;
    actors = ['Ada', 'Ben'];
    contentgap = false;
    layoutgap = false;
    formconfig?: FormConfig;
    profile = 'conceptmap';
    /** What the last state is said to look like, if it is not what the steps lead to. */
    last: string | null = null;
    private revision = 0;
    private layoutid = 0;

    /** Record steps. */
    add(...given: Given[]): this {
        for (const step of given) {
            const operation = step.type !== undefined;
            this.revision += operation ? 1 : 0;
            this.layoutid += operation ? 0 : 10;
            this.steps.push({
                revision: this.revision, layoutid: this.layoutid, type: step.type ?? '',
                json: JSON.stringify(operation ? step.data : {v: 1, ...step.data}),
                delta: step.delta ?? false, origin: step.origin ?? 'edit', batch: step.batch ?? 0,
                actor: step.actor ?? 0, time: step.time ?? 1000 + this.steps.length,
            });
        }
        return this;
    }

    /** Give the present state a name: k and a number for one that is kept, s and a number for a submission. */
    mark(key: string, time = 5000, name = 'Ada'): this {
        this.states[key] = {revision: this.revision, layoutid: this.layoutid};
        this.names.push({
            key, submission: key.startsWith('s'), time, name,
            number: this.names.filter(entry => entry.key[0] === key[0]).length + 1,
        });
        return this;
    }

    /** The map after so many steps, as it would be stored. */
    after(count: number): string {
        const map: Record<string, Map<string, Element>> = {nodes: new Map(), relations: new Map(), containers: new Map()};
        let layout: Parts = {};
        for (const step of this.steps.slice(0, count)) {
            const data = JSON.parse(step.json);
            if (step.type === '') {
                layout = step.delta ? layout : {};
                for (const part of ['pos', 'size', 'route']) {
                    const merged = {...layout[part], ...data[part]};
                    layout = {...layout, [part]: Object.fromEntries(Object.entries(merged).filter(([, v]) => v !== null))};
                }
                continue;
            }
            const [kind, verb] = step.type.split('_');
            const list = map[KINDS[kind]];
            if (step.type === 'arrange') {
                for (const entry of data.containers) {
                    map.containers.set(entry.stableid, {...map.containers.get(entry.stableid), ...entry});
                }
            } else if (verb === 'delete') {
                list.delete(data.stableid);
                for (const [id, relation] of map.relations) {
                    if ([relation.sourceid, relation.targetid].includes(data.stableid)) {
                        map.relations.delete(id);
                    }
                }
            } else if (verb === 'create' || list.has(data.stableid)) {
                list.set(data.stableid, {...list.get(data.stableid), ...data});
            }
        }
        return JSON.stringify({
            profile: this.profile, layout: {v: 1, pos: {}, size: {}, ...layout},
            ...Object.fromEntries(Object.entries(map).map(([part, entries]) => [part, [...entries.values()]])),
        });
    }

    /** The answers of the server. */
    readonly transport = async (method: string, args: Record<string, unknown>): Promise<unknown> => {
        if (method !== 'mod_vimipad_get_history') {
            throw new Error(`unexpected ${method}`);
        }
        this.calls.push(args);
        const places: Record<string, {revision: number; layoutid: number}> = {
            start: {revision: 0, layoutid: 0}, now: {revision: this.revision, layoutid: this.layoutid}, ...this.states,
        };
        const first = args.afterrevision === undefined;
        const [from, to] = [places[args.from as string], places[args.to as string]];
        const after = first ? from : {revision: args.afterrevision as number, layoutid: args.afterlayoutid as number};
        const until = first ? to : {revision: args.untilrevision as number, layoutid: args.untillayoutid as number};
        if (!after || !until) {
            throw new Error('no such state');
        }
        if (after.revision > until.revision || after.layoutid > until.layoutid) {
            throw new Error('the other way round');
        }
        const within = (step: {revision: number; layoutid: number}, place: typeof until): boolean =>
            step.revision <= place.revision && step.layoutid <= place.layoutid;
        const all = this.steps.filter(step => within(step, until) && !within(step, after));
        const steps = all.slice(0, this.portion);
        const end = steps[steps.length - 1];
        const count = (place: typeof until): number => this.steps.filter(step => within(step, place)).length;
        return {
            begin: first ? {
                formconfig: this.formconfig, firstjson: this.after(count(after)), firsttime: args.from === 'start' ? 0 : 900,
                lastjson: this.last ?? this.after(count(until)), contentgap: this.contentgap, layoutgap: this.layoutgap,
                states: this.names,
            } : null,
            after, until, actors: this.actors,
            steps: steps.map(step => ({...step, layoutid: undefined})),
            next: steps.length < all.length ? {revision: end.revision, layoutid: end.layoutid} : null,
        };
    };
}

/** A node with a place, as the editor makes it: the operation, and the layout right after it. */
export const added = (stableid: string, x: number, y: number, more: Partial<Given> = {}): Given[] => [
    {type: 'node_create', data: {stableid, type: 'concept', label: stableid.toUpperCase()}, ...more},
    {data: {pos: {[stableid]: {x, y}}}, delta: true, ...more},
];
