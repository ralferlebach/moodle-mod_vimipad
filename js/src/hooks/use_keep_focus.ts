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
 * A hook that gives the focus back after the controls were switched off for a
 * moment.
 *
 * While an edit is on its way to the server every control is disabled, and a
 * browser takes the focus away from a control that is disabled. Whoever works
 * with the keyboard or a screen reader would start at the top of the page again
 * after each concept.
 *
 * @module     mod_vimipad/hooks/use_keep_focus
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {RefObject, useEffect, useRef} from 'react';

/**
 * Remember which control has the focus, and focus it again once the controls work.
 *
 * @param root The element whose controls are watched.
 * @param disabled Whether the controls are switched off at the moment.
 * @param fallback Where to go if the control is gone, such as the button of a
 *     deleted row. Nothing happens if this element does not exist either.
 */
export function useKeepFocus(root: RefObject<HTMLElement>, disabled: boolean, fallback: string): void {
    const last = useRef<HTMLElement | null>(null);

    useEffect(() => {
        const onFocusIn = (event: FocusEvent): void => {
            const target = event.target as HTMLElement;
            last.current = root.current?.contains(target) ? target : null;
        };
        const onFocusOut = (event: FocusEvent): void => {
            const target = event.target as HTMLElement;
            // Somebody clicked beside the controls: leave the focus alone. A control that
            // was switched off or removed lost it without anybody wanting that.
            if (!(event.relatedTarget instanceof Element) && target.isConnected && !target.matches(':disabled')) {
                last.current = null;
            }
        };
        document.addEventListener('focusin', onFocusIn);
        document.addEventListener('focusout', onFocusOut);
        return () => {
            document.removeEventListener('focusin', onFocusIn);
            document.removeEventListener('focusout', onFocusOut);
        };
    }, [root]);

    useEffect(() => {
        const wanted = last.current;
        const active = document.activeElement;
        if (disabled || !wanted || (active && active !== document.body && active !== wanted)) {
            return;
        }
        const target = wanted.isConnected ? wanted : root.current?.querySelector<HTMLElement>(fallback);
        target?.focus({preventScroll: true});
    }, [root, disabled, fallback]);
}
