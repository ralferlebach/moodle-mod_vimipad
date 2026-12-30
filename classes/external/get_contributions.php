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

namespace mod_vimipad\external;

use core_date;
use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use mod_vimipad\local\service\contribution_service;

/**
 * Web service: who has done what up to a submission, for the person who grades it.
 *
 * The answer is what the template mod_vimipad/contributions shows. Nothing of it is on the page
 * before somebody asks for it.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class get_contributions extends external_api {
    /** @var int From this many active days on, the course over time is shown by weeks. */
    private const MOST_DAYS = 31;

    /**
     * Parameter definition.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'cmid' => new external_value(PARAM_INT, 'Course module id'),
            'snapshotid' => new external_value(PARAM_INT, 'The submission'),
        ]);
    }

    /**
     * Check the right to grade this submission and work the figures out.
     *
     * @param int $cmid Course module id.
     * @param int $snapshotid The submission.
     * @return array
     */
    public static function execute(int $cmid, int $snapshotid): array {
        global $DB, $USER;

        $params = self::validate_parameters(self::execute_parameters(), ['cmid' => $cmid, 'snapshotid' => $snapshotid]);
        [, $cm] = get_course_and_cm_from_cmid($params['cmid'], 'vimipad');
        $context = \context_module::instance($cm->id);
        self::validate_context($context);
        require_capability('mod/vimipad:grade', $context);
        $instance = $DB->get_record('vimipad', ['id' => $cm->instance], '*', MUST_EXIST);
        $snapshot = $DB->get_record_sql(
            'SELECT s.*, ws.groupid, ws.userid
               FROM {vimipad_snapshot} s
               JOIN {vimipad_workspace} ws ON ws.id = s.workspaceid
              WHERE s.id = :id AND ws.vimipadid = :vid',
            ['id' => $params['snapshotid'], 'vid' => $instance->id],
            MUST_EXIST
        );
        $zone = core_date::get_user_timezone_object();
        $report = (new contribution_service())->report($instance, $context, $snapshot, (int) $USER->id, $zone);

        $people = $report['map']['people'];
        $names = self::names(array_keys($people));
        $steps = array_sum(array_column($people, 'total'));
        $begin = min([(int) $snapshot->timecreated, ...array_filter(array_column($people, 'first'))]);
        $members = array_filter($people, static fn(array $person): bool => $person['member']);

        return [
            'from' => userdate($begin),
            'to' => userdate((int) $snapshot->timecreated),
            'zone' => core_date::get_localised_timezone($zone->getName()),
            'steps' => $steps,
            'contentgap' => $report['map']['contentgap'],
            'layoutgap' => $report['map']['layoutgap'],
            'people' => self::people($people, $names, $steps, !$report['map']['contentgap']),
            'kinds' => array_map(
                static fn(string $kind): string => get_string("contributions:kind_$kind", 'mod_vimipad'),
                contribution_service::KINDS
            ),
            'course' => self::course($people),
            'comparisons' => [
                self::comparison('members', array_values($members), null),
                self::comparison('people', $report['people'], null),
                self::comparison('maps', $report['maps'], $report['maps'][0]),
            ],
        ];
    }

    /**
     * What the people are called.
     *
     * @param int[] $userids The people. 0 stands for those who were forgotten.
     * @return string[] By user id.
     */
    private static function names(array $userids): array {
        global $DB;

        $users = $DB->get_records_list('user', 'id', array_filter($userids));
        $names = [];
        foreach ($userids as $userid) {
            $names[$userid] = isset($users[$userid]) && !$users[$userid]->deleted
                ? fullname($users[$userid]) : get_string('contributions:unknown', 'mod_vimipad');
        }
        return $names;
    }

    /**
     * The rows of the people.
     *
     * @param array $people What everybody comes to.
     * @param string[] $names What they are called.
     * @param int $steps All steps on the map.
     * @param bool $complete Whether it can be said what is still in the submission.
     * @return array
     */
    private static function people(array $people, array $names, int $steps, bool $complete): array {
        $most = max([1, ...array_column($people, 'total')]);
        $peak = max([
            1,
            ...array_merge(...array_map(static fn(array $person): array => array_values($person['counts']), array_values($people))),
        ]);
        $rows = [];
        foreach ($people as $userid => $person) {
            $rows[] = [
                'name' => $names[$userid],
                'member' => $person['member'],
                'total' => $person['total'],
                'bar' => round(100 * $person['total'] / $most),
                'share' => $steps ? format_float(100 * $person['total'] / $steps, 1) : '',
                'first' => $person['first'] ? userdate($person['first'], get_string('strftimedatetimeshort', 'langconfig')) : '',
                'last' => $person['last'] ? userdate($person['last'], get_string('strftimedatetimeshort', 'langconfig')) : '',
                'days' => count($person['days']),
                'elements' => $complete ? (string) $person['elements'] : '',
                'texts' => $complete ? (string) $person['texts'] : '',
                'counts' => array_map(static fn(string $kind, int $number): array => [
                    'number' => $number, 'bar' => round(100 * $number / $peak),
                    'size' => $kind === 'import' && $number
                        ? get_string('contributions:imported', 'mod_vimipad', $person['imported']) : '',
                ], array_keys($person['counts']), array_values($person['counts'])),
            ];
        }
        return $rows;
    }

    /**
     * The course over time: a row for every day, or week, on which something was done.
     *
     * @param array $people What everybody comes to.
     * @return array
     */
    private static function course(array $people): array {
        $days = [];
        foreach ($people as $person) {
            $days += $person['days'];
        }
        $weeks = count($days) > self::MOST_DAYS;
        $utc = new \DateTimeZone('UTC');
        $periods = [];
        foreach (array_values($people) as $i => $person) {
            foreach ($person['days'] as $day => $number) {
                $date = new \DateTimeImmutable($day, $utc);
                $key = ($weeks ? $date->modify('monday this week') : $date)->getTimestamp();
                $periods[$key] ??= array_fill(0, count($people), 0);
                $periods[$key][$i] += $number;
            }
        }
        ksort($periods);
        $most = max([1, ...array_merge(...array_values($periods))]);
        $rows = [];
        foreach ($periods as $time => $numbers) {
            // A day is a day of the calendar here, and no longer a moment in some time zone.
            $rows[] = [
                'label' => userdate($time, get_string('strftimedate', 'langconfig'), 'UTC'),
                'cells' => array_map(static fn(int $n): array => ['number' => $n, 'bar' => round(100 * $n / $most)], $numbers),
            ];
        }
        return ['weeks' => $weeks, 'rows' => $rows];
    }

    /**
     * What a group of people, or of maps, comes to on the whole.
     *
     * @param string $which members, people or maps.
     * @param array $of What each of them comes to.
     * @param array|null $own What the map in question comes to, if maps are compared.
     * @return array
     */
    private static function comparison(string $which, array $of, ?array $own): array {
        $rows = [];
        $inactive = 0;
        foreach (contribution_service::MEASURES as $measure) {
            $result = contribution_service::compare($of, $measure);
            $inactive = $result['inactive'];
            $most = max(1, (int) $result['max']);
            $value = $own === null ? null : contribution_service::measure($own, $measure);
            $rows[] = [
                'label' => get_string("contributions:measure_$measure", 'mod_vimipad'),
                'min' => (string) $result['min'],
                'mean' => $result['mean'] === null ? '' : format_float($result['mean'], 1),
                'max' => (string) $result['max'],
                'own' => (string) $value,
                'left' => round(100 * $result['min'] / $most),
                'width' => max(1, round(100 * ($result['max'] - $result['min']) / $most)),
                'middle' => round(100 * $result['mean'] / $most),
            ];
        }
        return [
            'title' => get_string("contributions:of_$which", 'mod_vimipad'),
            'basis' => get_string(
                "contributions:basis_$which",
                'mod_vimipad',
                (object) ['n' => count($of), 'inactive' => $inactive]
            ),
            'n' => count($of),
            'withown' => $own !== null,
            'rows' => $of === [] ? [] : $rows,
        ];
    }

    /**
     * Return value definition.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        $text = static fn(string $what): external_value => new external_value(PARAM_TEXT, $what);
        $number = static fn(string $what): external_value => new external_value(PARAM_INT, $what);
        $cells = static fn(array $more = []): external_multiple_structure => new external_multiple_structure(
            new external_single_structure([
                'number' => new external_value(PARAM_INT, 'Number of steps'),
                'bar' => new external_value(PARAM_INT, 'Percentage of the largest one'),
            ] + $more)
        );
        return new external_single_structure([
            'from' => $text('Begin of the period'),
            'to' => $text('Its end, the submission'),
            'zone' => $text('Time zone of all times and days'),
            'steps' => $number('All counted steps, which the shares refer to'),
            'contentgap' => new external_value(PARAM_BOOL, 'Whether the records do not lead to the submission'),
            'layoutgap' => new external_value(PARAM_BOOL, 'Whether records of arrangements are missing'),
            'people' => new external_multiple_structure(new external_single_structure([
                'name' => $text('Name'),
                'member' => new external_value(PARAM_BOOL, 'Whether the submission was handed in for this person'),
                'total' => $number('Steps'),
                'bar' => $number('Percentage of the largest number of steps'),
                'share' => $text('Percentage of all steps'),
                'first' => $text('First step'),
                'last' => $text('Last step'),
                'days' => $number('Days with at least one step'),
                'elements' => $text('Added elements that are in the submission, empty if unknown'),
                'texts' => $text('Texts that are in the submission, empty if unknown'),
                'counts' => $cells(['size' => $text('How much was imported')]),
            ])),
            'kinds' => new external_multiple_structure($text('Kind of step, in the order of counts')),
            'course' => new external_single_structure([
                'weeks' => new external_value(PARAM_BOOL, 'Whether a row is a week, by its Monday'),
                'rows' => new external_multiple_structure(new external_single_structure([
                    'label' => $text('Day'), 'cells' => $cells(),
                ])),
            ]),
            'comparisons' => new external_multiple_structure(new external_single_structure([
                'title' => $text('What is compared'),
                'basis' => $text('Who or what is included, and how many'),
                'n' => $number('How many'),
                'withown' => new external_value(PARAM_BOOL, 'Whether there is a value of this map'),
                'rows' => new external_multiple_structure(new external_single_structure([
                    'label' => $text('Measure and unit'),
                    'min' => $text('Smallest'), 'mean' => $text('Mean'), 'max' => $text('Largest'), 'own' => $text('This map'),
                    'left' => $number('Where the bar begins, in per cent'), 'width' => $number('How long it is'),
                    'middle' => $number('Where the mean is'),
                ])),
            ])),
        ]);
    }
}
