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
 * The containers of the canvas: boxes behind the graph with a title to move them by and corners
 * to resize them.
 *
 * @module     mod_vimipad/components/CanvasContainers
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import React from 'react';
import {EditorState} from '../store/reducer';
import {BoxCorner, ContainerBox, parseGeometry} from '../canvas/container_geometry';
import {isLocked} from '../canvas/element_lock';
import {InteractionState, isSelected} from '../canvas/interaction';
import {parseNodeStyle} from '../canvas/node_style';
import {shapeElement} from '../canvas/shapes';

/** The colour of what is selected. */
const selColor = 'var(--vimipad-selected, #2563eb)';

interface Props {
    state: EditorState;
    /** What is selected or edited. */
    interaction: InteractionState;
    disabled: boolean;
    /** The container that is being moved or resized, and its box until it is dropped. */
    preview: {stableid: string; box: ContainerBox} | null;
    /** The container whose title is being edited, and the text so far. */
    renaming: string | null;
    name: string;
    onName: (name: string) => void;
    onCommitName: (stableid: string) => void;
    onCancelName: () => void;
    onStartRename: (stableid: string, current: string) => void;
    /** Select a container. Returns false if the click only adds it to a selection. */
    onSelect: (event: React.PointerEvent, stableid: string) => boolean;
    /** The elements that are selected together. */
    marked: ReadonlySet<string>;
    onDragStart: (
        event: React.PointerEvent, mode: 'move' | 'resize', stableid: string, box: ContainerBox, corner?: BoxCorner
    ) => void;
    onDragMove: (event: React.PointerEvent) => void;
    onDragEnd: (event: React.PointerEvent) => void;
    /** Whether a container can get another size. */
    resizable: boolean;
}

/**
 * Render the containers.
 *
 * @param props Component props.
 * @returns The layer.
 */
