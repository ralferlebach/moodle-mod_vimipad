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
 * The switches of the stories about AI: an AI provider that asks nobody, and what goes with it.
 *
 *   php control.php install        put the provider into this site, which has to be one for tests
 *   php control.php env            create a course for the stories, and print the variables for Playwright
 *   php control.php reset          forget the calls of the provider, so that every case begins anew
 *   php control.php calls          the calls so far as JSON: which case, never what was asked
 *   php control.php site 0|1       AI in ViMi Pad on this site
 *   php control.php activity 0|1   AI in the activities of the stories
 *   php control.php policy 0|1     whether the teacher has agreed to the AI policy
 *   php control.php right 0|1      whether teachers may use AI in the activities of the stories
 *   php control.php remove         take the provider out again
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// phpcs:disable moodle.Files.MoodleInternal.MoodleInternalGlobalState

// A tool for the command line only, whatever becomes of a copy on a web server.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../../../config.php');
require_once($CFG->libdir . '/clilib.php');
require_once($CFG->libdir . '/enrollib.php');
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->dirroot . '/course/modlib.php');
require_once($CFG->dirroot . '/group/lib.php');
require_once($CFG->dirroot . '/user/lib.php');

\core\session\manager::set_user(get_admin());

/**
 * The AI providers of this site that can be asked, apart from the one for tests.
 *
 * @return string[]
 */
function vimipad_ai_others(): array {
    $action = \core_ai\aiactions\generate_text::class;
    $providers = \core\di::get(\core_ai\manager::class)->get_providers_for_actions([$action], true)[$action] ?? [];
    return array_values(array_filter(
        array_map(static fn(object $provider): string => get_class($provider), $providers),
        static fn(string $name): bool => !str_starts_with($name, 'aiprovider_vimipadtest')
    ));
}

/**
 * Run one of Moodle's own scripts.
 *
 * @param string $script The script in the folder admin/cli.
 * @param string $arguments Its arguments.
 */
function vimipad_ai_run(string $script, string $arguments): void {
    global $CFG;
    // Since Moodle 5.1 the scripts are outside of what the web server shows.
    $folder = is_file("$CFG->dirroot/admin/cli/$script") ? $CFG->dirroot : dirname($CFG->dirroot);
    passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("$folder/admin/cli/$script") . " $arguments 1>&2", $code);
    if ($code !== 0) {
        cli_error("$script: $code");
    }
}

/**
 * Create the course of the stories.
 *
 * @return array Its activities, submissions and people.
 */
