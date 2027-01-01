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
 * Lets Jest read the AMD sources in amd/src.
 *
 * They call the page's loader as require([...], callback). Inside a Jest module that
 * name means Node's own require, so such calls go to window.require, which the tests
 * provide.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const {createHash} = require('crypto');
const {readFileSync} = require('fs');
const {transformSync, version} = require('esbuild');

const self = readFileSync(__filename);

module.exports = {
    // Jest keeps translations and does not notice by itself when this file changes. Without this it went on with
    // the old ones, whose lines are not ours.
    getCacheKey: (source, filename, {configString, instrument}) => createHash('sha256')
        .update([self, version, source, filename, configString, String(instrument)].join('\0')).digest('hex'),
    process: (source, filename) => {
        const {code, map} = transformSync(source.replace(/\brequire\(\[/g, 'window.require(['), {
            format: 'cjs', sourcefile: filename, sourcemap: 'external', target: 'node20',
        });
        // The helpers esbuild writes for the module format are no code of ours and
        // are not in the coverage figures.
        // Jest takes the map as an object only. With a text it says nothing, and the figures name the lines of the
        // translation instead of ours.
        return {code: code.replace(/^(?=var __\w+ = )/gm, '/* istanbul ignore next */ '), map: JSON.parse(map)};
    },
};
