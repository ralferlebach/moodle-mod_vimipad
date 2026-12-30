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
 * How one relation is drawn: its path, its ends and the place of its label.
 *
 * The canvas draws by it, "fit to view" measures by it, and tidying up looks for collisions
 * with it. If one of them had an idea of its own, a line could be led around a node on paper
 * and still cross it on the screen.
 *
 * @module     mod_vimipad/canvas/relation_path
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {CanvasGeometry, connectionEnds} from './connection_route';
import {freeConnectorPath, labelPoint, offsetAnchors} from './connection_geometry';
import {edgePointForShape, orthogonalRoute, relLinePath, treeBusPath} from './node_geometry';
import {LineStyle} from './form_config';
import {NodeShape} from './shape_catalog';
import {Point, RelationRoute, Size, VimiNode, VimiRelation} from '../types';

/**
 * Straight run at each connector end, in canvas units. Covers the arrow marker
 * (markerWidth 7 scaled by the stroke width) so the head sits on a straight
 * piece and therefore points the way the connection really goes.
 */
const ARROW_STUB = 12;

/** How round the corners of a curved line are that has been led around something. */
const CORNER = 16;

/** Into how many pieces a curve is cut where only points can be compared. */
const PIECES = 14;

/** How a relation is drawn. */
export interface RelationDrawing {
    from: Point;
    to: Point;
    /** The path, or null for a straight line from end to end. */
    d: string | null;
    /** The middle of the label. */
    label: Point;
    /** The line as a sequence of points; a curve is cut into pieces. */
    points: Point[];
}

/**
 * Whether two points are the same, as far as anybody can see.
 *
 * @param a One point.
 * @param b The other.
 * @returns True if they are.
 */
function samePlace(a: Point, b: Point): boolean {
    return Math.abs(a.x - b.x) < 0.5 && Math.abs(a.y - b.y) < 0.5;
}

/**
 * Where a line leaves a node that goes to a certain point.
 *
 * A right-angled line leaves straight up, down or sideways, also beside the middle of the edge.
 *
 * @param centre The middle of the node.
 * @param size Its size.
 * @param shape Its shape.
 * @param towards The next point of the line.
 * @param square Whether the line is right-angled.
 * @returns The point on the outline.
 */
function leave(centre: Point, size: Size, shape: NodeShape, towards: Point, square: boolean): Point {
    if (square) {
        const beside = shape === 'rect' || shape === 'roundrect' || shape === 'stock';
        if (beside && Math.abs(towards.x - centre.x) < size.w / 2) {
            return {x: towards.x, y: centre.y + Math.sign(towards.y - centre.y) * (size.h / 2 + 2)};
        }
        if (beside && Math.abs(towards.y - centre.y) < size.h / 2) {
            return {x: centre.x + Math.sign(towards.x - centre.x) * (size.w / 2 + 2), y: towards.y};
        }
    }
    return edgePointForShape(centre, size, towards, shape);
}

/**
 * The path through some points, with rounded corners for a curved line.
 *
 * @param points The points.
 * @param line The line style of the form.
 * @returns The path data.
 */
function through(points: Point[], line: LineStyle): string {
    const put = (p: Point): string => `${Math.round(p.x * 100) / 100} ${Math.round(p.y * 100) / 100}`;
    let d = `M ${put(points[0])}`;
    for (let i = 1; i < points.length; i++) {
        const at = points[i];
        const next = points[i + 1];
        if (line !== 'curved' || !next) {
            d += ` L ${put(at)}`;
            continue;
        }
        const before = points[i - 1];
        const near = (other: Point): Point => {
            const length = Math.hypot(other.x - at.x, other.y - at.y) || 1;
            const reach = Math.min(CORNER, length / 2);
            return {x: at.x + (other.x - at.x) / length * reach, y: at.y + (other.y - at.y) / length * reach};
        };
        d += ` L ${put(near(before))} Q ${put(at)} ${put(near(next))}`;
    }
    return d;
}

/**
 * The points of a path that this plugin has made, which knows M, L and C only.
 *
 * @param d The path data.
 * @returns The points, with curves cut into pieces.
 */
