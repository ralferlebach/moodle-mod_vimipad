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
use mod_vimipad\local\clock;
use stdClass;

/**
 * The history of a map as one sequence of steps: operations and layouts, in the order in which
 * they happened, with the time and the person of each.
 *
 * A place in it is a revision of the content and a row of the layout history. A layout that
 * carries revision n was saved after operation n and before operation n + 1, so the sequence is
 * the same every time, also where many steps share a second.
 * Internal (\mod_vimipad\local).
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class history_service {
    /** @var int How many steps are handed out at once. */
    public const PORTION = 400;

    /**
     * A portion of the history.
     *
     * @param int $workspaceid The map.
     * @param string $profile Its diagram profile.
     * @param array $after The place after which it begins, as its revision and its layoutid.
     * @param array $until The last place that belongs to it, in the same way.
     * @param int $limit How many steps at most.
     * @return array{steps: stdClass[], next: ?array} The steps, and the place after which the next portion begins or null.
     */
    public function portion(int $workspaceid, string $profile, array $after, array $until, int $limit = self::PORTION): array {
        global $DB;

        $operations = array_values($DB->get_records_select(
            'vimipad_operation',
            'workspaceid = :wid AND revision > :after AND revision <= :until',
            ['wid' => $workspaceid, 'after' => $after['revision'], 'until' => $until['revision']],
            'revision ASC, id ASC',
            'id, revision, operationtype, payloadjson, origin, batch, userid, timecreated',
            0,
            $limit + 1
        ));
        $layouts = array_values($DB->get_records_select(
            'vimipad_layouthist',
            'workspaceid = :wid AND profile = :profile AND id > :after AND id <= :until',
            ['wid' => $workspaceid, 'profile' => $profile, 'after' => $after['layoutid'], 'until' => $until['layoutid']],
            'id ASC',
            'id, revision, layoutjson, isdelta, origin, batch, modifiedby AS userid, timecreated',
            0,
            $limit + 1
        ));

        $steps = [];
        $place = $after;
        while (count($steps) < $limit && ($operations || $layouts)) {
            if ($layouts && (!$operations || (int) $layouts[0]->revision < (int) $operations[0]->revision)) {
                $step = array_shift($layouts);
                $place['layoutid'] = (int) $step->id;
                $step->operationtype = '';
                $step->payloadjson = (string) $step->layoutjson;
            } else {
                $step = array_shift($operations);
                $place['revision'] = (int) $step->revision;
                $step->isdelta = 0;
            }
            $steps[] = $step;
        }
        return ['steps' => $steps, 'next' => $operations || $layouts ? $place : null];
    }

    /**
     * Everybody who has worked on a map, in the order of their first step.
     *
     * @param int $workspaceid The map.
     * @param string $profile Its diagram profile.
     * @return int[] The user ids. The position in this list is what a person is known by in a film.
     */
    public function actors(int $workspaceid, string $profile): array {
        global $DB;

        $first = [];
        foreach (
            [
                ['SELECT userid, MIN(timecreated) AS first FROM {vimipad_operation}
                   WHERE workspaceid = :wid GROUP BY userid', ['wid' => $workspaceid]],
                ['SELECT modifiedby AS userid, MIN(timecreated) AS first FROM {vimipad_layouthist}
                   WHERE workspaceid = :wid AND profile = :profile GROUP BY modifiedby',
                    ['wid' => $workspaceid, 'profile' => $profile]],
            ] as [$sql, $params]
        ) {
            $rows = $DB->get_recordset_sql($sql, $params);
            foreach ($rows as $row) {
                $id = (int) $row->userid;
                $first[$id] = min($first[$id] ?? PHP_INT_MAX, (int) $row->first);
            }
            $rows->close();
        }
        $ids = array_keys($first);
        usort($ids, static fn(int $a, int $b): int => [$first[$a], $a] <=> [$first[$b], $b]);
        return $ids;
    }

    /**
     * What the people are called for whoever looks at the history.
     *
     * Those who work on a map together know each other, and who grades it has to. Anybody else who
     * may look at the map gets to know how many people there were, but not who.
     *
     * @param context_module $context The activity.
     * @param stdClass $workspace The map.
     * @param int[] $userids The people.
     * @param int $viewerid Who looks.
     * @return string[] A name for everybody, or '' for somebody who is not to be named.
     */
    public function names(context_module $context, stdClass $workspace, array $userids, int $viewerid): array {
        global $DB;

        $knows = has_capability('mod/vimipad:grade', $context, $viewerid)
            || (!empty($workspace->groupid) && groups_is_member((int) $workspace->groupid, $viewerid))
            || (empty($workspace->groupid) && empty($workspace->userid)
                && has_capability('moodle/course:viewparticipants', $context, $viewerid));
        $users = $userids ? $DB->get_records_list('user', 'id', $userids) : [];
        return array_map(static function (int $id) use ($knows, $viewerid, $users, $context): string {
            $user = $users[$id] ?? null;
            return $user && !$user->deleted && ($knows || $id === $viewerid)
                ? fullname($user, has_capability('moodle/site:viewfullnames', $context, $viewerid)) : '';
        }, $userids);
    }

    /**
     * Where a state is in the history, and what the map looks like there.
     *
     * A state that was kept or handed in is what was stored then, not what the steps lead to.
     *
     * @param stdClass $workspace The map.
     * @param string $profile Its diagram profile.
     * @param string $key start, now, the key of a state, or r and a revision.
     * @param stdClass[] $states The states of the map, see savepoint_service::states().
     * @return array{place: array{revision: int, layoutid: int}, json: string, time: int}
     * @throws \moodle_exception If this map has no such state.
     */
    public function state(stdClass $workspace, string $profile, string $key, array $states): array {
        global $DB;

        $id = (int) $workspace->id;
        if ($key === 'start') {
            return ['place' => ['revision' => 0, 'layoutid' => 0], 'json' => json_encode(self::map($profile)), 'time' => 0];
        }
        if ($key === 'now') {
            return $this->present($id, $profile);
        }
        foreach ($states as $state) {
            if ($state->key === $key) {
                return [
                    'place' => ['revision' => $state->revision, 'layoutid' => $state->layoutid],
                    'json' => $state->submission
                        ? $DB->get_field('vimipad_snapshot', 'snapshotjson', ['id' => (int) substr($key, 1)], MUST_EXIST)
                        : $DB->get_field('vimipad_savepoint', 'statejson', ['id' => (int) substr($key, 1)], MUST_EXIST),
                    'time' => $state->time,
                ];
            }
        }
        $revision = preg_match('/^r(\d{1,9})$/', $key, $found) ? (int) $found[1] : 0;
        if ($revision < 1 || $revision > (int) $workspace->currentrevision) {
            throw new \moodle_exception('error:statenotfound', 'mod_vimipad');
        }
        $layoutid = layout_history::newest_id($id, $profile, $revision);
        return [
            'place' => ['revision' => $revision, 'layoutid' => $layoutid],
            'json' => json_encode(self::map(
                $profile,
                (new reconstruction_service())->reconstruct($id, $revision),
                layout_history::at($id, $profile, $layoutid)
            )),
            'time' => (int) $DB->get_field_select(
                'vimipad_operation',
                'MAX(timecreated)',
                'workspaceid = :wid AND revision <= :revision',
                ['wid' => $id, 'revision' => $revision]
            ),
        ];
    }

    /**
     * The present state. Read again if somebody has worked on the map in between.
     *
     * @param int $workspaceid The map.
     * @param string $profile Its diagram profile.
     * @return array{place: array{revision: int, layoutid: int}, json: string, time: int}
     */
    private function present(int $workspaceid, string $profile): array {
        global $DB;

        $place = null;
        $json = '';
        for ($try = 0; $try < 5; $try++) {
            $workspace = $DB->get_record('vimipad_workspace', ['id' => $workspaceid], '*', MUST_EXIST);
            $before = $place;
            $place = savepoint_service::position($workspace, $profile);
            if ($place === $before) {
                break;
            }
            $json = json_encode((new snapshot_service())->build_normalized($workspace, $profile));
        }
        return ['place' => $place, 'json' => $json, 'time' => clock::now()];
    }

    /**
     * Write a map down like a submission.
     *
     * @param string $profile The diagram profile.
     * @param array $state Its nodes, relations and containers.
     * @param string $layoutjson Its layout.
     * @return array
     */
    private static function map(string $profile, array $state = [], string $layoutjson = ''): array {
        return $state + [
            'profile' => $profile, 'nodes' => [], 'relations' => [], 'containers' => [],
            'layout' => json_decode($layoutjson, true),
        ];
    }

    /**
     * Whether the recorded operations do not lead to the map as it is.
     *
     * That is so if a part of it was made before operations were recorded. A film cannot show how
     * this part came about.
     *
     * @param stdClass $workspace The map.
     * @param string $profile Its diagram profile.
     * @return bool
     */
    public function has_content_gap(stdClass $workspace, string $profile): bool {
        $replayed = (new reconstruction_service())->reconstruct((int) $workspace->id, (int) $workspace->currentrevision);
        $present = (new snapshot_service())->build_normalized($workspace, $profile);
        $facts = static function (array $map): array {
            $out = [];
            foreach (['nodes', 'relations', 'containers'] as $kind) {
                foreach ($map[$kind] as $element) {
                    $element = (array) $element;
                    $out[$element['stableid']] = array_map('strval', [
                        $kind, $element['type'], $element['label'] ?? '', $element['content'] ?? '',
                        $element['sourceid'] ?? '', $element['targetid'] ?? '', $element['direction'] ?? '',
                    ]);
                }
            }
            ksort($out);
            return $out;
        };
        return $facts($replayed) !== $facts($present);
    }

    /**
     * Whether arrangements after a place are missing.
     *
     * Former versions kept the last 400 only, and before that none at all.
     *
     * @param int $workspaceid The map.
     * @param string $profile Its diagram profile.
     * @param int $layoutid The row of the layout history at which one begins to look.
     * @return bool
     */
    public function has_layout_gap(int $workspaceid, string $profile, int $layoutid): bool {
        global $DB;

        $layout = $DB->get_record(
            'vimipad_layout',
            ['workspaceid' => $workspaceid, 'profile' => $profile],
            'layoutjson, historyfrom'
        );
        if (!$layout) {
            return false;
        }
        return $layoutid < (int) $layout->historyfrom
            || (layout_history::newest_id($workspaceid, $profile) === 0
                && layout_history::decode((string) $layout->layoutjson)['pos'] !== []);
    }
}