function vimipad_ai_seed(): array {
    global $CFG, $DB;

    $now = time();
    $course = create_course((object) [
        'fullname' => 'AI in ViMi Pad ' . $now, 'shortname' => 'vimiai' . $now, 'category' => 1, 'numsections' => 1,
        // Individual maps have no groups of their own. They follow the course.
        'groupmode' => SEPARATEGROUPS, 'groupmodeforce' => 1,
    ]);
    $people = [];
    $enrol = enrol_get_plugin('manual');
    $instance = $DB->get_record('enrol', ['courseid' => $course->id, 'enrol' => 'manual'], '*', MUST_EXIST);
    // Nobody is to be welcomed by e-mail.
    $instance->customint4 = 0;
    $DB->update_record('enrol', $instance);
    foreach (
        ['ada' => ['Ada', 'Author', 'student'], 'ben' => ['Ben', 'Builder', 'student'],
            'teacher' => ['Tay', 'Teacher', 'editingteacher'], 'tutor' => ['Uma', 'Tutor', 'teacher']] as $key => $person
    ) {
        $people[$key] = user_create_user((object) [
            'username' => "vimiai_{$key}_$course->id", 'password' => 'Vimi!pad_' . $key . '1', 'firstname' => $person[0],
            'lastname' => $person[1], 'email' => "vimiai_{$key}_$course->id@example.invalid", 'confirmed' => 1,
            'mnethostid' => $CFG->mnet_localhost_id, 'auth' => 'manual',
        ]);
        $enrol->enrol_user($instance, $people[$key], $DB->get_field('role', 'id', ['archetype' => $person[2]], IGNORE_MULTIPLE));
    }
    $groups = [];
    foreach (['A' => ['ada', 'tutor'], 'B' => ['ben']] as $name => $members) {
        $groups[$name] = groups_create_group((object) ['courseid' => $course->id, 'name' => "Group $name"]);
        array_map(static fn(string $member): bool => groups_add_member($groups[$name], $people[$member]), $members);
    }

    $map = static function (array $labels, array $relations): array {
        $id = static fn(int $i): string => sprintf('node_%012x', $i + 1);
        return [
            'nodes' => array_map(static fn(int $i): array => [
                'stableid' => $id($i), 'type' => 'concept', 'label' => $labels[$i],
            ], array_keys($labels)),
            'relations' => array_map(static fn(int $i): array => [
                'stableid' => sprintf('rel_%012x', $i + 1), 'sourceid' => $id($relations[$i][0]),
                'targetid' => $id($relations[$i][2]), 'label' => $relations[$i][1], 'direction' => 1,
            ], array_keys($relations)),
            'layout' => ['v' => 1, 'pos' => array_combine(array_map($id, array_keys($labels)), array_map(
                static fn(int $i): array => ['x' => 850 + 250 * $i, 'y' => 700 + 160 * ($i % 2)],
                array_keys($labels)
            ))],
        ];
    };
    $leaf = $map(['Sunlight', 'Chlorophyll', 'Glucose'], [[1, 'absorbs', 0], [1, 'helps to make', 2]]);
    $volcano = $map(['Magma', 'Crust', 'Volcano'], [[0, 'rises through', 1], [0, 'erupts from', 2]]);
    $drops = $map(['Vapour', 'Cloud', 'Rain'], [[0, 'condenses to', 1], [1, 'releases', 2]]);
    $model = $map(['Stomata', 'Carbon dioxide'], [[0, 'let in', 1]]);

    $activities = [];
    foreach (['graded' => 'Energy of a leaf', 'answers' => 'Water in the air'] as $key => $name) {
        $activities[$key] = add_moduleinfo((object) [
            'modulename' => 'vimipad', 'module' => $DB->get_field('modules', 'id', ['name' => 'vimipad'], MUST_EXIST),
            'course' => $course->id, 'section' => 1, 'visible' => 1, 'name' => $name, 'intro' => 'Draw what you know.',
            'introformat' => FORMAT_HTML, 'cmidnumber' => '', 'defaultprofile' => 'conceptmap', 'collaborationmode' => 0,
            'gradingmode' => 0,
            'grade' => 100, 'aienabled' => 1,
        ], $course);
    }
    $DB->set_field('vimipad', 'referencemapjson', json_encode(['profile' => 'conceptmap'] + $model), [
        'id' => $activities['graded']->instance,
    ]);

    // Ada hands in her leaf herself, in the browser. The others have handed in already.
    $submissions = [];
    $workspaces = new \mod_vimipad\local\service\workspace_service();
    $handin = ['leaf' => ['graded', 'ada', $leaf], 'volcano' => ['graded', 'ben', $volcano], 'drops' => ['answers', 'ada', $drops]];
    foreach ($handin as $key => [$activity, $author, $data]) {
        $vimipad = $DB->get_record('vimipad', ['id' => $activities[$activity]->instance], '*', MUST_EXIST);
        $context = context_module::instance($activities[$activity]->coursemodule);
        (new \mod_vimipad\local\service\import_service())->import_json(json_encode([
            'generator' => 'mod_vimipad', 'formatversion' => 1, 'profile' => 'conceptmap', 'data' => $data,
        ]), $workspaces->get_or_create_for_user($vimipad, $context, (int) $people[$author]), (int) $people[$author], 'replace');
        if ($key !== 'leaf') {
            $workspace = $workspaces->find_for_user($vimipad, (int) $people[$author]);
            $submission = (new \mod_vimipad\local\service\snapshot_service())
                ->create_submission($vimipad, $workspace, $context, (int) $people[$author]);
            $submissions[$key] = (int) $submission['snapshot']->id;
        }
    }
    foreach ($activities as $activity) {
        // A tutor may use AI here. What a tutor may not is look into another group.
        $role = $DB->get_field('role', 'id', ['archetype' => 'teacher'], IGNORE_MULTIPLE);
        assign_capability('mod/vimipad:useai', CAP_ALLOW, $role, context_module::instance($activity->coursemodule)->id, true);
    }

    // What the provider is to be asked, and what it says. Nobody's name may be among it.
    $names = ['Ada', 'Author', 'Ben', 'Builder', 'Tay', 'vimiai_', 'example.invalid'];
    $leafwords = ['Sunlight', 'Chlorophyll', 'Glucose', 'Chlorophyll absorbs Sunlight'];
    $volcanowords = ['Magma', 'Crust', 'Volcano', 'Magma erupts from Volcano'];
    $dropwords = ['Vapour', 'Cloud', 'Rain', 'Cloud releases Rain'];
    $modelwords = ['Stomata let in Carbon dioxide'];
    set_config('cases', json_encode([
        [
            'id' => 'leaf', 'must' => [...$leafwords, ...$modelwords], 'mustnot' => [...$volcanowords, ...$dropwords, ...$names],
            'replies' => ["The leaf map names the light and its product, and lacks the stomata.\nSCORE: 80"],
        ], [
            'id' => 'volcano', 'must' => [...$volcanowords, ...$modelwords], 'mustnot' => [...$leafwords, ...$dropwords, ...$names],
            'replies' => ["The volcano map has nothing to do with a leaf.\nSCORE: 35"],
        ], [
            'id' => 'drops', 'must' => $dropwords, 'mustnot' => [...$leafwords, ...$volcanowords, ...$modelwords, ...$names],
            'replies' => [
                "First answer: nothing of what was asked for.\nSCORE: 0",
                'Second answer: a nice map, without any number.',
                "Third answer: undecided.\nSCORE: 40\nSCORE: 60",
                "Fourth answer: carried away.\nSCORE: 250",
                '',
                '!503',
                "Seventh answer: sound, after all.\nSCORE: 65",
            ],
        ],
    ]), 'aiprovider_vimipadtest');

    return [
        'course' => (int) $course->id, 'people' => $people, 'groups' => $groups,
        'activities' => array_map(static fn(object $activity): int => (int) $activity->coursemodule, $activities),
        'submissions' => $submissions,
    ];
}

