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

use context_module;
use mod_vimipad\local\access;
use mod_vimipad\local\clock;
use stdClass;

/**
 * Resolves and creates workspaces according to the activity collaboration mode.
 *
 * Internal service (\mod_vimipad\local): no stability guarantee for dependent
 * plugins. Collaboration modes: 0 = individual (one workspace per user),
 * 1 = group (one per Moodle group), 2 = course (one shared workspace).
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class workspace_service {
    /** @var int Individual mode: one workspace per user. */
    public const MODE_INDIVIDUAL = 0;

    /** @var int Group mode: one workspace per Moodle group. */
    public const MODE_GROUP = 1;

    /** @var int Course mode: one shared workspace for the activity. */
    public const MODE_COURSE = 2;

    /**
     * Find an individual-mode workspace for a user without creating one.
     *
     * Used for read-only foreign viewing (e.g. a teacher inspecting a learner's
     * map). Returns null if the user has no workspace yet.
     *
     * @param stdClass $instance The vimipad instance record.
     * @param int $userid The owner user id.
     * @return stdClass|null The workspace record, or null if none exists.
     */
    public function find_for_user(stdClass $instance, int $userid): ?stdClass {
        global $DB;

        $record = $DB->get_record('vimipad_workspace', [
            'vimipadid' => (int) $instance->id,
            'userid' => $userid,
            'groupid' => null,
        ]);

        return $record ?: null;
    }

    /**
     * Resolve (and lazily create) the workspace the given user should edit.
     *
     * The caller is responsible for require_login on the course module. This
     * method enforces the edit capability and, in group mode, the shared group policy.
     *
     * @param stdClass $instance The vimipad instance record.
     * @param context_module $context The course module context.
     * @param int $userid The user requesting access.
     * @param int|null $groupid Requested group id (group mode only).
     * @return stdClass The workspace record.
     * @throws \required_capability_exception If the user may not edit.
     * @throws \moodle_exception On invalid group access.
     */
    public function get_or_create_for_user(
        stdClass $instance,
        context_module $context,
        int $userid,
        ?int $groupid = null
    ): stdClass {
        global $DB;

        // As in access::require_edit(): no way of making or opening a map for changes is
        // left to how the guest role is set up.
        if (isguestuser($userid)) {
            throw new \moodle_exception('error:guestnoedit', 'mod_vimipad');
        }

        $mode = (int) $instance->collaborationmode;

        if ($mode === self::MODE_INDIVIDUAL) {
            require_capability('mod/vimipad:editown', $context, $userid);
            $criteria = ['vimipadid' => $instance->id, 'userid' => $userid, 'groupid' => null];
        } else if ($mode === self::MODE_GROUP) {
            require_capability('mod/vimipad:editgroup', $context, $userid);
            $groupid = $this->resolve_group($instance, $context, $userid, $groupid);
            if (!access::can_edit_group($instance, $context, $groupid, $userid)) {
                throw new \moodle_exception('error:notingroup', 'mod_vimipad');
            }
            $criteria = ['vimipadid' => $instance->id, 'userid' => null, 'groupid' => $groupid];
        } else if ($mode === self::MODE_COURSE) {
            require_capability('mod/vimipad:editgroup', $context, $userid);
            $criteria = ['vimipadid' => $instance->id, 'userid' => null, 'groupid' => null];
        } else {
            throw new \coding_exception('Unknown collaboration mode: ' . $mode);
        }

        $existing = $DB->get_record('vimipad_workspace', $criteria);
        if ($existing) {
            return $existing;
        }

        return $this->create_unique($instance->id, $criteria['userid'], $criteria['groupid']);
    }

    /**
     * Resolve the workspace a user would read, without creating one and without
     * requiring edit access. Used for read-only viewers (guests, or roles with
     * view but not edit) so that reading a map never has the side effect of
     * creating a workspace and never demands an edit capability.
     *
     * @param stdClass $instance The vimipad instance.
     * @param context_module $context The module context.
     * @param int $userid The reading user.
     * @param int|null $groupid Requested group id (group mode), or null to auto-pick.
     * @return stdClass|null The existing workspace, or null if there is none.
     */
    public function find_existing_for_user(
        stdClass $instance,
        context_module $context,
        int $userid,
        ?int $groupid = null
    ): ?stdClass {
        global $DB;

        $mode = (int) $instance->collaborationmode;
        if ($mode === self::MODE_INDIVIDUAL) {
            $criteria = ['vimipadid' => $instance->id, 'userid' => $userid, 'groupid' => null];
        } else if ($mode === self::MODE_GROUP) {
            try {
                $groupid = $this->resolve_group($instance, $context, $userid, $groupid);
            } catch (\moodle_exception $e) {
                return null;
            }
            $criteria = ['vimipadid' => $instance->id, 'userid' => null, 'groupid' => $groupid];
        } else {
            $criteria = ['vimipadid' => $instance->id, 'userid' => null, 'groupid' => null];
        }

        $existing = $DB->get_record('vimipad_workspace', $criteria);
        return $existing ?: null;
    }

    /**
     * Find the workspace of a group without creating one.
     *
     * @param stdClass $instance The vimipad instance record.
     * @param int $groupid The group.
     * @return stdClass|null The workspace record, or null if none exists.
     */
    public function find_for_group(stdClass $instance, int $groupid): ?stdClass {
        global $DB;

        $record = $DB->get_record('vimipad_workspace', ['vimipadid' => (int) $instance->id, 'groupid' => $groupid]);
        return $record ?: null;
    }

    /**
     * Resolve (and lazily create) the workspace of a group.
     *
     * The caller must have checked the right to edit it.
     *
     * @param stdClass $instance The vimipad instance record.
     * @param int $groupid The group.
     * @return stdClass The workspace record.
     */
    public function get_or_create_for_group(stdClass $instance, int $groupid): stdClass {
        return $this->find_for_group($instance, $groupid)
            ?? $this->create_unique((int) $instance->id, null, $groupid);
    }

    /**
     * Create the workspace of a group while the caller holds the lock from
     * {@see lock_creation()} and knows that there is none yet.
     *
     * For work that must not leave an empty map behind: the caller creates it in
     * the same transaction as its content and releases the lock after the commit.
     *
     * @param stdClass $instance The vimipad instance record.
     * @param int $groupid The group.
     * @return stdClass The workspace record.
     */
    public function create_for_group(stdClass $instance, int $groupid): stdClass {
        return $this->create((int) $instance->id, null, $groupid);
    }

    /**
     * Keep everybody else from creating the workspace of an owner.
     *
     * @param int $vimipadid The vimipad instance id.
     * @param int|null $userid Owner user id (individual mode) or null.
     * @param int|null $groupid Owner group id (group mode) or null.
     * @return \core\lock\lock|null The lock, to be released by the caller, or null if it is taken.
     */
    public function lock_creation(int $vimipadid, ?int $userid, ?int $groupid): ?\core\lock\lock {
        return \core\lock\lock_config::get_lock_factory('mod_vimipad_workspace')
            ->get_lock($vimipadid . ':u' . ($userid ?? 0) . ':g' . ($groupid ?? 0), 10) ?: null;
    }

    /**
     * Determine the group to use in group mode and check that it may be seen.
     *
     * Without a requested group the user's own first group is used; somebody who
     * supports groups without belonging to one starts with the first group they
     * may open.
     *
     * @param stdClass $instance The vimipad instance record.
     * @param context_module $context The course module context.
     * @param int $userid The user requesting access.
     * @param int|null $groupid Requested group id, or null to auto-pick.
     * @return int The validated group id.
     * @throws \moodle_exception If there is no such group or it may not be seen.
     */
    private function resolve_group(stdClass $instance, context_module $context, int $userid, ?int $groupid): int {
        if ($groupid === null || $groupid === 0) {
            $groups = access::viewable_groups($instance, $context, $userid);
            if (empty($groups)) {
                throw new \moodle_exception('error:nogroup', 'mod_vimipad');
            }
            return (int) reset($groups)->id;
        }

        if (!access::can_view_group($instance, $context, $groupid, $userid)) {
            throw new \moodle_exception('error:notingroup', 'mod_vimipad');
        }
        return $groupid;
    }

    /**
     * Create a workspace for an owner, serialized so concurrent first-access
     * cannot produce duplicate workspaces.
     *
     * Uses the core lock API keyed per owner. If the lock cannot be acquired,
     * an already-created workspace is reused; otherwise creation aborts, so
     * owner uniqueness is preserved (fail closed).
     *
     * @param int $vimipadid The vimipad instance id.
     * @param int|null $userid Owner user id (individual mode) or null.
     * @param int|null $groupid Owner group id (group mode) or null.
     * @return stdClass The existing or newly created workspace record.
     */
    private function create_unique(int $vimipadid, ?int $userid, ?int $groupid): stdClass {
        global $DB;

        $criteria = ['vimipadid' => $vimipadid, 'userid' => $userid, 'groupid' => $groupid];

        $lock = $this->lock_creation($vimipadid, $userid, $groupid);
        if ($lock === null) {
            // Fail closed: do NOT create a second workspace while another
            // request may be creating the same one (the DB does not enforce
            // uniqueness on (vimipadid, userid|groupid)). Re-read; use an
            // existing row if present, otherwise surface a concurrency error.
            $existing = $DB->get_record('vimipad_workspace', $criteria);
            if ($existing) {
                return $existing;
            }
            throw new \moodle_exception('error:workspacelocked', 'mod_vimipad');
        }

        try {
            // Another request may have created it while we waited for the lock.
            $existing = $DB->get_record('vimipad_workspace', $criteria);
            if ($existing) {
                return $existing;
            }
            return $this->create($vimipadid, $userid, $groupid);
        } finally {
            $lock->release();
        }
    }

    /**
     * Reopen a submitted (locked) workspace so its owner can revise it.
     *
     * The existing snapshot is kept; the workspace is simply unlocked so further
     * edits and a fresh submission become possible.
     *
     * @param int $workspaceid The workspace id.
     * @return void
     */
    public function reopen(int $workspaceid): void {
        global $DB;

        // Hold the workspace write lock so a reopen cannot race a submission.
        $lock = \mod_vimipad\local\lock\workspace_writelock::acquire($workspaceid);
        try {
            if (!$DB->record_exists('vimipad_workspace', ['id' => $workspaceid, 'locked' => 1])) {
                return;
            }
            $DB->update_record('vimipad_workspace', (object) [
                'id' => $workspaceid,
                'locked' => 0,
                'submittedsnapshotid' => null,
                'timemodified' => clock::now(),
            ]);
            // Lifecycle contract: reopening withdraws the submitted state of
            // not-yet-graded snapshots (submitted / in review), so completion
            // reverts until a fresh submission. No list shows the map as handed
            // in until then, graded or not. Graded snapshots
            // keep their status: the awarded grade and an achieved completion
            // remain as history until a regrade replaces them.
            $DB->execute(
                'UPDATE {vimipad_snapshot} SET status = :reopened
                  WHERE workspaceid = :wsid AND status IN (:submitted, :inreview)',
                [
                    'reopened' => \mod_vimipad\local\service\snapshot_service::STATUS_REOPENED,
                    'wsid' => $workspaceid,
                    'submitted' => \mod_vimipad\local\service\snapshot_service::STATUS_SUBMITTED,
                    'inreview' => \mod_vimipad\local\service\snapshot_service::STATUS_INREVIEW,
                ]
            );
        } finally {
            $lock->release();
        }

        $workspace = $DB->get_record('vimipad_workspace', ['id' => $workspaceid], '*', MUST_EXIST);
        $cm = get_coursemodule_from_instance('vimipad', (int) $workspace->vimipadid, 0, false, MUST_EXIST);
        \mod_vimipad\local\completion_updater::refresh(
            (int) $workspace->vimipadid,
            (new grading_service())->resolve_recipients($workspace, \context_module::instance($cm->id))
        );
        \mod_vimipad\event\submission_reopened::create([
            'context' => \context_module::instance($cm->id),
            'objectid' => $workspaceid,
        ])->trigger();
    }

    /**
     * Create a new empty workspace record.
     *
     * @param int $vimipadid The vimipad instance id.
     * @param int|null $userid Owner user id (individual mode) or null.
     * @param int|null $groupid Owner group id (group mode) or null.
     * @return stdClass The created workspace record.
     */
    private function create(int $vimipadid, ?int $userid, ?int $groupid): stdClass {
        global $DB;

        $now = clock::now();
        $record = (object) [
            'vimipadid' => $vimipadid,
            'userid' => $userid,
            'groupid' => $groupid,
            'name' => null,
            'currentrevision' => 0,
            'submittedsnapshotid' => null,
            'locked' => 0,
            'timecreated' => $now,
            'timemodified' => $now,
        ];
        $record->id = $DB->insert_record('vimipad_workspace', $record);

        return $record;
    }

    /**
     * Load the full editable state of a workspace.
     *
     * @param int $workspaceid The workspace id.
     * @return array{workspace: stdClass, nodes: array, relations: array, containers: array}
     */
    public function get_state(int $workspaceid): array {
        global $DB;

        $workspace = $DB->get_record('vimipad_workspace', ['id' => $workspaceid], '*', MUST_EXIST);
        // Fetch only the columns the external mappers actually use. The full map
        // can run to thousands of rows, so skipping the unused audit ids and
        // timestamps measurably cuts both the query time and the per-request
        // memory footprint under concurrent workspace loads.
        $nodefields = 'id, stableid, type, label, content, contentformat, metadatajson';
        $relationfields = 'id, stableid, sourceid, targetid, type, label, direction, metadatajson';
        $containerfields = 'id, stableid, type, label, geometryjson, metadatajson';
        $conditions = ['workspaceid' => $workspaceid, 'deleted' => 0];
        $nodes = $DB->get_records('vimipad_node', $conditions, 'id ASC', $nodefields);
        $relations = $DB->get_records('vimipad_relation', $conditions, 'id ASC', $relationfields);
        $containers = $DB->get_records('vimipad_container', $conditions, 'id ASC', $containerfields);

        return [
            'workspace' => $workspace,
            'nodes' => array_values($nodes),
            'relations' => array_values($relations),
            'containers' => array_values($containers),
        ];
    }

    /**
     * Count a workspace's live elements by kind. Cheap COUNT queries used by the
     * paginated get_workspace path so a client knows how many pages to fetch.
     *
     * @param int $workspaceid The workspace id.
     * @return array Associative array with keys nodes, relations, containers.
     */
    public function count_elements(int $workspaceid): array {
        global $DB;
        $cond = ['workspaceid' => $workspaceid, 'deleted' => 0];
        return [
            'nodes' => $DB->count_records('vimipad_node', $cond),
            'relations' => $DB->count_records('vimipad_relation', $cond),
            'containers' => $DB->count_records('vimipad_container', $cond),
        ];
    }

    /**
     * Fetch one page of a workspace's live elements of a kind, ordered by id so
     * pages are stable across calls. Selects only the columns the external
     * mappers use.
     *
     * @param int $workspaceid The workspace id.
     * @param string $kind One of nodes, relations, containers.
     * @param int $offset Zero-based row offset.
     * @param int $limit Maximum number of rows to return.
     * @return array Zero-indexed list of records (possibly empty).
     */
    public function get_elements_page(int $workspaceid, string $kind, int $offset, int $limit): array {
        global $DB;
        $map = [
            'nodes' => ['vimipad_node', 'id, stableid, type, label, content, contentformat, metadatajson'],
            'relations' => ['vimipad_relation', 'id, stableid, sourceid, targetid, type, label, direction, metadatajson'],
            'containers' => ['vimipad_container', 'id, stableid, type, label, geometryjson, metadatajson'],
        ];
        if (!isset($map[$kind])) {
            throw new \invalid_parameter_exception('unknown element kind');
        }
        [$table, $fields] = $map[$kind];
        $cond = ['workspaceid' => $workspaceid, 'deleted' => 0];
        return array_values($DB->get_records($table, $cond, 'id ASC', $fields, $offset, $limit));
    }

    /**
     * Fetch one page of a workspace's live elements by keyset, returning only
     * rows with an id greater than the last one the client already has. Because
     * ids are monotonic and never reused, this is immune to the row-shifting that
     * makes offset paging skip or duplicate elements when the map is edited
     * concurrently (a node deleted on an earlier page cannot move a later page).
     *
     * @param int $workspaceid The workspace id.
     * @param string $kind One of nodes, relations, containers.
     * @param int $afterid Only rows with id greater than this are returned.
     * @param int $limit Maximum rows to return.
     * @return array The element records for the page.
     */
    public function get_elements_keyset(int $workspaceid, string $kind, int $afterid, int $limit): array {
        global $DB;
        $map = [
            'nodes' => ['vimipad_node', 'id, stableid, type, label, content, contentformat, metadatajson'],
            'relations' => ['vimipad_relation', 'id, stableid, sourceid, targetid, type, label, direction, metadatajson'],
            'containers' => ['vimipad_container', 'id, stableid, type, label, geometryjson, metadatajson'],
        ];
        if (!isset($map[$kind])) {
            throw new \invalid_parameter_exception('unknown element kind');
        }
        [$table, $fields] = $map[$kind];
        return array_values($DB->get_records_select(
            $table,
            'workspaceid = :wid AND deleted = 0 AND id > :afterid',
            ['wid' => $workspaceid, 'afterid' => $afterid],
            'id ASC',
            $fields,
            0,
            $limit
        ));
    }
}
