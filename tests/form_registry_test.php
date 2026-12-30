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

use mod_vimipad\local\form\base;
use mod_vimipad\local\form\registry;
use mod_vimipad\local\form\fallback;

/**
 * Tests for the diagram form (display type) registry.
 *
 * Exercises discovery of the bundled vimipadform_* subplugins and the safe
 * fallback used when no subplugin is installed for a profile.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_vimipad\local\form\registry
 */
final class form_registry_test extends \advanced_testcase {
    /**
     * Each bundled subplugin exposes the connector style and bifurcation the
     * accepted design table specifies.
     *
     * @return void
     */
    public function test_bundled_profiles_expose_expected_config(): void {
        registry::reset_cache();

        $expected = [
            'conceptmap' => ['line' => 'straight', 'bifurcation' => 'individual', 'defaultshape' => 'roundrect'],
            'mindmap' => ['line' => 'curved', 'bifurcation' => 'radial', 'defaultshape' => 'ellipse'],
            'tree' => ['line' => 'orthogonal', 'bifurcation' => 'shared', 'defaultshape' => 'rect'],
            'semanticnetwork' => ['line' => 'straight', 'bifurcation' => 'individual', 'defaultshape' => 'ellipse'],
            'bubblemap' => ['line' => 'curved', 'bifurcation' => 'radial', 'defaultshape' => 'ellipse'],
        ];

        foreach ($expected as $profile => $want) {
            $definition = registry::for_profile($profile);
            $this->assertSame($profile, $definition->get_profile());
            $this->assertSame($want['line'], $definition->get_line_style());
            $this->assertSame($want['bifurcation'], $definition->get_bifurcation());
            $this->assertSame($want['defaultshape'], $definition->get_default_shape());
            $this->assertContains($want['defaultshape'], $definition->get_allowed_shapes());
        }
    }

    /**
     * An unknown profile yields the safe built-in fallback rather than an error.
     *
     * @return void
     */
    public function test_unknown_profile_falls_back(): void {
        registry::reset_cache();

        $definition = registry::for_profile('doesnotexist');

        $this->assertInstanceOf(fallback::class, $definition);
        $this->assertSame('doesnotexist', $definition->get_profile());
        $this->assertSame('straight', $definition->get_line_style());
        $this->assertSame('individual', $definition->get_bifurcation());
        $this->assertSame('roundrect', $definition->get_default_shape());
    }

    /**
     * The serialised form config carries every field the editor needs.
     *
     * @return void
     */
    public function test_to_array_shape(): void {
        registry::reset_cache();

        $array = registry::for_profile('tree')->to_array();

        $this->assertSame('tree', $array['profile']);
        $this->assertArrayHasKey('name', $array);
        $this->assertArrayHasKey('allowedshapes', $array);
        $this->assertSame('rect', $array['defaultshape']);
        $this->assertSame('orthogonal', $array['line']);
        $this->assertSame('shared', $array['bifurcation']);
        $this->assertArrayHasKey('layout', $array);
        $this->assertFalse($array['layout']['fishbone']);
        $this->assertSame('layers', $array['layout']['tidy']['structure']);
    }

    /**
     * Each bundled form declares how a map is tidied up: what is arranged by what, and where to.
     *
     * @return void
     */
    public function test_tidy_rules(): void {
        registry::reset_cache();
        $rules = [];
        foreach (registry::known_profiles() as $profile) {
            $layout = registry::for_profile($profile)->to_array()['layout'];
            $this->assertSame($profile === 'fishbone', $layout['fishbone'], $profile);
            $this->assertContains($layout['tidy']['structure'], base::STRUCTURES, $profile);
            $rules[$profile] = $layout['tidy'];
        }
        // Parts are kept closer to their whole than other neighbours.
        $this->assertSame(
            [['type' => 'partof', 'restscale' => 0.6]],
            registry::for_profile('semanticnetwork')->to_array()['relationlayout']
        );
        $this->assertSame([], registry::for_profile('tree')->to_array()['relationlayout']);
        // A tree and a flow chart grow downwards, a time line and a fishbone to the right, others go nowhere.
        $this->assertSame(['x' => 0.0, 'y' => 1.0], $rules['tree']['direction']);
        $this->assertSame(['x' => 0.0, 'y' => 1.0], $rules['flow']['direction']);
        $this->assertGreaterThan(0, $rules['timeline']['direction']['x']);
        $this->assertArrayNotHasKey('direction', $rules['mindmap']);
        // Only where sets are drawn may containers cover each other.
        $this->assertSame(['venn'], array_keys(array_filter($rules, static fn(array $rule): bool => $rule['overlap'])));
    }

    /**
     * The registry exposes the built-in profiles as localised menu options.
     *
     * @return void
     */
    public function test_menu_options_cover_builtin_profiles(): void {
        $this->resetAfterTest();

        $known = registry::known_profiles();
        foreach (registry::BUILTIN_PROFILES as $profile) {
            $this->assertContains($profile, $known);
        }

        $options = registry::menu_options();
        foreach (registry::BUILTIN_PROFILES as $profile) {
            $this->assertArrayHasKey($profile, $options);
            $this->assertNotSame('', (string) $options[$profile]);
        }
    }
}
