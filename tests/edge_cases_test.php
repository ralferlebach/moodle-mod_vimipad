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

use mod_vimipad\external\get_workspace;
use mod_vimipad\external\import_map;
use mod_vimipad\external\save_layout;
use mod_vimipad\local\access;
use mod_vimipad\local\service\layout_service;
use mod_vimipad\local\service\lock_service;
use mod_vimipad\local\service\operation_service;
use mod_vimipad\local\service\workspace_service;
use mod_vimipad\privacy\provider;

/**
 * What access and stored data come to when something is missing, broken, taken or not allowed.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_vimipad\external\get_workspace
 * @covers     \mod_vimipad\external\import_map
 * @covers     \mod_vimipad\external\save_layout
 * @covers     \mod_vimipad\external\helper
 * @covers     \mod_vimipad\local\access
 * @covers     \mod_vimipad\local\service\layout_service
 * @covers     \mod_vimipad\local\service\lock_service
 * @covers     \mod_vimipad\local\service\operation_service
 * @covers     \mod_vimipad\local\service\workspace_service
 * @covers     \mod_vimipad\privacy\provider
 */
final class edge_cases_test extends \advanced_testcase {
    /** @var \stdClass The course. */
    private \stdClass $course;

    /** @var \stdClass The activity. */
    private \stdClass $instance;

    /** @var \stdClass The learner the map belongs to. */
    private \stdClass $learner;

