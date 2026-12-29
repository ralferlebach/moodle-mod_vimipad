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
 * The connectors of the canvas: lines with their hit targets, and above them the labels. A label
 * turns into a text field while it is edited.
 *
 * @module     mod_vimipad/components/CanvasConnections
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import React from 'react';
import {EditorState} from '../store/reducer';
import {CanvasGeometry, connectionEnds} from '../canvas/connection_route';
import {freeConnectorPath, labelPoint, offsetAnchors} from '../canvas/connection_geometry';
import {LineStyle} from '../canvas/form_config';
import {InteractionState, isEditing, isSelected} from '../canvas/interaction';
import {orthogonalRoute, relLinePath, treeBusPath} from '../canvas/node_geometry';
import {relationTypeStyle} from '../relation_types';
import {vdbg} from '../debug';

/**
 * Straight run at each connector end, in canvas units. Covers the arrow marker
 * (markerWidth 7 scaled by the stroke width) so the head sits on a straight
 * piece and therefore points the way the connection really goes.
 */
const ARROW_STUB = 12;

/** The colour of what is selected. */
const selColor = 'var(--vimipad-selected, #2563eb)';

interface Props {
    state: EditorState;
    /** What is selected or edited. */
    interaction: InteractionState;
    geometry: CanvasGeometry;
    /** How connectors are drawn in this diagram form. */
    line: LineStyle;
    /** Whether siblings share a branching point, as in a tree. */
    tree: boolean;
    /** The text of the label that is being edited. */
    editValue: string;
    onEditValue: (value: string) => void;
    onEditKeyDown: (event: React.KeyboardEvent<HTMLElement>) => void;
    onSelect: (event: React.PointerEvent, stableid: string) => void;
    /** Begin to edit a label. */
    onEdit: (stableid: string, label: string) => void;
}

/**
 * Render the connectors.
 *
 * @param props Component props.
 * @returns The two layers.
 */
