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
 * Leads relations around what is in their way, and finds a free place for every label.
 *
 * The result is stored with the layout. It belongs to the two places the relation connects, so
 * it is of no effect any more as soon as one of its nodes is moved.
 *
 * @module     mod_vimipad/graph/tidy/lines
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {labelBounds, textWidth} from '../../canvas/content_bounds';
import {ContainerBox, parseGeometry} from '../../canvas/container_geometry';
import {MapParts, PlacedMap, placeMap} from '../../canvas/map_geometry';
import {alongLine, drawRelation, fittingRoute} from '../../canvas/relation_path';
import {Point, RelationRoute, RouteMap, VimiRelation} from '../../types';
import {boxOf, nearestFree, overlap} from './space';

/** How close a line may come to a node that it does not belong to. */
const CLEAR = 4;

/** How far away a line is led around a node. */
const AWAY = 14;

/** What a bend costs, in units of length. */
const BEND = 40;

/** What it costs to cross another line. */
const CROSSING = 60;

/** Up to how many lines crossings are avoided. */
const MANY = 80;

/** How far a label may be from its line. */
const LABEL_REACH = 56;

/** Whether a piece of a line touches a box. */
export function touches(a: Point, b: Point, box: ContainerBox): boolean {
    const right = box.x + box.w;
    const bottom = box.y + box.h;
    // Most boxes are nowhere near, and this is asked very often.
    if ((a.x <= box.x && b.x <= box.x) || (a.x >= right && b.x >= right)
        || (a.y <= box.y && b.y <= box.y) || (a.y >= bottom && b.y >= bottom)) {
        return false;
    }
    let from = 0;
    let to = 1;
    const dx = b.x - a.x;
    const dy = b.y - a.y;
    if (dx !== 0) {
        const near = ((dx > 0 ? box.x : right) - a.x) / dx;
        const far = ((dx > 0 ? right : box.x) - a.x) / dx;
        from = Math.max(from, near);
        to = Math.min(to, far);
    }
    if (dy !== 0) {
        const near = ((dy > 0 ? box.y : bottom) - a.y) / dy;
        const far = ((dy > 0 ? bottom : box.y) - a.y) / dy;
        from = Math.max(from, near);
        to = Math.min(to, far);
    }
    return from < to - 1e-9;
}

/** Whether a whole line touches a box. */
export const lineTouches = (points: Point[], box: ContainerBox): boolean =>
    points.some((p, i) => i > 0 && touches(points[i - 1], p, box));

/** Whether two pieces of lines cross. */
function crosses(a: Point, b: Point, c: Point, d: Point): boolean {
    const side = (p: Point, q: Point, r: Point): number => (q.x - p.x) * (r.y - p.y) - (q.y - p.y) * (r.x - p.x);
    return side(a, b, c) * side(a, b, d) < 0 && side(c, d, a) * side(c, d, b) < 0;
}

/** What a way has to respect. */
interface Terrain {
    from: Point;
    to: Point;
    /** The boxes of both ends. The way leaves the first and enters the second, but passes neither. */
    ends: ContainerBox[];
    obstacles: ContainerBox[];
    lines: Point[][];
    square: boolean;
    away: number;
}

