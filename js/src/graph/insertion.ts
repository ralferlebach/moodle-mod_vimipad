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
 * Where a new or copied node goes: to a free place close by, in what is seen of the map.
 *
 * Nothing else moves for it. In the way are nodes, relations with their labels, and containers: a new
 * node belongs to none, and a copy to exactly those of its original. If they are full, there is no copy.
 *
 * @module     mod_vimipad/graph/insertion
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {centerInBox, ContainerBox, parseGeometry} from '../canvas/container_geometry';
import {labelBounds, textWidth} from '../canvas/content_bounds';
import {MapParts, placeMap} from '../canvas/map_geometry';
import {parseNodeStyle} from '../canvas/node_style';
import {drawRelation} from '../canvas/relation_path';
import {Point, Size} from '../types';
import {withinReach} from './autolayout';
import {CANVAS_HEIGHT, CANVAS_WIDTH, MAX_COORDINATE} from './canvas_size';
import {lineTouches} from './tidy/lines';
import {boxOf, contains, corners, inEllipse, Item, nearestFree, overlap} from './tidy/space';

/** How far a new node is from the middle of what is seen, as far as there is room. */
const RING = 170;

/** Turning by this angle each time never comes back to a direction and spreads the nodes evenly. */
const TURN = Math.PI * (3 - Math.sqrt(5));

/** How far a copy is from its original, to the right and downwards. */
const BESIDE = 40;

/** The distance from a line. */
const CLEAR = 4;

/** How far around the wish is searched at first. The distance doubles until there is a place. */
const FIRST_REACH = 600;

/** What is seen as long as there is no canvas. */
const USUAL_VIEW: ContainerBox = {x: CANVAS_WIDTH / 2 - 550, y: CANVAS_HEIGHT / 2 - 365, w: 1100, h: 730};

/** Everything that can be stored. */
const WORLD: ContainerBox = {x: -MAX_COORDINATE, y: -MAX_COORDINATE, w: 2 * MAX_COORDINATE, h: 2 * MAX_COORDINATE};

/** What is to be put where. */
export interface Insertion {
    /** The map as it is shown: every node has a place. */
    map: MapParts;
    size: Size;
    /** What is seen of the map, or null without a canvas. */
    view: ContainerBox | null;
    /** The node that is copied, if it is a copy. */
    original?: string;
}

/**
 * What two boxes have in common.
 *
 * @param a One box.
 * @param b The other one.
 * @returns Their common part, which has no size if there is none.
 */
function common(a: ContainerBox, b: ContainerBox): ContainerBox {
    const x = Math.max(a.x, b.x);
    const y = Math.max(a.y, b.y);
    return {x, y, w: Math.max(0, Math.min(a.x + a.w, b.x + b.w) - x), h: Math.max(0, Math.min(a.y + a.h, b.y + b.h) - y)};
}

/**
 * Find a free place for a new or copied node.
 *
 * @param insertion What is to be put where.
 * @returns The middle of the place. It is outside of what is seen if there is no room left in there. Null
 *     if there is none at all, or none within the containers that the original of a copy belongs to.
 */
