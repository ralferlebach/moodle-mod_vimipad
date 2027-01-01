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

use mod_vimipad\local\clock;
use mod_vimipad\local\id\stable_id;
use mod_vimipad\local\lock\element_lock;
use mod_vimipad\local\operation\operation_type;
use mod_vimipad\local\policy\limits;

/**
 * Applies validated operations to a workspace and maintains the operation log.
 *
 * This is the single source of truth for mutations: the client never writes
 * directly. Each applied operation is logged with a server-assigned revision;
 * optimistic concurrency is enforced by comparing the client's base revision
 * against the workspace's current revision. Internal (\mod_vimipad\local).
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class operation_service {
    /** @var bool Whether template element locks are bypassed (author/manage context). */
    private bool $bypasslocks;

    /** @var bool Whether the caller may change the template locks themselves. */
    private bool $maylock;

    /**
     * Construct the service, optionally bypassing template element locks.
     *
     * @param bool $bypasslocks If true, template element locks are not enforced,
     *                          for users who may author/manage the template
     *                          (mod/vimipad:manageprofiles). Learners get false.
     * @param bool $maylock If true, a caller bound by the locks may still set and
     *                      lift them: a manager in lock mode, or a learner where
     *                      the activity allows learners to use lock mode.
     */
    public function __construct(bool $bypasslocks = false, bool $maylock = false) {
        $this->bypasslocks = $bypasslocks;
        $this->maylock = $maylock;
    }

    /**
     * Apply a single operation to a workspace.
     *
     * @param int $workspaceid The target workspace id.
     * @param int $baserevision The revision the client based this operation on.
     * @param string $type The operation type (see operation_type).
     * @param array $payload The decoded, schema-validated payload.
     * @param int $userid The acting user id.
     * @param string $origin 'undo' or 'redo' if it takes back or repeats an earlier one, otherwise 'edit'.
     * @param string $layoutjson Places and sizes that change with it, as a patch of the layout, or ''. So a new element
     *     and its place come together: whoever sees the one can take the other into account.
     * @param string $profile The diagram profile whose layout that is.
     * @return array{revision: int, stableid: ?string} New revision and any server-assigned stable id.
     * @throws \moodle_exception On lock, conflict, unknown type or invalid references.
     */
    public function apply(
        int $workspaceid,
        int $baserevision,
        string $type,
        array $payload,
        int $userid,
        string $origin = 'edit',
        string $layoutjson = '',
        string $profile = ''
    ): array {
        if ($layoutjson !== '') {
            layout_service::assert_valid($layoutjson, '', true);
        }
        // Serialize every semantic mutation on the shared per-workspace write
        // lock so operations cannot interleave with each other or with an
        // import/submission (which would otherwise let a snapshot capture a
        // torn read across the node/relation/container tables).
        $lock = \mod_vimipad\local\lock\workspace_writelock::acquire($workspaceid);
        try {
            \mod_vimipad\local\access::recheck_edit($workspaceid, $userid);
            $result = $layoutjson === ''
                ? $this->apply_locked($workspaceid, $baserevision, $type, $payload, $userid, $origin)
                : $this->apply_with_layout($workspaceid, $baserevision, $type, $payload, $userid, $origin, $layoutjson, $profile);
        } finally {
            $lock->release();
        }
        // Best-effort real-time notify (no-op unless an admin configured a hub);
        // never affects the committed result.
        push_service::publish($workspaceid, $result['revision']);
        return $result;
    }

    /**
     * Apply an operation and a change of the layout, both or neither. They are one step in the history.
     *
     * @param int $workspaceid The map, whose write lock the caller holds.
     * @param int $baserevision The revision the client based this on.
     * @param string $type The operation type.
     * @param array $payload The payload.
     * @param int $userid The acting user id.
     * @param string $origin 'edit', 'undo' or 'redo'.
     * @param string $layoutjson The valid patch of the layout.
     * @param string $profile The diagram profile whose layout that is.
     * @return array{revision: int, stableid: ?string} New revision and any server-assigned stable id.
     * @throws \moodle_exception If one of the two is refused.
     */
    private function apply_with_layout(
        int $workspaceid,
        int $baserevision,
        string $type,
        array $payload,
        int $userid,
        string $origin,
        string $layoutjson,
        string $profile
    ): array {
        global $DB;

        $layouts = new layout_service();
        $lock = layout_service::acquire_lock($workspaceid, $profile);
        try {
            $transaction = $DB->start_delegated_transaction();
            try {
                $batch = $baserevision + 1;
                $pinned = $this->bypasslocks ? [] : $layouts->move_locked_node_stableids($workspaceid);
                $result = $this->apply_locked($workspaceid, $baserevision, $type, $payload, $userid, $origin, $batch);
                $layouts->save_locked($workspaceid, $profile, $layoutjson, '', $userid, 'merge', $pinned, $origin, $batch);
                $transaction->allow_commit();
                return $result;
            } catch (\Throwable $e) {
                if (!$transaction->is_disposed()) {
                    $transaction->rollback($e);
                }
                throw $e;
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * Apply a single operation, assuming the caller already holds the workspace
     * write lock (see {@see \mod_vimipad\local\lock\workspace_writelock}).
     *
     * Used by import_service, which holds the lock once across many operations;
     * external single operations go through the locking {@see apply()} wrapper.
     * Nobody is told about the change here: the caller may still undo it, and tells
     * the hub itself once everything is committed.
     *
     * @param int $workspaceid The workspace id.
     * @param int $baserevision The revision the client bases the operation on (optimistic concurrency).
     * @param string $type The operation type (see operation_type).
     * @param array $payload The decoded, schema-validated payload.
     * @param int $userid The acting user id.
     * @param string $origin How it came about, one of operation_type::ORIGINS.
     * @param int $batch The step it is a part of, or 0 if it is one by itself.
     * @return array{revision: int, stableid: ?string} New revision and any server-assigned stable id.
     * @throws \moodle_exception On conflict, unknown type or invalid references.
     */
    public function apply_locked(
        int $workspaceid,
        int $baserevision,
        string $type,
        array $payload,
        int $userid,
        string $origin = 'edit',
        int $batch = 0
    ): array {
        global $DB;

        if (!in_array($origin, operation_type::ORIGINS, true)) {
            throw new \invalid_parameter_exception('Unknown origin: ' . $origin);
        }

        if (!operation_type::is_known($type)) {
            throw new \invalid_parameter_exception('Unknown operation type: ' . $type);
        }
        operation_type::validate_payload($type, $payload);

        // Undo a refused operation here and now. Left open, the transaction would
        // only be undone at the end of the request, after the caller has already
        // given its lock back, and an enclosing one could not be undone at all.
        $transaction = $DB->start_delegated_transaction();
        try {
            $result = $this->write_operation($workspaceid, $baserevision, $type, $payload, $userid, $origin, $batch);
            $transaction->allow_commit();
        } catch (\Throwable $e) {
            if ($transaction->is_disposed()) {
                // The commit itself was refused: nothing left to undo here.
                throw $e;
            }
            $transaction->rollback($e);
        }

        return $result;
    }

    /**
     * Check, apply and log one operation inside the caller's transaction.
     *
     * @param int $workspaceid The workspace id.
     * @param int $baserevision The revision the client based the change on.
     * @param string $type The operation type.
     * @param array $payload The validated operation payload.
     * @param int $userid The acting user id.
     * @param string $origin How it came about.
     * @param int $batch The step it is a part of, or 0.
     * @return array{revision: int, stableid: string|null} The new revision and affected stable id.
     * @throws \moodle_exception On conflict or invalid references.
     */
    private function write_operation(
        int $workspaceid,
        int $baserevision,
        string $type,
        array $payload,
        int $userid,
        string $origin,
        int $batch
    ): array {
        global $DB;

        // Re-read the workspace under the write lock the caller holds, so the
        // revision check and mutation act on a consistent, current row.
        $workspace = $DB->get_record('vimipad_workspace', ['id' => $workspaceid], '*', MUST_EXIST);

        if ((int) $workspace->locked === 1) {
            throw new \moodle_exception('error:workspacelocked', 'mod_vimipad');
        }

        if ((int) $workspace->currentrevision !== $baserevision) {
            throw new \moodle_exception('error:revisionconflict', 'mod_vimipad', '', (object) [
                'expected' => $baserevision,
                'current' => (int) $workspace->currentrevision,
            ]);
        }

        $newrevision = (int) $workspace->currentrevision + 1;
        $stableid = $this->mutate($workspaceid, $type, $payload, $userid);

        // Append to the operation log.
        $DB->insert_record('vimipad_operation', (object) [
            'workspaceid' => $workspaceid,
            'revision' => $newrevision,
            'operationtype' => $type,
            'payloadjson' => json_encode(operation_type::canonical_payload($payload, $stableid)),
            'origin' => $origin,
            'batch' => $batch,
            'userid' => $userid,
            'timecreated' => clock::now(),
        ]);

        // Who has agreed to hand the map in agreed to what it was before.
        consensus_service::withdraw($workspaceid);

        // Advance the workspace revision.
        $DB->update_record('vimipad_workspace', (object) [
            'id' => $workspaceid,
            'currentrevision' => $newrevision,
            'timemodified' => clock::now(),
        ]);

        return ['revision' => $newrevision, 'stableid' => $stableid];
    }

    /**
     * Return operations applied after the given revision, oldest first.
     *
     * Used by poll_changes so a client can fetch only the delta since the
     * revision it last saw. Returned as a 0-indexed list in revision order.
     *
     * @param int $workspaceid The workspace id.
     * @param int $sincerevision The revision the client already has.
     * @param int $limit Maximum number of operations to return (0 = no limit).
     * @return \stdClass[] Operation records (id, revision, operationtype, payloadjson, userid, timecreated).
     */
    public function get_operations_since(int $workspaceid, int $sincerevision, int $limit = 0): array {
        global $DB;

        $records = $DB->get_records_select(
            'vimipad_operation',
            'workspaceid = :wid AND revision > :rev',
            ['wid' => $workspaceid, 'rev' => $sincerevision],
            'revision ASC',
            '*',
            0,
            $limit > 0 ? $limit : 0
        );

        return array_values($records);
    }

    /**
     * Perform the concrete table mutation for an operation.
     *
     * @param int $workspaceid The workspace id.
     * @param string $type The operation type.
     * @param array $payload The validated payload.
     * @param int $userid The acting user id.
     * @return string|null The server-assigned stable id for create operations.
     * @throws \moodle_exception On invalid references.
     */
    private function mutate(int $workspaceid, string $type, array $payload, int $userid): ?string {
        global $DB;

        $now = clock::now();
        $this->enforce_limits($workspaceid, $type, $payload);

        switch ($type) {
            case operation_type::NODE_CREATE:
                $stableid = $this->pick_stable_id($payload, 'node');
                $record = [
                    'workspaceid' => $workspaceid,
                    'stableid' => $stableid,
                    'type' => $payload['type'],
                    'label' => $payload['label'] ?? null,
                    'content' => $payload['content'] ?? null,
                    'contentformat' => FORMAT_HTML,
                    'metadatajson' => $payload['metadatajson'] ?? null,
                    'modifiedby' => $userid,
                    'timemodified' => $now,
                    'deleted' => 0,
                ];
                // Reuse any existing row with this stable id (revives a
                // soft-deleted node), so undo of a deletion / redo of a creation
                // does not violate the unique (workspaceid, stableid) index.
                $existing = $this->get_deleted_element('vimipad_node', $workspaceid, $stableid);
                $this->assert_type($payload['type'], $existing->type ?? null);
                if ($existing) {
                    $record['id'] = $existing->id;
                    $DB->update_record('vimipad_node', (object) $record);
                } else {
                    $record['createdby'] = $userid;
                    $record['timecreated'] = $now;
                    $DB->insert_record('vimipad_node', (object) $record);
                }
                return $stableid;

            case operation_type::NODE_UPDATE:
                $node = $this->get_live_node($workspaceid, $payload['stableid']);
                $this->assert_element_editable($node->metadatajson, 'update', $payload);
                $this->assert_type($payload['type'] ?? $node->type, $node->type);
                $update = ['id' => $node->id, 'modifiedby' => $userid, 'timemodified' => $now];
                foreach (['label', 'type', 'content', 'metadatajson'] as $field) {
                    if (array_key_exists($field, $payload)) {
                        $update[$field] = $payload[$field];
                    }
                }
                $DB->update_record('vimipad_node', (object) $update);
                return null;

            case operation_type::NODE_DELETE:
                $node = $this->get_live_node($workspaceid, $payload['stableid']);
                $this->assert_element_editable($node->metadatajson, 'delete');
                $DB->update_record('vimipad_node', (object) [
                    'id' => $node->id, 'deleted' => 1, 'modifiedby' => $userid, 'timemodified' => $now,
                ]);
                // Soft-delete relations attached to this node, and drop the
                // membership rows of the node and of those relations so no
                // membership can reference a deleted element.
                $attached = $this->soft_delete_attached_relations($workspaceid, $payload['stableid'], $userid, $now);
                $this->purge_memberships($workspaceid, 'node', [$payload['stableid']]);
                if (!empty($attached)) {
                    $this->purge_memberships($workspaceid, 'relation', $attached);
                }
                return null;

            case operation_type::RELATION_CREATE:
                $this->assert_node_exists($workspaceid, $payload['sourceid']);
                $this->assert_node_exists($workspaceid, $payload['targetid']);
                $stableid = $this->pick_stable_id($payload, 'relation');
                $record = [
                    'workspaceid' => $workspaceid,
                    'stableid' => $stableid,
                    'sourceid' => $payload['sourceid'],
                    'targetid' => $payload['targetid'],
                    'type' => $payload['type'],
                    'label' => $payload['label'] ?? null,
                    'direction' => isset($payload['direction']) ? (int) $payload['direction'] : 1,
                    'metadatajson' => $payload['metadatajson'] ?? null,
                    'modifiedby' => $userid,
                    'timemodified' => $now,
                    'deleted' => 0,
                ];
                // Reuse any existing row with this stable id (revives a
                // soft-deleted relation), unique-index safe as for nodes.
                $existing = $this->get_deleted_element('vimipad_relation', $workspaceid, $stableid);
                $this->assert_type($payload['type'], $existing->type ?? null);
                if ($existing) {
                    $record['id'] = $existing->id;
                    $DB->update_record('vimipad_relation', (object) $record);
                } else {
                    $record['createdby'] = $userid;
                    $record['timecreated'] = $now;
                    $DB->insert_record('vimipad_relation', (object) $record);
                }
                return $stableid;

            case operation_type::RELATION_UPDATE:
                $relation = $this->get_live_relation($workspaceid, $payload['stableid']);
                $this->assert_element_editable($relation->metadatajson, 'update', $payload);
                $this->assert_type($payload['type'] ?? $relation->type, $relation->type);
                $update = ['id' => $relation->id, 'modifiedby' => $userid, 'timemodified' => $now];
                foreach (['type', 'label', 'metadatajson'] as $field) {
                    if (array_key_exists($field, $payload)) {
                        $update[$field] = $payload[$field];
                    }
                }
                if (array_key_exists('direction', $payload)) {
                    $update['direction'] = (int) $payload['direction'];
                }
                $DB->update_record('vimipad_relation', (object) $update);
                return null;

            case operation_type::RELATION_DELETE:
                $relation = $this->get_live_relation($workspaceid, $payload['stableid']);
                $this->assert_element_editable($relation->metadatajson, 'delete');
                $DB->update_record('vimipad_relation', (object) [
                    'id' => $relation->id, 'deleted' => 1, 'modifiedby' => $userid, 'timemodified' => $now,
                ]);
                $this->purge_memberships($workspaceid, 'relation', [$payload['stableid']]);
                return null;

            case operation_type::RELATION_RETARGET:
                $relation = $this->get_live_relation($workspaceid, $payload['stableid']);
                $this->assert_element_editable($relation->metadatajson, 'update', $payload);
                $update = ['id' => $relation->id, 'modifiedby' => $userid, 'timemodified' => $now];
                if (isset($payload['newsource'])) {
                    $this->assert_node_exists($workspaceid, $payload['newsource']);
                    $update['sourceid'] = $payload['newsource'];
                }
                if (isset($payload['newtarget'])) {
                    $this->assert_node_exists($workspaceid, $payload['newtarget']);
                    $update['targetid'] = $payload['newtarget'];
                }
                $DB->update_record('vimipad_relation', (object) $update);
                return null;

            case operation_type::CONTAINER_CREATE:
                $stableid = $this->pick_stable_id($payload, 'container');
                $record = [
                    'workspaceid' => $workspaceid,
                    'stableid' => $stableid,
                    'type' => $payload['type'],
                    'label' => $payload['label'] ?? null,
                    'geometryjson' => $payload['geometryjson'] ?? null,
                    'metadatajson' => $payload['metadatajson'] ?? null,
                    'deleted' => 0,
                ];
                // Reuse any existing row with this stable id (revive a
                // soft-deleted container), keeping the unique index intact.
                $existing = $this->get_deleted_element('vimipad_container', $workspaceid, $stableid);
                $this->assert_type($payload['type'], $existing->type ?? null);
                if ($existing) {
                    $record['id'] = $existing->id;
                    $DB->update_record('vimipad_container', (object) $record);
                } else {
                    $DB->insert_record('vimipad_container', (object) $record);
                }
                return $stableid;

            case operation_type::CONTAINER_UPDATE:
                $container = $this->get_live_container($workspaceid, $payload['stableid']);
                $this->assert_element_editable($container->metadatajson, 'update', $payload);
                $this->assert_type($payload['type'] ?? $container->type, $container->type);
                $update = ['id' => $container->id];
                foreach (['type', 'label', 'geometryjson', 'metadatajson'] as $field) {
                    if (array_key_exists($field, $payload)) {
                        $update[$field] = $payload[$field];
                    }
                }
                $DB->update_record('vimipad_container', (object) $update);
                return null;

            case operation_type::CONTAINER_DELETE:
                $container = $this->get_live_container($workspaceid, $payload['stableid']);
                $this->assert_element_editable($container->metadatajson, 'delete');
                $DB->set_field('vimipad_container', 'deleted', 1, ['id' => $container->id]);
                // Membership rows are meaningless once the container is gone:
                // both the rows it owns and any row where it is itself a member
                // of another container.
                $DB->delete_records('vimipad_membership', ['containerid' => $container->id]);
                $this->purge_memberships($workspaceid, 'container', [$payload['stableid']]);
                return null;

            case operation_type::MEMBERSHIP_ADD:
                $container = $this->get_live_container($workspaceid, $payload['containerstableid']);
                // The referenced item must exist live in this workspace, and a
                // container cannot be a member of itself.
                switch ($payload['itemtype']) {
                    case 'node':
                        $this->assert_node_exists($workspaceid, $payload['itemstableid']);
                        break;
                    case 'relation':
                        $this->get_live_relation($workspaceid, $payload['itemstableid']);
                        break;
                    case 'container':
                        if ($payload['itemstableid'] === $payload['containerstableid']) {
                            throw new \invalid_parameter_exception('A container cannot be a member of itself.');
                        }
                        $this->get_live_container($workspaceid, $payload['itemstableid']);
                        break;
                }
                $criteria = [
                    'containerid' => $container->id,
                    'itemtype' => $payload['itemtype'],
                    'itemstableid' => $payload['itemstableid'],
                ];
                // Upsert: at most one membership per (container, itemtype, item).
                $existing = $DB->get_record('vimipad_membership', $criteria);
                $rec = $criteria + [
                    'role' => $payload['role'] ?? null,
                    'sortorder' => isset($payload['sortorder']) ? (int) $payload['sortorder'] : 0,
                ];
                if ($existing) {
                    $rec['id'] = $existing->id;
                    $DB->update_record('vimipad_membership', (object) $rec);
                } else {
                    $DB->insert_record('vimipad_membership', (object) $rec);
                }
                return null;

            case operation_type::MEMBERSHIP_REMOVE:
                $container = $this->get_live_container($workspaceid, $payload['containerstableid']);
                $DB->delete_records('vimipad_membership', [
                    'containerid' => $container->id,
                    'itemtype' => $payload['itemtype'],
                    'itemstableid' => $payload['itemstableid'],
                ]);
                return null;

            case operation_type::ARRANGE:
                foreach ($payload['containers'] as $entry) {
                    limits::check_geometry($entry['geometryjson']);
                    $container = $this->get_live_container($workspaceid, $entry['stableid']);
                    $this->assert_element_editable($container->metadatajson, 'update', $entry);
                    $DB->set_field('vimipad_container', 'geometryjson', $entry['geometryjson'], ['id' => $container->id]);
                }
                return null;

            default:
                throw new \invalid_parameter_exception('Unhandled operation type: ' . $type);
        }
    }

    /**
     * Refuse an element type that is not a plain identifier.
     *
     * An element keeps the type it was once stored with, so that an older map can
     * still be edited and a deletion in it be undone.
     *
     * @param string $type The requested type.
     * @param string|null $stored The type the element has now, or null for a new one.
     * @return void
     * @throws \invalid_parameter_exception If the type is unusable.
     */
    private function assert_type(string $type, ?string $stored): void {
        if ($type !== $stored && !operation_type::is_element_type($type)) {
            throw new \invalid_parameter_exception('Invalid element type');
        }
    }

    /**
     * Choose a stable id from the payload or generate a fresh, valid one.
     *
     * @param array $payload The payload.
     * @param string $kind One of 'node', 'relation', 'container'.
     * @return string
     * @throws \invalid_parameter_exception If a supplied stable id is malformed.
     */
    private function pick_stable_id(array $payload, string $kind): string {
        if (($payload['stableid'] ?? '') !== '') {
            if (!stable_id::is_valid($payload['stableid'], $kind)) {
                throw new \invalid_parameter_exception('Malformed stable id for ' . $kind);
            }
            return $payload['stableid'];
        }
        return stable_id::generate($kind);
    }

    /**
     * Fetch the soft-deleted element a create operation revives, if there is one.
     *
     * @param string $table The element table.
     * @param int $workspaceid The workspace id.
     * @param string $stableid The stable id of the new element.
     * @return \stdClass|null
     * @throws \invalid_parameter_exception If a live element has this id: creating is no way to
     *     overwrite one, least of all one that a template lock protects.
     */
    private function get_deleted_element(string $table, int $workspaceid, string $stableid): ?\stdClass {
        global $DB;
        $existing = $DB->get_record($table, ['workspaceid' => $workspaceid, 'stableid' => $stableid]);
        if ($existing && !$existing->deleted) {
            throw new \invalid_parameter_exception('This stable id is already in use: ' . $stableid);
        }
        return $existing ?: null;
    }

    /**
     * Fetch a non-deleted node by stable id.
     *
     * Not every database tells upper from lower case or notices a space at the end. An id that is
     * only similar is another one: logged, it would name an element nobody has.
     *
     * @param int $workspaceid The workspace id.
     * @param string $stableid The node stable id.
     * @return \stdClass
     * @throws \moodle_exception If not found.
     */
    private function get_live_node(int $workspaceid, string $stableid): \stdClass {
        global $DB;
        $node = $DB->get_record(
            'vimipad_node',
            ['workspaceid' => $workspaceid, 'stableid' => $stableid, 'deleted' => 0]
        );
        if (!$node || $node->stableid !== $stableid) {
            throw new \moodle_exception('error:nodenotfound', 'mod_vimipad');
        }
        return $node;
    }

    /**
     * Fetch a non-deleted relation by stable id.
     *
     * @param int $workspaceid The workspace id.
     * @param string $stableid The relation stable id.
     * @return \stdClass
     * @throws \moodle_exception If not found.
     */
    private function get_live_relation(int $workspaceid, string $stableid): \stdClass {
        global $DB;
        $relation = $DB->get_record(
            'vimipad_relation',
            ['workspaceid' => $workspaceid, 'stableid' => $stableid, 'deleted' => 0]
        );
        if (!$relation || $relation->stableid !== $stableid) {
            throw new \moodle_exception('error:relationnotfound', 'mod_vimipad');
        }
        return $relation;
    }

    /**
     * Fetch a live (not soft-deleted) container by its stable id.
     *
     * @param int $workspaceid The workspace id.
     * @param string $stableid The container stable id.
     * @return \stdClass The container record.
     * @throws \moodle_exception If not found.
     */
    private function get_live_container(int $workspaceid, string $stableid): \stdClass {
        global $DB;
        $container = $DB->get_record(
            'vimipad_container',
            ['workspaceid' => $workspaceid, 'stableid' => $stableid, 'deleted' => 0]
        );
        if (!$container || $container->stableid !== $stableid) {
            throw new \moodle_exception('error:containernotfound', 'mod_vimipad');
        }
        return $container;
    }

    /**
     * Enforce a template structural lock carried in an element's metadata.
     *
     * A locked element restricts edits by group (move/colour/text). Deletion is
     * blocked whenever any group is locked. An update is rejected if it would
     * change a field or metadata key belonging to a locked group. A legacy
     * `{"locked": true}` with no `locks` map locks every group. Elements without
     * the flag are unaffected. See {@see \mod_vimipad\local\lock\element_lock}.
     *
     * @param string|null $metadatajson The live element's metadata JSON.
     * @param string $mode 'delete' or 'update'.
     * @param array $payload The operation payload (update mode), used to decide
     *     which lock groups the change would touch.
     * @return void
     * @throws \moodle_exception error:elementlocked if the change is not permitted.
     */
    private function assert_element_editable(?string $metadatajson, string $mode, array $payload = []): void {
        if ($this->bypasslocks) {
            return;
        }
        $meta = ($metadatajson === null || $metadatajson === '') ? null : json_decode($metadatajson, true);
        if (!element_lock::is_locked(is_array($meta) ? $meta : null)) {
            return;
        }
        $meta = is_array($meta) ? $meta : [];

        // Deleting a locked element is blocked whenever any group is locked:
        // deletion is destructive and not covered by a single group.
        if ($mode === 'delete') {
            foreach (element_lock::GROUPS as $group) {
                if (element_lock::is_group_locked($meta, $group)) {
                    throw new \moodle_exception('error:elementlocked', 'mod_vimipad');
                }
            }
            return;
        }

        // Determine which lock groups the incoming update would touch.
        $touched = [];

        // Non-metadata database fields (label, content, geometry, ...).
        foreach (array_keys($payload) as $field) {
            if ($field === 'metadatajson' || $field === 'stableid') {
                continue;
            }
            $group = element_lock::group_for_field((string) $field);
            if ($group !== null) {
                $touched[$group] = true;
            }
        }

        // Metadata changes: compare old vs new and map changed keys to groups.
        if (array_key_exists('metadatajson', $payload)) {
            $newmeta = $payload['metadatajson'] === null || $payload['metadatajson'] === ''
                ? [] : json_decode((string) $payload['metadatajson'], true);
            $newmeta = is_array($newmeta) ? $newmeta : [];
            // The lock would be worth nothing if whom it binds could take it off.
            if (!$this->maylock && element_lock::locks_differ($meta, $newmeta)) {
                throw new \moodle_exception('error:elementlocked', 'mod_vimipad');
            }
            foreach (element_lock::changed_meta_groups($meta, $newmeta) as $group) {
                $touched[$group] = true;
            }
        }

        foreach (array_keys($touched) as $group) {
            if (element_lock::is_group_locked($meta, $group)) {
                throw new \moodle_exception('error:elementlocked', 'mod_vimipad');
            }
        }
    }

    /**
     * Assert that a live node with the given stable id exists.
     *
     * @param int $workspaceid The workspace id.
     * @param string $stableid The node stable id.
     * @return void
     * @throws \moodle_exception If not found.
     */
    private function assert_node_exists(int $workspaceid, string $stableid): void {
        $this->get_live_node($workspaceid, $stableid);
    }

    /**
     * Soft-delete all live relations touching a node.
     *
     * @param int $workspaceid The workspace id.
     * @param string $nodestableid The node stable id.
     * @param int $userid The acting user id.
     * @param int $now Timestamp.
     * @return string[] The stable ids of the relations that were soft-deleted.
     */
    private function soft_delete_attached_relations(int $workspaceid, string $nodestableid, int $userid, int $now): array {
        global $DB;
        $relations = $DB->get_records_select(
            'vimipad_relation',
            'workspaceid = :wsid AND deleted = 0 AND (sourceid = :src OR targetid = :tgt)',
            ['wsid' => $workspaceid, 'src' => $nodestableid, 'tgt' => $nodestableid]
        );
        $stableids = [];
        foreach ($relations as $relation) {
            $this->assert_element_editable($relation->metadatajson, 'delete');
            $DB->update_record('vimipad_relation', (object) [
                'id' => $relation->id, 'deleted' => 1, 'modifiedby' => $userid, 'timemodified' => $now,
            ]);
            $stableids[] = $relation->stableid;
        }
        return $stableids;
    }

    /**
     * Enforce the resource limits for a mutating operation.
     *
     * Text lengths and geometry are checked on every payload that carries the
     * fields; element-count ceilings are checked on the create operations. The
     * import path funnels through here as well, so imported maps obey the same
     * envelope.
     *
     * @param int $workspaceid The target workspace id.
     * @param string $type The operation type.
     * @param array $payload The operation payload.
     * @return void
     * @throws \moodle_exception error:maplimit, error:textlimit or error:invalidgeometry.
     */
    private function enforce_limits(int $workspaceid, string $type, array $payload): void {
        global $DB;

        limits::check_text($payload['label'] ?? null, limits::MAX_LABEL, 'label');
        limits::check_text($payload['content'] ?? null, limits::MAX_CONTENT, 'content');
        limits::check_text($payload['metadatajson'] ?? null, limits::MAX_METADATA, 'metadata');
        if (array_key_exists('geometryjson', $payload)) {
            limits::check_geometry($payload['geometryjson']);
        }

        switch ($type) {
            case operation_type::NODE_CREATE:
                limits::check_count(
                    $DB->count_records('vimipad_node', ['workspaceid' => $workspaceid, 'deleted' => 0]),
                    limits::MAX_NODES,
                    'nodes'
                );
                break;
            case operation_type::RELATION_CREATE:
                limits::check_count(
                    $DB->count_records('vimipad_relation', ['workspaceid' => $workspaceid, 'deleted' => 0]),
                    limits::MAX_RELATIONS,
                    'relations'
                );
                break;
            case operation_type::CONTAINER_CREATE:
                limits::check_count(
                    $DB->count_records('vimipad_container', ['workspaceid' => $workspaceid, 'deleted' => 0]),
                    limits::MAX_CONTAINERS,
                    'containers'
                );
                break;
        }
    }

    /**
     * Delete all membership rows in this workspace that reference the given items.
     *
     * Keeps the membership store free of rows pointing at deleted elements.
     *
     * @param int $workspaceid The workspace id.
     * @param string $itemtype The member item type (node, relation, container).
     * @param string[] $itemstableids The member stable ids.
     * @return void
     */
    private function purge_memberships(int $workspaceid, string $itemtype, array $itemstableids): void {
        global $DB;
        if (empty($itemstableids)) {
            return;
        }
        [$insql, $inparams] = $DB->get_in_or_equal($itemstableids, SQL_PARAMS_NAMED);
        $DB->delete_records_select(
            'vimipad_membership',
            "itemtype = :itemtype AND itemstableid $insql AND containerid IN (
                SELECT id FROM {vimipad_container} WHERE workspaceid = :wsid
            )",
            array_merge($inparams, ['itemtype' => $itemtype, 'wsid' => $workspaceid])
        );
    }
}
