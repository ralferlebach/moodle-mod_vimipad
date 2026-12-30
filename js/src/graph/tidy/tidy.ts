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
 * Tidy up a map or a part of it.
 *
 * - "gentle" keeps everything where it is and moves only what is in the way of something else;
 * - "rebuild" arranges anew, by the structure that the form subplugin has declared.
 *
 * In both cases what belongs together stays together: a node stays in its containers and out of
 * the others, the order that carries meaning in this form is kept, and what is locked or has not
 * been selected does not move but is in the way. If that cannot be had, nothing is changed and
 * the elements are named that do not go together.
 *
 * @module     mod_vimipad/graph/tidy/tidy
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {centerInBox, ContainerBox, nestingParents, parseGeometry, serializeGeometry} from '../../canvas/container_geometry';
import {textWidth} from '../../canvas/content_bounds';
import {MapParts, ownSize} from '../../canvas/map_geometry';
import {parseNodeStyle} from '../../canvas/node_style';
import {fishboneTopology} from '../fishbone_topology';
import {LayoutMap, Point, RouteMap, TidyRules, VimiRelation} from '../../types';
import {leadLines} from './lines';
import {around, boxOf, contains, Item, NEAR, nearestFree, overlap} from './space';
import {arrange, centreOf, inSequence, leading, Link} from './structures';

/** What is to be tidied up, and how. */
export interface TidyInput extends MapParts {
    mode: 'gentle' | 'rebuild';
    /** The selected nodes and containers. Null: the whole map. */
    selection: Set<string> | null;
    /** Nodes and containers that must not move: locked, or in the hands of somebody else. */
    fixed: Set<string>;
    /** Whether a container may become smaller when the map is arranged anew. */
    shrink?: boolean;
    /** How long a net is improved, see the setting of the site. */
    iterations?: number;
}

/** Why a map could not be tidied up. */
export interface TidyConflict {
    /** The rules of the form are missing; there is no room; a line or a label finds no way. */
    reason: 'rules' | 'space' | 'line' | 'text';
    /** The elements it is about. */
    ids: string[];
}

/** What has come out. */
export interface TidyResult {
    conflict: TidyConflict | null;
    positions: LayoutMap;
    /** The containers that have another place or size now. */
    containers: Record<string, ContainerBox>;
    routes: RouteMap;
    changed: boolean;
}

/** The free border inside a container, and the height of its title. */
const PAD = 14;
const TITLE = 28;

/** Stops the work when something does not go together. */
class Impossible extends Error {
    constructor(public readonly conflict: TidyConflict) {
        super(conflict.reason);
    }
}

/** Containers that belong together: one, or several that overlap on purpose. */
interface Cluster {
    id: string;
    containers: string[];
    /** The cluster around it, or ''. */
    parent: string;
}

/** The map while it is being tidied up. */
class Tidying {
    private readonly at = new Map<string, Item>();

    private readonly boxes = new Map<string, ContainerBox>();

    private readonly round = new Set<string>();

    private readonly titled = new Map<string, number>();

    private readonly clusters = new Map<string, Cluster>();

    /** The cluster a node is in, or ''. */
    private readonly home = new Map<string, string>();

    private readonly scope = new Set<string>();

    /** The containers of every node before anything has moved. */
    private readonly member = new Map<string, string>();

    constructor(
        private readonly input: TidyInput, private readonly rules: TidyRules, margin: Map<string, number>
    ) {
        for (const node of input.nodes) {
            const p = input.positions[node.stableid] ?? {x: 0, y: 0};
            const {w, h} = input.sizes[node.stableid] ?? ownSize(node.label);
            const more = 2 * (margin.get(node.stableid) ?? 0);
            this.at.set(node.stableid, {id: node.stableid, x: p.x, y: p.y, w: w + more, h: h + more});
        }
        for (const container of input.containers ?? []) {
            const box = parseGeometry(container.geometryjson);
            if (box) {
                this.boxes.set(container.stableid, box);
                this.titled.set(container.stableid, container.label ? textWidth(container.label, 13) + 20 : 0);
                if (parseNodeStyle(container.metadatajson).shape === 'ellipse') {
                    this.round.add(container.stableid);
                }
            }
        }
        this.group();
        this.delimit();
        this.at.forEach((_, id) => this.member.set(id, this.membership(id)));
    }

