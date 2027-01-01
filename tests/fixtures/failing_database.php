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

namespace mod_vimipad\fixtures;

/**
 * The database, until it refuses to write into a table.
 *
 * @package    mod_vimipad
 * @category   test
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class failing_database {
    /**
     * Constructor.
     *
     * @param \moodle_database $database The database.
     * @param string $table The table.
     * @param int $before How many times writing into it still works.
     */
    public function __construct(
        /** @var \moodle_database The database. */
        private \moodle_database $database,
        /** @var string The table. */
        private string $table,
        /** @var int How many times writing into it still works. */
        private int $before
    ) {
    }

    /**
     * Pass on a call.
     *
     * @param string $name The method.
     * @param array $arguments Its arguments.
     * @return mixed What the database answers.
     */
    public function __call(string $name, array $arguments): mixed {
        $writes = in_array($name, ['insert_record', 'update_record', 'set_field'], true);
        if ($writes && $arguments[0] === $this->table && $this->before-- <= 0) {
            throw new \dml_write_exception('Out of order');
        }
        return $this->database->$name(...$arguments);
    }

    /**
     * Do something for which the database breaks down, and clean up as Moodle does at the end of such a page.
     *
     * What should be taken back needs a test without a transaction of its own, see preventResetByRollback().
     *
     * @param string $table The table.
     * @param int $before How many times writing into it still works.
     * @param callable $way What to do.
     * @return bool Whether it broke down.
     */
    public static function during(string $table, int $before, callable $way): bool {
        global $DB;
        $real = $DB;
        $outer = $real->is_transaction_started();
        $DB = new self($real, $table, $before);
        try {
            $way();
            return false;
        } catch (\dml_write_exception $broken) {
            return true;
        } finally {
            $DB = $real;
            if (!$outer && $DB->is_transaction_started()) {
                $DB->force_transaction_rollback();
            }
        }
    }
}
