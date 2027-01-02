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

namespace mod_vimipad;

use mod_vimipad\local\service\grading_service;
use mod_vimipad\local\service\snapshot_service;
use mod_vimipad\local\service\workspace_service;

/**
 * Grading lifecycle contracts.
 *
 * (a) The server validates the grade domain (0..activity maximum, points
 * only); (b) the grade goes to the recipient cohort frozen at submission time,
 * not to whoever is a member at grading time; (c) reopening withdraws the
 * submitted state of ungraded snapshots (STATUS_REOPENED sorts below draft so
 * "status >= submitted" consumers exclude it) while a graded snapshot and its
 * grade remain as history.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_vimipad\local\service\grading_service
 * @covers     \mod_vimipad\local\service\workspace_service
 * @covers     \mod_vimipad\local\service\snapshot_service
 */
final class grading_lifecycle_test extends \advanced_testcase {
    /**
     * Create a course and a group-mode activity with two group members.
     *
     * @param array $settings More settings of the activity.
     * @return array{0: \stdClass, 1: \stdClass, 2: \stdClass, 3: \stdClass, 4: \stdClass, 5: \stdClass}
     *     [course, instance, group, membera, memberb, workspace]
     */
    private function setup_group_activity(array $settings = []): array {
        global $DB;
        $gen = $this->getDataGenerator();
        $course = $gen->create_course(['enablecompletion' => 1]);
        $instance = $gen->create_module('vimipad', $settings + [
            'course' => $course->id, 'grade' => 100, 'collaborationmode' => workspace_service::MODE_GROUP,
        ]);
        $membera = $gen->create_user();
        $memberb = $gen->create_user();
        $gen->enrol_user($membera->id, $course->id, 'student');
        $gen->enrol_user($memberb->id, $course->id, 'student');
        $group = $gen->create_group(['courseid' => $course->id]);
        groups_add_member($group, $membera);
        groups_add_member($group, $memberb);

        $now = time();
        $wsid = (int) $DB->insert_record('vimipad_workspace', (object) [
            'vimipadid' => $instance->id, 'userid' => null, 'groupid' => $group->id,
            'currentrevision' => 1, 'locked' => 0, 'timecreated' => $now, 'timemodified' => $now,
        ]);
        $workspace = $DB->get_record('vimipad_workspace', ['id' => $wsid], '*', MUST_EXIST);

        return [$course, $instance, $group, $membera, $memberb, $workspace];
    }

    /**
     * A grade reaches exactly those who have handed in, and is logged when it changes.
     *
     * Saving once more brings to an end what was cut off after the grades had been stored.
     */
    public function test_saving_a_grade_again(): void {
        global $CFG, $DB;
        require_once($CFG->libdir . '/gradelib.php');
        $this->resetAfterTest();
        [$course, $instance, $group, $membera, $memberb, $workspace] = $this->setup_group_activity();
        $snapshotid = (int) (new snapshot_service())->finalize($instance, $workspace, (int) $membera->id)->id;
        // One leaves the group and somebody else joins after the submission.
        $late = $this->getDataGenerator()->create_and_enrol($course, 'student');
        groups_remove_member($group, $memberb);
        groups_add_member($group, $late);

        $sink = $this->redirectEvents();
        $save = function (?float $grade, string $feedback, int $by = 2) use ($instance, $workspace, $snapshotid, $sink): int {
            $sink->clear();
            (new grading_service())->save_grade($instance, $workspace, $snapshotid, $grade, $feedback, FORMAT_PLAIN, $by);
            return count(array_filter(
                $sink->get_events(),
                static fn($one): bool => $one instanceof \mod_vimipad\event\snapshot_graded
            ));
        };
        $book = function () use ($course, $instance, $membera, $memberb, $late): array {
            $ids = [(int) $membera->id, (int) $memberb->id, (int) $late->id];
            $grades = grade_get_grades($course->id, 'mod', 'vimipad', $instance->id, $ids)->items[0]->grades;
            return array_map(static fn(int $id): array => [$grades[$id]->grade, (string) $grades[$id]->feedback], $ids);
        };

        $this->assertSame(1, $save(80.0, 'Good'));
        $this->assertEquals([[80, 'Good'], [80, 'Good'], [null, '']], $book());
        $rows = $DB->get_records('vimipad_grade', ['vimipadid' => $instance->id], 'id');
        $this->assertCount(2, $rows);
        $this->mock_clock_with_frozen(time() + 60);
        $this->assertSame(0, $save(80.0, 'Good'));
        $this->assertEquals($rows, $DB->get_records('vimipad_grade', ['vimipadid' => $instance->id], 'id'));

        // Cut off after the first of them: the gradebook lacks the second, and the submission counts as not graded.
        $itemid = $DB->get_field('grade_items', 'id', ['itemmodule' => 'vimipad', 'iteminstance' => $instance->id]);
        $DB->delete_records('grade_grades', ['itemid' => $itemid, 'userid' => $memberb->id]);
        $DB->set_field('vimipad_snapshot', 'status', snapshot_service::STATUS_SUBMITTED, ['id' => $snapshotid]);
        $this->assertSame(1, $save(80.0, 'Good'));
        $this->assertEquals([[80, 'Good'], [80, 'Good'], [null, '']], $book());
        $this->assertSame(0, $save(80.0, 'Good'));

        // A correction, one by somebody else, and a grade that is taken back.
        $this->assertSame(1, $save(33.333333, 'Good'));
        $this->assertSame(0, $save(33.333333, 'Good'));
        $this->assertSame(1, $save(33.333333, 'Better'));
        $this->assertSame(1, $save(33.333333, 'Better', (int) get_admin()->id + 1));
        $this->assertSame(1, $save(null, ''));
        $this->assertSame(0, $save(null, ''));
        $this->assertEquals([[null, ''], [null, ''], [null, '']], $book());
        $this->assertCount(2, $DB->get_records('vimipad_grade', ['vimipadid' => $instance->id]));
    }

