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

/**
 * Restore structure step for mod_vimipad.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Defines the restore structure of the ViMi Pad activity.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class restore_vimipad_activity_structure_step extends restore_activity_structure_step {
    /**
     * Maps new workspace id to the old submitted snapshot id for later remap.
     *
     * @var array<int,int>
     */
    private $pendingsubmitted = [];

    /**
     * Maps new grade record id to the old snapshot id for later remap.
     *
     * @var array<int,int>
     */
    private $pendinggradesnapshot = [];

    /**
     * Maps new vimipad instance id to the old reference snapshot id for later remap.
     *
     * @var array<int,int>
     */
    private $pendingreference = [];

    /** @var array Layout id => old id of the first row of its history, 0 if complete, null if unknown. */
    private array $pendinghistory = [];

    /** @var stdClass[] Links between snapshots and filled rubrics or marking guides, with the old ids of the latter. */
    private $gradeinstances = [];

    /**
     * Define the structure to be restored.
     *
     * @return array
     */
    protected function define_structure() {
        $userinfo = $this->get_setting_value('userinfo');

        $paths = [];
        $paths[] = new restore_path_element('vimipad', '/activity/vimipad');

        if ($userinfo) {
            $paths[] = new restore_path_element(
                'vimipad_grade',
                '/activity/vimipad/grades/grade'
            );
            $paths[] = new restore_path_element(
                'vimipad_workspace',
                '/activity/vimipad/workspaces/workspace'
            );
            $paths[] = new restore_path_element(
                'vimipad_node',
                '/activity/vimipad/workspaces/workspace/nodes/node'
            );
            $paths[] = new restore_path_element(
                'vimipad_relation',
                '/activity/vimipad/workspaces/workspace/relations/relation'
            );
            $paths[] = new restore_path_element(
                'vimipad_container',
                '/activity/vimipad/workspaces/workspace/containers/container'
            );
            $paths[] = new restore_path_element(
                'vimipad_membership',
                '/activity/vimipad/workspaces/workspace/containers/container/memberships/membership'
            );
            $paths[] = new restore_path_element(
                'vimipad_layout',
                '/activity/vimipad/workspaces/workspace/layouts/layout'
            );
            $paths[] = new restore_path_element(
                'vimipad_layouthist',
                '/activity/vimipad/workspaces/workspace/layouthists/layouthist'
            );
            $paths[] = new restore_path_element(
                'vimipad_operation',
                '/activity/vimipad/workspaces/workspace/operations/operation'
            );
            $paths[] = new restore_path_element(
                'vimipad_snapshot',
                '/activity/vimipad/workspaces/workspace/snapshots/snapshot'
            );
            $paths[] = new restore_path_element(
                'vimipad_savepoint',
                '/activity/vimipad/workspaces/workspace/savepoints/savepoint'
            );
            $paths[] = new restore_path_element(
                'vimipad_annotation',
                '/activity/vimipad/workspaces/workspace/snapshots/snapshot/annotations/annotation'
            );
            $paths[] = new restore_path_element(
                'vimipad_aifeedback',
                '/activity/vimipad/workspaces/workspace/snapshots/snapshot/aifeedbacks/aifeedback'
            );
            $paths[] = new restore_path_element(
                'vimipad_peerreview',
                '/activity/vimipad/workspaces/workspace/snapshots/snapshot/peerreviews/peerreview'
            );
            $paths[] = new restore_path_element(
                'vimipad_gradeinstance',
                '/activity/vimipad/workspaces/workspace/snapshots/snapshot/gradeinstances/gradeinstance'
            );
            $paths[] = new restore_path_element(
                'vimipad_journalentry',
                '/activity/vimipad/workspaces/workspace/journalentries/journalentry'
            );
        }

        return $this->prepare_activity_structure($paths);
    }

    /**
     * Restore the activity instance.
     *
     * @param array $data Parsed data.
     * @return void
     */
    protected function process_vimipad($data): void {
        global $DB;

        $data = (object) $data;
        $data->course = $this->get_courseid();
        $data->duedate = $this->apply_date_offset($data->duedate ?? 0);
        $data->cutoffdate = $this->apply_date_offset($data->cutoffdate ?? 0);
        // The file can have been written by anybody. Only the form checks what a teacher enters.
        vimipad_normalise_profile($data);
        \mod_vimipad\local\activity_settings::clean($data);

        // The reference snapshot id can only be remapped once snapshots exist.
        $oldreference = !empty($data->referencesnapshotid) ? (int) $data->referencesnapshotid : 0;
        $data->referencesnapshotid = null;

        $newitemid = $DB->insert_record('vimipad', $data);
        $this->apply_activity_instance($newitemid);

        if ($oldreference) {
            $this->pendingreference[$newitemid] = $oldreference;
        }
    }

    /**
     * Restore a grade record.
     *
     * @param array $data Parsed data.
     * @return void
     */
    protected function process_vimipad_grade($data): void {
        global $DB;

        $data = (object) $data;
        $data->vimipadid = $this->get_new_parentid('vimipad');
        $data->userid = $this->get_mappingid('user', $data->userid) ?: 0;
        $data->grader = $this->get_mappingid('user', $data->grader) ?: null;
        $oldsnapshotid = !empty($data->snapshotid) ? (int) $data->snapshotid : 0;
        // The snapshotid is remapped in after_execute() once snapshots exist.
        $data->snapshotid = null;

        $newid = $DB->insert_record('vimipad_grade', $data);
        if ($oldsnapshotid) {
            $this->pendinggradesnapshot[$newid] = $oldsnapshotid;
        }
    }

    /**
     * Restore a workspace. The submitted snapshot reference is a forward
     * reference and is resolved in after_execute().
     *
     * @param array $data Parsed data.
     * @return void
     */
    protected function process_vimipad_workspace($data): void {
        global $DB;

        $data = (object) $data;
        $oldid = $data->id;
        // In backups from before build 2026122902 a map that was opened again still has its submission.
        $oldsubmitted = !empty($data->submittedsnapshotid) && !empty($data->locked) ? (int) $data->submittedsnapshotid : 0;

        $data->vimipadid = $this->get_new_parentid('vimipad');
        $data->submittedsnapshotid = null;
        $data->userid = $this->get_mappingid('user', $data->userid) ?: null;
        if (!empty($data->groupid)) {
            $data->groupid = $this->get_mappingid('group', $data->groupid) ?: null;
        } else {
            $data->groupid = null;
        }

        $newid = $DB->insert_record('vimipad_workspace', $data);
        $this->set_mapping('vimipad_workspace', $oldid, $newid);

        if ($oldsubmitted) {
            $this->pendingsubmitted[$newid] = $oldsubmitted;
        }
    }

    /**
     * Whether an element can be addressed by its stable id.
     *
     * Every element that ViMi Pad has stored can, and no two of a map have the same one. An
     * element without such an id is from a file that was changed by hand. The editor would
     * refuse the whole map because of it, and a second one would end the restore of the course
     * half way. So it is left out, and the log of the restore says so.
     *
     * @param stdClass $data The element, with the new workspace.
     * @param string $table Where it is to be stored.
     * @return bool
     */
    private function has_usable_id(stdClass $data, string $table): bool {
        global $DB;

        $stableid = (string) ($data->stableid ?? '');
        $usable = \mod_vimipad\local\operation\operation_type::is_stored_id($stableid)
            && !$DB->record_exists($table, ['workspaceid' => $data->workspaceid, 'stableid' => $stableid]);
        if (!$usable) {
            $this->log("$table {$data->id} has no id of its own and is left out", backup::LOG_WARNING);
        }
        return $usable;
    }

    /**
     * Restore a node.
     *
     * @param array $data Parsed data.
     * @return void
     */
    protected function process_vimipad_node($data): void {
        global $DB;

        $data = (object) $data;
        $data->workspaceid = $this->get_new_parentid('vimipad_workspace');
        $data->createdby = $this->get_mappingid('user', $data->createdby) ?: null;
        $data->modifiedby = $this->get_mappingid('user', $data->modifiedby) ?: null;

        if ($this->has_usable_id($data, 'vimipad_node')) {
            $DB->insert_record('vimipad_node', $data);
        }
    }

    /**
     * Restore a relation. Endpoints reference stable ids and need no remap.
     *
     * @param array $data Parsed data.
     * @return void
     */
    protected function process_vimipad_relation($data): void {
        global $DB;

        $data = (object) $data;
        $data->workspaceid = $this->get_new_parentid('vimipad_workspace');
        $data->createdby = $this->get_mappingid('user', $data->createdby) ?: null;
        $data->modifiedby = $this->get_mappingid('user', $data->modifiedby) ?: null;

        if ($this->has_usable_id($data, 'vimipad_relation')) {
            $DB->insert_record('vimipad_relation', $data);
        }
    }

    /**
     * Restore a container.
     *
     * @param array $data Parsed data.
     * @return void
     */
    protected function process_vimipad_container($data): void {
        global $DB;

        $data = (object) $data;
        $oldid = $data->id;
        $data->workspaceid = $this->get_new_parentid('vimipad_workspace');

        // Without a new id the memberships below it have no container either.
        $newid = $this->has_usable_id($data, 'vimipad_container') ? $DB->insert_record('vimipad_container', $data) : 0;
        $this->set_mapping('vimipad_container', $oldid, $newid);
    }

    /**
     * Restore a container membership.
     *
     * @param array $data Parsed data.
     * @return void
     */
    protected function process_vimipad_membership($data): void {
        global $DB;

        $data = (object) $data;
        $data->containerid = $this->get_new_parentid('vimipad_container');

        if ($data->containerid) {
            $DB->insert_record('vimipad_membership', $data);
        }
    }

    /**
     * Restore a layout.
     *
     * @param array $data Parsed data.
     * @return void
     */
    protected function process_vimipad_layout($data): void {
        global $DB;

        $data = (object) $data;
        $data->workspaceid = $this->get_new_parentid('vimipad_workspace');
        $data->modifiedby = $this->get_mappingid('user', $data->modifiedby) ?: null;
        // The history follows later. A backup from a former version does not say whether it is complete.
        $from = $data->historyfrom ?? null;
        $data->historyfrom = 0;

        $newid = $DB->insert_record('vimipad_layout', $data);
        $this->pendinghistory[$newid] = $from === null ? null : (int) $from;
    }

    /**
     * Restore an append-only layout-history entry.
     *
     * @param array|object $data The record data.
     * @return void
     */
    protected function process_vimipad_layouthist($data): void {
        global $DB;

        $data = (object) $data;
        $data->workspaceid = $this->get_new_parentid('vimipad_workspace');
        $data->modifiedby = $this->get_mappingid('user', $data->modifiedby) ?: null;

        $oldid = $data->id;
        $this->set_mapping('vimipad_layouthist', $oldid, $DB->insert_record('vimipad_layouthist', $data));
    }

    /**
     * Restore an operation log entry.
     *
     * @param array $data Parsed data.
     * @return void
     */
    protected function process_vimipad_operation($data): void {
        global $DB;

        $data = (object) $data;
        $data->workspaceid = $this->get_new_parentid('vimipad_workspace');
        $data->userid = $this->get_mappingid('user', $data->userid) ?: 0;

        $DB->insert_record('vimipad_operation', $data);
    }

    /**
     * Restore a snapshot.
     *
     * @param array $data Parsed data.
     * @return void
     */
    protected function process_vimipad_snapshot($data): void {
        global $DB;

        $data = (object) $data;
        $oldid = $data->id;
        $data->workspaceid = $this->get_new_parentid('vimipad_workspace');
        $data->submittedby = $this->get_mappingid('user', $data->submittedby) ?: null;

        // Remap the frozen grade-recipient cohort onto the restored user ids,
        // without the members that were not included in the backup.
        if (!empty($data->cohortjson)) {
            $cohort = json_decode($data->cohortjson, true);
            if (is_array($cohort)) {
                $mapped = [];
                foreach ($cohort as $olduserid) {
                    // A place without a person stays: an empty list would mean whoever is in the group now.
                    $mapped[] = (int) $this->get_mappingid('user', (int) $olduserid);
                }
                $data->cohortjson = json_encode($mapped);
            }
        }

        if (!empty($data->layouthistid)) {
            $data->layouthistid = $this->get_mappingid('vimipad_layouthist', $data->layouthistid) ?: null;
        }

        $newid = $DB->insert_record('vimipad_snapshot', $data);
        $this->set_mapping('vimipad_snapshot', $oldid, $newid);
        // A filled rubric or marking guide belongs to a snapshot. The core step that restores
        // these after this one looks for the new id under this name.
        $this->set_mapping(restore_gradingform_plugin::itemid_mapping('submissions'), $oldid, $newid);
    }

    /**
     * Restore a state that somebody has kept while working.
     *
     * @param array $data Parsed data.
     * @return void
     */
    protected function process_vimipad_savepoint($data): void {
        global $DB;

        $data = (object) $data;
        $data->workspaceid = $this->get_new_parentid('vimipad_workspace');
        $data->createdby = $this->get_mappingid('user', $data->createdby) ?: null;
        $data->layouthistid = $this->get_mappingid('vimipad_layouthist', $data->layouthistid) ?: 0;

        $DB->insert_record('vimipad_savepoint', $data);
    }

    /**
     * Restore a snapshot annotation.
     *
     * @param array $data Parsed data.
     * @return void
     */
    protected function process_vimipad_annotation($data): void {
        global $DB;

        $data = (object) $data;
        $data->snapshotid = $this->get_new_parentid('vimipad_snapshot');
        $data->userid = $this->get_mappingid('user', $data->userid) ?: 0;

        $DB->insert_record('vimipad_annotation', $data);
    }

    /**
     * Restore an AI feedback record.
     *
     * @param array $data Parsed data.
     * @return void
     */
    protected function process_vimipad_aifeedback($data): void {
        global $DB;

        $data = (object) $data;
        $data->snapshotid = $this->get_new_parentid('vimipad_snapshot');
        $data->graderid = $this->get_mappingid('user', $data->graderid) ?: 0;

        $DB->insert_record('vimipad_aifeedback', $data);
    }

    /**
     * Restore a peer review record.
     *
     * @param array $data Parsed data.
     * @return void
     */
    protected function process_vimipad_peerreview($data): void {
        global $DB;

        $data = (object) $data;
        $data->snapshotid = $this->get_new_parentid('vimipad_snapshot');
        $data->reviewerid = $this->get_mappingid('user', $data->reviewerid) ?: 0;

        $DB->insert_record('vimipad_peerreview', $data);
    }

    /**
     * Note the link between a snapshot and a filled rubric or marking guide.
     *
     * The filled forms are only restored by a later step, see after_restore().
     *
     * @param array $data Parsed data.
     * @return void
     */
    protected function process_vimipad_gradeinstance($data): void {
        $data = (object) $data;
        $data->snapshotid = $this->get_new_parentid('vimipad_snapshot');
        $data->raterid = $this->get_mappingid('user', $data->raterid) ?: 0;
        $this->gradeinstances[] = $data;
    }

    /**
     * Restore a journal entry.
     *
     * @param array $data Parsed data.
     * @return void
     */
    protected function process_vimipad_journalentry($data): void {
        global $DB;

        $data = (object) $data;
        $data->workspaceid = $this->get_new_parentid('vimipad_workspace');
        $data->userid = $this->get_mappingid('user', $data->userid) ?: 0;

        $DB->insert_record('vimipad_journalentry', $data);
    }

    /**
     * Post-execution: resolve forward references and restore intro files.
     *
     * @return void
     */
    protected function after_execute(): void {
        global $DB;

        $this->add_related_files('mod_vimipad', 'intro', null);

        // Resolve workspace.submittedsnapshotid now that snapshots are mapped.
        foreach ($this->pendingsubmitted as $newworkspaceid => $oldsnapshotid) {
            $newsnapshotid = $this->get_mappingid('vimipad_snapshot', $oldsnapshotid);
            if ($newsnapshotid) {
                $DB->set_field(
                    'vimipad_workspace',
                    'submittedsnapshotid',
                    $newsnapshotid,
                    ['id' => $newworkspaceid]
                );
            }
        }

        // Say where the layout history begins if earlier layouts had been removed.
        foreach ($this->pendinghistory as $newlayoutid => $oldfrom) {
            if ($oldfrom !== null) {
                $from = $oldfrom > 0 ? $this->get_mappingid('vimipad_layouthist', $oldfrom) : 0;
            } else {
                // Former versions kept 400 of them.
                $layout = $DB->get_record('vimipad_layout', ['id' => $newlayoutid], 'workspaceid, profile', MUST_EXIST);
                $rows = $DB->get_record_sql(
                    'SELECT COUNT(id) AS total, MIN(id) AS firstid
                       FROM {vimipad_layouthist}
                      WHERE workspaceid = :workspaceid AND profile = :profile',
                    (array) $layout
                );
                $from = (int) $rows->total >= 400 ? (int) $rows->firstid : 0;
            }
            if ($from) {
                $DB->set_field('vimipad_layout', 'historyfrom', $from, ['id' => $newlayoutid]);
            }
        }

        // Resolve grade.snapshotid now that snapshots are mapped.
        foreach ($this->pendinggradesnapshot as $newgradeid => $oldsnapshotid) {
            $newsnapshotid = $this->get_mappingid('vimipad_snapshot', $oldsnapshotid);
            if ($newsnapshotid) {
                $DB->set_field('vimipad_grade', 'snapshotid', $newsnapshotid, ['id' => $newgradeid]);
            }
        }

        // Resolve the activity's reference snapshot now that snapshots are mapped.
        foreach ($this->pendingreference as $newvimipadid => $oldsnapshotid) {
            $newsnapshotid = $this->get_mappingid('vimipad_snapshot', $oldsnapshotid);
            if ($newsnapshotid) {
                $DB->set_field('vimipad', 'referencesnapshotid', $newsnapshotid, ['id' => $newvimipadid]);
            }
        }
    }

    /**
     * Write the links to the filled rubrics and marking guides.
     *
     * Runs when every step of the restore is done. A link whose form or rater was not
     * restored is left out: it would lead nowhere.
     *
     * @return void
     */
    protected function after_restore() {
        global $DB;

        foreach ($this->gradeinstances as $link) {
            $mapping = restore_dbops::get_backup_ids_record($this->get_restoreid(), 'grading_instance', $link->instanceid);
            if ($link->raterid && $mapping && $mapping->newitemid) {
                $link->instanceid = (int) $mapping->newitemid;
                $DB->insert_record('vimipad_gradeinstance', $link);
            }
        }
        $this->gradeinstances = [];
    }
}
