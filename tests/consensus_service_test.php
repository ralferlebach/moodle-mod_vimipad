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

use mod_vimipad\local\lock\workspace_writelock;
use mod_vimipad\local\service\consensus_service;
use mod_vimipad\local\service\import_service;
use mod_vimipad\local\service\layout_service;
use mod_vimipad\local\service\operation_service;
use mod_vimipad\local\service\snapshot_service;

/**
 * Tests for the group-consensus submission state machine.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_vimipad\local\service\consensus_service
 * @covers     \mod_vimipad\local\service\layout_service
 * @covers     \mod_vimipad\local\service\operation_service
 * @covers     \mod_vimipad\local\service\snapshot_service
 */
final class consensus_service_test extends \advanced_testcase {
    /** @var \stdClass The activity instance. */
    private $instance;

    /** @var \context_module The module context. */
    private $context;

    /** @var \stdClass The group workspace. */
    private $workspace;

    /** @var int First member id. */
    private $u1;

    /** @var int Second member id. */
    private $u2;

    /**
     * Build a group activity with consensus, two members and a group workspace.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        global $DB;

        $course = $this->getDataGenerator()->create_course();
        $this->instance = $this->getDataGenerator()->create_module('vimipad', [
            'course' => $course->id, 'collaborationmode' => 1, 'requireallteamsubmit' => 1,
        ]);
        $this->context = \context_module::instance($this->instance->cmid);

        $user1 = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $user2 = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->u1 = (int) $user1->id;
        $this->u2 = (int) $user2->id;

        $group = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        groups_add_member($group, $user1);
        groups_add_member($group, $user2);

        $now = time();
        $wsid = $DB->insert_record('vimipad_workspace', (object) [
            'vimipadid' => $this->instance->id, 'userid' => null, 'groupid' => $group->id,
            'currentrevision' => 1, 'locked' => 0, 'timecreated' => $now, 'timemodified' => $now,
        ]);
        $this->workspace = $DB->get_record('vimipad_workspace', ['id' => $wsid], '*', MUST_EXIST);
    }

    /**
     * open -> voting -> submitted across start and the final confirmation.
     *
     * @return void
     */
    public function test_full_flow(): void {
        global $DB;
        $service = new consensus_service();

        $this->assertSame(consensus_service::STATE_OPEN, $service->state($this->workspace));

        $service->start($this->instance, $this->workspace, $this->context, $this->u1, $this->token());
        $this->assertSame(consensus_service::STATE_VOTING, $service->state($this->workspace));

        $status = $service->get_status($this->instance, $this->workspace, $this->context);
        $confirmed = [];
        foreach ($status['members'] as $member) {
            $confirmed[$member['userid']] = $member['confirmed'];
        }
        $this->assertTrue($confirmed[$this->u1]);
        $this->assertFalse($confirmed[$this->u2]);
        $this->assertSame($this->u1, $status['startedby']);

        $result = $service->confirm($this->instance, $this->workspace, $this->context, $this->u2, $this->token());
        $this->assertSame(consensus_service::STATE_SUBMITTED, $result['state']);
        $this->assertGreaterThan(0, $result['snapshotid']);
        $this->assertSame(1, (int) $DB->get_field('vimipad_workspace', 'locked', ['id' => $this->workspace->id]));
        $this->assertSame(0, $DB->count_records('vimipad_submissionintent', ['workspaceid' => $this->workspace->id]));
    }

    /**
     * Cancelling clears confirmations and returns to open.
     *
     * @return void
     */
    public function test_cancel_returns_to_open(): void {
        global $DB;
        $service = new consensus_service();

        $service->start($this->instance, $this->workspace, $this->context, $this->u1, $this->token());
        $service->cancel($this->instance, $this->workspace, $this->context, $this->u2, $this->token());

        $this->assertSame(consensus_service::STATE_OPEN, $service->state($this->workspace));
        $this->assertSame(0, $DB->count_records('vimipad_submissionintent', ['workspaceid' => $this->workspace->id]));
    }

    /**
     * Starting twice is rejected.
     *
     * @return void
     */
    public function test_start_twice_rejected(): void {
        $service = new consensus_service();
        $service->start($this->instance, $this->workspace, $this->context, $this->u1, $this->token());

        $this->expectException(\moodle_exception::class);
        $service->start($this->instance, $this->workspace, $this->context, $this->u2, $this->token());
    }

