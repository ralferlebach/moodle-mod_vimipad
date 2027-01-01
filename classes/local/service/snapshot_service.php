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

namespace mod_vimipad\local\service;

use mod_vimipad\local\access;
use mod_vimipad\local\clock;
use mod_vimipad\local\snapshot_phase;
use stdClass;

/**
 * Creates and reads immutable snapshots.
 *
 * A snapshot freezes the full normalized state of a workspace (nodes,
 * relations, containers, memberships, layout, profile, revision, metadata) as
 * JSON. It is the stable object that grading, annotations and AI feedback refer
 * to; later edits to the workspace never change a taken snapshot. Internal
 * (\mod_vimipad\local).
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class snapshot_service {
    /** @var int Draft, not yet submitted. */
    public const STATUS_DRAFT = 0;

    /**
     * @var int Reopened for revision after a submission.
     *
     * Deliberately sorts below DRAFT: every "status >= STATUS_SUBMITTED"
     * consumer (completion, listings) then naturally stops counting a reopened
     * snapshot as submitted without needing an extra exclusion.
     */
    public const STATUS_REOPENED = -1;

    /** @var int Submitted by the learner. */
    public const STATUS_SUBMITTED = 1;

    /** @var int Being reviewed by a teacher. */
    public const STATUS_INREVIEW = 2;

    /** @var int Graded. */
    public const STATUS_GRADED = 3;

    /** @var int Returned to the learner. */
    public const STATUS_RETURNED = 4;

    /**
     * Build the normalized snapshot array for a workspace at its current state.
     *
     * The elements stand in the order in which they were made. That is what the editor
     * draws by, what the pages of a big map and the replay of the history keep to, and
     * what a backup preserves. Without it every database has an order of its own.
     *
     * @param stdClass $workspace The workspace record.
     * @param string $profile The active diagram profile.
     * @return array The normalized snapshot structure.
     */
    public function build_normalized(stdClass $workspace, string $profile): array {
        global $DB;

        $wsid = (int) $workspace->id;

        $conditions = ['workspaceid' => $wsid, 'deleted' => 0];
        $nodes = $DB->get_records('vimipad_node', $conditions, 'id ASC');
        $relations = $DB->get_records('vimipad_relation', $conditions, 'id ASC');
        $containers = $DB->get_records('vimipad_container', $conditions, 'id ASC');
        $layout = $DB->get_record('vimipad_layout', ['workspaceid' => $wsid, 'profile' => $profile]);

        $mapfields = static function (array $records, array $fields): array {
            $out = [];
            foreach ($records as $record) {
                $item = [];
                foreach ($fields as $field) {
                    $item[$field] = $record->$field ?? null;
                }
                $out[] = $item;
            }
            return $out;
        };

        $nodedata = $mapfields($nodes, ['stableid', 'type', 'label', 'content', 'contentformat', 'metadatajson']);
        // A relation whose end is gone cannot be drawn, and the reconstruction of
        // a past revision leaves it out as well.
        $live = array_fill_keys(array_column($nodedata, 'stableid'), true);
        $relationdata = array_values(array_filter(
            $mapfields($relations, ['stableid', 'sourceid', 'targetid', 'type', 'label', 'direction', 'metadatajson']),
            static fn(array $relation): bool => isset($live[$relation['sourceid']], $live[$relation['targetid']])
        ));
        $containerdata = $mapfields($containers, ['stableid', 'type', 'label', 'geometryjson', 'metadatajson']);
        $layoutdata = $layout && $layout->layoutjson !== null ? json_decode($layout->layoutjson, true) : null;

        // Membership truth is spatial: derive it from container geometry and the
        // profile layout, mirroring the editor's centre-in-box rule, so the
        // snapshot freezes exactly what the canvas shows. The vimipad_membership
        // table (import/operation compatibility store) is not consulted here.
        $memberships = \mod_vimipad\local\membership_resolver::derive(
            $containerdata,
            $nodedata,
            is_array($layoutdata) ? $layoutdata : null
        );

        return [
            'profile' => $profile,
            'revision' => (int) $workspace->currentrevision,
            'nodes' => $nodedata,
            // The database returns every column as a string. Direction is cast
            // back to an integer so the snapshot carries the same types as the
            // live workspace: the editor draws an arrowhead only for direction
            // === 1 or 2, and a reader comparing strictly would drop every arrow.
            'relations' => array_map(static function (array $relation): array {
                $relation['direction'] = (int) ($relation['direction'] ?? 0);
                return $relation;
            }, $relationdata),
            'containers' => $containerdata,
            'memberships' => $memberships,
            'layout' => is_array($layoutdata) ? $layoutdata : null,
            'metadata' => [
                'takenat' => clock::now(),
            ],
        ];
    }

    /**
     * Submit a workspace as a snapshot, honouring the cut-off date and, in group
     * mode with consensus enabled, requiring every member to submit first.
     *
     * @param stdClass $instance The activity instance.
     * @param stdClass $workspace The workspace being submitted.
     * @param \context $context The module context.
     * @param int $userid The acting user id.
     * @param string $statetoken What the member of a group that agrees has seen, see
     *     consensus_service::state_token(). Not used otherwise.
     * @return array{snapshot: ?stdClass, pending: int, news: string} The snapshot (null while
     *     consensus is pending), the number of members still to submit, and what the group should
     *     hear of, see consensus_notifier::notify(), or ''.
     * @throws \moodle_exception If submission is closed or already submitted.
     */
    public function create_submission(
        stdClass $instance,
        stdClass $workspace,
        \context $context,
        int $userid,
        string $statetoken = ''
    ): array {
        global $DB;

        $together = consensus_service::applies($instance) && !empty($workspace->groupid);
        if ($together) {
            // To submit is to agree, so the same rules hold as for the vote.
            $result = (new consensus_service())->submit($instance, $workspace, $context, $userid, $statetoken);
            return [
                'snapshot' => $result['snapshotid'] === 0
                    ? null
                    : $DB->get_record('vimipad_snapshot', ['id' => $result['snapshotid']], '*', MUST_EXIST),
                'pending' => $result['pending'],
                'news' => $result['news'],
            ];
        }

        [$lock, $fresh, $instance] = $this->begin_submission($instance, $workspace);

        try {
            if (consensus_service::applies($instance)) {
                // Agreeing has become necessary while this one was waiting.
                throw new \moodle_exception('error:consensuschanged', 'mod_vimipad');
            }
            access::recheck_edit((int) $fresh->id, $userid);

            return ['snapshot' => $this->finalize($instance, $fresh, $userid), 'pending' => 0, 'news' => ''];
        } finally {
            $lock->release();
        }
    }

    /**
     * Enforce the cut-off, acquire the per-workspace submit lock and re-read.
     *
     * Shared by direct submission and the group-consensus flow so both serialize
     * on the same lock and see a consistent, not-yet-locked workspace. The caller
     * owns the returned lock and must release it.
     *
     * @param stdClass $instance The activity instance.
     * @param stdClass $workspace The workspace.
     * @return array [\core\lock\lock $lock, stdClass $fresh, stdClass $instance] The lock, and the map and
     *     the activity as they are under it.
     * @throws \moodle_exception On a passed cut-off, lock contention, an already-submitted map or an unmet constraint.
     */
    public function begin_submission(stdClass $instance, stdClass $workspace): array {
        global $DB;

        self::require_open($instance, $workspace);

        // The shared write lock, not one for submissions only: two submissions at once
        // make one snapshot, and it is built from a consistent state, because operations,
        // layouts and imports take turns with it.
        $lock = \mod_vimipad\local\lock\workspace_writelock::acquire((int) $workspace->id);

        try {
            // Everything again under the lock: this one may have been waiting for it while
            // somebody submitted, the settings changed or the time ran out.
            $instance = $DB->get_record('vimipad', ['id' => (int) $instance->id], '*', MUST_EXIST);
            $fresh = $DB->get_record('vimipad_workspace', ['id' => (int) $workspace->id], '*', MUST_EXIST);
            self::require_open($instance, $fresh);
            if ((int) $fresh->locked === 1) {
                throw new \moodle_exception('error:alreadysubmitted', 'mod_vimipad');
            }
            $this->require_constraints($instance, $fresh);
        } catch (\Throwable $e) {
            $lock->release();
            throw $e;
        }

        return [$lock, $fresh, $instance];
    }

    /**
     * Ensure that maps like this one can be handed in now.
     *
     * @param stdClass $instance The activity instance.
     * @param stdClass $workspace The workspace.
     * @return void
     * @throws \moodle_exception After the cut-off date, or if the map is of another kind than the activity uses.
     */
    private static function require_open(stdClass $instance, stdClass $workspace): void {
        if ((int) $instance->cutoffdate > 0 && clock::now() > (int) $instance->cutoffdate) {
            throw new \moodle_exception('error:submissionclosed', 'mod_vimipad');
        }
        if (!access::is_current($instance, $workspace)) {
            throw new \moodle_exception('error:workspacearchived', 'mod_vimipad');
        }
    }

    /**
     * Hard submission gate: the map being frozen must satisfy the activity's
     * constraints. Evaluated under the write lock on a consistent read; a no-op
     * when no constraints are configured. It stands in the step that every way to
     * submit goes through, so that the vote of a group is no way around it.
     *
     * @param stdClass $instance The activity instance.
     * @param stdClass $fresh The workspace, read under the lock.
     * @return void
     * @throws \moodle_exception If a constraint is not met.
     */
    private function require_constraints(stdClass $instance, stdClass $fresh): void {
        $config = \mod_vimipad\local\policy\constraint_config::from_instance($instance);
        if ($config->is_empty()) {
            return;
        }
        $report = \mod_vimipad\local\policy\constraint_policy::evaluate(
            $this->build_normalized($fresh, $instance->defaultprofile),
            $config
        );
        if (!$report->is_satisfied()) {
            throw new \moodle_exception('error:constraintsnotmet', 'mod_vimipad', '', $report->summary());
        }
    }

    /**
     * Create the snapshot, lock the workspace and consume any pending consensus.
     *
     * This is the terminal step shared by direct submission and the completed
     * group-consensus flow. Callers are responsible for the per-workspace lock
     * and any cut-off / already-submitted guards.
     *
     * @param stdClass $instance The activity instance.
     * @param stdClass $fresh The freshly re-read workspace record.
     * @param int $userid The submitting user id.
     * @return stdClass The created snapshot record.
     */
    public function finalize(stdClass $instance, stdClass $fresh, int $userid): stdClass {
        global $DB;

        $normalized = $this->build_normalized($fresh, $instance->defaultprofile);

        // Freeze the grade-recipient cohort at submission time: group and
        // course membership can change between submission and grading, and the
        // grade belongs to those who submitted the work.
        $cm = get_coursemodule_from_instance('vimipad', (int) $instance->id, 0, false, MUST_EXIST);
        $cohort = (new grading_service())->resolve_recipients($fresh, \context_module::instance($cm->id));

        $transaction = $DB->start_delegated_transaction();

        $snapshot = (object) [
            'workspaceid' => (int) $fresh->id,
            'revision' => (int) $fresh->currentrevision,
            'layouthistid' => layout_history::newest_id((int) $fresh->id, $instance->defaultprofile),
            'snapshotjson' => json_encode($normalized),
            'submittedby' => $userid,
            'status' => self::STATUS_SUBMITTED,
            'cohortjson' => json_encode(array_values($cohort)),
            'timecreated' => clock::now(),
        ];
        $snapshot->id = $DB->insert_record('vimipad_snapshot', $snapshot);

        $DB->update_record('vimipad_workspace', (object) [
            'id' => (int) $fresh->id,
            'submittedsnapshotid' => $snapshot->id,
            'locked' => 1,
            'timemodified' => clock::now(),
        ]);

        // The consensus is consumed once the snapshot exists.
        $DB->delete_records('vimipad_submissionintent', ['workspaceid' => (int) $fresh->id]);

        $transaction->allow_commit();

        // One submission counts for everybody who shares the map.
        \mod_vimipad\local\completion_updater::refresh((int) $instance->id, [...$cohort, $userid]);

        return $snapshot;
    }

    /**
     * The user ids that must all submit before a group map is submitted:
     * the group's active members who may submit. A suspended member cannot, and
     * would otherwise keep the others waiting for good.
     *
     * @param stdClass $workspace The group workspace.
     * @param \context $context The module context.
     * @return int[] The required user ids.
     */
    public function consensus_required_userids(stdClass $workspace, \context $context): array {
        $members = groups_get_members((int) $workspace->groupid, 'u.id');
        $required = [];
        foreach ($members as $member) {
            if (is_enrolled($context, $member->id, 'mod/vimipad:submit', true)) {
                $required[] = (int) $member->id;
            }
        }
        return $required;
    }

    /**
     * Load a snapshot record.
     *
     * @param int $snapshotid The snapshot id.
     * @return stdClass The snapshot record.
     */
    public function get(int $snapshotid): stdClass {
        global $DB;
        return $DB->get_record('vimipad_snapshot', ['id' => $snapshotid], '*', MUST_EXIST);
    }

    /**
     * Set the status of a snapshot.
     *
     * @param int $snapshotid The snapshot id.
     * @param int $status One of the STATUS_* constants.
     * @return void
     */
    public function set_status(int $snapshotid, int $status): void {
        global $DB;
        $DB->set_field('vimipad_snapshot', 'status', $status, ['id' => $snapshotid]);
    }

    /**
     * Move a snapshot to a new phase, rejecting illegal transitions.
     *
     * Unlike {@see self::set_status()}, which writes any value, this consults the
     * {@see snapshot_phase} state machine and throws when the move is not legal
     * from the snapshot's current phase. Moving to the current phase is an
     * idempotent no-op.
     *
     * @param int $snapshotid The snapshot to move.
     * @param int $to The target status constant.
     * @throws \moodle_exception If the move is not allowed from the current phase.
     * @return void
     */
    public function transition(int $snapshotid, int $to): void {
        global $DB;
        $current = (int) $DB->get_field('vimipad_snapshot', 'status', ['id' => $snapshotid], MUST_EXIST);
        if ($current === $to) {
            // Already in the target phase: an idempotent no-op, so callers can
            // re-run an action (for example a regrade) without special-casing.
            return;
        }
        if (!snapshot_phase::can_transition($current, $to)) {
            throw new \moodle_exception(
                'error:illegalphasetransition',
                'mod_vimipad',
                '',
                snapshot_phase::label($current) . ' -> ' . snapshot_phase::label($to)
            );
        }
        $this->set_status($snapshotid, $to);
    }

    /**
     * Whether a submission time counts as late against the activity's (soft)
     * due date.
     *
     * The due date only marks lateness; it does not block submission — that is
     * the hard cut-off ({@see create_submission}, enforced at submission time).
     * A due date of 0 means "no due date", so nothing is ever late.
     *
     * @param stdClass $instance The activity instance (with a duedate field).
     * @param int $submittedtime The submission time (typically snapshot->timecreated).
     * @return bool True if the submission is late.
     */
    public static function is_late(stdClass $instance, int $submittedtime): bool {
        $duedate = (int) ($instance->duedate ?? 0);
        return $duedate > 0 && $submittedtime > $duedate;
    }
}
