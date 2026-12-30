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
 * The pictures of a film: both ends as stored, every step in its order, and nothing invented.
 *
 * @module     mod_vimipad/tests/film
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {ApiClient, History} from '../src/api/service';
import {colorOf, placeTag} from '../src/canvas/attribution';
import {Film, Picture, stepsOf} from '../src/graph/film';
import {added, Given, RecordedMap} from './support/history';

const load = async (map: RecordedMap, from = 'start', to = 'now'): Promise<{film: Film; history: History}> => {
    const history = await new ApiClient(map.transport, 7, true).getHistory(1, from, to) as History;
    return {film: new Film(history, history.steps), history};
};

/** What can be compared of a picture. */
const facts = ({nodes, relations, containers, layout}: Picture): unknown => ({
    nodes: nodes.map(node => [node.stableid, node.label]).sort(),
    relations: relations.map(rel => [rel.stableid, rel.sourceid, rel.targetid, rel.label]).sort(),
    containers: containers.map(box => [box.stableid, box.label, box.geometryjson]).sort(),
    pos: layout.positions, size: layout.sizes,
});
/** The same of the map as the server would store it after so many records. */
const stored = (map: RecordedMap, count: number): unknown => {
    const {layout, ...rest} = JSON.parse(map.after(count));
    return facts({...rest, layout: {positions: layout.pos, sizes: layout.size, routes: {}}, positions: {}});
};

const relation = (stableid: string, sourceid: string, targetid: string, label = ''): Given =>
    ({type: 'relation_create', data: {stableid, sourceid, targetid, type: 'link', label, direction: 1}});

/** A map on which two people have done everything there is. */
const everything = (): RecordedMap => new RecordedMap().add(
    ...added('a', 100, 100), ...added('b', 400, 100, {actor: 1}), relation('r', 'a', 'b', 'leads to'),
    {type: 'container_create', data: {stableid: 'k', type: 'group', label: 'Box', geometryjson: '{"x":0,"y":0,"w":200,"h":200}'}},
    {data: {pos: {a: {x: 150, y: 120}}}, delta: true}, {data: {pos: {a: {x: 160, y: 120}}}, delta: true, actor: 1},
    {data: {size: {b: {w: 300, h: 90}}}, delta: true},
    {type: 'node_update', data: {stableid: 'a', label: 'Water'}, actor: 1},
    {type: 'container_update', data: {stableid: 'k', geometryjson: '{"x":-900,"y":0,"w":200,"h":200}'}},
    {type: 'node_delete', data: {stableid: 'b'}, actor: 1},
    {data: {pos: {b: null}, size: {b: null}}, delta: true, actor: 1},
    {type: 'node_create', data: {stableid: 'b', type: 'concept', label: 'B'}, origin: 'undo', actor: 1, batch: 3},
    {...relation('r', 'a', 'b', 'leads to'), origin: 'undo', actor: 1, batch: 3},
    {data: {pos: {b: {x: 400, y: 100}}, size: {}}, delta: true, origin: 'undo', actor: 1, batch: 3},
    {type: 'relation_retarget', data: {stableid: 'r', newsource: 'b', newtarget: 'a', sourceid: 'b', targetid: 'a'}},
    {type: 'arrange', data: {containers: [{stableid: 'k', geometryjson: '{"x":5,"y":5,"w":300,"h":300}'}]}, origin: 'arrange', batch: 9},
    {data: {pos: {a: {x: 10, y: 10}, b: {x: 700, y: 10}}}, origin: 'arrange', batch: 9},
);

