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

use mod_vimipad\local\output\advanced_grading;
use mod_vimipad\local\output\grading_panel;
use mod_vimipad\local\service\workspace_service;

/**
 * What a grader can do to a submission, and how.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_vimipad\local\output\grading_panel
 * @covers     \mod_vimipad\local\output\advanced_grading
 * @covers     \mod_vimipad\local\output\journal_panel
 * @covers     \mod_vimipad\local\output\result_panel
 * @covers     \mod_vimipad\local\page\grading_actions
 * @covers     \mod_vimipad\local\service\annotation_service
 * @covers     \mod_vimipad\local\policy\request_policy
 * @covers     \mod_vimipad\form\grade_form
 * @covers     \mod_vimipad\local\service\ai_feedback_service
 * @covers     \mod_vimipad\local\service\assess_service
 */
final class grading_panel_test extends \advanced_testcase {
    /** @var \stdClass The course. */
    private \stdClass $course;

    /** @var \stdClass The activity. */
    private \stdClass $instance;

    /** @var \context_module Its context. */
    private \context_module $context;

    /** @var \stdClass Who handed in. */
    private \stdClass $student;

    /** @var \stdClass Who grades. */
    private \stdClass $teacher;

    /** @var \stdClass The map. */
    private \stdClass $workspace;

    protected function tearDown(): void {
        self::forget_form();
        parent::tearDown();
    }

    /**
     * Begin a new request: the advanced grading form of one is kept in its class.
     */
    private static function forget_form(): void {
        [$_GET, $_POST] = [[], []];
        foreach (['form', 'resolved'] as $name) {
            $property = new \ReflectionProperty(advanced_grading::class, $name);
            $property->setValue(null, null);
        }
    }

    /**
     * An activity with one submission of two connected concepts.
     *
     * @param array $settings Settings of the activity.
     */
    private function prepare(array $settings = []): void {
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course();
        $this->instance = $gen->create_module('vimipad', $settings + ['course' => $this->course->id, 'grade' => 50]);
        $this->context = \context_module::instance($this->instance->cmid);
        $this->student = $gen->create_and_enrol($this->course, 'student');
        $this->teacher = $gen->create_and_enrol($this->course, 'editingteacher');
        $maps = $gen->get_plugin_generator('mod_vimipad');
        $this->workspace = $maps->create_workspace($this->instance, (int) $this->student->id, [
            ['stableid' => 'node_aaaaaaaaaaa1', 'label' => 'Rain <b>&</b> snow'],
            ['stableid' => 'node_aaaaaaaaaaa2', 'label' => 'River'],
        ]);
        $maps->create_relation($this->workspace, [
            'stableid' => 'rel_aaaaaaaaaaa1', 'sourceid' => 'node_aaaaaaaaaaa1', 'targetid' => 'node_aaaaaaaaaaa2',
            'label' => 'feeds <u>all</u>',
        ]);
        $this->setUser($this->student);
        $context = \context_module::instance($this->instance->cmid);
        (new \mod_vimipad\local\service\snapshot_service())
            ->create_submission($this->instance, $this->workspace, $context, (int) $this->student->id);
        $this->setUser($this->teacher);
    }

    /**
     * The only submission.
     *
     * @return \stdClass
     */
    private function snapshot(): \stdClass {
        global $DB;
        return $DB->get_record('vimipad_snapshot', ['workspaceid' => $this->workspace->id], '*', MUST_EXIST);
    }

    /**
     * Sends a form to the panel.
     *
     * @param array $fields The fields.
     * @param string $method The request method.
     * @param bool $sesskey Whether to send a valid session key.
     * @return bool Whether the panel did something: it leaves the page afterwards.
     */
    private function send(array $fields, string $method = 'POST', bool $sesskey = true): bool {
        global $DB;
        $fields += ['sesskey' => $sesskey ? sesskey() : 'wrong'];
        [$_GET, $_POST] = $method === 'POST' ? [[], $fields] : [$fields, []];
        $instance = $DB->get_record('vimipad', ['id' => $this->instance->id]);
        $workspace = $DB->get_record('vimipad_workspace', ['id' => $this->workspace->id]);
        [, $cm] = get_course_and_cm_from_cmid($this->instance->cmid, 'vimipad');
        try {
            grading_panel::handle_action($cm, $this->course, $this->context, $instance, $this->snapshot(), $workspace);
        } catch (\moodle_exception $error) {
            // This is how PHPUnit sees a redirect.
            if ($error->errorcode === 'redirecterrordetected') {
                return true;
            }
            throw $error;
        }
        return false;
    }

    /**
     * The page as the grader sees it.
     *
     * @return string
     */
    private function page(): string {
        global $DB, $PAGE;
        $PAGE->set_url('/mod/vimipad/view.php', ['id' => $this->instance->cmid]);
        $instance = $DB->get_record('vimipad', ['id' => $this->instance->id]);
        $workspace = $DB->get_record('vimipad_workspace', ['id' => $this->workspace->id]);
        [, $cm] = get_course_and_cm_from_cmid($this->instance->cmid, 'vimipad');
        ob_start();
        grading_panel::render($cm, $this->context, $instance, $this->snapshot(), $workspace);
        return ob_get_clean();
    }

    /**
     * The forms that change something.
     *
     * @return array
     */
    public static function change_provider(): array {
        return [
            'annotation' => [['addannotation' => 1, 'annotationtarget' => 'map', 'commenttext' => 'Nice']],
            'reference' => [['setreference' => 1, 'makeref' => 1]],
            'grade' => [['savegrade' => 1, 'grade' => '40', 'feedback' => 'Good']],
            'reopening' => [['reopen' => 1]],
            'AI draft' => [['genai' => 1]],
            'AI acceptance' => [['acceptai' => 1, 'aifeedbackid' => 1, 'acceptedtext' => 'x']],
        ];
    }

    /**
     * Everything these forms could change.
     *
     * @return array
     */
    private function state(): array {
        global $DB;
        $state = [];
        foreach (['vimipad', 'vimipad_workspace', 'vimipad_annotation', 'vimipad_grade', 'vimipad_aifeedback'] as $table) {
            $state[$table] = $DB->get_records($table, null, 'id');
        }
        return $state;
    }

    /**
     * No change without the right, by a link, or from another site.
     *
     * @dataProvider change_provider
     * @param array $fields The form.
     */
    public function test_no_change_without_right_post_and_sesskey(array $fields): void {
        $this->prepare();
        $before = $this->state();

        $this->assertFalse($this->send($fields, 'GET'));
        $this->assertFalse($this->send($fields, 'POST', false));
        $this->assertEquals($before, $this->state());

        $this->setUser($this->student);
        try {
            $this->send($fields);
            $this->fail('A student got through.');
        } catch (\required_capability_exception $refused) {
            $this->assertEquals($before, $this->state());
        }
    }

