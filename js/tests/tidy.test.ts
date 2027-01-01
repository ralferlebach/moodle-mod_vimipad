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
 * Tidying up in all forms, both ways, for the whole map and for a selection.
 *
 * Every form has a crowded map and a question that only its own rules answer: does an event still
 * come after the one before it, is a shared element still in both sets? What must never happen in
 * any form is asked in support/geometry.ts, from the drawing.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {tidyMap, TidyInput, TidyResult} from '../src/graph/tidy/tidy';
import {FormConfig, TidyRules} from '../src/types';
import {crossings, faults, look, members, sketch, Sketch} from './support/geometry';
import {forms, Seen} from './support/reference';

type Mode = 'gentle' | 'rebuild';

const run = (map: Sketch, mode: Mode, over: Partial<TidyInput> = {}): TidyResult => tidyMap({
    ...map, routes: map.routes ?? {}, formconfig: forms[map.profile], mode, selection: null, fixed: new Set(), ...over,
});

/** The map after it has been tidied up. */
const after = (map: Sketch, result: TidyResult): Sketch => ({
    ...map, positions: result.positions, routes: result.routes,
    containers: map.containers.map(c => result.containers[c.stableid]
        ? {...c, geometryjson: JSON.stringify(result.containers[c.stableid])} : c),
});

const x = (seen: Seen, id: string): number => Number(seen.nodes[id].x);
const y = (seen: Seen, id: string): number => Number(seen.nodes[id].y);
const rising = (values: number[]): boolean => values.every((v, i) => i === 0 || v > values[i - 1]);

interface Case {
    map: Sketch;
    /** What is selected when only a part is tidied up. */
    part: string[];
    /** What the arrangement says in this form. True if it still says so. */
    says: (seen: Seen, before: Seen) => boolean;
    /** The same for a selection, if less can be said there. */
    partSays?: (seen: Seen, before: Seen) => boolean;
    /** Containers that may overlap. */
    overlapping?: string[];
    /** How many crossings cannot be avoided. */
    crossings?: number;
}

const LONG = 'Wasserdampf kondensiert an kalten Flächen';

