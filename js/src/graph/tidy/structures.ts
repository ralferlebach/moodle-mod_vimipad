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
 * The arrangements a form can ask for when a map is arranged anew.
 *
 * Which of them fits, and which relations it follows, is said by the form subplugin, see
 * \mod_vimipad\local\form\base::get_tidy_rules(). Nothing in here knows a form by its name.
 *
 * Every arrangement is worked out from the structure of the map and from the order that things
 * already have, so arranging a map that has just been arranged changes nothing.
 *
 * @module     mod_vimipad/graph/tidy/structures
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {fishboneTopology} from '../fishbone_topology';
import {BONE_LEAN} from '../fishbone_layout';
import {textWidth, LABEL_FONT} from '../../canvas/content_bounds';
import {Point, TidyRules} from '../../types';
import {boxOf, GAP, Item, nearestFree} from './space';

/** A relation between two items, which may stand for the containers its ends are in. */
export interface Link {
    id: string;
    from: string;
    to: string;
    label: string;
    /** Whether the arrangement follows it. */
    leads: boolean;
    /** How long it should be, compared with others. */
    length: number;
}

type Places = Map<string, Point>;

/** The free space between two levels, without the label that may stand there. */
const LEVEL = 56;

/** The free space between parts of a map that have nothing to do with each other. */
const APART = 90;

/** The relations that lead, without those that would lead back into a circle. */
export function leading(items: Item[], links: Link[]): Link[] {
    const out = new Map<string, Link[]>();
    const known = new Set(items.map(item => item.id));
    const usable = links.filter(l => l.leads && l.from !== l.to && known.has(l.from) && known.has(l.to));
    usable.forEach(l => out.set(l.from, [...(out.get(l.from) ?? []), l]));
    const entered = new Set(usable.map(l => l.to));
    const state = new Map<string, 'open' | 'done'>();
    const kept: Link[] = [];
    const visit = (start: string): void => {
        // By hand rather than by recursion: a chain can be a thousand nodes long.
        const stack: [string, number][] = [[start, 0]];
        state.set(start, 'open');
        while (stack.length > 0) {
            const top = stack[stack.length - 1];
            const link = (out.get(top[0]) ?? [])[top[1]++];
            if (!link) {
                state.set(top[0], 'done');
                stack.pop();
            } else if (state.get(link.to) !== 'open') {
                kept.push(link);
                if (!state.has(link.to)) {
                    state.set(link.to, 'open');
                    stack.push([link.to, 0]);
                }
            }
        }
    };
    const roots = items.filter(item => !entered.has(item.id));
    [...roots, ...items].forEach(item => { if (!state.has(item.id)) { visit(item.id); } });
    return kept;
}

/** The items by what hangs together, in the order of the items. */
function parts(items: Item[], links: Link[]): Item[][] {
    const near = new Map<string, string[]>(items.map(item => [item.id, []]));
    links.forEach(l => { near.get(l.from)?.push(l.to); near.get(l.to)?.push(l.from); });
    const byId = new Map(items.map(item => [item.id, item]));
    const seen = new Set<string>();
    const out: Item[][] = [];
    for (const item of items) {
        if (seen.has(item.id)) {
            continue;
        }
        seen.add(item.id);
        const part = [item.id];
        for (let i = 0; i < part.length; i++) {
            for (const other of near.get(part[i]) ?? []) {
                if (byId.has(other) && !seen.has(other)) {
                    seen.add(other);
                    part.push(other);
                }
            }
        }
        const members = new Set(part);
        out.push(items.filter(other => members.has(other.id)));
    }
    return out;
}

/** The place on the outline of some placed items. */
function extent(items: Item[], places: Places): {left: number; top: number; right: number; bottom: number} {
    const boxes = items.filter(item => places.has(item.id)).map(item => boxOf({...item, ...places.get(item.id)!}));
    return {
        left: Math.min(...boxes.map(b => b.x)), top: Math.min(...boxes.map(b => b.y)),
        right: Math.max(...boxes.map(b => b.x + b.w)), bottom: Math.max(...boxes.map(b => b.y + b.h)),
    };
}

