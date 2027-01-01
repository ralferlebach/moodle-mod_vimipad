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

use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use mod_vimipad\local\service\grading_service;
use mod_vimipad\local\service\peer_review_service;
use mod_vimipad\local\service\snapshot_service;
use mod_vimipad\local\service\workspace_service;
use mod_vimipad\local\submission_cohort;
use mod_vimipad\privacy\provider;

/**
 * Tests for what happens to an activity around its use: the next round of a course, dates in
 * the calendar, settings from a backup, people who are forgotten, and groups that are kept apart.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_vimipad\local\course_reset
 * @covers     \mod_vimipad\local\deadlines
 * @covers     \mod_vimipad\local\activity_settings
 * @covers     \mod_vimipad\local\submission_cohort
 * @covers     \mod_vimipad\local\cleanup
 * @covers     \mod_vimipad\local\service\peer_review_service
 * @covers     \mod_vimipad\privacy\provider
 */
final class lifecycle_test extends \advanced_testcase {
    /** @var \stdClass The course. */
    private \stdClass $course;

    /** @var \stdClass The activity. */
    private \stdClass $instance;

    /** @var \context_module Its context. */
    private \context_module $context;

    /** @var \stdClass[] The people. */
    private array $people = [];

    /** @var \stdClass[] The groups. */
    private array $groups = [];

    /**
     * An activity in a course with Ada and Ben in group A and Cem in group B.
     *
     * @param array $settings Settings of the activity.
     */
    private function prepare(array $settings = []): void {
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course(['enablecompletion' => 1]);
        $this->people['Teacher'] = $gen->create_and_enrol($this->course, 'editingteacher');
        foreach (['A' => ['Ada', 'Ben'], 'B' => ['Cem']] as $name => $members) {
            $this->groups[$name] = $gen->create_group(['courseid' => $this->course->id]);
            foreach ($members as $member) {
                $this->people[$member] = $gen->create_and_enrol($this->course, 'student', ['firstname' => $member]);
                groups_add_member($this->groups[$name]->id, $this->people[$member]->id);
            }
        }
        $this->setUser($this->people['Teacher']);
        $this->instance = $this->activity($settings);
        $this->context = \context_module::instance($this->instance->cmid);
    }

    /**
     * Another activity in the course.
     *
     * @param array $settings Its settings.
     * @return \stdClass
     */
    private function activity(array $settings = []): \stdClass {
        return $this->getDataGenerator()->create_module('vimipad', $settings + ['course' => $this->course->id, 'grade' => 100]);
    }

    /**
     * Hand in the map of somebody, or of their group.
     *
     * @param string $name Who.
     * @param \stdClass|null $instance Where, if not in the usual activity.
     * @return \stdClass The submission.
     */
    private function submit(string $name, ?\stdClass $instance = null): \stdClass {
        global $DB;
        $instance ??= $this->instance;
        $this->setUser($this->people[$name]);
        $userid = (int) $this->people[$name]->id;
        $context = \context_module::instance($instance->cmid);
        $workspace = (new workspace_service())->get_or_create_for_user($instance, $context, $userid);
        $this->getDataGenerator()->get_plugin_generator('mod_vimipad')
            ->create_node($workspace, ['label' => "By $name", 'createdby' => $userid, 'modifiedby' => $userid]);
        (new snapshot_service())->create_submission($instance, $workspace, $context, $userid);
        $this->setUser($this->people['Teacher']);
        return $DB->get_record('vimipad_snapshot', ['workspaceid' => $workspace->id], '*', MUST_EXIST);
    }

    /**
     * Grade a submission.
     *
     * @param \stdClass $snapshot The submission.
     * @param float|null $grade The points, if any.
     */
    private function grade(\stdClass $snapshot, ?float $grade): void {
        global $DB;
        $workspace = $DB->get_record('vimipad_workspace', ['id' => $snapshot->workspaceid]);
        (new grading_service())->save_grade(
            $this->instance,
            $workspace,
            (int) $snapshot->id,
            $grade,
            'Because.',
            FORMAT_PLAIN,
            (int) $this->people['Teacher']->id
        );
    }

    /**
     * What is stored in the tables of the plugin.
     *
     * @return int[] The number of records by table, without empty ones and the activities.
     */
    private function stored(): array {
        global $DB;
        $tables = array_filter($DB->get_tables(), static fn(string $table): bool => str_starts_with($table, 'vimipad_'));
        $counts = array_map(static fn(string $table): int => $DB->count_records($table), $tables);
        ksort($counts);
        return array_filter($counts);
    }

