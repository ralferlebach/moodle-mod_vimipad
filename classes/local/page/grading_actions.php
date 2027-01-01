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

namespace mod_vimipad\local\page;

use cm_info;
use context_module;
use core\output\notification;
use mod_vimipad\event;
use mod_vimipad\local\access;
use mod_vimipad\local\output\advanced_grading;
use mod_vimipad\local\output\grading_panel;
use mod_vimipad\local\policy\limits;
use mod_vimipad\local\policy\points_input;
use mod_vimipad\local\policy\request_policy;
use mod_vimipad\local\service\ai_feedback_service;
use mod_vimipad\local\service\annotation_service;
use mod_vimipad\local\service\grading_service;
use mod_vimipad\local\service\snapshot_service;
use mod_vimipad\local\service\workspace_service;
use moodle_url;
use stdClass;

/**
 * What the forms on the page of a submission do. Each of them ends with a redirect.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class grading_actions {
    /** @var int How many people a message names at most. */
    private const MAX_NAMES = 10;

    /** @var moodle_url The page of the submission. */
    private readonly moodle_url $pageurl;

    /**
     * The forms for one submission.
     *
     * @param cm_info|stdClass $cm The course module.
     * @param context_module $context The context.
     * @param stdClass $instance The activity.
     * @param stdClass $snapshot The submission.
     * @param stdClass $workspace Its map.
     */
    public function __construct(
        /** @var cm_info|stdClass The course module. */
        private readonly cm_info|stdClass $cm,
        /** @var context_module The context. */
        private readonly context_module $context,
        /** @var stdClass The activity. */
        private readonly stdClass $instance,
        /** @var stdClass The submission. */
        private readonly stdClass $snapshot,
        /** @var stdClass Its map. */
        private readonly stdClass $workspace
    ) {
        $this->pageurl = grading_panel::detail_url($cm, (int) $snapshot->id);
    }

    /**
     * Do what a form asks for, if one was sent.
     *
     * Who may act is checked first and here, whatever the page has checked before: somebody
     * without the right is turned away also when they only want to look. A request that is no
     * POST changes nothing, so no link, history or prefetch can.
     */
    public function handle(): void {
        global $USER;

        access::require_grade($this->context, (int) $this->workspace->id, (int) $USER->id);
        if (!request_policy::is_mutating_request()) {
            return;
        }
        if ($this->is_sent('addannotation')) {
            $this->add_annotation();
        }
        if ($this->is_sent('setreference')) {
            $this->set_reference();
        }
        if ($this->is_sent('genai')) {
            $this->generate_draft();
        }
        if ($this->is_sent('acceptai')) {
            $this->accept_draft();
        }
        $this->grade();
        if ($this->is_sent('reopen')) {
            (new workspace_service())->reopen((int) $this->workspace->id);
            redirect($this->pageurl, get_string('reopened', 'mod_vimipad'));
        }
    }

    /**
     * Whether a form was sent from this session.
     *
     * @param string $name The field that names the form.
     * @return bool
     */
    private function is_sent(string $name): bool {
        return optional_param($name, 0, PARAM_BOOL) && confirm_sesskey();
    }

    /**
     * Write something about the map or a part of it.
     */
    private function add_annotation(): void {
        global $USER;

        $rawtarget = optional_param('annotationtarget', 'map', PARAM_RAW);
        $targettype = 'map';
        $targetstableid = '';
        if (strpos($rawtarget, ':') !== false) {
            [$ttype, $tid] = explode(':', $rawtarget, 2);
            if (in_array($ttype, ['node', 'relation'], true)) {
                $targettype = $ttype;
                $targetstableid = clean_param($tid, PARAM_ALPHANUMEXT);
            }
        }
        // Free text here is kept as it was typed and escaped where it is shown. Cleaning it would cut
        // "a<b" without a word.
        $commenttext = required_param('commenttext', PARAM_RAW);
        limits::check_text($commenttext, limits::MAX_TEXT, 'annotation');
        if (trim($commenttext) !== '') {
            $annotationid = (new annotation_service())->add(
                (int) $this->snapshot->id,
                $targettype,
                $targetstableid,
                $commenttext,
                (int) $USER->id
            );
            event\annotation_created::create(['context' => $this->context, 'objectid' => $annotationid])->trigger();
        }
        redirect($this->pageurl, get_string('annotationadded', 'mod_vimipad'));
    }

    /**
     * Make the submission the reference solution, or take that back.
     */
    private function set_reference(): void {
        require_capability('mod/vimipad:grade', $this->context);
        $makeref = optional_param('makeref', 0, PARAM_BOOL);
        (new grading_service())->set_reference((int) $this->instance->id, $makeref ? $this->snapshot : null);
        $before = (int) ($this->instance->referencesnapshotid ?? 0);
        if ($makeref && $before !== (int) $this->snapshot->id) {
            event\reference_set::create(['context' => $this->context, 'objectid' => (int) $this->snapshot->id])->trigger();
        } else if (!$makeref && $before > 0) {
            event\reference_removed::create(['context' => $this->context, 'objectid' => $before])->trigger();
        }
        redirect(
            $this->pageurl,
            get_string($makeref ? 'referenceset' : 'referencecleared', 'mod_vimipad')
        );
    }

    /**
     * Let the AI service write a draft for the feedback.
     */
    private function generate_draft(): void {
        global $USER;

        require_capability('mod/vimipad:useai', $this->context);
        $notes = optional_param('ainotes', '', PARAM_RAW);
        $points = points_input::read('aipoints', (float) $this->instance->grade, $this->pageurl);

        if (!ai_feedback_service::is_available($this->context, $this->instance)) {
            redirect(
                $this->pageurl,
                get_string('error:aiunavailable', 'mod_vimipad'),
                null,
                notification::NOTIFY_ERROR
            );
        }
        if (!ai_feedback_service::policy_accepted((int) $USER->id)) {
            redirect(
                $this->pageurl,
                get_string('ai:policyrequired', 'mod_vimipad'),
                null,
                notification::NOTIFY_WARNING
            );
        }
        try {
            $draftid = (new ai_feedback_service())->generate_draft(
                $this->context,
                $this->instance,
                $this->snapshot,
                $notes,
                $points,
                (int) $USER->id
            );
        } catch (\moodle_exception $e) {
            redirect($this->pageurl, s($e->getMessage()), null, notification::NOTIFY_ERROR);
        }
        event\ai_draft_created::create(['context' => $this->context, 'objectid' => $draftid])->trigger();
        redirect($this->pageurl, get_string('ai:draftgenerated', 'mod_vimipad'));
    }

    /**
     * Take over a draft, as the teacher has changed it.
     */
    private function accept_draft(): void {
        require_capability('mod/vimipad:useai', $this->context);
        $aifeedbackid = required_param('aifeedbackid', PARAM_INT);
        $acceptedtext = required_param('acceptedtext', PARAM_RAW);
        if ((new ai_feedback_service())->accept_draft($aifeedbackid, (int) $this->snapshot->id, $acceptedtext)) {
            event\ai_draft_accepted::create(['context' => $this->context, 'objectid' => $aifeedbackid])->trigger();
        }
        redirect($this->pageurl, get_string('ai:draftaccepted', 'mod_vimipad'));
    }

    /**
     * Save grade and feedback, by points, by a rubric or by a marking guide.
     */
    private function grade(): void {
        global $USER;

        // A submission that was opened again is none any more. It waits for the next one.
        $withdrawn = (int) $this->snapshot->status === snapshot_service::STATUS_REOPENED;
        $advanced = $withdrawn ? null : advanced_grading::resolve($this->cm, $this->context, $this->instance, $this->snapshot);
        if ($advanced !== null) {
            [$form, $gradinginstance, $itemid] = $advanced;
            $data = $form->get_data();
            if ($data) {
                $grade = advanced_grading::submit($gradinginstance, $data->advancedgrading, $itemid, (int) $USER->id);
                $refused = (new grading_service())->save_grade(
                    $this->instance,
                    $this->workspace,
                    $itemid,
                    ($grade < 0 ? null : (float) $grade),
                    $data->feedback,
                    FORMAT_PLAIN,
                    (int) $USER->id
                );
                $this->grade_saved($refused);
            }
        } else if (!$withdrawn && optional_param('savegrade', 0, PARAM_BOOL) && confirm_sesskey()) {
            // Without points the form has no field for them.
            $rawgrade = points_input::read('grade', (float) $this->instance->grade, $this->pageurl);
            $feedback = optional_param('feedback', '', PARAM_RAW);
            $refused = (new grading_service())->save_grade(
                $this->instance,
                $this->workspace,
                (int) $this->snapshot->id,
                $rawgrade,
                $feedback,
                FORMAT_PLAIN,
                (int) $USER->id
            );
            $this->grade_saved($refused);
        }
    }

    /**
     * Back to the list. If the gradebook has not taken a grade, the teacher learns whose and why.
     *
     * @param int[] $refused Those whose grade is not in the gradebook.
     */
    private function grade_saved(array $refused): void {
        $url = new moodle_url('/mod/vimipad/view.php', ['id' => $this->cm->id, 'tab' => 'grade']);
        $saved = get_string('gradesaved', 'mod_vimipad');
        if ($refused === []) {
            redirect($url, $saved);
        }
        $reason = self::reason((int) $this->instance->id, $refused);
        redirect($url, "$saved $reason", null, notification::NOTIFY_WARNING);
    }

    /**
     * Why the gradebook has not taken a grade.
     *
     * @param int $vimipadid The activity.
     * @param int[] $refused Those whose grade it is.
     * @return string The reason, as HTML.
     */
    public static function reason(int $vimipadid, array $refused): string {
        global $CFG, $DB;
        require_once($CFG->libdir . '/gradelib.php');

        $item = \grade_item::fetch([
            'itemtype' => 'mod', 'itemmodule' => 'vimipad', 'iteminstance' => $vimipadid, 'itemnumber' => 0,
        ]);
        if ($item && $item->is_locked()) {
            return get_string('gradeitemislocked', 'grades');
        }
        $locked = $item ? array_filter($refused, static fn(int $id): bool => $item->is_locked($id)) : [];
        $named = array_slice($refused, 0, self::MAX_NAMES);
        $names = array_map('fullname', $DB->get_records_list('user', 'id', $named, 'lastname, firstname, id'));
        return get_string($locked === $refused ? 'gradelocked' : 'errorsavegrade', 'grades')
            . ' (' . s(implode(', ', $names)) . (count($refused) > count($named) ? ', …' : '') . ')';
    }
}
