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

namespace mod_vimipad;

use backup;
use backup_controller;
use backup_setting;
use restore_controller;
use restore_dbops;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');

/**
 * Backup and restore tests for mod_vimipad.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \backup_vimipad_activity_structure_step
 * @covers     \restore_vimipad_activity_structure_step
 */
final class backup_restore_test extends \advanced_testcase {
    /**
     * Back up a course and restore it into a fresh course.
     *
     * @param \stdClass $course The source course.
     * @param bool $userdata Whether to include user data.
     * @param callable|null $change Changes the file with the activity in between.
     * @return int The new course id.
     */
    private function backup_and_restore(\stdClass $course, bool $userdata, ?callable $change = null): int {
        global $USER, $CFG;

        $CFG->backup_file_logger_level = backup::LOG_NONE;

        $bc = new backup_controller(
            backup::TYPE_1COURSE,
            $course->id,
            backup::FORMAT_MOODLE,
            backup::INTERACTIVE_NO,
            backup::MODE_IMPORT,
            $USER->id
        );
        $bc->get_plan()->get_setting('users')->set_status(backup_setting::NOT_LOCKED);
        $bc->get_plan()->get_setting('users')->set_value($userdata);
        $backupid = $bc->get_backupid();
        $bc->execute_plan();
        $bc->destroy();
        if ($change !== null) {
            $files = glob(make_backup_temp_directory($backupid) . '/activities/vimipad_*/vimipad.xml');
            $this->assertCount(1, $files);
            file_put_contents($files[0], $change(file_get_contents($files[0])));
        }

        $newcourseid = restore_dbops::create_new_course(
            $course->fullname,
            $course->shortname . '_r',
            $course->category
        );
        $rc = new restore_controller(
            $backupid,
            $newcourseid,
            backup::INTERACTIVE_NO,
            backup::MODE_GENERAL,
            $USER->id,
            backup::TARGET_NEW_COURSE
        );
        $rc->get_plan()->get_setting('users')->set_status(backup_setting::NOT_LOCKED);
        $rc->get_plan()->get_setting('users')->set_value($userdata);
        $this->assertTrue($rc->execute_precheck());
        $rc->execute_plan();
        $rc->destroy();

        return $newcourseid;
    }