export function pointsOf(d: string): Point[] {
    const out: Point[] = [];
    for (const part of d.match(/[MLC][^MLC]*/g) ?? []) {
        const n = (part.slice(1).match(/-?[\d.]+(?:e-?\d+)?/g) ?? []).map(Number);
        if (part[0] !== 'C') {
            out.push({x: n[0], y: n[1]});
            continue;
        }
        const start = out[out.length - 1];
        for (let i = 1; i <= PIECES; i++) {
            const t = i / PIECES;
            const u = 1 - t;
            const mix = (a: number, b: number, c: number, e: number): number =>
                u * u * u * a + 3 * u * u * t * b + 3 * u * t * t * c + t * t * t * e;
            out.push({x: mix(start.x, n[0], n[2], n[4]), y: mix(start.y, n[1], n[3], n[5])});
        }
    }
    return out;
}

/**
 * The point half way along a line.
 *
 * @param points The line.
 * @param share How far along it, from 0 to 1.
 * @returns The point.
 */
export function alongLine(points: Point[], share = 0.5): Point {
    const lengths = points.slice(1).map((p, i) => Math.hypot(p.x - points[i].x, p.y - points[i].y));
    let left = lengths.reduce((a, b) => a + b, 0) * share;
    for (let i = 0; i < lengths.length; i++) {
        if (left <= lengths[i] && lengths[i] > 0) {
            const t = left / lengths[i];
            return {
                x: points[i].x + (points[i + 1].x - points[i].x) * t,
                y: points[i].y + (points[i + 1].y - points[i].y) * t,
            };
        }
        left -= lengths[i];
    }
    return points[points.length - 1];
}

/**
 * The route that has been saved for a relation, if it still fits.
 *
 * A route is made for two places. As soon as one of the two nodes stands somewhere else, it is
 * of no use, and the relation is drawn directly again.
 *
 * @param route The saved route.
 * @param fromC Where the source is.
 * @param toC Where the target is.
 * @returns The route, or null.
 */
export function fittingRoute(route: RelationRoute | undefined, fromC: Point, toC: Point): RelationRoute | null {
    return route && samePlace(route.a, fromC) && samePlace(route.b, toC) ? route : null;
}

/**
 * How a relation is drawn.
 *
 * @param rel The relation.
 * @param nodes The nodes of the map.
 * @param geometry Where everything is.
 * @param line The line style of the form.
 * @param tree Whether siblings share a branching point, as in a tree.
 * @returns The drawing.
 */
export function drawRelation(
    rel: VimiRelation, nodes: VimiNode[], geometry: CanvasGeometry, line: LineStyle, tree: boolean
): RelationDrawing {
    const {fromC, toC, fromSize, toSize, fromShape, toShape, station, slotOffset, baseFrom, baseTo}
        = connectionEnds(rel, nodes, geometry, tree);

    const route = fittingRoute(geometry.routeOf?.(rel.stableid), fromC, toC);
    if (route && route.p.length > 0) {
        const square = line === 'orthogonal';
        const last = route.p[route.p.length - 1];
        const points = [
            leave(fromC, fromSize, fromShape, route.p[0], square),
            ...route.p,
            station ?? leave(toC, toSize, toShape, last, square),
        ];
        return {
            from: points[0], to: points[points.length - 1], d: through(points, line), points,
            label: route.l ?? alongLine(points),
        };
    }

    // Right-angled connectors pick their axis first and anchor on the edge they actually meet,
    // so the last segment arrives perpendicular to that edge and the arrowhead points into the
    // node rather than along its side.
    const ortho = (!tree && line === 'orthogonal' && !station)
        ? orthogonalRoute(
            fromC, fromSize, fromShape, toC, toSize, toShape,
            geometry.edgeSlots.get(`${rel.stableid}\u0000s`) ?? slotOffset,
            geometry.edgeSlots.get(`${rel.stableid}\u0000t`) ?? slotOffset
        )
        : null;
    // Multiple relations between the same pair are shifted symmetrically perpendicular to the
    // direct line, so they run parallel.
    const {from, to} = tree || ortho
        ? {from: ortho ? ortho.from : baseFrom, to: ortho ? ortho.to : baseTo}
        : offsetAnchors(baseFrom, baseTo, slotOffset);
    const d = tree
        ? treeBusPath(fromC, fromSize, toC, toSize)
        : (ortho ? ortho.d : (line === 'curved' ? freeConnectorPath(from, to, ARROW_STUB) : relLinePath(from, to, line)));

    // The label sits at the curve peak: the midpoint lifted perpendicular by the sibling offset.
    const anchors = tree ? {from: baseFrom, to: baseTo} : offsetAnchors(baseFrom, baseTo, slotOffset);
    return {
        from, to, d, points: d === null ? [from, to] : pointsOf(d),
        label: route?.l ?? labelPoint(anchors.from, anchors.to, slotOffset),
    };
}
