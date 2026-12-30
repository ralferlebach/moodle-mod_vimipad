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
 * Maps to be tidied up, and what may never happen to them, in the words of geometry.
 *
 * Nothing here uses the code that tidies up or that draws. The boxes, the lines and the labels
 * are taken from the drawing by the reader of the reference maps.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import React, {act} from 'react';
import {createRoot} from 'react-dom/client';
import {CanvasView} from '../../src/components/CanvasView';
import {FormConfig, LayoutMap, RouteMap, SizeMap, VimiContainer, VimiNode, VimiRelation} from '../../src/types';
import {forms, reader, Seen} from './reference';

(globalThis as unknown as {IS_REACT_ACT_ENVIRONMENT: boolean}).IS_REACT_ACT_ENVIRONMENT = true;

/** A map in the state in which it is tidied up. */
export interface Sketch {
    profile: string;
    nodes: VimiNode[];
    relations: VimiRelation[];
    containers: VimiContainer[];
    positions: LayoutMap;
    sizes: SizeMap;
    routes?: RouteMap;
}

type Box = {x: number; y: number; w: number; h: number};

/** Write down a map: nodes as [id, label, x, y, w, h, shape], relations as [from, to, type, label, direction]. */
export function sketch(
    profile: string,
    nodes: [string, string, number, number, number?, number?, string?][],
    relations: [string, string, string?, string?, number?][] = [],
    containers: [string, string, number, number, number, number, string?][] = [],
): Sketch {
    return {
        profile,
        nodes: nodes.map(([stableid, label, , , , , shape]) => ({
            stableid, type: 'concept', label, metadatajson: shape ? JSON.stringify({shape}) : '',
        })),
        relations: relations.map(([sourceid, targetid, type = 'link', label = '', direction = 1], i) => ({
            stableid: `r${i}`, sourceid, targetid, type, label, direction,
        })),
        containers: containers.map(([stableid, label, x, y, w, h, shape]) => ({
            stableid, type: 'group', label, geometryjson: JSON.stringify({x, y, w, h}),
            metadatajson: shape ? JSON.stringify({shape}) : '',
        })),
        positions: Object.fromEntries(nodes.map(([id, , x, y]) => [id, {x, y}])),
        sizes: Object.fromEntries(nodes.map(([id, label, , , w = Math.max(70, label.length * 8 + 20), h = 40]) => [id, {w, h}])),
    };
}

/** What is seen of a map. */
export async function look(map: Sketch, config: FormConfig = forms[map.profile]): Promise<Seen> {
    const host = document.createElement('div');
    document.body.appendChild(host);
    const root = createRoot(host);
    await act(async () => {
        root.render(React.createElement(CanvasView, {
            state: {
                workspaceid: 1, revision: 1, locked: 1, profile: map.profile, layoutjson: '', nodes: map.nodes,
                relations: map.relations, containers: map.containers,
            },
            layout: map.positions, sizes: map.sizes, routes: map.routes, profile: map.profile, formconfig: config,
            disabled: true, onNodeMoved: () => undefined, t: (key: string) => key,
        }));
    });
    const seen = reader.read(host.querySelector('svg.vimipad-canvas') as Element, {
        nodes: map.nodes.map(n => n.stableid), relations: map.relations.map(r => r.stableid),
        containers: map.containers.map(c => c.stableid),
    });
    await act(async () => { root.unmount(); });
    host.remove();
    return seen;
}

const boxOf = (n: Record<string, unknown>): Box =>
    ({x: Number(n.x) - Number(n.w) / 2, y: Number(n.y) - Number(n.h) / 2, w: Number(n.w), h: Number(n.h)});
const meet = (a: Box, b: Box): boolean =>
    a.x < b.x + b.w - 0.01 && b.x < a.x + a.w - 0.01 && a.y < b.y + b.h - 0.01 && b.y < a.y + a.h - 0.01;

/** Whether a line from point to point runs through a box. Looked at every two units. */
const through = (points: number[][], box: Box): boolean => points.some((p, i) => {
    if (i === 0) {
        return false;
    }
    const [ax, ay] = points[i - 1];
    const steps = Math.max(1, Math.ceil(Math.hypot(p[0] - ax, p[1] - ay) / 2));
    return Array.from({length: steps + 1}, (_, k) => [ax + (p[0] - ax) * k / steps, ay + (p[1] - ay) * k / steps])
        .some(([x, y]) => x > box.x && x < box.x + box.w && y > box.y && y < box.y + box.h);
});

