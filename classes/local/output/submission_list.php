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

namespace mod_vimipad\local\output;

use cm_info;
use context_module;
use html_table;
use html_writer;
use mod_vimipad\local\access;
use mod_vimipad\local\snapshot_phase;
use mod_vimipad\local\submission_cohort;
use moodle_url;
use stdClass;

/**
 * The list of submissions in the grading tab.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class submission_list {
    /** @var int How many submissions a page shows. */
    private const PER_PAGE = 50;

    /**
     * The list of one activity.
     *
     * @param cm_info $cm The course module.
     * @param context_module $context The context.
     * @param stdClass $instance The activity.
     * @param moodle_url $pageurl The grading tab.
     */
    public function __construct(
        /** @var cm_info The course module. */
        private readonly cm_info $cm,
        /** @var context_module The context. */
        private readonly context_module $context,
        /** @var stdClass The activity. */
        private readonly stdClass $instance,
        /** @var moodle_url The grading tab. */
        private readonly moodle_url $pageurl
    ) {
    }

    /**
     * The list of submissions.
     */
    public function render(): void {
        global $DB, $OUTPUT;

        echo $OUTPUT->heading(get_string('submissions', 'mod_vimipad'), 3);
        echo html_writer::div(html_writer::link(
            new moodle_url('/mod/vimipad/report.php', ['cmid' => $this->cm->id]),
            get_string('report:link', 'mod_vimipad'),
            ['class' => 'btn btn-secondary']
        ), 'mb-3');

        if (!empty($this->instance->peerreviewmode)) {
            // POST form (not a GET link): allocation is state-changing.
            $allocateform = html_writer::start_tag('form', [
                'method' => 'post',
                'action' => new moodle_url('/mod/vimipad/view.php'),
                'class' => 'vimipad-allocate-form',
            ]);
            $allocateform .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'id', 'value' => $this->cm->id]);
            $allocateform .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'tab', 'value' => 'grade']);
            $allocateform .= html_writer::empty_tag(
                'input',
                ['type' => 'hidden', 'name' => 'allocatereviews', 'value' => 1]
            );
            $allocateform .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
            $allocateform .= html_writer::tag('button', get_string('peerreviewallocate', 'mod_vimipad'), [
                'type' => 'submit', 'class' => 'btn btn-outline-secondary',
            ]);
            $allocateform .= html_writer::end_tag('form');
            echo html_writer::div($allocateform, 'mb-3');
        }

        [$submissions, $total, $page] = $this->submissions();
        if (empty($submissions)) {
            echo html_writer::tag('p', get_string('nosubmissions', 'mod_vimipad'), ['class' => 'text-muted']);
            return;
        }

        $sizes = $this->submission_sizes(array_map(static fn(stdClass $sub): int => (int) $sub->snapshotid, $submissions));
        $table = new html_table();
        $table->head = [
            get_string('participant', 'mod_vimipad'),
            get_string('gradetab:size', 'mod_vimipad'),
            get_string('status', 'mod_vimipad'),
            get_string('actions', 'mod_vimipad'),
        ];
        $userids = [];
        foreach ($submissions as $sub) {
            if (!empty($sub->userid)) {
                $userids[(int) $sub->userid] = true;
            }
        }
        $users = empty($userids) ? [] : $DB->get_records_list('user', 'id', array_keys($userids));
        // Pre-load group names once, instead of a groups_get_group_name()
        // (an uncached DB read) per submission row.
        $groupids = [];
        foreach ($submissions as $sub) {
            if (empty($sub->userid) && !empty($sub->groupid)) {
                $groupids[(int) $sub->groupid] = true;
            }
        }
        $groupnames = empty($groupids)
            ? []
            : $DB->get_records_list('groups', 'id', array_keys($groupids), '', 'id, name');
        $orphans = array_filter($submissions, static fn(stdClass $sub): bool =>
            empty($sub->userid) && !empty($sub->groupid) && !isset($groupnames[$sub->groupid]));
        $formermembers = $this->former_members(array_map(static fn(stdClass $sub): int => (int) $sub->snapshotid, $orphans));
        foreach ($submissions as $sub) {
            if (!empty($sub->userid)) {
                $who = isset($users[$sub->userid]) ? fullname($users[$sub->userid]) : '';
            } else if (!empty($sub->groupid)) {
                $who = isset($groupnames[$sub->groupid])
                    ? $groupnames[$sub->groupid]->name
                    : trim(get_string('groupdeleted', 'mod_vimipad') . ': ' . $formermembers[(int) $sub->snapshotid], ': ');
            } else {
                $who = get_string('mode_course', 'mod_vimipad');
            }
            $gradeurl = grading_panel::detail_url($this->cm, (int) $sub->snapshotid);
            $table->data[] = [
                s($who),
                $sizes[(int) $sub->snapshotid],
                s(snapshot_phase::label((int) $sub->status)),
                html_writer::link(
                    $gradeurl,
                    get_string('viewandgrade', 'mod_vimipad'),
                    ['class' => 'btn btn-sm btn-primary']
                ),
            ];
        }
        echo html_writer::table($table);
        if ($total > self::PER_PAGE) {
            echo $OUTPUT->paging_bar($total, $page, self::PER_PAGE, $this->pageurl, 'subspage');
        }
    }

    /**
     * The submissions of the page that is asked for, the newest first.
     *
     * A large cohort would otherwise load every submission and decode every map on a single
     * request. The id in the order keeps the pages apart when several share a timestamp.
     *
     * @return array [stdClass[] $submissions, int $total, int $page]
     */
    private function submissions(): array {
        global $DB, $USER;

        [$scope, $params] = access::submission_scope($this->context, (int) $USER->id);
        $from = "FROM {vimipad_snapshot} s
                 JOIN {vimipad_workspace} ws ON ws.id = s.workspaceid
                WHERE ws.vimipadid = :vid AND s.id = ws.submittedsnapshotid AND $scope";
        $params['vid'] = $this->instance->id;
        $total = (int) $DB->count_records_sql("SELECT COUNT(1) $from", $params);
        $page = optional_param('subspage', 0, PARAM_INT);
        if ($page < 0 || $page * self::PER_PAGE >= $total) {
            $page = 0;
        }
        $submissions = $DB->get_records_sql(
            "SELECT s.id AS snapshotid, s.status, s.timecreated, ws.id AS workspaceid, ws.userid, ws.groupid
                    $from
           ORDER BY s.timecreated DESC, s.id DESC",
            $params,
            $page * self::PER_PAGE,
            self::PER_PAGE
        );
        return [$submissions, $total, $page];
    }

    /**
     * Who the submissions of groups that are gone were handed in for.
     *
     * @param int[] $snapshotids The submissions.
     * @return string[] The names by submission, separated by commas.
     */
    private function former_members(array $snapshotids): array {
        global $DB;

        $cohorts = [];
        foreach ($DB->get_records_list('vimipad_snapshot', 'id', $snapshotids, '', 'id, cohortjson') as $row) {
            $cohorts[(int) $row->id] = submission_cohort::members($row->cohortjson) ?? [];
        }
        $users = $DB->get_records_list('user', 'id', array_unique(array_merge(...array_values($cohorts))));
        return array_map(
            static fn(array $ids): string => implode(', ', array_map('fullname', array_intersect_key($users, array_flip($ids)))),
            $cohorts
        );
    }

    /**
     * How many concepts and relations submissions have.
     *
     * They are counted in what was handed in, not in the map as it is now: that can change
     * after a submission was opened again.
     *
     * @param int[] $snapshotids The submissions.
     * @return string[] The sizes by submission.
     */
    private function submission_sizes(array $snapshotids): array {
        global $DB;

        $sizes = [];
        foreach ($DB->get_records_list('vimipad_snapshot', 'id', $snapshotids, '', 'id, snapshotjson') as $row) {
            $map = json_decode((string) $row->snapshotjson, true);
            $count = static fn(string $part): int => is_array($map[$part] ?? null) ? count($map[$part]) : 0;
            $sizes[(int) $row->id] = $count('nodes') . ' / ' . $count('relations');
        }
        return $sizes;
    }
}
