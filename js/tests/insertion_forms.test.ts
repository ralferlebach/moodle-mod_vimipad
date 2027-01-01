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
 * New and copied nodes in every form: what the form says about the picture still holds afterwards.
 *
 * The maps are the reference maps of the 14 forms, so a form that is added with its map is tested as well. They are
 * crowded, and some nodes in them lie on a line, on each other or across an edge, as a form may allow.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {centerInBox, ContainerBox, parseGeometry} from '../src/canvas/container_geometry';
import {labelBounds} from '../src/canvas/content_bounds';
import {hasSpine, MapParts, ownSize, placeMap} from '../src/canvas/map_geometry';
import {drawRelation} from '../src/canvas/relation_path';
import {computeLayout} from '../src/graph/autolayout';
import {freePlace} from '../src/graph/insertion';
import {Point, Size} from '../src/types';
import {nextStableId} from '../src/value_transport';
import {forms, maps} from './support/reference';

const partsOf = ({profile, stored}: typeof maps[0]): MapParts => ({
    nodes: stored.nodes, relations: stored.relations, containers: stored.containers, profile,
    formconfig: forms[profile], positions: stored.layout.pos, sizes: stored.layout.size,
    routes: (stored.layout as {route?: MapParts['routes']}).route,
});
const boxAt = (at: Point, {w, h}: Size): ContainerBox => ({x: at.x - w / 2, y: at.y - h / 2, w, h});
const meet = (a: ContainerBox, b: ContainerBox): boolean =>
    a.x < b.x + b.w - 0.01 && b.x < a.x + a.w - 0.01 && a.y < b.y + b.h - 0.01 && b.y < a.y + a.h - 0.01;
const around = (parts: MapParts, at: Point): string[] => (parts.containers ?? [])
    .filter(({geometryjson}) => centerInBox(at, parseGeometry(geometryjson)!)).map(({stableid}) => stableid);

/** Everything that is drawn of a map, without one node. */
const picture = (parts: MapParts, without = ''): unknown => {
    const placed = placeMap(parts);
    return {
        nodes: parts.nodes.filter(({stableid}) => stableid !== without).map(node =>
            [node.stableid, placed.geometry.positionOf(node.stableid), placed.geometry.sizeOf(node.stableid, node.label)]),
        relations: parts.relations.map(relation => drawRelation(relation, parts.nodes, placed.geometry, placed.line, placed.tree)),
        spine: placed.spine, containers: parts.containers,
    };
};

/** What a box lies on: nodes, labels, and points every two units along the lines. */
const touched = (parts: MapParts, own: ContainerBox): string[] => {
    const placed = placeMap(parts);
    const on = (points: Point[]): boolean => points.slice(1).some((to, i) => {
        const from = points[i];
        const steps = Math.ceil(Math.hypot(to.x - from.x, to.y - from.y) / 2) || 1;
        return Array.from({length: steps + 1}, (_, k) => k / steps).some(part =>
            meet(own, {x: from.x + (to.x - from.x) * part, y: from.y + (to.y - from.y) * part, w: 0.02, h: 0.02}));
    });
    return [
        ...parts.nodes.filter(node => meet(own, boxAt(
            placed.geometry.positionOf(node.stableid), placed.geometry.sizeOf(node.stableid, node.label)))).map(n => n.stableid),
        ...parts.relations.filter(relation => {
            const {points, label} = drawRelation(relation, parts.nodes, placed.geometry, placed.line, placed.tree);
            return on(points) || relation.label !== '' && meet(own, labelBounds(relation.label, label));
        }).map(r => r.stableid),
        ...(placed.spine && on([placed.spine.from, placed.spine.to]) ? ['spine'] : []),
    ];
};
const put = (parts: MapParts, at: Point, size: Size, stableid: string): MapParts => ({
    ...parts, nodes: [...parts.nodes, {stableid, type: 'concept', label: 'New'}],
    positions: {...parts.positions, [stableid]: at}, sizes: {...parts.sizes, [stableid]: size},
});

/** An id for the node, and one that comes first, except where the first id has the spine. */
const idsFor = (parts: MapParts): string[] =>
    hasSpine(parts.formconfig, parts.profile) && parts.relations.length === 0 ? ['zzz'] : ['zzz', '0'];

