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
use mod_vimipad\external\get_contributions;
use mod_vimipad\local\service\contribution_service;
use mod_vimipad\local\service\workspace_service;
use stdClass;

/**
 * Who has done what up to a submission, against figures that were counted by hand.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_vimipad\local\service\contribution_service
 * @covers     \mod_vimipad\external\get_contributions
 */
final class contribution_service_test extends \advanced_testcase {
    /** @var int Noon on a Monday in Berlin. */
    private const MONDAY = 1803898800;

    /** @var stdClass The course. */
    private stdClass $course;

    /** @var stdClass The activity. */
    private stdClass $instance;

    /** @var stdClass[] The people by name. */
    private array $people = [];

    /** @var stdClass[] The groups by name. */
    private array $groups = [];

    /** @var int Counts the operations of all maps. */
    private int $made = 0;

    /**
     * Two groups with separate work, a teacher for everything and one for the second group only.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course();
        foreach (['ada', 'ben', 'cid', 'dee', 'eve'] as $name) {
            $this->people[$name] = $gen->create_and_enrol(
                $this->course,
                'student',
                ['firstname' => ucfirst($name), 'lastname' => 'X']
            );
        }
        $this->people['teacher'] = $gen->create_and_enrol($this->course, 'editingteacher', ['timezone' => 'Europe/Berlin']);
        $this->people['tutor'] = $gen->create_and_enrol($this->course, 'teacher', ['timezone' => 'Europe/Berlin']);
        $this->people['reader'] = $gen->create_and_enrol($this->course, 'student');
        $this->instance = $gen->create_module('vimipad', [
            'course' => $this->course->id, 'collaborationmode' => workspace_service::MODE_GROUP, 'groupmode' => SEPARATEGROUPS,
        ]);
        foreach (['one' => ['ada', 'ben', 'cid'], 'two' => ['dee', 'eve', 'tutor']] as $name => $members) {
            $this->groups[$name] = $gen->create_group(['courseid' => $this->course->id, 'name' => $name]);
            foreach ($members as $member) {
                groups_add_member($this->groups[$name]->id, $this->people[$member]->id);
            }
        }
    }

    /**
     * A map with recorded steps and a submission.
     *
     * @param string $group The group.
     * @param array $steps Each as [who, type, payload, more], an empty type for a layout. More can be time, origin, batch.
     * @param string[] $labels The labels of what was handed in, by id. A name with rel_ is a relation, cont_ a container.
     * @param string[] $cohort Who the submission counts for.
     * @param int|null $workspaceid A map that is there already.
     * @return stdClass The submission.
     */
    private function submission(string $group, array $steps, array $labels, array $cohort, ?int $workspaceid = null): stdClass {
        global $DB;

        $workspaceid ??= (int) $DB->insert_record('vimipad_workspace', (object) [
            'vimipadid' => $this->instance->id, 'groupid' => $this->groups[$group]->id, 'currentrevision' => 0, 'locked' => 0,
            'timecreated' => 1, 'timemodified' => 1,
        ]);
        $revision = (int) $DB->get_field('vimipad_workspace', 'currentrevision', ['id' => $workspaceid]);
        $layoutid = (int) $DB->get_field('vimipad_layouthist', 'MAX(id)', ['workspaceid' => $workspaceid]);
        foreach ($steps as $i => $step) {
            [$who, $type, $payload] = $step;
            $more = ($step[3] ?? []) + ['time' => self::MONDAY + $i, 'origin' => 'edit', 'batch' => 0];
            $common = [
                'workspaceid' => $workspaceid, 'origin' => $more['origin'], 'batch' => $more['batch'],
                'timecreated' => $more['time'],
            ];
            $userid = $who === '' ? 0 : $this->people[$who]->id;
            if ($type === '') {
                $layoutid = (int) $DB->insert_record('vimipad_layouthist', (object) ($common + [
                    'profile' => 'conceptmap', 'revision' => $revision, 'layoutjson' => '{"v":1}', 'isdelta' => 1,
                    'modifiedby' => $userid,
                ]));
            } else {
                $DB->insert_record('vimipad_operation', (object) ($common + [
                    'revision' => ++$revision, 'operationtype' => $type, 'payloadjson' => json_encode($payload),
                    'userid' => $userid,
                ]));
            }
        }
        $DB->set_field('vimipad_workspace', 'currentrevision', $revision, ['id' => $workspaceid]);
        $map = ['nodes' => [], 'relations' => [], 'containers' => []];
        foreach ($labels as $id => $label) {
            $kind = ['node' => 'nodes', 'rel' => 'relations', 'cont' => 'containers'][explode('_', $id)[0]];
            $map[$kind][] = ['stableid' => $id, 'label' => $label];
        }
        $snapshot = (object) [
            'workspaceid' => $workspaceid, 'revision' => $revision, 'layouthistid' => $layoutid,
            'snapshotjson' => json_encode($map),
            'submittedby' => $this->people['ada']->id, 'status' => 1, 'timecreated' => self::MONDAY + 1000000,
            'cohortjson' => json_encode(array_map(fn(string $name): int => (int) $this->people[$name]->id, $cohort)),
        ];
        $snapshot->id = $DB->insert_record('vimipad_snapshot', $snapshot);
        return $snapshot;
    }

