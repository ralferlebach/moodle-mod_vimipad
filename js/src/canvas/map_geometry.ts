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
 * Where everything of a map is and how it is connected, before anything is drawn.
 *
 * Every view of a map begins here, and so do the export, "fit to view" and tidying up. What
 * depends on the form comes from the configuration its subplugin has declared.
 *
 * @module     mod_vimipad/canvas/map_geometry
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {slotsAlongEdges, slotsOfSiblings} from './connection_route';
import {DrawnMap} from './content_bounds';
import {fishboneRouting, FishboneRouting} from './fishbone_geometry';
import {formClampShape, formLine, formShared} from './form_config';
import {nodeHeight, nodeWidth, profileLine} from './node_geometry';
import {parseNodeStyle} from './node_style';
import {CANVAS_HEIGHT, CANVAS_WIDTH} from '../graph/canvas_size';
import {fishboneTopology} from '../graph/fishbone_topology';
import {FormConfig, LayoutMap, Point, RouteMap, Size, SizeMap, VimiContainer, VimiNode, VimiRelation} from '../types';

/** What belongs to a map, wherever it comes from. */
export interface MapParts {
    nodes: VimiNode[];
    relations: VimiRelation[];
    containers?: VimiContainer[];
    profile: string;
    formconfig?: FormConfig;
    positions: LayoutMap;
    sizes: SizeMap;
    routes?: RouteMap;
}

/** A map with its geometry. */
export interface PlacedMap extends DrawnMap {
    fishbone: FishboneRouting | null;
}

/**
 * The size a node has as long as nobody has given it another one.
 *
 * @param label Its label.
 * @returns The size.
 */
export function ownSize(label: string): Size {
    const w = nodeWidth(label);
    return {w, h: nodeHeight(label, w)};
}

/**
 * Whether a form draws its relations along a backbone.
 *
 * @param config The configuration of the form.
 * @param profile The profile, for a host that sends no configuration.
 * @returns True for a fishbone.
 */
export function hasSpine(config: FormConfig | undefined, profile: string): boolean {
    return config?.layout?.fishbone ?? profile === 'fishbone';
}

/**
 * Work out the geometry of a map.
 *
 * @param map The map.
 * @returns The map with its geometry.
 */
export function placeMap(map: MapParts): PlacedMap {
    const {nodes, relations, containers, profile, formconfig, positions, sizes, routes} = map;
    const positionOf = (stableid: string): Point => positions[stableid] ?? {x: CANVAS_WIDTH / 2, y: CANVAS_HEIGHT / 2};
    const line = formLine(formconfig, profileLine(profile));

    // A fishbone is routed rather than drawn edge by edge: every main category
    // meets one shared backbone at its own station. Resolving this once keeps the
    // spine a single element instead of one overpainted segment per relation.
    let fishbone: FishboneRouting | null = null;
    if (hasSpine(formconfig, profile)) {
        const placed: LayoutMap = {};
        nodes.forEach(node => { placed[node.stableid] = positionOf(node.stableid); });
        const topology = fishboneTopology(nodes, relations, placed);
        fishbone = topology.head === '' ? null : fishboneRouting(topology, placed, relations);
    }
    const stations = new Map((fishbone?.routes ?? [])
        .filter(route => route.kind === 'bone' && route.points.length > 1)
        .map(route => [route.relationid, route.points[route.points.length - 1]]));

    return {
        nodes, relations, containers, line, fishbone,
        tree: formShared(formconfig, profile === 'tree'),
        spine: fishbone?.spine ?? null,
        geometry: {
            positionOf,
            sizeOf: (stableid, label) => sizes[stableid] ?? ownSize(label),
            // Connector anchoring needs the same shape the renderer uses, otherwise an
            // arrow ends on a boundary that was never drawn.
            shapeOfNode: node => formClampShape(
                formconfig, profile, node ? parseNodeStyle(node.metadatajson).shape : undefined),
            // The station a category relation stops at, or null when it is drawn normally.
            boneStation: relationid => stations.get(relationid) ?? null,
            // Only right-angled connectors need a place of their own along an edge. The other
            // styles fan out from the centre already.
            edgeSlots: line === 'orthogonal' ? slotsAlongEdges(relations, positionOf) : new Map<string, number>(),
            siblingSlots: slotsOfSiblings(relations),
            routeOf: relationid => routes?.[relationid],
        },
    };
}
