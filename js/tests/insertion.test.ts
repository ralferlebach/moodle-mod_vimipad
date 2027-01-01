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
 * The place of a new or copied node: free, close by, and in the containers it belongs to.
 *
 * What is in the way is worked out here from the drawing, not by the search itself.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {MapParts, ownSize, placeMap} from '../src/canvas/map_geometry';
import {drawRelation} from '../src/canvas/relation_path';
import {labelBounds} from '../src/canvas/content_bounds';
import {centerInBox, ContainerBox} from '../src/canvas/container_geometry';
import {freePlace, Insertion, standsFree} from '../src/graph/insertion';
import {lineTouches} from '../src/graph/tidy/lines';
import {Point, Size} from '../src/types';
import {forms} from './support/reference';

type Box = {x: number; y: number; w: number; h: number};

const VIEW = {x: 0, y: 0, w: 1100, h: 730};
const node = (stableid: string, label = stableid): MapParts['nodes'][0] => ({stableid, type: 'concept', label});
const box = (stableid: string, at: Box, more: object = {}): NonNullable<MapParts['containers']>[0] =>
    ({stableid, type: 'group', label: '', geometryjson: JSON.stringify(at), ...more});
const map = (positions: Record<string, Point>, more: Partial<MapParts> = {}): MapParts => ({
    nodes: Object.keys(positions).map(id => node(id)), relations: [], containers: [], profile: 'conceptmap',
    formconfig: forms.conceptmap as MapParts['formconfig'], positions, sizes: {}, ...more,
});
const boxAt = (at: Point, {w, h}: Size): Box => ({x: at.x - w / 2, y: at.y - h / 2, w, h});
const meet = (a: Box, b: Box): boolean => a.x < b.x + b.w && b.x < a.x + a.w && a.y < b.y + b.h && b.y < a.y + a.h;
const within = (outer: Box, inner: Box): boolean => inner.x >= outer.x && inner.y >= outer.y
    && inner.x + inner.w <= outer.x + outer.w && inner.y + inner.h <= outer.y + outer.h;
/** What a place touches: nodes, labels, and points every unit along the lines. */
const touched = (parts: MapParts, at: Point, size: Size): string[] => {
    const own = boxAt(at, size);
    const placed = placeMap(parts);
    const found = parts.nodes.filter(({stableid, label}) =>
        meet(own, boxAt(parts.positions[stableid], parts.sizes[stableid] ?? ownSize(label)))).map(({stableid}) => stableid);
    parts.relations.forEach(relation => {
        const {points, label} = drawRelation(relation, parts.nodes, placed.geometry, placed.line, placed.tree);
        const on = points.slice(1).some((to, i) => {
            const from = points[i];
            const steps = Math.ceil(Math.hypot(to.x - from.x, to.y - from.y));
            return Array.from({length: steps + 1}, (_, k) => ({
                x: from.x + (to.x - from.x) * k / steps, y: from.y + (to.y - from.y) * k / steps, w: 0.01, h: 0.01,
            })).some(point => meet(own, point));
        });
        if (on || relation.label && meet(own, labelBounds(relation.label, label))) {
            found.push(relation.stableid);
        }
    });
    return found;
};
const size = ownSize('New node');
const put = (parts: MapParts, more: Partial<Insertion> = {}): Point => freePlace({map: parts, size, view: VIEW, ...more})!;

