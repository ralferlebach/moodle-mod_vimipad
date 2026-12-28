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

use core_external\external_api;
use mod_vimipad\external\create_snapshot;
use mod_vimipad\local\service\consensus_service;
use mod_vimipad\local\service\workspace_service;

/**
 * Tests for handing in a map through the web service the editor calls.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_vimipad\external\create_snapshot
 * @covers     \mod_vimipad\local\service\snapshot_service
 */
final class create_snapshot_test extends \advanced_testcase {
    /**
     * An activity, a learner and the learner's map with one concept.
     *
     * @param array $settings Activity settings.
     * @return array [course, instance, learner, workspace]
     */
    private function prepare(array $settings = []): array {
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course(['enablecompletion' => 1]);
        $instance = $gen->create_module('vimipad', $settings + ['course' => $course->id]);
        $learner = $gen->create_and_enrol($course, 'student');
        $workspace = $gen->get_plugin_generator('mod_vimipad')->create_workspace(
            $instance,
            (int) $learner->id,
            [['stableid' => 'node_1', 'label' => 'Water']]
        );
        return [$course, $instance, $learner, $workspace];
    }

    /**
     * Call the service as it is called over the web, return value check included.
     *
     * @param \stdClass $instance The activity.
     * @param \stdClass $workspace The workspace.
     * @param string $statetoken What has been seen, where all have to agree.
     * @return array
     */
    private function submit(\stdClass $instance, \stdClass $workspace, string $statetoken = ''): array {
        return external_api::clean_returnvalue(
            create_snapshot::execute_returns(),
            create_snapshot::execute((int) $instance->cmid, (int) $workspace->id, $statetoken)
        );
    }

    /**
     * A learner's submission freezes the map, locks it, is logged and completes the activity.
     */
    public function test_submission_freezes_and_locks_the_map(): void {
        global $DB;
        [$course, $instance, $learner, $workspace] = $this->prepare([
            'completion' => COMPLETION_TRACKING_AUTOMATIC, 'completionsubmit' => 1,
        ]);
        $this->setUser($learner);
        $sink = $this->redirectEvents();
        $result = $this->submit($instance, $workspace);

        $this->assertSame(0, $result['pending']);
        $snapshot = $DB->get_record('vimipad_snapshot', ['id' => $result['snapshotid']], '*', MUST_EXIST);
        $this->assertStringContainsString('Water', $snapshot->snapshotjson);
        $this->assertEquals(1, $DB->get_field('vimipad_workspace', 'locked', ['id' => $workspace->id]));
        $logged = array_filter($sink->get_events(), fn($e) => $e instanceof event\snapshot_submitted);
        $this->assertCount(1, $logged);
        $this->assertEquals($snapshot->id, reset($logged)->objectid);
        $cm = get_fast_modinfo($course, $learner->id)->get_cm($instance->cmid);
        $state = (new \completion_info($course))->get_data($cm, false, $learner->id)->completionstate;
        $this->assertEquals(COMPLETION_COMPLETE, $state);
    }

    /**
     * A second submission is refused and leaves the first alone.
     */
    public function test_second_submission_is_refused(): void {
        global $DB;
        [, $instance, $learner, $workspace] = $this->prepare();
        $this->setUser($learner);
        $this->submit($instance, $workspace);
        try {
            $this->submit($instance, $workspace);
            $this->fail('The second submission went through.');
        } catch (\moodle_exception $e) {
            $this->assertSame('error:alreadysubmitted', $e->errorcode);
        }
        $this->assertSame(1, $DB->count_records('vimipad_snapshot', ['workspaceid' => $workspace->id]));
    }

