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

use context_module;
use html_table;
use html_writer;
use mod_vimipad\local\service\history_service;
use mod_vimipad\local\service\savepoint_service;
use moodle_url;
use stdClass;

/**
 * The part of the journal tab for the states of a map: keep one, look at them, and play how the
 * map came about. Submissions are in the same list, marked as what they are.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class states_panel {
    /**
     * The panel for one activity.
     *
     * @param stdClass $instance The activity.
     * @param context_module $context Its context.
     * @param moodle_url $pageurl The journal tab, which takes the form.
     */
    public function __construct(
        /** @var stdClass The activity. */
        private readonly stdClass $instance,
        /** @var context_module Its context. */
        private readonly context_module $context,
        /** @var moodle_url The journal tab, which takes the form. */
        private readonly moodle_url $pageurl
    ) {
    }

    /**
     * Print the panel.
     *
     * @param stdClass|null $ws The map, or null if nobody has begun.
     * @param bool $maykeep Whether the person may keep a state of it.
     */
    public function render(?stdClass $ws, bool $maykeep): void {
        global $OUTPUT, $PAGE, $USER;

        echo $OUTPUT->heading(get_string('states:heading', 'mod_vimipad'), 4);
        $profile = $this->instance->defaultprofile;
        $position = $ws === null ? null : savepoint_service::position($ws, $profile);
        if ($position === null || $position === ['revision' => 0, 'layoutid' => 0]) {
            echo html_writer::tag('p', get_string('states:none', 'mod_vimipad'), ['class' => 'text-muted']);
            return;
        }
        $workspaceid = (int) $ws->id;
        echo html_writer::start_div('vimipad-states-actions mb-2');
        if ($maykeep && (int) $ws->locked === 0) {
            echo $this->form($position);
        }
        echo self::play_button($workspaceid, 'start', 'now', get_string('states:playall', 'mod_vimipad'));
        echo html_writer::end_div();

        $states = (new savepoint_service())->states($workspaceid, $profile);
        if ($states) {
            $names = (new history_service())->names(
                $this->context,
                $ws,
                array_map(static fn(stdClass $state): int => $state->userid, $states),
                (int) $USER->id
            );
            $table = new html_table();
            $table->attributes['class'] = 'generaltable vimipad-states';
            $table->caption = get_string('states:caption', 'mod_vimipad');
            $table->head = [
                get_string('states:state', 'mod_vimipad'), get_string('states:time', 'mod_vimipad'),
                get_string('states:by', 'mod_vimipad'), get_string('states:actions', 'mod_vimipad'),
            ];
            foreach (array_reverse($states, true) as $i => $state) {
                $name = self::name($state);
                $table->data[] = [
                    html_writer::span($name, $state->submission ? 'badge bg-success text-white' : 'badge bg-secondary text-dark'),
                    userdate($state->time, get_string('strftimedatetimeaccurate', 'langconfig')),
                    s($names[$i]),
                    self::play_button($workspaceid, $state->key, $state->key, get_string('states:show', 'mod_vimipad'), $name)
                        . ' ' . self::play_button(
                            $workspaceid,
                            'start',
                            $state->key,
                            get_string('states:playto', 'mod_vimipad'),
                            $name
                        ),
                ];
            }
            echo html_writer::table($table);
        }
        echo html_writer::div('', 'vimipad-revision-viewer-host mt-3 mb-4', ['id' => 'vimipad-revision-viewer']);
        $PAGE->requires->js_call_amd('mod_vimipad/revision', 'init', [$this->context->instanceid]);
    }

    /**
     * What a state is called.
     *
     * @param stdClass $state The state, see savepoint_service::states().
     * @return string
     */
    public static function name(stdClass $state): string {
        return get_string($state->submission ? 'states:submission' : 'states:kept', 'mod_vimipad', $state->number);
    }

    /**
     * A button that plays the history of a map between two states.
     *
     * @param int $workspaceid The map.
     * @param string $from The first state.
     * @param string $to The last state.
     * @param string $label The text on the button.
     * @param string $about What it is about, for those who do not see the row it is in.
     * @return string HTML.
     */
    public static function play_button(int $workspaceid, string $from, string $to, string $label, string $about = ''): string {
        $aside = $about === '' ? '' : ' ' . html_writer::span(s($about), 'visually-hidden sr-only');
        return html_writer::tag('button', s($label) . $aside, [
            'type' => 'button',
            'class' => 'btn btn-sm btn-outline-secondary vimipad-playstate',
            'data-vimipad-play' => $to,
            'data-vimipad-play-from' => $from,
            'data-workspaceid' => $workspaceid,
        ]);
    }

    /**
     * The form that keeps the state that is on the page.
     *
     * @param array $position The state, as its revision and its layoutid.
     * @return string HTML.
     */
    private function form(array $position): string {
        $fields = '';
        foreach (
            [
                'sesskey' => sesskey(), 'keepstate' => random_string(32),
                'revision' => $position['revision'], 'layoutid' => $position['layoutid'],
            ] as $name => $value
        ) {
            $fields .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => $name, 'value' => $value]);
        }
        $fields .= html_writer::empty_tag('input', [
            'type' => 'submit', 'class' => 'btn btn-secondary btn-sm', 'value' => get_string('states:keep', 'mod_vimipad'),
        ]);
        return html_writer::tag('form', $fields, [
            'method' => 'post', 'action' => $this->pageurl->out(false), 'class' => 'd-inline me-2 mr-2',
        ]) . html_writer::tag('p', get_string('states:keephint', 'mod_vimipad'), ['class' => 'text-muted small mb-1']);
    }
}
