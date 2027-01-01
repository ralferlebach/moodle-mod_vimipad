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
use stdClass;

/**
 * Public facade for questions about submitted snapshots.
 *
 * Plugins that copy a submitted map elsewhere - a gallery materialising an
 * album, for instance - need to know whose work the copy contains, so their own
 * privacy provider can find, export and anonymise it. That question can only be
 * answered from the operation log and the element authorship columns, which are
 * internal. This facade answers it without exposing the schema, so consumers do
 * not have to query \mod_vimipad\local tables directly.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class submissions {
    /**
     * The submissions of an activity that somebody may see, the oldest first.
     *
     * Each entry has the integer properties 'id' (of the submission), 'userid' (0 unless
     * one person handed it in) and 'groupid' (0 unless a group did), and the strings
     * 'mapjson' and 'profile'. The latter is the diagram form of the activity. Which one a
     * map has is said by the map itself. Whether the user may enter the activity at all is
     * a question for the course module and is not asked here.
     *
     * Whoever shows submissions elsewhere uses this and no rule of their own, so that a
     * map is not hidden in one place and open in another.
     *
     * @param int $cmid The course module of the activity.
     * @param int $userid The user.
     * @param int $limit The most entries to return, the latest ones, or 0 for all.
     * @param int[]|null $maps The ids of the submissions whose map is wanted, or null for all. A map can
     *     have some megabytes, so a list should not ask for them. For the others 'mapjson' is null.
     * @return stdClass[] The entries.
     */
    public static function visible(int $cmid, int $userid, int $limit = 0, ?array $maps = null): array {
        global $DB;

        [$scope, $params] = access::submission_scope(\context_module::instance($cmid), $userid);
        $records = $DB->get_records_sql(
            "SELECT s.id, ws.userid, ws.groupid, v.defaultprofile AS profile
               FROM {vimipad_workspace} ws
               JOIN {vimipad_snapshot} s ON s.id = ws.submittedsnapshotid
               JOIN {vimipad} v ON v.id = ws.vimipadid
              WHERE ws.vimipadid = :vimipadid AND $scope
           ORDER BY s.timecreated DESC, s.id DESC",
            $params + ['vimipadid' => self::instance($cmid)],
            0,
            $limit
        );
        $wanted = $maps === null ? array_keys($records) : array_intersect(array_keys($records), $maps);
        $jsons = $DB->get_records_list('vimipad_snapshot', 'id', $wanted, '', 'id, snapshotjson');
        return array_values(array_map(static fn(stdClass $record): stdClass => (object) [
            'id' => (int) $record->id,
            'userid' => (int) $record->userid,
            'groupid' => (int) $record->groupid,
            'mapjson' => isset($jsons[$record->id]) ? (string) $jsons[$record->id]->snapshotjson : null,
            'profile' => (string) $record->profile,
        ], array_reverse($records)));
    }

    /**
     * Which submissions still exist, as far as somebody can tell.
     *
     * A submission that was replaced by a newer one is gone for those who may see the
     * newer one. For everybody else it is still there.
     *
     * @param int $cmid The course module of the activity.
     * @param int[] $ids The submissions in question.
     * @param int|null $userid The user, or null for somebody who may not enter the activity.
     * @return int[] Those that exist.
     */
    public static function existing(int $cmid, array $ids, ?int $userid): array {
        global $DB;

        if ($ids === []) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED, 'id');
        $params['vimipadid'] = self::instance($cmid);
        $sql = "SELECT s.id
                  FROM {vimipad_snapshot} s
                  JOIN {vimipad_workspace} ws ON ws.id = s.workspaceid
                 WHERE s.id $insql AND ws.vimipadid = :vimipadid AND ws.submittedsnapshotid IS NOT NULL";
        $there = $DB->get_fieldset_sql($sql, $params);
        if ($userid !== null) {
            [$scope, $more] = access::submission_scope(\context_module::instance($cmid), $userid);
            $there = array_diff(
                $there,
                $DB->get_fieldset_sql("$sql AND ws.submittedsnapshotid <> s.id AND $scope", $params + $more)
            );
        }
        return array_values(array_map('intval', $there));
    }

    /**
     * The reference map of an activity. It gives the solution away.
     *
     * @param int $cmid The course module of the activity.
     * @param int $userid The user.
     * @return string|null The map, or null if there is none or the user may not grade.
     */
    public static function reference(int $cmid, int $userid): ?string {
        return has_capability('mod/vimipad:grade', \context_module::instance($cmid), $userid)
            ? self::stored_reference($cmid) : null;
    }

    /**
     * Whether an activity has a reference map.
     *
     * @param int $cmid The course module of the activity.
     * @return bool
     */
    public static function has_reference(int $cmid): bool {
        return self::stored_reference($cmid) !== null;
    }

    /**
     * The reference map as it is stored.
     *
     * @param int $cmid The course module of the activity.
     * @return string|null
     */
    private static function stored_reference(int $cmid): ?string {
        global $DB;

        $map = (string) $DB->get_field('vimipad', 'referencemapjson', ['id' => self::instance($cmid)]);
        return $map === '' ? null : $map;
    }

    /**
     * The activity of a course module.
     *
     * @param int $cmid The course module.
     * @return int
     */
    private static function instance(int $cmid): int {
        return (int) get_coursemodule_from_id('vimipad', $cmid, 0, false, MUST_EXIST)->instance;
    }

    /**
     * The users who contributed to the workspace a snapshot was taken from.
     *
     * For an individual workspace this is normally just its owner. For a group
     * workspace it is every group member who actually did something, which is
     * the case that matters: a frozen group map is joint work, so a copy of it
     * carries several people's contributions rather than one author's.
     *
     * Anonymised contributions (recorded as user 0 after a deletion request) are
     * not returned: there is no longer a person to attribute them to.
     *
     * @param int $snapshotid The snapshot id.
     * @return int[] The contributing user ids, ascending. Empty if unknown.
     */
    public static function contributors(int $snapshotid): array {
        global $DB;

        $workspaceid = $DB->get_field('vimipad_snapshot', 'workspaceid', ['id' => $snapshotid]);
        if (!$workspaceid) {
            return [];
        }
        return self::workspace_contributors((int) $workspaceid);
    }

    /**
     * The users who contributed to a workspace.
     *
     * @param int $workspaceid The workspace id.
     * @return int[] The contributing user ids, ascending. Empty if unknown.
     */
    public static function workspace_contributors(int $workspaceid): array {
        global $DB;

        // The operation log is the authoritative record of who did what: element
        // authorship columns can be rewritten by later edits, the log cannot.
        $sql = "SELECT DISTINCT userid
                  FROM {vimipad_operation}
                 WHERE workspaceid = :workspaceid AND userid > 0";
        $ids = $DB->get_fieldset_sql($sql, ['workspaceid' => $workspaceid]);

        // A workspace filled by import or restore may have no operations; fall
        // back to the element authorship so such a map is not left unattributed.
        if (empty($ids)) {
            $sql = "SELECT DISTINCT createdby
                      FROM {vimipad_node}
                     WHERE workspaceid = :workspaceid AND createdby > 0";
            $ids = $DB->get_fieldset_sql($sql, ['workspaceid' => $workspaceid]);
        }

        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids);
        return $ids;
    }
}
