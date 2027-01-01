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
 * The way from the editor to the web services of Moodle.
 *
 * @module     mod_vimipad/transport
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {call as fetchMany} from 'core/ajax';
import {get_strings as getStrings} from 'core/str';

/**
 * The longest wait for an answer, in milliseconds. After that it counts as a failure, and
 * the editor can go on instead of waiting for ever.
 *
 * @type {number}
 */
const REQUEST_TIMEOUT = 60000;

/**
 * Make something with a message out of whatever a request has failed with.
 *
 * What Moodle itself says comes with a code. Everything else means that there was no usable
 * answer. Moodle up to 5.2 may then hand on a text, which is empty without a connection, later
 * versions the technical words of the browser. Neither tells anybody what has happened.
 *
 * @param {*} reason What the request has failed with.
 * @param {string} noanswer What to say if the server has not answered.
 * @returns {Object} An object with a message.
 */
const explain = (reason, noanswer) => {
    if (!reason || !reason.errorcode) {
        return new Error(noanswer);
    }
    // A request that is refused as a whole has its text elsewhere.
    return reason.message ? reason : Object.assign(new Error(reason.error || noanswer), {errorcode: reason.errorcode});
};

/**
 * Build a transport bound to Moodle's core/ajax, so the React app never needs
 * to know about Moodle's web service internals.
 *
 * The text for a lost connection is fetched now, because it cannot be fetched then.
 *
 * @returns {Promise<function(string, Object): Promise<*>>} A (methodname, args) transport.
 */
export const load = async() => {
    const [noanswer] = await getStrings([{key: 'servererror', component: 'moodle'}]);
    return async(methodname, args) => {
        try {
            return await fetchMany([{methodname, args}], true, true, false, REQUEST_TIMEOUT)[0];
        } catch (reason) {
            throw explain(reason, noanswer);
        }
    };
};
