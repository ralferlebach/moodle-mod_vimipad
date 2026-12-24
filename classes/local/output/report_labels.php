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

namespace mod_vimipad\local\output;

/**
 * Names for the report about the activity on the maps.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class report_labels {
    /**
     * Whose map it is.
     *
     * @param array $row The overview row, with userid and groupid.
     * @param \stdClass[] $users User records by id.
     * @param \stdClass[] $groups Group records by id, with the name.
     * @return string Plain text.
     */
    public static function owner(array $row, array $users, array $groups): string {
        if (!empty($row['userid'])) {
            return isset($users[$row['userid']]) ? fullname($users[$row['userid']]) : get_string('mode_individual', 'mod_vimipad');
        }
        if (!empty($row['groupid'])) {
            return $groups[$row['groupid']]->name ?? get_string('mode_group', 'mod_vimipad');
        }
        return get_string('mode_course', 'mod_vimipad');
    }

    /**
     * What an operation does. An unknown one goes by its technical name.
     *
     * @param string $type The type of the operation.
     * @return string Plain text.
     */
    public static function operation(string $type): string {
        return get_string_manager()->string_exists('optype_' . $type, 'mod_vimipad')
            ? get_string('optype_' . $type, 'mod_vimipad') : $type;
    }
}
