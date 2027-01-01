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
 * Makes the table of all comparisons with the reference maps.
 *
 * Run the unit tests and the stories with VIMIPAD_MATRIX set to a directory, then:
 * node tests/fixtures/representation/matrix.mjs <directory> [version ...] > matrix.md
 *
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {existsSync, readFileSync} from 'fs';
import {join} from 'path';

const [folder, ...versions] = process.argv.slice(2);
const lines = ['jest.jsonl', 'browser.jsonl'].map(name => join(folder, name)).filter(existsSync)
    .flatMap(file => readFileSync(file, 'utf8').trim().split('\n').map(line => JSON.parse(line)));
const maps = [...new Set(lines.map(line => line.map))].sort();
const rows = new Map();
for (const line of lines) {
    const key = `${line.suite} | ${line.path}`;
    rows.set(key, rows.get(key) ?? new Map());
    // A comparison that was repeated counts as it came out last.
    rows.get(key).set(line.map, line.deviations.length);
}
const out = [`Versions: ${versions.join(', ') || 'not given'}`, '',
    `| Suite | Path | ${maps.join(' | ')} |`, `|---|---|${maps.map(() => '---|').join('')}`];
for (const [key, results] of rows) {
    out.push(`| ${key} | ${maps.map(map => !results.has(map) ? 'n/a' : results.get(map) === 0 ? 'ok' : `${results.get(map)} deviations`).join(' | ')} |`);
}
const wrong = lines.filter(line => line.deviations.length > 0);
out.push('', `${lines.length} comparisons, ${wrong.length} with deviations.`);
wrong.forEach(line => out.push(`- ${line.suite}, ${line.path}, ${line.map}: ${line.deviations.join('; ')}`));
process.stdout.write(out.join('\n') + '\n');
