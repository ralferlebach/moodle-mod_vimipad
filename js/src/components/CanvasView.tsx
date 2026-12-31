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
 * The graphical canvas view.
 *
 * Renders nodes as shaped boxes (rounded rectangle, rectangle or ellipse,
 * according to the node's stored style clamped to the active profile) and
 * relations as connectors on an SVG surface. A selected node shows a dashed
 * "marching ants" outline (move affordance) and four corner handles (resize
 * affordance). Nodes can be dragged to move and their corners dragged to resize
 * (both non-revisioned layout operations, committed on drop). A click selects an
 * element; ESC clears the selection; Del removes the selected element; a
 * double-click on a node's text opens inline editing (Enter commits,
 * Shift+Enter inserts a newline). The pure interaction rules live in
 * ../canvas/interaction; shape and style parsing live in ../canvas/*.
 *
 * @module     mod_vimipad/components/CanvasView
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import React, {useCallback, useEffect, useMemo, useReducer, useRef, useState} from 'react';
import {withinReach} from '../graph/autolayout';
import {EditorState} from '../store/reducer';
import {LayoutMap, Point, RouteMap, Size, SizeMap, FormConfig} from '../types';
import {clampSize} from '../canvas/node_geometry';
import {Bounds, drawnBounds} from '../canvas/content_bounds';
import {placeMap} from '../canvas/map_geometry';
import {Attribution} from '../canvas/attribution';
import {CanvasAttribution} from './CanvasAttribution';
import {labelBox, shapeElement} from '../canvas/shapes';
import {useFullview} from '../hooks/use_fullview';
import {CanvasHandle, useViewport} from '../hooks/use_viewport';
import {parseNodeStyle} from '../canvas/node_style';
import {BoxCorner, boxFromDrag, ContainerBox, isDrawable, moveBox, parseGeometry, resizeBoxCorner, serializeGeometry} from '../canvas/container_geometry';
import {isLocked, readGroupLocks, writeGroupLocks, LockGroup, isGroupLocked} from '../canvas/element_lock';
import {editableToText} from '../canvas/editable_text';
import {NodeFormatToolbar} from './NodeFormatToolbar';
import {RelationMenu} from './RelationMenu';
import {CanvasConnections} from './CanvasConnections';
import {CanvasContainers} from './CanvasContainers';
import {CanvasToolbars} from './CanvasToolbars';
import {MenuOverlay} from './MenuOverlay';
import {TextEditMenu} from './TextEditMenu';
import {SvgLockBadge} from '../canvas/icons';
import {
    deletableTarget,
    initialInteraction,
    interactionReduce,
    isEditing,
    isSelected,
    Target,
} from '../canvas/interaction';
import {vdbg} from '../debug';

interface Props {
    state: EditorState;
    layout: LayoutMap;
    /** Active diagram profile; decides the default and allowed node shapes. */
    profile: string;
    /** Backend form config (shapes, line, bifurcation); preferred over built-ins. */
    formconfig?: FormConfig;
    /** Stored manual node sizes; nodes without one use a label-derived size. */
    sizes: SizeMap;
    /** The ways of relations that have been led around something. */
    routes?: RouteMap;
    /**
     * What has to be in sight while the map is only read, if that is more than the map itself:
     * a player keeps its picture still for a whole film.
     */
    scene?: Bounds | null;
    /** Who has touched what with the step that is shown, in a player. */
    attribution?: Attribution | null;
    /** Is given what others may ask of the canvas as long as there is one. */
    handle?: React.MutableRefObject<CanvasHandle | null>;
    disabled: boolean;
    /** An edit is on its way to the server. The canvas is disabled, but this is no map to be read only. */
    busy?: boolean;
    onNodeMoved: (stableid: string, point: Point) => void;
    /** Commit a manual resize (layout channel, like move). */
    onNodeResized?: (stableid: string, size: Size) => void;
    onDeleteNode?: (stableid: string) => void;
    onDeleteRelation?: (stableid: string) => void;
    onRenameNode?: (stableid: string, label: string) => void;
    onRenameRelation?: (stableid: string, label: string) => void;
    /** Notify the host when the selected element changes (for the format bar). */
    onSelectionChange?: (target: Target | null) => void;
    /** Persist a new full metadatajson for a node (from the dock). */
    onChangeStyle?: (stableid: string, metadatajson: string) => void;
    /** Duplicate a node (without its relations). */
    onDuplicateNode?: (stableid: string) => void;
    /** Create a relation by dragging from a connector dock to another node. */
    onCreateRelation?: (sourceid: string, targetid: string) => void;
    /** Set a relation's arrow direction (0 none, 1 forward, -1 reverse, 2 both). */
    onChangeDirection?: (stableid: string, direction: number) => void;
    /** Set a relation's type (e.g. 'support' | 'attack'); argument-style profiles. */
    onChangeRelationType?: (stableid: string, type: string) => void;
    t: (key: string) => string;
    /** True if a node is held by another collaborator (renders as locked). */
    isLockedByOther?: (targettype: string, stableid: string) => boolean;
    /** Take an editing lock on drag-start; resolves to whether we may drag. */
    beginEdit?: (targettype: string, stableid: string) => Promise<boolean>;
    /** Release the editing lock on drag-end. */
    endEdit?: (targettype: string, stableid: string) => Promise<void>;
    /** Undo/redo, re-arrange and export actions rendered as a top-left overlay. */
    onUndo?: () => void;
    onRedo?: () => void;
    canUndo?: boolean;
    canRedo?: boolean;
    /** Tidy up the map, or what is selected: the ids of nodes and containers. */
    onTidy?: (mode: 'gentle' | 'rebuild', selection: Set<string> | null) => void;
    /** True while an arrange is in flight; disables the button for feedback. */
    arrangeBusy?: boolean;
    /** Embedded mode: hide the graphic export control. */
    embedded?: boolean;
    onExportSvg?: () => void;
    onExportPng?: () => void;
    onExportPdf?: () => void;
    /** True while the "draw container" tool is active. */
    drawingContainer?: boolean;
    /** Create a container from a drawn box (geometry JSON). */
    onCreateContainer?: (geometryjson: string) => void;
    /** Delete a container by stable id. */
    onDeleteContainer?: (stableid: string) => void;
    /** Called when a draw gesture completes, so the host can exit draw mode. */
    onFinishDrawContainer?: () => void;
    /** Commit a container's new geometry (move/resize). */
    onUpdateContainer?: (stableid: string, geometryjson: string) => void;
    /** Persist a new style (metadatajson) for a container: shape, fill, text. */
    onUpdateContainerStyle?: (stableid: string, metadatajson: string) => void;
    /** Rename a container. */
    onRenameContainer?: (stableid: string, label: string) => void;
    /** Whether the viewer may author/manage the template (container drawing). */
    canManage?: boolean;
    /** Whether the viewer may use lock mode (teachers, or learners if enabled). */
    canLock?: boolean;
    /** Toggle container drawing mode (author tool, lives in the canvas toolbar). */
    onToggleDrawContainer?: () => void;
    /** Whether lock mode is armed (element docks then offer a lock toggle). */
    lockMode?: boolean;
    /** Toggle lock mode. */
    onToggleLockMode?: () => void;
    /** Persist a new metadata JSON (used by the dock's lock toggle). */
    onSetElementLock?: (kind: 'node' | 'relation' | 'container', stableid: string, metadatajson: string) => void;
}

