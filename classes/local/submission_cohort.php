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

use stdClass;

/**
 * Who a submission was handed in for: the people that its grade goes to.
 *
 * They are kept with the submission as a list of user ids, because the membership of a
 * group can change afterwards. Where somebody has to be forgotten, 0 takes their place.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class submission_cohort {
    /**
     * The people of a submission.
     *
     * @param string|null $json The stored list.
     * @return int[]|null Their ids without those who were forgotten, or null if none were stored.
     */
    public static function members(?string $json): ?array {
        $ids = json_decode((string) $json, true);
        return is_array($ids) && $ids !== []
            ? array_values(array_filter(array_map('intval', $ids)))
            : null;
    }

    /**
     * The condition that somebody is among the people of a submission.
     *
     * @param int $userid The user.
     * @return array{0: string, 1: array} SQL about the table vimipad_snapshot with the alias s, and its parameters.
     */
    public static function includes_sql(int $userid): array {
        global $DB;

        // The list reads [3,14,15]. With a comma at both ends no id is part of another.
        $list = "REPLACE(REPLACE(s.cohortjson, '[', ','), ']', ',')";
        return [$DB->sql_like($list, ':cohortuser'), ['cohortuser' => "%,$userid,%"]];
    }

    /**
     * Forget people in the submissions of an activity.
     *
     * @param int $vimipadid The activity instance.
     * @param int[] $userids The people.
     */
    public static function forget(int $vimipadid, array $userids): void {
        global $DB;

        foreach ($userids as $userid) {
            foreach (self::of_user($vimipadid, (int) $userid) as $snapshot) {
                $ids = array_map(
                    static fn($id): int => (int) $id === (int) $userid ? 0 : (int) $id,
                    json_decode($snapshot->cohortjson, true)
                );
                $DB->set_field('vimipad_snapshot', 'cohortjson', json_encode($ids), ['id' => $snapshot->id]);
            }
        }
    }

    /**
     * The submissions of an activity that were handed in for somebody.
     *
     * @param int $vimipadid The activity instance.
     * @param int $userid The user.
     * @return stdClass[] Records with id, revision, timecreated and cohortjson.
     */
    public static function of_user(int $vimipadid, int $userid): array {
        global $DB;

        [$includes, $params] = self::includes_sql($userid);
        return $DB->get_records_sql(
            "SELECT s.id, s.revision, s.timecreated, s.cohortjson
               FROM {vimipad_snapshot} s
               JOIN {vimipad_workspace} ws ON ws.id = s.workspaceid
              WHERE ws.vimipadid = :vid AND $includes
           ORDER BY s.id",
            $params + ['vid' => $vimipadid]
        );
    }
}