/** Rows of equal height, as wide as they are high, more or less. */
function rows(items: Item[], places: Places, left: number, top: number): void {
    const columns = Math.max(1, Math.ceil(Math.sqrt(items.length * 1.6)));
    let y = top;
    for (let i = 0; i < items.length; i += columns) {
        const row = items.slice(i, i + columns);
        const height = Math.max(...row.map(item => item.h));
        let x = left;
        row.forEach(item => {
            places.set(item.id, {x: x + item.w / 2, y: y + height / 2});
            x += item.w + GAP;
        });
        y += height + GAP;
    }
}

/** Put parts side by side, one after the other, and what is not connected at all in rows below. */
function assemble(
    items: Item[], links: Link[], arrange: (part: Item[]) => Places
): Places {
    const out: Places = new Map();
    const known = new Set(items.map(item => item.id));
    const linked = new Set(links.filter(l => known.has(l.from) && known.has(l.to)).flatMap(l => [l.from, l.to]));
    const groups = parts(items.filter(item => linked.has(item.id)), links);
    let right = 0;
    for (const part of groups) {
        const places = arrange(part);
        const size = extent(part, places);
        places.forEach((p, id) => out.set(id, {x: p.x - size.left + right, y: p.y - size.top}));
        right += size.right - size.left + APART;
    }
    const loose = items.filter(item => !linked.has(item.id));
    if (loose.length > 0) {
        rows(loose, out, 0, out.size > 0 ? extent(items, out).bottom + APART : 0);
    }
    return out;
}

/** The nearest values to some wishes that are in order and keep their distances. */
export function spread(wishes: number[], distances: number[]): number[] {
    // With the distances taken off, the task is to make a sequence that never falls.
    let sum = 0;
    const offsets = wishes.map((_, i) => { sum += i === 0 ? 0 : distances[i - 1]; return sum; });
    const blocks: {sum: number; count: number}[] = [];
    wishes.forEach((wish, i) => {
        blocks.push({sum: wish - offsets[i], count: 1});
        while (blocks.length > 1) {
            const [a, b] = blocks.slice(-2);
            if (a.sum / a.count <= b.sum / b.count) {
                break;
            }
            blocks.splice(-2, 2, {sum: a.sum + b.sum, count: a.count + b.count});
        }
    });
    return blocks.flatMap(block => Array(block.count).fill(block.sum / block.count) as number[])
        .map((value, i) => value + offsets[i]);
}

/** How many lines cross between two rows of items. */
function crossings(edges: [number, number][]): number {
    let count = 0;
    for (let i = 0; i < edges.length; i++) {
        for (let j = i + 1; j < edges.length; j++) {
            count += (edges[i][0] - edges[j][0]) * (edges[i][1] - edges[j][1]) < 0 ? 1 : 0;
        }
    }
    return count;
}

/**
 * Levels, one after the other in a direction: a tree, a course of events, reasons below a claim.
 *
 * @param items The items.
 * @param links The relations.
 * @param direction Where a relation leads.
 * @param iterations How long a net is improved.
 * @returns The places.
 */