/** The cheapest way between two points, or null. */
function findWay(terrain: Terrain): Point[] | null {
    const {from, to, ends, obstacles, lines, square, away} = terrain;
    const all = [...obstacles, ...ends];
    const grow = (box: ContainerBox, by: number): ContainerBox =>
        ({x: box.x - by, y: box.y - by, w: box.w + 2 * by, h: box.h + 2 * by});
    // Only what turns out to be in the way takes part, so that a large map stays quick.
    let known = obstacles.filter(box => touches(from, to, grow(box, CLEAR)));
    for (let round = 0; round < 24; round++) {
        const spots: Point[] = [from, to];
        const near = [...known, ...ends];
        if (square) {
            const xs = [from.x, to.x, (from.x + to.x) / 2, ...near.flatMap(b => [b.x - away, b.x + b.w + away])];
            const ys = [from.y, to.y, (from.y + to.y) / 2, ...near.flatMap(b => [b.y - away, b.y + b.h + away])];
            new Set(xs).forEach(x => new Set(ys).forEach(y => {
                if (!(x === from.x && y === from.y) && !(x === to.x && y === to.y)) {
                    spots.push({x, y});
                }
            }));
        } else {
            near.forEach(box => {
                const g = grow(box, away);
                spots.push({x: g.x, y: g.y}, {x: g.x + g.w, y: g.y}, {x: g.x, y: g.y + g.h}, {x: g.x + g.w, y: g.y + g.h});
            });
        }
        const walls = known.map(box => grow(box, CLEAR));
        const own = ends.map(box => grow(box, 1));
        const usable = spots.filter((p, i) => i < 2 || ![...known, ...ends].some(b =>
            p.x > b.x - CLEAR && p.x < b.x + b.w + CLEAR && p.y > b.y - CLEAR && p.y < b.y + b.h + CLEAR));
        const open = (i: number, j: number): boolean => {
            const a = usable[i];
            const b = usable[j];
            if (square && Math.abs(a.x - b.x) > 0.01 && Math.abs(a.y - b.y) > 0.01) {
                return false;
            }
            return !walls.some(box => touches(a, b, box))
                && !own.some((box, k) => i !== k && j !== k && touches(a, b, box));
        };
        // Whoever is closer to the end is asked first.
        const rest = usable.map(p => Math.hypot(p.x - to.x, p.y - to.y));
        const cost = usable.map(() => Infinity);
        const before = usable.map(() => -1);
        const done = usable.map(() => false);
        cost[0] = 0;
        for (;;) {
            let at = -1;
            let least = Infinity;
            for (let i = 0; i < usable.length; i++) {
                if (!done[i] && cost[i] + rest[i] < least) {
                    least = cost[i] + rest[i];
                    at = i;
                }
            }
            if (at < 0 || at === 1) {
                break;
            }
            done[at] = true;
            for (let next = 1; next < usable.length; next++) {
                const a = usable[at];
                const b = usable[next];
                const length = Math.hypot(b.x - a.x, b.y - a.y);
                if (done[next] || next === at || cost[at] + length >= cost[next] || !open(at, next)) {
                    continue;
                }
                const past = before[at] < 0 ? null : usable[before[at]];
                const straight = past !== null
                    && Math.abs((a.x - past.x) * (b.y - a.y) - (a.y - past.y) * (b.x - a.x)) < 0.01;
                let price = cost[at] + length + (past === null || straight ? 0 : BEND);
                lines.forEach(line => line.forEach((p, k) => {
                    price += k > 0 && crosses(a, b, line[k - 1], p) ? CROSSING : 0;
                }));
                if (price < cost[next] - 1e-6) {
                    cost[next] = price;
                    before[next] = at;
                }
            }
        }
        if (cost[1] === Infinity) {
            return null;
        }
        const way: Point[] = [];
        for (let i = 1; i >= 0; i = before[i]) {
            way.unshift(usable[i]);
        }
        const more = all.filter(box => !known.includes(box) && !ends.includes(box) && lineTouches(way, grow(box, CLEAR)));
        if (more.length === 0) {
            // Points in the middle of a straight piece say nothing.
            return way.filter((p, i) => i === 0 || i === way.length - 1
                || Math.abs((p.x - way[i - 1].x) * (way[i + 1].y - p.y) - (p.y - way[i - 1].y) * (way[i + 1].x - p.x)) > 0.01);
        }
        known = [...known, ...more];
    }
    return null;
}

/** What could not be solved. */
export interface LineTrouble {
    reason: 'line' | 'text';
    relation: VimiRelation;
}