/** The containers a node is in: its middle is within their box, as the server has it. */
export function members(seen: Seen): Record<string, string[]> {
    return Object.fromEntries(Object.entries(seen.containers).map(([id, c]) => [id, c.members as string[]]));
}

/** Which containers are inside another one. */
const within = (a: Box, b: Box): boolean =>
    a.x >= b.x && a.y >= b.y && a.x + a.w <= b.x + b.w && a.y + a.h <= b.y + b.h;

/**
 * Everything that is wrong with the arrangement of a map.
 *
 * @param seen What is seen.
 * @param map The map as it is stored.
 * @param overlapping Pairs of containers that may overlap, as "a b".
 * @returns One line per fault, with the elements.
 */
export function faults(seen: Seen, map: Sketch, overlapping: string[] = []): string[] {
    const ends = new Map(map.relations.map(r => [r.stableid, [r.sourceid, r.targetid]]));
    const out: string[] = [];
    const nodes = Object.entries(seen.nodes).map(([id, n]) => ({id, box: boxOf(n)}));
    const containers = Object.entries(seen.containers).map(([id, c]) => ({id, box: c as unknown as Box, c}));
    nodes.forEach((a, i) => nodes.slice(i + 1).forEach(b => {
        if (meet(a.box, b.box)) {
            out.push(`nodes overlap: ${a.id} ${b.id}`);
        }
    }));
    containers.forEach((a, i) => {
        containers.slice(i + 1).forEach(b => {
            if (meet(a.box, b.box) && !within(a.box, b.box) && !within(b.box, a.box)
                && !overlapping.includes(`${a.id} ${b.id}`)) {
                out.push(`containers overlap: ${a.id} ${b.id}`);
            }
        });
        nodes.forEach(n => {
            const member = (a.c.members as string[]).includes(n.id);
            if (member && !within(n.box, a.box)) {
                out.push(`sticks out of its container: ${n.id} ${a.id}`);
            }
            if (!member && a.c.shape !== 'ellipse' && meet(n.box, a.box)) {
                out.push(`in a foreign container: ${n.id} ${a.id}`);
            }
            const title = {x: a.box.x, y: a.box.y, w: String(a.c.label).length * 8, h: 20};
            if (a.c.label && meet(n.box, title)) {
                out.push(`covers a title: ${n.id} ${a.id}`);
            }
        });
    });
    const labels: {id: string; box: Box}[] = [];
    Object.entries(seen.relations).forEach(([id, r]) => {
        const points = r.points as number[][];
        nodes.forEach(n => {
            if (!ends.get(id)!.includes(n.id) && through(points, n.box)) {
                out.push(`line through a node: ${id} ${n.id}`);
            }
        });
        if (r.labelat) {
            // Eleven pixels high letters, half as wide as high on average.
            const [x, y] = r.labelat as number[];
            const w = String(r.label).length * 5.5;
            labels.push({id, box: {x: x - w / 2, y: y - 10, w, h: 12}});
            if (reader.distance([x, y], points) > 60) {
                out.push(`label away from its line: ${id}`);
            }
        }
    });
    labels.forEach((a, i) => {
        nodes.filter(n => meet(a.box, n.box)).forEach(n => out.push(`label on a node: ${a.id} ${n.id}`));
        labels.slice(i + 1).filter(b => meet(a.box, b.box)).forEach(b => out.push(`labels overlap: ${a.id} ${b.id}`));
    });
    return out;
}

/** How often two lines cross. Lines between the same two nodes run beside each other and do not count. */
export function crossings(seen: Seen): number {
    const all = Object.values(seen.relations);
    const lines = all.map(r => r.points as number[][]);
    const pair = all.map(r => [r.source, r.target].sort().join(' '));
    const side = (p: number[], q: number[], r: number[]): number =>
        Math.sign((q[0] - p[0]) * (r[1] - p[1]) - (q[1] - p[1]) * (r[0] - p[0]));
    let count = 0;
    lines.forEach((a, i) => lines.slice(i + 1).forEach((b, j) => {
        for (let k = 1; pair[i] !== pair[i + 1 + j] && k < a.length; k++) {
            for (let l = 1; l < b.length; l++) {
                count += side(a[k - 1], a[k], b[l - 1]) * side(a[k - 1], a[k], b[l]) < 0
                    && side(b[l - 1], b[l], a[k - 1]) * side(b[l - 1], b[l], a[k]) < 0 ? 1 : 0;
            }
        }
    }));
    return count;
}
