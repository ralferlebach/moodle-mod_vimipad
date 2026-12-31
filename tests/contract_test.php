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

// This walks through all of the plugin, not through one class. Naming classes
// would leave the declarations of the others out of the coverage figures.
// phpcs:disable moodle.PHPUnit.TestCaseCovers

use core_external\external_api;
use mod_vimipad\local\service\consensus_service;
use mod_vimipad\local\service\workspace_service;

/**
 * What the plugin declares to Moodle holds: services, tasks, settings, privacy.
 *
 * Every web service function is called the way the browser does, through Moodle's
 * own entry, by somebody who may and by everybody who may not. A function added
 * later fails here until it is in the list, and so cannot ship without either.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class contract_test extends \advanced_testcase {
    /** @var \stdClass The activity: groups work on maps, a submission needs consent. */
    private \stdClass $instance;

    /** @var \stdClass[] People by role in this test. */
    private array $people = [];

    /** @var int The map of the group. */
    private int $wsid;

    /** @var int The group of the learner. */
    private int $groupid;

    /**
     * One activity with a map of a group.
     *
     * @param array $settings Settings of the activity.
     * @return void
     */
    private function prepare(array $settings = []): void {
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $this->instance = $generator->create_module('vimipad', $settings + [
            'course' => $course->id, 'collaborationmode' => workspace_service::MODE_GROUP,
            'groupmode' => SEPARATEGROUPS, 'requireallteamsubmit' => 1, 'journalallowprivate' => 1,
        ]);
        $this->people = [
            'learner' => $generator->create_and_enrol($course, 'student'),
            'peer' => $generator->create_and_enrol($course, 'student'),
            'other group' => $generator->create_and_enrol($course, 'student'),
            'teacher' => $generator->create_and_enrol($course, 'editingteacher'),
            'suspended' => $generator->create_and_enrol($course, 'student', null, 'manual', 0, 0, ENROL_USER_SUSPENDED),
            'stranger' => $generator->create_user(),
        ];
        $groups = [$generator->create_group(['courseid' => $course->id]), $generator->create_group(['courseid' => $course->id])];
        $this->groupid = (int) $groups[0]->id;
        foreach (['learner' => 0, 'peer' => 0, 'suspended' => 0, 'other group' => 1] as $who => $group) {
            groups_add_member($groups[$group], $this->people[$who]);
        }
        $this->setUser($this->people['learner']);
        $context = \context_module::instance($this->instance->cmid);
        $this->wsid = (int) (new workspace_service())
            ->get_or_create_for_user($this->instance, $context, (int) $this->people['learner']->id, $this->groupid)->id;
        $this->call('apply_operation', [
            'baserevision' => 0, 'operationtype' => 'node_create',
            'payloadjson' => '{"stableid":"node_aaaaaaaaaaaa","type":"concept","label":"Water"}',
        ]);
    }

    /**
     * Call a function the way the browser does.
     *
     * @param string $function The name without the component.
     * @param array $args Arguments besides the activity and the map.
     * @return array The data, or the exception as Moodle hands it out.
     */
    private function call(string $function, array $args): array {
        global $DB;
        $_POST['sesskey'] = sesskey();
        $class = 'mod_vimipad\\external\\' . $function;
        $known = array_keys($class::execute_parameters()->keys);
        $args += array_intersect_key(
            [
                'cmid' => $this->instance->cmid, 'workspaceid' => $this->wsid, 'groupid' => $this->groupid,
                'statetoken' => consensus_service::state_token(
                    $this->instance,
                    $DB->get_record('vimipad_workspace', ['id' => $this->wsid], '*', MUST_EXIST)
                ),
                'snapshotid' => (int) $DB->get_field('vimipad_snapshot', 'MAX(id)', ['workspaceid' => $this->wsid]),
            ],
            array_flip($known)
        );
        return external_api::call_external_function('mod_vimipad_' . $function, $args, true);
    }

    /**
     * All functions in an order that works: arguments, and whether it only reads.
     *
     * @return array[]
     */
    private static function functions(): array {
        $target = ['targettype' => 'node', 'targetstableid' => 'node_aaaaaaaaaaaa'];
        $document = '{"generator":"mod_vimipad","formatversion":1,"data":'
            . '{"nodes":[{"stableid":"node_bbbbbbbbbbbb","label":"Ice"}]}}';
        return [
            'get_workspace' => [[], true],
            'get_workspace_elements' => [['kind' => 'nodes', 'afterid' => 0, 'limit' => 10], true],
            'get_constraint_status' => [[], true],
            'poll_changes' => [['sincerevision' => 0], true],
            'get_push_subscription' => [[], true],
            'get_revision_state' => [['revision' => 1], true],
            'get_operations' => [['torevision' => 5, 'fromrevision' => 1], true],
            'get_layout_history' => [[], true],
            'get_history' => [['from' => 'start', 'to' => 'now'], true],
            'get_journal_entries' => [[], true],
            'get_consensus_status' => [[], true],
            'apply_arrangement' => [['baserevision' => 1, 'baselayoutjson' => '',
                'layoutjson' => '{"v":1,"pos":{"node_aaaaaaaaaaaa":{"x":9,"y":9}},"size":{}}'], false],
            'apply_operation' => [['baserevision' => 1, 'operationtype' => 'node_update',
                'payloadjson' => '{"stableid":"node_aaaaaaaaaaaa","label":"Snow"}'], false],
            'save_layout' => [['layoutjson' => '{"v":1,"pos":{"node_aaaaaaaaaaaa":{"x":100,"y":100}},"size":{}}'], false],
            'acquire_lock' => [$target, false],
            'renew_lock' => [$target, false],
            'release_lock' => [$target, false],
            'add_journal_entry' => [['entrytext' => 'Today', 'private' => 1], false],
            'import_map' => [['json' => $document, 'mode' => 'append'], false],
            'import_map_all_groups' => [['json' => $document, 'mode' => 'append'], false],
            'start_consensus' => [[], false],
            'cancel_consensus' => [[], false],
            'confirm_consensus' => [[], false],
            'create_snapshot' => [[], false],
            'get_contributions' => [[], true],
        ];
    }

    /**
     * A summary of everything stored, to notice any change.
     *
     * @return string
     */
    private function stored(): string {
        global $DB;
        $state = [];
        foreach ($DB->get_tables(false) as $table) {
            if (str_starts_with($table, 'vimipad')) {
                $state[$table] = $DB->get_records($table, null, 'id');
            }
        }
        return json_encode($state);
    }

    /**
     * Every declared function exists, does what it declares, and is in the list above.
     *
     * @return void
     */
    public function test_every_service_is_declared_as_it_is(): void {
        global $CFG;
        $functions = [];
        include($CFG->dirroot . '/mod/vimipad/db/services.php');
        $names = array_map(static fn(string $name): string => substr($name, strlen('mod_vimipad_')), array_keys($functions));
        $this->assertEqualsCanonicalizing(array_keys(self::functions()), $names);
        foreach ($functions as $name => $function) {
            $method = new \ReflectionMethod($function['classname'], $function['methodname'] ?? 'execute');
            $declared = $function['classname']::execute_parameters()->keys;
            $this->assertSame(
                array_keys($declared),
                array_map(static fn(\ReflectionParameter $p): string => $p->getName(), $method->getParameters()),
                $name
            );
            $this->assertTrue($function['ajax'], $name);
            [, $readonly] = self::functions()[substr($name, strlen('mod_vimipad_'))];
            $this->assertSame($readonly ? 'read' : 'write', $function['type'], $name);
            foreach (array_filter(array_map('trim', explode(',', $function['capabilities'] ?? ''))) as $capability) {
                $this->assertNotNull(get_capability_info($capability), $name);
            }
        }

        $tasks = [];
        include($CFG->dirroot . '/mod/vimipad/db/tasks.php');
        foreach ($tasks as $task) {
            $object = new $task['classname']();
            $this->assertInstanceOf(\core\task\scheduled_task::class, $object);
            $this->assertNotSame('', $object->get_name());
        }
    }

    /**
     * The group works through all functions; what is declared to read only does
     * change nothing.
     *
     * @return void
     */
    public function test_the_group_can_do_everything_it_is_meant_to(): void {
        global $DB;
        $this->prepare();
        foreach (self::functions() as $function => [$args, $readonly]) {
            // Only who manages the activity may write into the maps of all groups, and
            // who starts a vote has voted.
            $this->setUser($this->people[match ($function) {
                'import_map_all_groups', 'get_contributions' => 'teacher',
                'confirm_consensus' => 'peer',
                default => 'learner',
            }]);
            if ($function === 'create_snapshot') {
                // In this activity a map is submitted by the vote, and that has just happened.
                $this->assertTrue($this->call($function, $args)['error']);
                $this->assertSame(1, $DB->count_records('vimipad_snapshot', ['workspaceid' => $this->wsid]));
                continue;
            }
            $before = $this->stored();
            $reply = $this->call($function, $args);
            $this->assertFalse($reply['error'], $function . ': ' . json_encode($reply['exception'] ?? null));
            if ($function === 'renew_lock') {
                // Renewed within the same second, a lease looks as it did.
                $this->assertTrue($reply['data']['acquired']);
            } else if ($readonly) {
                $this->assertSame($before, $this->stored(), $function);
            } else {
                $this->assertNotSame($before, $this->stored(), $function);
            }
            if ($function === 'cancel_consensus') {
                $this->call('start_consensus', []);
            }
        }
    }

    /**
     * Whoever has no business with this map gets no answer out of it and changes
     * nothing in it, through none of the functions.
     *
     * @return void
     */
    public function test_nobody_else_gets_in(): void {
        global $DB;
        $this->prepare();
        foreach (['other group', 'suspended', 'stranger', 'guest', 'nobody'] as $who) {
            match ($who) {
                'guest' => $this->setGuestUser(),
                'nobody' => $this->setUser(0),
                default => $this->setUser($this->people[$who]),
            };
            foreach (self::functions() as $function => [$args]) {
                $before = $this->stored();
                $reply = $this->call($function, $args);
                $this->assertTrue($reply['error'], "$who: $function");
                $this->assertArrayNotHasKey('data', $reply, "$who: $function");
                $this->assertStringNotContainsString('Water', json_encode($reply), "$who: $function");
                $this->assertSame($before, $this->stored(), "$who: $function");
            }
        }
        $this->assertSame('Water', $DB->get_field('vimipad_node', 'label', ['workspaceid' => $this->wsid]));
    }

    /**
     * The id of an activity one may use opens no map of another one.
     *
     * @return void
     */
    public function test_a_map_answers_to_its_own_activity_only(): void {
        $this->prepare();
        $foreign = $this->wsid;
        $this->prepare();
        foreach (self::functions() as $function => [$args]) {
            $class = 'mod_vimipad\\external\\' . $function;
            if (!isset($class::execute_parameters()->keys['workspaceid'])) {
                continue;
            }
            $before = $this->stored();
            $reply = $this->call($function, ['workspaceid' => $foreign] + $args);
            $this->assertTrue($reply['error'], $function);
            $this->assertSame($before, $this->stored(), $function);
        }
    }

    /**
     * Requests that make no sense are refused in words, not with an error in the code.
     *
     * @return void
     */
    public function test_nonsense_is_refused(): void {
        $this->prepare(['requireallteamsubmit' => 0]);
        foreach (
            [
                ['apply_operation', ['baserevision' => 1, 'operationtype' => 'node_create', 'payloadjson' => 'text']],
                ['apply_operation', ['baserevision' => 1, 'operationtype' => 'explode', 'payloadjson' => '{}']],
                ['apply_operation', ['baserevision' => 0, 'operationtype' => 'node_create', 'payloadjson' => '{"type":"concept"}']],
                ['get_workspace_elements', ['kind' => 'secrets', 'afterid' => 0, 'limit' => 10]],
                ['add_journal_entry', ['entrytext' => '   ', 'private' => 0]],
                ['add_journal_entry', ['entrytext' => str_repeat('x', 2000000), 'private' => 0]],
                ['save_layout', ['layoutjson' => 'text']],
                ['save_layout', ['origin' => 'import'] + self::functions()['save_layout'][0]],
                ['apply_arrangement', ['layoutjson' => 'text'] + self::functions()['apply_arrangement'][0]],
                ['get_history', ['from' => 'start', 'to' => 'k99']],
                ['save_layout', ['layoutjson' => '{}', 'mode' => 'sideways']],
                ['import_map', ['json' => 'text', 'mode' => 'append']],
                ['import_map', ['mode' => 'sideways'] + self::functions()['import_map'][0]],
                ['import_map_all_groups', ['mode' => 'sideways'] + self::functions()['import_map'][0]],
                ['get_revision_state', ['revision' => 99]],
                ['acquire_lock', ['targettype' => 'planet', 'targetstableid' => 'x']],
                ['start_consensus', []],
            ] as [$function, $args]
        ) {
            $before = $this->stored();
            $reply = $this->call($function, $args);
            if ($function !== 'get_revision_state') {
                $this->assertTrue($reply['error'], $function . ' ' . substr(json_encode($args), 0, 100));
            }
            $this->assertSame($before, $this->stored(), $function);
        }
    }

    /**
     * Replacing a map takes a template lock with it only for whom manages the
     * template, for one map as for the maps of all groups.
     *
     * @return void
     */
    public function test_replacing_a_locked_map(): void {
        global $DB;
        $this->prepare();
        $DB->set_field('vimipad_node', 'metadatajson', '{"locked":true}', ['workspaceid' => $this->wsid]);
        $replace = ['mode' => 'replace'] + self::functions()['import_map'][0];

        $before = $this->stored();
        $reply = $this->call('import_map', $replace);
        $this->assertSame('error:elementlocked', $reply['exception']->errorcode);
        $this->assertSame($before, $this->stored());

        $this->setUser($this->people['teacher']);
        foreach (['import_map', 'import_map_all_groups'] as $function) {
            $DB->set_field('vimipad_node', 'metadatajson', '{"locked":true}', ['workspaceid' => $this->wsid, 'deleted' => 0]);
            $this->assertFalse($this->call($function, $replace)['error'], $function);
            $this->assertSame(['Ice'], $DB->get_fieldset_select(
                'vimipad_node',
                'label',
                'workspaceid = ? AND deleted = 0',
                [$this->wsid]
            ));
        }
    }

    /**
     * The settings page of the plugin builds, with a default for every setting that
     * the code relies on.
     *
     * @return void
     */
    public function test_settings(): void {
        global $CFG;
        require_once($CFG->libdir . '/adminlib.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        $page = admin_get_root(true, true)->locate('modsettingvimipad');
        $this->assertInstanceOf(\admin_settingpage::class, $page);
        // The menu shows what the file declares, all of it. Outside of a class, or Xdebug would
        // not recognise the file and count none of its branches.
        $declared = new \admin_settingpage('declared', 'Declared');
        \Closure::bind(static function (string $vimifile, \admin_settingpage $settings): void {
            $ADMIN = (object) ['fulltree' => true];
            include($vimifile);
        }, null, null)($CFG->dirroot . '/mod/vimipad/settings.php', $declared);
        $this->assertSame(array_keys((array) $declared->settings), array_keys((array) $page->settings));
        if (function_exists('vimi_keep_branches')) {
            // The measurement of branches, see .github/scripts/branch_coverage.php.
            vimi_keep_branches();
        }
        $defaults = [];
        foreach ($page->settings as $setting) {
            $this->assertNotSame('', (string) $setting->visiblename);
            $this->assertNotSame('', $setting->output_html($setting->get_setting() ?? $setting->get_defaultsetting()));
            $defaults[$setting->name] = $setting->get_defaultsetting();
        }
        // What reaches beyond the site is off until somebody turns it on.
        $this->assertEquals(0, $defaults['pushenabled']);
        $this->assertSame('', (string) $defaults['pushjwtkey']);
        $this->assertInstanceOf(
            \admin_setting_configpasswordunmask::class,
            array_values(array_filter((array) $page->settings, static fn($s): bool => $s->name === 'pushjwtkey'))[0]
        );
    }

    /**
     * Every subplugin says what it is and that it keeps no personal data.
     *
     * @return void
     */
    public function test_subplugins(): void {
        foreach (['vimipadform', 'vimipadassess'] as $type) {
            foreach (array_keys(\core_component::get_plugin_list($type)) as $name) {
                $provider = "\\{$type}_{$name}\\privacy\\provider";
                $this->assertTrue(is_subclass_of($provider, \core_privacy\local\metadata\null_provider::class), $provider);
                $this->assertTrue(get_string_manager()->string_exists($provider::get_reason(), "{$type}_{$name}"), $provider);
                $this->assertTrue(get_string_manager()->string_exists('pluginname', "{$type}_{$name}"), $provider);
                $info = \core_plugin_manager::instance()->get_plugin_info("{$type}_{$name}");
                $this->assertSame($name, $info->name);
                $this->assertIsBool($info->is_uninstall_allowed());
            }
        }
        foreach (\mod_vimipad\local\form\registry::all() as $profile => $form) {
            $config = $form->to_array();
            $this->assertSame($profile, $config['profile']);
            $this->assertContains($config['defaultshape'], $config['allowedshapes'], $profile);
        }
    }

    /**
     * Links to a map and to the overview survive a backup.
     *
     * @return void
     */
    public function test_links_in_a_backup(): void {
        global $CFG;
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
        require_once($CFG->dirroot . '/backup/moodle2/backup_plan_builder.class.php');
        require_once($CFG->dirroot . '/backup/moodle2/restore_plan_builder.class.php');
        require_once($CFG->dirroot . '/mod/vimipad/backup/moodle2/backup_vimipad_activity_task.class.php');
        require_once($CFG->dirroot . '/mod/vimipad/backup/moodle2/restore_vimipad_activity_task.class.php');
        $text = "<a href=\"$CFG->wwwroot/mod/vimipad/view.php?id=5\">x</a> $CFG->wwwroot/mod/vimipad/index.php?id=7";
        $encoded = \backup_vimipad_activity_task::encode_content_links($text);
        $this->assertSame('<a href="$@VIMIPADVIEWBYID*5@$">x</a> $@VIMIPADINDEX*7@$', $encoded);
        $this->assertCount(2, \restore_vimipad_activity_task::define_decode_rules());
        $this->assertCount(1, \restore_vimipad_activity_task::define_decode_contents());
        $this->assertSame([], \restore_vimipad_activity_task::define_restore_log_rules());
    }
}
