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

/**
 * What the events about single steps in an activity have in common.
 *
 * Their names are the names of the buttons and headings for the same thing. None of them
 * contains what somebody has written.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class activity_event extends \core\event\base {
    /** @var string The table of the object. */
    protected const TABLE = '';

    /** @var string What happened to it: c, r, u or d. */
    protected const CRUD = 'c';

    /** @var int The educational level. */
    protected const LEVEL = self::LEVEL_TEACHING;

    /** @var string The language string with the name. */
    protected const NAME = '';

    /** @var string The tab where it happened. */
    protected const TAB = 'grade';

    /**
     * Initialise event parameters.
     *
     * @return void
     */
    protected function init(): void {
        $this->data['objecttable'] = static::TABLE;
        $this->data['crud'] = static::CRUD;
        $this->data['edulevel'] = static::LEVEL;
    }

    /**
     * What the person did, for the description: "... in the activity" follows.
     *
     * @return string
     */
    abstract protected function what(): string;

    /**
     * The name of the event.
     *
     * @return string
     */
    public static function get_name(): string {
        return get_string(static::NAME, 'mod_vimipad');
    }

    /**
     * The description for the logs.
     *
     * @return string
     */
    public function get_description(): string {
        return "The user with id '{$this->userid}' {$this->what()} in the vimipad activity with course module id "
            . "'{$this->contextinstanceid}'.";
    }

    /**
     * Where it happened.
     *
     * @return \moodle_url
     */
    public function get_url(): \moodle_url {
        return new \moodle_url('/mod/vimipad/view.php', ['id' => $this->contextinstanceid, 'tab' => static::TAB]);
    }

    /**
     * The table of the object, for restored logs. Its id there is not known.
     *
     * @return array
     */
    public static function get_objectid_mapping(): array {
        return ['db' => static::TABLE, 'restore' => \core\event\base::NOT_MAPPED];
    }

    /**
     * No other ids need to be mapped in restored logs.
     *
     * @return bool
     */
    public static function get_other_mapping(): bool {
        return false;
    }
}
