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
use mod_vimipad\external\apply_operation;
use mod_vimipad\external\get_constraint_status;
use mod_vimipad\external\get_operations;
use mod_vimipad\external\get_revision_state;
use mod_vimipad\external\get_workspace;
use mod_vimipad\external\get_workspace_elements;
use mod_vimipad\external\import_map;
use mod_vimipad\external\poll_changes;

/**
 * Labels are free text, types are not.
 *
 * A label is stored as it was typed and reaches everybody unchanged. Each answer goes through
 * the same check as in a real web service call: a value that Moodle would clean makes that call
 * fail, and then nobody could open the map any more.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_vimipad\external\get_workspace
 * @covers     \mod_vimipad\external\get_workspace_elements
 * @covers     \mod_vimipad\external\get_revision_state
 * @covers     \mod_vimipad\external\get_constraint_status
 * @covers     \mod_vimipad\local\operation\operation_type
 * @covers     \mod_vimipad\local\service\operation_service
 * @covers     \mod_vimipad\local\service\import_service
 * @covers     \mod_vimipad\local\service\reconstruction_service
 */
final class free_text_test extends \advanced_testcase {
    /** @var string[] What a learner may well write, and what somebody may try. */
    private const TEXTS = [
        'a<b', 'x < 5 && y > 3', '<b>bold</b>', '<script>alert(1)</script>', '&lt;', '100 % "sure"',
        "it's ∑ü 日本 🙂", '<<<', "two\nlines", ' padded ', '{{mustache}}', '0',
    ];

    /** @var \stdClass The activity. */
    private \stdClass $instance;

    /** @var \stdClass The map. */
    private \stdClass $workspace;

    /** @var int[] Who works on the map, and then who may see it. */
    private array $users;

    /**
     * An activity with an empty map.
     *
     * @param int $mode The map mode.
     * @param array $settings Further settings.
     */
    private function prepare(int $mode, array $settings = []): void {
        global $DB;
        $this->resetAfterTest();
        // A refused change is rolled back, which must not end the transaction of the test.
        $this->preventResetByRollback();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $this->instance = $gen->create_module('vimipad', $settings + ['course' => $course->id, 'collaborationmode' => $mode,
            'groupmode' => $mode === 1 ? SEPARATEGROUPS : NOGROUPS]);
        $students = [$gen->create_and_enrol($course, 'student'), $gen->create_and_enrol($course, 'student')];
        $teacher = $gen->create_and_enrol($course, 'editingteacher');
        $group = $gen->create_group(['courseid' => $course->id]);
        foreach ($students as $student) {
            groups_add_member($group, $student);
        }
        // An individual map is only for its owner and the teacher.
        $this->users = array_map(
            fn(\stdClass $user): int => (int) $user->id,
            $mode === 0 ? [$students[0], $teacher] : [...$students, $teacher]
        );
        $this->setUser($this->users[0]);
        $state = $this->ask(get_workspace::class, (int) $this->instance->cmid);
        $this->workspace = $DB->get_record('vimipad_workspace', ['id' => $state['workspaceid']], '*', MUST_EXIST);
    }

    /**
     * Call an external function the way a browser does, checks on the answer included.
     *
     * @param string $class The external function.
     * @param mixed ...$arguments Its arguments.
     * @return array The answer.
     */
    private function ask(string $class, ...$arguments): array {
        return external_api::clean_returnvalue($class::execute_returns(), $class::execute(...$arguments));
    }

    /**
     * Change the map.
     *
     * @param string $type The operation.
     * @param array $payload What it changes.
     * @return string The stable id of a new element, if there is one.
     */
    private function change(string $type, array $payload): string {
        return $this->ask(
            apply_operation::class,
            (int) $this->instance->cmid,
            (int) $this->workspace->id,
            $this->revision(),
            $type,
            json_encode($payload)
        )['stableid'];
    }

    /**
     * The revision the map is at.
     *
     * @return int
     */
    private function revision(): int {
        global $DB;
        return (int) $DB->get_field('vimipad_workspace', 'currentrevision', ['id' => $this->workspace->id]);
    }

    /**
     * What a person sees of the map, by every way there is to it.
     *
     * @param int $user The person.
     * @return array[] The ways, each with the elements by kind.
     */
    private function views(int $user): array {
        $this->setUser($user);
        [$cmid, $id] = [(int) $this->instance->cmid, (int) $this->workspace->id];
        $target = $this->workspace->userid === null || (int) $this->workspace->userid === $user
            ? 0 : (int) $this->workspace->userid;
        $views = [
            'whole' => $this->ask(get_workspace::class, $cmid, (int) $this->workspace->groupid, $target),
            'revision' => $this->ask(get_revision_state::class, $cmid, $id, $this->revision()),
            'pages' => [],
        ];
        foreach (['nodes', 'relations', 'containers'] as $kind) {
            $views['pages'][$kind] = $this->ask(get_workspace_elements::class, $cmid, $id, $kind)[$kind];
        }
        return $views;
    }

