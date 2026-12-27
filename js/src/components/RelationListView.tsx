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
 * The relation list view: an equal-rights, keyboard- and mobile-friendly
 * editing surface showing each relation as a subject-relation-object row.
 *
 * Retargeting works two ways, satisfying the accessibility requirement that
 * every drag-and-drop action has a keyboard alternative:
 *  - Keyboard/pointer: dropdowns in an expandable row editor change source or
 *    target, confirmed with a button.
 *  - Pointer enhancement: a node chip can be dropped onto a subject/object cell
 *    (native HTML5 drag-and-drop) to retarget without opening the editor.
 *
 * @module     mod_vimipad/components/RelationListView
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import React, {useState} from 'react';
import {EditorState, labelFor} from '../store/reducer';
import {VimiNode, VimiRelation} from '../types';
import {parseNodeStyle} from '../canvas/node_style';
import {FA, Icon} from '../canvas/icons';
import {isGroupLocked, isAnyLocked} from '../canvas/element_lock';

interface Props {
    state: EditorState;
    disabled: boolean;
    /**
     * Whether template locks are enforced against the current user. A manager
     * authoring a template (lock-mode off) can still edit locked relations here;
     * a learner or a previewing teacher cannot. Mirrors the canvas exactly.
     */
    enforced: boolean;
    onDeleteRelation: (stableid: string) => void;
    onRetarget: (stableid: string, change: {sourceid?: string; targetid?: string}) => void;
    onRenameRelation: (stableid: string, label: string) => void;
    /** Relation types offered by the active profile (e.g. ['support','attack']). */
    relationTypes?: string[];
    /** Set a relation's type; enables the per-row type selector. */
    onChangeType?: (stableid: string, type: string) => void;
    t: (key: string) => string;
}

const DND_MIME = 'application/x-vimipad-node';

/**
 * Render the relation table with per-row retarget editing.
 *
 * @param props Component props.
 * @returns The rendered list view.
 */
/**
 * The role marker shown before a node's name in the list.
 *
 * A stock-and-flow map is read as much from the list as from the canvas, where
 * the symbols are not visible, so the role is spelled out: "[Stock] Inventory".
 * Nodes without a role render unchanged.
 *
 * @param node The node to label.
 * @returns The prefix, or an empty string.
 */
function nodeRolePrefix(node: VimiNode): string {
    const role = parseNodeStyle(node.metadatajson).systemtype;
    return role ? `[${role.charAt(0).toUpperCase()}${role.slice(1)}] ` : '';
}

