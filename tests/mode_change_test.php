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
use mod_vimipad\local\access;
use mod_vimipad\local\service\consensus_service;
use mod_vimipad\local\service\snapshot_service;
use mod_vimipad\local\service\workspace_service;

/**
 * What becomes of the maps when the kind of collaboration changes.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_vimipad\local\access
 * @covers     \mod_vimipad\external\helper
 * @covers     \mod_vimipad\local\service\snapshot_service
 * @covers     \mod_vimipad\local\service\consensus_service
 * @covers     \mod_vimipad\local\service\workspace_service
 */
final class mode_change_test extends \advanced_testcase {
    /** @var string The document that the imports bring. */
    private const DOCUMENT = '{"generator":"mod_vimipad","formatversion":1,"data":'
        . '{"nodes":[{"stableid":"node_bbbbbbbbbbbb","label":"Ice"}]}}';

    /** @var \stdClass The activity. */
    private \stdClass $instance;

    /** @var \stdClass[] People by role in this test. */
    private array $people = [];

    /** @var int[] The ids of two groups. */
    private array $groups = [];

    /**
     * An activity with the map of a learner, of their group, or of all.
     *
     * @param int $mode The collaboration mode.
     * @return int The map, at revision 1.
     */
    private function prepare(int $mode): int {
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $this->instance = $gen->create_module('vimipad', [
            'course' => $course->id, 'collaborationmode' => $mode, 'groupmode' => VISIBLEGROUPS,
            'allowcrossgroupview' => 1, 'allowcrossgroupedit' => 1, 'grade' => 100,
        ]);
        foreach (['owner', 'peer', 'other'] as $name) {
            $this->people[$name] = $gen->create_and_enrol($course, 'student');
        }
        $this->people['tutor'] = $gen->create_and_enrol($course, 'teacher');
        $this->people['teacher'] = $gen->create_and_enrol($course, 'editingteacher');
        $this->people['admin'] = get_admin();
        $this->people['guest'] = guest_user();
        $this->groups = [];
        foreach ([['owner', 'peer'], ['other']] as $members) {
            $group = $gen->create_group(['courseid' => $course->id]);
            foreach ($members as $member) {
                groups_add_member($group->id, $this->people[$member]->id);
            }
            $this->groups[] = (int) $group->id;
        }
        $this->setUser($this->people['owner']);
        $wsid = (int) (new workspace_service())->get_or_create_for_user(
            $this->instance,
            \context_module::instance($this->instance->cmid),
            (int) $this->people['owner']->id,
            $mode === workspace_service::MODE_GROUP ? $this->groups[0] : null
        )->id;
        $this->assertFalse($this->call('apply_operation', $wsid, [
            'baserevision' => 0, 'operationtype' => 'node_create',
            'payloadjson' => '{"stableid":"node_aaaaaaaaaaaa","type":"concept","label":"Water"}',
        ])['error']);
        // A hub that does not answer: every attempt to reach it leaves a message.
        set_config('curlsecurityblockedhosts', '');
        set_config('curlsecurityallowedport', '');
        set_config('pushenabled', 1, 'mod_vimipad');
        set_config('pushendpoint', 'http://127.0.0.1:9/hub', 'mod_vimipad');
        set_config('pushjwtkey', 'shared-secret', 'mod_vimipad');
        return $wsid;
    }

    /**
     * Switch the activity over, as its form does.
     *
     * @param int $mode The new mode.
     */
    private function switch_to(int $mode): void {
        global $DB;
        $DB->set_field('vimipad', 'collaborationmode', $mode, ['id' => $this->instance->id]);
        $this->instance->collaborationmode = $mode;
    }

    /**
     * Call a function the way the browser does.
     *
     * @param string $function The name without the component.
     * @param int $wsid The map.
     * @param array $args Further arguments.
     * @return array The data, or the exception as Moodle hands it out.
     */
    private function call(string $function, int $wsid, array $args): array {
        $_POST['sesskey'] = sesskey();
        return external_api::call_external_function(
            'mod_vimipad_' . $function,
            ['cmid' => $this->instance->cmid, 'workspaceid' => $wsid] + $args,
            true
        );
    }