    /**
     * Annotations go to the map, a concept or a relation; anything else means the map.
     */
    public function test_annotations(): void {
        global $DB;
        $this->prepare();
        $targets = [
            'map' => ['map', null],
            'node:node_aaaaaaaaaaa2' => ['node', 'node_aaaaaaaaaaa2'],
            'relation:rel_aaaaaaaaaaa1' => ['relation', 'rel_aaaaaaaaaaa1'],
            'user:2' => ['map', null],
        ];
        foreach ($targets as $target => $stored) {
            $DB->delete_records('vimipad_annotation');
            $this->assertTrue($this->send([
                'addannotation' => 1, 'annotationtarget' => $target, 'commenttext' => 'About <i>this</i>',
            ]));
            $annotation = $DB->get_record('vimipad_annotation', [], '*', MUST_EXIST);
            $this->assertSame($stored, [$annotation->targettype, $annotation->targetstableid]);
            $this->assertEquals($this->teacher->id, $annotation->userid);
        }
        // An empty one is not kept.
        $this->assertTrue($this->send(['addannotation' => 1, 'commenttext' => '  ']));
        $this->assertSame(1, $DB->count_records('vimipad_annotation'));

        $this->send([
            'addannotation' => 1, 'annotationtarget' => 'node:node_aaaaaaaaaaa2', 'commenttext' => '<script>x</script>5 > 3',
        ]);
        $html = $this->page();
        $this->assertStringContainsString('River: ', $html);
        $this->assertStringContainsString('5 &gt; 3', $html);
        $this->assertStringNotContainsString('<script>x', $html);
    }

    /**
     * What the page shows of the map is text, not markup.
     */
    public function test_page_escapes_the_map(): void {
        $this->prepare(['duedate' => time() - DAYSECS]);
        $html = $this->page();
        $this->assertStringContainsString('feeds', $html);
        $this->assertStringContainsString('Rain &lt;b&gt;&amp;&lt;/b&gt; snow', $html);
        $this->assertStringNotContainsString('Rain <b>', $html);
        $this->assertSame(2, substr_count($html, 'feeds &lt;u&gt;all'));
        $this->assertStringNotContainsString('feeds <u>', $html);
        $this->assertStringContainsString(get_string('gradetab:late', 'mod_vimipad'), $html);
        $this->assertStringContainsString('name="reopen"', $html);
    }

    /**
     * The heading names the diagram form of the submission, whichever it is.
     */
    public function test_name_of_the_form(): void {
        global $DB;
        $this->prepare();
        $map = json_decode($this->snapshot()->snapshotjson, true);
        $heading = function (?string $profile) use ($DB, $map): string {
            $json = json_encode(['profile' => $profile] + $map);
            $DB->set_field('vimipad_snapshot', 'snapshotjson', $json, ['id' => $this->snapshot()->id]);
            preg_match('~<h3>(.*?)</h3>~', $this->page(), $found);
            return $found[1] ?? 'none';
        };
        $names = \mod_vimipad\local\form\registry::menu_options();
        $this->assertGreaterThanOrEqual(14, count($names));
        foreach ($names as $profile => $name) {
            $this->assertStringNotContainsString('[[', $name);
            $this->assertSame(s($name), $heading($profile));
        }
        // The form of an old submission may be gone, and a restored file may say anything.
        $this->assertSame('ganttchart', $heading('ganttchart'));
        $this->assertSame('&lt;b&gt;x', $heading('<b>x'));
        $this->assertSame('', $heading(null));
        $this->assertDebuggingNotCalled();
    }

    /**
     * A reference is a copy, and the other maps are compared with it.
     */
    public function test_reference(): void {
        global $DB;
        $this->prepare();
        $this->assertStringContainsString(get_string('noreference', 'mod_vimipad'), $this->page());

        $this->assertTrue($this->send(['setreference' => 1, 'makeref' => 1]));
        $instance = $DB->get_record('vimipad', ['id' => $this->instance->id]);
        $this->assertEquals($this->snapshot()->id, $instance->referencesnapshotid);
        $this->assertSame($this->snapshot()->snapshotjson, $instance->referencemapjson);
        $this->assertStringContainsString(get_string('isreference', 'mod_vimipad'), $this->page());

        $this->assertTrue($this->send(['setreference' => 1, 'makeref' => 0]));
        $this->assertNull($DB->get_field('vimipad', 'referencemapjson', ['id' => $this->instance->id]));
    }

    /**
     * A map scored against another one names what is missing and what is extra.
     */
    public function test_comparison_with_the_reference(): void {
        global $DB;
        $this->prepare();
        $DB->set_field('vimipad', 'referencemapjson', json_encode([
            'profile' => 'conceptmap',
            'nodes' => [['stableid' => 'a', 'label' => 'River'], ['stableid' => 'b', 'label' => 'Sea <i>x</i>']],
            'relations' => [['stableid' => 'r', 'sourceid' => 'a', 'targetid' => 'b', 'label' => 'reaches', 'type' => '']],
        ]), ['id' => $this->instance->id]);
        $html = $this->page();
        $this->assertStringContainsString(get_string('breakdown_missing', 'mod_vimipad'), $html);
        $this->assertStringContainsString('Sea &lt;i&gt;', $html);
        $this->assertStringNotContainsString('Sea <i>', $html);
        $this->assertStringContainsString(get_string('scorepart:concepts', 'mod_vimipad') . ' ', $html);

        // A scorer that somebody has added can have dimensions of its own.
        $scorer = $this->createStub(\mod_vimipad\local\assess\scorer::class);
        $scorer->method('supports_profile')->willReturn(true);
        $scorer->method('get_name')->willReturn('New');
        $scorer->method('score')->willReturn(
            new \mod_vimipad\local\assess\result(0.5, ['<i>depth</i>' => 0.25], ['matched' => ['River']], [])
        );
        $known = new \ReflectionProperty(\mod_vimipad\local\assess\registry::class, 'cache');
        $known->setValue(null, ['new' => $scorer]);
        try {
            $html = $this->page();
        } finally {
            \mod_vimipad\local\assess\registry::reset_cache();
        }
        $this->assertStringContainsString('&lt;i&gt;depth&lt;/i&gt; 25%', $html);
        $this->assertStringNotContainsString('[[', $html);
    }