    /**
     * Ask the web service.
     *
     * @param stdClass $snapshot The submission.
     * @param string $who Who asks.
     * @return array
     */
    private function ask(stdClass $snapshot, string $who = 'teacher'): array {
        $this->setUser($this->people[$who]);
        return external_api::clean_returnvalue(
            get_contributions::execute_returns(),
            get_contributions::execute($this->instance->cmid, (int) $snapshot->id)
        );
    }

    /**
     * What one person comes to: the numbers other than 0, by kind.
     *
     * @param stdClass $snapshot The submission.
     * @param string $who The person, or an empty text for those who were forgotten.
     * @return array
     */
    private function of(stdClass $snapshot, string $who): array {
        $people = (new contribution_service())->of_submission(
            $snapshot,
            'conceptmap',
            new \DateTimeZone('Europe/Berlin')
        )['people'];
        return $people[$who === '' ? 0 : $this->people[$who]->id];
    }

    /**
     * A new concept.
     *
     * @param string $id Its id.
     * @param string $label Its label.
     * @return array The payload.
     */
    private static function concept(string $id, string $label = 'x'): array {
        return ['stableid' => $id, 'type' => 'concept', 'label' => $label];
    }

    /**
     * Three people with 0, 2 and 4 steps: n = 3, the smallest 0, the mean 2, the largest 4.
     */
    public function test_nought_two_four(): void {
        $snapshot = $this->submission('one', [
            ['ben', 'node_create', self::concept('node_1')], ['cid', 'node_create', self::concept('node_2')],
            ['ben', '', []], ['cid', '', []], ['cid', '', []], ['cid', 'node_update', ['stableid' => 'node_2', 'label' => 'y']],
        ], ['node_1' => 'x', 'node_2' => 'y'], ['ada', 'ben', 'cid']);
        $report = $this->ask($snapshot);
        $row = $report['comparisons'][0]['rows'][0];
        $this->assertSame([3, '0', '2.0', '4'], [$report['comparisons'][0]['n'], $row['min'], $row['mean'], $row['max']]);
        $this->assertStringContainsString('n = 3 people', $report['comparisons'][0]['basis']);
        $this->assertStringContainsString('1 of them without any step', $report['comparisons'][0]['basis']);
        $this->assertSame([[0, '0.0'], [2, '33.3'], [4, '66.7']], array_map(
            static fn(array $person): array => [$person['total'], $person['share']],
            $report['people']
        ));
        $this->assertSame(6, $report['steps']);
        $this->assertSame(
            ['6', '6.0', '6', '6'],
            array_map(static fn(string $key): string => $report['comparisons'][2]['rows'][0][$key], ['min', 'mean', 'max', 'own'])
        );
    }