    /**
     * The three map modes.
     *
     * @return array[]
     */
    public static function mode_provider(): array {
        return ['individual' => [0], 'group' => [1], 'course' => [2]];
    }

    /**
     * Any text can be a label, in every kind of map and for everybody who may see it.
     *
     * @dataProvider mode_provider
     * @param int $mode The map mode.
     */
    public function test_labels_arrive_as_they_were_written(int $mode): void {
        $this->prepare($mode);
        $from = $this->change('node_create', ['type' => 'concept', 'label' => 'start']);
        foreach (self::TEXTS as $text) {
            $node = $this->change('node_create', ['type' => 'concept', 'label' => $text]);
            $this->change('relation_create', ['type' => 'related', 'sourceid' => $from, 'targetid' => $node, 'label' => $text]);
            $this->change('container_create', ['type' => 'group', 'label' => $text]);
        }
        foreach ($this->users as $user) {
            foreach ($this->views($user) as $way => $view) {
                $this->assertSame(['start', ...self::TEXTS], array_column($view['nodes'], 'label'), $way);
                $this->assertSame(self::TEXTS, array_column($view['relations'], 'label'), $way);
                $this->assertSame(self::TEXTS, array_column($view['containers'], 'label'), $way);
            }
            [$cmid, $id] = [(int) $this->instance->cmid, (int) $this->workspace->id];
            $log = $this->ask(get_operations::class, $cmid, $id, $this->revision())['operations'];
            $news = $this->ask(poll_changes::class, $cmid, $id, 0)['operations'];
            foreach ([$log, $news] as $operations) {
                $labels = array_map(fn(array $one) => json_decode($one['payloadjson'], true)['label'] ?? null, $operations);
                $this->assertEmpty(array_diff(self::TEXTS, $labels));
            }
        }

        // Changing works the same way, for whoever may change it.
        $this->setUser($this->users[$mode === 0 ? 0 : 1]);
        $elements = $this->views($this->users[0])['whole'];
        $this->change('node_update', ['stableid' => $elements['nodes'][1]['stableid'], 'label' => 'b>a']);
        $this->change('relation_update', ['stableid' => $elements['relations'][0]['stableid'], 'label' => '<=']);
        $this->change('container_update', ['stableid' => $elements['containers'][0]['stableid'], 'label' => '<i>']);
        $now = $this->views($this->users[0])['whole'];
        $this->assertSame(
            ['b>a', '<=', '<i>'],
            [$now['nodes'][1]['label'], $now['relations'][0]['label'], $now['containers'][0]['label']]
        );
    }

    /**
     * A type that is no identifier is refused, and nothing has changed then.
     */
    public function test_types_are_identifiers(): void {
        global $DB;
        $this->prepare(2);
        $node = $this->change('node_create', ['type' => 'concept', 'label' => 'A']);
        $relation = $this->change('relation_create', ['type' => 'related', 'sourceid' => $node, 'targetid' => $node]);
        $container = $this->change('container_create', ['type' => 'group']);
        $tables = ['vimipad_node', 'vimipad_relation', 'vimipad_container', 'vimipad_operation', 'vimipad_workspace'];
        $state = fn(): string => json_encode(array_map(fn(string $table): array => $DB->get_records($table), $tables));
        $before = $state();
        foreach (['is a', '<b>', 'a<b', 'x"y', 'ü', "a\n", str_repeat('x', 65)] as $type) {
            $attempts = [
                ['node_create', ['type' => $type]],
                ['node_update', ['stableid' => $node, 'type' => $type, 'label' => 'B']],
                ['relation_create', ['type' => $type, 'sourceid' => $node, 'targetid' => $node]],
                ['relation_update', ['stableid' => $relation, 'type' => $type, 'label' => 'B']],
                ['container_create', ['type' => $type]],
                ['container_update', ['stableid' => $container, 'type' => $type, 'label' => 'B']],
            ];
            foreach ($attempts as [$operation, $payload]) {
                try {
                    $this->change($operation, $payload);
                    $this->fail("$operation took the type $type");
                } catch (\invalid_parameter_exception $refused) {
                    $this->assertSame($before, $state(), $operation);
                }
            }
        }
        // Every type a diagram form has is one.
        foreach (local\form\registry::known_profiles() as $profile) {
            foreach (local\form\registry::for_profile($profile)->to_array()['relationtypes'] ?? [] as $type) {
                $this->change('relation_update', ['stableid' => $relation, 'type' => $type]);
                $this->assertSame($type, $DB->get_field('vimipad_relation', 'type', ['stableid' => $relation]));
            }
        }
        $this->change('node_update', ['stableid' => $node, 'type' => str_repeat('x', 64)]);
        $this->views($this->users[2]);
    }

