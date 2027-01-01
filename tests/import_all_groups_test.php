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

use mod_vimipad\external\import_map_all_groups;
use mod_vimipad\local\service\export_service;
use mod_vimipad\local\service\import_service;
use mod_vimipad\local\service\operation_service;
use mod_vimipad\local\service\snapshot_service;
use mod_vimipad\local\service\workspace_service;
use stdClass;

/**
 * Tests for importing one map into every group of an activity.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_vimipad\external\import_map_all_groups
 * @covers     \mod_vimipad\local\service\import_service
 */
final class import_all_groups_test extends \advanced_testcase {
    /** @var stdClass The course. */
    private stdClass $course;

    /** @var stdClass The activity instance. */
    private stdClass $instance;

    /** @var stdClass[] The groups A, B and C. */
    private array $groups = [];

    /**
     * Create an activity with three groups; A and B have a map, C has none yet.
     */
    private function prepare(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course();
        foreach (['A', 'B', 'C'] as $name) {
            $this->groups[$name] = $gen->create_group(['courseid' => $this->course->id, 'name' => 'Group ' . $name]);
        }
        $this->instance = $gen->create_module('vimipad', [
            'course' => $this->course->id,
            'collaborationmode' => workspace_service::MODE_GROUP,
            'groupmode' => SEPARATEGROUPS,
        ]);
        foreach (['A', 'B'] as $name) {
            $workspace = (new workspace_service())
                ->get_or_create_for_group($this->instance, (int) $this->groups[$name]->id);
            $this->fill($workspace, 'Old ' . $name);
        }
    }

    /**
     * Put two connected nodes in a container on a map.
     *
     * @param stdClass $workspace The workspace.
     * @param string $label The label of the first node.
     */
    private function fill(stdClass $workspace, string $label): void {
        $service = new operation_service();
        $wsid = (int) $workspace->id;
        $first = $service->apply($wsid, 0, 'node_create', ['type' => 'concept', 'label' => $label], 2);
        $second = $service->apply($wsid, 1, 'node_create', ['type' => 'concept', 'label' => 'Second'], 2);
        $service->apply($wsid, 2, 'relation_create', [
            'sourceid' => $first['stableid'], 'targetid' => $second['stableid'], 'type' => 'link', 'direction' => 1,
        ], 2);
        $service->apply($wsid, 3, 'container_create', [
            'type' => 'group', 'label' => 'Box', 'geometryjson' => '{"x":0,"y":0,"w":400,"h":300}',
        ], 2);
        (new local\service\layout_service())->save($wsid, 'conceptmap', json_encode([
            'v' => 1,
            'pos' => [$first['stableid'] => ['x' => 100, 'y' => 100], $second['stableid'] => ['x' => 900, 'y' => 700]],
            'size' => [$first['stableid'] => ['w' => 240, 'h' => 120]],
        ]), '', 2, 'replace');
    }

    /**
     * Build an export document from a map in a separate activity.
     *
     * @param string $format 'json' or 'xml'.
     * @return string The document.
     */
    private function template(string $format = 'json'): string {
        $source = $this->getDataGenerator()->create_module('vimipad', ['course' => $this->course->id]);
        $workspace = $this->getDataGenerator()->get_plugin_generator('mod_vimipad')->create_workspace($source, 2);
        $this->fill($workspace, 'Template');
        global $DB;
        $workspace = $DB->get_record('vimipad_workspace', ['id' => $workspace->id]);
        $exporter = new export_service();
        return $format === 'xml'
            ? $exporter->export_xml($source, $workspace, 'conceptmap')
            : $exporter->export_json($source, $workspace, 'conceptmap');
    }

    /**
     * The ids of groups.
     *
     * @param string ...$names The groups.
     * @return int[]
     */
    private function group_ids(string ...$names): array {
        return array_map(fn(string $name): int => (int) $this->groups[$name]->id, $names);
    }