    /**
     * Every kind of step is of its own kind, and what has changed nothing is no step.
     */
    public function test_kinds(): void {
        $undo = ['origin' => 'undo'];
        $import = ['origin' => 'import', 'batch' => 9];
        $snapshot = $this->submission('one', [
            ['ada', 'node_create', self::concept('node_1', 'A')],
            ['ada', 'node_create', self::concept('node_2', 'B')],
            [
                'ada',
                'relation_create',
                ['stableid' => 'rel_1', 'sourceid' => 'node_1', 'targetid' => 'node_2', 'type' => 'link', 'label' => 'r'],
            ],
            ['ada', 'container_create', ['stableid' => 'cont_1', 'type' => 'group', 'label' => 'K', 'geometryjson' => '{"x":1}']],
            // Changed by somebody else, once in vain.
            ['ben', 'node_update', ['stableid' => 'node_1', 'label' => 'A']],
            ['ben', 'node_update', ['stableid' => 'node_1', 'label' => 'A2']],
            ['ben', 'relation_retarget', ['stableid' => 'rel_1', 'newsource' => 'node_2', 'newtarget' => 'node_1']],
            ['ben', 'relation_update', ['stableid' => 'rel_1', 'direction' => 2]],
            // A place is no content, a title is.
            ['ben', 'container_update', ['stableid' => 'cont_1', 'geometryjson' => '{"x":2}']],
            ['ben', 'container_update', ['stableid' => 'cont_1', 'geometryjson' => '{"x":2}']],
            ['ben', 'container_update', ['stableid' => 'cont_1', 'geometryjson' => '{"x":3}', 'label' => 'K2']],
            ['ben', 'membership_add', ['containerstableid' => 'cont_1', 'itemtype' => 'node', 'itemstableid' => 'node_1']],
            ['ben', 'membership_add', ['containerstableid' => 'cont_1', 'itemtype' => 'node', 'itemstableid' => 'node_1']],
            ['ben', 'membership_remove', ['containerstableid' => 'cont_1', 'itemtype' => 'node', 'itemstableid' => 'node_1']],
            // An import is one step, however large.
            [
                'cid',
                'node_create',
                self::concept('node_3', 'I'),
                $import,
            ], ['cid', 'node_create', self::concept('node_4', 'J'), $import],
            [
                'cid',
                'relation_create',
                ['stableid' => 'rel_2', 'sourceid' => 'node_3', 'targetid' => 'node_4', 'type' => 'link'],
                $import,
            ],
            ['cid', '', [], $import],
            // So is tidying up, with everything it moves.
            [
                'cid',
                'arrange',
                ['containers' => []],
                ['origin' => 'arrange', 'batch' => 18],
            ], ['cid', '', [], ['origin' => 'arrange', 'batch' => 18]],
            ['cid', 'node_delete', ['stableid' => 'node_2']], ['cid', 'node_delete', ['stableid' => 'node_2']],
            // The relation has gone with its end.
            ['cid', 'relation_delete', ['stableid' => 'rel_1']],
            [
                'cid',
                'node_create',
                self::concept('node_2', 'B'),
                $undo,
            ], ['cid', 'node_delete', ['stableid' => 'node_2'], ['origin' => 'redo']],
            [
                'cid',
                'container_delete',
                ['stableid' => 'cont_1'],
            ], ['cid', 'node_update', ['stableid' => 'cont_1', 'label' => 'gone']],
        ], ['node_1' => 'A2', 'node_3' => 'I', 'node_4' => 'J', 'rel_2' => ''], ['ada', 'ben', 'cid']);
        $some = fn(string $who): array => array_filter($this->of($snapshot, $who)['counts']);
        $this->assertSame(['node_create' => 2, 'relation_create' => 1, 'container_create' => 1], $some('ada'));
        $this->assertSame(
            ['node_update' => 1, 'relation_update' => 2, 'container_update' => 1, 'assign' => 2, 'layout' => 1],
            $some('ben')
        );
        $this->assertSame(
            ['node_delete' => 1, 'container_delete' => 1, 'layout' => 1, 'import' => 1, 'undo' => 1, 'redo' => 1],
            $some('cid')
        );
        $this->assertSame([4, 7, 6], array_map(fn(string $who): int => $this->of($snapshot, $who)['total'], ['ada', 'ben', 'cid']));
        $this->assertSame(3, $this->of($snapshot, 'cid')['imported']);

        $report = $this->ask($snapshot);
        $this->assertFalse($report['contentgap']);
        $place = array_search('Imported', $report['kinds'], true);
        $this->assertSame(['number' => 1, 'bar' => 50, 'size' => '3 elements'], $report['people'][2]['counts'][$place]);
        foreach ($report['people'] as $person) {
            $this->assertSame($person['total'], array_sum(array_column($person['counts'], 'number')));
        }
    }

