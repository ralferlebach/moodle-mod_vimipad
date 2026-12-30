<?php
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
 * CLI: write the contracts of the installed forms into forms.json, for the reference maps.
 *
 * Usage: php mod/vimipad/tests/fixtures/representation/forms.php > forms.json, then node build.mjs.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// phpcs:disable moodle.Files.MoodleInternal.MoodleInternalGlobalState

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../../../config.php');

$forms = [];
foreach (\mod_vimipad\local\form\registry::known_profiles() as $profile) {
    $forms[$profile] = \mod_vimipad\local\form\registry::for_profile($profile)->to_array();
}
ksort($forms);
echo json_encode($forms, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