/** That a place is right, seen from the picture: free, in these containers, and nothing else looks different. */
const expectRight = (parts: MapParts, at: Point | null, size: Size, containers: string[]): void => {
    expect(at).not.toBeNull();
    expect(touched(parts, boxAt(at!, size))).toEqual([]);
    expect(around(parts, at!)).toEqual(containers);
    idsFor(parts).forEach(id => expect(picture(put(parts, at!, size, id), id)).toEqual(picture(parts)));
};
const locked = <T extends {metadatajson?: string}>(all: T[] = []): T[] => all.map(one =>
    ({...one, metadatajson: JSON.stringify({...JSON.parse(one.metadatajson || '{}'), locked: true})}));

test('every installed form has a reference map', () => {
    expect([...new Set(maps.map(map => map.profile))].sort()).toEqual(Object.keys(forms).sort());
    expect(Object.keys(forms).length).toBeGreaterThanOrEqual(14);
});

describe.each(maps.map(map => [map.id, map] as const))('%s', (_id, map) => {
    const parts = partsOf(map);
    const before = JSON.stringify(parts);
    // What is fixed is as much in the way as anything else, and stays as it is.
    const fixed = {...parts, nodes: locked(parts.nodes), relations: locked(parts.relations), containers: locked(parts.containers)};

    test('a new node lies on nothing, belongs to nothing and changes nothing', () => {
        const size = ownSize('New');
        const at = freePlace({map: parts, size, view: null});
        expectRight(parts, at, size, []);
        expect(freePlace({map: fixed, size, view: null})).toEqual(at);
        expect(JSON.stringify(parts)).toBe(before);
    });

    test('a copy of each node lies on nothing, belongs to what its original belongs to and changes nothing', () => {
        for (const {stableid, label} of parts.nodes) {
            const size = parts.sizes[stableid] ?? ownSize(label);
            const at = freePlace({map: parts, size, view: null, original: stableid});
            expectRight(parts, at, size, around(parts, parts.positions[stableid]));
            expect(freePlace({map: fixed, size, view: null, original: stableid})).toEqual(at);
        }
        expect(JSON.stringify(parts)).toBe(before);
    });

    test('there is no copy when the container around the original has room for nothing else', () => {
        for (const {stableid, label} of parts.nodes) {
            const size = parts.sizes[stableid] ?? ownSize(label);
            const {x, y, w, h} = boxAt(parts.positions[stableid], size);
            const tight = {stableid: 'tight', type: 'group', label: '', geometryjson: JSON.stringify({x: x - 8, y: y - 8, w: w + 16, h: h + 16})};
            const full = {...parts, containers: [...parts.containers ?? [], tight]};
            expect([stableid, freePlace({map: full, size, view: null, original: stableid})]).toEqual([stableid, null]);
        }
    });
});

