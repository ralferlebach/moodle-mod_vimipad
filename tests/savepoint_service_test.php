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
use mod_vimipad\external\get_history;
use mod_vimipad\external\save_layout;
use mod_vimipad\local\service\consensus_service;
use mod_vimipad\local\service\layout_history;
use mod_vimipad\local\service\savepoint_service;
use mod_vimipad\local\service\snapshot_service;
use mod_vimipad\local\service\workspace_service;
use stdClass;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/fixtures/failing_database.php');

/**
 * Interim states and submissions, and the history between them.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_vimipad\local\service\savepoint_service
 * @covers     \mod_vimipad\local\service\history_service
 * @covers     \mod_vimipad\external\get_history
 */
final class savepoint_service_test extends \advanced_testcase {
    /** @var stdClass The course. */
    private stdClass $course;

    /** @var stdClass The activity. */
    private stdClass $instance;

    /** @var \context_module Its context. */
    private \context_module $context;

    /** @var stdClass[] Two learners who work together, a teacher, and a learner of another group. */
    private array $people;

    /** @var int The map. */
    private int $workspaceid;

    /**
     * A course with people. The activity comes with prepare().
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course(['enablecompletion' => 1]);
        $this->people = [
            'ada' => $gen->create_and_enrol($this->course, 'student', ['firstname' => 'Ada', 'lastname' => 'Lovelace']),
            'ben' => $gen->create_and_enrol($this->course, 'student', ['firstname' => 'Ben', 'lastname' => 'Hur']),
            'teacher' => $gen->create_and_enrol($this->course, 'editingteacher'),
            'other' => $gen->create_and_enrol($this->course, 'student'),
        ];
    }

    /**
     * An activity with a map that belongs to one person, a group or the course.
     *
     * @param int $mode The kind of collaboration.
     * @param array $more Settings of the activity.
     */
    private function prepare(int $mode = workspace_service::MODE_INDIVIDUAL, array $more = []): void {
        $gen = $this->getDataGenerator();
        $this->instance = $gen->create_module('vimipad', $more + [
            'course' => $this->course->id, 'collaborationmode' => $mode, 'grade' => 100,
            'completion' => COMPLETION_TRACKING_AUTOMATIC, 'completionsubmit' => 1,
        ]);
        $this->context = \context_module::instance($this->instance->cmid);
        $groupid = null;
        if ($mode === workspace_service::MODE_GROUP) {
            $groupid = (int) $gen->create_group(['courseid' => $this->course->id])->id;
            groups_add_member($groupid, $this->people['ada']->id);
            groups_add_member($groupid, $this->people['ben']->id);
        }
        $this->setUser($this->people['ada']);
        $this->workspaceid = (int) (new workspace_service())
            ->get_or_create_for_user($this->instance, $this->context, (int) $this->people['ada']->id, $groupid)->id;
    }

    /**
     * The map as it is in the database.
     *
     * @return stdClass
     */
    private function workspace(): stdClass {
        global $DB;
        return $DB->get_record('vimipad_workspace', ['id' => $this->workspaceid], '*', MUST_EXIST);
    }

    /**
     * Add a concept.
     *
     * @param string $id Its id, as a single letter.
     * @param int $x Its place, if it gets one.
     */
    private function add(string $id, int $x = 0): void {
        apply_operation::execute(
            $this->instance->cmid,
            $this->workspaceid,
            (int) $this->workspace()->currentrevision,
            'node_create',
            json_encode(['stableid' => "node_00000000000$id", 'type' => 'concept', 'label' => strtoupper($id)])
        );
        if ($x) {
            $this->move($id, $x);
        }
    }

    /**
     * Move a concept.
     *
     * @param string $id Its id.
     * @param int $x Its place.
     */
    private function move(string $id, int $x): void {
        save_layout::execute(
            $this->instance->cmid,
            $this->workspaceid,
            json_encode(['v' => 1, 'pos' => ["node_00000000000$id" => ['x' => $x, 'y' => 0]]]),
            '',
            'merge'
        );
    }

    /**
     * Keep the present state.
     *
     * @param string $who Who.
     * @param string $requestid The form.
     * @return stdClass The record.
     */
    private function keep(string $who = 'ada', string $requestid = ''): stdClass {
        return (new savepoint_service())->keep(
            $this->workspace(),
            $this->instance->defaultprofile,
            (int) $this->people[$who]->id,
            savepoint_service::position($this->workspace(), $this->instance->defaultprofile),
            $requestid ?: random_string(32)
        );
    }