    /**
     * Reset the course.
     *
     * @param array $choices What is ticked.
     * @return string[] What was reported.
     */
    private function reset(array $choices): array {
        global $CFG;
        require_once($CFG->dirroot . '/course/lib.php');
        $this->setAdminUser();
        $status = reset_course_userdata((object) ($choices + [
            'id' => $this->course->id, 'reset_end_date' => 0, 'reset_end_date_old' => 0,
        ]));
        $name = get_string('modulenameplural', 'mod_vimipad');
        $mine = array_filter($status, static fn(array $step): bool => $step['component'] === $name);
        $this->assertSame([], array_filter(array_column($mine, 'error')));
        return array_values(array_column($mine, 'item'));
    }

    /**
     * The next round starts with empty activities, and with nothing in the gradebook.
     *
     * Only this course is meant. Settings and the reference map stay.
     */
    public function test_reset(): void {
        global $DB;
        $this->prepare(['peerreviewmode' => 1, 'peerreviewcount' => 1, 'collaborationmode' => 0]);
        $other = $this->getDataGenerator()->create_course();
        $elsewhere = $this->getDataGenerator()->create_module('vimipad', ['course' => $other->id]);
        $this->getDataGenerator()->enrol_user($this->people['Ada']->id, $other->id, 'student');
        $kept = $this->submit('Ada', $elsewhere);
        $snapshots = [$this->submit('Ada'), $this->submit('Cem')];
        $this->grade($snapshots[0], 50);
        $this->assertSame(2, (new peer_review_service())->allocate($this->instance));
        $DB->update_record('vimipad', (object) [
            'id' => $this->instance->id, 'referencesnapshotid' => $snapshots[0]->id, 'referencemapjson' => '{"nodes":[]}',
        ]);
        $finalgrade = fn(): ?string => $DB->get_field_sql(
            'SELECT g.finalgrade FROM {grade_grades} g JOIN {grade_items} i ON i.id = g.itemid
              WHERE i.itemmodule = ? AND i.iteminstance = ? AND g.userid = ?',
            ['vimipad', $this->instance->id, $this->people['Ada']->id]
        ) ?: null;
        $this->assertEquals(50, $finalgrade());

        // Nothing is ticked: nothing happens.
        $before = $this->stored();
        $this->assertSame([], $this->reset([]));
        $this->assertSame($before, $this->stored());

        // Only the reviews.
        $this->assertSame([get_string('reset:peerreviews', 'mod_vimipad')], $this->reset(['reset_vimipad_peerreviews' => 1]));
        unset($before['vimipad_peerreview']);
        $this->assertSame($before, $this->stored());

        // What was handed in. The maps can be worked on again.
        $done = $this->reset(['reset_vimipad_submissions' => 1, 'reset_vimipad_peerreviews' => 1]);
        $this->assertSame([get_string('reset:submissions', 'mod_vimipad')], $done);
        unset($before['vimipad_grade']);
        $before['vimipad_snapshot'] = 1;
        $this->assertSame($before, $this->stored());
        $this->assertTrue($DB->record_exists('vimipad_snapshot', ['id' => $kept->id]));
        $this->assertNull($finalgrade());
        foreach ($DB->get_records('vimipad_workspace', ['vimipadid' => $this->instance->id]) as $workspace) {
            $this->assertSame([0, null], [(int) $workspace->locked, $workspace->submittedsnapshotid]);
        }
        $instance = $DB->get_record('vimipad', ['id' => $this->instance->id]);
        $this->assertSame([null, '{"nodes":[]}'], [$instance->referencesnapshotid, $instance->referencemapjson]);

        // Everything.
        $defaults = vimipad_reset_course_form_defaults($this->course);
        $this->assertSame([get_string('reset:maps', 'mod_vimipad')], $this->reset($defaults));
        $this->assertSame(0, $DB->count_records('vimipad_workspace', ['vimipadid' => $this->instance->id]));
        $this->assertSame(1, $DB->count_records('vimipad_workspace'));
        $this->assertSame(1, $DB->count_records('vimipad_node'));
        $this->assertTrue($DB->record_exists('vimipad', ['id' => $this->instance->id]));
    }