    /**
     * The current map of a group.
     *
     * @param string $name The group.
     * @return array|null The normalised map, or null if the group has none.
     */
    private function map(string $name): ?array {
        $workspace = (new workspace_service())->find_for_group($this->instance, (int) $this->groups[$name]->id);
        return $workspace === null ? null : (new snapshot_service())->build_normalized($workspace, 'conceptmap');
    }

    /**
     * The sorted node labels of a group's map.
     *
     * @param string $name The group.
     * @return string[]|null
     */
    private function labels(string $name): ?array {
        $map = $this->map($name);
        if ($map === null) {
            return null;
        }
        $labels = array_column($map['nodes'], 'label');
        sort($labels);
        return $labels;
    }

    /**
     * Appending adds the template to every group and creates the missing map.
     */
    public function test_append_reaches_every_group(): void {
        $this->prepare();
        $result = import_map_all_groups::execute((int) $this->instance->cmid, $this->template());
        $result = \core_external\external_api::clean_returnvalue(import_map_all_groups::execute_returns(), $result);
        $this->assertEquals([
            'groups' => 3, 'workspaces' => 3, 'nodes' => 6, 'relations' => 3, 'containers' => 3, 'memberships' => 3,
        ], $result);
        $this->assertSame(['Old A', 'Second', 'Second', 'Template'], $this->labels('A'));
        $this->assertSame(['Old B', 'Second', 'Second', 'Template'], $this->labels('B'));
        $this->assertSame(['Second', 'Template'], $this->labels('C'));
    }

    /**
     * The document formats of the single import.
     *
     * @return array[]
     */
    public static function format_provider(): array {
        return ['JSON' => ['json'], 'XML' => ['xml']];
    }

    /**
     * Replacing removes everything the groups had, layout included.
     *
     * @dataProvider format_provider
     * @param string $format The document format.
     */
    public function test_replace_leaves_nothing_behind(string $format): void {
        global $DB;
        $this->prepare();
        $workspaceids = [];
        foreach (['A', 'B'] as $name) {
            $workspace = (new workspace_service())->find_for_group($this->instance, (int) $this->groups[$name]->id);
            $workspaceids[$name] = (int) $workspace->id;
        }
        import_map_all_groups::execute((int) $this->instance->cmid, $this->template($format), 'replace');
        foreach (['A', 'B', 'C'] as $name) {
            $map = $this->map($name);
            $this->assertSame(['Second', 'Template'], $this->labels($name));
            $this->assertCount(1, $map['relations']);
            $this->assertCount(1, $map['containers']);
            $this->assertCount(1, $map['memberships']);
            // Exactly the two new nodes have a position, and the size came along.
            $this->assertEqualsCanonicalizing(array_column($map['nodes'], 'stableid'), array_keys($map['layout']['pos']));
            $this->assertEquals([['w' => 240, 'h' => 120]], array_values($map['layout']['size']));
        }
        // Existing maps are reused, not doubled.
        $this->assertSame(3, $DB->count_records('vimipad_workspace', ['vimipadid' => $this->instance->id]));
        $workspace = (new workspace_service())->find_for_group($this->instance, (int) $this->groups['A']->id);
        $this->assertSame($workspaceids['A'], (int) $workspace->id);
    }

    /**
     * A grouping limits the targets.
     */
    public function test_grouping_is_respected(): void {
        global $DB;
        $this->prepare();
        $gen = $this->getDataGenerator();
        $grouping = $gen->create_grouping(['courseid' => $this->course->id]);
        $gen->create_grouping_group(['groupingid' => $grouping->id, 'groupid' => $this->groups['A']->id]);
        $DB->set_field('course_modules', 'groupingid', $grouping->id, ['id' => $this->instance->cmid]);
        rebuild_course_cache($this->course->id, true);
        $result = import_map_all_groups::execute((int) $this->instance->cmid, $this->template(), 'replace');
        $this->assertSame(1, $result['groups']);
        $this->assertSame(['Second', 'Template'], $this->labels('A'));
        $this->assertSame(['Old B', 'Second'], $this->labels('B'));
        $this->assertNull($this->labels('C'));
    }

