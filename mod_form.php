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

/**
 * Activity creation/edit form for mod_vimipad.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/course/moodleform_mod.php');
require_once($CFG->dirroot . '/mod/vimipad/lib.php');

/**
 * Settings form for the ViMi Pad activity.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class mod_vimipad_mod_form extends moodleform_mod {
    /** @var int The number of concepts offered when the minimum rule is off. */
    private const DEFAULT_MINNODES = 3;

    /**
     * Define the form fields.
     *
     * @return void
     */
    public function definition(): void {
        $mform = $this->_form;

        $mform->addElement('header', 'general', get_string('general', 'form'));

        $mform->addElement('text', 'name', get_string('vimipadname', 'mod_vimipad'), ['size' => '64']);
        $mform->setType('name', PARAM_TEXT);
        $mform->addRule('name', null, 'required', null, 'client');
        $mform->addRule('name', get_string('maximumchars', '', 255), 'maxlength', 255, 'client');

        $this->standard_intro_elements();

        // Diagram profile. The list is provided by the profile subplugin
        // registry: the built-in profiles plus any installed vimipadform_*.
        $profiles = \mod_vimipad\local\form\registry::menu_options();
        $mform->addElement('select', 'defaultprofile', get_string('defaultprofile', 'mod_vimipad'), $profiles);
        $mform->setDefault('defaultprofile', 'conceptmap');
        $mform->addHelpButton('defaultprofile', 'defaultprofile', 'mod_vimipad');

        // Collaboration mode: individual / group / course.
        $modes = [
            0 => get_string('mode_individual', 'mod_vimipad'),
            1 => get_string('mode_group', 'mod_vimipad'),
            2 => get_string('mode_course', 'mod_vimipad'),
        ];
        $mform->addElement('select', 'collaborationmode', get_string('collaborationmode', 'mod_vimipad'), $modes);
        $mform->setDefault('collaborationmode', 0);
        $mform->addHelpButton('collaborationmode', 'collaborationmode', 'mod_vimipad');

        // AI assistance toggle (gated at runtime by capability + core AI subsystem availability).
        $mform->addElement('advcheckbox', 'aienabled', get_string('aienabled', 'mod_vimipad'));
        $mform->setDefault('aienabled', 0);
        $mform->addHelpButton('aienabled', 'aienabled', 'mod_vimipad');

        // Journal: whether learners may keep individual entries private (hidden
        // from teachers). Off by default — teachers can read the journal.
        $mform->addElement(
            'advcheckbox',
            'journalallowprivate',
            get_string('journalallowprivate', 'mod_vimipad')
        );
        $mform->setDefault('journalallowprivate', 0);
        $mform->addHelpButton('journalallowprivate', 'journalallowprivate', 'mod_vimipad');

        $mform->addElement(
            'text',
            'channelurl',
            get_string('channelurl', 'mod_vimipad'),
            ['size' => '64', 'placeholder' => 'https://']
        );
        $mform->setType('channelurl', PARAM_URL);
        $mform->addHelpButton('channelurl', 'channelurl', 'mod_vimipad');

        // Group consensus: require every member to submit (group mode only).
        $mform->addElement(
            'advcheckbox',
            'requireallteamsubmit',
            get_string('requireallteamsubmit', 'mod_vimipad'),
            get_string('requireallteamsubmit_label', 'mod_vimipad')
        );
        $mform->setDefault('requireallteamsubmit', 0);
        $mform->addHelpButton('requireallteamsubmit', 'requireallteamsubmit', 'mod_vimipad');
        $mform->hideIf('requireallteamsubmit', 'collaborationmode', 'neq', 1);

        // Which automatic scorers run (empty selection = all installed scorers).
        $scoreroptions = [];
        foreach (\mod_vimipad\local\assess\registry::all() as $key => $scorer) {
            $scoreroptions[$key] = $scorer->get_name();
        }
        if (!empty($scoreroptions)) {
            $mform->addElement(
                'select',
                'activescorers',
                get_string('activescorers', 'mod_vimipad'),
                $scoreroptions,
                ['multiple' => true, 'size' => min(6, count($scoreroptions))]
            );
            $mform->addHelpButton('activescorers', 'activescorers', 'mod_vimipad');
        }

        // Peer review: allocate submitted maps to other students.
        $mform->addElement('advcheckbox', 'peerreviewmode', get_string('peerreviewmode', 'mod_vimipad'));
        $mform->setDefault('peerreviewmode', 0);
        $mform->addHelpButton('peerreviewmode', 'peerreviewmode', 'mod_vimipad');

        $mform->addElement(
            'select',
            'peerreviewcount',
            get_string('peerreviewcount', 'mod_vimipad'),
            [1 => 1, 2 => 2, 3 => 3, 4 => 4, 5 => 5]
        );
        $mform->setDefault('peerreviewcount', 2);
        $mform->addHelpButton('peerreviewcount', 'peerreviewcount', 'mod_vimipad');
        $mform->hideIf('peerreviewcount', 'peerreviewmode', 'notchecked');

        // Automatic assessment: how concept/proposition labels are matched.
        $mform->addElement(
            'select',
            'matchmode',
            get_string('matchmode', 'mod_vimipad'),
            \mod_vimipad\local\assess\matcher_factory::menu()
        );
        $mform->setDefault('matchmode', \mod_vimipad\local\assess\matcher_factory::MODE_EXACT);
        $mform->addHelpButton('matchmode', 'matchmode', 'mod_vimipad');

        // Authoring: let learners toggle lock mode too (teachers always can).
        $mform->addElement(
            'advcheckbox',
            'lockmodeforlearners',
            get_string('lockmodeforlearners', 'mod_vimipad')
        );
        $mform->setDefault('lockmodeforlearners', 0);
        $mform->addHelpButton('lockmodeforlearners', 'lockmodeforlearners', 'mod_vimipad');

        $this->add_availability_elements($mform);

        $this->add_constraint_elements($mform);

        $this->standard_coursemodule_elements();
        $this->add_group_access_elements($mform);
        $this->add_action_buttons();
    }

    /**
     * The cross-group access switches, placed next to Moodle's group settings.
     *
     * They do not grant anything: which roles may look after foreign groups is
     * decided by capabilities. The switches say whether that applies here.
     *
     * @param MoodleQuickForm $mform The form being built.
     * @return void
     */
    protected function add_group_access_elements($mform) {
        foreach (['allowcrossgroupview', 'allowcrossgroupedit'] as $name) {
            $element = $mform->createElement(
                'advcheckbox',
                $name,
                get_string($name, 'mod_vimipad'),
                get_string($name . '_label', 'mod_vimipad')
            );
            if ($mform->elementExists('groupingid')) {
                $mform->insertElementBefore($element, 'groupingid');
            } else {
                $mform->addElement($element);
            }
            $mform->setDefault($name, 1);
            $mform->setType($name, PARAM_BOOL);
            $mform->addHelpButton($name, $name, 'mod_vimipad');
            $mform->hideIf($name, 'collaborationmode', 'neq', 1);
            // The form keeps a reference to this variable: without letting go of it,
            // the next round would replace the element just added.
            unset($element);
        }
        $mform->hideIf('allowcrossgroupedit', 'allowcrossgroupview', 'notchecked');
    }

    /**
     * The availability section: optional due and cut-off dates.
     *
     * @param MoodleQuickForm $mform The form being built.
     * @return void
     */
    protected function add_availability_elements($mform) {
        // Availability: optional due and cut-off dates.
        $mform->addElement('header', 'availability', get_string('availability', 'mod_vimipad'));

        $mform->addElement(
            'date_time_selector',
            'duedate',
            get_string('duedate', 'mod_vimipad'),
            ['optional' => true]
        );
        $mform->addHelpButton('duedate', 'duedate', 'mod_vimipad');

        $mform->addElement(
            'date_time_selector',
            'cutoffdate',
            get_string('cutoffdate', 'mod_vimipad'),
            ['optional' => true]
        );
        $mform->addHelpButton('cutoffdate', 'cutoffdate', 'mod_vimipad');
    }

    /**
     * The constraints section: the limits a teacher may put on a map.
     *
     * @param MoodleQuickForm $mform The form being built.
     * @return void
     */
    protected function add_constraint_elements($mform) {
        // Map requirements: enforced as a hard gate when the learner submits.
        $mform->addElement('header', 'constraints', get_string('constraints', 'mod_vimipad'));

        $mform->addElement(
            'textarea',
            'requiredconcepts',
            get_string('requiredconcepts', 'mod_vimipad'),
            ['rows' => 3, 'cols' => 40]
        );
        $mform->setType('requiredconcepts', PARAM_TEXT);
        $mform->addHelpButton('requiredconcepts', 'requiredconcepts', 'mod_vimipad');

        $mform->addElement(
            'textarea',
            'forbiddenconcepts',
            get_string('forbiddenconcepts', 'mod_vimipad'),
            ['rows' => 3, 'cols' => 40]
        );
        $mform->setType('forbiddenconcepts', PARAM_TEXT);
        $mform->addHelpButton('forbiddenconcepts', 'forbiddenconcepts', 'mod_vimipad');

        $mform->addElement(
            'textarea',
            'allowedrelationtypes',
            get_string('allowedrelationtypes', 'mod_vimipad'),
            ['rows' => 2, 'cols' => 40]
        );
        $mform->setType('allowedrelationtypes', PARAM_TEXT);
        $mform->addHelpButton('allowedrelationtypes', 'allowedrelationtypes', 'mod_vimipad');

        $mform->addElement('text', 'minnodes', get_string('minnodes', 'mod_vimipad'), ['size' => 3]);
        $mform->setType('minnodes', PARAM_INT);
        $mform->setDefault('minnodes', 0);
        $mform->addHelpButton('minnodes', 'minnodes', 'mod_vimipad');

        $mform->addElement('text', 'minrelations', get_string('minrelations', 'mod_vimipad'), ['size' => 3]);
        $mform->setType('minrelations', PARAM_INT);
        $mform->setDefault('minrelations', 0);
        $mform->addHelpButton('minrelations', 'minrelations', 'mod_vimipad');

        $mform->setExpanded('constraints', false);

        $this->standard_grading_coursemodule_elements();
    }

    /**
     * Add the completion rules to the completion section.
     *
     * The same rules appear in the forms for default and bulk completion. There the
     * names of all elements carry a suffix.
     *
     * @return string[] The names of the added rule elements.
     */
    public function add_completion_rules(): array {
        $mform = $this->_form;
        $suffix = $this->get_suffix();

        $submit = 'completionsubmit' . $suffix;
        $mform->addElement(
            'advcheckbox',
            $submit,
            get_string('completionsubmit', 'mod_vimipad'),
            get_string('completionsubmit_label', 'mod_vimipad')
        );
        $mform->addHelpButton($submit, 'completionsubmit', 'mod_vimipad');
        $mform->setDefault($submit, 0);

        // Minimum concepts: an enable checkbox plus a number.
        $minnodes = 'completionminnodes' . $suffix;
        $enabled = 'completionminnodesenabled' . $suffix;
        $groupname = 'completionminnodesgroup' . $suffix;
        $group = [];
        $group[] =& $mform->createElement('checkbox', $enabled, '', get_string('completionminnodes', 'mod_vimipad'));
        $group[] =& $mform->createElement('text', $minnodes, '', ['size' => 3]);
        $mform->setType($minnodes, PARAM_INT);
        $mform->addGroup($group, $groupname, get_string('completionminnodesgroup', 'mod_vimipad'), [' '], false);
        $mform->addHelpButton($groupname, 'completionminnodesgroup', 'mod_vimipad');
        $mform->disabledIf($minnodes, $enabled, 'notchecked');
        $mform->setDefault($minnodes, self::DEFAULT_MINNODES);

        $graded = 'completiongraded' . $suffix;
        $mform->addElement(
            'advcheckbox',
            $graded,
            get_string('completiongraded', 'mod_vimipad'),
            get_string('completiongraded_label', 'mod_vimipad')
        );
        $mform->addHelpButton($graded, 'completiongraded', 'mod_vimipad');
        $mform->setDefault($graded, 0);

        return [$submit, $groupname, $graded];
    }

    /**
     * Whether any completion rule added by this form is enabled.
     *
     * @param array $data The submitted form data.
     * @return bool
     */
    public function completion_rule_enabled($data): bool {
        $suffix = $this->get_suffix();
        return !empty($data['completionsubmit' . $suffix])
            || !empty($data['completiongraded' . $suffix])
            || (!empty($data['completionminnodesenabled' . $suffix]) && (int) $data['completionminnodes' . $suffix] > 0);
    }

    /**
     * Derive the checkbox of the minimum rule, which is not stored, from its number.
     *
     * @param array $defaultvalues The values the form starts with, changed in place.
     * @return void
     */
    public function data_preprocessing(&$defaultvalues): void {
        parent::data_preprocessing($defaultvalues);
        $suffix = $this->get_suffix();
        $minnodes = 'completionminnodes' . $suffix;
        $defaultvalues['completionminnodesenabled' . $suffix] = empty($defaultvalues[$minnodes]) ? 0 : 1;
        if (empty($defaultvalues[$minnodes])) {
            $defaultvalues[$minnodes] = self::DEFAULT_MINNODES;
        }
    }

    /**
     * Turn the checkbox and the number of the minimum rule into the stored number.
     *
     * The forms for default and bulk completion store what this leaves behind without
     * asking the activity again.
     *
     * @param stdClass $data The submitted data, changed in place.
     * @return void
     */
    public function data_postprocessing($data): void {
        parent::data_postprocessing($data);
        vimipad_prepare_completion_fields($data, $this->get_suffix());
    }

    /**
     * Validate the completion detail rules.
     *
     * @param array $data Submitted data.
     * @param array $files Submitted files.
     * @return array Validation errors keyed by element name.
     */
    public function validation($data, $files): array {
        $errors = parent::validation($data, $files);
        $suffix = $this->get_suffix();
        if (!empty($data['completionminnodesenabled' . $suffix]) && (int) $data['completionminnodes' . $suffix] < 1) {
            $errors['completionminnodesgroup' . $suffix] = get_string('completionminnodes_error', 'mod_vimipad');
        }

        // Group-map and Moodle's core group mode must be consistent (bidirectional):
        // a group map needs an actual group mode, and an activity that runs in a
        // group mode must be a group map. When the course forces the group mode,
        // the field is locked and cannot be the culprit, so we only flag the map
        // option in that case.
        $groupmode = (int) ($data['groupmode'] ?? NOGROUPS);
        $collaborationmode = (int) ($data['collaborationmode'] ?? 0);
        $forced = !empty($this->_course->groupmodeforce);
        $grouperror = self::group_mode_error($collaborationmode, $groupmode, $forced);
        if ($grouperror) {
            $errors[$grouperror[0]] = get_string($grouperror[1], 'mod_vimipad');
        }

        if (isset($data['grade']) && (int) $data['grade'] < 0) {
            // A negative modgrade value selects a Moodle scale. ViMi Pad grades
            // in points only; the manual grading UI has no scale domain.
            $errors['grade'] = get_string('error:scalesnotsupported', 'mod_vimipad');
        }
        if (
            !empty($data['duedate']) && !empty($data['cutoffdate'])
                && (int) $data['cutoffdate'] < (int) $data['duedate']
        ) {
            $errors['cutoffdate'] = get_string('cutoffbeforedue', 'mod_vimipad');
        }
        return $errors;
    }

    /**
     * The group-map / group-mode consistency error, if any.
     *
     * Pure decision function shared conceptually with the server-side repair in
     * vimipad_enforce_group_consistency(): a group map needs a group mode, and a
     * group mode needs a group map. Under a forced course group mode the group
     * mode field is locked, so the map option is flagged instead.
     *
     * @param int $collaborationmode The ViMi Pad map mode.
     * @param int $groupmode The Moodle core group mode.
     * @param bool $forced Whether the course forces the group mode.
     * @return array{0: string, 1: string}|null [field, stringkey], or null if consistent.
     */
    public static function group_mode_error(int $collaborationmode, int $groupmode, bool $forced): ?array {
        $isgroupmap = $collaborationmode === \mod_vimipad\local\service\workspace_service::MODE_GROUP;
        if ($isgroupmap && $groupmode === NOGROUPS) {
            return [$forced ? 'collaborationmode' : 'groupmode', 'error:groupmapneedsgroupmode'];
        }
        if (!$isgroupmap && $groupmode !== NOGROUPS) {
            return ['collaborationmode', 'error:groupmodeneedsgroupmap'];
        }
        return null;
    }
}
