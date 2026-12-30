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
 * Writes the reference maps that every output path is compared with.
 *
 * A map is described here in the words of a reader: this node is a red diamond at -300, 200.
 * From that follow two things that are kept side by side in maps.json: what is stored, and
 * what has to be seen. Nothing of the plugin is imported, so an error in the renderer cannot
 * find its way into the expectation.
 *
 * Run: node tests/fixtures/representation/build.mjs
 *
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {readFileSync, writeFileSync} from 'fs';
import {dirname, join} from 'path';
import {fileURLToPath} from 'url';

const here = dirname(fileURLToPath(import.meta.url));
const forms = JSON.parse(readFileSync(join(here, 'forms.json'), 'utf8'));

/** How a relation type is to be drawn: colour, dash pattern and weight. */
const TYPES = {
    support: ['#2e7d32'], attack: ['#c0392b', '7 4'], positive: ['#2e7d32'], negative: ['#c0392b', '4 4'],
    isa: ['#1565c0'], partof: ['#6a1b9a', '2 3'], associated: ['#607d8b'], instanceof: ['#00838f'],
    hasproperty: ['#ef6c00', '1 3'], yes: ['#2e7d32'], no: ['#c0392b', '6 4'],
    flow: ['#1565c0', '', 2], influence: ['#607d8b', '5 4', 0.7],
};

/** The roles a node can have, in the forms that know any. */
const ROLES = {stockflow: ['element', 'stock', 'source', 'sink', 'valve', 'delay', 'auxiliary', 'parameter']};

/** What a node looks like that has been given no style. */
const PLAIN = {
    fill: '#eef2ff', font: '', size: 0, bold: false, italic: false, underline: false, color: '#212529', background: '',
};

/** One change per node, so that a deviation points at exactly one feature. */
const STYLES = [
    {}, {fill: '#ffcc00'}, {font: 'serif'}, {font: 'mono'}, {font: 'sans'}, {size: 3}, {size: -2}, {bold: true},
    {italic: true}, {underline: true}, {color: '#c2185b'}, {background: '#ffff66'},
    {fill: '#0b3d91', color: '#ffffff', bold: true, italic: true, underline: true, size: 1, font: 'serif'},
];

const LABELS = [
    'Water', 'Zwei\nZeilen', '<b>&amp; "quoted"</b> \\ {$a}', 'Größe ändert sich – ñandú', '水の循環', 'دورة المياه',
];

/** The metadata of an element, as the editor stores it. */
function metadata(style, extra = {}) {
    const text = {};
    for (const key of ['font', 'size', 'color', 'background', 'bold', 'italic', 'underline']) {
        if (style[key]) {
            text[key] = style[key];
        }
    }
    const data = {...extra};
    if (style.shape) {
        data.shape = style.shape;
    }
    if (style.fill) {
        data.fill = style.fill;
    }
    if (Object.keys(text).length > 0) {
        data.text = text;
    }
    return Object.keys(data).length > 0 ? JSON.stringify(data) : '';
}

/** Collects one map in both notations. */
class Sheet {
    constructor(id, profile) {
        const form = forms[profile];
        this.form = form;
        this.map = {
            id, profile,
            stored: {profile, revision: 7, nodes: [], relations: [], containers: [], layout: {v: 1, pos: {}, size: {}}},
            expect: {nodes: {}, relations: {}, containers: {}},
        };
    }

    node(id, label, x, y, w, h, style = {}, type = 'concept', extra = {}) {
        const {stored, expect} = this.map;
        stored.nodes.push({
            stableid: id, type, label, content: '', contentformat: 0, metadatajson: metadata(style, extra),
        });
        stored.layout.pos[id] = {x, y};
        stored.layout.size[id] = {w, h};
        const seen = {...PLAIN, ...style};
        expect.nodes[id] = {
            label, x, y, w, h, shape: style.shape ?? this.form.defaultshape, order: stored.nodes.length - 1,
            fill: seen.fill, font: seen.font, fontsize: 13 + 2 * seen.size, bold: seen.bold, italic: seen.italic,
            underline: seen.underline, color: seen.color, background: seen.background,
        };
        return this;
    }

