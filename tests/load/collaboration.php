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
 * Prepares and checks the load run with several people on one map.
 *
 *     php mod/vimipad/tests/load/collaboration.php seed [people] [groups] > collab.json
 *     k6 run -e FIXTURE=collab.json vimipad-collaboration.k6.js
 *     php mod/vimipad/tests/load/collaboration.php verify collab.json summary.json
 *
 * Seeding makes a course with one group of people on one ViMi Pad, or several of them, and a
 * web service token for each. Verifying looks at what the run left in the database: nothing
 * that was confirmed may be lost, and nothing may be there that was refused.
 *
 * The comparison of polling and push, see push.mjs, uses two more: "push on|off|deaf|restore"
 * switches the site between them, and "hint <workspaceid> <revision>" sends a hint once more.
 * "leave <username>" takes somebody of the test out of the groups.
 *
 * Intended for a disposable site. Never point it at production.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// phpcs:disable moodle.Files.MoodleInternal.MoodleInternalGlobalState

// A tool for the command line only. This stands before everything else, so a copy
// in a site installed from a Git checkout neither runs nor says anything on the web.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

// Read before Moodle changes the working directory.
$documents = [];
if (($argv[1] ?? '') === 'verify') {
    foreach ([2, 3] as $number) {
        $documents[] = $document = json_decode((string) @file_get_contents($argv[$number] ?? ''));
        if (!is_object($document)) {
            fwrite(STDERR, 'Not readable: ' . ($argv[$number] ?? '(missing)') . "\n");
            exit(1);
        }
    }
}

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../../config.php');
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->dirroot . '/course/modlib.php');
require_once($CFG->dirroot . '/group/lib.php');
require_once($CFG->dirroot . '/user/lib.php');
require_once($CFG->libdir . '/enrollib.php');

$action = $argv[1] ?? '';

if ($action === 'seed') {
    $people = max(1, (int) ($argv[2] ?? 10));
    $groups = max(1, min($people, (int) ($argv[3] ?? 1)));
    $password = random_string(20) . 'aA1!';
    $now = time();
    \core\session\manager::set_user(get_admin());
    $course = create_course((object) [
        'fullname' => 'ViMi Pad together ' . $now, 'shortname' => 'vimitogether' . $now, 'category' => 1,
    ]);
    $groupids = [];
    for ($i = 0; $i < $groups; $i++) {
        $groupids[] = groups_create_group((object) ['courseid' => $course->id, 'name' => 'Load ' . ($i + 1)]);
    }
    $created = add_moduleinfo((object) [
        'modulename' => 'vimipad', 'module' => $DB->get_field('modules', 'id', ['name' => 'vimipad'], MUST_EXIST),
        'course' => $course->id, 'section' => 1, 'visible' => 1, 'name' => 'Load map', 'intro' => '',
        'introformat' => FORMAT_HTML, 'cmidnumber' => '', 'defaultprofile' => 'conceptmap', 'collaborationmode' => 1,
        'groupmode' => SEPARATEGROUPS, 'gradingmode' => 0, 'aienabled' => 0,
    ], $course);

    set_config('enablewebservices', 1);
    $protocols = array_filter(explode(',', (string) get_config('core', 'webserviceprotocols')));
    set_config('webserviceprotocols', implode(',', array_unique([...$protocols, 'rest'])));
    $userrole = $DB->get_field('role', 'id', ['shortname' => 'user'], MUST_EXIST);
    assign_capability('webservice/rest:use', CAP_ALLOW, $userrole, context_system::instance()->id, true);
    $serviceid = $DB->insert_record('external_services', (object) [
        'name' => 'ViMi Pad together ' . $now, 'shortname' => 'vimipadtogether' . $now, 'enabled' => 1,
        'restrictedusers' => 0, 'downloadfiles' => 0, 'uploadfiles' => 0, 'timecreated' => $now, 'timemodified' => $now,
    ]);
    foreach (['get_workspace', 'poll_changes', 'apply_operation', 'save_layout', 'get_push_subscription'] as $name) {
        $DB->insert_record('external_services_functions', (object) [
            'externalserviceid' => $serviceid, 'functionname' => 'mod_vimipad_' . $name,
        ]);
    }

    $manual = enrol_get_plugin('manual');
    $enrol = $DB->get_record('enrol', ['courseid' => $course->id, 'enrol' => 'manual'], '*', MUST_EXIST);
    $student = $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
    $service = $DB->get_record('external_services', ['id' => $serviceid], '*', MUST_EXIST);
    $tokens = [];
    $usernames = [];
    for ($i = 0; $i < $people; $i++) {
        $name = 'vimi_together_' . $now . '_' . $i;
        $userid = user_create_user((object) [
            'username' => $name, 'firstname' => 'Load', 'lastname' => 'Tester ' . $i, 'email' => $name . '@example.invalid',
            'confirmed' => 1, 'mnethostid' => $CFG->mnet_localhost_id, 'auth' => 'manual', 'password' => $password,
        ], true, false);
        $manual->enrol_user($enrol, $userid, $student);
        groups_add_member($groupids[$i % $groups], $userid);
        $usernames[] = $name;
        $tokens[] = \core_external\util::generate_token(
            EXTERNAL_TOKEN_PERMANENT,
            $service,
            $userid,
            context_system::instance()
        );
    }
    $instance = $DB->get_record('vimipad', ['id' => $created->instance], '*', MUST_EXIST);
    $workspaceids = array_map(static fn(int $groupid): int => (int) (new \mod_vimipad\local\service\workspace_service())
        ->get_or_create_for_group($instance, $groupid)->id, $groupids);
    // The person with the number n belongs to the group with the number n modulo the number of groups.
    echo json_encode([
        'baseurl' => $CFG->wwwroot, 'cmid' => (int) $created->coursemodule, 'workspaceid' => $workspaceids[0],
        'tokens' => $tokens, 'workspaceids' => $workspaceids, 'groupids' => $groupids, 'usernames' => $usernames,
        'password' => $password,
    ]) . "\n";
    exit(0);
}