    /**
     * Confirming without a process under way is rejected.
     *
     * @return void
     */
    public function test_confirm_without_start_rejected(): void {
        $service = new consensus_service();

        $this->expectException(\moodle_exception::class);
        $service->confirm($this->instance, $this->workspace, $this->context, $this->u1, $this->token());
    }

    /**
     * A user who is not a submitting group member cannot take part.
     *
     * @return void
     */
    public function test_non_member_rejected(): void {
        $service = new consensus_service();
        $stranger = $this->getDataGenerator()->create_user();

        $this->expectException(\moodle_exception::class);
        $service->start($this->instance, $this->workspace, $this->context, (int) $stranger->id, $this->token());
    }

    /**
     * The vote is no way around what the activity asks of a map: neither starting nor
     * the last confirmation submits one that falls short, and nothing stays locked.
     *
     * @return void
     */
    public function test_constraints_hold_for_the_vote(): void {
        global $DB;
        $service = new consensus_service();
        // As the settings are now, not as they were when the page was opened.
        $require = fn(int $nodes) => $DB->set_field('vimipad', 'minnodes', $nodes, ['id' => $this->instance->id]);

        $require(1);
        $this->assertSame('error:constraintsnotmet', $this->attempt('start', $this->u1));
        $this->assertSame(consensus_service::STATE_OPEN, $service->state($this->workspace));

        $require(0);
        $this->assertSame('', $this->attempt('start', $this->u1));
        $require(1);
        $this->assertSame('error:constraintsnotmet', $this->attempt('confirm', $this->u2));
        $this->assertSame(0, $DB->count_records('vimipad_snapshot'));

        $DB->insert_record('vimipad_node', (object) [
            'workspaceid' => $this->workspace->id, 'stableid' => 'node_aaaaaaaaaaaa', 'type' => 'concept', 'label' => 'Cell',
            'contentformat' => FORMAT_HTML, 'timecreated' => 1, 'timemodified' => 1, 'deleted' => 0,
        ]);
        $this->assertSame('', $this->attempt('confirm', $this->u2));
        $this->assertSame(1, $DB->count_records('vimipad_snapshot', ['workspaceid' => $this->workspace->id]));
    }

    /**
     * Whoever cannot take part any more is not waited for.
     *
     * @return void
     */
    public function test_a_suspended_member_does_not_block_the_group(): void {
        global $DB;
        $service = new consensus_service();
        $courseid = $this->instance->course;
        $enrol = $DB->get_field('enrol', 'id', ['courseid' => $courseid, 'enrol' => 'manual'], MUST_EXIST);
        $DB->set_field('user_enrolments', 'status', ENROL_USER_SUSPENDED, ['enrolid' => $enrol, 'userid' => $this->u2]);

        $status = $service->get_status($this->instance, $this->workspace, $this->context);
        $this->assertSame([$this->u1], array_column($status['members'], 'userid'));
        try {
            $service->start($this->instance, $this->workspace, $this->context, $this->u2, $this->token());
            $this->fail('A suspended member started the vote.');
        } catch (\moodle_exception $e) {
            $this->assertSame('error:notgroupmember', $e->errorcode);
        }
        $result = $service->start($this->instance, $this->workspace, $this->context, $this->u1, $this->token());
        $this->assertSame(consensus_service::STATE_SUBMITTED, $result['state']);
    }

    /**
     * What somebody sees who looks at the map now.
     *
     * @return string The state token.
     */
    private function token(): string {
        global $DB;
        return consensus_service::state_token(
            $DB->get_record('vimipad', ['id' => $this->instance->id], '*', MUST_EXIST),
            $DB->get_record('vimipad_workspace', ['id' => $this->workspace->id], '*', MUST_EXIST)
        );
    }

    /**
     * Agree or cancel, and say how it went.
     *
     * @param string $step What to do.
     * @param int $userid Who does it.
     * @param string|null $seen What they have seen, or null for what there is now.
     * @return string The error, or ''.
     */
    private function attempt(string $step, int $userid, ?string $seen = null): string {
        try {
            (new consensus_service())->$step($this->instance, $this->workspace, $this->context, $userid, $seen ?? $this->token());
            return '';
        } catch (\moodle_exception $e) {
            return $e->errorcode;
        }
    }

    /**
     * Who has agreed.
     *
     * @return int[]
     */
    private function agreed(): array {
        global $DB;
        return array_map('intval', array_values($DB->get_fieldset_select(
            'vimipad_submissionintent',
            'userid',
            'workspaceid = ? ORDER BY userid',
            [$this->workspace->id]
        )));
    }

