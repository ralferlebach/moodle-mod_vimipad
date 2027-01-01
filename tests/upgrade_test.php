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

namespace mod_vimipad;

/**
 * Upgrades from older versions: they end with the tables of a new installation, and
 * no map is lost on the way.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     ::xmldb_vimipad_upgrade
 */
final class upgrade_test extends \advanced_testcase {
    /** @var string[] What the settings of an activity looked like in the first version. */
    private const FIRST_FIELDS = [
        'id', 'course', 'name', 'intro', 'introformat', 'defaultprofile', 'collaborationmode', 'gradingmode', 'aienabled',
        'timecreated', 'timemodified',
    ];

    /**
     * Take the tables back to an older version, let the test fill them, and upgrade.
     *
     * @param int $from That version.
     * @param callable $age Changes the tables, given the database manager.
     * @param callable|null $fill Fills them.
     * @return void
     */
    private function upgrade(int $from, callable $age, ?callable $fill = null): void {
        global $CFG, $DB;
        require_once($CFG->libdir . '/upgradelib.php');
        require_once($CFG->dirroot . '/mod/vimipad/db/upgrade.php');
        $this->resetAfterTest();
        // Some databases end a transaction with every change of a table.
        $this->preventResetByRollback();
        set_config('version', $from, 'mod_vimipad');
        $manager = $DB->get_manager();
        try {
            $age($manager);
            $DB->reset_caches();
            if ($fill !== null) {
                $fill();
            }
        } finally {
            // Whatever goes wrong above, the tables have to be whole again afterwards.
            $done = xmldb_vimipad_upgrade($from);
            $DB->reset_caches();
        }
        $this->assertTrue($done);
        $this->assertEmpty($manager->check_database_schema(
            $manager->get_install_xml_schema(),
            ['extratables' => false]
        ));
    }

    /**
     * From the very first version, which knew nothing but the activity itself.
     *
     * @return void
     */
    public function test_from_the_first_version(): void {
        global $DB;
        $id = 0;
        $this->upgrade(
            2026072500,
            function (\database_manager $manager) use ($DB): void {
                foreach ($DB->get_tables(false) as $table) {
                    if (str_starts_with($table, 'vimipad_')) {
                        $manager->drop_table(new \xmldb_table($table));
                    }
                }
                foreach (array_diff(array_keys($DB->get_columns('vimipad', false)), self::FIRST_FIELDS) as $field) {
                    $manager->drop_field(new \xmldb_table('vimipad'), new \xmldb_field($field));
                }
            },
            function () use ($DB, &$id): void {
                $id = $DB->insert_record('vimipad', (object) [
                    'course' => 1, 'name' => 'Old', 'intro' => '', 'introformat' => FORMAT_HTML, 'defaultprofile' => 'mindmap',
                    'timecreated' => 1, 'timemodified' => 1,
                ]);
            }
        );
        // An activity of that time has the defaults, and those take no right away.
        $old = $DB->get_record('vimipad', ['id' => $id], '*', MUST_EXIST);
        $this->assertSame(['Old', 'mindmap'], [$old->name, $old->defaultprofile]);
        $this->assertEquals(
            [100, 0, 0, 1, 1],
            [$old->grade, $old->cutoffdate, $old->minnodes, $old->allowcrossgroupview, $old->allowcrossgroupedit]
        );
        $this->assertNull($old->referencemapjson);
    }