describe('the pictures', () => {
    test('are what the records lead to, one by one, in both directions', async () => {
        const map = everything();
        const {film} = await load(map);
        const ends = [0];
        film.steps.forEach(step => ends.push(ends[ends.length - 1] + step.records.length));
        expect(ends[ends.length - 1]).toBe(map.steps.length);
        const order = [...ends.keys()];
        for (const at of [...order, ...order.reverse(), 3, 11, 2]) {
            expect([at, facts(film.at(at))]).toEqual([at, stored(map, ends[at])]);
        }
    });

    test('begin and end with the two states as they were stored', async () => {
        const map = new RecordedMap().add(...added('a', 1, 1)).mark('k1').add(...added('b', 2, 2)).mark('s1').add(...added('c', 3, 3));
        const {film} = await load(map, 'k1', 's1');
        expect(film.length).toBe(2);
        expect(facts(film.at(0))).toEqual(stored(map, 2));
        expect(facts(film.at(1))).toEqual(stored(map, 4));
        map.last = JSON.stringify({profile: 'conceptmap', nodes: [{stableid: 'z', type: 'concept', label: 'Z'}], relations: [], layout: null});
        const other = await load(map, 'start', 's1');
        expect(other.film.at(other.film.length - 1).nodes.map(node => node.label)).toEqual(['Z']);
    });

    test('two states with the same content and another arrangement', async () => {
        const map = new RecordedMap().add(...added('a', 100, 100)).mark('k1')
            .add({data: {pos: {a: {x: 500, y: 300}}}, delta: true}).mark('k2');
        const {film} = await load(map, 'k1', 'k2');
        expect(film.length).toBe(2);
        expect([film.at(0).positions.a, film.at(1).positions.a]).toEqual([{x: 100, y: 100}, {x: 500, y: 300}]);
        const still = (await load(map, 'k2', 'k2')).film;
        expect([still.length, still.times.length]).toEqual([1, 1]);
        expect(still.at(0).positions.a).toEqual({x: 500, y: 300});
    });

    test('thousands of layouts, loaded in portions, and none is missing', async () => {
        const map = new RecordedMap().add(...added('a', 0, 0));
        for (let i = 1; i <= 1500; i++) {
            map.add({data: {pos: {a: {x: i, y: -i}}}, delta: i % 50 !== 0});
        }
        const {film} = await load(map);
        expect(map.calls).toHaveLength(4);
        expect(film.length).toBe(1502);
        for (const at of [1, 400, 401, 1000, 1499, 1501, 3]) {
            expect(film.at(at).positions.a).toEqual({x: at - 1, y: 1 - at || 0});
        }
        // eslint-disable-next-line @typescript-eslint/no-explicit-any
        expect((film as any).kept.length).toBeLessThanOrEqual(64);
        expect(film.scene?.x).toBeLessThanOrEqual(-20);
        expect((film.scene?.x ?? 0) + (film.scene?.w ?? 0)).toBeGreaterThan(1500);
    });

    test('an element without a recorded place is where the first record puts it, if records are missing', async () => {
        const map = new RecordedMap().add(
            {type: 'node_create', data: {stableid: 'a', type: 'concept', label: 'A'}},
            {type: 'node_create', data: {stableid: 'b', type: 'concept', label: 'B'}},
            {data: {pos: {a: {x: 77, y: 88}, b: {x: 300, y: 300}}}},
        );
        expect((await load(map)).film.at(1).positions.a).not.toEqual({x: 77, y: 88});
        map.layoutgap = true;
        expect((await load(map)).film.at(1).positions.a).toEqual({x: 77, y: 88});
    });

    test('nothing at all', async () => {
        const {film} = await load(new RecordedMap());
        expect([film.length, film.scene, film.at(0).nodes, film.touched(0).places]).toEqual([1, null, [], []]);
    });

    test('a record that cannot be read is passed over', async () => {
        const map = new RecordedMap().add(...added('a', 1, 1), {type: 'node_update', data: {stableid: 'a', label: 'x'}});
        const {history} = await load(map);
        history.steps[2].json = 'broken';
        const film = new Film(history, history.steps);
        expect(film.touched(2)).toEqual({places: [], label: ''});
        expect(film.at(1).nodes[0].label).toBe('A');
    });
});

describe('the steps', () => {
    test('say what was done, by whom and when', async () => {
        const {film} = await load(everything());
        expect(film.steps.map(step => [step.act, step.actor, step.records.length])).toEqual([
            ['create', 0, 2], ['create', 1, 2], ['create', 0, 1], ['create', 0, 1], ['layout', 0, 1], ['layout', 1, 1],
            ['layout', 0, 1], ['change', 1, 1], ['change', 0, 1], ['delete', 1, 1], ['layout', 1, 1], ['undo', 1, 3],
            ['change', 0, 1], ['arrange', 0, 2],
        ]);
        expect(film.times.slice(0, 3)).toEqual([1000, 1000, 1002]);
    });

    test('of two people at the same time stay apart', () => {
        const map = new RecordedMap().add(
            {type: 'node_create', data: {stableid: 'a'}, time: 5}, {data: {pos: {a: {x: 1, y: 1}}}, time: 5, actor: 1},
            {type: 'node_create', data: {stableid: 'b'}, time: 5, batch: 4, origin: 'import'},
            {type: 'node_create', data: {stableid: 'c'}, time: 5, batch: 4, origin: 'import', actor: 1},
            {type: 'node_create', data: {stableid: 'd'}, time: 5, batch: 5, origin: 'import', actor: 1},
            {type: 'node_create', data: {stableid: 'e'}, time: 5, batch: 5, origin: 'redo', actor: 1},
        );
        expect(stepsOf(map.steps).map(step => step.records.length)).toEqual([1, 1, 1, 1, 2]);
    });

    test('name the place of everything they have touched', async () => {
        const {film} = await load(everything());
        const names = (at: number): unknown[] => film.touched(at).places.map(({id, gone}) => [id, gone]);
        expect(film.touched(1)).toMatchObject({label: 'A', places: [{id: 'a', gone: false}]});
        const box = film.touched(1).places[0].bounds;
        expect([box.x + box.w / 2, box.y + box.h / 2]).toEqual([100, 100]);
        expect(film.touched(3).label).toBe('leads to');
        expect(film.touched(4).places[0].bounds).toEqual({x: 0, y: 0, w: 200, h: 200});
        expect(names(5)).toEqual([['a', false]]);
        expect(names(7)).toEqual([['b', false]]);
        // What has been deleted is marked where it was, with its relation.
        expect(names(10)).toEqual([['b', true], ['r', true]]);
        const gone = film.touched(10).places[0].bounds;
        expect(gone).toMatchObject({x: 250, y: 55, w: 300, h: 90});
        expect(film.touched(10).label).toBe('B');
        expect(names(12)).toEqual([['b', false], ['r', false]]);
        expect(names(14)).toEqual([['k', false], ['a', false], ['b', false]]);
        expect(film.touched(99).places).toEqual([]);
    });

    test('a way of a relation that was changed on its own', async () => {
        const map = new RecordedMap().add(...added('a', 0, 0), ...added('b', 400, 0), relation('r', 'a', 'b'));
        map.add({data: {route: {r: {a: {x: 0, y: 0}, b: {x: 400, y: 0}, p: [{x: 200, y: 200}]}}}, delta: true});
        const {film} = await load(map);
        expect(film.touched(4).places.map(place => place.id)).toEqual(['r']);
    });
});

