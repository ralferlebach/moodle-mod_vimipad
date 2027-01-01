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
 * How a map came about between two of its states, as a sequence of pictures.
 *
 * The first and the last picture are the two states as they were stored. The ones in between
 * follow from the recorded steps, in the order of the server. Nothing is arranged anew: an
 * element is where it was recorded, and only one that has never been given a place is put where
 * the editor puts it as well.
 *
 * @module     mod_vimipad/graph/film
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {decodeLayout, Layout, patchLayout} from '../canvas/layout_codec';
import {parseGeometry} from '../canvas/container_geometry';
import {Bounds, drawnBounds, labelBounds} from '../canvas/content_bounds';
import {ownSize, placeMap, PlacedMap} from '../canvas/map_geometry';
import {drawRelation} from '../canvas/relation_path';
import {FormConfig, LayoutMap} from '../types';
import {stateFromValue} from '../value_transport';
import {computeLayout} from './autolayout';
import {
    Accumulator, accumulatorOf, applyOperation, cloneAccumulator, ReconstructedState, survivors,
} from './reconstruct';

/** One recorded step, as the web service get_history sends it. */
export interface RecordedStep {
    revision: number;
    /** The type of the operation, or '' for a layout. */
    type: string;
    json: string;
    delta: boolean;
    origin: string;
    batch: number;
    actor: number;
    time: number;
}

/** The two states between which a film is played. */
export interface FilmFrame {
    formconfig?: FormConfig;
    firstjson: string;
    firsttime: number;
    lastjson: string;
    layoutgap: boolean;
}

/** What was done in a step. */
export type Act = 'create' | 'change' | 'delete' | 'layout' | 'arrange' | 'import' | 'undo' | 'redo';

/** One step of the film: what one person has done in one go. */
export interface Step {
    records: RecordedStep[];
    actor: number;
    time: number;
    act: Act;
}

/** One picture. */
export interface Picture extends ReconstructedState {
    layout: Layout;
    /** Where every node is drawn. */
    positions: LayoutMap;
}

/** What a step has touched. */
export interface Touched {
    /** Where it is, and whether it has gone with this step. */
    places: {id: string; bounds: Bounds; gone: boolean}[];
    /** The label of the element the step is about, if it is about one. */
    label: string;
}

/** The state between two pictures. */
interface Progress {
    acc: Accumulator;
    layout: Layout;
}

/** After how many pictures at most one is kept to go on from. */
const KEPT = 64;

/** The nodes and relations that a layout record has changed. */
function changedByLayout(before: Layout, after: Layout): {nodes: string[]; relations: string[]} {
    const changed = (a: Record<string, unknown>, b: Record<string, unknown>): string[] =>
        [...new Set([...Object.keys(a), ...Object.keys(b)])].filter(id => JSON.stringify(a[id]) !== JSON.stringify(b[id]));
    return {
        nodes: [...new Set([...changed(before.positions, after.positions), ...changed(before.sizes, after.sizes)])],
        relations: changed(before.routes, after.routes),
    };
}

/** The ids an operation is about. */
function idsOf(record: RecordedStep): string[] {
    try {
        const payload = JSON.parse(record.json) as {stableid?: string; containers?: {stableid: string}[]};
        return [...(payload.stableid ? [payload.stableid] : []), ...(payload.containers ?? []).map(entry => entry.stableid)];
    } catch {
        return [];
    }
}

/** What a single record does. */
function actOf(record: RecordedStep): Act {
    if (['import', 'undo', 'redo', 'arrange'].includes(record.origin)) {
        return record.origin as Act;
    }
    if (record.type === '') {
        return 'layout';
    }
    if (record.type.endsWith('_create')) {
        return 'create';
    }
    return record.type.endsWith('_delete') ? 'delete' : 'change';
}

/**
 * Put together what was done in one go.
 *
 * That is what carries the same number, and the place that a new node is given right after it
 * was added: in between it stood nowhere.
 *
 * @param records The records in their order.
 * @returns The steps.
 */
