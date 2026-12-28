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
import {arrangeLayout, CANVAS_HEIGHT, CANVAS_WIDTH, computeLayout, keepOnCanvas} from '../src/graph/autolayout';
import {fishboneLayout, layoutFromTopology, spineExtent, spineY} from '../src/graph/fishbone_layout';
import {fishboneTopology} from '../src/graph/fishbone_topology';
import {fishboneEdgeDirs, refineArrangement} from '../src/graph/refine/refine_arrange';
import {
    buildProblem, defaultRefineOptions, fitContainers, RefineContainer, refineLayout, RefineNode,
} from '../src/graph/refine/refine_layout';
import {stockflowSeed} from '../src/graph/stockflow_layout';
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
        complete(arrangeLayout(untidy, relations, profile), untidy);
        complete(computeLayout(untidy, {}, relations, profile), untidy);
        complete(arrangeLayout(nodes('only'), [], profile), nodes('only'));
        const cycle = nodes('x', 'y');
        complete(arrangeLayout(cycle, rels('x>y', 'y>x'), profile), cycle);
        expect(arrangeLayout([], [], profile)).toEqual({});
        expect(Object.keys(refineArrangement({
            nodes: untidy, relations, containers: [], profile, positions: Object.fromEntries(untidy.map(n => [n.stableid, {x: 500, y: 500}])),
            sizes: {a: {w: 100, h: 50}}, pinned: new Set(['b', 'nowhere']),
        }).positions)).toHaveLength(6);
    });

    test('a pinned node of a system stays while the chain is put in order', () => {
        const chain = nodes('source', 'valve', 'stock');
        const positions = {source: {x: 900, y: 500}, valve: {x: 700, y: 500}, stock: {x: 500, y: 500}};
        const {positions: after} = refineArrangement({
            nodes: chain, relations: rels('source>valve>flow', 'valve>stock>flow'), containers: [], profile: 'stockflow',
            positions, sizes: {}, pinned: new Set(['stock']),
        });
        expect(after.stock).toEqual(positions.stock);
    });

    test('a chain is seeded in order wherever it starts, and rings do not hang', () => {
        const chain = nodes('p', 'q', 'v', 's');
        const seed = stockflowSeed(chain, rels('p>v>flow', 'q>v>flow', 'v>s>flow', 's>p>flow', 'p>p>flow', 'p>gone>flow'), {});
        complete(seed, chain);
        expect(new Set(Object.values(seed).map(({x, y}) => `${x},${y}`)).size).toBe(4);
        expect(stockflowSeed(chain, [], {p: {x: 1, y: 1}})).toEqual({p: {x: 1, y: 1}});
    });
});

