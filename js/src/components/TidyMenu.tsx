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
 * The menu for tidying up: gently or anew, the whole map or what is selected.
 *
 * @module     mod_vimipad/components/TidyMenu
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import React, {useCallback, useRef, useState} from 'react';
import {FA, Icon} from '../canvas/icons';
import {useDismiss} from '../hooks/use_dismiss';

/** How to tidy up, and how much of the map. */
export type TidyRequest = (mode: 'gentle' | 'rebuild', reach: 'all' | 'selection') => void;

interface Props {
    disabled: boolean;
    /** Whether the form of the map says how to tidy it up. */
    available: boolean;
    /** How many elements are selected. */
    selected: number;
    onTidy: TidyRequest;
    t: (key: string) => string;
}

const MODES = [['gentle', 'editor:tidygentle', 'editor:tidygentlehint'], ['rebuild', 'editor:tidyrebuild', 'editor:tidyrebuildhint']] as const;

/**
 * Render the button and its menu.
 *
 * @param props Component props.
 * @returns The menu.
 */
export function TidyMenu(props: Props): React.ReactElement {
    const {disabled, available, selected, onTidy, t} = props;
    const [open, setOpen] = useState(false);
    const ref = useRef<HTMLDivElement>(null);
    const close = useCallback(() => setOpen(false), []);
    useDismiss(ref, open, close);
    const buttons = (): HTMLButtonElement[] =>
        [...(ref.current?.querySelectorAll<HTMLButtonElement>('[role="menuitem"]:not(:disabled)') ?? [])];

    const onKeyDown = (event: React.KeyboardEvent): void => {
        const all = buttons();
        const at = all.indexOf(document.activeElement as HTMLButtonElement);
        const to: Record<string, number> = {
            ArrowDown: (at + 1) % all.length, ArrowUp: (at - 1 + all.length) % all.length, Home: 0, End: all.length - 1,
        };
        if (open && event.key in to && all.length > 0) {
            event.preventDefault();
            all[to[event.key]].focus();
        } else if (event.key === 'Escape' && open) {
            ref.current?.querySelector('button')?.focus();
        }
    };

    return (
        <div className="vimipad-tidy" ref={ref} onKeyDown={onKeyDown}>
            <button
                type="button"
                className="btn btn-light vimipad-canvas-action"
                onClick={() => setOpen(o => !o)}
                disabled={disabled}
                aria-haspopup="menu"
                aria-expanded={open}
                title={t('editor:tidy')}
                aria-label={t('editor:tidy')}
            >
                <Icon name={FA.reArrange} />
            </button>
            {open && (
                <div className="vimipad-export-menu vimipad-tidy-menu" role="menu" aria-label={t('editor:tidy')}>
                    {!available && <p className="vimipad-tidy-note" role="note">{t('editor:tidynorules')}</p>}
                    {available && MODES.map(([mode, name, hint]) => (
                        <div key={mode} role="group" aria-label={t(name)}>
                            <div className="vimipad-tidy-mode" aria-hidden="true">{t(name)}</div>
                            <div className="vimipad-tidy-note">{t(hint)}</div>
                            {(['all', 'selection'] as const).map(reach => (
                                <button
                                    key={reach}
                                    type="button"
                                    role="menuitem"
                                    className={`vimipad-tidy-${mode}-${reach}`}
                                    disabled={reach === 'selection' && selected === 0}
                                    onClick={() => { close(); onTidy(mode, reach); }}
                                >
                                    {reach === 'all' ? t('editor:tidyall')
                                        : t('editor:tidyselection').replace('{$a}', String(selected))}
                                </button>
                            ))}
                        </div>
                    ))}
                    {available && selected === 0 && <p className="vimipad-tidy-note">{t('editor:selecthint')}</p>}
                </div>
            )}
        </div>
    );
}