    /**
     * From the version before the tables became stricter, with data that has to change
     * with them.
     *
     * @return void
     */
    public function test_data_that_changes(): void {
        global $DB;
        $ids = [];
        $this->upgrade(
            2026072736,
            function (\database_manager $manager): void {
                $members = new \xmldb_table('vimipad_membership');
                $manager->drop_index($members, new \xmldb_index(
                    'containerid-itemtype-itemstableid',
                    XMLDB_INDEX_UNIQUE,
                    ['containerid', 'itemtype', 'itemstableid']
                ));
                $manager->add_index($members, new \xmldb_index(
                    'containerid-itemtype',
                    XMLDB_INDEX_NOTUNIQUE,
                    ['containerid', 'itemtype']
                ));
                foreach (
                    [
                        ['vimipad_layout', 'layoutrevision'], ['vimipad', 'referencemapjson'], ['vimipad_snapshot', 'cohortjson'],
                        ['vimipad', 'journalallowprivate'], ['vimipad_snapshot', 'gradepending'],
                    ] as [$table, $field]
                ) {
                    $manager->drop_field(new \xmldb_table($table), new \xmldb_field($field));
                }
                $manager->drop_table(new \xmldb_table('vimipad_layouthist'));
            },
            function () use ($DB, &$ids): void {
                $member = ['containerid' => 1, 'itemtype' => 'node', 'itemstableid' => 'node_a', 'sortorder' => 0];
                $ids['first'] = $DB->insert_record('vimipad_membership', (object) $member);
                $DB->insert_record('vimipad_membership', (object) $member);
                $ids['other'] = $DB->insert_record('vimipad_membership', (object) (['itemstableid' => 'node_b'] + $member));
                $DB->insert_record('vimipad_layout', (object) [
                    'workspaceid' => 1, 'profile' => 'tree', 'layoutjson' => '{}', 'timemodified' => 4711,
                ]);
                $snapshot = ['workspaceid' => 1, 'revision' => 1, 'submittedby' => 1, 'status' => 1, 'timecreated' => 1];
                $ids['map'] = $DB->insert_record('vimipad_snapshot', (object) ($snapshot + ['snapshotjson' => '{"nodes":[]}']));
                $ids['empty'] = $DB->insert_record('vimipad_snapshot', (object) ($snapshot + ['snapshotjson' => '']));
                $references = ['map' => $ids['map'], 'empty' => $ids['empty'], 'gone' => 999999, 'none' => null];
                foreach ($references as $name => $reference) {
                    $ids["with $name"] = $DB->insert_record('vimipad', (object) [
                        'course' => 1, 'name' => $name, 'intro' => '', 'referencesnapshotid' => $reference,
                    ]);
                }
            }
        );
        $this->assertEqualsCanonicalizing([$ids['first'], $ids['other']], array_keys($DB->get_records('vimipad_membership')));
        $this->assertEquals(4711, $DB->get_field('vimipad_layout', 'layoutrevision', ['workspaceid' => 1]));
        foreach (['map' => '{"nodes":[]}', 'empty' => null, 'gone' => null, 'none' => null] as $name => $expected) {
            $this->assertSame($expected, $DB->get_field('vimipad', 'referencemapjson', ['id' => $ids["with $name"]]), $name);
        }
        $this->assertNull($DB->get_field('vimipad_snapshot', 'cohortjson', ['id' => $ids['map']]));
        $this->assertEquals(0, $DB->get_field('vimipad_snapshot', 'gradepending', ['id' => $ids['map']]));
    }

    /**
     * On tables that are up to date already, no step changes anything.
     *
     * @return void
     */
    public function test_steps_can_be_repeated(): void {
        global $DB;
        $instance = $this->getDataGenerator()->create_module('vimipad', [
            'course' => $this->getDataGenerator()->create_course()->id, 'grade' => 7,
        ]);
        $before = $DB->get_records('vimipad');
        $this->upgrade(2026072500, static fn() => null);
        $this->assertEquals($before, $DB->get_records('vimipad'));
        $this->assertEquals(7, $before[$instance->id]->grade);
    }

    /**
     * Maps that were opened again are no submissions any more, all others stay as they are.
     *
     * @return void
     */
    public function test_reopened_submissions(): void {
        global $DB;
        $ids = [];
        $this->upgrade(2026122901, static fn(\database_manager $manager) => null, function () use ($DB, &$ids): void {
            foreach (['in' => [1, 7], 'reopened' => [0, 8], 'open' => [0, null]] as $name => [$locked, $snapshotid]) {
                $ids[$name] = $DB->insert_record('vimipad_workspace', (object) [
                    'vimipadid' => 1, 'userid' => count($ids) + 5, 'locked' => $locked, 'submittedsnapshotid' => $snapshotid,
                    'timecreated' => 1, 'timemodified' => 1,
                ]);
            }
        });
        $now = array_map(fn(int $id) => $DB->get_field('vimipad_workspace', 'submittedsnapshotid', ['id' => $id]), $ids);
        $this->assertEquals(['in' => 7, 'reopened' => null, 'open' => null], $now);
    }

    /**
     * A history of the layout that was full has lost its beginning. Where the known part begins is noted down, for
     * such a history only.
     *
     * @return void
     */
    public function test_a_full_layout_history(): void {
        global $DB;
        $first = [];
        $this->upgrade(
            2026123000,
            function (\database_manager $manager): void {
                $manager->drop_field(new \xmldb_table('vimipad_layout'), new \xmldb_field('historyfrom'));
            },
            function () use ($DB, &$first): void {
                foreach ([1 => 400, 2 => 399] as $workspaceid => $count) {
                    $DB->insert_record('vimipad_layout', (object) [
                        'workspaceid' => $workspaceid, 'profile' => 'conceptmap', 'layoutjson' => '{}', 'modifiedby' => 2,
                        'timemodified' => 1,
                    ]);
                    $row = (object) [
                        'workspaceid' => $workspaceid, 'profile' => 'conceptmap', 'revision' => 1, 'layoutjson' => '{}',
                        'timecreated' => 1,
                    ];
                    $first[$workspaceid] = $DB->insert_record('vimipad_layouthist', $row);
                    $DB->insert_records('vimipad_layouthist', array_fill(0, $count - 1, $row));
                }
            }
        );
        $this->assertEquals(
            [1 => $first[1], 2 => 0],
            $DB->get_records_menu('vimipad_layout', [], 'workspaceid', 'workspaceid, historyfrom')
        );
    }
}