    /**
     * A document that cannot be read changes no group and creates no map.
     */
    public function test_malformed_input_changes_nothing(): void {
        $this->prepare();
        foreach (['not json', '{"generator":"other"}', '<vimipad', '<other/>'] as $document) {
            try {
                import_map_all_groups::execute((int) $this->instance->cmid, $document, 'replace');
                $this->fail('Accepted: ' . $document);
            } catch (\moodle_exception $e) {
                $this->assertSame('error:importformat', $e->errorcode);
            }
        }
        $this->assertSame(['Old A', 'Second'], $this->labels('A'));
        $this->assertNull($this->map('C'));
    }

    /**
     * A failure in the last group undoes the groups before it.
     */
    public function test_a_failure_in_one_group_undoes_all(): void {
        global $DB;
        // The test must see a real rollback, not one inside the test's own transaction.
        $this->preventResetByRollback();
        $this->prepare();
        $service = new workspace_service();
        $a = $service->find_for_group($this->instance, (int) $this->groups['A']->id);
        $b = $service->find_for_group($this->instance, (int) $this->groups['B']->id);
        $this->assertLessThan((int) $b->id, (int) $a->id);
        // Locked behind the back of the check, as a submission meanwhile would.
        $DB->set_field('vimipad_workspace', 'locked', 1, ['id' => $b->id]);
        try {
            (new import_service())
                ->import_into_groups($this->template(), $this->instance, $this->group_ids('B', 'A'), 2, 'replace');
            $this->fail('The import must not succeed.');
        } catch (\moodle_exception $e) {
            $this->assertSame('error:workspacelocked', $e->errorcode);
        }
        $this->assertSame(['Old A', 'Second'], $this->labels('A'));
        $this->assertSame(['Old B', 'Second'], $this->labels('B'));
        // The write locks were given back: the next import works.
        $DB->set_field('vimipad_workspace', 'locked', 0, ['id' => $b->id]);
        (new import_service())->import_into_groups($this->template(), $this->instance, $this->group_ids('B', 'A'), 2, 'replace');
        $this->assertSame(['Second', 'Template'], $this->labels('A'));
    }

    /**
     * The whole stored state of the maps, for a comparison before and after.
     *
     * @return array
     */
    private function stored_state(): array {
        global $DB;
        $state = [];
        $tables = [
            'vimipad_node', 'vimipad_relation', 'vimipad_container', 'vimipad_membership',
            'vimipad_operation', 'vimipad_layout', 'vimipad_layouthist',
        ];
        foreach ($tables as $table) {
            $state[$table] = $DB->get_records($table, null, 'id');
        }
        $state['maps'] = $DB->get_records_menu('vimipad_workspace', null, 'id', 'id, groupid');
        $state['revisions'] = $DB->get_records_menu('vimipad_workspace', null, 'id', 'id, currentrevision');
        return $state;
    }

    /**
     * If the positions of one group cannot be written, no group is changed and
     * the call says so. The same call works later and imports once, not twice.
     *
     * @dataProvider mode_provider
     * @param string $mode The import mode.
     * @param string[] $expected The labels in group A after the repeated call.
     */
    public function test_a_busy_layout_changes_nothing(string $mode, array $expected): void {
        global $CFG;
        $this->preventResetByRollback();
        $this->prepare();
        // This lock type also refuses a second lock from the same request.
        $CFG->lock_factory = '\\core\\lock\\db_record_lock_factory';
        $service = new workspace_service();
        $a = $service->find_for_group($this->instance, (int) $this->groups['A']->id);
        $b = $service->find_for_group($this->instance, (int) $this->groups['B']->id);
        $document = $this->template();
        $before = $this->stored_state();

        $lock = local\service\layout_service::acquire_lock((int) $b->id, 'conceptmap');
        try {
            (new import_service())->import_into_groups($document, $this->instance, $this->group_ids('A', 'B'), 2, $mode);
            $this->fail('The import must not report success.');
        } catch (\moodle_exception $e) {
            $this->assertSame('error:layoutbusy', $e->errorcode);
        } finally {
            $lock->release();
        }
        $this->assertEquals($before, $this->stored_state());

        (new import_service())->import_into_groups($document, $this->instance, $this->group_ids('A', 'B'), 2, $mode);
        $this->assertSame($expected, $this->labels('A'));
    }