    /**
     * The grades of a group are stored in the same order every time, however the database lists the people.
     */
    public function test_the_order_in_which_grades_are_stored(): void {
        global $DB;
        $this->resetAfterTest();
        [, $instance, , $membera, $memberb, $workspace] = $this->setup_group_activity();
        $snapshotid = (int) (new snapshot_service())->finalize($instance, $workspace, (int) $membera->id)->id;
        $real = $DB;
        $DB = new class ($real) {
            /**
             * Constructor.
             *
             * @param \moodle_database $real The database.
             */
            public function __construct(
                /** @var \moodle_database The database. */
                private \moodle_database $real
            ) {
            }

            /**
             * Pass on a call, and turn lists around.
             *
             * @param string $name The method.
             * @param array $arguments Its arguments.
             * @return mixed What the database answers.
             */
            public function __call(string $name, array $arguments): mixed {
                $answer = $this->real->$name(...$arguments);
                return $name === 'get_fieldset_select' ? array_reverse($answer) : $answer;
            }
        };
        try {
            (new grading_service())->save_grade($instance, $workspace, $snapshotid, 80.0, '', FORMAT_PLAIN, 2);
        } finally {
            $DB = $real;
        }
        $this->assertEquals(
            [$membera->id, $memberb->id],
            $DB->get_fieldset_select('vimipad_grade', 'userid', '1 = 1 ORDER BY id')
        );
    }

