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
use mod_vimipad\external\get_workspace;
use mod_vimipad\external\get_workspace_elements;
use mod_vimipad\external\save_layout;
use mod_vimipad\local\access;
use mod_vimipad\local\service\workspace_service;
use stdClass;

/**
 * Tests for the shared group policy: who may see and who may change a group map.
 *
 * Every case is checked twice, against the decision itself and against the web
 * services, because the reported bug was exactly that the two disagreed.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_vimipad\local\access
 * @covers     \mod_vimipad\external\helper
 * @covers     \mod_vimipad\external\get_workspace
 * @covers     \mod_vimipad\local\service\workspace_service
 */
final class group_access_test extends \advanced_testcase {
    /** @var stdClass The course. */
    private stdClass $course;

    /** @var stdClass The activity instance. */
    private stdClass $instance;

    /** @var \context_module The module context. */
    private \context_module $context;

    /** @var stdClass The group nobody under test belongs to. */
    private stdClass $foreign;

    /** @var stdClass The group the learner belongs to. */
    private stdClass $own;

    /**
     * Create a group activity with a map in two groups.
     *
     * @param int $groupmode The Moodle group mode.
     * @param array $settings Activity settings.
     */
    private function prepare(int $groupmode = SEPARATEGROUPS, array $settings = []): void {
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course();
        $this->own = $gen->create_group(['courseid' => $this->course->id, 'name' => 'Own']);
        $this->foreign = $gen->create_group(['courseid' => $this->course->id, 'name' => 'Foreign']);
        $this->instance = $gen->create_module('vimipad', $settings + [
            'course' => $this->course->id,
            'collaborationmode' => workspace_service::MODE_GROUP,
            'groupmode' => $groupmode,
        ]);
        $this->context = \context_module::instance($this->instance->cmid);
        $service = new workspace_service();
        $service->get_or_create_for_group($this->instance, (int) $this->own->id);
        $service->get_or_create_for_group($this->instance, (int) $this->foreign->id);
    }

    /**
     * Create a user with a role made for the test, holding the given rights.
     *
     * @param string[] $allow The capabilities to allow.
     * @return stdClass The enrolled user.
     */
    private function support_user(array $allow): stdClass {
        $gen = $this->getDataGenerator();
        $roleid = $gen->create_role();
        foreach (['mod/vimipad:viewallgroups', 'mod/vimipad:editallgroups', 'moodle/site:accessallgroups'] as $cap) {
            assign_capability($cap, CAP_PROHIBIT, $roleid, \context_system::instance(), true);
        }
        foreach ($allow as $cap) {
            assign_capability($cap, CAP_ALLOW, $roleid, \context_system::instance(), true);
        }
        $user = $gen->create_user();
        $gen->enrol_user($user->id, $this->course->id, $roleid);
        return $user;
    }

    /**
     * Assert what a user may do with the foreign group, by decision and by web service.
     *
     * @param stdClass $user The user.
     * @param bool $view Whether the map may be read.
     * @param bool $edit Whether the map may be changed.
     */
    private function assert_foreign(stdClass $user, bool $view, bool $edit): void {
        $groupid = (int) $this->foreign->id;
        $userid = (int) $user->id;
        $workspace = (new workspace_service())->find_for_group($this->instance, $groupid);

        $this->assertSame($view, access::can_view_group($this->instance, $this->context, $groupid, $userid), 'view');
        $this->assertSame($edit, access::can_edit_group($this->instance, $this->context, $groupid, $userid), 'edit');
        $listed = isset(access::viewable_groups($this->instance, $this->context, $userid)[$groupid]);
        $this->assertSame($view, $listed, 'selector');

        $this->setUser($user);
        $cmid = (int) $this->instance->cmid;
        $wsid = (int) $workspace->id;
        $this->assertSame($view, $this->allowed(function () use ($cmid, $groupid, $wsid): void {
            $state = get_workspace::execute($cmid, $groupid);
            $this->assertSame($wsid, $state['workspaceid']);
        }), 'get_workspace');
        $this->assertSame($view, $this->allowed(
            fn() => get_workspace_elements::execute($cmid, $wsid, 'nodes')
        ), 'get_workspace_elements');

        $revision = (int) $workspace->currentrevision;
        $this->assertSame($edit, $this->allowed(fn() => apply_operation::execute(
            $cmid,
            $wsid,
            $revision,
            'node_create',
            json_encode(['type' => 'concept', 'label' => 'From outside'])
        )), 'apply_operation');
        $this->assertSame($edit, $this->allowed(
            fn() => save_layout::execute($cmid, $wsid, '{"v":1,"pos":{},"size":{}}')
        ), 'save_layout');
    }

