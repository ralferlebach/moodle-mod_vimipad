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
 * Upgrade steps for mod_vimipad.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Execute mod_vimipad upgrade from the given old version.
 *
 * @param int $oldversion The version we are upgrading from.
 * @return bool True on success.
 *
 * The shape of a Moodle upgrade function is prescribed: a sequence of
 * "if ($oldversion < N) { ... upgrade_mod_savepoint(N) }" blocks that must stay
 * in version order and must never be reordered or merged. It therefore grows by
 * one branch per release, and is excluded from the phpmd size rules in the
 * makefile rather than being split.
 *
 */
function xmldb_vimipad_upgrade($oldversion) {
    global $DB;

    $dbman = $DB->get_manager();

    if ($oldversion < 2026072600) {
        // Introduce the full domain model: workspaces, nodes, relations,
        // containers, memberships, layout, operation log, snapshots,
        // annotations, AI feedback and journal entries.
        $tables = [
            'vimipad_workspace', 'vimipad_node', 'vimipad_relation',
            'vimipad_container', 'vimipad_membership', 'vimipad_layout',
            'vimipad_operation', 'vimipad_snapshot', 'vimipad_annotation',
            'vimipad_aifeedback', 'vimipad_journalentry',
        ];
        foreach ($tables as $tablename) {
            $table = new xmldb_table($tablename);
            if (!$dbman->table_exists($table)) {
                $dbman->install_one_table_from_xmldb_file(
                    __DIR__ . '/install.xml',
                    $tablename
                );
            }
        }

        upgrade_mod_savepoint(true, 2026072600, 'vimipad');
    }

    if ($oldversion < 2026072605) {
        // Gradebook and completion-on-submit support.
        $table = new xmldb_table('vimipad');

        $field = new xmldb_field('grade', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '100', 'aienabled');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        $field = new xmldb_field('completionsubmit', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0', 'grade');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        $gradetable = new xmldb_table('vimipad_grade');
        if (!$dbman->table_exists($gradetable)) {
            $dbman->install_one_table_from_xmldb_file(__DIR__ . '/install.xml', 'vimipad_grade');
        }

        upgrade_mod_savepoint(true, 2026072605, 'vimipad');
    }

    if ($oldversion < 2026072615) {
        // Collaboration: short-lived per-element editing leases (locking + presence).
        $locktable = new xmldb_table('vimipad_lock');
        if (!$dbman->table_exists($locktable)) {
            $dbman->install_one_table_from_xmldb_file(__DIR__ . '/install.xml', 'vimipad_lock');
        }

        upgrade_mod_savepoint(true, 2026072615, 'vimipad');
    }

    if ($oldversion < 2026072655) {
        // Completion detail rules: minimum concepts and "graded".
        $table = new xmldb_table('vimipad');

        $field = new xmldb_field(
            'completionminnodes',
            XMLDB_TYPE_INTEGER,
            '10',
            null,
            XMLDB_NOTNULL,
            null,
            '0',
            'completionsubmit'
        );
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        $field = new xmldb_field(
            'completiongraded',
            XMLDB_TYPE_INTEGER,
            '1',
            null,
            XMLDB_NOTNULL,
            null,
            '0',
            'completionminnodes'
        );
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        upgrade_mod_savepoint(true, 2026072655, 'vimipad');
    }

    if ($oldversion < 2026072673) {
        // Optional companion-channel URL (forum/chat/BBB) for the activity.
        $table = new xmldb_table('vimipad');
        $field = new xmldb_field(
            'channelurl',
            XMLDB_TYPE_CHAR,
            '1333',
            null,
            null,
            null,
            null,
            'aienabled'
        );
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        upgrade_mod_savepoint(true, 2026072673, 'vimipad');
    }

    if ($oldversion < 2026072685) {
        $table = new xmldb_table('vimipad');

        $field = new xmldb_field(
            'duedate',
            XMLDB_TYPE_INTEGER,
            '10',
            null,
            XMLDB_NOTNULL,
            null,
            '0',
            'completiongraded'
        );
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        $field = new xmldb_field('cutoffdate', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'duedate');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        $field = new xmldb_field(
            'requireallteamsubmit',
            XMLDB_TYPE_INTEGER,
            '1',
            null,
            XMLDB_NOTNULL,
            null,
            '0',
            'cutoffdate'
        );
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        // Per-member submit intent for group consensus submission.
        $intent = new xmldb_table('vimipad_submissionintent');
        if (!$dbman->table_exists($intent)) {
            $intent->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
            $intent->add_field('workspaceid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
            $intent->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
            $intent->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $intent->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $intent->add_key('workspaceid', XMLDB_KEY_FOREIGN, ['workspaceid'], 'vimipad_workspace', ['id']);
            $intent->add_index('workspaceid-userid', XMLDB_INDEX_UNIQUE, ['workspaceid', 'userid']);
            $dbman->create_table($intent);
        }

        upgrade_mod_savepoint(true, 2026072685, 'vimipad');
    }

    if ($oldversion < 2026072700) {
        // Advanced-grading (rubric) form instance per submission and grader.
        $gradeinstance = new xmldb_table('vimipad_gradeinstance');
        if (!$dbman->table_exists($gradeinstance)) {
            $gradeinstance->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
            $gradeinstance->add_field('snapshotid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
            $gradeinstance->add_field('raterid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
            $gradeinstance->add_field('instanceid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
            $gradeinstance->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $gradeinstance->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $gradeinstance->add_key('snapshotid', XMLDB_KEY_FOREIGN, ['snapshotid'], 'vimipad_snapshot', ['id']);
            $gradeinstance->add_index('snapshotid-raterid', XMLDB_INDEX_UNIQUE, ['snapshotid', 'raterid']);
            $dbman->create_table($gradeinstance);
        }

        upgrade_mod_savepoint(true, 2026072700, 'vimipad');
    }

    if ($oldversion < 2026072706) {
        // Snapshot marked as the reference (model) solution for automatic scoring.
        $table = new xmldb_table('vimipad');
        $field = new xmldb_field('referencesnapshotid', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'requireallteamsubmit');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        upgrade_mod_savepoint(true, 2026072706, 'vimipad');
    }

    if ($oldversion < 2026072709) {
        // Label matching strategy for content scorers.
        $table = new xmldb_table('vimipad');
        $field = new xmldb_field('matchmode', XMLDB_TYPE_INTEGER, '2', null, XMLDB_NOTNULL, null, '0', 'referencesnapshotid');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        upgrade_mod_savepoint(true, 2026072709, 'vimipad');
    }

    if ($oldversion < 2026072711) {
        // Peer review: activity settings and the review allocations table.
        $table = new xmldb_table('vimipad');
        $mode = new xmldb_field('peerreviewmode', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0', 'matchmode');
        if (!$dbman->field_exists($table, $mode)) {
            $dbman->add_field($table, $mode);
        }
        $count = new xmldb_field('peerreviewcount', XMLDB_TYPE_INTEGER, '3', null, XMLDB_NOTNULL, null, '2', 'peerreviewmode');
        if (!$dbman->field_exists($table, $count)) {
            $dbman->add_field($table, $count);
        }

        $peerreview = new xmldb_table('vimipad_peerreview');
        if (!$dbman->table_exists($peerreview)) {
            $peerreview->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
            $peerreview->add_field('snapshotid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
            $peerreview->add_field('reviewerid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
            $peerreview->add_field('status', XMLDB_TYPE_INTEGER, '2', null, XMLDB_NOTNULL, null, '0');
            $peerreview->add_field('score', XMLDB_TYPE_NUMBER, '10, 5', null, null, null, null);
            $peerreview->add_field('reviewcomment', XMLDB_TYPE_TEXT, null, null, null, null, null);
            $peerreview->add_field('commentformat', XMLDB_TYPE_INTEGER, '2', null, XMLDB_NOTNULL, null, '0');
            $peerreview->add_field('timeallocated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $peerreview->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $peerreview->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $peerreview->add_key('snapshotid', XMLDB_KEY_FOREIGN, ['snapshotid'], 'vimipad_snapshot', ['id']);
            $peerreview->add_index('snapshotid-reviewerid', XMLDB_INDEX_UNIQUE, ['snapshotid', 'reviewerid']);
            $peerreview->add_index('reviewerid', XMLDB_INDEX_NOTUNIQUE, ['reviewerid']);
            $dbman->create_table($peerreview);
        }

        upgrade_mod_savepoint(true, 2026072711, 'vimipad');
    }

    if ($oldversion < 2026072712) {
        // Which automatic scorers this activity runs (empty = all installed).
        $table = new xmldb_table('vimipad');
        $field = new xmldb_field('activescorers', XMLDB_TYPE_CHAR, '255', null, null, null, null, 'peerreviewcount');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        upgrade_mod_savepoint(true, 2026072712, 'vimipad');
    }

    if ($oldversion < 2026072717) {
        $table = new xmldb_table('vimipad');
        $fields = [
            new xmldb_field('requiredconcepts', XMLDB_TYPE_TEXT, null, null, null, null, null, 'activescorers'),
            new xmldb_field('forbiddenconcepts', XMLDB_TYPE_TEXT, null, null, null, null, null, 'requiredconcepts'),
            new xmldb_field('allowedrelationtypes', XMLDB_TYPE_TEXT, null, null, null, null, null, 'forbiddenconcepts'),
            new xmldb_field('minnodes', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'allowedrelationtypes'),
            new xmldb_field('minrelations', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'minnodes'),
        ];
        foreach ($fields as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }

        upgrade_mod_savepoint(true, 2026072717, 'vimipad');
    }

    if ($oldversion < 2026072736) {
        $table = new xmldb_table('vimipad');
        $field = new xmldb_field(
            'lockmodeforlearners',
            XMLDB_TYPE_INTEGER,
            '1',
            null,
            XMLDB_NOTNULL,
            null,
            '0',
            'minrelations'
        );
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        upgrade_mod_savepoint(true, 2026072736, 'vimipad');
    }

    if ($oldversion < 2026072740) {
        // Membership integrity: the operation contract assumes at most one row
        // per (container, itemtype, item). Deduplicate any existing extras
        // (keeping the oldest row), then enforce the invariant with a unique
        // index replacing the previous non-unique one.
        $duplicates = $DB->get_records_sql(
            "SELECT MIN(id) AS keepid, containerid, itemtype, itemstableid
               FROM {vimipad_membership}
           GROUP BY containerid, itemtype, itemstableid
             HAVING COUNT(id) > 1"
        );
        foreach ($duplicates as $duplicate) {
            $DB->delete_records_select(
                'vimipad_membership',
                'containerid = :containerid AND itemtype = :itemtype
                    AND itemstableid = :itemstableid AND id <> :keepid',
                [
                    'containerid' => $duplicate->containerid,
                    'itemtype' => $duplicate->itemtype,
                    'itemstableid' => $duplicate->itemstableid,
                    'keepid' => $duplicate->keepid,
                ]
            );
        }

        $table = new xmldb_table('vimipad_membership');
        $oldindex = new xmldb_index('containerid-itemtype', XMLDB_INDEX_NOTUNIQUE, ['containerid', 'itemtype']);
        if ($dbman->index_exists($table, $oldindex)) {
            $dbman->drop_index($table, $oldindex);
        }
        $newindex = new xmldb_index(
            'containerid-itemtype-itemstableid',
            XMLDB_INDEX_UNIQUE,
            ['containerid', 'itemtype', 'itemstableid']
        );
        if (!$dbman->index_exists($table, $newindex)) {
            $dbman->add_index($table, $newindex);
        }

        upgrade_mod_savepoint(true, 2026072740, 'vimipad');
    }

    if ($oldversion < 2026072741) {
        // Layout change detection moves from a second-granular timestamp to a
        // strictly monotonic revision, so two saves within the same second can
        // no longer be missed by a polling client. Seed the revision from the
        // existing timestamp so in-flight client tokens (old timestamps) stay
        // comparable.
        $table = new xmldb_table('vimipad_layout');
        $field = new xmldb_field('layoutrevision', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'timemodified');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
            $DB->execute('UPDATE {vimipad_layout} SET layoutrevision = timemodified');
        }

        upgrade_mod_savepoint(true, 2026072741, 'vimipad');
    }

    if ($oldversion < 2026072742) {
        // Decouple the reference (model) solution from learner data: freeze it
        // as a JSON copy on the activity record, so it survives backups without
        // user info, privacy deletion of the source learner, and workspace
        // cleanup. Existing references are migrated by copying the snapshot
        // JSON of the currently marked snapshot.
        $table = new xmldb_table('vimipad');
        $field = new xmldb_field('referencemapjson', XMLDB_TYPE_TEXT, null, null, null, null, null, 'referencesnapshotid');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);

            $instances = $DB->get_records_select(
                'vimipad',
                'referencesnapshotid IS NOT NULL',
                [],
                '',
                'id, referencesnapshotid'
            );
            foreach ($instances as $instance) {
                $json = $DB->get_field('vimipad_snapshot', 'snapshotjson', ['id' => $instance->referencesnapshotid]);
                if ($json !== false && $json !== null && $json !== '') {
                    $DB->set_field('vimipad', 'referencemapjson', $json, ['id' => $instance->id]);
                }
            }
        }

        upgrade_mod_savepoint(true, 2026072742, 'vimipad');
    }

    if ($oldversion < 2026072743) {
        // Grade recipients are frozen at submission time (group / course
        // membership may change before grading). Legacy snapshots keep a null
        // cohort and fall back to resolving the current membership.
        $table = new xmldb_table('vimipad_snapshot');
        $field = new xmldb_field('cohortjson', XMLDB_TYPE_TEXT, null, null, null, null, null, 'status');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        upgrade_mod_savepoint(true, 2026072743, 'vimipad');
    }

    if ($oldversion < 2026072750) {
        // New activity setting: allow learners to mark journal entries as
        // private (hidden from teachers). Default 0 keeps every entry visible
        // to teachers, matching the new "teachers can always read the journal"
        // baseline. The journalentry.visibility encoding is now
        // 0=teacher-visible (default), 1=private; no data migration is needed.
        $table = new xmldb_table('vimipad');
        $field = new xmldb_field('journalallowprivate', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0', 'peerreviewmode');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        upgrade_mod_savepoint(true, 2026072750, 'vimipad');
    }

    if ($oldversion < 2026072775) {
        // Append-only layout history: past revisions can now replay with their
        // real node topology instead of a recomputed auto-layout. Each layout
        // save appends a row tagged with the workspace's semantic revision at
        // that moment, so a replay picks the layout that was current at (or
        // before) the revision being shown.
        $table = new xmldb_table('vimipad_layouthist');
        if (!$dbman->table_exists($table)) {
            $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
            $table->add_field('workspaceid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
            $table->add_field('profile', XMLDB_TYPE_CHAR, '64', null, XMLDB_NOTNULL, null, null);
            $table->add_field('revision', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('layoutjson', XMLDB_TYPE_TEXT, null, null, null, null, null);
            $table->add_field('modifiedby', XMLDB_TYPE_INTEGER, '10', null, null, null, null);
            $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $table->add_key('workspaceid', XMLDB_KEY_FOREIGN, ['workspaceid'], 'vimipad_workspace', ['id']);
            $table->add_index('workspaceid-profile-revision', XMLDB_INDEX_NOTUNIQUE, ['workspaceid', 'profile', 'revision']);
            $dbman->create_table($table);
        }

        upgrade_mod_savepoint(true, 2026072775, 'vimipad');
    }

    if ($oldversion < 2026122300) {
        // Two switches per activity for the cross-group rights. On by default,
        // so nobody who could look after groups before loses that.
        $table = new xmldb_table('vimipad');
        $field = new xmldb_field(
            'allowcrossgroupview',
            XMLDB_TYPE_INTEGER,
            '1',
            null,
            XMLDB_NOTNULL,
            null,
            '1',
            'lockmodeforlearners'
        );
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        $field = new xmldb_field(
            'allowcrossgroupedit',
            XMLDB_TYPE_INTEGER,
            '1',
            null,
            XMLDB_NOTNULL,
            null,
            '1',
            'allowcrossgroupview'
        );
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        upgrade_mod_savepoint(true, 2026122300, 'vimipad');
    }

    if ($oldversion < 2026122502) {
        // The dates of the activities appear in the calendar from now on. A task adds those
        // of the activities that exist already.
        $refreshtask = new \core\task\refresh_mod_calendar_events_task();
        $refreshtask->set_custom_data(['plugins' => ['vimipad']]);
        \core\task\manager::queue_adhoc_task($refreshtask, true);
        upgrade_mod_savepoint(true, 2026122502, 'vimipad');
    }

    if ($oldversion < 2026122902) {
        // A submission that was opened again is no submission any more, not even in the lists.
        $DB->set_field_select('vimipad_workspace', 'submittedsnapshotid', null, 'locked = 0 AND submittedsnapshotid IS NOT NULL');
        upgrade_mod_savepoint(true, 2026122902, 'vimipad');
    }

    if ($oldversion < 2026123000) {
        // The gradebook can refuse a grade, for example because it is locked. Until it has it, grading is not done.
        $table = new xmldb_table('vimipad_snapshot');
        $field = new xmldb_field('gradepending', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0', 'cohortjson');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_mod_savepoint(true, 2026123000, 'vimipad');
    }

    if ($oldversion < 2026123001) {
        // The history of a map as one sequence: where a step came from, and what belongs together.
        foreach (['vimipad_operation' => 'payloadjson', 'vimipad_layouthist' => 'layoutjson'] as $name => $after) {
            $table = new xmldb_table($name);
            $field = new xmldb_field('origin', XMLDB_TYPE_CHAR, '16', null, XMLDB_NOTNULL, null, 'edit', $after);
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
            $field = new xmldb_field('batch', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'origin');
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }

        // The layouts are kept without a limit from now on, most of them as a change only.
        $table = new xmldb_table('vimipad_layouthist');
        $field = new xmldb_field('isdelta', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0', 'layoutjson');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        // There were at most 400 of them. A history that is full has lost its beginning, which is to be said.
        $table = new xmldb_table('vimipad_layout');
        $field = new xmldb_field('historyfrom', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'layoutrevision');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
            $full = $DB->get_recordset_sql(
                'SELECT workspaceid, profile, MIN(id) AS firstid
                   FROM {vimipad_layouthist}
               GROUP BY workspaceid, profile
                 HAVING COUNT(id) >= 400'
            );
            foreach ($full as $row) {
                $DB->set_field('vimipad_layout', 'historyfrom', $row->firstid, [
                    'workspaceid' => $row->workspaceid, 'profile' => $row->profile,
                ]);
            }
            $full->close();
        }

        // A state is a revision of the content and a layout. Two states can differ in the layout only.
        $table = new xmldb_table('vimipad_snapshot');
        $field = new xmldb_field('layouthistid', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'revision');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        // States that somebody keeps while working. They have a table of their own, so that
        // nothing that looks for submissions can come upon them.
        $table = new xmldb_table('vimipad_savepoint');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field('workspaceid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_field('revision', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_field('layouthistid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('statejson', XMLDB_TYPE_TEXT, null, null, XMLDB_NOTNULL);
        $table->add_field('requestid', XMLDB_TYPE_CHAR, '40', null, XMLDB_NOTNULL);
        $table->add_field('createdby', XMLDB_TYPE_INTEGER, '10');
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('workspaceid', XMLDB_KEY_FOREIGN, ['workspaceid'], 'vimipad_workspace', ['id']);
        $table->add_index('workspaceid-requestid', XMLDB_INDEX_UNIQUE, ['workspaceid', 'requestid']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        upgrade_mod_savepoint(true, 2026123001, 'vimipad');
    }

    return true;
}