    /**
     * Grades and feedback go on their own. The submissions stay and can be graded again.
     *
     * The gradebook gets its grades from the activity. When it is emptied, they have to go
     * here as well, or it has them back at once.
     *
     * @dataProvider ways_to_empty_the_gradebook
     * @param array $choices What is ticked.
     * @param string[] $done What is reported.
     */
    public function test_reset_of_grades(array $choices, array $done): void {
        global $DB;
        $this->prepare(['peerreviewmode' => 1, 'peerreviewcount' => 1, 'collaborationmode' => 0]);
        [$ada, $cem, $ben] = [$this->submit('Ada'), $this->submit('Cem'), $this->submit('Ben')];
        $this->assertSame(3, (new peer_review_service())->allocate($this->instance));
        $before = $this->stored();
        $status = fn(): array => $DB->get_records_menu('vimipad_snapshot', null, 'id', 'id, status');
        $phases = $status();

        // The same in another course, which must not change.
        $mine = [$this->course, $this->instance, $this->context];
        $this->course = $this->getDataGenerator()->create_course();
        $this->getDataGenerator()->enrol_user($this->people['Ada']->id, $this->course->id, 'student');
        $this->instance = $this->activity();
        $this->context = \context_module::instance($this->instance->cmid);
        $elsewhere = $this->submit('Ada');
        $this->assess($elsewhere, 70);
        $others = $this->stored();
        $phases += $status();
        [$this->course, $this->instance, $this->context] = $mine;

        $this->assess($ada, 50);
        $this->grade($cem, null);
        $this->assess($ben, 20);
        (new snapshot_service())->set_status((int) $ben->id, snapshot_service::STATUS_RETURNED);
        $points = fn(\stdClass $instance, string $who): array => array_values((array) ($DB->get_record_sql(
            'SELECT g.finalgrade, g.feedback FROM {grade_grades} g JOIN {grade_items} i ON i.id = g.itemid
              WHERE i.itemmodule = ? AND i.iteminstance = ? AND g.userid = ?',
            ['vimipad', $instance->id, $this->people[$who]->id]
        ) ?: ['finalgrade' => null, 'feedback' => null]));
        $this->assertEquals([50, 'Because.'], $points($this->instance, 'Ada'));
        $this->assertEquals([null, 'Because.'], $points($this->instance, 'Cem'));

        // A second time there is nothing left to do, and nothing goes wrong.
        foreach ([1, 2] as $time) {
            $this->assertSame(array_map(static fn($key): string => get_string($key, 'mod_vimipad'), $done), $this->reset($choices));
            $expected = $others;
            if (in_array('reset:peerreviews', $done)) {
                unset($expected['vimipad_peerreview']);
            }
            $this->assertSame($expected, $this->stored());
            $this->assertEquals($phases, $status());
            foreach (['Ada', 'Cem', 'Ben'] as $who) {
                $this->assertSame([null, null], $points($this->instance, $who), $who);
                $feedback = (new grading_service())->get_feedback_for_user($this->instance, (int) $this->people[$who]->id);
                $this->assertNull($feedback);
            }
            $this->assertSame(1, $DB->count_records('grading_instances'));
            $this->assertSame(2, $DB->count_records('gradingform_rubric_fillings'));
            // The rubrics themselves belong to the settings.
            $this->assertSame(2, $DB->count_records('grading_definitions'));
        }
        // What was handed in is still locked, and takes a new grade.
        $workspace = $DB->get_record('vimipad_workspace', ['id' => $ada->workspaceid]);
        $this->assertEquals([1, $ada->id], [$workspace->locked, $workspace->submittedsnapshotid]);
        $this->grade($ada, 60);
        $this->assertEquals([60, 'Because.'], $points($this->instance, 'Ada'));
        $this->assertGreaterThan(array_sum($before), array_sum($this->stored()));
    }

    /**
     * What can be ticked to get rid of grades only.
     *
     * @return array[]
     */
    public static function ways_to_empty_the_gradebook(): array {
        return [
            'here' => [['reset_vimipad_grades' => 1], ['reset:grades']],
            'in the gradebook' => [['reset_gradebook_grades' => 1], ['reset:grades']],
            'in both' => [['reset_vimipad_grades' => 1, 'reset_gradebook_grades' => 1], ['reset:grades']],
            'with the reviews' => [
                ['reset_vimipad_grades' => 1, 'reset_vimipad_peerreviews' => 1], ['reset:grades', 'reset:peerreviews'],
            ],
        ];
    }

