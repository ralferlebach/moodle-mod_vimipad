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

namespace mod_vimipad\fixtures;

/**
 * Locks that exclude everybody, the same process included, and that nobody waits for.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class impatient_lock_factory extends \core\lock\db_record_lock_factory {
    /** @var array<string,callable> What others do while somebody waits for a lock, by resource. Each happens once. */
    public static array $waiting = [];

    /** @var array<string,callable> What others try as soon as somebody has a lock, by resource. Each happens once. */
    public static array $holding = [];

    /**
     * Get a lock now or not at all.
     *
     * What {@see self::$waiting} and {@see self::$holding} say happens at exactly this point,
     * so that a test decides who comes first.
     *
     * @param string $resource What to lock.
     * @param int $timeout Not used.
     * @param int $maxlifetime How long the lock may last.
     * @return \core\lock\lock|bool The lock, or false.
     */
    public function get_lock($resource, $timeout, $maxlifetime = 86400) {
        self::happen(self::$waiting, (string) $resource);
        $lock = parent::get_lock($resource, 0, $maxlifetime);
        if ($lock) {
            self::happen(self::$holding, (string) $resource);
        }
        return $lock;
    }

    /**
     * Let something happen, once.
     *
     * @param callable[] $events What is planned, by resource.
     * @param string $resource Whose turn it is.
     * @return void
     */
    private static function happen(array &$events, string $resource): void {
        if (isset($events[$resource])) {
            $event = $events[$resource];
            unset($events[$resource]);
            $event();
        }
    }
}
