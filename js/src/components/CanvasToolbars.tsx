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
 * The buttons above the canvas: history, arranging, drawing containers and export on the left,
 * lock mode and full view on the right.
 *
 * @module     mod_vimipad/components/CanvasToolbars
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import React, {useCallback, useRef, useState} from 'react';
import {FA, Icon} from '../canvas/icons';
import {useDismiss} from '../hooks/use_dismiss';

interface Props {
    disabled: boolean;
    t: (key: string) => string;
    onUndo?: () => void;
    onRedo?: () => void;
    canUndo?: boolean;
    canRedo?: boolean;
    onReArrange?: () => void;
    arrangeBusy?: boolean;
    /** Switch the tool for drawing containers. Without it there is no such button. */
    onToggleDrawContainer?: () => void;
    drawingContainer?: boolean;
    /** Embedded mode: no export. */
    embedded?: boolean;
    onExportSvg?: () => void;
    onExportPng?: () => void;
    onExportPdf?: () => void;
    /** Switch the lock mode. Without it there is no such button. */
    onToggleLockMode?: () => void;
    lockMode?: boolean;
    /** Whether the canvas fills the screen. */
    expanded: boolean;
    onToggleFullview: () => Promise<void>;
}

/**
 * Render the two toolbars.
 *
 * @param props Component props.
 * @returns The toolbars.
 */
export function CanvasToolbars(props: Props): React.ReactElement {
    const {
        disabled, t, onUndo, onRedo, canUndo, canRedo, onReArrange, arrangeBusy,
        onExportSvg, onExportPng, onExportPdf, expanded,
    } = props;
    // Export dropdown (controlled; robust across browsers, unlike <details>).
    const [exportOpen, setExportOpen] = useState(false);
    const exportRef = useRef<HTMLDivElement>(null);
    const closeExport = useCallback(() => setExportOpen(false), []);
    useDismiss(exportRef, exportOpen, closeExport);

    return (
        <>
            <div className="vimipad-canvas-actions" role="toolbar" aria-label={t('editor:actions')}>
                <button
                    type="button"
                    className="btn btn-light vimipad-canvas-action"
                    onClick={() => onUndo?.()}
                    disabled={disabled || !canUndo}
                    title={t('editor:undo')}
                    aria-label={t('editor:undo')}
                >
                    <Icon name={FA.undo} />
                </button>
                <button
                    type="button"
                    className="btn btn-light vimipad-canvas-action"
                    onClick={() => onRedo?.()}
                    disabled={disabled || !canRedo}
                    title={t('editor:redo')}
                    aria-label={t('editor:redo')}
                >
                    <Icon name={FA.redo} />
                </button>
                <button
                    type="button"
                    className="btn btn-light vimipad-canvas-action"
                    onClick={() => onReArrange?.()}
                    disabled={disabled || arrangeBusy}
                    title={t('editor:rearrange')}
                    aria-label={t('editor:rearrange')}
                >
                    <Icon name={FA.reArrange} />
                </button>
                {props.onToggleDrawContainer && (
                    <button
                        type="button"
                        className={`btn btn-light vimipad-canvas-action${props.drawingContainer ? ' active' : ''}`}
                        onClick={() => props.onToggleDrawContainer?.()}
                        disabled={disabled}
                        aria-pressed={props.drawingContainer === true}
                        title={props.drawingContainer ? t('editor:drawcontainerdone') : t('editor:drawcontainer')}
                        aria-label={props.drawingContainer ? t('editor:drawcontainerdone') : t('editor:drawcontainer')}
                    >
                        <Icon name={FA.container} />
                    </button>
                )}
                {!expanded && !props.embedded && (
                    <div className="vimipad-export" ref={exportRef}>
                        <button
                            type="button"
                            className="btn btn-light vimipad-canvas-action"
                            onClick={() => setExportOpen((o) => !o)}
                            aria-haspopup="menu"
                            aria-expanded={exportOpen}
                            title={t('editor:export')}
                            aria-label={t('editor:export')}
                        >
                            <Icon name={FA.export} />
                        </button>
                        {exportOpen && (
                            <div className="vimipad-export-menu" role="menu">
                                <button
                                    type="button"
                                    role="menuitem"
                                    className="vimipad-export-item"
                                    onClick={() => { onExportSvg?.(); setExportOpen(false); }}
                                >SVG</button>
                                <button
                                    type="button"
                                    role="menuitem"
                                    className="vimipad-export-item"
                                    onClick={() => { onExportPng?.(); setExportOpen(false); }}
                                >PNG</button>
                                <button
                                    type="button"
                                    role="menuitem"
                                    className="vimipad-export-item"
                                    onClick={() => { onExportPdf?.(); setExportOpen(false); }}
                                >PDF</button>
                            </div>
                        )}
                    </div>
                )}
            </div>
            <div
                className="vimipad-canvas-actions vimipad-canvas-actions--right"
                role="toolbar"
                aria-label={t('editor:actions')}
            >
                {props.onToggleLockMode && (
                    <button
                        type="button"
                        className={`btn btn-light vimipad-canvas-action${props.lockMode ? ' active' : ''}`}
                        onClick={() => props.onToggleLockMode?.()}
                        aria-pressed={props.lockMode === true}
                        title={t('editor:lockmode')}
                        aria-label={t('editor:lockmode')}
                    >
                        <Icon name={props.lockMode ? FA.lock : FA.unlock} />
                    </button>
                )}
                <button
                    type="button"
                    className="btn btn-light vimipad-canvas-fullview vimipad-canvas-action"
                    onClick={() => { void props.onToggleFullview(); }}
                    title={expanded ? t('editor:normalview') : t('editor:fullview')}
                    aria-label={expanded ? t('editor:normalview') : t('editor:fullview')}
                    aria-pressed={expanded}
                >
                    <Icon name={expanded ? FA.compress : FA.expand} />
                </button>
            </div>
        </>
    );
}
