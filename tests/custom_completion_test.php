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

use mod_vimipad\completion\custom_completion;

/**
 * Tests for the custom completion detail rules.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_vimipad\completion\custom_completion
 */
final class custom_completion_test extends \advanced_testcase {
    /** @var \stdClass The vimipad instance. */
    private $instance;

    /** @var \cm_info The course module. */
    private $cm;

    /** @var int The workspace id. */
    private $workspaceid;

    /** @var int The acting user id. */
    private $userid;

    /**
     * Set up a course, activity, user and an empty individual workspace.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();

        global $DB;
        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $this->instance = $this->getDataGenerator()->create_module(
            'vimipad',
            [
                'course' => $course->id,
                'collaborationmode' => 0,
                'completion' => COMPLETION_TRACKING_AUTOMATIC,
                'completionsubmit' => 1,
                'completionminnodesenabled' => 1,
                'completionminnodes' => 2,
                'completiongraded' => 1,
            ]
        );
        $this->cm = get_fast_modinfo($course)->get_cm($this->instance->cmid);
        $user = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->userid = (int) $user->id;

        $now = time();
        $this->workspaceid = $DB->insert_record('vimipad_workspace', (object) [
            'vimipadid' => $this->instance->id,
            'userid' => $this->userid,
            'groupid' => null,
            'currentrevision' => 0,
            'locked' => 0,
            'timecreated' => $now,
            'timemodified' => $now,
        ]);
    }

    /**
     * Insert a live node into the workspace.
     *
     * @param string $stableid The node stable id.
     * @return void
     */
    private function add_node(string $stableid): void {
        global $DB;
        $DB->insert_record('vimipad_node', (object) [
            'workspaceid' => $this->workspaceid,
            'stableid' => $stableid,
            'type' => 'concept',
            'contentformat' => FORMAT_HTML,
            'timecreated' => time(),
            'timemodified' => time(),
            'deleted' => 0,
        ]);
    }

    /**
     * Build the completion helper for the test user.
     *
     * @return custom_completion
     */
    private function completion(): custom_completion {
        return new custom_completion($this->cm, $this->userid);
    }

    /**
     * The "minimum concepts" rule completes only once the threshold is met.
     *
     * @return void
     */
    public function test_min_nodes_rule(): void {
        global $DB;
        $DB->set_field('vimipad', 'completionminnodes', 2, ['id' => $this->instance->id]);

        $this->add_node('node_a');
        $this->assertSame(COMPLETION_INCOMPLETE, $this->completion()->get_state('completionminnodes'));

        $this->add_node('node_b');
        $this->assertSame(COMPLETION_COMPLETE, $this->completion()->get_state('completionminnodes'));
    }

    /**
     * A zero threshold leaves the rule incomplete (treated as off).
     *
     * @return void
     */
    public function test_min_nodes_zero_is_incomplete(): void {
        global $DB;
        $DB->set_field('vimipad', 'completionminnodes', 0, ['id' => $this->instance->id]);
        $this->add_node('node_a');
        $this->assertSame(COMPLETION_INCOMPLETE, $this->completion()->get_state('completionminnodes'));
    }

    /**
     * The "graded" rule completes once a snapshot reaches the graded status.
     *
     * @return void
     */
    public function test_graded_rule(): void {
        global $DB;
        $DB->set_field('vimipad', 'completiongraded', 1, ['id' => $this->instance->id]);

        $this->assertSame(COMPLETION_INCOMPLETE, $this->completion()->get_state('completiongraded'));

        $DB->insert_record('vimipad_snapshot', (object) [
            'workspaceid' => $this->workspaceid,
            'revision' => 1,
            'snapshotjson' => '{}',
            'submittedby' => $this->userid,
            'status' => \mod_vimipad\local\service\snapshot_service::STATUS_GRADED,
            'timecreated' => time(),
        ]);

        $this->assertSame(COMPLETION_COMPLETE, $this->completion()->get_state('completiongraded'));
    }