const cases: Record<string, Case> = {
    affinity: {
        map: sketch('affinity', [
            ['a1', 'Fast', 40, 60], ['a2', 'Quick to learn', 70, 70], ['a3', 'Simple', 60, 90], ['a4', 'Robust', 90, 100],
            ['b1', 'Cheap', 420, 60], ['b2', 'Low running costs', 430, 75], ['free', 'Blue', 215, 80], ['other', 'Round', 225, 95],
        ], [], [['use', 'Usability', -20, 20, 200, 130], ['cost', 'Costs', 350, 20, 190, 120]]),
        part: ['use', 'other'],
        says: seen => members(seen).use.join() === 'a1,a2,a3,a4' && members(seen).cost.join() === 'b1,b2',
    },
    argument: {
        map: sketch('argument', [
            ['claim', 'We should walk', 0, 0], ['pro1', 'It is healthy', -60, 90], ['pro2', 'It costs nothing', 20, 95],
            ['con', 'It takes time', 90, 100], ['why', 'The heart gets stronger', -40, 180], ['but', LONG, 60, 185],
        ], [['pro1', 'claim', 'support', 'because'], ['pro2', 'claim', 'support'], ['con', 'claim', 'attack', 'but'],
            ['why', 'pro1', 'support'], ['but', 'con', 'attack']]),
        part: ['pro2', 'con', 'but'],
        says: seen => ['pro1', 'pro2', 'con'].every(id => y(seen, id) > y(seen, 'claim'))
            && y(seen, 'why') > y(seen, 'pro1') && y(seen, 'but') > y(seen, 'con')
            && x(seen, 'pro1') < x(seen, 'pro2') && x(seen, 'pro2') < x(seen, 'con'),
    },
    bubblemap: {
        map: sketch('bubblemap', [
            ['hub', 'Volcano', 0, 0, 120, 70], ['n', 'hot', 10, -60], ['ne', 'dangerous for everybody nearby', 70, -50],
            ['e', 'loud', 90, 0], ['s', 'ashes and glowing rocks', 20, 60], ['w', 'grey', -80, 10], ['nw', 'high', -60, -40],
        ], ['n', 'ne', 'e', 's', 'w', 'nw'].map(id => ['hub', id])),
        part: ['n', 'ne', 'e'],
        says: seen => around(seen, 'hub', ['n', 'ne', 'e', 's', 'w', 'nw']),
    },
    causal: {
        map: sketch('causal', [
            ['a', 'Births', 0, 0], ['b', 'Population', 60, 10], ['c', 'Deaths', 120, 20], ['d', 'Food', 70, 60],
            ['e', 'Hunger and illness', 110, 70],
        ], [['a', 'b', 'positive', '+'], ['b', 'a', 'positive', '+'], ['b', 'c', 'positive', '+'], ['c', 'b', 'negative', '-'],
            ['b', 'd', 'negative', '-'], ['d', 'e', 'negative'], ['e', 'c', 'positive', 'more']]),
        part: ['c', 'd', 'e'],
        says: seen => ['a', 'b', 'c', 'd', 'e'].length === Object.keys(seen.nodes).length
            // Going round, neighbours are closer to each other than those who have nothing to do with each other.
            && Math.hypot(x(seen, 'a') - x(seen, 'e'), y(seen, 'a') - y(seen, 'e')) > 60
            && seen.relations.r3.end === 'arrow' && seen.relations.r3.dash === '4 4',
    },
    conceptmap: {
        map: sketch('conceptmap', [
            ['w', 'Water', 0, 0], ['i', 'Ice', 40, 20], ['s', 'Steam', -30, 30], ['c', 'Cloud', 10, 60], ['r', LONG, 60, 80],
            ['x', 'Salt', 20, 95], ['z', 'Sand', 25, 100],
        ], [['w', 'i', 'related', 'freezes to'], ['w', 's', 'related', 'becomes'], ['s', 'c', 'related', 'forms'],
            ['c', 'r', 'related', 'brings'], ['r', 'w', 'related', 'is'], ['i', 'c', 'related', 'can be in']]),
        part: ['r', 'x', 'z'],
        says: seen => Object.keys(seen.nodes).length === 7,
        crossings: 1,
    },
    fishbone: {
        map: sketch('fishbone', [
            ['head', 'Late delivery', 700, 0, 140, 50], ['people', 'People', 100, -120], ['machine', 'Machine', 130, 110],
            ['method', 'Method of working', 160, -110], ['material', 'Material', 180, 120], ['p1', 'Training', 60, -200],
            ['p2', 'Illness', 80, -190], ['m1', 'Wear and tear', 110, 190],
        ], [['people', 'head'], ['machine', 'head'], ['method', 'head'], ['material', 'head'], ['p1', 'people'], ['p2', 'people'],
            ['m1', 'machine']]),
        part: ['people', 'method', 'p1', 'p2'],
        says: seen => rising(['people', 'machine', 'method', 'material'].map(id => x(seen, id)))
            && Object.keys(seen.nodes).every(id => id === 'head' || x(seen, id) < x(seen, 'head'))
            && ['people', 'method', 'p1', 'p2'].every(id => y(seen, id) < y(seen, 'head'))
            && ['machine', 'material', 'm1'].every(id => y(seen, id) > y(seen, 'head'))
            && y(seen, 'p1') < y(seen, 'people') && y(seen, 'm1') > y(seen, 'machine')
            && ['r0', 'r1', 'r2', 'r3'].every(id => seen.relations[id].target === 'spine'),
        partSays: seen => x(seen, 'people') < x(seen, 'method') && x(seen, 'method') < x(seen, 'head')
            && ['people', 'method', 'p1', 'p2'].every(id => y(seen, id) < y(seen, 'head')) && y(seen, 'p1') < y(seen, 'people'),
    },
    flow: {
        map: sketch('flow', [
            ['start', 'Start', 0, 0, 90, 40, 'terminator'], ['in', 'Order', 10, 50, 110, 44, 'parallelogram'],
            ['ask', 'In stock?', 20, 100, 130, 60, 'diamond'], ['pick', 'Pick the goods', -60, 150], ['buy', 'Buy more of them', 60, 160],
            ['end', 'Done', 10, 200, 90, 40, 'terminator'],
        ], [['start', 'in', 'sequence'], ['in', 'ask', 'sequence'], ['ask', 'pick', 'yes', 'yes'], ['ask', 'buy', 'no', 'no'],
            ['buy', 'ask', 'sequence'], ['pick', 'end', 'sequence']]),
        part: ['pick', 'buy', 'end'],
        says: seen => rising(['start', 'in', 'ask', 'pick', 'end'].map(id => y(seen, id))) && y(seen, 'buy') > y(seen, 'ask')
            && x(seen, 'pick') < x(seen, 'buy')
            && Object.values(seen.relations).every(r => r.line === 'orthogonal')
            && seen.nodes.ask.shape === 'diamond' && seen.nodes.in.shape === 'parallelogram',
    },
    mindmap: {
        map: sketch('mindmap', [
            ['t', 'Holidays', 0, 0, 120, 60], ['a', 'Sea', 60, -50], ['b', 'Mountains and lakes', 80, 0], ['c', 'City', 60, 50],
            ['d', 'Home', -70, 10], ['a1', 'Swim', 110, -70], ['a2', 'Read', 115, -50], ['b1', 'Climb', 150, 5], ['d1', 'Sleep', -110, 20],
        ], [['t', 'a'], ['t', 'b'], ['t', 'c'], ['t', 'd'], ['a', 'a1'], ['a', 'a2'], ['b', 'b1'], ['d', 'd1']]),
        part: ['a', 'a1', 'a2'],
        says: seen => around(seen, 't', ['a', 'b', 'c', 'd']),
        partSays: seen => around(seen, 't', ['a', 'b', 'c', 'd']),
    },
    ontology: {
        map: sketch('ontology', [
            ['animal', 'Animal', 0, 0], ['bird', 'Bird', -40, 60], ['fish', 'Fish', 20, 70], ['owl', 'Owl', -50, 120],
            ['wing', 'Wing', 10, 130], ['night', 'Night', -20, 140],
        ], [['bird', 'animal', 'isa', 'is a'], ['fish', 'animal', 'isa', 'is a'], ['owl', 'bird', 'isa'], ['wing', 'bird', 'partof', 'part of'],
            ['owl', 'night', 'associated', 'hunts at']]),
        part: ['owl', 'wing', 'night'],
        says: seen => y(seen, 'bird') > y(seen, 'animal') && y(seen, 'fish') > y(seen, 'animal')
            && y(seen, 'owl') > y(seen, 'bird') && y(seen, 'wing') > y(seen, 'bird')
            && seen.relations.r0.color !== seen.relations.r3.color && seen.relations.r3.dash !== seen.relations.r4.dash,
    },
    semanticnetwork: {
        map: sketch('semanticnetwork', [
            ['a', 'Dog', 0, 0], ['b', 'Animal', 50, 10], ['c', 'Tail', 20, 50], ['d', 'Rex', -40, 30], ['e', 'Brown', 60, 60],
        ], [['a', 'b', 'isa', 'is a'], ['b', 'a', 'associated', 'like'], ['a', 'b', 'hasproperty'], ['c', 'a', 'partof', 'part of'],
            ['d', 'a', 'instanceof'], ['d', 'e', 'hasproperty', 'is'], ['c', 'e', 'hasproperty', 'is']]),
        part: ['c', 'e'],
        // Three relations between the same two nodes, one of them back, side by side.
        says: seen => new Set(['r0', 'r1', 'r2'].map(id => JSON.stringify(seen.relations[id].points))).size === 3
            && seen.relations.r1.source === 'b' && seen.relations.r1.target === 'a',
        partSays: seen => ['r3', 'r5', 'r6'].every(id => seen.relations[id].end === 'arrow'),
    },
    stockflow: {
        map: sketch('stockflow', [
            ['src', 'Supplier', 0, 0, 90, 50, 'cloud'], ['in', 'Delivery', 60, 10, 80, 50, 'valve'], ['stock', 'Store', 110, 0, 110, 60, 'stock'],
            ['wait', 'Transport', 160, 10, 80, 50, 'delay'], ['out', 'Sale', 200, 0, 80, 50, 'valve'], ['sink', 'Customers', 240, 10, 100, 50, 'cloudsink'],
            ['rate', 'Price', 70, 40, 80, 44, 'parameter'], ['want', 'Demand of the customers', 190, 50],
        ], [['src', 'in', 'flow'], ['in', 'stock', 'flow'], ['stock', 'wait', 'flow'], ['wait', 'out', 'flow'], ['out', 'sink', 'flow'],
            ['rate', 'in', 'influence', 'limits'], ['want', 'out', 'influence', 'raises']]),
        part: ['out', 'sink', 'want'],
        says: seen => rising(['src', 'in', 'stock', 'wait', 'out', 'sink'].map(id => x(seen, id)))
            && ['cloud', 'valve', 'stock', 'delay', 'valve', 'cloudsink', 'parameter'].join()
                === ['src', 'in', 'stock', 'wait', 'out', 'sink', 'rate'].map(id => seen.nodes[id].shape).join(),
    },
    timeline: {
        map: sketch('timeline', [
            ['a', '1914', -140, 0], ['b', 'The war becomes a war of positions', 60, 0], ['c', '1916', 120, 0], ['d', '1917', 150, 0],
            ['e', 'End of the war', 210, 0],
        ], [['a', 'b'], ['b', 'c', 'link', 'then'], ['c', 'd'], ['d', 'e'], ['a', 'e', 'link', 'four years']]),
        part: ['c', 'd', 'e'],
        says: seen => rising(['a', 'b', 'c', 'd', 'e'].map(id => x(seen, id)))
            && new Set(['a', 'b', 'c', 'd', 'e'].map(id => y(seen, id))).size === 1,
    },
    tree: {
        map: sketch('tree', [
            ['root', 'Company', 0, 0], ['a', 'Development department', -50, 50], ['b', 'Sales', 0, 55], ['c', 'Service', 50, 60],
            ['a1', 'Design', -80, 110], ['a2', 'Construction', -40, 115], ['c1', 'Hotline', 50, 120],
        ], [['root', 'a'], ['root', 'b'], ['root', 'c'], ['a', 'a1'], ['a', 'a2'], ['c', 'c1', 'link', '', -1]]),
        part: ['a', 'a1', 'a2'],
        says: seen => rising(['a', 'b', 'c'].map(id => x(seen, id))) && x(seen, 'a1') < x(seen, 'a2')
            && ['a', 'b', 'c'].every(id => y(seen, id) > y(seen, 'root'))
            && ['a1', 'a2'].every(id => y(seen, id) > y(seen, 'a')) && y(seen, 'c1') > y(seen, 'c'),
    },
    venn: {
        map: sketch('venn', [
            ['both', 'Bat', 0, 0], ['both2', 'Flying squirrel', 10, 10], ['a', 'Dog', -190, 0], ['a2', 'Cat', -180, 15], ['b', 'Eagle', 190, 0],
            ['b2', 'Swallow', 180, 10], ['none', 'Stone', 420, 0], ['none2', 'Brick', 425, 10],
        ], [], [['A', 'Mammals', -320, -160, 460, 320, 'ellipse'], ['B', 'Can fly', -140, -160, 460, 320, 'ellipse']]),
        part: ['A', 'B', 'none2'],
        says: seen => members(seen).A.join() === 'a,a2,both,both2' && members(seen).B.join() === 'b,b2,both,both2',
        overlapping: ['A B'],
    },
};