    /**
     * The import modes with the labels group A has afterwards.
     *
     * @return array[]
     */
    public static function mode_provider(): array {
        return [
            'append' => ['append', ['Old A', 'Second', 'Second', 'Template']],
            'replace' => ['replace', ['Second', 'Template']],
        ];
    }

    /**
     * A failure after the elements of a map were written takes them back as well,
     * together with the group that was already complete.
     */
    public function test_a_failing_layout_write_undoes_the_elements(): void {
        global $DB;
        $this->preventResetByRollback();
        $this->prepare();
        $service = new workspace_service();
        $a = $service->find_for_group($this->instance, (int) $this->groups['A']->id);
        $b = $service->find_for_group($this->instance, (int) $this->groups['B']->id);
        $layouts = new class ((int) $b->id) extends local\service\layout_service {
            /** @var int[] The number of nodes the failing map had when its layout was written. */
            public array $nodes = [];

            /**
             * Constructor.
             *
             * @param int $failing The workspace whose layout cannot be written.
             */
            public function __construct(
                /** @var int The workspace whose layout cannot be written. */
                private int $failing
            ) {
            }

            #[\Override]
            public function save_locked(
                int $workspaceid,
                string $profile,
                string $layoutjson,
                string $viewportjson,
                int $userid,
                string $mode,
                array $pinnedstableids = [],
                string $origin = 'edit',
                int $batch = 0
            ): void {
                global $DB;
                parent::save_locked(
                    $workspaceid,
                    $profile,
                    $layoutjson,
                    $viewportjson,
                    $userid,
                    $mode,
                    $pinnedstableids,
                    $origin,
                    $batch
                );
                $this->nodes[$workspaceid] = $DB->count_records('vimipad_node', ['workspaceid' => $workspaceid, 'deleted' => 0]);
                if ($workspaceid === $this->failing) {
                    throw new \dml_write_exception('disk full');
                }
            }
        };
        $before = $this->stored_state();
        try {
            (new import_service($layouts))
                ->import_into_groups($this->template(), $this->instance, $this->group_ids('A', 'B'), 2, 'append');
            $this->fail('The import must not report success.');
        } catch (\dml_write_exception $e) {
            // Both maps had their new elements by then.
            $this->assertSame([(int) $a->id => 4, (int) $b->id => 4], $layouts->nodes);
        }
        // The template has a map of its own, which is none of the import's business.
        $after = $this->stored_state();
        foreach ([(int) $a->id, (int) $b->id] as $id) {
            $this->assertSame($before['revisions'][$id], $after['revisions'][$id]);
            foreach (['vimipad_node', 'vimipad_operation', 'vimipad_layout', 'vimipad_layouthist'] as $table) {
                $mine = fn(array $rows): array => array_filter($rows, fn($row): bool => (int) $row->workspaceid === $id);
                $this->assertEquals($mine($before[$table]), $mine($after[$table]), $table);
            }
        }
    }

    /**
     * Where an import into all groups can fail while one group has no map yet.
     *
     * @return array[]
     */
    public static function failure_provider(): array {
        return [
            'the layout of another group is busy' => ['busylayout', 'error:layoutbusy'],
            'another group has just been submitted' => ['locked', 'error:workspacelocked'],
            'somebody else is creating the missing map' => ['creation', 'error:workspacelocked'],
            'the layout of the new map cannot be written' => ['newlayout', 'dmlwriteexception'],
        ];
    }