    /**
     * An element with many hands in it belongs to nobody alone, and taking something back makes nobody its author.
     */
    public function test_what_is_still_there(): void {
        $snapshot = $this->submission('one', [
            ['ada', 'node_create', self::concept('node_1', 'Water')],
            ['ada', 'node_create', self::concept('node_2', 'Ice')],
            ['ben', 'node_update', ['stableid' => 'node_1', 'content' => 'H2O']],
            ['ben', 'node_update', ['stableid' => 'node_2', 'label' => 'Snow']],
            ['cid', 'node_update', ['stableid' => 'node_2', 'label' => 'Ice'], ['origin' => 'undo']],
            ['ben', 'node_create', self::concept('node_3', 'Gone')],
            ['cid', 'node_delete', ['stableid' => 'node_3']],
            ['cid', 'node_delete', ['stableid' => 'node_1']],
            ['cid', 'node_create', self::concept('node_1', 'Water') + ['content' => 'H2O'], ['origin' => 'undo']],
        ], ['node_1' => 'Water', 'node_2' => 'Ice'], ['ada', 'ben', 'cid']);
        $kept = fn(string $who): array => array_values(
            array_intersect_key($this->of($snapshot, $who), ['elements' => 1, 'texts' => 1])
        );
        $this->assertSame([[2, 2], [0, 1], [0, 0]], array_map($kept, ['ada', 'ben', 'cid']));
        // Where the records do not lead to the submission, nobody can tell.
        $snapshot->snapshotjson = '{"nodes":[{"stableid":"node_1","label":"Steam"}]}';
        $this->assertSame([0, 0], $kept('ada'));
        $GLOBALS['DB']->update_record('vimipad_snapshot', $snapshot);
        $report = $this->ask($snapshot);
        $this->assertTrue($report['contentgap']);
        $this->assertSame('', $report['people'][0]['elements']);
    }