    /**
     * Agreement is to one state of the map. A change by whatever way takes all of it back,
     * so nothing is handed in that somebody has not seen.
     */
    public function test_a_change_takes_the_agreement_back(): void {
        global $DB;
        $this->preventResetByRollback();
        $this->setUser($this->u1);
        $wsid = (int) $this->workspace->id;
        $revision = fn(): int => (int) $DB->get_field('vimipad_workspace', 'currentrevision', ['id' => $wsid]);
        $document = '{"generator":"mod_vimipad","formatversion":1,"data":'
            . '{"nodes":[{"stableid":"node_bbbbbbbbbbbb","label":"Ice"}]}}';
        $edit = fn(string $type, array $payload): array
            => (new operation_service())->apply($wsid, $revision(), $type, $payload, $this->u2);
        $changes = [
            'edit' => fn() => $edit('node_create', ['type' => 'concept', 'label' => 'New']),
            'import' => fn() => (new import_service())->import_json($document, $this->workspace, $this->u2, 'append'),
        ];
        foreach ($changes as $name => $change) {
            $this->assertSame('', $this->attempt('start', $this->u1), $name);
            $seen = $this->token();
            $before = $revision();
            $change();
            $this->assertGreaterThan($before, $revision());
            $this->assertSame([], $this->agreed(), $name);
            // The last member still has the old page open.
            $this->assertSame('error:consensusnotvoting', $this->attempt('confirm', $this->u2, $seen), $name);
            $this->assertSame('error:consensusnotvoting', $this->attempt('confirm', $this->u2), $name);
            $this->assertSame('error:consensuschanged', $this->attempt('start', $this->u2, $seen), $name);
            $this->assertSame([], $this->agreed(), $name);
            $this->assertSame(0, $DB->count_records('vimipad_snapshot'));
        }

        // An edit that is refused changes nothing, so the agreement stands.
        $this->assertSame('', $this->attempt('start', $this->u1));
        try {
            (new operation_service())->apply($wsid, $revision(), 'node_update', ['stableid' => 'node_cccccccccccc'], $this->u2);
            $this->fail('There is no such node.');
        } catch (\moodle_exception $e) {
            $this->assertSame([$this->u1], $this->agreed());
        }
        $this->assertSame('', $this->attempt('confirm', $this->u2));
        $this->assertSame($revision(), (int) $DB->get_field('vimipad_snapshot', 'revision', ['workspaceid' => $wsid]));
        // Too late for everything else, and nothing of it is left behind.
        foreach (['start', 'confirm', 'cancel'] as $step) {
            $this->assertNotSame('', $this->attempt($step, $this->u1), $step);
        }
        $this->assertSame([], $this->agreed());
        $this->assertSame(1, $DB->count_records('vimipad_snapshot'));
    }

    /**
     * To move something about is no change of the map, unless it gets into another container.
     */
    public function test_moving_into_a_container_is_a_change(): void {
        global $DB;
        $wsid = (int) $this->workspace->id;
        $service = new operation_service();
        $node = $service->apply($wsid, 1, 'node_create', ['type' => 'concept', 'label' => 'A'], $this->u1)['stableid'];
        $service->apply($wsid, 2, 'container_create', [
            'type' => 'group', 'label' => 'Box', 'geometryjson' => '{"x":0,"y":0,"w":400,"h":300}',
        ], $this->u1);
        $move = fn(int $x) => (new layout_service())->save($wsid, 'conceptmap', json_encode([
            'v' => 1, 'pos' => [$node => ['x' => $x, 'y' => 700]], 'size' => new \stdClass(),
        ]), '', $this->u2);
        $inside = fn() => (new layout_service())->save($wsid, 'conceptmap', json_encode([
            'v' => 1, 'pos' => [$node => ['x' => 100, 'y' => 100]], 'size' => new \stdClass(),
        ]), '', $this->u2);
        $move(900);
        $outside = $this->token();
        $this->assertSame('', $this->attempt('start', $this->u1));
        $move(950);
        $this->assertSame([$this->u1], $this->agreed());
        $inside();
        $this->assertSame([], $this->agreed());
        // The revision is the same, and yet it is another map.
        $this->assertSame(3, (int) $DB->get_field('vimipad_workspace', 'currentrevision', ['id' => $wsid]));
        $this->assertSame('error:consensuschanged', $this->attempt('start', $this->u2, $outside));
        $this->assertSame([], $this->agreed());
        $this->assertSame('', $this->attempt('start', $this->u1));
        $inside();
        $this->assertSame([$this->u1], $this->agreed());
        $move(900);
        $this->assertSame([], $this->agreed());
        $this->assertSame(0, $DB->count_records('vimipad_snapshot'));
    }

