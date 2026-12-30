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

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use mod_vimipad\local\form\registry;
use mod_vimipad\local\service\history_service;
use mod_vimipad\local\service\savepoint_service;

/**
 * Web service: how a map came about between two of its states, step by step.
 *
 * The first call names the two states and gets the map at the first of them, the place where
 * the second one is, and the first steps. The calls after it hand this place in again, so that
 * the end stays where it was even if somebody goes on working. Every call checks the access anew.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class get_history extends external_api {
    /**
     * Parameter definition.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'cmid' => new external_value(PARAM_INT, 'Course module id'),
            'workspaceid' => new external_value(PARAM_INT, 'Workspace id'),
            'from' => new external_value(
                PARAM_ALPHANUM,
                'First state: start, now, the key of a state, or r and a revision',
                VALUE_DEFAULT,
                'start'
            ),
            'to' => new external_value(PARAM_ALPHANUM, 'Last state, named in the same way', VALUE_DEFAULT, 'now'),
            'afterrevision' => new external_value(PARAM_INT, 'next.revision of the call before', VALUE_DEFAULT, -1),
            'afterlayoutid' => new external_value(PARAM_INT, 'next.layoutid of the call before', VALUE_DEFAULT, -1),
            'untilrevision' => new external_value(PARAM_INT, 'until.revision of the first call', VALUE_DEFAULT, -1),
            'untillayoutid' => new external_value(PARAM_INT, 'until.layoutid of the first call', VALUE_DEFAULT, -1),
        ]);
    }

    /**
     * A place in the history.
     *
     * @param string $description What it is for.
     * @param bool $allownull Whether there may be none.
     * @return external_single_structure
     */
    private static function place(string $description, bool $allownull = NULL_NOT_ALLOWED): external_single_structure {
        return new external_single_structure([
            'revision' => new external_value(PARAM_INT, 'Revision of the content'),
            'layoutid' => new external_value(PARAM_INT, 'Row of the layout history'),
        ], $description, VALUE_REQUIRED, null, $allownull);
    }

    /**
     * Check access and return a portion of the history.
     *
     * @param int $cmid Course module id.
     * @param int $workspaceid Workspace id.
     * @param string $from First state.
     * @param string $to Last state.
     * @param int $afterrevision Where the portion begins, or -1 for the beginning.
     * @param int $afterlayoutid The same for the layout.
     * @param int $untilrevision Where the last state is, or -1 to be told.
     * @param int $untillayoutid The same for the layout.
     * @return array
     */
    public static function execute(
        int $cmid,
        int $workspaceid,
        string $from = 'start',
        string $to = 'now',
        int $afterrevision = -1,
        int $afterlayoutid = -1,
        int $untilrevision = -1,
        int $untillayoutid = -1
    ): array {
        global $USER;

        $params = self::validate_parameters(self::execute_parameters(), [
            'cmid' => $cmid, 'workspaceid' => $workspaceid, 'from' => $from, 'to' => $to,
            'afterrevision' => $afterrevision, 'afterlayoutid' => $afterlayoutid,
            'untilrevision' => $untilrevision, 'untillayoutid' => $untillayoutid,
        ]);
        $instance = null;
        $workspace = null;
        $context = helper::validate_workspace_for_read(
            (int) $params['cmid'],
            (int) $params['workspaceid'],
            $instance,
            $workspace
        );
        $id = (int) $workspace->id;
        $profile = $instance->defaultprofile;
        $service = new history_service();
        $actors = $service->actors($id, $profile);

        $result = ['begin' => null];
        if (min($params['afterrevision'], $params['afterlayoutid'], $params['untilrevision'], $params['untillayoutid']) < 0) {
            $states = (new savepoint_service())->states($id, $profile);
            $first = $service->state($workspace, $profile, $params['from'], $states);
            $last = $service->state($workspace, $profile, $params['to'], $states);
            $after = $first['place'];
            $until = $last['place'];
            if ($after['revision'] > $until['revision'] || $after['layoutid'] > $until['layoutid']) {
                throw new \moodle_exception('error:statesreversed', 'mod_vimipad');
            }
            $names = $service->names(
                $context,
                $workspace,
                array_map(static fn($state) => $state->userid, $states),
                (int) $USER->id
            );
            $result['begin'] = [
                'formconfig' => registry::for_profile($profile)->to_array(),
                'firstjson' => $first['json'],
                'firsttime' => $first['time'],
                'lastjson' => $last['json'],
                'contentgap' => $service->has_content_gap($workspace, $profile),
                'layoutgap' => $service->has_layout_gap($id, $profile, $after['layoutid']),
                'states' => array_map(static fn($state, $name) => [
                    'key' => $state->key, 'submission' => $state->submission, 'number' => $state->number,
                    'time' => $state->time, 'name' => $name,
                ], $states, $names),
            ];
        } else {
            $after = ['revision' => $params['afterrevision'], 'layoutid' => $params['afterlayoutid']];
            $until = ['revision' => $params['untilrevision'], 'layoutid' => $params['untillayoutid']];
        }

        $portion = $service->portion($id, $profile, $after, $until);
        $known = array_flip($actors);
        return $result + [
            'after' => $after,
            'until' => $until,
            'steps' => array_map(static fn($step) => [
                'revision' => (int) $step->revision,
                'type' => (string) $step->operationtype,
                'json' => (string) $step->payloadjson,
                'delta' => (bool) $step->isdelta,
                'origin' => (string) $step->origin,
                'batch' => (int) $step->batch,
                'actor' => $known[(int) $step->userid] ?? -1,
                'time' => (int) $step->timecreated,
            ], $portion['steps']),
            'next' => $portion['next'],
            'actors' => $service->names($context, $workspace, $actors, (int) $USER->id),
        ];
    }

    /**
     * Return value definition.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'begin' => new external_single_structure([
                'formconfig' => get_workspace::execute_returns()->keys['formconfig'],
                'firstjson' => new external_value(PARAM_RAW, 'The map at the first state'),
                'firsttime' => new external_value(PARAM_INT, 'When it was in this state, or 0 before the beginning'),
                'lastjson' => new external_value(PARAM_RAW, 'The map at the last state'),
                'contentgap' => new external_value(PARAM_BOOL, 'Whether the steps do not lead to the map as it is'),
                'layoutgap' => new external_value(PARAM_BOOL, 'Whether earlier arrangements are missing'),
                'states' => new external_multiple_structure(new external_single_structure([
                    'key' => new external_value(PARAM_ALPHANUM, 'Key of the state'),
                    'submission' => new external_value(PARAM_BOOL, 'Whether it is a submission'),
                    'number' => new external_value(PARAM_INT, 'Which one of its kind'),
                    'time' => new external_value(PARAM_INT, 'When it was kept or handed in'),
                    'name' => new external_value(PARAM_TEXT, 'Who did it, or empty'),
                ]), 'All states of the map, from the first to the last'),
            ], 'With the first portion only', VALUE_REQUIRED, null, NULL_ALLOWED),
            'after' => self::place('The place after which the steps begin'),
            'until' => self::place('The place of the last state'),
            'steps' => new external_multiple_structure(new external_single_structure([
                'revision' => new external_value(PARAM_INT, 'Revision of the content at that time'),
                'type' => new external_value(PARAM_ALPHANUMEXT, 'Operation type, or empty for a layout'),
                'json' => new external_value(PARAM_RAW, 'Payload of the operation, or the layout'),
                'delta' => new external_value(PARAM_BOOL, 'Whether the layout is a change to the one before'),
                'origin' => new external_value(PARAM_ALPHA, 'edit, undo, redo, import or arrange'),
                'batch' => new external_value(PARAM_INT, 'Neighbours with the same number other than 0 are one step'),
                'actor' => new external_value(PARAM_INT, 'Who did it: position in actors'),
                'time' => new external_value(PARAM_INT, 'When it was done'),
            ])),
            'next' => self::place('Where the next portion begins, or null', NULL_ALLOWED),
            'actors' => new external_multiple_structure(
                new external_value(PARAM_TEXT, 'Name, or empty for somebody who is not to be named')
            ),
        ]);
    }
}