    /**
     * Days are those of the calendar where the teacher is, and there may be many of them.
     */
    public function test_days_and_weeks(): void {
        $late = self::MONDAY + 11 * HOURSECS + 1800;
        $steps = [
            ['ada', 'node_create', self::concept('node_1'), ['time' => $late]],
            ['ada', '', [], ['time' => $late]],
            ['ada', '', [], ['time' => $late + 1800]],
            ['ben', '', [], ['time' => $late + 3 * DAYSECS]],
        ];
        $snapshot = $this->submission('one', $steps, ['node_1' => 'x'], ['ada', 'ben']);
        $report = $this->ask($snapshot);
        $this->assertSame([2, 1], array_column($report['people'], 'days'));
        $this->assertSame([[2, 0], [1, 0], [0, 1]], array_map(
            static fn(array $row): array => array_column($row['cells'], 'number'),
            $report['course']['rows']
        ));
        $this->assertFalse($report['course']['weeks']);
        $this->assertSame(['1 March 2027', '2 March 2027', '4 March 2027'], array_column($report['course']['rows'], 'label'));
        $this->assertStringContainsString('Berlin', $report['zone']);

        for ($i = 4; $i < 40; $i++) {
            $steps[] = ['ben', '', [], ['time' => $late + $i * DAYSECS]];
        }
        $long = $this->ask($this->submission('one', $steps, ['node_1' => 'x'], ['ada', 'ben']));
        $this->assertTrue($long['course']['weeks']);
        $this->assertSame(4 + 36, array_sum(array_merge(...array_map(
            static fn(array $row): array => array_column($row['cells'], 'number'),
            $long['course']['rows']
        ))));
        $this->assertCount(6, $long['course']['rows']);
    }

    /**
     * Neither later work nor a change of the group reaches a submission, and each submission has its own figures.
     */
    public function test_frozen(): void {
        $first = $this->submission('one', [
            ['ada', 'node_create', self::concept('node_1')], ['ben', '', []],
        ], ['node_1' => 'x'], ['ada', 'ben', 'cid']);
        $before = $this->ask($first);
        groups_remove_member($this->groups['one']->id, $this->people['ben']->id);
        groups_add_member($this->groups['one']->id, $this->people['eve']->id);
        $second = $this->submission('one', [
            ['eve', 'node_create', self::concept('node_2')], ['ada', 'node_delete', ['stableid' => 'node_1']],
        ], ['node_2' => 'x'], ['ada', 'cid', 'eve'], (int) $first->workspaceid);
        $this->assertSame($before, $this->ask($first));
        $people = $this->ask($second)['people'];
        // Who has worked on it and left is shown as such.
        $this->assertSame(
            [['Ada X', true, 2], ['Cid X', true, 0], ['Eve X', true, 1], ['Ben X', false, 1]],
            array_map(static fn(array $person): array => [$person['name'], $person['member'], $person['total']], $people)
        );
    }

    /**
     * People and maps are compared separately, and only with what the teacher may grade.
     */
    public function test_comparison_and_rights(): void {
        global $DB;

        $one = $this->submission('one', [
            ['ada', 'node_create', self::concept('node_1')], ['ada', '', []], ['ben', '', []],
        ], ['node_1' => 'x'], ['ada', 'ben']);
        // Of another map its last submission counts.
        $old = $this->submission('two', [['dee', 'node_create', self::concept('node_1')]], ['node_1' => 'x'], ['dee', 'eve']);
        $two = $this->submission(
            'two',
            array_fill(0, 5, ['dee', '', []]),
            ['node_1' => 'x'],
            ['dee', 'eve'],
            (int) $old->workspaceid
        );
        $figures = static fn(array $report, int $i): array => [
            $report['comparisons'][$i]['n'], ...array_values(
                array_intersect_key($report['comparisons'][$i]['rows'][0], ['min' => 1, 'mean' => 1, 'max' => 1])
            ),
        ];
        $report = $this->ask($one);
        $this->assertSame([[2, '1', '1.5', '2'], [4, '0', '2.3', '6'], [2, '3', '4.5', '6']], [
            $figures($report, 0), $figures($report, 1), $figures($report, 2),
        ]);
        $this->assertSame('3', $report['comparisons'][2]['rows'][0]['own']);

        // The tutor belongs to the second group and learns nothing of the first one, not even in a mean.
        $this->setUser($this->people['teacher']);
        $context = \context_module::instance($this->instance->cmid);
        $role = $DB->get_field('role', 'id', ['shortname' => 'teacher']);
        assign_capability('moodle/site:accessallgroups', CAP_PROHIBIT, $role, $context, true);
        $report = $this->ask($two, 'tutor');
        $this->assertSame([[2, '0', '3.0', '6'], [1, '6', '6.0', '6']], [$figures($report, 1), $figures($report, 2)]);
        $this->assert_refused('error:notingroup', fn() => $this->ask($one, 'tutor'));

        // Neither those who are in it nor those who may look at the maps of all groups.
        foreach (['ada', 'reader'] as $who) {
            $this->assert_refused('nopermissions', fn() => $this->ask($one, $who));
        }
        $student = $DB->get_field('role', 'id', ['shortname' => 'student']);
        assign_capability('mod/vimipad:viewallgroups', CAP_ALLOW, $student, $context, true);
        $this->assert_refused('nopermissions', fn() => $this->ask($one, 'reader'));
        // The right can be taken away while the page is open.
        assign_capability('mod/vimipad:grade', CAP_PROHIBIT, $role, $context, true);
        $this->assert_refused('nopermissions', fn() => $this->ask($two, 'tutor'));
        // A submission of another activity is not there.
        $other = $this->getDataGenerator()->create_module('vimipad', ['course' => $this->getDataGenerator()->create_course()->id]);
        $this->setAdminUser();
        $this->expectException(\dml_missing_record_exception::class);
        get_contributions::execute($other->cmid, (int) $one->id);
    }