    /** The containers a node is in, by the rule the server has as well. */
    private membership(id: string): string {
        const p = this.at.get(id)!;
        return [...this.boxes].filter(([, box]) => centerInBox(p, box)).map(([key]) => key).sort().join(' ');
    }

    /** Find out which containers are inside others, and which overlap on purpose. */
    private group(): void {
        const ids = [...this.boxes.keys()];
        const parents = nestingParents(ids.map(stableid => ({stableid, box: this.boxes.get(stableid)!})));
        // Where sets are meant to overlap, only one that is completely inside is a part of the other.
        ids.forEach(id => {
            const up = parents.get(id);
            if (up && this.rules.overlap && !contains(this.boxes.get(up)!, this.boxes.get(id)!)) {
                parents.delete(id);
            }
        });
        const above = (id: string): string[] => {
            const out: string[] = [];
            for (let up = parents.get(id); up !== undefined && !out.includes(up); up = parents.get(up)) {
                out.push(up);
            }
            return out;
        };
        const shares = (a: string, b: string): boolean => [...this.at.values()].some(item =>
            centerInBox(item, this.boxes.get(a)!) && centerInBox(item, this.boxes.get(b)!));
        const leader = new Map(ids.map(id => [id, id]));
        const find = (id: string): string => leader.get(id) === id ? id : find(leader.get(id)!);
        ids.forEach((a, i) => ids.slice(i + 1).forEach(b => {
            if (overlap(this.boxes.get(a)!, this.boxes.get(b)!) && !above(a).includes(b) && !above(b).includes(a)
                && (this.rules.overlap || shares(a, b))) {
                leader.set(find(b), find(a));
            }
        }));
        ids.forEach(id => {
            const key = find(id);
            const own = this.clusters.get(key) ?? {id: key, containers: [], parent: ''};
            own.containers.push(id);
            this.clusters.set(key, own);
        });
        this.clusters.forEach(cluster => {
            const up = cluster.containers.flatMap(above).find(id => !cluster.containers.includes(id));
            cluster.parent = up ? find(up) : '';
        });
        const depth = (key: string): number => key === '' ? 0 : 1 + depth(this.clusters.get(key)!.parent);
        this.at.forEach((item, id) => {
            const around = ids.filter(key => centerInBox(item, this.boxes.get(key)!)).map(find);
            this.home.set(id, around.reduce((a, b) => depth(b) > depth(a) ? b : a, ''));
        });
    }

    /** Find out what may be moved: a selected container brings along what is in it. */
    private delimit(): void {
        const {selection} = this.input;
        const all = [...this.at.keys(), ...this.boxes.keys()];
        const inside = (cluster: string): boolean => cluster !== ''
            && (this.clusters.get(cluster)!.containers.some(id => selection!.has(id)) || inside(this.clusters.get(cluster)!.parent));
        all.forEach(id => {
            const place = this.home.get(id) ?? [...this.clusters.values()].find(c => c.containers.includes(id))!.id;
            if (!selection || selection.has(id) || inside(place)) {
                this.scope.add(id);
            }
        });
    }

    private free(id: string): boolean {
        return this.scope.has(id) && !this.input.fixed.has(id);
    }

    /** The nodes and clusters that are directly in a cluster. */
    private children(cluster: string): string[] {
        return [
            ...[...this.clusters.values()].filter(c => c.parent === cluster).map(c => c.id),
            ...[...this.at.keys()].filter(id => this.home.get(id) === cluster),
        ];
    }

    /** Whether a cluster can be moved as a whole: nothing in it is held. */
    private loose(cluster: string): boolean {
        return this.clusters.get(cluster)!.containers.every(id => this.free(id))
            && this.children(cluster).every(id => this.clusters.has(id) ? this.loose(id) : this.free(id));
    }

    private movable(id: string): boolean {
        return this.clusters.has(id) ? this.loose(id) : this.free(id);
    }

    private item(id: string): Item {
        const cluster = this.clusters.get(id);
        if (!cluster) {
            return this.at.get(id)!;
        }
        const box = around(cluster.containers.map(key => this.boxes.get(key)!));
        return {id, x: box.x + box.w / 2, y: box.y + box.h / 2, w: box.w, h: box.h};
    }