    /**
     * A failed import leaves no empty map behind for a group that had none, and
     * the repeated one creates exactly one.
     *
     * @dataProvider failure_provider
     * @param string $failure What goes wrong.
     * @param string $errorcode The error the caller sees.
     */
    public function test_a_failure_leaves_no_empty_map(string $failure, string $errorcode): void {
        global $CFG, $DB;
        $this->preventResetByRollback();
        $this->prepare();
        // This lock type also refuses a second lock from the same request.
        $CFG->lock_factory = '\\core\\lock\\db_record_lock_factory';
        $service = new workspace_service();
        $b = $service->find_for_group($this->instance, (int) $this->groups['B']->id);
        $document = $this->template();
        $groups = $this->group_ids('A', 'B', 'C');
        $before = $this->stored_state();

        $lock = null;
        $layouts = null;
        if ($failure === 'busylayout') {
            $lock = local\service\layout_service::acquire_lock((int) $b->id, 'conceptmap');
        } else if ($failure === 'creation') {
            $lock = $service->lock_creation((int) $this->instance->id, null, (int) $this->groups['C']->id);
        } else if ($failure === 'locked') {
            $DB->set_field('vimipad_workspace', 'locked', 1, ['id' => $b->id]);
        } else {
            $layouts = $this->createStub(local\service\layout_service::class);
            $layouts->method('save_locked')->willReturnCallback(function (int $workspaceid) use ($DB): void {
                if ((int) $DB->get_field('vimipad_workspace', 'groupid', ['id' => $workspaceid]) === (int) $this->groups['C']->id) {
                    throw new \dml_write_exception('disk full');
                }
            });
        }
        try {
            (new import_service($layouts))->import_into_groups($document, $this->instance, $groups, 2, 'append');
            $this->fail('The import must not report success.');
        } catch (\moodle_exception $e) {
            $this->assertSame($errorcode, $e->errorcode);
        } finally {
            $lock?->release();
        }
        $this->assertEquals($before, $this->stored_state());
        $this->assertNull($this->map('C'));

        $DB->set_field('vimipad_workspace', 'locked', 0, ['id' => $b->id]);
        (new import_service())->import_into_groups($document, $this->instance, $groups, 2, 'append');
        $this->assertSame(['Second', 'Template'], $this->labels('C'));
        $this->assertSame(1, $DB->count_records('vimipad_workspace', ['groupid' => $this->groups['C']->id]));
    }

    /**
     * Appending keeps the positions and sizes a group has and adds those of the
     * document, for one map and for all groups alike.
     */
    public function test_append_brings_the_whole_layout(): void {
        $this->prepare();
        $document = $this->template();
        $before = $this->map('A')['layout'];
        import_map_all_groups::execute((int) $this->instance->cmid, $document);
        $after = $this->map('A')['layout'];
        $this->assertCount(2, $before['pos']);
        $this->assertCount(4, $after['pos']);
        $this->assertEquals($before['pos'], array_intersect_key($after['pos'], $before['pos']));
        $this->assertEquals([['w' => 240, 'h' => 120], ['w' => 240, 'h' => 120]], array_values($after['size']));

        // The single import places the same elements in the same way.
        $single = $this->getDataGenerator()->create_module('vimipad', ['course' => $this->course->id]);
        $workspace = $this->getDataGenerator()->get_plugin_generator('mod_vimipad')->create_workspace($single, 2);
        (new import_service())->import_json($document, $workspace, 2);
        global $DB;
        $workspace = $DB->get_record('vimipad_workspace', ['id' => $workspace->id]);
        $alone = (new snapshot_service())->build_normalized($workspace, 'conceptmap')['layout'];
        $added = array_diff_key($after['pos'], $before['pos']);
        $this->assertEqualsCanonicalizing(array_values($alone['pos']), array_values($added));
    }