    /**
     * Each step is logged once, without what was written. Nothing is logged if nothing has changed.
     */
    public function test_steps_in_the_log(): void {
        global $DB;
        $this->prepare();
        $snapshotid = (int) $this->snapshot()->id;
        $sink = $this->redirectEvents();
        $news = function () use ($sink): array {
            $steps = array_filter(
                $sink->get_events(),
                static fn(\core\event\base $one): bool => $one instanceof local\activity_event
            );
            $sink->clear();
            return array_values(array_map(function (\core\event\base $one): array {
                $this->assertEquals($this->teacher->id, $one->userid);
                $this->assertEquals($this->context->id, $one->contextid);
                $this->assertStringNotContainsString('Secret', json_encode($one->get_data()) . $one->get_description());
                return [substr($one->eventname, strlen('\\mod_vimipad\\event\\')), (int) $one->objectid];
            }, $steps));
        };
        $this->send(['addannotation' => 1, 'commenttext' => 'Secret']);
        $this->assertSame([['annotation_created', (int) $DB->get_field('vimipad_annotation', 'id', [])]], $news());
        $this->send(['addannotation' => 1, 'commenttext' => ' ']);
        $this->assertSame([], $news());

        $this->send(['setreference' => 1, 'makeref' => 0]);
        $this->assertSame([], $news());
        $this->send(['setreference' => 1, 'makeref' => 1]);
        $this->assertSame([['reference_set', $snapshotid]], $news());
        $this->send(['setreference' => 1, 'makeref' => 1]);
        $this->assertSame([], $news());
        $this->send(['setreference' => 1, 'makeref' => 0]);
        $this->assertSame([['reference_removed', $snapshotid]], $news());

        $this->ai('Secret. SCORE: 70', 2);
        $this->send(['genai' => 1, 'ainotes' => 'Secret']);
        $draftid = (int) $DB->get_field('vimipad_aifeedback', 'id', []);
        $this->assertSame([['ai_draft_created', $draftid]], $news());
        $this->send(['acceptai' => 1, 'aifeedbackid' => $draftid, 'acceptedtext' => 'Secret']);
        $this->assertSame([['ai_draft_accepted', $draftid]], $news());
        // The same text once more is no news, and does not touch the draft. Another text is.
        $accepted = $DB->get_record('vimipad_aifeedback', ['id' => $draftid]);
        $this->mock_clock_with_frozen(time() + 60);
        $this->send(['acceptai' => 1, 'aifeedbackid' => $draftid, 'acceptedtext' => 'Secret']);
        $this->assertSame([], $news());
        $this->assertEquals($accepted, $DB->get_record('vimipad_aifeedback', ['id' => $draftid]));
        // Neither is one that the database did not take.
        require_once(__DIR__ . '/fixtures/failing_database.php');
        $another = ['acceptai' => 1, 'aifeedbackid' => $draftid, 'acceptedtext' => 'Secret, too'];
        $this->assertTrue(fixtures\failing_database::during('vimipad_aifeedback', 0, fn() => $this->send($another)));
        $this->assertSame([], $news());
        $this->assertEquals($accepted, $DB->get_record('vimipad_aifeedback', ['id' => $draftid]));
        $this->send($another);
        $this->assertSame([['ai_draft_accepted', $draftid]], $news());
        try {
            $this->send(['acceptai' => 1, 'aifeedbackid' => $draftid, 'acceptedtext' => str_repeat('x', 20001)]);
            $this->fail('A text that is too long got through');
        } catch (\moodle_exception $refused) {
            $this->assertSame('error:textlimit', $refused->errorcode);
        }
        $this->assertSame([], $news());
        $this->assertSame('Secret, too', $DB->get_field('vimipad_aifeedback', 'acceptedtext', ['id' => $draftid]));
        $this->page_with_ai_score();
        $this->assertSame([['ai_assessment_run', $snapshotid]], $news());
        [$_GET, $_POST] = [[], []];
        $this->page();
        $this->assertSame([], $news());

        $DB->delete_records('ai_policy_register');
        $this->ai(new \moodle_exception('error'), 1);
        $this->send(['genai' => 1]);
        $this->assertSame([], $news());
        $this->send(['reopen' => 1]);
        $this->assertSame([['submission_reopened', (int) $this->workspace->id]], $news());
        $this->send(['reopen' => 1]);
        $this->assertSame([], $news());
    }

    /**
     * What is refused is not logged, whichever step it is.
     */
    public function test_refused_steps_are_not_logged(): void {
        global $DB;
        $this->prepare();
        $steps = [
            ['addannotation' => 1, 'commenttext' => 'A'], ['setreference' => 1, 'makeref' => 1], ['genai' => 1],
            ['acceptai' => 1, 'aifeedbackid' => 1, 'acceptedtext' => 'A'], ['reopen' => 1],
            ['savegrade' => 1, 'grade' => '10', 'feedback' => ''],
        ];
        $sink = $this->redirectEvents();
        foreach ($steps as $step) {
            // Somebody who may not grade.
            $this->setUser($this->student);
            try {
                $this->send($step);
                $this->fail('A learner could: ' . key($step));
            } catch (\moodle_exception $refused) {
                $this->assertNotSame('redirecterrordetected', $refused->errorcode);
            }
            // A teacher who only follows a link, and one whose session is over.
            $this->setUser($this->teacher);
            $this->assertFalse($this->send($step, 'GET'));
            $this->assertFalse($this->send($step, 'POST', false));
        }
        $steps = array_filter(
            $sink->get_events(),
            static fn(\core\event\base $one): bool => str_starts_with($one->eventname, '\\mod_vimipad\\event\\')
        );
        $this->assertSame([], $steps);
        $this->assertSame(0, $DB->count_records('vimipad_annotation') + $DB->count_records('vimipad_grade'));
    }

    /**
     * The journal costs the same number of queries for 1, 20 and 200 entries, and the page stops growing.
     */
    public function test_size_of_the_journal(): void {
        global $DB;
        $this->prepare();
        $other = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $foreign = $this->getDataGenerator()->get_plugin_generator('mod_vimipad')
            ->create_workspace($this->instance, (int) $other->id, [['stableid' => 'node_aaaaaaaaaaa1', 'label' => 'A']]);
        $entry = fn(int $workspaceid, string $text, int $visibility, int $time) => (object) [
            'workspaceid' => $workspaceid, 'userid' => $this->student->id, 'entrytext' => $text,
            'entryformat' => FORMAT_PLAIN, 'visibility' => $visibility, 'timecreated' => $time, 'timemodified' => $time,
        ];
        $empty = $this->page();
        $this->assertStringNotContainsString(get_string('journal:teacherheading', 'mod_vimipad'), $empty);
        [$have, $queries, $bytes] = [0, [], []];
        foreach ([1, 20, 200] as $count) {
            for (; $have < $count; $have++) {
                $DB->insert_records('vimipad_journalentry', [
                    $entry((int) $this->workspace->id, sprintf('Own %03d.', $have + 1), 0, 1000 + $have),
                    $entry((int) $this->workspace->id, 'Private.', 1, 1000 + $have),
                    $entry((int) $foreign->id, 'Foreign.', 0, 1000 + $have),
                ]);
            }
            // The first time also fills the caches of Moodle.
            $this->page();
            $before = $DB->perf_get_reads();
            $page = $this->page();
            $queries[$count] = $DB->perf_get_reads() - $before;
            $bytes[$count] = strlen($page) - strlen($empty);
            $this->assertSame(min($count, 50), substr_count($page, 'Own '));
            $this->assertStringNotContainsString('Private.', $page);
            $this->assertStringNotContainsString('Foreign.', $page);
            // The newest entry comes first.
            $newest = strpos($page, sprintf('Own %03d.', $count));
            $this->assertNotFalse($newest);
            $this->assertSame($newest, strpos($page, 'Own '));
        }
        $this->assertSame($queries[1], $queries[20]);
        $this->assertSame($queries[1], $queries[200]);
        $this->assertLessThan(4 * $bytes[20], $bytes[200]);

        // All pages together show each entry once.
        $all = '';
        for ($number = 0; $number < 4; $number++) {
            $_GET = ['journalpage' => $number];
            $all .= $this->page();
        }
        for ($number = 1; $number <= 200; $number++) {
            $this->assertSame(1, substr_count($all, sprintf('Own %03d.', $number)));
        }
    }