describe('what only some forms have', () => {
    const size = ownSize('Node');
    const node = (stableid: string, metadatajson = ''): MapParts['nodes'][0] => ({stableid, type: 'concept', label: 'Node', metadatajson});
    const map = (profile: string, positions: Record<string, Point>, more: Partial<MapParts> = {}): MapParts => ({
        nodes: Object.keys(positions).map(id => node(id)), relations: [], containers: [], profile, formconfig: forms[profile],
        positions, sizes: {}, ...more,
    });
    const link = (sourceid: string, targetid: string, type: string, label = ''): MapParts['relations'][0] =>
        ({stableid: `${sourceid}-${targetid}`, sourceid, targetid, type, label, direction: 1});
    const copy = (parts: MapParts, original: string): Point | null => freePlace({map: parts, size, view: null, original});

    test('venn: sets overlap, and a copy stays in its part of them', () => {
        const set = (stableid: string, x: number): NonNullable<MapParts['containers']>[0] => ({
            stableid, type: 'group', label: stableid, metadatajson: '{"shape":"ellipse"}', geometryjson: JSON.stringify({x, y: 0, w: 900, h: 700}),
        });
        const parts = map('venn', {left: {x: 280, y: 350}, both: {x: 750, y: 350}, right: {x: 1220, y: 350}, none: {x: 750, y: 900}},
            {containers: [set('A', 0), set('B', 600)]});
        for (const [id, sets] of [['left', ['A']], ['both', ['A', 'B']], ['right', ['B']], ['none', []]] as const) {
            expectRight(parts, copy(parts, id), size, [...sets]);
        }
        expectRight(parts, freePlace({map: parts, size, view: null}), size, []);
        // The part they have in common is full, and there is room on both sides of it.
        const narrow = {...parts, containers: [set('A', 0), set('B', 820)], positions: {...parts.positions, both: {x: 860, y: 350}}};
        expect(around(narrow, narrow.positions.both)).toEqual(['A', 'B']);
        expect(copy(narrow, 'both')).toBeNull();
    });

    test('system dynamics: a valve lies on its flow, its copy beside it, and the flow stays', () => {
        const parts = map('stockflow', {from: {x: 800, y: 600}, valve: {x: 1100, y: 600}, to: {x: 1400, y: 600}}, {
            nodes: [node('from', '{"shape":"stock"}'), node('valve', '{"shape":"valve"}'), node('to', '{"shape":"stock"}')],
            relations: [link('from', 'to', 'flow')],
        });
        expect(touched(parts, boxAt(parts.positions.valve, size))).toEqual(['valve', 'from-to']);
        expectRight(parts, copy(parts, 'valve'), size, []);
    });

    test('fishbone: effect, bones and causes keep their stations, and a copy hangs on none of them', () => {
        const parts = map('fishbone', {
            effect: {x: 1900, y: 700}, up: {x: 1000, y: 460}, down: {x: 1300, y: 940}, cause: {x: 880, y: 300},
        }, {relations: [link('up', 'effect', 'link'), link('down', 'effect', 'link'), link('cause', 'up', 'link')]});
        expect(placeMap(parts).spine).not.toBeNull();
        Object.keys(parts.positions).forEach(id => expectRight(parts, copy(parts, id), size, []));
    });

    test('fishbone without relations: the spine stays with the node that has it, whatever the new one is called', () => {
        const nodes = ['node_9a0000000000', 'node_5b0000000000', 'node_c10000000000'];
        const parts = map('fishbone', Object.fromEntries(nodes.map((id, i) => [id, {x: 700 + 300 * i, y: 500 + 200 * i}])));
        let now = parts;
        for (let i = 0; i < 40; i++) {
            const stableid = nextStableId('node', now.nodes.map(one => one.stableid));
            expect(stableid).toMatch(/^node_[0-9a-f]{12}$/);
            const next = put(now, copy(now, nodes[i % 3])!, size, stableid);
            expect(picture(next, stableid)).toEqual(picture(now));
            // The same as long as nobody has placed anything.
            const [was, is] = [now, next].map(one => computeLayout(one.nodes, {}, [], 'fishbone'));
            expect(is).toMatchObject(was);
            now = next;
        }
        // The spine shows a little to the left of its node. No copy lies on it, wherever its original is.
        for (let x = 840; x <= 1000; x += 20) {
            for (let y = 560; y <= 840; y += 20) {
                if (Math.abs(y - 700) > size.h) {
                    const short = map('fishbone', {node_1: {x: 1000, y: 700}, node_2: {x, y}});
                    expect(placeMap(short).spine).toEqual({from: {x: 920, y: 700}, to: {x: 1000, y: 700}});
                    expectRight(short, copy(short, 'node_2'), size, []);
                }
            }
        }
        expect(nextStableId('node', ['node_fffffffffffe', 'other'])).toMatch(/^node_[0-9a-f]{12}$/);
        expect(nextStableId('node', [])).toMatch(/^node_[0-9a-f]{12}$/);
    });

    test('tree: as long as nobody has placed anything, all of it makes room together', () => {
        const nodes = ['root', 'one', 'two', 'leaf'].map(id => node(id));
        const relations = [link('root', 'one', 'link'), link('root', 'two', 'link'), link('two', 'leaf', 'link')];
        const [was, is] = [nodes, [...nodes, node('0')]].map(all => computeLayout(all, {}, relations, 'tree'));
        const shifts = new Set(nodes.map(({stableid}) => `${is[stableid].x - was[stableid].x} ${is[stableid].y - was[stableid].y}`));
        expect(shifts.size).toBe(1);
    });

    test.each(['timeline', 'flow'])('%s: a copy of an event or a step does not get into the sequence', profile => {
        const ids = ['a', 'b', 'c', 'd'];
        const parts = map(profile, Object.fromEntries(ids.map((id, i) => [id, {x: 700 + 260 * i, y: 600}])),
            {relations: ids.slice(1).map((id, i) => link(ids[i], id, 'sequence', 'then'))});
        ids.forEach(id => {
            const at = copy(parts, id);
            expectRight(parts, at, size, []);
            expect(Math.abs(at!.y - 600)).toBeGreaterThan(size.h);
        });
    });
});