/** Size of a corner resize handle, in canvas units. */
const HANDLE = 9;
/** Finger-friendly hit area around each corner handle (touch targets). */
const HANDLE_HIT = 26;
/** Tells the drawings on one page apart. */
let drawings = 0;

/** The fewest pixels that make a click a drag, so that a trembling hand moves nothing. */
const DRAG_START = 3;

/**
 * Render the SVG canvas.
 *
 * @param props Component props.
 * @returns The rendered canvas.
 */
export function CanvasView(props: Props): React.ReactElement {
    const {
        state, layout, profile, formconfig, sizes, disabled, onNodeMoved, onNodeResized,
        onDeleteNode, onDeleteRelation, onRenameNode, onRenameRelation, t,
        isLockedByOther, beginEdit, endEdit, onSelectionChange, onChangeStyle, onDuplicateNode,
        onCreateRelation, onChangeDirection, onChangeRelationType,
        onUndo, onRedo, canUndo, canRedo, onTidy, arrangeBusy,
        onExportSvg, onExportPng, onExportPdf,
    } = props;

    // Toggle a single lock group on an element and persist the new metadata via
    // the element-lock service call. Shared by nodes, relations and containers.
    const toggleLockGroup = (
        kind: 'node' | 'relation' | 'container',
        stableid: string,
        metadatajson: string | undefined,
        group: LockGroup
    ): void => {
        const current = readGroupLocks(metadatajson);
        const next = {...current, [group]: !current[group]};
        props.onSetElementLock?.(kind, stableid, writeGroupLocks(metadatajson, next));
    };
    const svgRef = useRef<SVGSVGElement>(null);
    // Manual double-click detection: pointer capture on nodes swallows native dblclick.
    const lastNodeClick = useRef<{id: string; t: number}>({id: '', t: 0});
    // The references inside a drawing go by id, and the browser takes the first element of that
    // name on the page: two maps side by side would share an arrowhead, and lose it as soon as
    // the first one is folded away.
    const [uid] = useState(() => { drawings += 1; return `vimipad-canvas-${drawings}`; });
    const wrapRef = useRef<HTMLDivElement>(null);
    const {expanded, fallback: fallbackFs, toggle: toggleFullview} = useFullview(wrapRef);

    const [dragId, setDragId] = useState<string | null>(null);
    const [dragPos, setDragPos] = useState<Point | null>(null);
    const [moved, setMoved] = useState(false);
    // Where a dragged node is held: from the pointer to its middle, and where the pointer was.
    const grip = useRef({x: 0, y: 0, clientX: 0, clientY: 0});
    const [resizeId, setResizeId] = useState<string | null>(null);
    const [resizeSize, setResizeSize] = useState<Size | null>(null);
    // Refs mirror the drag state so the async lock callback and the
    // lost-capture/cancel handlers read live values rather than a stale closure.
    const dragIdRef = useRef<string | null>(null);
    const movedRef = useRef(false);
    const resizeIdRef = useRef<string | null>(null);
    useEffect(() => { dragIdRef.current = dragId; }, [dragId]);
    useEffect(() => { movedRef.current = moved; }, [moved]);
    useEffect(() => { resizeIdRef.current = resizeId; }, [resizeId]);
    const [interaction, dispatchInteraction] = useReducer(interactionReduce, initialInteraction);
    const [editValue, setEditValue] = useState('');
    const [hoveredId, setHoveredId] = useState<string | null>(null);
    // Live mirror of the edit value, kept in sync synchronously (never via a
    // post-render effect) so the callback ref below always seeds the editor with
    // THIS element's text, not the previously edited one.
    const editValueRef = useRef('');
    const setEditRef = useCallback((el: HTMLDivElement | null) => {
        if (!el) {
            return;
        }
        el.textContent = editValueRef.current;
        const focusEnd = (): void => {
            el.focus();
            const range = document.createRange();
            range.selectNodeContents(el);
            range.collapse(false);
            const sel = window.getSelection();
            sel?.removeAllRanges();
            sel?.addRange(range);
            vdbg('node-editor focus-applied');
        };
        focusEnd();
        // Re-grab focus on the next frame in case a default action stole it.
        requestAnimationFrame(focusEnd);
    }, []);
    // Dragging a new connection out of a node's connector dock.
    const [connectFrom, setConnectFrom] = useState<string | null>(null);
    const [connectTo, setConnectTo] = useState<Point | null>(null);

    // Several elements at once, for tidying up a part of the map. They are added by a click with
    // Shift or Ctrl, by drawing a frame around them, or one by one while the tool is on.
    const [marked, setMarked] = useState<ReadonlySet<string>>(new Set());
    const [selecting, setSelecting] = useState(false);
    const [lasso, setLasso] = useState<{start: Point; box: ContainerBox} | null>(null);
    const selection = useMemo(() => {
        const known = new Set([...state.nodes, ...state.containers ?? []].map(el => el.stableid));
        const one = interaction.selected && interaction.selected.kind !== 'relation' ? [interaction.selected.id] : [];
        return new Set([...(marked.size > 0 ? marked : one)].filter(id => known.has(id)));
    }, [marked, interaction.selected, state.nodes, state.containers]);
    const mark = useCallback((stableid: string) => setMarked(before => {
        const next = new Set(before.size > 0 || interaction.selected === null || interaction.selected.kind === 'relation'
            ? before : [interaction.selected.id]);
        if (!next.delete(stableid)) {
            next.add(stableid);
        }
        return next;
    }), [interaction.selected]);
    /** Whether a click adds to the selection rather than beginning a new one. */
    const adds = useCallback((event: React.PointerEvent): boolean =>
        !disabled && onTidy !== undefined && (selecting || event.shiftKey || event.ctrlKey || event.metaKey),
    [disabled, onTidy, selecting]);

    // Surface the current selection so the host can show a format bar for it.
    useEffect(() => {
        if (onSelectionChange) {
            onSelectionChange(interaction.selected);
        }
    }, [interaction.selected, onSelectionChange]);

    const lockedByOther = useCallback((stableid: string): boolean =>
        isLockedByOther ? isLockedByOther('node', stableid) : false, [isLockedByOther]);

    // Whether template locks are enforced against the current user right now.
    // A non-manager is always bound; a manager is bound only while the lock-mode
    // preview toggle is on. This mirrors the server's bypass rule exactly, so
    // the UI never lets a user start an edit the server would then reject.
    const enforcementActive = props.canManage !== true || props.lockMode === true;

    // Per-stableid metadata lookups for nodes and containers, so the drag/resize
    // handlers can consult an element's lock groups in O(1).
    const nodeMetaById = useMemo(() => {
        const map = new Map<string, string | undefined>();
        for (const node of state.nodes) {
            map.set(node.stableid, node.metadatajson);
        }
        return map;
    }, [state.nodes]);
    const containerMetaById = useMemo(() => {
        const map = new Map<string, string | undefined>();
        for (const container of state.containers ?? []) {
            map.set(container.stableid, container.metadatajson);
        }
        return map;
    }, [state.containers]);

    // Whether a node's move group is locked *for the current user* — i.e. the
    // move lock is set and enforcement is active. Move-locked nodes must not be
    // draggable or resizable (their position/size live on the layout channel,
    // which the server also pins, so this is the matching client affordance).
    const nodeMoveLockedForMe = useCallback((stableid: string): boolean =>
        enforcementActive && isGroupLocked(nodeMetaById.get(stableid), 'move'),
        [enforcementActive, nodeMetaById]);
    const containerMoveLockedForMe = useCallback((stableid: string): boolean =>
        enforcementActive && isGroupLocked(containerMetaById.get(stableid), 'move'),
        [enforcementActive, containerMetaById]);

    // The map as it is drawn at this moment, with what is being dragged where it is.
    const shown = useMemo(() => placeMap({
        nodes: state.nodes, relations: state.relations, containers: state.containers, profile, formconfig,
        positions: dragId !== null && dragPos ? {...layout, [dragId]: dragPos} : layout,
        sizes: resizeId !== null && resizeSize ? {...sizes, [resizeId]: resizeSize} : sizes,
        routes: props.routes,
    }), [state.nodes, state.relations, state.containers, profile, formconfig, layout, sizes, props.routes,
        dragId, dragPos, resizeId, resizeSize]);
    const {positionOf, sizeOf, shapeOfNode} = shown.geometry;
    const {fishbone} = shown;

    // First node whose box contains the given canvas point, if any.
    const nodeAt = useCallback((point: Point): string | null => {
        for (const node of state.nodes) {
            const p = positionOf(node.stableid);
            const s = sizeOf(node.stableid, node.label);
            if (Math.abs(point.x - p.x) <= s.w / 2 && Math.abs(point.y - p.y) <= s.h / 2) {
                return node.stableid;
            }
        }
        return null;
    }, [state.nodes, positionOf, sizeOf]);

    // Read-only views show the whole map as soon as they have it: its places come from the saved
    // layout and can be anywhere.
    const {scene} = props;
    const sceneRef = useRef(scene);
    sceneRef.current = scene;
    const abortRef = useRef<() => void>(() => undefined);
    const viewport = useViewport({
        svgRef, wrapRef,
        bounds: () => sceneRef.current ?? drawnBounds(shown),
        follow: disabled && !props.busy ? (scene ? `${scene.x} ${scene.y} ${scene.w} ${scene.h}` : shown) : undefined,
        onInterrupt: () => abortRef.current(),
    });
    const {view, toWorld: toSvgPoint, dragTo, dragEnd, visible, reveal} = viewport;
    const {handle} = props;
    useEffect(() => {
        if (!handle) {
            return undefined;
        }
        handle.current = {visible, reveal};
        return () => { handle.current = null; };
    }, [handle, visible, reveal]);

    // Container drawing (isolated from the node/connect pointer state machine:
    // a dedicated overlay captures these events only while the tool is active).
    const [drawStart, setDrawStart] = useState<Point | null>(null);
    const [drawBox, setDrawBox] = useState<ContainerBox | null>(null);

    const onDrawDown = useCallback((event: React.PointerEvent) => {
        if (!props.drawingContainer) {
            return;
        }
        event.stopPropagation();
        (event.target as Element).setPointerCapture?.(event.pointerId);
        const p = toSvgPoint(event.clientX, event.clientY);
        setDrawStart(p);
        setDrawBox({x: p.x, y: p.y, w: 0, h: 0});
    }, [props.drawingContainer, toSvgPoint]);

    const onDrawMove = useCallback((event: React.PointerEvent) => {
        if (!props.drawingContainer || !drawStart) {
            return;
        }
        event.stopPropagation();
        dragTo({x: event.clientX, y: event.clientY},
            at => setDrawBox(boxFromDrag(drawStart, toSvgPoint(at.x, at.y))));
    }, [props.drawingContainer, drawStart, toSvgPoint, dragTo]);

    const onDrawUp = useCallback((event: React.PointerEvent) => {
        if (!props.drawingContainer || !drawStart) {
            return;
        }
        event.stopPropagation();
        const box = drawBox;
        dragEnd();
        setDrawStart(null);
        setDrawBox(null);
        if (box && isDrawable(box) && props.onCreateContainer) {
            props.onCreateContainer(serializeGeometry(box));
        }
        props.onFinishDrawContainer?.();
    }, [props.drawingContainer, drawStart, drawBox, dragEnd, props.onCreateContainer, props.onFinishDrawContainer]);

    // Container move/resize via title-bar and corner-handle drags (pointer
    // capture keeps this out of the node/connect pointer state machine).
    const [containerDrag, setContainerDrag] = useState<
        {mode: 'move' | 'resize'; stableid: string; start: Point; startBox: ContainerBox; corner?: BoxCorner} | null
    >(null);
    const [containerPreview, setContainerPreview] = useState<ContainerBox | null>(null);
    const [renamingContainer, setRenamingContainer] = useState<string | null>(null);
    const [containerName, setContainerName] = useState('');

    const beginContainerDrag = useCallback((
        event: React.PointerEvent, mode: 'move' | 'resize', stableid: string, box: ContainerBox,
        corner?: BoxCorner
    ) => {
        if (disabled || containerMoveLockedForMe(stableid)) {
            return;
        }
        event.stopPropagation();
        (event.target as Element).setPointerCapture?.(event.pointerId);
        setContainerDrag({
            mode, stableid, start: toSvgPoint(event.clientX, event.clientY), startBox: box, corner,
        });
        setContainerPreview(box);
    }, [disabled, containerMoveLockedForMe, toSvgPoint]);

    const onContainerDragMove = useCallback((event: React.PointerEvent) => {
        if (!containerDrag) {
            return;
        }
        event.stopPropagation();
        dragTo({x: event.clientX, y: event.clientY}, at => {
            const p = toSvgPoint(at.x, at.y);
            const dx = p.x - containerDrag.start.x;
            const dy = p.y - containerDrag.start.y;
            setContainerPreview(containerDrag.mode === 'move'
                ? moveBox(containerDrag.startBox, dx, dy)
                : resizeBoxCorner(containerDrag.startBox, containerDrag.corner ?? 'se', dx, dy));
        });
    }, [containerDrag, toSvgPoint, dragTo]);

    const onContainerDragUp = useCallback((event: React.PointerEvent) => {
        if (!containerDrag) {
            return;
        }
        event.stopPropagation();
        const box = containerPreview;
        const start = containerDrag.startBox;
        const dragged = containerDrag.stableid;
        dragEnd();
        setContainerDrag(null);
        setContainerPreview(null);
        // A click that only selects is a drag of no distance. Saving it would raise the
        // revision, the next edit would be refused as outdated, and the reload would
        // drop the selection.
        const changed = !!box && (
            Math.abs(box.x - start.x) > 0.5 || Math.abs(box.y - start.y) > 0.5
            || Math.abs(box.w - start.w) > 0.5 || Math.abs(box.h - start.h) > 0.5
        );
        if (box && changed && props.onUpdateContainer) {
            props.onUpdateContainer(dragged, serializeGeometry(box));
        }
    }, [containerDrag, containerPreview, props.onUpdateContainer, dragEnd]);

    const startRenameContainer = useCallback((stableid: string, current: string) => {
        if (disabled) {
            return;
        }
        setContainerName(current);
        setRenamingContainer(stableid);
    }, [disabled]);

    const commitRenameContainer = useCallback((stableid: string) => {
        setRenamingContainer(null);
        props.onRenameContainer?.(stableid, containerName.trim());
    }, [containerName, props.onRenameContainer]);

    const onNodePointerDown = useCallback(async (event: React.PointerEvent, stableid: string, label: string) => {
        if (event.button > 0) {
            return;
        }
        if (adds(event)) {
            event.stopPropagation();
            event.preventDefault();
            mark(stableid);
            return;
        }
        setMarked(new Set());
        // Manual double-click: two quick clicks on the same node open the text editor.
        const now = Date.now();
        const prev = lastNodeClick.current;
        const isDouble = prev.id === stableid && now - prev.t < 350;
        lastNodeClick.current = {id: stableid, t: now};
        vdbg('node-pointerdown', stableid, 'isDouble=' + isDouble, 'dt=' + (now - prev.t));
        if (isDouble && !disabled) {
            lastNodeClick.current = {id: '', t: 0};
            event.stopPropagation();
            // Stop the browser's default focus action (it would focus the SVG and
            // blur our editor a few ms after it mounts — the diagnosed race).
            event.preventDefault();
            vdbg('node-startEditing', stableid);
            setDragId(null);
            setDragPos(null);
            setMoved(false);
            editValueRef.current = label;
            setEditValue(label);
            dispatchInteraction({kind: 'startEditing', target: {kind: 'node', id: stableid}});
            return;
        }
        // A click always selects the node (and reveals its affordances).
        dispatchInteraction({kind: 'select', target: {kind: 'node', id: stableid}});
        if (disabled || lockedByOther(stableid) || nodeMoveLockedForMe(stableid)) {
            return;
        }
        // Capture the pointer and start the drag before any await. If the pointer were
        // released while the lock is still being fetched, onPointerUp would find no drag
        // to end, and the node would follow the next bare pointermove. The lock is
        // fetched in the background; if it is refused, the drag is cancelled.
        event.preventDefault();
        (event.target as Element).setPointerCapture(event.pointerId);
        setDragId(stableid);
        const at = positionOf(stableid);
        const held = toSvgPoint(event.clientX, event.clientY);
        // The node stays where it has been taken hold of. It does not jump to the pointer.
        grip.current = {x: at.x - held.x, y: at.y - held.y, clientX: event.clientX, clientY: event.clientY};
        setDragPos(at);
        setMoved(false);
        if (beginEdit) {
            const dragToken = stableid;
            void beginEdit('node', stableid).then(granted => {
                if (!granted) {
                    // Lock refused: drop the drag if it is still the same one and
                    // has not become an actual move.
                    setDragId(cur => (cur === dragToken && !movedRef.current ? null : cur));
                }
            });
        }
    }, [disabled, adds, mark, lockedByOther, nodeMoveLockedForMe, beginEdit, positionOf, toSvgPoint]);

    const onHandlePointerDown = useCallback(async (
        event: React.PointerEvent, stableid: string, label: string
    ) => {
        event.stopPropagation();
        if (disabled || lockedByOther(stableid) || nodeMoveLockedForMe(stableid) || !onNodeResized) {
            return;
        }
        // Arm the resize synchronously (same reasoning as onNodePointerDown): the
        // lock is acquired in the background, never before capture/arming.
        event.preventDefault();
        (event.target as Element).setPointerCapture(event.pointerId);
        setResizeId(stableid);
        setResizeSize(sizeOf(stableid, label));
        if (beginEdit) {
            const token = stableid;
            void beginEdit('node', stableid).then(granted => {
                if (!granted) {
                    setResizeId(cur => (cur === token ? null : cur));
                }
            });
        }
    }, [disabled, lockedByOther, nodeMoveLockedForMe, onNodeResized, beginEdit, sizeOf]);

    const onPointerMove = useCallback((event: React.PointerEvent) => {
        if (viewport.onPointerMove(event)) {
            return;
        }
        const client = {x: event.clientX, y: event.clientY};
        if (lasso !== null) {
            dragTo(client, at => setLasso({...lasso, box: boxFromDrag(lasso.start, toSvgPoint(at.x, at.y))}));
            return;
        }
        if (connectFrom !== null) {
            dragTo(client, at => setConnectTo(toSvgPoint(at.x, at.y)));
            return;
        }
        if (resizeId !== null) {
            // Centre-anchored resize: the box grows symmetrically about its
            // position, so a drag from any corner behaves the same.
            const centre = positionOf(resizeId);
            dragTo(client, at => {
                const p = toSvgPoint(at.x, at.y);
                setResizeSize(clampSize(2 * Math.abs(p.x - centre.x), 2 * Math.abs(p.y - centre.y)));
            });
            return;
        }
        if (dragId === null) {
            return;
        }
        const {current: held} = grip;
        if (!movedRef.current && Math.hypot(client.x - held.clientX, client.y - held.clientY) < DRAG_START) {
            return;
        }
        movedRef.current = true;
        setMoved(true);
        dragTo(client, at => {
            const p = toSvgPoint(at.x, at.y);
            setDragPos(withinReach({x: Math.round(p.x + held.x), y: Math.round(p.y + held.y)}));
        });
    }, [viewport, lasso, connectFrom, resizeId, dragId, positionOf, toSvgPoint, dragTo]);

    const onPointerUp = useCallback((event: React.PointerEvent) => {
        dragEnd();
        if (viewport.onPointerUp(event)) {
            return;
        }
        if (connectFrom !== null) {
            const target = connectTo ? nodeAt(connectTo) : null;
            if (target && target !== connectFrom && onCreateRelation) {
                onCreateRelation(connectFrom, target);
            }
            setConnectFrom(null);
            setConnectTo(null);
            return;
        }
        if (resizeId !== null) {
            if (resizeSize && onNodeResized) {
                onNodeResized(resizeId, resizeSize);
            }
            if (endEdit) {
                void endEdit('node', resizeId);
            }
            setResizeId(null);
            setResizeSize(null);
            return;
        }
        if (dragId !== null && dragPos && moved) {
            onNodeMoved(dragId, dragPos);
        }
        if (dragId !== null && endEdit) {
            void endEdit('node', dragId);
        }
        setDragId(null);
        setDragPos(null);
        setMoved(false);
    }, [viewport, dragEnd, connectFrom, connectTo, nodeAt, onCreateRelation,
        resizeId, resizeSize, onNodeResized, dragId, dragPos, moved, onNodeMoved, endEdit]);

    // Safety net: if the pointer capture is lost or the gesture is cancelled
    // (pointercancel, e.g. a context menu or an interrupted touch), a drag that
    // was armed but never received its pointerup would otherwise stay latched and
    // the node would follow the bare cursor. Clear it and release any lock.
    const abortDrag = useCallback(() => {
        dragEnd();
        setConnectFrom(null);
        setConnectTo(null);
        setContainerDrag(null);
        setContainerPreview(null);
        setDrawStart(null);
        setDrawBox(null);
        setLasso(null);
        if (dragIdRef.current !== null) {
            if (endEdit) {
                void endEdit('node', dragIdRef.current);
            }
            setDragId(null);
            setDragPos(null);
            setMoved(false);
        }
        if (resizeIdRef.current !== null) {
            if (endEdit) {
                void endEdit('node', resizeIdRef.current);
            }
            setResizeId(null);
            setResizeSize(null);
        }
    }, [endEdit, dragEnd]);
    abortRef.current = abortDrag;

    // Begin dragging a new connection out of a node's connector dock.
    const startConnect = useCallback((event: React.PointerEvent, stableid: string) => {
        event.stopPropagation();
        if (disabled || lockedByOther(stableid) || !onCreateRelation) {
            return;
        }
        event.preventDefault();
        (event.target as Element).setPointerCapture(event.pointerId);
        setConnectFrom(stableid);
        setConnectTo(toSvgPoint(event.clientX, event.clientY));
    }, [disabled, lockedByOther, onCreateRelation, toSvgPoint]);

    // Pointer-down on free space: clear the selection and move the picture.
    const onBackgroundPointerDown = (event: React.PointerEvent): void => {
        if (adds(event)) {
            const start = toSvgPoint(event.clientX, event.clientY);
            svgRef.current?.setPointerCapture?.(event.pointerId);
            setLasso({start, box: {...start, w: 0, h: 0}});
            return;
        }
        dispatchInteraction({kind: 'clear'});
        setMarked(new Set());
        viewport.startPan(event);
    };

    /** Add what lies completely in the frame that has been drawn. */
    const endLasso = (): void => {
        if (!lasso) {
            return;
        }
        const {box} = lasso;
        const inside = (x: number, y: number, w: number, h: number): boolean =>
            x >= box.x && y >= box.y && x + w <= box.x + box.w && y + h <= box.y + box.h;
        const found = state.nodes.filter(node => {
            const at = positionOf(node.stableid);
            const {w, h} = sizeOf(node.stableid, node.label);
            return inside(at.x - w / 2, at.y - h / 2, w, h);
        }).map(node => node.stableid);
        const boxes = (state.containers ?? []).filter(container => {
            const own = parseGeometry(container.geometryjson);
            return own !== null && inside(own.x, own.y, own.w, own.h);
        }).map(container => container.stableid);
        setMarked(new Set([...selection, ...found, ...boxes]));
        setLasso(null);
    };

    // Begin inline editing of a node's label (double-click on its text).
    const startNodeEdit = useCallback((stableid: string, label: string) => {
        if (disabled || lockedByOther(stableid)) {
            return;
        }
        editValueRef.current = label;
        setEditValue(label);
        dispatchInteraction({kind: 'startEditing', target: {kind: 'node', id: stableid}});
    }, [disabled, lockedByOther]);

    // Begin inline editing of a relation's label (double-click / text button).
    const startRelationEdit = useCallback((stableid: string, label: string) => {
        if (disabled) {
            return;
        }
        editValueRef.current = label;
        setEditValue(label);
        dispatchInteraction({kind: 'startEditing', target: {kind: 'relation', id: stableid}});
    }, [disabled]);

    // Commit the current inline edit to the parent.
    const commitEdit = useCallback(() => {
        const target = interaction.editing;
        vdbg('commitEdit', target, JSON.stringify(editValue));
        if (target) {
            if (target.kind === 'node' && onRenameNode) {
                onRenameNode(target.id, editValue);
            } else if (target.kind === 'relation' && onRenameRelation) {
                onRenameRelation(target.id, editValue);
            }
        }
        dispatchInteraction({kind: 'stopEditing'});
    }, [interaction.editing, editValue, onRenameNode, onRenameRelation]);

    // Commit the inline editor when the user clicks outside it (safety zone: the
    // field itself and the dock are excluded). Replaces onBlur, which was racing
    // with the browser focusing the SVG on click and closing the editor instantly.
    useEffect(() => {
        if (!interaction.editing) {
            return undefined;
        }
        vdbg('editing-active', interaction.editing);
        const onDocDown = (event: PointerEvent): void => {
            const el = event.target as Element | null;
            if (el && el.closest && el.closest(
                '.vimipad-canvas-edit, .vimipad-canvas-relation-edit, .vimipad-node-dock, .vimipad-text-menu'
            )) {
                return;
            }
            vdbg('outside-pointerdown -> commit');
            commitEdit();
        };
        document.addEventListener('pointerdown', onDocDown, true);
        return () => document.removeEventListener('pointerdown', onDocDown, true);
    }, [interaction.editing, commitEdit]);

    // Canvas-level keyboard: ESC clears, Del removes the selected element.
    const onKeyDown = useCallback((event: React.KeyboardEvent) => {
        if (interaction.editing) {
            return;
        }
        if (viewport.onKeyDown(event)) {
            return;
        }
        if (event.key === 'Escape') {
            dispatchInteraction({kind: 'clear'});
            setMarked(new Set());
            return;
        }
        if (event.key.toLowerCase() === 'a' && (event.ctrlKey || event.metaKey) && !disabled) {
            event.preventDefault();
            setMarked(new Set([...state.nodes, ...state.containers ?? []].map(el => el.stableid)));
            return;
        }
        if (event.key === 'Delete' || event.key === 'Backspace') {
            const target = deletableTarget(interaction);
            if (!target || disabled) {
                return;
            }
            event.preventDefault();
            if (target.kind === 'node' && onDeleteNode) {
                onDeleteNode(target.id);
            } else if (target.kind === 'relation' && onDeleteRelation) {
                onDeleteRelation(target.id);
            }
            dispatchInteraction({kind: 'clear'});
        }
    }, [viewport, interaction, disabled, onDeleteNode, onDeleteRelation, state.nodes, state.containers]);

    // Text keys while editing: Enter commits, Shift+Enter inserts a newline.
    const onEditKeyDown = useCallback((event: React.KeyboardEvent<HTMLElement>) => {
        event.stopPropagation();
        // Enter now inserts a newline (multi-line labels); commit is via the
        // green confirm button or a click outside. Escape cancels without saving.
        if (event.key === 'Escape') {
            event.preventDefault();
            vdbg('edit-escape-cancel');
            dispatchInteraction({kind: 'clear'});
        }
    }, []);

    // Escape while something is dragged takes it back to where it was, without a word to the server.
    const dragging = dragId !== null || resizeId !== null || containerDrag !== null || drawStart !== null
        || connectFrom !== null || lasso !== null;
    useEffect(() => {
        if (!dragging) {
            return undefined;
        }
        const onKey = (event: KeyboardEvent): void => {
            if (event.key === 'Escape') {
                abortDrag();
            }
        };
        document.addEventListener('keydown', onKey, true);
        return () => document.removeEventListener('keydown', onKey, true);
    }, [dragging, abortDrag]);

    const selectRelation = useCallback((event: React.PointerEvent, stableid: string) => {
        event.stopPropagation();
        setMarked(new Set());
        dispatchInteraction({kind: 'select', target: {kind: 'relation', id: stableid}});
    }, []);

    const selColor = 'var(--vimipad-selected, #2563eb)';
    // The ground is wherever one looks, with plenty to spare for a frame of other proportions.
    const ground = {x: view.x - 3 * view.w, y: view.y - 3 * view.h, width: 7 * view.w, height: 7 * view.h};

    return (
        <div
            ref={wrapRef}
            className={`vimipad-canvas-wrap${fallbackFs ? ' vimipad-canvas-wrap--expanded' : ''}`}
        >
            <CanvasToolbars
                disabled={disabled}
                readonly={disabled && !props.busy}
                t={t}
                onUndo={onUndo}
                onRedo={onRedo}
                canUndo={canUndo}
                canRedo={canRedo}
                onTidy={onTidy ? (mode, reach) => onTidy(mode, reach === 'all' ? null : selection) : undefined}
                tidyRules={formconfig?.layout?.tidy !== undefined}
                selected={selection.size}
                selecting={selecting}
                onToggleSelecting={() => setSelecting(on => !on)}
                arrangeBusy={arrangeBusy}
                onToggleDrawContainer={props.canManage ? props.onToggleDrawContainer : undefined}
                drawingContainer={props.drawingContainer}
                embedded={props.embedded}
                onExportSvg={onExportSvg}
                onExportPng={onExportPng}
                onExportPdf={onExportPdf}
                onToggleLockMode={props.canLock ? props.onToggleLockMode : undefined}
                lockMode={props.lockMode}
                onFit={viewport.fit}
                onRegular={viewport.regular}
                expanded={expanded}
                onToggleFullview={toggleFullview}
            />
            <svg
                ref={svgRef}
                className={`vimipad-canvas border rounded${viewport.panning ? ' vimipad-canvas--panning' : ''}`}
            viewBox={`${view.x} ${view.y} ${view.w} ${view.h}`}
            width="100%"
            role="img"
            tabIndex={0}
            style={{touchAction: 'none'}}
            aria-labelledby={`${uid}-title`}
            aria-describedby={`${uid}-desc`}
            onPointerDownCapture={viewport.onPointerDownCapture}
            onPointerMove={onPointerMove}
            onPointerUp={event => { endLasso(); onPointerUp(event); }}
            onPointerCancel={abortDrag}
            onLostPointerCapture={abortDrag}
            onKeyDown={onKeyDown}
        >
            <title id={`${uid}-title`}>{t('editor:canvasaria')}</title>
            <desc id={`${uid}-desc`}>{`${t('editor:canvashint')} ${t('editor:navigationhint')}`}</desc>
            <defs>
                <marker
                    id={`${uid}-arrow`}
                    viewBox="0 0 10 10"
                    refX="9"
                    refY="5"
                    markerWidth="7"
                    markerHeight="7"
                    orient="auto-start-reverse"
                >
                    <path d="M 0 0 L 10 5 L 0 10 z" fill="currentColor" />
                </marker>
            </defs>

            {/* Background: pan/pinch surface; a tap also clears the selection. */}
            <rect
                className="vimipad-canvas-ground"
                {...ground}
                fill="transparent"
                style={{touchAction: 'none', cursor: 'grab'}}
                onPointerDown={onBackgroundPointerDown}
            />

            {/* Container layer (behind the graph): author/teacher background boxes. */}
            <CanvasContainers
                state={state}
                interaction={interaction}
                marked={marked}
                disabled={disabled}
                preview={containerDrag && containerPreview
                    ? {stableid: containerDrag.stableid, box: containerPreview} : null}
                renaming={renamingContainer}
                name={containerName}
                onName={setContainerName}
                onCommitName={commitRenameContainer}
                onCancelName={() => setRenamingContainer(null)}
                onStartRename={startRenameContainer}
                onSelect={(event, stableid) => {
                    if (adds(event)) {
                        mark(stableid);
                        return false;
                    }
                    setMarked(new Set());
                    dispatchInteraction({kind: 'select', target: {kind: 'container', id: stableid}});
                    return true;
                }}
                onDragStart={beginContainerDrag}
                onDragMove={onContainerDragMove}
                onDragEnd={onContainerDragUp}
                resizable={props.onUpdateContainer !== undefined}
            />

            {/* The shared Ishikawa backbone, drawn once. Drawing it per category
              * relation would overpaint the same segment and give several
              * relations the same selection target. */}
            {fishbone && (
                <line
                    className="vimipad-fishbone-spine"
                    x1={fishbone.spine.from.x}
                    y1={fishbone.spine.from.y}
                    x2={fishbone.spine.to.x}
                    y2={fishbone.spine.to.y}
                    stroke="var(--vimipad-relation-stroke, #475569)"
                    strokeWidth={3}
                    strokeLinecap="round"
                    pointerEvents="none"
                />
            )}

            {/* Layers 1 and 2 (bottom and middle): connectors, their labels and the editor of a label. */}
            <CanvasConnections
                state={state}
                interaction={interaction}
                geometry={shown.geometry}
                line={shown.line}
                tree={shown.tree}
                arrow={`${uid}-arrow`}
                editValue={editValue}
                onEditValue={setEditValue}
                onEditKeyDown={onEditKeyDown}
                onSelect={selectRelation}
                onEdit={startRelationEdit}
            />

            {/* Layer 3 (top of the graph, below the menu overlay): nodes. */}
            {state.nodes.map(node => {
                const pos = positionOf(node.stableid);
                const editing = isEditing(interaction, 'node', node.stableid);
                // While editing, size from the live text so the box grows as lines are added.
                const sizingLabel = editing ? editValue : node.label;
                const {w, h} = sizeOf(node.stableid, sizingLabel);
                const otherLock = lockedByOther(node.stableid);
                const chosen = marked.has(node.stableid);
                const selected = chosen || (marked.size === 0 && isSelected(interaction, 'node', node.stableid));
                const style = parseNodeStyle(node.metadatajson);
                const shape = shapeOfNode(node);
                const fill = otherLock
                    ? 'var(--vimipad-node-locked-fill, #f3f4f6)'
                    : (style.fill ?? 'var(--vimipad-node-fill, #eef2ff)');
                const hovered = hoveredId === node.stableid;
                // Hover/selection reveals the quick affordances (resize corners, connector docks).
                const affordances = (selected || hovered) && !disabled && !otherLock && !editing && marked.size === 0;
                const canResize = !!onNodeResized && affordances;
                return (
                    <g
                        key={node.stableid}
                        data-vimipad-id={node.stableid}
                        className={`vimipad-canvas-node${otherLock ? ' vimipad-canvas-node-locked' : ''}`
                            + `${selected ? ' vimipad-canvas-node-selected' : ''}`}
                        transform={`translate(${pos.x}, ${pos.y})`}
                        onPointerDown={e => onNodePointerDown(e, node.stableid, node.label)}
                        onPointerEnter={() => setHoveredId(node.stableid)}
                        onPointerLeave={() => setHoveredId(cur => (cur === node.stableid ? null : cur))}
                        style={{cursor: viewport.panning ? 'grab' : disabled || otherLock ? 'not-allowed' : 'move'}}
                        aria-disabled={otherLock}
                    >
                        {shapeElement(shape, w, h, {
                            fill,
                            stroke: selected ? selColor : 'currentColor',
                            strokeWidth: selected ? 2.5 : 1,
                            strokeDasharray: otherLock ? '4 2' : undefined,
                        })}
                        {/* Marching-ants move affordance for the selected node. */}
                        {selected && !otherLock && shapeElement(shape, w + 6, h + 6, {
                            className: 'vimipad-canvas-seloutline',
                            fill: 'none',
                            stroke: selColor,
                            strokeWidth: 1.5,
                            strokeDasharray: '6 4',
                        })}
                        {/* The template-lock badge is drawn in a dedicated
                            overlay layer above all elements (top-right, outside),
                            not here inside the node. */}
                        {editing ? (
                            <foreignObject key={`edit-${node.stableid}`} x={-w / 2} y={-h / 2} width={w} height={h}>
                                {/*
                                  * The centring wrapper carries the flex layout; the editable
                                  * element itself must stay a block. As a flex container it
                                  * would turn each line block the browser inserts on Enter
                                  * into a flex item, laying the lines out side by side as
                                  * columns instead of stacking them.
                                  */}
                                <div style={labelBox(style.text)}>
                                    <div
                                        ref={setEditRef}
                                        className="vimipad-canvas-edit"
                                        contentEditable
                                        suppressContentEditableWarning
                                        onInput={e => {
                                            const text = editableToText(e.currentTarget);
                                            editValueRef.current = text;
                                            setEditValue(text);
                                        }}
                                        onKeyDown={onEditKeyDown}
                                        onFocus={() => vdbg('node-editor focus', node.stableid)}
                                        onBlur={() => vdbg('node-editor blur', node.stableid)}
                                        onPointerDown={e => e.stopPropagation()}
                                        style={{
                                            display: 'block',
                                            width: '100%',
                                            textAlign: 'center',
                                            whiteSpace: 'pre-wrap',
                                            overflowWrap: 'anywhere',
                                            wordBreak: 'break-word',
                                            background: style.text?.background ?? 'transparent',
                                            outline: 'none',
                                            cursor: 'text',
                                        }}
                                    />
                                </div>
                            </foreignObject>
                        ) : (
                            <foreignObject
                                key={`label-${node.stableid}`}
                                x={-w / 2}
                                y={-h / 2}
                                width={w}
                                height={h}
                                style={{pointerEvents: 'none'}}
                            >
                                <div style={labelBox(style.text)}>
                                    <span
                                        style={style.text?.background
                                            ? {background: style.text.background, padding: '0 3px', borderRadius: 3}
                                            : undefined}
                                    >{node.label}</span>
                                </div>
                            </foreignObject>
                        )}
                        {/* Four corner resize handles when the node is selected. */}
                        {canResize && ([
                            {x: -w / 2, y: -h / 2, cursor: 'nwse-resize'},
                            {x: w / 2, y: -h / 2, cursor: 'nesw-resize'},
                            {x: -w / 2, y: h / 2, cursor: 'nesw-resize'},
                            {x: w / 2, y: h / 2, cursor: 'nwse-resize'},
                        ].map((c, i) => (
                            <g key={i}>
                                {/* Enlarged transparent hit target for finger use. */}
                                <rect
                                    x={c.x - HANDLE_HIT / 2}
                                    y={c.y - HANDLE_HIT / 2}
                                    width={HANDLE_HIT}
                                    height={HANDLE_HIT}
                                    fill="transparent"
                                    style={{cursor: c.cursor}}
                                    onPointerDown={e => onHandlePointerDown(e, node.stableid, node.label)}
                                />
                                <rect
                                    className="vimipad-canvas-handle"
                                    x={c.x - HANDLE / 2}
                                    y={c.y - HANDLE / 2}
                                    width={HANDLE}
                                    height={HANDLE}
                                    fill={selColor}
                                    style={{pointerEvents: 'none'}}
                                />
                            </g>
                        )))}
                        {/* Connector docks at the four edge midpoints: drag one to another node. */}
                        {affordances && onCreateRelation && [
                            {x: 0, y: -h / 2},
                            {x: w / 2, y: 0},
                            {x: 0, y: h / 2},
                            {x: -w / 2, y: 0},
                        ].map((c, i) => (
                            <circle
                                key={`conn${i}`}
                                className="vimipad-canvas-connector"
                                cx={c.x}
                                cy={c.y}
                                r={7}
                                fill={selColor}
                                stroke="var(--vimipad-connector-ring, #ffffff)"
                                strokeWidth={1.5}
                                style={{cursor: 'crosshair'}}
                                onPointerDown={e => startConnect(e, node.stableid)}
                            />
                        ))}
                        {otherLock && (
                            <text
                                textAnchor="middle"
                                y={h / 2 + 14}
                                className="vimipad-canvas-lockhint"
                                fill="var(--vimipad-lock-hint, #6b7280)"
                            >
                                {t('editor:beingedited')}
                            </text>
                        )}
                    </g>
                );
            })}

            {connectFrom !== null && connectTo && (
                <line
                    className="vimipad-canvas-connectline"
                    x1={positionOf(connectFrom).x}
                    y1={positionOf(connectFrom).y}
                    x2={connectTo.x}
                    y2={connectTo.y}
                    stroke={selColor}
                    strokeWidth={2}
                    strokeDasharray="6 4"
                    markerEnd={`url(#${uid}-arrow)`}
                    style={{pointerEvents: 'none'}}
                />
            )}

            {/* Layer 3b (above all graph elements, below the menu overlay):
                template-lock badges. A grey padlock with a white outline is drawn
                just outside the top-right corner of every locked node, container
                and relation, so it sits on top of the elements and their text but
                under the menu overlay (Layer 4). */}
            <g className="vimipad-lock-badges" pointerEvents="none" aria-hidden="true">
                {(state.containers ?? []).map(container => {
                    if (!isLocked(container.metadatajson)) {
                        return null;
                    }
                    const box = (containerDrag?.stableid === container.stableid && containerPreview)
                        ? containerPreview
                        : parseGeometry(container.geometryjson);
                    if (!box) {
                        return null;
                    }
                    return (
                        <SvgLockBadge key={`lockbadge-c-${container.stableid}`} x={box.x + box.w - 2} y={box.y + 2} />
                    );
                })}
                {state.relations.map(rel => {
                    if (!isLocked(rel.metadatajson)) {
                        return null;
                    }
                    const from = positionOf(rel.sourceid);
                    const to = positionOf(rel.targetid);
                    return (
                        <SvgLockBadge
                            key={`lockbadge-r-${rel.stableid}`}
                            x={(from.x + to.x) / 2 + 12}
                            y={(from.y + to.y) / 2 - 14}
                        />
                    );
                })}
                {state.nodes.map(node => {
                    if (!isLocked(node.metadatajson)) {
                        return null;
                    }
                    const editing = isEditing(interaction, 'node', node.stableid);
                    const p = positionOf(node.stableid);
                    const {w, h} = sizeOf(node.stableid, editing ? editValue : node.label);
                    return (
                        <SvgLockBadge key={`lockbadge-n-${node.stableid}`} x={p.x + w / 2 + 3} y={p.y - h / 2 - 3} />
                    );
                })}
            </g>

            {/* Layer 4 (top): exactly one menu, for the active (selected/edited) element. */}
            {(() => {
                const active = interaction.editing ?? interaction.selected;
                if (!active || disabled || marked.size > 0) {
                    return null;
                }
                if (active.kind === 'container') {
                    const container = (state.containers ?? []).find(c => c.stableid === active.id);
                    if (!container || !props.onUpdateContainerStyle) {
                        return null;
                    }
                    // Track the live drag preview so the menu stays anchored to
                    // the container while it is moved or resized, instead of
                    // detaching to the committed geometry and snapping back on
                    // release (the "menu jumps around" bug on overlapping
                    // containers, where a stray nudge starts a move).
                    const box = (containerDrag?.stableid === container.stableid && containerPreview)
                        ? containerPreview
                        : parseGeometry(container.geometryjson);
                    if (!box) {
                        return null;
                    }
                    const renaming = renamingContainer === container.stableid;
                    const editable = !disabled && (state.canmanage === true || !isLocked(container.metadatajson));
                    if (!editable || renaming) {
                        return null;
                    }
                    // In the top overlay, so that no node covers the menu. The box has to
                    // contain the sub-panels as well: a foreignObject clips, and does not
                    // hit-test, what is drawn outside its bounds, whatever the CSS overflow.
                    // Only the dock takes pointer events, the empty area lets clicks through.
                    return (
                        <MenuOverlay x={box.x} y={box.y - 52} width={320} height={200}>
                                <NodeFormatToolbar
                                    kind="node"
                                    target={{metadatajson: container.metadatajson}}
                                    profile={profile}
                                    formconfig={formconfig}
                                    disabled={disabled}
                                    onChangeStyle={m => props.onUpdateContainerStyle?.(container.stableid, m)}
                                    onDelete={() => props.onDeleteContainer?.(container.stableid)}
                                    onEditText={() => startRenameContainer(container.stableid, container.label)}
                                    lockGroups={props.onSetElementLock && props.canLock
                                        ? ['move', 'color', 'text'] : undefined}
                                    onToggleLockGroup={props.onSetElementLock && props.canLock
                                        ? (group) => toggleLockGroup(
                                            'container', container.stableid, container.metadatajson, group)
                                        : undefined}
                                    t={t}
                                />
                        </MenuOverlay>
                    );
                }
                if (active.kind === 'node') {
                    const node = state.nodes.find(n => n.stableid === active.id);
                    if (!node || lockedByOther(node.stableid) || !onChangeStyle) {
                        return null;
                    }
                    const pos = positionOf(node.stableid);
                    const editing = isEditing(interaction, 'node', node.stableid);
                    const {h} = sizeOf(node.stableid, editing ? editValue : node.label);
                    return (
                        <MenuOverlay
                            x={pos.x - 150}
                            y={pos.y + h / 2 + 12}
                            width={300}
                            height={editing ? 300 : 320}
                        >
                                {editing ? (
                                    <TextEditMenu
                                        metadatajson={node.metadatajson}
                                        disabled={disabled}
                                        onChangeStyle={m => onChangeStyle(node.stableid, m)}
                                        onConfirm={commitEdit}
                                        t={t}
                                    />
                                ) : (
                                    <NodeFormatToolbar
                                        target={node}
                                        profile={profile}
                                        formconfig={formconfig}
                                        disabled={disabled}
                                        onChangeStyle={m => onChangeStyle(node.stableid, m)}
                                        onDuplicate={() => onDuplicateNode && onDuplicateNode(node.stableid)}
                                        onDelete={() => onDeleteNode && onDeleteNode(node.stableid)}
                                        onEditText={() => startNodeEdit(node.stableid, node.label)}
                                        lockGroups={props.onSetElementLock && props.canLock
                                            ? ['move', 'color', 'text'] : undefined}
                                        onToggleLockGroup={props.onSetElementLock && props.canLock
                                            ? (group) => toggleLockGroup('node', node.stableid, node.metadatajson, group)
                                            : undefined}
                                        t={t}
                                    />
                                )}
                        </MenuOverlay>
                    );
                }
                const rel = state.relations.find(r => r.stableid === active.id);
                if (!rel) {
                    return null;
                }
                const from = positionOf(rel.sourceid);
                const to = positionOf(rel.targetid);
                const midX = (from.x + to.x) / 2;
                const midY = (from.y + to.y) / 2;
                const editing = isEditing(interaction, 'relation', rel.stableid);
                const d = rel.direction ?? 0;
                return (
                    <MenuOverlay x={midX - 150} y={midY + 14} width={300} height={70}>
                            {editing ? (
                                <TextEditMenu disabled={disabled} onConfirm={commitEdit} t={t} />
                            ) : (
                                <RelationMenu
                                    stableid={rel.stableid}
                                    direction={d}
                                    metadatajson={rel.metadatajson}
                                    disabled={disabled}
                                    canLock={Boolean(props.onSetElementLock && props.canLock)}
                                    onEditText={() => startRelationEdit(rel.stableid, rel.label)}
                                    onChangeDirection={onChangeDirection}
                                    type={rel.type}
                                    relationTypes={props.formconfig?.relationtypes}
                                    onChangeType={onChangeRelationType}
                                    onDelete={onDeleteRelation
                                        ? () => onDeleteRelation(rel.stableid) : undefined}
                                    onToggleLockGroup={props.onSetElementLock && props.canLock
                                        ? (group) => toggleLockGroup(
                                            'relation', rel.stableid, rel.metadatajson, group)
                                        : undefined}
                                    t={t}
                                />
                            )}
                    </MenuOverlay>
                );
            })()}

            {lasso && (
                <rect
                    className="vimipad-canvas-lasso"
                    {...{x: lasso.box.x, y: lasso.box.y, width: lasso.box.w, height: lasso.box.h}}
                    fill="rgba(37, 99, 235, 0.08)"
                    stroke={selColor}
                    strokeDasharray="4 3"
                    pointerEvents="none"
                />
            )}

            {props.attribution && <CanvasAttribution
                {...props.attribution}
                unit={view.w / (svgRef.current?.clientWidth || view.w)}
            />}

            {/* Container draw overlay (topmost): active only while the tool is on. */}
            {props.drawingContainer && (
                <g className="vimipad-container-draw">
                    <rect
                        {...ground}
                        fill="rgba(38, 50, 56, 0.04)"
                        style={{touchAction: 'none', cursor: 'crosshair'}}
                        onPointerDown={onDrawDown}
                        onPointerMove={onDrawMove}
                        onPointerUp={onDrawUp}
                    />
                    {drawBox && (
                        <rect
                            x={drawBox.x}
                            y={drawBox.y}
                            width={drawBox.w}
                            height={drawBox.h}
                            rx={8}
                            fill="rgba(120, 144, 156, 0.12)"
                            stroke="rgba(84, 110, 122, 0.9)"
                            strokeDasharray="6 4"
                            pointerEvents="none"
                        />
                    )}
                </g>
            )}
        </svg>
        </div>
    );
}
