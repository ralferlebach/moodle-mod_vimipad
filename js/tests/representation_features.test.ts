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
 * The comparison with the reference maps notices everything it is meant to notice.
 *
 * Every feature is damaged once on purpose, and the comparison has to report just that. Without
 * this, a comparison that looks at nothing would be as green as one that finds nothing.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {act} from 'react';
import {readFileSync} from 'fs';
import {join} from 'path';
import {mountValue} from '../src/mount';
import {forms, maps, reader, ReferenceMap} from './support/reference';
import {installBrowser} from './support/stage';

type Stored = ReferenceMap['stored'] & {layout: {route?: Record<string, unknown>}};
type Damage = {data?: (stored: Stored) => void; drawing?: (svg: SVGSVGElement) => void; profile?: string};

const features = JSON.parse(readFileSync(join(__dirname, '../../tests/fixtures/representation/features.json'), 'utf8')) as
    Record<string, Record<string, {facts?: string[]; why?: string}>>;

const draw = async (map: ReferenceMap, {data, drawing, profile}: Damage = {}): Promise<string[]> => {
    document.body.innerHTML = '<div></div>';
    const stored = JSON.parse(JSON.stringify(map.stored)) as Stored;
    data?.(stored);
    const {layout, ...rest} = stored;
    const form = profile ?? map.profile;
    await act(async () => {
        mountValue(document.body.firstElementChild as HTMLElement, {
            value: JSON.stringify({...rest, profile: form, layoutjson: JSON.stringify(layout)}), onChange: () => undefined, readonly: true,
            profile: form, formconfigs: forms as unknown as Record<string, Record<string, unknown>>, getString: key => key,
        });
    });
    await act(async () => { await new Promise(resolve => setTimeout(resolve, 0)); });
    const svg = document.querySelector<SVGSVGElement>('svg.vimipad-canvas') as SVGSVGElement;
    drawing?.(svg);
    return reader.compare(map.expect, reader.read(svg, reader.idsOf(map.stored)));
};

const style = (at: 'nodes' | 'containers', index: number, change: (data: Record<string, unknown>) => void) => (stored: Stored): void => {
    const element = stored[at][index];
    const data = JSON.parse(element.metadatajson || '{}');
    change(data);
    element.metadatajson = JSON.stringify(data);
};
const text = (key: string) => (data: Record<string, unknown>): void => { delete (data.text as Record<string, unknown>)[key]; };
const box = (key: string, by: number) => (stored: Stored): void => {
    const geometry = JSON.parse(stored.containers[1].geometryjson ?? '');
    geometry[key] += by;
    stored.containers[1].geometryjson = JSON.stringify(geometry);
};

/** Which element of the map with everything has a certain style. */
const all = maps.find(map => map.id === 'all-conceptmap') as ReferenceMap;
const withStyle = (find: (data: Record<string, Record<string, unknown>>) => unknown): number =>
    all.stored.nodes.findIndex(node => find(JSON.parse(node.metadatajson || '{}')));
const argument = maps.find(map => map.id === 'all-argument') as ReferenceMap;
const relationOf = (type: string, direction: number): number =>
    argument.stored.relations.findIndex(rel => rel.type === type && rel.direction === direction);