    /**
     * A long journal comes page by page.
     */
    public function test_long_journal(): void {
        global $DB;
        $this->prepare();
        $add = fn(int $number, int $visibility) => $DB->insert_record('vimipad_journalentry', (object) [
            'workspaceid' => $this->workspace->id, 'userid' => $this->student->id, 'entrytext' => "Entry $number.",
            'entryformat' => FORMAT_PLAIN, 'visibility' => $visibility, 'timecreated' => 1000 + $number, 'timemodified' => 1,
        ]);
        for ($i = 1; $i <= 50; $i++) {
            $add($i, 0);
        }
        $add(99, 1);
        $page = $this->page();
        $this->assertSame(50, substr_count($page, 'Entry '));
        $this->assertStringNotContainsString('journalpage=', $page);
        $add(51, 0);
        $first = [50, 'Entry 51.'];
        foreach ([0 => $first, 1 => [1, 'Entry 1.'], 2 => $first, -1 => $first] as $number => $want) {
            $_GET = ['journalpage' => $number];
            $page = $this->page();
            $this->assertSame($want[0], substr_count($page, 'Entry '), (string) $number);
            $this->assertStringContainsString($want[1], $page);
            $this->assertStringContainsString('journalpage=', $page);
            $this->assertStringNotContainsString('Entry 99.', $page);
        }
    }

    /**
     * Each submission has its own journal. Its pages belong to it: whoever goes on to the next
     * submission or saves a grade in between finds what belongs there, and only that.
     */
    public function test_journal_of_the_next_submission(): void {
        global $DB;
        $this->prepare();
        $gen = $this->getDataGenerator();
        $maps = $gen->get_plugin_generator('mod_vimipad');
        $sizes = ['Long' => 120, 'Short' => 1, 'None' => 0];
        $submissions = [];
        foreach ($sizes as $name => $count) {
            $student = $gen->create_and_enrol($this->course, 'student');
            $workspace = $maps->create_workspace($this->instance, (int) $student->id, [
                ['stableid' => 'node_aaaaaaaaaaa1', 'label' => $name],
            ]);
            $entries = [];
            for ($i = 0; $i < $count; $i++) {
                $entries[] = (object) ['workspaceid' => $workspace->id, 'userid' => $student->id,
                    'entrytext' => sprintf('%s %03d.', $name, $i), 'entryformat' => FORMAT_PLAIN, 'visibility' => 0,
                    'timecreated' => 1000 + $i, 'timemodified' => 1000 + $i];
            }
            $DB->insert_records('vimipad_journalentry', $entries);
            (new \mod_vimipad\local\service\snapshot_service())
                ->create_submission($this->instance, $workspace, $this->context, (int) $student->id);
            $submissions[$name] = [$workspace, $student];
        }
        $heading = get_string('journal:teacherheading', 'mod_vimipad');
        $shown = [['Long', 0, 50], ['Long', 2, 20], ['Short', 2, 1], ['None', 2, 0], ['Long', 1, 50]];
        foreach ($shown as [$name, $number, $count]) {
            [$this->workspace] = $submissions[$name];
            $_GET = ['journalpage' => $number];
            $page = $this->page();
            foreach (array_keys($sizes) as $other) {
                $this->assertSame($other === $name ? $count : 0, preg_match_all("/$other \\d{3}\\./", $page), "$name, $other");
            }
            $this->assertSame((int) ($count > 0), substr_count($page, $heading));
            // The links lead to this submission and down to the journal.
            preg_match_all('/href="([^"]*journalpage=[^"]*)"/', $page, $links);
            $this->assertSame($name === 'Long', $links[1] !== []);
            foreach ($links[1] as $link) {
                $link = new \moodle_url(html_entity_decode($link));
                $this->assertEquals($this->snapshot()->id, $link->get_param('snapshotid'));
                $this->assertStringEndsWith('#vimipad-journal', $link->out(false));
            }
        }
        $this->assertStringContainsString('id="vimipad-journal"', $page);

        // A mark that is refused, and then one that is not, leave the journal and other marks alone.
        [, $student] = $submissions['Long'];
        $journal = $DB->get_records('vimipad_journalentry', [], 'id');
        $this->assertTrue($this->send(['savegrade' => 1, 'grade' => '51', 'feedback' => 'x', 'journalpage' => 1]));
        $this->assertSame(0, $DB->count_records('vimipad_grade'));
        $this->assertTrue($this->send(['savegrade' => 1, 'grade' => '40', 'feedback' => 'x', 'journalpage' => 1]));
        $this->assertEquals([$student->id => 40], $DB->get_records_menu('vimipad_grade', [], '', 'userid, grade'));
        $grades = grade_get_grades($this->course->id, 'mod', 'vimipad', $this->instance->id, array_map(
            static fn(array $submission): int => (int) $submission[1]->id,
            array_values($submissions)
        ))->items[0]->grades;
        $this->assertEquals([40, null, null], array_values(array_map(static fn($grade) => $grade->grade, $grades)));
        $this->assertEquals($journal, $DB->get_records('vimipad_journalentry', [], 'id'));
    }

