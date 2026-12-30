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
 * Maps that are not tidy to begin with - cycles, loops, loose ends, nodes on one
 * spot, boxes without an overlap - still get a place for every node.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {resizeBoxCorner, nestingParents, parseGeometry} from '../src/canvas/container_geometry';
import {rectBorderPoint} from '../src/canvas/connection_geometry';
import {fishboneRouting} from '../src/canvas/fishbone_geometry';
import {decodeLayout} from '../src/canvas/layout_codec';
import {serialiseNodeStyle} from '../src/canvas/node_style';
import {screenToViewBox} from '../src/canvas/viewport';
import {CANVAS_HEIGHT, CANVAS_WIDTH, computeLayout} from '../src/graph/autolayout';
import {fishboneLayout, layoutFromTopology, spineExtent, spineY} from '../src/graph/fishbone_layout';
import {fishboneTopology} from '../src/graph/fishbone_topology';
import {LayoutMap, VimiNode, VimiRelation} from '../src/types';

const nodes = (...ids: string[]): VimiNode[] => ids.map(id => ({stableid: id, type: 'concept', label: id}));
const rels = (...pairs: string[]): VimiRelation[] => pairs.map((pair, i) => {
    const [sourceid, targetid, type = 'related'] = pair.split('>');
    return {stableid: `r${i}`, sourceid, targetid, type, label: '', direction: 1};
});
const complete = (layout: LayoutMap, of: VimiNode[]): void => {
    expect(Object.keys(layout).sort()).toEqual(of.map(n => n.stableid).sort());
    Object.values(layout).forEach(({x, y}) => {
        expect(x).toBeGreaterThanOrEqual(0);
        expect(x).toBeLessThanOrEqual(CANVAS_WIDTH);
        expect(y).toBeGreaterThanOrEqual(0);
        expect(y).toBeLessThanOrEqual(CANVAS_HEIGHT);
    });
};
const PROFILES = ['tree', 'conceptmap', 'mindmap', 'bubblemap', 'fishbone', 'semanticnetwork', 'stockflow', 'timeline', ''];

describe('every form', () => {
    const untidy = nodes('a', 'b', 'c', 'd', 'e', 'f');
    const relations = rels('a>b', 'b>c', 'c>b', 'a>c', 'd>d', 'a>gone', 'gone>a', 'e>f', 'f>e');

    test.each(PROFILES)('"%s" places loops, cycles, second parents and loose ends', profile => {
        complete(computeLayout(untidy, {}, relations, profile), untidy);
        complete(computeLayout(nodes('only'), {}, [], profile), nodes('only'));
        const cycle = nodes('x', 'y');
        complete(computeLayout(cycle, {}, rels('x>y', 'y>x'), profile), cycle);
        expect(computeLayout([], {}, [], profile)).toEqual({});
    });
});

describe('boxes', () => {
    const box = (id: string, x: number, y: number, w: number, h: number): {id: string; box: {x: number; y: number; w: number; h: number}} =>
        ({id, box: {x, y, w, h}});

    test('a corner cannot be pulled through the opposite one', () => {
        const start = {x: 100, y: 100, w: 300, h: 200};
        for (const corner of ['nw', 'ne', 'sw', 'se'] as const) {
            const away = corner.includes('n') ? 1000 : -1000;
            const across = corner.includes('w') ? 1000 : -1000;
            const {x, y, w, h} = resizeBoxCorner(start, corner, across, away);
            expect(w).toBeGreaterThan(0);
            expect(h).toBeGreaterThan(0);
            expect(corner.includes('w') ? x + w : x).toBe(corner.includes('w') ? 400 : 100);
            expect(corner.includes('n') ? y + h : y).toBe(corner.includes('n') ? 300 : 100);
        }
    });

    test('nesting picks the smallest box around, and equal boxes are siblings', () => {
        const items = [box('outer', 0, 0, 900, 900), box('middle', 0, 0, 500, 500), box('twin', 10, 10, 100, 100), box('twin2', 12, 12, 100, 100)]
            .map(({id, box: b}) => ({stableid: id, box: b}));
        for (const order of [items, [...items].reverse()]) {
            expect(nestingParents(order).get('twin')).toBe('middle');
            expect(nestingParents(order).get('middle')).toBe('outer');
        }
        expect(parseGeometry('5')).toBeNull();
        expect(parseGeometry('{"x":1}')).toBeNull();
    });
});

