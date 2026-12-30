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

namespace mod_vimipad\local\form;

/**
 * Base class for a diagram form (display type) definition.
 *
 * Each installed vimipadform_* subplugin extends this to declare how its
 * display type looks: which node shapes are offered, the default shape, the
 * connector line style and the bifurcation behaviour. The core registry
 * discovers these and the editor renders accordingly, so new display types can
 * be added by dropping in a subplugin rather than editing the core renderer.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class base {
    /** @var string[] The universal node shapes a subplugin may draw from. */
    public const SHAPES = ['roundrect', 'rect', 'ellipse'];

    /**
     * Every shape the node metadata validator accepts, across all profiles.
     *
     * SHAPES stays the generic set a profile gets by default, so adding a
     * representation-specific symbol here does not silently hand it to every
     * other diagram type. A profile opts in by returning it from
     * get_allowed_shapes().
     *
     * @var string[]
     */
    public const ALL_SHAPES = [
        // Generic shapes, available to every profile.
        'roundrect', 'rect', 'ellipse',
        // Flowchart symbols: start/end, decision, input/output.
        'terminator', 'diamond', 'parallelogram',
        // Stock-and-flow symbols: accumulation, system boundary, rate, delay,
        // and a constant distinguishable from a plain auxiliary.
        // Two clouds: the source keeps a flat base so the flow gathers inside
        // it, the sink a flat top so the flow rains out of it downwards.
        'stock', 'cloud', 'cloudsink', 'valve', 'delay', 'parameter',
    ];

    /**
     * The System Dynamics roles a node may carry.
     *
     * Kept separate from the shape so the semantic role survives even when a
     * map is re-styled: a stock stays a stock regardless of how it is drawn.
     *
     * @var string[]
     */
    public const SYSTEM_TYPES = [
        'element', 'stock', 'source', 'sink', 'valve', 'delay', 'auxiliary', 'parameter',
    ];

    /** @var string[] The connector line styles a subplugin may choose. */
    public const LINES = ['straight', 'curved', 'orthogonal'];

    /** @var string[] The bifurcation behaviours a subplugin may choose. */
    public const BIFURCATIONS = ['individual', 'shared', 'radial'];

    /** @var string[] The structures a map can be arranged by, see {@see get_tidy_rules()}. */
    public const STRUCTURES = ['layers', 'radial', 'spine', 'line', 'rows', 'network'];

    /**
     * The profile key this definition applies to (e.g. 'tree').
     *
     * @return string
     */
    abstract public function get_profile(): string;

    /**
     * The node shapes offered for this display type, in menu order.
     *
     * @return string[]
     */
    abstract public function get_allowed_shapes(): array;

    /**
     * The default node shape for this display type.
     *
     * @return string
     */
    abstract public function get_default_shape(): string;

    /**
     * The connector line style for this display type.
     *
     * @return string One of self::LINES.
     */
    abstract public function get_line_style(): string;

    /**
     * The bifurcation behaviour for this display type.
     *
     * @return string One of self::BIFURCATIONS.
     */
    abstract public function get_bifurcation(): string;

    /**
     * The relation types this display type offers, in menu order. The default
     * is a single untyped link; argument maps override this with support and
     * attack. The frontend uses it to offer relation types and to decide layout
     * behaviour (e.g. attack relations repel).
     *
     * @return string[]
     */
    public function get_relation_types(): array {
        return ['link'];
    }

    /**
     * How long the relations of a type should be in a net, compared with others.
     *
     * Example: ['partof' => ['restscale' => 0.6]] keeps parts close to their whole. Default: none.
     *
     * @return array
     */
    public function get_relation_layout(): array {
        return [];
    }

    /**
     * How maps of this form are tidied up, or null if nobody has said so.
     *
     * Then the editor offers no tidying up: arranged by the rules of another form, a map would
     * say something else. The rules are data for the editor, which knows how to make each of
     * the structures but not which form needs which:
     *
     * - structure: 'layers' (levels in a direction), 'radial' (branches around a centre), 'spine'
     *   (a backbone with bones), 'line' (one after the other), 'rows' (groups and loose notes)
     *   or 'network' (relations of about equal length);
     * - direction: where levels, a line or a backbone lead, with x to the right and y downwards;
     * - types: the relation types that make the structure, or none for all of them;
     * - arrows: whether the arrow of a relation says where it leads. Otherwise it leads from its
     *   source to its target;
     * - overlap: whether containers may overlap on purpose, as sets do.
     *
     * @return array|null
     */
    public function get_tidy_rules(): ?array {
        return null;
    }

    /**
     * Whether the relations are drawn along one common backbone, as in a fishbone.
     *
     * @return bool
     */
    public function get_layout_fishbone(): bool {
        return false;
    }

    /**
     * The component name of the subplugin providing this definition.
     *
     * Derived from the concrete class namespace (e.g. vimipadform_tree\form
     * yields 'vimipadform_tree'). The core fallback returns 'mod_vimipad'.
     *
     * @return string
     */
    public function get_component(): string {
        $parts = explode('\\', static::class);
        return $parts[0] === 'mod_vimipad' ? 'mod_vimipad' : $parts[0];
    }

    /**
     * The localised display name for this form.
     *
     * @return string
     */
    public function get_name(): string {
        $component = $this->get_component();
        if ($component === 'mod_vimipad') {
            return $this->get_profile();
        }
        return get_string('pluginname', $component);
    }

    /**
     * Whether the given shape is offered by this display type.
     *
     * @param string $shape The shape key.
     * @return bool
     */
    public function is_shape_allowed(string $shape): bool {
        return in_array($shape, $this->get_allowed_shapes(), true);
    }

    /**
     * Clamp a requested shape to an allowed one, falling back to the default.
     *
     * @param string|null $shape The requested shape, if any.
     * @return string
     */
    public function clamp_shape(?string $shape): string {
        if ($shape !== null && $this->is_shape_allowed($shape)) {
            return $shape;
        }
        return $this->get_default_shape();
    }

    /**
     * Serialise this definition for transport to the editor.
     *
     * @return array
     */
    public function to_array(): array {
        $layout = ['fishbone' => $this->get_layout_fishbone()];
        $rules = $this->get_tidy_rules();
        if ($rules !== null) {
            if (!in_array($rules['structure'] ?? null, self::STRUCTURES, true)) {
                throw new \coding_exception('Unknown structure in the tidy rules of ' . static::class);
            }
            $tidy = [
                'structure' => $rules['structure'],
                'types' => array_values($rules['types'] ?? []),
                'arrows' => (bool) ($rules['arrows'] ?? false),
                'overlap' => (bool) ($rules['overlap'] ?? false),
            ];
            if (isset($rules['direction'])) {
                $tidy['direction'] = ['x' => (float) $rules['direction']['x'], 'y' => (float) $rules['direction']['y']];
            }
            $layout['tidy'] = $tidy;
        }
        $relationlayout = [];
        foreach ($this->get_relation_layout() as $type => $hints) {
            $entry = ['type' => (string) $type];
            if (array_key_exists('restscale', $hints)) {
                $entry['restscale'] = (float) $hints['restscale'];
            }
            $relationlayout[] = $entry;
        }
        return [
            'profile' => $this->get_profile(),
            'name' => $this->get_name(),
            'allowedshapes' => array_values($this->get_allowed_shapes()),
            'defaultshape' => $this->get_default_shape(),
            'line' => $this->get_line_style(),
            'bifurcation' => $this->get_bifurcation(),
            'relationtypes' => array_values($this->get_relation_types()),
            'relationlayout' => $relationlayout,
            'layout' => $layout,
        ];
    }
}
