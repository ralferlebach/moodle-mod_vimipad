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

namespace mod_vimipad\local;

use mod_vimipad\local\service\workspace_service;
use stdClass;

/**
 * Keeps the stored settings of an activity within what its form offers.
 *
 * Activities do not only come from the form. A backup is a file that anybody can have
 * written, and web services send what they like. A value that the form would not take is
 * replaced by a harmless one, so that a restore does not stop.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class activity_settings {
    /** @var string[] Settings that are either on or off. */
    private const SWITCHES = [
        'aienabled', 'completionsubmit', 'completiongraded', 'requireallteamsubmit', 'peerreviewmode',
        'journalallowprivate', 'lockmodeforlearners', 'allowcrossgroupview', 'allowcrossgroupedit',
    ];

    /** @var string[] Settings that count something. */
    private const NUMBERS = [
        'grade', 'completionminnodes', 'duedate', 'cutoffdate', 'peerreviewcount', 'minnodes', 'minrelations',
    ];

    /** @var string[] Settings with lists that teachers write. */
    private const CONCEPTS = ['requiredconcepts', 'forbiddenconcepts'];

    /**
     * Clean the settings that are there. Nothing is added.
     *
     * @param stdClass $data The settings, changed in place.
     */
    public static function clean(stdClass $data): void {
        $modes = [workspace_service::MODE_INDIVIDUAL, workspace_service::MODE_GROUP, workspace_service::MODE_COURSE];
        $rules = [
            'collaborationmode' => static fn($value): int => in_array((int) $value, $modes, true) ? (int) $value : $modes[0],
            'allowedrelationtypes' => static fn($value): string => clean_param((string) $value, PARAM_TEXT),
            'matchmode' => static fn($value): int => in_array((int) $value, [0, 1, 2], true) ? (int) $value : 0,
            'channelurl' => self::channel_url(...),
            'referencemapjson' => static fn($value): ?string => self::is_map($value) ? $value : null,
        ];
        $rules += array_fill_keys(self::SWITCHES, static fn($value): int => empty($value) ? 0 : 1);
        // A scale would be a negative number. There are only points here.
        $rules += array_fill_keys(self::NUMBERS, static fn($value): int => max(0, (int) $value));
        // Concepts can have any label. The types of relations are identifiers.
        $rules += array_fill_keys(self::CONCEPTS, static fn($value): string => clean_param((string) $value, PARAM_RAW));
        foreach ($rules as $name => $rule) {
            if (isset($data->$name)) {
                $data->$name = $rule($data->$name);
            }
        }
    }

    /**
     * The address of the companion channel, if a browser may be sent there.
     *
     * @param string|null $url The address.
     * @return string The address, or nothing.
     */
    public static function channel_url(?string $url): string {
        // Takes web and mail addresses, but nothing that a browser would run.
        return clean_param((string) $url, PARAM_URL);
    }

    /**
     * Whether a text is a map.
     *
     * @param string $json The text.
     * @return bool
     */
    private static function is_map(string $json): bool {
        $map = json_decode($json, true);
        return is_array($map) && is_array($map['nodes'] ?? null);
    }
}
