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
 * Tests for the activity settings form.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_vimipad_mod_form
 */
final class mod_form_test extends \advanced_testcase {
    /**
     * Both cross-group switches are on the form, once each and next to Moodle's
     * own group settings. One had once taken the place of the other.
     */
    public function test_cross_group_switches_are_each_there_once(): void {
        global $CFG, $PAGE;
        require_once($CFG->dirroot . '/mod/vimipad/mod_form.php');
        require_once($CFG->dirroot . '/course/modlib.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $PAGE->set_url('/course/modedit.php');
        $PAGE->set_course($course);
        [$module, , , , $data] = prepare_new_moduleinfo_data($course, 'vimipad', 0);
        $form = new \mod_vimipad_mod_form($data, 0, null, $course);
        $html = $form->render();
        $this->assertNotNull($module);
        $positions = [];
        foreach (['allowcrossgroupview', 'allowcrossgroupedit'] as $name) {
            $this->assertSame(1, substr_count($html, 'id="id_' . $name . '"'), $name);
            $positions[$name] = strpos($html, 'id="id_' . $name . '"');
        }
        $this->assertLessThan($positions['allowcrossgroupview'], strpos($html, 'id="id_groupmode"'));
        $this->assertLessThan(strpos($html, 'id="id_groupingid"'), $positions['allowcrossgroupedit']);
    }

    /**
     * The form, and a way to ask it about data.
     *
     * @param array $course Settings of the course.
     * @return \mod_vimipad_mod_form
     */
    private function form(array $course = []): \mod_vimipad_mod_form {
        global $CFG, $PAGE;
        require_once($CFG->dirroot . '/mod/vimipad/mod_form.php');
        require_once($CFG->dirroot . '/course/modlib.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course($course);
        $PAGE->set_url('/course/modedit.php');
        $PAGE->set_course($course);
        [, , , , $data] = prepare_new_moduleinfo_data($course, 'vimipad', 0);
        return new \mod_vimipad_mod_form($data, 0, null, $course);
    }

    /**
     * Settings that contradict each other are refused at the field at fault.
     */
    public function test_contradictions(): void {
        $form = $this->form();
        $base = ['modulename' => 'vimipad', 'course' => 1, 'instance' => 0, 'coursemodule' => 0, 'cmidnumber' => '',
            'availabilityconditionsjson' => '', 'name' => 'x', 'groupmode' => NOGROUPS, 'collaborationmode' => 0];
        $errors = fn(array $data): array => array_keys($form->validation($data + $base, []));
        $this->assertSame([], $errors([]));
        $this->assertSame([], $errors(['groupmode' => SEPARATEGROUPS, 'collaborationmode' => 1]));
        $this->assertCount(1, $errors(['collaborationmode' => 1]));
        $this->assertCount(1, $errors(['groupmode' => SEPARATEGROUPS]));
        $this->assertSame(['completionminnodesgroup'], $errors(['completionminnodesenabled' => 1, 'completionminnodes' => 0]));
        $this->assertSame([], $errors(['completionminnodesenabled' => 1, 'completionminnodes' => 1]));
        $this->assertSame(['grade'], $errors(['grade' => -2]));
        $this->assertSame(['cutoffdate'], $errors(['duedate' => 200, 'cutoffdate' => 100]));
        $this->assertSame([], $errors(['duedate' => 100, 'cutoffdate' => 100]));
    }

    /**
     * Completion counts as set up as soon as one of the rules is.
     */
    public function test_completion_rules(): void {
        $form = $this->form(['enablecompletion' => 1]);
        $none = ['completionsubmit' => 0, 'completiongraded' => 0, 'completionminnodes' => 3];
        $this->assertFalse($form->completion_rule_enabled($none));
        $this->assertTrue($form->completion_rule_enabled(['completionsubmit' => 1] + $none));
        $this->assertTrue($form->completion_rule_enabled(['completiongraded' => 1] + $none));
        $this->assertTrue($form->completion_rule_enabled(['completionminnodesenabled' => 1] + $none));
        $this->assertFalse($form->completion_rule_enabled(['completionminnodesenabled' => 1, 'completionminnodes' => 0] + $none));
    }
}
