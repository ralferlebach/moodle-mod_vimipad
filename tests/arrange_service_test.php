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

use mod_vimipad\external\apply_arrangement;
use mod_vimipad\external\apply_operation;
use mod_vimipad\external\save_layout;
use mod_vimipad\local\service\consensus_service;
use mod_vimipad\local\service\lock_service;
use mod_vimipad\local\service\reconstruction_service;
use mod_vimipad\local\service\workspace_service;
use stdClass;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/fixtures/failing_database.php');

/**
 * Tidying up a map is one change: everything is moved, or nothing.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_vimipad\local\service\arrange_service
 * @covers     \mod_vimipad\external\apply_arrangement
 * @covers     \mod_vimipad\local\service\layout_history
 * @covers     \mod_vimipad\local\service\operation_service
 * @covers     \mod_vimipad\local\service\reconstruction_service
 * @covers     \mod_vimipad\local\operation\operation_type
 */
final class arrange_service_test extends \advanced_testcase {
    /** @var stdClass The activity, with one map for everybody. */
    private stdClass $instance;

    /** @var stdClass[] Two learners. */
    private array $users;

    /** @var int The map. */
    private int $workspaceid;

    /** @var string The layout of the map. */
    private string $before = '{"v":1,"pos":{"node_00000000000a":{"x":10,"y":10},"node_00000000000b":{"x":20,"y":20}},'
        . '"size":{"node_00000000000a":{"w":90,"h":40}}}';

    /** @var string Another one. */
    private string $after = '{"v":1,"pos":{"node_00000000000a":{"x":100,"y":10},"node_00000000000b":{"x":300,"y":20}},'
        . '"size":{"node_00000000000a":{"w":90,"h":40}},'
        . '"route":{"rel_00000000000a":{"a":{"x":100,"y":10},"b":{"x":300,"y":20},"p":[{"x":200,"y":90}]}}}';

    /**
     * A map with two nodes, a relation and a container.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $this->instance = $gen->create_module('vimipad', [
            'course' => $course->id, 'collaborationmode' => workspace_service::MODE_COURSE,
        ]);
        $this->users = [$gen->create_and_enrol($course, 'student'), $gen->create_and_enrol($course, 'student')];
        $this->setUser($this->users[0]);
        $this->workspaceid = (int) (new workspace_service())->get_or_create_for_user(
            $this->instance,
            \context_module::instance($this->instance->cmid),
            (int) $this->users[0]->id
        )->id;
        $made = [
            ['node_create', ['stableid' => 'node_00000000000a', 'type' => 'concept', 'label' => 'A']],
            ['node_create', ['stableid' => 'node_00000000000b', 'type' => 'concept', 'label' => 'B']],
            ['relation_create', [
                'stableid' => 'rel_00000000000a',
                'sourceid' => 'node_00000000000a',
                'targetid' => 'node_00000000000b',
                'type' => 'link',
            ]],
            ['container_create', ['stableid' => 'cont_00000000000a', 'type' => 'group', 'label' => 'C',
                'geometryjson' => '{"x":0,"y":0,"w":50,"h":50}']],
        ];
        foreach ($made as $i => [$type, $payload]) {
            apply_operation::execute($this->instance->cmid, $this->workspaceid, $i, $type, json_encode($payload));
        }
        save_layout::execute($this->instance->cmid, $this->workspaceid, $this->before);
    }

    /**
     * Tidy up.
     *
     * @param array $more What is to be different from the usual call.
     * @return int The revision afterwards.
     */
    private function arrange(array $more = []): int {
        $args = $more + [
            'baserevision' => 4, 'base' => $this->before, 'layout' => $this->after, 'containers' => [], 'origin' => 'edit',
        ];
        return \core_external\external_api::clean_returnvalue(apply_arrangement::execute_returns(), apply_arrangement::execute(
            $this->instance->cmid,
            $this->workspaceid,
            $args['baserevision'],
            $args['base'],
            $args['layout'],
            $args['containers'],
            false,
            $args['origin']
        ))['revision'];
    }

    /**
     * Everything that tidying up can change.
     *
     * @return array
     */
    private function everything(): array {
        global $DB;

        return [
            $DB->get_field('vimipad_workspace', 'currentrevision', ['id' => $this->workspaceid]),
            $DB->get_field('vimipad_layout', 'layoutjson', ['workspaceid' => $this->workspaceid]),
            $DB->get_fieldset_select('vimipad_container', 'geometryjson', 'workspaceid = ?', [$this->workspaceid]),
            $DB->count_records('vimipad_operation'), $DB->count_records('vimipad_layouthist'),
        ];
    }

