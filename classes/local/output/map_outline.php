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

namespace mod_vimipad\local\output;

use html_table;
use html_writer;

/**
 * A map in words: its concepts, its relations, and what is in which container.
 *
 * It says the same as the drawing, for those who cannot see it and where it cannot be drawn.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class map_outline {
    /**
     * The whole map.
     *
     * @param array $map The normalised map.
     * @return string HTML.
     */
    public static function render(array $map): string {
        $labels = self::labels($map);
        if ($labels === []) {
            return html_writer::tag('p', get_string('tuple:empty', 'mod_vimipad'), ['class' => 'text-muted']);
        }
        $out = html_writer::tag('h5', get_string('concepts', 'mod_vimipad'))
            . html_writer::alist(array_map('s', array_values($labels)));
        if (!empty($map['relations'])) {
            $out .= html_writer::tag('h5', get_string('editor:relations', 'mod_vimipad')) . self::relations($map);
        }

        $inside = [];
        foreach ($map['memberships'] ?? [] as $membership) {
            $inside[$membership['containerstableid']][] = s($labels[$membership['itemstableid']] ?? '');
        }
        $containers = [];
        foreach ($map['containers'] ?? [] as $container) {
            $containers[] = s($container['label']) . ': ' . implode(', ', $inside[$container['stableid']] ?? ['–']);
        }
        if ($containers !== []) {
            $out .= html_writer::tag('h5', get_string('editor:containers', 'mod_vimipad')) . html_writer::alist($containers);
        }
        return $out;
    }

    /**
     * The relations as a table.
     *
     * @param array $map The normalised map.
     * @return string HTML.
     */
    public static function relations(array $map): string {
        if (empty($map['relations'])) {
            return html_writer::tag('p', get_string('editor:norelations', 'mod_vimipad'), ['class' => 'text-muted']);
        }
        $labels = self::labels($map);
        $table = new html_table();
        $table->head = [
            get_string('editor:subject', 'mod_vimipad'),
            get_string('editor:relation', 'mod_vimipad'),
            get_string('editor:object', 'mod_vimipad'),
        ];
        foreach ($map['relations'] as $relation) {
            $table->data[] = [
                s($labels[$relation['sourceid']] ?? $relation['sourceid']),
                s($relation['label'] !== '' ? $relation['label'] : $relation['type']),
                s($labels[$relation['targetid']] ?? $relation['targetid']),
            ];
        }
        return html_writer::table($table);
    }

    /**
     * What the concepts are called.
     *
     * @param array $map The normalised map.
     * @return string[] The labels by stable id.
     */
    public static function labels(array $map): array {
        return array_column($map['nodes'] ?? [], 'label', 'stableid');
    }
}
