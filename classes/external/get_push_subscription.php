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

/**
 * External function: what a browser needs to subscribe to the hints about a map once more.
 *
 * A subscription ends when the hub stops, the network fails or its token expires. The page then
 * asks here for a new token instead of using the old one again, so that whoever may no longer
 * read the map gets no further subscription either.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class get_push_subscription extends external_api {
    /**
     * Parameter definition.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'cmid' => new external_value(PARAM_INT, 'Course module id'),
            'workspaceid' => new external_value(PARAM_INT, 'Workspace id'),
        ]);
    }

    /**
     * Check that the caller may read the map, and give out a token for it.
     *
     * @param int $cmid Course module id.
     * @param int $workspaceid Workspace id.
     * @return array The hub, the topic and the token. All of them are empty if there is no hub any more.
     */
    public static function execute(int $cmid, int $workspaceid): array {
        $params = self::validate_parameters(self::execute_parameters(), ['cmid' => $cmid, 'workspaceid' => $workspaceid]);
        $instance = null;
        $workspace = null;
        helper::validate_workspace_for_read($params['cmid'], $params['workspaceid'], $instance, $workspace);

        $config = helper::collab_config((int) $workspace->id);
        $enabled = $config['pushtoken'] !== '';
        return [
            'pushenabled' => (int) $enabled,
            'pushendpoint' => $enabled ? $config['pushendpoint'] : '',
            'pushtopic' => $config['pushtopic'],
            'pushtoken' => $config['pushtoken'],
        ];
    }

    /**
     * Return value definition.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'pushenabled' => new external_value(PARAM_INT, '1 if there is a hub to subscribe to'),
            'pushendpoint' => new external_value(PARAM_RAW, 'Address of the hub'),
            'pushtopic' => new external_value(PARAM_RAW, 'Topic of this map'),
            'pushtoken' => new external_value(PARAM_RAW, 'Token for this topic only, for a limited time'),
        ]);
    }
}