export function stepsOf(records: RecordedStep[]): Step[] {
    const steps: Step[] = [];
    for (const record of records) {
        const step = steps[steps.length - 1];
        const before = step?.records[step.records.length - 1];
        const together = before !== undefined && before.actor === record.actor && (
            (record.batch !== 0 && record.batch === before.batch)
            || (record.type === '' && before.type === 'node_create'
                && idsOf(before).some(id => id in decodeLayout(record.json).positions))
        );
        if (together) {
            step.records.push(record);
        } else {
            steps.push({records: [record], actor: record.actor, time: record.time, act: actOf(record)});
        }
    }
    return steps;
}

/** The pictures of a film. */
export class Film {
    readonly steps: Step[];
    /** When every picture came about. */
    readonly times: number[];
    /** What has to be in sight so that the picture can keep still. */
    readonly scene: Bounds | null;
    private readonly kept: Progress[] = [];
    private readonly every: number;
    private readonly profile: string;
    private readonly first: Progress;
    private readonly last: Picture;
    private readonly firstPlaces: LayoutMap = {};
    private readonly recent = new Map<number, Picture>();

    /**
     * Get the film ready.
     *
     * @param frame The two states.
     * @param records All steps between them.
     */
    constructor(private readonly frame: FilmFrame, records: RecordedStep[]) {
        const first = stateFromValue(frame.firstjson, 'conceptmap');
        const last = stateFromValue(frame.lastjson, 'conceptmap');
        this.profile = last.profile;
        this.steps = stepsOf(records);
        this.every = Math.max(1, Math.ceil(this.steps.length / KEPT));
        const began = this.steps[0]?.time ?? 0;
        this.times = [frame.firsttime > 0 ? Math.min(frame.firsttime, began) : began, ...this.steps.map(step => step.time)];
        this.first = {
            acc: accumulatorOf({...first, containers: first.containers ?? []}), layout: decodeLayout(first.layoutjson),
        };
        this.last = this.picture({...last, containers: last.containers ?? []}, decodeLayout(last.layoutjson));
        this.scene = this.prepare();
    }

    /** How many pictures there are. */
    get length(): number {
        return this.steps.length + 1;
    }

    /**
     * A picture.
     *
     * @param at Which one. 0 is the first state.
     * @returns The picture.
     */
    at(at: number): Picture {
        if (at >= this.steps.length) {
            return this.last;
        }
        const known = this.recent.get(at);
        if (known) {
            return known;
        }
        const base = Math.floor(at / this.every);
        const progress: Progress = {acc: cloneAccumulator(this.kept[base].acc), layout: this.kept[base].layout};
        for (let i = base * this.every; i < at; i++) {
            Film.advance(progress, this.steps[i]);
        }
        const picture = this.picture(survivors(progress.acc), progress.layout);
        this.recent.set(at, picture);
        if (this.recent.size > 8) {
            this.recent.delete(this.recent.keys().next().value as number);
        }
        return picture;
    }

    /**
     * What the step that led to a picture has touched.
     *
     * @param at The picture.
     * @returns The places. Of something that has gone, the last one.
     */
    touched(at: number): Touched {
        if (at < 1 || at >= this.length) {
            return {places: [], label: ''};
        }
        const before = this.at(at - 1);
        const after = this.at(at);
        const ids = new Set<string>();
        const step = this.steps[at - 1];
        for (const record of step.records) {
            idsOf(record).forEach(id => ids.add(id));
            if (record.type === 'node_delete') {
                before.relations.filter(rel => ids.has(rel.sourceid) || ids.has(rel.targetid))
                    .forEach(rel => ids.add(rel.stableid));
            }
        }
        if (step.records.some(record => record.type === '')) {
            const moved = changedByLayout(before.layout, after.layout);
            (moved.nodes.length > 0 ? moved.nodes : moved.relations).forEach(id => ids.add(id));
        }
        const [was, is] = [boxesOf(this.place(before)), boxesOf(this.place(after))];
        const places: Touched['places'] = [];
        for (const id of ids) {
            const box = is.get(id) ?? was.get(id);
            if (box) {
                places.push({id, bounds: box.bounds, gone: !is.has(id)});
            }
        }
        // One operation is about one element, even if others go with it.
        const operations = step.records.filter(record => record.type !== '' && record.type !== 'arrange');
        const one = operations.length === 1 ? idsOf(operations[0])[0] : places.length === 1 ? places[0].id : '';
        return {places, label: (is.get(one) ?? was.get(one))?.label ?? ''};
    }