/** What is damaged, in which map, how, and which features have to be reported. No other may be. */
const damages: [string, string, Damage, string[]][] = [
    ['another symbol', 'all-conceptmap', {data: style('nodes', withStyle(d => d.shape === 'ellipse' as unknown), d => { d.shape = 'rect'; })}, ['shape']],
    ['the symbol falls back to the default', 'all-conceptmap', {
        data: style('nodes', withStyle(d => d.shape === 'ellipse' as unknown), d => { delete d.shape; }),
    }, ['shape']],
    ['a node a little to the right', 'all-conceptmap', {data: s => { s.layout.pos.n5.x += 2; }}, ['x']],
    ['a node a little lower', 'all-conceptmap', {data: s => { s.layout.pos.n5.y += 2; }}, ['y']],
    ['everything shifted', 'nested', {data: s => { Object.values(s.layout.pos).forEach(at => { at.x += 1; }); }}, ['x']],
    ['a wider node', 'all-conceptmap', {data: s => { s.layout.size.n5.w += 4; }}, ['w']],
    ['a higher node', 'all-conceptmap', {data: s => { s.layout.size.n5.h += 4; }}, ['h']],
    ['the size of a node is lost', 'far', {data: s => { delete s.layout.size.a; }}, ['w', 'h']],
    ['another label', 'all-conceptmap', {data: s => { s.nodes[3].label += '.'; }}, ['label']],
    ['a label with its markup taken for markup', 'all-conceptmap', {data: s => { s.nodes[2].label = '&amp;'; }}, ['label']],
    ['the filling is lost', 'all-conceptmap', {data: style('nodes', withStyle(d => d.fill && !d.text), d => { delete d.fill; })}, ['fill']],
    ...(['font', 'size', 'bold', 'italic', 'underline', 'color', 'background'].map(key => [
        `${key} of a text is lost`, 'all-conceptmap', {data: style('nodes', withStyle(d => d.text?.[key] && !d.fill), text(key))},
        [key === 'size' ? 'fontsize' : key],
    ] as [string, string, Damage, string[]])),
    ['a node is missing', 'nested', {data: s => { s.nodes.pop(); delete s.layout.pos.none; }}, ['visibility']],
    ['a node lies above another one than before', 'nested', {drawing: svg => {
        const [first] = svg.querySelectorAll('g.vimipad-canvas-node');
        svg.querySelectorAll('g.vimipad-canvas-node').forEach((g, i) => g.setAttribute('data-vimipad-id', ['ab', 'a', 'b', 'none'][i]));
        first.parentNode?.appendChild(first);
    }}, ['order']],
    ['source and target are swapped', 'routed-conceptmap', {data: s => {
        const rel = s.relations[2];
        [rel.sourceid, rel.targetid] = [rel.targetid, rel.sourceid];
    }}, ['source', 'target']],
    ['a relation leads to another node', 'routed-conceptmap', {data: s => { s.relations[2].targetid = 'w'; }}, ['target']],
    ['a relation has another label', 'routed-conceptmap', {data: s => { s.relations[0].label = 'about'; }}, ['label']],
    ['the head of an arrow is missing', 'routed-conceptmap', {data: s => { s.relations[0].direction = 0; }}, ['end']],
    ['the arrow points the other way', 'routed-conceptmap', {data: s => { s.relations[0].direction = -1; }}, ['start', 'end']],
    ['a direction as text', 'routed-conceptmap', {data: s => { s.relations[1].direction = 1; }}, ['start']],
    ['the drawing of the arrowhead is gone', 'routed-conceptmap', {drawing: svg => svg.querySelectorAll('marker').forEach(el => el.remove())},
        ['start', 'end']],
    ['the arrowhead of another map', 'routed-conceptmap', {drawing: svg => {
        const defs = svg.querySelector('defs') as Element;
        const other = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
        other.appendChild(defs);
        document.body.insertBefore(other, document.body.firstChild);
    }}, ['start', 'end']],
    ['the type of a relation is lost', 'all-argument', {data: s => { s.relations[relationOf('attack', 1)].type = 'related'; }}, ['color', 'dash']],
    ['a thick line is drawn thin', 'all-stockflow', {data: s => {
        s.relations.filter(rel => rel.type === 'flow').forEach(rel => { rel.type = 'related'; });
    }}, ['width', 'color']],
    ['a way around something is lost', 'routed-conceptmap', {data: s => { delete s.layout.route; }}, ['via', 'corners']],
    ['a way goes elsewhere', 'routed-mindmap', {data: s => {
        (s.layout.route as Record<string, {p: {y: number}[]}>).r2.p.forEach(at => { at.y += 40; });
    }}, ['via']],
    ['the lines of another form', 'nested-lines', {profile: 'mindmap'}, ['line', 'corners', 'shape']],
    ['the box of a container', 'all-conceptmap', {data: box('x', 3)}, ['x']],
    ['its height', 'all-conceptmap', {data: box('h', 3)}, ['h']],
    ['its width and place', 'all-conceptmap', {data: s => { box('w', 3)(s); box('y', 3)(s); }}, ['w', 'y']],
    ['the title of a container', 'all-conceptmap', {data: s => { s.containers[0].label = ''; }}, ['label']],
    ['the symbol of a container', 'nested', {data: style('containers', 0, d => { delete d.shape; })}, ['shape']],
    ['the filling of a container', 'nested', {data: style('containers', 0, d => { delete d.fill; })}, ['fill']],
    ['the text of a container', 'all-conceptmap', {data: style('containers', 2, d => { delete d.text; })}, ['color', 'bold']],
    ['a node has left its container', 'nested', {data: s => { s.layout.pos.a.x = -900; }}, ['x', 'members']],
];

const reference = (id: string): ReferenceMap =>
    maps.find(map => map.id === (id === 'nested-lines' ? 'routed-conceptmap' : id)) as ReferenceMap;

beforeEach(() => installBrowser());

test.each(damages)('%s', async (_what, id, damage, expected) => {
    const map = reference(id);
    expect(await draw(map)).toEqual([]);
    const found = await draw(map, damage);
    const names = [...new Set(found.map(line => (line.match(/^[^:]+: (.+?) is /) ?? [])[1]))];
    expect([...names].sort()).toEqual([...expected].sort());
});

describe('the list of features', () => {
    const facts = new Set(Object.entries(features).filter(([part]) => part !== 'comment')
        .flatMap(([, fields]) => Object.values(fields).flatMap(field => field.facts ?? [])));

    test('names facts that the reference maps have, with more than one value', () => {
        const values: Record<string, Set<string>> = {};
        for (const map of maps) {
            for (const element of Object.values(map.expect).flatMap(kind => Object.values(kind))) {
                Object.entries(element as object).forEach(([fact, value]) => (values[fact] ??= new Set()).add(JSON.stringify(value)));
            }
        }
        expect(Object.keys(values).sort()).toEqual([...facts].sort());
        expect(Object.entries(values).filter(([, seen]) => seen.size < 2).map(([fact]) => fact)).toEqual([]);
    });

    test('has a deviation for every one of them', () => {
        const damaged = new Set(damages.flatMap(([, , , expected]) => expected));
        expect([...facts].filter(fact => !damaged.has(fact))).toEqual([]);
    });
});