    /**
     * Expect that nothing is moved.
     *
     * @param string $error The reason.
     * @param array $more The call, see arrange().
     */
    private function assert_refused(string $error, array $more = []): void {
        $before = $this->everything();
        try {
            $this->arrange($more);
            $this->fail("Not refused: $error");
        } catch (\moodle_exception $e) {
            $this->assertSame($error, $e->errorcode);
        }
        $this->assertSame($before, $this->everything());
    }

    /**
     * Nodes, ways of relations and containers in one step, under one number.
     */
    public function test_all_at_once(): void {
        global $DB;

        $sink = $this->redirectEvents();
        $place = '{"x":5,"y":5,"w":400,"h":200}';
        $this->assertSame(5, $this->arrange(['containers' => [['stableid' => 'cont_00000000000a', 'geometryjson' => $place]]]));
        $this->assertCount(1, array_filter($sink->get_events(), static fn($event) => $event instanceof event\map_updated));
        [$revision, $layout, $containers] = $this->everything();
        $this->assertEquals([5, [$place]], [$revision, $containers]);
        $this->assertEquals(json_decode($this->after, true), json_decode($layout, true));
        $operation = $DB->get_record('vimipad_operation', ['workspaceid' => $this->workspaceid, 'revision' => 5]);
        $row = $DB->get_records('vimipad_layouthist', ['workspaceid' => $this->workspaceid], 'id DESC', '*', 0, 1);
        $row = reset($row);
        $this->assertSame(['arrange', 'arrange', '5'], [$operation->operationtype, $operation->origin, $operation->batch]);
        $this->assertSame(['arrange', '5', '5'], [$row->origin, $row->batch, $row->revision]);
    }

    /**
     * Older states of the map have the containers where they were at that time.
     *
     * @return void
     */
    public function test_older_states_of_the_containers(): void {
        $place = '{"x":7,"y":8,"w":60,"h":70}';
        $this->arrange(['containers' => [['stableid' => 'cont_00000000000a', 'geometryjson' => $place]]]);
        $service = new reconstruction_service();
        foreach ([4 => '{"x":0,"y":0,"w":50,"h":50}', 5 => $place] as $revision => $expected) {
            $containers = $service->reconstruct($this->workspaceid, $revision)['containers'];
            $this->assertSame([$expected], array_column(array_map(static fn($one) => (array) $one, $containers), 'geometryjson'));
        }
    }

    /**
     * Without containers the content stays at its revision, and nothing at all leaves no trace.
     */
    public function test_layout_only_and_nothing(): void {
        $sink = $this->redirectEvents();
        $before = $this->everything();
        $this->assertSame(4, $this->arrange(['layout' => $this->before]));
        $this->assertSame($before, $this->everything());
        $this->assertSame(4, $this->arrange());
        $this->assertSame([$before[3], $before[4] + 1], array_slice($this->everything(), 3));
        $this->assertCount(0, array_filter($sink->get_events(), static fn($event) => $event instanceof event\map_updated));
    }

    /**
     * Taking it back and doing it again are changes like any other, and are told apart.
     */
    public function test_undo_and_redo(): void {
        global $DB;

        $this->arrange();
        $this->arrange(['base' => $this->after, 'layout' => $this->before, 'origin' => 'undo']);
        $this->assertEquals(json_decode($this->before), json_decode($this->everything()[1]));
        $this->arrange(['origin' => 'redo']);
        $this->assertSame(
            ['edit', 'arrange', 'undo', 'redo'],
            array_values($DB->get_records_menu('vimipad_layouthist', [], 'id ASC', 'id, origin'))
        );
        $this->assert_refused('invalidparameter', ['origin' => 'import']);
    }

    /**
     * An arrangement of a map that looks different by now is not carried out.
     */
    public function test_changed_in_the_meantime(): void {
        $this->assert_refused('error:arrangeoutdated', ['baserevision' => 3]);
        $this->assert_refused('error:arrangeoutdated', ['base' => str_replace('"x":10', '"x":11', $this->before)]);
        $this->setUser($this->users[1]);
        save_layout::execute($this->instance->cmid, $this->workspaceid, str_replace('"x":20', '"x":21', $this->before));
        $this->setUser($this->users[0]);
        $this->assert_refused('error:arrangeoutdated');
    }