describe('fishbone', () => {
    test('the head is found without a clear sink, too', () => {
        expect(fishboneTopology([], []).head).toBe('');
        expect(fishboneTopology(nodes('b', 'a'), [])).toMatchObject({head: 'a', ambiguous: true, orphans: ['b']});
        expect(fishboneTopology(nodes('a'), [])).toMatchObject({head: 'a', ambiguous: false});
        expect(fishboneTopology(nodes('a', 'b', 'c'), rels('a>b', 'b>a', 'c>a'))).toMatchObject({head: 'a', ambiguous: true});
        expect(fishboneTopology(nodes('a', 'b', 'c', 'd'), rels('a>b', 'c>d'))).toMatchObject({head: 'b', ambiguous: true});
        expect(fishboneTopology(nodes('a', 'b'), rels('a>b', 'a>gone')).head).toBe('b');
    });

    test('categories keep the order and side they were drawn in, unless all sit on one side', () => {
        const three = nodes('e', 'p', 'q', 'r');
        const into = rels('p>e', 'q>e', 'r>e');
        const sides = (layout: LayoutMap): string[] => fishboneTopology(three, into, layout).categories.map(c => `${c.id}:${c.side}`);
        const at = (x: number, y: number): {x: number; y: number} => ({x, y});
        expect(sides({e: at(900, 500), p: at(700, 300), q: at(500, 700), r: at(500, 300)})).toEqual(['q:bottom', 'r:top', 'p:top']);
        expect(sides({e: at(900, 500), p: at(700, 300), q: at(500, 300), r: at(300, 300)})).toEqual(['r:top', 'q:bottom', 'p:top']);
        expect(sides({p: at(700, 300), q: at(500, 700), r: at(300, 300)})).toEqual(['r:top', 'q:bottom', 'p:top']);
        expect(sides({p: at(700, 300)})).toEqual(['p:top', 'q:bottom', 'r:top']);
    });

    test('a map half drawn is still routed', () => {
        const some = nodes('e', 'p', 'q', 's', 'loose');
        const relations = rels('p>e', 'q>e', 's>p', 'loose>gone');
        const topology = fishboneTopology(some, relations);
        const {routes, spine, stations} = fishboneRouting(topology, {p: {x: 100, y: 100}, s: {x: 50, y: 50}}, relations);
        expect(Object.keys(stations)).toEqual(['p']);
        expect(routes.map(route => route.kind)).toEqual(['plain', 'plain', 'sub', 'plain']);
        expect(spine.to.y).toBe(0);
        expect(fishboneRouting(topology, {}, relations).routes.every(route => route.points.length === 0)).toBe(true);
        expect(fishboneRouting(topology, {e: {x: 900, y: 400}, q: {x: 890, y: 100}}, relations).spine.to).toEqual({x: 900, y: 400});
    });

    test('what belongs to no bone is parked in reach', () => {
        const all = nodes('e', 'p', ...Array.from({length: 8}, (_, i) => `loose${i}`));
        complete(fishboneLayout(all, rels('p>e')), all);
        complete(layoutFromTopology({head: '', categories: [], orphans: [], ambiguous: false}, nodes('n')), nodes('n'));
        const {left, right} = spineExtent();
        expect(right).toBeGreaterThan(left);
        expect(spineY()).toBeLessThan(CANVAS_HEIGHT);
    });
});

test('degenerate geometry has an answer', () => {
    expect(rectBorderPoint({x: 5, y: 5}, 10, 10, {x: 5, y: 5})).toEqual({x: 5, y: 5});
    expect(screenToViewBox({x: 9, y: 9}, {left: 0, top: 0, width: 0, height: 0}, {x: 1, y: 2, w: 3, h: 4})).toEqual({x: 1, y: 2});
    expect(decodeLayout('5')).toEqual({positions: {}, sizes: {}, routes: {}});
    expect(decodeLayout('{"v":1}')).toEqual({positions: {}, sizes: {}, routes: {}});
    expect(serialiseNodeStyle({text: {}})).toBe('{}');
});
