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

namespace mod_vimipad\local\page;

use html_table;
use html_writer;
use mod_vimipad\local\access;
use mod_vimipad\local\output\report_labels;
use mod_vimipad\local\service\statistics_service;
use moodle_url;
use stdClass;

/**
 * The report about the activity on the maps: report.php after the login.
 *
 * It covers the maps this person may see, see {@see access::report_scope()}. For any other
 * it does not say whether there is one.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class report_page {
    /** @var statistics_service The figures. */
    private statistics_service $stats;

    /** @var array The maps the report covers. */
    private array $scope;

    /**
     * Constructor.
     *
     * @param stdClass|\cm_info $cm The course module.
     * @param stdClass $instance The activity.
     * @param int $userid Who reads the report.
     */
    public function __construct(
        /** @var stdClass|\cm_info The course module. */
        private readonly stdClass|\cm_info $cm,
        stdClass $instance,
        int $userid
    ) {
        $this->stats = new statistics_service();
        $this->scope = access::report_scope($instance, \context_module::instance($cm->id), $userid);
    }

    /**
     * Print the page.
     *
     * @param int $workspaceid The map to tell about in detail, or 0 for the overview.
     * @throws \moodle_exception If the report does not cover this map.
     */
    public function render(int $workspaceid): void {
        global $OUTPUT;

        if ($workspaceid && !$this->stats->covers($this->scope, $workspaceid)) {
            throw new \moodle_exception('nopermissions', 'error', '', get_string('report:heading', 'mod_vimipad'));
        }
        echo $OUTPUT->header();
        echo $OUTPUT->heading(get_string('report:heading', 'mod_vimipad'));
        if ($workspaceid) {
            $this->render_map($workspaceid);
        } else {
            $this->render_overview();
        }
        echo $OUTPUT->footer();
    }

    /**
     * One map: how much was done, what, and by whom.
     *
     * @param int $workspaceid The map.
     */
    private function render_map(int $workspaceid): void {
        global $DB, $OUTPUT;

        // Detailed view for a single workspace.
        $summary = $this->stats->workspace_summary($workspaceid);

        echo html_writer::div(html_writer::link(
            new moodle_url('/mod/vimipad/report.php', ['cmid' => $this->cm->id]),
            get_string('report:backtooverview', 'mod_vimipad')
        ), 'mb-3');

        $totals = new html_table();
        $totals->data[] = [get_string('report:coledits', 'mod_vimipad'), $summary['total']];
        $totals->data[] = [get_string('report:colcontributors', 'mod_vimipad'), $summary['contributors']];
        $totals->data[] = [
            get_string('report:collastactivity', 'mod_vimipad'),
            $summary['lastactivity'] ? userdate($summary['lastactivity']) : '-',
        ];
        echo html_writer::table($totals);

        echo $OUTPUT->heading(get_string('report:bytype', 'mod_vimipad'), 4);
        $typetable = new html_table();
        $typetable->head = [get_string('report:type', 'mod_vimipad'), get_string('report:count', 'mod_vimipad')];
        foreach ($summary['bytype'] as $type => $count) {
            $typetable->data[] = [s(report_labels::operation($type)), $count];
        }
        echo html_writer::table($typetable);

        echo $OUTPUT->heading(get_string('report:byuser', 'mod_vimipad'), 4);
        $usertable = new html_table();
        $usertable->head = [get_string('participant', 'mod_vimipad'), get_string('report:count', 'mod_vimipad')];
        $byuserids = array_keys($summary['byuser']);
        $byusers = empty($byuserids) ? [] : $DB->get_records_list('user', 'id', $byuserids);
        foreach ($summary['byuser'] as $uid => $count) {
            $usertable->data[] = [isset($byusers[$uid]) ? s(fullname($byusers[$uid])) : $uid, $count];
        }
        echo html_writer::table($usertable);
    }

    /**
     * All maps, page by page.
     */
    private function render_overview(): void {
        global $DB, $OUTPUT;

        // Overview across every workspace of the instance, paginated: one row per
        // workspace means one row per participant, so a large cohort must not be
        // rolled up into a single page.
        $perpage = 50;
        $page = optional_param('page', 0, PARAM_INT);
        $overviewtotal = $this->stats->count_workspaces($this->scope);
        if ($page < 0 || $page * $perpage >= max(1, $overviewtotal)) {
            $page = 0;
        }
        $overview = $this->stats->instance_overview($this->scope, $page * $perpage, $perpage);

        if (empty($overview)) {
            echo html_writer::tag('p', get_string('report:noactivity', 'mod_vimipad'), ['class' => 'text-muted']);
            return;
        }
        $table = new html_table();
        $table->head = [
            get_string('report:workspace', 'mod_vimipad'),
            get_string('report:coledits', 'mod_vimipad'),
            get_string('report:colcontributors', 'mod_vimipad'),
            get_string('report:collastactivity', 'mod_vimipad'),
        ];
        // Pre-fetch owner records in one query for the whole overview.
        $ownerids = [];
        $ownergroupids = [];
        foreach ($overview as $row) {
            if (!empty($row['userid'])) {
                $ownerids[(int) $row['userid']] = true;
            } else if (!empty($row['groupid'])) {
                $ownergroupids[(int) $row['groupid']] = true;
            }
        }
        $owners = empty($ownerids) ? [] : $DB->get_records_list('user', 'id', array_keys($ownerids));
        $ownergroups = empty($ownergroupids)
            ? []
            : $DB->get_records_list('groups', 'id', array_keys($ownergroupids), '', 'id, name');
        foreach ($overview as $row) {
            $detailurl = new moodle_url(
                '/mod/vimipad/report.php',
                ['cmid' => $this->cm->id, 'workspaceid' => $row['workspaceid']]
            );
            $table->data[] = [
                html_writer::link($detailurl, s(report_labels::owner($row, $owners, $ownergroups))),
                $row['total'],
                $row['contributors'],
                $row['lastactivity'] ? userdate($row['lastactivity']) : '-',
            ];
        }
        echo html_writer::table($table);
        if ($overviewtotal > $perpage) {
            $pagingurl = new moodle_url('/mod/vimipad/report.php', ['cmid' => $this->cm->id]);
            echo $OUTPUT->paging_bar($overviewtotal, $page, $perpage, $pagingurl);
        }
    }
}
