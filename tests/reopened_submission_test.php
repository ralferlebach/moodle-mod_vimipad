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

use mod_vimipad\local\output\grading_panel;
use mod_vimipad\local\service\peer_review_service;
use mod_vimipad\local\service\snapshot_service;
use mod_vimipad\local\service\workspace_service;

/**
 * A submission that was opened again is no submission any more, wherever submissions count.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_vimipad\local\service\workspace_service
 * @covers     \mod_vimipad\local\service\peer_review_service
 * @covers     \mod_vimipad\local\output\grading_panel
 * @covers     \mod_vimipad\api\submissions
 * @covers     \restore_vimipad_activity_structure_step
 */
final class reopened_submission_test extends \advanced_testcase {
    /** @var \stdClass The course. */
    private \stdClass $course;

    /** @var \stdClass The activity. */
    private \stdClass $instance;

    /** @var \stdClass[] The learners. */
    private array $learners = [];

    /** @var \stdClass[] Their maps. */
    private array $maps = [];

    /** @var \stdClass The teacher. */
    private \stdClass $teacher;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course();
        $this->instance = $gen->create_module('vimipad', [
            'course' => $this->course->id, 'grade' => 50, 'peerreviewmode' => 1, 'peerreviewcount' => 1,
        ]);
        $this->teacher = $gen->create_and_enrol($this->course, 'editingteacher');
        for ($i = 0; $i < 3; $i++) {
            $learner = $this->learners[] = $gen->create_and_enrol($this->course, 'student');
            $this->maps[] = $gen->get_plugin_generator('mod_vimipad')->create_workspace(
                $this->instance,
                (int) $learner->id,
                [['stableid' => 'node_aaaaaaaaaaa1', 'label' => 'A']]
            );
            $this->submit($i);
        }
    }

    protected function tearDown(): void {
        [$_GET, $_POST] = [[], []];
        parent::tearDown();
    }

    /**
     * A learner hands in.
     *
     * @param int $who The number of the learner.
     * @return int The submission.
     */
    private function submit(int $who): int {
        $context = \context_module::instance($this->instance->cmid);
        $userid = (int) $this->learners[$who]->id;
        $this->setUser($this->learners[$who]);
        $result = (new snapshot_service())->create_submission($this->instance, $this->maps[$who], $context, $userid);
        $this->setUser($this->teacher);
        return (int) $result['snapshot']->id;
    }

    /**
     * The submissions that somebody gets to see in a gallery.
     *
     * @param \stdClass $user The person.
     * @return int[]
     */
    private function visible(\stdClass $user): array {
        return array_column(api\submissions::visible((int) $this->instance->cmid, (int) $user->id), 'id');
    }

    /**
     * Graded or not, it is gone from the lists until the map is handed in again. The grade stays.
     */
    public function test_lists(): void {
        global $DB;
        $cmid = (int) $this->instance->cmid;
        $all = $this->visible($this->teacher);
        $this->assertCount(3, $all);
        $service = new local\service\grading_service();
        $service->save_grade($this->instance, $this->maps[1], $all[1], 40.0, 'Good', FORMAT_PLAIN, (int) $this->teacher->id);
        foreach ([0, 1] as $who) {
            (new workspace_service())->reopen((int) $this->maps[$who]->id);
            $this->assertSame([], $this->visible($this->learners[$who]));
            $this->assertSame([], api\submissions::existing($cmid, [$all[$who]], (int) $this->teacher->id));
        }
        $this->assertSame([$all[2]], $this->visible($this->teacher));
        $this->assertEquals(40, $DB->get_field('vimipad_grade', 'grade', ['userid' => $this->learners[1]->id]));

        $new = $this->submit(0);
        $this->assertSame([$all[2], $new], $this->visible($this->teacher));
        // The earlier one is kept, but it is not the submission.
        $this->assertTrue($DB->record_exists('vimipad_snapshot', ['id' => $all[0]]));
        $this->assertSame([$new], $this->visible($this->learners[0]));
    }

    /**
     * Without a grade it cannot be graded any more. With one, the grade can be corrected.
     */
    public function test_grading(): void {
        global $DB, $PAGE;
        $ids = $this->visible($this->teacher);
        $PAGE->set_url('/mod/vimipad/view.php', ['id' => $this->instance->cmid]);
        [, $cm] = get_course_and_cm_from_cmid($this->instance->cmid, 'vimipad');
        $context = \context_module::instance($cm->id);
        $service = new local\service\grading_service();
        $service->save_grade($this->instance, $this->maps[1], $ids[1], 40.0, 'Good', FORMAT_PLAIN, (int) $this->teacher->id);
        foreach ([0 => null, 1 => 30.0, 2 => 30.0] as $who => $expected) {
            if ($who < 2) {
                (new workspace_service())->reopen((int) $this->maps[$who]->id);
            }
            $arguments = [
                $this->instance, $DB->get_record('vimipad_snapshot', ['id' => $ids[$who]]),
                $DB->get_record('vimipad_workspace', ['id' => $this->maps[$who]->id]),
            ];
            ob_start();
            grading_panel::render($cm, $context, ...$arguments);
            $this->assertSame($expected !== null, str_contains(ob_get_clean(), 'name="savegrade"'));
            $_POST = ['savegrade' => 1, 'grade' => '30', 'feedback' => '', 'sesskey' => sesskey()];
            try {
                grading_panel::handle_action($cm, $this->course, $context, ...$arguments);
            } catch (\moodle_exception $e) {
                $this->assertSame('redirecterrordetected', $e->errorcode);
            }
            $_POST = [];
            $grade = $DB->get_field('vimipad_grade', 'grade', ['userid' => $this->learners[$who]->id]);
            $this->assertSame($expected, $grade === false ? null : (float) $grade);
        }
    }

    /**
     * Nobody has to review it. Reviews that were written are kept.
     */
    public function test_peer_reviews(): void {
        global $DB;
        $service = new peer_review_service();
        $this->assertSame(3, $service->allocate($this->instance));
        $ids = $this->visible($this->teacher);
        $review = fn(int $who): \stdClass => $DB->get_record('vimipad_peerreview', ['snapshotid' => $ids[$who]]);
        $waiting = $review(0);
        $done = $review(1);
        $service->save_review($ids[1], (int) $done->reviewerid, 0.5, 'Fine');
        foreach ([0, 1] as $who) {
            (new workspace_service())->reopen((int) $this->maps[$who]->id);
        }
        $this->assertArrayNotHasKey($waiting->id, $service->for_reviewer($this->instance, (int) $waiting->reviewerid));
        $this->assertArrayHasKey($done->id, $service->for_reviewer($this->instance, (int) $done->reviewerid));

        // With the next allocation it is taken back, and the new submission is given out.
        $new = $this->submit(0);
        $service->allocate($this->instance);
        $this->assertFalse($DB->record_exists('vimipad_peerreview', ['id' => $waiting->id]));
        $this->assertTrue($DB->record_exists('vimipad_peerreview', ['id' => $done->id]));
        $this->assertTrue($DB->record_exists('vimipad_peerreview', ['snapshotid' => $new]));
    }

    /**
     * In an older backup the map still has its submission. It does not come back with it.
     */
    public function test_older_backup(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/externallib.php');
        $ids = $this->visible($this->teacher);
        (new workspace_service())->reopen((int) $this->maps[0]->id);
        $DB->set_field('vimipad_workspace', 'submittedsnapshotid', $ids[0], ['id' => $this->maps[0]->id]);
        $this->setAdminUser();
        $copy = \core_course_external::duplicate_course($this->course->id, 'Copy', 'copy', $this->course->category, 1, [
            ['name' => 'users', 'value' => 1],
        ]);
        $instance = $DB->get_record('vimipad', ['course' => $copy['id']], '*', MUST_EXIST);
        $restored = $DB->get_records_menu('vimipad_workspace', ['vimipadid' => $instance->id], '', 'userid, submittedsnapshotid');
        $this->assertCount(3, $restored);
        $this->assertNull($restored[$this->learners[0]->id]);
        $this->assertNotNull($restored[$this->learners[1]->id]);
        $this->assertSame(3, $DB->count_records_select(
            'vimipad_snapshot',
            'workspaceid IN (SELECT id FROM {vimipad_workspace} WHERE vimipadid = ?)',
            [$instance->id]
        ));
    }
}
