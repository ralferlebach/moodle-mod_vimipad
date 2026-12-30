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
use html_writer;
use mod_vimipad\event\snapshot_submitted;
use mod_vimipad\local\access;
use mod_vimipad\local\activity_settings;
use mod_vimipad\local\consensus_notifier;
use mod_vimipad\local\output\feedback_panel;
use mod_vimipad\local\output\grading_panel;
use mod_vimipad\local\output\journal_panel;
use mod_vimipad\local\output\peer_review_panel;
use mod_vimipad\local\output\states_panel;
use mod_vimipad\local\output\submission_list;
use mod_vimipad\local\output\submission_panel;
use mod_vimipad\local\policy\request_policy;
use mod_vimipad\local\service\consensus_service;
use mod_vimipad\local\service\grading_service;
use mod_vimipad\local\service\peer_review_service;
use mod_vimipad\local\service\savepoint_service;
use mod_vimipad\local\service\snapshot_service;
use mod_vimipad\local\service\workspace_service;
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
        if ($this->may_keep_states() && request_policy::is_mutating_request()) {
            $this->handle_state();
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
     * Whether this person may keep a state of the open map. It takes no more than being allowed to work on it.
     */
    private function may_keep_states(): bool {
        return $this->tab === 'journal' && $this->canedit && !$this->readonly && !$this->isforeigngroup;
    }

    /**
     * Keep the state of the map that was on the page.
     */
    private function handle_state(): void {
        global $USER;

        $requestid = optional_param('keepstate', '', PARAM_ALPHANUM);
        if ($requestid === '' || strlen($requestid) > 32 || !confirm_sesskey()) {
            return;
        }
        try {
            (new savepoint_service())->keep($this->own_workspace(), $this->instance->defaultprofile, (int) $USER->id, [
                'revision' => required_param('revision', PARAM_INT),
                'layoutid' => required_param('layoutid', PARAM_INT),
            ], $requestid);
        } catch (\moodle_exception $e) {
            redirect($this->journal_url(), s($e->getMessage()), null, notification::NOTIFY_ERROR);
        }
        redirect($this->journal_url(), get_string('states:done', 'mod_vimipad'), null, notification::NOTIFY_SUCCESS);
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

        echo html_writer::div(states_panel::play_button(
            (int) $this->gradeworkspace->id,
            'start',
            's' . (int) $this->gradesnapshot->id,
            get_string('revision:playtitle', 'mod_vimipad')
        ), 'vimipad-revision-buttons mt-3');
        echo html_writer::div('', 'vimipad-revision-viewer-host mt-3', ['id' => 'vimipad-revision-viewer']);
        $PAGE->requires->js_call_amd('mod_vimipad/revision', 'init', [$this->cm->id]);

        // The figures about the people come only when somebody asks for them.
        echo html_writer::tag('h4', get_string('contributions:heading', 'mod_vimipad'), ['class' => 'mt-4']);
        echo html_writer::tag('button', get_string('contributions:show', 'mod_vimipad'), [
            'type' => 'button', 'class' => 'btn btn-sm btn-outline-secondary mb-2',
            'data-vimipad-contributions' => (int) $this->gradesnapshot->id, 'data-cmid' => $this->cm->id,
        ]);
        echo html_writer::div('', '', ['id' => 'vimipad-contributions', 'aria-live' => 'polite']);
        $PAGE->requires->js_call_amd('mod_vimipad/contributions', 'init');
    }

    /**
     * The list of submissions.
     */
    private function render_submissions(): void {
        $url = new moodle_url('/mod/vimipad/view.php', $this->baseparams + ['tab' => 'grade']);
        (new submission_list($this->cm, $this->context, $this->instance, $url))->render();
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
            (new submission_panel($this->instance, $this->context, $this->journal_url(), $this->isgroup))->render($ws);
        }
        // What a map looked like is for those who may look at the map.
        (new states_panel($this->instance, $this->context, $this->journal_url()))->render($ws, $this->may_keep_states());
        (new journal_panel(
            $this->journal_url(),
            $this->readonly,
            $this->isforeigngroup,
            $this->cangrade
        ))->render($ws);
    }
}