    /**
     * A layout that cannot be used is refused instead of being left out.
     */
    public function test_broken_layout_is_refused(): void {
        $this->prepare();
        $good = json_decode($this->template(), true);
        $xml = $this->template('xml');
        $before = $this->stored_state();
        $documents = [];
        $broken = ['text', ['pos' => 'text'], ['pos' => ['n' => ['x' => 1]]], ['other' => ['x' => 1, 'y' => 1], 'v' => 1]];
        foreach ($broken as $layout) {
            $documents[] = json_encode(['data' => ['layout' => $layout] + $good['data']] + $good);
        }
        $documents[] = preg_replace('~<layout>.*?</layout>~s', '<layout>{broken</layout>', $xml);
        foreach ($documents as $document) {
            try {
                import_map_all_groups::execute((int) $this->instance->cmid, $document);
                $this->fail('Accepted: ' . $document);
            } catch (\moodle_exception $e) {
                $this->assertContains($e->errorcode, ['error:invalidlayout', 'error:importformat']);
            }
        }
        $this->assertEquals($before, $this->stored_state());
        $this->assertNull($this->map('C'));
    }

    /**
     * The oldest exports hold positions without an envelope.
     */
    public function test_bare_positions_are_read(): void {
        $this->prepare();
        $document = json_decode($this->template(), true);
        $document['data']['layout'] = $document['data']['layout']['pos'];
        import_map_all_groups::execute((int) $this->instance->cmid, json_encode($document), 'replace');
        $this->assertCount(2, $this->map('A')['layout']['pos']);
    }

    /**
     * Submitted maps are named before anything happens.
     */
    public function test_submitted_groups_are_named(): void {
        global $DB;
        $this->prepare();
        $b = (new workspace_service())->find_for_group($this->instance, (int) $this->groups['B']->id);
        $DB->set_field('vimipad_workspace', 'locked', 1, ['id' => $b->id]);
        try {
            import_map_all_groups::execute((int) $this->instance->cmid, $this->template());
            $this->fail('The import must not succeed.');
        } catch (\moodle_exception $e) {
            $this->assertSame('error:importsubmitted', $e->errorcode);
            $this->assertStringContainsString('Group B', $e->getMessage());
        }
        $this->assertSame(['Old A', 'Second'], $this->labels('A'));
    }

    /**
     * Who may do this.
     *
     * @return array[]
     */
    public static function user_provider(): array {
        return [
            'learner' => ['student', [], [], false],
            'non-editing teacher' => ['teacher', [], [], false],
            'editing teacher' => ['editingteacher', [], [], true],
            'tutor with the right' => ['teacher', ['mod/vimipad:editallgroups'], [], true],
            'editing teacher, switched off' => ['editingteacher', [], ['allowcrossgroupedit' => 0], false],
        ];
    }

    /**
     * The endpoint checks the cross-group edit right itself.
     *
     * @dataProvider user_provider
     * @param string $role The role.
     * @param string[] $extra Rights given to the role for the test.
     * @param array $settings Activity settings changed for the test.
     * @param bool $allowed Whether the import must work.
     */
    public function test_authorisation(string $role, array $extra, array $settings, bool $allowed): void {
        global $DB;
        $this->prepare();
        $document = $this->template();
        foreach ($settings as $field => $value) {
            $DB->set_field('vimipad', $field, $value, ['id' => $this->instance->id]);
        }
        $roleid = $DB->get_field('role', 'id', ['shortname' => $role]);
        foreach ($extra as $capability) {
            assign_capability($capability, CAP_ALLOW, $roleid, \context_system::instance(), true);
        }
        $user = $this->getDataGenerator()->create_and_enrol($this->course, $role);
        // Membership of one group must not be enough.
        $this->getDataGenerator()->create_group_member(['groupid' => $this->groups['A']->id, 'userid' => $user->id]);
        $this->setUser($user);
        try {
            import_map_all_groups::execute((int) $this->instance->cmid, $document, 'replace');
            $this->assertTrue($allowed);
            $this->assertSame(['Second', 'Template'], $this->labels('B'));
        } catch (\required_capability_exception $e) {
            $this->assertFalse($allowed);
            $this->assertSame(['Old A', 'Second'], $this->labels('A'));
        }
    }