describe('boxes', () => {
    const box = (id: string, x: number, y: number, w: number, h: number): {id: string; box: {x: number; y: number; w: number; h: number}} =>
        ({id, box: {x, y, w, h}});

    test('a node in the way moves out, and one in a box too small for the grid stays in it', () => {
        const free = nodes('f', 'g', 'h');
        const whole = [box('all', 900, 500, 600, 600)];
        const layout = arrangeLayout(free, [], '', whole, {});
        complete(layout, free);
        Object.values(layout).forEach(({x, y}) => expect(x > 900 && x < 1500 && y > 500 && y < 1100).toBe(false));
        const inside = arrangeLayout(nodes('i', 'j'), [], '', [box('small', 100, 100, 40, 40)], {i: {x: 120, y: 120}, j: {x: 121, y: 121}});
        expect(Object.values(inside)).toEqual([{x: 120, y: 120}, {x: 120, y: 120}]);
    });

    test('a node outside a map covered by boxes gets a place all the same', () => {
        const full = [box('all', -10, -10, CANVAS_WIDTH + 20, CANVAS_HEIGHT + 20)];
        complete(arrangeLayout(nodes('n'), [], '', full, {}), nodes('n'));
    });

    test('a node on the edge two boxes share keeps its place', () => {
        const touching = [box('l', 0, 0, 100, 100), box('r', 100, 0, 100, 100)];
        const current = {n: {x: 100, y: 50}};
        expect(arrangeLayout(nodes('n'), [], '', touching, current)).toEqual({n: current.n});
        const apart = [box('t', 0, 0, 100, 100), box('b', 0, 100, 100, 100)];
        expect(arrangeLayout(nodes('n'), [], '', apart, {n: {x: 50, y: 100}})).toEqual({n: {x: 50, y: 100}});
    });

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
        expect(fishboneEdgeDirs([]).size).toBe(0);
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

describe('the refiner', () => {
    const at = (id: string, x: number, y: number, over: Partial<RefineNode> = {}): RefineNode => ({stableid: id, x, y, w: 80, h: 40, ...over});

    test('nodes on one spot part, whichever of them is pinned', () => {
        for (const pinned of [['a'], ['b'], ['a', 'b'], []]) {
            const {positions} = refineLayout(['a', 'b'].map(id => at(id, 300, 300, {fixed: pinned.includes(id)})), []);
            const apart = positions.a.x !== positions.b.x || positions.a.y !== positions.b.y;
            expect(apart).toBe(pinned.length < 2);
            pinned.forEach(id => expect(positions[id]).toEqual({x: 300, y: 300}));
        }
    });

    test('nothing to do, nothing done; only the active part moves', () => {
        expect(refineLayout([], []).positions).toEqual({});
        const crowd = [at('a', 300, 300), at('b', 310, 305), at('c', 600, 310)];
        const {positions} = refineLayout(crowd, [{source: 'a', target: 'gone'}, {source: 'a', target: 'a'}], {activeSet: new Set(['b'])});
        expect([positions.a, positions.c]).toEqual([{x: 300, y: 300}, {x: 600, y: 310}]);
        expect(positions.b).not.toEqual({x: 310, y: 305});
    });

    test('directions without a length are no direction', () => {
        const zero = {x: 0, y: 0};
        const {positions} = refineLayout([at('a', 100, 100), at('b', 300, 120)], [{source: 'a', target: 'b', directed: true, dir: zero}], {
            preferredDir: zero, orderAxis: zero, lineConfineStrength: 1, lineConfineAxis: zero, rankStrength: 1,
        });
        Object.values(positions).forEach(({x, y}) => expect(Number.isFinite(x) && Number.isFinite(y)).toBe(true));
    });

    test('only directed edges form ranks, and a budget ends the movement', () => {
        const pair = [at('a', 300, 300), at('b', 300, 320)];
        const down = {preferredDir: {x: 0, y: 1}, rankStrength: 5};
        const gap = (directed: boolean, over: object = {}): number => {
            const {positions} = refineLayout(pair, [{source: 'a', target: 'b', directed}], {...down, scale: 150, ...over});
            return positions.b.y - positions.a.y;
        };
        expect(gap(true)).toBeGreaterThan(gap(false));
        expect(gap(true, {movementBudget: 1e-9})).toBeLessThan(gap(true));
    });

    test('an oval box grows to hold its members and shrinks only when told to', () => {
        const oval = (over: Partial<RefineContainer> = {}): RefineContainer =>
            ({stableid: 'c', x: 100, y: 100, w: 100, h: 60, members: ['a'], shape: 'ellipse', ...over});
        const width = (box: RefineContainer, x: number, shrink: number): number => {
            const options = {...defaultRefineOptions(), containerShrinkRate: shrink};
            const problem = buildProblem([at('a', x, 130)], [], options, [box]);
            fitContainers(problem, options);
            return problem.containers[0].hx * 2;
        };
        expect(width(oval(), 190, 0)).toBeGreaterThan(100);
        expect(width(oval({x: -400, w: 1100, h: 800, y: -270}), 150, 0)).toBe(1100);
        expect(width(oval({x: -400, w: 1100, h: 800, y: -270}), 150, 1)).toBeLessThan(1100);
        expect(width(oval({fixed: true}), 190, 1)).toBe(100);
        expect(width(oval({members: []}), 190, 1)).toBe(100);
    });

    test('a box without a readable place is left out', () => {
        const input = {nodes: nodes('a'), relations: [], profile: 'venn', positions: {a: {x: 150, y: 150}}, sizes: {}};
        const boxes = ['', 'broken', '{"x":100,"y":100,"w":200,"h":150}'].map((geometryjson, i) => ({
            stableid: `c${i}`, type: 'group', label: '', geometryjson, metadatajson: '{"shape":"ellipse"}',
        }));
        expect(Object.keys(refineArrangement({...input, containers: boxes}).containers)).toEqual(['c2']);
    });
});

test('degenerate geometry has an answer', () => {
    expect(rectBorderPoint({x: 5, y: 5}, 10, 10, {x: 5, y: 5})).toEqual({x: 5, y: 5});
    expect(screenToViewBox({x: 9, y: 9}, {left: 0, top: 0, width: 0, height: 0}, {x: 1, y: 2, w: 3, h: 4})).toEqual({x: 1, y: 2});
    expect(decodeLayout('5')).toEqual({positions: {}, sizes: {}});
    expect(decodeLayout('{"v":1}')).toEqual({positions: {}, sizes: {}});
    expect(serialiseNodeStyle({text: {}})).toBe('{}');
    expect(keepOnCanvas({a: {x: 99999, y: -5}}).a.x).toBeLessThanOrEqual(CANVAS_WIDTH);
    expect(keepOnCanvas({a: {x: -99999, y: 99999}}).a.y).toBeLessThanOrEqual(CANVAS_HEIGHT);
});
