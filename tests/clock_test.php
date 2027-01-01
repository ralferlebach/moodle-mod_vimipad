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

use mod_vimipad\local\clock;
use mod_vimipad\local\service\annotation_service;
use mod_vimipad\local\service\journal_service;
use mod_vimipad\local\service\lock_service;
use mod_vimipad\local\service\operation_service;
use mod_vimipad\local\service\snapshot_service;

/**
 * What depends on the time, to the second and without waiting.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_vimipad\local\clock
 * @covers     \mod_vimipad\local\deadlines
 * @covers     \mod_vimipad\local\service\annotation_service
 * @covers     \mod_vimipad\local\service\lock_service
 * @covers     \mod_vimipad\local\service\snapshot_service
 */
final class clock_test extends \advanced_testcase {
    /**
     * An activity with a map, at a time that stands still.
     *
     * @param array $settings Settings of the activity.
     * @return array [\frozen_clock $clock, \stdClass $instance, \stdClass $workspace, \stdClass $student]
     */
    private function prepare(array $settings = []): array {
        $this->resetAfterTest();
        $clock = $this->mock_clock_with_frozen(1800000000);
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $instance = $gen->create_module('vimipad', $settings + ['course' => $course->id]);
        $student = $gen->create_and_enrol($course, 'student');
        $workspace = $gen->get_plugin_generator('mod_vimipad')->create_workspace($instance, (int) $student->id, [
            ['stableid' => 'node_aaaaaaaaaaa1', 'label' => 'A'],
        ]);
        $this->setUser($student);
        return [$clock, $instance, $workspace, $student];
    }

    /**
     * A map can be handed in up to the very second of the deadline and not a second later.
     */
    public function test_deadline(): void {
        global $DB;
        [$clock, $instance, $workspace, $student] = $this->prepare(['duedate' => 1800000050, 'cutoffdate' => 1800000100]);
        $context = \context_module::instance($instance->cmid);
        $service = new snapshot_service();
        $clock->set_to(1800000101);
        try {
            $service->create_submission($instance, $workspace, $context, (int) $student->id);
            $this->fail('Handed in too late.');
        } catch (\moodle_exception $late) {
            $this->assertSame(0, $DB->count_records('vimipad_snapshot'));
        }
        $clock->set_to(1800000100);
        $service->create_submission($instance, $workspace, $context, (int) $student->id);
        $snapshot = $DB->get_record('vimipad_snapshot', [], '*', MUST_EXIST);
        $this->assertEquals(1800000100, $snapshot->timecreated);
        $this->assertTrue(snapshot_service::is_late($instance, (int) $snapshot->timecreated));
        $this->assertFalse(snapshot_service::is_late($instance, 1800000050));
    }

    /**
     * An editing lease ends when its time is over. Renewing it begins that time again.
     */
    public function test_lease(): void {
        global $DB;
        [$clock, , $workspace, $student] = $this->prepare();
        $service = new lock_service();
        $element = [(int) $workspace->id, 'node', 'node_aaaaaaaaaaa1'];
        $other = (int) $this->getDataGenerator()->create_user()->id;
        $this->assertTrue($service->acquire(...$element, userid: (int) $student->id, ttl: 30)->acquired);
        $this->assertEquals(clock::now() + 30, $DB->get_field('vimipad_lock', 'timeexpires', []));
        $clock->bump(29);
        $this->assertCount(1, $service->get_active_leases($element[0]));
        $this->assertFalse($service->acquire(...$element, userid: $other, ttl: 30)->acquired);
        $this->assertTrue($service->renew(...$element, userid: (int) $student->id, ttl: 30)->acquired);
        $clock->bump(29);
        $this->assertFalse($service->acquire(...$element, userid: $other, ttl: 30)->acquired);
        $service->purge_all_expired();
        $this->assertCount(1, $service->get_active_leases($element[0]));
        $clock->bump(1);
        $this->assertCount(0, $service->get_active_leases($element[0]));
        $service->purge_all_expired();
        $this->assertSame(0, $DB->count_records('vimipad_lock'));
        $this->assertTrue($service->acquire(...$element, userid: $other, ttl: 30)->acquired);
    }

    /**
     * Everything that is stored has the time of the clock.
     */
    public function test_stored_times(): void {
        global $DB;
        [$clock, , $workspace, $student] = $this->prepare();
        $clock->set_to(1800001234);
        (new operation_service())->apply(
            (int) $workspace->id,
            (int) $workspace->currentrevision,
            'node_update',
            ['stableid' => 'node_aaaaaaaaaaa1', 'label' => 'B'],
            (int) $student->id
        );
        (new journal_service())->add_entry((int) $workspace->id, (int) $student->id, 'Text', FORMAT_PLAIN, false, false);
        (new annotation_service())->add(1, 'map', '', 'Text', (int) $student->id);
        $this->assertEquals(1800001234, $DB->get_field('vimipad_node', 'timemodified', ['label' => 'B']));
        $this->assertEquals(1800001234, $DB->get_field('vimipad_workspace', 'timemodified', ['id' => $workspace->id]));
        foreach (['vimipad_journalentry', 'vimipad_annotation'] as $table) {
            $this->assertEquals(1800001234, $DB->get_field($table, 'timecreated', []), $table);
        }
        $this->assertNull($DB->get_field('vimipad_annotation', 'targetstableid', []));
        $this->assertCount(1, (new annotation_service())->get_all(1));
    }
}
