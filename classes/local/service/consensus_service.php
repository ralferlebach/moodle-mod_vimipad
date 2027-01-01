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
use mod_vimipad\local\lock\workspace_writelock;
use stdClass;

/**
 * Group-consensus submission as an explicit state machine.
 *
 * The state is derived from existing data, so no extra schema is needed:
 *  - submitted: the workspace is locked;
 *  - voting:    at least one member has confirmed (a submit intent exists);
 *  - open:      no confirmations yet.
 *
 * Starting records the initiator's confirmation (open -> voting); confirming
 * records a member's confirmation and, once every submitting member has
 * confirmed, finalises the snapshot (voting -> submitted); cancelling clears all
 * confirmations (voting -> open).
 *
 * Every step is bound to what the person has seen: the state token names the map as it
 * would be handed in and the process that is under way. There is no step without one.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class consensus_service {
    /** @var int No submission process is under way. */
    public const STATE_OPEN = 0;

    /** @var int A submission process is collecting confirmations. */
    public const STATE_VOTING = 1;

    /** @var int The map has been submitted (workspace locked). */
    public const STATE_SUBMITTED = 2;

    /**
     * Whether an activity uses group-consensus submission.
     *
     * @param stdClass $instance The activity instance.
     * @return bool
     */
    public static function applies(stdClass $instance): bool {
        return (int) $instance->collaborationmode === workspace_service::MODE_GROUP
            && (int) $instance->requireallteamsubmit === 1;
    }

    /**
     * Derive the consensus state of a workspace.
     *
     * @param stdClass $workspace The group workspace record.
     * @return int One of the STATE_* constants.
     */
    public function state(stdClass $workspace): int {
        if ((int) $workspace->locked === 1) {
            return self::STATE_SUBMITTED;
        }
        return self::is_voting((int) $workspace->id) ? self::STATE_VOTING : self::STATE_OPEN;
    }

    /**
     * Start the submission process: records the initiator's confirmation.
     *
     * @param stdClass $instance The activity instance.
     * @param stdClass $workspace The group workspace.
     * @param \context $context The module context.
     * @param int $userid The initiating user id.
     * @param string $statetoken What the user has seen, see state_token().
     * @return array The status after starting (state, snapshotid, pending) and the news for the group.
     * @throws \moodle_exception If consensus does not apply or is already under way.
     */
    public function start(
        stdClass $instance,
        stdClass $workspace,
        \context $context,
        int $userid,
        string $statetoken
    ): array {
        return $this->agree($instance, $workspace, $context, $userid, self::STATE_OPEN, $statetoken);
    }

    /**
     * Confirm the submission for the acting member; finalises once all have.
     *
     * @param stdClass $instance The activity instance.
     * @param stdClass $workspace The group workspace.
     * @param \context $context The module context.
     * @param int $userid The confirming user id.
     * @param string $statetoken What the user has seen, see state_token().
     * @return array The status after confirming (state, snapshotid, pending) and the news for the group.
     * @throws \moodle_exception If no process is under way or the map has changed.
     */
    public function confirm(
        stdClass $instance,
        stdClass $workspace,
        \context $context,
        int $userid,
        string $statetoken
    ): array {
        return $this->agree($instance, $workspace, $context, $userid, self::STATE_VOTING, $statetoken);
    }

    /**
     * Agree by the way of a direct submission: starts the process or confirms, whichever is due.
     *
     * @param stdClass $instance The activity instance.
     * @param stdClass $workspace The group workspace.
     * @param \context $context The module context.
     * @param int $userid The submitting user id.
     * @param string $statetoken What the user has seen, see state_token().
     * @return array The status after recording (state, snapshotid, pending) and the news for the group.
     * @throws \moodle_exception If the map or the process has changed.
     */
    public function submit(
        stdClass $instance,
        stdClass $workspace,
        \context $context,
        int $userid,
        string $statetoken
    ): array {
        return $this->agree($instance, $workspace, $context, $userid, null, $statetoken);
    }

    /**
     * Cancel the submission process, clearing all confirmations.
     *
     * @param stdClass $instance The activity instance.
     * @param stdClass $workspace The group workspace.
     * @param \context $context The module context.
     * @param int $userid The acting user id.
     * @param string $statetoken What the user has seen, see state_token().
     * @return void
     * @throws \moodle_exception If no process is under way, or another one than the user has seen.
     */
    public function cancel(
        stdClass $instance,
        stdClass $workspace,
        \context $context,
        int $userid,
        string $statetoken
    ): void {
        global $DB;

        $this->require_consensus($instance, $workspace);
        $this->require_member($workspace, $context, $userid);
        // Under the lock that a confirmation takes as well: the last one may just be
        // handing the map in.
        $lock = workspace_writelock::acquire((int) $workspace->id);
        try {
            $instance = $DB->get_record('vimipad', ['id' => (int) $instance->id], '*', MUST_EXIST);
            $fresh = $DB->get_record('vimipad_workspace', ['id' => (int) $workspace->id], '*', MUST_EXIST);
            $this->require_seen($instance, $fresh, $context, $userid, self::STATE_VOTING, $statetoken);
            self::withdraw((int) $fresh->id);
        } finally {
            $lock->release();
        }
    }

    /**
     * Drop all confirmations. They were given for the map as it was, so every change
     * of the map calls this. The caller holds the write lock of the map.
     *
     * @param int $workspaceid The map.
     * @return void
     */
    public static function withdraw(int $workspaceid): void {
        global $DB;

        $DB->delete_records('vimipad_submissionintent', ['workspaceid' => $workspaceid]);
    }

    /**
     * The same for all maps of an activity, when a setting changes what is handed in.
     *
     * @param int $instanceid The activity.
     * @return void
     */
    public static function withdraw_all(int $instanceid): void {
        global $DB;

        $DB->delete_records_select(
            'vimipad_submissionintent',
            'workspaceid IN (SELECT id FROM {vimipad_workspace} WHERE vimipadid = ?)',
            [$instanceid]
        );
    }

    /**
     * A map as it is now, and the identity of what somebody agrees to who is shown it.
     *
     * Both come from the same reading. Whoever hands out the identity shows this map with
     * it, never one that was read before: otherwise a person could agree to something
     * other than what they have in front of them.
     *
     * The identity covers the elements of the map, their revision and which of them are in
     * which container, and the process under way. Where the elements stand is no part of
     * it: to move something about is no change, unless it gets into another container.
     *
     * @param stdClass $instance The activity instance.
     * @param stdClass $workspace The group workspace. Its id is 0 if nobody has begun.
     * @return array{token: string, map: array} 64 hexadecimal digits, and the normalised map.
     */
    public static function shown_state(stdClass $instance, stdClass $workspace): array {
        global $DB;

        $workspace->currentrevision ??= 0;
        $shown = (new snapshot_service())->build_normalized($workspace, (string) $instance->defaultprofile);
        $map = $shown;
        unset($map['layout'], $map['metadata']);
        // A process ends when it is cancelled or the map changes. The next one is another.
        $process = $DB->get_field_sql(
            'SELECT MIN(id) FROM {vimipad_submissionintent} WHERE workspaceid = ?',
            [(int) $workspace->id]
        );
        $token = hash('sha256', json_encode(
            [(int) $instance->id, (int) $workspace->groupid, (int) $process, $map],
            JSON_THROW_ON_ERROR
        ));
        return ['token' => $token, 'map' => $shown];
    }

    /**
     * Only the identity of {@see shown_state()}, to compare it with that of what was shown.
     *
     * @param stdClass $instance The activity instance.
     * @param stdClass $workspace The group workspace.
     * @return string 64 hexadecimal digits.
     */
    public static function state_token(stdClass $instance, stdClass $workspace): string {
        return self::shown_state($instance, $workspace)['token'];
    }

    /**
     * Whether confirmations are being collected for a map.
     *
     * @param int $workspaceid The map.
     * @return bool
     */
    public static function is_voting(int $workspaceid): bool {
        global $DB;

        return $DB->record_exists('vimipad_submissionintent', ['workspaceid' => $workspaceid]);
    }

    /**
     * The full consensus status: state and per-member confirmation.
     *
     * @param stdClass $instance The activity instance.
     * @param stdClass $workspace The group workspace.
     * @param \context $context The module context.
     * @return array The status: state, statetoken, map (what the token stands for), members (userid +
     *     confirmed), startedby, timestarted.
     */
    public function get_status(stdClass $instance, stdClass $workspace, \context $context): array {
        global $DB;

        $required = (new snapshot_service())->consensus_required_userids($workspace, $context);
        $intents = $DB->get_records(
            'vimipad_submissionintent',
            ['workspaceid' => (int) $workspace->id],
            'timecreated ASC, id ASC'
        );
        $confirmedids = array_map(static fn($intent) => (int) $intent->userid, array_values($intents));

        $members = [];
        foreach ($required as $memberid) {
            $members[] = ['userid' => $memberid, 'confirmed' => in_array($memberid, $confirmedids, true)];
        }

        $startedby = 0;
        $timestarted = 0;
        if (!empty($intents)) {
            $first = reset($intents);
            $startedby = (int) $first->userid;
            $timestarted = (int) $first->timecreated;
        }

        $shown = self::shown_state($instance, $workspace);
        return [
            'state' => $this->state($workspace),
            'statetoken' => $shown['token'],
            'map' => $shown['map'],
            'members' => $members,
            'startedby' => $startedby,
            'timestarted' => $timestarted,
        ];
    }

    /**
     * Record the acting member's confirmation and finalise if everyone has.
     *
     * @param stdClass $instance The activity instance.
     * @param stdClass $workspace The group workspace.
     * @param \context $context The module context.
     * @param int $userid The acting user id.
     * @param int|null $state The state the process has to be in, or null for start or confirm, whichever is due.
     * @param string $statetoken What the user has seen, see state_token().
     * @return array{state: int, snapshotid: int, pending: int, news: string} The status after recording.
     * @throws \moodle_exception On a closed cut-off, an already-submitted map, another state or a changed map.
     */
    private function agree(
        stdClass $instance,
        stdClass $workspace,
        \context $context,
        int $userid,
        ?int $state,
        string $statetoken
    ): array {
        global $DB;

        $this->require_consensus($instance, $workspace);
        $this->require_member($workspace, $context, $userid);
        $snapshotservice = new snapshot_service();
        [$lock, $fresh, $instance] = $snapshotservice->begin_submission($instance, $workspace);

        try {
            // Everything that can change meanwhile is looked at under the lock.
            $this->require_seen($instance, $fresh, $context, $userid, $state ?? $this->state($fresh), $statetoken);

            // The last confirmation and the submission are one step: if the map cannot be
            // handed in, nobody has agreed to anything either.
            $result = [];
            $transaction = $DB->start_delegated_transaction();
            try {
                $result = $this->record($instance, $fresh, $context, $userid);
                $transaction->allow_commit();
            } catch (\Throwable $e) {
                if ($transaction->is_disposed()) {
                    throw $e;
                }
                $transaction->rollback($e);
            }
        } finally {
            $lock->release();
        }

        return $result;
    }

    /**
     * Store a confirmation, and hand the map in if it was the last one.
     *
     * @param stdClass $instance The activity instance.
     * @param stdClass $fresh The map, read under its write lock.
     * @param \context $context The module context.
     * @param int $userid Who agrees.
     * @return array{state: int, snapshotid: int, pending: int, news: string} The status after recording.
     */
    private function record(stdClass $instance, stdClass $fresh, \context $context, int $userid): array {
        global $DB;

        $snapshotservice = new snapshot_service();
        $mine = ['workspaceid' => (int) $fresh->id, 'userid' => $userid];
        $first = !$DB->record_exists('vimipad_submissionintent', ['workspaceid' => (int) $fresh->id]);
        if (!$DB->record_exists('vimipad_submissionintent', $mine)) {
            $DB->insert_record('vimipad_submissionintent', (object) ($mine + ['timecreated' => clock::now()]));
        }

        $required = $snapshotservice->consensus_required_userids($fresh, $context);
        $have = $DB->get_fieldset_select(
            'vimipad_submissionintent',
            'userid',
            'workspaceid = :wid',
            ['wid' => (int) $fresh->id]
        );
        $remaining = array_diff($required, array_map('intval', $have));

        if (empty($remaining)) {
            $snapshot = $snapshotservice->finalize($instance, $fresh, $userid);
            return ['state' => self::STATE_SUBMITTED, 'snapshotid' => (int) $snapshot->id, 'pending' => 0, 'news' => 'submitted'];
        }

        return [
            'state' => self::STATE_VOTING, 'snapshotid' => 0, 'pending' => count($remaining), 'news' => $first ? 'started' : '',
        ];
    }

    /**
     * Ensure that the user may take part, and that things are as they have seen them.
     *
     * @param stdClass $instance The activity instance, read under the write lock.
     * @param stdClass $fresh The map, read under its write lock.
     * @param \context $context The module context.
     * @param int $userid The acting user id.
     * @param int $state The state the process has to be in.
     * @param string $statetoken What the user has seen, see state_token().
     * @return void
     * @throws \moodle_exception If anything is different.
     */
    private function require_seen(
        stdClass $instance,
        stdClass $fresh,
        \context $context,
        int $userid,
        int $state,
        string $statetoken
    ): void {
        $this->require_consensus($instance, $fresh);
        $this->require_member($fresh, $context, $userid);
        $this->require_state($fresh, $state);
        if (!hash_equals(self::state_token($instance, $fresh), $statetoken)) {
            throw new \moodle_exception('error:consensuschanged', 'mod_vimipad');
        }
    }

    /**
     * Ensure the process is where the caller expects it to be.
     *
     * @param stdClass $workspace The map, read under its write lock.
     * @param int $state One of the STATE_* constants.
     * @return void
     * @throws \moodle_exception If it is not.
     */
    private function require_state(stdClass $workspace, int $state): void {
        if ($this->state($workspace) !== $state) {
            throw new \moodle_exception(
                $state === self::STATE_OPEN ? 'error:consensusnotopen' : 'error:consensusnotvoting',
                'mod_vimipad'
            );
        }
    }

    /**
     * Ensure the activity actually uses group-consensus submission.
     *
     * @param stdClass $instance The activity instance.
     * @param stdClass $workspace The workspace.
     * @return void
     * @throws \moodle_exception If consensus does not apply.
     */
    private function require_consensus(stdClass $instance, stdClass $workspace): void {
        if (!self::applies($instance) || !access::is_current($instance, $workspace)) {
            throw new \moodle_exception('error:noconsensus', 'mod_vimipad');
        }
    }

    /**
     * Ensure the acting user is a submitting member of the group.
     *
     * @param stdClass $workspace The group workspace.
     * @param \context $context The module context.
     * @param int $userid The acting user id.
     * @return void
     * @throws \moodle_exception If the user may not take part.
     */
    private function require_member(stdClass $workspace, \context $context, int $userid): void {
        $required = (new snapshot_service())->consensus_required_userids($workspace, $context);
        if (!in_array($userid, $required, true)) {
            throw new \moodle_exception('error:notgroupmember', 'mod_vimipad');
        }
    }
}