[$command, $on] = [$argv[1] ?? '', ($argv[2] ?? '') === '1'];
$plugin = 'aiprovider_vimipadtest';
$place = $CFG->dirroot . '/ai/provider/vimipadtest';
$seed = json_decode((string) get_config($plugin, 'seed'), true) ?: [];
switch ($command) {
    case 'install':
        if ($others = vimipad_ai_others()) {
            cli_error('This site can ask ' . implode(', ', $others) . '. These stories are for a site that can ask nobody.');
        }
        $files = ['version.php', 'lang/en/aiprovider_vimipadtest.php', 'classes/provider.php',
            'classes/process_generate_text.php', 'classes/privacy/provider.php'];
        foreach ($files as $file) {
            check_dir_exists(dirname("$place/$file"));
            // They are kept as texts, so that a copy of this folder on a web server is no plugin.
            copy(__DIR__ . "/provider/$file.txt", "$place/$file");
        }
        if (!(new ReflectionMethod(\core_ai\provider::class, 'get_action_list'))->isStatic()) {
            $file = "$place/classes/provider.php";
            file_put_contents($file, str_replace('public static function', 'public function', file_get_contents($file)));
        }
        vimipad_ai_run('upgrade.php', '--non-interactive');
        break;

    case 'env':
        $manager = \core\di::get(\core_ai\manager::class);
        if (!method_exists($manager, 'create_provider_instance')) {
            set_config('enabled', 1, $plugin);
            core_plugin_manager::reset_caches();
        } else if (!$DB->record_exists('ai_providers', ['provider' => $plugin . '\provider'])) {
            $manager->create_provider_instance(classname: '\\' . $plugin . '\provider', name: 'Test oracle', enabled: true);
        }
        if ($others = vimipad_ai_others()) {
            cli_error('This site can ask ' . implode(', ', $others) . '.');
        }
        $seed = vimipad_ai_seed();
        set_config('seed', json_encode($seed), $plugin);
        set_config('calls', '[]', $plugin);
        set_config('enableai', '1', 'mod_vimipad');
        \core_ai\manager::user_policy_accepted($seed['people']['teacher'], context_system::instance()->id);
        \core_ai\manager::user_policy_accepted($seed['people']['tutor'], context_system::instance()->id);
        echo "export VIMIPAD_AI_CONTROL='" . __FILE__ . "'\n";
        echo "export VIMIPAD_AI_SEED='" . json_encode($seed) . "'\n";
        break;

    case 'reset':
        set_config('calls', '[]', $plugin);
        break;

    case 'calls':
        echo get_config($plugin, 'calls');
        break;

    case 'site':
        set_config('enableai', $on ? '1' : '0', 'mod_vimipad');
        break;

    case 'activity':
        foreach ($seed['activities'] as $cmid) {
            $DB->set_field('vimipad', 'aienabled', (int) $on, ['id' => get_coursemodule_from_id('vimipad', $cmid)->instance]);
        }
        break;

    case 'policy':
        $DB->delete_records('ai_policy_register', ['userid' => $seed['people']['teacher']]);
        cache::make('core', 'ai_policy')->delete($seed['people']['teacher']);
        if ($on) {
            \core_ai\manager::user_policy_accepted($seed['people']['teacher'], context_system::instance()->id);
        }
        break;

    case 'right':
        $role = $DB->get_field('role', 'id', ['archetype' => 'editingteacher'], IGNORE_MULTIPLE);
        foreach ($seed['activities'] as $cmid) {
            assign_capability(
                'mod/vimipad:useai',
                $on ? CAP_ALLOW : CAP_PREVENT,
                $role,
                context_module::instance($cmid)->id,
                true
            );
        }
        break;

    case 'remove':
        vimipad_ai_run('uninstall_plugins.php', "--plugins=$plugin --run");
        remove_dir($place);
        break;

    default:
        cli_error('What to do? See the top of ' . __FILE__);
}