    /**
     * Say everything a teacher can say about a submission: points, a filled in rubric, a
     * comment on the map and a draft of the AI.
     *
     * @param \stdClass $snapshot The submission.
     * @param float $grade The points.
     */
    private function assess(\stdClass $snapshot, float $grade): void {
        global $DB;
        $teacher = (int) $this->people['Teacher']->id;
        $rubrics = $this->getDataGenerator()->get_plugin_generator('gradingform_rubric');
        $manager = get_grading_manager($this->context, 'mod_vimipad', 'submissions');
        $controller = $manager->get_active_method() ? $manager->get_active_controller()
            : $rubrics->get_test_rubric($this->context, 'mod_vimipad', 'submissions');
        $rubric = $controller->get_or_create_instance(0, $teacher, (int) $snapshot->id);
        $rubric->submit_and_get_grade(
            $rubrics->get_test_form_data($controller, (int) $snapshot->id, 1, 'Spelled well', 1, 'Drawn well'),
            (int) $snapshot->id
        );
        $common = ['snapshotid' => $snapshot->id, 'timemodified' => 1];
        $form = ['raterid' => $teacher, 'instanceid' => $rubric->get_id()];
        $DB->insert_record('vimipad_gradeinstance', (object) ($common + $form));
        $DB->insert_record('vimipad_annotation', (object) ($common + [
            'targettype' => 'map', 'commenttext' => 'Good', 'userid' => $teacher,
        ]));
        $DB->insert_record('vimipad_aifeedback', (object) ($common + ['graderid' => $teacher, 'drafttext' => 'Draft']));
        $this->grade($snapshot, $grade);
    }

    /**
     * The reset form offers these choices.
     */
    public function test_reset_form(): void {
        global $CFG;
        require_once($CFG->libdir . '/formslib.php');
        $this->prepare();
        $mform = new \MoodleQuickForm('x', 'post', '');
        vimipad_reset_course_form_definition($mform);
        foreach (array_keys(vimipad_reset_course_form_defaults($this->course)) as $name) {
            $this->assertTrue($mform->elementExists($name));
        }
    }

    /**
     * The dates of an activity appear in the calendar, follow it, and move with the course.
     */
    public function test_calendar(): void {
        global $DB;
        $now = time();
        $this->prepare(['duedate' => $now + DAYSECS, 'cutoffdate' => $now + 2 * DAYSECS, 'name' => 'Rivers']);
        $dates = fn(): array => $DB->get_records_menu(
            'event',
            ['modulename' => 'vimipad', 'instance' => $this->instance->id],
            'eventtype',
            'eventtype, timestart'
        );
        $this->assertEquals(['cutoff' => $now + 2 * DAYSECS, 'due' => $now + DAYSECS], $dates());
        $this->assertSame(1, count(array_filter(
            $DB->get_records('event', ['modulename' => 'vimipad', 'eventtype' => 'due']),
            static fn(\stdClass $event): bool => $event->name === get_string('calendar:due', 'mod_vimipad', 'Rivers')
        )));

        // Changing one date and dropping the other.
        $form = clone $this->instance;
        $form->instance = $form->id;
        $form->coursemodule = $form->cmid;
        $form->duedate = $now + 3 * DAYSECS;
        $form->cutoffdate = 0;
        vimipad_update_instance($form);
        $this->assertEquals(['due' => $now + 3 * DAYSECS], $dates());

        // A second one of the same kind, as a restored course can have it, goes.
        $event = $DB->get_record('event', ['modulename' => 'vimipad', 'instance' => $this->instance->id]);
        unset($event->id, $event->uuid);
        $DB->insert_record('event', $event);
        $this->assertTrue(vimipad_refresh_events((int) $this->course->id));
        $this->assertSame(1, $DB->count_records('event', ['modulename' => 'vimipad', 'instance' => $this->instance->id]));
        $this->assertTrue(vimipad_refresh_events(0, $this->instance));
        $this->assertTrue(vimipad_refresh_events(0, (int) $this->instance->id));
        $this->assertFalse(vimipad_refresh_events(-1));

        $later = ['reset_start_date' => 2 * DAYSECS, 'reset_start_date_old' => DAYSECS];
        $this->assertSame([get_string('date')], $this->reset($later));
        $this->assertEquals(['due' => $now + 4 * DAYSECS], $dates());

        $this->getDataGenerator()->get_plugin_generator('mod_vimipad')->act_on_activity('delete', (int) $this->instance->cmid);
        $this->assertSame(0, $DB->count_records('event', ['modulename' => 'vimipad']));
    }