    /**
     * All ways to change a map by its id, or to take part in changing it.
     *
     * @return array[]
     */
    private static function changes(): array {
        $target = ['targettype' => 'node', 'targetstableid' => 'node_aaaaaaaaaaaa'];
        return [
            'apply_operation' => ['baserevision' => 1, 'operationtype' => 'node_update',
                'payloadjson' => '{"stableid":"node_aaaaaaaaaaaa","label":"Snow"}'],
            'save_layout' => ['layoutjson' => '{"v":1,"pos":{"node_aaaaaaaaaaaa":{"x":100,"y":100}},"size":{}}'],
            'acquire_lock' => $target,
            'renew_lock' => $target,
            'release_lock' => $target,
            'add_journal_entry' => ['entrytext' => 'Today', 'private' => 0],
            'import_map' => ['json' => self::DOCUMENT, 'mode' => 'replace'],
            'create_snapshot' => [],
        ];
    }

    /**
     * Everything stored about maps and grades.
     *
     * @return string
     */
    private function stored(): string {
        global $DB;
        $state = [];
        foreach ($DB->get_tables(false) as $table) {
            if (str_starts_with($table, 'vimipad') || str_starts_with($table, 'grade_grades')) {
                $state[$table] = $DB->get_records($table, null, 'id');
            }
        }
        return json_encode($state);
    }

    /**
     * Every change from one kind of map to another.
     *
     * @return array[]
     */
    public static function change_provider(): array {
        $modes = [
            'individual' => workspace_service::MODE_INDIVIDUAL,
            'group' => workspace_service::MODE_GROUP,
            'course' => workspace_service::MODE_COURSE,
        ];
        $changes = [];
        foreach ($modes as $from => $old) {
            foreach ($modes as $to => $new) {
                if ($old !== $new) {
                    $changes["$from to $to"] = [$old, $new];
                }
            }
        }
        return $changes;
    }

    /**
     * A map made before the change belongs to whom it belonged. Nobody can change it by
     * any way, its owner and an administrator included, and nothing about it is stored,
     * locked, graded or announced. Back in the old mode it is as it was.
     *
     * @dataProvider change_provider
     * @param int $old The mode in which the map was made.
     * @param int $new The mode afterwards.
     */
    public function test_nobody_changes_a_map_of_another_kind(int $old, int $new): void {
        global $DB;
        $wsid = $this->prepare($old);
        $context = \context_module::instance($this->instance->cmid);
        $this->switch_to($new);
        $workspace = $DB->get_record('vimipad_workspace', ['id' => $wsid]);
        $before = $this->stored();
        foreach ($this->people as $who => $person) {
            $this->setUser($person);
            foreach (self::changes() as $function => $args) {
                $reply = $this->call($function, $wsid, $args);
                $this->assertTrue($reply['error'], "$who: $function");
                $this->assertSame($before, $this->stored(), "$who: $function");
                if ($who === 'admin') {
                    // For the right reason: this one lacks no right.
                    $this->assertSame('error:workspacearchived', $reply['exception']->errorcode, $function);
                }
            }
            foreach (['begin_submission', 'create_submission'] as $method) {
                try {
                    (new snapshot_service())->$method($this->instance, $workspace, $context, (int) $person->id);
                    $this->fail("$who: $method");
                } catch (\moodle_exception $e) {
                    $this->assertSame('error:workspacearchived', $e->errorcode, "$who: $method");
                }
            }
        }
        $this->assertSame($before, $this->stored());
        $this->assertDebuggingNotCalled();

        // It can still be read by whom it belongs to and by graders, and by nobody new. The
        // groups in this activity may look at each other's maps.
        $readers = array_keys(array_filter(
            $this->people,
            fn(\stdClass $person): bool => access::can_view_workspace($this->instance, $context, $workspace, (int) $person->id)
        ));
        $this->assertSame(match ($old) {
            workspace_service::MODE_INDIVIDUAL => ['owner', 'tutor', 'teacher', 'admin'],
            workspace_service::MODE_GROUP => ['owner', 'peer', 'other', 'tutor', 'teacher', 'admin', 'guest'],
            workspace_service::MODE_COURSE => ['tutor', 'teacher', 'admin'],
        }, $readers);

        // The activity itself goes on with a map of the new kind.
        $this->setUser($this->people['owner']);
        $fresh = external\get_workspace::execute((int) $this->instance->cmid);
        $this->assertNotEquals($wsid, $fresh['workspaceid']);

        // Back again, everything works as before.
        $this->switch_to($old);
        foreach (self::changes() as $function => $args) {
            $reply = $this->call($function, $wsid, $args);
            $this->assertFalse($reply['error'], $function . json_encode($reply['exception'] ?? null));
        }
        $this->assertSame(1, $DB->count_records('vimipad_snapshot', ['workspaceid' => $wsid]));
        $this->assertSame(1, $DB->count_records('vimipad_journalentry', ['workspaceid' => $wsid]));
        $this->assertSame(2, count($this->getDebuggingMessages()));
        $this->resetDebugging();
    }