    /**
     * Who was forgotten is not named, and their steps do not go to anybody else.
     */
    public function test_forgotten_and_empty(): void {
        $snapshot = $this->submission('one', [
            ['', 'node_create', self::concept('node_1')], ['ada', '', []],
        ], ['node_1' => 'x'], ['ada']);
        delete_user($this->people['ben']);
        $people = $this->ask($snapshot)['people'];
        $this->assertSame([['Ada X', 1], ['Not attributable', 1]], array_map(
            static fn(array $person): array => [$person['name'], $person['total']],
            $people
        ));
        $empty = $this->ask($this->submission('two', [], [], []));
        $this->assertSame(
            [0, [], 0, []],
            [$empty['steps'], $empty['people'], $empty['comparisons'][0]['n'], $empty['comparisons'][0]['rows']]
        );
        $this->assertSame(
            ['n' => 0, 'min' => null, 'mean' => null, 'max' => null, 'inactive' => 0],
            contribution_service::compare([], 'total')
        );
    }

    /**
     * The template says everything in words and numbers, with the notice first.
     */
    public function test_template(): void {
        global $PAGE;

        $snapshot = $this->submission('one', [['ada', 'node_create', self::concept('node_1')]], ['node_1' => 'x'], ['ada', 'ben']);
        $report = $this->ask($snapshot);
        $PAGE->set_url('/');
        $html = $PAGE->get_renderer('core')->render_from_template('mod_vimipad/contributions', $report);
        $text = html_to_text($html, 0, false);
        $notice = get_string('contributions:notice', 'mod_vimipad');
        $this->assertStringContainsString(s($notice), $html);
        $this->assertLessThan(strpos($html, '<table'), strpos($html, s($notice)));
        foreach (['Ada X', 'Ben X', 'Berlin', 'n = 2 people'] as $expected) {
            $this->assertStringContainsString($expected, $html);
        }
        $this->assertStringNotContainsString('[[', $html);
        $this->assertNotSame('', $text);
        $document = new \DOMDocument();
        $this->assertTrue($document->loadHTML($html, LIBXML_NOERROR));
        $this->assertSame(6, $document->getElementsByTagName('table')->length);
        $this->assertSame(6, $document->getElementsByTagName('caption')->length);
    }

    /**
     * Expect an error.
     *
     * @param string $code The error.
     * @param callable $way What causes it.
     */
    private function assert_refused(string $code, callable $way): void {
        try {
            $way();
            $this->fail("Not refused: $code");
        } catch (\moodle_exception $e) {
            $this->assertSame($code, $e->errorcode);
        }
    }
}