export function RelationListView(props: Props): React.ReactElement {
    const {state, disabled, enforced, onDeleteRelation, onRetarget, onRenameRelation,
        relationTypes, onChangeType, t} = props;
    const [editing, setEditing] = useState<string | null>(null);
    // Typed relations (support/attack) are offered only when the profile
    // declares more than the single default 'link' type.
    const typeChoices = (relationTypes ?? []).filter(rt => rt !== 'link');
    const showTypes = Boolean(onChangeType) && typeChoices.length > 0;

    if (state.relations.length === 0) {
        return <p className="text-muted">{t('editor:norelations')}</p>;
    }

    const nodeOptions = state.nodes.map(n =>
        <option key={n.stableid} value={n.stableid}>{n.label}</option>);

    // A double arrow (direction 2) shows as two connected entries (A->B and B->A)
    // sharing one underlying relation and its label.
    const rows: {rel: VimiRelation; reversed: boolean}[] = [];
    state.relations.forEach(rel => {
        rows.push({rel, reversed: false});
        if (rel.direction === 2) {
            rows.push({rel, reversed: true});
        }
    });

    const handleDrop = (event: React.DragEvent, apply: (id: string) => void) => {
        event.preventDefault();
        const dropped = event.dataTransfer.getData(DND_MIME);
        if (dropped) {
            apply(dropped);
        }
    };

    const allowDrop = (event: React.DragEvent) => {
        if (!disabled && event.dataTransfer.types.includes(DND_MIME)) {
            event.preventDefault();
        }
    };

    return (
        <div className="vimipad-listview">
            <h3 className="h6 vimipad-listview-heading">{t('editor:conceptsandrelations')}</h3>
            <div className="vimipad-node-box" aria-label={t('editor:concepts')}>
                <span className="vimipad-node-box-label text-muted small">{t('editor:concepts')}</span>
                <ul className="vimipad-node-chips list-inline mb-0" aria-label={t('editor:dragnodes')}>
                    {state.nodes.map(n => (
                        <li
                            key={n.stableid}
                            className="list-inline-item badge bg-secondary text-dark"
                            draggable={!disabled}
                            onDragStart={e => e.dataTransfer.setData(DND_MIME, n.stableid)}
                        >
                            {nodeRolePrefix(n)}{n.label}
                        </li>
                    ))}
                </ul>
            </div>

            <table className="table table-sm vimipad-relation-list">
                <caption className="vimipad-sr-only">{t('editor:relations')}</caption>
                <thead>
                    <tr>
                        <th scope="col">{t('editor:subject')}</th>
                        <th scope="col">{t('editor:relation')}</th>
                        <th scope="col">{t('editor:object')}</th>
                        <th scope="col"><span className="vimipad-sr-only">{t('editor:actions')}</span></th>
                    </tr>
                </thead>
                <tbody>
                    {rows.map(({rel, reversed}) => {
                        const isEd = editing === rel.stableid;
                        const srcId = reversed ? rel.targetid : rel.sourceid;
                        const tgtId = reversed ? rel.sourceid : rel.targetid;
                        const onSrc = (id: string) =>
                            onRetarget(rel.stableid, reversed ? {targetid: id} : {sourceid: id});
                        const onTgt = (id: string) =>
                            onRetarget(rel.stableid, reversed ? {sourceid: id} : {targetid: id});
                        // For a double arrow the relation spans both rows: the forward row
                        // renders the merged, vertically centred cell; the reversed row omits it.
                        const doubled = rel.direction === 2;
                        const relSpan = doubled && !reversed;
                        const relSkip = doubled && reversed;
                        // Locks must not be bypassable from the list view. They
                        // only bind when enforcement is active for this user
                        // (learner, or teacher previewing with lock-mode on), so
                        // a teacher authoring a template can still edit here.
                        // Locked controls are shown *disabled* rather than hidden,
                        // so an editor can see that the row is locked.
                        const moveLocked = enforced && isGroupLocked(rel.metadatajson, 'move');
                        const textLocked = enforced && isGroupLocked(rel.metadatajson, 'text');
                        const anyLocked = enforced && isAnyLocked(rel.metadatajson);
                        const lockTitle = t('editor:elementlocked');
                        return (
                            <tr key={`${rel.stableid}-${reversed ? 'r' : 'f'}`}>
                                <td
                                    onDragOver={moveLocked ? undefined : allowDrop}
                                    onDrop={moveLocked ? undefined : (e => handleDrop(e, onSrc))}
                                >
                                    {isEd ? (
                                        <select
                                            className="form-control form-control-sm"
                                            aria-label={t('editor:subject')}
                                            value={srcId}
                                            disabled={disabled || moveLocked}
                                            title={moveLocked ? lockTitle : undefined}
                                            onChange={e => onSrc(e.target.value)}
                                        >{nodeOptions}</select>
                                    ) : labelFor(state, srcId)}
                                </td>
                                {!relSkip && (
                                    <td
                                        rowSpan={relSpan ? 2 : undefined}
                                        className={relSpan ? 'align-middle' : undefined}
                                    >
                                        {isEd ? (
                                            <input
                                                key={rel.stableid}
                                                type="text"
                                                className="form-control form-control-sm"
                                                defaultValue={rel.label}
                                                disabled={disabled || textLocked}
                                                title={textLocked ? lockTitle : undefined}
                                                placeholder={t('editor:relation')}
                                                aria-label={t('editor:relation')}
                                                onBlur={e => {
                                                    if (!textLocked && e.target.value !== rel.label) {
                                                        onRenameRelation(rel.stableid, e.target.value);
                                                    }
                                                }}
                                            />
                                        ) : <em>{rel.label || rel.type}</em>}
                                    </td>
                                )}
                                <td
                                    onDragOver={moveLocked ? undefined : allowDrop}
                                    onDrop={moveLocked ? undefined : (e => handleDrop(e, onTgt))}
                                >
                                    {isEd ? (
                                        <select
                                            className="form-control form-control-sm"
                                            aria-label={t('editor:object')}
                                            value={tgtId}
                                            disabled={disabled || moveLocked}
                                            title={moveLocked ? lockTitle : undefined}
                                            onChange={e => onTgt(e.target.value)}
                                        >{nodeOptions}</select>
                                    ) : labelFor(state, tgtId)}
                                </td>
                                {!relSkip && (
                                <td
                                    className="text-end vimipad-relation-actions"
                                    rowSpan={relSpan ? 2 : undefined}
                                >
                                    {anyLocked && (
                                        <Icon name={FA.lock} title={lockTitle} className="text-muted me-1" />
                                    )}
                                    {showTypes && !relSkip && (
                                        <select
                                            className="form-select form-select-sm custom-select custom-select-sm me-1 vimipad-reltype-select"
                                            style={{width: 'auto', display: 'inline-block'}}
                                            disabled={disabled || moveLocked}
                                            title={t('editor:relationtype')}
                                            aria-label={t('editor:relationtype')}
                                            value={typeChoices.includes(rel.type) ? rel.type : typeChoices[0]}
                                            onChange={e => onChangeType?.(rel.stableid, e.target.value)}
                                        >
                                            {typeChoices.map(rt => (
                                                <option key={rt} value={rt}>{t(`editor:reltype_${rt}`)}</option>
                                            ))}
                                        </select>
                                    )}
                                    {isEd ? (
                                        <button
                                            type="button"
                                            className="btn btn-sm btn-success me-1"
                                            disabled={disabled}
                                            title={t('editor:confirm')}
                                            aria-label={t('editor:confirm')}
                                            onClick={() => setEditing(null)}
                                        >
                                            <Icon name={FA.confirm} />
                                        </button>
                                    ) : (
                                        <button
                                            type="button"
                                            className="btn btn-sm btn-outline-secondary me-1"
                                            disabled={disabled || textLocked}
                                            title={textLocked ? lockTitle : t('editor:reledit')}
                                            aria-label={t('editor:reledit')}
                                            onClick={() => setEditing(rel.stableid)}
                                        >
                                            <Icon name={FA.edit} />
                                        </button>
                                    )}
                                    <button
                                        type="button"
                                        className="btn btn-sm btn-outline-secondary me-1"
                                        disabled={disabled || moveLocked}
                                        title={moveLocked ? lockTitle : t('editor:reverse')}
                                        aria-label={t('editor:reverse')}
                                        onClick={() => onRetarget(rel.stableid,
                                            {sourceid: rel.targetid, targetid: rel.sourceid})}
                                    >
                                        <Icon name={FA.reverse} />
                                    </button>
                                    <button
                                        type="button"
                                        className="btn btn-sm btn-outline-danger"
                                        disabled={disabled || anyLocked}
                                        title={anyLocked ? lockTitle : t('editor:deleterelation')}
                                        onClick={() => onDeleteRelation(rel.stableid)}
                                        aria-label={t('editor:deleterelation')}
                                    >
                                        &times;
                                    </button>
                                </td>
                                )}
                            </tr>
                        );
                    })}
                </tbody>
            </table>
        </div>
    );
}
