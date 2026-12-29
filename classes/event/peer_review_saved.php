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

namespace mod_vimipad\event;

/**
 * Somebody saved a peer review. It does not say of whom, because reviews are anonymous.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class peer_review_saved extends \mod_vimipad\local\activity_event {
    /** @var string The table of the object. */
    protected const TABLE = 'vimipad_peerreview';

    /** @var string What happened to it. */
    protected const CRUD = 'u';

    /** @var int The educational level. */
    protected const LEVEL = self::LEVEL_PARTICIPATING;

    /** @var string The language string with the name. */
    protected const NAME = 'peerreviewyours';

    /** @var string The tab where it happened. */
    protected const TAB = 'peer';

    /**
     * What the person did.
     *
     * @return string
     */
    protected function what(): string {
        return "saved the peer review with id '{$this->objectid}'";
    }
}