    /**
     * What a step is bound to: without it, with something else, or with what it was before
     * there is none, and nothing is stored. Moving things about leaves it as it is.
     */
    public function test_every_step_names_what_was_seen(): void {
        global $DB;
        $wsid = (int) $this->workspace->id;
        $node = (new operation_service())
            ->apply($wsid, 1, 'node_create', ['type' => 'concept', 'label' => 'A'], $this->u1)['stableid'];
        $move = fn(int $x) => (new layout_service())->save($wsid, 'conceptmap', json_encode([
            'v' => 1, 'pos' => [$node => ['x' => $x, 'y' => 7]], 'size' => new \stdClass(),
        ]), '', $this->u2);
        $open = $this->token();
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $open);
        $refused = function (string $step, int $userid, array $agreed, string ...$seen): void {
            foreach ($seen as $token) {
                $this->assertSame('error:consensuschanged', $this->attempt($step, $userid, $token), "$step $token");
                $this->assertSame($agreed, $this->agreed(), "$step $token");
            }
        };
        $none = ['', '0', '-1', '2', strtoupper($open), str_repeat('0', 64)];
        $refused('start', $this->u1, [], ...$none);
        $move(10);
        $this->assertSame($open, $this->token());
        $this->assertSame('', $this->attempt('start', $this->u1, $open));

        // Another process is another matter, though the map is the same.
        $first = $this->token();
        $refused('confirm', $this->u2, [$this->u1], $open, ...$none);
        $refused('cancel', $this->u2, [$this->u1], $open, ...$none);
        $refused('submit', $this->u2, [$this->u1], $open, ...$none);
        $move(20);
        $this->assertSame('', $this->attempt('cancel', $this->u2, $first));
        $this->assertSame($open, $this->token());
        $this->assertSame('', $this->attempt('submit', $this->u2, $open));
        $this->assertSame([$this->u2], $this->agreed());
        $refused('confirm', $this->u1, [$this->u2], $first);
        $refused('cancel', $this->u1, [$this->u2], $first);

