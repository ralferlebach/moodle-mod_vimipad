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

namespace vimipadform_flow;

/**
 * Form definition for the Flow/process display type.
 *
 * A directed process flowing top to bottom in discrete rank layers, with
 * orthogonal connectors and rectangular step boxes.
 *
 * @package    vimipadform_flow
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class form extends \mod_vimipad\local\form\base {
    /**
     * The profile key this definition applies to.
     *
     * @return string
     */
    public function get_profile(): string {
        return 'flow';
    }

    /**
     * The node shapes offered for this display type, in menu order.
     *
     * @return string[]
     */
    public function get_allowed_shapes(): array {
        // A flowchart carries meaning in its symbols, so this profile offers the
        // flowchart vocabulary instead of the generic shapes: process, start/end,
        // decision and input/output.
        return ['rect', 'terminator', 'diamond', 'parallelogram'];
    }

    /**
     * The default node shape for this display type.
     *
     * @return string
     */
    public function get_default_shape(): string {
        return 'rect';
    }

    /**
     * The connector line style for this display type.
     *
     * @return string
     */
    public function get_line_style(): string {
        return 'orthogonal';
    }

    /**
     * The bifurcation behaviour for this display type.
     *
     * @return string
     */
    public function get_bifurcation(): string {
        return 'individual';
    }

    /**
     * Flow edges: the neutral sequence link plus the yes/no branches out of a
     * decision.
     *
     * @return string[]
     */
    public function get_relation_types(): array {
        return ['sequence', 'yes', 'no'];
    }

    /**
     * A process runs from top to bottom, along its arrows.
     *
     * @return array
     */
    public function get_tidy_rules(): array {
        return [
            'structure' => 'layers',
            'direction' => ['x' => 0.0, 'y' => 1.0],
            'arrows' => true,
        ];
    }
}