    /**
     * Hand in the map.
     *
     * @param string $who Who.
     * @return stdClass|null The submission.
     */
    private function submit(string $who = 'ada'): ?stdClass {
        return (new snapshot_service())->create_submission(
            $this->instance,
            $this->workspace(),
            $this->context,
            (int) $this->people[$who]->id,
            consensus_service::state_token($this->instance, $this->workspace())
        )['snapshot'];
    }

    /**
     * Ask for the history.
     *
     * @param mixed ...$args What follows the map.
     * @return array
     */
    private function history(...$args): array {
        return external_api::clean_returnvalue(
            get_history::execute_returns(),
            get_history::execute($this->instance->cmid, $this->workspaceid, ...$args)
        );
    }

    /**
     * What keeping a state must not touch.
     *
     * @return array
     */
    private function rest(): array {
        global $DB;
        $counts = [];
        foreach (
            ['vimipad_snapshot', 'vimipad_operation', 'vimipad_layouthist', 'vimipad_grade', 'vimipad_submissionintent',
                'grade_grades', 'course_modules_completion', 'vimipad_journalentry'] as $table
        ) {
            $counts[$table] = $DB->count_records($table);
        }
        return $counts + ['workspace' => $this->workspace()];
    }

    /**
     * Expect an error.
     *
     * @param string $code The error.
     * @param callable $way What causes it.
     */
    private function refused(string $code, callable $way): void {
        try {
            $way();
            $this->fail("Not refused: $code");
        } catch (\moodle_exception $e) {
            $this->assertSame($code, $e->errorcode);
        }
    }

    /**
     * Every kind of map.
     *
     * @return array
     */
    public static function modes(): array {
        return [
            'of a person' => [workspace_service::MODE_INDIVIDUAL], 'of a group' => [workspace_service::MODE_GROUP],
            'of the course' => [workspace_service::MODE_COURSE],
        ];
    }

    /**
     * An interim state is no submission, in any respect.
     *
     * @dataProvider modes
     * @param int $mode The kind of collaboration.
     */
    public function test_keeping_changes_nothing_else(int $mode): void {
        global $DB;

        $this->prepare($mode);
        $this->add('a', 10);
        $before = $this->rest();
        $sink = $this->redirectEvents();
        $messages = $this->redirectMessages();
        $record = $this->keep();
        $this->assertEquals($before, $this->rest());
        $this->assertCount(0, $sink->get_events());
        $this->assertCount(0, $messages->get_messages());
        $this->assertSame(1, $DB->count_records('vimipad_savepoint'));
        $state = json_decode($record->statejson, true);
        $this->assertSame(['A'], array_column($state['nodes'], 'label'));
        $this->assertSame(10, $state['layout']['pos']['node_00000000000a']['x']);
        $this->assertNull($this->workspace()->submittedsnapshotid);
        // The map can still be worked on and handed in, once.
        $this->add('b', 20);
        $snapshot = $this->submit();
        $this->assertNotNull($snapshot);
        $this->assertSame(1, $DB->count_records('vimipad_snapshot'));
        $this->assertSame(1, (int) $this->workspace()->locked);
        $this->refused('error:workspacelocked', fn() => $this->keep());
    }

    /**
     * Handing in needs no interim state. The submission holds the arrangement and who it counts for.
     *
     * @dataProvider modes
     * @param int $mode The kind of collaboration.
     */
    public function test_handing_in_directly(int $mode): void {
        global $DB;

        $this->prepare($mode);
        $this->add('a', 10);
        $this->move('a', 30);
        $snapshot = $this->submit();
        $stored = $DB->get_record('vimipad_snapshot', ['id' => $snapshot->id], '*', MUST_EXIST);
        $this->assertSame(0, $DB->count_records('vimipad_savepoint'));
        $this->assertSame(1, (int) $stored->revision);
        $this->assertSame(
            layout_history::newest_id($this->workspaceid, $this->instance->defaultprofile),
            (int) $stored->layouthistid
        );
        $this->assertSame(30, json_decode($stored->snapshotjson, true)['layout']['pos']['node_00000000000a']['x']);
        if ($mode === workspace_service::MODE_GROUP) {
            $this->assertEqualsCanonicalizing(
                [(int) $this->people['ada']->id, (int) $this->people['ben']->id],
                json_decode($stored->cohortjson, true)
            );
        }
        $this->refused('error:alreadysubmitted', fn() => $this->submit());
        $this->assertSame(1, $DB->count_records('vimipad_snapshot'));
    }

