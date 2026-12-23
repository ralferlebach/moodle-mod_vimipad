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
            (new import_service())->import_into_many($this->template(), [$b, $a], 2, 'replace');
            $this->fail('The import must not succeed.');
        } catch (\moodle_exception $e) {
            $this->assertSame('error:workspacelocked', $e->errorcode);
        }
        $this->assertSame(['Old A', 'Second'], $this->labels('A'));
        $this->assertSame(['Old B', 'Second'], $this->labels('B'));
        // The write locks were given back: the next import works.
        $DB->set_field('vimipad_workspace', 'locked', 0, ['id' => $b->id]);
        (new import_service())->import_into_many($this->template(), [$b, $a], 2, 'replace');
        $this->assertSame(['Second', 'Template'], $this->labels('A'));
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
}
