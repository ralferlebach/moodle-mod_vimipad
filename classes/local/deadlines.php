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

use calendar_event;
use stdClass;

/**
 * The due date and the cut-off date of an activity in the calendar and on the dashboard.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class deadlines {
    /** @var string[] The kind of event for each date of the activity. */
    public const EVENTS = ['duedate' => 'due', 'cutoffdate' => 'cutoff'];

    /**
     * Make the calendar agree with the dates of an activity.
     *
     * @param stdClass $instance The activity.
     * @param int $cmid Its course module.
     */
    public static function update(stdClass $instance, int $cmid): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/calendar/lib.php');

        foreach (self::EVENTS as $field => $type) {
            $time = (int) ($instance->$field ?? 0);
            $known = $DB->get_records(
                'event',
                ['modulename' => 'vimipad', 'instance' => $instance->id, 'eventtype' => $type],
                'id',
                'id'
            );
            // A copied course can bring its events along. One of each kind is enough.
            $id = $time > 0 ? (int) key($known) : 0;
            foreach (array_diff(array_keys($known), [$id]) as $extra) {
                calendar_event::load($extra)->delete();
            }
            if ($time <= 0) {
                continue;
            }
            $event = (object) [
                'name' => get_string('calendar:' . $type, 'mod_vimipad', $instance->name),
                'description' => format_module_intro('vimipad', $instance, $cmid, false),
                'format' => FORMAT_HTML,
                'courseid' => $instance->course,
                'groupid' => 0,
                'userid' => 0,
                'modulename' => 'vimipad',
                'instance' => $instance->id,
                'type' => CALENDAR_EVENT_TYPE_ACTION,
                'eventtype' => $type,
                'timestart' => $time,
                'timesort' => $time,
                'timeduration' => 0,
                'visible' => instance_is_visible('vimipad', $instance),
            ];
            if ($id) {
                $event->id = $id;
                calendar_event::load($id)->update($event, false);
            } else {
                calendar_event::create($event, false);
            }
        }
    }

    /**
     * Whether somebody still has something to hand in.
     *
     * Looking creates nothing: whoever has not begun has everything still to do.
     *
     * @param \cm_info $cm The course module.
     * @param int $userid The user.
     * @return bool
     */
    public static function is_open(\cm_info $cm, int $userid): bool {
        global $DB;

        $context = \context_module::instance($cm->id);
        if (!has_capability('mod/vimipad:submit', $context, $userid, false)) {
            return false;
        }
        $instance = $DB->get_record('vimipad', ['id' => $cm->instance], '*', MUST_EXIST);
        if ((int) $instance->cutoffdate > 0 && clock::now() > (int) $instance->cutoffdate) {
            return false;
        }
        $conditions = match ((int) $instance->collaborationmode) {
            service\workspace_service::MODE_INDIVIDUAL => ['userid' => $userid],
            service\workspace_service::MODE_GROUP => ['groupid' => array_keys(
                groups_get_all_groups($cm->course, $userid, (int) $cm->groupingid, 'g.id', false, true)
            )],
            default => ['userid' => null, 'groupid' => null],
        };
        if ($conditions === ['groupid' => []]) {
            return false;
        }
        $where = ['vimipadid = :vid', 'locked = 1'];
        $params = ['vid' => $instance->id];
        foreach ($conditions as $field => $value) {
            if ($value === null) {
                $where[] = "$field IS NULL";
                continue;
            }
            [$insql, $more] = $DB->get_in_or_equal($value, SQL_PARAMS_NAMED, $field);
            $where[] = "$field $insql";
            $params += $more;
        }
        $handedin = $DB->count_records_select('vimipad_workspace', implode(' AND ', $where), $params);
        return $handedin < count((array) ($conditions['groupid'] ?? [0]));
    }
}
