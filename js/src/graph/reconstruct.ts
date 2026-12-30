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
 * Client-side incremental reconstruction of a map from its operation log.
 *
 * Mirrors the server's reconstruction_service, so that the player can work out
 * every picture of a film from the steps it has got once (see graph/film).
 *
 * @module     mod_vimipad/graph/reconstruct
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {VimiNode, VimiRelation, VimiContainer} from '../types';

/** One operation as returned by the get_operations web service. */
export interface Operation {
    revision: number;
    operationtype: string;
    payloadjson: string;
}

/** A reconstructed, surviving state: the three live element lists. */
export interface ReconstructedState {
    nodes: VimiNode[];
    relations: VimiRelation[];
    containers: VimiContainer[];
}

/** Internal accumulator entry: an element plus a soft-delete flag. */
interface Tracked<T> {
    value: T;
    deleted: boolean;
}

/** The mutable accumulator the fold operates on. */
export interface Accumulator {
    nodes: Map<string, Tracked<VimiNode>>;
    relations: Map<string, Tracked<VimiRelation & {sourceid: string; targetid: string}>>;
    containers: Map<string, Tracked<VimiContainer>>;
}

/**
 * Begin with a map that is there already.
 *
 * @param state The map.
 * @returns The accumulator.
 */
export function accumulatorOf(state: ReconstructedState): Accumulator {
    const track = <T extends {stableid: string}>(list: T[]): Map<string, Tracked<T>> =>
        new Map(list.map(value => [value.stableid, {value: {...value}, deleted: false}]));
    return {nodes: track(state.nodes), relations: track(state.relations), containers: track(state.containers)};
}

/**
 * Apply an operation as it was stored. One that cannot be read is skipped, as on the server.
 *
 * @param acc The accumulator (mutated in place).
 * @param type The operation type.
 * @param payloadjson The payload.
 */
export function applyOperation(acc: Accumulator, type: string, payloadjson: string): void {
    let payload: unknown;
    try {
        payload = JSON.parse(payloadjson);
    } catch {
        return;
    }
    if (payload && typeof payload === 'object') {
        applyOne(acc, type, payload as Record<string, unknown>);
    }
}

/**
 * Apply a single operation to the accumulator, mirroring the server's apply().
 *
 * @param acc The accumulator (mutated in place).
 * @param type The operation type.
 * @param payload The decoded payload.
 */
function applyOne(acc: Accumulator, type: string, payload: Record<string, unknown>): void {
    const id = (payload.stableid as string) ?? '';
    switch (type) {
        case 'node_create':
            acc.nodes.set(id, {
                value: {
                    stableid: id,
                    type: (payload.type as string) ?? 'concept',
                    label: (payload.label as string) ?? '',
                    content: (payload.content as string) ?? '',
                    contentformat: 1,
                    metadatajson: (payload.metadatajson as string) ?? '',
                },
                deleted: false,
            });
            break;
        case 'node_update': {
            const n = acc.nodes.get(id);
            if (n) {
                for (const field of ['label', 'type', 'content', 'metadatajson'] as const) {
                    if (field in payload) {
                        (n.value as unknown as Record<string, unknown>)[field] = payload[field];
                    }
                }
            }
            break;
        }
        case 'node_delete': {
            const n = acc.nodes.get(id);
            if (n) {
                n.deleted = true;
            }
            // Relations touching a deleted node are deleted too.
            for (const rel of acc.relations.values()) {
                if (rel.value.sourceid === id || rel.value.targetid === id) {
                    rel.deleted = true;
                }
            }
            break;
        }
        case 'relation_create':
            acc.relations.set(id, {
                value: {
                    stableid: id,
                    sourceid: (payload.sourceid as string) ?? '',
                    targetid: (payload.targetid as string) ?? '',
                    type: (payload.type as string) ?? 'link',
                    label: (payload.label as string) ?? '',
                    direction: payload.direction !== undefined ? Number(payload.direction) : 1,
                    metadatajson: (payload.metadatajson as string) ?? '',
                },
                deleted: false,
            });
            break;
        case 'relation_update': {
            const r = acc.relations.get(id);
            if (r) {
                for (const field of ['label', 'type', 'direction', 'metadatajson'] as const) {
                    if (field in payload) {
                        (r.value as unknown as Record<string, unknown>)[field] = payload[field];
                    }
                }
            }
            break;
        }
        case 'relation_delete': {
            const r = acc.relations.get(id);
            if (r) {
                r.deleted = true;
            }
            break;
        }
        case 'relation_retarget': {
            const r = acc.relations.get(id);
            if (r) {
                if (payload.newsource) {
                    r.value.sourceid = payload.newsource as string;
                }
                if (payload.newtarget) {
                    r.value.targetid = payload.newtarget as string;
                }
            }
            break;
        }
        case 'container_create':
            acc.containers.set(id, {
                value: {
                    stableid: id,
                    type: (payload.type as string) ?? 'group',
                    label: (payload.label as string) ?? '',
                    geometryjson: (payload.geometryjson as string) ?? '',
                    metadatajson: (payload.metadatajson as string) ?? '',
                },
                deleted: false,
            });
            break;
        case 'container_update': {
            const c = acc.containers.get(id);
            if (c) {
                for (const field of ['type', 'label', 'geometryjson', 'metadatajson'] as const) {
                    if (field in payload) {
                        (c.value as unknown as Record<string, unknown>)[field] = payload[field];
                    }
                }
            }
            break;
        }
        case 'arrange':
            for (const entry of (Array.isArray(payload.containers) ? payload.containers : []) as VimiContainer[]) {
                const c = acc.containers.get(entry.stableid);
                if (c) {
                    c.value.geometryjson = entry.geometryjson;
                }
            }
            break;
        case 'container_delete': {
            const c = acc.containers.get(id);
            if (c) {
                c.deleted = true;
            }
            break;
        }
        default:
            // Unknown/irrelevant operation types (memberships, etc.) do not
            // affect the rendered graph and are ignored, as on the server.
            break;
    }
}

