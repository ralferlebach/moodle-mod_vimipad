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

namespace mod_vimipad\local\output;

use cm_info;
use context_module;
use html_writer;
use mod_vimipad\event;
use mod_vimipad\local\assess\registry;
use mod_vimipad\local\assess\result;
use mod_vimipad\local\policy\request_policy;
use mod_vimipad\local\service\ai_feedback_service;
use mod_vimipad\local\service\annotation_service;
use mod_vimipad\local\service\assess_service;
use mod_vimipad\local\service\peer_review_service;
use mod_vimipad\local\service\snapshot_service;
use moodle_url;
use stdClass;

/**
 * Renders the grading detail for one submission and processes its actions.
 *
 * Extracted so the grading UI can live inside the activity's Grading tab (and
 * the legacy grade.php can redirect to it) without duplicating logic. All
 * writes are capability-, context- and sesskey-checked by the caller/handler.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class grading_panel {
    /**
     * The Grading-tab URL showing a single submission's detail.
     *
     * @param cm_info|stdClass $cm The course module.
     * @param int $snapshotid The snapshot id.
     * @return moodle_url
     */
    public static function detail_url(cm_info|stdClass $cm, int $snapshotid): moodle_url {
        return new moodle_url('/mod/vimipad/view.php', [
            'id' => $cm->id, 'tab' => 'grade', 'snapshotid' => $snapshotid,
        ]);
    }

    /**
     * Process a form of the page (if one was sent) and redirect. No-op otherwise.
     *
     * @param cm_info|stdClass $cm The course module.
     * @param stdClass $course The course.
     * @param context_module $context The module context.
     * @param stdClass $instance The activity instance.
     * @param stdClass $snapshot The snapshot being graded.
     * @param stdClass $workspace The snapshot's workspace.
     * @return void
     */
    public static function handle_action(
        cm_info|stdClass $cm,
        stdClass $course,
        context_module $context,
        stdClass $instance,
        stdClass $snapshot,
        stdClass $workspace
    ): void {
        (new \mod_vimipad\local\page\grading_actions($cm, $context, $instance, $snapshot, $workspace))->handle();
    }

    /**
     * Render the grading detail for a snapshot.
     *
     * @param cm_info|stdClass $cm The course module.
     * @param context_module $context The module context.
     * @param stdClass $instance The activity instance.
     * @param stdClass $snapshot The snapshot being graded.
     * @param stdClass $workspace The snapshot's workspace.
     * @return void
     */
    public static function render(
        cm_info|stdClass $cm,
        context_module $context,
        stdClass $instance,
        stdClass $snapshot,
        stdClass $workspace
    ): void {
        global $DB;

        $snapshotid = (int) $snapshot->id;
        $pageurl = self::detail_url($cm, $snapshotid);

        // Back to the submissions list.
        echo html_writer::div(html_writer::link(
            new moodle_url('/mod/vimipad/view.php', ['id' => $cm->id, 'tab' => 'grade']),
            get_string('gradetab:back', 'mod_vimipad'),
            ['class' => 'btn btn-sm btn-outline-secondary']
        ), 'mb-3');

        // Submission timing: when it was submitted and, if after the (soft) due
        // date, a late badge. The hard cut-off is enforced at submission time;
        // the due date only marks lateness.
        $submittedtime = (int) $snapshot->timecreated;
        $meta = get_string('gradetab:submittedon', 'mod_vimipad', userdate($submittedtime));
        if (\mod_vimipad\local\service\snapshot_service::is_late($instance, $submittedtime)) {
            $meta .= ' ' . html_writer::span(
                get_string('gradetab:late', 'mod_vimipad'),
                'badge bg-warning text-dark'
            );
        }
        echo html_writer::div($meta, 'mb-3 text-muted small');

        // Current lifecycle phase of this submission.
        echo html_writer::div(
            get_string('gradetab:phase', 'mod_vimipad') . ' ' . html_writer::tag(
                'strong',
                s(\mod_vimipad\local\snapshot_phase::label((int) $snapshot->status))
            ),
            'mb-3 small'
        );

        // Offer to reopen the workspace for revision while it is locked.
        if ((int) $workspace->locked === 1) {
            echo html_writer::start_tag('form', ['method' => 'post', 'action' => $pageurl->out(false), 'class' => 'mb-3']);
            echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
            echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'reopen', 'value' => 1]);
            echo html_writer::tag('p', get_string('reopen_help', 'mod_vimipad'), ['class' => 'text-muted small mb-1']);
            echo html_writer::empty_tag('input', [
                'type' => 'submit',
                'value' => get_string('reopen', 'mod_vimipad'),
                'class' => 'btn btn-outline-secondary',
            ]);
            echo html_writer::end_tag('form');
        }

        // Render the snapshot read-only.
        $data = json_decode($snapshot->snapshotjson, true);
        $labels = map_outline::labels($data);

        echo html_writer::tag('h3', s(\mod_vimipad\local\form\registry::profile_name((string) ($data['profile'] ?? ''))));
        echo html_writer::tag('h4', get_string('editor:relations', 'mod_vimipad'));
        echo map_outline::relations($data);

        // Existing annotations.
        $annotations = (new annotation_service())->get_all($snapshotid);
        if ($annotations) {
            echo html_writer::tag('h4', get_string('annotations', 'mod_vimipad'));
            $list = [];
            foreach ($annotations as $annotation) {
                $target = $annotation->targetstableid && isset($labels[$annotation->targetstableid])
                    ? $labels[$annotation->targetstableid] : $annotation->targettype;
                $list[] = html_writer::tag('li', s($target) . ': ' . s($annotation->commenttext));
            }
            echo html_writer::tag('ul', implode('', $list));
        }

        journal_panel::render_for_grading((int) $snapshot->workspaceid, $pageurl);
        self::render_annotation_form($pageurl, $data, $labels);
        $acceptedforfeedback = self::render_ai_assistance($context, $instance, $snapshot, $pageurl);
        self::render_assessment($cm, $context, $instance, $snapshot, $pageurl);
        self::render_peer_summary($instance, $snapshot);
        if ((int) $snapshot->status === snapshot_service::STATUS_REOPENED) {
            return;
        }
        // Opening the page changes nothing, so no action has prepared the form then.
        advanced_grading::resolve($cm, $context, $instance, $snapshot);
        $advancedform = advanced_grading::form();
        if ($advancedform !== null) {
            echo html_writer::tag('h4', get_string('gradingmethod', 'mod_vimipad'), ['class' => 'mt-4']);
            $advancedform->display();
        } else {
            self::render_grade_form($instance, $workspace, $pageurl, $acceptedforfeedback);
        }
    }

    /**
     * Render the aggregated peer reviews for this submission, if any exist.
     *
     * Reviewer identities are deliberately omitted: the teacher sees the spread of
     * peer judgements, not who said what.
     *
     * @param stdClass $instance The activity instance.
     * @param stdClass $snapshot The snapshot being graded.
     * @return void
     */
    private static function render_peer_summary(stdClass $instance, stdClass $snapshot): void {
        if (empty($instance->peerreviewmode)) {
            return;
        }

        $service = new peer_review_service();
        $aggregate = $service->aggregate((int) $snapshot->id);
        if ($aggregate['count'] === 0 && $aggregate['pending'] === 0) {
            return;
        }

        echo html_writer::tag('h4', get_string('peerreviewaggregate', 'mod_vimipad'), ['class' => 'mt-4']);
        echo html_writer::div(get_string('peerreviewaggregatedetail', 'mod_vimipad', (object) [
            'count' => $aggregate['count'],
            'mean' => ($aggregate['mean'] === null) ? '-' : round($aggregate['mean'] * 100),
            'median' => ($aggregate['median'] === null) ? '-' : round($aggregate['median'] * 100),
            'trimmedmean' => ($aggregate['trimmedmean'] === null) ? '-' : round($aggregate['trimmedmean'] * 100),
            'pending' => $aggregate['pending'],
        ]), 'alert alert-secondary');

        foreach ($service->for_snapshot((int) $snapshot->id, true) as $review) {
            if (trim((string) $review->reviewcomment) === '') {
                continue;
            }
            echo html_writer::div(s($review->reviewcomment), 'small border-start ps-2 mb-1');
        }
    }

    /**
     * Render the automatic-assessment aid: reference marking and the scorer's suggestion.
     *
     * @param cm_info|stdClass $cm The course module.
     * @param context_module $context The module context.
     * @param stdClass $instance The activity instance.
     * @param stdClass $snapshot The snapshot being graded.
     * @param moodle_url $pageurl The detail page URL.
     * @return void
     */
    private static function render_assessment(
        cm_info|stdClass $cm,
        context_module $context,
        stdClass $instance,
        stdClass $snapshot,
        moodle_url $pageurl
    ): void {
        global $OUTPUT;

        $snapshotid = (int) $snapshot->id;
        $referenceid = (int) ($instance->referencesnapshotid ?? 0);

        echo html_writer::tag('h4', get_string('assessment', 'mod_vimipad'), ['class' => 'mt-4']);

        if ($referenceid === $snapshotid) {
            echo $OUTPUT->notification(get_string('isreference', 'mod_vimipad'), 'info');
            echo self::reference_button($pageurl, false);
        } else {
            echo self::reference_button($pageurl, true);
            if (!(new assess_service())->has_reference($instance)) {
                echo html_writer::div(get_string('noreference', 'mod_vimipad'), 'text-muted small mt-2');
            }
        }

        $results = (new assess_service())->score_all($instance, $snapshotid);
        foreach ($results as $entry) {
            echo html_writer::tag('h5', $entry['name'], ['class' => 'mt-3']);
            result_panel::render($instance, $entry['result']);
        }

        self::render_ai_assessment($context, $instance, $snapshot, $pageurl);

        if (empty($results) && registry::get('llm') === null) {
            echo html_writer::div(get_string('scoreunavailable', 'mod_vimipad'), 'text-muted small mt-2');
        }
    }

    /**
     * Render the on-demand AI scorer: a button, and its suggestion once requested.
     *
     * @param context_module $context The module context.
     * @param stdClass $instance The activity instance.
     * @param stdClass $snapshot The snapshot being graded.
     * @param moodle_url $pageurl The detail page URL.
     * @return void
     */
    private static function render_ai_assessment(
        context_module $context,
        stdClass $instance,
        stdClass $snapshot,
        moodle_url $pageurl
    ): void {
        global $USER, $OUTPUT;

        $scorer = registry::get('llm');
        if ($scorer === null || !$scorer->uses_ai()) {
            return;
        }

        // Hide the AI scorer entirely when AI is unavailable to this user
        // (missing useai, or AI disabled site-wide / on the activity). The
        // execution path below is additionally enforced inside score_ai().
        if (!ai_feedback_service::is_available($context, $instance)) {
            return;
        }

        echo html_writer::tag('h5', $scorer->get_name(), ['class' => 'mt-3']);

        if (!optional_param('runai', 0, PARAM_BOOL)) {
            // A state-changing, cost-incurring action: use a POST form with
            // sesskey rather than a GET link, so it cannot be triggered by
            // prefetch, history navigation or re-opening the URL.
            echo html_writer::start_tag('form', [
                'method' => 'post',
                'action' => $pageurl->out(false),
                'class' => 'vimipad-runai-form',
            ]);
            echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
            echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'runai', 'value' => 1]);
            echo html_writer::tag('button', get_string('runai', 'mod_vimipad'), [
                'type' => 'submit', 'class' => 'btn btn-sm btn-outline-info',
            ]);
            echo html_writer::end_tag('form');
            echo html_writer::div(get_string('runaihint', 'mod_vimipad'), 'text-muted small mt-1');
            return;
        }

        // Only act on a POST with a valid sesskey (reject GET-triggered runs).
        if (!request_policy::is_mutating_request()) {
            return;
        }
        if (!confirm_sesskey()) {
            return;
        }
        try {
            $result = (new assess_service())->score_ai($context, $instance, (int) $snapshot->id, (int) $USER->id);
        } catch (\moodle_exception $e) {
            echo $OUTPUT->notification(s($e->getMessage()), 'error');
            return;
        }
        if ($result === null) {
            echo html_writer::div(get_string('scoreunavailable', 'mod_vimipad'), 'text-muted small');
            return;
        }
        event\ai_assessment_run::create(['context' => $context, 'objectid' => (int) $snapshot->id])->trigger();
        result_panel::render($instance, $result);
    }

    /**
     * The reference mark/unmark button (a small self-posting form).
     *
     * @param moodle_url $pageurl The detail page URL.
     * @param bool $makeref True to offer marking as reference, false to offer removing it.
     * @return string
     */
    private static function reference_button(moodle_url $pageurl, bool $makeref): string {
        $label = get_string($makeref ? 'markreference' : 'unmarkreference', 'mod_vimipad');
        $class = 'btn btn-sm ' . ($makeref ? 'btn-outline-primary' : 'btn-outline-secondary');
        $fields = html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()])
            . html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'setreference', 'value' => 1])
            . html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'makeref', 'value' => $makeref ? 1 : 0])
            . html_writer::empty_tag('input', ['type' => 'submit', 'value' => $label, 'class' => $class]);
        return html_writer::tag('form', $fields, ['method' => 'post', 'action' => $pageurl->out(false)]);
    }

    /**
     * Render the add-annotation form.
     *
     * @param moodle_url $pageurl The form action URL.
     * @param array $data The decoded snapshot.
     * @param array $labels stableid => label map.
     * @return void
     */
    private static function render_annotation_form(moodle_url $pageurl, array $data, array $labels): void {
        echo html_writer::tag('h4', get_string('addannotation', 'mod_vimipad'));
        echo html_writer::start_tag('form', ['method' => 'post', 'action' => $pageurl->out(false)]);
        echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
        echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'addannotation', 'value' => 1]);

        // Labels come from learners, and html_writer::select() prints option texts as they are.
        $targetoptions = ['map' => get_string('annotationtarget_map', 'mod_vimipad')];
        foreach (($data['nodes'] ?? []) as $node) {
            $targetoptions['node:' . $node['stableid']] =
                get_string('annotationtarget_node', 'mod_vimipad', s($node['label']));
        }
        foreach (($data['relations'] ?? []) as $rel) {
            if (empty($rel['stableid'])) {
                continue;
            }
            $rlabel = $rel['label'] !== ''
                ? $rel['label']
                : (($labels[$rel['sourceid']] ?? '?') . ' → ' . ($labels[$rel['targetid']] ?? '?'));
            $targetoptions['relation:' . $rel['stableid']] =
                get_string('annotationtarget_relation', 'mod_vimipad', s($rlabel));
        }
        echo html_writer::tag(
            'label',
            get_string('annotationtarget', 'mod_vimipad'),
            ['for' => 'vimipad-annotation-target']
        );
        echo html_writer::select(
            $targetoptions,
            'annotationtarget',
            'map',
            false,
            ['id' => 'vimipad-annotation-target', 'class' => 'form-select mb-2']
        );
        echo html_writer::tag(
            'label',
            get_string('annotationtext', 'mod_vimipad'),
            ['for' => 'vimipad-annotation-text']
        );
        echo html_writer::tag(
            'textarea',
            '',
            ['id' => 'vimipad-annotation-text', 'name' => 'commenttext', 'rows' => 3, 'class' => 'form-control']
        );
        echo html_writer::empty_tag(
            'input',
            ['type' => 'submit', 'value' => get_string('add', 'mod_vimipad'), 'class' => 'btn btn-secondary mt-2']
        );
        echo html_writer::end_tag('form');
    }

    /**
     * Render the AI feedback assistance block.
     *
     * @param context_module $context The module context.
     * @param stdClass $instance The activity instance.
     * @param stdClass $snapshot The snapshot.
     * @param moodle_url $pageurl The form action URL.
     * @return string The accepted AI text, for pre-filling feedback (or '').
     */
    private static function render_ai_assistance(
        context_module $context,
        stdClass $instance,
        stdClass $snapshot,
        moodle_url $pageurl
    ): string {
        global $USER;

        if (!ai_feedback_service::is_available($context, $instance)) {
            return '';
        }
        $snapshotid = (int) $snapshot->id;
        $latest = (new ai_feedback_service())->get_latest($snapshotid);

        echo html_writer::tag('h4', get_string('ai:heading', 'mod_vimipad'), ['class' => 'mt-4']);
        echo html_writer::tag('p', get_string('ai:intro', 'mod_vimipad'), ['class' => 'text-muted']);
        if (!ai_feedback_service::policy_accepted((int) $USER->id)) {
            echo html_writer::div(get_string('ai:policyrequired', 'mod_vimipad'), 'alert alert-warning');
        }

        echo html_writer::start_tag('form', ['method' => 'post', 'action' => $pageurl->out(false)]);
        echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
        echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'genai', 'value' => 1]);
        echo html_writer::tag('label', get_string('ai:notes', 'mod_vimipad'), ['for' => 'vimipad-ai-notes']);
        echo html_writer::tag(
            'textarea',
            '',
            ['id' => 'vimipad-ai-notes', 'name' => 'ainotes', 'rows' => 2, 'class' => 'form-control']
        );
        echo html_writer::empty_tag('input', [
            'type' => 'submit', 'value' => get_string('ai:generate', 'mod_vimipad'),
            'class' => 'btn btn-outline-primary mt-2',
        ]);
        echo html_writer::end_tag('form');

        if ($latest && $latest->drafttext !== null && $latest->drafttext !== '') {
            echo html_writer::tag('h5', get_string('ai:draft', 'mod_vimipad'), ['class' => 'mt-3']);
            if (!empty($latest->providerinfo)) {
                echo html_writer::tag('p', s($latest->providerinfo), ['class' => 'text-muted small']);
            }
            echo html_writer::start_tag('form', ['method' => 'post', 'action' => $pageurl->out(false)]);
            echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
            echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'acceptai', 'value' => 1]);
            echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'aifeedbackid', 'value' => $latest->id]);
            echo html_writer::tag('label', get_string('ai:editaccept', 'mod_vimipad'), ['for' => 'vimipad-ai-accepted']);
            $draftshown = $latest->acceptedtext !== null && $latest->acceptedtext !== ''
                ? $latest->acceptedtext : $latest->drafttext;
            echo html_writer::tag(
                'textarea',
                s($draftshown),
                ['id' => 'vimipad-ai-accepted', 'name' => 'acceptedtext', 'rows' => 6, 'class' => 'form-control']
            );
            echo html_writer::empty_tag('input', [
                'type' => 'submit', 'value' => get_string('ai:accept', 'mod_vimipad'),
                'class' => 'btn btn-primary mt-2',
            ]);
            echo html_writer::end_tag('form');
        }

        if ($latest && $latest->acceptedtext !== null && $latest->acceptedtext !== '') {
            return (string) $latest->acceptedtext;
        }
        return '';
    }

    /**
     * Render the grade form.
     *
     * @param stdClass $instance The activity instance.
     * @param stdClass $workspace The workspace.
     * @param moodle_url $pageurl The form action URL.
     * @param string $acceptedforfeedback Accepted AI text to pre-fill (or '').
     * @return void
     */
    private static function render_grade_form(
        stdClass $instance,
        stdClass $workspace,
        moodle_url $pageurl,
        string $acceptedforfeedback
    ): void {
        $graded = (int) $instance->grade > 0;
        echo html_writer::tag('h4', get_string($graded ? 'grade' : 'feedback', 'mod_vimipad'), ['class' => 'mt-4']);
        $currentgrade = self::current_grade($workspace);

        echo html_writer::start_tag('form', ['method' => 'post', 'action' => $pageurl->out(false)]);
        echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
        echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'savegrade', 'value' => 1]);
        if ($graded) {
            echo html_writer::tag('label', get_string('gradeoutof', 'mod_vimipad', $instance->grade), ['for' => 'vimipad-grade']);
            echo html_writer::empty_tag('input', [
                'type' => 'number', 'step' => 'any', 'min' => 0, 'max' => $instance->grade,
                'id' => 'vimipad-grade', 'name' => 'grade', 'class' => 'form-control',
                'value' => $currentgrade && $currentgrade->grade !== null ? $currentgrade->grade : '',
            ]);
        }
        echo html_writer::tag(
            'label',
            get_string('feedback', 'mod_vimipad'),
            ['for' => 'vimipad-feedback', 'class' => 'mt-2']
        );
        $feedbackvalue = '';
        if ($currentgrade && $currentgrade->feedback !== null && $currentgrade->feedback !== '') {
            $feedbackvalue = $currentgrade->feedback;
        } else if ($acceptedforfeedback !== '') {
            $feedbackvalue = $acceptedforfeedback;
        }
        echo html_writer::tag(
            'textarea',
            s($feedbackvalue),
            ['id' => 'vimipad-feedback', 'name' => 'feedback', 'rows' => 3, 'class' => 'form-control']
        );
        echo html_writer::empty_tag(
            'input',
            ['type' => 'submit', 'value' => get_string('savegrade', 'mod_vimipad'), 'class' => 'btn btn-primary mt-2']
        );
        echo html_writer::end_tag('form');
    }

    /**
     * The grade that a map has now, whichever of its submissions it was given for.
     *
     * The members of a group all have the same one.
     *
     * @param stdClass $workspace The map.
     * @return stdClass|null The latest grade, or null if there is none.
     */
    private static function current_grade(stdClass $workspace): ?stdClass {
        global $DB;

        $grades = $DB->get_records_sql(
            "SELECT g.id, g.grade, g.feedback
               FROM {vimipad_grade} g
               JOIN {vimipad_snapshot} s ON s.id = g.snapshotid
              WHERE s.workspaceid = :workspaceid
           ORDER BY g.timemodified DESC, g.id DESC",
            ['workspaceid' => $workspace->id],
            0,
            1
        );
        return reset($grades) ?: null;
    }
}