if ($action === 'push') {
    // The settings as they were are kept beside the plugin's own until they are restored.
    $names = ['pushenabled', 'pushpublishurl'];
    $kept = json_decode((string) get_config('mod_vimipad', 'loadtestkept'), true);
    if ($kept === null) {
        $kept = array_combine($names, array_map(static fn($name) => (string) get_config('mod_vimipad', $name), $names));
        set_config('loadtestkept', json_encode($kept), 'mod_vimipad');
    }
    $settings = match ($argv[2] ?? '') {
        'on' => ['pushenabled' => 1, 'pushpublishurl' => $kept['pushpublishurl']],
        'off' => ['pushenabled' => 0, 'pushpublishurl' => $kept['pushpublishurl']],
        // People stay connected to the hub, and Moodle does not reach it.
        'deaf' => ['pushenabled' => 1, 'pushpublishurl' => 'http://127.0.0.1:9/.well-known/mercure'],
        'restore' => $kept,
        default => exit(1),
    };
    foreach ($settings as $name => $value) {
        set_config($name, $value, 'mod_vimipad');
    }
    if ($argv[2] === 'restore') {
        unset_config('loadtestkept', 'mod_vimipad');
    }
    echo json_encode(['enabled' => \mod_vimipad\local\service\push_service::is_enabled()]) . "\n";
    exit(0);
}

if ($action === 'hint') {
    $sent = \mod_vimipad\local\service\push_service::publish((int) ($argv[2] ?? 0), (int) ($argv[3] ?? 0));
    echo json_encode(['sent' => $sent]) . "\n";
    exit($sent ? 0 : 1);
}

if ($action === 'leave' && str_starts_with($argv[2] ?? '', 'vimi_together_')) {
    $userid = (int) $DB->get_field('user', 'id', ['username' => $argv[2]], MUST_EXIST);
    foreach ($DB->get_fieldset_select('groups_members', 'groupid', 'userid = ?', [$userid]) as $groupid) {
        groups_remove_member($groupid, $userid);
    }
    exit(0);
}

if ($action === 'verify') {
    [$fixture, $summary] = $documents;
    $workspace = $DB->get_record('vimipad_workspace', ['id' => (int) $fixture->workspaceid], '*', MUST_EXIST);
    $problems = [];
    $expect = function (string $what, $expected, $found) use (&$problems): void {
        $ok = $expected === $found;
        echo ($ok ? 'ok    ' : 'WRONG ') . $what . ': ' . json_encode($found)
            . ($ok ? '' : ' instead of ' . json_encode($expected)) . "\n";
        if (!$ok) {
            $problems[] = $what;
        }
    };

    $revisions = array_map('intval', $DB->get_fieldset_select(
        'vimipad_operation',
        'revision',
        'workspaceid = ? ORDER BY revision',
        [$workspace->id]
    ));
    $last = (int) $workspace->currentrevision;
    $expect('changes in the log, as many as were confirmed', (int) $summary->confirmed, count($revisions));
    $expect('revisions without a gap or a double', true, $revisions === ($last ? range(1, $last) : []));

    // The map as it stands has to be the map the log leads to.
    $rebuilt = (new \mod_vimipad\local\service\reconstruction_service())->reconstruct((int) $workspace->id, $last);
    foreach (
        ['nodes' => ['vimipad_node', ['stableid', 'label']],
        'relations' => ['vimipad_relation', ['stableid', 'sourceid', 'targetid', 'label']]] as $kind => [$table, $fields]
    ) {
        $flat = function (array $rows) use ($fields): array {
            $list = array_map(fn($row) => implode('|', array_map(fn($f) => (string) $row->$f, $fields)), $rows);
            sort($list);
            return array_values($list);
        };
        $stored = $flat($DB->get_records($table, ['workspaceid' => $workspace->id, 'deleted' => 0]));
        $expect("$kind in the map and in the log are the same", true, $stored === $flat($rebuilt[$kind]));
        echo '      ' . count($stored) . " $kind\n";
    }
    $dangling = $DB->count_records_sql(
        'SELECT COUNT(r.id) FROM {vimipad_relation} r
      LEFT JOIN {vimipad_node} s ON s.workspaceid = r.workspaceid AND s.stableid = r.sourceid AND s.deleted = 0
      LEFT JOIN {vimipad_node} t ON t.workspaceid = r.workspaceid AND t.stableid = r.targetid AND t.deleted = 0
          WHERE r.workspaceid = ? AND r.deleted = 0 AND (s.id IS NULL OR t.id IS NULL)',
        [$workspace->id]
    );
    $expect('relations without an end', 0, (int) $dangling);
    foreach ($DB->get_records('vimipad_layout', ['workspaceid' => $workspace->id]) as $layout) {
        \mod_vimipad\local\service\layout_service::assert_valid($layout->layoutjson);
    }
    $expect('layouts of the map', 1, $DB->count_records('vimipad_layout', ['workspaceid' => $workspace->id]));
    $result = (new \mod_vimipad\check\data_integrity())->get_result();
    $expect('integrity check of the plugin', \core\check\result::OK, $result->get_status());
    exit($problems ? 1 : 0);
}

fwrite(STDERR, "Usage: collaboration.php seed [people] [groups] | verify <fixture> <summary>"
    . " | push on|off|deaf|restore | hint <workspaceid> <revision> | leave <username>\n");
exit(1);