export function CanvasConnections(props: Props): React.ReactElement {
    const {state, interaction, geometry, line, tree, editValue, onEditValue, onEditKeyDown, onSelect, onEdit} = props;

    return (
        <>
            {/* Layer 1 (bottom): connector lines and their hit targets. */}
            {state.relations.map(rel => {
                const {fromC, toC, fromSize, toSize, fromShape, toShape, station, slotOffset, baseFrom, baseTo}
                    = connectionEnds(rel, state.nodes, geometry, tree);
                // Multiple relations between the same pair are shifted symmetrically
                // perpendicular to the direct line, so they run parallel.
                // Right-angled connectors pick their axis first and anchor on
                // the edge they actually meet, so the last segment arrives
                // perpendicular to that edge and the arrowhead points into the
                // node rather than along its side.
                const ortho = (!tree && line === 'orthogonal' && !station)
                    ? orthogonalRoute(
                        fromC, fromSize, fromShape, toC, toSize, toShape,
                        geometry.edgeSlots.get(`${rel.stableid}\u0000s`) ?? slotOffset,
                        geometry.edgeSlots.get(`${rel.stableid}\u0000t`) ?? slotOffset
                    )
                    : null;
                const shifted = tree || ortho
                    ? {from: ortho ? ortho.from : baseFrom, to: ortho ? ortho.to : baseTo}
                    : offsetAnchors(baseFrom, baseTo, slotOffset);
                const from = shifted.from;
                const to = shifted.to;
                const selected = isSelected(interaction, 'relation', rel.stableid);
                const d = rel.direction ?? 0;
                // Typed relations (argument/causal maps) get a colour and, for
                // some types, a dash — from the shared relation-type style map.
                const relStyle = relationTypeStyle(rel.type);
                const typeColor = relStyle?.color ?? 'currentColor';
                const relDash = relStyle?.dash;
                const path = tree
                    ? treeBusPath(fromC, fromSize, toC, toSize)
                    : (ortho
                        ? ortho.d
                        : (line === 'curved'
                            ? freeConnectorPath(from, to, ARROW_STUB)
                            : relLinePath(from, to, line)));
                const stroke = selected ? selColor : typeColor;
                // A typed relation may ask for more or less weight than the
                // default, which is how a flow reads stronger than an influence.
                const strokeWidth = (selected ? 2.5 : 1.5) * (relStyle?.weight ?? 1);
                const markerStart = d === -1 || d === 2 ? 'url(#vimipad-arrow)' : undefined;
                const markerEnd = d === 1 || d === 2 ? 'url(#vimipad-arrow)' : undefined;
                return (
                    <g key={`line-${rel.stableid}`} className="vimipad-canvas-relation">
                        {path ? (
                            <path
                                d={path}
                                fill="none"
                                stroke={stroke}
                                strokeWidth={strokeWidth}
                                strokeDasharray={relDash}
                                markerStart={markerStart}
                                markerEnd={markerEnd}
                            />
                        ) : (
                            <line
                                x1={from.x}
                                y1={from.y}
                                x2={to.x}
                                y2={to.y}
                                stroke={stroke}
                                strokeWidth={strokeWidth}
                                strokeDasharray={relDash}
                                markerStart={markerStart}
                                markerEnd={markerEnd}
                            />
                        )}
                        {path ? (
                            <path
                                d={path}
                                fill="none"
                                stroke="transparent"
                                strokeWidth={12}
                                style={{cursor: 'pointer'}}
                                onPointerDown={e => onSelect(e, rel.stableid)}
                            />
                        ) : (
                            <line
                                x1={from.x}
                                y1={from.y}
                                x2={to.x}
                                y2={to.y}
                                stroke="transparent"
                                strokeWidth={12}
                                style={{cursor: 'pointer'}}
                                onPointerDown={e => onSelect(e, rel.stableid)}
                            />
                        )}
                    </g>
                );
            })}

            {/* Layer 2 (middle): connector labels, inline editors and the direction dock. */}
            {state.relations.map(rel => {
                // Anchor the label on the same routed connection as the line layer,
                // including the parallel-sibling offset, so multi-relation labels
                // follow their own connector instead of piling on the centre line.
                const {slotOffset, baseFrom, baseTo} = connectionEnds(rel, state.nodes, geometry, tree);
                const anchors = tree ? {from: baseFrom, to: baseTo} : offsetAnchors(baseFrom, baseTo, slotOffset);
                // The label sits at the curve peak: the midpoint lifted perpendicular
                // by the sibling offset, matching freeConnectorPath's own bulge.
                const peak = labelPoint(anchors.from, anchors.to, slotOffset);
                const midX = peak.x;
                const midY = peak.y;
                const editing = isEditing(interaction, 'relation', rel.stableid);
                return (
                    <g key={`lbl-${rel.stableid}`} className="vimipad-canvas-relation">
                        {editing ? (
                            <foreignObject x={midX - 80} y={midY - 18} width={160} height={34}>
                                <input
                                    className="vimipad-canvas-relation-edit"
                                    value={editValue}
                                    autoFocus
                                    onChange={e => onEditValue(e.target.value)}
                                    onKeyDown={onEditKeyDown}
                                    onFocus={() => vdbg('relation-input focus', rel.stableid)}
                                    onBlur={() => vdbg('relation-input blur', rel.stableid)}
                                    onPointerDown={e => e.stopPropagation()}
                                />
                            </foreignObject>
                        ) : (rel.label && (
                            <text
                                x={midX}
                                y={midY - 4}
                                textAnchor="middle"
                                className="vimipad-canvas-label"
                                paintOrder="stroke"
                                stroke="var(--vimipad-label-outline, #ffffff)"
                                strokeWidth={3}
                                strokeLinejoin="round"
                                fill="currentColor"
                                onDoubleClick={() => onEdit(rel.stableid, rel.label)}
                            >
                                {rel.label}
                            </text>
                        ))}
                    </g>
                );
            })}
        </>
    );
}