    /**
     * If the database breaks down, nobody is told that a grade has been saved, and no activity is complete.
     *
     * Before the grades are stored, nothing of them is there. After that, saving once more brings it to an end.
     */
    public function test_a_grade_that_is_cut_off(): void {
        global $CFG, $DB;
        require_once($CFG->libdir . '/gradelib.php');
        require_once($CFG->libdir . '/completionlib.php');
        require_once(__DIR__ . '/fixtures/failing_database.php');
        $this->resetAfterTest();
        $this->preventResetByRollback();
        [$course, $instance, , $membera, $memberb, $workspace] = $this->setup_group_activity([
            'completion' => COMPLETION_TRACKING_AUTOMATIC, 'completiongraded' => 1,
        ]);
        $snapshotid = (int) (new snapshot_service())->finalize($instance, $workspace, (int) $membera->id)->id;
        $cm = get_coursemodule_from_instance('vimipad', $instance->id);
        $ids = [(int) $membera->id, (int) $memberb->id];
        $sink = $this->redirectEvents();
        $save = fn(float $grade) => (new grading_service())
            ->save_grade($instance, $workspace, $snapshotid, $grade, 'Good', FORMAT_PLAIN, 2);
        // The grades here, those in the gradebook, whether it counts as graded, who is done, how often it was logged.
        $state = function () use ($DB, $course, $instance, $ids, $cm, $snapshotid, $sink): array {
            $book = grade_get_grades($course->id, 'mod', 'vimipad', $instance->id, $ids)->items[0]->grades;
            $completion = new \completion_info($course);
            $logged = array_filter($sink->get_events(), static fn($one) => $one instanceof \mod_vimipad\event\snapshot_graded);
            $sink->clear();
            return [
                array_map('floatval', $DB->get_fieldset_select('vimipad_grade', 'grade', '1 = 1 ORDER BY userid')),
                array_map(static fn(int $id): ?float => $book[$id]->grade === null ? null : (float) $book[$id]->grade, $ids),
                (int) $DB->get_field('vimipad_snapshot', 'status', ['id' => $snapshotid]) === snapshot_service::STATUS_GRADED,
                array_map(static fn(int $id): int => (int) $completion->get_data($cm, false, $id)->completionstate, $ids),
                count($logged),
            ];
        };
        $nothing = [[], [null, null], false, [0, 0], 0];
        $this->assertSame($nothing, $state());

        // With the second person's grade here: all or nothing.
        $this->assertTrue(\mod_vimipad\fixtures\failing_database::during('vimipad_grade', 1, fn() => $save(80.0)));
        $this->assertSame($nothing, $state());

        // With the second person's grade in the gradebook: it lacks that one, and nothing is said to be graded.
        $this->assertTrue(\mod_vimipad\fixtures\failing_database::during('grade_grades', 1, fn() => $save(80.0)));
        $this->assertSame([[80.0, 80.0], [80.0, null], false, [0, 0], 0], $state());

        $save(80.0);
        $this->assertSame([[80.0, 80.0], [80.0, 80.0], true, [1, 1], 1], $state());
        $save(80.0);
        $this->assertSame([[80.0, 80.0], [80.0, 80.0], true, [1, 1], 0], $state());

        // A correction that is cut off leaves the old grade.
        $this->assertTrue(\mod_vimipad\fixtures\failing_database::during('vimipad_grade', 1, fn() => $save(60.0)));
        $this->assertSame([[80.0, 80.0], [80.0, 80.0], true, [1, 1], 0], $state());
        // One that is cut off on its way to the gradebook is logged when it has arrived.
        $this->assertTrue(\mod_vimipad\fixtures\failing_database::during('grade_grades', 1, fn() => $save(60.0)));
        $this->assertSame([[60.0, 60.0], [60.0, 80.0], true, [1, 1], 0], $state());
        $save(60.0);
        $this->assertSame([[60.0, 60.0], [60.0, 60.0], true, [1, 1], 1], $state());
    }