    /**
     * The form counts once, and only for the state that was on the page.
     */
    public function test_repeated_or_outdated(): void {
        global $DB;

        $this->prepare(workspace_service::MODE_COURSE);
        $this->add('a', 10);
        $first = $this->keep('ada', 'form1');
        $this->assertEquals($first->id, $this->keep('ada', 'form1')->id);
        $seen = savepoint_service::position($this->workspace(), $this->instance->defaultprofile);
        $this->move('a', 11);
        // A second click comes after a change: the state has been kept already.
        $again = (new savepoint_service())
            ->keep($this->workspace(), $this->instance->defaultprofile, (int) $this->people['ada']->id, $seen, 'form1');
        $this->assertEquals($first->id, $again->id);
        $this->refused('error:savepointoutdated', fn() => (new savepoint_service())
            ->keep($this->workspace(), $this->instance->defaultprofile, (int) $this->people['ada']->id, $seen, 'form2'));
        $this->assertSame(1, $DB->count_records('vimipad_savepoint'));
        // If it could not be written, sending it once more is enough.
        $this->preventResetByRollback();
        $this->assertTrue(fixtures\failing_database::during('vimipad_savepoint', 0, fn() => $this->keep('ada', 'form3')));
        $this->assertSame(1, $DB->count_records('vimipad_savepoint'));
        $this->keep('ada', 'form3');
        $this->assertSame(2, $DB->count_records('vimipad_savepoint'));
    }

    /**
     * Who may not work on the map keeps no state of it, and there is an end to their number.
     */
    public function test_who_and_how_many(): void {
        global $DB;

        $this->prepare(workspace_service::MODE_GROUP);
        $this->add('a', 10);
        $this->keep('ben');
        $this->refused('error:notingroup', fn() => $this->keep('other'));
        $this->assertSame(1, $DB->count_records('vimipad_savepoint'));
        $rows = [];
        for ($i = 1; $i < savepoint_service::MAX_PER_MAP; $i++) {
            $rows[] = (object) [
                'workspaceid' => $this->workspaceid, 'revision' => 1, 'layouthistid' => 1, 'statejson' => '{}',
                'requestid' => "r$i", 'timecreated' => 1,
            ];
        }
        $DB->insert_records('vimipad_savepoint', $rows);
        $this->refused('error:savepointlimit', fn() => $this->keep());
    }

    /**
     * States are in the order of the work, and two that differ in the arrangement only are two states.
     */
    public function test_order_and_places(): void {
        global $DB;

        $clock = $this->mock_clock_with_frozen();
        $this->prepare();
        $this->add('a', 10);
        $one = $this->keep();
        $this->move('a', 50);
        $two = $this->keep();
        $snapshot = $this->submit();
        $clock->bump(10);
        (new workspace_service())->reopen($this->workspaceid);
        $this->move('a', 90);
        $three = $this->keep();
        $again = $this->submit();
        $this->assertNotEquals($snapshot->id, $again->id);

        $states = (new savepoint_service())->states($this->workspaceid, $this->instance->defaultprofile);
        $this->assertSame(
            [["k$one->id", 1], ["k$two->id", 2], ["s$snapshot->id", 1], ["k$three->id", 3], ["s$again->id", 2]],
            array_map(static fn($state) => [$state->key, $state->number], $states)
        );
        $this->assertSame([1, 1, 1, 1, 1], array_column($states, 'revision'));
        $this->assertCount(3, array_unique(array_column($states, 'layoutid')));
        // The first submission is what it was.
        $x = static fn(string $json): int => json_decode($json, true)['layout']['pos']['node_00000000000a']['x'];
        $this->assertSame(50, $x($DB->get_field('vimipad_snapshot', 'snapshotjson', ['id' => $snapshot->id])));
        $this->assertSame([10, 50, 90], array_map($x, [$one->statejson, $two->statejson, $three->statejson]));

        $film = $this->history("k$one->id", "k$two->id");
        $this->assertSame([10, 50], [$x($film['begin']['firstjson']), $x($film['begin']['lastjson'])]);
        $this->assertSame([''], array_column($film['steps'], 'type'));
        // A submission of a former version does not say where it is in the history of layouts.
        $DB->set_field('vimipad_snapshot', 'layouthistid', null);
        $this->assertSame(
            array_column($states, 'key'),
            array_column((new savepoint_service())->states($this->workspaceid, $this->instance->defaultprofile), 'key')
        );
    }