    /**
     * What is locked, or what somebody else is editing, stays, and with it everything else.
     */
    public function test_locked_or_in_use(): void {
        global $DB;

        $lease = (new lock_service())->acquire($this->workspaceid, 'node', 'node_00000000000b', (int) $this->users[1]->id, 60);
        $this->assertNotEmpty($lease);
        $this->assert_refused('error:arrangebusy');
        $DB->delete_records('vimipad_lock');
        (new lock_service())->acquire($this->workspaceid, 'node', 'node_00000000000b', (int) $this->users[0]->id, 60);
        $DB->set_field(
            'vimipad_node',
            'metadatajson',
            '{"locked":true,"locks":{"move":true}}',
            ['stableid' => 'node_00000000000b']
        );
        $this->assert_refused('error:elementlocked');
        // If the locked one does not move, the others may.
        $this->assertSame(4, $this->arrange(['layout' => str_replace('"x":10,', '"x":-70,', $this->before)]));
        $DB->set_field(
            'vimipad_container',
            'metadatajson',
            '{"locked":true,"locks":{"move":true}}',
            ['stableid' => 'cont_00000000000a']
        );
        $this->assert_refused('error:elementlocked', [
            'base' => str_replace('"x":10,', '"x":-70,', $this->before),
            'layout' => $this->before,
            'containers' => [['stableid' => 'cont_00000000000a', 'geometryjson' => '{"x":9,"y":9,"w":50,"h":50}']],
        ]);
    }

    /**
     * Neither a wrong layout nor a container that is not there leaves half of it behind.
     */
    public function test_nothing_by_halves(): void {
        // The changes of a test are taken back at its end, and that would be the only time.
        $this->preventResetByRollback();
        $this->assert_refused('error:invalidlayout', ['layout' => '{"v":1,"pos":{"node_00000000000a":{"x":"far","y":1}}}']);
        $here = [['stableid' => 'cont_00000000000a', 'geometryjson' => '{"x":9,"y":9,"w":50,"h":50}']];
        foreach ([['stableid' => 'cont_00000000000f'] + $here[0], ['geometryjson' => '{"x":1}'] + $here[0]] as $wrong) {
            $before = $this->everything();
            try {
                $this->arrange(['containers' => [...$here, $wrong]]);
                $this->fail('A wrong container was accepted.');
            } catch (\moodle_exception $e) {
                $this->assertSame($before, $this->everything());
            }
        }
    }

    /**
     * If the layout cannot be stored after the containers have been, these go back as well.
     */
    public function test_the_database_breaks_down(): void {
        $this->preventResetByRollback();
        $before = $this->everything();
        $here = [['stableid' => 'cont_00000000000a', 'geometryjson' => '{"x":9,"y":9,"w":50,"h":50}']];
        foreach (['vimipad_operation', 'vimipad_layout', 'vimipad_layouthist'] as $table) {
            $this->assertTrue(fixtures\failing_database::during($table, 0, fn() => $this->arrange(['containers' => $here])));
            $this->assertSame($before, $this->everything(), $table);
        }
        $this->assertSame(5, $this->arrange(['containers' => $here]));
    }

    /**
     * A submitted map, or one that may only be looked at, is not tidied up.
     */
    public function test_no_right_to(): void {
        global $DB;

        $DB->set_field('vimipad_workspace', 'locked', 1, ['id' => $this->workspaceid]);
        $this->assert_refused('error:workspacelocked');
        $DB->set_field('vimipad_workspace', 'locked', 0, ['id' => $this->workspaceid]);
        $this->setUser($this->getDataGenerator()->create_user());
        $this->expectException(\moodle_exception::class);
        $this->arrange();
    }

    /**
     * Who has agreed to hand in the map has agreed to how it looked.
     */
    public function test_withdraws_the_agreement(): void {
        global $DB;

        $gen = $this->getDataGenerator();
        $course = get_course($this->instance->course);
        $instance = $gen->create_module('vimipad', [
            'course' => $course->id, 'collaborationmode' => workspace_service::MODE_GROUP, 'requireallteamsubmit' => 1,
        ]);
        $group = $gen->create_group(['courseid' => $course->id]);
        foreach ($this->users as $user) {
            groups_add_member($group->id, $user->id);
        }
        $context = \context_module::instance($instance->cmid);
        $workspace = (new workspace_service())->get_or_create_for_user(
            $instance,
            $context,
            (int) $this->users[0]->id,
            (int) $group->id
        );
        save_layout::execute($instance->cmid, (int) $workspace->id, $this->before);
        $service = new consensus_service();
        $service->start(
            $instance,
            $workspace,
            $context,
            (int) $this->users[0]->id,
            consensus_service::state_token($instance, $workspace)
        );
        $this->assertTrue(consensus_service::is_voting((int) $workspace->id));
        apply_arrangement::execute($instance->cmid, (int) $workspace->id, 0, $this->before, $this->after);
        $this->assertFalse(consensus_service::is_voting((int) $workspace->id));
        $this->assertSame(0, $DB->count_records('vimipad_snapshot'));
    }
}
