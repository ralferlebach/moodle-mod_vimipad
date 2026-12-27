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

namespace mod_vimipad\api;

use mod_vimipad\local\access;
use mod_vimipad\local\service\workspace_service;
use stdClass;

/**
 * Public, stable facade for the question which maps a user may see.
 *
 * A plugin that shows maps from an activity must not show more than the activity
 * itself would. The rules depend on the collaboration mode, the group mode, the
 * grouping, several capabilities and two activity settings, so a dependent plugin
 * should ask here instead of rebuilding them.
 *
 * Nothing is created or changed: a user or group that has not started yet simply
 * does not appear.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class workspaces {
    /**
     * The existing maps of an activity that a user may look at.
     *
     * Each entry has the integer properties 'id', 'userid' (0 unless the map is
     * somebody's own), 'groupid' (0 unless it is a group map), 'revision' and
     * 'timemodified', and the string 'profile' to pass to
     * {@see map::current_value()}. A map left over from another collaboration mode
     * is not listed. Whether the user may enter the activity at all (hidden or
     * restricted) is a question for the course module and is not asked here.
     *
     * @param int $cmid The course module id of the activity.
     * @param int $userid The user.
     * @param int $limit The most entries to return, or 0 for all.
     * @return stdClass[] The entries, oldest map first.
     */
    public static function viewable(int $cmid, int $userid, int $limit = 0): array {
        global $DB;

        [, $cm] = get_course_and_cm_from_cmid($cmid, 'vimipad');
        $context = \context_module::instance($cm->id);
        if (!has_capability('mod/vimipad:view', $context, $userid)) {
            return [];
        }

        $instance = $DB->get_record('vimipad', ['id' => $cm->instance], '*', MUST_EXIST);
        $params = ['vimipadid' => (int) $instance->id];
        switch ((int) $instance->collaborationmode) {
            case workspace_service::MODE_GROUP:
                $groups = access::viewable_groups($instance, $context, $userid);
                if (empty($groups)) {
                    return [];
                }
                [$insql, $inparams] = $DB->get_in_or_equal(array_keys($groups), SQL_PARAMS_NAMED, 'grp');
                $where = "groupid $insql";
                $params += $inparams;
                break;
            case workspace_service::MODE_COURSE:
                $where = 'userid IS NULL AND groupid IS NULL';
                break;
            default:
                $where = 'userid IS NOT NULL AND groupid IS NULL';
                if (!has_capability('mod/vimipad:grade', $context, $userid)) {
                    $where = 'userid = :userid AND groupid IS NULL';
                    $params['userid'] = $userid;
                } else {
                    [$scope, $scopeparams] = access::owner_scope($context, $userid);
                    $where .= " AND $scope";
                    $params += $scopeparams;
                }
        }

        $records = $DB->get_records_sql(
            "SELECT ws.id, ws.userid, ws.groupid, ws.currentrevision, ws.timemodified
               FROM {vimipad_workspace} ws
              WHERE ws.vimipadid = :vimipadid AND $where
           ORDER BY ws.id",
            $params,
            0,
            $limit
        );
        return array_values(array_map(static fn(stdClass $record): stdClass => (object) [
            'id' => (int) $record->id,
            'userid' => (int) $record->userid,
            'groupid' => (int) $record->groupid,
            'revision' => (int) $record->currentrevision,
            'timemodified' => (int) $record->timemodified,
            'profile' => (string) $instance->defaultprofile,
        ], $records));
    }

    /**
     * Whether a user may look at one map: whether {@see viewable()} lists it.
     *
     * @param int $workspaceid The workspace id.
     * @param int $userid The user.
     * @return bool
     */
    public static function can_view(int $workspaceid, int $userid): bool {
        global $DB;

        $workspace = $DB->get_record('vimipad_workspace', ['id' => $workspaceid], 'id, vimipadid');
        if (!$workspace) {
            return false;
        }
        $cm = get_coursemodule_from_instance('vimipad', (int) $workspace->vimipadid, 0, false, IGNORE_MISSING);
        return $cm && in_array($workspaceid, array_column(self::viewable((int) $cm->id, $userid), 'id'), true);
    }

    /**
     * Which maps of an activity still exist, whoever may see them.
     *
     * @param int $cmid The course module id of the activity.
     * @param int[] $ids The workspace ids in question.
     * @return int[] Those that exist.
     */
    public static function existing(int $cmid, array $ids): array {
        global $DB;

        if ($ids === []) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED, 'id');
        $params['vimipadid'] = (int) get_coursemodule_from_id('vimipad', $cmid, 0, false, MUST_EXIST)->instance;
        $there = $DB->get_fieldset_select('vimipad_workspace', 'id', "id $insql AND vimipadid = :vimipadid", $params);
        return array_values(array_map('intval', $there));
    }
}