describe('a new node', () => {
    test('has its usual place in an empty map, and another direction each time', () => {
        expect(put(map({}))).toEqual({x: 550, y: 195});
        const seen: Record<string, Point> = {};
        for (let i = 0; i < 30; i++) {
            const at = put(map(seen));
            expect(touched(map(seen), at, size)).toEqual([]);
            expect(within(VIEW, boxAt(at, size))).toBe(true);
            seen[`n${i}`] = at;
        }
    });

    test('stays in what is seen, also at negative coordinates and in a tiny view', () => {
        const negative = {x: -90000, y: -40000, w: 500, h: 300};
        const at = put(map({a: {x: -89750, y: -39900}}), {view: negative});
        expect(within(negative, boxAt(at, size))).toBe(true);
        const tiny = {x: 5, y: 5, w: 20, h: 20};
        expect(Math.hypot(put(map({}), {view: tiny}).x - 15, put(map({}), {view: tiny}).y - 15)).toBeLessThan(1);
    });

    test('keeps off relations and their labels', () => {
        const parts = map({a: {x: 100, y: 195}, b: {x: 1000, y: 195}}, {relations: [
            {stableid: 'r', sourceid: 'a', targetid: 'b', type: 'related', label: 'leads to', direction: 1},
        ]});
        const fan = {...parts, nodes: [...parts.nodes, node('c'), node('d')], positions: {...parts.positions,
            c: {x: 100, y: 600}, d: {x: 1000, y: 650}}, relations: [...parts.relations,
            {stableid: 's', sourceid: 'c', targetid: 'b', type: 'related', label: '', direction: 1},
            {stableid: 't', sourceid: 'a', targetid: 'd', type: 'related', label: 'a rather long label', direction: 1}]};
        for (const one of [parts, fan]) {
            expect(touched(one, put(one), size)).toEqual([]);
        }
        const fishbone = map({a: {x: 550, y: 195}, b: {x: 900, y: 195}}, {profile: 'fishbone',
            formconfig: forms.fishbone as MapParts['formconfig'], relations: [
                {stableid: 'r', sourceid: 'a', targetid: 'b', type: 'causes', label: '', direction: 1}]});
        const {spine} = placeMap(fishbone);
        const at = put(fishbone);
        expect(spine).not.toBeNull();
        expect(lineTouches([spine!.from, spine!.to], boxAt(at, size))).toBe(false);
    });

    test('belongs to no container, and nothing else has to go for it', () => {
        const parts = map({a: {x: 550, y: 400}}, {containers: [box('c', {x: 300, y: 100, w: 500, h: 400}), box('broken', VIEW)]});
        parts.containers![1].geometryjson = 'broken';
        const before = JSON.stringify(parts);
        const at = put(parts);
        expect(meet(boxAt(at, size), {x: 300, y: 100, w: 500, h: 400})).toBe(false);
        expect(within(VIEW, boxAt(at, size))).toBe(true);
        expect(JSON.stringify(parts)).toBe(before);
    });

    test('goes outside when there is no room left in what is seen, not far', () => {
        const parts = map({}, {containers: [box('c', {x: -50, y: -50, w: 1200, h: 830})]});
        const at = put(parts);
        expect(meet(boxAt(at, size), {x: -50, y: -50, w: 1200, h: 830})).toBe(false);
        expect(at.y).toBeGreaterThan(-120);
    });

    test('a large map is no reason to wait', () => {
        const places = Object.fromEntries(Array.from({length: 1600}, (_, i) =>
            [`n${i}`, {x: (i % 40) * 120 - 2000, y: Math.floor(i / 40) * 70 - 1200}]));
        const parts = map(places);
        const began = performance.now();
        const at = put(parts);
        expect(performance.now() - began).toBeLessThan(3000);
        expect(touched(parts, at, size)).toEqual([]);
    });

    test('at the end of the world there is still an answer', () => {
        const at = put(map({}), {view: {x: 2000000, y: 2000000, w: 1100, h: 730}});
        expect([at.x, at.y].every(value => Math.abs(value) <= 1000000)).toBe(true);
    });
});

