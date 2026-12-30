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
 * States of a map that somebody keeps while working on it.
 *
 * They are no submissions: nothing is locked, graded, announced or completed by keeping one, and
 * nothing that looks for submissions can come upon them, because they have a table of their own.
 *
 * A state is a revision of the content together with a layout, so two states can also differ in
 * their arrangement only. Internal (\mod_vimipad\local).
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class savepoint_service {
    /** @var int How many states can be kept of one map. */
    public const MAX_PER_MAP = 200;

    /**
     * Where the history of a map is at present.
     *
     * @param stdClass $workspace The map.
     * @param string $profile Its diagram profile.
     * @return array{revision: int, layoutid: int} The revision of the content and the last row of the layout history.
     */
    public static function position(stdClass $workspace, string $profile): array {
        return [
            'revision' => (int) $workspace->currentrevision,
            'layoutid' => layout_history::newest_id((int) $workspace->id, $profile),
        ];
    }

    /**
     * Keep the present state of a map.
     *
     * @param stdClass $workspace The map.
     * @param string $profile Its diagram profile.
     * @param int $userid Who keeps it.
     * @param array $seen The state that was on the page, as its revision and its layoutid.
     * @param string $requestid Names the form. Sent twice, it still keeps one state only.
     * @return stdClass The record.
     * @throws \moodle_exception If the map has changed since, or may not be edited, or has too many states.
     */
    public function keep(stdClass $workspace, string $profile, int $userid, array $seen, string $requestid): stdClass {
        global $DB;

        $workspaceid = (int) $workspace->id;
        $lock = workspace_writelock::acquire($workspaceid);
        try {
            $known = $DB->get_record('vimipad_savepoint', ['workspaceid' => $workspaceid, 'requestid' => $requestid]);
            if ($known) {
                return $known;
            }
            access::recheck_edit($workspaceid, $userid);
            $fresh = $DB->get_record('vimipad_workspace', ['id' => $workspaceid], '*', MUST_EXIST);
            if (self::position($fresh, $profile) !== $seen) {
                throw new \moodle_exception('error:savepointoutdated', 'mod_vimipad');
            }
            if ($DB->count_records('vimipad_savepoint', ['workspaceid' => $workspaceid]) >= self::MAX_PER_MAP) {
                throw new \moodle_exception('error:savepointlimit', 'mod_vimipad', '', self::MAX_PER_MAP);
            }
            $record = (object) [
                'workspaceid' => $workspaceid,
                'revision' => $seen['revision'],
                'layouthistid' => $seen['layoutid'],
                'statejson' => json_encode((new snapshot_service())->build_normalized($fresh, $profile), JSON_THROW_ON_ERROR),
                'requestid' => $requestid,
                'createdby' => $userid,
                'timecreated' => clock::now(),
            ];
            $record->id = $DB->insert_record('vimipad_savepoint', $record);
            return $record;
        } finally {
            $lock->release();
        }
    }

    /**
     * All states of a map that have a name of their own: those somebody has kept, and the submissions.
     *
     * @param int $workspaceid The map.
     * @param string $profile Its diagram profile.
     * @return stdClass[] The states from the first to the last: key, submission, number, revision, layoutid, userid, time.
     */
    public function states(int $workspaceid, string $profile): array {
        global $DB;

        $out = [];
        $kept = $DB->get_records(
            'vimipad_savepoint',
            ['workspaceid' => $workspaceid],
            'id ASC',
            'id, revision, layouthistid, createdby AS userid, timecreated'
        );
        $submitted = $DB->get_records(
            'vimipad_snapshot',
            ['workspaceid' => $workspaceid],
            'id ASC',
            'id, workspaceid, revision, layouthistid, submittedby AS userid, timecreated'
        );
        foreach ([[false, 'k', $kept], [true, 's', $submitted]] as [$submission, $prefix, $records]) {
            $number = 0;
            foreach ($records as $record) {
                $out[] = (object) [
                    'key' => $prefix . $record->id,
                    'submission' => $submission,
                    'number' => ++$number,
                    'revision' => (int) $record->revision,
                    'layoutid' => $submission ? self::layout_of($record, $profile) : (int) $record->layouthistid,
                    'userid' => (int) $record->userid,
                    'time' => (int) $record->timecreated,
                ];
            }
        }
        // By their place in the history. Of two at the same place, the submission ended the work.
        usort($out, static fn($a, $b) => [$a->revision, $a->layoutid, $a->time, $a->submission, $a->number]
            <=> [$b->revision, $b->layoutid, $b->time, $b->submission, $b->number]);
        return $out;
    }

    /**
     * The last row of the layout history that belongs to a submission.
     *
     * Submissions of former versions do not say it. As a submitted map is locked, the last
     * layout before the submission is the one that was handed in.
     *
     * @param stdClass $snapshot The submission, with workspaceid, revision, layouthistid and timecreated.
     * @param string $profile The diagram profile.
     * @return int The id of the row, or 0.
     */
    public static function layout_of(stdClass $snapshot, string $profile): int {
        global $DB;

        if ($snapshot->layouthistid !== null) {
            return (int) $snapshot->layouthistid;
        }
        return (int) $DB->get_field_sql(
            'SELECT MAX(id) FROM {vimipad_layouthist}
              WHERE workspaceid = :wid AND profile = :profile AND revision <= :revision AND timecreated <= :time',
            [
                'wid' => $snapshot->workspaceid, 'profile' => $profile,
                'revision' => $snapshot->revision, 'time' => $snapshot->timecreated,
            ]
        );
    }
}