/** Whether the neighbours of a centre still follow each other in the same order. */
function around(seen: Seen, centre: string, ids: string[]): boolean {
    const angles = ids.map(id => Math.atan2(y(seen, id) - y(seen, centre), x(seen, id) - x(seen, centre)));
    const turns = angles.map((a, i) => (angles[(i + 1) % ids.length] - a + 4 * Math.PI) % (2 * Math.PI));
    return Math.abs(turns.reduce((a, b) => a + b, 0) - 2 * Math.PI) < 1e-6;
}

test('there is a map for every installed form', () => {
    expect(Object.keys(cases).sort()).toEqual(Object.keys(forms).sort());
});

describe.each(Object.keys(cases))('%s', profile => {
    const {map, part, says, partSays, overlapping, crossings: least = 0} = cases[profile];

    test.each([['gentle', 'all'], ['gentle', 'part'], ['rebuild', 'all'], ['rebuild', 'part']] as const)(
        '%s, %s', async (mode, reach) => {
            const before = await look(map);
            // There has to be something to do, or the rest would prove nothing.
            expect(faults(before, map, overlapping)).not.toEqual([]);
            const selection = reach === 'all' ? null : new Set(part);
            const result = run(map, mode, {selection});
            expect(result.conflict).toBeNull();
            const tidy = after(map, result);
            const seen = await look(tidy);

            const moves = new Set(part.flatMap(id => [id, ...(members(before)[id] ?? [])]));
            // What covers an end that nobody may move cannot be kept off its line.
            const covered = (fault: string): boolean => {
                const [, id, other] = fault.match(/^line through a node: (\S+) (\S+)$/) ?? [];
                const rel = map.relations.find(r => r.stableid === id);
                return !!rel && [rel.sourceid, rel.targetid, other].filter(end => moves.has(end)).length < 2
                    && !moves.has(other) && [rel.sourceid, rel.targetid].some(end => !moves.has(end)
                        && faults(before, map, overlapping).some(f => f === `nodes overlap: ${end} ${other}`
                            || f === `nodes overlap: ${other} ${end}`));
            };
            const concerned = faults(seen, tidy, overlapping).filter(fault => selection === null
                || fault.split(': ')[1].split(' ').some(id => moves.has(id)
                    || map.relations.some(r => r.stableid === id && [r.sourceid, r.targetid].some(end => moves.has(end)))));
            expect(concerned.filter(fault => !selection || !covered(fault))).toEqual([]);
            expect(((reach === 'part' && partSays) || says)(seen, before)).toBe(true);
            expect(members(seen)).toEqual(members(before));
            if (selection) {
                map.nodes.map(n => n.stableid).filter(id => !moves.has(id)).forEach(id => {
                    expect([id, seen.nodes[id].x, seen.nodes[id].y]).toEqual([id, before.nodes[id].x, before.nodes[id].y]);
                });
            } else if (mode === 'rebuild') {
                expect(crossings(seen)).toBeLessThanOrEqual(least);
            }
            // Only places have changed: no size, no end, no arrow, no text.
            const look2 = (s: Seen): unknown => [
                Object.values(s.nodes).map(({x: _x, y: _y, ...rest}) => rest),
                Object.values(s.relations).map(r => [r.label, r.start, r.end, r.color, r.dash, r.width]),
            ];
            expect(look2(seen)).toEqual(look2(before));
            map.relations.filter(r => !selection || [r.sourceid, r.targetid].every(id => moves.has(id))).forEach(r => {
                const {source, target} = seen.relations[r.stableid];
                expect([r.stableid, source, target === 'spine' ? r.targetid : target]).toEqual([r.stableid, r.sourceid, r.targetid]);
            });
            // The same map gives the same result, and a tidy map stays as it is.
            expect(run(map, mode, {selection})).toEqual(result);
            const again = run(tidy, mode, {selection});
            expect([again.conflict, again.changed]).toEqual([null, false]);
        });

    test('its question is answered by its own rules only', async () => {
        const own = forms[profile].layout!.tidy!;
        // The rules of a form that arranges in another way, and a map from which all order is gone.
        const other: TidyRules = own.structure === 'network' ? {...own, structure: 'line', direction: {x: 1, y: 0}}
            : {structure: 'network', types: [], arrows: false, overlap: false};
        const config = (rules: TidyRules): FormConfig =>
            ({...forms[profile], layout: {...forms[profile].layout, tidy: rules}});
        const result = run(map, 'rebuild', {formconfig: config(other)});
        const seen = await look(after(map, result));
        const free = own.structure === 'network' || own.structure === 'rows';
        if (!free) {
            expect(result.conflict === null && says(seen, seen)).toBe(false);
        }
        // Without any rules nothing happens, and this is said.
        const none = tidyMap({
            ...map, mode: 'rebuild', selection: null, fixed: new Set(), formconfig: {...forms[profile], layout: {fishbone: false}},
        });
        expect([none.conflict, none.changed]).toEqual([{reason: 'rules', ids: []}, false]);
    });
});