function layers(items: Item[], links: Link[], direction: Point, iterations: number): Places {
    const flat = Math.abs(direction.x) > Math.abs(direction.y);
    const sign = Math.sign(flat ? direction.x : direction.y) || 1;
    const across = (item: Item): number => flat ? item.h : item.w;
    const along = (item: Item): number => flat ? item.w : item.h;
    const now = (item: Item): number => flat ? item.y : item.x;
    const lead = leading(items, links);
    const onLevels = new Set(lead.flatMap(l => [l.from, l.to]));
    const main = items.filter(item => onLevels.has(item.id));
    const byId = new Map(items.map(item => [item.id, item]));
    const index = new Map(items.map((item, i) => [item.id, i]));
    const byNow = (a: Item, b: Item): number => now(a) - now(b) || index.get(a.id)! - index.get(b.id)!;

    const arrange = (part: Item[]): Places => {
        const ids = new Set(part.map(item => item.id));
        const own = lead.filter(l => ids.has(l.from));
        const incoming = new Map<string, Link[]>(part.map(item => [item.id, []]));
        const outgoing = new Map<string, Link[]>(part.map(item => [item.id, []]));
        own.forEach(l => { incoming.get(l.to)!.push(l); outgoing.get(l.from)!.push(l); });

        // The level of an item is the longest way that leads to it.
        const level = new Map<string, number>();
        const open = new Map(part.map(item => [item.id, incoming.get(item.id)!.length]));
        const queue = part.filter(item => open.get(item.id) === 0).map(item => item.id);
        queue.forEach(id => level.set(id, 0));
        for (let i = 0; i < queue.length; i++) {
            for (const l of outgoing.get(queue[i])!) {
                level.set(l.to, Math.max(level.get(l.to) ?? 0, level.get(queue[i])! + 1));
                open.set(l.to, open.get(l.to)! - 1);
                if (open.get(l.to) === 0) {
                    queue.push(l.to);
                }
            }
        }

        // Beside each other there has to be room for a node and for the label of its relation.
        const room = (item: Item): number => Math.max(across(item), ...incoming.get(item.id)!.map(l =>
            flat ? 20 : (l.label ? textWidth(l.label, LABEL_FONT) : 0)));
        const place = new Map<string, number>();
        const single = part.every(item => incoming.get(item.id)!.length <= 1);
        if (single) {
            // A tree. Children stand below their parent, in the order they have already.
            const width = new Map<string, number>();
            [...queue].reverse().forEach(id => {
                const kids = outgoing.get(id)!.map(l => width.get(l.to)!);
                width.set(id, Math.max(room(byId.get(id)!), kids.reduce((a, b) => a + b, 0) + GAP * Math.max(0, kids.length - 1)));
            });
            let start = 0;
            const roots = part.filter(item => incoming.get(item.id)!.length === 0).sort(byNow);
            const settle = (id: string, from: number): void => {
                const kids = outgoing.get(id)!.map(l => byId.get(l.to)!).sort(byNow);
                const total = kids.reduce((a, kid) => a + width.get(kid.id)!, 0) + GAP * Math.max(0, kids.length - 1);
                let at = from + (width.get(id)! - total) / 2;
                kids.forEach(kid => {
                    settle(kid.id, at);
                    at += width.get(kid.id)! + GAP;
                });
                place.set(id, kids.length === 0 ? from + width.get(id)! / 2
                    : (place.get(kids[0].id)! + place.get(kids[kids.length - 1].id)!) / 2);
            };
            roots.forEach(root => { settle(root.id, start); start += width.get(root.id)! + GAP; });
        } else {
            const count = Math.max(...level.values()) + 1;
            let order: Item[][] = Array.from({length: count}, (_, i) =>
                part.filter(item => level.get(item.id) === i).sort(byNow));
            const crossed = (levels: Item[][]): number => {
                const rank = new Map(levels.flatMap(row => row.map((item, i) => [item.id, i] as const)));
                let sum = 0;
                for (let i = 0; i < count; i++) {
                    const byTarget = new Map<number, [number, number][]>();
                    levels[i].forEach(item => outgoing.get(item.id)!.forEach(l => {
                        const to = level.get(l.to)!;
                        byTarget.set(to, [...(byTarget.get(to) ?? []), [rank.get(item.id)!, rank.get(l.to)!]]);
                    }));
                    byTarget.forEach(edges => { sum += crossings(edges); });
                }
                return sum;
            };
            // Sort every level by the middle of its neighbours, as long as that saves crossings.
            let best = crossed(order);
            while (best > 0) {
                const next = order.map(row => [...row]);
                const sort = (i: number, near: Map<string, Link[]>, end: 'from' | 'to'): void => {
                    const rank = new Map(next.flatMap(row => row.map((item, k) => [item.id, k] as const)));
                    const middle = new Map(next[i].map((item, k) => {
                        const others = near.get(item.id)!.map(l => rank.get(l[end])!);
                        return [item.id, others.length > 0 ? others.reduce((a, b) => a + b, 0) / others.length : k];
                    }));
                    next[i].sort((a, b) => middle.get(a.id)! - middle.get(b.id)! || rank.get(a.id)! - rank.get(b.id)!);
                };
                for (let i = 1; i < count; i++) {
                    sort(i, incoming, 'from');
                }
                for (let i = count - 2; i >= 0; i--) {
                    sort(i, outgoing, 'to');
                }
                const now = crossed(next);
                if (now >= best) {
                    break;
                }
                best = now;
                order = next;
            }
            const gaps = order.map(row => row.slice(1).map((item, i) => (room(row[i]) + room(item)) / 2 + GAP));
            order.forEach((row, r) => {
                let at = 0;
                row.forEach((item, i) => { at += i === 0 ? 0 : gaps[r][i - 1]; place.set(item.id, at); });
                const middle = at / 2;
                row.forEach(item => place.set(item.id, place.get(item.id)! - middle));
            });
            for (let round = 0; round < 12; round++) {
                const rowsNow = round % 2 === 0 ? order.map((_, i) => i) : order.map((_, i) => count - 1 - i);
                for (const r of rowsNow) {
                    const wishes = order[r].map(item => {
                        const others = [...incoming.get(item.id)!.map(l => l.from), ...outgoing.get(item.id)!.map(l => l.to)];
                        return others.reduce((a, id) => a + place.get(id)!, 0) / others.length;
                    });
                    spread(wishes, gaps[r]).forEach((value, i) => place.set(order[r][i].id, value));
                }
            }
        }

        // From level to level there has to be room for the largest item and for labels.
        const depth = Math.max(...level.values()) + 1;
        const thick = Array.from({length: depth}, (_, i) =>
            Math.max(...part.filter(item => level.get(item.id) === i).map(along)));
        const starts = [0];
        for (let i = 1; i < depth; i++) {
            const texts = own.filter(l => l.label && level.get(l.from)! < i && level.get(l.to)! >= i)
                .map(l => flat ? textWidth(l.label, LABEL_FONT) + 34 : 20);
            starts.push(starts[i - 1] + (thick[i - 1] + thick[i]) / 2 + Math.max(LEVEL, ...texts));
        }
        const out: Places = new Map();
        part.forEach(item => {
            const a = sign * starts[level.get(item.id)!];
            const c = place.get(item.id)!;
            out.set(item.id, flat ? {x: a, y: c} : {x: c, y: a});
        });
        return out;
    };

    const places = assemble(main, lead, arrange);
    // What only influences the course stands beside what it influences, on the side it is on.
    const rest = items.filter(item => !onLevels.has(item.id));
    const waiting = new Set(rest.map(item => item.id));
    for (let found = true; found;) {
        found = false;
        for (const item of rest) {
            const others = links.filter(l => l.from === item.id || l.to === item.id)
                .map(l => l.from === item.id ? l.to : l.from).filter(id => places.has(id));
            if (!waiting.has(item.id) || others.length === 0) {
                continue;
            }
            const other = byId.get(others[0])!;
            const at = places.get(other.id)!;
            const side = now(item) < now(other) ? -1 : 1;
            const away = side * ((across(item) + across(other)) / 2 + LEVEL);
            const wish = flat ? {x: at.x, y: at.y + away} : {x: at.x + away, y: at.y};
            const taken = items.filter(o => places.has(o.id)).map(o => boxOf({...o, ...places.get(o.id)!}));
            // Not between two that follow each other, or their relation would have to go around it.
            const beside = (p: Point): boolean => side * ((flat ? p.y - at.y : p.x - at.x)) > across(other) / 2;
            places.set(item.id, nearestFree({...item, ...wish}, {obstacles: taken, allowed: beside}) ?? wish);
            waiting.delete(item.id);
            found = true;
        }
    }
    // Relations that say nothing about levels make a net of their own, below.
    const left = rest.filter(item => waiting.has(item.id));
    if (left.length > 0) {
        const at = places.size > 0 ? extent(items, places) : {left: 0, bottom: -APART};
        const net = network(left, links, iterations);
        const size = extent(left, net);
        net.forEach((p, id) => places.set(id, {x: p.x - size.left + at.left, y: p.y - size.top + at.bottom + APART}));
    }
    return places;
}

