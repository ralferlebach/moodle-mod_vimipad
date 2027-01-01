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

use mod_vimipad\local\service\consensus_service;
use mod_vimipad\local\service\workspace_service;

// A page is no class, so no annotation can name it. Without one all of them count.
// phpcs:disable moodle.PHPUnit.TestCaseCovers

/**
 * The pages themselves: who gets in, what they do and what they print.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class pages_test extends \advanced_testcase {
    /** @var string Text that must never reach a page as it is. */
    private const EVIL = '"><script>alert(1)</script>';

    /** @var \stdClass The course. */
    private \stdClass $course;

    /** @var \stdClass The activity. */
    private \stdClass $instance;

    /** @var \stdClass[] People by name: Teacher, Ada, Ben, Cem, Dora. */
    private array $people = [];

    /** @var \stdClass[] Groups by name. */
    private array $groups = [];

    /** @var array[] The last page: calls of AMD modules. */
    private array $amd = [];

    /**
     * An activity with a teacher and four learners.
     *
     * @param array $settings Settings of the activity.
     */
    private function prepare(array $settings = []): void {
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course(['fullname' => 'Course' . self::EVIL, 'enablecompletion' => 1]);
        $this->instance = $gen->create_module('vimipad', $settings + [
            'course' => $this->course->id, 'name' => 'Pad' . self::EVIL, 'grade' => 50,
        ]);
        $this->people['Teacher'] = $gen->create_and_enrol($this->course, 'editingteacher', ['firstname' => 'Teacher']);
        foreach (['Ada', 'Ben', 'Cem', 'Dora'] as $name) {
            $this->people[$name] = $gen->create_and_enrol($this->course, 'student', ['firstname' => $name, 'lastname' => 'X']);
        }
        $this->setUser($this->people['Teacher']);
    }

    /**
     * An activity with maps of two groups: Ada, Ben and Dora in A, Cem in B.
     *
     * @param array $settings Settings of the activity.
     */
    private function prepare_groups(array $settings = []): void {
        $this->prepare($settings + ['collaborationmode' => workspace_service::MODE_GROUP, 'groupmode' => SEPARATEGROUPS]);
        $gen = $this->getDataGenerator();
        foreach (['A' => ['Ada', 'Ben', 'Dora'], 'B' => ['Cem']] as $name => $members) {
            $this->groups[$name] = $gen->create_group(['courseid' => $this->course->id, 'name' => "Group $name" . self::EVIL]);
            foreach ($members as $member) {
                groups_add_member($this->groups[$name]->id, $this->people[$member]->id);
            }
        }
    }

    /**
     * Open a page as a browser would.
     *
     * @param string $name The file.
     * @param array $params The parameters.
     * @param bool $post Whether they are sent with a form.
     * @return string What it prints.
     */
    private function open(string $name, array $params, bool $post = false): string {
        global $CFG, $OUTPUT, $PAGE;
        [$_GET, $_POST] = $post ? [[], $params + ['sesskey' => sesskey()]] : [$params, []];
        $PAGE = new \moodle_page();
        $OUTPUT = new \core\output\bootstrap_renderer();
        ob_start();
        try {
            // Outside of this class, as a web server does it.
            \Closure::bind(static function (string $vimipage): void {
                global $CFG, $COURSE, $DB, $OUTPUT, $PAGE, $SESSION, $USER;
                include($vimipage);
            }, null, null)($CFG->dirroot . '/mod/vimipad/' . $name);
            $calls = new \ReflectionProperty(\page_requirements_manager::class, 'amdjscode');
            $this->amd = $calls->getValue($PAGE->requires);
            return ob_get_contents();
        } finally {
            if (function_exists('vimi_keep_branches')) {
                // The measurement of branches, see .github/scripts/branch_coverage.php.
                vimi_keep_branches();
            }
            ob_end_clean();
            [$_GET, $_POST] = [[], []];
        }
    }

    /**
     * Open the main page.
     *
     * @param array $params The parameters besides the course module.
     * @param bool $post Whether they are sent with a form.
     * @return string What it prints.
     */
    private function view(array $params = [], bool $post = false): string {
        $page = $this->open('view.php', $params + ['id' => $this->instance->cmid], $post);
        $this->assertStringNotContainsString(self::EVIL, $page);
        $this->assertStringNotContainsString('<script>alert(1)', $page);
        return $page;
    }

    /**
     * Open a page that must not appear.
     *
     * @param string $code The expected error.
     * @param string $name The file.
     * @param array $params The parameters.
     * @param bool $post Whether they are sent with a form.
     */
    private function refused(string $code, string $name, array $params, bool $post = false): void {
        try {
            $this->open($name, $params, $post);
            $this->fail("$name must not open.");
        } catch (\moodle_exception $e) {
            $this->assertSame($code, $e->errorcode, $name);
        }
    }

    /**
     * Send a form of the main page. It ends with a redirect, which tests cannot follow.
     *
     * @param array $params What the form sends.
     */
    private function act(array $params): void {
        $this->refused('redirecterrordetected', 'view.php', $params + ['id' => $this->instance->cmid], true);
    }

    /**
     * Whether the last page started an AMD module.
     *
     * @param string $module The module.
     * @return bool
     */
    private function starts(string $module): bool {
        return str_contains(implode("\n", $this->amd), $module);
    }

    /**
     * The map of somebody, handed in if wanted.
     *
     * @param string $name Who.
     * @param bool $submit Whether to hand it in.
     * @return \stdClass The workspace.
     */
    private function map(string $name, bool $submit = false): \stdClass {
        $before = $GLOBALS['USER'];
        $this->setUser($this->people[$name]);
        $workspace = $this->getDataGenerator()->get_plugin_generator('mod_vimipad')->create_workspace(
            $this->instance,
            (int) $this->people[$name]->id,
            [['stableid' => 'node_aaaaaaaaaaaa', 'label' => 'Concept' . self::EVIL]],
            $submit
        );
        $this->setUser($before);
        return $workspace;
    }

    /**
     * Turn the map of a person into that of their group.
     *
     * @param \stdClass $workspace The map.
     * @param string $group The group.
     */
    private function give(\stdClass $workspace, string $group): void {
        global $DB;
        $DB->update_record('vimipad_workspace', (object) [
            'id' => $workspace->id, 'userid' => null, 'groupid' => $this->groups[$group]->id,
        ]);
    }

    /**
     * The map that somebody's group has handed in.
     *
     * @param string $name Who hands it in.
     * @return \stdClass The workspace.
     */
    private function hand_in_for_group(string $name): \stdClass {
        global $DB;
        $before = $GLOBALS['USER'];
        $this->setUser($this->people[$name]);
        $userid = (int) $this->people[$name]->id;
        $context = \context_module::instance($this->instance->cmid);
        $workspace = (new workspace_service())->get_or_create_for_user($this->instance, $context, $userid);
        $this->getDataGenerator()->get_plugin_generator('mod_vimipad')
            ->create_node($workspace, ['label' => 'Draft' . self::EVIL, 'createdby' => $userid, 'modifiedby' => $userid]);
        (new \mod_vimipad\local\service\snapshot_service())
            ->create_submission($this->instance, $workspace, $context, $userid);
        $this->setUser($before);
        return $DB->get_record('vimipad_workspace', ['id' => $workspace->id]);
    }

    /**
     * The tabs that a page offers.
     *
     * @param string $page The page.
     * @return string[]
     */
    private function tabs(string $page): array {
        preg_match_all('~<a[^>]*href="[^"]*/mod/vimipad/view\.php\?[^"]*tab=(\w+)[^"]*"[^>]*title~', $page, $matches);
        return array_values(array_unique($matches[1]));
    }

    /**
     * Everybody gets the tabs they may use and the editor for their own map. A teacher
     * may look at the map of a learner, but not change it.
     */
    public function test_editor(): void {
        $this->prepare(['intro' => 'Introduction']);
        $page = $this->view();
        // Moodle has it in the header of the activity. Once is enough.
        $this->assertStringNotContainsString('Introduction', $page);
        $this->assertStringContainsString('data-readonly="0"', $page);
        $this->assertStringContainsString('data-importgroups="0"', $page);
        $this->assertTrue($this->starts('mod_vimipad/init'));
        foreach (['Ada X', 'Ben X', 'Cem X'] as $name) {
            $this->assertStringContainsString($name, $page);
        }
        $ada = (int) $this->people['Ada']->id;
        $page = $this->view(['targettype' => 'user', 'targetid' => $ada, 'tab' => 'list']);
        $this->assertStringContainsString('data-readonly="1"', $page);
        $this->assertStringContainsString('data-targetuserid="' . $ada . '"', $page);
        $this->assertStringContainsString('data-view="list"', $page);
        // The other tabs stay with this learner.
        $this->assertStringContainsString("targettype=user&targetid=$ada&tab=journal", $page);

        // A learner cannot ask for the map of another one, and unknown tabs lead to the map.
        $this->setUser($this->people['Ben']);
        $page = $this->view(['targettype' => 'user', 'targetid' => $ada, 'tab' => 'grade']);
        $this->assertStringContainsString('data-targetuserid="0"', $page);
        $this->assertStringContainsString('data-view="canvas"', $page);
        $this->assertStringNotContainsString('Ada X', $page);

        // Whoever may only look has no map of their own to edit.
        $viewer = $this->viewer();
        $this->setUser($viewer);
        $page = $this->view();
        $this->assertStringContainsString(get_string('noaccess', 'mod_vimipad'), $page);
        $this->assertStringNotContainsString('vimipad-editor-root', $page);
        $this->assertFalse($this->starts('mod_vimipad/init'));
        // Looking at the journal leaves no empty map behind either.
        global $DB;
        $maps = $DB->count_records('vimipad_workspace');
        $this->view(['tab' => 'journal']);
        $this->assertSame($maps, $DB->count_records('vimipad_workspace'));
    }

    /**
     * Somebody with nothing but the right to view.
     *
     * @param string[] $rights Further rights.
     * @return \stdClass
     */
    private function viewer(array $rights = []): \stdClass {
        $gen = $this->getDataGenerator();
        $roleid = $gen->create_role();
        foreach (['mod/vimipad:view', ...$rights] as $right) {
            assign_capability($right, CAP_ALLOW, $roleid, \context_system::instance(), true);
        }
        $user = $gen->create_user();
        $gen->enrol_user($user->id, $this->course->id, $roleid);
        return $user;
    }

    /**
     * Nobody gets in from outside or without the right to view.
     */
    public function test_closed_doors(): void {
        global $DB;
        $this->prepare();
        $workspace = $this->map('Ada', true);
        $pages = [
            'view.php' => ['id' => $this->instance->cmid],
            'report.php' => ['cmid' => $this->instance->cmid],
            'export.php' => ['cmid' => $this->instance->cmid, 'workspaceid' => $workspace->id],
            'grade.php' => ['id' => $this->instance->cmid, 'snapshotid' => $workspace->snapshotid],
        ];
        $this->setUser($this->getDataGenerator()->create_user());
        foreach ($pages + ['index.php' => ['id' => $this->course->id]] as $name => $params) {
            $this->refused('redirecterrordetected', $name, $params);
        }
        $this->setUser($this->people['Ben']);
        $this->refused('nopermissions', 'report.php', $pages['report.php']);
        $this->refused('nopermissions', 'grade.php', $pages['grade.php']);
        // The link from the gradebook goes on to the submission.
        $this->setUser($this->people['Teacher']);
        $this->refused('redirecterrordetected', 'grade.php', $pages['grade.php']);
        // A submission of another activity is not shown here.
        $other = $this->instance;
        $this->instance = $this->getDataGenerator()->create_module('vimipad', ['course' => $this->course->id]);
        $foreign = $this->map('Ada', true);
        $this->instance = $other;
        $this->refused('invalidrecord', 'view.php', $pages['view.php'] + ['tab' => 'grade', 'snapshotid' => $foreign->snapshotid]);
        $this->assertSame(2, $DB->count_records('vimipad_snapshot'));
    }

    /**
     * The export gives the map as a file, to those who may see the map.
     */
    public function test_export(): void {
        global $DB;
        $this->prepare();
        $workspace = $this->map('Ada');
        $params = ['cmid' => $this->instance->cmid, 'workspaceid' => $workspace->id];
        $this->refused('error:unknownexportformat', 'export.php', $params + ['format' => 'exe']);
        $this->refused('invalidrecord', 'export.php', ['workspaceid' => 0] + $params);
        $service = new local\service\export_service();
        foreach (['json', 'xml'] as $format) {
            $sink = $this->redirectEvents();
            $file = $service->file($this->instance, $workspace, $format);
            $events = $sink->get_events();
            $sink->close();
            $this->assertCount(1, $events);
            $this->assertInstanceOf(event\map_exported::class, $events[0]);
            $this->assertEquals([$workspace->id, ['format' => $format]], [$events[0]->objectid, $events[0]->other]);
            $this->assertSame("application/$format", $file['type']);
            $this->assertStringEndsWith(".$format", $file['name']);
            $this->assertStringNotContainsString('<', $file['name']);
            $this->assertStringContainsString('node_aaaaaaaaaaaa', $file['content']);
        }
        $this->setUser($this->people['Ben']);
        $this->refused('nopermissions', 'export.php', $params);
        $student = $DB->get_field('role', 'id', ['shortname' => 'student']);
        assign_capability('mod/vimipad:export', CAP_PROHIBIT, $student, \context_system::instance(), true);
        $this->setUser($this->people['Ada']);
        $this->refused('nopermissions', 'export.php', $params);
    }

    /**
     * Handing in from the journal tab: only one's own map, only with a form, and once.
     */
    public function test_submission(): void {
        global $DB;
        $this->prepare(['completion' => COMPLETION_TRACKING_AUTOMATIC, 'completionsubmit' => 1]);
        $workspace = $this->map('Ada');
        $snapshots = fn(): int => $DB->count_records('vimipad_snapshot', ['workspaceid' => $workspace->id]);
        $this->setUser($this->people['Ada']);
        $page = $this->view(['tab' => 'journal']);
        $this->assertStringContainsString('name="dosubmit"', $page);
        $this->assertStringContainsString(get_string('journal:none', 'mod_vimipad'), $page);

        // A link does not hand in, nor does a form from elsewhere.
        $this->view(['tab' => 'journal', 'dosubmit' => 1, 'sesskey' => sesskey()]);
        $this->view(['tab' => 'journal', 'dosubmit' => 1, 'sesskey' => 'wrong'], true);
        $this->assertSame(0, $snapshots());

        $sink = $this->redirectEvents();
        $this->act(['tab' => 'journal', 'dosubmit' => 1]);
        $this->assertCount(1, array_filter(
            $sink->get_events(),
            static fn($event): bool => $event instanceof event\snapshot_submitted
        ));
        $this->assertSame(1, $snapshots());
        $page = $this->view(['tab' => 'journal']);
        $this->assertStringContainsString(get_string('editor:submitted', 'mod_vimipad'), $page);
        $this->assertStringNotContainsString('name="dosubmit"', $page);
        // Again it is refused, and the reason is told.
        $this->act(['tab' => 'journal', 'dosubmit' => 1]);
        $this->assertSame(1, $snapshots());
        $this->assertNotEmpty($sink->get_events());
    }

    /**
     * What stands in a journal: one's own entries for a learner, the released ones for a
     * teacher, on several pages if there are many.
     */
    public function test_journal(): void {
        global $DB;
        $this->prepare();
        $workspace = $this->map('Ada');
        $entry = fn(string $text, int $visible, int $time, ?int $revision = null) => $DB->insert_record(
            'vimipad_journalentry',
            (object) [
                'workspaceid' => $workspace->id, 'userid' => $this->people['Ada']->id, 'entrytext' => $text . self::EVIL,
                'visibility' => $visible ? 0 : 1, 'revisionref' => $revision, 'timecreated' => $time, 'timemodified' => $time,
            ]
        );
        $entry('My secret', 0, time());
        $entry('For all', 1, time() - WEEKSECS, 1);
        $this->setUser($this->people['Ada']);
        $page = $this->view(['tab' => 'journal']);
        foreach (['My secret', 'For all', 'data-vimipad-revision="1"', 'data-vimipad-play="r1"', 'Ada X'] as $text) {
            $this->assertStringContainsString($text, $page);
        }
        $this->assertTrue($this->starts('mod_vimipad/revision'));

        $this->setUser($this->people['Teacher']);
        $target = ['tab' => 'journal', 'targettype' => 'user', 'targetid' => $this->people['Ada']->id];
        $page = $this->view($target);
        $this->assertStringContainsString('For all', $page);
        $this->assertStringNotContainsString('My secret', $page);
        $this->assertStringNotContainsString('name="dosubmit"', $page);
        // Somebody who has not begun has no journal, and looking does not begin one.
        $page = $this->view(['targetid' => $this->people['Ben']->id] + $target);
        $this->assertStringContainsString(get_string('journal:none', 'mod_vimipad'), $page);
        $this->assertFalse($DB->record_exists('vimipad_workspace', ['userid' => $this->people['Ben']->id]));

        for ($i = 1; $i <= 50; $i++) {
            $entry("Entry number $i.", 0, time() - 2 * WEEKSECS - $i);
        }
        $this->setUser($this->people['Ada']);
        $first = $this->view(['tab' => 'journal']);
        $second = $this->view(['tab' => 'journal', 'journalpage' => 1]);
        $this->assertStringContainsString('journalpage=1', $first);
        $this->assertStringNotContainsString('Entry number 50.', $first);
        $this->assertStringContainsString('Entry number 50.', $second);
        // A page that does not exist is the first one.
        $this->assertStringNotContainsString('Entry number 50.', $this->view(['tab' => 'journal', 'journalpage' => 9]));
    }

    /**
     * Keep states of a map from the journal tab, look at them, and play how the map came about.
     */
    public function test_states(): void {
        global $DB;
        $this->prepare();
        $this->setUser($this->people['Ben']);
        $page = $this->view(['tab' => 'journal']);
        $this->assertStringContainsString(get_string('states:none', 'mod_vimipad'), $page);
        $this->assertStringNotContainsString('name="keepstate"', $page);
        $workspace = $this->map('Ada');
        $this->setUser($this->people['Ada']);
        $form = function (): array {
            $page = $this->view(['tab' => 'journal']);
            $this->assertStringContainsString('data-vimipad-play="now"', $page);
            $fields = ['tab' => 'journal'];
            foreach (['keepstate', 'revision', 'layoutid'] as $name) {
                $this->assertSame(1, preg_match('/name="' . $name . '" value="(\w+)"/', $page, $found));
                $fields[$name] = $found[1];
            }
            return $fields;
        };
        $fields = $form();
        $this->act($fields);
        $this->act($fields);
        $this->assertSame(1, $DB->count_records('vimipad_savepoint'));
        // A link does not keep anything, and neither does a form without its key.
        $this->view($form());
        $this->assertSame(1, $DB->count_records('vimipad_savepoint'));
        $outdated = $form();
                $DB->set_field('vimipad_workspace', 'currentrevision', 7, ['id' => $workspace->id]);
        $this->act($outdated);
        $this->assertSame(1, $DB->count_records('vimipad_savepoint'));
        $this->act(['tab' => 'journal', 'dosubmit' => 1]);
        $page = $this->view(['tab' => 'journal']);
        $this->assertStringNotContainsString('name="keepstate"', $page);
        foreach (['states:kept', 'states:submission'] as $name) {
            $this->assertSame(1, preg_match('/<span class="badge[^>]*>' . get_string($name, 'mod_vimipad', 1) . '/', $page), $name);
        }
        $this->assertStringContainsString('Ada X', $page);
        // Whoever grades sees one submission in the list, and may play all states.
        $this->setUser($this->people['Teacher']);
        $list = $this->view(['tab' => 'grade']);
        $this->assertSame(1, substr_count($list, 'snapshotid='));
        $page = $this->view(['tab' => 'journal', 'targettype' => 'user', 'targetid' => $this->people['Ada']->id]);
        $this->assertStringNotContainsString('name="keepstate"', $page);
        $this->assertStringContainsString('data-vimipad-play="k', $page);
    }

    /**
     * A group hands in together: one starts, all agree, and the last one hands in.
     */
    public function test_handing_in_together(): void {
        global $DB;
        $this->prepare_groups(['requireallteamsubmit' => 1, 'intro' => '']);
        $workspace = $this->map('Ada');
        $this->give($workspace, 'A');
        $messages = $this->redirectMessages();
        // The form carries the state of the map that the page has shown.
        $seen = function (): string {
            preg_match_all('~name="statetoken" value="(\w+)"~', $this->view(['tab' => 'journal']), $match);
            $this->assertCount(1, array_unique($match[1]));
            return $match[1][0];
        };
        $state = fn(): array => (new consensus_service())->get_status(
            $this->instance,
            $DB->get_record('vimipad_workspace', ['id' => $workspace->id]),
            \context_module::instance($this->instance->cmid)
        );
        $this->setUser($this->people['Ada']);
        $page = $this->view(['tab' => 'journal']);
        $this->assertStringContainsString('name="consensus" value="start"', $page);
        $this->assertStringNotContainsString('name="dosubmit"', $page);

        // No page, or an old one, is no consent.
        $this->act(['tab' => 'journal', 'consensus' => 'start']);
        $this->act(['tab' => 'journal', 'consensus' => 'start', 'statetoken' => str_repeat('0', 64)]);
        $this->act(['tab' => 'journal', 'dosubmit' => 1]);
        $this->assertSame(consensus_service::STATE_OPEN, (int) $state()['state']);
        $old = $seen();
        $this->act(['tab' => 'journal', 'consensus' => 'start', 'statetoken' => $old]);
        $this->assertSame(consensus_service::STATE_VOTING, (int) $state()['state']);
        $this->act(['tab' => 'journal', 'consensus' => 'start', 'statetoken' => $old]);
        $page = $this->view(['tab' => 'journal']);
        // Whoever starts has agreed.
        $agreed = get_string('consensus:youconfirmed', 'mod_vimipad');
        foreach (['Ada X', 'Ben X', 'name="consensus" value="cancel"', $agreed] as $text) {
            $this->assertStringContainsString($text, $page);
        }
        $this->assertStringNotContainsString('name="consensus" value="confirm"', $page);

        // The others need the tick. Without it nobody has agreed.
        $this->setUser($this->people['Ben']);
        $page = $this->view(['tab' => 'journal']);
        $this->assertStringContainsString('name="consensus" value="confirm"', $page);
        $this->assertStringContainsString('name="agree"', $page);
        $this->assertStringContainsString(get_string('consensus:confirm', 'mod_vimipad'), $page);
        $this->act(['tab' => 'journal', 'consensus' => 'confirm', 'statetoken' => $seen()]);
        $this->assertCount(1, array_filter(array_column($state()['members'], 'confirmed')));
        $this->act(['tab' => 'journal', 'consensus' => 'confirm', 'statetoken' => $seen(), 'agree' => 1]);
        $page = $this->view(['tab' => 'journal']);
        $this->assertStringContainsString(get_string('consensus:youconfirmed', 'mod_vimipad'), $page);

        // Cancelling and starting again takes all votes back.
        $this->act(['tab' => 'journal', 'consensus' => 'cancel']);
        $this->assertSame(consensus_service::STATE_VOTING, (int) $state()['state']);
        $this->act(['tab' => 'journal', 'consensus' => 'cancel', 'statetoken' => $seen()]);
        $this->assertSame(consensus_service::STATE_OPEN, (int) $state()['state']);
        $this->act(['tab' => 'journal', 'consensus' => 'start', 'statetoken' => $seen()]);
        $this->setUser($this->people['Ada']);
        $this->act(['tab' => 'journal', 'consensus' => 'confirm', 'statetoken' => $seen(), 'agree' => 1]);
        $this->setUser($this->people['Dora']);
        $this->assertStringContainsString(get_string('consensus:submitfinal', 'mod_vimipad'), $this->view(['tab' => 'journal']));
        $this->act(['tab' => 'journal', 'consensus' => 'confirm', 'statetoken' => $seen(), 'agree' => 1]);
        $this->assertSame(1, $DB->count_records('vimipad_snapshot', ['workspaceid' => $workspace->id]));
        $this->assertGreaterThan(0, $messages->count());

        // Another group has no say. What it sends for this one does not act on its own map either.
        $this->setUser($this->people['Cem']);
        $this->refused('error:notingroup', 'view.php', [
            'id' => $this->instance->cmid, 'tab' => 'journal', 'consensus' => 'start', 'statetoken' => $old,
            'group' => $this->groups['A']->id,
        ], true);
        $this->assertSame(1, $DB->count_records('vimipad_snapshot'));
    }

    /**
     * Learners start with their own group and cannot open another. A teacher chooses,
     * and whoever may only look at a foreign group gets neither pen nor journal.
     */
    public function test_groups(): void {
        global $DB;
        $this->prepare_groups();
        foreach (['Ada' => 'A', 'Cem' => 'B'] as $name => $group) {
            $workspace = $this->map($name);
            $this->give($workspace, $group);
            $DB->insert_record('vimipad_journalentry', (object) [
                'workspaceid' => $workspace->id, 'userid' => $this->people[$name]->id, 'entrytext' => "Diary $group",
                'timecreated' => time(), 'timemodified' => time(),
            ]);
        }
        $ids = array_map(fn(\stdClass $group): int => (int) $group->id, $this->groups);
        $page = $this->view(['group' => $ids['B']]);
        $this->assertStringContainsString('data-groupid="' . $ids['B'] . '"', $page);
        $this->assertStringContainsString('data-importgroups="2"', $page);
        $this->assertStringContainsString(get_string('groupsseparate'), $page);
        $page = $this->view(['group' => $ids['B'], 'tab' => 'journal']);
        $this->assertStringContainsString('Diary B', $page);
        $this->assertStringNotContainsString('Diary A', $page);

        $this->setUser($this->people['Cem']);
        $page = $this->view(['group' => $ids['A']]);
        $this->assertStringContainsString('data-groupid="' . $ids['B'] . '"', $page);
        $this->assertStringNotContainsString('groupselector', $page);

        $viewer = $this->viewer(['mod/vimipad:viewallgroups']);
        $this->setUser($viewer);
        $page = $this->view(['group' => $ids['A']]);
        $this->assertStringContainsString('data-readonly="1"', $page);
        $page = $this->view(['group' => $ids['A'], 'tab' => 'journal']);
        $this->assertStringContainsString(get_string('journal:foreigngroup', 'mod_vimipad'), $page);
        $this->assertStringNotContainsString('Diary A', $page);

        // Visible groups say so, and whoever has no group to open is told.
        $DB->set_field('course_modules', 'groupmode', VISIBLEGROUPS, ['id' => $this->instance->cmid]);
        rebuild_course_cache($this->course->id, true);
        $this->assertStringContainsString(get_string('groupsvisible'), $this->view());
        $DB->set_field('course_modules', 'groupmode', SEPARATEGROUPS, ['id' => $this->instance->cmid]);
        rebuild_course_cache($this->course->id, true);
        $this->setUser($this->viewer());
        foreach (['canvas', 'list', 'journal'] as $tab) {
            $page = $this->view(['tab' => $tab]);
            $this->assertStringContainsString(get_string('error:nogroup', 'mod_vimipad'), $page);
            $this->assertStringNotContainsString('vimipad-editor-root', $page);
        }
    }

    /**
     * The list of submissions: sizes and names, page by page, and the way to the details.
     */
    public function test_submissions(): void {
        global $DB;
        $this->prepare(['peerreviewmode' => 1]);
        $page = $this->view(['tab' => 'grade']);
        $this->assertStringContainsString(get_string('nosubmissions', 'mod_vimipad'), $page);
        $this->assertStringContainsString('/mod/vimipad/report.php', $page);

        $workspace = $this->map('Ada', true);
        $other = $this->map('Ben', true);
        $shared = $this->map('Cem', true);
        $group = $this->getDataGenerator()->create_group(['courseid' => $this->course->id, 'name' => 'Team' . self::EVIL]);
        $DB->update_record('vimipad_workspace', (object) ['id' => $other->id, 'userid' => null, 'groupid' => $group->id]);
        $DB->update_record('vimipad_workspace', (object) ['id' => $shared->id, 'userid' => null]);
        $DB->set_field('vimipad_snapshot', 'snapshotjson', 'broken', ['id' => $shared->snapshotid]);
        $page = $this->view(['tab' => 'grade']);
        foreach (['Ada X', 'Team', get_string('mode_course', 'mod_vimipad'), '1 / 0', '0 / 0'] as $text) {
            $this->assertStringContainsString($text, $page);
        }
        $this->assertStringContainsString('snapshotid=' . $workspace->snapshotid, $page);

        // Every state a submission can be in has a name.
        foreach (['Reopened', 'Draft', 'Submitted', 'In review', 'Graded', 'Returned'] as $number => $name) {
            $DB->set_field('vimipad_snapshot', 'status', $number - 1, ['id' => $workspace->snapshotid]);
            $this->assertStringContainsString($name, $this->view(['tab' => 'grade']));
        }
        $DB->set_field('vimipad_snapshot', 'status', 1, ['id' => $workspace->snapshotid]);
        $this->act(['tab' => 'grade', 'snapshotid' => $workspace->snapshotid, 'reopen' => 1]);
        // Then it is no submission any more, until the map is handed in again.
        $page = $this->view(['tab' => 'grade']);
        $this->assertStringNotContainsString('snapshotid=' . $workspace->snapshotid, $page);
        $this->assertStringNotContainsString('Ada X', $page);
        $this->assertStringNotContainsString('[[', $page);
        $this->setUser($this->people['Ada']);
        $this->act(['tab' => 'journal', 'dosubmit' => 1]);
        $this->setUser($this->people['Teacher']);
        $workspace->snapshotid = $DB->get_field('vimipad_workspace', 'submittedsnapshotid', ['id' => $workspace->id]);
        $page = $this->view(['tab' => 'grade']);
        $this->assertStringContainsString('snapshotid=' . $workspace->snapshotid, $page);

        // The details, with the way the map came about.
        $page = $this->view(['tab' => 'grade', 'snapshotid' => $workspace->snapshotid]);
        $this->assertStringContainsString(get_string('gradetitle', 'mod_vimipad'), $page);
        $this->assertStringContainsString('data-vimipad-play="s' . $workspace->snapshotid . '"', $page);
        $this->assertTrue($this->starts('mod_vimipad/revision'));
        // Of the figures about the people there is nothing but a button.
        $this->assertStringContainsString('data-vimipad-contributions="' . $workspace->snapshotid . '"', $page);
        $this->assertTrue($this->starts('mod_vimipad/contributions'));
        $this->assertStringNotContainsString('data-vimipad-table', $page);
        $this->assertStringNotContainsString(get_string('contributions:notice', 'mod_vimipad'), $page);

        // Reviews are given out with a form only.
        $this->view(['tab' => 'grade', 'allocatereviews' => 1, 'sesskey' => sesskey()]);
        $this->assertSame(0, $DB->count_records('vimipad_peerreview'));
        $DB->update_record('vimipad_workspace', (object) [
            'id' => $other->id, 'userid' => $this->people['Ben']->id, 'groupid' => null,
        ]);
        $sink = $this->redirectEvents();
        $this->act(['tab' => 'grade', 'allocatereviews' => 1]);
        $this->assertGreaterThan(0, $DB->count_records('vimipad_peerreview'));
        // A second time there is nothing left to give out, and nothing to log.
        $this->act(['tab' => 'grade', 'allocatereviews' => 1]);
        $events = array_values(array_filter(
            $sink->get_events(),
            static fn(\core\event\base $one): bool => $one instanceof event\peer_reviews_allocated
        ));
        $sink->close();
        $this->assertCount(1, $events);
        $this->assertSame(['count' => $DB->count_records('vimipad_peerreview')], $events[0]->other);

        for ($i = 0; $i < 50; $i++) {
            $id = $DB->insert_record('vimipad_workspace', (object) [
                'vimipadid' => $this->instance->id, 'userid' => 900000 + $i, 'timecreated' => 1, 'timemodified' => 1,
            ]);
            $DB->set_field('vimipad_workspace', 'submittedsnapshotid', $DB->insert_record('vimipad_snapshot', (object) [
                'workspaceid' => $id, 'revision' => 1, 'snapshotjson' => '{}', 'submittedby' => 2, 'status' => 1,
                'timecreated' => 1,
            ]), ['id' => $id]);
        }
        $first = $this->view(['tab' => 'grade']);
        $this->assertStringContainsString('subspage=1', $first);
        foreach ([0 => 50, 1 => 3, 7 => 50] as $number => $count) {
            $page = $this->view(['tab' => 'grade', 'subspage' => $number]);
            $this->assertSame($count, substr_count($page, get_string('viewandgrade', 'mod_vimipad')));
        }
    }

    /**
     * A concept with any label can be asked for or forbidden.
     */
    public function test_required_label(): void {
        global $DB;
        $label = 'a<b <b>x</b>';
        $this->prepare(['requiredconcepts' => $label, 'forbiddenconcepts' => '<3']);
        $this->assertSame('<3', $DB->get_field('vimipad', 'forbiddenconcepts', ['id' => $this->instance->id]));
        $workspace = $this->map('Ada');
        $this->setUser($this->people['Ada']);
        foreach (['Concept' => 0, '<3' => 0, $label => 1] as $have => $count) {
            $DB->set_field('vimipad_node', 'label', $have, ['workspaceid' => $workspace->id]);
            $this->act(['tab' => 'journal', 'dosubmit' => 1]);
            $this->assertSame($count, $DB->count_records('vimipad_snapshot'), $have);
        }
    }

    /**
     * Peer reviews and feedback have tabs of their own for those they concern.
     */
    public function test_peer_and_feedback(): void {
        global $DB;
        $this->prepare(['peerreviewmode' => 1]);
        $workspace = $this->map('Ada', true);
        $snapshot = $DB->get_record('vimipad_snapshot', ['id' => $workspace->snapshotid]);
        $this->getDataGenerator()->get_plugin_generator('mod_vimipad')
            ->create_peer_review($snapshot, (int) $this->people['Ben']->id);
        $this->setUser($this->people['Ben']);
        $page = $this->view(['tab' => 'peer']);
        $this->assertStringNotContainsString('vimipad-editor-root', $page);
        $this->assertStringNotContainsString('Ada X', $page);

        $this->setUser($this->people['Ada']);
        $feedback = get_string('tab:feedback', 'mod_vimipad');
        $this->assertStringNotContainsString('tab=feedback', $this->view());
        $this->setUser($this->people['Teacher']);
        (new local\service\grading_service())->save_grade(
            $this->instance,
            $workspace,
            (int) $snapshot->id,
            40.0,
            'Well done' . self::EVIL,
            FORMAT_PLAIN,
            (int) $this->people['Teacher']->id
        );
        $this->setUser($this->people['Ada']);
        $page = $this->view(['tab' => 'feedback']);
        $this->assertStringContainsString('Well done', $page);
        $this->assertStringContainsString($feedback, $page);
    }

    /**
     * The report shows what somebody may open: all maps, or those of their groups.
     */
    public function test_report_and_groups(): void {
        global $DB;
        $this->prepare_groups();
        $maps = [];
        foreach (['Ada' => 'A', 'Cem' => 'B'] as $name => $group) {
            $maps[$group] = $this->map($name);
            $this->give($maps[$group], $group);
            foreach (['node_create', 'node<b>x'] as $revision => $type) {
                $DB->insert_record('vimipad_operation', (object) [
                    'workspaceid' => $maps[$group]->id, 'revision' => $revision + 1, 'operationtype' => $type,
                    'payloadjson' => '{}', 'userid' => $this->people[$name]->id, 'timecreated' => 1000,
                ]);
            }
        }
        $report = function (?string $group = null) use ($maps): string {
            $page = $this->open('report.php', ['cmid' => $this->instance->cmid]
                + ($group === null ? [] : ['workspaceid' => $maps[$group]->id]));
            $this->assertStringNotContainsString(self::EVIL, $page);
            $this->assertStringNotContainsString('node<b>x', $page);
            return $page;
        };
        $page = $report();
        $this->assertStringContainsString('Group A', $page);
        $this->assertStringContainsString('Group B', $page);
        $page = $report('B');
        $this->assertStringContainsString('Cem X', $page);
        $this->assertStringContainsString(get_string('optype_node_create', 'mod_vimipad'), $page);
        $this->assertStringContainsString('node&lt;b&gt;x', $page);
        $this->assertStringNotContainsString('Ada X', $page);

        // A tutor of group A who may not see the others.
        $tutor = $this->getDataGenerator()->create_and_enrol($this->course, 'teacher');
        $role = $DB->get_field('role', 'id', ['shortname' => 'teacher']);
        assign_capability('mod/vimipad:viewallgroups', CAP_PROHIBIT, $role, \context_system::instance(), true);
        groups_add_member($this->groups['A']->id, $tutor->id);
        $this->setUser($tutor);
        $page = $report();
        $this->assertStringContainsString('Group A', $page);
        $this->assertStringNotContainsString('Group B', $page);
        $this->assertStringContainsString('Ada X', $report('A'));
        $this->refused('nopermissions', 'report.php', ['cmid' => $this->instance->cmid, 'workspaceid' => $maps['B']->id]);
        $this->refused('nopermissions', 'report.php', ['cmid' => $this->instance->cmid, 'workspaceid' => 999999]);

        // A group outside the grouping is closed to everybody, here as well.
        $grouping = $this->getDataGenerator()->create_grouping(['courseid' => $this->course->id]);
        groups_assign_grouping($grouping->id, $this->groups['B']->id);
        $DB->set_field('course_modules', 'groupingid', $grouping->id, ['id' => $this->instance->cmid]);
        rebuild_course_cache($this->course->id, true);
        $this->assertStringContainsString(get_string('report:noactivity', 'mod_vimipad'), $report());
        $this->setAdminUser();
        $page = $report();
        $this->assertStringContainsString('Group B', $page);
        $this->assertStringNotContainsString('Group A', $page);
    }

    /**
     * With separate groups the same goes for the maps of single learners.
     */
    public function test_report_of_individual_maps(): void {
        global $DB;
        $this->prepare();
        // The form does not offer groups here, but the course page has a switch for them.
        $DB->set_field('course_modules', 'groupmode', SEPARATEGROUPS, ['id' => $this->instance->cmid]);
        rebuild_course_cache($this->course->id, true);
        $gen = $this->getDataGenerator();
        $group = $gen->create_group(['courseid' => $this->course->id]);
        groups_add_member($group->id, $this->people['Ada']->id);
        foreach (['Ada', 'Ben'] as $name) {
            $this->map($name);
        }
        $shared = $this->map('Cem');
        $DB->set_field('vimipad_workspace', 'userid', null, ['id' => $shared->id]);
        $deleted = $this->map('Cem');
        $DB->set_field('vimipad_workspace', 'userid', 987654, ['id' => $deleted->id]);
        $DB->insert_record('vimipad_operation', (object) [
            'workspaceid' => $shared->id, 'revision' => 1, 'operationtype' => 'node_create',
            'payloadjson' => '{}', 'userid' => 987654, 'timecreated' => 1000,
        ]);
        $names = function (): array {
            $page = $this->open('report.php', ['cmid' => $this->instance->cmid]);
            return array_values(array_filter(
                ['Ada X', 'Ben X', get_string('mode_course', 'mod_vimipad'), get_string('mode_individual', 'mod_vimipad')],
                static fn(string $name): bool => str_contains($page, $name)
            ));
        };
        $course = get_string('mode_course', 'mod_vimipad');
        $this->assertSame(['Ada X', 'Ben X', $course, get_string('mode_individual', 'mod_vimipad')], $names());
        $page = $this->open('report.php', ['cmid' => $this->instance->cmid, 'workspaceid' => $shared->id]);
        $this->assertStringContainsString('987654', $page);

        $tutor = $gen->create_and_enrol($this->course, 'teacher');
        $this->setUser($tutor);
        $this->assertSame([$course], $names());
        groups_add_member($group->id, $tutor->id);
        $this->assertSame(['Ada X', $course], $names());
        $DB->set_field('course_modules', 'groupmode', VISIBLEGROUPS, ['id' => $this->instance->cmid]);
        rebuild_course_cache($this->course->id, true);
        $this->assertCount(4, $names());

        for ($i = 0; $i < 50; $i++) {
            $DB->insert_record('vimipad_workspace', (object) [
                'vimipadid' => $this->instance->id, 'userid' => $this->people['Cem']->id, 'timecreated' => 1, 'timemodified' => 1,
            ]);
        }
        $first = $this->open('report.php', ['cmid' => $this->instance->cmid]);
        $this->assertStringContainsString('page=1', $first);
        $this->assertSame($first, $this->open('report.php', ['cmid' => $this->instance->cmid, 'page' => 9]));
        $this->assertNotSame($first, $this->open('report.php', ['cmid' => $this->instance->cmid, 'page' => 1]));
    }

    /**
     * The list of activities in a course.
     */
    public function test_index(): void {
        $this->prepare();
        $hidden = $this->getDataGenerator()->create_module('vimipad', [
            'course' => $this->course->id, 'visible' => 0, 'name' => 'Hidden',
        ]);
        $sink = $this->redirectEvents();
        $page = $this->open('index.php', ['id' => $this->course->id]);
        $events = array_filter($sink->get_events(), fn(\core\event\base $event): bool => $event->component === 'mod_vimipad');
        $sink->close();
        $this->assertCount(1, $events);
        $event = reset($events);
        $this->assertInstanceOf(event\course_module_instance_list_viewed::class, $event);
        $this->assertEquals(\context_course::instance($this->course->id), $event->get_context());
        $this->assertStringContainsString('/mod/vimipad/index.php?id=' . $this->course->id, $event->get_url()->out());
        $this->assertStringContainsString('/mod/vimipad/view.php?id=' . $this->instance->cmid, $page);
        $this->assertStringContainsString('/mod/vimipad/view.php?id=' . $hidden->cmid, $page);
        $this->assertStringNotContainsString(self::EVIL, $page);
        $this->setUser($this->people['Ada']);
        $this->assertStringNotContainsString('Hidden', $this->open('index.php', ['id' => $this->course->id]));

        $empty = $this->getDataGenerator()->create_course();
        $this->setAdminUser();
        $page = $this->open('index.php', ['id' => $empty->id]);
        $this->assertStringContainsString(get_string('noinstances', 'mod_vimipad'), $page);
    }

    /**
     * With separate groups a grader without access to all of them meets the members of
     * their own groups only: in the menu, the list, the map, the export and the grading.
     */
    public function test_individual_maps_of_separate_groups(): void {
        global $DB;
        $this->prepare(['grade' => 100]);
        // For activities with individual maps it is the course that sets this.
        $DB->update_record('course', (object) ['id' => $this->course->id, 'groupmode' => SEPARATEGROUPS, 'groupmodeforce' => 1]);
        rebuild_course_cache($this->course->id, true);
        $gen = $this->getDataGenerator();
        foreach (['Ada' => 'A', 'Ben' => 'A', 'Cem' => 'B'] as $name => $group) {
            $this->groups[$group] ??= $gen->create_group(['courseid' => $this->course->id]);
            groups_add_member($this->groups[$group]->id, $this->people[$name]->id);
        }
        $maps = [];
        foreach (['Ada', 'Cem', 'Dora'] as $name) {
            $maps[$name] = $this->map($name, true);
        }
        $this->people['Tutor'] = $gen->create_and_enrol($this->course, 'teacher', ['firstname' => 'Tutor']);
        $this->people['Loner'] = $gen->create_and_enrol($this->course, 'teacher', ['firstname' => 'Loner']);
        groups_add_member($this->groups['A']->id, $this->people['Tutor']->id);

        $all = ['Ada', 'Ben', 'Cem', 'Dora'];
        foreach (['Teacher' => $all, 'Tutor' => ['Ada', 'Ben'], 'Loner' => []] as $who => $reached) {
            $this->setUser($this->people[$who]);
            $menu = $this->view();
            $list = $this->view(['tab' => 'grade']);
            foreach ($all as $name) {
                $here = in_array($name, $reached);
                $this->assertSame($here, str_contains($menu, "$name X"), "$who: $name in the menu");
                $this->assertSame($here && isset($maps[$name]), str_contains($list, "$name X"), "$who: $name in the list");
                $target = ['targettype' => 'user', 'targetid' => $this->people[$name]->id];
                if ($here) {
                    $this->assertStringContainsString('data-targetuserid="' . $this->people[$name]->id . '"', $this->view($target));
                } else {
                    $this->refused('error:notingroup', 'view.php', $target + ['id' => $this->instance->cmid]);
                }
                if (!isset($maps[$name])) {
                    continue;
                }
                $snapshotid = $DB->get_field('vimipad_snapshot', 'id', ['workspaceid' => $maps[$name]->id]);
                $before = [$DB->get_records('vimipad_grade'), $DB->get_records('vimipad_workspace')];
                $grade = ['tab' => 'grade', 'snapshotid' => $snapshotid, 'savegrade' => 1, 'grade' => '30', 'feedback' => ''];
                $export = ['cmid' => $this->instance->cmid, 'workspaceid' => $maps[$name]->id];
                if ($here) {
                    $this->assertStringContainsString('Concept', $this->view(['tab' => 'grade', 'snapshotid' => $snapshotid]));
                    $this->act($grade);
                    $this->assertNotEquals($before[0], $DB->get_records('vimipad_grade'));
                    $DB->delete_records('vimipad_grade');
                } else {
                    foreach ([false, true] as $post) {
                        $this->refused('error:notingroup', 'view.php', $grade + ['id' => $this->instance->cmid], $post);
                    }
                    $this->refused('nopermissions', 'export.php', $export);
                    $this->assertEquals($before, [$DB->get_records('vimipad_grade'), $DB->get_records('vimipad_workspace')]);
                }
                $visible = array_column(api\workspaces::viewable((int) $this->instance->cmid, (int) $this->people[$who]->id), 'id');
                $this->assertSame($here, in_array((int) $maps[$name]->id, $visible));
                $this->assertSame($here, api\workspaces::can_view((int) $maps[$name]->id, (int) $this->people[$who]->id));
                try {
                    external\get_workspace::execute((int) $this->instance->cmid, 0, (int) $this->people[$name]->id);
                    $this->assertTrue($here);
                } catch (\moodle_exception $e) {
                    $this->assertSame([false, 'error:notingroup'], [$here, $e->errorcode]);
                }
            }
        }
        // Nobody in the course has lost their own map.
        $this->setUser($this->people['Dora']);
        $this->assertStringContainsString('data-readonly', $this->view());
    }

    /**
     * What a group has handed in is closed to a teacher of another one: in the list, to look
     * at, and for every form of the grading page. The setting about looking at the current
     * maps of other groups makes no difference, neither does one's right to do that.
     */
    public function test_submissions_of_separate_groups(): void {
        global $DB;
        $this->prepare_groups(['allowcrossgroupview' => 1, 'aienabled' => 1]);
        $gen = $this->getDataGenerator();
        foreach (['TutorA' => ['A'], 'TutorB' => ['B'], 'Loner' => []] as $name => $groups) {
            $this->people[$name] = $gen->create_and_enrol($this->course, 'teacher', ['firstname' => $name]);
            foreach ($groups as $group) {
                groups_add_member($this->groups[$group]->id, $this->people[$name]->id);
            }
        }
        $workspace = $this->hand_in_for_group('Ada');
        $snapshotid = (int) $workspace->submittedsnapshotid;
        $this->assertGreaterThan(0, $snapshotid);
        $draftid = $DB->insert_record('vimipad_aifeedback', (object) [
            'snapshotid' => $snapshotid, 'graderid' => $this->people['TutorA']->id, 'provider' => 'x', 'drafttext' => 'Draft',
            'status' => 0, 'timecreated' => 1, 'timemodified' => 1,
        ]);
        $forms = [
            [], ['savegrade' => 1, 'grade' => '30', 'feedback' => 'x'], ['reopen' => 1], ['setreference' => 1, 'makeref' => 1],
            ['addannotation' => 1, 'annotationtarget' => 'map', 'commenttext' => 'x'], ['genai' => 1], ['runai' => 1],
            ['acceptai' => 1, 'aifeedbackid' => $draftid, 'acceptedtext' => 'x'],
        ];
        $tables = ['vimipad', 'vimipad_grade', 'vimipad_workspace', 'vimipad_snapshot', 'vimipad_annotation', 'vimipad_aifeedback'];
        $everything = static fn(): array => array_map(static fn(string $table): array => $DB->get_records($table), $tables);
        $before = $everything();
        foreach ([1, 0] as $setting) {
            $DB->set_field('vimipad', 'allowcrossgroupview', $setting);
            $before[0] = $DB->get_records('vimipad');
            foreach (['TutorB', 'Loner'] as $who) {
                $this->setUser($this->people[$who]);
                $list = $this->view(['tab' => 'grade']);
                $this->assertStringContainsString(get_string('nosubmissions', 'mod_vimipad'), $list);
                $this->assertStringNotContainsString('Group A', $list);
                foreach ($forms as $form) {
                    foreach ([false, true] as $post) {
                        $page = ['id' => $this->instance->cmid, 'tab' => 'grade', 'snapshotid' => $snapshotid];
                        $this->refused('error:notingroup', 'view.php', $page + $form, $post);
                    }
                }
                $this->assertSame([], api\submissions::visible((int) $this->instance->cmid, (int) $this->people[$who]->id));
            }
            $this->assertEquals($before, $everything());
            foreach (['TutorA', 'Teacher'] as $who) {
                $this->setUser($this->people[$who]);
                $this->assertStringContainsString('Group A', $this->view(['tab' => 'grade']));
                $this->assertStringContainsString('Draft', $this->view(['tab' => 'grade', 'snapshotid' => $snapshotid]));
                $this->assertCount(1, api\submissions::visible((int) $this->instance->cmid, (int) $this->people[$who]->id));
            }
        }
        $this->setUser($this->people['TutorA']);
        $this->act(['tab' => 'grade', 'snapshotid' => $snapshotid, 'savegrade' => 1, 'grade' => '30', 'feedback' => 'Fine']);
        // Ada, Ben and Dora. The tutor belongs to the group as well, but learns nothing.
        $this->assertSame(3, $DB->count_records('vimipad_grade', ['grade' => 30]));
        // The form of a group map shows what was given before, so that saving again loses nothing.
        $page = $this->view(['tab' => 'grade', 'snapshotid' => $snapshotid]);
        $this->assertMatchesRegularExpression('~name="grade"[^>]*value="30(\.0+)?"~', $page);
        $this->assertStringContainsString('>Fine</textarea>', $page);

        // Without separate groups everybody who grades, grades everything.
        $this->getDataGenerator()->get_plugin_generator('mod_vimipad')
            ->act_on_activity('set_groupmode', (int) $this->instance->cmid, VISIBLEGROUPS);
        $this->setUser($this->people['TutorB']);
        $this->assertStringContainsString('Group A', $this->view(['tab' => 'grade']));
        $this->assertStringContainsString('Draft', $this->view(['tab' => 'grade', 'snapshotid' => $snapshotid]));
    }

    /**
     * Learners see what the groups have handed in that they are in now, if these take part.
     * Nobody sees anything who may not see the activity.
     */
    public function test_submissions_after_changes(): void {
        global $DB;
        $this->prepare_groups();
        $workspace = $this->hand_in_for_group('Ada');
        $snapshotid = (int) $workspace->submittedsnapshotid;
        $cmid = (int) $this->instance->cmid;
        $gen = $this->getDataGenerator();
        // One submission of a single person, from the time before there were group maps.
        $single = clone $this->instance;
        $single->collaborationmode = workspace_service::MODE_INDIVIDUAL;
        $DB->set_field('vimipad', 'collaborationmode', $single->collaborationmode, ['id' => $single->id]);
        $own = $gen->get_plugin_generator('mod_vimipad')
            ->create_workspace($single, (int) $this->people['Ada']->id, [['stableid' => 'node_early', 'label' => 'Early']], true);
        $DB->set_field('vimipad', 'collaborationmode', $this->instance->collaborationmode, ['id' => $single->id]);
        $ownid = (int) $DB->get_field('vimipad_workspace', 'submittedsnapshotid', ['id' => $own->id]);
        $sees = function (string $who) use ($cmid): array {
            $ids = array_column(api\submissions::visible($cmid, (int) $this->people[$who]->id), 'id');
            sort($ids);
            return $ids;
        };
        $both = [$snapshotid, $ownid];
        sort($both);
        $this->assertSame([$both, [$snapshotid], []], [$sees('Ada'), $sees('Ben'), $sees('Cem')]);

        // From now on only group B takes part. Group A cannot open its map any more, and this neither.
        $grouping = $gen->create_grouping(['courseid' => $this->course->id]);
        $gen->create_grouping_group(['groupingid' => $grouping->id, 'groupid' => $this->groups['B']->id]);
        $DB->set_field('course_modules', 'groupingid', $grouping->id, ['id' => $cmid]);
        rebuild_course_cache($this->course->id, true);
        $this->assertSame([[$ownid], [], []], [$sees('Ada'), $sees('Ben'), $sees('Cem')]);
        $this->assertSame($both, $sees('Teacher'));
        $gen->create_grouping_group(['groupingid' => $grouping->id, 'groupid' => $this->groups['A']->id]);
        rebuild_course_cache($this->course->id, true);
        $this->assertSame([$snapshotid], $sees('Ben'));

        // Ben leaves, Cem comes. Neither is about who was there when it was handed in.
        groups_remove_member($this->groups['A']->id, $this->people['Ben']->id);
        groups_add_member($this->groups['A']->id, $this->people['Cem']->id);
        $this->assertSame([$both, [], [$snapshotid]], [$sees('Ada'), $sees('Ben'), $sees('Cem')]);

        // Without the right to see the activity no other right helps.
        $context = \context_module::instance($cmid);
        foreach (['student' => 'Ada', 'editingteacher' => 'Teacher'] as $role => $who) {
            $roleid = $DB->get_field('role', 'id', ['shortname' => $role]);
            assign_capability('mod/vimipad:view', CAP_PROHIBIT, $roleid, $context->id, true);
            $this->assertSame([], $sees($who));
            $userid = (int) $this->people[$who]->id;
            $this->assertEqualsCanonicalizing($both, api\submissions::existing($cmid, $both, $userid));
        }
        $this->assertTrue(has_capability('mod/vimipad:grade', $context, $this->people['Teacher']));
        $this->expectExceptionMessage(get_string('error:notingroup', 'mod_vimipad'));
        local\access::require_grade($context, (int) $workspace->id, (int) $this->people['Teacher']->id);
    }

    /**
     * The menus of learners and of groups cost no more queries in a large course, and leave
     * nobody out.
     */
    public function test_menus_in_a_large_course(): void {
        global $DB;
        $gen = $this->getDataGenerator();
        $menus = [
            'vimipaduserselect' => [],
            'vimipadgroupselect' => ['collaborationmode' => 1, 'groupmode' => 1],
        ];
        foreach ($menus as $menu => $mode) {
            $this->prepare($mode);
            $cost = [];
            $before = 0;
            foreach ([5, 5, 300] as $more) {
                for ($i = 0; $i < $more; $i++) {
                    if ($mode === []) {
                        $gen->create_and_enrol($this->course, 'student');
                    } else {
                        $gen->create_group(['courseid' => $this->course->id]);
                    }
                }
                $this->setUser($this->people['Teacher']);
                $this->view([]);
                $reads = $DB->perf_get_reads();
                $page = $this->view([]);
                $cost[] = $DB->perf_get_reads() - $reads;
                $this->assertSame(1, preg_match("~<form[^>]*id=\"{$menu}[^\"]*\".*?</form>~s", $page, $form), $menu);
                $options = substr_count($form[0], '<option');
                if ($before) {
                    $this->assertSame($before + $more, $options);
                }
                $before = $options;
            }
            $this->assertGreaterThan(300, $before);
            $this->assertSame($cost[1], $cost[2], json_encode($cost));
        }
    }

    /**
     * If a group is gone, its submission still says whose it was.
     */
    public function test_submission_of_a_deleted_group(): void {
        $this->prepare_groups();
        $this->hand_in_for_group('Cem');
        groups_delete_group($this->groups['B']);
        $list = $this->view(['tab' => 'grade']);
        $this->assertStringContainsString(get_string('groupdeleted', 'mod_vimipad') . ': Cem X', $list);
        delete_user($this->people['Cem']);
        \mod_vimipad\local\submission_cohort::forget((int) $this->instance->id, [(int) $this->people['Cem']->id]);
        $this->assertStringContainsString(get_string('groupdeleted', 'mod_vimipad') . '</td>', $this->view(['tab' => 'grade']));
    }

    /**
     * Without points a teacher writes feedback, and it arrives.
     */
    public function test_feedback_without_points(): void {
        global $DB;
        foreach ([50, 0] as $max) {
            $this->prepare(['grade' => $max]);
            $this->map('Ada', true);
            $page = ['tab' => 'grade', 'snapshotid' => $DB->get_field('vimipad_snapshot', 'MAX(id)', [])];
            if ($max === 0) {
                // A rubric from the time when there were points has no say any more.
                $this->getDataGenerator()->get_plugin_generator('gradingform_rubric')
                    ->get_test_rubric(\context_module::instance($this->instance->cmid), 'mod_vimipad', 'submissions');
            }
            $form = $this->view($page);
            $this->assertSame($max > 0, str_contains($form, 'name="grade"'));
            $this->assertStringContainsString('name="feedback"', $form);
            $this->assertStringNotContainsString('advancedgrading', $form);
            $this->act($page + ['savegrade' => 1, 'grade' => '', 'feedback' => 'Well <b>done</b>']);
            $this->setUser($this->people['Ada']);
            $feedback = $this->view(['tab' => 'feedback']);
            $this->assertStringContainsString('Well', $feedback);
            $this->assertStringContainsString('done', $feedback);
            $this->assertStringNotContainsString(get_string('feedback:gradeheading', 'mod_vimipad'), $feedback);
            $this->assertStringNotContainsString(get_string('feedback:none', 'mod_vimipad'), $feedback);
            $item = \grade_item::fetch(['itemmodule' => 'vimipad', 'iteminstance' => $this->instance->id]);
            if ($max > 0) {
                $grade = \grade_grade::fetch(['itemid' => $item->id, 'userid' => $this->people['Ada']->id]);
                $this->assertNull($grade->finalgrade);
                $this->assertStringContainsString('Well', $grade->feedback);
            }
        }
    }

    /**
     * Whoever agrees to hand in has the map before them that their consent is about. If
     * somebody changed it since they last saw it, they see the changed one.
     */
    public function test_consent_shows_its_map(): void {
        global $DB;
        $this->prepare_groups(['requireallteamsubmit' => 1]);
        $workspace = $this->map('Ada');
        $this->give($workspace, 'A');
        $shown = function (): array {
            $page = $this->view(['tab' => 'journal']);
            $this->assertStringContainsString("js_call_amd('mod_vimipad/revision', 'show'", str_replace(
                ['amd.show(', "require(['mod_vimipad/revision'], function(amd) {amd.show("],
                "js_call_amd('mod_vimipad/revision', 'show'",
                implode("\n", $this->amd)
            ));
            $this->assertSame(1, preg_match('~data-vimipad-shownmap="([^"]*)"~', $page, $map));
            $this->assertSame(1, preg_match('~<details class="vimipad-shown-outline.*?</details>~s', $page, $words));
            $this->assertGreaterThan(0, preg_match('~name="statetoken" value="(\w+)"~', $page, $token));
            return [json_decode(html_entity_decode($map[1]), true), $words[0], $token[1]];
        };
        $edit = fn(string $label) => (new \mod_vimipad\local\service\operation_service())->apply(
            (int) $workspace->id,
            (int) $DB->get_field('vimipad_workspace', 'currentrevision', ['id' => $workspace->id]),
            'node_create',
            ['type' => 'concept', 'label' => $label],
            (int) $this->people['Ben']->id
        );

        // Ada has looked at the map. Ben adds something before she opens the page to agree.
        $this->setUser($this->people['Ada']);
        $this->assertStringContainsString('vimipad-editor-root', $this->view());
        $edit('Added by Ben <i>');
        [$map, $words, $token] = $shown();
        $this->assertSame(['Concept' . self::EVIL, 'Added by Ben <i>'], array_column($map['nodes'], 'label'));
        $this->assertStringContainsString('Added by Ben &lt;i&gt;', $words);
        $current = fn(): array => consensus_service::shown_state(
            $DB->get_record('vimipad', ['id' => $this->instance->id]),
            $DB->get_record('vimipad_workspace', ['id' => $workspace->id])
        );
        $this->assertSame($current()['token'], $token);
        $this->assertSame($current()['map']['nodes'], $map['nodes']);

        // Another change after that is one she has not seen.
        $edit('Later');
        $this->act(['tab' => 'journal', 'consensus' => 'start', 'statetoken' => $token]);
        $this->assertFalse(consensus_service::is_voting((int) $workspace->id));
        [$map, , $token] = $shown();
        $this->assertContains('Later', array_column($map['nodes'], 'label'));
        $this->act(['tab' => 'journal', 'consensus' => 'start', 'statetoken' => $token]);
        $this->assertTrue(consensus_service::is_voting((int) $workspace->id));

        // The web service hands out both together, too.
        $this->setUser($this->people['Dora']);
        $status = external\get_consensus_status::execute((int) $this->instance->cmid, (int) $this->groups['A']->id);
        [$map, , $token] = $shown();
        $this->assertSame($token, $status['statetoken']);
        $this->assertSame($map['nodes'], json_decode($status['mapjson'], true)['nodes']);
    }

    /**
     * An address that a browser would run is no button, however it got into the database.
     */
    public function test_channel(): void {
        global $DB;
        $this->prepare(['channelurl' => 'https://chat.example/room']);
        $this->assertStringContainsString('href="https://chat.example/room"', $this->view());
        $DB->set_field('vimipad', 'channelurl', 'javascript:alert(1)', ['id' => $this->instance->id]);
        $page = $this->view();
        $this->assertStringNotContainsString('javascript:', $page);
        $this->assertStringNotContainsString(get_string('channel:open', 'mod_vimipad'), $page);
    }
}
