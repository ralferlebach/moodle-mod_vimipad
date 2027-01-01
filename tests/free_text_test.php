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
        global $DB;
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
        $elements = $this->views($this->users[0])['whole'];
        $editor = $this->users[$mode === 0 ? 0 : 1];
        $this->setUser($editor);
        $this->change('node_update', ['stableid' => $elements['nodes'][1]['stableid'], 'label' => 'b>a']);
        $this->change('relation_update', ['stableid' => $elements['relations'][0]['stableid'], 'label' => '<=']);
        $this->change('container_update', ['stableid' => $elements['containers'][0]['stableid'], 'label' => '<i>']);
        // It is logged as the change of this person, not of whoever made the element.
        $this->assertSame(
            array_fill(0, 3, (string) $editor),
            array_column($DB->get_records('vimipad_operation', [], 'revision DESC', 'id, userid', 0, 3), 'userid')
        );
        $this->assertSame((string) $editor, $DB->get_field('vimipad_node', 'modifiedby', ['label' => 'b>a']));
        $this->assertSame((string) $this->users[0], $DB->get_field('vimipad_node', 'createdby', ['label' => 'b>a']));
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
     * The conditions of an activity can be checked for a map from before whose types or labels contain
     * characters that are no text, and are judged by what people see.
     */
    public function test_conditions_for_characters_that_are_no_text(): void {
        global $DB;
        $this->prepare(2, ['allowedrelationtypes' => 'causes', 'requiredconcepts' => 'Water', 'forbiddenconcepts' => 'Fire']);
        $water = $this->change('node_create', ['type' => 'concept', 'label' => 'Water']);
        $other = $this->change('node_create', ['type' => 'concept', 'label' => 'Ice']);
        $relation = $this->change('relation_create', ['type' => 'causes', 'sourceid' => $water, 'targetid' => $other]);
        $status = function (): array {
            $all = [];
            foreach ($this->users as $user) {
                $this->setUser($user);
                $all[] = $this->ask(get_constraint_status::class, (int) $this->instance->cmid, (int) $this->workspace->id);
            }
            $this->assertCount(1, array_unique($all, SORT_REGULAR));
            $this->setUser($this->users[0]);
            return $all[0];
        };
        $this->assertTrue($status()['satisfied']);

        // They are not seen, so a type or label with them is the same one.
        $DB->set_field('vimipad_relation', 'type', "cau\u{FFFF}ses", ['stableid' => $relation]);
        $DB->set_field('vimipad_node', 'label', "Wat\u{FFFE}er", ['stableid' => $water]);
        $this->assertTrue($status()['satisfied']);

        // One that is not allowed is named, and so is what is forbidden.
        $DB->set_field('vimipad_relation', 'type', "is\u{FFFF} a <b>", ['stableid' => $relation]);
        $DB->set_field('vimipad_node', 'label', "Fi\u{FFFF}re", ['stableid' => $other]);
        $stored = [$DB->get_records('vimipad_relation'), $DB->get_records('vimipad_node'), $this->revision()];
        $found = $status();
        $this->assertFalse($found['satisfied']);
        $this->assertSame([['is a <b>'], ['fire'], []], [
            $found['typeviolations'], $found['forbiddenpresent'], $found['requiredmissing'],
        ]);
        $this->assertStringContainsString('is a <b>', implode(' ', $found['messages']));
        $this->assertEquals($stored, [$DB->get_records('vimipad_relation'), $DB->get_records('vimipad_node'), $this->revision()]);

        // Work goes on, and puts it right.
        $this->change('relation_update', ['stableid' => $relation, 'type' => 'causes']);
        $this->change('node_update', ['stableid' => $other, 'label' => 'Ice']);
        $this->assertTrue($status()['satisfied']);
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

    /**
     * What somebody has who had the map open while it changed: all the news, put together.
     *
     * @param int $user The person.
     * @return array[] The elements by kind, each by its id.
     */
    private function followed(int $user): array {
        $this->setUser($user);
        $news = $this->ask(poll_changes::class, (int) $this->instance->cmid, (int) $this->workspace->id, 0);
        $elements = ['node' => [], 'relation' => [], 'container' => []];
        foreach ($news['operations'] as $operation) {
            [$kind, $action] = explode('_', $operation['operationtype']);
            $payload = json_decode($operation['payloadjson'], true);
            if ($action === 'delete') {
                unset($elements[$kind][$payload['stableid']]);
            } else {
                $elements[$kind][$payload['stableid']] = $payload + ($elements[$kind][$payload['stableid']] ?? []);
            }
        }
        return $elements;
    }

    /**
     * An element has one id, whoever asks and by whatever way: the answer to the person who made
     * it, the news for the other one, the map and its history.
     */
    public function test_everybody_has_the_same_ids(): void {
        $this->prepare(1);
        $ends = [];
        foreach (['A', 'B'] as $label) {
            $ends[] = $this->change('node_create', ['type' => 'concept', 'label' => $label]);
        }
        $kinds = [
            'node' => ['node', ['type' => 'concept', 'label' => 'x']],
            'relation' => ['rel', ['type' => 'link', 'sourceid' => $ends[0], 'targetid' => $ends[1], 'direction' => '2']],
            'container' => ['cont', ['type' => 'group', 'label' => 'x']],
        ];
        foreach ($kinds as $kind => [$prefix, $payload]) {
            $made = $kind === 'node' ? $ends : [];
            $ways = ['none' => [], 'empty' => ['stableid' => ''],
                'own' => ['stableid' => $prefix . '_0123456789ab']];
            foreach (array_values($ways) as $number => $id) {
                // Both work on the map in turn, each on what the other one has made.
                $this->setUser($this->users[$number % 2]);
                $made[] = $this->change("{$kind}_create", $id + $payload);
                $this->setUser($this->users[($number + 1) % 2]);
                $this->change("{$kind}_update", ['stableid' => end($made), 'label' => "changed $number"]);
            }
            $this->assertSame($prefix . '_0123456789ab', end($made));
            $this->change("{$kind}_delete", ['stableid' => array_pop($made)]);
            // Undoing the deletion brings back the same element.
            $this->change("{$kind}_create", $ways['own'] + $payload);
            $made[] = $ways['own']['stableid'];
            foreach ($this->users as $user) {
                foreach ($this->views($user) as $way => $view) {
                    $this->assertEqualsCanonicalizing($made, array_column($view["{$kind}s"], 'stableid'), "$kind, $way");
                }
                $followed = $this->followed($user)[$kind];
                $this->assertEqualsCanonicalizing($made, array_map('strval', array_keys($followed)), $kind);
                if ($kind === 'relation') {
                    $this->assertSame([2], array_values(array_unique(array_column($followed, 'direction'))));
                }
            }
        }
    }

    /**
     * An id that only looks like one is refused, and nothing has changed then.
     */
    public function test_ids_are_taken_literally(): void {
        global $DB;
        $this->prepare(2);
        $ids = ['node' => 'node_0123456789ab', 'relation' => 'rel_0123456789ab', 'container' => 'cont_0123456789ab'];
        $base = [
            'node' => ['type' => 'concept', 'label' => 'x'],
            'relation' => ['type' => 'link', 'sourceid' => $ids['node'], 'targetid' => $ids['node']],
            'container' => ['type' => 'group', 'label' => 'x'],
        ];
        foreach ($ids as $kind => $id) {
            $this->change("{$kind}_create", ['stableid' => $id] + $base[$kind]);
        }
        $member = ['containerstableid' => $ids['container'], 'itemtype' => 'node', 'itemstableid' => $ids['node']];
        $attempts = [
            ['relation_retarget', ['stableid' => $ids['relation'], 'newsource' => '']],
            ['relation_retarget', ['stableid' => $ids['relation'], 'newtarget' => null]],
        ];
        foreach ($ids as $kind => $id) {
            foreach (["$id\n", "$id ", strtoupper($id), 'ü' . $id, '0', $id . 'c', substr($id, 0, -1)] as $other) {
                $attempts[] = ["{$kind}_create", ['stableid' => $other] + $base[$kind]];
                $attempts[] = ["{$kind}_update", ['stableid' => $other, 'label' => 'y']];
                $attempts[] = ["{$kind}_delete", ['stableid' => $other]];
                if ($kind === 'node') {
                    $attempts[] = ['relation_create', ['sourceid' => $other] + $base['relation']];
                    $attempts[] = ['relation_retarget', ['stableid' => $ids['relation'], 'newtarget' => $other]];
                    $attempts[] = ['membership_add', ['itemstableid' => $other] + $member];
                }
                if ($kind === 'container') {
                    $attempts[] = ['membership_add', ['containerstableid' => $other] + $member];
                }
            }
            $attempts[] = ["{$kind}_create", ['stableid' => $id] + $base[$kind]];
        }
        $tables = ['vimipad_node', 'vimipad_relation', 'vimipad_container', 'vimipad_membership', 'vimipad_operation',
            'vimipad_workspace'];
        $state = fn(): string => json_encode(array_map(fn(string $table): array => $DB->get_records($table), $tables));
        $before = $state();
        foreach ($attempts as [$operation, $payload]) {
            try {
                $this->change($operation, $payload);
                $this->fail("$operation took " . json_encode($payload));
            } catch (\moodle_exception $refused) {
                $this->assertSame($before, $state(), $operation . json_encode($payload));
            }
        }
        // The map goes on from there.
        $this->change('node_update', ['stableid' => $ids['node'], 'label' => 'y']);
        $this->assertSame('y', $this->views($this->users[1])['whole']['nodes'][0]['label']);
    }

    /**
     * A map from before, or from a file changed by hand, can be opened, followed and replayed
     * whatever its ids are. What has no usable id cannot be drawn and is left out of the history.
     */
    public function test_older_ids_do_not_block_a_map(): void {
        global $DB;
        $this->prepare(2);
        $node = $this->change('node_create', ['type' => 'concept', 'label' => 'A']);
        $log = $DB->get_record('vimipad_operation', []);
        $relation = $this->change('relation_create', ['type' => 'link', 'sourceid' => $node, 'targetid' => $node]);
        foreach (['', null, "bad id\n", 5] as $id) {
            $DB->set_field('vimipad_workspace', 'currentrevision', $revision = $this->revision() + 1);
            $DB->insert_record('vimipad_operation', (object) array_merge((array) $log, [
                'revision' => $revision, 'payloadjson' => json_encode(['type' => 'concept', 'stableid' => $id]),
            ]));
        }
        $DB->set_field('vimipad_node', 'stableid', "$node\u{FFFE}", ['stableid' => $node]);
        $DB->set_field('vimipad_relation', 'sourceid', "$node ", ['stableid' => $relation]);
        foreach ($this->users as $user) {
            $views = $this->views($user);
            foreach ($views as $way => $view) {
                $this->assertSame([$node], array_column($view['nodes'], 'stableid'), $way);
            }
            $this->assertCount(6, $this->ask(
                poll_changes::class,
                (int) $this->instance->cmid,
                (int) $this->workspace->id,
                0
            )['operations']);
        }
    }
}
