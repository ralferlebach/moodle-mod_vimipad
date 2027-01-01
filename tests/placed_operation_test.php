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

use mod_vimipad\external\apply_operation;
use mod_vimipad\external\get_history;
use mod_vimipad\external\poll_changes;
use mod_vimipad\external\save_layout;
use mod_vimipad\local\service\workspace_service;
use stdClass;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/fixtures/failing_database.php');

/**
 * A new node and its place are stored together: both or neither, and as one step.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_vimipad\external\apply_operation
 * @covers     \mod_vimipad\local\service\operation_service
 */
final class placed_operation_test extends \advanced_testcase {
    /** @var stdClass The activity, with one map for everybody. */
    private stdClass $instance;

    /** @var stdClass[] Two learners and a teacher. */
    private array $users;

    /** @var int The map. */
    private int $workspaceid;

    /**
     * An empty map.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $this->instance = $gen->create_module('vimipad', [
            'course' => $course->id, 'collaborationmode' => workspace_service::MODE_COURSE, 'requireallteamsubmit' => 1,
        ]);
        $this->users = [
            $gen->create_and_enrol($course, 'student'), $gen->create_and_enrol($course, 'student'),
            $gen->create_and_enrol($course, 'editingteacher'),
        ];
        $this->setUser($this->users[0]);
        $this->workspaceid = (int) (new workspace_service())->get_or_create_for_user(
            $this->instance,
            \context_module::instance($this->instance->cmid),
            (int) $this->users[0]->id
        )->id;
    }

    /**
     * Change something and some places with it.
     *
     * @param int $base The revision it is based on.
     * @param string $type The operation.
     * @param array $payload Its payload.
     * @param string $layout The places.
     * @param string $origin edit, undo or redo.
     * @return int The revision afterwards.
     */
    private function apply(int $base, string $type, array $payload, string $layout, string $origin = 'edit'): int {
        return \core_external\external_api::clean_returnvalue(apply_operation::execute_returns(), apply_operation::execute(
            $this->instance->cmid,
            $this->workspaceid,
            $base,
            $type,
            json_encode($payload),
            false,
            $origin,
            $layout
        ))['revision'];
    }

    /**
     * A new node with its place.
     *
     * @param int $base The revision it is based on.
     * @param string $letter Tells the nodes apart.
     * @param int $x Where it goes.
     * @param string $origin edit, undo or redo.
     * @return int The revision afterwards.
     */
    private function add(int $base, string $letter, int $x, string $origin = 'edit'): int {
        $id = 'node_00000000000' . $letter;
        return $this->apply(
            $base,
            'node_create',
            ['stableid' => $id, 'type' => 'concept', 'label' => $letter],
            json_encode(['v' => 1, 'pos' => [$id => ['x' => $x, 'y' => 0]], 'size' => (object) []]),
            $origin
        );
    }

    /**
     * Everything that such a change can touch.
     *
     * @return array
     */
    private function everything(): array {
        global $DB;
        return [
            (int) $DB->get_field('vimipad_workspace', 'currentrevision', ['id' => $this->workspaceid]),
            array_keys($DB->get_records('vimipad_node', ['deleted' => 0], 'stableid', 'stableid')), $this->places(),
            $DB->count_records('vimipad_operation'), $DB->count_records('vimipad_layouthist'),
        ];
    }

    /**
     * Where the nodes are.
     *
     * @return array The horizontal places.
     */
    private function places(): array {
        global $DB;
        $layout = json_decode((string) $DB->get_field('vimipad_layout', 'layoutjson', ['workspaceid' => $this->workspaceid]), true);
        return array_map(static fn($at) => $at['x'], $layout['pos'] ?? []);
    }

    /**
     * Others get node and place with the same answer, the history has one step, and undoing takes back both.
     */
    public function test_one_step(): void {
        $sink = $this->redirectEvents();
        $this->assertSame(1, $this->add(0, 'a', 10));
        $this->assertCount(1, array_filter($sink->get_events(), static fn($event) => $event instanceof event\map_updated));
        $this->setUser($this->users[1]);
        $news = poll_changes::execute($this->instance->cmid, $this->workspaceid, 0);
        $this->assertSame(['node_create'], array_column($news['operations'], 'operationtype'));
        $this->assertSame(10, json_decode($news['layoutjson'], true)['pos']['node_00000000000a']['x']);

        $gone = '{"v":1,"pos":{"node_00000000000a":null},"size":{"node_00000000000a":null}}';
        $this->assertSame(2, $this->apply(1, 'node_delete', ['stableid' => 'node_00000000000a'], $gone, 'undo'));
        $this->assertSame([2, [], [], 2, 2], $this->everything());
        $this->assertSame(3, $this->add(2, 'a', 10, 'redo'));
        $this->assertSame(['node_00000000000a' => 10], $this->places());

        $steps = get_history::execute($this->instance->cmid, $this->workspaceid, 'start', 'now')['steps'];
        $this->assertSame(
            [[1, 'edit'], [1, 'edit'], [2, 'undo'], [2, 'undo'], [3, 'redo'], [3, 'redo']],
            array_map(static fn($step) => [$step['batch'], $step['origin']], $steps)
        );
    }

