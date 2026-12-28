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

use mod_vimipad\api\map;
use mod_vimipad\api\workspaces;
use mod_vimipad\local\service\export_service;
use mod_vimipad\local\service\layout_service;
use mod_vimipad\local\service\operation_service;
use mod_vimipad\local\service\snapshot_service;
use mod_vimipad\local\service\workspace_service;
use stdClass;

/**
 * Tests for the public API dependent plugins use to show current maps.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_vimipad\api\map
 * @covers     \mod_vimipad\api\workspaces
 */
final class api_workspaces_test extends \advanced_testcase {
    /** @var string[] The tables a read must leave alone. */
    private const TABLES = [
        'vimipad_workspace', 'vimipad_node', 'vimipad_relation', 'vimipad_container', 'vimipad_membership',
        'vimipad_layout', 'vimipad_layouthist', 'vimipad_operation', 'vimipad_snapshot',
    ];

    /**
     * Create an activity with one workspace.
     *
     * @return array [stdClass $instance, stdClass $workspace]
     */
    private function prepare(): array {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $instance = $this->getDataGenerator()->create_module('vimipad', ['course' => $course->id]);
        $workspace = $this->getDataGenerator()->get_plugin_generator('mod_vimipad')->create_workspace($instance, 2);
        return [$instance, $workspace];
    }

    /**
     * An existing but empty map has the full structure.
     */
    public function test_empty_workspace(): void {
        [, $workspace] = $this->prepare();
        $value = map::current_value((int) $workspace->id, 'conceptmap');
        $this->assertSame(
            ['profile', 'revision', 'nodes', 'relations', 'containers', 'memberships', 'layout', 'metadata'],
            array_keys($value)
        );
        $this->assertSame('conceptmap', $value['profile']);
        $this->assertSame(0, $value['revision']);
        $this->assertSame([], $value['nodes']);
        $this->assertNull($value['layout']);
    }

    /**
     * The value carries what is on the map now, without the deleted and dangling
     * parts, with positions, sizes and memberships, and reading it writes nothing.
     */
    public function test_current_state_without_side_effects(): void {
        global $DB;
        [$instance, $workspace] = $this->prepare();
        $wsid = (int) $workspace->id;
        $service = new operation_service();
        $ids = [];
        foreach (['Kept', 'Peer', 'Deleted'] as $revision => $label) {
            $payload = ['type' => 'concept', 'label' => $label];
            $ids[$label] = $service->apply($wsid, $revision, 'node_create', $payload, 2)['stableid'];
        }
        $relation = ['sourceid' => $ids['Kept'], 'targetid' => $ids['Peer'], 'type' => 'link', 'direction' => 1];
        $service->apply($wsid, 3, 'relation_create', $relation, 2);
        $service->apply($wsid, 4, 'node_delete', ['stableid' => $ids['Deleted']], 2);
        $service->apply($wsid, 5, 'container_create', [
            'type' => 'group', 'label' => 'Box', 'geometryjson' => '{"x":0,"y":0,"w":400,"h":300}',
        ], 2);
        $layout = [
            'v' => 1,
            'pos' => [$ids['Kept'] => ['x' => 100, 'y' => 100], $ids['Peer'] => ['x' => 900, 'y' => 700]],
            'size' => [$ids['Kept'] => ['w' => 240, 'h' => 120]],
        ];
        (new layout_service())->save($wsid, 'conceptmap', json_encode($layout), '', 2, 'replace');
        // A relation whose end never existed, as an old import could leave it.
        $now = time();
        $DB->insert_record('vimipad_relation', (object) [
            'workspaceid' => $wsid, 'stableid' => 'rel_dddddddddddd', 'sourceid' => $ids['Kept'],
            'targetid' => 'node_ffffffffffff', 'type' => 'link', 'label' => '', 'direction' => 1,
            'createdby' => 2, 'modifiedby' => 2, 'timecreated' => $now, 'timemodified' => $now, 'deleted' => 0,
        ]);

        $before = array_map(static fn(string $table): array => $DB->get_records($table), self::TABLES);
        $value = map::current_value($wsid, 'conceptmap');
        $again = map::current_value($wsid, 'conceptmap');
        $this->assertEquals($before, array_map(static fn(string $table): array => $DB->get_records($table), self::TABLES));

        $this->assertSame(6, $value['revision']);
        $this->assertEqualsCanonicalizing(['Kept', 'Peer'], array_column($value['nodes'], 'label'));
        $this->assertCount(1, $value['relations']);
        $this->assertSame(1, $value['relations'][0]['direction']);
        $this->assertSame('Box', $value['containers'][0]['label']);
        $this->assertSame([$ids['Kept']], array_column($value['memberships'], 'itemstableid'));
        $this->assertEquals($layout, $value['layout']);
        unset($value['metadata'], $again['metadata']);
        $this->assertSame($value, $again);

        // The same code builds snapshots and exports, so the three cannot differ.
        $record = $DB->get_record('vimipad_workspace', ['id' => $wsid]);
        $snapshot = (new snapshot_service())->build_normalized($record, 'conceptmap');
        $export = (new export_service())->build_envelope($instance, $record, 'conceptmap')['data'];
        unset($snapshot['metadata'], $export['metadata']);
        $this->assertSame($snapshot, $value);
        $this->assertSame($export, $value);
        $this->assertJson(json_encode($value));
    }

