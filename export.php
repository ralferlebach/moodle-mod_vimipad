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
 * Download a workspace export (JSON) from a ViMi Pad activity.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

$cmid = required_param('cmid', PARAM_INT);
$workspaceid = required_param('workspaceid', PARAM_INT);
$format = optional_param('format', 'json', PARAM_ALPHA);

[$course, $cm] = get_course_and_cm_from_cmid($cmid, 'vimipad');
require_login($course, false, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/vimipad:export', $context);

$instance = $DB->get_record('vimipad', ['id' => $cm->instance], '*', MUST_EXIST);
$workspace = $DB->get_record(
    'vimipad_workspace',
    ['id' => $workspaceid, 'vimipadid' => $instance->id],
    '*',
    MUST_EXIST
);

// Whoever may look at a map may export it.
\mod_vimipad\local\access::require_view($instance, $context, $workspace, (int) $USER->id);

$file = (new \mod_vimipad\local\service\export_service())->file($instance, $workspace, $format);
send_file($file['content'], $file['name'], 0, 0, true, true, $file['type']);