    /**
     * What a teacher writes is kept as it is, and is only text wherever it is shown.
     */
    public function test_texts_are_kept(): void {
        global $DB;
        $this->prepare();
        $text = 'If a<b, then c>d. I <3 it & <script>alert(1)</script>';
        $this->send(['addannotation' => 1, 'commenttext' => $text]);
        $this->assertSame($text, $DB->get_field('vimipad_annotation', 'commenttext', []));
        $this->send(['savegrade' => 1, 'grade' => '40', 'feedback' => $text]);
        $this->assertSame($text, $DB->get_field('vimipad_grade', 'feedback', []));
        $this->assertSame(
            [$text, (string) FORMAT_PLAIN],
            array_values((array) $DB->get_record(
                'grade_grades',
                ['userid' => $this->student->id, 'rawgrade' => 40],
                'feedback, feedbackformat'
            ))
        );
        $sent = $this->ai($text);
        $this->send(['genai' => 1, 'ainotes' => $text]);
        $this->assertStringContainsString($text, $sent->prompts[0]);
        $draftid = $DB->get_field('vimipad_aifeedback', 'id', []);
        $this->send(['acceptai' => 1, 'aifeedbackid' => $draftid, 'acceptedtext' => $text]);
        $this->assertSame($text, $DB->get_field('vimipad_aifeedback', 'acceptedtext', []));

        $page = $this->page();
        $this->assertSame(3, substr_count($page, s($text)));
        $instance = $DB->get_record('vimipad', ['id' => $this->instance->id]);
        $feedback = \mod_vimipad\local\output\feedback_panel::render($this->context, $instance, (int) $this->student->id);
        $this->assertStringContainsString('If a&lt;b, then c&gt;d. I &lt;3 it &amp; &lt;script', $feedback);
        foreach ([$page, $feedback] as $html) {
            $this->assertStringNotContainsString('<script>alert', $html);
        }
    }

    /**
     * Grade and feedback reach the member, and an empty grade is no zero.
     */
    public function test_grade(): void {
        global $DB;
        $this->prepare();
        $this->assertTrue($this->send(['savegrade' => 1, 'grade' => '40', 'feedback' => 'Good']));
        $grade = $DB->get_record('vimipad_grade', ['userid' => $this->student->id], '*', MUST_EXIST);
        $this->assertEquals(40, $grade->grade);
        $this->assertSame('Good', $grade->feedback);
        $this->assertStringContainsString('Good', $this->page());

        // What is no number from 0 to 50 changes nothing: not the grade, not the feedback, and
        // nothing about the submission. It never turns into a 0.
        $stored = fn(): string => json_encode([
            $this->state(), $DB->get_records('grade_grades', null, 'id', 'id, rawgrade, finalgrade, feedback'),
            $DB->get_records('vimipad_snapshot'),
        ]);
        $before = $stored();
        foreach (['abc', '40 points', '-1', '50.01', '1e999', 'INF', 'NAN', '0b1', '4 0a', '1.2.3'] as $points) {
            $this->assertTrue($this->send(['savegrade' => 1, 'grade' => $points, 'feedback' => 'Lost?']));
            $this->assertSame($before, $stored(), $points);
        }
        foreach (['0' => 0, ' 7.5 ' => 7.5, '50' => 50, '1e1' => 10] as $points => $number) {
            $this->assertTrue($this->send(['savegrade' => 1, 'grade' => (string) $points, 'feedback' => 'Good']));
            $this->assertEquals($number, $DB->get_field('vimipad_grade', 'grade', ['userid' => $this->student->id]), $points);
        }

        $this->assertTrue($this->send(['savegrade' => 1, 'grade' => '', 'feedback' => 'Later']));
        $this->assertNull($DB->get_field('vimipad_grade', 'grade', ['userid' => $this->student->id]));
    }

    /**
     * A map handed back can be edited again.
     */
    public function test_reopening(): void {
        global $DB;
        $this->prepare();
        $this->assertEquals(1, $DB->get_field('vimipad_workspace', 'locked', ['id' => $this->workspace->id]));
        $this->assertTrue($this->send(['reopen' => 1]));
        $this->assertEquals(0, $DB->get_field('vimipad_workspace', 'locked', ['id' => $this->workspace->id]));
        $this->assertStringNotContainsString('name="reopen"', $this->page());
    }

    /**
     * Without an AI service nothing is generated, and the page offers nothing.
     */
    public function test_without_ai_service(): void {
        global $DB;
        $this->prepare();
        $this->assertTrue($this->send(['genai' => 1]));
        $this->assertSame(0, $DB->count_records('vimipad_aifeedback'));
        $this->assertStringNotContainsString('name="genai"', $this->page());
    }

    /**
     * Turn the AI on for the teacher, with a service that answers as told.
     *
     * @param string|\Throwable $answer What it says, or how it fails.
     * @param int $calls How often it is to be asked.
     * @return \stdClass Holds the prompts sent, in "prompts".
     */
    private function ai(string|\Throwable $answer, int $calls = 1): \stdClass {
        global $DB;
        $DB->set_field('vimipad', 'aienabled', 1, ['id' => $this->instance->id]);
        \core_ai\manager::user_policy_accepted((int) $this->teacher->id, $this->context->id);
        $sent = (object) ['prompts' => []];
        $manager = $this->getMockBuilder(\core_ai\manager::class)->disableOriginalConstructor()
            ->onlyMethods(['process_action'])->getMock();
        $manager->expects($this->exactly($calls))->method('process_action')->willReturnCallback(
            function (\core_ai\aiactions\base $action) use ($answer, $sent): \core_ai\aiactions\responses\response_base {
                $sent->prompts[] = $action->get_configuration('prompttext');
                if ($answer instanceof \Throwable) {
                    throw $answer;
                }
                $response = $this->createMock(\core_ai\aiactions\responses\response_generate_text::class);
                $response->method('get_success')->willReturn(true);
                $response->method('get_response_data')->willReturn(['generatedcontent' => $answer, 'model' => 'm<1>']);
                return $response;
            }
        );
        \core\di::set(\core_ai\manager::class, $manager);
        return $sent;
    }

    /**
     * The page after the button for a score by the AI was pressed.
     *
     * @return string
     */
    private function page_with_ai_score(): string {
        $_POST = ['runai' => 1, 'sesskey' => sesskey()];
        return $this->page();
    }

    /**
     * What the AI says appears as a suggestion. An answer without a usable score is
     * no zero, neither is a failure, and nothing of it reaches a grade.
     */
    public function test_ai_score(): void {
        global $DB;
        $suggestion = static fn(int $percent, float $grade): string => get_string('scoresuggestion', 'mod_vimipad', (object) [
            'percent' => $percent, 'grade' => format_float($grade, 2), 'max' => format_float(50, 2),
        ]);
        $answers = [
            // The answer, the suggestion it makes if any, and what else is shown.
            ["SCORE: 0\nNothing <b>fits</b>.", $suggestion(0, 0), 'Nothing &lt;b&gt;fits&lt;/b&gt;.'],
            ["SCORE: 80\nGood work.", $suggestion(80, 40), 'Good work.'],
            ['I would rather not say.', null, 'I would rather not say.'],
            ["SCORE: 180\nVery good.", null, 'Very good.'],
            [new \RuntimeException('refused'), null, null],
        ];
        foreach ($answers as [$answer, $suggested, $words]) {
            $this->prepare();
            $before = json_encode([$DB->get_records('vimipad_grade'), $DB->get_records('vimipad_aifeedback'), $this->snapshot()]);
            $this->ai($answer);
            $page = $this->page_with_ai_score();
            $this->assertSame((int) ($suggested !== null), substr_count($page, 'alert-secondary'));
            $this->assertSame((int) ($suggested === null && $words !== null), substr_count($page, 'alert-warning mt-2'));
            $this->assertStringContainsString($suggested ?? '', $page);
            if ($words === null) {
                $this->assertStringContainsString(get_string('error:aifailed', 'mod_vimipad'), $page);
            } else {
                $this->assertStringContainsString($words, $page);
            }
            $this->assertSame($before, json_encode([
                $DB->get_records('vimipad_grade'), $DB->get_records('vimipad_aifeedback'), $this->snapshot(),
            ]));
        }
    }