describe('a copy', () => {
    const outer = {x: 100, y: 100, w: 500, h: 400};
    const copy = (parts: MapParts): Point => put(parts, {original: 'a'});

    test('stands beside its original', () => {
        const parts = map({a: {x: 500, y: 300}});
        const at = copy(parts);
        expect(touched(parts, at, size)).toEqual([]);
        expect(Math.hypot(at.x - 500, at.y - 300)).toBeLessThan(130);
    });

    test('stays in the containers of its original, clear of their titles and out of the others', () => {
        const parts = map({a: {x: 200, y: 170}}, {containers: [
            box('c', outer, {label: 'A title that is long'}), box('d', {x: 120, y: 200, w: 200, h: 100}),
        ]});
        const at = copy(parts);
        expect(within(outer, boxAt(at, size))).toBe(true);
        expect(touched(parts, at, size)).toEqual([]);
        expect(meet(boxAt(at, size), {x: 120, y: 200, w: 200, h: 100})).toBe(false);
        expect(at.y - size.h / 2).toBeGreaterThanOrEqual(124);
    });

    test('of an element of two sets is in both of them, and within the round shape', () => {
        const round = {metadatajson: '{"shape":"ellipse"}'};
        const sets = [{x: 100, y: 100, w: 600, h: 500}, {x: 350, y: 100, w: 600, h: 500}];
        const parts = map({a: {x: 520, y: 300}}, {containers: sets.map((at, i) => box(`c${i}`, at, round))});
        const at = copy(parts);
        const {x, y, w, h} = boxAt(at, size);
        sets.forEach(set => [[x, y], [x + w, y], [x, y + h], [x + w, y + h]].forEach(([px, py]) =>
            expect(Math.hypot((px - set.x - set.w / 2) / (set.w / 2), (py - set.y - set.h / 2) / (set.h / 2))).toBeLessThanOrEqual(1)));
        expect(touched(parts, at, size)).toEqual([]);
    });

    /** Whether a place counts as inside of a container, as the server and the tidying up see it. */
    const inside = (at: Point | null, box: ContainerBox): boolean => at !== null && centerInBox(at, box);

    test('of an element in a full container has no place, and nothing is given out instead', () => {
        const full = {x: 440, y: 270, w: 120, h: 60};
        expect(freePlace({map: map({a: {x: 500, y: 300}}, {containers: [box('c', full)]}), size, view: VIEW, original: 'a'})).toBeNull();
    });

    test.each<[string, [number, number, number, number][], boolean]>([
        ['one with room', [[100, 100, 500, 400]], true],
        ['one without', [[130, 160, 140, 80]], false],
        ['two nested ones, room in both', [[50, 50, 700, 600], [100, 100, 400, 300]], true],
        ['two nested ones, room in the outer one only', [[50, 50, 700, 600], [130, 160, 140, 80]], false],
        ['two that overlap, room in their common part', [[50, 50, 400, 400], [100, 100, 500, 500]], true],
        ['two that overlap, room beside it only', [[-200, 50, 480, 400], [120, 150, 600, 90]], false],
        ['three', [[0, 0, 900, 700], [50, 50, 500, 500], [100, 100, 300, 300]], true],
    ])('of an element in %s keeps every one of them, or there is none', (_name, boxes, room) => {
        const containers = boxes.map(([x, y, w, h]) => ({x, y, w, h}));
        const parts = map({a: {x: 200, y: 200}}, {containers: [
            ...containers.map((one, n) => box(`c${n}`, one)),
            // A container that the original does not belong to, close by.
            box('other', {x: 60, y: 420, w: 60, h: 20}),
        ]});
        const at = freePlace({map: parts, size, view: VIEW, original: 'a'});
        expect(at !== null).toBe(room);
        containers.forEach(one => expect(inside(at, one)).toBe(room));
        expect(inside(at, {x: 60, y: 420, w: 60, h: 20})).toBe(false);
        expect(at === null ? [] : touched(parts, at, size)).toEqual([]);
    });

    test('finds the last gap, also out of sight', () => {
        // Rows of nodes fill the container but for one place at its lower end.
        const outer = {x: 0, y: 0, w: 400, h: 1965};
        const places: Record<string, Point> = {a: {x: 70, y: 40}};
        for (let y = 40; y < 1965; y += 70) {
            for (const x of [70, 200, 330]) {
                if ((x !== 70 || y !== 40) && (x !== 200 || y !== 1930)) {
                    places[`n${x}-${y}`] = {x, y};
                }
            }
        }
        const parts = map(places, {containers: [box('c', outer)]});
        const at = freePlace({map: parts, size, view: VIEW, original: 'a'});
        expect(at).not.toBeNull();
        expect(Math.hypot(at!.x - 200, at!.y - 1930)).toBeLessThan(35);
        expect(freePlace({map: map({...places, last: {x: 200, y: 1930}}, {containers: [box('c', outer)]}), size, view: VIEW, original: 'a'})).toBeNull();
    });

    test('finds a gap between relations, where no edge leads to', () => {
        const rows = [30, 75, 150, 230, 285];
        const ends = rows.slice(1).flatMap((y, i) => [[`l${i}`, {x: -200, y}], [`r${i}`, {x: 700, y}]] as [string, Point][]);
        const parts = map({a: {x: 60, y: 30}, b: {x: 700, y: 30}, ...Object.fromEntries(ends)}, {
            containers: [box('c', {x: 0, y: 0, w: 400, h: 300})],
            relations: [['a', 'b'], ...rows.slice(1).map((_, i) => [`l${i}`, `r${i}`])].map(([sourceid, targetid]) =>
                ({stableid: `${sourceid}-${targetid}`, sourceid, targetid, type: 'related', label: '', direction: 1})),
        });
        const at = freePlace({map: parts, size, view: VIEW, original: 'a'});
        expect(inside(at, {x: 0, y: 0, w: 400, h: 300})).toBe(true);
        expect(touched(parts, at!, size)).toEqual([]);
    });

    test('of an element that reaches beyond its container may do so as well, with its middle inside', () => {
        const flat = {x: 100, y: 280, w: 600, h: 40};
        const parts = map({a: {x: 200, y: 300}}, {containers: [box('c', flat)]});
        const at = freePlace({map: parts, size, view: VIEW, original: 'a'});
        expect(inside(at, flat)).toBe(true);
        expect(touched(parts, at!, size)).toEqual([]);
    });
});

test('what stands free', () => {
    const parts = map({a: {x: 100, y: 100}, b: {x: 400, y: 100}, c: {x: 410, y: 110}}, {containers: [
        box('k', {x: 60, y: 300, w: 200, h: 200}), box('broken', VIEW, {geometryjson: ''}),
    ]});
    expect(['a', 'b', 'c', 'gone'].map(id => standsFree(parts, id))).toEqual([true, false, false, false]);
    expect(standsFree({...parts, positions: {...parts.positions, a: {x: 100, y: 350}}}, 'a')).toBe(false);
});