describe('the end of a film', () => {
    test('stays where it was while somebody goes on working', async () => {
        const map = new RecordedMap().add(...added('a', 1, 1), ...added('b', 2, 2), ...added('c', 3, 3));
        map.portion = 2;
        const {transport} = map;
        let calls = 0;
        const api = new ApiClient(async (method, args) => {
            const answer = await transport(method, args);
            if (++calls === 1) {
                map.add(...added('late', 9, 9));
            }
            return answer;
        }, 7, true);
        const history = await api.getHistory(1, 'start', 'now') as History;
        const film = new Film(history, history.steps);
        expect(film.length).toBe(4);
        expect(film.at(3).nodes.map(node => node.stableid)).toEqual(['a', 'b', 'c']);
        expect(map.calls.slice(1).map(call => call.untilrevision)).toEqual([3, 3]);
        expect((await load(map)).film.length).toBe(5);
    });

    test('is not reached by somebody who may no longer read, or who has left', async () => {
        const map = new RecordedMap().add(...added('a', 1, 1), ...added('b', 2, 2), ...added('c', 3, 3));
        map.portion = 1;
        let allowed = 2;
        const api = new ApiClient(async (method, args) => {
            if (allowed-- === 0) {
                throw new Error('no permission');
            }
            return map.transport(method, args);
        }, 7, true);
        await expect(api.getHistory(1, 'start', 'now')).rejects.toThrow('no permission');
        allowed = 99;
        map.calls.length = 0;
        await expect(api.getHistory(1, 'start', 'now', loaded => loaded < 2)).resolves.toBeNull();
        expect(map.calls).toHaveLength(2);
        const broken = new ApiClient(async () => ({begin: null, steps: [], next: null}), 7, true);
        await expect(broken.getHistory(1, 'start', 'now')).rejects.toThrow('incomplete');
    });

    test('states that are not there or the wrong way round are refused', async () => {
        const map = new RecordedMap().add(...added('a', 1, 1)).mark('k1').add(...added('b', 2, 2)).mark('k2');
        await expect(load(map, 'k2', 'k1')).rejects.toThrow('other way round');
        await expect(load(map, 'k1', 'k9')).rejects.toThrow('no such state');
    });
});

describe('the tag with the name', () => {
    test('covers neither what was touched nor anything else, if there is room', () => {
        const touched = {x: 100, y: 100, w: 100, h: 50};
        const above = {x: 60, y: 40, w: 200, h: 55};
        for (const obstacles of [[], [above], [above, {x: 60, y: 155, w: 200, h: 60}]]) {
            const tag = placeTag([touched], obstacles, 120, 20, 8);
            for (const other of [touched, ...obstacles]) {
                expect(tag.x >= other.x + other.w || tag.x + tag.w <= other.x || tag.y >= other.y + other.h || tag.y + tag.h <= other.y)
                    .toBe(true);
            }
        }
        // Without any room it stands there all the same.
        expect(placeTag([touched], [{x: -9999, y: -9999, w: 20000, h: 20000}], 120, 20, 8)).toMatchObject({w: 120, h: 20});
    });

    test('has a colour of its own for everybody, dark enough for white letters', () => {
        const colors = Array.from({length: 40}, (_, i) => colorOf(i));
        expect(new Set(colors).size).toBe(40);
        expect(colorOf(3)).toBe(colorOf(3));
        for (const color of colors.slice(0, 8)) {
            const [r, g, b] = [1, 3, 5].map(i => parseInt(color.slice(i, i + 2), 16) / 255)
                .map(c => c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4);
            expect(1.05 / (0.2126 * r + 0.7152 * g + 0.0722 * b + 0.05)).toBeGreaterThanOrEqual(4.5);
        }
    });
});
