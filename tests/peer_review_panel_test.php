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

use mod_vimipad\local\output\peer_review_panel;

/**
 * Reviewing the map of somebody else: only the allocated one, and without a name.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_vimipad\local\output\peer_review_panel
 * @covers     \mod_vimipad\local\service\peer_review_service
 */
final class peer_review_panel_test extends \advanced_testcase {
    /** @var \stdClass The activity. */
    private \stdClass $instance;

    /** @var \context_module Its context. */
    private \context_module $context;

    /** @var \stdClass[] Author, reviewer and somebody else. */
    private array $users;

    /** @var \stdClass The review. */
    private \stdClass $review;

    protected function tearDown(): void {
        [$_GET, $_POST] = [[], []];
        parent::tearDown();
    }

    /**
     * One submission, given to one reviewer.
     */
    private function prepare(): void {
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $this->instance = $gen->create_module('vimipad', ['course' => $course->id, 'peerreviewmode' => 1]);
        $this->context = \context_module::instance($this->instance->cmid);
        foreach (['Author', 'Reviewer', 'Other'] as $name) {
            $this->users[$name] = $gen->create_and_enrol($course, 'student', ['firstname' => $name, 'lastname' => 'Smith']);
        }
        $maps = $gen->get_plugin_generator('mod_vimipad');
        $workspace = $maps->create_workspace($this->instance, (int) $this->users['Author']->id, [
            ['stableid' => 'node_aaaaaaaaaaa1', 'label' => 'Rain <i>x</i>'],
            ['stableid' => 'node_aaaaaaaaaaa2', 'label' => 'River'],
        ]);
        $maps->create_relation($workspace, [
            'stableid' => 'rel_aaaaaaaaaaa1', 'sourceid' => 'node_aaaaaaaaaaa1', 'targetid' => 'node_aaaaaaaaaaa2',
            'label' => 'feeds',
        ]);
        $this->setUser($this->users['Author']);
        $result = (new \mod_vimipad\local\service\snapshot_service())
            ->create_submission($this->instance, $workspace, $this->context, (int) $this->users['Author']->id);
        $this->review = $maps->create_peer_review($result['snapshot'], (int) $this->users['Reviewer']->id);
    }

