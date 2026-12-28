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

/**
 * Basic lifecycle tests for mod_vimipad.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_vimipad_generator
 * @covers     ::vimipad_supports
 * @covers     ::vimipad_prepare_scorer_fields
 * @covers     ::vimipad_add_instance
 * @covers     ::vimipad_update_instance
 * @covers     ::vimipad_normalise_profile
 * @covers     ::vimipad_enforce_group_consistency
 * @covers     ::vimipad_prepare_completion_fields
 * @covers     ::vimipad_get_coursemodule_info
 * @covers     ::vimipad_delete_instance
 * @covers     ::vimipad_grade_item_update
 * @covers     ::vimipad_grade_item_delete
 * @covers     ::vimipad_get_user_grades
 * @covers     ::vimipad_update_grades
 * @covers     ::mod_vimipad_status_checks
 */
final class lib_test extends \advanced_testcase {
    /**
     * An instance can be created via the generator and appears in the course.
     *
     * @return void
     */
    public function test_create_instance(): void {
        global $DB;
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $instance = $this->getDataGenerator()->create_module('vimipad', [
            'course' => $course->id,
            'name' => 'Testmap',
        ]);

        $this->assertTrue($DB->record_exists('vimipad', ['id' => $instance->id]));
        $record = $DB->get_record('vimipad', ['id' => $instance->id]);
        $this->assertSame('Testmap', $record->name);
        $this->assertSame('conceptmap', $record->defaultprofile);

        $cm = get_coursemodule_from_instance('vimipad', $instance->id);
        $this->assertNotEmpty($cm);
    }

    /**
     * Deleting an instance removes the record.
     *
     * @return void
     */
    public function test_delete_instance(): void {
        global $DB;
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $instance = $this->getDataGenerator()->create_module('vimipad', ['course' => $course->id]);

        $this->assertTrue(vimipad_delete_instance($instance->id));
        $this->assertFalse($DB->record_exists('vimipad', ['id' => $instance->id]));
        $this->assertFalse(vimipad_delete_instance($instance->id));
    }

    /**
     * What the activity can do, and nothing it does not know of.
     *
     * @return void
     */
    public function test_supports(): void {
        foreach (
            [FEATURE_MOD_INTRO, FEATURE_SHOW_DESCRIPTION, FEATURE_BACKUP_MOODLE2, FEATURE_GROUPS, FEATURE_GROUPINGS,
                FEATURE_COMPLETION_TRACKS_VIEWS, FEATURE_COMPLETION_HAS_RULES, FEATURE_GRADE_HAS_GRADE,
                FEATURE_ADVANCED_GRADING] as $feature
        ) {
            $this->assertTrue(vimipad_supports($feature), $feature);
        }
        $this->assertSame(MOD_PURPOSE_COLLABORATION, vimipad_supports(FEATURE_MOD_PURPOSE));
        $this->assertNull(vimipad_supports('time travel'));
    }

    /**
     * Whatever a form, an import or a restore hands over, what is stored fits together.
     *
     * @return void
     */
    public function test_settings_are_made_consistent(): void {
        global $COURSE, $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $instance = $this->getDataGenerator()->create_module('vimipad', ['course' => $course->id]);
        $save = function (array $change) use ($DB, $instance): \stdClass {
            $data = $DB->get_record('vimipad', ['id' => $instance->id], '*', MUST_EXIST);
            $data->instance = $data->id;
            $data->coursemodule = $instance->cmid;
            foreach ($change as $field => $value) {
                $data->$field = $value;
            }
            $this->assertTrue(vimipad_update_instance($data));
            $stored = $DB->get_record('vimipad', ['id' => $instance->id], '*', MUST_EXIST);
            $stored->groupmode = (int) $DB->get_field('course_modules', 'groupmode', ['id' => $instance->cmid]);
            return $stored;
        };

        $this->assertSame('reference,trbee', $save(['activescorers' => ['reference', '', 'tr<b>ee', 'x' => ' ']])->activescorers);
        $this->assertSame('sms', $save(['activescorers' => 'sms'])->activescorers);
        $this->assertSame('conceptmap', $save(['defaultprofile' => ''])->defaultprofile);
        $this->assertSame('conceptmap', $save(['defaultprofile' => 'not installed'])->defaultprofile);
        $this->assertSame('tree', $save(['defaultprofile' => 'tree'])->defaultprofile);
        $this->assertEquals(0, $save(['completionminnodes' => 5])->completionminnodes);
        $this->assertEquals(5, $save(['completionminnodes' => 5, 'completionminnodesenabled' => 1])->completionminnodes);
        $this->assertEquals(0, $save(['completionminnodes' => -5, 'completionminnodesenabled' => 1])->completionminnodes);

        // The maps of groups need groups, and other maps have none.
        $this->assertSame(SEPARATEGROUPS, $save(['collaborationmode' => 1, 'groupmode' => NOGROUPS])->groupmode);
        $this->assertSame(VISIBLEGROUPS, $save(['collaborationmode' => 1, 'groupmode' => VISIBLEGROUPS])->groupmode);
        $this->assertSame(NOGROUPS, $save(['collaborationmode' => 0])->groupmode);
        $COURSE = clone $course;
        $COURSE->groupmodeforce = 1;
        $forced = $save(['collaborationmode' => 0, 'groupmode' => SEPARATEGROUPS]);
        $this->assertEquals([1, SEPARATEGROUPS], [$forced->collaborationmode, $forced->groupmode]);

        // Without a course module there is nothing to compare with.
        $loose = (object) ['collaborationmode' => 1];
        vimipad_enforce_group_consistency($loose);
        $this->assertEquals((object) ['collaborationmode' => 1], $loose);
    }