    /**
     * Two members agree at the same time: one submission, and the interim state stays apart from it.
     */
    public function test_the_last_agreement_counts_once(): void {
        global $DB;

        $this->prepare(workspace_service::MODE_GROUP, ['requireallteamsubmit' => 1]);
        $this->add('a', 10);
        $this->keep();
        $service = new consensus_service();
        $step = fn(string $who): array => [
            $this->instance, $this->workspace(), $this->context, (int) $this->people[$who]->id,
            consensus_service::state_token($this->instance, $this->workspace()),
        ];
        $service->start(...$step('ada'));
        $this->assertSame(0, $DB->count_records('vimipad_snapshot'));
        // Keeping a state is no change: the agreement holds.
        $this->keep('ben');
        $this->assertTrue(consensus_service::is_voting($this->workspaceid));
        $last = $step('ben');
        $service->confirm(...$last);
        try {
            $service->confirm(...$last);
        } catch (\moodle_exception $e) {
            $this->assertNotEmpty($e->errorcode);
        }
        $this->assertSame([1, 2], [$DB->count_records('vimipad_snapshot'), $DB->count_records('vimipad_savepoint')]);
    }

    /**
     * Portions put together are the whole, in the order of the work, however small they are.
     */
    public function test_portions(): void {
        $this->prepare(workspace_service::MODE_COURSE);
        $this->add('a', 10);
        $this->move('a', 11);
        $this->setUser($this->people['ben']);
        $this->move('a', 12);
        $this->add('b');
        $this->add('c', 30);
        $whole = $this->history();
        $this->assertSame(['node_create', '', '', '', 'node_create', 'node_create', ''], array_column($whole['steps'], 'type'));
        $this->assertSame([0, 0, 0, 1, 1, 1, 1], array_column($whole['steps'], 'actor'));
        $this->assertSame(['Ada Lovelace', 'Ben Hur'], $whole['actors']);
        $this->assertNull($whole['next']);
        $this->assertSame('conceptmap', json_decode($whole['begin']['firstjson'], true)['profile']);
        $this->assertSame([], json_decode($whole['begin']['firstjson'], true)['nodes']);
        $this->assertFalse($whole['begin']['contentgap'] || $whole['begin']['layoutgap']);

        $service = new local\service\history_service();
        $profile = $this->instance->defaultprofile;
        for ($limit = 1; $limit <= 8; $limit++) {
            $steps = [];
            $after = $whole['after'];
            do {
                $portion = $service->portion($this->workspaceid, $profile, $after, $whole['until'], $limit);
                array_push($steps, ...array_map(static fn($step) => $step->payloadjson, $portion['steps']));
                $after = $portion['next'];
            } while ($after !== null);
            $this->assertSame(array_column($whole['steps'], 'json'), $steps);
        }
        // What somebody adds later belongs to no film that has begun.
        $this->add('d', 40);
        $rest = $this->history(
            'start',
            'now',
            $whole['after']['revision'],
            0,
            $whole['until']['revision'],
            $whole['until']['layoutid']
        );
        $this->assertNull($rest['begin']);
        $this->assertSame(array_column($whole['steps'], 'json'), array_column($rest['steps'], 'json'));
    }

    /**
     * Which states can be asked for.
     */
    public function test_ends(): void {
        $this->prepare();
        $this->assertSame([], $this->history()['steps']);
        $this->add('a', 10);
        $one = $this->keep();
        $this->add('b', 20);
        $labels = static fn(string $json): array => array_column(json_decode($json, true)['nodes'], 'label');
        $film = $this->history('start', 'r1');
        $this->assertSame([['A'], 1, 2], [$labels($film['begin']['lastjson']), $film['until']['revision'], count($film['steps'])]);
        $this->assertSame(['A'], $labels($this->history("k$one->id", "k$one->id")['begin']['lastjson']));
        $this->assertSame([], $this->history('now', 'now')['steps']);
        $this->refused('error:statesreversed', fn() => $this->history('now', "k$one->id"));
        foreach (['r9', 'r0', 'k0', 's' . $one->id, 'start2'] as $key) {
            $this->refused('error:statenotfound', fn() => $this->history('start', $key));
        }
        // The state of another map is not one of this map.
        $mine = [$this->instance, $this->workspaceid];
        $this->prepare();
        $this->add('f');
        $foreign = $this->keep();
        [$this->instance, $this->workspaceid] = $mine;
        $this->refused('error:statenotfound', fn() => $this->history("k$foreign->id", 'now'));
    }