describe('what a map can have besides', () => {
    const tidied = async (map: Sketch, mode: Mode, over: Partial<TidyInput> = {}): Promise<{result: TidyResult; seen: Seen; map: Sketch}> => {
        const result = run(map, mode, over);
        const tidy = after(map, result);
        return {result, seen: await look(tidy), map: tidy};
    };

    test.each(['gentle', 'rebuild'] as const)('containers in containers keep what is in them, and nobody else (%s)', async mode => {
        const map = sketch('conceptmap', [
            ['a', 'Inside of all of them', 60, 80], ['b', 'In the middle', 90, 95], ['c', 'Only outside', 40, 250], ['d', 'Stranger', 300, 90],
        ], [['a', 'd', 'related', 'leaves'], ['b', 'c']], [
            ['inner', 'Inner', 10, 40, 130, 90], ['middle', 'Middle', 0, 10, 200, 160], ['outer', 'Outer', -20, -20, 260, 330],
        ]);
        const {seen, result, map: tidy} = await tidied(map, mode);
        expect(result.conflict).toBeNull();
        expect(faults(seen, tidy)).toEqual([]);
        expect(members(seen)).toEqual({inner: ['a', 'b'], middle: ['a', 'b'], outer: ['a', 'b', 'c']});
    });

    test.each(['gentle', 'rebuild'] as const)('what is fixed stays, and the others keep away from it (%s)', async mode => {
        const map = sketch('flow', [
            ['a', 'One', 0, 0], ['b', 'Two', 10, 70], ['c', 'Three', 15, 85], ['d', 'Four', 0, 200], ['e', 'Five', 5, 190],
        ], [['a', 'b'], ['b', 'c'], ['c', 'd'], ['d', 'e']], [['box', 'Locked', 300, 0, 200, 120]]);
        const {seen, result, map: tidy} = await tidied(map, mode, {fixed: new Set(['b', 'box'])});
        expect(result.conflict).toBeNull();
        expect(faults(seen, tidy)).toEqual([]);
        expect([seen.nodes.b.x, seen.nodes.b.y]).toEqual([10, 70]);
        expect(result.containers).toEqual({});
        expect(rising(['a', 'b', 'c', 'd', 'e'].map(id => y(seen, id)))).toBe(true);
    });

    test('what contradicts itself is said, and nothing is changed', () => {
        // A step between two that are locked in the wrong order.
        const order = sketch('flow', [['a', 'First', 0, 300], ['b', 'Second', 0, 150], ['c', 'Third', 0, 0]], [['a', 'b'], ['b', 'c']]);
        const result = run(order, 'rebuild', {fixed: new Set(['a', 'c'])});
        expect(result).toEqual({
            conflict: {reason: 'space', ids: ['b']}, positions: order.positions, containers: {}, routes: {}, changed: false,
        });
        // Three nodes in a locked box that takes one.
        const full = sketch('affinity', [['a', 'One', 50, 50], ['b', 'Two', 55, 55], ['c', 'Three', 60, 60]], [],
            [['box', '', 0, 20, 110, 70]]);
        for (const mode of ['gentle', 'rebuild'] as const) {
            expect(run(full, mode, {fixed: new Set(['box'])}).conflict?.reason).toBe('space');
        }
        // A part of two sets that cannot grow.
        const sets = sketch('venn', [['a', LONG, 0, 0], ['b', LONG, 5, 5]], [], [
            ['A', '', -150, -60, 220, 120, 'ellipse'], ['B', '', -70, -60, 220, 120, 'ellipse'],
        ]);
        expect(run(sets, 'gentle', {fixed: new Set(['A'])}).conflict).toEqual({reason: 'space', ids: ['A', 'B']});
    });

    test('a circle has no beginning, and still gets an order', async () => {
        const map = sketch('flow', [['a', 'Plan', 0, 0], ['b', 'Do', 5, 5], ['c', 'Check', 10, 10], ['d', 'Act', 15, 15]],
            [['a', 'b'], ['b', 'c'], ['c', 'd'], ['d', 'a', 'sequence', 'again'], ['b', 'b']]);
        const {seen, result, map: tidy} = await tidied(map, 'rebuild');
        expect(result.conflict).toBeNull();
        expect(faults(seen, tidy)).toEqual([]);
        expect(rising(['a', 'b', 'c', 'd'].map(id => y(seen, id)))).toBe(true);
    });

    test('steps that lead to several others change sides if that saves crossings', async () => {
        // Drawn so that the two reasons of each step lie on the wrong side.
        const map = sketch('flow', [
            ['a', 'Left', 0, 0], ['b', 'Right', 200, 0], ['c', 'Follows on the right', 0, 120], ['d', 'Follows on the left', 200, 120],
            ['e', 'End', 100, 240],
        ], [['a', 'd'], ['b', 'c'], ['c', 'e'], ['d', 'e']]);
        const {seen, result, map: tidy} = await tidied(map, 'rebuild');
        expect(result.conflict).toBeNull();
        // Below left what follows on the left.
        expect(Math.sign(x(seen, 'a') - x(seen, 'b'))).toBe(Math.sign(x(seen, 'd') - x(seen, 'c')));
        expect(faults(seen, tidy)).toEqual([]);
    });

    test('on a line, what a relation leads to comes later, wherever it has been', async () => {
        const map = sketch('timeline', [['a', 'First', 500, 0], ['b', 'Second', 250, 0], ['c', 'Third', 0, 0]], [['a', 'b'], ['b', 'c']]);
        const {seen, result} = await tidied(map, 'rebuild');
        expect(result.conflict).toBeNull();
        expect(rising(['a', 'b', 'c'].map(id => x(seen, id)))).toBe(true);
        // A gentle hand does not know better than the person who has drawn it.
        expect((await tidied(map, 'gentle')).result.changed).toBe(false);
    });

    test.each([
        ['with branches', 9, [[0, 1], [0, 2], [0, 3], [2, 4], [1, 5], [0, 6], [0, 7], [6, 8]]],
        ['like a ladder', 10, [[0, 1], [1, 2], [2, 3], [3, 4], [0, 5], [5, 6], [1, 6], [6, 7], [2, 7], [7, 8], [3, 8], [8, 9], [4, 9]]],
    ])('a net %s is untangled', async (_what, count, ends) => {
        const map = sketch('conceptmap', Array.from({length: count}, (_, i) => [`n${i}`, `Node ${i}`, i * 5, i * 3, 80, 40]),
            ends.map(([a, b]) => [`n${a}`, `n${b}`]));
        const {seen, result, map: tidy} = await tidied(map, 'rebuild');
        expect(result.conflict).toBeNull();
        expect(crossings(seen)).toBe(0);
        expect(faults(seen, tidy)).toEqual([]);
    });

    test('a gentle hand moves only what is in the way', async () => {
        const map = sketch('conceptmap', [
            ['far', 'Far away', -900, 700], ['a', 'Stays', 0, 0], ['b', 'Has to move', 20, 10], ['near', 'Close, but not too close', 0, 60],
        ]);
        const {result} = await tidied(map, 'gentle');
        expect(result.positions.far).toEqual({x: -900, y: 700});
        expect(result.positions.a).toEqual({x: 0, y: 0});
        expect(result.positions.near).toEqual({x: 0, y: 60});
        expect(Math.hypot(result.positions.b.x - 20, result.positions.b.y - 10)).toBeLessThan(160);
    });

    test('a map that is tidy already is no step in the history', () => {
        const map = sketch('conceptmap', [['a', 'One', 0, 0], ['b', 'Two', 300, 0]], [['a', 'b', 'related', 'then']]);
        const result = run(map, 'gentle');
        expect([result.changed, result.conflict]).toEqual([false, null]);
        expect(run({...map, nodes: [], relations: []}, 'rebuild').changed).toBe(false);
    });

    test('a line goes around what is in its way, and stays there when it is asked again', async () => {
        for (const profile of ['conceptmap', 'causal', 'flow']) {
            const map = sketch(profile, [['a', 'From', 0, 0], ['b', 'In the way', 5, 150], ['c', 'To', 0, 300]],
                [['a', 'c', 'related', 'over there']]);
            const {seen, result, map: tidy} = await tidied(map, 'gentle');
            expect(result.positions).toEqual(map.positions);
            expect(result.routes.r0.p.length).toBeGreaterThan(0);
            expect(faults(await look(map), map).filter(f => f.startsWith('line'))).toEqual(['line through a node: r0 b']);
            expect(faults(seen, tidy)).toEqual([]);
            expect(seen.relations.r0.line).toBe(forms[profile].line);
            expect(run(tidy, 'gentle').changed).toBe(false);
            // Once a node is moved, the way is of no use any more.
            const moved = {...tidy, positions: {...tidy.positions, a: {x: 200, y: 0}}};
            expect((await look(moved)).relations.r0.points).toEqual((await look({...moved, routes: {}})).relations.r0.points);
        }
    });

    test('a locked anchor outside of the selection keeps its relation', async () => {
        const map = sketch('conceptmap', [['far', 'Anchor', -4000, -3000], ['a', 'One', 0, 0], ['b', 'Two', 10, 5]],
            [['far', 'a', 'related', 'holds'], ['a', 'b']]);
        const {seen, map: tidy} = await tidied(map, 'rebuild', {selection: new Set(['a', 'b']), fixed: new Set(['far'])});
        expect(faults(seen, tidy)).toEqual([]);
        expect(tidy.positions.far).toEqual({x: -4000, y: -3000});
        expect([seen.relations.r0.source, seen.relations.r0.target]).toEqual(['far', 'a']);
    });
});

