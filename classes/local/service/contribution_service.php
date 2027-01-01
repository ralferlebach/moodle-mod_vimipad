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
use DateTimeZone;
use mod_vimipad\local\access;
use mod_vimipad\local\operation\operation_type;
use mod_vimipad\local\submission_cohort;
use stdClass;

/**
 * Who has done what to a map up to a submission.
 *
 * The end is the submission: neither what is done to the map later nor who joins or leaves the
 * group can change the figures. What is counted are the steps that have changed something. An
 * import is one step of the person who has imported, whatever its size, and so is tidying up.
 *
 * These are entries in a log. They say nothing about whose idea something was, and nothing here
 * derives a mark from them. Internal (\mod_vimipad\local).
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class contribution_service {
    /** @var string[] The kinds of steps, apart from each other: every step is of one kind. */
    public const KINDS = [
        'node_create', 'node_update', 'node_delete',
        'relation_create', 'relation_update', 'relation_delete',
        'container_create', 'container_update', 'container_delete',
        'assign', 'layout', 'import', 'undo', 'redo',
    ];

    /** @var string[] The measures that are compared. Each is a number of steps, except the days. */
    public const MEASURES = ['total', 'create', 'update', 'delete', 'assign', 'layout', 'days'];

    /** @var string[] What of an element a person can have entered. */
    private const VALUES = ['type', 'label', 'content', 'metadatajson', 'direction', 'sourceid', 'targetid'];

    /**
     * Everything about a submission and what it is compared with.
     *
     * @param stdClass $instance The activity.
     * @param context_module $context Its context.
     * @param stdClass $snapshot The submission.
     * @param int $viewerid Who asks. The rights are checked here, on every call.
     * @param DateTimeZone $zone The time zone that decides where a day ends.
     * @return array{map: array, people: array, maps: array} The map, and what each person and each map
     *     that this person may grade comes to.
     * @throws \moodle_exception If this person may not grade the submission.
     */
    public function report(
        stdClass $instance,
        context_module $context,
        stdClass $snapshot,
        int $viewerid,
        DateTimeZone $zone
    ): array {
        global $DB;

        access::require_grade($context, (int) $snapshot->workspaceid, $viewerid);
        $profile = $instance->defaultprofile;
        $map = $this->of_submission($snapshot, $profile, $zone);

        // Of every other map its last submission, as far as this person may grade it.
        [$scope, $params] = access::submission_scope($context, $viewerid);
        $others = $DB->get_records_sql(
            "SELECT s.*
               FROM {vimipad_snapshot} s
               JOIN {vimipad_workspace} ws ON ws.id = s.workspaceid
              WHERE ws.vimipadid = :vid AND ws.id <> :own AND $scope
                AND s.id = (SELECT MAX(l.id) FROM {vimipad_snapshot} l WHERE l.workspaceid = ws.id)
           ORDER BY s.id",
            $params + ['vid' => $instance->id, 'own' => $snapshot->workspaceid]
        );
        $all = [$map];
        foreach ($others as $other) {
            $all[] = $this->of_submission($other, $profile, $zone);
        }
        $people = [];
        $maps = [];
        foreach ($all as $one) {
            $whole = self::nobody();
            foreach ($one['people'] as $userid => $person) {
                self::add($whole, $person);
                if ($person['member']) {
                    // Somebody who has changed the group has worked on more than one map.
                    $people[$userid] ??= self::nobody();
                    self::add($people[$userid], $person);
                }
            }
            $maps[] = $whole;
        }
        return ['map' => $map, 'people' => array_values($people), 'maps' => $maps];
    }

    /**
     * The contributions to one submission.
     *
     * @param stdClass $snapshot The submission.
     * @param string $profile The diagram profile.
     * @param DateTimeZone $zone The time zone.
     * @return array{people: array, contentgap: bool, layoutgap: bool}
     */
    public function of_submission(stdClass $snapshot, string $profile, DateTimeZone $zone): array {
        $workspaceid = (int) $snapshot->workspaceid;
        $until = ['revision' => (int) $snapshot->revision, 'layoutid' => savepoint_service::layout_of($snapshot, $profile)];
        $people = [];
        foreach (submission_cohort::members($snapshot->cohortjson) ?? [] as $userid) {
            $people[$userid] = self::nobody(true);
        }
        $history = new history_service();
        $elements = [];
        $entered = [];
        $batch = null;
        $after = ['revision' => 0, 'layoutid' => 0];
        do {
            $portion = $history->portion($workspaceid, $profile, $after, $until);
            foreach ($portion['steps'] as $step) {
                $payload = $step->operationtype === '' ? [] : (json_decode((string) $step->payloadjson, true) ?: []);
                $kind = $step->operationtype === '' ? 'layout' : self::carry_out($elements, $entered, $step, $payload);
                if ($kind === null) {
                    continue;
                }
                $userid = (int) $step->userid;
                $people[$userid] ??= self::nobody();
                if ($step->origin === 'import' && str_ends_with($step->operationtype, '_create')) {
                    $people[$userid]['imported']++;
                }
                $together = (int) $step->batch === 0 ? null : [(int) $step->batch, $userid, $step->origin];
                if ($together === null || $together !== $batch) {
                    self::count($people[$userid], $kind, (int) $step->timecreated, $zone);
                }
                $batch = $together;
            }
            $after = $portion['next'];
        } while ($after !== null);

        $complete = self::is_complete($elements, json_decode((string) $snapshot->snapshotjson, true) ?: []);
        if ($complete) {
            self::credit($people, $elements);
        }
        return [
            'people' => $people,
            'contentgap' => !$complete,
            'layoutgap' => $history->has_layout_gap($workspaceid, $profile, 0),
        ];
    }

    /**
     * The smallest, the mean and the largest of some values.
     *
     * @param array $of What each person or each map comes to.
     * @param string $measure One of MEASURES.
     * @return array{n: int, min: ?int, mean: ?float, max: ?int, inactive: int} Null for nobody at all.
     */
    public static function compare(array $of, string $measure): array {
        $values = array_map(static fn(array $one): int => self::measure($one, $measure), $of);
        return [
            'n' => count($values),
            'min' => $values ? min($values) : null,
            'mean' => $values ? array_sum($values) / count($values) : null,
            'max' => $values ? max($values) : null,
            'inactive' => count(array_filter($of, static fn(array $one): bool => $one['total'] === 0)),
        ];
    }

    /**
     * One measure of a person or a map.
     *
     * @param array $of What it comes to.
     * @param string $measure One of MEASURES.
     * @return int
     */
    public static function measure(array $of, string $measure): int {
        return match ($measure) {
            'total' => $of['total'],
            'days' => count($of['days']),
            'assign', 'layout' => $of['counts'][$measure],
            default => $of['counts']["node_$measure"] + $of['counts']["relation_$measure"] + $of['counts']["container_$measure"],
        };
    }

    /**
     * What somebody comes to who has done nothing.
     *
     * @param bool $member Whether the submission was handed in for this person.
     * @return array
     */
    private static function nobody(bool $member = false): array {
        return [
            'member' => $member, 'total' => 0, 'counts' => array_fill_keys(self::KINDS, 0), 'imported' => 0,
            'first' => 0, 'last' => 0, 'days' => [], 'elements' => 0, 'texts' => 0,
        ];
    }

    /**
     * Count a step.
     *
     * @param array $person What the person comes to.
     * @param string $kind The kind of step.
     * @param int $time When it was done.
     * @param DateTimeZone $zone The time zone.
     */
    private static function count(array &$person, string $kind, int $time, DateTimeZone $zone): void {
        $person['total']++;
        $person['counts'][$kind]++;
        $person['first'] = $person['first'] === 0 ? $time : min($person['first'], $time);
        $person['last'] = max($person['last'], $time);
        $day = (new \DateTimeImmutable("@$time"))->setTimezone($zone)->format('Y-m-d');
        $person['days'][$day] = ($person['days'][$day] ?? 0) + 1;
    }

    /**
     * Put what two have done together.
     *
     * @param array $sum The one, which gets the other.
     * @param array $person The other.
     */
    private static function add(array &$sum, array $person): void {
        foreach (['total', 'imported', 'elements', 'texts'] as $key) {
            $sum[$key] += $person[$key];
        }
        foreach ($person['counts'] as $kind => $number) {
            $sum['counts'][$kind] += $number;
        }
        foreach ($person['days'] as $day => $number) {
            $sum['days'][$day] = ($sum['days'][$day] ?? 0) + $number;
        }
    }

    /**
     * Carry out an operation on the elements, and tell what kind of step it was.
     *
     * @param array $elements The elements by id, with their values and who has entered these.
     * @param array $entered Who was the first to enter a value, by element, field and value.
     * @param stdClass $step The operation.
     * @param array $payload What it says.
     * @return string|null One of KINDS, or null if it has changed nothing.
     */
    private static function carry_out(array &$elements, array &$entered, stdClass $step, array $payload): ?string {
        $userid = (int) $step->userid;
        $type = (string) $step->operationtype;
        $again = in_array($step->origin, ['undo', 'redo'], true);
        $special = $again || $step->origin === 'import' ? $step->origin : null;
        if ($type === operation_type::ARRANGE) {
            return $special ?? 'layout';
        }
        $id = is_string($payload['stableid'] ?? null) ? $payload['stableid'] : '';
        [$kind, $verb] = explode('_', $type) + [1 => ''];

        if ($kind === 'membership') {
            $box = (string) ($payload['containerstableid'] ?? '');
            $item = ($payload['itemtype'] ?? '') . ' ' . ($payload['itemstableid'] ?? '');
            $inside = isset($elements[$box]['items'][$item]);
            if ($inside === ($verb === 'add')) {
                return null;
            }
            if ($verb === 'add') {
                $elements[$box]['items'][$item] = true;
            } else {
                unset($elements[$box]['items'][$item]);
            }
            return $special ?? 'assign';
        }

        $live = $elements[$id]['live'] ?? false;
        if ($verb === 'delete') {
            if (!$live) {
                return null;
            }
            $elements[$id]['live'] = false;
            foreach ($kind === 'node' ? $elements : [] as $other => $element) {
                if (in_array($id, [$element['values']['sourceid'] ?? null, $element['values']['targetid'] ?? null], true)) {
                    $elements[$other]['live'] = false;
                }
            }
            return $special ?? "{$kind}_delete";
        }

        if ($verb === 'create') {
            // Taking a deletion back does not make somebody the author of what was deleted.
            $elements[$id] = [
                'kind' => $kind, 'live' => true, 'values' => [], 'by' => [], 'items' => [],
                'geometry' => $payload['geometryjson'] ?? '',
                'author' => $again && isset($elements[$id]) ? $elements[$id]['author'] : ($special === 'import' ? null : $userid),
            ];
        } else if (!$live) {
            return null;
        }
        if ($verb === 'retarget') {
            $payload = array_filter(['sourceid' => $payload['newsource'] ?? null, 'targetid' => $payload['newtarget'] ?? null]);
        }
        $changed = false;
        foreach (self::VALUES as $field) {
            $value = $payload[$field] ?? null;
            if ($value === null || (string) ($elements[$id]['values'][$field] ?? '') === (string) $value) {
                continue;
            }
            $changed = true;
            $elements[$id]['values'][$field] = $value;
            $first = $entered[$id][$field][(string) $value] ?? null;
            $entered[$id][$field][(string) $value] ??= $special === 'import' ? 0 : $userid;
            $elements[$id]['by'][$field] = match (true) {
                $special === 'import' => null,
                $again => $first ?: null,
                default => $userid,
            };
        }
        if ($verb === 'create') {
            return $special ?? "{$kind}_create";
        }
        $geometry = $payload['geometryjson'] ?? $elements[$id]['geometry'];
        $moved = $geometry !== $elements[$id]['geometry'];
        $elements[$id]['geometry'] = $geometry;
        if (!$changed) {
            return $moved ? $special ?? 'layout' : null;
        }
        return $special ?? "{$kind}_update";
    }

    /**
     * Whether the recorded steps lead to what was handed in.
     *
     * @param array $elements The elements after all steps.
     * @param array $submitted The submitted map.
     * @return bool
     */
    private static function is_complete(array $elements, array $submitted): bool {
        $here = [];
        foreach ($elements as $id => $element) {
            if ($element['live'] ?? false) {
                $here[$id] = (string) ($element['values']['label'] ?? '');
            }
        }
        $there = [];
        foreach (['nodes', 'relations', 'containers'] as $part) {
            foreach ($submitted[$part] ?? [] as $element) {
                $there[$element['stableid']] = (string) ($element['label'] ?? '');
            }
        }
        ksort($here);
        ksort($there);
        return $here === $there;
    }

    /**
     * Say what of the submitted map stems from whom.
     *
     * Many hands can be in one element, so it is not given to a single person: who has added it is
     * counted, and beside that whose words are the ones that are in it now.
     *
     * @param array $people What everybody comes to, by user id.
     * @param array $elements The elements after all steps.
     */
    private static function credit(array &$people, array $elements): void {
        foreach ($elements as $element) {
            if (!($element['live'] ?? false)) {
                continue;
            }
            if (isset($people[$element['author']])) {
                $people[$element['author']]['elements']++;
            }
            foreach (['label', 'content'] as $field) {
                $userid = $element['by'][$field] ?? null;
                if ($userid !== null && isset($people[$userid]) && trim((string) $element['values'][$field]) !== '') {
                    $people[$userid]['texts']++;
                }
            }
        }
    }
}
