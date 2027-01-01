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
use mod_vimipad\local\lock\workspace_writelock;
use mod_vimipad\local\operation\operation_type;

/**
 * Gives a map a new arrangement in one go: the places of its nodes, its containers and the ways
 * of its relations, all of it or nothing.
 *
 * The arrangement was worked out from what somebody had on the screen. If the map is another one
 * by now, it would not fit, so it is refused. The same holds if it moves something that is locked
 * or in the hands of somebody else. Internal (\mod_vimipad\local).
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class arrange_service {
    /**
     * Constructor.
     *
     * @param operation_service $operations Changes the containers, with or without regard to locks.
     * @param bool $bypasslocks Whether locked nodes may be moved.
     */
    public function __construct(
        /** @var operation_service Changes the containers. */
        private readonly operation_service $operations,
        /** @var bool Whether locked nodes may be moved. */
        private readonly bool $bypasslocks
    ) {
    }

    /**
     * Store an arrangement.
     *
     * @param int $workspaceid The map.
     * @param string $profile Its diagram profile.
     * @param int $baserevision The revision the arrangement was worked out from.
     * @param string $baselayoutjson The layout it was worked out from.
     * @param string $layoutjson The new layout, whole.
     * @param array $containers The containers that change, as [stableid, geometryjson] each.
     * @param int $userid Who does it.
     * @param string $origin 'undo' or 'redo' if it takes back or repeats an earlier one, otherwise 'edit'.
     * @return int The revision of the map afterwards.
     * @throws \moodle_exception If the map has changed, or something may not be moved.
     */
    public function apply(
        int $workspaceid,
        string $profile,
        int $baserevision,
        string $baselayoutjson,
        string $layoutjson,
        array $containers,
        int $userid,
        string $origin = 'edit'
    ): int {
        global $DB;

        layout_service::assert_valid($layoutjson);
        $origin = $origin === 'edit' ? operation_type::ARRANGE : $origin;
        $locks = [workspace_writelock::acquire($workspaceid)];
        try {
            access::recheck_edit($workspaceid, $userid);
            $locks[] = layout_service::acquire_lock($workspaceid, $profile);
            $revision = (int) $DB->get_field('vimipad_workspace', 'currentrevision', ['id' => $workspaceid], MUST_EXIST);
            $layouts = new layout_service();
            $before = layout_history::decode($layouts->get_layout_json($workspaceid, $profile));
            $seen = layout_history::difference($before, layout_history::decode($baselayoutjson));
            if ($revision !== $baserevision || $seen['pos'] || $seen['size']) {
                throw new \moodle_exception('error:arrangeoutdated', 'mod_vimipad');
            }
            $change = layout_history::difference($before, layout_history::decode($layoutjson));
            $moved = array_map('strval', array_keys($change['pos'] + $change['size']));
            $this->assert_movable($workspaceid, $moved, array_column($containers, 'stableid'), $userid);

            $transaction = $DB->start_delegated_transaction();
            try {
                $batch = 0;
                if ($containers !== []) {
                    $batch = $revision + 1;
                    $result = $this->operations->apply_locked(
                        $workspaceid,
                        $revision,
                        operation_type::ARRANGE,
                        ['containers' => $containers],
                        $userid,
                        $origin,
                        $batch
                    );
                    $revision = (int) $result['revision'];
                } else if (consensus_service::is_voting($workspaceid)) {
                    // Who has agreed to hand the map in has seen another one.
                    consensus_service::withdraw($workspaceid);
                }
                if (array_filter($change) !== []) {
                    $layouts->save_locked($workspaceid, $profile, $layoutjson, '', $userid, 'replace', [], $origin, $batch);
                }
                $transaction->allow_commit();
            } catch (\Throwable $e) {
                if ($transaction->is_disposed()) {
                    throw $e;
                }
                $transaction->rollback($e);
            }
        } finally {
            foreach (array_reverse($locks) as $lock) {
                $lock->release();
            }
        }
        push_service::publish($workspaceid, $revision);
        return $revision;
    }

    /**
     * Refuse to move what is locked or what somebody else is editing.
     *
     * @param int $workspaceid The map.
     * @param string[] $nodes The nodes that would move.
     * @param string[] $containers The containers that would change. Their locks are looked at when they are changed.
     * @param int $userid Who does it.
     * @return void
     * @throws \moodle_exception If one of them may not be moved.
     */
    private function assert_movable(int $workspaceid, array $nodes, array $containers, int $userid): void {
        if (!$this->bypasslocks && array_intersect($nodes, (new layout_service())->move_locked_node_stableids($workspaceid))) {
            throw new \moodle_exception('error:elementlocked', 'mod_vimipad');
        }
        foreach ((new lock_service())->get_active_leases($workspaceid) as $lease) {
            $mine = match ($lease->targettype) {
                'node' => $nodes,
                'container' => $containers,
                default => [],
            };
            if ((int) $lease->userid !== $userid && in_array($lease->targetstableid, $mine, true)) {
                throw new \moodle_exception('error:arrangebusy', 'mod_vimipad');
            }
        }
    }
}
