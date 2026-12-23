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
 * Recalculates the stored activity completion after something counted.
 *
 * Moodle keeps completion as a stored state and asks an activity for it only when
 * told to. The rules here depend on acts of other people - a teacher grades, a
 * group member submits - so whoever changes the facts has to name everybody whose
 * completion they may change.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class completion_updater {
    /**
     * Recalculate the completion of some users.
     *
     * Does nothing unless the activity completes automatically.
     *
     * @param int $vimipadid The activity instance id.
     * @param int[] $userids The users whose completion may have changed.
     * @return void
     */
    public static function refresh(int $vimipadid, array $userids): void {
        global $CFG;
        require_once($CFG->libdir . '/completionlib.php');

        $cm = get_coursemodule_from_instance('vimipad', $vimipadid, 0, false, IGNORE_MISSING);
        if (!$cm || (int) $cm->completion !== COMPLETION_TRACKING_AUTOMATIC) {
            return;
        }
        $completion = new \completion_info(get_course($cm->course));
        if (!$completion->is_enabled($cm)) {
            return;
        }
        foreach (array_unique(array_map('intval', $userids)) as $userid) {
            if ($userid > 0) {
                $completion->update_state($cm, COMPLETION_UNKNOWN, $userid);
            }
        }
    }
}
