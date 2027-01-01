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

namespace vimipadform_ontology;

/**
 * Form definition for the Ontology display type.
 *
 * A knowledge network with typed relations that carry layout meaning: is-a forms
 * an upward taxonomy (directed), part-of binds parts tightly to their whole
 * (shorter rest length), and associated links are neutral.
 *
 * @package    vimipadform_ontology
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
        return 'ontology';
    }

    /**
     * The node shapes offered for this display type, in menu order.
     *
     * @return string[]
     */
    public function get_allowed_shapes(): array {
        return self::SHAPES;
    }

    /**
     * The default node shape for this display type.
     *
     * @return string
     */
    public function get_default_shape(): string {
        return 'roundrect';
    }

    /**
     * The connector line style for this display type.
     *
     * @return string
     */
    public function get_line_style(): string {
        return 'straight';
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
     * The typed relations of an ontology.
     *
     * @return string[]
     */
    public function get_relation_types(): array {
        return ['isa', 'partof', 'associated'];
    }

    /**
     * What is a kind or a part of something stands below it. An association says nothing about that.
     *
     * @return array
     */
    public function get_tidy_rules(): array {
        return [
            'structure' => 'layers',
            'direction' => ['x' => 0.0, 'y' => -1.0],
            'types' => ['isa', 'partof'],
            'arrows' => true,
        ];
    }
}