    /**
     * The dashboard reminds those who still have something to hand in, and nobody else.
     */
    public function test_reminder(): void {
        global $DB;
        $this->prepare(['duedate' => time() + DAYSECS, 'collaborationmode' => 0]);
        $reminds = function (string $name, ?\stdClass $instance = null): bool {
            global $CFG;
            require_once($CFG->dirroot . '/calendar/lib.php');
            $event = \calendar_event::load($GLOBALS['DB']->get_field('event', 'id', [
                'modulename' => 'vimipad', 'instance' => ($instance ?? $this->instance)->id, 'eventtype' => 'due',
            ]));
            $this->setUser($this->people[$name]);
            $factory = new \core_calendar\action_factory();
            $action = mod_vimipad_core_calendar_provide_event_action($event, $factory);
            $this->assertEquals($action, mod_vimipad_core_calendar_provide_event_action(
                $event,
                $factory,
                (int) $this->people[$name]->id
            ));
            return $action !== null && $action->is_actionable();
        };
        $maps = $DB->count_records('vimipad_workspace');
        $this->assertTrue($reminds('Ada'));
        $this->assertFalse($reminds('Teacher'));
        $this->assertSame($maps, $DB->count_records('vimipad_workspace'));
        $this->submit('Ada');
        $this->assertFalse($reminds('Ada'));
        $this->assertTrue($reminds('Ben'));

        // It is too late.
        $DB->set_field('vimipad', 'cutoffdate', 5, ['id' => $this->instance->id]);
        $this->assertFalse($reminds('Ben'));
        // It is hidden.
        $DB->set_field('vimipad', 'cutoffdate', 0, ['id' => $this->instance->id]);
        $this->assertTrue($reminds('Ben'));
        set_coursemodule_visible($this->instance->cmid, 0);
        $this->assertFalse($reminds('Ben'));

        // One member hands in for the group. Somebody without a group has nothing to do.
        $group = $this->activity(['collaborationmode' => 1, 'groupmode' => SEPARATEGROUPS, 'duedate' => time() + DAYSECS]);
        $this->people['Loner'] = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->assertTrue($reminds('Ben', $group));
        $this->assertFalse($reminds('Loner', $group));
        $this->submit('Ada', $group);
        $this->assertFalse($reminds('Ben', $group));
        $this->assertTrue($reminds('Cem', $group));
        // Ben joins the other group, which has not handed in yet.
        groups_add_member($this->groups['B']->id, $this->people['Ben']->id);
        $this->assertTrue($reminds('Ben', $group));

        // One map for all.
        $shared = $this->activity(['collaborationmode' => 2, 'duedate' => time() + DAYSECS]);
        $this->assertTrue($reminds('Cem', $shared));
        $this->submit('Ada', $shared);
        $this->assertFalse($reminds('Cem', $shared));
    }

    /**
     * A backup is a file that anybody can have written. What the form would not take does not
     * get in, and the dates move with the course.
     */
    public function test_restored_settings(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/lib.php');
        $this->prepare(['duedate' => 1000000]);
        $this->setAdminUser();
        $bad = [
            'channelurl' => 'javascript:alert(1)', 'defaultprofile' => 'nosuchform', 'collaborationmode' => 9, 'matchmode' => 7,
            'grade' => -3, 'aienabled' => 5, 'peerreviewcount' => -1, 'referencemapjson' => '"no map"',
            'requiredconcepts' => 'Rain<script>alert(1)</script>', 'allowcrossgroupview' => 0,
        ];
        $good = [
            'channelurl' => '', 'defaultprofile' => 'conceptmap', 'collaborationmode' => 0, 'matchmode' => 0,
            'grade' => 0, 'aienabled' => 1, 'peerreviewcount' => 0, 'referencemapjson' => null,
            // Concepts are text. They are escaped where they are shown.
            'requiredconcepts' => 'Rain<script>alert(1)</script>', 'allowcrossgroupview' => 0, 'duedate' => 1000000,
        ];
        $cm = get_coursemodule_from_id('vimipad', $this->instance->cmid);
        foreach (
            [
                [$bad, $good],
                [
                    ['channelurl' => 'https://chat.example/a?b=1', 'referencemapjson' => '{"nodes":[]}', 'collaborationmode' => 2],
                    ['channelurl' => 'https://chat.example/a?b=1', 'referencemapjson' => '{"nodes":[]}', 'collaborationmode' => 2],
                ],
                [['channelurl' => null, 'referencemapjson' => null], ['channelurl' => null, 'referencemapjson' => null]],
            ] as [$stored, $expected]
        ) {
            $DB->update_record('vimipad', (object) ($stored + ['id' => $this->instance->id]));
            $copy = $this->getDataGenerator()->get_plugin_generator('mod_vimipad')
                ->act_on_activity('duplicate', (int) $cm->id);
            $restored = (array) $DB->get_record('vimipad', ['id' => $copy->instance]);
            $this->assertEquals($expected, array_intersect_key($restored, $expected));
        }
    }