    /**
     * The course page gets the name, the description if it is to be shown, and the rules.
     *
     * @return void
     */
    public function test_coursemodule_info(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $instance = $this->getDataGenerator()->create_module('vimipad', [
            'course' => $course->id, 'name' => 'Pad', 'intro' => 'Read this', 'completion' => COMPLETION_TRACKING_AUTOMATIC,
            'completionsubmit' => 1,
        ]);
        $cm = $DB->get_record('course_modules', ['id' => $instance->cmid], '*', MUST_EXIST);
        $info = vimipad_get_coursemodule_info($cm);
        $this->assertSame('Pad', $info->name);
        $this->assertEmpty($info->content);
        $this->assertSame(1, $info->customdata['customcompletionrules']['completionsubmit']);

        $cm->showdescription = 1;
        $cm->completion = COMPLETION_TRACKING_NONE;
        $info = vimipad_get_coursemodule_info($cm);
        $this->assertStringContainsString('Read this', $info->content);
        $this->assertEmpty($info->customdata);
        $cm->instance = 999999;
        $this->assertNull(vimipad_get_coursemodule_info($cm));
    }

    /**
     * The gradebook follows the activity: points, a scale or no grade, and the grades
     * themselves, given, taken back and reset.
     *
     * @return void
     */
    public function test_gradebook(): void {
        global $CFG, $DB;
        require_once($CFG->libdir . '/gradelib.php');
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $instance = $this->getDataGenerator()->create_module('vimipad', ['course' => $course->id, 'grade' => 50]);
        $item = static fn(): \grade_item => \grade_item::fetch(['iteminstance' => $instance->id, 'itemmodule' => 'vimipad']);
        $given = static fn(): ?float => ($grade = $item()->get_grade($student->id)->rawgrade) === null ? null : (float) $grade;
        $this->assertEquals([GRADE_TYPE_VALUE, 50], [$item()->gradetype, $item()->grademax]);

        $this->assertSame([], vimipad_get_user_grades($instance));
        vimipad_update_grades($instance);
        vimipad_update_grades($instance, (int) $student->id, false);
        $this->assertNull($given());
        $this->getDataGenerator()->get_plugin_generator('mod_vimipad')
            ->create_grade($instance, (int) $student->id, ['grade' => 20]);
        vimipad_update_grades($instance);
        $this->assertSame(20.0, $given());
        $DB->delete_records('vimipad_grade');
        vimipad_update_grades($instance, (int) $student->id);
        $this->assertNull($given());
        vimipad_grade_item_update($instance, [$student->id => (object) ['userid' => $student->id, 'rawgrade' => 30]]);
        $this->assertSame(30.0, $given());
        vimipad_grade_item_update($instance, 'reset');
        $this->assertNull($given());

        $scale = $this->getDataGenerator()->create_scale();
        $instance->grade = -$scale->id;
        vimipad_grade_item_update($instance);
        $this->assertEquals([GRADE_TYPE_SCALE, $scale->id], [$item()->gradetype, $item()->scaleid]);
        $instance->grade = 0;
        vimipad_grade_item_update($instance);
        $this->assertEquals(GRADE_TYPE_NONE, $item()->gradetype);
        unset($instance->grade);
        vimipad_grade_item_update($instance);
        $this->assertEquals([GRADE_TYPE_VALUE, 100], [$item()->gradetype, $item()->grademax]);
        $this->assertSame(GRADE_UPDATE_OK, vimipad_grade_item_delete($instance));
    }
}
