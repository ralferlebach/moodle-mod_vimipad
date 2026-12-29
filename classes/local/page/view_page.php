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
use html_table;
use html_writer;
use mod_vimipad\event\snapshot_submitted;
use mod_vimipad\local\access;
use mod_vimipad\local\activity_settings;
use mod_vimipad\local\consensus_notifier;
use mod_vimipad\local\output\feedback_panel;
use mod_vimipad\local\output\grading_panel;
use mod_vimipad\local\output\journal_buckets;
use mod_vimipad\local\output\map_outline;
use mod_vimipad\local\output\peer_review_panel;
use mod_vimipad\local\policy\request_policy;
use mod_vimipad\local\service\consensus_service;
use mod_vimipad\local\service\grading_service;
use mod_vimipad\local\service\journal_service;
use mod_vimipad\local\service\peer_review_service;
use mod_vimipad\local\service\snapshot_service;
use mod_vimipad\local\service\workspace_service;
use mod_vimipad\local\snapshot_phase;
use mod_vimipad\local\submission_cohort;
use mod_vimipad\profile\profiles;
use moodle_url;
use stdClass;

/**
 * The page of an activity: view.php after the login.
 *
 * The page file lets people in and asks for the right to view. Everything after that
 * happens here: which tabs somebody gets, what a form does, and what is printed.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class view_page {
    /** @var bool Whether this person may grade. */
    private bool $cangrade;

    /** @var bool Whether this person may edit a map of their own or of a group. */
    private bool $canedit;

    /** @var bool Whether this person may hand in. */
    private bool $cansubmit;

    /** @var bool Whether the maps belong to groups. */
    private bool $isgroup;

    /** @var int The group whose map is open, or 0. */
    private int $activegroupid = 0;

    /** @var stdClass[] The groups whose maps may be opened. */
    private array $groupchoices = [];

    /** @var bool Whether the open map may only be looked at. */
    private bool $readonly = false;

    /** @var bool Whether the open map belongs to a group this person is not in. */
    private bool $isforeigngroup = false;

    /** @var bool Whether the maps of single learners can be chosen. */
    private bool $showuserselector;

    /** @var int The learner whose map is open, or 0 for one's own. */
    private int $targetuserid = 0;

    /** @var string[] The tabs this person gets. */
    private array $availabletabs;

    /** @var string The open tab. */
    private string $tab;

    /** @var bool Whether there is a map to show in the editor. */
    private bool $showeditor;

    /** @var array The parameters that all links on the page keep. */
    private array $baseparams;

    /** @var stdClass|null The submission to be graded. */
    private ?stdClass $gradesnapshot = null;

    /** @var stdClass|null The map of that submission. */
    private ?stdClass $gradeworkspace = null;

    /**
     * Constructor. Finds out what this person may do and what they want to see.
     *
     * @param cm_info $cm The course module.
     * @param stdClass $course The course.
     * @param stdClass $instance The activity.
     * @param context_module $context The context.
     */
    public function __construct(
        /** @var cm_info The course module. */
        private readonly cm_info $cm,
        /** @var stdClass The course. */
        private readonly stdClass $course,
        /** @var stdClass The activity. */
        private readonly stdClass $instance,
        /** @var context_module The context. */
        private readonly context_module $context
    ) {
        $this->choose_map();
        $this->choose_tab();
    }

    /**
     * Which map is open, and what may be done with it.
     */
    private function choose_map(): void {
        global $USER;

        $this->cangrade = has_capability('mod/vimipad:grade', $this->context);
        $this->canedit = has_capability('mod/vimipad:editown', $this->context)
            || has_capability('mod/vimipad:editgroup', $this->context);
        $this->cansubmit = has_capability('mod/vimipad:submit', $this->context);

        $this->isgroup = (int) $this->instance->collaborationmode === workspace_service::MODE_GROUP;

        // Group maps: which groups may be opened, and whether the open one may be
        // changed, is decided by the shared access policy that the web services use too.
        // The menu is our own, because core's lists foreign groups only to holders of
        // moodle/site:accessallgroups. The 'group' param travels in the tab URLs, so the
        // selection persists across tabs.
        if ($this->isgroup) {
            $this->groupchoices = access::viewable_groups($this->instance, $this->context, (int) $USER->id);
            $requestedgroup = optional_param('group', 0, PARAM_INT) ?: (int) groups_get_activity_group($this->cm, true);
            if (isset($this->groupchoices[$requestedgroup])) {
                $this->activegroupid = $requestedgroup;
            } else if (optional_param('group', 0, PARAM_INT) && request_policy::is_mutating_request()) {
                // A form for a group that is no longer open must not act on another one.
                throw new \moodle_exception('error:notingroup', 'mod_vimipad');
            } else if (!empty($this->groupchoices)) {
                $this->activegroupid = (int) reset($this->groupchoices)->id;
            }
            if ($this->activegroupid) {
                $this->readonly = !access::can_edit_group($this->instance, $this->context, $this->activegroupid, (int) $USER->id);
                $this->isforeigngroup = !groups_is_member($this->activegroupid, $USER->id);
            }
        }

        // Individual mode: teachers may inspect a specific learner's map read-only via a
        // user selector. The choice travels in the URL (two typed params, no separator).
        $isindividual = (int) $this->instance->collaborationmode === workspace_service::MODE_INDIVIDUAL;
        $this->showuserselector = $isindividual && $this->cangrade;
        if ($this->showuserselector) {
            $targettype = optional_param('targettype', 'self', PARAM_ALPHA);
            $targetid = optional_param('targetid', 0, PARAM_INT);
            if ($targettype === 'user' && $targetid > 0) {
                if (!access::reaches_user($this->context, $targetid, (int) $USER->id)) {
                    throw new \moodle_exception('error:notingroup', 'mod_vimipad');
                }
                $this->targetuserid = $targetid;
                $this->readonly = $this->readonly || ($this->targetuserid !== (int) $USER->id);
            }
        }
    }

    /**
     * Which tabs there are and which one is open.
     */
    private function choose_tab(): void {
        global $USER;

        // Server-rendered, role-gated tabs. The active tab travels in the URL so it is
        // shareable and persists alongside the group selection.
        // A learner sees the feedback tab once their own submission is graded.
        $hasfeedback = (new grading_service())
            ->get_feedback_for_user($this->instance, (int) $USER->id) !== null;

        $tabgates = [
            // Whoever is here may view.
            'canvas' => true,
            'list' => true,
            'journal' => true,
            'feedback' => $hasfeedback,
            'peer' => !empty($this->instance->peerreviewmode) && has_capability('mod/vimipad:peerreview', $this->context),
            'grade' => $this->cangrade,
            'tools' => $this->canedit,
        ];
        $this->availabletabs = array_keys(array_filter($tabgates));

        // Auto-open: teachers default to the canvas (monitoring/preview); learners too
        // for now. State-based routing (submitted -> journal, graded -> feedback) is
        // added together with those tabs.
        $this->tab = optional_param('tab', 'canvas', PARAM_ALPHA);
        if (!in_array($this->tab, $this->availabletabs, true)) {
            $this->tab = 'canvas';
        }

        $this->showeditor = $this->canedit || ($this->isgroup && $this->activegroupid);

        $this->baseparams = ['id' => $this->cm->id];
        if ($this->activegroupid) {
            $this->baseparams['group'] = $this->activegroupid;
        }
        if ($this->targetuserid) {
            $this->baseparams['targettype'] = 'user';
            $this->baseparams['targetid'] = $this->targetuserid;
        }
    }

    /**
     * Do what a form of the page asks for. A form that did something ends with a redirect.
     */
    public function handle_request(): void {
        global $USER;

        if ($this->may_hand_in() && request_policy::is_mutating_request()) {
            $this->handle_submission();
            $this->handle_consensus();
        }
        $this->handle_grading();
        if ($this->tab === 'peer') {
            peer_review_panel::handle_action($this->cm, $this->context, $this->instance, (int) $USER->id);
        }
    }

    /**
     * Whether this person may hand in the open map.
     */
    private function may_hand_in(): bool {
        return $this->tab === 'journal' && $this->canedit && $this->cansubmit && !$this->readonly && !$this->isforeigngroup;
    }

    /**
     * The journal tab of the open map.
     *
     * @return moodle_url
     */
    private function journal_url(): moodle_url {
        return new moodle_url('/mod/vimipad/view.php', $this->baseparams + ['tab' => 'journal']);
    }

    /**
     * The map to hand in. It is made if nobody has begun.
     *
     * @return stdClass The workspace.
     */
    private function own_workspace(): stdClass {
        global $USER;

        return (new workspace_service())
            ->get_or_create_for_user($this->instance, $this->context, (int) $USER->id, $this->activegroupid ?: null);
    }

    /**
     * Tell everybody that a map was handed in.
     *
     * @param int $snapshotid The submission.
     * @param stdClass $workspace The map.
     */
    private function announce_submission(int $snapshotid, stdClass $workspace): void {
        global $USER;

        snapshot_submitted::create([
            'context' => $this->context,
            'objectid' => $snapshotid,
            'other' => ['workspaceid' => (int) $workspace->id],
        ])->trigger();
        $completion = new \completion_info($this->course);
        if ($completion->is_enabled($this->cm)) {
            $completion->update_state($this->cm, COMPLETION_UNKNOWN, (int) $USER->id);
        }
    }

    /**
     * Hand in the open map.
     */
    private function handle_submission(): void {
        global $USER;

        if (!optional_param('dosubmit', 0, PARAM_BOOL) || !confirm_sesskey()) {
            return;
        }
        $workspace = $this->own_workspace();
        try {
            $result = (new snapshot_service())
                ->create_submission(
                    $this->instance,
                    $workspace,
                    $this->context,
                    (int) $USER->id,
                    optional_param('statetoken', '', PARAM_ALPHANUM)
                );
        } catch (\moodle_exception $e) {
            redirect($this->journal_url(), s($e->getMessage()), null, notification::NOTIFY_ERROR);
        }
        if ($result['snapshot'] === null) {
            redirect($this->journal_url(), get_string('submitpendingcount', 'mod_vimipad', $result['pending']));
        }
        $this->announce_submission((int) $result['snapshot']->id, $workspace);
        redirect($this->journal_url(), get_string('submitted', 'mod_vimipad'));
    }

    /**
     * Start, confirm or cancel handing in together.
     */
    private function handle_consensus(): void {
        global $USER;

        $action = optional_param('consensus', '', PARAM_ALPHA);
        if (!in_array($action, ['start', 'confirm', 'cancel'], true) || !confirm_sesskey()) {
            return;
        }
        if ($action === 'confirm' && !optional_param('agree', 0, PARAM_BOOL)) {
            redirect(
                $this->journal_url(),
                get_string('consensus:mustagree', 'mod_vimipad'),
                null,
                notification::NOTIFY_ERROR
            );
        }
        $workspace = $this->own_workspace();
        $members = (new snapshot_service())->consensus_required_userids($workspace, $this->context);
        try {
            $service = new consensus_service();
            $step = [
                $this->instance, $workspace, $this->context, (int) $USER->id,
                optional_param('statetoken', '', PARAM_ALPHANUM),
            ];
            if ($action === 'cancel') {
                $service->cancel(...$step);
                $result = null;
            } else {
                $result = $service->$action(...$step);
            }
        } catch (\moodle_exception $e) {
            redirect($this->journal_url(), s($e->getMessage()), null, notification::NOTIFY_ERROR);
        }
        if ($result !== null && (int) $result['state'] === consensus_service::STATE_SUBMITTED) {
            $this->announce_submission((int) $result['snapshotid'], $workspace);
            [$news, $notice] = ['submitted', 'submitted'];
        } else {
            [$news, $notice] = [
                'start' => ['started', 'consensus:notice:started'],
                'confirm' => ['', 'consensus:notice:confirmed'],
                'cancel' => ['cancelled', 'consensus:notice:cancelled'],
            ][$action];
        }
        if ($news !== '') {
            consensus_notifier::notify($this->cm, $this->instance, $news, (int) $USER->id, $members);
        }
        redirect($this->journal_url(), get_string($notice, 'mod_vimipad'));
    }

    /**
     * Open the submission to be graded and do what a form of the grading tab asks for.
     */
    private function handle_grading(): void {
        global $DB;

        if ($this->tab !== 'grade') {
            return;
        }
        $snapshotid = optional_param('snapshotid', 0, PARAM_INT);
        if ($snapshotid) {
            $this->gradesnapshot = $DB->get_record('vimipad_snapshot', ['id' => $snapshotid], '*', MUST_EXIST);
            $this->gradeworkspace = $DB->get_record(
                'vimipad_workspace',
                ['id' => $this->gradesnapshot->workspaceid, 'vimipadid' => $this->instance->id],
                '*',
                MUST_EXIST
            );
            grading_panel::handle_action(
                $this->cm,
                $this->course,
                $this->context,
                $this->instance,
                $this->gradesnapshot,
                $this->gradeworkspace
            );
        }
        // Giving out peer reviews changes something, so it takes a form as well.
        if (
            request_policy::is_mutating_request()
            && optional_param('allocatereviews', 0, PARAM_BOOL) && confirm_sesskey()
        ) {
            $allocated = (new peer_review_service())->allocate($this->instance);
            if ($allocated > 0) {
                \mod_vimipad\event\peer_reviews_allocated::create([
                    'context' => $this->context, 'objectid' => (int) $this->instance->id, 'other' => ['count' => $allocated],
                ])->trigger();
            }
            redirect(
                new moodle_url('/mod/vimipad/view.php', ['id' => $this->cm->id, 'tab' => 'grade']),
                get_string('peerreviewallocated', 'mod_vimipad', $allocated)
            );
        }
    }

    /**
     * Print the page.
     */
    public function render(): void {
        global $OUTPUT, $PAGE, $USER;

        if ($this->showeditor && in_array($this->tab, ['canvas', 'list', 'tools'], true)) {
            $PAGE->requires->js_call_amd('mod_vimipad/init', 'init', [$this->cm->id]);
        }
        $tabtree = [];
        foreach ($this->availabletabs as $key) {
            $taburl = new moodle_url('/mod/vimipad/view.php', $this->baseparams + ['tab' => $key]);
            $tabtree[] = new \tabobject($key, $taburl, get_string('tab:' . $key, 'mod_vimipad'));
        }

        echo $OUTPUT->header();
        echo $OUTPUT->tabtree($tabtree, $this->tab);

        if ($this->isgroup && !$this->activegroupid && in_array($this->tab, ['canvas', 'list', 'tools', 'journal'], true)) {
            // No group whose map this person may open: say so instead of starting an editor
            // that has nothing to load.
            echo $OUTPUT->notification(get_string('error:nogroup', 'mod_vimipad'), notification::NOTIFY_INFO, false);
        } else {
            match ($this->tab) {
                'grade' => $this->gradesnapshot === null ? $this->render_submissions() : $this->render_submission(),
                'feedback' => $this->render_feedback(),
                'peer' => peer_review_panel::render($this->cm, $this->context, $this->instance, (int) $USER->id),
                'journal' => $this->render_journal_tab(),
                default => $this->render_map(),
            };
        }
        echo $OUTPUT->footer();
    }

    /**
     * The tabs with the editor: map, list and tools.
     */
    private function render_map(): void {
        global $USER;

        // Companion channel (optional forum/chat/BBB link).
        $channel = activity_settings::channel_url($this->instance->channelurl);
        if ($channel !== '') {
            echo html_writer::div(html_writer::link(
                $channel,
                get_string('channel:open', 'mod_vimipad'),
                ['class' => 'btn btn-outline-secondary', 'target' => '_blank', 'rel' => 'noopener noreferrer']
            ), 'mb-3');
        }

        $this->render_group_selector();
        $this->render_user_selector();

        if ($this->showeditor) {
            // Reaching all groups at once is offered to those who may edit every
            // group; the web service checks the same again.
            $importgroups = $this->isgroup && !$this->readonly
                && access::can_edit_all_groups($this->instance, $this->context, (int) $USER->id)
                ? count(access::eligible_groups($this->context)) : 0;
            echo html_writer::div(
                get_string('editorloading', 'mod_vimipad'),
                'vimipad-editor-placeholder',
                [
                    'id' => 'vimipad-editor-root',
                    'data-instanceid' => $this->instance->id,
                    'data-cmid' => $this->cm->id,
                    'data-groupid' => $this->activegroupid,
                    'data-view' => $this->tab,
                    'data-readonly' => $this->readonly ? 1 : 0,
                    'data-importgroups' => $importgroups,
                    'data-targetuserid' => $this->targetuserid,
                    'data-arrangeiterations' => (int) (get_config('mod_vimipad', 'arrangeiterations') ?: 500),
                    'data-arrangeshrink' => get_config('mod_vimipad', 'arrangeshrink') === '0' ? 0 : 1,
                ]
            );
        } else {
            echo html_writer::tag('p', get_string('noaccess', 'mod_vimipad'), ['class' => 'text-muted']);
        }
    }

    /**
     * The menu of the groups whose maps may be opened, if there is a choice.
     */
    private function render_group_selector(): void {
        global $OUTPUT;

        if (count($this->groupchoices) < 2) {
            return;
        }
        $groupselect = new \single_select(
            new moodle_url('/mod/vimipad/view.php', ['id' => $this->cm->id, 'tab' => $this->tab]),
            'group',
            array_map(
                fn(stdClass $group): string => format_string($group->name, true, ['context' => $this->context]),
                $this->groupchoices
            ),
            (string) $this->activegroupid,
            null,
            'vimipadgroupselect'
        );
        $groupselect->label = get_string(
            groups_get_activity_groupmode($this->cm) == VISIBLEGROUPS ? 'groupsvisible' : 'groupsseparate'
        );
        echo html_writer::div($OUTPUT->render($groupselect), 'groupselector');
    }

    /**
     * The menu of the learners whose maps a teacher may look at.
     */
    private function render_user_selector(): void {
        global $OUTPUT, $USER;

        if (!$this->showuserselector) {
            return;
        }
        $enrolled = access::reachable_learners($this->context, (int) $USER->id);
        $options = [];
        $selfurl = new moodle_url('/mod/vimipad/view.php', ['id' => $this->cm->id, 'tab' => $this->tab]);
        $options[$selfurl->out(false)] = get_string('yourmap', 'mod_vimipad');
        foreach ($enrolled as $enrolleduser) {
            $userurl = new moodle_url('/mod/vimipad/view.php', [
                'id' => $this->cm->id, 'tab' => $this->tab, 'targettype' => 'user', 'targetid' => $enrolleduser->id,
            ]);
            $options[$userurl->out(false)] = fullname($enrolleduser);
        }
        $selected = $this->targetuserid
            ? (new moodle_url('/mod/vimipad/view.php', [
                'id' => $this->cm->id, 'tab' => $this->tab, 'targettype' => 'user', 'targetid' => $this->targetuserid,
            ]))->out(false)
            : $selfurl->out(false);
        $userselect = new \url_select($options, $selected, null, 'vimipaduserselect');
        $userselect->set_label(get_string('viewmap', 'mod_vimipad'));
        echo $OUTPUT->render($userselect);
    }

    /**
     * One submission with everything that belongs to grading it.
     */
    private function render_submission(): void {
        global $OUTPUT, $PAGE;

        echo $OUTPUT->heading(get_string('gradetitle', 'mod_vimipad'), 3);
        grading_panel::render(
            $this->cm,
            $this->context,
            $this->instance,
            $this->gradesnapshot,
            $this->gradeworkspace
        );

        // Let the grader replay how the submitted map developed, up to the
        // revision the snapshot was taken at.
        if ((int) $this->gradesnapshot->revision > 0) {
            echo html_writer::start_div('vimipad-revision-buttons mt-3');
            echo html_writer::tag('button', get_string('revision:playtitle', 'mod_vimipad'), [
                'type' => 'button',
                'class' => 'btn btn-sm btn-outline-secondary vimipad-playstate',
                'data-vimipad-play-revision' => (int) $this->gradesnapshot->revision,
                'data-workspaceid' => (int) $this->gradeworkspace->id,
            ]);
            echo html_writer::end_div();
            echo html_writer::div('', '', [
                'id' => 'vimipad-revision-viewer',
                'class' => 'vimipad-revision-viewer-host mt-3',
            ]);
            $PAGE->requires->js_call_amd('mod_vimipad/revision', 'init', [$this->cm->id]);
        }
    }

    /**
     * The list of submissions.
     */
    private function render_submissions(): void {
        global $DB, $OUTPUT, $USER;

        echo $OUTPUT->heading(get_string('submissions', 'mod_vimipad'), 3);
        echo html_writer::div(html_writer::link(
            new moodle_url('/mod/vimipad/report.php', ['cmid' => $this->cm->id]),
            get_string('report:link', 'mod_vimipad'),
            ['class' => 'btn btn-secondary']
        ), 'mb-3');

        if (!empty($this->instance->peerreviewmode)) {
            // POST form (not a GET link): allocation is state-changing.
            $allocateform = html_writer::start_tag('form', [
                'method' => 'post',
                'action' => new moodle_url('/mod/vimipad/view.php'),
                'class' => 'vimipad-allocate-form',
            ]);
            $allocateform .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'id', 'value' => $this->cm->id]);
            $allocateform .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'tab', 'value' => 'grade']);
            $allocateform .= html_writer::empty_tag(
                'input',
                ['type' => 'hidden', 'name' => 'allocatereviews', 'value' => 1]
            );
            $allocateform .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
            $allocateform .= html_writer::tag('button', get_string('peerreviewallocate', 'mod_vimipad'), [
                'type' => 'submit', 'class' => 'btn btn-outline-secondary',
            ]);
            $allocateform .= html_writer::end_tag('form');
            echo html_writer::div($allocateform, 'mb-3');
        }

        // The submission overview is paginated: a large cohort would otherwise
        // load every submission row and decode every frozen snapshot JSON on a
        // single page request. Ordering includes s.id so pages stay stable when
        // several submissions share a timestamp.
        $subsperpage = 50;
        $subspage = optional_param('subspage', 0, PARAM_INT);
        [$scope, $params] = access::submission_scope($this->context, (int) $USER->id);
        $params['vid'] = $this->instance->id;
        $countsql = "SELECT COUNT(1)
                       FROM {vimipad_snapshot} s
                       JOIN {vimipad_workspace} ws ON ws.id = s.workspaceid
                      WHERE ws.vimipadid = :vid AND s.id = ws.submittedsnapshotid AND $scope";
        $substotal = (int) $DB->count_records_sql($countsql, $params);
        if ($subspage < 0 || $subspage * $subsperpage >= max(1, $substotal)) {
            $subspage = 0;
        }
        $sql = "SELECT s.id AS snapshotid, s.status, s.timecreated, ws.id AS workspaceid, ws.userid, ws.groupid
                  FROM {vimipad_snapshot} s
                  JOIN {vimipad_workspace} ws ON ws.id = s.workspaceid
                 WHERE ws.vimipadid = :vid AND s.id = ws.submittedsnapshotid AND $scope
              ORDER BY s.timecreated DESC, s.id DESC";
        $submissions = $DB->get_records_sql(
            $sql,
            $params,
            $subspage * $subsperpage,
            $subsperpage
        );

        if (empty($submissions)) {
            echo html_writer::tag('p', get_string('nosubmissions', 'mod_vimipad'), ['class' => 'text-muted']);
            return;
        }

        $sizes = $this->submission_sizes(array_map(static fn(stdClass $sub): int => (int) $sub->snapshotid, $submissions));
        $table = new html_table();
        $table->head = [
            get_string('participant', 'mod_vimipad'),
            get_string('gradetab:size', 'mod_vimipad'),
            get_string('status', 'mod_vimipad'),
            get_string('actions', 'mod_vimipad'),
        ];
        $userids = [];
        foreach ($submissions as $sub) {
            if (!empty($sub->userid)) {
                $userids[(int) $sub->userid] = true;
            }
        }
        $users = empty($userids) ? [] : $DB->get_records_list('user', 'id', array_keys($userids));
        // Pre-load group names once, instead of a groups_get_group_name()
        // (an uncached DB read) per submission row.
        $groupids = [];
        foreach ($submissions as $sub) {
            if (empty($sub->userid) && !empty($sub->groupid)) {
                $groupids[(int) $sub->groupid] = true;
            }
        }
        $groupnames = empty($groupids)
            ? []
            : $DB->get_records_list('groups', 'id', array_keys($groupids), '', 'id, name');
        $orphans = array_filter($submissions, static fn(stdClass $sub): bool =>
            empty($sub->userid) && !empty($sub->groupid) && !isset($groupnames[$sub->groupid]));
        $formermembers = $this->former_members(array_map(static fn(stdClass $sub): int => (int) $sub->snapshotid, $orphans));
        foreach ($submissions as $sub) {
            if (!empty($sub->userid)) {
                $who = isset($users[$sub->userid]) ? fullname($users[$sub->userid]) : '';
            } else if (!empty($sub->groupid)) {
                $who = isset($groupnames[$sub->groupid])
                    ? $groupnames[$sub->groupid]->name
                    : trim(get_string('groupdeleted', 'mod_vimipad') . ': ' . $formermembers[(int) $sub->snapshotid], ': ');
            } else {
                $who = get_string('mode_course', 'mod_vimipad');
            }
            $gradeurl = grading_panel::detail_url($this->cm, (int) $sub->snapshotid);
            $table->data[] = [
                s($who),
                $sizes[(int) $sub->snapshotid],
                s(snapshot_phase::label((int) $sub->status)),
                html_writer::link(
                    $gradeurl,
                    get_string('viewandgrade', 'mod_vimipad'),
                    ['class' => 'btn btn-sm btn-primary']
                ),
            ];
        }
        echo html_writer::table($table);
        if ($substotal > $subsperpage) {
            $pagingurl = new moodle_url('/mod/vimipad/view.php', $this->baseparams + ['tab' => 'grade']);
            echo $OUTPUT->paging_bar($substotal, $subspage, $subsperpage, $pagingurl, 'subspage');
        }
    }

    /**
     * Who the submissions of groups that are gone were handed in for.
     *
     * @param int[] $snapshotids The submissions.
     * @return string[] The names by submission, separated by commas.
     */
    private function former_members(array $snapshotids): array {
        global $DB;

        $cohorts = [];
        foreach ($DB->get_records_list('vimipad_snapshot', 'id', $snapshotids, '', 'id, cohortjson') as $row) {
            $cohorts[(int) $row->id] = submission_cohort::members($row->cohortjson) ?? [];
        }
        $users = $DB->get_records_list('user', 'id', array_unique(array_merge(...array_values($cohorts))));
        return array_map(
            static fn(array $ids): string => implode(', ', array_map('fullname', array_intersect_key($users, array_flip($ids)))),
            $cohorts
        );
    }

    /**
     * How many concepts and relations submissions have.
     *
     * They are counted in what was handed in, not in the map as it is now: that can change
     * after a submission was opened again.
     *
     * @param int[] $snapshotids The submissions.
     * @return string[] The sizes by submission.
     */
    private function submission_sizes(array $snapshotids): array {
        global $DB;

        $sizes = [];
        foreach ($DB->get_records_list('vimipad_snapshot', 'id', $snapshotids, '', 'id, snapshotjson') as $row) {
            $map = json_decode((string) $row->snapshotjson, true);
            $count = static fn(string $part): int => is_array($map[$part] ?? null) ? count($map[$part]) : 0;
            $sizes[(int) $row->id] = $count('nodes') . ' / ' . $count('relations');
        }
        return $sizes;
    }

    /**
     * What the teacher has said about one's own map.
     */
    private function render_feedback(): void {
        global $OUTPUT, $PAGE, $USER;

        echo $OUTPUT->heading(get_string('tab:feedback', 'mod_vimipad'), 3);
        echo feedback_panel::render($this->context, $this->instance, (int) $USER->id);
        if (feedback_panel::needs_viewer($this->instance, (int) $USER->id)) {
            $PAGE->requires->js_call_amd('mod_vimipad/revision', 'init', [$this->cm->id]);
        }
    }

    /**
     * The journal tab: handing in, and what was written along the way.
     */
    private function render_journal_tab(): void {
        global $USER;

        $wsservice = new workspace_service();

        // Resolve the workspace to display (own, or the inspected foreign one).
        if ($this->readonly && $this->targetuserid) {
            $ws = $wsservice->find_for_user($this->instance, $this->targetuserid);
        } else if (($this->readonly || $this->isforeigngroup) && $this->isgroup && $this->activegroupid) {
            $ws = $wsservice->find_for_group($this->instance, $this->activegroupid);
        } else if ($this->may_hand_in()) {
            $ws = $this->own_workspace();
        } else {
            // Whoever only reads leaves no empty map behind.
            $ws = $wsservice->find_existing_for_user(
                $this->instance,
                $this->context,
                (int) $USER->id,
                $this->activegroupid ?: null
            );
        }

        if ($this->may_hand_in()) {
            $this->render_handing_in($ws);
        }
        $this->render_journal($ws);
    }

    /**
     * The part of the journal tab for handing in.
     *
     * @param stdClass $ws The map.
     */
    private function render_handing_in(stdClass $ws): void {
        global $OUTPUT;

        echo $OUTPUT->heading(get_string('submission', 'mod_vimipad'), 4);
        if ((int) $ws->locked === 1) {
            echo html_writer::div(get_string('editor:submitted', 'mod_vimipad'), 'alert alert-success');
        } else if ($this->isgroup && (int) $this->instance->requireallteamsubmit === 1 && !empty($ws->groupid)) {
            $this->render_consensus($ws);
        } else {
            echo $this->journal_form('dosubmit', '1', get_string('editor:submit', 'mod_vimipad'), 'btn btn-primary', 'mb-4');
        }
    }

    /**
     * A form of the journal tab with one button.
     *
     * @param string $name The field that says what to do.
     * @param string $value Its value.
     * @param string $label The text on the button.
     * @param string $class The classes of the button.
     * @param string $formclass The classes of the form.
     * @param bool $agree Whether there is a box to tick first.
     * @param string $statetoken What the person sees, if the step is bound to it.
     * @return string HTML.
     */
    private function journal_form(
        string $name,
        string $value,
        string $label,
        string $class,
        string $formclass = 'd-inline',
        bool $agree = false,
        string $statetoken = ''
    ): string {
        $fields = html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()])
            . html_writer::empty_tag('input', ['type' => 'hidden', 'name' => $name, 'value' => $value]);
        if ($statetoken !== '') {
            $fields .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'statetoken', 'value' => $statetoken]);
        }
        if ($agree) {
            $fields .= html_writer::tag('label', html_writer::empty_tag('input', [
                'type' => 'checkbox', 'name' => 'agree', 'value' => 1, 'required' => 'required',
            ]) . ' ' . get_string('consensus:agree', 'mod_vimipad'), ['class' => 'd-block mb-2']);
        }
        $fields .= html_writer::empty_tag('input', ['type' => 'submit', 'value' => $label, 'class' => $class]);
        return html_writer::tag('form', $fields, [
            'method' => 'post', 'action' => $this->journal_url()->out(false), 'class' => $formclass,
        ]);
    }

    /**
     * The map that a group is about to agree to, drawn and in words.
     *
     * @param array $map The map that belongs to the state token in the forms below it.
     */
    private function render_shown_map(array $map): void {
        global $PAGE;

        echo html_writer::tag('h5', get_string('consensus:shownmap', 'mod_vimipad'));
        echo html_writer::tag('p', get_string('consensus:shownhint', 'mod_vimipad'), ['class' => 'text-muted']);
        echo html_writer::div('', 'vimipad-shown-map mb-2', [
            'data-vimipad-shownmap' => json_encode($map, JSON_THROW_ON_ERROR),
            'data-formconfig' => json_encode(profiles::form_config($map['profile']), JSON_THROW_ON_ERROR),
        ]);
        echo html_writer::tag(
            'details',
            html_writer::tag('summary', get_string('consensus:showninwords', 'mod_vimipad')) . map_outline::render($map),
            ['class' => 'vimipad-shown-outline mb-3']
        );
        $PAGE->requires->js_call_amd('mod_vimipad/revision', 'show');
    }

    /**
     * Handing in together: the way there and who has agreed.
     *
     * @param stdClass $ws The map of the group.
     */
    private function render_consensus(stdClass $ws): void {
        global $DB, $OUTPUT, $USER;

        $status = (new consensus_service())->get_status($this->instance, $ws, $this->context);
        $this->render_shown_map($status['map']);
        if ((int) $status['state'] === consensus_service::STATE_OPEN) {
            echo html_writer::tag('p', get_string('consensus:openhint', 'mod_vimipad'), ['class' => 'text-muted']);
            echo $this->journal_form(
                name: 'consensus',
                value: 'start',
                label: get_string('consensus:start', 'mod_vimipad'),
                class: 'btn btn-primary',
                statetoken: $status['statetoken']
            );
            return;
        }
        echo html_writer::tag('p', get_string('consensus:changehint', 'mod_vimipad'), ['class' => 'text-muted']);

        // Voting: member overview with confirmation status.
        $memberids = array_map(static fn($member) => (int) $member['userid'], $status['members']);
        $memberusers = empty($memberids) ? [] : $DB->get_records_list('user', 'id', $memberids);
        $confirmedcount = 0;
        $iconfirmed = false;
        echo html_writer::start_tag('ul', ['class' => 'vimipad-consensus-members list-unstyled mb-3']);
        foreach ($status['members'] as $member) {
            $memberuser = $memberusers[$member['userid']] ?? null;
            if ($member['confirmed']) {
                $confirmedcount++;
                if ((int) $member['userid'] === (int) $USER->id) {
                    $iconfirmed = true;
                }
            }
            echo html_writer::start_tag('li', ['class' => 'vimipad-consensus-member']);
            if ($memberuser) {
                echo $OUTPUT->user_picture($memberuser, ['size' => 28, 'link' => true, 'includefullname' => true]);
                echo ' ' . html_writer::link(
                    new moodle_url('/message/index.php', ['id' => $memberuser->id]),
                    get_string('journal:message', 'mod_vimipad'),
                    ['class' => 'small']
                );
            }
            $badgetext = $member['confirmed']
                ? get_string('consensus:confirmed', 'mod_vimipad')
                : get_string('consensus:pending', 'mod_vimipad');
            $badgeclass = $member['confirmed'] ? 'badge bg-success text-white' : 'badge bg-secondary text-dark';
            echo ' ' . html_writer::tag('span', $badgetext, ['class' => $badgeclass]);
            echo html_writer::end_tag('li');
        }
        echo html_writer::end_tag('ul');

        if ($iconfirmed) {
            echo html_writer::div(get_string('consensus:youconfirmed', 'mod_vimipad'), 'alert alert-info');
        } else {
            $islast = (count($status['members']) - $confirmedcount) === 1;
            $label = $islast
                ? get_string('consensus:submitfinal', 'mod_vimipad')
                : get_string('consensus:confirm', 'mod_vimipad');
            echo $this->journal_form(
                'consensus',
                'confirm',
                $label,
                'btn btn-primary',
                'd-inline',
                true,
                $status['statetoken']
            );
        }
        echo ' ' . $this->journal_form(
            name: 'consensus',
            value: 'cancel',
            label: get_string('consensus:cancel', 'mod_vimipad'),
            class: 'btn btn-outline-danger',
            statetoken: $status['statetoken']
        );
    }

    /**
     * What was written along the way, the newest first.
     *
     * @param stdClass|null $ws The map, or null if nobody has begun.
     */
    private function render_journal(?stdClass $ws): void {
        global $DB, $OUTPUT, $PAGE, $USER;

        echo $OUTPUT->heading(get_string('tab:journal', 'mod_vimipad'), 4);
        // Being allowed to look at a group's map, or to help with it, does not open
        // what its members wrote about their work. That is for graders.
        if ($this->isforeigngroup && !$this->cangrade) {
            echo html_writer::tag('p', get_string('journal:foreigngroup', 'mod_vimipad'), ['class' => 'text-muted']);
            return;
        }
        $journalservice = new journal_service();
        $foreignjournal = $this->readonly || $this->isforeigngroup;
        // Journal history is paginated: it grows without bound over a course, so
        // a long-running workspace must not load every entry into one page.
        $journalperpage = 50;
        $journalpage = optional_param('journalpage', 0, PARAM_INT);
        $journaltotal = 0;
        if ($ws !== null) {
            $journaltotal = $foreignjournal
                ? $journalservice->count_teacher_visible((int) $ws->id)
                : $journalservice->count_entries_for_user((int) $ws->id, (int) $USER->id);
        }
        if ($journalpage < 0 || $journalpage * $journalperpage >= max(1, $journaltotal)) {
            $journalpage = 0;
        }
        $journalfrom = $journalpage * $journalperpage;
        $entries = ($ws === null) ? [] : ($foreignjournal
            ? $journalservice->get_teacher_visible((int) $ws->id, $journalfrom, $journalperpage)
            : $journalservice->get_entries_for_user(
                (int) $ws->id,
                (int) $USER->id,
                $journalfrom,
                $journalperpage
            ));

        if (empty($entries)) {
            echo html_writer::tag('p', get_string('journal:none', 'mod_vimipad'), ['class' => 'text-muted']);
            return;
        }

        $authorids = [];
        foreach ($entries as $entry) {
            $authorids[(int) $entry->userid] = true;
        }
        $authors = $DB->get_records_list('user', 'id', array_keys($authorids));
        $buckets = journal_buckets::bucketise($entries, time());
        $hasrevisionbuttons = false;

        foreach ($buckets as $bucketkey => $group) {
            echo html_writer::start_tag('details', ['class' => 'vimipad-journal-bucket', 'open' => 'open']);
            echo html_writer::tag(
                'summary',
                get_string('journal:bucket:' . $bucketkey, 'mod_vimipad') . ' (' . count($group) . ')'
            );
            foreach ($group as $entry) {
                $this->render_journal_entry($entry, $authors[$entry->userid] ?? null, (int) $ws->id);
                $hasrevisionbuttons = $hasrevisionbuttons || !empty($entry->revisionref);
            }
            echo html_writer::end_tag('details');
        }

        if ($journaltotal > $journalperpage) {
            $journalpagingurl = new moodle_url('/mod/vimipad/view.php', $this->baseparams + ['tab' => 'journal']);
            echo $OUTPUT->paging_bar(
                $journaltotal,
                $journalpage,
                $journalperpage,
                $journalpagingurl,
                'journalpage'
            );
        }

        if ($hasrevisionbuttons) {
            echo html_writer::div('', '', ['id' => 'vimipad-revision-viewer', 'class' => 'vimipad-revision-viewer-host mt-3']);
            $PAGE->requires->js_call_amd('mod_vimipad/revision', 'init', [$this->cm->id]);
        }
    }

    /**
     * One entry of a journal.
     *
     * @param stdClass $entry The entry.
     * @param stdClass|null $author Who wrote it, if the account is still there.
     * @param int $workspaceid The map it belongs to.
     */
    private function render_journal_entry(stdClass $entry, ?stdClass $author, int $workspaceid): void {
        global $OUTPUT;

        echo html_writer::start_tag('div', ['class' => 'vimipad-journal-entry']);
        if ($author) {
            echo $OUTPUT->user_picture($author, ['size' => 35, 'link' => true, 'includefullname' => true]);
            echo ' ' . html_writer::link(
                new moodle_url('/message/index.php', ['id' => $author->id]),
                get_string('journal:message', 'mod_vimipad'),
                ['class' => 'small']
            );
        }
        echo html_writer::tag('span', ' · ' . userdate($entry->timecreated), ['class' => 'text-muted small']);
        if (!empty($entry->revisionref)) {
            echo html_writer::tag(
                'span',
                ' · ' . get_string('journal:atrevision', 'mod_vimipad', (int) $entry->revisionref),
                ['class' => 'text-muted small']
            );
        }
        echo html_writer::div(format_text($entry->entrytext, FORMAT_PLAIN), 'vimipad-journal-text');
        if (!empty($entry->revisionref)) {
            echo html_writer::start_div('vimipad-revision-buttons');
            echo html_writer::tag('button', get_string('journal:showstate', 'mod_vimipad'), [
                'type' => 'button',
                'class' => 'btn btn-sm btn-outline-secondary vimipad-showstate',
                'data-vimipad-revision' => (int) $entry->revisionref,
                'data-workspaceid' => $workspaceid,
            ]);
            echo html_writer::tag('button', get_string('revision:playtitle', 'mod_vimipad'), [
                'type' => 'button',
                'class' => 'btn btn-sm btn-outline-secondary vimipad-playstate',
                'data-vimipad-play-revision' => (int) $entry->revisionref,
                'data-workspaceid' => $workspaceid,
            ]);
            echo html_writer::end_div();
        }
        echo html_writer::end_tag('div');
    }
}
