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

namespace mod_vimipad\local\service;

use mod_vimipad\local\clock;
use stdClass;

/**
 * What teachers write about a submission or a part of it.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class annotation_service {
    /**
     * Store an annotation.
     *
     * @param int $snapshotid The submission.
     * @param string $targettype What it is about: map, node or relation.
     * @param string $targetstableid The element, or an empty text for the whole map.
     * @param string $text The text, kept as it was typed.
     * @param int $userid Who writes it.
     * @return int Its id.
     */
    public function add(int $snapshotid, string $targettype, string $targetstableid, string $text, int $userid): int {
        global $DB;

        $now = clock::now();
        return (int) $DB->insert_record('vimipad_annotation', (object) [
            'snapshotid' => $snapshotid,
            'targettype' => $targettype,
            'targetstableid' => $targetstableid !== '' ? $targetstableid : null,
            'commenttext' => $text,
            'commentformat' => FORMAT_PLAIN,
            'userid' => $userid,
            'timecreated' => $now,
            'timemodified' => $now,
        ]);
    }

    /**
     * The annotations of a submission, the oldest first.
     *
     * @param int $snapshotid The submission.
     * @return stdClass[]
     */
    public function get_all(int $snapshotid): array {
        global $DB;

        return $DB->get_records('vimipad_annotation', ['snapshotid' => $snapshotid], 'timecreated ASC, id ASC');
    }
}
