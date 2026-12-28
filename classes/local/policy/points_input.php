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

namespace mod_vimipad\local\policy;

/**
 * Points that somebody types into a form.
 *
 * An empty field means no points at all, which is something else than 0. What is not
 * a number must not become one: a cast would turn "abc" into 0 and "7,5" into 7.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class points_input {
    /**
     * Read points from the request.
     *
     * If they are not valid, the request ends here with a message, before anything
     * is stored or sent.
     *
     * @param string $name The field.
     * @param float $max The most points there are.
     * @param \moodle_url $back Where to go back to.
     * @return float|null The points, or null if the field is empty.
     */
    public static function read(string $name, float $max, \moodle_url $back): ?float {
        $value = unformat_float(optional_param($name, '', PARAM_RAW_TRIMMED), true);
        if ($value === null || ($value !== false && self::in_range((float) $value, $max))) {
            return $value === null ? null : (float) $value;
        }
        redirect(
            $back,
            get_string('error:gradeoutofrange', 'mod_vimipad', format_float($max, 2, true, true)),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }

    /**
     * Whether a number is from 0 to a maximum above 0.
     *
     * @param float $value The number.
     * @param float $max The maximum.
     * @return bool
     */
    public static function in_range(float $value, float $max): bool {
        // Infinity is above every maximum, and NAN is neither above nor below anything.
        return $max > 0 && $value >= 0 && $value <= $max;
    }
}