describe('maps by chance', () => {
    /** The same sequence every time. */
    const dice = (seed: number): (() => number) => {
        let state = seed * 7919 + 17;
        return () => {
            state = (state * 48271) % 2147483647;
            return state / 2147483647;
        };
    };
    const words = ['Ice', 'Water vapour', 'Condensation on cold surfaces', 'Rain', 'Zwei\nZeilen', 'Erosion', LONG, 'River'];

    const chance = (profile: string, seed: number): Sketch => {
        const next = dice(seed);
        const pick = <T>(list: readonly T[]): T => list[Math.floor(next() * list.length)];
        const count = 4 + Math.floor(next() * 9);
        const form = forms[profile];
        const nodes = Array.from({length: count}, (_, i) => [
            `n${i}`, pick(words), Math.round(next() * 500 - 250), Math.round(next() * 350 - 175),
            70 + Math.round(next() * 130), 36 + Math.round(next() * 40), pick(form.allowedshapes),
        ] as [string, string, number, number, number, number, string]);
        const relations = Array.from({length: Math.floor(next() * count * 1.3)}, () => [
            `n${Math.floor(next() * count)}`, `n${Math.floor(next() * count)}`, pick(form.relationtypes ?? ['link']),
            next() < 0.4 ? pick(['is', 'leads to', 'depends on']) : '', pick([1, 1, 1, 0, 2, -1]),
        ] as [string, string, string, string, number]).filter(([a, b]) => a !== b);
        const boxes = seed % 2 === 0 ? [] : [['box', 'Group', -260, -200, 280, 220], ['other', '', 60, 20, 240, 200]] as
            [string, string, number, number, number, number][];
        return sketch(profile, nodes, relations, boxes);
    };

    const solved: boolean[] = [];
    const times: unknown[] = [];
    const all = Object.keys(forms).flatMap(profile => [1, 2, 3, 4, 5, 6].flatMap(seed =>
        (['gentle', 'rebuild'] as const).map(mode => [profile, seed, mode] as const)));

    test.each(all)('%s %d, %s', async (profile, seed, mode) => {
        const map = chance(profile, seed);
        const before = await look(map);
        const result = run(map, mode);
        if (result.conflict) {
            // It may be impossible, but then nothing has happened.
            expect(result.changed).toBe(false);
            expect(result.positions).toBe(map.positions);
            solved.push(false);
            return;
        }
        solved.push(true);
        const tidy = after(map, result);
        const seen = await look(tidy);
        expect(faults(seen, tidy)).toEqual([]);
        expect(members(seen)).toEqual(members(before));
        expect(run(tidy, mode).changed).toBe(false);
    });

    test('nearly all of them could be tidied up', () => {
        expect(solved.length).toBe(all.length);
        expect(solved.filter(Boolean).length / solved.length).toBeGreaterThan(0.95);
    });

    test('a large map takes seconds, not minutes', () => {
        const next = dice(5);
        const map = sketch('conceptmap', Array.from({length: 250}, (_, i) =>
            [`n${i}`, `Concept ${i}`, Math.round(next() * 1500), Math.round(next() * 1000)]),
        Array.from({length: 320}, (_, i) => [`n${i % 250}`, `n${Math.floor(next() * 250)}`, 'related', i % 4 === 0 ? 'is' : '']));
        for (const mode of ['gentle', 'rebuild'] as const) {
            const started = Date.now();
            const result = run(map, mode);
            times.push([mode, Date.now() - started, result.conflict?.reason ?? 'done']);
            expect(Date.now() - started).toBeLessThan(60000);
        }
        process.stdout.write(`TIMES ${JSON.stringify(times)}\n`);
    }, 130_000);
});
