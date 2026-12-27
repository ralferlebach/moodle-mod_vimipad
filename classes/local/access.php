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

use context_module;
use mod_vimipad\local\service\workspace_service;
use stdClass;

/**
 * The one place that decides who may see and who may change a map.
 *
 * The page, the web services and the workspace service all ask here, so the
 * editor can never offer something the server refuses, or the other way round.
 *
 * In group mode the rules are:
 *
 * - View: mod/vimipad:view, and one of: member of the group; visible groups;
 *   a cross-group right (viewallgroups, editallgroups or the core right
 *   moodle/site:accessallgroups) while the activity allows cross-group viewing.
 * - Edit: mod/vimipad:editgroup, and one of: member of the group; editallgroups
 *   or moodle/site:accessallgroups while the activity allows cross-group editing.
 *
 * Both only for groups that take part in the activity: those of its grouping, or
 * every participating group of the course when it has none. The map of any other
 * group is closed to everybody, members included. It is kept, and opens again as
 * soon as the group takes part again.
 *
 * A map keeps its kind: somebody's own, that of a group, or the shared one. If the
 * activity changes to another kind of map, the maps made before are kept as they
 * are. Nobody may change them, whatever their rights, until the activity goes back
 * to their kind. See {@see is_current()}.
 *
 * Individual maps follow the group mode as elsewhere in Moodle: with separate
 * groups, a grader who may not access all groups reaches the members of their own
 * groups only. See {@see reaches_user()}. The same holds for everything that was
 * handed in, by one person or by a group: to see it, to grade it, to comment on it
 * and to open it again. See {@see submission_scope()}, which is the only place that
 * decides about submissions, for this activity and for others that show them.
 *
 * The two activity settings never grant anything. They switch the cross-group
 * rights off for one activity, including the core right, because an editing
 * teacher holds that by default and the setting would otherwise do nothing.
 * Site administrators are exempt from the settings, and visible groups is a
 * Moodle group mode of its own and is not affected by them. Internal
 * (\mod_vimipad\local).
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class access {
    /**
     * Enforce edit access to a workspace.
     *
     * @param stdClass $instance The vimipad instance.
     * @param context_module $context The module context.
     * @param stdClass $workspace The workspace record.
     * @param int $userid The acting user id.
     * @return void
     * @throws \required_capability_exception|\moodle_exception
     */
    public static function require_edit(
        stdClass $instance,
        context_module $context,
        stdClass $workspace,
        int $userid
    ): void {
        // Guests never write: this is enforced here so every mutating path is
        // covered in one place, independent of how the guest role is configured.
        if (isguestuser($userid)) {
            throw new \moodle_exception('error:guestnoedit', 'mod_vimipad');
        }

        // The kind of the map decides, not only the setting of the activity: otherwise a
        // change of that setting would hand the maps made before to everybody.
        if (!self::is_current($instance, $workspace)) {
            throw new \moodle_exception('error:workspacearchived', 'mod_vimipad');
        }

        $mode = (int) $instance->collaborationmode;

        if ($mode === workspace_service::MODE_INDIVIDUAL) {
            require_capability('mod/vimipad:editown', $context, $userid);
            if ((int) $workspace->userid !== $userid) {
                throw new \moodle_exception('error:notownworkspace', 'mod_vimipad');
            }
            return;
        }

        require_capability('mod/vimipad:editgroup', $context, $userid);
        if (
            $mode === workspace_service::MODE_GROUP
            && !self::can_edit_group($instance, $context, (int) $workspace->groupid, $userid)
        ) {
            throw new \moodle_exception('error:notingroup', 'mod_vimipad');
        }
    }

    /**
     * Look again whether somebody may change a map, now that the write lock is held.
     *
     * The caller has checked that before. But it may have waited for the lock, and
     * meanwhile the map can have been handed in, the activity switched to another kind
     * of map, or the person taken out of the group.
     *
     * @param int $workspaceid The map. The caller holds its write lock.
     * @param int $userid Who is about to change it.
     * @return void
     * @throws \moodle_exception If they may not, or if the map has been handed in.
     */
    public static function recheck_edit(int $workspaceid, int $userid): void {
        global $DB;

        $workspace = $DB->get_record('vimipad_workspace', ['id' => $workspaceid], '*', MUST_EXIST);
        if ((int) $workspace->locked === 1) {
            throw new \moodle_exception('error:workspacelocked', 'mod_vimipad');
        }
        $instance = $DB->get_record('vimipad', ['id' => (int) $workspace->vimipadid], '*', MUST_EXIST);
        $cm = get_coursemodule_from_instance('vimipad', (int) $instance->id, (int) $instance->course, false, MUST_EXIST);
        self::require_edit($instance, context_module::instance($cm->id), $workspace, $userid);
    }

    /**
     * The kind of a map: the collaboration mode it was made in.
     *
     * @param stdClass $workspace The workspace record.
     * @return int|null One of the workspace_service::MODE_* constants, or null if the record fits none.
     */
    public static function kind(stdClass $workspace): ?int {
        return match ([!empty($workspace->userid), !empty($workspace->groupid)]) {
            [true, false] => workspace_service::MODE_INDIVIDUAL,
            [false, true] => workspace_service::MODE_GROUP,
            [false, false] => workspace_service::MODE_COURSE,
            default => null,
        };
    }

    /**
     * Whether a map is of the kind the activity uses now. If not, it can only be read.
     *
     * @param stdClass $instance The vimipad instance.
     * @param stdClass $workspace The workspace record.
     * @return bool
     */
    public static function is_current(stdClass $instance, stdClass $workspace): bool {
        return self::kind($workspace) === (int) $instance->collaborationmode;
    }

    /**
     * Whether a grader reaches the individual map of somebody.
     *
     * @param context_module $context The module context.
     * @param int $ownerid Whose map it is.
     * @param int $userid The user who wants to see or grade it.
     * @return bool
     */
    public static function reaches_user(context_module $context, int $ownerid, int $userid): bool {
        if (!has_capability('mod/vimipad:grade', $context, $userid)) {
            return false;
        }
        $groupids = self::separated_groups($context, $userid);
        if ($groupids === null || $ownerid === $userid) {
            return true;
        }
        foreach ($groupids as $groupid) {
            if (groups_is_member($groupid, $ownerid)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The learners whose individual maps a grader reaches.
     *
     * @param context_module $context The module context.
     * @param int $userid The grader.
     * @return stdClass[] The users by id, sorted by name.
     */
    public static function reachable_learners(context_module $context, int $userid): array {
        $groupids = self::separated_groups($context, $userid);
        // No group at all is nobody. For the function below it would be everybody.
        return $groupids === [] ? []
            : get_enrolled_users($context, 'mod/vimipad:editown', $groupids ?? 0, 'u.*', 'u.lastname, u.firstname');
    }

    /**
     * The groups a user is limited to when it comes to other people.
     *
     * @param context_module $context The module context.
     * @param int $userid The user.
     * @return int[]|null The groups, or null if there is no limit.
     */
    private static function separated_groups(context_module $context, int $userid): ?array {
        [, $cm] = get_course_and_cm_from_cmid($context->instanceid, 'vimipad');
        if (
            groups_get_activity_groupmode($cm) != SEPARATEGROUPS
            || has_capability('moodle/site:accessallgroups', $context, $userid)
        ) {
            return null;
        }
        return array_map('intval', array_keys(groups_get_activity_allowed_groups($cm, $userid)));
    }

    /**
     * The condition for individual maps whose owner somebody may see. Other maps pass.
     *
     * @param context_module $context The module context.
     * @param int $userid The user.
     * @return array{0: string, 1: array} SQL about the workspace table with the alias ws, and its parameters.
     */
    public static function owner_scope(context_module $context, int $userid): array {
        global $DB;

        $groupids = self::separated_groups($context, $userid);
        if ($groupids === null) {
            return ['1 = 1', []];
        }
        [$insql, $params] = $DB->get_in_or_equal($groupids, SQL_PARAMS_NAMED, 'allowed', true, 0);
        $sql = "(ws.userid IS NULL OR ws.userid = :self
                 OR EXISTS (SELECT 1 FROM {groups_members} gm WHERE gm.userid = ws.userid AND gm.groupid $insql))";
        return [$sql, $params + ['self' => $userid]];
    }

    /**
     * The condition for the submissions somebody may see.
     *
     * Graders see all of them, with separate groups only those of their own groups and
     * of the members of these. Everybody else sees what they or their groups handed in, as
     * long as the group takes part in the activity: a group that left its grouping has no
     * way in here either. Whoever may not see the activity sees nothing.
     *
     * The settings for looking at the maps of other groups have no say here. They are
     * about maps as they are now.
     *
     * @param context_module $context The module context.
     * @param int $userid The user.
     * @return array{0: string, 1: array} SQL about the workspace table with the alias ws, and its parameters.
     */
    public static function submission_scope(context_module $context, int $userid): array {
        global $DB;

        if (!has_capability('mod/vimipad:view', $context, $userid)) {
            return ['1 = 0', []];
        }
        $grades = has_capability('mod/vimipad:grade', $context, $userid);
        if ($grades) {
            $groupids = self::separated_groups($context, $userid);
            if ($groupids === null) {
                return ['1 = 1', []];
            }
        } else {
            [$course, $cm] = get_course_and_cm_from_cmid($context->instanceid, 'vimipad');
            $groupids = array_map('intval', array_keys(
                groups_get_all_groups($course->id, $userid, (int) $cm->groupingid, 'g.id', false, true)
            ));
        }
        [$insql, $params] = $DB->get_in_or_equal($groupids, SQL_PARAMS_NAMED, 'subgroup', true, 0);
        $sql = "ws.userid = :subself OR ws.groupid $insql";
        $params['subself'] = $userid;
        if ($grades) {
            [$insql, $more] = $DB->get_in_or_equal($groupids, SQL_PARAMS_NAMED, 'submember', true, 0);
            $sql .= " OR (ws.userid IS NULL AND ws.groupid IS NULL)
                      OR EXISTS (SELECT 1 FROM {groups_members} gm WHERE gm.userid = ws.userid AND gm.groupid $insql)";
            $params += $more;
        }
        return ["($sql)", $params];
    }

    /**
     * Ensure that somebody may grade what was handed in from a map.
     *
     * @param context_module $context The module context.
     * @param int $workspaceid The map.
     * @param int $userid The user.
     * @return void
     * @throws \moodle_exception If not.
     */
    public static function require_grade(context_module $context, int $workspaceid, int $userid): void {
        global $DB;

        require_capability('mod/vimipad:grade', $context, $userid);
        [$scope, $params] = self::submission_scope($context, $userid);
        $sql = "SELECT 1 FROM {vimipad_workspace} ws WHERE ws.id = :id AND $scope";
        if (!$DB->record_exists_sql($sql, $params + ['id' => $workspaceid])) {
            throw new \moodle_exception('error:notingroup', 'mod_vimipad');
        }
    }

    /**
     * The groups within which learners may meet each other's work.
     *
     * @param context_module $context The module context.
     * @return int[]|null The groups that take part, or null if they are not separate.
     */
    public static function separate_groups(context_module $context): ?array {
        [, $cm] = get_course_and_cm_from_cmid($context->instanceid, 'vimipad');
        return groups_get_activity_groupmode($cm) == SEPARATEGROUPS
            ? array_map('intval', array_keys(self::eligible_groups($context)))
            : null;
    }

    /**
     * Whether a user may look at the map of a group.
     *
     * @param stdClass $instance The vimipad instance.
     * @param context_module $context The module context.
     * @param int $groupid The group.
     * @param int $userid The user.
     * @return bool
     */
    public static function can_view_group(
        stdClass $instance,
        context_module $context,
        int $groupid,
        int $userid
    ): bool {
        if (!has_capability('mod/vimipad:view', $context, $userid)) {
            return false;
        }
        return self::takes_part($context, $groupid)
            && (groups_is_member($groupid, $userid) || self::can_view_all_groups($instance, $context, $userid));
    }

    /**
     * Whether a user may change the map of a group.
     *
     * @param stdClass $instance The vimipad instance.
     * @param context_module $context The module context.
     * @param int $groupid The group.
     * @param int $userid The user.
     * @return bool
     */
    public static function can_edit_group(
        stdClass $instance,
        context_module $context,
        int $groupid,
        int $userid
    ): bool {
        if (isguestuser($userid) || !has_capability('mod/vimipad:editgroup', $context, $userid)) {
            return false;
        }
        return self::takes_part($context, $groupid)
            && (groups_is_member($groupid, $userid) || self::can_edit_all_groups($instance, $context, $userid));
    }

    /**
     * Whether a user may look at the maps of groups they do not belong to.
     *
     * @param stdClass $instance The vimipad instance.
     * @param context_module $context The module context.
     * @param int $userid The user.
     * @return bool
     */
    public static function can_view_all_groups(stdClass $instance, context_module $context, int $userid): bool {
        if (!has_capability('mod/vimipad:view', $context, $userid)) {
            return false;
        }
        if (is_siteadmin($userid)) {
            return true;
        }
        [, $cm] = get_course_and_cm_from_cmid($context->instanceid, 'vimipad');
        if ((int) groups_get_activity_groupmode($cm) === VISIBLEGROUPS) {
            return true;
        }
        return !empty($instance->allowcrossgroupview) && has_any_capability([
            'mod/vimipad:viewallgroups',
            'mod/vimipad:editallgroups',
            'moodle/site:accessallgroups',
        ], $context, $userid);
    }

    /**
     * Whether a user may change the maps of groups they do not belong to.
     *
     * Nobody may change what they may not see, so switching cross-group viewing
     * off switches cross-group editing off as well.
     *
     * @param stdClass $instance The vimipad instance.
     * @param context_module $context The module context.
     * @param int $userid The user.
     * @return bool
     */
    public static function can_edit_all_groups(stdClass $instance, context_module $context, int $userid): bool {
        if (isguestuser($userid) || !has_capability('mod/vimipad:editgroup', $context, $userid)) {
            return false;
        }
        if (is_siteadmin($userid)) {
            return true;
        }
        return !empty($instance->allowcrossgroupedit)
            && self::can_view_all_groups($instance, $context, $userid)
            && has_any_capability(['mod/vimipad:editallgroups', 'moodle/site:accessallgroups'], $context, $userid);
    }

    /**
     * The groups that take part in the activity: those of its grouping, or every
     * participating group of the course when it has none.
     *
     * @param context_module $context The module context.
     * @return stdClass[] The groups, keyed by id.
     */
    public static function eligible_groups(context_module $context): array {
        [$course, $cm] = get_course_and_cm_from_cmid($context->instanceid, 'vimipad');
        return groups_get_all_groups($course->id, 0, (int) $cm->groupingid, 'g.*', false, true);
    }

    /**
     * The groups whose maps a user may open, own groups first.
     *
     * @param stdClass $instance The vimipad instance.
     * @param context_module $context The module context.
     * @param int $userid The user.
     * @return stdClass[] The groups, keyed by id.
     */
    public static function viewable_groups(stdClass $instance, context_module $context, int $userid): array {
        if (!has_capability('mod/vimipad:view', $context, $userid)) {
            return [];
        }
        [$course, $cm] = get_course_and_cm_from_cmid($context->instanceid, 'vimipad');
        $groups = groups_get_all_groups($course->id, $userid, (int) $cm->groupingid, 'g.*', false, true);
        if (self::can_view_all_groups($instance, $context, $userid)) {
            $groups += self::eligible_groups($context);
        }
        return $groups;
    }

    /**
     * Whether a user may read a workspace as it is now.
     *
     * This is about the current state of a map and everything that leads to it:
     * elements, operations, revisions, positions, export. What was handed in for
     * grading is a snapshot of its own and not covered here.
     *
     * @param stdClass $instance The vimipad instance.
     * @param context_module $context The module context.
     * @param stdClass $workspace The workspace record.
     * @param int $userid The user.
     * @return bool
     */
    public static function can_view_workspace(
        stdClass $instance,
        context_module $context,
        stdClass $workspace,
        int $userid
    ): bool {
        if (!has_capability('mod/vimipad:view', $context, $userid)) {
            return false;
        }
        if (self::kind($workspace) === null) {
            return false;
        }
        if (!empty($workspace->userid)) {
            return (int) $workspace->userid === $userid
                || self::reaches_user($context, (int) $workspace->userid, $userid);
        }
        if (!empty($workspace->groupid)) {
            // Being allowed to grade is no reason to see the current map of a
            // group. Graders work on the snapshot that was handed in, which the
            // grading tab reads by itself, so later edits stay with the group.
            return self::can_view_group($instance, $context, (int) $workspace->groupid, $userid);
        }
        // The shared map belongs to everyone while the activity uses one. A
        // leftover from an earlier collaboration mode is for graders only.
        return (int) $instance->collaborationmode === workspace_service::MODE_COURSE
            || has_capability('mod/vimipad:grade', $context, $userid);
    }

    /**
     * The condition for the maps whose activity somebody may see in the report.
     *
     * Of group maps these are the ones they may open, of individual maps those in
     * {@see owner_scope()}.
     *
     * @param stdClass $instance The vimipad instance.
     * @param context_module $context The module context.
     * @param int $userid The user.
     * @return array{0: string, 1: array} SQL about the workspace table with the alias ws, and its parameters.
     */
    public static function report_scope(stdClass $instance, context_module $context, int $userid): array {
        global $DB;

        $groupids = array_keys(self::viewable_groups($instance, $context, $userid));
        [$insql, $params] = $DB->get_in_or_equal($groupids, SQL_PARAMS_NAMED, 'viewable', true, 0);
        $sql = "ws.vimipadid = :instanceid AND (ws.groupid IS NULL OR ws.groupid $insql)";
        $params['instanceid'] = $instance->id;

        [$ownersql, $ownerparams] = self::owner_scope($context, $userid);
        return ["$sql AND $ownersql", $params + $ownerparams];
    }

    /**
     * Enforce read access to a workspace.
     *
     * @param stdClass $instance The vimipad instance.
     * @param context_module $context The module context.
     * @param stdClass $workspace The workspace record.
     * @param int $userid The user.
     * @return void
     * @throws \required_capability_exception If the user may not read it.
     */
    public static function require_view(
        stdClass $instance,
        context_module $context,
        stdClass $workspace,
        int $userid
    ): void {
        require_capability('mod/vimipad:view', $context, $userid);
        if (!self::can_view_workspace($instance, $context, $workspace, $userid)) {
            $capability = empty($workspace->groupid) ? 'mod/vimipad:grade' : 'mod/vimipad:viewallgroups';
            throw new \required_capability_exception($context, $capability, 'nopermissions', '');
        }
    }

    /**
     * Whether a group takes part in the activity.
     *
     * Group ids arrive from the browser. A group of another course, or one outside
     * the grouping, must neither open nor create a map here.
     *
     * @param context_module $context The module context.
     * @param int $groupid The group.
     * @return bool
     */
    private static function takes_part(context_module $context, int $groupid): bool {
        return isset(self::eligible_groups($context)[$groupid]);
    }
}
