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

/**
 * The time, as Moodle's clock tells it.
 *
 * Everything in this plugin asks here. So a test can stop the clock or turn it, see
 * advanced_testcase::mock_clock_with_frozen(), and does not depend on how fast it runs.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class clock {
    /**
     * The time now.
     *
     * @return int A Unix timestamp.
     */
    public static function now(): int {
        return \core\di::get(\core\clock::class)->time();
    }
}
