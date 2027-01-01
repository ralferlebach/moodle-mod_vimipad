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

use html_writer;
use mod_vimipad\local\assess\result;
use stdClass;

/**
 * What a scorer says about a submission, as a help for grading. It is never applied by itself.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class result_panel {
    /**
     * Render a scorer result as a grading aid (a suggestion, never applied).
     *
     * @param stdClass $instance The activity instance.
     * @param result $result The scorer result.
     * @return void
     */
    public static function render(stdClass $instance, result $result): void {
        if ($result->informational) {
            foreach ($result->metrics as $label => $value) {
                echo html_writer::div(
                    html_writer::tag('strong', s($label) . ': ') . s($value),
                    'small'
                );
            }
            echo html_writer::div(get_string('structuralnote', 'mod_vimipad'), 'text-muted small mt-1');
            return;
        }

        if ($result->score === null) {
            // No score is not a score of 0. Say so instead of suggesting a grade.
            echo html_writer::div(get_string('ai:noscore', 'mod_vimipad', $result->reason), 'alert alert-warning mt-2');
            self::render_rationale($result);
            return;
        }

        $max = (float) $instance->grade;
        if ($max <= 0) {
            $max = 100.0;
        }
        $data = (object) [
            'percent' => round($result->score * 100),
            'grade' => format_float($result->suggested_grade($max), 2),
            'max' => format_float($max, 2),
        ];
        echo html_writer::div(get_string('scoresuggestion', 'mod_vimipad', $data), 'alert alert-secondary mt-2');

        $hasbreakdown = !empty($result->concepts['matched']) || !empty($result->concepts['missing'])
            || !empty($result->concepts['extra']) || !empty($result->propositions['matched'])
            || !empty($result->propositions['missing']) || !empty($result->propositions['extra']);
        if ($hasbreakdown) {
            $partlines = [];
            foreach ($result->partscores as $dimension => $value) {
                // A scorer that somebody has added can have dimensions of its own.
                $name = get_string_manager()->string_exists('scorepart:' . $dimension, 'mod_vimipad')
                    ? get_string('scorepart:' . $dimension, 'mod_vimipad') : s($dimension);
                $partlines[] = $name . ' ' . round($value * 100) . '%';
            }
            if (!empty($partlines)) {
                echo html_writer::tag('p', implode(', ', $partlines) . '.', ['class' => 'small']);
            }
            self::render_breakdown(get_string('concepts', 'mod_vimipad'), $result->concepts);
            self::render_breakdown(get_string('propositions', 'mod_vimipad'), $result->propositions);
        }

        self::render_rationale($result);
    }

    /**
     * Render what a scorer has to say about its result, as plain text.
     *
     * @param result $result The scorer result.
     * @return void
     */
    private static function render_rationale(result $result): void {
        if (!empty($result->metrics['rationale'])) {
            echo html_writer::div(nl2br(s($result->metrics['rationale'])), 'small mt-1');
        }
    }

    /**
     * Render one matched/missing/extra breakdown block.
     *
     * @param string $title The dimension title.
     * @param array $breakdown The matched/missing/extra lists.
     * @return void
     */
    private static function render_breakdown(string $title, array $breakdown): void {
        echo html_writer::tag('p', html_writer::tag('strong', $title), ['class' => 'mb-0 mt-2']);
        foreach (['matched' => 'success', 'missing' => 'danger', 'extra' => 'warning'] as $key => $variant) {
            $items = $breakdown[$key] ?? [];
            if (empty($items)) {
                continue;
            }
            $line = get_string('breakdown_' . $key, 'mod_vimipad') . ': ' . implode(', ', $items);
            echo html_writer::div(s($line), 'small text-' . $variant);
        }
    }
}