    /**
     * An unknown workspace is an error, not a new workspace.
     */
    public function test_missing_workspace_is_not_created(): void {
        global $DB;
        $this->prepare();
        $before = $DB->count_records('vimipad_workspace');
        try {
            map::current_value(999999, 'conceptmap');
            $this->fail('A missing workspace must not be readable.');
        } catch (\dml_missing_record_exception $e) {
            $this->assertSame($before, $DB->count_records('vimipad_workspace'));
        }
        $this->assertFalse(workspaces::can_view(999999, 2));
    }

    /**
     * Individual maps: learners see their own, graders all, and nothing is created.
     */
    public function test_individual_maps(): void {
        global $DB;
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $instance = $gen->create_module('vimipad', ['course' => $course->id]);
        $anna = $gen->create_and_enrol($course, 'student');
        $ben = $gen->create_and_enrol($course, 'student');
        $idle = $gen->create_and_enrol($course, 'student');
        $teacher = $gen->create_and_enrol($course, 'teacher');
        $plugin = $gen->get_plugin_generator('mod_vimipad');
        $a = $plugin->create_workspace($instance, (int) $anna->id);
        $b = $plugin->create_workspace($instance, (int) $ben->id);

        $ids = static fn(stdClass $user, int $limit = 0): array
            => array_column(workspaces::viewable((int) $instance->cmid, (int) $user->id, $limit), 'id');
        $this->assertSame([(int) $a->id], $ids($anna));
        $this->assertSame([], $ids($idle));
        $this->assertSame([(int) $a->id, (int) $b->id], $ids($teacher));
        $this->assertSame([(int) $a->id], $ids($teacher, 1));
        $this->assertSame([], $ids($gen->create_user()));
        $this->assertTrue(workspaces::can_view((int) $a->id, (int) $anna->id));
        $this->assertFalse(workspaces::can_view((int) $b->id, (int) $anna->id));
        $this->assertSame(2, $DB->count_records('vimipad_workspace'));
    }

    /**
     * Group and course maps follow the policy of the activity.
     */
    public function test_group_and_course_maps(): void {
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $ga = $gen->create_group(['courseid' => $course->id]);
        $gb = $gen->create_group(['courseid' => $course->id]);
        $gen->create_group(['courseid' => $course->id]);
        $instance = $gen->create_module('vimipad', [
            'course' => $course->id, 'collaborationmode' => 1, 'groupmode' => SEPARATEGROUPS,
        ]);
        $student = $gen->create_and_enrol($course, 'student');
        $gen->create_group_member(['groupid' => $ga->id, 'userid' => $student->id]);
        $teacher = $gen->create_and_enrol($course, 'teacher');
        $service = new workspace_service();
        $service->get_or_create_for_group($instance, (int) $ga->id);
        $service->get_or_create_for_group($instance, (int) $gb->id);

        $groups = static fn(stdClass $user): array
            => array_column(workspaces::viewable((int) $instance->cmid, (int) $user->id), 'groupid');
        $this->assertSame([(int) $ga->id], $groups($student));
        $this->assertSame([(int) $ga->id, (int) $gb->id], $groups($teacher));

        $shared = $gen->create_module('vimipad', ['course' => $course->id, 'collaborationmode' => 2]);
        $context = \context_module::instance($shared->cmid);
        $this->assertSame([], workspaces::viewable((int) $shared->cmid, (int) $student->id));
        $service->get_or_create_for_user($shared, $context, (int) $student->id);
        $this->assertCount(1, workspaces::viewable((int) $shared->cmid, (int) $teacher->id));
    }
}
