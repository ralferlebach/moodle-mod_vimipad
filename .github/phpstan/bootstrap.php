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
 * Loads the Moodle site around the plugin, so PHPStan knows the real Moodle API.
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

// PHPStan includes this file inside a function, and Moodle expects real globals.
global $CFG, $DB, $USER, $SESSION, $PAGE, $OUTPUT, $COURSE, $SITE, $PERF, $FULLME, $ME, $FULLSCRIPT, $SCRIPT;
global $ACCESSLIB_PRIVATE, $FILTERLIB_PRIVATE;

define('CLI_SCRIPT', true);

$folder = dirname(__DIR__, 3);
while (!file_exists($folder . '/config.php') && $folder !== dirname($folder)) {
    $folder = dirname($folder);
}
require($folder . '/config.php');
// A test pipeline has a code base but no installed site, so this is missing there.
defined('SYSCONTEXTID') || define('SYSCONTEXTID', 1);

foreach (['formslib', 'questionlib', 'gradelib', 'completionlib', 'adminlib', 'upgradelib'] as $library) {
    require_once($CFG->libdir . "/{$library}.php");
}
$files = [
    '/course/lib.php', '/course/moodleform_mod.php', '/group/lib.php',
    '/mod/vimipad/lib.php', '/mod/data/lib.php', '/mod/data/locallib.php',
    '/question/engine/lib.php', '/question/type/questionbase.php', '/question/type/questiontypebase.php',
    '/question/type/rendererbase.php', '/question/type/edit_question_form.php',
    '/grade/grading/lib.php', '/grade/grading/form/lib.php', '/question/format.php', '/question/format/xml/format.php',
    '/backup/util/includes/backup_includes.php', '/backup/util/includes/restore_includes.php',
    '/backup/moodle2/backup_plan_builder.class.php', '/backup/moodle2/restore_plan_builder.class.php',
];
foreach ($files as $file) {
    if (file_exists($CFG->dirroot . $file)) {
        require_once($CFG->dirroot . $file);
    }
}