    /**
     * A map with nodes, a relation and a snapshot survives backup and restore.
     *
     * @return void
     */
    public function test_backup_restore_roundtrip(): void {
        global $DB, $USER;

        $this->resetAfterTest();
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $instance = $this->getDataGenerator()->create_module(
            'vimipad',
            ['course' => $course->id, 'name' => 'Source map', 'collaborationmode' => 0]
        );

        $now = time();
        $workspaceid = $DB->insert_record('vimipad_workspace', (object) [
            'vimipadid' => $instance->id, 'userid' => $USER->id, 'groupid' => null,
            'currentrevision' => 2, 'locked' => 0, 'timecreated' => $now, 'timemodified' => $now,
        ]);
        $DB->insert_record('vimipad_node', (object) [
            'workspaceid' => $workspaceid, 'stableid' => 'node_aaaaaaaaaaaa', 'type' => 'concept',
            'label' => 'Energy', 'contentformat' => FORMAT_HTML, 'createdby' => $USER->id,
            'modifiedby' => $USER->id, 'timecreated' => $now, 'timemodified' => $now, 'deleted' => 0,
        ]);
        $DB->insert_record('vimipad_node', (object) [
            'workspaceid' => $workspaceid, 'stableid' => 'node_bbbbbbbbbbbb', 'type' => 'concept',
            'label' => 'Motion', 'contentformat' => FORMAT_HTML, 'createdby' => $USER->id,
            'modifiedby' => $USER->id, 'timecreated' => $now, 'timemodified' => $now, 'deleted' => 0,
        ]);
        $DB->insert_record('vimipad_relation', (object) [
            'workspaceid' => $workspaceid, 'stableid' => 'rel_cccccccccccc',
            'sourceid' => 'node_aaaaaaaaaaaa', 'targetid' => 'node_bbbbbbbbbbbb',
            'type' => 'isform', 'label' => 'is a form of', 'direction' => 1,
            'createdby' => $USER->id, 'modifiedby' => $USER->id,
            'timecreated' => $now, 'timemodified' => $now, 'deleted' => 0,
        ]);
        // Two layout-history rows, so the topology-in-replay data survives backup.
        $DB->insert_record('vimipad_layouthist', (object) [
            'workspaceid' => $workspaceid, 'profile' => 'conceptmap', 'revision' => 1,
            'layoutjson' => '{"v":1,"pos":{"node_aaaaaaaaaaaa":{"x":10,"y":10}}}',
            'modifiedby' => $USER->id, 'timecreated' => $now,
        ]);
        $DB->insert_record('vimipad_layouthist', (object) [
            'workspaceid' => $workspaceid, 'profile' => 'conceptmap', 'revision' => 2,
            'layoutjson' => '{"v":1,"pos":{"node_aaaaaaaaaaaa":{"x":90,"y":90}}}',
            'modifiedby' => $USER->id, 'timecreated' => $now,
        ]);
        $snapshotid = $DB->insert_record('vimipad_snapshot', (object) [
            'workspaceid' => $workspaceid, 'revision' => 2, 'snapshotjson' => '{"nodes":2}',
            'submittedby' => $USER->id, 'status' => 1, 'timecreated' => $now,
        ]);
        $DB->update_record('vimipad_workspace', (object) [
            'id' => $workspaceid, 'submittedsnapshotid' => $snapshotid, 'locked' => 1,
        ]);
        $DB->insert_record('vimipad_annotation', (object) [
            'snapshotid' => $snapshotid, 'targettype' => 'node', 'targetstableid' => 'node_aaaaaaaaaaaa',
            'commenttext' => 'Good starting point', 'commentformat' => FORMAT_HTML,
            'userid' => $USER->id, 'timecreated' => $now, 'timemodified' => $now,
        ]);

        // Activity configuration that must survive a restore.
        $DB->update_record('vimipad', (object) [
            'id' => $instance->id, 'grade' => 55,
            'completionsubmit' => 1, 'completionminnodes' => 3, 'completiongraded' => 1,
            'referencesnapshotid' => $snapshotid,
            'matchmode' => 1,
            'activescorers' => 'reference,structure',
            'peerreviewmode' => 1,
            'peerreviewcount' => 3,
            'journalallowprivate' => 1,
            'requiredconcepts' => "Cell\nDNA",
            'forbiddenconcepts' => 'virus',
            'allowedrelationtypes' => 'contains',
            'minnodes' => 4,
            'minrelations' => 2,
            'lockmodeforlearners' => 1,
            'allowcrossgroupview' => 0,
            'allowcrossgroupedit' => 0,
        ]);
        // A grade (referencing the snapshot) and a journal entry.
        $DB->insert_record('vimipad_grade', (object) [
            'vimipadid' => $instance->id, 'userid' => $USER->id, 'grade' => 42.0,
            'feedback' => 'Well structured', 'feedbackformat' => FORMAT_PLAIN,
            'snapshotid' => $snapshotid, 'grader' => $USER->id,
            'timecreated' => $now, 'timemodified' => $now,
        ]);
        $DB->insert_record('vimipad_journalentry', (object) [
            'workspaceid' => $workspaceid, 'userid' => $USER->id, 'revisionref' => null,
            'entrytext' => 'My reflection', 'entryformat' => FORMAT_PLAIN, 'visibility' => 1,
            'timecreated' => $now, 'timemodified' => $now,
        ]);
        // A peer review that must survive with its reviewer remapped.
        $reviewer = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $DB->insert_record('vimipad_peerreview', (object) [
            'snapshotid' => $snapshotid, 'reviewerid' => $reviewer->id, 'status' => 1,
            'score' => 0.8, 'reviewcomment' => 'Peer feedback survives.', 'commentformat' => FORMAT_PLAIN,
            'timeallocated' => $now, 'timemodified' => $now,
        ]);

        $newcourseid = $this->backup_and_restore($course, true);

        $newinstances = $DB->get_records('vimipad', ['course' => $newcourseid]);
        $this->assertCount(1, $newinstances);
        $newinstance = reset($newinstances);

        $newworkspaces = $DB->get_records('vimipad_workspace', ['vimipadid' => $newinstance->id]);
        $this->assertCount(1, $newworkspaces);
        $newworkspace = reset($newworkspaces);
        $this->assertSame(2, (int) $newworkspace->currentrevision);

        $this->assertSame(2, $DB->count_records('vimipad_node', ['workspaceid' => $newworkspace->id]));
        $this->assertSame(1, $DB->count_records('vimipad_relation', ['workspaceid' => $newworkspace->id]));

        // The append-only layout history survives the roundtrip (topology in replay).
        $newhist = $DB->get_records(
            'vimipad_layouthist',
            ['workspaceid' => $newworkspace->id, 'profile' => 'conceptmap'],
            'revision ASC'
        );
        $this->assertCount(2, $newhist);
        $newhist = array_values($newhist);
        $this->assertSame(1, (int) $newhist[0]->revision);
        $this->assertSame(2, (int) $newhist[1]->revision);
        $this->assertStringContainsString('"x":90', $newhist[1]->layoutjson);

        $rel = $DB->get_record('vimipad_relation', ['workspaceid' => $newworkspace->id]);
        $this->assertSame('node_aaaaaaaaaaaa', $rel->sourceid);
        $this->assertSame('node_bbbbbbbbbbbb', $rel->targetid);

        $newsnapshots = $DB->get_records('vimipad_snapshot', ['workspaceid' => $newworkspace->id]);
        $this->assertCount(1, $newsnapshots);
        $newsnapshot = reset($newsnapshots);
        $this->assertEquals($newsnapshot->id, $newworkspace->submittedsnapshotid);

        // The reference snapshot pointer is remapped to the restored snapshot.
        $this->assertEquals($newsnapshot->id, $newinstance->referencesnapshotid);

        // Assessment and peer-review settings survive the restore.
        $this->assertSame(1, (int) $newinstance->matchmode);
        $this->assertSame('reference,structure', $newinstance->activescorers);
        $this->assertSame(1, (int) $newinstance->lockmodeforlearners);
        // Both default to 1, so a 0 can only come from the backup.
        $this->assertSame(0, (int) $newinstance->allowcrossgroupview);
        $this->assertSame(0, (int) $newinstance->allowcrossgroupedit);
        $this->assertSame(1, (int) $newinstance->peerreviewmode);
        $this->assertSame(3, (int) $newinstance->peerreviewcount);
        $this->assertSame(1, (int) $newinstance->journalallowprivate);
        $this->assertSame("Cell\nDNA", $newinstance->requiredconcepts);
        $this->assertSame('virus', $newinstance->forbiddenconcepts);
        $this->assertSame('contains', $newinstance->allowedrelationtypes);
        $this->assertSame(4, (int) $newinstance->minnodes);
        $this->assertSame(2, (int) $newinstance->minrelations);

        // The peer review is restored against the new snapshot with a real reviewer.
        $newreviews = $DB->get_records('vimipad_peerreview', ['snapshotid' => $newsnapshot->id]);
        $this->assertCount(1, $newreviews);
        $newreview = reset($newreviews);
        $this->assertSame('Peer feedback survives.', $newreview->reviewcomment);
        $this->assertEqualsWithDelta(0.8, (float) $newreview->score, 0.0001);
        $this->assertGreaterThan(0, (int) $newreview->reviewerid);

        $this->assertSame(1, $DB->count_records('vimipad_annotation', ['snapshotid' => $newsnapshot->id]));

        // Activity configuration survived.
        $this->assertSame(55, (int) $newinstance->grade);
        $this->assertSame(1, (int) $newinstance->completionsubmit);
        $this->assertSame(3, (int) $newinstance->completionminnodes);
        $this->assertSame(1, (int) $newinstance->completiongraded);

        // The grade was restored and its snapshot reference remapped.
        $newgrades = $DB->get_records('vimipad_grade', ['vimipadid' => $newinstance->id]);
        $this->assertCount(1, $newgrades);
        $newgrade = reset($newgrades);
        $this->assertEquals(42.0, (float) $newgrade->grade);
        $this->assertEquals($newsnapshot->id, (int) $newgrade->snapshotid);

        // The journal entry was restored.
        $this->assertSame(
            1,
            $DB->count_records('vimipad_journalentry', ['workspaceid' => $newworkspace->id])
        );
    }