    /**
     * An activity without group maps refuses the call, as does an unknown mode.
     */
    public function test_wrong_activity_or_mode_is_refused(): void {
        $this->prepare();
        $document = $this->template();
        $single = $this->getDataGenerator()->create_module('vimipad', ['course' => $this->course->id]);
        foreach ([[(int) $single->cmid, 'append'], [(int) $this->instance->cmid, 'merge']] as [$cmid, $mode]) {
            try {
                import_map_all_groups::execute($cmid, $document, $mode);
                $this->fail('The call must be refused.');
            } catch (\invalid_parameter_exception $e) {
                $this->assertSame(['Old A', 'Second'], $this->labels('A'));
            }
        }
    }

    /**
     * Others hear of an import when it is really there: once for each map, and not at all
     * if it was undone. A hub that does not answer is not asked again for every map.
     */
    public function test_the_hub_hears_of_what_is_stored(): void {
        global $CFG, $DB;
        require_once($CFG->libdir . '/filelib.php');
        $this->preventResetByRollback();
        $this->prepare();
        $document = $this->template();
        $ids = $this->group_ids('A', 'B');
        // Without a prepared answer the request goes where nobody listens, and that leaves a message.
        set_config('curlsecurityblockedhosts', '');
        set_config('curlsecurityallowedport', '');
        set_config('pushenabled', 1, 'mod_vimipad');
        set_config('pushendpoint', 'https://hub.invalid/hub', 'mod_vimipad');
        set_config('pushjwtkey', 'shared-secret', 'mod_vimipad');
        $requests = function (int $answers, callable $work): int {
            for ($i = 0; $i < $answers; $i++) {
                \curl::mock_response('urn:uuid:' . $i);
            }
            $work();
            $messages = $this->getDebuggingMessages();
            foreach ($messages as $message) {
                $this->assertStringContainsString('push publish failed', $message->message);
            }
            $this->resetDebugging();
            return count($messages);
        };
        $service = new import_service();
        $import = fn(string $text) => fn() => $service->import_into_groups($text, $this->instance, $ids, 2, 'append');

        // Two maps, two messages: with two answers nothing is left to fail.
        $this->assertSame(0, $requests(2, $import($document)));
        $this->assertSame(1, $requests(1, $import($document)));
        $this->assertSame(1, $requests(0, $import($document)));

        // Whatever is undone was never heard of.
        $before = $this->stored_state();
        $layouts = $this->createMock(local\service\layout_service::class);
        $layouts->method('save_locked')->willThrowException(new \moodle_exception('error:layoutlocked', 'mod_vimipad'));
        $failing = new import_service($layouts);
        $this->assertSame(0, $requests(0, function () use ($failing, $document, $ids): void {
            try {
                $failing->import_into_groups($document, $this->instance, $ids, 2, 'replace');
                $this->fail('The import must fail.');
            } catch (\moodle_exception $e) {
                $this->assertSame('error:layoutlocked', $e->errorcode);
            }
        }));
        $this->assertEquals($before, $this->stored_state());

        // One map alone, and an edit.
        $workspace = $DB->get_record('vimipad_workspace', ['groupid' => $ids[0]]);
        $this->assertSame(1, $requests(0, fn() => $service->import_json($document, $workspace, 2)));
        $revision = (int) $DB->get_field('vimipad_workspace', 'currentrevision', ['id' => $workspace->id]);
        $edit = fn(string $type) => fn() => (new operation_service())->apply(
            (int) $workspace->id,
            $revision,
            $type,
            ['type' => 'concept', 'label' => 'x'],
            2
        );
        $this->assertSame(1, $requests(0, $edit('node_create')));
        $this->assertSame(0, $requests(0, function () use ($edit): void {
            try {
                $edit('node_update')();
                $this->fail('Nothing to update.');
            } catch (\moodle_exception $e) {
                $this->assertNotSame('', $e->errorcode);
            }
        }));
    }
}
