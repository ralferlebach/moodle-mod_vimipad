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
 * Compares a map in a browser with its reference, for the stories of all four plugins.
 *
 * With VIMIPAD_MATRIX set to a directory, every comparison adds a line to a file there, from
 * which matrix.mjs makes the table of the results.
 *
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

'use strict';

const {appendFileSync, readFileSync} = require('fs');
const {join} = require('path');
const reader = require('./reader.js');

/** All reference maps. */
const maps = JSON.parse(readFileSync(join(__dirname, 'maps.json'), 'utf8'));

/**
 * Where a drawn map differs from its reference.
 *
 * @param {object} svg The Playwright locator of the drawing.
 * @param {object} map The reference map.
 * @param {string} suite Which plugin and Moodle version this is.
 * @param {string} path On which way the map has come to the screen.
 * @param {boolean} byorder Whether the elements have other ids than in the reference, as after an import.
 * @returns {Promise<string[]>} The deviations.
 */
const deviationsOf = async(svg, map, suite, path, byorder = false) => {
    const page = svg.page();
    if (!await page.evaluate(() => 'vimipadReader' in window)) {
        // Moodle has a loader for modules that would take the file for one of its own.
        await page.evaluate(source => (0, eval)(`(function(define, module) {${source}}).call(window)`),
            readFileSync(join(__dirname, 'reader.js'), 'utf8'));
    }
    const seen = await svg.evaluate((el, ids) => window.vimipadReader.read(el, ids), {...reader.idsOf(map.stored), byorder});
    const deviations = reader.compare(map.expect, seen);
    if (process.env.VIMIPAD_MATRIX) {
        appendFileSync(join(process.env.VIMIPAD_MATRIX, 'browser.jsonl'),
            JSON.stringify({suite, path, map: map.id, form: map.profile, deviations}) + '\n');
    }
    return deviations;
};

module.exports = {maps, deviationsOf};