    /**
     * What Moodle takes for no text is refused on every way into a map. Where it is in one from
     * before, the map can be read without it.
     */
    public function test_characters_that_are_no_text(): void {
        global $DB;
        $this->prepare(2);
        $node = $this->change('node_create', ['type' => 'concept', 'label' => 'A', 'content' => 'B']);
        $relation = $this->change('relation_create', ['type' => 'related', 'sourceid' => $node, 'targetid' => $node]);
        $container = $this->change('container_create', ['type' => 'group', 'label' => 'C']);
        $revision = $this->revision();
        foreach (["\0", "\u{FFFE}", "\u{FFFF}"] as $character) {
            $text = 'a' . $character . 'b';
            $attempts = [
                ['node_create', ['type' => 'concept', 'label' => $text]],
                ['node_update', ['stableid' => $node, 'label' => $text]],
                ['node_update', ['stableid' => $node, 'content' => $text]],
                ['relation_update', ['stableid' => $relation, 'label' => $text]],
                ['container_update', ['stableid' => $container, 'label' => $text]],
                ['container_update', ['stableid' => $container, 'metadatajson' => $text]],
            ];
            foreach ($attempts as [$operation, $payload]) {
                try {
                    $this->change($operation, $payload);
                    $this->fail("$operation took " . json_encode($payload));
                } catch (\invalid_parameter_exception $refused) {
                    $this->assertSame($revision, $this->revision());
                }
            }
            $document = ['generator' => 'mod_vimipad', 'formatversion' => 1, 'data' => [
                'nodes' => [['stableid' => 'n', 'label' => 'Good'], ['stableid' => 'm', 'label' => $text]],
            ]];
            try {
                $this->ask(
                    external\import_map::class,
                    (int) $this->instance->cmid,
                    (int) $this->workspace->id,
                    json_encode($document)
                );
                $this->fail('The import took ' . json_encode($text));
            } catch (\invalid_parameter_exception $refused) {
                $this->assertSame($revision, $this->revision());
            }
        }

        $DB->set_field('vimipad_node', 'label', "a\u{FFFF}<b", ['stableid' => $node]);
        $DB->set_field('vimipad_container', 'label', "a\u{FFFE}", ['stableid' => $container]);
        foreach ($this->users as $user) {
            $views = $this->views($user);
            foreach (['whole', 'pages'] as $way) {
                $this->assertSame('a<b', $views[$way]['nodes'][0]['label']);
                $this->assertSame('a', $views[$way]['containers'][0]['label']);
            }
        }
    }

    /**
     * A document with references that cannot be any is refused as such, not with an error of PHP.
     */
    public function test_references_in_an_import(): void {
        $this->prepare(2);
        $good = [
            'nodes' => [['stableid' => 'n'], ['stableid' => 'm']],
            'relations' => [['stableid' => 'r', 'sourceid' => 'n', 'targetid' => 'm']],
            'containers' => [['stableid' => 'c']],
            'memberships' => [['containerstableid' => 'c', 'itemtype' => 'node', 'itemstableid' => 'n', 'role' => 'member']],
        ];
        $import = fn(array $data): array => $this->ask(
            external\import_map::class,
            (int) $this->instance->cmid,
            (int) $this->workspace->id,
            json_encode(['generator' => 'mod_vimipad', 'formatversion' => 1, 'data' => $data])
        );
        $places = [
            'relations' => ['sourceid', 'targetid'], 'memberships' => ['containerstableid', 'itemstableid', 'itemtype'],
        ];
        foreach ($places as $kind => $names) {
            foreach ($names as $name) {
                foreach ([['n'], ['a' => 1], 1.5, true] as $value) {
                    $bad = $good;
                    $bad[$kind][0][$name] = $value;
                    try {
                        $import($bad);
                        $this->fail("Took $name " . json_encode($value));
                    } catch (\moodle_exception $refused) {
                        $this->assertSame('error:importformat', $refused->errorcode, $name);
                    }
                }
            }
        }
        $bad = $good;
        $bad['memberships'][0]['role'] = str_repeat('x', 65);
        try {
            $import($bad);
            $this->fail('Took a role that is too long');
        } catch (\invalid_parameter_exception $refused) {
            $this->assertSame(0, $this->revision());
        }
        $bad['memberships'][0]['role'] = str_repeat('x', 64);
        $this->assertSame(1, $import($bad)['memberships']);
    }