/** The boxes that a label must not cover: nodes and the titles of containers. */
function labelObstacles(map: PlacedMap): ContainerBox[] {
    const boxes = map.nodes.map(node => {
        const at = map.geometry.positionOf(node.stableid);
        return boxOf({id: node.stableid, ...at, ...map.geometry.sizeOf(node.stableid, node.label)}, 1);
    });
    (map.containers ?? []).forEach(container => {
        const box = parseGeometry(container.geometryjson);
        if (box && container.label) {
            boxes.push({x: box.x, y: box.y, w: Math.max(box.w, 10 + textWidth(container.label, 13)), h: 24});
        }
    });
    return boxes;
}

/**
 * Lead the relations of a map.
 *
 * @param parts The map, with everything in its final place and the routes it has had.
 * @param concerns Which relations may get another way and another place for their label.
 * @returns The routes, and what could not be solved.
 */
export function leadLines(
    parts: MapParts, concerns: (rel: VimiRelation) => boolean
): {routes: RouteMap; trouble: LineTrouble[]} {
    const map = placeMap({...parts, routes: undefined});
    const {geometry, line, tree} = map;
    const boxes = new Map(map.nodes.map(node => [node.stableid, boxOf({
        id: node.stableid, ...geometry.positionOf(node.stableid), ...geometry.sizeOf(node.stableid, node.label),
    })]));
    const drawn = new Map<string, Point[]>();
    const routes: RouteMap = {};
    const trouble: LineTrouble[] = [];
    const draw = (rel: VimiRelation): ReturnType<typeof drawRelation> =>
        drawRelation(rel, map.nodes, {...geometry, routeOf: id => routes[id]}, line, tree);
    const ends = (rel: VimiRelation): {a: Point; b: Point} => ({
        a: {...geometry.positionOf(rel.sourceid)}, b: {...geometry.positionOf(rel.targetid)},
    });
    // What covers an end of the relation itself cannot be avoided. It is there because nobody may move it.
    const foreign = (rel: VimiRelation): ContainerBox[] => [...boxes]
        .filter(([id, box]) => id !== rel.sourceid && id !== rel.targetid
            && !overlap(box, boxes.get(rel.sourceid)!) && !overlap(box, boxes.get(rel.targetid)!))
        .map(([, box]) => box);
    const clear = (rel: VimiRelation, points: Point[]): boolean => !foreign(rel).some(box =>
        lineTouches(points, {x: box.x - CLEAR / 2, y: box.y - CLEAR / 2, w: box.w + CLEAR, h: box.h + CLEAR}));

    const usable = map.relations.filter(rel => boxes.has(rel.sourceid) && boxes.has(rel.targetid));
    // First the lines that stay as they are, so that the others can go around them.
    const open: VimiRelation[] = [];
    for (const rel of usable) {
        const {a, b} = ends(rel);
        const old = fittingRoute(parts.routes?.[rel.stableid], a, b);
        if (old) {
            routes[rel.stableid] = old;
        }
        const {points} = draw(rel);
        if (concerns(rel) && !clear(rel, points)) {
            delete routes[rel.stableid];
            open.push(rel);
        } else {
            drawn.set(rel.stableid, points);
        }
    }
    for (const rel of open) {
        const {a, b} = ends(rel);
        const plain = draw(rel);
        if (clear(rel, plain.points)) {
            drawn.set(rel.stableid, plain.points);
            continue;
        }
        const station = geometry.boneStation(rel.stableid);
        const slot = geometry.siblingSlots.get(rel.stableid)?.index ?? 0;
        const own = [boxes.get(rel.sourceid)!, boxes.get(rel.targetid)!];
        let found = false;
        // A little further away for every line between the same two nodes, and if a curve cuts a corner.
        for (const away of [AWAY + 10 * slot, AWAY + 10 * slot + 12, AWAY / 2 + 1]) {
            const way = findWay({
                from: a, to: station ?? b, ends: station ? [own[0]] : own, obstacles: foreign(rel),
                // Among very many lines nobody can follow one more crossing or less.
                lines: drawn.size > MANY ? [] : [...drawn.values()], square: line === 'orthogonal', away,
            });
            if (way) {
                const p = way.length > 2 ? way.slice(1, -1) : [alongLine(way)];
                routes[rel.stableid] = {a, b, p: p.map(q => ({x: Math.round(q.x), y: Math.round(q.y)}))};
                found = clear(rel, draw(rel).points);
                if (found) {
                    break;
                }
            }
        }
        if (!found) {
            delete routes[rel.stableid];
            trouble.push({reason: 'line', relation: rel});
        }
        drawn.set(rel.stableid, draw(rel).points);
    }

    // Then the labels: first those that stay, then the others, each as close to its middle as it can be.
    const fixed = labelObstacles(map);
    const written: ContainerBox[] = [];
    const homeless: VimiRelation[] = [];
    const labelled = usable.filter(rel => rel.label);
    const touchesAny = (box: ContainerBox): boolean => [...fixed, ...written].some(other => overlap(box, other));
    for (const rel of labelled) {
        const box = labelBounds(rel.label, draw(rel).label);
        if (touchesAny(box) && concerns(rel)) {
            homeless.push(rel);
        } else {
            written.push(box);
        }
    }
    for (const rel of homeless) {
        const route: RelationRoute = routes[rel.stableid] ?? {...ends(rel), p: []};
        delete route.l;
        const points = drawn.get(rel.stableid)!;
        const place = freeLabel(rel.label, points, [...fixed, ...written], [...drawn].filter(([id]) => id !== rel.stableid)
            .map(([, other]) => other));
        if (!place) {
            trouble.push({reason: 'text', relation: rel});
            written.push(labelBounds(rel.label, draw(rel).label));
            continue;
        }
        routes[rel.stableid] = {...route, l: place};
        written.push(labelBounds(rel.label, place));
    }
    return {routes, trouble};
}

