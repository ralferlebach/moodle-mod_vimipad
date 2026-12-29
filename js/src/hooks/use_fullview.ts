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
 * Show an element on the whole screen, and leave that again.
 *
 * @module     mod_vimipad/hooks/use_fullview
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {RefObject, useCallback, useEffect, useState} from 'react';

/** What the full view offers to the component that has it. */
export interface Fullview {
    /** Whether the element fills the screen, by either way. */
    expanded: boolean;
    /** Whether it does so as an overlay of the page, which needs a class on the element. */
    fallback: boolean;
    /** Switch between normal and full view. */
    toggle: () => Promise<void>;
}

/**
 * The full view of an element.
 *
 * @param wrapRef The element.
 * @returns Its state and the switch.
 */
export function useFullview(wrapRef: RefObject<HTMLDivElement | null>): Fullview {
    // Full-page canvas view. Native Fullscreen API is used when available (robust
    // against ancestors with transform/overflow that break position:fixed); a
    // fixed-overlay fallback covers the rare case where it is unavailable.
    const [nativeFs, setNativeFs] = useState(false);
    const [fallbackFs, setFallbackFs] = useState(false);
    const expanded = nativeFs || fallbackFs;

    useEffect(() => {
        const onChange = (): void => setNativeFs(Boolean(document.fullscreenElement));
        document.addEventListener('fullscreenchange', onChange);
        return () => document.removeEventListener('fullscreenchange', onChange);
    }, []);

    const toggleFullview = useCallback(async () => {
        if (document.fullscreenElement) {
            await document.exitFullscreen();
            return;
        }
        if (fallbackFs) {
            setFallbackFs(false);
            return;
        }
        const el = wrapRef.current;
        if (el && el.requestFullscreen) {
            try {
                await el.requestFullscreen();
                return;
            } catch (e) {
                // Native request refused; use the CSS overlay fallback instead.
            }
        }
        setFallbackFs(true);
    }, [fallbackFs, wrapRef]);

    // Escape leaves the fallback overlay (native fullscreen handles Escape itself).
    useEffect(() => {
        if (!fallbackFs) {
            return undefined;
        }
        const onKey = (event: KeyboardEvent): void => {
            if (event.key === 'Escape') {
                setFallbackFs(false);
            }
        };
        document.addEventListener('keydown', onKey);
        return () => document.removeEventListener('keydown', onKey);
    }, [fallbackFs]);

    return {expanded, fallback: fallbackFs, toggle: toggleFullview};
}