    /**
     * Opening the page asks nobody; neither does a link, a request without the
     * session key, or a scorer the activity does not use. Who may not use the AI sees no
     * trace of it.
     */
    public function test_ai_score_only_on_request(): void {
        global $DB;
        $this->prepare();
        $this->ai('SCORE: 50', 0);
        $this->assertStringContainsString('name="runai"', $this->page());

        $_GET = ['runai' => 1, 'sesskey' => sesskey()];
        $this->assertStringNotContainsString('50%', $this->page());
        $_GET = [];
        $_POST = ['runai' => 1, 'sesskey' => 'wrong'];
        try {
            $this->assertStringNotContainsString('50%', $this->page());
        } catch (\moodle_exception $e) {
            ob_end_clean();
            $this->assertSame('invalidsesskey', $e->errorcode);
        }

        $_POST = [];
        foreach ([['aienabled', 0, 1], ['aienabled', 1, 0]] as [$field, $value, $site]) {
            $DB->set_field('vimipad', $field, $value, ['id' => $this->instance->id]);
            set_config('enableai', $site, 'mod_vimipad');
            $page = $this->page();
            $this->assertStringNotContainsString('name="runai"', $page);
            $this->assertStringNotContainsString('name="genai"', $page);
            $this->assertStringNotContainsString(get_string('ai:heading', 'mod_vimipad'), $page);
        }
    }

    /**
     * The service gets the task, the map and the notes, and nobody's name. The draft
     * waits for the teacher, and is feedback only once accepted.
     */
    public function test_ai_draft(): void {
        global $DB;
        $this->prepare(['intro' => 'Explain the water cycle.']);
        $sent = $this->ai('A solid <i>start</i>.', 2);
        $this->assertTrue($this->send(['genai' => 1, 'ainotes' => 'Ask about clouds.', 'aipoints' => '40']));

        $prompt = $sent->prompts[0];
        foreach (['Explain the water cycle.', 'River', 'Ask about clouds.', '40'] as $part) {
            $this->assertStringContainsString($part, $prompt);
        }
        foreach ([$this->student, $this->teacher] as $person) {
            foreach (['firstname', 'lastname', 'email', 'username'] as $field) {
                $this->assertStringNotContainsString($person->$field, $prompt);
            }
        }
        // Half a point reaches the service as such, and what is no number does not get that far.
        $this->assertTrue($this->send(['genai' => 1, 'aipoints' => '12.5']));
        $this->assertStringContainsString('12.5', $sent->prompts[1]);
        $DB->delete_records('vimipad_aifeedback', ['id' => $DB->get_field_sql('SELECT MAX(id) FROM {vimipad_aifeedback}')]);
        foreach (['many', '-1', '51', '1e999'] as $points) {
            $this->assertTrue($this->send(['genai' => 1, 'aipoints' => $points]));
        }
        $this->assertCount(2, $sent->prompts);
        $draft = $DB->get_record('vimipad_aifeedback', [], '*', MUST_EXIST);
        $this->assertNull($draft->promptcontextjson);
        $this->assertNull($draft->acceptedtext);
        $page = $this->page();
        $this->assertStringContainsString('A solid &lt;i&gt;start&lt;/i&gt;.', $page);
        $this->assertStringContainsString('m&lt;1&gt;', $page);
        $this->assertSame(0, $DB->count_records('vimipad_grade'));

        $this->assertTrue($this->send(['acceptai' => 1, 'aifeedbackid' => $draft->id, 'acceptedtext' => 'My own words.']));
        $this->assertStringContainsString('My own words.', $this->page());
        $this->assertSame(0, $DB->count_records('vimipad_grade'));
    }

    /**
     * A failing service and a policy nobody agreed to leave no draft behind.
     */
    public function test_ai_draft_that_fails(): void {
        global $DB;
        $this->prepare();
        $this->ai(new \RuntimeException('key sk-123 refused'));
        $this->assertTrue($this->send(['genai' => 1]));
        $this->assertSame(0, $DB->count_records('vimipad_aifeedback'));

        $this->prepare();
        $this->ai('Text', 0);
        $DB->delete_records('ai_policy_register');
        \cache::make('core', 'ai_policy')->purge();
        $this->assertTrue($this->send(['genai' => 1]));
        $this->assertSame(0, $DB->count_records('vimipad_aifeedback'));
        $this->assertStringContainsString(get_string('ai:policyrequired', 'mod_vimipad'), $this->page());
    }

    /**
     * An accepted draft has to belong to the submission on the page.
     */
    public function test_ai_draft_of_another_submission(): void {
        global $DB;
        $this->prepare();
        $draft = (new \mod_vimipad\local\service\ai_feedback_service())
            ->store_draft((int) $this->snapshot()->id + 1000, (int) $this->teacher->id, 'Prompt', 'Draft', 'Service');
        $before = $DB->get_records('vimipad_aifeedback');
        try {
            $this->send(['acceptai' => 1, 'aifeedbackid' => $draft, 'acceptedtext' => 'Taken']);
        } catch (\moodle_exception $refused) {
            unset($refused);
        }
        $this->assertEquals($before, $DB->get_records('vimipad_aifeedback'));
    }

    /**
     * With a rubric or a marking guide the grade comes from there, never from a
     * field sent along.
     */
    public function test_marking_guide(): void {
        global $DB;
        $this->prepare();
        $this->getDataGenerator()->get_plugin_generator('gradingform_guide')
            ->get_test_guide($this->context, 'mod_vimipad', 'submissions');
        $this->assertFalse($this->send(['savegrade' => 1, 'grade' => '50', 'feedback' => 'Direct']));
        $this->assertSame(0, $DB->count_records('vimipad_grade'));
        $html = $this->page();
        $this->assertStringContainsString(get_string('gradingmethod', 'mod_vimipad'), $html);
        $this->assertStringContainsString('advancedgrading', $html);
    }