    /**
     * Run a call and report whether access was granted.
     *
     * @param callable $call The call.
     * @return bool False if it was refused for lack of access.
     */
    private function allowed(callable $call): bool {
        try {
            $call();
            return true;
        } catch (\required_capability_exception $e) {
            return false;
        } catch (\moodle_exception $e) {
            if ($e->errorcode === 'error:notingroup') {
                return false;
            }
            throw $e;
        }
    }

    /**
     * The regression from the report: an administrator edits without joining.
     */
    public function test_site_admin_edits_a_foreign_group(): void {
        $this->prepare();
        $this->assert_foreign(get_admin(), true, true);
    }

    /**
     * The administrator keeps access when the activity switches cross-group access off.
     */
    public function test_site_admin_is_exempt_from_the_settings(): void {
        $this->prepare(SEPARATEGROUPS, ['allowcrossgroupview' => 0, 'allowcrossgroupedit' => 0]);
        $this->assert_foreign(get_admin(), true, true);
    }

    /**
     * The archetypal roles, and what each may do with a foreign group.
     *
     * @return array[]
     */
    public static function role_provider(): array {
        return [
            'learner' => ['student', false, false],
            'non-editing teacher' => ['teacher', true, false],
            'editing teacher' => ['editingteacher', true, true],
            'manager' => ['manager', true, true],
        ];
    }

    /**
     * Each standard role gets the access its rights describe.
     *
     * @dataProvider role_provider
     * @param string $role The role.
     * @param bool $view Whether it may look.
     * @param bool $edit Whether it may edit.
     */
    public function test_standard_roles(string $role, bool $view, bool $edit): void {
        $this->prepare();
        $user = $this->getDataGenerator()->create_and_enrol($this->course, $role);
        $this->assert_foreign($user, $view, $edit);
    }

    /**
     * Combinations of rights and settings for a support role.
     *
     * @return array[]
     */
    public static function support_provider(): array {
        $base = ['mod/vimipad:view', 'mod/vimipad:editgroup'];
        $view = 'mod/vimipad:viewallgroups';
        $edit = 'mod/vimipad:editallgroups';
        $core = 'moodle/site:accessallgroups';
        return [
            'no cross-group right' => [$base, 1, 1, false, false],
            'view right' => [[...$base, $view], 1, 1, true, false],
            'view right without the basic edit right' => [['mod/vimipad:view', $view], 1, 1, true, false],
            'edit right implies view' => [[...$base, $edit], 1, 1, true, true],
            'edit right without the basic edit right' => [['mod/vimipad:view', $edit], 1, 1, true, false],
            'rights without the basic view right' => [['mod/vimipad:editgroup', $view, $edit], 1, 1, false, null],
            'core right' => [[...$base, $core], 1, 1, true, true],
            'editing switched off' => [[...$base, $edit], 1, 0, true, false],
            'editing switched off, core right' => [[...$base, $core], 1, 0, true, false],
            'viewing switched off' => [[...$base, $view], 0, 1, false, false],
            'viewing switched off, edit right' => [[...$base, $edit], 0, 1, false, false],
        ];
    }