/** One line in the order of time. */
function line(items: Item[], links: Link[], direction: Point): Places {
    const flat = Math.abs(direction.x) >= Math.abs(direction.y);
    const sign = Math.sign(flat ? direction.x : direction.y) || 1;
    const lead = leading(items, links);
    const order = inSequence(items, lead, item => sign * (flat ? item.x : item.y));
    const out: Places = new Map();
    let at = 0;
    order.forEach((item, i) => {
        const size = flat ? item.w : item.h;
        if (i > 0) {
            const before = order[i - 1];
            const texts = links.filter(l => l.label
                && ((l.from === item.id && l.to === before.id) || (l.to === item.id && l.from === before.id)))
                .map(l => flat ? textWidth(l.label, LABEL_FONT) + 34 : 40);
            at += ((flat ? before.w : before.h) + size) / 2 + Math.max(48, ...texts);
        }
        out.set(item.id, flat ? {x: sign * at, y: 0} : {x: 0, y: sign * at});
    });
    return out;
}

/**
 * Items one after the other: what a relation leads to comes later, otherwise the present order counts.
 *
 * @param items The items.
 * @param lead The relations that lead, without circles.
 * @param now Where an item is at present.
 * @returns The items in sequence.
 */
export function inSequence(items: Item[], lead: Link[], now: (item: Item) => number): Item[] {
    const open = new Map(items.map(item => [item.id, 0]));
    lead.forEach(l => open.set(l.to, (open.get(l.to) ?? 0) + 1));
    const left = [...items];
    const out: Item[] = [];
    while (left.length > 0) {
        const ready = left.filter(item => open.get(item.id) === 0);
        const next = (ready.length > 0 ? ready : left).reduce((a, b) => now(b) < now(a) ? b : a);
        left.splice(left.indexOf(next), 1);
        out.push(next);
        lead.filter(l => l.from === next.id).forEach(l => open.set(l.to, open.get(l.to)! - 1));
    }
    return out;
}

