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
 * Reads a drawn map back from its SVG and compares it with what has to be seen.
 *
 * It looks at the drawing only: tags, coordinates, colours, resolved markers. It knows nothing
 * of the plugin and shares no code with it. The same file serves the unit tests in jsdom, the
 * browser stories of all four plugins and an exported SVG file.
 *
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

(function(root, factory) {
    if (typeof module === 'object' && module.exports) {
        module.exports = factory();
    } else {
        root.vimipadReader = factory();
    }
}(typeof self !== 'undefined' ? self : this, function() {
    'use strict';

    const num = (el, name) => Number(el.getAttribute(name));

    /** A colour as it is written: the fallback of a variable, and #rrggbb for rgb(). */
    const colour = raw => {
        let value = (raw || '').trim();
        const variable = value.match(/^var\([^,]+,\s*(.+)\)$/);
        value = variable ? variable[1].trim() : value;
        const rgb = value.match(/^rgb\((\d+),\s*(\d+),\s*(\d+)\)$/);
        return rgb ? '#' + rgb.slice(1).map(part => Number(part).toString(16).padStart(2, '0')).join('') : value.toLowerCase();
    };

    /** The numbers of a path, by command. */
    const commands = d => (d.match(/[A-Za-z][^A-Za-z]*/g) || []).map(part => ({
        c: part[0], n: (part.slice(1).match(/-?[\d.]+(?:e-?\d+)?/g) || []).map(Number),
    }));

    /** Which symbol an outline is, told from its geometry. */
    const outline = el => {
        const tag = el.tagName.toLowerCase();
        if (tag === 'ellipse') {
            return {shape: 'ellipse', w: 2 * num(el, 'rx'), h: 2 * num(el, 'ry')};
        }
        if (tag === 'rect') {
            const w = num(el, 'width');
            const h = num(el, 'height');
            const rx = Number(el.getAttribute('rx') || 0);
            if (el.getAttribute('stroke-dasharray') && rx === 8) {
                return {shape: 'dashed', w, h};
            }
            const kinds = {0: 'rect', 2: 'stock', 10: 'roundrect'};
            return {shape: rx === h / 2 ? 'terminator' : kinds[rx] || `rect rx=${rx}`, w, h};
        }
        if (tag === 'polygon') {
            const p = el.getAttribute('points').trim().split(/\s+/).map(point => point.split(',').map(Number));
            const xs = p.map(point => point[0]);
            const ys = p.map(point => point[1]);
            return {
                shape: p.some(point => point[0] === 0) ? 'diamond' : 'parallelogram',
                w: Math.max(...xs) - Math.min(...xs), h: Math.max(...ys) - Math.min(...ys),
            };
        }
        if (tag === 'path') {
            const all = commands(el.getAttribute('d'));
            const arcs = all.filter(part => part.c === 'A').length;
            const first = all[0].n;
            if (arcs === 2) {
                return {shape: 'parameter', w: 2 * all[1].n[0], h: 2 * all[1].n[1]};
            }
            if (arcs > 2) {
                return {shape: first[1] > 0 ? 'cloud' : 'cloudsink', w: 2 * Math.abs(first[0]), h: 2 * Math.abs(first[1])};
            }
            // Two triangles: a valve touches in the middle of its height, a delay in the middle of its width.
            const second = all[1].n;
            return second[0] === first[0]
                ? {shape: 'valve', w: 2 * Math.abs(first[0]) / 0.8, h: 2 * Math.abs(first[1])}
                : {shape: 'delay', w: 2 * Math.abs(first[0]), h: 2 * Math.abs(first[1]) / 0.9};
        }
        return {shape: tag, w: NaN, h: NaN};
    };

    /** Whether an arrowhead is really there: the reference has to lead to a marker that is drawn. */
    const arrow = (svg, el, name) => {
        const ref = el.getAttribute(name);
        if (!ref) {
            return 'none';
        }
        const id = (ref.match(/#([^)'"]+)/) || [])[1];
        const target = svg.ownerDocument.getElementById
            ? svg.ownerDocument.getElementById(id) : svg.ownerDocument.querySelector(`[id="${id}"]`);
        // The browser takes the first element with that id on the page, whichever map it belongs to.
        const found = target || svg.querySelector(`[id="${id}"]`);
        if (!found) {
            return 'missing marker';
        }
        if (!svg.contains(found)) {
            return 'marker of another map';
        }
        const shape = found.querySelector('path');
        return shape && /auto-start-reverse/.test(found.getAttribute('orient') || '') ? 'arrow' : 'broken marker';
    };

    const position = g => {
        const at = (g.getAttribute('transform') || '').match(/translate\(\s*(-?[\d.e+-]+)[ ,]+(-?[\d.e+-]+)\s*\)/);
        return at ? {x: Number(at[1]), y: Number(at[2])} : {x: NaN, y: NaN};
    };

    const FONTS = [['serif', /georgia/i], ['mono', /ui-monospace/i], ['sans', /system-ui/i]];

    const readNode = (g, order) => {
        const at = position(g);
        const shape = outline(g.firstElementChild);
        const box = g.querySelector('foreignObject');
        const text = box.querySelector('div');
        const span = box.querySelector('span');
        const style = text.style;
        const font = FONTS.find(entry => entry[1].test(style.fontFamily));
        return {
            label: span ? span.textContent : null, x: at.x, y: at.y, w: num(box, 'width'), h: num(box, 'height'),
            outlinew: shape.w, outlineh: shape.h, shape: shape.shape, order,
            fill: colour(g.firstElementChild.getAttribute('fill')),
            font: font ? font[0] : '', fontsize: parseFloat(style.fontSize), bold: String(style.fontWeight) === '700',
            italic: style.fontStyle === 'italic', underline: /underline/.test(style.textDecoration || style.textDecorationLine),
            color: colour(style.color), background: span ? colour(span.style.backgroundColor || span.style.background) : '',
        };
    };

    /** The corner points of a line, and what kind of line it is. */
    const track = el => {
        if (el.tagName.toLowerCase() === 'line') {
            return {kind: 'straight', p: [[num(el, 'x1'), num(el, 'y1')], [num(el, 'x2'), num(el, 'y2')]]};
        }
        const all = commands(el.getAttribute('d'));
        const p = [];
        all.forEach(part => {
            const from = p[p.length - 1];
            const {n} = part;
            if (part.c !== 'C' && part.c !== 'Q') {
                p.push([n[0], n[1]]);
                return;
            }
            // A curve in small steps.
            const own = part.c === 'C' ? [[n[0], n[1]], [n[2], n[3]]] : [[n[0], n[1]]];
            const points = [from, ...own, [n[n.length - 2], n[n.length - 1]]];
            for (let i = 1; i <= 24; i++) {
                let row = points;
                while (row.length > 1) {
                    row = row.slice(1).map((q, k) => [0, 1].map(d => row[k][d] + (q[d] - row[k][d]) * i / 24));
                }
                p.push(row[0]);
            }
        });
        const square = p.every((point, i) => i === 0
            || Math.abs(point[0] - p[i - 1][0]) < 0.01 || Math.abs(point[1] - p[i - 1][1]) < 0.01);
        return {kind: all.some(part => part.c === 'C' || part.c === 'Q') ? 'curved' : square ? 'orthogonal' : 'straight', p};
    };

    /** The node on whose outline a point lies. */
    const nearest = (point, nodes, spine) => {
        let best = '';
        let least = 14;
        Object.keys(nodes).forEach(id => {
            const n = nodes[id];
            const dx = Math.max(0, Math.abs(point[0] - n.x) - n.w / 2);
            const dy = Math.max(0, Math.abs(point[1] - n.y) - n.h / 2);
            const distance = Math.hypot(dx, dy);
            if (distance < least) {
                least = distance;
                best = id;
            }
        });
        if (best === '' && spine) {
            const on = Math.abs(point[1] - num(spine, 'y1')) < 1
                && point[0] >= num(spine, 'x1') && point[0] <= num(spine, 'x2');
            return on ? 'spine' : '';
        }
        return best;
    };

    /**
     * What a drawn map shows.
     *
     * @param {SVGSVGElement} svg The drawing.
     * @param {Object} ids The ids of the elements in stored order: {nodes: [], relations: [], containers: []}.
     *     With byorder set, the order alone tells which element is which: an import has given new ids.
     * @returns {Object} The facts by element, in the notation of maps.json.
     */
    const read = (svg, ids) => {
        const out = {nodes: {}, relations: {}, containers: {}};
        const name = (el, list, i) => (!ids.byorder && el.getAttribute('data-vimipad-id')) || list[i] || `extra ${i}`;
        Array.from(svg.querySelectorAll('g.vimipad-canvas-node')).forEach((g, i) => {
            out.nodes[name(g, ids.nodes, i)] = readNode(g, i);
        });
        const groups = Array.from(svg.querySelectorAll('g.vimipad-canvas-relation'));
        const lines = groups.filter(g => g.querySelector('[stroke="transparent"]'));
        const labels = groups.filter(g => !g.querySelector('[stroke="transparent"]'));
        const spine = svg.querySelector('.vimipad-fishbone-spine');
        lines.forEach((g, i) => {
            const el = g.firstElementChild;
            const way = track(el);
            const text = labels[i] ? labels[i].querySelector('text') : null;
            const last = way.p[way.p.length - 1];
            out.relations[name(g, ids.relations, i)] = {
                source: nearest(way.p[0], out.nodes, null), target: nearest(last, out.nodes, spine),
                label: text ? text.textContent : '', color: colour(el.getAttribute('stroke')) === 'currentcolor'
                    ? '#495057' : colour(el.getAttribute('stroke')),
                dash: el.getAttribute('stroke-dasharray') || '', width: num(el, 'stroke-width'), line: way.kind,
                start: arrow(svg, el, 'marker-start'), end: arrow(svg, el, 'marker-end'),
                labelat: text ? [num(text, 'x'), num(text, 'y')] : null, points: way.p, corners: way.p.length - 2,
            };
        });
        Array.from(svg.querySelectorAll('g.vimipad-canvas-container')).forEach((g, i) => {
            const body = g.firstElementChild;
            const inner = body.tagName.toLowerCase() === 'g';
            const shape = outline(inner ? body.firstElementChild : body);
            const at = inner ? position(body) : {x: num(body, 'x') + shape.w / 2, y: num(body, 'y') + shape.h / 2};
            const text = g.querySelector('text');
            const box = {x: at.x - shape.w / 2, y: at.y - shape.h / 2, w: shape.w, h: shape.h};
            out.containers[name(g, ids.containers, i)] = {
                label: text ? text.textContent : '', ...box, shape: shape.shape,
                fill: colour((inner ? body.firstElementChild : body).getAttribute('fill')),
                color: text ? colour(text.style.fill) : '', bold: text ? String(text.style.fontWeight) === '700' : false,
                italic: text ? text.style.fontStyle === 'italic' : false,
                members: Object.keys(out.nodes).filter(id => {
                    const n = out.nodes[id];
                    return n.x >= box.x && n.x <= box.x + box.w && n.y >= box.y && n.y <= box.y + box.h;
                }).sort(),
            };
        });
        return out;
    };

    /** Lengths may differ by this much, in map units. Everything else has to be the same. */
    const TOLERANCE = 0.51;

    const same = (expected, actual) => {
        if (typeof expected === 'number') {
            return typeof actual === 'number' && Math.abs(expected - actual) <= TOLERANCE;
        }
        return JSON.stringify(expected) === JSON.stringify(actual);
    };

    /** How far a point is from a line through some points. */
    const distance = (at, p) => {
        let least = Infinity;
        for (let i = 1; i < p.length; i++) {
            const [ax, ay] = p[i - 1];
            const [bx, by] = p[i];
            const length = (bx - ax) ** 2 + (by - ay) ** 2 || 1;
            const t = Math.max(0, Math.min(1, ((at[0] - ax) * (bx - ax) + (at[1] - ay) * (by - ay)) / length));
            least = Math.min(least, Math.hypot(at[0] - ax - t * (bx - ax), at[1] - ay - t * (by - ay)));
        }
        return least;
    };

    /**
     * Where a drawn map differs from what has to be seen.
     *
     * @param {Object} expected The "expect" part of a reference map.
     * @param {Object} actual What read() returned.
     * @returns {string[]} One line per deviation: element, feature, both values.
     */
    const compare = (expected, actual) => {
        const found = [];
        const say = (id, feature, a, b) => found.push(`${id}: ${feature} is ${JSON.stringify(b)}, not ${JSON.stringify(a)}`);
        ['nodes', 'relations', 'containers'].forEach(kind => {
            Object.keys(expected[kind]).forEach(id => {
                const is = actual[kind][id];
                if (!is) {
                    say(id, 'visibility', 'drawn', 'missing');
                    return;
                }
                Object.keys(expected[kind][id]).forEach(feature => {
                    if (feature === 'via') {
                        // The line has to pass there. A curve cuts the corner a little.
                        const missed = expected[kind][id].via.filter(at => distance(at, is.points) > (is.line === 'curved' ? 9 : 1));
                        if (missed.length > 0) {
                            say(id, 'via', missed, is.points);
                        }
                        return;
                    }
                    if (!same(expected[kind][id][feature], is[feature])) {
                        say(id, feature, expected[kind][id][feature], is[feature]);
                    }
                });
                if (kind === 'nodes' && is.shape === expected.nodes[id].shape
                    && !(same(is.w, is.outlinew) && same(is.h, is.outlineh))) {
                    say(id, 'outline size', [is.w, is.h], [is.outlinew, is.outlineh]);
                }
                if (kind === 'relations' && is.labelat && distance(is.labelat, is.points) > 60) {
                    say(id, 'label position', 'at its line', is.labelat);
                }
            });
            Object.keys(actual[kind]).filter(id => !expected[kind][id])
                .forEach(id => say(id, 'visibility', 'missing', 'drawn'));
        });
        return found;
    };

    /** The ids of a stored map in the order in which they are drawn. */
    const idsOf = stored => ({
        nodes: stored.nodes.map(el => el.stableid), relations: stored.relations.map(el => el.stableid),
        containers: (stored.containers || []).map(el => el.stableid),
    });

    return {read, compare, idsOf, distance};
}));