    /**
     * The history and the states in it lead to the same maps after a restore, under other ids.
     *
     * @return void
     */
    public function test_history_and_states(): void {
        global $DB;

        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $instance = $gen->create_module('vimipad', ['course' => $course->id]);
        $learner = $gen->create_and_enrol($course, 'student');
        $this->setUser($learner);
        $context = \context_module::instance($instance->cmid);
        $workspaces = new \mod_vimipad\local\service\workspace_service();
        $workspace = $workspaces->get_or_create_for_user($instance, $context, (int) $learner->id);
        $wsid = (int) $workspace->id;
        $states = new \mod_vimipad\local\service\savepoint_service();
        $make = static fn(
            int $base,
            string $id
        ) => \mod_vimipad\external\apply_operation::execute($instance->cmid, $wsid, $base, 'node_create', json_encode(
            ['stableid' => $id, 'type' => 'concept', 'label' => $id]
        ));
        $save = static fn(array $layout) => \mod_vimipad\external\save_layout::execute(
            $instance->cmid,
            $wsid,
            json_encode(['v' => 1] + $layout),
            '',
            'merge'
        );
        $keep = static function (string $request) use ($DB, $states, $wsid, $learner): void {
            $fresh = $DB->get_record('vimipad_workspace', ['id' => $wsid]);
            $states->keep($fresh, 'conceptmap', (int) $learner->id, $states::position($fresh, 'conceptmap'), $request);
        };
        [$a, $b] = ['node_aaaaaaaaaaaa', 'node_bbbbbbbbbbbb'];
        $make(0, $a);
        $save(['pos' => [$a => ['x' => 1, 'y' => 1]]]);
        $keep('one');
        $make(1, $b);
        $save(['pos' => [$b => ['x' => 9, 'y' => 9]], 'route' => ['rel_aaaaaaaaaaaa' => [
            'a' => ['x' => 1, 'y' => 1], 'b' => ['x' => 9, 'y' => 9], 'p' => [['x' => 5, 'y' => 0]],
        ]]]);
        $save(['pos' => [$a => ['x' => 3, 'y' => 1]]]);
        $keep('two');
        (new \mod_vimipad\local\service\snapshot_service())->create_submission($instance, $workspace, $context, (int) $learner->id);
        $films = static function (\stdClass $instance) use ($DB, $states): array {
            $workspace = $DB->get_record('vimipad_workspace', ['vimipadid' => $instance->id], '*', MUST_EXIST);
            $cmid = (int) get_coursemodule_from_instance('vimipad', $instance->id)->id;
            $out = [];
            foreach ($states->states((int) $workspace->id, 'conceptmap') as $state) {
                $film = \mod_vimipad\external\get_history::execute($cmid, (int) $workspace->id, 'start', $state->key);
                $steps = array_map(static fn(array $step): array => array_diff_key($step, ['actor' => 1]), $film['steps']);
                $out[] = [
                    $state->submission,
                    $state->number,
                    $state->revision,
                    $film['begin']['lastjson'],
                    $film['begin']['layoutgap'],
                    $steps,
                ];
            }
            return $out;
        };
        $this->setAdminUser();
        $before = $films($instance);
        $this->assertCount(3, $before);
        $copy = static fn(int $courseid): \stdClass => $DB->get_record('vimipad', ['course' => $courseid], '*', MUST_EXIST);
        $this->assertEquals($before, $films($copy($this->backup_and_restore($course, true))));

        // A backup of a former version has neither states nor a word about gaps. With 400 layouts there was one.
        $old = static fn(string $xml): string => preg_replace(
            ['~<savepoints>.*?</savepoints>~s', '~<historyfrom>.*?</historyfrom>~', '~<(layouthistid|origin|batch)>.*?</\\1>~'],
            '',
            $xml
        );
        $former = $copy($this->backup_and_restore($course, true, $old));
        $this->assertCount(1, $films($former));
        $this->assertFalse($films($former)[0][4]);
        $row = [
            'workspaceid' => $wsid,
            'profile' => 'conceptmap',
            'revision' => 2,
            'layoutjson' => '{"v":1,"pos":{}}',
            'timecreated' => 1,
        ];
        $DB->insert_records('vimipad_layouthist', array_fill(0, 400, (object) $row));
        $this->assertTrue($films($copy($this->backup_and_restore($course, true, $old)))[0][4]);
        $this->assertSame(0, $DB->count_records('vimipad_savepoint', ['workspaceid' => $DB->get_field('vimipad_workspace', 'id', [
            'vimipadid' => $former->id,
        ])]));
    }

