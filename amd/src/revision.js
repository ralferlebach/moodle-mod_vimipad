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
 * Journal revision-viewer bootstrap for mod_vimipad.
 *
 * Wires the "show editing state" buttons in the Journal & submission tab to the
 * read-only revision viewer exported by the bundled editor. Kept separate from
 * the editor bootstrap so a problem here cannot affect the editor itself.
 *
 * @module     mod_vimipad/revision
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {get_strings as getStrings} from 'core/str';
import Notification from 'core/notification';
import {STRING_KEYS as EDITOR_KEYS} from 'mod_vimipad/editor_strings';
import {load as loadTransport} from 'mod_vimipad/transport';

/**
 * Strings the read-only viewer may render: all of the editor's, whose canvas and
 * relation list it shows, plus its own. A shorter list left the ids of the
 * missing ones on the page.
 *
 * @type {string[]}
 */
const STRING_KEYS = [
    ...EDITOR_KEYS,
    'journal:revisiontitle',
    'revision:play', 'revision:pause', 'revision:playtitle', 'revision:scrubber',
    'revision:speed',
    'revision:historyincomplete',
    'revision:from', 'revision:to', 'revision:start', 'revision:now', 'revision:refresh',
    'revision:first', 'revision:back', 'revision:forward', 'revision:last', 'revision:restart', 'revision:step',
    'revision:pauses', 'revision:pauseflexible', 'revision:pauseshint',
    'revision:still', 'revision:contentgap', 'revision:layoutgap',
    'revision:person', 'revision:elements',
    'revision:act_create', 'revision:act_change', 'revision:act_delete', 'revision:act_layout',
    'revision:act_arrange', 'revision:act_import', 'revision:act_undo', 'revision:act_redo',
    'states:kept', 'states:submission',
];

/**
 * Load the viewer strings and return a key → text map.
 *
 * @returns {Promise<Object.<string, string>>} Resolved strings.
 */
const loadStrings = async() => {
    const requests = STRING_KEYS.map((key) => ({key, component: 'mod_vimipad'}));
    const values = await getStrings(requests);
    const map = {};
    STRING_KEYS.forEach((key, index) => {
        map[key] = values[index];
    });
    return map;
};

/**
 * Load the prebuilt editor module and make sure that it can do what is needed.
 *
 * @param {string[]} needed The names of its functions.
 * @returns {Promise<Object.<string, function(HTMLElement, Object): void>>} The API.
 */
const loadViewer = (needed) => new Promise((resolve, reject) => {
    require(['mod_vimipad/editor_lazy'], (module) => {
        const editor = module && module.default ? module.default : module;
        if (editor && needed.every((name) => typeof editor[name] === 'function')) {
            resolve(editor);
        } else {
            reject(new Error(`ViMi Pad editor module did not expose ${needed.join('()/')}().`));
        }
    }, reject);
});

/**
 * Wire the buttons that show a state of a map or play how it came about.
 *
 * @param {number} cmid The course module id.
 * @returns {Promise<void>}
 */
export const init = async(cmid) => {
    const buttons = Array.prototype.slice.call(document.querySelectorAll('[data-vimipad-revision]'));
    const playButtons = Array.prototype.slice.call(document.querySelectorAll('[data-vimipad-play]'));
    const container = document.getElementById('vimipad-revision-viewer');
    if ((buttons.length === 0 && playButtons.length === 0) || !container) {
        return;
    }

    // The buttons react from the start. What they need is on its way, and a click waits for it.
    const loaded = Promise.all([loadStrings(), loadViewer(['mountRevision', 'mountPlayer']), loadTransport()]);
    const onClick = (button, mount) => button.addEventListener('click', async() => {
        try {
            const [strings, editor, callService] = await loaded;
            mount(editor, {
                cmid,
                workspaceid: parseInt(button.dataset.workspaceid || '0', 10),
                callService,
                getString: (key) => strings[key] ?? key,
            });
            container.scrollIntoView({behavior: 'smooth', block: 'nearest'});
        } catch (error) {
            Notification.exception(error);
        }
    });

    buttons.forEach((button) => onClick(button, (editor, options) => editor.mountRevision(container, {
        ...options,
        revision: parseInt(button.dataset.vimipadRevision || '0', 10),
    })));
    playButtons.forEach((button) => onClick(button, (editor, options) => editor.mountPlayer(container, {
        ...options,
        from: button.dataset.vimipadPlayFrom,
        to: button.dataset.vimipadPlay,
    })));
    try {
        await loaded;
    } catch (error) {
        Notification.exception(error);
    }
};

/**
 * Draw the maps that the page has been given with the forms that refer to them.
 *
 * Nothing is fetched: what is drawn is what the server read when it made the page, and
 * the state that a form names belongs to exactly this.
 *
 * @returns {Promise<void>}
 */
export const show = async() => {
    const places = Array.from(document.querySelectorAll('[data-vimipad-shownmap]'));
    try {
        const [strings, editor] = await Promise.all([loadStrings(), loadViewer(['mountValue'])]);
        places.forEach((place) => {
            const formconfig = JSON.parse(place.dataset.formconfig);
            editor.mountValue(place, {
                value: place.dataset.vimipadShownmap,
                onChange: () => {
                    // Read-only: nothing is written back.
                },
                profile: formconfig.profile,
                formconfig,
                readonly: true,
                initialView: 'canvas',
                showViewToggle: false,
                getString: (key) => strings[key] ?? key,
            });
        });
    } catch (error) {
        Notification.exception(error);
    }
};
