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

/**
 * What one change and one look cost in the database: it must not depend on the size
 * of the map or on how long people have been working on it.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_vimipad\local\service\operation_service
 * @covers     \mod_vimipad\external\apply_operation
 * @covers     \mod_vimipad\external\poll_changes
 * @covers     \mod_vimipad\external\get_workspace
 */
final class query_budget_test extends \advanced_testcase {
    /**
     * Small and long-lived maps cost the same.
     */
    public function test_cost_of_a_change_and_a_look(): void {
        global $DB;
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $instance = $gen->create_module('vimipad', ['course' => $course->id]);
        $maps = $gen->get_plugin_generator('mod_vimipad');
        $cmid = (int) $instance->cmid;
        $cost = [];
        foreach ([2, 2, 300] as $size) {
            $student = $gen->create_and_enrol($course, 'student');
            $this->setUser($student);
            $nodes = array_map(
                fn(int $i): array => ['stableid' => sprintf('node_%012d', $i), 'label' => 'Concept ' . $i],
                range(1, $size)
            );
            $workspace = $maps->create_workspace($instance, (int) $student->id, $nodes);
            $maps->create_operations($workspace, $size * 2);
            $revision = (int) $DB->get_field('vimipad_workspace', 'currentrevision', ['id' => $workspace->id]);
            $change = fn(int $base, string $type, string $payload) => external\apply_operation::execute(
                $cmid,
                (int) $workspace->id,
                $base,
                $type,
                $payload
            );
            $calls = [
                'open' => fn() => external\get_workspace::execute($cmid),
                'create' => fn() => $change($revision, 'node_create', '{"type":"concept","label":"New"}'),
                'update' => fn() => $change($revision + 1, 'node_update', '{"stableid":"node_000000000001","label":"Changed"}'),
                'poll' => fn() => external\poll_changes::execute($cmid, (int) $workspace->id, $revision),
            ];
            // The caches of Moodle are filled once, so that both sizes start alike.
            external\get_workspace::execute($cmid);
            foreach ($calls as $name => $call) {
                $before = $DB->perf_get_reads() + $DB->perf_get_writes();
                $call();
                $cost[$name][] = $DB->perf_get_reads() + $DB->perf_get_writes() - $before;
            }
        }
        // The first one fills the caches of Moodle.
        foreach ($cost as $name => [, $small, $large]) {
            $this->assertSame($small, $large, $name . ': ' . json_encode($cost));
            $this->assertLessThan(40, $large, $name . ': ' . json_encode($cost));
        }
    }
}