/** The item with the most relations. */
export function centreOf(items: Item[], links: Link[]): Item {
    const degree = new Map<string, number>();
    links.forEach(l => [l.from, l.to].forEach(id => degree.set(id, (degree.get(id) ?? 0) + 1)));
    return items.reduce((a, b) => (degree.get(b.id) ?? 0) > (degree.get(a.id) ?? 0) ? b : a);
}

/** Branches all around a centre, in the order they have already. */
function radial(items: Item[], links: Link[]): Places {
    return assemble(items, links, part => {
        const centre = centreOf(part, links);
        const byId = new Map(part.map(item => [item.id, item]));
        const near = new Map<string, string[]>(part.map(item => [item.id, []]));
        links.filter(l => byId.has(l.from) && byId.has(l.to))
            .forEach(l => { near.get(l.from)!.push(l.to); near.get(l.to)!.push(l.from); });
        const kids = new Map<string, Item[]>();
        const ring = new Map([[centre.id, 0]]);
        const queue = [centre.id];
        for (let i = 0; i < queue.length; i++) {
            const own = part.filter(item => !ring.has(item.id) && near.get(queue[i])!.includes(item.id));
            own.forEach(item => { ring.set(item.id, ring.get(queue[i])! + 1); queue.push(item.id); });
            kids.set(queue[i], own);
        }
        const angle = (item: Item): number => Math.atan2(item.y - centre.y, item.x - centre.x);
        const turn = (a: number): number => ((a % (2 * Math.PI)) + 2 * Math.PI) % (2 * Math.PI);
        kids.forEach((own, id) => {
            if (id === centre.id) {
                // Clockwise, beginning with the branch that was drawn first.
                const first = own.length > 0 ? angle(own[0]) : 0;
                own.sort((a, b) => turn(angle(a) - first) - turn(angle(b) - first));
            } else {
                const from = angle(byId.get(id)!) - Math.PI;
                own.sort((a, b) => turn(angle(a) - from) - turn(angle(b) - from));
            }
        });
        const reach = (item: Item): number => Math.hypot(item.w, item.h) / 2;
        const last = Math.max(...ring.values());
        const largest = Array.from({length: last + 1}, (_, i) =>
            Math.max(...part.filter(item => ring.get(item.id) === i).map(reach)));
        let radii = largest.map(() => 0);
        for (let i = 1; i <= last; i++) {
            radii[i] = radii[i - 1] + largest[i - 1] + largest[i] + 44;
        }
        const share = new Map<string, number>();
        for (let round = 0; round < 8; round++) {
            [...queue].reverse().forEach(id => {
                const r = radii[ring.get(id)!];
                const own = r === 0 ? 0 : 2 * Math.asin(Math.min(1, (reach(byId.get(id)!) + GAP / 2) / r));
                share.set(id, Math.max(own, kids.get(id)!.reduce((a, kid) => a + share.get(kid.id)!, 0)));
            });
            const total = share.get(centre.id)!;
            if (total <= 2 * Math.PI) {
                break;
            }
            radii = radii.map(r => r * Math.max(1.05, total / (2 * Math.PI)));
        }
        const out: Places = new Map([[centre.id, {x: 0, y: 0}]]);
        const settle = (id: string, from: number, to: number): void => {
            const own = kids.get(id)!;
            const total = own.reduce((a, kid) => a + share.get(kid.id)!, 0);
            // What is left over is shared out, so that the branches stand evenly.
            const spare = (to - from - total) / Math.max(1, own.length);
            let at = from;
            own.forEach(kid => {
                const width = share.get(kid.id)! + spare;
                const middle = at + width / 2;
                const r = radii[ring.get(kid.id)!];
                out.set(kid.id, {x: r * Math.cos(middle), y: r * Math.sin(middle)});
                settle(kid.id, at, at + width);
                at += width;
            });
        };
        const firsts = kids.get(centre.id)!;
        const lead = firsts.length > 0
            ? share.get(firsts[0].id)! + (2 * Math.PI - firsts.reduce((a, kid) => a + share.get(kid.id)!, 0)) / firsts.length
            : 0;
        settle(centre.id, -Math.PI / 2 - lead / 2, 1.5 * Math.PI - lead / 2);
        return out;
    });
}