    /**
     * A submission by all is for the maps of groups. Neither looking at it nor any of its
     * steps makes a map or touches one of another kind.
     *
     * @dataProvider change_provider
     * @param int $old The mode in which the map was made.
     * @param int $new The mode afterwards.
     */
    public function test_a_vote_needs_the_map_of_a_group(int $old, int $new): void {
        global $DB;
        $wsid = $this->prepare($old);
        $context = \context_module::instance($this->instance->cmid);
        $DB->set_field('vimipad', 'requireallteamsubmit', 1, ['id' => $this->instance->id]);
        $this->instance->requireallteamsubmit = 1;
        $this->switch_to($new);
        $workspace = $DB->get_record('vimipad_workspace', ['id' => $wsid]);
        $before = $this->stored();
        $group = $new === workspace_service::MODE_GROUP;
        foreach (['start', 'confirm', 'cancel'] as $step) {
            try {
                (new consensus_service())->$step($this->instance, $workspace, $context, (int) $this->people['owner']->id);
                $this->fail($step);
            } catch (\moodle_exception $e) {
                $this->assertSame('error:noconsensus', $e->errorcode, $step);
            }
        }
        foreach (['get', 'confirm', 'cancel', 'start'] as $step) {
            $this->setUser($this->people['owner']);
            $function = $step . '_consensus' . ($step === 'get' ? '_status' : '');
            $_POST['sesskey'] = sesskey();
            $reply = external_api::call_external_function("mod_vimipad_$function", ['cmid' => $this->instance->cmid], true);
            $this->assertSame(!$group || in_array($step, ['confirm', 'cancel']), $reply['error'], $function);
            if (!$group || $step === 'get') {
                $this->assertSame($before, $this->stored(), $function);
            }
            if (!$group) {
                $this->assertSame('error:noconsensus', $reply['exception']->errorcode, $function);
            }
        }
        $this->assertEquals($workspace, $DB->get_record('vimipad_workspace', ['id' => $wsid]));
        $this->assertSame(0, $DB->count_records('vimipad_submissionintent', ['workspaceid' => $wsid]));
        $this->resetDebugging();
    }

    /**
     * Without this setting there is no vote, not even to look at, and no map comes of asking.
     */
    public function test_looking_at_a_vote_changes_nothing(): void {
        global $DB;
        $this->prepare(workspace_service::MODE_GROUP);
        $DB->delete_records('vimipad_workspace');
        $status = function (string $who, int $group): string {
            $this->setUser($this->people[$who]);
            $_POST['sesskey'] = sesskey();
            $reply = external_api::call_external_function('mod_vimipad_get_consensus_status', [
                'cmid' => $this->instance->cmid, 'groupid' => $group,
            ], true);
            return $reply['error']
                ? $reply['exception']->errorcode
                : $reply['data']['state'] . '/' . count($reply['data']['members']);
        };
        $this->assertSame('error:noconsensus', $status('owner', $this->groups[0]));
        $DB->set_field('vimipad', 'requireallteamsubmit', 1, ['id' => $this->instance->id]);
        $before = $this->stored();
        $open = consensus_service::STATE_OPEN;
        $this->assertSame("$open/2", $status('owner', $this->groups[0]));
        $this->assertSame("$open/2", $status('owner', 0));
        $this->assertSame("$open/1", $status('other', 0));
        $this->assertSame("$open/2", $status('teacher', $this->groups[0]));
        // Whose names these are is nobody else's business, though the map may be open to all.
        $this->assertSame('error:notingroup', $status('other', $this->groups[0]));
        $this->assertNotSame("$open/2", $status('guest', $this->groups[0]));
        groups_remove_member($this->groups[1], $this->people['other']->id);
        $this->assertSame('error:notingroup', $status('other', 0));
        $DB->set_field('course_modules', 'groupmode', SEPARATEGROUPS, ['id' => $this->instance->cmid]);
        rebuild_course_cache($this->instance->course, true);
        $this->assertSame('error:nogroup', $status('other', 0));
        $this->assertSame($before, $this->stored());
    }