    /**
     * What is entered in the marking guide becomes the grade. A learner cannot send it.
     */
    public function test_grade_by_marking_guide(): void {
        global $DB;
        $this->prepare();
        $guides = $this->getDataGenerator()->get_plugin_generator('gradingform_guide');
        $controller = $guides->get_test_guide($this->context, 'mod_vimipad', 'submissions');
        $snapshotid = (int) $this->snapshot()->id;
        $points = [
            'Spelling mistakes' => ['remark' => 'Fine', 'score' => 20],
            'Pictures' => ['remark' => 'Some', 'score' => 10],
        ];
        $guide = $guides->get_submitted_form_data($controller, $snapshotid, $points);
        $fields = form\grade_form::mock_generate_submit_keys(['advancedgrading' => $guide, 'feedback' => 'By the guide']);
        $before = $this->state();
        $this->setUser($this->student);
        try {
            $this->send($fields);
            $this->fail('A learner graded.');
        } catch (\required_capability_exception $refused) {
            $this->assertEquals($before, $this->state());
        }
        $this->setUser($this->teacher);
        $fields = form\grade_form::mock_generate_submit_keys(['advancedgrading' => $guide, 'feedback' => 'By the guide']);
        $this->assertTrue($this->send($fields));
        $grade = $DB->get_record('vimipad_grade', ['userid' => $this->student->id], '*', MUST_EXIST);
        // The guide has 40 points, the activity 50.
        $this->assertEqualsWithDelta(37.5, (float) $grade->grade, 0.01);
        $this->assertSame('By the guide', $grade->feedback);
        $this->assertSame(1, $DB->count_records('vimipad_gradeinstance', ['snapshotid' => $snapshotid]));
    }

    /**
     * Forms that Moodle offers for grading.
     *
     * @return array[]
     */
    public static function method_provider(): array {
        return [
            'rubric' => ['rubric', 'Spelling is important', 1, 2, 'gradingform_rubric_fillings'],
            'marking guide' => ['guide', 'Spelling mistakes', 20, 5, 'gradingform_guide_fillings'],
        ];
    }

    /**
     * A rubric or marking guide that is sent again as it is changes nothing. Another criterion or remark is a
     * change, even if the points are the same in the end. If the gradebook refuses, it is logged once that is over.
     *
     * @dataProvider method_provider
     * @param string $method The form.
     * @param string $criterion Its first criterion.
     * @param int $points The points for that.
     */
    public function test_the_same_form_again(string $method, string $criterion, int $points): void {
        global $CFG, $DB;
        require_once($CFG->libdir . '/gradelib.php');
        require_once(__DIR__ . '/fixtures/failing_database.php');
        $this->prepare();
        $forms = $this->getDataGenerator()->get_plugin_generator("gradingform_$method");
        $controller = $forms->{"get_test_$method"}($this->context, 'mod_vimipad', 'submissions');
        $sink = $this->redirectEvents();
        $fill = function (
            array $scores,
            string $remark = 'Fine',
            string $feedback = 'All'
        ) use (
            $forms,
            $controller,
            $criterion
        ): void {
            $filled = $forms->get_submitted_form_data($controller, (int) $this->snapshot()->id, [
                $criterion => ['score' => $scores[0], 'remark' => $remark],
                'Pictures' => ['score' => $scores[1], 'remark' => ''],
            ]);
            self::forget_form();
            $this->assertTrue($this->send(
                form\grade_form::mock_generate_submit_keys(['advancedgrading' => $filled, 'feedback' => $feedback])
            ));
        };
        $logged = function () use ($sink): int {
            $graded = array_filter($sink->get_events(), static fn($one): bool => $one instanceof event\snapshot_graded);
            $sink->clear();
            return count($graded);
        };
        $grades = fn(): array => [
            (float) $DB->get_field('vimipad_grade', 'grade', ['vimipadid' => $this->instance->id]),
            (float) grade_get_grades($this->course->id, 'mod', 'vimipad', $this->instance->id, $this->student->id)
                ->items[0]->grades[$this->student->id]->grade,
        ];
        $fill([$points, 1]);
        $this->assertSame(1, $logged());
        $grade = $grades();
        $this->assertSame($grade[0], $grade[1]);
        $fill([$points, 1]);
        $this->assertSame(0, $logged());

        $fill([$points, 1], 'Better');
        $this->assertSame(1, $logged());
        $fill([$points, 1], 'Better');
        $this->assertSame(0, $logged());
        // Two points less here and one more there would be another grade, one each is the same.
        $fill([$points - 1, 2], 'Better');
        $this->assertSame(1, $logged());
        $this->assertSame($grade, $grades());
        $fill([$points - 1, 2], 'Better');
        $this->assertSame(0, $logged());
        $fill([$points - 1, 2], 'Better', 'All in all');
        $this->assertSame(1, $logged());

        // The database breaks down after the form has been stored.
        $broken = fixtures\failing_database::during('grade_grades', 0, fn() => $fill([$points, 2], 'Better', 'All in all'));
        $this->assertTrue($broken);
        $this->assertSame(0, $logged());
        $fill([$points, 2], 'Better', 'All in all');
        $this->assertSame(1, $logged());

        // The activity is locked in the gradebook.
        $item = \grade_item::fetch(['itemmodule' => 'vimipad', 'iteminstance' => $this->instance->id]);
        $item->set_locked(1, false, false);
        [$old] = $grades();
        $fill([$points - 1, 0], 'Better', 'All in all');
        $this->assertSame(0, $logged());
        [$here, $there] = $grades();
        $this->assertSame($old, $there);
        $this->assertLessThan($old, $here);
        $reason = fn(array $refused): string => local\page\grading_actions::reason((int) $this->instance->id, $refused);
        $this->assertSame(get_string('gradeitemislocked', 'grades'), $reason([(int) $this->student->id]));
        $item->set_locked(0, false, false);
        $fill([$points - 1, 0], 'Better', 'All in all');
        $this->assertSame(1, $logged());
        $this->assertSame([$here, $here], $grades());

        // Only the grade of this learner is locked.
        \grade_grade::fetch(['itemid' => $item->id, 'userid' => $this->student->id])->set_locked(1, false, false);
        $fill([$points, 0], 'Better', 'All in all');
        $this->assertSame(0, $logged());
        $name = s(fullname($this->student));
        $this->assertSame(get_string('gradelocked', 'grades') . " ($name)", $reason([(int) $this->student->id]));
        // Of many a few are named. If it is not a lock, it says so.
        $many = [(int) $this->student->id];
        for ($i = 0; $i < 10; $i++) {
            $many[] = (int) $this->getDataGenerator()->create_user()->id;
        }
        $this->assertStringStartsWith(get_string('errorsavegrade', 'grades') . ' (', $reason($many));
        $this->assertStringEndsWith(', …)', $reason($many));
    }