    /** Move a node, or a cluster with everything in it. */
    private shift(id: string, dx: number, dy: number): void {
        const cluster = this.clusters.get(id);
        if (!cluster) {
            const item = this.at.get(id)!;
            this.at.set(id, {...item, x: item.x + dx, y: item.y + dy});
            return;
        }
        cluster.containers.forEach(key => {
            const box = this.boxes.get(key)!;
            this.boxes.set(key, {...box, x: box.x + dx, y: box.y + dy});
        });
        this.children(id).forEach(child => this.shift(child, dx, dy));
    }

    private put(id: string, to: Point): void {
        const item = this.item(id);
        // A cluster can have its middle between two units, but moves by whole ones.
        const dx = this.clusters.has(id) ? Math.round(to.x - item.x) : to.x - item.x;
        const dy = this.clusters.has(id) ? Math.round(to.y - item.y) : to.y - item.y;
        this.shift(id, dx, dy);
    }

    /** The relations between the children of a cluster, or what they are in. */
    private links(cluster: string): Link[] {
        const up = (id: string): string | null => {
            let at = id;
            for (let place = this.home.get(id); place !== undefined; place = this.clusters.get(place)?.parent) {
                if (place === cluster) {
                    return at;
                }
                at = place;
                if (place === '') {
                    return null;
                }
            }
            return null;
        };
        const lengths = new Map((this.input.formconfig?.relationlayout ?? []).map(l => [l.type, l.restscale ?? 1]));
        const out: Link[] = [];
        for (const rel of this.input.relations) {
            const from = up(rel.sourceid);
            const to = up(rel.targetid);
            if (from === null || to === null || from === to) {
                continue;
            }
            const back = this.rules.arrows && rel.direction === -1;
            out.push({
                id: rel.stableid, from: back ? to : from, to: back ? from : to, label: rel.label,
                leads: (this.rules.types.length === 0 || this.rules.types.includes(rel.type))
                    && (!this.rules.arrows || rel.direction !== 0),
                length: lengths.get(rel.type) ?? 1,
            });
        }
        return out;
    }

    /** Tidy up everything inside a cluster, from the inside to the outside. */
    public solve(cluster = ''): void {
        const ids = this.children(cluster);
        ids.filter(id => this.clusters.has(id)).forEach(id => this.solve(id));
        const several = (this.clusters.get(cluster)?.containers.length ?? 1) > 1;
        if (several) {
            this.solveSets(cluster, ids);
            return;
        }
        if (ids.some(id => this.movable(id))) {
            this.order(cluster, ids);
        }
        if (cluster !== '') {
            this.enclose(cluster, ids);
        }
    }

    /** Give the children of a cluster their places. */
    private order(cluster: string, ids: string[]): void {
        const links = this.links(cluster);
        const before = ids.map(id => this.item(id));
        const wishes = new Map(before.map(item => [item.id, {x: item.x, y: item.y}]));
        if (this.input.mode === 'rebuild') {
            // The whole of it counts, also if only a part moves: a cause stands along its bone and
            // a child below its parent, wherever these are.
            const {places, anchor} = arrange(before, links, this.rules, this.input.iterations ?? 120);
            // The arrangement is tied to what cannot move, or else to where it begins.
            const still = new Set(before.filter(item => !this.movable(item.id)).map(item => item.id));
            const beside = links.find(l => still.has(l.from) !== still.has(l.to));
            const near = beside && (still.has(beside.from) ? beside.from : beside.to);
            const tie = still.size === 0 || still.has(anchor) ? anchor : near ?? [...still][0];
            const held = before.find(item => item.id === tie)!;
            const from = places.get(held.id)!;
            places.forEach((p, id) => {
                if (id !== held.id && this.movable(id)) {
                    wishes.set(id, {x: Math.round(p.x - from.x + held.x), y: Math.round(p.y - from.y + held.y)});
                }
            });
        }
        const bounds = cluster === '' ? undefined : this.inner(cluster);
        const order = this.sequence(before, links, wishes);
        if (this.input.mode === 'gentle') {
            // Whoever stands free already keeps its place, and the others look around it.
            const alone = new Set(before.filter(item => !before.some(other =>
                other.id !== item.id && overlap(boxOf(item), boxOf(other), NEAR))).map(item => item.id));
            order.sort((a, b) => Number(alone.has(b)) - Number(alone.has(a)));
        }
        // Whoever finds no place gets to choose first in the next round.
        for (let round = 0; ; round++) {
            const failed = this.settle(order, links, wishes, before, bounds);
            if (failed === null) {
                return;
            }
            const index = order.indexOf(failed);
            if (index === 0 || round > ids.length) {
                throw new Impossible({reason: 'space', ids: [failed]});
            }
            order.splice(index, 1);
            order.unshift(failed);
        }
    }