    /**
     * Backup without user info restores the activity but no user content.
     *
     * @return void
     */
    public function test_backup_without_userinfo(): void {
        global $DB, $USER;

        $this->resetAfterTest();
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $instance = $this->getDataGenerator()->create_module('vimipad', ['course' => $course->id]);

        $now = time();
        $DB->insert_record('vimipad_workspace', (object) [
            'vimipadid' => $instance->id, 'userid' => $USER->id, 'groupid' => null,
            'currentrevision' => 0, 'locked' => 0, 'timecreated' => $now, 'timemodified' => $now,
        ]);

        $newcourseid = $this->backup_and_restore($course, false);

        $newinstances = $DB->get_records('vimipad', ['course' => $newcourseid]);
        $this->assertCount(1, $newinstances);
        $newinstance = reset($newinstances);

        $this->assertSame(0, $DB->count_records('vimipad_workspace', ['vimipadid' => $newinstance->id]));
    }

    /**
     * Take care that no database happens to hand the elements of a map out as they were made.
     *
     * The stable ids are given so that sorting by them, which is what MariaDB does with the
     * index on them, puts the elements the other way round. Every row is written again, the
     * first one last, and so PostgreSQL finds them the other way round as well.
     *
     * @param int $workspaceid The map.
     * @param bool $rename Whether to give new stable ids, too.
     * @return void
     */
    private function shuffle_rows(int $workspaceid, bool $rename): void {
        global $DB;
        $new = [];
        foreach (['node', 'relation', 'container'] as $kind) {
            $ids = $DB->get_records_menu("vimipad_$kind", ['workspaceid' => $workspaceid], 'id DESC', 'id, stableid');
            foreach (array_keys($ids) as $place => $id) {
                if ($rename) {
                    $new[$ids[$id]] = $kind . '_' . str_repeat(chr(ord('a') + $place), 12);
                    $DB->set_field("vimipad_$kind", 'stableid', $new[$ids[$id]], ['id' => $id]);
                }
                $DB->set_field("vimipad_$kind", 'deleted', 0, ['id' => $id]);
            }
        }
        if (!$rename) {
            return;
        }
        foreach ($DB->get_records('vimipad_relation', ['workspaceid' => $workspaceid]) as $relation) {
            $relation->sourceid = $new[$relation->sourceid];
            $relation->targetid = $new[$relation->targetid];
            $DB->update_record('vimipad_relation', $relation);
        }
        foreach ($DB->get_records('vimipad_layout', ['workspaceid' => $workspaceid]) as $layout) {
            $layout->layoutjson = strtr($layout->layoutjson, $new);
            $DB->update_record('vimipad_layout', $layout);
        }
    }

