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

namespace mod_vimipad\api;

use mod_vimipad\local\service\reconstruction_service;
use mod_vimipad\local\service\snapshot_service;

/**
 * Public, stable facade for reading a reconstructed map state.
 *
 * A map's authoritative history lives in the server-validated operation log.
 * This facade lets a dependent plugin (e.g. a question type embedding a map,
 * a gallery or a report) read the current value of a map, or reconstruct the
 * surviving state at any revision, without knowing the internal service layout.
 *
 * Access control is the caller's responsibility: this facade only reads and does
 * NOT check capabilities, groups or context, and a workspace id alone says
 * nothing about who may see the map. Callers must decide that first;
 * {@see workspaces} answers it by the activity's own rules.
 *
 * This class is part of the intentionally stable contract under
 * \mod_vimipad\api; its signatures are treated as stable across minor releases,
 * while the internal implementation under \mod_vimipad\local may change freely.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class map {
    /**
     * Reconstruct the surviving state of a map at a given revision.
     *
     * The returned array has three keys — 'nodes', 'relations' and
     * 'containers' — each a list of stdClass records for elements that are
     * live (not deleted) at that revision. Relations whose endpoints no longer
     * exist are omitted.
     *
     * The revision must be non-negative. A revision beyond the workspace's
     * current revision simply yields the full current state (all operations
     * are replayed); callers that need strict upper-bound enforcement should
     * check against the workspace's current revision themselves.
     *
     * @param int $workspaceid The workspace id.
     * @param int $revision The revision to rebuild (inclusive); must be >= 0.
     * @return array The reconstructed state: nodes, relations, containers.
     * @throws \invalid_parameter_exception If the revision is negative.
     */
    public static function state_at(int $workspaceid, int $revision): array {
        if ($revision < 0) {
            throw new \invalid_parameter_exception('revision must be non-negative');
        }
        return (new reconstruction_service())->reconstruct($workspaceid, $revision);
    }

    /**
     * Read the current value of an existing map.
     *
     * The result has the structure a submitted snapshot and an export carry,
     * because all three are built by the same code: 'profile', 'revision',
     * 'nodes', 'relations', 'containers', 'memberships', 'layout' (positions and
     * sizes, or null if none was saved) and 'metadata'. It can be encoded as
     * JSON as it is and handed to the read-only editor. Deleted elements, and
     * relations whose source or target no longer exists, are left out.
     *
     * The method only reads. It creates no workspace and no snapshot, and it
     * changes neither the revision nor the layout nor the operation log.
     *
     * Access control is the caller's responsibility, see the class description.
     *
     * @param int $workspaceid The workspace id.
     * @param string $profile The diagram profile whose layout is wanted, normally
     *     the default profile of the activity.
     * @return array The normalised map value.
     * @throws \dml_missing_record_exception If the workspace does not exist.
     */
    public static function current_value(int $workspaceid, string $profile): array {
        global $DB;

        $workspace = $DB->get_record('vimipad_workspace', ['id' => $workspaceid], '*', MUST_EXIST);
        return (new snapshot_service())->build_normalized($workspace, $profile);
    }
}
