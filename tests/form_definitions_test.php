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

use mod_vimipad\local\form\registry;

/**
 * Tests for what every installed diagram form declares to the editor.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_vimipad\local\form\base
 * @covers     \mod_vimipad\local\form\registry
 */
final class form_definitions_test extends \advanced_testcase {
    /**
     * Each form offers its default shape, has a name and refuses unknown shapes.
     */
    public function test_every_form_is_complete(): void {
        $forms = \core_component::get_plugin_list('vimipadform');
        $this->assertGreaterThanOrEqual(14, count($forms));
        $profiles = [];
        foreach (array_keys($forms) as $name) {
            $class = "\\vimipadform_{$name}\\form";
            $this->assertTrue(class_exists($class), $class);
            $form = new $class();
            $data = $form->to_array();
            $profiles[] = $form->get_profile();

            $this->assertSame($name, $form->get_profile());
            $this->assertSame("vimipadform_{$name}", $form->get_component());
            $this->assertNotEmpty($form->get_name());
            $this->assertStringNotContainsString('[[', $form->get_name());
            $this->assertTrue($form->is_shape_allowed($form->get_default_shape()), $name);
            $this->assertSame($form->get_default_shape(), $form->clamp_shape('no-such-shape'), $name);
            $this->assertSame($form->get_default_shape(), $form->clamp_shape(null), $name);
            foreach ($form->get_allowed_shapes() as $shape) {
                $this->assertSame($shape, $form->clamp_shape($shape), $name);
                $this->assertTrue(get_string_manager()->string_exists("editor:fmt_{$shape}", 'mod_vimipad'), "$name: $shape");
            }
            $this->assertSame($form->get_allowed_shapes(), $data['allowedshapes'], $name);
            $this->assertJson(json_encode($data, JSON_THROW_ON_ERROR));
        }
        $this->assertSame($profiles, array_unique($profiles));
    }
}