    relation(id, source, target, type, label, direction, line) {
        const {stored, expect} = this.map;
        stored.relations.push({
            stableid: id, sourceid: source, targetid: target, type, label, direction, metadatajson: '',
        });
        const [color = '#495057', dash = '', weight = 1] = TYPES[type] ?? [];
        expect.relations[id] = {
            source, target, label, color, dash, width: 1.5 * weight, line: line ?? this.form.line,
            start: direction === -1 || direction === 2 ? 'arrow' : 'none',
            end: direction === 1 || direction === 2 ? 'arrow' : 'none',
        };
        return this;
    }

    /** Lead a relation around something: through these points, with its label at that place. */
    route(id, points, label) {
        const {stored, expect} = this.map;
        const relation = stored.relations.find(entry => entry.stableid === id);
        const {pos} = stored.layout;
        stored.layout.route ??= {};
        stored.layout.route[id] = {
            a: {...pos[relation.sourceid]}, b: {...pos[relation.targetid]}, p: points.map(([x, y]) => ({x, y})),
            ...(label && {l: {x: label[0], y: label[1]}}),
        };
        expect.relations[id].via = points;
        if (this.form.line === 'straight') {
            expect.relations[id].corners = points.length;
        }
        return this;
    }

    container(id, label, x, y, w, h, style = {}, members = []) {
        const {stored, expect} = this.map;
        stored.containers.push({
            stableid: id, type: 'group', label, geometryjson: JSON.stringify({x, y, w, h}), metadatajson: metadata(style),
        });
        expect.containers[id] = {
            label, x, y, w, h, shape: style.shape ?? 'dashed', fill: style.fill ?? 'rgba(120, 144, 156, 0.08)',
            color: style.color ?? 'rgba(55, 71, 79, 0.95)', bold: !!style.bold, italic: !!style.italic,
            members: [...members].sort(),
        };
        return this;
    }
}

/** Every shape, style, relation type and direction that one form offers, on both sides of the origin. */
function everything(profile) {
    const form = forms[profile];
    const sheet = new Sheet(`all-${profile}`, profile);
    const cells = [];
    form.allowedshapes.forEach(shape => cells.push({shape}));
    STYLES.forEach(style => cells.push(style));
    const roles = ROLES[profile] ?? [];
    const directions = [1, -1, 0, 2];
    const types = [...form.relationtypes, 'related'];
    const variants = types.flatMap(type => directions.map(direction => ({type, direction})));
    while (cells.length < variants.length + 1) {
        cells.push({});
    }
    const place = i => [-1100 + (i % 6) * 300, -700 + Math.floor(i / 6) * 190];
    cells.forEach((style, i) => {
        const [x, y] = place(i);
        const extra = roles[i] ? {systemtype: roles[i]} : {};
        sheet.node(`n${i}`, i < LABELS.length ? LABELS[i] : `Node ${i}`, x, y, 110 + (i % 4) * 14, 44 + (i % 3) * 12, style,
            'concept', extra);
    });
    if (form.bifurcation === 'shared' || form.layout.fishbone) {
        // These two forms route by structure, which the next two maps show.
        return sheet.map;
    }
    variants.forEach(({type, direction}, i) => {
        sheet.relation(`r${i}`, `n${i}`, `n${i + 1}`, type, i % 3 === 0 ? `${type} ${direction}` : '', direction);
    });
    const [x, y] = place(cells.length + 6);
    sheet.node('p', 'Parallel A', x, y + 200, 120, 50).node('q', 'Parallel B', x + 420, y + 200, 120, 50);
    sheet.relation('pa', 'p', 'q', types[0], 'one', 1).relation('pb', 'q', 'p', types[0], 'two', 1)
        .relation('pc', 'p', 'q', types[0], '', 2);
    sheet.container('c1', 'Group', x - 100, y + 120, 260, 170, {}, ['p']);
    sheet.container('c2', '', x + 300, y + 100, 280, 200, {shape: 'ellipse', fill: '#fff3e0'}, ['q']);
    sheet.container('c3', 'Outer', x - 160, y + 60, 900, 300, {shape: 'roundrect', color: '#880e4f', bold: true}, ['p', 'q']);
    return sheet.map;
}