    /**
     * The policy for a role put together by hand, without any grading right.
     *
     * @dataProvider support_provider
     * @param string[] $allow The rights of the role.
     * @param int $allowview The activity setting for viewing.
     * @param int $allowedit The activity setting for editing.
     * @param bool $view Whether the map may be seen.
     * @param bool|null $edit Whether it may be changed; null means the page is out of reach.
     */
    public function test_support_role(array $allow, int $allowview, int $allowedit, bool $view, ?bool $edit): void {
        $this->prepare(SEPARATEGROUPS, ['allowcrossgroupview' => $allowview, 'allowcrossgroupedit' => $allowedit]);
        $user = $this->support_user($allow);
        $this->assertFalse(has_capability('mod/vimipad:grade', $this->context, $user));
        if ($edit === null) {
            $groupid = (int) $this->foreign->id;
            $this->assertFalse(access::can_view_group($this->instance, $this->context, $groupid, (int) $user->id));
            $this->assertSame([], access::viewable_groups($this->instance, $this->context, (int) $user->id));
            return;
        }
        $this->assert_foreign($user, $view, $edit);
    }

    /**
     * Members keep editing their own map whatever the settings say.
     */
    public function test_own_group_is_unaffected(): void {
        $this->prepare(SEPARATEGROUPS, ['allowcrossgroupview' => 0, 'allowcrossgroupedit' => 0]);
        $user = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->getDataGenerator()->create_group_member(['groupid' => $this->own->id, 'userid' => $user->id]);
        $this->assertTrue(access::can_edit_group($this->instance, $this->context, (int) $this->own->id, (int) $user->id));
        $this->setUser($user);
        $state = get_workspace::execute((int) $this->instance->cmid);
        $expected = (new workspace_service())->find_for_group($this->instance, (int) $this->own->id);
        $this->assertSame((int) $expected->id, $state['workspaceid']);
        $this->assert_foreign($user, false, false);
    }

    /**
     * Under visible groups a learner looks at other groups but changes nothing,
     * and the cross-group switch has no say in that.
     */
    public function test_visible_groups_let_learners_look(): void {
        $this->prepare(VISIBLEGROUPS, ['allowcrossgroupview' => 0]);
        $user = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->assert_foreign($user, true, false);
    }

    /**
     * Looking at a group that has not started creates nothing.
     */
    public function test_looking_creates_no_workspace(): void {
        global $DB;
        $this->prepare();
        $empty = $this->getDataGenerator()->create_group(['courseid' => $this->course->id]);
        $user = $this->support_user(['mod/vimipad:view', 'mod/vimipad:editgroup', 'mod/vimipad:viewallgroups']);
        $this->setUser($user);
        $before = $DB->count_records('vimipad_workspace');
        $state = get_workspace::execute((int) $this->instance->cmid, (int) $empty->id);
        $this->assertSame(0, $state['workspaceid']);
        $this->assertSame($before, $DB->count_records('vimipad_workspace'));
    }

    /**
     * Cross-group rights reach the groups of the activity's grouping only.
     */
    public function test_grouping_limits_cross_group_rights(): void {
        $this->prepare();
        $gen = $this->getDataGenerator();
        $grouping = $gen->create_grouping(['courseid' => $this->course->id]);
        $gen->create_grouping_group(['groupingid' => $grouping->id, 'groupid' => $this->own->id]);
        global $DB;
        $DB->set_field('course_modules', 'groupingid', $grouping->id, ['id' => $this->instance->cmid]);
        rebuild_course_cache($this->course->id, true);

        $teacher = $gen->create_and_enrol($this->course, 'editingteacher');
        $this->assertSame(
            [(int) $this->own->id],
            array_map('intval', array_keys(access::eligible_groups($this->context)))
        );
        $this->assert_foreign($teacher, false, false);
    }

    /**
     * A group of another course neither opens nor creates a map here.
     */
    public function test_group_of_another_course_is_refused(): void {
        global $DB;
        $this->prepare();
        $gen = $this->getDataGenerator();
        $other = $gen->create_group(['courseid' => $gen->create_course()->id]);
        $student = $gen->create_and_enrol($this->course, 'student');
        $gen->enrol_user($student->id, $other->courseid);
        $gen->create_group_member(['groupid' => $other->id, 'userid' => $student->id]);
        $before = $DB->count_records('vimipad_workspace');
        foreach ([$student, get_admin()] as $user) {
            $this->setUser($user);
            $this->assertFalse($this->allowed(
                fn() => get_workspace::execute((int) $this->instance->cmid, (int) $other->id)
            ));
        }
        $this->assertSame($before, $DB->count_records('vimipad_workspace'));
    }