    /** The place inside a container that cannot grow, or undefined if it can. */
    private inner(cluster: string): ContainerBox | undefined {
        const id = this.clusters.get(cluster)!.containers[0];
        if (this.free(id)) {
            return undefined;
        }
        const box = this.boxes.get(id)!;
        const top = this.titled.get(id)! > 0 ? 24 : 2;
        if (this.round.has(id)) {
            // The largest rectangle in an ellipse.
            const by = (1 - Math.SQRT1_2) / 2;
            return {x: box.x + box.w * by, y: box.y + box.h * by, w: box.w * Math.SQRT1_2, h: box.h * Math.SQRT1_2};
        }
        return {x: box.x + 2, y: box.y + top, w: box.w - 4, h: box.h - top - 2};
    }

    /** In which sequence the children look for a place. */
    private sequence(items: Item[], links: Link[], wishes: Map<string, Point>): string[] {
        const d = this.rules.direction ?? {x: 0, y: 1};
        const along = (id: string): number => wishes.get(id)!.x * d.x + wishes.get(id)!.y * d.y;
        const across = (id: string): number => wishes.get(id)!.x * Math.abs(d.y) + wishes.get(id)!.y * Math.abs(d.x);
        const ids = items.map(item => item.id);
        const index = new Map(ids.map((id, i) => [id, i]));
        switch (this.rules.structure) {
            case 'line':
                return ids.sort((a, b) => along(a) - along(b) || index.get(a)! - index.get(b)!);
            case 'layers':
                return ids.sort((a, b) => Math.round((along(a) - along(b)) / 30) || across(a) - across(b)
                    || index.get(a)! - index.get(b)!);
            default: {
                const middle = links.length > 0 ? centreOf(items, links).id : ids[0];
                return ids.sort((a, b) => Number(b === middle) - Number(a === middle)
                    || Number(this.clusters.has(b)) - Number(this.clusters.has(a)) || index.get(a)! - index.get(b)!);
            }
        }
    }

    /** Let one child after the other take the nearest free place. Tells who has found none. */
    private settle(
        order: string[], links: Link[], wishes: Map<string, Point>, before: Item[], bounds?: ContainerBox
    ): string | null {
        const byId = new Map(before.map(item => [item.id, item]));
        const placed = new Map<string, Point>();
        const taken: ContainerBox[] = [];
        const take = (id: string, at: Point): void => {
            placed.set(id, at);
            taken.push(boxOf({...byId.get(id)!, ...at}));
        };
        order.filter(id => !this.movable(id)).forEach(id => take(id, byId.get(id)!));
        for (const strict of [true, false]) {
            const right = this.meaning(before, links, wishes, placed, strict);
            let failed: string | null = null;
            for (const id of order.filter(key => !placed.has(key))) {
                const at = nearestFree({...byId.get(id)!, ...wishes.get(id)!}, {
                    obstacles: taken, within: bounds, allowed: p => right(id, p),
                    hints: [...placed.values()].flatMap(p => [{x: p.x + 1, y: p.y + 1}, {x: p.x - 1, y: p.y - 1}]),
                });
                if (!at) {
                    failed = id;
                    break;
                }
                take(id, at);
            }
            if (failed === null) {
                order.filter(id => this.movable(id)).forEach(id => this.put(id, placed.get(id)!));
                return null;
            }
            if (!strict || this.rules.structure !== 'line') {
                return failed;
            }
            // Between two fixed events there may be no room on the line itself, but beside it.
            [...placed.keys()].filter(id => this.movable(id)).forEach(id => placed.delete(id));
            taken.length = placed.size;
        }
        return null;
    }