        // Neither is the same map in another activity.
        $other = clone $this->instance;
        $other->id = 0;
        $this->assertNotSame($this->token(), consensus_service::state_token($other, $this->workspace));
        $this->assertSame(0, $DB->count_records('vimipad_snapshot'));
        $this->assertSame('', $this->attempt('submit', $this->u1));
        $this->assertSame(1, $DB->count_records('vimipad_snapshot', ['workspaceid' => $wsid]));
    }

    /**
     * If the last confirmation cannot hand the map in, it has not been given either. And if
     * a layout cannot be stored, the consent to the map as it was stands.
     */
    public function test_all_or_nothing(): void {
        global $CFG, $DB;
        $this->preventResetByRollback();
        require_once(__DIR__ . '/fixtures/impatient_lock_factory.php');
        $CFG->lock_factory = fixtures\impatient_lock_factory::class;
        $wsid = (int) $this->workspace->id;
        $this->assertSame('', $this->attempt('start', $this->u1));
        $cm = $DB->get_record('course_modules', ['id' => $this->instance->cmid]);
        // The map cannot be handed in once this is gone, and it goes after all has been checked.
        fixtures\impatient_lock_factory::$holding["write_$wsid"]
            = fn() => $DB->delete_records('course_modules', ['id' => $cm->id]);
        $seen = $this->token();
        $this->assertNotSame('', $this->attempt('confirm', $this->u2, $seen));
        $DB->insert_record_raw('course_modules', $cm, false, false, true);
        $this->assertSame([$this->u1], $this->agreed());
        $this->assertSame(0, $DB->count_records('vimipad_snapshot'));
        $this->assertSame('0', $DB->get_field('vimipad_workspace', 'locked', ['id' => $wsid]));

        $layout = new layout_service();
        $store = new \ReflectionMethod($layout, 'save_and_withdraw');
        try {
            $store->invoke($layout, $wsid, 'conceptmap', function () use ($layout, $wsid): void {
                $layout->save_locked($wsid, 'conceptmap', '{"v":1,"pos":{},"size":{}}', '', $this->u2, 'replace');
                throw new \moodle_exception('error');
            });
            $this->fail('This cannot be stored.');
        } catch (\moodle_exception $e) {
            $this->assertSame('error', $e->errorcode);
        }
        $this->assertSame(0, $DB->count_records('vimipad_layout'));
        $this->assertSame([$this->u1], $this->agreed());

        // Nothing stays locked, and nobody has to look at the map again.
        $this->assertSame('', $this->attempt('confirm', $this->u2, $seen));
        $this->assertSame(1, $DB->count_records('vimipad_snapshot', ['workspaceid' => $wsid]));
    }

    /**
     * If all have to agree by the time it is their turn, nobody submits alone.
     */
    public function test_agreeing_becomes_necessary(): void {
        global $CFG, $DB;
        require_once(__DIR__ . '/fixtures/impatient_lock_factory.php');
        $CFG->lock_factory = fixtures\impatient_lock_factory::class;
        $setting = fn(int $value) => $DB->set_field('vimipad', 'requireallteamsubmit', $value, ['id' => $this->instance->id]);
        $submit = fn(): array => (new snapshot_service())
            ->create_submission($this->instance, $this->workspace, $this->context, $this->u1);
        $setting(0);
        $this->instance->requireallteamsubmit = 0;
        fixtures\impatient_lock_factory::$waiting["write_{$this->workspace->id}"] = fn() => $setting(1);
        try {
            $submit();
            $this->fail('Submitted alone.');
        } catch (\moodle_exception $e) {
            $this->assertSame('error:consensuschanged', $e->errorcode);
        }
        $this->assertSame([0, 0], [$DB->count_records('vimipad_snapshot'), $DB->count_records('vimipad_submissionintent')]);
        $setting(0);
        $this->assertSame(0, $submit()['pending']);
    }

    /**
     * Another form of the map has another layout, and so other elements in its containers.
     */
    public function test_another_form_takes_the_agreement_back(): void {
        global $DB;
        $data = fn(array $changes): \stdClass => (object) ($changes
            + ['instance' => $this->instance->id, 'coursemodule' => $this->instance->cmid]
            + (array) $DB->get_record('vimipad', ['id' => $this->instance->id]));
        $this->assertSame('', $this->attempt('start', $this->u1));
        vimipad_update_instance($data(['name' => 'Another name']));
        $this->assertSame([$this->u1], $this->agreed());
        $seen = $this->token();
        vimipad_update_instance($data(['defaultprofile' => 'flow']));
        $this->assertSame([], $this->agreed());
        $this->assertSame('error:consensuschanged', $this->attempt('submit', $this->u2, $seen));
    }

    /**
     * Every step waits for the one under way, and looks at the map only then.
     */
    public function test_one_step_at_a_time(): void {
        global $CFG, $DB;
        // These locks exclude everybody, the same process included.
        require_once(__DIR__ . '/fixtures/impatient_lock_factory.php');
        $CFG->lock_factory = fixtures\impatient_lock_factory::class;
        $wsid = (int) $this->workspace->id;
        $busy = function (string $step, int $userid) use ($wsid): void {
            $lock = workspace_writelock::acquire($wsid);
            try {
                $before = $this->agreed();
                $this->assertSame('error:workspacelocked', $this->attempt($step, $userid), $step);
                $this->assertSame($before, $this->agreed(), $step);
            } finally {
                $lock->release();
            }
        };
        $busy('start', $this->u1);
        $this->assertSame('', $this->attempt('start', $this->u1));
        $busy('confirm', $this->u2);
        $busy('cancel', $this->u2);
        $this->assertSame('', $this->attempt('cancel', $this->u2));
        // Moving takes the same turn, vote or not: one could begin meanwhile.
        $lock = workspace_writelock::acquire($wsid);
        try {
            (new layout_service())->save($wsid, 'conceptmap', '{"v":1,"pos":{},"size":{}}', '', $this->u2);
            $this->fail('Moved in between.');
        } catch (\moodle_exception $e) {
            $this->assertSame('error:workspacelocked', $e->errorcode);
        } finally {
            $lock->release();
        }
        $this->assertSame('error:consensusnotvoting', $this->attempt('cancel', $this->u2));
        $this->assertSame(0, $DB->count_records('vimipad_layout'));
    }
}