    /**
     * Grading alone does not open the current map of a foreign group, neither
     * before it was handed in nor afterwards.
     */
    public function test_grading_is_no_right_to_the_current_map(): void {
        global $DB;
        $this->prepare(SEPARATEGROUPS, ['allowcrossgroupview' => 0]);
        $gen = $this->getDataGenerator();
        $teacher = $gen->create_and_enrol($this->course, 'editingteacher');
        $learner = $gen->create_and_enrol($this->course, 'student');
        $member = $gen->create_and_enrol($this->course, 'student');
        $gen->create_group_member(['groupid' => $this->foreign->id, 'userid' => $member->id]);
        $this->assertTrue(has_capability('mod/vimipad:grade', $this->context, $teacher));

        $workspace = (new workspace_service())->find_for_group($this->instance, (int) $this->foreign->id);
        (new local\service\operation_service())
            ->apply((int) $workspace->id, 0, 'node_create', ['type' => 'concept', 'label' => 'Handed in'], (int) $member->id);
        $snapshot = (new local\service\snapshot_service())->create_submission(
            $this->instance,
            $DB->get_record('vimipad_workspace', ['id' => $workspace->id]),
            $this->context,
            (int) $member->id
        )['snapshot'];
        // Reopened and changed: what was handed in and the current map now differ.
        (new workspace_service())->reopen((int) $workspace->id);
        $current = $DB->get_record('vimipad_workspace', ['id' => $workspace->id]);
        $this->assertEquals($snapshot->id, $current->submittedsnapshotid);
        (new local\service\operation_service())->apply(
            (int) $workspace->id,
            (int) $current->currentrevision,
            'node_create',
            ['type' => 'concept', 'label' => 'Added later'],
            (int) $member->id
        );

        // Every web service that reads the current map or its history.
        $cmid = (int) $this->instance->cmid;
        $wsid = (int) $workspace->id;
        $readers = [
            'elements' => fn() => external\get_workspace_elements::execute($cmid, $wsid, 'nodes'),
            'operations' => fn() => external\get_operations::execute($cmid, $wsid, 1),
            'poll' => fn() => external\poll_changes::execute($cmid, $wsid, 0),
            'layout history' => fn() => external\get_layout_history::execute($cmid, $wsid),
            'revision' => fn() => external\get_revision_state::execute($cmid, $wsid, 1),
            'constraints' => fn() => external\get_constraint_status::execute($cmid, $wsid),
            'workspace' => fn() => get_workspace::execute($cmid, (int) $this->foreign->id),
        ];
        foreach ([[$teacher, false], [$learner, false], [$member, true], [get_admin(), true]] as [$user, $expected]) {
            $this->setUser($user);
            foreach ($readers as $name => $reader) {
                $this->assertSame($expected, $this->allowed($reader), $name . ' as ' . $user->username);
            }
            $this->assertSame($expected, api\workspaces::can_view($wsid, (int) $user->id));
            $this->assertSame($expected, isset(
                access::viewable_groups($this->instance, $this->context, (int) $user->id)[$this->foreign->id]
            ));
        }

        // The grader still gets the submission: that revision and nothing newer.
        $this->setUser($teacher);
        [, $cm] = get_course_and_cm_from_cmid($cmid, 'vimipad');
        ob_start();
        local\output\grading_panel::render($cm, $this->context, $this->instance, $snapshot, $current);
        $html = ob_get_clean();
        $this->assertStringContainsString('Handed in', $html);
        $this->assertStringNotContainsString('Added later', $html);
    }