    /**
     * The submission of a group comes back with its group, its members and its grade.
     */
    public function test_group_submission_survives(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $instance = $gen->create_module('vimipad', [
            'course' => $course->id, 'collaborationmode' => 1, 'groupmode' => SEPARATEGROUPS, 'grade' => 100,
        ]);
        $context = \context_module::instance($instance->cmid);
        $group = $gen->create_group(['courseid' => $course->id, 'name' => 'Otters']);
        $members = [];
        foreach ([1, 2] as $number) {
            $members[$number] = (int) $gen->create_and_enrol($course, 'student')->id;
            $gen->create_group_member(['groupid' => $group->id, 'userid' => $members[$number]]);
        }
        $service = new \mod_vimipad\local\service\workspace_service();
        $workspace = $service->get_or_create_for_group($instance, (int) $group->id);
        (new \mod_vimipad\local\service\import_service())->import_json(json_encode([
            'generator' => 'mod_vimipad', 'formatversion' => 1, 'data' => [
                'nodes' => [
                    ['stableid' => 'a', 'label' => 'A', 'metadatajson' => '{"shape":"ellipse"}'],
                    ['stableid' => 'b', 'label' => 'B'], ['stableid' => 'd', 'label' => 'D'],
                ],
                'relations' => [
                    ['stableid' => 'r', 'sourceid' => 'a', 'targetid' => 'b', 'label' => 'to', 'direction' => 1],
                    ['stableid' => 's', 'sourceid' => 'b', 'targetid' => 'd', 'label' => 'from', 'direction' => 2],
                ],
                'containers' => [
                    ['stableid' => 'c', 'label' => 'Box', 'geometryjson' => '{"x":0,"y":0,"w":300,"h":200}'],
                    ['stableid' => 'e', 'label' => 'Far', 'geometryjson' => '{"x":900,"y":0,"w":300,"h":200}'],
                ],
                'memberships' => [['containerstableid' => 'c', 'itemtype' => 'node', 'itemstableid' => 'a']],
                'layout' => ['v' => 1, 'pos' => ['a' => ['x' => 10, 'y' => 20]], 'size' => ['a' => ['w' => 90, 'h' => 40]]],
            ],
        ]), $workspace, $members[1]);
        $this->shuffle_rows((int) $workspace->id, true);
        $snapshot = (new \mod_vimipad\local\service\snapshot_service())
            ->create_submission(
                $instance,
                $service->find_for_group($instance, (int) $group->id),
                $context,
                $members[1]
            )['snapshot'];
        (new \mod_vimipad\local\service\grading_service())->save_grade(
            $instance,
            $service->find_for_group($instance, (int) $group->id),
            (int) $snapshot->id,
            70.0,
            'Well done',
            FORMAT_PLAIN,
            2
        );
        $DB->set_field('vimipad_snapshot', 'gradepending', 1, ['id' => $snapshot->id]);

        $newcourseid = $this->backup_and_restore($course, true);
        $restored = $DB->get_record('vimipad', ['course' => $newcourseid], '*', MUST_EXIST);
        $newgroup = $DB->get_record('groups', ['courseid' => $newcourseid, 'name' => 'Otters'], '*', MUST_EXIST);
        $newworkspace = $DB->get_record('vimipad_workspace', ['vimipadid' => $restored->id], '*', MUST_EXIST);
        $this->assertEquals($newgroup->id, $newworkspace->groupid);
        $this->assertNull($newworkspace->userid);
        $newsnapshot = $DB->get_record('vimipad_snapshot', ['workspaceid' => $newworkspace->id], '*', MUST_EXIST);
        $this->assertEquals([$newsnapshot->id, 1], [$newworkspace->submittedsnapshotid, $newsnapshot->gradepending]);
        $this->assertEqualsCanonicalizing($members, array_map('intval', json_decode($newsnapshot->cohortjson, true)));
        $grades = $DB->get_records('vimipad_grade', ['vimipadid' => $restored->id]);
        $this->assertEqualsCanonicalizing($members, array_map('intval', array_column($grades, 'userid')));
        foreach ($grades as $grade) {
            $this->assertEquals([70, 'Well done', $newsnapshot->id], [$grade->grade, $grade->feedback, $grade->snapshotid]);
        }
        // The map itself is the same, positions, sizes and memberships included.
        $value = function (int $id): array {
            $map = \mod_vimipad\api\map::current_value($id, 'conceptmap');
            unset($map['metadata']);
            return json_decode(json_encode($map), true);
        };
        $id = (int) $newworkspace->id;
        $map = $value((int) $workspace->id);
        $this->shuffle_rows($id, false);
        $this->assertSame($map, $value($id));
        // The elements stand as they were made, here, there, in what was handed in, and for the editor.
        $state = $service->get_state($id);
        $frozen = json_decode($newsnapshot->snapshotjson, true);
        foreach (['nodes' => ['A', 'B', 'D'], 'relations' => ['to', 'from'], 'containers' => ['Box', 'Far']] as $kind => $labels) {
            $this->assertSame($labels, array_column($map[$kind], 'label'));
            $this->assertSame($labels, array_column($frozen[$kind], 'label'));
            $this->assertSame($labels, array_column($state[$kind], 'label'));
        }
        $this->assertSame($snapshot->snapshotjson, $newsnapshot->snapshotjson);
        $this->assertSame([8, 8], [(int) $newsnapshot->revision, $map['revision']]);
        $this->assertSame([['container_bbbbbbbbbbbb', 'node_cccccccccccc']], array_map(
            fn(array $member): array => [$member['containerstableid'], $member['itemstableid']],
            $map['memberships']
        ));

        // The comparison sees every real difference.
        $changes = [
            ['vimipad_node', 'label', 'X', 'label'],
            ['vimipad_node', 'metadatajson', '{"shape":"diamond"}', 'metadatajson'],
            ['vimipad_node', 'stableid', 'node_eeeeeeeeeeee', 'stableid'],
            ['vimipad_relation', 'targetid', 'node_cccccccccccc', 'targetid'],
            ['vimipad_relation', 'direction', 0, 'direction'],
            ['vimipad_container', 'geometryjson', '{"x":500,"y":500,"w":9,"h":9}', 'geometryjson'],
            ['vimipad_layout', 'layoutjson', '{"v":1,"pos":{},"size":{}}', 'layoutjson'],
        ];
        foreach ($changes as [$table, $field, $new, $name]) {
            $row = $DB->get_records($table, ['workspaceid' => $id], 'id ASC', '*', 0, 1);
            $row = reset($row);
            $DB->set_field($table, $field, $new, ['id' => $row->id]);
            $this->assertNotEquals($map, $value($id), "$table: $name");
            $DB->set_field($table, $field, $row->$field, ['id' => $row->id]);
            $this->assertSame($map, $value($id), "$table: $name");
        }
        // Another order of the elements is another map, too: it is what is drawn on top.
        [$first, $second] = array_values($DB->get_records('vimipad_node', ['workspaceid' => $id], 'id ASC', '*', 0, 2));
        $DB->delete_records('vimipad_node', ['id' => $first->id]);
        $DB->insert_record('vimipad_node', $first);
        $this->assertNotEquals($map, $value($id));
    }