    /**
     * Somebody who is only a member of a group that has handed in is known, gets their data,
     * and can be forgotten for good.
     *
     * @dataProvider ways_to_forget
     * @param bool $bulk Whether several people are deleted at once.
     */
    public function test_members_of_a_submission(bool $bulk): void {
        global $DB;
        $this->prepare(['collaborationmode' => 1, 'groupmode' => SEPARATEGROUPS]);
        $snapshot = $this->submit('Ada');
        $ben = $this->people['Ben'];
        $contexts = fn(string $name): array =>
            provider::get_contexts_for_userid((int) $this->people[$name]->id)->get_contextids();
        $this->assertEquals([$this->context->id], $contexts('Ben'));
        $this->assertSame([], $contexts('Cem'));
        $users = new userlist($this->context, 'mod_vimipad');
        provider::get_users_in_context($users);
        $this->assertContainsEquals($ben->id, $users->get_userids());

        provider::export_user_data(new approved_contextlist($ben, 'mod_vimipad', [$this->context->id]));
        $data = writer::with_context($this->context)->get_data([get_string('privacy:path:involvement', 'mod_vimipad')]);
        $this->assertCount(1, $data->submissionsforme);
        $this->assertSame([], $data->submittedsnapshots);

        if ($bulk) {
            provider::delete_data_for_users(new approved_userlist($this->context, 'mod_vimipad', [$ben->id]));
        } else {
            provider::delete_data_for_user(new approved_contextlist($ben, 'mod_vimipad', [$this->context->id]));
        }
        $this->assertSame([], $contexts('Ben'));
        $cohort = $DB->get_field('vimipad_snapshot', 'cohortjson', ['id' => $snapshot->id]);
        $this->assertSame([(int) $this->people['Ada']->id], submission_cohort::members($cohort));

        // A grade that is given later goes to the others only.
        $this->grade($snapshot, 40);
        $this->assertEquals([$this->people['Ada']->id], $DB->get_fieldset_select('vimipad_grade', 'userid', '1 = 1'));
        // Even if nobody is left: that is not the same as a submission without a list.
        submission_cohort::forget((int) $this->instance->id, [(int) $this->people['Ada']->id]);
        $DB->delete_records('vimipad_grade');
        $this->grade($snapshot, 40);
        $this->assertSame(0, $DB->count_records('vimipad_grade'));
    }

    /**
     * How Moodle deletes the data of people.
     *
     * @return array[]
     */
    public static function ways_to_forget(): array {
        return ['one person' => [false], 'several people' => [true]];
    }

    /**
     * One id is no part of another one, and an account that is gone gets no grade.
     */
    public function test_cohort(): void {
        global $DB;
        $this->prepare(['collaborationmode' => 1, 'groupmode' => SEPARATEGROUPS]);
        $snapshot = $this->submit('Ada');
        foreach (['[12]' => [12], '[1,12,3]' => [1, 12, 3], '[]' => [], '[0,3]' => [3]] as $json => $members) {
            $DB->set_field('vimipad_snapshot', 'cohortjson', $json, ['id' => $snapshot->id]);
            $this->assertSame($json === '[]' ? null : $members, submission_cohort::members($json));
            foreach ([1, 2, 3, 12, 121] as $id) {
                $found = submission_cohort::of_user((int) $this->instance->id, $id);
                $this->assertCount((int) in_array($id, $members), $found, "$id in $json");
            }
        }
        $this->assertNull(submission_cohort::members(null));

        $ids = array_map(fn(string $name): int => (int) $this->people[$name]->id, ['Ada', 'Ben']);
        $DB->set_field('vimipad_snapshot', 'cohortjson', json_encode($ids), ['id' => $snapshot->id]);
        delete_user($this->people['Ben']);
        $this->grade($snapshot, 40);
        $this->assertEquals([$ids[0]], $DB->get_fieldset_select('vimipad_grade', 'userid', '1 = 1'));
    }