    /**
     * What an arrangement says in this form, as a question: is a place right for an item, seen
     * from those that have their place already?
     */
    private meaning(
        items: Item[], links: Link[], wishes: Map<string, Point>, placed: Map<string, Point>, strict: boolean
    ): (id: string, at: Point) => boolean {
        const d = this.rules.direction ?? {x: 0, y: 1};
        const along = (p: Point): number => p.x * d.x + p.y * d.y;
        const across = (p: Point): number => p.x * Math.abs(d.y) + p.y * Math.abs(d.x);
        // Before: the first is on this side of the second, by one of the two axes.
        const rules = new Map<string, {other: string; test: (own: Point, other: Point) => boolean}[]>();
        const add = (first: string, second: string, axis: (p: Point) => number): void => {
            rules.set(first, [...(rules.get(first) ?? []), {other: second, test: (own, other) => axis(own) < axis(other)}]);
            rules.set(second, [...(rules.get(second) ?? []), {other: first, test: (own, other) => axis(other) < axis(own)}]);
        };
        const source = new Map(items.map(item => [item.id, wishes.get(item.id)!]));
        const chain = (ids: string[], axis: (p: Point) => number): void => ids
            .sort((a, b) => axis(source.get(a)!) - axis(source.get(b)!))
            .forEach((id, i, all) => all.slice(i + 1).forEach(later => {
                if (axis(source.get(id)!) < axis(source.get(later)!)) {
                    add(id, later, axis);
                }
            }));
        const also: ((id: string, at: Point) => boolean)[] = [];
        const rebuild = this.input.mode === 'rebuild';

        if (this.rules.structure === 'layers') {
            const lead = leading(items, links);
            lead.forEach(l => {
                if (rebuild || along(source.get(l.from)!) < along(source.get(l.to)!)) {
                    add(l.from, l.to, along);
                }
            });
            const kids = new Map<string, string[]>();
            lead.forEach(l => kids.set(l.from, [...new Set([...(kids.get(l.from) ?? []), l.to])]));
            kids.forEach(own => chain(own, across));
        } else if (this.rules.structure === 'line') {
            const ids = items.map(item => item.id);
            const order = rebuild
                ? inSequence(items, leading(items, links), item => along(source.get(item.id)!)).map(item => item.id)
                : ids.sort((a, b) => along(source.get(a)!) - along(source.get(b)!));
            order.forEach((id, i) => { if (i > 0) { add(order[i - 1], id, along); } });
            order.forEach((id, i) => order.slice(i + 2).forEach(later => add(id, later, along)));
            const line = order.map(id => across(source.get(id)!)).sort((a, b) => a - b)[Math.floor(order.length / 2)] ?? 0;
            also.push((id, at) => !strict || Math.abs(across(source.get(id)!) - line) > 40
                || Math.abs(across(at) - across(source.get(id)!)) < 0.5);
        } else if (this.rules.structure === 'spine') {
            const topology = fishboneTopology(
                items.map(item => ({stableid: item.id, type: '', label: ''})),
                links.map(l => ({stableid: l.id, sourceid: l.from, targetid: l.to, type: '', label: '', direction: 1})),
                Object.fromEntries(source));
            const level = source.get(topology.head)?.y ?? 0;
            const x = (p: Point): number => p.x;
            chain(topology.categories.map(c => c.id), x);
            topology.categories.forEach(category => {
                [category.id, ...category.ancestors.map(a => a.id)].forEach(id => {
                    if (source.get(id)!.x < source.get(topology.head)!.x) {
                        add(id, topology.head, x);
                    }
                });
                const side = category.side === 'top' ? -1 : 1;
                const depth = (p: Point): number => side * p.y;
                category.ancestors.forEach(a => {
                    if (depth(source.get(a.parent)!) < depth(source.get(a.id)!)) {
                        add(a.parent, a.id, depth);
                    }
                });
            });
            // Nobody changes to the other side of the backbone.
            also.push((id, at) => id === topology.head
                || Math.sign(at.y - (placed.get(topology.head)?.y ?? level)) === Math.sign(source.get(id)!.y - level));
        } else if (this.rules.structure === 'radial' && links.length > 0) {
            const centre = centreOf(items, links).id;
            const ring = [...new Set(links.flatMap(l => l.from === centre ? [l.to] : l.to === centre ? [l.from] : []))];
            const angle = (p: Point, middle: Point): number => Math.atan2(p.y - middle.y, p.x - middle.x);
            const sorted = (places: Map<string, Point>, ids: string[]): string[] => {
                const middle = places.get(centre)!;
                const all = [...ids].sort((a, b) => angle(places.get(a)!, middle) - angle(places.get(b)!, middle));
                const first = all.indexOf(ids[0]);
                return [...all.slice(first), ...all.slice(0, first)];
            };
            const was = sorted(source, ring);
            also.push((id, at) => {
                const now = new Map(placed).set(id, at);
                const present = ring.filter(key => now.has(key));
                return !ring.includes(id) || !now.has(centre) || present.length < 4
                    || sorted(now, present).join(' ') === was.filter(key => present.includes(key)).join(' ')
                    || sorted(now, present).join(' ') === rotate(was.filter(key => present.includes(key)), present[0]).join(' ');
            });
        }
        return (id, at) => (rules.get(id) ?? []).every(rule => {
            const other = placed.get(rule.other);
            return !other || rule.test(at, other);
        }) && also.every(test => test(id, at));
    }

