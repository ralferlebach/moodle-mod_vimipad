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

use mod_vimipad\api\submissions;
use mod_vimipad\local\consensus_notifier;

/**
 * Who hears about a submission, who took part in it, and what the log says.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_vimipad\local\consensus_notifier
 * @covers     \mod_vimipad\api\submissions
 * @covers     \mod_vimipad\event\snapshot_submitted
 * @covers     \mod_vimipad\event\snapshot_graded
 * @covers     \mod_vimipad\event\map_updated
 * @covers     \mod_vimipad\event\course_module_viewed
 */
final class submission_trail_test extends \advanced_testcase {
    /**
     * Everybody in the group but the one who acted gets a message, without markup.
     */
    public function test_consensus_messages(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $instance = $gen->create_module('vimipad', ['course' => $course->id, 'name' => 'Water <b>cycle</b>']);
        $cm = get_coursemodule_from_instance('vimipad', $instance->id, 0, false, MUST_EXIST);
        $users = [];
        for ($i = 0; $i < 3; $i++) {
            $users[] = (int) $gen->create_and_enrol($course, 'student', ['firstname' => 'Ann', 'lastname' => 'O\'Hara ' . $i])->id;
        }
        foreach (['started', 'cancelled', 'submitted'] as $event) {
            $sink = $this->redirectMessages();
            consensus_notifier::notify($cm, $instance, $event, $users[0], $users);
            $messages = $sink->get_messages();
            $sink->close();
            $this->assertEqualsCanonicalizing([$users[1], $users[2]], array_map('intval', array_column($messages, 'useridto')));
            $this->assertEquals($users[0], $messages[0]->useridfrom);
            $this->assertStringContainsString('id=' . $cm->id, $messages[0]->contexturl);
            $this->assertStringNotContainsString('[[', $messages[0]->subject . $messages[0]->fullmessage);
            $this->assertStringNotContainsString('<b>', $messages[0]->fullmessagehtml);
        }
        // Somebody who has been deleted meanwhile is no reason to fail.
        $sink = $this->redirectMessages();
        consensus_notifier::notify($cm, $instance, 'started', 987654, [$users[1]]);
        $this->assertCount(1, $sink->get_messages());
    }

    /**
     * Contributors come from the log of operations; a map without one names its authors.
     */
    public function test_contributors(): void {
        global $DB;
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $instance = $gen->create_module('vimipad', ['course' => $course->id]);
        $maps = $gen->get_plugin_generator('mod_vimipad');
        [$author, $editor] = [$gen->create_and_enrol($course), $gen->create_and_enrol($course)];
        $workspace = $maps->create_workspace($instance, (int) $author->id, [['stableid' => 'node_aaaaaaaaaaa1', 'label' => 'A']]);
        $snapshot = $maps->create_snapshot($workspace);

        $this->assertSame([], submissions::contributors((int) $snapshot->id + 1000));
        $this->assertSame([(int) $author->id], submissions::contributors((int) $snapshot->id));
        foreach ([$editor, $author, $editor] as $i => $user) {
            $DB->insert_record('vimipad_operation', (object) [
                'workspaceid' => $workspace->id, 'revision' => $i + 1, 'operationtype' => 'node_update',
                'payloadjson' => '{}', 'userid' => $user->id, 'timecreated' => time(),
            ]);
        }
        $this->assertSame([(int) $author->id, (int) $editor->id], submissions::contributors((int) $snapshot->id));
    }

    /**
     * Every event can be shown in the log and names its activity.
     */
    public function test_events_in_the_log(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $instance = $this->getDataGenerator()->create_module('vimipad', ['course' => $course->id]);
        $context = \context_module::instance($instance->cmid);
        foreach (['snapshot_submitted', 'snapshot_graded', 'map_updated', 'course_module_viewed'] as $name) {
            $class = '\\mod_vimipad\\event\\' . $name;
            $event = $class::create(['objectid' => (int) $instance->id, 'context' => $context]);
            $this->assertStringNotContainsString('[[', $event->get_name());
            $this->assertStringContainsString("'" . $instance->cmid . "'", $event->get_description());
            $this->assertSame((string) $instance->cmid, $event->get_url()->param('id'));
            $this->assertArrayHasKey('db', $class::get_objectid_mapping());
        }
        // The same for the events about single steps, all of them.
        $steps = \core_component::get_component_classes_in_namespace('mod_vimipad', 'event');
        $steps = array_filter(
            array_keys($steps),
            static fn(string $one): bool => is_subclass_of($one, local\activity_event::class)
        );
        $this->assertCount(11, $steps);
        foreach ($steps as $class) {
            $event = $class::create([
                'objectid' => (int) $instance->id, 'context' => $context, 'other' => ['count' => 3, 'format' => 'json'],
            ]);
            $event->trigger();
            $this->assertStringNotContainsString('[[', $event->get_name());
            $this->assertStringContainsString("'" . $instance->cmid . "'", $event->get_description());
            $this->assertSame((string) $instance->cmid, $event->get_url()->param('id'));
            $this->assertSame($event->objecttable, $class::get_objectid_mapping()['db']);
            $this->assertFalse($class::get_other_mapping());
        }
        $this->assertDebuggingNotCalled();
    }
}