    /** The geometry of a picture. */
    place(picture: Picture): PlacedMap {
        return placeMap({
            ...picture, profile: this.profile, formconfig: this.frame.formconfig,
            positions: picture.positions, sizes: picture.layout.sizes, routes: picture.layout.routes,
        });
    }

    /** The profile of the map. */
    get form(): {profile: string; formconfig?: FormConfig} {
        return {profile: this.profile, formconfig: this.frame.formconfig};
    }

    private picture(state: ReconstructedState, layout: Layout): Picture {
        // Where the arrangement was not recorded, an element is shown at its first known place.
        const known = this.frame.layoutgap ? {...this.firstPlaces, ...layout.positions} : layout.positions;
        return {
            nodes: state.nodes, relations: state.relations, containers: state.containers, layout,
            positions: computeLayout(state.nodes, known, state.relations, this.profile),
        };
    }

    /** Keep a few states to go on from, and see how much room the whole film takes. */
    private prepare(): Bounds | null {
        const progress: Progress = {acc: cloneAccumulator(this.first.acc), layout: this.first.layout};
        const corners: Bounds[] = [];
        const see = (layout: Layout, ids: string[]): void => ids.forEach(id => {
            const at = layout.positions[id];
            if (at) {
                this.firstPlaces[id] ??= at;
                const {w, h} = layout.sizes[id] ?? ownSize(progress.acc.nodes.get(id)?.value.label ?? '');
                corners.push({x: at.x - w / 2, y: at.y - h / 2, w, h});
            }
        });
        see(progress.layout, Object.keys(progress.layout.positions));
        this.steps.forEach((step, i) => {
            if (i % this.every === 0) {
                this.kept.push({acc: cloneAccumulator(progress.acc), layout: progress.layout});
            }
            const before = progress.layout;
            Film.advance(progress, step);
            if (progress.layout !== before) {
                see(progress.layout, changedByLayout(before, progress.layout).nodes);
            }
        });
        const ends = [this.length > 1 ? this.at(0) : this.last, this.last].map(picture => drawnBounds(this.place(picture)));
        ends.forEach(box => box && corners.push(box));
        if (corners.length === 0) {
            return null;
        }
        const edge = (pick: (box: Bounds) => number, best: (a: number, b: number) => number): number =>
            corners.map(pick).reduce((a, b) => best(a, b));
        const [x, y] = [edge(box => box.x, Math.min), edge(box => box.y, Math.min)];
        return {x, y, w: edge(box => box.x + box.w, Math.max) - x, h: edge(box => box.y + box.h, Math.max) - y};
    }

    private static advance(progress: Progress, step: Step): void {
        for (const record of step.records) {
            if (record.type !== '') {
                applyOperation(progress.acc, record.type, record.json);
            } else {
                progress.layout = record.delta ? patchLayout(progress.layout, record.json) : decodeLayout(record.json);
            }
        }
    }
}

/**
 * The boxes of all elements of a map. Of a relation it is the one of its label, or of its middle.
 *
 * @param map The map.
 * @returns The boxes and labels by id.
 */
export function boxesOf(map: PlacedMap): Map<string, {bounds: Bounds; label: string}> {
    const out = new Map<string, {bounds: Bounds; label: string}>();
    for (const node of map.nodes) {
        const at = map.geometry.positionOf(node.stableid);
        const {w, h} = map.geometry.sizeOf(node.stableid, node.label);
        out.set(node.stableid, {bounds: {x: at.x - w / 2, y: at.y - h / 2, w, h}, label: node.label});
    }
    for (const container of map.containers ?? []) {
        const box = parseGeometry(container.geometryjson);
        if (box) {
            out.set(container.stableid, {bounds: box, label: container.label});
        }
    }
    for (const rel of map.relations) {
        const {label} = drawRelation(rel, map.nodes, map.geometry, map.line, map.tree);
        out.set(rel.stableid, {bounds: labelBounds(rel.label || '–', label), label: rel.label});
    }
    return out;
}