export function CanvasContainers(props: Props): React.ReactElement {
    const {
        state, interaction, disabled, preview, name, onName, onCommitName, onCancelName, onStartRename,
        onSelect, onDragStart, onDragMove, onDragEnd, resizable,
    } = props;

    return (
        <>
            {/* Container layer (behind the graph): author/teacher background boxes. */}
            {(state.containers ?? []).map(container => {
                const stored = parseGeometry(container.geometryjson);
                if (!stored) {
                    return null;
                }
                const box = preview?.stableid === container.stableid ? preview.box : stored;
                const titleH = 24;
                const renaming = props.renaming === container.stableid;
                // A locked container is only editable by an author/manager.
                const editable = !disabled && (state.canmanage === true || !isLocked(container.metadatajson));
                // T4: containers carry the same style model as nodes (shape, fill,
                // text) in their metadatajson. With no style set they keep the
                // default dashed look; otherwise they render like a shaped node.
                const cstyle = parseNodeStyle(container.metadatajson);
                const cselected = props.marked.has(container.stableid)
                    || (props.marked.size === 0 && isSelected(interaction, 'container', container.stableid));
                const hasShape = cstyle.shape !== undefined && cstyle.shape !== null;
                const bodyFill = cstyle.fill ?? 'rgba(120, 144, 156, 0.08)';
                const bodyStroke = cselected ? selColor : 'rgba(84, 110, 122, 0.55)';
                const labelColor = cstyle.text?.color ?? 'rgba(55, 71, 79, 0.95)';
                return (
                    <g key={`container-${container.stableid}`} className="vimipad-canvas-container" data-vimipad-id={container.stableid}>
                        {/* Body: non-interactive so nodes underneath stay clickable. */}
                        {hasShape ? (
                            <g transform={`translate(${box.x + box.w / 2}, ${box.y + box.h / 2})`} pointerEvents="none">
                                {shapeElement(cstyle.shape ?? 'roundrect', box.w, box.h, {
                                    fill: bodyFill,
                                    stroke: bodyStroke,
                                    strokeWidth: cselected ? 2 : 1,
                                })}
                            </g>
                        ) : (
                            <rect
                                x={box.x}
                                y={box.y}
                                width={box.w}
                                height={box.h}
                                rx={8}
                                fill={bodyFill}
                                stroke={bodyStroke}
                                strokeDasharray="6 4"
                                strokeWidth={cselected ? 2 : 1}
                                pointerEvents="none"
                            />
                        )}
                        {/* Title bar: move handle, select and rename target. It
                            stays interactive (transparent) even with no label, so
                            an unlabelled container is still selectable/movable; the
                            grey fill is only shown when it carries a label or is
                            active, so an empty container shows no grey strip (R9). */}
                        <rect
                            className="vimipad-container-title"
                            x={box.x}
                            y={box.y}
                            width={box.w}
                            height={titleH}
                            rx={8}
                            fill={((container.label ?? '').trim() !== '' || cselected || renaming)
                                ? 'rgba(84, 110, 122, 0.14)' : 'transparent'}
                            style={{cursor: editable ? 'move' : 'default', touchAction: 'none'}}
                            onPointerDown={editable
                                ? (e => {
                                    if (onSelect(e, container.stableid)) {
                                        onDragStart(e, 'move', container.stableid, stored);
                                    }
                                })
                                : undefined}
                            onPointerMove={onDragMove}
                            onPointerUp={onDragEnd}
                            onDoubleClick={editable
                                ? (() => onStartRename(container.stableid, container.label))
                                : undefined}
                        />
                        {renaming ? (
                            <foreignObject
                                x={box.x + 4}
                                y={box.y + 2}
                                width={Math.max(40, box.w - 30)}
                                height={titleH - 2}
                            >
                                <input
                                    className="form-control form-control-sm vimipad-container-rename"
                                    autoFocus
                                    value={name}
                                    onChange={e => onName(e.target.value)}
                                    onBlur={() => onCommitName(container.stableid)}
                                    onKeyDown={e => {
                                        // Keep the keys of the text field away from the canvas,
                                        // which would take Backspace for "delete the selection".
                                        e.stopPropagation();
                                        if (e.key === 'Enter') {
                                            onCommitName(container.stableid);
                                        }
                                        if (e.key === 'Escape') {
                                            onCancelName();
                                        }
                                    }}
                                    onPointerDown={e => e.stopPropagation()}
                                />
                            </foreignObject>
                        ) : (
                            <text
                                x={box.x + 10}
                                y={box.y + 17}
                                className="vimipad-container-label"
                                style={{
                                    fontSize: 13,
                                    fill: labelColor,
                                    fontWeight: cstyle.text?.bold ? 700 : undefined,
                                    fontStyle: cstyle.text?.italic ? 'italic' : undefined,
                                }}
                                pointerEvents="none"
                            >
                                {container.label}
                            </text>
                        )}
                        {/* Delete lives in the container's format menu (the
                          * trash-can button); the title-bar × was redundant. */}
                        {editable && !renaming && resizable && ([
                            {c: 'nw' as BoxCorner, x: box.x, y: box.y, cursor: 'nwse-resize'},
                            {c: 'ne' as BoxCorner, x: box.x + box.w, y: box.y, cursor: 'nesw-resize'},
                            {c: 'sw' as BoxCorner, x: box.x, y: box.y + box.h, cursor: 'nesw-resize'},
                            {c: 'se' as BoxCorner, x: box.x + box.w, y: box.y + box.h, cursor: 'nwse-resize'},
                        ].map(h => (
                            <rect
                                key={`cresize-${container.stableid}-${h.c}`}
                                className="vimipad-container-resize"
                                x={h.x - 6}
                                y={h.y - 6}
                                width={12}
                                height={12}
                                rx={2}
                                fill="rgba(84, 110, 122, 0.5)"
                                style={{cursor: h.cursor, touchAction: 'none'}}
                                onPointerDown={e => onDragStart(e, 'resize', container.stableid, stored, h.c)}
                                onPointerMove={onDragMove}
                                onPointerUp={onDragEnd}
                            />
                        )))}
                        {/* The container's format menu is rendered in the top
                          * menu overlay (Layer 4), not here in the bottom
                          * container layer, so nodes cannot occlude it. */}
                    </g>
                );
            })}
        </>
    );
}