    /**
     * The gradebook refuses without an error if the activity or a single grade is locked there. Then the grade
     * is stored here, but nobody is told that grading is done, until it has arrived.
     */
    public function test_a_grade_that_is_refused(): void {
        global $CFG, $DB;
        require_once($CFG->libdir . '/gradelib.php');
        require_once($CFG->libdir . '/completionlib.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        [$course, $instance, $group, $membera, $memberb, $workspace] = $this->setup_group_activity([
            'completion' => COMPLETION_TRACKING_AUTOMATIC, 'completiongraded' => 1,
        ]);
        $snapshotid = (int) (new snapshot_service())->finalize($instance, $workspace, (int) $membera->id)->id;
        // Somebody who joins after the submission never gets anything.
        $late = $this->getDataGenerator()->create_and_enrol($course, 'student');
        groups_add_member($group, $late);
        $cm = get_coursemodule_from_instance('vimipad', $instance->id);
        [$a, $b, $c] = $ids = [(int) $membera->id, (int) $memberb->id, (int) $late->id];
        $sink = $this->redirectEvents();
        // Who is refused, and how often it was logged.
        $save = function (float $grade) use ($instance, $workspace, $snapshotid, $sink): array {
            $sink->clear();
            $refused = (new grading_service())->save_grade($instance, $workspace, $snapshotid, $grade, 'Good', FORMAT_PLAIN, 2);
            sort($refused);
            $logged = array_filter($sink->get_events(), static fn($one) => $one instanceof \mod_vimipad\event\snapshot_graded);
            return [$refused, count($logged)];
        };
        // The grades here, those in the gradebook, whether it counts as graded, and who is done.
        $state = function () use ($DB, $course, $instance, $ids, $a, $b, $cm, $snapshotid): array {
            $book = grade_get_grades($course->id, 'mod', 'vimipad', $instance->id, $ids)->items[0]->grades;
            // Whatever recalculates the completion must come to the same result.
            \mod_vimipad\local\completion_updater::refresh((int) $instance->id, $ids);
            $completion = new \completion_info($course);
            return [
                array_map('floatval', $DB->get_records_menu('vimipad_grade', [], 'userid', 'userid, grade')),
                array_map(static fn($one): ?float => $one->grade === null ? null : (float) $one->grade, $book),
                (int) $DB->get_field('vimipad_snapshot', 'status', ['id' => $snapshotid]) === snapshot_service::STATUS_GRADED,
                array_map(static fn(int $id): int => (int) $completion->get_data($cm, false, $id)->completionstate, [$a, $b]),
            ];
        };
        $item = fn(): \grade_item => \grade_item::fetch(['itemmodule' => 'vimipad', 'iteminstance' => $instance->id]);
        $grade = fn(int $userid): \grade_grade => \grade_grade::fetch(['itemid' => $item()->id, 'userid' => $userid]);

        // Locked from the start.
        $item()->set_locked(1, false, false);
        $this->assertSame([[$a, $b], 0], $save(80.0));
        $refused = [[$a => 80.0, $b => 80.0], [$a => null, $b => null, $c => null], false, [0, 0]];
        $this->assertEquals($refused, $state());
        $this->assertSame([[$a, $b], 0], $save(80.0));
        $this->assertEquals($refused, $state());
        $item()->set_locked(0, false, false);
        $this->assertSame([[], 1], $save(80.0));
        $done = [[$a => 80.0, $b => 80.0], [$a => 80.0, $b => 80.0, $c => null], true, [1, 1]];
        $this->assertEquals($done, $state());
        $this->assertSame([[], 0], $save(80.0));

        // Locked afterwards. What is there already is not refused, a correction is. The old grade stays, and
        // whoever was done stays so. Unlocking makes Moodle fetch the grades by itself. The next attempt
        // is still the one that counts.
        $item()->set_locked(1, false, false);
        $this->assertSame([[], 0], $save(80.0));
        $this->assertSame([[$a, $b], 0], $save(60.0));
        $this->assertEquals([[$a => 60.0, $b => 60.0], [$a => 80.0, $b => 80.0, $c => null], true, [1, 1]], $state());
        $item()->set_locked(0, false, true);
        $done = [[$a => 60.0, $b => 60.0], [$a => 60.0, $b => 60.0, $c => null], true, [1, 1]];
        $this->assertEquals($done, $state());
        $this->assertSame([[], 1], $save(60.0));
        $this->assertSame([[], 0], $save(60.0));
        $this->assertEquals($done, $state());

        // The grade of one person is locked.
        $grade($b)->set_locked(1, false, false);
        $this->assertSame([[$b], 0], $save(50.0));
        $this->assertEquals([[$a => 50.0, $b => 50.0], [$a => 50.0, $b => 60.0, $c => null], true, [1, 1]], $state());
        $grade($b)->set_locked(0, false, false);
        $this->assertSame([[], 1], $save(50.0));

