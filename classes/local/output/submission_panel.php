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
use html_writer;
use mod_vimipad\local\service\consensus_service;
use mod_vimipad\profile\profiles;
use moodle_url;
use stdClass;

/**
 * The part of the journal tab for handing in, alone or together with a group.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class submission_panel {
    /**
     * The panel for one activity.
     *
     * @param stdClass $instance The activity.
     * @param context_module $context Its context.
     * @param moodle_url $pageurl The journal tab, which takes the forms.
     * @param bool $isgroup Whether the maps belong to groups.
     */
    public function __construct(
        /** @var stdClass The activity. */
        private readonly stdClass $instance,
        /** @var context_module Its context. */
        private readonly context_module $context,
        /** @var moodle_url The journal tab, which takes the forms. */
        private readonly moodle_url $pageurl,
        /** @var bool Whether the maps belong to groups. */
        private readonly bool $isgroup
    ) {
    }

    /**
     * The part of the journal tab for handing in.
     *
     * @param stdClass $ws The map.
     */
    public function render(stdClass $ws): void {
        global $OUTPUT;

        echo $OUTPUT->heading(get_string('submission', 'mod_vimipad'), 4);
        if ((int) $ws->locked === 1) {
            echo html_writer::div(get_string('editor:submitted', 'mod_vimipad'), 'alert alert-success');
        } else if ($this->isgroup && (int) $this->instance->requireallteamsubmit === 1 && !empty($ws->groupid)) {
            $this->render_consensus($ws);
        } else {
            echo $this->form('dosubmit', '1', get_string('editor:submit', 'mod_vimipad'), 'btn btn-primary', 'mb-4');
        }
    }

    /**
     * A form of the journal tab with one button.
     *
     * @param string $name The field that says what to do.
     * @param string $value Its value.
     * @param string $label The text on the button.
     * @param string $class The classes of the button.
     * @param string $formclass The classes of the form.
     * @param bool $agree Whether there is a box to tick first.
     * @param string $statetoken What the person sees, if the step is bound to it.
     * @return string HTML.
     */
    private function form(
        string $name,
        string $value,
        string $label,
        string $class,
        string $formclass = 'd-inline',
        bool $agree = false,
        string $statetoken = ''
    ): string {
        $fields = html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()])
            . html_writer::empty_tag('input', ['type' => 'hidden', 'name' => $name, 'value' => $value]);
        if ($statetoken !== '') {
            $fields .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'statetoken', 'value' => $statetoken]);
        }
        if ($agree) {
            $fields .= html_writer::tag('label', html_writer::empty_tag('input', [
                'type' => 'checkbox', 'name' => 'agree', 'value' => 1, 'required' => 'required',
            ]) . ' ' . get_string('consensus:agree', 'mod_vimipad'), ['class' => 'd-block mb-2']);
        }
        $fields .= html_writer::empty_tag('input', ['type' => 'submit', 'value' => $label, 'class' => $class]);
        return html_writer::tag('form', $fields, [
            'method' => 'post', 'action' => $this->pageurl->out(false), 'class' => $formclass,
        ]);
    }

    /**
     * The map that a group is about to agree to, drawn and in words.
     *
     * @param array $map The map that belongs to the state token in the forms below it.
     */
    private function render_shown_map(array $map): void {
        global $PAGE;

        echo html_writer::tag('h5', get_string('consensus:shownmap', 'mod_vimipad'));
        echo html_writer::tag('p', get_string('consensus:shownhint', 'mod_vimipad'), ['class' => 'text-muted']);
        echo html_writer::div('', 'vimipad-shown-map mb-2', [
            'data-vimipad-shownmap' => json_encode($map, JSON_THROW_ON_ERROR),
            'data-formconfig' => json_encode(profiles::form_config($map['profile']), JSON_THROW_ON_ERROR),
        ]);
        echo html_writer::tag(
            'details',
            html_writer::tag('summary', get_string('consensus:showninwords', 'mod_vimipad')) . map_outline::render($map),
            ['class' => 'vimipad-shown-outline mb-3']
        );
        $PAGE->requires->js_call_amd('mod_vimipad/revision', 'show');
    }

    /**
     * Handing in together: the way there and who has agreed.
     *
     * @param stdClass $ws The map of the group.
     */
    private function render_consensus(stdClass $ws): void {
        global $DB, $OUTPUT, $USER;

        $status = (new consensus_service())->get_status($this->instance, $ws, $this->context);
        $this->render_shown_map($status['map']);
        if ((int) $status['state'] === consensus_service::STATE_OPEN) {
            echo html_writer::tag('p', get_string('consensus:openhint', 'mod_vimipad'), ['class' => 'text-muted']);
            echo $this->form(
                name: 'consensus',
                value: 'start',
                label: get_string('consensus:start', 'mod_vimipad'),
                class: 'btn btn-primary',
                statetoken: $status['statetoken']
            );
            return;
        }
        echo html_writer::tag('p', get_string('consensus:changehint', 'mod_vimipad'), ['class' => 'text-muted']);

        // Voting: member overview with confirmation status.
        $memberids = array_map(static fn($member) => (int) $member['userid'], $status['members']);
        $memberusers = empty($memberids) ? [] : $DB->get_records_list('user', 'id', $memberids);
        $confirmedcount = 0;
        $iconfirmed = false;
        echo html_writer::start_tag('ul', ['class' => 'vimipad-consensus-members list-unstyled mb-3']);
        foreach ($status['members'] as $member) {
            $memberuser = $memberusers[$member['userid']] ?? null;
            if ($member['confirmed']) {
                $confirmedcount++;
                if ((int) $member['userid'] === (int) $USER->id) {
                    $iconfirmed = true;
                }
            }
            echo html_writer::start_tag('li', ['class' => 'vimipad-consensus-member']);
            if ($memberuser) {
                echo $OUTPUT->user_picture($memberuser, ['size' => 28, 'link' => true, 'includefullname' => true]);
                echo ' ' . html_writer::link(
                    new moodle_url('/message/index.php', ['id' => $memberuser->id]),
                    get_string('journal:message', 'mod_vimipad'),
                    ['class' => 'small']
                );
            }
            $badgetext = $member['confirmed']
                ? get_string('consensus:confirmed', 'mod_vimipad')
                : get_string('consensus:pending', 'mod_vimipad');
            $badgeclass = $member['confirmed'] ? 'badge bg-success text-white' : 'badge bg-secondary text-dark';
            echo ' ' . html_writer::tag('span', $badgetext, ['class' => $badgeclass]);
            echo html_writer::end_tag('li');
        }
        echo html_writer::end_tag('ul');

        if ($iconfirmed) {
            echo html_writer::div(get_string('consensus:youconfirmed', 'mod_vimipad'), 'alert alert-info');
        } else {
            $islast = (count($status['members']) - $confirmedcount) === 1;
            $label = $islast
                ? get_string('consensus:submitfinal', 'mod_vimipad')
                : get_string('consensus:confirm', 'mod_vimipad');
            echo $this->form(
                'consensus',
                'confirm',
                $label,
                'btn btn-primary',
                'd-inline',
                true,
                $status['statetoken']
            );
        }
        echo ' ' . $this->form(
            name: 'consensus',
            value: 'cancel',
            label: get_string('consensus:cancel', 'mod_vimipad'),
            class: 'btn btn-outline-danger',
            statetoken: $status['statetoken']
        );
    }
}
