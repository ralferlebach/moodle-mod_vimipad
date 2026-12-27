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

namespace mod_vimipad\local;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/adminlib.php');

/**
 * An address of the push service in the settings of the plugin.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class push_url_setting extends \admin_setting_configtext {
    /** @var callable Says whether an address is good enough. */
    private $issafe;

    /**
     * Constructor.
     *
     * @param string $name The name of the setting.
     * @param string $visiblename Its label.
     * @param string $description What it is for.
     * @param callable $issafe Says whether an address is good enough.
     */
    public function __construct($name, $visiblename, $description, callable $issafe) {
        $this->issafe = $issafe;
        parent::__construct($name, $visiblename, $description, '', PARAM_RAW_TRIMMED);
    }

    /**
     * Whether an address can be saved. It can always be left out.
     *
     * @param string $data What was entered.
     * @return true|string True, or what is wrong.
     */
    public function validate($data) {
        $valid = parent::validate($data);
        if ($valid !== true || $data === '' || ($this->issafe)($data)) {
            return $valid;
        }
        return get_string('error:pushurl', 'mod_vimipad');
    }
}