    /**
     * Two people add something at the same time: the second one is told so, and knows the place of the first one then.
     */
    public function test_at_the_same_time(): void {
        // The changes of a test are taken back at its end, and that would be the only time.
        $this->preventResetByRollback();
        $this->assertSame(1, $this->add(0, 'a', 10));
        $before = $this->everything();
        $this->setUser($this->users[1]);
        try {
            $this->add(0, 'b', 10);
            $this->fail('An outdated change was accepted.');
        } catch (\moodle_exception $e) {
            $this->assertSame('error:revisionconflict', $e->errorcode);
        }
        $this->assertSame($before, $this->everything());
        $this->assertSame(2, $this->add(1, 'b', 200));
        $this->assertSame(['node_00000000000a' => 10, 'node_00000000000b' => 200], $this->places());
    }

    /**
     * Whatever goes wrong, there is neither a node without a place nor a place without a node.
     */
    public function test_nothing_by_halves(): void {
        $this->preventResetByRollback();
        $this->add(0, 'a', 10);
        $before = $this->everything();
        $node = ['stableid' => 'node_00000000000b', 'type' => 'concept', 'label' => 'b'];
        foreach (['{"v":1,"pos":{"node_00000000000b":{"x":"far","y":1}}}', '[1]', 'x', '{"evil":1}'] as $wrong) {
            try {
                $this->apply(1, 'node_create', $node, $wrong);
                $this->fail("Accepted: $wrong");
            } catch (\moodle_exception $e) {
                $this->assertSame('error:invalidlayout', $e->errorcode);
            }
        }
        foreach (['vimipad_node', 'vimipad_operation', 'vimipad_layout', 'vimipad_layouthist'] as $table) {
            $this->assertTrue(fixtures\failing_database::during($table, 0, fn() => $this->add(1, 'b', 200)), $table);
            $this->assertSame($before, $this->everything(), $table);
        }
        $this->assertSame(2, $this->add(1, 'b', 200));
    }

    /**
     * The places do not get around what protects a map: locks, the submission, and rights.
     */
    public function test_what_is_protected(): void {
        global $DB;
        $this->setUser($this->users[2]);
        $locked = ['stableid' => 'node_00000000000a', 'type' => 'concept', 'label' => 'a',
            'metadatajson' => '{"locked":true,"locks":{"move":true}}'];
        $this->apply(0, 'node_create', $locked, '{"v":1,"pos":{"node_00000000000a":{"x":10,"y":0}},"size":{}}');
        $both = '{"v":1,"pos":{"node_00000000000a":{"x":99,"y":0},"node_00000000000b":{"x":200,"y":0}},"size":{}}';
        $node = ['stableid' => 'node_00000000000b', 'type' => 'concept', 'label' => 'b'];
        $this->setUser($this->users[0]);
        $this->apply(1, 'node_create', $node, $both);
        $this->assertSame(['node_00000000000a' => 10, 'node_00000000000b' => 200], $this->places());
        $this->setUser($this->users[2]);
        $this->apply(2, 'node_update', ['stableid' => 'node_00000000000b', 'label' => 'B'], $both);
        $this->assertSame(99, $this->places()['node_00000000000a']);

        $before = $this->everything();
        $DB->set_field('vimipad_workspace', 'locked', 1, ['id' => $this->workspaceid]);
        $stranger = $this->getDataGenerator()->create_user();
        foreach ([[$this->users[0], 'error:workspacelocked'], [$stranger, 'requireloginerror']] as $who) {
            $this->setUser($who[0]);
            try {
                $this->add(3, 'c', 300);
                $this->fail("Not refused: $who[1]");
            } catch (\moodle_exception $e) {
                $this->assertSame($who[1], $e->errorcode);
            }
        }
        $this->assertSame($before, $this->everything());
    }

    /**
     * Without places the operation is what it always was, and the layout of the others stays.
     */
    public function test_without_places(): void {
        $this->add(0, 'a', 10);
        $node = ['stableid' => 'node_00000000000b', 'type' => 'concept', 'label' => 'b'];
        $this->assertSame(2, $this->apply(1, 'node_create', $node, ''));
        save_layout::execute(
            $this->instance->cmid,
            $this->workspaceid,
            '{"v":1,"pos":{"node_00000000000b":{"x":50,"y":0}},"size":{}}',
            '',
            'merge'
        );
        $this->assertSame(['node_00000000000a' => 10, 'node_00000000000b' => 50], $this->places());
        $this->add(2, 'c', 300);
        $this->assertCount(3, $this->places());
    }
}
