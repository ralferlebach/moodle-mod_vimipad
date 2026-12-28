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

use mod_vimipad\local\policy\limits;
use mod_vimipad\local\service\ai_feedback_service;

/**
 * Generating an AI draft: what is asked, what is kept, and what happens when the
 * service fails. Moodle's AI manager is replaced, nothing leaves the site.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_vimipad\local\service\ai_feedback_service
 */
final class ai_generation_test extends \advanced_testcase {
    /**
     * Puts a manager in place that gives a fixed answer.
     *
     * @param array|\Throwable $answer The data of a successful answer, or what goes wrong.
     * @param bool $success Whether the service reports success.
     * @param int $calls How often it has to be asked.
     */
    private function answer(array|\Throwable $answer, bool $success = true, int $calls = 1): void {
        $manager = $this->getMockBuilder(\core_ai\manager::class)->disableOriginalConstructor()
            ->onlyMethods(['process_action'])->getMock();
        $expected = $manager->expects($this->exactly($calls))->method('process_action');
        if ($answer instanceof \Throwable) {
            $expected->willThrowException($answer);
        } else {
            $response = $this->createMock(\core_ai\aiactions\responses\response_generate_text::class);
            $response->method('get_success')->willReturn($success);
            $response->method('get_response_data')->willReturn($answer);
            $expected->willReturn($response);
        }
        \core\di::set(\core_ai\manager::class, $manager);
    }

    /**
     * Text and model are taken from the answer, whatever a provider calls them, and
     * cut to what fits.
     */
    public function test_answer(): void {
        $this->resetAfterTest();
        $service = new ai_feedback_service();
        $context = \context_system::instance();

        $this->answer(['generatedcontent' => 'Well done', 'model' => 'm1']);
        $this->assertSame(['text' => 'Well done', 'providerinfo' => 'm1'], $service->generate_text($context, 2, 'p'));
        $this->answer(['content' => 'Fine', 'provider' => 'p1']);
        $this->assertSame(['text' => 'Fine', 'providerinfo' => 'p1'], $service->generate_text($context, 2, 'p'));

        $this->answer([
            'generatedcontent' => str_repeat('ä', limits::MAX_AI_DRAFT + 5),
            'model' => str_repeat('ö', limits::MAX_AI_PROVIDERINFO + 5),
        ]);
        $result = $service->generate_text($context, 2, 'p');
        $this->assertSame(limits::MAX_AI_DRAFT, \core_text::strlen($result['text']));
        $this->assertSame(limits::MAX_AI_PROVIDERINFO, \core_text::strlen($result['providerinfo']));
    }

    /**
     * A failure is reported without the words of the provider, which may hold keys
     * or addresses.
     */
    public function test_failure(): void {
        $this->resetAfterTest();
        $failures = [
            [new \RuntimeException('key sk-123 refused'), true], [['generatedcontent' => 'half'], false],
            // An answer without a word is no answer.
            [[], true], [['generatedcontent' => " \n"], true],
        ];
        foreach ($failures as [$answer, $success]) {
            $this->answer($answer, $success);
            try {
                (new ai_feedback_service())->generate_text(\context_system::instance(), 2, 'p');
                $this->fail('No error.');
            } catch (\moodle_exception $error) {
                $this->assertSame('error:aifailed', $error->errorcode);
                $message = preg_replace('~ \(.*~', '', $error->getMessage());
                $this->assertSame(get_string('error:aifailed', 'mod_vimipad'), $message);
            }
        }
    }

    /**
     * A draft is generated only for somebody who accepted the AI policy, and on an
     * activity that allows it.
     */
    public function test_draft(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $instance = $this->getDataGenerator()->create_module('vimipad', ['course' => $course->id, 'aienabled' => 1]);
        $context = \context_module::instance($instance->cmid);
        $maps = $this->getDataGenerator()->get_plugin_generator('mod_vimipad');
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $workspace = $maps->create_workspace($instance, (int) $student->id);
        $snapshot = $maps->create_snapshot($workspace);

        $this->assertTrue(ai_feedback_service::is_available($context, $instance));
        $this->assertFalse(ai_feedback_service::policy_accepted(2));
        \core_ai\manager::user_policy_accepted(2, $context->id);
        $this->assertTrue(ai_feedback_service::policy_accepted(2));

        $this->answer(['generatedcontent' => 'Draft', 'model' => 'm1']);
        $service = new ai_feedback_service();
        $this->assertNull($service->get_latest((int) $snapshot->id));
        $service->generate_draft($context, $instance, $snapshot, 'Notes', 5, 2);
        $latest = $service->get_latest((int) $snapshot->id);
        $this->assertSame(['Draft', 'm1'], [$latest->drafttext, $latest->providerinfo]);
        $this->assertSame(1, $DB->count_records('vimipad_aifeedback'));

        foreach (['0' => $instance, '1' => (object) (['aienabled' => 0] + (array) $instance)] as $enabled => $where) {
            set_config('enableai', $enabled, 'mod_vimipad');
            $this->assertFalse(ai_feedback_service::is_available($context, $where));
        }
    }
}