    /**
     * Access is looked at with every portion, and names are for those who know each other.
     */
    public function test_access_and_names(): void {
        global $DB;

        $this->prepare(workspace_service::MODE_GROUP);
        groups_update_group((object) ['id' => $this->workspace()->groupid, 'courseid' => $this->course->id, 'name' => 'G']);
        $DB->set_field('course_modules', 'groupmode', VISIBLEGROUPS, ['id' => $this->instance->cmid]);
        rebuild_course_cache($this->course->id, true);
        $this->add('a', 10);
        $this->keep();
        $gone = $this->people['ben'];
        $this->setUser($gone);
        $this->add('b', 20);
        $this->assertSame(['Ada Lovelace', 'Ben Hur'], $this->history()['actors']);
        $this->setUser($this->people['teacher']);
        $this->assertSame(['Ada Lovelace', 'Ben Hur'], $this->history()['actors']);
        $this->setUser($this->people['other']);
        $film = $this->history();
        $this->assertSame([['', ''], ['']], [$film['actors'], array_column($film['begin']['states'], 'name')]);
        $this->assertStringNotContainsString('Ada', json_encode($film));

        delete_user($gone);
        $this->setUser($this->people['ada']);
        $this->assertSame(['Ada Lovelace', ''], $this->history()['actors']);

        $DB->set_field('course_modules', 'groupmode', SEPARATEGROUPS, ['id' => $this->instance->cmid]);
        rebuild_course_cache($this->course->id, true);
        $this->setUser($this->people['other']);
        foreach ([[], ['start', 'now', 0, 0, 2, 999]] as $args) {
            try {
                $this->history(...$args);
                $this->fail('A foreign map was read.');
            } catch (\moodle_exception $e) {
                $this->assertNotEmpty($e->errorcode);
            }
        }
    }

    /**
     * What is missing from the records of older maps is said.
     */
    public function test_gaps(): void {
        global $DB;

        $this->prepare();
        $this->add('a', 10);
        $this->move('a', 20);
        $rows = array_keys($DB->get_records('vimipad_layouthist', ['workspaceid' => $this->workspaceid], 'id ASC'));
        $DB->delete_records('vimipad_layouthist', ['id' => $rows[0]]);
        $DB->set_field('vimipad_layout', 'historyfrom', $rows[1], ['workspaceid' => $this->workspaceid]);
        $this->assertTrue($this->history()['begin']['layoutgap']);
        $this->assertFalse($this->history('now', 'now')['begin']['layoutgap']);
        $DB->delete_records('vimipad_layouthist');
        $DB->set_field('vimipad_layout', 'historyfrom', 0);
        $this->assertTrue($this->history()['begin']['layoutgap']);
        $this->assertFalse($this->history()['begin']['contentgap']);
        $DB->delete_records('vimipad_operation');
        $film = $this->history();
        $this->assertTrue($film['begin']['contentgap']);
        $this->assertSame(['A'], array_column(json_decode($film['begin']['lastjson'], true)['nodes'], 'label'));
    }

    /**
     * Looking at the history leaves no trace.
     */
    public function test_reading_only(): void {
        $this->prepare();
        $this->add('a', 10);
        $before = $this->rest();
        $sink = $this->redirectEvents();
        $this->history();
        $this->assertEquals($before, $this->rest());
        $this->assertCount(0, $sink->get_events());
    }

    /**
     * Deleting a person or a map leaves nothing of the states behind that should not be there.
     */
    public function test_privacy_and_deletion(): void {
        global $DB;

        $this->prepare(workspace_service::MODE_GROUP);
        $this->add('a', 10);
        $this->keep('ada');
        $this->keep('ben');
        $ben = (int) $this->people['ben']->id;
        $this->assertContainsEquals($this->context->id, privacy\provider::get_contexts_for_userid($ben)->get_contextids());
        $list = new \core_privacy\local\request\userlist($this->context, 'mod_vimipad');
        privacy\provider::get_users_in_context($list);
        $this->assertContainsEquals($ben, $list->get_userids());
        $contexts = new \core_privacy\local\request\approved_contextlist($this->people['ben'], 'mod_vimipad', [$this->context->id]);
        privacy\provider::export_user_data($contexts);
        $data = \core_privacy\local\request\writer::with_context($this->context)
            ->get_data([get_string('privacy:path:involvement', 'mod_vimipad')]);
        $this->assertCount(1, $data->keptstates);
        privacy\provider::delete_data_for_user($contexts);
        // The state belongs to the group and stays, without the name.
        $this->assertEqualsCanonicalizing(
            [0, (int) $this->people['ada']->id],
            array_map('intval', $DB->get_fieldset_select('vimipad_savepoint', 'createdby', '1 = 1'))
        );
        local\cleanup::delete_workspaces([$this->workspaceid]);
        $this->assertSame(0, $DB->count_records('vimipad_savepoint'));
    }
}