    /**
     * In group mode, every member completes once the shared group snapshot is
     * submitted, not only the member who submitted it.
     *
     * @return void
     */
    public function test_group_member_completes_when_peer_submits(): void {
        global $DB;
        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $instance = $this->getDataGenerator()->create_module('vimipad', [
            'course' => $course->id, 'collaborationmode' => 1,
            'completion' => COMPLETION_TRACKING_AUTOMATIC, 'completionsubmit' => 1,
        ]);
        $cm = get_fast_modinfo($course)->get_cm($instance->cmid);
        $submitter = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $peer = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $group = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $this->getDataGenerator()->create_group_member(['groupid' => $group->id, 'userid' => $submitter->id]);
        $this->getDataGenerator()->create_group_member(['groupid' => $group->id, 'userid' => $peer->id]);

        $now = time();
        $wsid = $DB->insert_record('vimipad_workspace', (object) [
            'vimipadid' => $instance->id, 'userid' => null, 'groupid' => $group->id,
            'currentrevision' => 1, 'locked' => 1, 'timecreated' => $now, 'timemodified' => $now,
        ]);
        $DB->insert_record('vimipad_snapshot', (object) [
            'workspaceid' => $wsid, 'revision' => 1, 'snapshotjson' => '{}',
            'submittedby' => $submitter->id,
            'status' => \mod_vimipad\local\service\snapshot_service::STATUS_SUBMITTED,
            'timecreated' => $now,
        ]);

        $this->assertSame(
            COMPLETION_COMPLETE,
            (new custom_completion($cm, (int) $submitter->id))->get_state('completionsubmit')
        );
        $this->assertSame(
            COMPLETION_COMPLETE,
            (new custom_completion($cm, (int) $peer->id))->get_state('completionsubmit')
        );
    }

    /**
     * In course mode, the minimum-concepts rule counts the shared workspace.
     *
     * @return void
     */
    public function test_course_mode_min_nodes_counts_shared_workspace(): void {
        global $DB;
        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $instance = $this->getDataGenerator()->create_module('vimipad', [
            'course' => $course->id, 'collaborationmode' => 2,
            'completion' => COMPLETION_TRACKING_AUTOMATIC,
            'completionminnodesenabled' => 1,
            'completionminnodes' => 2,
        ]);
        $cm = get_fast_modinfo($course)->get_cm($instance->cmid);
        $user = $this->getDataGenerator()->create_and_enrol($course, 'student');

        $now = time();
        $wsid = $DB->insert_record('vimipad_workspace', (object) [
            'vimipadid' => $instance->id, 'userid' => null, 'groupid' => null,
            'currentrevision' => 0, 'locked' => 0, 'timecreated' => $now, 'timemodified' => $now,
        ]);

        $this->assertSame(
            COMPLETION_INCOMPLETE,
            (new custom_completion($cm, (int) $user->id))->get_state('completionminnodes')
        );

        foreach (['node_c1cccccccccc', 'node_c2cccccccccc'] as $sid) {
            $DB->insert_record('vimipad_node', (object) [
                'workspaceid' => $wsid, 'stableid' => $sid, 'type' => 'concept',
                'contentformat' => FORMAT_HTML, 'timecreated' => $now, 'timemodified' => $now, 'deleted' => 0,
            ]);
        }

        $this->assertSame(
            COMPLETION_COMPLETE,
            (new custom_completion($cm, (int) $user->id))->get_state('completionminnodes')
        );
    }

    /**
     * The stored completion of a user.
     *
     * The rule tests above ask for the calculation. What a course page shows is
     * the stored state, which has to be brought up to date by whoever acts.
     *
     * @param \stdClass $course The course.
     * @param \stdClass $instance The activity instance.
     * @param int $userid The user.
     * @return int The stored completion state.
     */
    private function stored_state(\stdClass $course, \stdClass $instance, int $userid): int {
        $cm = get_coursemodule_from_instance('vimipad', $instance->id);
        return (int) (new \completion_info($course))->get_data($cm, false, $userid)->completionstate;
    }