    /**
     * Consent names the state of the map it is given for. Whoever sends an old one is told
     * so, and nothing is stored.
     */
    public function test_consent_to_an_old_state(): void {
        global $DB;
        $wsid = $this->prepare(workspace_service::MODE_GROUP);
        $DB->set_field('vimipad', 'requireallteamsubmit', 1, ['id' => $this->instance->id]);
        $send = function (string $who, string $step, array $args): string {
            $this->setUser($this->people[$who]);
            $_POST['sesskey'] = sesskey();
            $reply = external_api::call_external_function("mod_vimipad_{$step}_consensus", [
                'cmid' => $this->instance->cmid, 'groupid' => $this->groups[0],
            ] + $args, true);
            return $reply['error'] ? $reply['exception']->errorcode : '';
        };
        $votes = fn(): int => $DB->count_records('vimipad_submissionintent', ['workspaceid' => $wsid]);
        $this->assertSame('error:consensuschanged', $send('owner', 'start', ['revision' => 0]));
        $this->assertSame(0, $votes());
        $this->assertSame('', $send('owner', 'start', ['revision' => 1]));
        $this->assertSame('error:consensuschanged', $send('peer', 'confirm', ['revision' => 0]));
        $this->assertSame(1, $votes());
        $this->assertSame(0, $DB->count_records('vimipad_snapshot'));
        $this->assertSame('', $send('peer', 'confirm', ['revision' => 1]));
        $this->assertSame(1, $DB->count_records('vimipad_snapshot', ['workspaceid' => $wsid]));
    }

    /**
     * A guest gets no map of their own, whatever the guest role may do.
     */
    public function test_no_map_for_a_guest(): void {
        global $DB;
        $this->prepare(workspace_service::MODE_COURSE);
        $context = \context_module::instance($this->instance->cmid);
        $role = (int) $DB->get_field('role', 'id', ['shortname' => 'guest']);
        foreach (['mod/vimipad:editown', 'mod/vimipad:editgroup'] as $right) {
            assign_capability($right, CAP_ALLOW, $role, $context->id, true);
        }
        $this->setGuestUser();
        $before = $this->stored();
        foreach ([workspace_service::MODE_COURSE, workspace_service::MODE_INDIVIDUAL] as $mode) {
            $this->switch_to($mode);
            try {
                (new workspace_service())->get_or_create_for_user($this->instance, $context, (int) guest_user()->id, null);
                $this->fail('A map for a guest.');
            } catch (\moodle_exception $e) {
                $this->assertSame('error:guestnoedit', $e->errorcode);
            }
        }
        $this->switch_to(workspace_service::MODE_COURSE);
        $this->assertSame($before, $this->stored());
    }

    /**
     * Who may look at the map of another group gets it to look at, never to edit.
     */
    public function test_no_map_of_another_group(): void {
        global $DB;
        $this->prepare(workspace_service::MODE_GROUP);
        $DB->set_field('vimipad', 'allowcrossgroupedit', 0, ['id' => $this->instance->id]);
        $this->instance->allowcrossgroupedit = 0;
        $context = \context_module::instance($this->instance->cmid);
        $before = $this->stored();
        $other = (int) $this->people['other']->id;
        $this->setUser($other);
        $found = (new workspace_service())->find_existing_for_user($this->instance, $context, $other, $this->groups[0]);
        $this->assertNotNull($found);
        try {
            (new workspace_service())->get_or_create_for_user($this->instance, $context, $other, $this->groups[0]);
            $this->fail('A foreign map to edit.');
        } catch (\moodle_exception $e) {
            $this->assertSame('error:notingroup', $e->errorcode);
        }
        $this->assertSame($before, $this->stored());
    }

    /**
     * What is neither one person's nor a group's nor everybody's map is nobody's.
     */
    public function test_a_map_that_fits_no_kind(): void {
        $this->prepare(workspace_service::MODE_COURSE);
        $context = \context_module::instance($this->instance->cmid);
        $admin = (int) get_admin()->id;
        $odd = (object) ['id' => 1, 'userid' => 5, 'groupid' => $this->groups[0], 'locked' => 0];
        foreach ([0, 1, 2, 3] as $mode) {
            $this->instance->collaborationmode = $mode;
            $this->assertNull(access::kind($odd));
            $this->assertFalse(access::is_current($this->instance, $odd));
            $this->assertFalse(access::can_view_workspace($this->instance, $context, $odd, $admin));
        }
        // An unknown mode makes no map.
        $this->expectException(\coding_exception::class);
        (new workspace_service())->get_or_create_for_user($this->instance, $context, $admin, null);
    }
}
