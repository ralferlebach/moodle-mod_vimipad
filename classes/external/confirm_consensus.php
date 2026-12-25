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
use mod_vimipad\local\service\consensus_service;

/**
 * External function: confirm the group-consensus submission for a member.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class confirm_consensus extends external_api {
    /**
     * Parameter definition.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return helper::consensus_agree_parameters();
    }

    /**
     * Confirm for the current member and return the resulting status.
     *
     * @param int $cmid Course module id.
     * @param int $groupid Group id (0 to auto-select).
     * @param int $revision Revision of the map that the user has seen, or -1 not to check it.
     * @return array
     */
    public static function execute(int $cmid, int $groupid = 0, int $revision = -1): array {
        global $USER;

        ['revision' => $revision] = self::validate_parameters(
            self::execute_parameters(),
            ['cmid' => $cmid, 'groupid' => $groupid, 'revision' => $revision]
        );
        [$instance, $workspace, $context] = helper::consensus_context($cmid, $groupid, 'mod/vimipad:submit');
        $result = (new consensus_service())->confirm(
            $instance,
            $workspace,
            $context,
            (int) $USER->id,
            $revision < 0 ? null : $revision
        );
        return helper::consensus_result($instance, $workspace, $context, (int) ($result['snapshotid'] ?? 0));
    }

    /**
     * Return definition.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return helper::consensus_returns();
    }
}