/** A backbone with an effect at its end, and causes along the bones that meet it. */
function spine(items: Item[], links: Link[]): Places {
    const byId = new Map(items.map(item => [item.id, item]));
    const now = Object.fromEntries(items.map(item => [item.id, {x: item.x, y: item.y}]));
    const topology = fishboneTopology(
        items.map(item => ({stableid: item.id, type: '', label: ''})),
        links.map(l => ({stableid: l.id, sourceid: l.from, targetid: l.to, type: '', label: l.label, direction: 1})),
        now
    );
    const out: Places = new Map();
    const head = byId.get(topology.head);
    if (!head) {
        return out;
    }
    const free = {top: -Infinity, bottom: -Infinity};
    let station = 0;
    const tallest = Math.max(head.h, ...topology.categories.map(c => byId.get(c.id)!.h));
    for (const category of topology.categories) {
        const sign = category.side === 'top' ? -1 : 1;
        const root = byId.get(category.id)!;
        const places: Places = new Map();
        let away = tallest / 2 + root.h / 2 + 90;
        places.set(root.id, {x: 0, y: sign * away});
        const rootAway = away;
        let before = root.h;
        const depths = [...new Set(category.ancestors.map(a => a.depth))].sort((a, b) => a - b);
        for (const depth of depths) {
            const row = category.ancestors.filter(a => a.depth === depth).map(a => byId.get(a.id)!);
            const height = Math.max(...row.map(item => item.h));
            away += (before + height) / 2 + LEVEL;
            before = height;
            // Further out along the bone, and side by side away from the effect.
            let x = -(away - rootAway) * BONE_LEAN;
            row.forEach((item, i) => {
                x -= i === 0 ? 0 : item.w / 2;
                places.set(item.id, {x, y: sign * away});
                x -= item.w / 2 + GAP;
            });
        }
        const own = [root, ...category.ancestors.map(a => byId.get(a.id)!)];
        const size = extent(own, places);
        const left = Math.max(free[category.side] + GAP, -1e9);
        station = Math.max(station + 70, (left > -1e8 ? left - size.left : 0) + rootAway * BONE_LEAN);
        const shift = station - rootAway * BONE_LEAN;
        places.forEach((p, id) => out.set(id, {x: p.x + shift, y: p.y}));
        free[category.side] = size.right + shift;
    }
    out.set(head.id, {
        x: Math.max(station + 60, free.top, free.bottom) + head.w / 2 + 40, y: 0,
    });
    const orphans = topology.orphans.map(id => byId.get(id)!);
    if (orphans.length > 0) {
        const size = extent(items, out);
        rows(orphans, out, size.left, size.bottom + APART);
    }
    return out;
}