    /** Make a container fit what is in it. */
    private enclose(cluster: string, ids: string[]): void {
        const id = this.clusters.get(cluster)!.containers[0];
        const contents = ids.map(child => boxOf(this.item(child)));
        if (contents.length === 0) {
            return;
        }
        const box = this.boxes.get(id)!;
        const title = this.titled.get(id)! > 0;
        const need = (pad: number, top: number): ContainerBox => {
            const b = around(contents);
            const more = title ? Math.max(pad, top) : pad;
            return {x: b.x - pad, y: b.y - more, w: b.w + 2 * pad, h: b.h + pad + more};
        };
        const rebuild = this.input.mode === 'rebuild';
        const fits = this.round.has(id)
            ? contents.every(b => corners(b).every(p => inEllipse(p, box, 0.999)))
            : contains(box, need(2, 24));
        if (!this.free(id) || (!rebuild && fits)) {
            if (!fits && contents.length > 0 && ids.some(child => this.movable(child))) {
                throw new Impossible({reason: 'space', ids: [id]});
            }
            return;
        }
        let next = need(PAD, TITLE);
        if (this.round.has(id)) {
            const cx = rebuild ? next.x + next.w / 2 : box.x + box.w / 2;
            const cy = rebuild ? next.y + next.h / 2 : box.y + box.h / 2;
            let w = rebuild ? next.w * Math.SQRT2 : box.w;
            let h = rebuild ? next.h * Math.SQRT2 : box.h;
            if (!rebuild) {
                const by = Math.max(1, ...corners(next).map(p => Math.hypot((p.x - cx) / (w / 2), (p.y - cy) / (h / 2))));
                w *= by;
                h *= by;
            }
            next = {x: cx - w / 2, y: cy - h / 2, w, h};
        } else if (!rebuild) {
            next = around([box, next]);
        }
        if (rebuild) {
            const least = this.input.shrink === false ? box : {w: Math.max(80, this.titled.get(id)!), h: 60};
            const w = Math.max(next.w, least.w);
            const h = Math.max(next.h, least.h);
            next = {x: next.x - (w - next.w) / 2, y: next.y - (this.round.has(id) ? (h - next.h) / 2 : 0), w, h};
        }
        const x = Math.floor(next.x);
        const y = Math.floor(next.y);
        this.boxes.set(id, {x, y, w: Math.ceil(next.x + next.w) - x, h: Math.ceil(next.y + next.h) - y});
    }

    /** Several sets that overlap: every node stays in its part of them. If a part is too small, all sets grow. */
    private solveSets(cluster: string, ids: string[]): void {
        const sets = this.clusters.get(cluster)!.containers;
        const items = ids.map(id => this.item(id));
        const inside = (p: Point, key: string, box: ContainerBox): boolean =>
            this.round.has(key) ? inEllipse(p, box, 1) : centerInBox(p, box);
        const was = new Map(items.map(item => [item.id, sets.map(key => {
            const box = this.boxes.get(key)!;
            return {key, shape: inside(item, key, box), box: centerInBox(item, box)};
        })]));
        const original = new Map(sets.map(key => [key, this.boxes.get(key)!]));
        const hull = around([...original.values()]);
        const cx = Math.round(hull.x + hull.w / 2);
        const cy = Math.round(hull.y + hull.h / 2);
        const growable = sets.every(key => this.free(key)) && ids.every(id => this.movable(id));
        for (let step = 0; step < (growable ? 16 : 1); step++) {
            const by = 1.12 ** step;
            const boxes = new Map(sets.map(key => {
                const b = original.get(key)!;
                return [key, step === 0 ? b : {
                    x: Math.round(cx + (b.x - cx) * by), y: Math.round(cy + (b.y - cy) * by),
                    w: Math.round(b.w * by), h: Math.round(b.h * by),
                }];
            }));
            const right = (item: Item, p: Point): boolean => was.get(item.id)!.every(({key, shape, box: held}) => {
                const box = boxes.get(key)!;
                if (centerInBox(p, box) !== held || inside(p, key, box) !== shape) {
                    return false;
                }
                const own = boxOf({...item, ...p}, 3);
                if (!shape) {
                    const near = {
                        x: Math.max(own.x, Math.min(own.x + own.w, box.x + box.w / 2)),
                        y: Math.max(own.y, Math.min(own.y + own.h, box.y + box.h / 2)),
                    };
                    return this.round.has(key) ? !inEllipse(near, box, 1) : !overlap(own, box);
                }
                const top = this.titled.get(key)! > 0 ? 24 : 0;
                const title = {x: box.x, y: box.y, w: this.titled.get(key)!, h: top};
                return corners(own).every(q => inside(q, key, box)) && (top === 0 || !overlap(own, title));
            });
            const places = this.fill(items, boxes, right, by, {x: cx, y: cy});
            if (places) {
                boxes.forEach((box, key) => this.boxes.set(key, box));
                places.forEach((p, id) => { if (this.movable(id)) { this.put(id, p); } });
                return;
            }
        }
        throw new Impossible({reason: 'space', ids: sets});
    }

