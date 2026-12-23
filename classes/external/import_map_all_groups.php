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

namespace mod_vimipad\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use mod_vimipad\local\access;
use mod_vimipad\local\service\import_service;
use mod_vimipad\local\service\workspace_service;

/**
 * External function: import one map into every group of an activity.
 *
 * Kept apart from {@see import_map}, because it is a different kind of act: it
 * changes maps the caller usually does not belong to and therefore needs the
 * cross-group edit right. It either reaches every group or changes none.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class import_map_all_groups extends external_api {
    /**
     * Parameter definition.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'cmid' => new external_value(PARAM_INT, 'Course module id'),
            'json' => new external_value(PARAM_RAW, 'The JSON or XML export document to import'),
            'mode' => new external_value(PARAM_ALPHA, 'Import mode: append or replace', VALUE_DEFAULT, 'append'),
        ]);
    }

    /**
     * Import the document into the map of every group taking part in the activity.
     *
     * @param int $cmid The course module id.
     * @param string $json The JSON or XML export document.
     * @param string $mode Import mode: append or replace.
     * @return array The number of groups and the total element counts.
     */
    public static function execute(int $cmid, string $json, string $mode = 'append'): array {
        global $USER, $DB;

        $params = self::validate_parameters(self::execute_parameters(), [
            'cmid' => $cmid,
            'json' => $json,
            'mode' => $mode,
        ]);

        [, $cm] = get_course_and_cm_from_cmid($params['cmid'], 'vimipad');
        $context = \context_module::instance($cm->id);
        self::validate_context($context);

        $instance = $DB->get_record('vimipad', ['id' => $cm->instance], '*', MUST_EXIST);
        if ((int) $instance->collaborationmode !== workspace_service::MODE_GROUP) {
            throw new \invalid_parameter_exception('This activity does not use group maps.');
        }
        if (!in_array($params['mode'], ['append', 'replace'], true)) {
            throw new \invalid_parameter_exception('Unknown import mode: ' . $params['mode']);
        }

        require_capability('mod/vimipad:editgroup', $context);
        if (!access::can_edit_all_groups($instance, $context, (int) $USER->id)) {
            throw new \required_capability_exception($context, 'mod/vimipad:editallgroups', 'nopermissions', '');
        }

        $groups = access::eligible_groups($context);
        if (empty($groups)) {
            throw new \moodle_exception('error:importnogroups', 'mod_vimipad');
        }

        // A submitted map is locked. Say so before anything happens, and name the
        // groups, instead of failing somewhere in the middle.
        $service = new workspace_service();
        $submitted = [];
        foreach ($groups as $group) {
            $existing = $service->find_for_group($instance, (int) $group->id);
            if ($existing !== null && (int) $existing->locked === 1) {
                $submitted[] = format_string($group->name, true, ['context' => $context]);
            }
        }
        if (!empty($submitted)) {
            throw new \moodle_exception('error:importsubmitted', 'mod_vimipad', '', implode(', ', $submitted));
        }

        $importer = new import_service();
        $importer->assert_importable($params['json']);

        $workspaces = array_map(
            static fn(\stdClass $group): \stdClass => $service->get_or_create_for_group($instance, (int) $group->id),
            array_values($groups)
        );
        $totals = $importer->import_into_many($params['json'], $workspaces, (int) $USER->id, $params['mode']);

        return [
            'groups' => count($groups),
            'workspaces' => count($workspaces),
        ] + $totals;
    }

    /**
     * Return value definition.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'groups' => new external_value(PARAM_INT, 'Number of groups the map was imported into'),
            'workspaces' => new external_value(PARAM_INT, 'Number of group maps written'),
            'nodes' => new external_value(PARAM_INT, 'Number of nodes imported over all groups'),
            'relations' => new external_value(PARAM_INT, 'Number of relations imported over all groups'),
            'containers' => new external_value(PARAM_INT, 'Number of containers imported over all groups'),
            'memberships' => new external_value(PARAM_INT, 'Number of memberships imported over all groups'),
        ]);
    }
}