/** Relations of about equal length in all directions, for a net without a beginning. */
function network(items: Item[], links: Link[], iterations: number): Places {
    return assemble(items, links, part => {
        const n = part.length;
        const index = new Map(part.map((item, i) => [item.id, i]));
        const own = links.filter(l => index.has(l.from) && index.has(l.to) && l.from !== l.to);
        // The distance two items should have: the length of the shortest way between them.
        const near: [number, number][][] = part.map(() => []);
        own.forEach(l => {
            const a = index.get(l.from)!;
            const b = index.get(l.to)!;
            const size = (part[a].w + part[a].h + part[b].w + part[b].h) / 4;
            const label = l.label ? textWidth(l.label, LABEL_FONT) * 0.6 : 0;
            const length = (size + 60 + label) * l.length;
            near[a].push([b, length]);
            near[b].push([a, length]);
        });
        const wish = part.map((_, start) => {
            const distance = new Array<number>(n).fill(Infinity);
            distance[start] = 0;
            const queue = [start];
            for (let i = 0; i < queue.length; i++) {
                for (const [other, length] of near[queue[i]]) {
                    if (distance[queue[i]] + length < distance[other] - 1e-9) {
                        distance[other] = distance[queue[i]] + length;
                        queue.push(other);
                    }
                }
            }
            return distance;
        });
        // Begin on a circle, neighbours next to each other, and move everybody to where the
        // others would like to have it, again and again.
        const centre = index.get(centreOf(part, own).id)!;
        const order = part.map((_, i) => i).sort((a, b) => wish[centre][a] - wish[centre][b] || a - b);
        const radius = 60 * n;
        const at: Point[] = new Array(n);
        order.forEach((i, k) => {
            const angle = 2 * Math.PI * k / n;
            at[i] = i === centre ? {x: 1, y: 1} : {x: radius * Math.cos(angle), y: radius * Math.sin(angle)};
        });
        for (let round = 0; round < iterations; round++) {
            let moved = 0;
            for (let i = 0; i < n; i++) {
                let x = 0;
                let y = 0;
                let weight = 0;
                for (let j = 0; j < n; j++) {
                    if (i !== j) {
                        const w = 1 / (wish[i][j] * wish[i][j]);
                        const dx = at[i].x - at[j].x;
                        const dy = at[i].y - at[j].y;
                        const d = Math.hypot(dx, dy) || 1;
                        x += w * (at[j].x + dx / d * wish[i][j]);
                        y += w * (at[j].y + dy / d * wish[i][j]);
                        weight += w;
                    }
                }
                if (weight > 0) {
                    moved = Math.max(moved, Math.hypot(x / weight - at[i].x, y / weight - at[i].y));
                    at[i] = {x: x / weight, y: y / weight};
                }
            }
            if (moved < 0.05) {
                break;
            }
        }
        untangle(at, own.map(l => [index.get(l.from)!, index.get(l.to)!]));
        return new Map(part.map((item, i) => [item.id, at[i]]));
    });
}