export function freePlace(insertion: Insertion): Point | null {
    const {map, size, original} = insertion;
    const view = common(insertion.view ?? USUAL_VIEW, WORLD);
    const placed = placeMap(map);
    const {positionOf, sizeOf} = placed.geometry;
    const wish = original === undefined ? onRing(view, map.nodes.length, size) : {
        x: positionOf(original).x + BESIDE, y: positionOf(original).y + BESIDE,
    };
    const item: Item = {id: '', ...withinReach({x: Math.round(wish.x), y: Math.round(wish.y)}), ...size};

    const things = map.nodes.map(node => boxOf({id: '', ...positionOf(node.stableid), ...sizeOf(node.stableid, node.label)}));
    const lines: Point[][] = placed.spine ? [[placed.spine.from, placed.spine.to]] : [];
    map.relations.forEach(relation => {
        const drawing = drawRelation(relation, map.nodes, placed.geometry, placed.line, placed.tree);
        lines.push(drawing.points);
        if (relation.label) {
            things.push(labelBounds(relation.label, drawing.label));
        }
    });

    // Where a copy has to be to belong to the containers of its original, and all other containers.
    const inside: ContainerBox[] = [];
    const own = original === undefined ? null : boxOf({...item, ...positionOf(original)});
    const round: ContainerBox[] = [];
    const titles: ContainerBox[] = [];
    const outside: ContainerBox[] = [];
    (map.containers ?? []).forEach(container => {
        const box = parseGeometry(container.geometryjson);
        if (!box) {
            return;
        }
        if (original === undefined || !centerInBox(positionOf(original), box)) {
            outside.push(box);
            return;
        }
        // The original belongs to it with its middle. If it reaches beyond the edge, the copy may as well.
        const whole = own !== null && contains(box, own);
        inside.push(whole ? box : {x: box.x - size.w / 2, y: box.y - size.h / 2, w: box.w + size.w, h: box.h + size.h});
        if (parseNodeStyle(container.metadatajson).shape === 'ellipse'
            && own !== null && corners(own).every(corner => inEllipse(corner, box, 1))) {
            round.push(box);
        }
        if (container.label) {
            titles.push({x: box.x + 10, y: box.y, w: textWidth(container.label, 13), h: 24});
        }
    });

    const search = (
        within: ContainerBox, obstacles: ContainerBox[], shapes: ContainerBox[], everywhere = shapes.length > 0
    ): Point | null => nearestFree(item, {
        within,
        // A place has to be free, and what is further away than that cannot be in the way.
        obstacles: obstacles.filter(box => overlap(box, within)),
        grid: everywhere ? within : undefined,
        allowed: at => {
            const box = boxOf({...item, ...at});
            return shapes.every(shape => corners(box).every(corner => inEllipse(corner, shape, 1)))
                && !lines.some(points => lineTouches(points, boxOf({...item, ...at}, CLEAR)));
        },
    });

    if (inside.length > 0) {
        const room = inside.reduce(common);
        const obstacles = [...things, ...titles, ...outside];
        // Between relations no edge leads to the last gap, so in the end all of the room is looked through.
        return search(common(room, view), obstacles, round) ?? search(room, obstacles, round)
            ?? search(room, obstacles, round, true);
    }
    const obstacles = [...things, ...outside];
    let place = search(view, obstacles, []);
    for (let reach = FIRST_REACH; !place && reach < 4 * MAX_COORDINATE; reach *= 2) {
        place = search(common(WORLD, {x: item.x - reach, y: item.y - reach, w: 2 * reach, h: 2 * reach}), obstacles, []);
    }
    return place;
}

/**
 * The place that a new node should have if there were nothing else.
 *
 * The first one is above the middle, as in an empty map, and every further one in another direction.
 *
 * @param view What is seen of the map.
 * @param number How many nodes there are.
 * @param size The size of the node.
 * @returns The place.
 */
function onRing(view: ContainerBox, number: number, size: Size): Point {
    const angle = number * TURN - Math.PI / 2;
    const reach = (whole: number, own: number): number => Math.max(0, Math.min(RING, (whole - own) / 2));
    return {
        x: view.x + view.w / 2 + reach(view.w, size.w) * Math.cos(angle),
        y: view.y + view.h / 2 + reach(view.h, size.h) * Math.sin(angle),
    };
}

/**
 * Whether a node stands on its own, without touching any other one.
 *
 * @param map The map, with this node.
 * @param stableid The node.
 * @returns True if nothing overlaps it.
 */
export function standsFree(map: MapParts, stableid: string): boolean {
    const {positionOf, sizeOf} = placeMap(map).geometry;
    const boxes = map.nodes.map(node => ({
        id: node.stableid, box: boxOf({id: '', ...positionOf(node.stableid), ...sizeOf(node.stableid, node.label)}),
    }));
    const own = boxes.find(({id}) => id === stableid);
    return own !== undefined && !boxes.some(({id, box}) => id !== stableid && overlap(box, own.box))
        && !(map.containers ?? []).some(container => {
            const box = parseGeometry(container.geometryjson);
            return box !== null && overlap(box, own.box);
        });
}
