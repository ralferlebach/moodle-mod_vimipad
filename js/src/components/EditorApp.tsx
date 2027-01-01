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
 * The editor application shell.
 *
 * A canvas and a list with the same rights. Both share one optimistic state that is
 * reconciled against the server revision; the layout is saved separately and has
 * no revision.
 *
 * @module     mod_vimipad/components/EditorApp
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import React, {useCallback, useEffect, useMemo, useReducer, useRef, useState} from 'react';
import {ApiClient, ChangeOrigin} from '../api/service';
import {arrangesItself, CANVAS_HEIGHT, CANVAS_WIDTH, computeLayout} from '../graph/autolayout';
import {freePlace, standsFree} from '../graph/insertion';
import {centerInBox, parseGeometry, serializeGeometry} from '../canvas/container_geometry';
import {tidyMap} from '../graph/tidy/tidy';
import {downloadCanvasPdf, downloadCanvasPng, downloadCanvasSvg, extractMapData} from '../canvas/svg_export';
import {EditorState, labelFor, reduce} from '../store/reducer';
import {History, HistoryEntry, OpSpec} from '../store/history';
import {CanvasView} from './CanvasView';
import {JournalPanel} from './JournalPanel';
import {RelationListView} from './RelationListView';
import {FA, Icon} from '../canvas/icons';
import {LayoutMap, Point, PolledOperation, RouteMap, Size, SizeMap, VimiContainer, VimiNode, VimiRelation} from '../types';
import {decodeLayout, encodeLayout, encodePatch, LayoutPatch, patchLayout} from '../canvas/layout_codec';
import {Bounds, drawnBounds} from '../canvas/content_bounds';
import {hasSpine, ownSize, placeMap} from '../canvas/map_geometry';
import {isGroupLocked, writeGroupLocks} from '../canvas/element_lock';
import {useCollaboration} from '../collab/use_collaboration';
import {useKeepFocus} from '../hooks/use_keep_focus';
import {CanvasHandle} from '../hooks/use_viewport';
import {useConstraintHints} from '../hooks/use_constraint_hints';
import {ConstraintBanner} from './ConstraintBanner';
import {LockKind} from './LockPanel';
import {operationToAction} from '../collab/apply_remote';
import {newStableId, nextStableId} from '../value_transport';

/**
 * Operation that recreates a node (used to undo a deletion / redo a creation).
 *
 * @param node The node to reconstruct.
 * @returns The node_create op spec.
 */
function nodeCreateSpec(node: VimiNode): OpSpec {
    const payload: Record<string, unknown> = {
        stableid: node.stableid, type: node.type, label: node.label,
    };
    if (node.content !== undefined) {
        payload.content = node.content;
    }
    if (node.metadatajson !== undefined) {
        payload.metadatajson = node.metadatajson;
    }
    return {type: 'node_create', payload};
}

/**
 * Operation that recreates a relation (used to undo a deletion).
 *
 * @param rel The relation to reconstruct.
 * @returns The relation_create op spec.
 */
function relationCreateSpec(rel: VimiRelation): OpSpec {
    const payload: Record<string, unknown> = {
        stableid: rel.stableid, sourceid: rel.sourceid, targetid: rel.targetid,
        type: rel.type, label: rel.label, direction: rel.direction,
    };
    if (rel.metadatajson) {
        payload.metadatajson = rel.metadatajson;
    }
    return {type: 'relation_create', payload};
}

/**
 * Operation that recreates a container (used to undo a deletion).
 *
 * Everything the container carried has to come back: without its label and its
 * metadata the restored box lost its name, its style and its template locks.
 *
 * @param container The container to reconstruct.
 * @returns The container_create op spec.
 */
function containerCreateSpec(container: VimiContainer): OpSpec {
    const payload: Record<string, unknown> = {
        stableid: container.stableid, type: container.type, label: container.label,
        geometryjson: container.geometryjson ?? '',
    };
    if (container.metadatajson) {
        payload.metadatajson = container.metadatajson;
    }
    return {type: 'container_create', payload};
}

interface Props {
    api: ApiClient;
    t: (key: string) => string;
    /** Active group id for group collaboration mode (0 = auto-select). */
    groupid?: number;
    /** Which view opens first (set by the surrounding Moodle tab). */
    initialView?: ViewMode;
    /** Owner user to view read-only (0 = self). */
    targetUserid?: number;
    /** Site-configured solver iteration ceiling for the Arrange action. */
    arrangeIterations?: number;
    /** Site setting: may the Arrange action shrink oversized containers. Default true. */
    arrangeShrink?: boolean;
    /** Embedded (single-value) mode: hide journal, data export/import and submit. */
    embedded?: boolean;
    /** Show an in-editor Map/List toggle (read-only embeds). */
    showViewToggle?: boolean;
    /** How many groups an import into all groups would reach; 0 if not allowed. */
    importGroups?: number;
}

type ViewMode = 'canvas' | 'list' | 'tools';

/** The places of everything in a map: the layout, and the containers that change with it. */
interface Arrangement {
    layoutjson: string;
    containers: {stableid: string; geometryjson: string}[];
}

const EMPTY: EditorState = {
    workspaceid: 0, revision: 0, locked: 0, profile: 'conceptmap', layoutjson: '', nodes: [], relations: [],
};



/**
 * The editor root component.
 *
 * @param props Component props.
 * @returns The rendered editor.
 */