/** Whether two lines cross that have no end in common. */
function cross(a: Point, b: Point, c: Point, d: Point): boolean {
    const side = (p: Point, q: Point, r: Point): number => (q.x - p.x) * (r.y - p.y) - (q.y - p.y) * (r.x - p.x);
    return side(a, b, c) * side(a, b, d) < 0 && side(c, d, a) * side(c, d, b) < 0;
}

/** Let two items change places as long as that saves a crossing. For maps of a size one can survey. */
function untangle(at: Point[], edges: [number, number][]): void {
    if (at.length > 40 || edges.length > 80) {
        return;
    }
    const count = (): number => {
        let sum = 0;
        edges.forEach(([a, b], i) => edges.slice(i + 1).forEach(([c, d]) => {
            sum += a !== c && a !== d && b !== c && b !== d && cross(at[a], at[b], at[c], at[d]) ? 1 : 0;
        }));
        return sum;
    };
    let best = count();
    for (let better = best > 0; better;) {
        better = false;
        for (let i = 0; i < at.length; i++) {
            for (let j = i + 1; j < at.length; j++) {
                [at[i], at[j]] = [at[j], at[i]];
                const now = count();
                if (now < best) {
                    best = now;
                    better = best > 0;
                } else {
                    [at[i], at[j]] = [at[j], at[i]];
                }
            }
        }
    }
}

/**
 * Arrange items as the rules of their form want it.
 *
 * @param items The items, where they are at present.
 * @param links The relations between them.
 * @param rules The rules of the form.
 * @param iterations How long a net is improved.
 * @returns The places, and the item to which the arrangement is tied.
 */
export function arrange(
    items: Item[], links: Link[], rules: TidyRules, iterations: number
): {places: Places; anchor: string} {
    const direction = rules.direction ?? {x: 0, y: 1};
    const lead = leading(items, links);
    switch (rules.structure) {
        case 'layers': {
            const led = new Set(lead.map(l => l.to));
            const root = items.find(item => !led.has(item.id) && lead.some(l => l.from === item.id)) ?? items[0];
            return {places: layers(items, links, direction, iterations), anchor: root.id};
        }
        case 'line': {
            const places = line(items, links, direction);
            return {places, anchor: places.keys().next().value as string};
        }
        case 'spine': {
            const places = spine(items, links);
            return {places, anchor: [...places].reduce((a, b) => b[1].x > a[1].x && b[1].y === 0 ? b : a)[0]};
        }
        case 'radial':
            return {places: radial(items, links), anchor: centreOf(items, links).id};
        case 'network':
            return {places: network(items, links, iterations), anchor: centreOf(items, links).id};
        default: {
            // Notes and groups in rows.
            const places: Places = new Map();
            rows(items, places, 0, 0);
            return {places, anchor: items[0].id};
        }
    }
}