    /** Give the nodes of overlapping sets their places, or null if there is not enough room. */
    private fill(
        items: Item[], boxes: Map<string, ContainerBox>, right: (item: Item, p: Point) => boolean, by: number, middle: Point
    ): Map<string, Point> | null {
        const out = new Map<string, Point>();
        const taken: ContainerBox[] = [];
        const grid = around([...boxes.values()]);
        items.filter(item => !this.movable(item.id)).forEach(item => { taken.push(boxOf(item)); });
        for (const item of items.filter(entry => this.movable(entry.id))) {
            let wish = {x: Math.round(middle.x + (item.x - middle.x) * by), y: Math.round(middle.y + (item.y - middle.y) * by)};
            if (this.input.mode === 'rebuild') {
                // The middle of the part it belongs to.
                const step = Math.max(8, Math.min(grid.w, grid.h) / 30);
                const spots: Point[] = [];
                for (let x = grid.x; x <= grid.x + grid.w; x += step) {
                    for (let y = grid.y; y <= grid.y + grid.h; y += step) {
                        if (right(item, {x, y})) {
                            spots.push({x, y});
                        }
                    }
                }
                if (spots.length === 0) {
                    return null;
                }
                wish = {
                    x: Math.round(spots.reduce((a, p) => a + p.x, 0) / spots.length),
                    y: Math.round(spots.reduce((a, p) => a + p.y, 0) / spots.length),
                };
            }
            const at = nearestFree({...item, ...wish}, {obstacles: taken, allowed: p => right(item, p), grid});
            if (!at) {
                return null;
            }
            out.set(item.id, at);
            taken.push(boxOf({...item, ...at}));
        }
        return out;
    }

    /** Which elements have come into conflict, although everything has its place. */
    public check(): void {
        const moved = [...this.at.keys()].filter(id => this.membership(id) !== this.member.get(id));
        if (moved.length > 0) {
            throw new Impossible({reason: 'space', ids: moved});
        }
    }

    public positions(): LayoutMap {
        const out: LayoutMap = {...this.input.positions};
        this.at.forEach((item, id) => {
            if (this.free(id)) {
                out[id] = {x: item.x, y: item.y};
            }
        });
        return out;
    }

    public box(id: string): ContainerBox | undefined {
        return this.boxes.get(id);
    }

    public concerns(rel: VimiRelation): boolean {
        return this.scope.has(rel.sourceid) || this.scope.has(rel.targetid);
    }
}

/** The four corners of a box. */
function corners(b: ContainerBox): Point[] {
    return [{x: b.x, y: b.y}, {x: b.x + b.w, y: b.y}, {x: b.x, y: b.y + b.h}, {x: b.x + b.w, y: b.y + b.h}];
}

/** Whether a point is in the ellipse that fills a box. */
function inEllipse(p: Point, box: ContainerBox, limit: number): boolean {
    return Math.hypot((p.x - box.x - box.w / 2) / (box.w / 2), (p.y - box.y - box.h / 2) / (box.h / 2)) <= limit;
}

