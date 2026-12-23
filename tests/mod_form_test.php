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
}
