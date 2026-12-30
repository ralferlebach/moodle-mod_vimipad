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
 * Fetches the contributions to a submission when the person who grades it asks for them.
 *
 * @module     mod_vimipad/contributions
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Templates from 'core/templates';
import {load as loadTransport} from 'mod_vimipad/transport';

/**
 * Wire the button.
 *
 * @returns {void}
 */
export const init = () => {
    const button = document.querySelector('[data-vimipad-contributions]');
    const place = document.getElementById('vimipad-contributions');
    button?.addEventListener('click', async() => {
        button.disabled = true;
        // Whoever may no longer see it does not keep what was there before either.
        place.replaceChildren();
        place.setAttribute('aria-busy', 'true');
        try {
            const callService = await loadTransport();
            const report = await callService('mod_vimipad_get_contributions', {
                cmid: parseInt(button.dataset.cmid, 10),
                snapshotid: parseInt(button.dataset.vimipadContributions, 10),
            });
            const {html, js} = await Templates.renderForPromise('mod_vimipad/contributions', report);
            Templates.replaceNodeContents(place, html, js);
        } catch (error) {
            const message = document.createElement('p');
            message.className = 'alert alert-danger';
            message.setAttribute('role', 'alert');
            message.textContent = error.message;
            place.replaceChildren(message);
        }
        place.removeAttribute('aria-busy');
        button.disabled = false;
    });
};