/** A sequence that goes round, beginning with one of its members. */
function rotate(ids: string[], first: string): string[] {
    const at = Math.max(0, ids.indexOf(first));
    return [...ids.slice(at), ...ids.slice(0, at)];
}

/**
 * Tidy up.
 *
 * @param input The map and what is to be done with it.
 * @returns The new arrangement, or why there is none.
 */
export function tidyMap(input: TidyInput): TidyResult {
    let result = tidyOnce(input);
    // Beside something that stays where it is, a part can come to stand in another order than it
    // had. Then the arrangement by the new order is what the next call would make of it.
    const tied = input.mode === 'rebuild' && (input.selection !== null || input.fixed.size > 0);
    for (let round = 0; tied && round < 6 && result.changed; round++) {
        const {positions, containers: boxes, routes} = result;
        const next = tidyOnce({
            ...input, positions, routes,
            containers: (input.containers ?? []).map(container => boxes[container.stableid]
                ? {...container, geometryjson: serializeGeometry(boxes[container.stableid])} : container),
        });
        if (!next.changed) {
            break;
        }
        result = {...next, containers: {...boxes, ...next.containers}};
    }
    return result;
}

/**
 * Tidy up as far as one look at the map goes.
 *
 * @param input The map and what is to be done with it.
 * @returns The new arrangement, or why there is none.
 */
function tidyOnce(input: TidyInput): TidyResult {
    const {nodes, containers = [], positions, routes = {}} = input;
    const none = (conflict: TidyConflict | null): TidyResult =>
        ({conflict, positions, containers: {}, routes, changed: false});
    const rules = input.formconfig?.layout?.tidy;
    if (!rules) {
        // Without the rules of its form a map could only be arranged by those of another one.
        return none({reason: 'rules', ids: []});
    }
    if (nodes.length === 0 && containers.length === 0) {
        return none(null);
    }
    const margin = new Map<string, number>();
    for (let round = 0; ; round++) {
        try {
            const tidying = new Tidying(input, rules, margin);
            tidying.solve();
            tidying.check();
            const placed = tidying.positions();
            const boxes: Record<string, ContainerBox> = {};
            const shown = containers.map(container => {
                const box = tidying.box(container.stableid);
                const old = parseGeometry(container.geometryjson);
                if (!box || !old || (box.x === old.x && box.y === old.y && box.w === old.w && box.h === old.h)) {
                    return container;
                }
                boxes[container.stableid] = box;
                return {...container, geometryjson: serializeGeometry(box)};
            });
            const lines = leadLines({...input, positions: placed, containers: shown}, rel => tidying.concerns(rel));
            const text = lines.trouble.filter(entry => entry.reason === 'text');
            const [first] = lines.trouble;
            if (first && (first.reason === 'line' || round >= 5)) {
                return none({
                    reason: first.reason, ids: [first.relation.stableid, first.relation.sourceid, first.relation.targetid],
                });
            }
            if (text.length > 0) {
                // There is no room for a label between these nodes. Give them some.
                text.forEach(({relation}) => [relation.sourceid, relation.targetid].forEach(id =>
                    margin.set(id, (margin.get(id) ?? 0) + 14)));
                continue;
            }
            const moved = nodes.some(({stableid: id}) =>
                placed[id]?.x !== positions[id]?.x || placed[id]?.y !== positions[id]?.y);
            const changed = moved || Object.keys(boxes).length > 0 || JSON.stringify(sorted(lines.routes, input)) !==
                JSON.stringify(sorted(routes, input));
            return changed ? {conflict: null, positions: placed, containers: boxes, routes: lines.routes, changed} : none(null);
        } catch (error) {
            if (error instanceof Impossible) {
                return none(error.conflict);
            }
            throw error;
        }
    }
}

/** The routes that are in effect, in a fixed order, so that two sets of them can be compared. */
function sorted(routes: RouteMap, input: TidyInput): unknown {
    return input.relations.filter(rel => {
        const route = routes[rel.stableid];
        const a = input.positions[rel.sourceid];
        const b = input.positions[rel.targetid];
        return route && a && b && Math.hypot(route.a.x - a.x, route.a.y - a.y, route.b.x - b.x, route.b.y - b.y) < 0.5;
    }).map(rel => {
        const {a, b, p, l} = routes[rel.stableid];
        return [rel.stableid, a.x, a.y, b.x, b.y, p.map(q => [q.x, q.y]), l ? [l.x, l.y] : null];
    });
}