    /**
     * Grading completes the activity for the learner, and for everybody in a group.
     */
    public function test_grading_and_submitting_update_the_stored_completion(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course(['enablecompletion' => 1]);
        $group = $gen->create_group(['courseid' => $course->id]);
        $users = [];
        foreach ([1, 2] as $number) {
            $users[$number] = $gen->create_and_enrol($course, 'student');
            $gen->create_group_member(['groupid' => $group->id, 'userid' => $users[$number]->id]);
        }
        foreach (['completionsubmit', 'completiongraded'] as $rule) {
            $instance = $gen->create_module('vimipad', [
                'course' => $course->id, 'collaborationmode' => 1, 'groupmode' => SEPARATEGROUPS, 'grade' => 100,
                'completion' => COMPLETION_TRACKING_AUTOMATIC, $rule => 1,
            ]);
            $context = \context_module::instance($instance->cmid);
            $workspaces = new \mod_vimipad\local\service\workspace_service();
            $workspace = $workspaces->get_or_create_for_group($instance, (int) $group->id);
            $result = (new \mod_vimipad\local\service\snapshot_service())
                ->create_submission($instance, $workspace, $context, (int) $users[1]->id);

            // User 2 did nothing: their state comes from what user 1 did.
            $expected = $rule === 'completionsubmit' ? COMPLETION_COMPLETE : COMPLETION_INCOMPLETE;
            foreach ($users as $user) {
                $this->assertSame($expected, $this->stored_state($course, $instance, (int) $user->id), $rule);
            }

            (new \mod_vimipad\local\service\grading_service())->save_grade(
                $instance,
                $workspace,
                (int) $result['snapshot']->id,
                80.0,
                'Fine',
                FORMAT_PLAIN,
                2
            );
            foreach ($users as $user) {
                $this->assertSame(COMPLETION_COMPLETE, $this->stored_state($course, $instance, (int) $user->id), $rule);
            }
        }

        // Reopening an ungraded submission withdraws the completion for everybody.
        $instance = $gen->create_module('vimipad', [
            'course' => $course->id, 'collaborationmode' => 1, 'groupmode' => SEPARATEGROUPS,
            'completion' => COMPLETION_TRACKING_AUTOMATIC, 'completionsubmit' => 1,
        ]);
        $workspace = $workspaces->get_or_create_for_group($instance, (int) $group->id);
        (new \mod_vimipad\local\service\snapshot_service())->create_submission(
            $instance,
            $workspace,
            \context_module::instance($instance->cmid),
            (int) $users[1]->id
        );
        $this->assertSame(COMPLETION_COMPLETE, $this->stored_state($course, $instance, (int) $users[2]->id));
        $workspaces->reopen((int) $workspace->id);
        $this->assertSame(COMPLETION_INCOMPLETE, $this->stored_state($course, $instance, (int) $users[2]->id));
    }

    /**
     * Reaching the required number of concepts completes the activity at once.
     */
    public function test_adding_concepts_updates_the_stored_completion(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course(['enablecompletion' => 1]);
        $instance = $gen->create_module('vimipad', [
            'course' => $course->id, 'completion' => COMPLETION_TRACKING_AUTOMATIC,
            'completionminnodesenabled' => 1, 'completionminnodes' => 2,
        ]);
        $student = $gen->create_and_enrol($course, 'student');
        $this->setUser($student);
        $state = \mod_vimipad\external\get_workspace::execute((int) $instance->cmid);
        $expected = [COMPLETION_INCOMPLETE, COMPLETION_COMPLETE];
        foreach ($expected as $revision => $completion) {
            \mod_vimipad\external\apply_operation::execute(
                (int) $instance->cmid,
                $state['workspaceid'],
                $revision,
                'node_create',
                json_encode(['type' => 'concept', 'label' => 'Concept ' . $revision])
            );
            $this->assertSame($completion, $this->stored_state($course, $instance, (int) $student->id));
        }
    }

    /**
     * A rule that is off, and one this activity does not know, complete nobody; the
     * same goes for a user without any map to count, in every way of working together.
     *
     * @return void
     */
    public function test_nothing_completes_without_rule_or_map(): void {
        global $DB;
        $rules = ['completionsubmit', 'completionminnodes', 'completiongraded'];
        $stranger = (int) $this->getDataGenerator()->create_user()->id;
        foreach ([0, 1, 2] as $mode) {
            $DB->set_field('vimipad', 'collaborationmode', $mode, ['id' => $this->instance->id]);
            foreach ($rules as $rule) {
                $DB->set_field('vimipad', $rule, 1, ['id' => $this->instance->id]);
                $this->assertSame(COMPLETION_INCOMPLETE, (new custom_completion($this->cm, $stranger))->get_state($rule));
            }
        }
        $DB->set_field('vimipad', 'collaborationmode', 0, ['id' => $this->instance->id]);
        $this->add_node('node_a');
        $DB->insert_record('vimipad_snapshot', (object) [
            'workspaceid' => $this->workspaceid, 'revision' => 1, 'snapshotjson' => '{}', 'submittedby' => $this->userid,
            'status' => \mod_vimipad\local\service\snapshot_service::STATUS_GRADED, 'timecreated' => 1,
        ]);
        foreach ($rules as $rule) {
            $this->assertSame(COMPLETION_COMPLETE, $this->completion()->get_state($rule), $rule);
            $DB->set_field('vimipad', $rule, 0, ['id' => $this->instance->id]);
            $this->assertSame(COMPLETION_INCOMPLETE, $this->completion()->get_state($rule), $rule);
        }
        $this->assertSame($rules, custom_completion::get_defined_custom_rules());
        $this->assertSame([], array_diff($rules, $this->completion()->get_sort_order()));
        $this->assertSame($rules, array_keys($this->completion()->get_custom_rule_descriptions()));
        $this->expectException(\coding_exception::class);
        $this->completion()->get_state('completionbymagic');
    }
}