    /**
     * What teachers fill in in a rubric is exported with a submission and goes with it.
     */
    public function test_rubric(): void {
        global $DB;
        $this->prepare();
        $snapshot = $this->submit('Ada');
        $rubrics = $this->getDataGenerator()->get_plugin_generator('gradingform_rubric');
        $controller = $rubrics->get_test_rubric($this->context, 'mod_vimipad', 'submissions');
        $filling = $rubrics->get_test_form_data($controller, (int) $snapshot->id, 1, 'Spelled well', 1, 'Drawn well');
        $rubric = $controller->get_or_create_instance(0, (int) $this->people['Teacher']->id, (int) $snapshot->id);
        $rubric->submit_and_get_grade($filling, (int) $snapshot->id);
        $this->assertSame(2, $DB->count_records('gradingform_rubric_fillings'));

        $ada = $this->people['Ada'];
        provider::export_user_data(new approved_contextlist($ada, 'mod_vimipad', [$this->context->id]));
        $path = [get_string('privacy:path:grades', 'mod_vimipad'), (string) $snapshot->id];
        $path = [...$path, get_string('rubric', 'gradingform_rubric'), $rubric->get_id()];
        $this->assertStringContainsString('Spelled well', json_encode(writer::with_context($this->context)->get_data($path)));

        provider::delete_data_for_user(new approved_contextlist($ada, 'mod_vimipad', [$this->context->id]));
        $this->assertSame(0, $DB->count_records('gradingform_rubric_fillings'));
        $this->assertSame(0, $DB->count_records('grading_instances'));
        $this->assertSame(1, $DB->count_records('grading_definitions'));
    }

    /**
     * With separate groups people review only those they share a group with. Allocations from
     * before the groups were separated are not shown, and are replaced.
     */
    public function test_peer_reviews_stay_in_the_group(): void {
        global $DB;
        $this->prepare(['collaborationmode' => 0, 'peerreviewmode' => 1, 'peerreviewcount' => 1]);
        $snapshots = [];
        foreach (['Ada', 'Ben', 'Cem'] as $name) {
            $snapshots[$name] = $this->submit($name);
        }
        $service = new peer_review_service();
        $this->assertSame(3, $service->allocate($this->instance));
        $pairs = function () use ($DB, $snapshots): array {
            $owners = array_combine(array_column($snapshots, 'id'), array_keys($snapshots));
            $names = array_combine(array_column($this->people, 'id'), array_keys($this->people));
            $pairs = [];
            foreach ($DB->get_records('vimipad_peerreview') as $review) {
                $pairs[] = $names[$review->reviewerid] . ' reviews ' . $owners[$review->snapshotid];
            }
            sort($pairs);
            return $pairs;
        };
        $this->assertCount(3, $pairs());
        $shown = fn(string $name): int => count($service->for_reviewer($this->instance, (int) $this->people[$name]->id));
        $this->assertSame([1, 1, 1], array_map($shown, ['Ada', 'Ben', 'Cem']));

        // Somebody has answered a review across what is then a border.
        $across = $DB->get_record('vimipad_peerreview', ['reviewerid' => $this->people['Cem']->id]);
        $service->save_review((int) $across->snapshotid, (int) $this->people['Cem']->id, 0.5, 'x');
        $DB->update_record('course', (object) ['id' => $this->course->id, 'groupmode' => SEPARATEGROUPS, 'groupmodeforce' => 1]);
        rebuild_course_cache($this->course->id, true);
        $this->assertSame(0, $shown('Cem'));
        $service->allocate($this->instance);
        $this->assertSame([1, 1, 0], array_map($shown, ['Ada', 'Ben', 'Cem']));
        $open = $DB->get_fieldset_select('vimipad_peerreview', 'reviewerid', 'status = 0');
        sort($open);
        $this->assertEquals([$this->people['Ada']->id, $this->people['Ben']->id], $open);
        $this->assertContains('Ada reviews Ben', $pairs());
        $this->assertContains('Ben reviews Ada', $pairs());
        // Twice changes nothing.
        $this->assertSame(0, $service->allocate($this->instance));
    }