    /**
     * Everybody who could open the map of a group while it took part.
     *
     * @return array[]
     */
    public static function outside_provider(): array {
        return [
            'member' => ['student', true, SEPARATEGROUPS],
            'member, visible groups' => ['student', true, VISIBLEGROUPS],
            'learner, visible groups' => ['student', false, VISIBLEGROUPS],
            'editing teacher' => ['editingteacher', false, SEPARATEGROUPS],
            'manager' => ['manager', false, SEPARATEGROUPS],
        ];
    }

    /**
     * The map of a group that does not take part in the activity is closed to
     * everybody: page, web services, operations and other plugins agree. It is kept,
     * and opens again once the group takes part again.
     *
     * @dataProvider outside_provider
     * @param string $role The role.
     * @param bool $member Whether the user belongs to the group.
     * @param int $groupmode The Moodle group mode.
     */
    public function test_group_outside_the_grouping(string $role, bool $member, int $groupmode): void {
        global $DB;
        $this->prepare($groupmode);
        $gen = $this->getDataGenerator();
        $grouping = $gen->create_grouping(['courseid' => $this->course->id]);
        $gen->create_grouping_group(['groupingid' => $grouping->id, 'groupid' => $this->own->id]);
        $DB->set_field('course_modules', 'groupingid', $grouping->id, ['id' => $this->instance->cmid]);
        rebuild_course_cache($this->course->id, true);
        $user = $gen->create_and_enrol($this->course, $role);
        if ($member) {
            $gen->create_group_member(['groupid' => $this->foreign->id, 'userid' => $user->id]);
        }
        $workspace = (new workspace_service())->find_for_group($this->instance, (int) $this->foreign->id);
        $stored = $DB->get_record('vimipad_workspace', ['id' => $workspace->id]);

        $this->assert_foreign($user, false, false);
        $this->assert_foreign(get_admin(), false, false);
        $this->assertFalse(api\workspaces::can_view((int) $workspace->id, (int) $user->id));
        $this->assertNotContains(
            (int) $workspace->id,
            array_column(api\workspaces::viewable((int) $this->instance->cmid, (int) $user->id), 'id')
        );
        $this->assertEquals($stored, $DB->get_record('vimipad_workspace', ['id' => $workspace->id]));

        $gen->create_grouping_group(['groupingid' => $grouping->id, 'groupid' => $this->foreign->id]);
        $this->assertTrue(access::can_view_workspace($this->instance, $this->context, $workspace, (int) $user->id));
        $this->assertTrue(api\workspaces::can_view((int) $workspace->id, (int) $user->id));
    }

    /**
     * A member of no participating group gets no map: none is opened, none is made.
     */
    public function test_member_of_an_outside_group_only(): void {
        global $DB;
        $this->prepare();
        $gen = $this->getDataGenerator();
        $grouping = $gen->create_grouping(['courseid' => $this->course->id]);
        $gen->create_grouping_group(['groupingid' => $grouping->id, 'groupid' => $this->own->id]);
        $DB->set_field('course_modules', 'groupingid', $grouping->id, ['id' => $this->instance->cmid]);
        rebuild_course_cache($this->course->id, true);
        $late = $gen->create_group(['courseid' => $this->course->id]);
        $user = $gen->create_and_enrol($this->course, 'student');
        $gen->create_group_member(['groupid' => $late->id, 'userid' => $user->id]);
        $this->setUser($user);
        $before = $DB->count_records('vimipad_workspace');
        foreach ([0, (int) $late->id, (int) $this->foreign->id] as $groupid) {
            try {
                get_workspace::execute((int) $this->instance->cmid, $groupid);
                $this->fail('Opened a map for group ' . $groupid);
            } catch (\moodle_exception $e) {
                $this->assertContains($e->errorcode, ['error:nogroup', 'error:notingroup']);
            }
        }
        $this->assertSame($before, $DB->count_records('vimipad_workspace'));
    }

    /**
     * Guests never edit, even if the guest role was given every right.
     */
    public function test_guest_never_edits(): void {
        $this->prepare(VISIBLEGROUPS);
        $this->assertFalse(access::can_edit_group(
            $this->instance,
            $this->context,
            (int) $this->foreign->id,
            (int) guest_user()->id
        ));
    }
}