/** How far a point is from a line. */
export function distanceTo(at: Point, points: Point[]): number {
    let least = Infinity;
    points.forEach((b, i) => {
        const a = points[Math.max(0, i - 1)];
        const length = (b.x - a.x) ** 2 + (b.y - a.y) ** 2;
        const t = length === 0 ? 0
            : Math.max(0, Math.min(1, ((at.x - a.x) * (b.x - a.x) + (at.y - a.y) * (b.y - a.y)) / length));
        least = Math.min(least, Math.hypot(at.x - a.x - t * (b.x - a.x), at.y - a.y - t * (b.y - a.y)));
    });
    return least;
}

/** A free place for a label beside its own line, closer to it than to any other. */
function freeLabel(label: string, points: Point[], obstacles: ContainerBox[], others: Point[][]): Point | null {
    const {w, h} = labelBounds(label, {x: 0, y: 0});
    const belongs = (at: Point): boolean => {
        const own = distanceTo(at, points);
        return own <= LABEL_REACH && (own < 4 || !others.some(other => distanceTo(at, other) < own - 1));
    };
    for (const share of [0.5, 0.42, 0.58, 0.34, 0.66, 0.26, 0.74, 0.18, 0.82]) {
        const on = alongLine(points, share);
        // The point of a label is at its lower edge; its middle is what is placed here.
        const item = {id: '', x: on.x, y: on.y - h / 2, w, h};
        if (!obstacles.some(box => overlap(boxOf(item), box))) {
            return {x: Math.round(on.x), y: Math.round(on.y)};
        }
    }
    for (const share of [0.5, 0.35, 0.65, 0.2, 0.8]) {
        const on = alongLine(points, share);
        const at = nearestFree({id: '', x: Math.round(on.x), y: Math.round(on.y - h / 2), w, h}, {
            obstacles: obstacles.map(box => ({x: box.x + 7, y: box.y + 7, w: box.w - 14, h: box.h - 14})),
            allowed: p => belongs({x: p.x, y: p.y + h / 2}),
        });
        if (at) {
            return {x: Math.round(at.x), y: Math.round(at.y + h / 2)};
        }
    }
    return null;
}
