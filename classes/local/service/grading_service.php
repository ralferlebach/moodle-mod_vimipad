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

namespace mod_vimipad\local\service;

use mod_vimipad\local\clock;
use mod_vimipad\local\submission_cohort;
use stdClass;

/**
 * Stores per-user grades and feedback and pushes them to the gradebook.
 *
 * The vimipad_grade table is the plugin's source of truth; vimipad_update_grades
 * reads it and calls the gradebook. In group mode the grade applies to every
 * member of the owning group. Internal (\mod_vimipad\local).
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class grading_service {
    /**
     * Save a grade for the recipients of a submitted snapshot and update the
     * gradebook and snapshot status.
     *
     * The gradebook is told every time, so that saving once more brings to an end what was cut
     * off or refused. Only what has changed is written and logged.
     *
     * @param stdClass $instance The vimipad instance.
     * @param stdClass $workspace The graded workspace.
     * @param int $snapshotid The graded snapshot id.
     * @param float|null $grade The raw grade, or null to clear.
     * @param string $feedback Overall feedback text.
     * @param int $feedbackformat The feedback text format.
     * @param int $graderid The grading user id.
     * @return int[] Those whose grade the gradebook has not taken, for example because it is locked there.
     *         Nothing is logged or complete until it has all of them.
     */
    public function save_grade(
        stdClass $instance,
        stdClass $workspace,
        int $snapshotid,
        ?float $grade,
        string $feedback,
        int $feedbackformat,
        int $graderid
    ): array {
        global $DB, $CFG;
        require_once($CFG->dirroot . '/mod/vimipad/lib.php');

        \mod_vimipad\local\policy\limits::check_text(
            $feedback,
            \mod_vimipad\local\policy\limits::MAX_TEXT,
            'gradefeedback'
        );

        // Server-side grade domain: 0 <= grade <= activity maximum (points
        // grading only). UI limits are not a contract.
        if ($grade !== null && !\mod_vimipad\local\policy\points_input::in_range($grade, (float) $instance->grade)) {
            throw new \moodle_exception(
                'error:gradeoutofrange',
                'mod_vimipad',
                '',
                format_float((float) $instance->grade, 2)
            );
        }

        $cm = get_coursemodule_from_instance('vimipad', $instance->id, 0, false, MUST_EXIST);
        $context = \context_module::instance($cm->id);

        // The grade goes to the cohort frozen at submission time; membership
        // changes after submitting do not shift it. Legacy snapshots without a
        // stored cohort fall back to resolving the current membership.
        $snapshot = $DB->get_record('vimipad_snapshot', ['id' => $snapshotid], 'id, status, cohortjson, gradepending', MUST_EXIST);
        $cohort = submission_cohort::members((string) $snapshot->cohortjson);
        $recipients = $this->existing_users($cohort ?? $this->resolve_recipients($workspace, $context));
        $now = clock::now();

        // Load existing plugin-grades for all recipients once, instead of a
        // get_record() per recipient, which would scale with the cohort. Wrap the plugin-table
        // writes in a transaction so a large cohort commits atomically.
        $existingby = [];
        if ($recipients !== []) {
            [$insql, $inparams] = $DB->get_in_or_equal($recipients, SQL_PARAMS_NAMED, 'u');
            $inparams['vid'] = $instance->id;
            foreach (
                $DB->get_records_select(
                    'vimipad_grade',
                    "vimipadid = :vid AND userid $insql",
                    $inparams
                ) as $g
            ) {
                $existingby[(int) $g->userid] = $g;
            }
        }

        $same = static fn(?stdClass $old): bool => $old !== null
            && ($old->grade === null ? null : round((float) $old->grade, 5)) === ($grade === null ? null : round($grade, 5))
            && (string) $old->feedback === $feedback
            && (int) $old->feedbackformat === $feedbackformat
            && (int) $old->snapshotid === $snapshotid
            && (int) $old->grader === $graderid;
        $news = $snapshot->gradepending || (int) $snapshot->status !== snapshot_service::STATUS_GRADED;

        $transaction = $DB->start_delegated_transaction();
        foreach ($recipients as $userid) {
            $existing = $existingby[(int) $userid] ?? null;
            if ($same($existing)) {
                continue;
            }
            $news = true;
            $record = (object) [
                'vimipadid' => $instance->id,
                'userid' => $userid,
                'grade' => $grade,
                'feedback' => $feedback,
                'feedbackformat' => $feedbackformat,
                'snapshotid' => $snapshotid,
                'grader' => $graderid,
                'timemodified' => $now,
            ];
            if ($existing) {
                $record->id = $existing->id;
                $DB->update_record('vimipad_grade', $record);
            } else {
                $record->timecreated = $now;
                $DB->insert_record('vimipad_grade', $record);
            }
        }
        if ($news) {
            // Whatever happens from here on, the next attempt knows that this one was not finished.
            $DB->set_field('vimipad_snapshot', 'gradepending', 1, ['id' => $snapshotid]);
        }
        $transaction->allow_commit();

        // Push to the gradebook after the plugin-table writes are committed.
        // (Gradebook updates are Moodle-side and cannot be safely batched into
        // the same transaction.)
        // Moodle needs about 30 milliseconds for each person, and all at once is not faster than
        // one after the other. A course that shares one map can have more than a thousand.
        \core_php_time_limit::raise(60 + count($recipients));
        $refused = [];
        foreach ($recipients as $userid) {
            if (vimipad_update_grades($instance, $userid) !== GRADE_UPDATE_OK) {
                $refused[] = $userid;
            }
        }
        $refused = $this->without_their_grade($instance, $refused);
        if ($refused !== []) {
            // The grades stay here, where Moodle fetches them when the activity is unlocked. The work is not done.
            $DB->set_field('vimipad_snapshot', 'gradepending', 1, ['id' => $snapshotid]);
            return $refused;
        }

        $DB->update_record('vimipad_snapshot', (object) [
            'id' => $snapshotid,
            'status' => snapshot_service::STATUS_GRADED,
            'gradepending' => 0,
        ]);

        if ($news) {
            $eventdata = ['context' => $context, 'objectid' => (int) $snapshotid, 'userid' => $graderid];
            if (!empty($workspace->userid)) {
                $eventdata['relateduserid'] = (int) $workspace->userid;
            }
            \mod_vimipad\event\snapshot_graded::create($eventdata)->trigger();
        }

        \mod_vimipad\local\completion_updater::refresh((int) $instance->id, $recipients);
        return [];
    }

    /**
     * Those of some users for whom the gradebook has something else than we do.
     *
     * A locked grade is refused even if it is the right one. That is no reason to complain. If a teacher has
     * overridden a grade in the gradebook, the feedback there is theirs.
     *
     * @param stdClass $instance The activity.
     * @param int[] $userids The users.
     * @return int[]
     */
    private function without_their_grade(stdClass $instance, array $userids): array {
        global $DB;

        if ($userids === []) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);
        $there = $DB->get_records_sql(
            "SELECT g.userid, g.rawgrade, g.feedback, g.overridden
               FROM {grade_grades} g
               JOIN {grade_items} i ON i.id = g.itemid
              WHERE i.itemtype = 'mod' AND i.itemmodule = 'vimipad' AND i.itemnumber = 0
                    AND i.iteminstance = :instance AND g.userid $insql",
            ['instance' => $instance->id] + $params
        );
        $round = static fn($grade): ?float => $grade === null ? null : round((float) $grade, 5);
        return array_values(array_filter($userids, function (int $userid) use ($instance, $there, $round): bool {
            $here = $this->get_user_grades($instance, $userid)[$userid] ?? null;
            $record = $there[$userid] ?? null;
            return $round($here->rawgrade ?? null) !== $round($record->rawgrade ?? null)
                || (empty($record->overridden) && (string) ($here->feedback ?? '') !== (string) ($record->feedback ?? ''));
        }));
    }

    /**
     * Those of some users whose accounts have not been deleted.
     *
     * Always in the same order: two teachers who grade the same people at the same moment would otherwise
     * lock each other out in the database.
     *
     * @param int[] $userids The users.
     * @return int[]
     */
    private function existing_users(array $userids): array {
        global $DB;

        if ($userids === []) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);
        $there = array_map('intval', $DB->get_fieldset_select('user', 'id', "id $insql AND deleted = 0", $params));
        sort($there);
        return $there;
    }

    /**
     * Resolve which users a grade applies to for a workspace.
     *
     * @param stdClass $workspace The workspace record.
     * @param \context_module $context The activity context.
     * @return int[] The recipient user ids.
     */
    public function resolve_recipients(stdClass $workspace, \context_module $context): array {
        if (!empty($workspace->userid)) {
            return [(int) $workspace->userid];
        }
        // The map of a group, or the shared one of the course: the grade applies to everybody in
        // it who may submit. A teacher who looks after the group is a member as well, but not that.
        $users = get_enrolled_users($context, 'mod/vimipad:submit', (int) ($workspace->groupid ?? 0), 'u.id');
        return array_map('intval', array_keys($users));
    }

    /**
     * Read the stored grade for a user, in the gradebook shape.
     *
     * @param stdClass $instance The vimipad instance.
     * @param int $userid The user id, or 0 for all users.
     * @return array<int,stdClass> Grade objects keyed by user id.
     */
    public function get_user_grades(stdClass $instance, int $userid = 0): array {
        global $DB;

        $params = ['vimipadid' => $instance->id];
        if ($userid) {
            $params['userid'] = $userid;
        }
        $rows = $DB->get_records('vimipad_grade', $params);

        $grades = [];
        foreach ($rows as $row) {
            // What the teacher wrote reaches the learner without points as well.
            if ($row->grade === null && trim((string) $row->feedback) === '') {
                continue;
            }
            $grades[(int) $row->userid] = (object) [
                'userid' => (int) $row->userid,
                'rawgrade' => $row->grade === null ? null : (float) $row->grade,
                'feedback' => $row->feedback,
                'feedbackformat' => (int) $row->feedbackformat,
                'dategraded' => (int) $row->timemodified,
            ];
        }
        return $grades;
    }

    /**
     * The grade and feedback shown to a learner for their own submission.
     *
     * Returns the learner's grade row (grade, feedback text, the graded
     * snapshot id — with its revision and workspace so the assessed map can be
     * shown — and when it was graded), or null when the learner has no graded
     * submission yet. Feedback without points counts. In group mode the grade is stored per member, so the
     * member's own row is returned.
     *
     * @param stdClass $instance The activity instance.
     * @param int $userid The learner.
     * @return stdClass|null The feedback record, or null if not graded.
     */
    public function get_feedback_for_user(stdClass $instance, int $userid): ?stdClass {
        global $DB;

        $row = $DB->get_record('vimipad_grade', ['vimipadid' => $instance->id, 'userid' => $userid]);
        if (!$row || ($row->grade === null && trim((string) $row->feedback) === '')) {
            return null;
        }
        // If the graded snapshot is known, resolve its revision and workspace so
        // the learner can view the exact map that was assessed.
        $snapshotrevision = null;
        $snapshotworkspaceid = null;
        if ($row->snapshotid !== null) {
            $snap = $DB->get_record(
                'vimipad_snapshot',
                ['id' => (int) $row->snapshotid],
                'id, revision, workspaceid',
                IGNORE_MISSING
            );
            if ($snap) {
                $snapshotrevision = (int) $snap->revision;
                $snapshotworkspaceid = (int) $snap->workspaceid;
            }
        }
        return (object) [
            'grade' => $row->grade === null ? null : (float) $row->grade,
            'grademax' => (float) $instance->grade,
            'feedback' => (string) $row->feedback,
            'feedbackformat' => (int) $row->feedbackformat,
            'snapshotid' => $row->snapshotid !== null ? (int) $row->snapshotid : null,
            'snapshotrevision' => $snapshotrevision,
            'snapshotworkspaceid' => $snapshotworkspaceid,
            'dategraded' => (int) $row->timemodified,
        ];
    }

    /**
     * Keep a submission as the reference solution of the activity, or none.
     *
     * The map is copied. So the solution outlives the submission: a backup without the data of
     * learners has it, and so does the activity after its author was deleted.
     *
     * @param int $vimipadid The activity.
     * @param stdClass|null $snapshot The submission, or null for no reference solution.
     * @return void
     */
    public function set_reference(int $vimipadid, ?stdClass $snapshot): void {
        global $DB;

        $DB->update_record('vimipad', (object) [
            'id' => $vimipadid,
            'referencesnapshotid' => $snapshot === null ? null : (int) $snapshot->id,
            'referencemapjson' => $snapshot?->snapshotjson,
        ]);
    }
}