/**
 * Produce the surviving snapshot from the accumulator: live nodes, live
 * relations whose endpoints both still exist, and live containers. Mirrors the
 * server's surviving-element filter exactly.
 *
 * Each element is shallow-copied into the frame so a frame is an immutable
 * historical snapshot: later operations mutate the accumulator's objects in
 * place, and without the copy an earlier frame would alias — and so retroactively
 * show — a later revision's content. A shallow copy is a complete copy here
 * because every element field is a primitive (metadatajson / geometryjson are
 * JSON *strings*, not nested objects); if a nested-object field is ever added,
 * this must become a deeper clone.
 *
 * @param acc The accumulator.
 * @returns The reconstructed surviving state, with copied elements.
 */
export function survivors(acc: Accumulator): ReconstructedState {
    const nodes: VimiNode[] = [];
    for (const n of acc.nodes.values()) {
        if (!n.deleted) {
            nodes.push({...n.value});
        }
    }
    const relations: VimiRelation[] = [];
    for (const r of acc.relations.values()) {
        if (r.deleted) {
            continue;
        }
        const src = acc.nodes.get(r.value.sourceid);
        const tgt = acc.nodes.get(r.value.targetid);
        if (src && !src.deleted && tgt && !tgt.deleted) {
            relations.push({...r.value});
        }
    }
    const containers: VimiContainer[] = [];
    for (const c of acc.containers.values()) {
        if (!c.deleted) {
            containers.push({...c.value});
        }
    }
    return {nodes, relations, containers};
}

/**
 * Reconstruct the surviving state at a single revision by folding all
 * operations with revision <= target.
 *
 * @param operations The operation log (revision-ascending).
 * @param revision The target revision (inclusive).
 * @returns The reconstructed surviving state.
 */
export function reconstructAt(operations: Operation[], revision: number): ReconstructedState {
    const acc = accumulatorOf({nodes: [], relations: [], containers: []});
    for (const op of operations) {
        if (op.revision > revision) {
            break;
        }
        applyOperation(acc, op.operationtype, op.payloadjson);
    }
    return survivors(acc);
}

/**
 * Deep-clone an accumulator so a checkpoint is an immutable snapshot that later
 * in-place mutations cannot alter. Each tracked value is shallow-copied, which
 * is complete because element fields are primitives (see survivors()).
 *
 * @param acc The accumulator to clone.
 * @returns An independent copy.
 */
export function cloneAccumulator(acc: Accumulator): Accumulator {
    const clone: Accumulator = {nodes: new Map(), relations: new Map(), containers: new Map()};
    for (const [k, v] of acc.nodes) {
        clone.nodes.set(k, {value: {...v.value}, deleted: v.deleted});
    }
    for (const [k, v] of acc.relations) {
        clone.relations.set(k, {value: {...v.value}, deleted: v.deleted});
    }
    for (const [k, v] of acc.containers) {
        clone.containers.set(k, {value: {...v.value}, deleted: v.deleted});
    }
    return clone;
}
