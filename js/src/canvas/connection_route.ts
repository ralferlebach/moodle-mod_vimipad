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
 * Where a connector begins and ends.
 *
 * Several connectors can join the same two nodes or meet the same side of one. Each gets a place
 * of its own, so that none is hidden below another.
 *
 * @module     mod_vimipad/canvas/connection_route
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {NodeShape} from './shape_catalog';
import {edgePointForShape, orthogonalSides} from './node_geometry';
import {siblingOffsets} from './connection_geometry';
import {Point, RelationRoute, Size, VimiNode, VimiRelation} from '../types';

/** Perpendicular spacing between parallel connections of the same node pair. */
const SIBLING_SPACING = 16;

/** Which of the connectors between the same two nodes one is. */
export interface SiblingSlot {
    index: number;
    count: number;
}

/** What the canvas knows about the nodes and the places of the connectors. */
export interface CanvasGeometry {
    positionOf: (stableid: string) => Point;
    sizeOf: (stableid: string, label: string) => Size;
    shapeOfNode: (node: VimiNode | undefined) => NodeShape;
    /** Where the bone of a fishbone meets the spine, or null for any other relation. */
    boneStation: (relationid: string) => Point | null;
    /** Offsets along the edge of a node, see slotsAlongEdges(). */
    edgeSlots: Map<string, number>;
    siblingSlots: Map<string, SiblingSlot>;
    /** The way a relation has been led around something, if it has. */
    routeOf?: (relationid: string) => RelationRoute | undefined;
}

/** Both ends of a connector before it makes room for its siblings, and what they come from. */
export interface ConnectionEnds {
    fromC: Point;
    toC: Point;
    fromSize: Size;
    toSize: Size;
    fromShape: NodeShape;
    toShape: NodeShape;
    station: Point | null;
    slotOffset: number;
    baseFrom: Point;
    baseTo: Point;
}

/**
 * Spread the ends of right-angled connectors along the sides of the nodes.
 *
 * Connectors that meet the same side of the same node would all attach at its midpoint, so
 * two relations joining different pairs would still run on top of each other.
 *
 * @param relations The relations.
 * @param positionOf Where a node is.
 * @returns The offset of each end, by relation id, a null character and "s" for source or "t" for target.
 */
export function slotsAlongEdges(relations: VimiRelation[], positionOf: (stableid: string) => Point): Map<string, number> {
    const slots = new Map<string, number>();
    const groups = new Map<string, string[]>();
    for (const rel of relations) {
        const fromC = positionOf(rel.sourceid);
        const toC = positionOf(rel.targetid);
        const sides = orthogonalSides(fromC, toC);
        for (const [end, side, nodeid] of [
            ['s', sides.from, rel.sourceid] as const,
            ['t', sides.to, rel.targetid] as const,
        ]) {
            const key = `${nodeid}\u0000${side}`;
            const list = groups.get(key) ?? [];
            list.push(`${rel.stableid}\u0000${end}`);
            groups.set(key, list);
        }
    }
    groups.forEach(ends => {
        // Keep the order stable so the layout does not jitter between renders.
        const sorted = [...ends].sort();
        const offsets = siblingOffsets(sorted.length, SIBLING_SPACING);
        sorted.forEach((id, i) => slots.set(id, offsets[i] ?? 0));
    });
    return slots;
}

/**
 * Number the relations that share a node pair. They are drawn as parallel lines.
 *
 * @param relations The relations.
 * @returns The slot of each relation in its group.
 */
export function slotsOfSiblings(relations: VimiRelation[]): Map<string, SiblingSlot> {
    const groups = new Map<string, string[]>();
    for (const rel of relations) {
        const key = [rel.sourceid, rel.targetid].slice().sort().join('|');
        const list = groups.get(key) ?? [];
        list.push(rel.stableid);
        groups.set(key, list);
    }
    const slots = new Map<string, {index: number; count: number}>();
    groups.forEach(ids => ids.forEach((id, index) => slots.set(id, {index, count: ids.length})));
    return slots;
}

/**
 * Find the ends of a connector. Its line and its label both follow from them.
 *
 * @param rel The relation.
 * @param nodes The nodes.
 * @param geometry What the canvas knows about them.
 * @param tree Whether siblings share a branching point, as in a tree.
 * @returns The ends.
 */
export function connectionEnds(
    rel: VimiRelation, nodes: VimiNode[], geometry: CanvasGeometry, tree: boolean
): ConnectionEnds {
    const srcNode = nodes.find(n => n.stableid === rel.sourceid);
    const tgtNode = nodes.find(n => n.stableid === rel.targetid);
    const fromC = geometry.positionOf(rel.sourceid);
    const toC = geometry.positionOf(rel.targetid);
    const fromSize = srcNode ? geometry.sizeOf(srcNode.stableid, srcNode.label) : {w: 70, h: 40};
    const toSize = tgtNode ? geometry.sizeOf(tgtNode.stableid, tgtNode.label) : {w: 70, h: 40};
        const slot = geometry.siblingSlots.get(rel.stableid) ?? {index: 0, count: 1};
    const slotOffset = siblingOffsets(slot.count, SIBLING_SPACING)[slot.index] ?? 0;
    // Anchor on each node's visible outline, not its bounding box:
    // a decision connector must end on the diamond's edge.
    const fromShape = geometry.shapeOfNode(srcNode);
    const toShape = geometry.shapeOfNode(tgtNode);
    // A main category bone ends on the spine at its own station; the
    // run from there to the effect is the shared backbone.
    const station = geometry.boneStation(rel.stableid);
    // Leave the node toward wherever the line actually ends. Aiming
    // at the effect while stopping at the station would exit on the
    // wrong side and point the arrowhead back down the spine.
    const aim = station ?? toC;
    const baseFrom = tree
        ? {x: fromC.x, y: fromC.y + fromSize.h / 2}
        : edgePointForShape(fromC, fromSize, aim, fromShape);
    const baseTo = station
        ? station
        : (tree
            ? {x: toC.x, y: toC.y - toSize.h / 2}
            : edgePointForShape(toC, toSize, fromC, toShape));
    return {fromC, toC, fromSize, toSize, fromShape, toShape, station, slotOffset, baseFrom, baseTo};
}