    /**
     * What an older version stored can still be read, edited, deleted and brought back.
     */
    public function test_maps_with_unusual_types_from_before(): void {
        global $DB;
        $this->prepare(2, ['allowedrelationtypes' => 'causes']);
        $node = $this->change('node_create', ['type' => 'concept', 'label' => 'A']);
        $relation = $this->change('relation_create', ['type' => 'related', 'sourceid' => $node, 'targetid' => $node]);
        $container = $this->change('container_create', ['type' => 'group']);
        foreach (['node' => $node, 'relation' => $relation, 'container' => $container] as $kind => $id) {
            $DB->set_field("vimipad_$kind", 'type', 'is a <b>', ['stableid' => $id]);
        }
        foreach ($this->users as $user) {
            $views = $this->views($user);
            foreach (['nodes', 'relations', 'containers'] as $kind) {
                $this->assertSame('is a <b>', $views['whole'][$kind][0]['type']);
                $this->assertSame('is a <b>', $views['pages'][$kind][0]['type']);
            }
        }
        $status = $this->ask(get_constraint_status::class, (int) $this->instance->cmid, (int) $this->workspace->id);
        $this->assertFalse($status['satisfied']);
        $this->assertSame(['is a <b>'], $status['typeviolations']);
        $this->assertStringContainsString('is a <b>', $status['messages'][0]);

        $this->change('node_update', ['stableid' => $node, 'label' => 'B', 'type' => 'is a <b>']);
        $this->change('container_update', ['stableid' => $container, 'label' => 'Box']);
        $this->change('relation_delete', ['stableid' => $relation]);
        $this->change('relation_create', [
            'stableid' => $relation, 'type' => 'is a <b>', 'sourceid' => $node, 'targetid' => $node, 'label' => 'again',
        ]);
        $whole = $this->views($this->users[1])['whole'];
        $this->assertSame(
            ['B', 'again', 'Box'],
            [$whole['nodes'][0]['label'], $whole['relations'][0]['label'], $whole['containers'][0]['label']]
        );
        $this->change('relation_update', ['stableid' => $relation, 'type' => 'causes']);
        $this->expectException(\invalid_parameter_exception::class);
        $this->change('relation_update', ['stableid' => $relation, 'type' => 'is a <b>']);
    }

    /**
     * An export brings the same texts to another map, as JSON and as XML.
     */
    public function test_import(): void {
        global $DB;
        $this->prepare(2);
        $texts = array_values(array_diff(self::TEXTS, ["two\nlines"]));
        foreach ($texts as $text) {
            $node = $this->change('node_create', ['type' => 'concept', 'label' => $text]);
            $this->change('relation_create', ['type' => 'related', 'sourceid' => $node, 'targetid' => $node, 'label' => $text]);
        }
        $this->change('container_create', ['type' => 'group', 'label' => 'a<b']);
        $exporter = new local\service\export_service();
        $workspace = $DB->get_record('vimipad_workspace', ['id' => $this->workspace->id]);
        $documents = [
            $exporter->export_json($this->instance, $workspace, 'conceptmap'),
            $exporter->export_xml($this->instance, $workspace, 'conceptmap'),
        ];
        $import = fn(string $document): array => $this->ask(
            import_map::class,
            (int) $this->instance->cmid,
            (int) $this->workspace->id,
            $document,
            'replace'
        );
        foreach ($documents as $document) {
            $sink = $this->redirectEvents();
            $import($document);
            $events = array_values($sink->get_events());
            $sink->close();
            // The log has one entry for it, without any of the texts.
            $this->assertCount(1, $events);
            $this->assertInstanceOf(event\map_updated::class, $events[0]);
            $this->assertEquals($this->workspace->id, $events[0]->objectid);
            $this->assertSame(['operationtype' => 'import', 'revision' => $this->revision()], $events[0]->other);
            $whole = $this->views($this->users[1])['whole'];
            $this->assertSame($texts, array_column($whole['nodes'], 'label'));
            $this->assertSame($texts, array_column($whole['relations'], 'label'));
            $this->assertSame(['a<b'], array_column($whole['containers'], 'label'));
        }

        // With a type that no export has, the map stays as it is.
        $before = [$this->revision(), $this->views($this->users[1])];
        foreach ([['"concept"', '"is a"'], ['"concept"', '["x"]'], ['"related"', '"<b>"'], ['"group"', '""']] as [$from, $to]) {
            $broken = str_replace('"type": ' . $from, '"type": ' . $to, $documents[0], $count);
            $broken = $count ? $broken : str_replace('"type":' . $from, '"type":' . $to, $documents[0], $count);
            $this->assertGreaterThan(0, $count);
            $sink = $this->redirectEvents();
            try {
                $import($broken);
                $this->fail("The import took the type $to.");
            } catch (\moodle_exception $refused) {
                $this->assertSame([], $sink->get_events());
                $sink->close();
                $this->assertSame('error:importformat', $refused->errorcode);
                $this->assertSame($before, [$this->revision(), $this->views($this->users[1])]);
            }
        }
    }
}