    /**
     * Nobody hands in someone else's map: neither another learner nor a teacher.
     *
     * @dataProvider outsiders
     * @param string $role The role of the outsider.
     */
    public function test_foreign_map_cannot_be_submitted(string $role): void {
        global $DB;
        [$course, $instance, , $workspace] = $this->prepare();
        $this->setUser($this->getDataGenerator()->create_and_enrol($course, $role));
        try {
            $this->submit($instance, $workspace);
            $this->fail('A foreign map was submitted.');
        } catch (\moodle_exception $e) {
            $this->assertContains($e->errorcode, ['nopermissions', 'error:notownworkspace']);
        }
        $this->assertSame(0, $DB->count_records('vimipad_snapshot', ['workspaceid' => $workspace->id]));
        $this->assertEquals(0, $DB->get_field('vimipad_workspace', 'locked', ['id' => $workspace->id]));
    }

    /**
     * Roles of people whom the map does not belong to.
     *
     * @return array
     */
    public static function outsiders(): array {
        return ['another learner' => ['student'], 'a teacher' => ['editingteacher']];
    }

    /**
     * Being allowed to edit the own map is not enough to hand it in.
     */
    public function test_editing_does_not_include_submitting(): void {
        global $DB;
        [, $instance, $learner, $workspace] = $this->prepare();
        $role = $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
        $contextid = \context_module::instance($instance->cmid)->id;
        assign_capability('mod/vimipad:submit', CAP_PROHIBIT, $role, $contextid, true);
        $this->setUser($learner);
        try {
            $this->submit($instance, $workspace);
            $this->fail('The map was submitted without the right to do so.');
        } catch (\required_capability_exception $e) {
            $this->assertSame('nopermissions', $e->errorcode);
        }
        $this->assertSame(0, $DB->count_records('vimipad_snapshot', ['workspaceid' => $workspace->id]));
    }

    /**
     * A map id is only accepted together with the activity it belongs to.
     */
    public function test_map_of_another_activity_is_refused(): void {
        [$course, , $learner, $workspace] = $this->prepare();
        $other = $this->getDataGenerator()->create_module('vimipad', ['course' => $course->id]);
        $this->setUser($learner);
        $this->expectException(\dml_missing_record_exception::class);
        $this->submit($other, $workspace);
    }

    /**
     * With consensus, a group map is handed in only once every member agreed.
     */
    public function test_group_consensus_waits_for_every_member(): void {
        global $DB;
        [$course, $instance, $learner] = $this->prepare([
            'collaborationmode' => workspace_service::MODE_GROUP, 'groupmode' => SEPARATEGROUPS, 'requireallteamsubmit' => 1,
        ]);
        $gen = $this->getDataGenerator();
        $second = $gen->create_and_enrol($course, 'student');
        $group = $gen->create_group(['courseid' => $course->id]);
        groups_add_member($group, $learner);
        groups_add_member($group, $second);
        $workspace = (new workspace_service())->get_or_create_for_group($instance, (int) $group->id);

        // This is a way to agree like the others, so it too names what has been seen.
        $refused = function (string $seen) use ($instance, $workspace): void {
            global $DB;
            $votes = $DB->count_records('vimipad_submissionintent');
            try {
                $this->submit($instance, $workspace, $seen);
                $this->fail('Agreed to nothing in particular.');
            } catch (\moodle_exception $e) {
                $this->assertSame('error:consensuschanged', $e->errorcode);
            }
            $this->assertSame($votes, $DB->count_records('vimipad_submissionintent'));
        };
        $this->setUser($learner);
        $refused('');
        $seen = consensus_service::state_token($instance, $workspace);
        $this->assertSame(['snapshotid' => 0, 'status' => 0, 'pending' => 1], $this->submit($instance, $workspace, $seen));
        $this->assertSame(0, $DB->count_records('vimipad_snapshot'));

        $this->setUser($second);
        $refused('');
        $refused($seen);
        $result = $this->submit($instance, $workspace, consensus_service::state_token($instance, $workspace));
        $this->assertSame(0, $result['pending']);
        $this->assertGreaterThan(0, $result['snapshotid']);
    }
}