export function EditorApp(props: Props): React.ReactElement {
    const {api, t, groupid = 0, initialView = 'canvas', targetUserid = 0, arrangeIterations,
        arrangeShrink = true, embedded = false, showViewToggle = false,
        importGroups = 0} = props;
    const [state, dispatch] = useReducer(reduce, EMPTY);
    const [view, setView] = useState<ViewMode>(initialView);
    const [stored, setStored] = useState<LayoutMap>({});
    const [sizes, setSizes] = useState<SizeMap>({});
    const [routes, setRoutes] = useState<RouteMap>({});
    const [loading, setLoading] = useState(true);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [nodeLabel, setNodeLabel] = useState('');
    const [relSource, setRelSource] = useState('');
    const [relTarget, setRelTarget] = useState('');
    const [relLabel, setRelLabel] = useState('');
    const [drawingContainer, setDrawingContainer] = useState(false);
    const [lockMode, setLockMode] = useState(false);

    // Keep the API client's lock-enforcement flag in sync with the lock-mode
    // toggle, so every mutating call (operation and layout) tells the server
    // whether to enforce template locks against this caller's own edits.
    useEffect(() => {
        api.setEnforceLocks(lockMode);
    }, [api, lockMode]);

    // Undo/redo. In a server-authoritative editor an undo is the inverse
    // operation sent to the server, not a local rollback (see store/history).
    const rootRef = useRef<HTMLDivElement>(null);
    const canvasRef = useRef<CanvasHandle | null>(null);
    // Absolute export endpoint URL. A relative "export.php" can resolve wrongly
    // depending on the Moodle base URL / subdirectory, so anchor it at wwwroot.
    const exportBase = useMemo(() => {
        const cfg = (window as unknown as {M?: {cfg?: {wwwroot?: string}}}).M?.cfg;
        return `${cfg?.wwwroot ?? ''}/mod/vimipad/export.php`;
    }, []);
    const historyRef = useRef(new History());
    const [canUndo, setCanUndo] = useState(false);
    const [canRedo, setCanRedo] = useState(false);
    // Polite screen-reader announcements for actions with little visual feedback.
    const [status, setStatus] = useState('');
    const statusTick = useRef(false);
    // One Arrange at a time: a second one while the first still waits would mix its
    // operations into the same revision and corrupt the container membership.
    const arrangingRef = useRef(false);
    const [arranging, setArranging] = useState(false);
    const announce = useCallback((text: string) => {
        // Toggle a trailing non-breaking space so repeating the same action still
        // changes the node text and is re-announced by assistive technology.
        statusTick.current = !statusTick.current;
        setStatus(statusTick.current ? text : `${text}\u00a0`);
    }, []);
    // What an edit has done, with the words of the element: "Added: Water becomes Steam".
    const tell = useCallback((what: 'added' | 'changed' | 'deleted', ...words: string[]) => {
        announce(t(`editor:${what}`).replace('{$a}', () => words.filter(word => word !== '').join(' ')));
    }, [announce, t]);
    const syncHistory = useCallback(() => {
        setCanUndo(historyRef.current.canUndo());
        setCanRedo(historyRef.current.canRedo());
    }, []);
    const pushHistory = useCallback((entry: HistoryEntry) => {
        historyRef.current.push(entry);
        syncHistory();
    }, [syncHistory]);

    const load = useCallback(async () => {
        setLoading(true);
        try {
            const ws = await api.getWorkspace(groupid, targetUserid);
            dispatch({kind: 'load', state: ws});
            const decoded = decodeLayout(ws.layoutjson);
            setStored(decoded.positions);
            setSizes(decoded.sizes);
            setRoutes(decoded.routes);
            historyRef.current.clear();
            syncHistory();
            setError(null);
        } catch (e) {
            setError((e as Error).message);
        } finally {
            setLoading(false);
        }
    }, [api, groupid, targetUserid, syncHistory]);

    useEffect(() => {
        load();
    }, [load]);

    const importInputRef = useRef<HTMLInputElement>(null);
    const [importReplace, setImportReplace] = useState(false);
    const [importAll, setImportAll] = useState(false);
    // A document waiting for the confirmation that it may replace every group's
    // map, and the note about the last import into all groups.
    const [pendingImport, setPendingImport] = useState<string | null>(null);
    const [importNote, setImportNote] = useState('');

    const importIntoAll = useCallback(async (text: string): Promise<void> => {
        setPendingImport(null);
        setBusy(true);
        try {
            const result = await api.importMapAllGroups(text, importReplace ? 'replace' : 'append');
            await load();
            setImportNote(t('editor:importalldone').replace('{$a}', String(result.groups)));
        } catch (e) {
            setError((e as Error).message);
        } finally {
            setBusy(false);
        }
    }, [api, importReplace, load, t]);

    const onImportFile = useCallback(async (event: React.ChangeEvent<HTMLInputElement>) => {
        const file = event.target.files?.[0];
        event.target.value = '';
        if (!file) {
            return;
        }
        try {
            let text = await file.text();
            // An exported SVG carries the map JSON in its metadata; extract it.
            if (file.name.toLowerCase().endsWith('.svg')) {
                const embedded = extractMapData(text);
                if (!embedded) {
                    setError(t('editor:importnovimidata'));
                    return;
                }
                text = embedded;
            }
            setImportNote('');
            if (importAll && importGroups > 0) {
                if (importReplace) {
                    setPendingImport(text);
                } else {
                    await importIntoAll(text);
                }
                return;
            }
            await api.importMap(stateRef.current.workspaceid, text, importReplace ? 'replace' : 'append');
            await load();
        } catch (e) {
            setError((e as Error).message);
        }
    }, [api, load, importReplace, importAll, importGroups, importIntoAll, t]);

    // Feed operations polled from collaborators into the local state. Layout
    // changes travel on the separate layout channel and are reconciled below.
    const applyRemoteOperations = useCallback((operations: PolledOperation[]) => {
        let maxRevision = 0;
        operations.forEach((op) => {
            const action = operationToAction(op);
            if (action) {
                dispatch(action);
            }
            if (op.revision > maxRevision) {
                maxRevision = op.revision;
            }
        });
        // Keep our base revision in step with what we have applied, so the next
        // local edit does not send a stale base revision and hit a needless
        // revision conflict (which would force a full reload).
        if (maxRevision > 0) {
            dispatch({kind: 'setRevision', revision: maxRevision});
        }
    }, []);

    // Reconcile remote layout (positions + sizes) live. Merge rather than
    // replace so a node the remote map does not mention keeps its local value,
    // and so an in-progress local drag/resize (which CanvasView renders from its
    // own gesture state) is not disturbed.
    const onRemoteLayout = useCallback((layoutjson: string) => {
        const decoded = decodeLayout(layoutjson);
        setStored(prev => ({...prev, ...decoded.positions}));
        setSizes(prev => ({...prev, ...decoded.sizes}));
        // The server always sends the whole layout, and a route can only have been taken away
        // by leaving it out.
        setRoutes(decoded.routes);
    }, []);

    const currentUserId = useMemo(() => {
        const cfg = (window as unknown as {M?: {cfg?: {userId?: number}}}).M?.cfg;
        return cfg?.userId ?? 0;
    }, []);

    const collab = useCollaboration(
        api,
        state.workspaceid,
        currentUserId,
        state.collab,
        applyRemoteOperations,
        onRemoteLayout,
        (s) => {
            dispatch({kind: 'setLocked', locked: s.locked});
            dispatch({kind: 'setProfile', profile: s.profile});
        },
        (e) => setError(e.message),
        state.revision
    );

    const layout = useMemo(
        () => computeLayout(state.nodes, stored, state.relations, state.profile),
        [state.nodes, stored, state.relations, state.profile]
    );
    const readonly = api.isReadonly();
    const disabled = busy || loading || state.locked === 1 || readonly;
    useKeepFocus(rootRef, disabled, '.vimipad-listview-heading');

    // Soft, non-blocking constraint hints, refreshed (debounced) as the map
    // changes. Only for the editing owner of an open map.
    const constraintStatus = useConstraintHints(
        api,
        state.workspaceid,
        state.revision,
        !readonly && state.locked !== 1
    );

    // Latest state/revision, so callbacks can read the current values without
    // widening their dependency lists (and without capturing a stale revision).
    const stateRef = useRef(state);
    stateRef.current = state;
    const revisionRef = useRef(state.revision);
    revisionRef.current = state.revision;
    const layoutRef = useRef({stored, sizes, routes});
    layoutRef.current = {stored, sizes, routes};

    const runOperation = useCallback(async (
        type: string,
        payload: Record<string, unknown>,
        optimistic: () => void,
        layout?: LayoutPatch
    ): Promise<{revision: number; stableid: string} | null> => {
        setBusy(true);
        try {
            // The ref holds the latest acknowledged revision, the closure only that of the
            // last render: the second of two quick edits would be refused as outdated.
            const res = await api.applyOperation(
                stateRef.current.workspaceid, revisionRef.current, type, payload, 'edit', layout && encodePatch(layout));
            optimistic();
            dispatch({kind: 'setRevision', revision: res.revision});
            revisionRef.current = res.revision;
            setError(null);
            return res;
        } catch (e) {
            // Loading takes back an old message, so the reason comes after it.
            await load();
            setError((e as Error).message);
            return null;
        } finally {
            setBusy(false);
        }
    }, [api, load]);

    /** Show an arrangement that the server has taken over. */
    const showArrangement = useCallback(({layoutjson, containers}: Arrangement): void => {
        const {positions, sizes: nextSizes, routes: nextRoutes} = decodeLayout(layoutjson);
        layoutRef.current = {stored: positions, sizes: nextSizes, routes: nextRoutes};
        setStored(positions);
        setSizes(nextSizes);
        setRoutes(nextRoutes);
        dispatch({kind: 'arrangeContainers', containers});
    }, []);

    /** Change some places and sizes here, as the server does with the same change. */
    const patchHere = useCallback((patch: LayoutPatch): void => {
        const now = layoutRef.current;
        const next = patchLayout({positions: now.stored, sizes: now.sizes, routes: now.routes}, encodePatch(patch));
        layoutRef.current = {stored: next.positions, sizes: next.sizes, routes: next.routes};
        setStored(next.positions);
        setSizes(next.sizes);
    }, []);

    // Apply the operations of one undo or redo. Tells whether all of them were done.
    const runOps = useCallback(async (specs: OpSpec[], origin: ChangeOrigin): Promise<boolean> => {
        setBusy(true);
        let revision = revisionRef.current;
        try {
            for (const spec of specs) {
                if (spec.type === '__layout') {
                    // Only what this change was about goes back. What others have moved meanwhile stays.
                    const patch = spec.payload as LayoutPatch;
                    await api.saveLayout(stateRef.current.workspaceid, encodePatch(patch), '', 'merge', origin);
                    patchHere(patch);
                    continue;
                }
                if (spec.type === '__arrange') {
                    const {layoutjson, containers} = spec.payload as unknown as Arrangement;
                    const now = layoutRef.current;
                    const done = await api.applyArrangement(
                        stateRef.current.workspaceid, revision, encodeLayout(now.stored, now.sizes, now.routes),
                        layoutjson, containers, origin);
                    revision = done.revision;
                    showArrangement({layoutjson, containers});
                    continue;
                }
                const res = await api.applyOperation(
                    stateRef.current.workspaceid, revision, spec.type, spec.payload, origin,
                    spec.layout && encodePatch(spec.layout)
                );
                revision = res.revision;
                if (spec.layout) {
                    patchHere(spec.layout);
                }
                const action = operationToAction({
                    operationtype: spec.type,
                    payloadjson: JSON.stringify(spec.payload),
                    revision: res.revision,
                    userid: currentUserId,
                });
                if (action) {
                    dispatch(action);
                }
            }
            revisionRef.current = revision;
            dispatch({kind: 'setRevision', revision});
            setError(null);
            return true;
        } catch (e) {
            // Some of the operations may be done already, so no entry fits any more,
            // even if loading fails as well.
            historyRef.current.clear();
            syncHistory();
            await load();
            setError((e as Error).message);
            return false;
        } finally {
            setBusy(false);
        }
    }, [api, currentUserId, load, syncHistory, patchHere, showArrangement]);

    const undo = useCallback(async () => {
        const entry = historyRef.current.takeUndo();
        syncHistory();
        if (entry && await runOps(entry.undo, 'undo')) {
            announce(t('editor:undo'));
        }
    }, [runOps, syncHistory, announce, t]);

    const redo = useCallback(async () => {
        const entry = historyRef.current.takeRedo();
        syncHistory();
        if (entry && await runOps(entry.redo, 'redo')) {
            announce(t('editor:redo'));
        }
    }, [runOps, syncHistory, announce, t]);

    // Keyboard: Ctrl/Cmd+Z undo, Ctrl/Cmd+Shift+Z or Ctrl/Cmd+Y redo. Skipped
    // while a text field or contentEditable has focus so native text undo keeps
    // working during label/relation editing.
    useEffect(() => {
        const onKey = (event: KeyboardEvent): void => {
            if (!(event.ctrlKey || event.metaKey)) {
                return;
            }
            const target = document.activeElement as HTMLElement | null;
            if (target && (target.isContentEditable
                || target.tagName === 'INPUT'
                || target.tagName === 'TEXTAREA'
                || target.tagName === 'SELECT')) {
                return;
            }
            if (stateRef.current.locked === 1) {
                return;
            }
            const key = event.key.toLowerCase();
            if (key === 'z' && !event.shiftKey) {
                event.preventDefault();
                void undo();
            } else if ((key === 'z' && event.shiftKey) || key === 'y') {
                event.preventDefault();
                void redo();
            }
        };
        document.addEventListener('keydown', onKey);
        return () => document.removeEventListener('keydown', onKey);
    }, [undo, redo]);

    // The drawing of the map and how much of it there is, for an export.
    const drawing = useCallback((): {svg: SVGSVGElement; bounds: Bounds} | null => {
        const svg = rootRef.current?.querySelector('svg.vimipad-canvas') as SVGSVGElement | null;
        if (!svg) {
            return null;
        }
        const {nodes, relations, containers, profile, formconfig} = state;
        const all = drawnBounds(placeMap({
            nodes, relations, containers, profile, formconfig, positions: layout, sizes, routes,
        }));
        const margin = 60;
        return {svg, bounds: all === null ? {x: 0, y: 0, w: CANVAS_WIDTH, h: CANVAS_HEIGHT} : {
            x: Math.floor(all.x - margin), y: Math.floor(all.y - margin),
            w: Math.ceil(all.w + 2 * margin), h: Math.ceil(all.h + 2 * margin),
        }};
    }, [state, layout, sizes, routes]);

    // Export the current map as a standalone SVG file (client-side).
    const exportSvg = useCallback(async () => {
        const shown = drawing();
        if (!shown) {
            return;
        }
        // Embed the semantic map JSON so the SVG can be re-imported later.
        let embedJson: string | undefined;
        try {
            const url = `${exportBase}?cmid=${api.getCmid()}&workspaceid=${state.workspaceid}&format=json`;
            const response = await fetch(url, {credentials: 'same-origin'});
            if (response.ok) {
                embedJson = await response.text();
            }
        } catch {
            embedJson = undefined;
        }
        downloadCanvasSvg(shown.svg, shown.bounds, `vimipad-${state.profile}.svg`, embedJson);
    }, [drawing, state.profile, state.workspaceid, exportBase, api]);

    // Export the current map as a rasterized PNG file (client-side).
    const exportPng = useCallback(() => {
        const shown = drawing();
        if (shown) {
            downloadCanvasPng(shown.svg, shown.bounds, `vimipad-${state.profile}.png`);
        }
    }, [drawing, state.profile]);

    // Export the current map as a single-page PDF (client-side).
    const exportPdf = useCallback(() => {
        const shown = drawing();
        if (shown) {
            downloadCanvasPdf(shown.svg, shown.bounds, `vimipad-${state.profile}.pdf`);
        }
    }, [drawing, state.profile]);

    // A relation as a sentence: subject, relation, object.
    const inWords = useCallback((rel: {sourceid: string; targetid: string; label: string}): string[] =>
        [labelFor(stateRef.current, rel.sourceid), rel.label, labelFor(stateRef.current, rel.targetid)], []);

    const addRelation = useCallback(async () => {
        if (!relSource || !relTarget || relSource === relTarget) {
            return;
        }
        const label = relLabel.trim();
        const res = await runOperation('relation_create',
            {sourceid: relSource, targetid: relTarget, type: 'related', label}, () => undefined);
        if (res) {
            dispatch({
                kind: 'addRelation',
                relation: {
                    stableid: res.stableid, sourceid: relSource, targetid: relTarget,
                    type: 'related', label, direction: 1,
                },
            });
            pushHistory({
                undo: [{type: 'relation_delete', payload: {stableid: res.stableid}}],
                redo: [relationCreateSpec({
                    stableid: res.stableid, sourceid: relSource, targetid: relTarget,
                    type: 'related', label, direction: 1,
                })],
            });
            setRelLabel('');
            tell('added', ...inWords({sourceid: relSource, targetid: relTarget, label}));
        }
    }, [runOperation, relSource, relTarget, relLabel, pushHistory, tell, inWords]);

    const createRelation = useCallback(async (sourceid: string, targetid: string) => {
        if (sourceid === targetid) {
            return;
        }
        const res = await runOperation('relation_create',
            {sourceid, targetid, type: 'related', label: ''}, () => undefined);
        if (res) {
            dispatch({
                kind: 'addRelation',
                relation: {
                    stableid: res.stableid, sourceid, targetid, type: 'related', label: '', direction: 1,
                },
            });
            pushHistory({
                undo: [{type: 'relation_delete', payload: {stableid: res.stableid}}],
                redo: [relationCreateSpec({
                    stableid: res.stableid, sourceid, targetid, type: 'related', label: '', direction: 1,
                })],
            });
            tell('added', ...inWords({sourceid, targetid, label: ''}));
        }
    }, [runOperation, pushHistory, tell, inWords]);

    const deleteRelation = useCallback(async (stableid: string) => {
        const rel = stateRef.current.relations.find(r => r.stableid === stableid);
        const words = rel ? inWords(rel) : [];
        const res = await runOperation('relation_delete', {stableid},
            () => dispatch({kind: 'deleteRelation', stableid}));
        if (res && rel) {
            pushHistory({
                undo: [relationCreateSpec(rel)],
                redo: [{type: 'relation_delete', payload: {stableid}}],
            });
            tell('deleted', ...words);
        }
    }, [runOperation, pushHistory, tell, inWords]);

    const deleteNode = useCallback(async (stableid: string) => {
        const node = stateRef.current.nodes.find(n => n.stableid === stableid);
        const attached = stateRef.current.relations.filter(
            r => r.sourceid === stableid || r.targetid === stableid
        );
        const res = await runOperation('node_delete', {stableid},
            () => dispatch({kind: 'deleteNode', stableid}));
        if (res && node) {
            // Undo recreates the node first, then its relations (endpoints must
            // exist); redo deletes the node (which cascades its relations).
            pushHistory({
                undo: [nodeCreateSpec(node), ...attached.map(relationCreateSpec)],
                redo: [{type: 'node_delete', payload: {stableid}}],
            });
            tell('deleted', node.label);
        }
    }, [runOperation, pushHistory, tell]);

    const createContainer = useCallback(async (geometryjson: string) => {
        const label = t('editor:newcontainer');
        const res = await runOperation('container_create', {type: 'group', label, geometryjson}, () => undefined);
        if (res) {
            dispatch({kind: 'addContainer', container: {
                stableid: res.stableid, type: 'group', label, geometryjson,
            }});
            pushHistory({
                undo: [{type: 'container_delete', payload: {stableid: res.stableid}}],
                redo: [{type: 'container_create',
                    payload: {stableid: res.stableid, type: 'group', label, geometryjson}}],
            });
        }
    }, [runOperation, pushHistory, t]);

    const deleteContainer = useCallback(async (stableid: string) => {
        const existing = (stateRef.current.containers ?? []).find(c => c.stableid === stableid);
        const res = await runOperation('container_delete', {stableid},
            () => dispatch({kind: 'deleteContainer', stableid}));
        if (res && existing) {
            pushHistory({
                undo: [containerCreateSpec(existing)],
                redo: [{type: 'container_delete', payload: {stableid}}],
            });
        }
    }, [runOperation, pushHistory]);

    const updateContainerGeometry = useCallback(async (stableid: string, geometryjson: string) => {
        const prev = (stateRef.current.containers ?? []).find(c => c.stableid === stableid)?.geometryjson;
        const res = await runOperation('container_update', {stableid, geometryjson}, () => {
            dispatch({kind: 'updateContainer', stableid, geometryjson});
        });
        if (res) {
            pushHistory({
                undo: [{type: 'container_update', payload: {stableid, geometryjson: prev ?? ''}}],
                redo: [{type: 'container_update', payload: {stableid, geometryjson}}],
            });
        }
    }, [runOperation, pushHistory]);

    const renameContainer = useCallback(async (stableid: string, label: string) => {
        const prev = (stateRef.current.containers ?? []).find(c => c.stableid === stableid)?.label ?? '';
        if (label === prev) {
            return;
        }
        const res = await runOperation('container_update', {stableid, label}, () => {
            dispatch({kind: 'updateContainer', stableid, label});
        });
        if (res) {
            pushHistory({
                undo: [{type: 'container_update', payload: {stableid, label: prev}}],
                redo: [{type: 'container_update', payload: {stableid, label}}],
            });
        }
    }, [runOperation, pushHistory]);

    const updateContainerStyle = useCallback(async (stableid: string, metadatajson: string) => {
        const prev = (stateRef.current.containers ?? []).find(c => c.stableid === stableid)?.metadatajson ?? '';
        if (metadatajson === prev) {
            return;
        }
        const res = await runOperation('container_update', {stableid, metadatajson}, () => {
            dispatch({kind: 'updateContainer', stableid, metadatajson});
        });
        if (res) {
            pushHistory({
                undo: [{type: 'container_update', payload: {stableid, metadatajson: prev}}],
                redo: [{type: 'container_update', payload: {stableid, metadatajson}}],
            });
        }
    }, [runOperation, pushHistory]);

    const setElementLock = useCallback(async (kind: LockKind, stableid: string, metadatajson: string) => {
        const type = kind === 'node' ? 'node_update' : (kind === 'relation' ? 'relation_update' : 'container_update');
        const findPrev = (): string | undefined => {
            if (kind === 'node') {
                return stateRef.current.nodes.find(n => n.stableid === stableid)?.metadatajson;
            }
            if (kind === 'relation') {
                return stateRef.current.relations.find(r => r.stableid === stableid)?.metadatajson;
            }
            return (stateRef.current.containers ?? []).find(c => c.stableid === stableid)?.metadatajson;
        };
        const prev = findPrev();
        const res = await runOperation(type, {stableid, metadatajson}, () => {
            if (kind === 'node') {
                dispatch({kind: 'updateNode', stableid, metadatajson});
            } else if (kind === 'relation') {
                dispatch({kind: 'updateRelation', stableid, metadatajson});
            } else {
                dispatch({kind: 'updateContainer', stableid, metadatajson});
            }
        });
        if (res) {
            pushHistory({
                undo: [{type, payload: {stableid, metadatajson: prev ?? ''}}],
                redo: [{type, payload: {stableid, metadatajson}}],
            });
        }
    }, [runOperation, pushHistory]);

    const renameNode = useCallback(async (stableid: string, label: string) => {
        const trimmed = label.trim();
        if (!trimmed) {
            return;
        }
        const prev = stateRef.current.nodes.find(n => n.stableid === stableid)?.label ?? '';
        const res = await runOperation('node_update', {stableid, label: trimmed},
            () => dispatch({kind: 'updateNode', stableid, label: trimmed}));
        if (res && prev !== trimmed) {
            pushHistory({
                undo: [{type: 'node_update', payload: {stableid, label: prev}}],
                redo: [{type: 'node_update', payload: {stableid, label: trimmed}}],
            });
            tell('changed', trimmed);
        }
    }, [runOperation, pushHistory, tell]);

    const changeNodeStyle = useCallback(async (stableid: string, metadatajson: string) => {
        const prev = stateRef.current.nodes.find(n => n.stableid === stableid)?.metadatajson ?? '';
        const res = await runOperation('node_update', {stableid, metadatajson},
            () => dispatch({kind: 'updateNode', stableid, metadatajson}));
        if (res) {
            pushHistory({
                undo: [{type: 'node_update', payload: {stableid, metadatajson: prev}}],
                redo: [{type: 'node_update', payload: {stableid, metadatajson}}],
            });
        }
    }, [runOperation, pushHistory]);

    const renameRelation = useCallback(async (stableid: string, label: string) => {
        const trimmed = label.trim();
        const prev = stateRef.current.relations.find(r => r.stableid === stableid)?.label ?? '';
        const res = await runOperation('relation_update', {stableid, label: trimmed},
            () => dispatch({kind: 'updateRelation', stableid, label: trimmed}));
        if (res && prev !== trimmed) {
            pushHistory({
                undo: [{type: 'relation_update', payload: {stableid, label: prev}}],
                redo: [{type: 'relation_update', payload: {stableid, label: trimmed}}],
            });
            tell('changed', trimmed);
        }
    }, [runOperation, pushHistory, tell]);

    const changeType = useCallback(async (stableid: string, type: string) => {
        const prev = stateRef.current.relations.find(r => r.stableid === stableid)?.type ?? 'link';
        if (prev === type) {
            return;
        }
        const res = await runOperation('relation_update', {stableid, type},
            () => dispatch({kind: 'updateRelation', stableid, type}));
        if (res) {
            pushHistory({
                undo: [{type: 'relation_update', payload: {stableid, type: prev}}],
                redo: [{type: 'relation_update', payload: {stableid, type}}],
            });
            tell('changed', t(`editor:reltype_${type}`));
        }
    }, [runOperation, pushHistory, tell, t]);

    const changeDirection = useCallback(async (stableid: string, direction: number) => {
        const prev = stateRef.current.relations.find(r => r.stableid === stableid)?.direction ?? 1;
        const res = await runOperation('relation_update', {stableid, direction},
            () => dispatch({kind: 'updateRelation', stableid, direction}));
        if (res && prev !== direction) {
            pushHistory({
                undo: [{type: 'relation_update', payload: {stableid, direction: prev}}],
                redo: [{type: 'relation_update', payload: {stableid, direction}}],
            });
        }
    }, [runOperation, pushHistory]);

    const retarget = useCallback(async (stableid: string, change: {sourceid?: string; targetid?: string}) => {
        const prev = stateRef.current.relations.find(r => r.stableid === stableid);
        const payload: Record<string, unknown> = {stableid};
        if (change.sourceid) {
            payload.newsource = change.sourceid;
        }
        if (change.targetid) {
            payload.newtarget = change.targetid;
        }
        const res = await runOperation('relation_retarget', payload,
            () => dispatch({kind: 'retargetRelation', stableid, ...change}));
        if (res && prev) {
            const undoPayload: Record<string, unknown> = {stableid};
            if (change.sourceid) {
                undoPayload.newsource = prev.sourceid;
            }
            if (change.targetid) {
                undoPayload.newtarget = prev.targetid;
            }
            pushHistory({
                undo: [{type: 'relation_retarget', payload: undoPayload}],
                redo: [{type: 'relation_retarget', payload}],
            });
            tell('changed', ...inWords({...prev, ...change}));
        }
    }, [runOperation, pushHistory, tell, inWords]);

    /** Store a change of places or sizes, and how to take it back. */
    const changeLayout = useCallback(async (next: LayoutPatch, before: LayoutPatch): Promise<void> => {
        patchHere(next);
        try {
            // Only what has changed, so that others can move other nodes at the same time.
            await api.saveLayout(state.workspaceid, encodePatch(next), '', 'merge');
            pushHistory({
                undo: [{type: '__layout', payload: {...before}}], redo: [{type: '__layout', payload: {...next}}],
            });
        } catch (e) {
            // What is shown has to be what is stored.
            await load();
            setError((e as Error).message);
        }
    }, [api, state.workspaceid, patchHere, pushHistory, load]);

    /**
     * A change of the layout that leaves everything else where it is.
     *
     * Where a node is shown that nobody has placed follows from the others, so placing one can move it.
     * Such a node gets the place where it is, in the same step.
     *
     * @param patch What changes.
     * @param added A node that is new.
     * @returns The change with the places of the others that would move otherwise.
     */
    const inPlace = useCallback((patch: LayoutPatch, added?: VimiNode): LayoutPatch => {
        const {nodes, relations, profile} = stateRef.current;
        const next = patchLayout({positions: stored, sizes, routes}, encodePatch(patch)).positions;
        const then = computeLayout(added ? [...nodes, added] : nodes, next, relations, profile);
        const moved = nodes.map(node => node.stableid).filter(id => !(id in next) && layout[id]
            && (then[id].x !== layout[id].x || then[id].y !== layout[id].y));
        return {...patch, positions: {...Object.fromEntries(moved.map(id => [id, layout[id]])), ...patch.positions}};
    }, [stored, sizes, routes, layout]);

    const onNodeMoved = useCallback((stableid: string, point: Point): void => {
        void changeLayout(inPlace({positions: {[stableid]: point}}), {positions: {[stableid]: stored[stableid] ?? layout[stableid]}});
    }, [changeLayout, inPlace, stored, layout]);

    // Tidy up the map or a part of it. The places are worked out here and stored in one go, so
    // that nobody ever sees half of an arrangement.
    const tidy = useCallback(async (mode: 'gentle' | 'rebuild', selection: Set<string> | null) => {
        if (arrangingRef.current) {
            return;
        }
        arrangingRef.current = true;
        setArranging(true);
        setError(null);
        // Let the browser show that something is going on: a large map takes a moment.
        await new Promise(resolve => setTimeout(resolve, 0));
        const {workspaceid, nodes, relations, containers = [], profile, formconfig} = state;
        try {
            // What is locked stays, with everything that is in a locked container. Who may set up
            // the template is bound by its locks only while looking at it as the others do.
            const bound = state.canmanage !== true || lockMode;
            const fixed = new Set(containers.filter(c => (bound && isGroupLocked(c.metadatajson, 'move'))
                || collab.isLockedByOther('container', c.stableid)).map(c => c.stableid));
            const locked = containers.filter(c => bound && isGroupLocked(c.metadatajson, 'move'))
                .flatMap(c => parseGeometry(c.geometryjson) ?? []);
            nodes.forEach(({stableid, metadatajson}) => {
                if ((bound && isGroupLocked(metadatajson, 'move')) || collab.isLockedByOther('node', stableid)
                    || locked.some(box => centerInBox(layout[stableid], box))) {
                    fixed.add(stableid);
                }
            });
            const result = tidyMap({
                nodes, relations, containers, profile, formconfig, positions: layout, sizes, routes,
                mode, selection, fixed, shrink: arrangeShrink, iterations: arrangeIterations,
            });
            if (result.conflict) {
                const names = result.conflict.ids.map(id => nodes.find(n => n.stableid === id)?.label
                    ?? relations.find(r => r.stableid === id)?.label ?? containers.find(c => c.stableid === id)?.label)
                    .filter(name => name).map(name => `“${name}”`);
                setError(t(`editor:tidyconflict_${result.conflict.reason}`).replace('{$a}', () => names.join(', ')));
                return;
            }
            if (!result.changed) {
                announce(t('editor:tidynothing'));
                return;
            }
            // Only the ways that are of use in the new arrangement are kept.
            const kept = Object.fromEntries(relations.map(r => [r.stableid, result.routes[r.stableid]])
                .filter(([, route]) => route !== undefined));
            const boxes = Object.entries(result.containers);
            const before: Arrangement = {
                layoutjson: encodeLayout(stored, sizes, routes),
                containers: boxes.map(([stableid]) => ({
                    stableid, geometryjson: containers.find(c => c.stableid === stableid)?.geometryjson ?? '',
                })),
            };
            const after: Arrangement = {
                layoutjson: encodeLayout(result.positions, sizes, kept),
                containers: boxes.map(([stableid, box]) => ({stableid, geometryjson: serializeGeometry(box)})),
            };
            const done = await api.applyArrangement(
                workspaceid, revisionRef.current, before.layoutjson, after.layoutjson, after.containers);
            showArrangement(after);
            dispatch({kind: 'setRevision', revision: done.revision});
            revisionRef.current = done.revision;
            pushHistory({
                undo: [{type: '__arrange', payload: {...before}}], redo: [{type: '__arrange', payload: {...after}}],
            });
            announce(t('editor:tidydone'));
        } catch (e) {
            // Loading takes back an old message, so the reason comes after it.
            await load();
            setError((e as Error).message);
        } finally {
            arrangingRef.current = false;
            setArranging(false);
        }
    }, [api, state, lockMode, collab, layout, stored, sizes, routes, arrangeShrink, arrangeIterations, showArrangement,
        pushHistory, announce, load, t]);

    const onNodeResized = useCallback((stableid: string, size: Size): void => {
        void changeLayout({sizes: {[stableid]: size}}, {sizes: {[stableid]: sizes[stableid] ?? null}});
    }, [changeLayout, sizes]);

    /**
     * Put a new node on the map: at a free place, without moving anything else for it. The node and its
     * place are stored together, so that nobody ever sees it without one or builds on it meanwhile. If
     * there is no place for it, nothing happens but a message.
     */
    const insertNode = useCallback(async (parts: Omit<VimiNode, 'stableid'>, original?: string): Promise<boolean> => {
        const {nodes, relations, containers, profile, formconfig} = stateRef.current;
        const stableid = hasSpine(formconfig, profile) ? nextStableId('node', nodes.map(one => one.stableid)) : newStableId('node');
        const node: VimiNode = {stableid, ...parts};
        const own = original === undefined ? undefined : sizes[original];
        const size = own ?? ownSize(node.label);
        const map = {nodes, relations, containers, profile, formconfig, positions: layout, sizes, routes};
        let place: Point | null = null;
        let patch: LayoutPatch | undefined;
        // A form that arranges itself goes on doing so until somebody places something by hand.
        if (original === undefined && arrangesItself(profile) && !nodes.some(({stableid}) => stored[stableid])) {
            const all = [...nodes, node];
            const positions = computeLayout(all, stored, relations, profile);
            place = standsFree({...map, nodes: all, positions}, node.stableid) ? positions[node.stableid] : null;
        }
        if (!place) {
            place = freePlace({map, size, original, view: canvasRef.current?.visible() ?? null});
            if (!place) {
                // A copy anywhere else would no longer belong to what its original belongs to.
                setError(t('editor:noroom').replace('{$a}', () => node.label));
                return false;
            }
            patch = inPlace({positions: {[node.stableid]: place}, ...(own && {sizes: {[node.stableid]: own}})}, node);
        }
        const create = nodeCreateSpec(node);
        if (!await runOperation(create.type, create.payload, () => undefined, patch)) {
            return false;
        }
        dispatch({kind: 'addNode', node});
        if (patch) {
            patchHere(patch);
        }
        pushHistory({
            undo: [{
                type: 'node_delete', payload: {stableid: node.stableid},
                ...(patch && {layout: {positions: {[node.stableid]: null}, sizes: {[node.stableid]: null}}}),
            }],
            redo: [{...create, ...(patch && {layout: patch})}],
        });
        canvasRef.current?.reveal({x: place.x - size.w / 2, y: place.y - size.h / 2, ...size});
        return true;
    }, [runOperation, layout, stored, sizes, routes, patchHere, inPlace, pushHistory, t]);

    const addNode = useCallback(async () => {
        const label = nodeLabel.trim();
        if (label && await insertNode({type: 'concept', label})) {
            setNodeLabel('');
            tell('added', label);
        }
    }, [insertNode, nodeLabel, tell]);

    const duplicateNode = useCallback(async (stableid: string) => {
        const src = state.nodes.find(n => n.stableid === stableid);
        if (!src) {
            return;
        }
        // A lock belongs to the template, not to a copy of it: who may not lift it
        // could never delete the copy again.
        const mayLock = state.canmanage === true || state.lockmodeforlearners === true;
        const metadatajson = mayLock || !src.metadatajson
            ? src.metadatajson ?? ''
            : writeGroupLocks(src.metadatajson, {move: false, color: false, text: false});
        await insertNode({type: src.type, label: src.label, metadatajson}, stableid);
    }, [insertNode, state.nodes, state.canmanage, state.lockmodeforlearners]);

    // Later on the map stays where it is while it is loaded again: whoever has moved the picture or
    // selected something would otherwise lose it.
    if (loading && state.workspaceid === 0) {
        return <div className="vimipad-editor-loading">{t('editor:loading')}</div>;
    }

    const addNodeControls = (
        <fieldset disabled={disabled} className="vimipad-control">
            <legend className="h6">{t('editor:addnode')}</legend>
            <div className="vimipad-control-line">
                <label className="vimipad-sr-only" htmlFor="vimipad-node-label">{t('editor:nodelabel')}</label>
                <input
                    id="vimipad-node-label"
                    type="text"
                    className="form-control"
                    value={nodeLabel}
                    placeholder={t('editor:nodelabel')}
                    onChange={e => setNodeLabel(e.target.value)}
                />
                <button type="button" className="btn btn-primary" onClick={addNode}>
                    <Icon name={FA.addNode} /> {t('editor:add')}
                </button>
            </div>
        </fieldset>
    );

    const addRelationControls = (
        <fieldset disabled={disabled || state.nodes.length < 2} className="vimipad-control">
            <legend className="h6">{t('editor:addrelation')}</legend>
            <div className="vimipad-control-line">
                <label className="vimipad-sr-only" htmlFor="vimipad-rel-source">{t('editor:subject')}</label>
                <select
                    id="vimipad-rel-source"
                    className="form-control"
                    value={relSource}
                    onChange={e => setRelSource(e.target.value)}
                >
                    <option value="">{t('editor:subject')}</option>
                    {state.nodes.map(n => <option key={n.stableid} value={n.stableid}>{n.label}</option>)}
                </select>
                <input
                    type="text"
                    className="form-control"
                    value={relLabel}
                    placeholder={t('editor:relation')}
                    onChange={e => setRelLabel(e.target.value)}
                />
                <label className="vimipad-sr-only" htmlFor="vimipad-rel-target">{t('editor:object')}</label>
                <select
                    id="vimipad-rel-target"
                    className="form-control"
                    value={relTarget}
                    onChange={e => setRelTarget(e.target.value)}
                >
                    <option value="">{t('editor:object')}</option>
                    {state.nodes.map(n => <option key={n.stableid} value={n.stableid}>{n.label}</option>)}
                </select>
                <button type="button" className="btn btn-primary" onClick={addRelation}>
                    <Icon name={FA.addRelation} /> {t('editor:add')}
                </button>
            </div>
        </fieldset>
    );


    return (
        <div className="vimipad-editor" ref={rootRef}>
            <div className="vimipad-sr-only" role="status" aria-live="polite">{status}</div>
            {error && <div className="alert alert-danger" role="alert">{error}</div>}
            {readonly && (
                <div className="alert alert-info" role="status">{t('editor:readonly')}</div>
            )}
            {state.locked === 1 && (
                <div className="alert alert-warning" role="status">{t('editor:locked')}</div>
            )}
            {state.formunknown && (
                <div className="alert alert-warning vimipad-form-unknown" role="status">
                    {t('editor:formunknown').replace('{$a}', state.profile)}
                </div>
            )}
            <ConstraintBanner status={constraintStatus} t={t} />

            {showViewToggle && view !== 'tools' && (
                <div className="btn-group btn-group-sm mb-2 vimipad-view-toggle" role="group">
                    <button
                        type="button"
                        className={'btn btn-outline-secondary' + (view === 'canvas' ? ' active' : '')}
                        aria-pressed={view === 'canvas'}
                        onClick={() => setView('canvas')}
                    >{t('editor:canvasview')}</button>
                    <button
                        type="button"
                        className={'btn btn-outline-secondary' + (view === 'list' ? ' active' : '')}
                        aria-pressed={view === 'list'}
                        onClick={() => setView('list')}
                    >{t('editor:listview')}</button>
                </div>
            )}

            <div className="vimipad-viewpanel">
            {view === 'tools' ? null : view === 'canvas' ? (
                <>
                    <CanvasView
                        handle={canvasRef}
                        state={state}
                        layout={layout}
                        profile={state.profile}
                        formconfig={state.formconfig}
                        sizes={sizes}
                        routes={routes}
                        disabled={disabled}
                        busy={busy}
                        onNodeMoved={onNodeMoved}
                        onNodeResized={onNodeResized}
                        onChangeStyle={changeNodeStyle}
                        onDuplicateNode={duplicateNode}
                        onCreateRelation={createRelation}
                        onChangeDirection={changeDirection}
                        onChangeRelationType={changeType}
                        onDeleteNode={deleteNode}
                        onDeleteRelation={deleteRelation}
                        onRenameNode={renameNode}
                        onRenameRelation={renameRelation}
                        onUndo={undo}
                        onRedo={redo}
                        canUndo={canUndo}
                        canRedo={canRedo}
                        onTidy={tidy}
                        arrangeBusy={arranging}
                        onExportSvg={exportSvg}
                        onExportPng={exportPng}
                        onExportPdf={exportPdf}
                        embedded={embedded}
                        t={t}
                        isLockedByOther={collab.isLockedByOther}
                        beginEdit={collab.beginEdit}
                        endEdit={collab.endEdit}
                        drawingContainer={drawingContainer}
                        onCreateContainer={createContainer}
                        onDeleteContainer={deleteContainer}
                        onFinishDrawContainer={() => setDrawingContainer(false)}
                        onUpdateContainer={updateContainerGeometry}
                        onRenameContainer={renameContainer}
                        onUpdateContainerStyle={updateContainerStyle}
                        canManage={state.canmanage === true}
                        canLock={state.canmanage === true || state.lockmodeforlearners === true}
                        onToggleDrawContainer={() => setDrawingContainer(v => !v)}
                        lockMode={lockMode}
                        onToggleLockMode={() => setLockMode(v => !v)}
                        onSetElementLock={setElementLock}
                    />
                    {/* The form route for adding concepts and relations without
                      * drawing - the keyboard alternative to drag-and-drop. A
                      * locked map keeps it, greyed out, because editing exists
                      * there and can be unlocked; a read-only view (the gallery,
                      * a teacher viewing a learner's map) can never edit, so the
                      * bar would only be dead controls. */}
                    {!readonly && (
                        <div className="vimipad-controls-row">
                            {addNodeControls}
                            {addRelationControls}
                        </div>
                    )}
                    {!embedded && (
                        <JournalPanel
                            api={api}
                            workspaceid={state.workspaceid}
                            allowPrivate={state.journalallowprivate === true}
                            revision={state.revision}
                            t={t}
                        />
                    )}
                </>
            ) : (
                <>
                    {/* The form route for adding concepts and relations without
                      * drawing - the keyboard alternative to drag-and-drop. A
                      * locked map keeps it, greyed out, because editing exists
                      * there and can be unlocked; a read-only view (the gallery,
                      * a teacher viewing a learner's map) can never edit, so the
                      * bar would only be dead controls. */}
                    {!readonly && (
                        <div className="vimipad-controls-row">
                            {addNodeControls}
                            {addRelationControls}
                        </div>
                    )}
                    <RelationListView
                        state={state}
                        disabled={disabled}
                        enforced={state.canmanage !== true || lockMode}
                        onDeleteRelation={deleteRelation}
                        onRetarget={retarget}
                        onRenameRelation={renameRelation}
                        onRenameNode={readonly ? undefined : renameNode}
                        onDeleteNode={readonly ? undefined : deleteNode}
                        relationTypes={state.formconfig?.relationtypes}
                        onChangeType={changeType}
                        t={t}
                    />
                    {!embedded && (
                        <JournalPanel
                            api={api}
                            workspaceid={state.workspaceid}
                            allowPrivate={state.journalallowprivate === true}
                            revision={state.revision}
                            t={t}
                        />
                    )}
                </>
            )}
            </div>

            {view === 'tools' && (
                <div className="vimipad-tools-panel">
                    <fieldset className="vimipad-control">
                        <legend className="h6">{t('editor:exportdataheading')}</legend>
                        <div className="vimipad-tools mt-2">
                            <a
                                className="btn btn-outline-secondary btn-sm"
                                href={`${exportBase}?cmid=${api.getCmid()}&workspaceid=${state.workspaceid}&format=json`}
                                target="_blank"
                                rel="noopener noreferrer"
                            >{t('editor:exportjson')}</a>
                            <a
                                className="btn btn-outline-secondary btn-sm"
                                href={`${exportBase}?cmid=${api.getCmid()}&workspaceid=${state.workspaceid}&format=xml`}
                                target="_blank"
                                rel="noopener noreferrer"
                            >{t('editor:exportxml')}</a>
                        </div>
                        <p className="text-muted small mt-1">{t('editor:exportdatahint')}</p>
                    </fieldset>
                    <fieldset className="vimipad-control">
                        <legend className="h6">{t('editor:importheading')}</legend>
                        <div className="vimipad-tools mt-2">
                            <input
                                ref={importInputRef}
                                type="file"
                                accept="application/json,application/xml,text/xml,image/svg+xml,.json,.xml,.svg"
                                className="vimipad-hidden-input"
                                onChange={(e) => void onImportFile(e)}
                            />
                            <button
                                type="button"
                                className="btn btn-outline-secondary btn-sm"
                                onClick={() => importInputRef.current?.click()}
                                disabled={busy || readonly || (state.locked === 1 && !importAll)}
                            >
                                {t('editor:import')}
                            </button>
                            <label className="vimipad-import-replace">
                                <input
                                    type="checkbox"
                                    checked={importReplace}
                                    onChange={(e) => {
                                        setImportReplace(e.target.checked);
                                        setPendingImport(null);
                                    }}
                                    disabled={readonly || (state.locked === 1 && !importAll)}
                                />{' '}
                                {t('editor:importreplace')}
                            </label>
                            {importGroups > 0 && !readonly && (
                                <label className="vimipad-import-allgroups">
                                    <input
                                        type="checkbox"
                                        checked={importAll}
                                        onChange={(e) => {
                                            setImportAll(e.target.checked);
                                            setPendingImport(null);
                                        }}
                                    />{' '}
                                    {t('editor:importallgroups')}
                                </label>
                            )}
                        </div>
                        {pendingImport !== null && (
                            <div className="alert alert-warning vimipad-import-confirm mt-2" role="alert">
                                <p>{t('editor:importallreplaceconfirm').replace('{$a}', String(importGroups))}</p>
                                <button
                                    type="button"
                                    className="btn btn-danger btn-sm"
                                    onClick={() => void importIntoAll(pendingImport)}
                                >{t('editor:confirm')}</button>{' '}
                                <button
                                    type="button"
                                    className="btn btn-secondary btn-sm"
                                    onClick={() => setPendingImport(null)}
                                >{t('editor:cancel')}</button>
                            </div>
                        )}
                        {importNote !== '' && (
                            <div className="alert alert-success vimipad-import-done mt-2" role="status">{importNote}</div>
                        )}
                        <p className="text-muted small mt-1">{t('editor:importhint')}</p>
                    </fieldset>
                </div>
            )}
        </div>
    );
}
