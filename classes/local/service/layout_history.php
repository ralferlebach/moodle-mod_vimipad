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

/**
 * Every layout a map has had, one after the other.
 *
 * Most rows hold only what has changed since the row before; now and then there is a whole
 * layout, so that nobody has to begin at the beginning. Nothing is ever removed.
 *
 * A row carries the revision of the content at the time it was saved. As operations and layouts
 * take turns at the write lock of the map, a layout with revision n came after operation n and
 * before operation n + 1. So the revision and the id of the row together are a place in the
 * history of the map, also where many layouts share a revision or a second.
 * Internal (\mod_vimipad\local).
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class layout_history {
    /** @var int A whole layout is written at least this often. */
    public const WHOLE_EVERY = 50;

    /** @var string[] The parts of a layout, each a map by stable id. */
    public const PARTS = ['pos', 'size', 'route'];

    /**
     * Add a layout to the history, unless nothing has changed.
     *
     * The caller holds the lock of the layout.
     *
     * @param int $workspaceid The workspace id.
     * @param string $profile The diagram profile.
     * @param string $layoutjson The whole layout as it has just been stored.
     * @param int $userid The acting user id.
     * @param string $origin How it came about, see operation_type::ORIGINS.
     * @param int $batch The step it is a part of, or 0.
     * @return void
     */
    public static function add(
        int $workspaceid,
        string $profile,
        string $layoutjson,
        int $userid,
        string $origin = 'edit',
        int $batch = 0
    ): void {
        global $DB;

        $rows = self::newest_rows($workspaceid, $profile);
        $before = self::build($rows);
        $now = self::decode($layoutjson);
        $change = $rows === [] ? null : self::difference($before, $now);
        if ($change !== null && array_filter($change) === []) {
            return;
        }
        $changejson = $change === null ? '' : json_encode(['v' => 1] + array_filter($change));
        $whole = $change === null || count($rows) >= self::WHOLE_EVERY || strlen($changejson) >= strlen($layoutjson);
        $DB->insert_record('vimipad_layouthist', (object) [
            'workspaceid' => $workspaceid,
            'profile' => $profile,
            'revision' => (int) ($DB->get_field('vimipad_workspace', 'currentrevision', ['id' => $workspaceid]) ?: 0),
            'layoutjson' => $whole ? $layoutjson : $changejson,
            'isdelta' => $whole ? 0 : 1,
            'origin' => $origin,
            'batch' => $batch,
            'modifiedby' => $userid,
            'timecreated' => clock::now(),
        ]);
    }

    /**
     * The newest row up to a place in the history.
     *
     * @param int $workspaceid The workspace id.
     * @param string $profile The diagram profile.
     * @param int|null $revision The highest revision, or null for the present.
     * @return int The id of the row, or 0 if there was no layout yet.
     */
    public static function newest_id(int $workspaceid, string $profile, ?int $revision = null): int {
        global $DB;

        $sql = 'SELECT MAX(id) FROM {vimipad_layouthist} WHERE workspaceid = :wid AND profile = :profile';
        $params = ['wid' => $workspaceid, 'profile' => $profile];
        if ($revision !== null) {
            $sql .= ' AND revision <= :revision';
            $params['revision'] = $revision;
        }
        return (int) $DB->get_field_sql($sql, $params);
    }

    /**
     * The whole layout at a row of the history.
     *
     * @param int $workspaceid The workspace id.
     * @param string $profile The diagram profile.
     * @param int $rowid The row, or 0 for the time before the first layout.
     * @return string The layout as JSON, or ''.
     */
    public static function at(int $workspaceid, string $profile, int $rowid): string {
        $rows = $rowid > 0 ? self::newest_rows($workspaceid, $profile, $rowid) : [];
        if ($rows === []) {
            return '';
        }
        $last = end($rows);
        return $last->isdelta ? self::encode(self::build($rows)) : (string) $last->layoutjson;
    }

    /**
     * All layouts, each of them whole.
     *
     * @param int $workspaceid The workspace id.
     * @param string $profile The diagram profile.
     * @return \Generator The layouts as JSON by the revision they carry, in order. A revision can occur several times.
     */
    public static function all(int $workspaceid, string $profile): \Generator {
        global $DB;

        $layout = self::decode('');
        $rows = $DB->get_recordset(
            'vimipad_layouthist',
            ['workspaceid' => $workspaceid, 'profile' => $profile],
            'id ASC',
            'id, revision, layoutjson, isdelta'
        );
        try {
            foreach ($rows as $row) {
                $layout = $row->isdelta ? self::apply($layout, (string) $row->layoutjson) : self::decode((string) $row->layoutjson);
                yield (int) $row->revision => $row->isdelta ? self::encode($layout) : (string) $row->layoutjson;
            }
        } finally {
            $rows->close();
        }
    }

    /**
     * The rows from the last whole layout up to a place.
     *
     * @param int $workspaceid The workspace id.
     * @param string $profile The diagram profile.
     * @param int $upto The last row, or 0 for the present.
     * @return \stdClass[] The rows in order. The first one is a whole layout.
     */
    private static function newest_rows(int $workspaceid, string $profile, int $upto = 0): array {
        global $DB;

        $where = 'workspaceid = :wid AND profile = :profile';
        $params = ['wid' => $workspaceid, 'profile' => $profile];
        if ($upto > 0) {
            $where .= ' AND id <= :upto';
            $params['upto'] = $upto;
        }
        $whole = (int) $DB->get_field_select('vimipad_layouthist', 'MAX(id)', "$where AND isdelta = 0", $params);
        return array_values($DB->get_records_select(
            'vimipad_layouthist',
            "$where AND id >= :whole",
            $params + ['whole' => $whole],
            'id ASC',
            'id, layoutjson, isdelta'
        ));
    }

    /**
     * Put a whole layout and its changes together.
     *
     * @param \stdClass[] $rows The rows in order.
     * @return array The layout by its parts.
     */
    private static function build(array $rows): array {
        $layout = self::decode('');
        foreach ($rows as $row) {
            $layout = $row->isdelta ? self::apply($layout, (string) $row->layoutjson) : self::decode((string) $row->layoutjson);
        }
        return $layout;
    }

    /**
     * The parts of a stored layout.
     *
     * @param string $json The layout, in the present or in the oldest form, or ''.
     * @return array The maps of {@see PARTS} by name.
     */
    public static function decode(string $json): array {
        $raw = json_decode($json, true);
        $raw = is_array($raw) ? $raw : [];
        if ($raw !== [] && !array_intersect_key($raw, ['v' => 1, 'pos' => 1, 'size' => 1, 'route' => 1])) {
            // The oldest layouts are the bare positions.
            $raw = ['pos' => $raw];
        }
        $out = [];
        foreach (self::PARTS as $part) {
            $out[$part] = is_array($raw[$part] ?? null) ? $raw[$part] : [];
        }
        return $out;
    }

    /**
     * Write a layout down.
     *
     * @param array $layout The layout by its parts.
     * @return string The layout as JSON.
     */
    public static function encode(array $layout): string {
        $out = ['v' => 1, 'pos' => (object) $layout['pos'], 'size' => (object) $layout['size']];
        return json_encode($out + ($layout['route'] ? ['route' => $layout['route']] : []));
    }

    /**
     * What has to be done to get from one layout to another. Null takes an entry away.
     *
     * @param array $before The one.
     * @param array $after The other.
     * @return array The changes by part.
     */
    public static function difference(array $before, array $after): array {
        $out = [];
        foreach (self::PARTS as $part) {
            $out[$part] = array_fill_keys(array_keys(array_diff_key($before[$part], $after[$part])), null);
            foreach ($after[$part] as $id => $value) {
                // Compared as numbers: 10 and 10.0 are the same place.
                if (!array_key_exists($id, $before[$part]) || $before[$part][$id] != $value) {
                    $out[$part][$id] = $value;
                }
            }
        }
        return $out;
    }

    /**
     * Carry out a change.
     *
     * @param array $layout The layout by its parts.
     * @param string $change The change as JSON.
     * @return array The layout by its parts.
     */
    public static function apply(array $layout, string $change): array {
        foreach (self::decode($change) as $part => $entries) {
            foreach ($entries as $id => $value) {
                if ($value === null) {
                    unset($layout[$part][$id]);
                } else {
                    $layout[$part][$id] = $value;
                }
            }
        }
        return $layout;
    }
}