    /** @var \stdClass The map. */
    private \stdClass $workspace;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course();
        $this->instance = $gen->create_module('vimipad', ['course' => $this->course->id]);
        $this->learner = $gen->create_and_enrol($this->course, 'student');
        $this->workspace = $gen->get_plugin_generator('mod_vimipad')
            ->create_workspace($this->instance, (int) $this->learner->id, [
                ['stableid' => 'node_aaaaaaaaaaaa', 'label' => 'A'], ['stableid' => 'node_bbbbbbbbbbbb', 'label' => 'B'],
            ]);
    }

    /**
     * Run something while somebody else changes the locks just before the database is
     * told to update one: the moment in which two people want the same element.
     *
     * @param callable $meanwhile What the other person does.
     * @param callable $work The work.
     * @return mixed What the work returns.
     */
    private function interrupted(callable $meanwhile, callable $work): mixed {
        global $DB;
        $real = $DB;
        $DB = new class ($real, $meanwhile) {
            /**
             * Constructor.
             *
             * @param \moodle_database $real The database.
             * @param \Closure|null $meanwhile What happens before the first update.
             */
            public function __construct(
                /** @var \moodle_database The database. */
                private \moodle_database $real,
                /** @var \Closure|null What happens before the first update. */
                private ?\Closure $meanwhile
            ) {
            }

            /**
             * Passes everything on.
             *
             * @param string $name The method.
             * @param array $arguments The arguments.
             * @return mixed
             */
            public function __call(string $name, array $arguments): mixed {
                if ($this->meanwhile !== null && in_array($name, ['execute', 'insert_record'], true)) {
                    [$meanwhile, $this->meanwhile] = [$this->meanwhile, null];
                    $meanwhile($this->real);
                }
                return $this->real->$name(...$arguments);
            }
        };
        try {
            return $work();
        } finally {
            $DB = $real;
        }
    }

    /**
     * Two people want an element at the same moment. Exactly one gets it, and the other
     * is told who has it.
     */
    public function test_element_wanted_by_two(): void {
        global $DB;
        $service = new lock_service();
        $id = (int) $this->workspace->id;
        $element = [$id, 'node', 'node_aaaaaaaaaaaa'];
        $row = ['workspaceid' => $id, 'targettype' => 'node', 'targetstableid' => 'node_aaaaaaaaaaaa'];
        $later = time() + 100;
        $takeover = fn($db) => $db->execute("UPDATE {vimipad_lock} SET userid = 102, timeexpires = $later");
        $release = fn($db) => $db->delete_records('vimipad_lock');
        $start = function (int $userid, int $expires) use ($DB, $row): void {
            $DB->delete_records('vimipad_lock');
            $DB->insert_record('vimipad_lock', $row + ['userid' => $userid, 'timeacquired' => 1, 'timeexpires' => $expires]);
        };
        $lost = (object) ['acquired' => false, 'userid' => 102, 'timeexpires' => $later];

        // My own lock is taken over while I extend it, by asking again or by renewing it.
        $start(101, time() + 5);
        $this->assertEquals($lost, $this->interrupted($takeover, fn() => $service->acquire(...[...$element, 101, 15])));
        $start(101, time() + 5);
        $this->assertEquals($lost, $this->interrupted($takeover, fn() => $service->renew(...[...$element, 101, 15])));
        // It disappears instead: asking again makes a new one, renewing does not.
        $start(101, time() + 5);
        $this->assertTrue($this->interrupted($release, fn() => $service->acquire(...[...$element, 101, 15]))->acquired);
        $start(101, time() + 5);
        $this->assertFalse($this->interrupted($release, fn() => $service->renew(...[...$element, 101, 15]))->acquired);
        $this->assertSame(0, $DB->count_records('vimipad_lock'));

        // A lapsed lock of somebody else goes to whoever is faster.
        $start(103, 1);
        $this->assertEquals($lost, $this->interrupted($takeover, fn() => $service->acquire(...[...$element, 101, 15])));
        $start(103, 1);
        $this->assertTrue($this->interrupted($release, fn() => $service->acquire(...[...$element, 101, 15]))->acquired);
        $this->assertEquals(101, $DB->get_field('vimipad_lock', 'userid', $row));
        $this->assertSame(1, $DB->count_records('vimipad_lock'));
    }

    /**
     * Operations on something that is not there, and on something else than they name.
     */
    public function test_operations_without_a_target(): void {
        global $DB;
        // Every refusal is a rollback of its own.
        $this->preventResetByRollback();
        $service = new operation_service();
        $id = (int) $this->workspace->id;
        $revision = 2;
        $apply = function (string $type, array $payload) use ($service, $id, &$revision): array {
            $result = $service->apply($id, $revision, $type, $payload, (int) $this->learner->id);
            $revision++;
            return $result;
        };
        $container = $apply('container_create', ['type' => 'group', 'label' => 'Box'])['stableid'];
        $relation = $apply('relation_create', [
            'sourceid' => 'node_aaaaaaaaaaaa', 'targetid' => 'node_bbbbbbbbbbbb', 'type' => 'link', 'direction' => 1,
        ])['stableid'];
        $refused = [
            ['node_update', ['stableid' => 'node_cccccccccccc', 'label' => 'x'], 'error:nodenotfound'],
            ['relation_update', ['stableid' => 'rel_cccccccccccc', 'label' => 'x'], 'error:relationnotfound'],
            ['container_update', ['stableid' => 'cont_cccccccccccc', 'label' => 'x'], 'error:containernotfound'],
            ['node_create', ['stableid' => $container, 'type' => 'concept'], 'invalidparameter'],
            ['membership_add', [
                'containerstableid' => $container, 'itemtype' => 'container', 'itemstableid' => $container,
            ], 'invalidparameter'],
            ['membership_add', [
                'containerstableid' => $container, 'itemtype' => 'relation', 'itemstableid' => 'rel_cccccccccccc',
            ], 'error:relationnotfound'],
        ];
        foreach ($refused as [$type, $payload, $errorcode]) {
            try {
                $apply($type, $payload);
                $this->fail("Accepted: $type");
            } catch (\moodle_exception $e) {
                $this->assertSame($errorcode, $e->errorcode, $type);
            }
        }
        $this->assertEquals($revision, $DB->get_field('vimipad_workspace', 'currentrevision', ['id' => $id]));

        // Deleted elements come back under their old id, as undoing does it.
        foreach (['relation' => $relation, 'container' => $container] as $kind => $stableid) {
            $before = $DB->get_field("vimipad_$kind", 'id', ['stableid' => $stableid]);
            $apply("{$kind}_delete", ['stableid' => $stableid]);
            $payload = ['stableid' => $stableid, 'type' => 'link', 'label' => 'Again'];
            $apply("{$kind}_create", $payload + ($kind === 'relation'
                ? ['sourceid' => 'node_aaaaaaaaaaaa', 'targetid' => 'node_bbbbbbbbbbbb', 'direction' => 0] : []));
            $after = $DB->get_record("vimipad_$kind", ['stableid' => $stableid], '*', MUST_EXIST);
            $this->assertEquals([$before, 0, 'Again'], [$after->id, $after->deleted, $after->label]);
        }
        $apply('membership_add', ['containerstableid' => $container, 'itemtype' => 'relation', 'itemstableid' => $relation]);
        $apply('membership_remove', ['containerstableid' => $container, 'itemtype' => 'relation', 'itemstableid' => $relation]);
        $this->assertSame(0, $DB->count_records('vimipad_membership'));
    }

    /**
     * Positions that are no JSON are refused, and damaged stored ones give way to new ones.
     */
    public function test_damaged_positions(): void {
        global $DB;
        $this->setUser($this->learner);
        $save = fn(string $layout, string $viewport = ''): array => \core_external\external_api::clean_returnvalue(
            save_layout::execute_returns(),
            save_layout::execute((int) $this->instance->cmid, (int) $this->workspace->id, $layout, $viewport)
        );
        $good = '{"v":1,"pos":{"node_aaaaaaaaaaaa":{"x":10,"y":20}},"size":{}}';
        foreach ([['{', ''], [$good, '{']] as $broken) {
            try {
                $save(...$broken);
                $this->fail('Accepted broken JSON.');
            } catch (\invalid_parameter_exception $e) {
                $this->assertSame(0, $DB->count_records('vimipad_layout'));
            }
        }
        $this->assertTrue($save($good, '{"x":0,"y":0,"zoom":1}')['status']);
        $DB->set_field('vimipad_layout', 'layoutjson', 'broken');
        $this->assertTrue($save($good)['status']);
        $stored = json_decode($DB->get_field('vimipad_layout', 'layoutjson', []), true);
        $this->assertSame(10, $stored['pos']['node_aaaaaaaaaaaa']['x']);
    }

    /**
     * The history of positions keeps the newest entries and no more than its limit.
     */
    public function test_history_of_positions_is_limited(): void {
        global $DB;
        $limit = (new \ReflectionClassConstant(layout_service::class, 'MAX_HISTORY'))->getValue();
        $rows = [];
        for ($revision = -$limit; $revision < 0; $revision++) {
            $rows[] = (object) [
                'workspaceid' => $this->workspace->id, 'profile' => 'conceptmap', 'revision' => $revision, 'timecreated' => 1,
            ];
        }
        $DB->insert_records('vimipad_layouthist', $rows);
        (new layout_service())
            ->save((int) $this->workspace->id, 'conceptmap', '{"v":1,"pos":{},"size":{}}', '', (int) $this->learner->id, 'replace');
        $this->assertSame($limit, $DB->count_records('vimipad_layouthist'));
        $this->assertFalse($DB->record_exists('vimipad_layouthist', ['revision' => -$limit]));
        $this->assertTrue($DB->record_exists('vimipad_layouthist', ['revision' => -1]));
    }

    /**
     * Without the right to view there is no map, whatever else a role allows, and a web
     * service creates none for those who may only look.
     */
    public function test_looking_without_a_map(): void {
        global $DB;
        $gen = $this->getDataGenerator();
        $shared = $gen->create_module('vimipad', [
            'course' => $this->course->id, 'collaborationmode' => workspace_service::MODE_COURSE,
        ]);
        $context = \context_module::instance($shared->cmid);
        $service = new workspace_service();
        $this->assertNull($service->find_existing_for_user($shared, $context, (int) $this->learner->id));

        $roleid = $gen->create_role();
        assign_capability('mod/vimipad:view', CAP_ALLOW, $roleid, \context_system::instance(), true);
        $guest = $gen->create_user();
        $gen->enrol_user($guest->id, $this->course->id, $roleid);
        $this->setUser($guest);
        $count = $DB->count_records('vimipad_workspace');
        $answer = \core_external\external_api::clean_returnvalue(
            get_workspace::execute_returns(),
            get_workspace::execute((int) $shared->cmid)
        );
        $this->assertSame(0, $answer['workspaceid']);
        $this->assertSame($count, $DB->count_records('vimipad_workspace'));

        $map = $service->get_or_create_for_user($shared, $context, (int) $this->learner->id);
        $this->assertEquals($map->id, $service->find_existing_for_user($shared, $context, (int) $guest->id)->id);
        $this->assertTrue(access::can_view_workspace($shared, $context, $map, (int) $guest->id));
        $this->assertFalse(access::can_edit_all_groups($shared, $context, (int) $guest->id));

        assign_capability('mod/vimipad:view', CAP_PROHIBIT, $roleid, $context->id, true);
        $this->assertFalse(access::can_view_workspace($shared, $context, $map, (int) $guest->id));
        $this->assertFalse(access::can_view_group($shared, $context, 1, (int) $guest->id));
        $this->assertFalse(access::can_view_all_groups($shared, $context, (int) $guest->id));
        $this->assertSame([], access::viewable_groups($shared, $context, (int) $guest->id));
        $this->expectException(\invalid_parameter_exception::class);
        $service->get_elements_keyset((int) $map->id, 'users', 0, 10);
    }

    /**
     * An import can meet the number of concepts the completion of the activity asks for.
     */
    public function test_import_completes_the_activity(): void {
        global $CFG;
        $CFG->enablecompletion = true;
        $gen = $this->getDataGenerator();
        $course = $gen->create_course(['enablecompletion' => 1]);
        $instance = $gen->create_module('vimipad', [
            'course' => $course->id, 'completion' => COMPLETION_TRACKING_AUTOMATIC,
            'completionminnodesenabled' => 1, 'completionminnodes' => 2,
        ]);
        $learner = $gen->create_and_enrol($course, 'student');
        $this->setUser($learner);
        $map = get_workspace::execute((int) $instance->cmid);
        $xml = '<vimipad generator="mod_vimipad" formatversion="1"><nodes>'
            . '<node><stableid>a</stableid><type>concept</type><label>A</label></node>'
            . '<node><stableid>b</stableid><type>concept</type><label>B</label></node></nodes></vimipad>';
        $answer = import_map::execute((int) $instance->cmid, (int) $map['workspaceid'], $xml);
        $this->assertSame(2, $answer['nodes']);
        $cm = get_fast_modinfo($course, $learner->id)->get_cm($instance->cmid);
        $state = (new \completion_info($course))->get_data($cm, false, $learner->id)->completionstate;
        $this->assertEquals(COMPLETION_COMPLETE, $state);
    }

    /**
     * The export holds what somebody left in every table, once as the owner of a map and
     * once as somebody who worked on the map of another.
     */
    public function test_export_is_complete(): void {
        global $DB;
        $gen = $this->getDataGenerator();
        $id = (int) $this->workspace->id;
        $helper = $gen->create_and_enrol($this->course, 'teacher');
        $snapshot = $DB->insert_record('vimipad_snapshot', (object) [
            'workspaceid' => $id, 'revision' => 1, 'snapshotjson' => '{}', 'submittedby' => $helper->id, 'timecreated' => 1,
        ]);
        foreach ([$this->learner, $helper] as $number => $user) {
            $DB->insert_record('vimipad_relation', (object) [
                'workspaceid' => $id, 'stableid' => 'rel_' . $user->id, 'sourceid' => 'node_aaaaaaaaaaaa',
                'targetid' => 'node_bbbbbbbbbbbb', 'type' => 'link', 'label' => "Relation $number", 'createdby' => $user->id,
            ]);
            $rows = [
                'journalentry' => ['workspaceid' => $id, 'userid' => $user->id, 'entrytext' => "Entry $number"],
                'operation' => ['workspaceid' => $id, 'userid' => $user->id, 'revision' => 5 + $number,
                    'operationtype' => "operation_$number"],
                'lock' => ['workspaceid' => $id, 'userid' => $user->id, 'targettype' => "lock$number", 'targetstableid' => 'x'],
                'submissionintent' => ['workspaceid' => $id, 'userid' => $user->id, 'timecreated' => 4711 + $number],
                'annotation' => ['snapshotid' => $snapshot, 'userid' => $user->id, 'targettype' => 'map',
                    'commenttext' => "Annotation $number"],
                'aifeedback' => ['snapshotid' => $snapshot, 'graderid' => $user->id, 'drafttext' => "Draft $number"],
                'layouthist' => ['workspaceid' => $id, 'profile' => "form$number", 'revision' => 1, 'modifiedby' => $user->id],
                'layout' => ['workspaceid' => $id, 'profile' => "form$number", 'modifiedby' => $user->id],
            ];
            foreach ($rows as $table => $row) {
                $DB->insert_record("vimipad_$table", (object) $row);
            }
        }
        $DB->insert_record('vimipad_grade', (object) [
            'vimipadid' => $this->instance->id, 'userid' => $this->learner->id, 'grade' => 80, 'feedback' => 'Good work',
            'grader' => $helper->id, 'snapshotid' => $snapshot,
        ]);
        $context = \context_module::instance($this->instance->cmid);
        $export = function (\stdClass $user) use ($context): string {
            \core_privacy\local\request\writer::reset();
            provider::export_user_data(
                new \core_privacy\local\request\approved_contextlist($user, 'mod_vimipad', [$context->id])
            );
            $writer = \core_privacy\local\request\writer::with_context($context);
            $all = '';
            foreach (['workspace', 'grades', 'contributions', 'involvement', 'grading'] as $path) {
                $name = get_string("privacy:path:$path", 'mod_vimipad');
                $all .= json_encode($writer->get_data([$path === 'workspace' ? "$name {$this->workspace->id}" : $name]));
            }
            return $all;
        };
        $mine = $export($this->learner);
        $left = fn(int $number): array => [
            "Relation $number", "Entry $number", "operation_$number", "lock$number", "form$number", (string) (4711 + $number),
            "Annotation $number", "Draft $number", 'Good work',
        ];
        foreach ($left(0) as $text) {
            $this->assertStringContainsString($text, $mine);
        }
        foreach (['operation_1', 'lock1', '4712', 'Annotation 1', 'Draft 1'] as $text) {
            $this->assertStringNotContainsString($text, $mine);
        }
        $theirs = $export($helper);
        foreach ($left(1) as $text) {
            $this->assertStringContainsString($text, $theirs);
        }
        $this->assertStringNotContainsString('Relation 0', $theirs);
    }

    /**
     * Requests about personal data touch the activities they name and nothing else.
     */
    public function test_privacy_requests_that_do_not_apply(): void {
        global $DB;
        $page = $this->getDataGenerator()->create_module('page', ['course' => $this->course->id]);
        $empty = $this->getDataGenerator()->create_module('vimipad', ['course' => $this->course->id]);
        $contexts = [
            \context_system::instance(), \context_course::instance($this->course->id),
            \context_module::instance($page->cmid), \context_module::instance($empty->cmid),
        ];
        $user = $this->learner;
        foreach ($contexts as $context) {
            $userlist = new \core_privacy\local\request\userlist($context, 'mod_vimipad');
            provider::get_users_in_context($userlist);
            $this->assertSame([], $userlist->get_userids());
            provider::delete_data_for_all_users_in_context($context);
            provider::delete_data_for_users(
                new \core_privacy\local\request\approved_userlist($context, 'mod_vimipad', [$user->id])
            );
        }
        $list = new \core_privacy\local\request\approved_contextlist($user, 'mod_vimipad', array_column($contexts, 'id'));
        provider::export_user_data($list);
        provider::delete_data_for_user($list);
        foreach ($contexts as $context) {
            $this->assertFalse(\core_privacy\local\request\writer::with_context($context)->has_any_data());
        }
        $context = \context_module::instance($this->instance->cmid);
        provider::delete_data_for_users(new \core_privacy\local\request\approved_userlist($context, 'mod_vimipad', []));
        $this->assertTrue($DB->record_exists('vimipad_workspace', ['id' => $this->workspace->id]));
        $this->assertSame(2, $DB->count_records('vimipad_node', ['workspaceid' => $this->workspace->id]));
    }
}