    /**
     * A filled rubric or marking guide belongs to the restored submission as it did to the
     * old one: the grader sees it, and grading again changes it.
     *
     * @dataProvider method_provider
     * @param string $method The form.
     * @param string $criterion Its first criterion.
     * @param int $points The points for that.
     * @param int $better Other points for that.
     * @param string $table Where the form keeps what was filled in.
     */
    public function test_filled_form_after_restore(
        string $method,
        string $criterion,
        int $points,
        int $better,
        string $table
    ): void {
        global $DB;
        $this->prepare();
        $forms = $this->getDataGenerator()->get_plugin_generator("gradingform_$method");
        $controller = $forms->{"get_test_$method"}($this->context, 'mod_vimipad', 'submissions');
        $fill = function (int $score, string $remark) use ($forms, &$controller, $criterion): void {
            $filled = $forms->get_submitted_form_data($controller, (int) $this->snapshot()->id, [
                $criterion => ['score' => $score, 'remark' => $remark],
                'Pictures' => ['score' => 1, 'remark' => 'One <b>picture'],
            ]);
            self::forget_form();
            $this->assertTrue($this->send(
                form\grade_form::mock_generate_submit_keys(['advancedgrading' => $filled, 'feedback' => 'All in all'])
            ));
        };
        $fill($points, 'Mind the gap');
        $this->assertStringContainsString('Mind the gap', $this->fresh_page());
        $old = [$this->snapshot(), $DB->get_record('vimipad_gradeinstance', [], '*', MUST_EXIST), $DB->get_records($table)];
        $grade = $DB->get_field('vimipad_grade', 'grade', ['vimipadid' => $this->instance->id]);

        // Neither a copy without the submissions nor one with them changes anything here.
        $this->restore_course(false);
        $this->assertSame(1, $DB->count_records('vimipad_gradeinstance'));
        $new = $this->restore_course(true);
        $this->assertEquals($old[1], $DB->get_record('vimipad_gradeinstance', ['id' => $old[1]->id]));
        $this->assertEquals($old[2], array_intersect_key($DB->get_records($table), $old[2]));

        [$source, $sourcecontext] = [$this->instance, $this->context];
        $this->course = get_course($new);
        $this->instance = $DB->get_record('vimipad', ['course' => $new], '*', MUST_EXIST);
        $this->instance->cmid = get_coursemodule_from_instance('vimipad', $this->instance->id)->id;
        $this->context = \context_module::instance($this->instance->cmid);
        $this->workspace = $DB->get_record('vimipad_workspace', ['vimipadid' => $this->instance->id], '*', MUST_EXIST);
        $snapshot = (int) $this->snapshot()->id;
        $this->assertNotEquals($old[0]->id, $snapshot);

        // One filled form, of this submission and in the grading area of this activity.
        $link = $DB->get_record('vimipad_gradeinstance', ['snapshotid' => $snapshot], '*', MUST_EXIST);
        $this->assertNotEquals($old[1]->instanceid, $link->instanceid);
        $this->assertEquals([$this->teacher->id, $old[1]->timemodified], [$link->raterid, $link->timemodified]);
        $filled = $DB->get_record('grading_instances', ['id' => $link->instanceid], '*', MUST_EXIST);
        $this->assertEquals([$snapshot, $this->teacher->id], [$filled->itemid, $filled->raterid]);
        $area = $DB->get_field_sql(
            'SELECT a.contextid FROM {grading_areas} a JOIN {grading_definitions} d ON d.areaid = a.id WHERE d.id = ?',
            [$filled->definitionid]
        );
        $this->assertEquals($this->context->id, $area);
        $fillings = $DB->get_records($table, ['instanceid' => $filled->id], 'id');
        $this->assertSame(['Mind the gap', 'One <b>picture'], array_values(array_column($fillings, 'remark')));
        $this->assertEquals($grade, $DB->get_field('vimipad_grade', 'grade', ['vimipadid' => $this->instance->id]));

        // The grader finds it filled in, and changes it.
        $this->assertStringContainsString('Mind the gap', $this->fresh_page());
        $controller = get_grading_manager($this->context, 'mod_vimipad', 'submissions')->get_active_controller();
        $fill($better, 'Better');
        $this->assertNotEquals($grade, $DB->get_field('vimipad_grade', 'grade', ['vimipadid' => $this->instance->id]));
        $this->assertSame(1, $DB->count_records('vimipad_gradeinstance', ['snapshotid' => $snapshot]));
        $this->assertStringContainsString('Better', $this->fresh_page());

        // The original is still what it was.
        $this->assertEquals($grade, $DB->get_field('vimipad_grade', 'grade', ['vimipadid' => $source->id]));
        $this->assertEquals($old[2], array_intersect_key($DB->get_records($table), $old[2]));
        $this->assertNotEquals($sourcecontext->id, $this->context->id);
    }

    /**
     * The page as the grader sees it when opening it again.
     *
     * @return string
     */
    private function fresh_page(): string {
        self::forget_form();
        $this->assertFalse($this->send([], 'GET'));
        return $this->page();
    }

    /**
     * Copy the course by backup and restore.
     *
     * @param bool $users Whether to take the submissions along.
     * @return int The new course.
     */
    private function restore_course(bool $users): int {
        global $CFG;
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
        $CFG->backup_file_logger_level = \backup::LOG_NONE;
        $this->setAdminUser();
        $set = function (\base_plan $plan) use ($users): void {
            $plan->get_setting('users')->set_status(\backup_setting::NOT_LOCKED);
            $plan->get_setting('users')->set_value($users);
        };
        $backup = new \backup_controller(
            \backup::TYPE_1COURSE,
            $this->course->id,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            \backup::MODE_IMPORT,
            get_admin()->id
        );
        $set($backup->get_plan());
        $backup->execute_plan();
        $new = \restore_dbops::create_new_course('Copy', 'copy' . (int) $users, $this->course->category);
        $restore = new \restore_controller(
            $backup->get_backupid(),
            $new,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            get_admin()->id,
            \backup::TARGET_NEW_COURSE
        );
        $set($restore->get_plan());
        $this->assertTrue($restore->execute_precheck());
        $restore->execute_plan();
        $backup->destroy();
        $restore->destroy();
        $this->setUser($this->teacher);
        return $new;
    }

    /**
     * What peers wrote is summed up for the grader.
     */
    public function test_peer_reviews(): void {
        $this->prepare(['peerreviewmode' => 1]);
        $peer = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $maps = $this->getDataGenerator()->get_plugin_generator('mod_vimipad');
        $this->assertStringNotContainsString(get_string('peerreviewaggregate', 'mod_vimipad'), $this->page());
        $maps->create_peer_review($this->snapshot(), (int) $peer->id, [
            'status' => 1, 'score' => 0.6, 'reviewcomment' => 'Clear <u>map</u>',
        ]);
        $html = $this->page();
        $this->assertStringContainsString(get_string('peerreviewaggregate', 'mod_vimipad'), $html);
        $this->assertStringContainsString('60', $html);
        $this->assertStringContainsString('Clear &lt;u&gt;map', $html);
    }
}