    /**
     * Sends the form of the review.
     *
     * @param string $who The sender.
     * @param array $fields What to send besides the usual.
     * @param string $method The request method.
     * @return bool Whether something was done: the page is left afterwards.
     */
    private function send(string $who, array $fields = [], string $method = 'POST'): bool {
        $this->setUser($this->users[$who]);
        $fields += [
            'savereview' => 1, 'reviewid' => $this->review->id, 'peerscore' => '70', 'peercomment' => 'Good',
            'sesskey' => sesskey(),
        ];
        [$_GET, $_POST] = $method === 'POST' ? [[], $fields] : [$fields, []];
        [, $cm] = get_course_and_cm_from_cmid($this->instance->cmid, 'vimipad');
        try {
            peer_review_panel::handle_action($cm, $this->context, $this->instance, (int) $this->users[$who]->id);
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
     * The tab as somebody sees it.
     *
     * @param string $who The reader.
     * @param int $reviewid The review to open, or 0 for the list.
     * @return string
     */
    private function page(string $who, int $reviewid = 0): string {
        $this->setUser($this->users[$who]);
        $_POST = [];
        $_GET = ['reviewid' => $reviewid];
        [, $cm] = get_course_and_cm_from_cmid($this->instance->cmid, 'vimipad');
        ob_start();
        peer_review_panel::render($cm, $this->context, $this->instance, (int) $this->users[$who]->id);
        return ob_get_clean();
    }

    /**
     * The reviewer sees the map without its author, and nobody else sees it at all.
     */
    public function test_map_without_a_name(): void {
        $this->prepare();
        $id = (int) $this->review->id;
        $list = $this->page('Reviewer');
        $this->assertStringContainsString('reviewid=' . $id, $list);
        $html = $this->page('Reviewer', $id);
        $this->assertStringContainsString('Rain &lt;i&gt;x', $html);
        $this->assertStringContainsString('feeds', $html);
        $this->assertStringContainsString('peerscore', $html);
        $this->assertStringNotContainsString('Author', $list . $html);

        foreach (['Author', 'Other'] as $who) {
            $html = $this->page($who, $id);
            $this->assertStringNotContainsString('River', $html);
            $this->assertStringContainsString(get_string('peerreviewnone', 'mod_vimipad'), $html);
        }

        // Switched off, or without the right, there is nothing to see.
        $roles = array_keys(get_archetype_roles('student'));
        assign_capability('mod/vimipad:peerreview', CAP_PROHIBIT, reset($roles), $this->context->id, true);
        $this->assertStringNotContainsString('River', $this->page('Reviewer', $id));
        $this->instance->peerreviewmode = 0;
        $this->assertStringContainsString(get_string('peerreviewdisabled', 'mod_vimipad'), $this->page('Reviewer', $id));
    }

    /**
     * Only the reviewer can hand in the review, and only through the form.
     */
    public function test_saving(): void {
        global $DB;
        $this->prepare();
        $stored = fn() => $DB->get_record('vimipad_peerreview', ['id' => $this->review->id]);
        $before = $stored();
        $this->assertFalse($this->send('Reviewer', [], 'GET'));
        $this->assertFalse($this->send('Reviewer', ['sesskey' => 'wrong']));
        foreach (['Author', 'Other'] as $who) {
            try {
                $this->send($who);
                $this->fail('Got through: ' . $who);
            } catch (\moodle_exception $refused) {
                $this->assertSame('error:notallocated', $refused->errorcode);
            }
        }
        $this->assertEquals($before, $stored());

        $this->assertTrue($this->send('Reviewer'));
        $this->assertEqualsWithDelta(0.7, (float) $stored()->score, 0.001);
        $this->assertSame('Good', $stored()->reviewcomment);
        $this->assertStringContainsString(get_string('peerreviewdone', 'mod_vimipad'), $this->page('Reviewer'));

        // The comment is kept as it is, and is only text. The log does not say whose map it is about.
        $text = 'a<b & <script>alert(1)</script>';
        $sink = $this->redirectEvents();
        $this->assertTrue($this->send('Reviewer', ['peercomment' => $text]));
        $events = $sink->get_events();
        $sink->close();
        $this->assertCount(1, $events);
        $this->assertInstanceOf(event\peer_review_saved::class, $events[0]);
        $this->assertEquals(
            [$this->review->id, $this->users['Reviewer']->id, null, null],
            [$events[0]->objectid, $events[0]->userid, $events[0]->relateduserid, $events[0]->other]
        );
        $this->assertSame($text, $stored()->reviewcomment);

        // The same once more is no news and changes nothing, a new score or comment is.
        $before = $stored();
        $this->mock_clock_with_frozen(time() + 60);
        $news = function (array $sent): int {
            $sink = $this->redirectEvents();
            $this->assertTrue($this->send('Reviewer', $sent));
            $sink->close();
            return count($sink->get_events());
        };
        $this->assertSame(0, $news(['peercomment' => $text]));
        $this->assertEquals($before, $stored());
        $this->assertSame(1, $news(['peercomment' => $text, 'peerscore' => '33.333333']));
        $this->assertSame(0, $news(['peercomment' => $text, 'peerscore' => '33.333333']));
        $this->assertSame(1, $news(['peercomment' => $text, 'peerscore' => '']));
        $this->assertSame(0, $news(['peercomment' => $text, 'peerscore' => '']));
        $this->assertSame(1, $news(['peercomment' => $text, 'peerscore' => '0']));
        $this->assertSame(0, $news(['peercomment' => $text, 'peerscore' => '250']));

        // If the database breaks down there is no review and nothing in the log, and the next attempt counts.
        require_once(__DIR__ . '/fixtures/failing_database.php');
        $before = $stored();
        $changed = ['peercomment' => $text, 'peerscore' => '45'];
        $sink = $this->redirectEvents();
        $this->assertTrue(\mod_vimipad\fixtures\failing_database::during(
            'vimipad_peerreview',
            0,
            fn() => $this->send('Reviewer', $changed)
        ));
        $sink->close();
        $this->assertSame([], $sink->get_events());
        $this->assertEquals($before, $stored());
        $this->assertSame(1, $news($changed));
        $this->assertSame(0, $news($changed));

        $page = $this->page('Reviewer', (int) $this->review->id);
        $this->assertStringContainsString(s($text), $page);
        $this->assertStringNotContainsString($text, $page);

        // What is no number from 0 to 100 changes nothing, and none at all is not zero.
        $before = $stored();
        foreach (['250', '100.01', '-5', 'abc', '7 of 10', '1e999', 'NAN', '0b1'] as $sent) {
            $this->assertTrue($this->send('Reviewer', ['peerscore' => $sent, 'peercomment' => 'Lost?']));
            $this->assertEquals($before, $stored(), $sent);
        }
        foreach (['0' => 0.0, '100' => 1.0, '62.5' => 0.625] as $sent => $score) {
            $this->assertTrue($this->send('Reviewer', ['peerscore' => (string) $sent]));
            $this->assertEqualsWithDelta($score, (float) $stored()->score, 0.001);
        }
        $this->assertTrue($this->send('Reviewer', ['peerscore' => '']));
        $this->assertNull($stored()->score);
    }

    /**
     * With a reference the reviewer gets a hint how close the map comes.
     */
    public function test_guidance(): void {
        global $DB;
        $this->prepare();
        $snapshot = $DB->get_record('vimipad_snapshot', ['id' => $this->review->snapshotid]);
        $DB->set_field('vimipad', 'referencemapjson', $snapshot->snapshotjson, ['id' => $this->instance->id]);
        $this->instance->referencemapjson = $snapshot->snapshotjson;
        $html = $this->page('Reviewer', (int) $this->review->id);
        $this->assertStringContainsString(get_string('peerreviewguidance', 'mod_vimipad'), $html);
        $this->assertMatchesRegularExpression('~: 100%~', $html);

        // No score is not a score of 0.
        $scorer = $this->createStub(\mod_vimipad\local\assess\scorer::class);
        $scorer->method('supports_profile')->willReturn(true);
        $scorer->method('get_name')->willReturn('New <scorer>');
        $scorer->method('score')->willReturn(\mod_vimipad\local\assess\result::without_score('Broken'));
        $known = new \ReflectionProperty(\mod_vimipad\local\assess\registry::class, 'cache');
        $known->setValue(null, ['new' => $scorer]);
        try {
            $html = $this->page('Reviewer', (int) $this->review->id);
        } finally {
            \mod_vimipad\local\assess\registry::reset_cache();
        }
        $this->assertStringContainsString('New &lt;scorer&gt;', $html);
        $this->assertStringNotContainsString('%', $html);
    }
}