    /**
     * Whatever belongs to a submission comes along: annotations, reviews, drafts, the
     * journal and the lock on submitting. A filled in rubric that is not part of the backup
     * leaves no loose end, and persons who are not either become nobody.
     *
     * @return void
     */
    public function test_everything_around_a_submission(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $student = (int) $generator->create_and_enrol($course, 'student')->id;
        $instance = $generator->create_module('vimipad', ['course' => $course->id]);
        $maps = $generator->get_plugin_generator('mod_vimipad');
        $workspace = $maps->create_workspace($instance, $student, [['stableid' => 'node_aaaaaaaaaaaa', 'label' => 'A']], true);
        $snapshot = (int) $workspace->snapshotid;
        $DB->set_field('vimipad', 'referencesnapshotid', $snapshot, ['id' => $instance->id]);
        $maps->create_grade($instance, $student, ['grade' => 5, 'snapshotid' => $snapshot, 'grader' => 2]);
        $rows = [
            'vimipad_annotation' => ['snapshotid' => $snapshot, 'userid' => 2, 'targettype' => 'map', 'targetstableid' => '',
                'commenttext' => 'Look here', 'commentformat' => FORMAT_PLAIN, 'timecreated' => 1, 'timemodified' => 1],
            'vimipad_aifeedback' => ['snapshotid' => $snapshot, 'graderid' => 2, 'drafttext' => 'Draft', 'timecreated' => 1,
                'timemodified' => 1],
            'vimipad_peerreview' => ['snapshotid' => $snapshot, 'reviewerid' => 2, 'status' => 1, 'score' => 3,
                'reviewcomment' => 'Nice', 'timeallocated' => 1, 'timemodified' => 1],
            'vimipad_gradeinstance' => ['snapshotid' => $snapshot, 'raterid' => 2, 'instanceid' => 999999, 'timemodified' => 1],
            'vimipad_journalentry' => ['workspaceid' => $workspace->id, 'userid' => $student, 'entrytext' => 'Today',
                'entryformat' => FORMAT_PLAIN, 'visibility' => 1, 'revision' => 1, 'timecreated' => 1, 'timemodified' => 1],
        ];
        foreach ($rows as $table => $row) {
            $DB->insert_record($table, (object) $row);
        }

        $newcourseid = $this->backup_and_restore($course, true);
        $restored = $DB->get_record('vimipad', ['course' => $newcourseid], '*', MUST_EXIST);
        $newworkspace = $DB->get_record('vimipad_workspace', ['vimipadid' => $restored->id], '*', MUST_EXIST);
        $newsnapshot = (int) $DB->get_field('vimipad_snapshot', 'id', ['workspaceid' => $newworkspace->id], MUST_EXIST);
        $this->assertNotSame($snapshot, $newsnapshot);
        $this->assertEquals($newsnapshot, $restored->referencesnapshotid);
        $this->assertEquals($newsnapshot, $DB->get_field('vimipad_grade', 'snapshotid', ['vimipadid' => $restored->id]));
        $this->assertSame('Look here', $DB->get_field('vimipad_annotation', 'commenttext', ['snapshotid' => $newsnapshot]));
        $this->assertSame('Draft', $DB->get_field('vimipad_aifeedback', 'drafttext', ['snapshotid' => $newsnapshot]));
        $this->assertSame('Nice', $DB->get_field('vimipad_peerreview', 'reviewcomment', ['snapshotid' => $newsnapshot]));
        $this->assertSame('Today', $DB->get_field('vimipad_journalentry', 'entrytext', ['workspaceid' => $newworkspace->id]));
        $this->assertFalse($DB->record_exists('vimipad_gradeinstance', ['snapshotid' => $newsnapshot]));
    }