const maps = Object.keys(forms).sort().map(everything);

maps.push(new Sheet('structure-tree', 'tree')
    .node('root', 'Root', -400, -300, 120, 44).node('l', 'Left', -600, -150, 120, 44)
    .node('m', 'Middle', -400, -150, 120, 44, {shape: 'ellipse'}).node('r', 'Right', -200, -150, 120, 44)
    .relation('r1', 'root', 'l', 'link', 'a', 1, 'orthogonal').relation('r2', 'root', 'm', 'link', '', 0, 'orthogonal')
    .relation('r3', 'root', 'r', 'link', '', -1, 'orthogonal').relation('r4', 'm', 'r', 'link', '', 2, 'orthogonal')
    .map);

maps.push(new Sheet('structure-fishbone', 'fishbone')
    .node('head', 'Late delivery', 900, -200, 150, 60, {bold: true}).node('k1', 'People', 200, -390, 110, 44)
    .node('k2', 'Machine', 450, -10, 110, 44).node('k3', 'Method', 600, -390, 110, 44)
    .node('s1', 'Training', 60, -560, 110, 44)
    .relation('b1', 'k1', 'head', 'link', '', 1).relation('b2', 'k2', 'head', 'link', 'wear', 1)
    .relation('b3', 'k3', 'head', 'link', '', 0).relation('b4', 's1', 'k1', 'link', '', 2)
    .map);
for (const id of ['b1', 'b2', 'b3']) {
    // The bone of a category ends where it meets the spine.
    maps[maps.length - 1].expect.relations[id].target = 'spine';
}

const long = 'Ein sehr langer Begriff, der über mehrere Zeilen umbrochen werden muss, weil er sonst nicht in den Kasten passt';
maps.push(new Sheet('far', 'conceptmap')
    .node('a', long, -48000, -31000, 300, 120).node('b', 'Far', 52000, 29500, 100, 40)
    .node('o', 'Origin', 0, 0, 90, 40)
    .relation('r1', 'a', 'o', 'related', 'over a long way', 1).relation('r2', 'o', 'b', 'related', '', 2)
    .container('c', 'Around the origin', -300, -200, 600, 400, {}, ['o'])
    .map);

maps.push(new Sheet('nested', 'venn')
    .node('ab', 'Both', 0, 0, 90, 40).node('a', 'Only A', -230, 0, 90, 40).node('b', 'Only B', 230, 0, 90, 40)
    .node('none', 'Neither', 0, 420, 90, 40)
    .container('A', 'A', -340, -180, 460, 360, {shape: 'ellipse', fill: '#e3f2fd'}, ['a', 'ab'])
    .container('B', 'B', -120, -180, 460, 360, {shape: 'ellipse', fill: '#fce4ec'}, ['ab', 'b'])
    .map);

for (const profile of ['conceptmap', 'mindmap']) {
    const sheet = new Sheet(`routed-${profile}`, profile)
        .node('a', 'From', -200, 0, 90, 40).node('w', 'In the way', 0, 0, 120, 60).node('b', 'To', 200, 0, 90, 40)
        .node('c', 'Moved', 0, 300, 90, 40)
        .relation('r1', 'a', 'b', 'related', 'around', 1).relation('r2', 'b', 'a', 'related', '', 2)
        .relation('r3', 'a', 'c', 'related', '', 1)
        .route('r1', [[0, -110]], [0, -110]).route('r2', [[60, 120], [-60, 120]]).route('r3', [[-300, 200]]);
    // A node has been moved since: its old way leads nowhere, and the relation is drawn directly.
    sheet.map.stored.layout.route.r3.b.x = 500;
    delete sheet.map.expect.relations.r3.via;
    if (profile === 'conceptmap') {
        sheet.map.expect.relations.r3.corners = 0;
    }
    maps.push(sheet.map);
}

export {maps};

if (process.argv[1] === fileURLToPath(import.meta.url)) {
    writeFileSync(join(here, 'maps.json'), JSON.stringify(maps, null, 1) + '\n');
}
