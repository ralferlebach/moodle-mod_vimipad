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
 * Legacy grading entry point.
 *
 * Grading now lives in the activity's Grading tab; this page redirects there so
 * older links and bookmarks keep working.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

$id = required_param('id', PARAM_INT);
$snapshotid = required_param('snapshotid', PARAM_INT);

[$course, $cm] = get_course_and_cm_from_cmid($id, 'vimipad');
require_login($course, false, $cm);

// A grading entry point enforces its own contract even though the target tab
// re-checks the capability: defense in depth, and an unambiguous error here.
require_capability('mod/vimipad:grade', context_module::instance($cm->id));

redirect(new moodle_url('/mod/vimipad/view.php', [
    'id' => $cm->id, 'tab' => 'grade', 'snapshotid' => $snapshotid,
]));