    /**
     * Texts come back as they were. An element without a usable id of its own, which only a
     * changed file can have, is left out instead of making the whole map unreadable or ending
     * the restore.
     *
     * @return void
     */
    public function test_unusual_texts_and_broken_elements(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $student = (int) $generator->create_and_enrol($course, 'student')->id;
        $instance = $generator->create_module('vimipad', ['course' => $course->id]);
        $maps = $generator->get_plugin_generator('mod_vimipad');
        $workspace = $maps->create_workspace($instance, $student, [
            ['stableid' => 'node_aaaaaaaaaaaa', 'label' => 'a<b'],
            ['stableid' => 'node_bbbbbbbbbbbb', 'label' => '<script>x</script>', 'type' => 'is a'],
            ['stableid' => 'node_<b>', 'label' => 'Broken'],
        ]);
        $relation = ['sourceid' => 'node_aaaaaaaaaaaa', 'targetid' => 'node_bbbbbbbbbbbb'];
        $maps->create_relation($workspace, $relation + ['stableid' => 'rel_aaaaaaaaaaaa', 'label' => '<=']);
        $maps->create_relation($workspace, $relation + ['stableid' => 'rel "x"', 'label' => 'Broken']);
        foreach (['cont_aaaaaaaaaaaa' => 'x > y', '<c>' => 'Broken'] as $id => $label) {
            $container = $maps->create_container($workspace, ['stableid' => $id, 'label' => $label]);
            $maps->create_membership($container, ['itemstableid' => 'node_aaaaaaaaaaaa']);
        }

        $twice = static function (string $xml): string {
            foreach (['node', 'relation', 'container'] as $kind) {
                $copy = static fn(array $match): string => $match[0] . preg_replace(
                    ['~ id="\d+"~', '~<label>.*?</label>~s'],
                    [' id="99999"', '<label>Twice</label>'],
                    $match[0],
                    1
                );
                $xml = preg_replace_callback("~<$kind id=.*?</$kind>~s", $copy, $xml, 1, $count);
                self::assertSame(1, $count);
            }
            return $xml;
        };
        $newcourseid = $this->backup_and_restore($course, true, $twice);
        $restored = $DB->get_record('vimipad', ['course' => $newcourseid], '*', MUST_EXIST);
        $cmid = (int) get_coursemodule_from_instance('vimipad', $restored->id)->id;
        $map = \core_external\external_api::clean_returnvalue(
            external\get_workspace::execute_returns(),
            external\get_workspace::execute($cmid, 0, $student)
        );
        $this->assertSame(['a<b', '<script>x</script>'], array_column($map['nodes'], 'label'));
        $this->assertSame(['concept', 'is a'], array_column($map['nodes'], 'type'));
        $this->assertSame(['<='], array_column($map['relations'], 'label'));
        $this->assertSame(['x > y'], array_column($map['containers'], 'label'));
        $this->assertSame(1, $DB->count_records_sql(
            'SELECT COUNT(1) FROM {vimipad_membership} m JOIN {vimipad_container} c ON c.id = m.containerid
              WHERE c.workspaceid = ?',
            [$map['workspaceid']]
        ));
        $log = $DB->get_fieldset_select('backup_logs', 'message', "message LIKE '%no id of its own%'");
        $this->assertCount(6, $log);
    }
}