        // A grade that a teacher has overridden in the gradebook stays. That is no refusal, not even if it is locked.
        $item()->update_final_grade($b, 95.0, 'gradebook', 'Mine');
        $this->assertSame([[], 1], $save(40.0));
        $grade($b)->set_locked(1, false, false);
        $this->assertSame([[], 0], $save(40.0));
        $this->assertEquals([[$a => 40.0, $b => 40.0], [$a => 40.0, $b => 95.0, $c => null], true, [1, 1]], $state());
        $this->assertSame('Mine', $grade($b)->feedback);
    }

    /**
     * An out-of-range grade is rejected server-side.
     *
     * @return void
     */
    public function test_grade_domain_is_validated(): void {
        global $DB;
        $this->resetAfterTest();
        [, $instance, , , , $workspace] = $this->setup_group_activity();
        $snapshotid = (int) $DB->insert_record('vimipad_snapshot', (object) [
            'workspaceid' => $workspace->id, 'revision' => 1,
            'snapshotjson' => '{}', 'submittedby' => 0,
            'status' => snapshot_service::STATUS_SUBMITTED, 'timecreated' => time(),
        ]);

        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage('0');
        (new grading_service())->save_grade($instance, $workspace, $snapshotid, 150.0, '', FORMAT_PLAIN, 2);
    }

    /**
     * The grade goes to the cohort frozen at submission time even when the
     * group membership changed before grading.
     *
     * @return void
     */
    public function test_grade_uses_submission_time_cohort(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $instance, $group, $membera, $memberb, $workspace] = $this->setup_group_activity();

        // Submit through the real terminal step so the cohort gets frozen.
        $snapshot = (new snapshot_service())->finalize($instance, $workspace, (int) $membera->id);
        $cohort = json_decode((string) $snapshot->cohortjson ?? '', true);
        $this->assertEqualsCanonicalizing([(int) $membera->id, (int) $memberb->id], $cohort);

        // Membership changes after submission: B leaves, C joins.
        $memberc = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($memberc->id, $course->id, 'student');
        groups_remove_member($group, $memberb);
        groups_add_member($group, $memberc);

        (new grading_service())->save_grade($instance, $workspace, (int) $snapshot->id, 80.0, 'ok', FORMAT_PLAIN, 2);

        $this->assertTrue($DB->record_exists('vimipad_grade', ['userid' => $membera->id, 'vimipadid' => $instance->id]));
        $this->assertTrue($DB->record_exists('vimipad_grade', ['userid' => $memberb->id, 'vimipadid' => $instance->id]));
        $this->assertFalse($DB->record_exists('vimipad_grade', ['userid' => $memberc->id, 'vimipadid' => $instance->id]));
    }

    /**
     * Reopening marks ungraded submissions as reopened (excluded from every
     * "status >= submitted" consumer) and keeps graded history intact.
     *
     * @return void
     */
    public function test_reopen_lifecycle_contract(): void {
        global $DB;
        $this->resetAfterTest();
        [, $instance, , $membera, , $workspace] = $this->setup_group_activity();

        // A graded snapshot from an earlier round, and a fresh submission.
        $gradedid = (int) $DB->insert_record('vimipad_snapshot', (object) [
            'workspaceid' => $workspace->id, 'revision' => 1, 'snapshotjson' => '{}',
            'submittedby' => $membera->id, 'status' => snapshot_service::STATUS_GRADED, 'timecreated' => time(),
        ]);
        $submitted = (new snapshot_service())->finalize($instance, $workspace, (int) $membera->id);
        $DB->insert_record('vimipad_grade', (object) [
            'vimipadid' => $instance->id, 'userid' => $membera->id, 'snapshotid' => $gradedid,
            'grade' => 70.0, 'feedback' => '', 'feedbackformat' => FORMAT_PLAIN, 'grader' => 2,
            'timecreated' => time(), 'timemodified' => time(),
        ]);

        (new workspace_service())->reopen((int) $workspace->id);

        // The fresh submission is withdrawn below the submitted threshold...
        $this->assertEquals(
            snapshot_service::STATUS_REOPENED,
            (int) $DB->get_field('vimipad_snapshot', 'status', ['id' => $submitted->id])
        );
        $this->assertLessThan(snapshot_service::STATUS_SUBMITTED, snapshot_service::STATUS_REOPENED);
        // ...the graded snapshot and the awarded grade remain as history...
        $this->assertEquals(
            snapshot_service::STATUS_GRADED,
            (int) $DB->get_field('vimipad_snapshot', 'status', ['id' => $gradedid])
        );
        $this->assertTrue($DB->record_exists('vimipad_grade', ['userid' => $membera->id]));
        // ...and the workspace is editable again for a fresh submission.
        $this->assertEquals(0, (int) $DB->get_field('vimipad_workspace', 'locked', ['id' => $workspace->id]));
    }
}
