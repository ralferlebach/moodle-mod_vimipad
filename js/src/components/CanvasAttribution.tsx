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
 * Says on the canvas who has made a step: a frame around everything that was touched, and a tag
 * with the name beside it. It is laid over the map and is no part of it.
 *
 * @module     mod_vimipad/components/CanvasAttribution
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import React from 'react';
import {Attribution, placeTag} from '../canvas/attribution';
import {textWidth} from '../canvas/content_bounds';

/** The font size of the tag on the screen. */
const FONT = 12;

/**
 * Render the frames and the tag.
 *
 * @param props The attribution, and how many units of the map a pixel of the screen is.
 * @returns The overlay.
 */
export function CanvasAttribution(props: Attribution & {unit: number}): React.ReactElement | null {
    const {text, color, places, obstacles, unit} = props;
    if (places.length === 0) {
        return null;
    }
    const height = 20 * unit;
    const tag = placeTag(places.map(place => place.bounds), obstacles, textWidth(text, FONT) * unit + 12 * unit, height, 8 * unit);
    return (
        <g className="vimipad-attribution" pointerEvents="none" aria-hidden="true">
            {places.map(({id, bounds: {x, y, w, h}, gone}) => (
                <rect
                    key={id}
                    className={gone ? 'vimipad-attribution-gone' : 'vimipad-attribution-here'}
                    data-attribution-id={id}
                    x={x - 4 * unit}
                    y={y - 4 * unit}
                    width={w + 8 * unit}
                    height={h + 8 * unit}
                    rx={4 * unit}
                    fill="none"
                    stroke={color}
                    strokeWidth={2 * unit}
                    strokeDasharray={gone ? `${6 * unit} ${4 * unit}` : undefined}
                />
            ))}
            <rect x={tag.x} y={tag.y} width={tag.w} height={tag.h} rx={3 * unit} fill={color} />
            <text
                className="vimipad-attribution-tag"
                x={tag.x + tag.w / 2}
                y={tag.y + 14 * unit}
                fontSize={FONT * unit}
                textAnchor="middle"
                fill="#fff"
            >
                {text}
            </text>
        </g>
    );
}
