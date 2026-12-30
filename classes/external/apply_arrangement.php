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
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use mod_vimipad\local\service\arrange_service;
use mod_vimipad\local\service\operation_service;

/**
 * Web service: give a map a new arrangement, all of it or nothing.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class apply_arrangement extends external_api {
    /**
     * Parameter definition.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'cmid' => new external_value(PARAM_INT, 'Course module id'),
            'workspaceid' => new external_value(PARAM_INT, 'Workspace id'),
            'baserevision' => new external_value(PARAM_INT, 'Revision the arrangement was worked out from'),
            'baselayoutjson' => new external_value(PARAM_RAW, 'JSON-encoded layout it was worked out from'),
            'layoutjson' => new external_value(PARAM_RAW, 'JSON-encoded new layout'),
            'containers' => new external_multiple_structure(
                new external_single_structure([
                    'stableid' => new external_value(PARAM_ALPHANUMEXT, 'Container'),
                    'geometryjson' => new external_value(PARAM_RAW, 'JSON-encoded new place and size'),
                ]),
                'The containers that change',
                VALUE_DEFAULT,
                []
            ),
            'enforcelocks' => new external_value(
                PARAM_BOOL,
                'Whether the caller wants template element locks enforced against itself. Only ever tightens enforcement.',
                VALUE_DEFAULT,
                0
            ),
            'origin' => new external_value(PARAM_ALPHA, 'undo or redo, if it takes back or repeats one', VALUE_DEFAULT, 'edit'),
        ]);
    }

    /**
     * Check access and store the arrangement.
     *
     * @param int $cmid Course module id.
     * @param int $workspaceid Workspace id.
     * @param int $baserevision Revision the arrangement was worked out from.
     * @param string $baselayoutjson Layout it was worked out from.
     * @param string $layoutjson New layout.
     * @param array $containers Containers that change.
     * @param bool $enforcelocks Whether the caller wants locks enforced against itself.
     * @param string $origin edit, undo or redo.
     * @return array{revision: int}
     */
    public static function execute(
        int $cmid,
        int $workspaceid,
        int $baserevision,
        string $baselayoutjson,
        string $layoutjson,
        array $containers = [],
        bool $enforcelocks = false,
        string $origin = 'edit'
    ): array {
        global $USER;

        $params = self::validate_parameters(self::execute_parameters(), [
            'cmid' => $cmid,
            'workspaceid' => $workspaceid,
            'baserevision' => $baserevision,
            'baselayoutjson' => $baselayoutjson,
            'layoutjson' => $layoutjson,
            'containers' => $containers,
            'enforcelocks' => $enforcelocks,
            'origin' => $origin,
        ]);
        $instance = null;
        $workspace = null;
        $context = helper::validate_workspace_for_edit(
            (int) $params['cmid'],
            (int) $params['workspaceid'],
            $instance,
            $workspace
        );
        helper::require_client_origin($params['origin']);

        $canmanage = has_capability('mod/vimipad:manageprofiles', $context);
        $bypasslocks = $canmanage && !$params['enforcelocks'];
        $service = new arrange_service(
            new operation_service($bypasslocks, $canmanage || !empty($instance->lockmodeforlearners)),
            $bypasslocks
        );
        $revision = $service->apply(
            (int) $workspace->id,
            $instance->defaultprofile,
            $params['baserevision'],
            $params['baselayoutjson'],
            $params['layoutjson'],
            $params['containers'],
            (int) $USER->id,
            $params['origin']
        );
        if ($revision !== $params['baserevision']) {
            \mod_vimipad\event\map_updated::create([
                'context' => $context,
                'objectid' => (int) $workspace->id,
                'other' => ['operationtype' => 'arrange', 'revision' => $revision],
            ])->trigger();
        }
        return ['revision' => $revision];
    }

    /**
     * Return value definition.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'revision' => new external_value(PARAM_INT, 'Workspace revision afterwards'),
        ]);
    }
}