    /**
     * The facade for other plugins: whose submissions somebody sees, and which are gone.
     */
    public function test_submissions_api(): void {
        global $DB;
        $this->prepare(['collaborationmode' => 0]);
        $snapshots = ['Ada' => $this->submit('Ada'), 'Cem' => $this->submit('Cem')];
        $this->people['Tutor'] = $this->getDataGenerator()->create_and_enrol($this->course, 'teacher');
        groups_add_member($this->groups['A']->id, $this->people['Tutor']->id);
        $cmid = (int) $this->instance->cmid;
        $sees = fn(string $name): array => array_column(
            api\submissions::visible($cmid, (int) $this->people[$name]->id),
            'userid'
        );
        [$ada, $cem] = [(int) $this->people['Ada']->id, (int) $this->people['Cem']->id];
        $this->assertSame([[$ada, $cem], [$ada, $cem], [$ada], []], array_map($sees, ['Teacher', 'Tutor', 'Ada', 'Ben']));
        $this->assertCount(1, api\submissions::visible($cmid, (int) $this->people['Teacher']->id, 1));
        // A list can do without the maps, or ask for some of them. Nobody gets one this way that is not in the list.
        $maps = fn(string $name, ?array $wanted): array => array_map(
            static fn(\stdClass $entry): ?bool => $entry->mapjson === null ? null : json_decode($entry->mapjson) !== null,
            array_column(api\submissions::visible($cmid, (int) $this->people[$name]->id, 0, $wanted), null, 'userid')
        );
        $of = (int) $snapshots['Cem']->id;
        $this->assertSame([$ada => true, $cem => true], $maps('Teacher', null));
        $this->assertSame([$ada => null, $cem => null], $maps('Teacher', []));
        $this->assertSame([$ada => null, $cem => true], $maps('Teacher', [$of]));
        $this->assertSame([$ada => null], $maps('Ada', [$of]));
        $this->assertSame('conceptmap', api\submissions::visible($cmid, $ada)[0]->profile);
        $DB->update_record('course', (object) ['id' => $this->course->id, 'groupmode' => SEPARATEGROUPS, 'groupmodeforce' => 1]);
        rebuild_course_cache($this->course->id, true);
        $this->assertSame([[$ada, $cem], [$ada], [$ada], []], array_map($sees, ['Teacher', 'Tutor', 'Ada', 'Ben']));

        // Cem hands in again. Whoever sees the new one knows that the old one is gone.
        $old = (int) $snapshots['Cem']->id;
        $new = $DB->insert_record('vimipad_snapshot', (object) array_diff_key((array) $snapshots['Cem'], ['id' => 0]));
        $DB->set_field('vimipad_workspace', 'submittedsnapshotid', $new, ['id' => $snapshots['Cem']->workspaceid]);
        $left = fn(?string $name): array => api\submissions::existing(
            $cmid,
            [$old, $new, -1],
            $name === null ? null : (int) $this->people[$name]->id
        );
        $this->assertSame([$new], $left('Teacher'));
        $this->assertEqualsCanonicalizing([$old, $new], $left('Tutor'));
        $this->assertEqualsCanonicalizing([$old, $new], $left(null));
        $this->assertSame([], api\submissions::existing($cmid, [], null));

        // The reference gives the solution away.
        $this->assertFalse(api\submissions::has_reference($cmid));
        $DB->set_field('vimipad', 'referencemapjson', '{"nodes":[]}', ['id' => $this->instance->id]);
        $this->assertTrue(api\submissions::has_reference($cmid));
        $this->assertNull(api\submissions::reference($cmid, $ada));
        $this->assertSame('{"nodes":[]}', api\submissions::reference($cmid, (int) $this->people['Teacher']->id));

        $workspaceid = (int) $snapshots['Ada']->workspaceid;
        $this->assertSame([$workspaceid], api\workspaces::existing($cmid, [$workspaceid, -1]));
        $this->assertSame([], api\workspaces::existing($cmid, []));
    }
}
