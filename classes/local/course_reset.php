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

use mod_vimipad\local\service\snapshot_service;
use stdClass;

/**
 * Empties the activities of a course for the next round.
 *
 * Settings, the reference map and the rubric stay. What people have made goes.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class course_reset {
    /**
     * Do what the reset form of a course asks for.
     *
     * @param stdClass $data The choices, with courseid and timeshift.
     * @return array[] What was done: component, item and error for each step.
     */
    public static function run(stdClass $data): array {
        global $DB;

        $done = [];
        $instances = $DB->get_records('vimipad', ['course' => $data->courseid]);
        $ids = array_map('intval', array_keys($instances));
        $asked = static fn(string $what): bool => !empty($data->{"reset_vimipad_$what"});

        $transaction = $DB->start_delegated_transaction();
        if ($asked('maps')) {
            cleanup::delete_workspaces(self::of_activities('SELECT ws.id FROM {vimipad_workspace} ws', $ids));
            $done[] = 'reset:maps';
        } else if ($asked('submissions')) {
            self::delete_submissions($ids);
            $done[] = 'reset:submissions';
        } else {
            // The gradebook takes its grades from here. If it is to be emptied, it would
            // otherwise have them back at once.
            if ($asked('grades') || !empty($data->reset_gradebook_grades)) {
                self::delete_assessments($ids);
                $done[] = 'reset:grades';
            }
            if ($asked('peerreviews')) {
                $DB->delete_records_list('vimipad_peerreview', 'id', self::of_activities(
                    'SELECT pr.id
                       FROM {vimipad_peerreview} pr
                       JOIN {vimipad_snapshot} s ON s.id = pr.snapshotid
                       JOIN {vimipad_workspace} ws ON ws.id = s.workspaceid',
                    $ids
                ));
                $done[] = 'reset:peerreviews';
            }
        }
        $gradesgone = array_intersect($done, ['reset:maps', 'reset:submissions', 'reset:grades']) !== [];
        if ($gradesgone) {
            $DB->delete_records_list('vimipad_grade', 'vimipadid', $ids);
        }
        $transaction->allow_commit();
        if ($gradesgone) {
            foreach ($instances as $instance) {
                vimipad_grade_item_update($instance, 'reset');
            }
        }
        $done = array_map(static fn(string $key): string => get_string($key, 'mod_vimipad'), $done);

        if (!empty($data->timeshift)) {
            shift_course_mod_dates('vimipad', ['duedate', 'cutoffdate'], $data->timeshift, $data->courseid);
            vimipad_refresh_events((int) $data->courseid);
            $done[] = get_string('date');
        }
        $component = get_string('modulenameplural', 'mod_vimipad');
        return array_map(
            static fn(string $item): array => ['component' => $component, 'item' => $item, 'error' => false],
            $done
        );
    }

    /**
     * Take back what was handed in. The maps stay, and can be worked on again.
     *
     * @param int[] $ids The activities.
     */
    private static function delete_submissions(array $ids): void {
        global $DB;

        cleanup::delete_submissions(self::of_activities(
            'SELECT s.id FROM {vimipad_snapshot} s JOIN {vimipad_workspace} ws ON ws.id = s.workspaceid',
            $ids
        ));
        $workspaceids = self::of_activities('SELECT ws.id FROM {vimipad_workspace} ws', $ids);
        $DB->delete_records_list('vimipad_submissionintent', 'workspaceid', $workspaceids);
        if ($workspaceids !== []) {
            [$insql, $params] = $DB->get_in_or_equal($workspaceids);
            $DB->set_field_select('vimipad_workspace', 'submittedsnapshotid', null, "id $insql", $params);
            $DB->set_field_select('vimipad_workspace', 'locked', 0, "id $insql", $params);
        }
    }

    /**
     * Take back what teachers have said about submissions. These stay as they were handed
     * in, and can be graded again.
     *
     * @param int[] $ids The activities.
     */
    private static function delete_assessments(array $ids): void {
        global $DB;

        $snapshotids = self::of_activities(
            'SELECT s.id FROM {vimipad_snapshot} s JOIN {vimipad_workspace} ws ON ws.id = s.workspaceid',
            $ids
        );
        cleanup::delete_assessments($snapshotids);
        if ($snapshotids !== []) {
            [$insql, $params] = $DB->get_in_or_equal($snapshotids);
            [$instatus, $statuses] = $DB->get_in_or_equal([
                snapshot_service::STATUS_GRADED,
                snapshot_service::STATUS_RETURNED,
            ]);
            $DB->set_field_select(
                'vimipad_snapshot',
                'status',
                snapshot_service::STATUS_SUBMITTED,
                "id $insql AND status $instatus",
                [...$params, ...$statuses]
            );
        }
    }

    /**
     * The ids that a query finds in some activities.
     *
     * @param string $sql The query, with the maps as ws and without a condition.
     * @param int[] $ids The activities.
     * @return int[]
     */
    private static function of_activities(string $sql, array $ids): array {
        global $DB;

        [$insql, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED, 'vid', true, 0);
        return array_map('intval', $DB->get_fieldset_sql("$sql WHERE ws.vimipadid $insql", $params));
    }
}
