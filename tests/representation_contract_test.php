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

use mod_vimipad\external\get_workspace;
use mod_vimipad\local\form\registry;
use mod_vimipad\local\lock\element_lock;
use mod_vimipad\local\service\layout_history;
use mod_vimipad\local\style\node_style;

/**
 * The list of what can be seen of a map is complete.
 *
 * Whoever adds a field to a contract has to say here how it shows, or why it does not. The maps
 * and the comparison itself are in tests/fixtures/representation and js/tests.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @coversNothing
 */
final class representation_contract_test extends \advanced_testcase {
    /**
     * Read a file of the reference maps.
     *
     * @param string $name Its name.
     * @return array
     */
    private static function fixture(string $name): array {
        return json_decode(file_get_contents(__DIR__ . "/fixtures/representation/$name.json"), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Every field of the contracts is on the list, and nothing else.
     */
    public function test_every_field_is_listed(): void {
        $list = self::fixture('features');
        $keys = static fn(string $structure): array => array_keys(get_workspace::{$structure . '_structure'}()->keys);
        foreach (['node', 'relation', 'container'] as $element) {
            $this->assertEqualsCanonicalizing($keys($element), array_keys($list[$element]), $element);
        }
        $this->assertEqualsCanonicalizing(layout_history::PARTS, array_keys($list['layout']));
        $form = get_workspace::execute_returns()->keys['formconfig']->keys;
        $names = array_diff(array_keys($form), ['layout']);
        foreach (array_keys($form['layout']->keys) as $name) {
            $names[] = "layout.$name";
        }
        $this->assertEqualsCanonicalizing($names, array_keys($list['form']));
        foreach ($list as $part => $fields) {
            foreach ($part === 'comment' ? [] : $fields as $field => $entry) {
                $this->assertTrue(!empty($entry['facts']) || !empty($entry['why']), "$part.$field");
            }
        }
    }

    /**
     * Every key of a style that the plugin reads is on the list.
     */
    public function test_every_style_is_listed(): void {
        $known = [];
        foreach ([node_style::class, element_lock::class] as $class) {
            $source = file_get_contents((new \ReflectionClass($class))->getFileName());
            preg_match_all('/array_key_exists\(\'(\w+)\', \$(decoded|text)\)/', $source, $found, PREG_SET_ORDER);
            foreach ($found as [, $key, $where]) {
                $known[] = $where === 'text' ? "text.$key" : $key;
            }
        }
        // The three flags of a text are checked in a loop, the locks have a class of their own.
        $known = array_merge(array_diff($known, ['text']), ['text.bold', 'text.italic', 'text.underline', 'locked', 'locks']);
        $this->assertGreaterThan(8, count($known));
        $this->assertEqualsCanonicalizing(array_unique($known), array_keys(self::fixture('features')['style']));
    }

    /**
     * The reference maps are drawn with the contracts of the forms as they are.
     */
    public function test_forms_are_the_installed_ones(): void {
        $this->resetAfterTest();
        $forms = self::fixture('forms');
        $bundled = [];
        foreach (registry::known_profiles() as $profile) {
            $bundled[$profile] = json_decode(json_encode(registry::for_profile($profile)->to_array()), true);
        }
        ksort($bundled);
        ksort($forms);
        $this->assertEquals($bundled, $forms, 'Write tests/fixtures/representation/forms.json again.');
        $maps = array_count_values(array_column(self::fixture('maps'), 'profile'));
        $this->assertSame([], array_diff(array_keys($forms), array_keys($maps)), 'Every form has a reference map.');
        foreach ($forms as $profile => $form) {
            $shapes = [];
            foreach (self::fixture('maps') as $map) {
                foreach ($map['profile'] === $profile ? $map['expect']['nodes'] : [] as $node) {
                    $shapes[$node['shape']] = true;
                }
            }
            $this->assertSame([], array_diff($form['allowedshapes'], array_keys($shapes)), $profile);
        }
    }

    /**
     * A reference map comes out of the database as it went in, through an import, a submission, the editor, files in both
     * formats, a backup and its restore.
     */
    public function test_storage_keeps_everything(): void {
        global $DB;

        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        foreach (self::fixture('maps') as $map) {
            $instance = $gen->create_module('vimipad', ['course' => $course->id, 'defaultprofile' => $map['profile']]);
            $user = $gen->create_and_enrol($course, 'student');
            $this->setUser($user);
            $context = \context_module::instance($instance->cmid);
            $workspace = (new local\service\workspace_service())->get_or_create_for_user($instance, $context, (int) $user->id);
            external\import_map::execute($instance->cmid, (int) $workspace->id, json_encode([
                'generator' => 'mod_vimipad', 'formatversion' => 1, 'profile' => $map['profile'], 'data' => $map['stored'],
            ]), 'replace');
            $facts = function (array $state, string $layoutjson) use ($map): array {
                // An import gives new ids. The names are told by the order of the elements.
                $names = [];
                foreach (['nodes', 'relations', 'containers'] as $part) {
                    $this->assertCount(count($map['stored'][$part]), $state[$part], $map['id']);
                    foreach (array_values($state[$part]) as $i => $element) {
                        $names[((array) $element)['stableid']] = $map['stored'][$part][$i]['stableid'];
                    }
                }
                $out = json_decode(strtr(json_encode([
                    'nodes' => array_values($state['nodes']), 'relations' => array_values($state['relations']),
                    'containers' => array_values($state['containers']), 'layout' => layout_history::decode($layoutjson),
                ]), $names), true);
                foreach (['nodes', 'relations', 'containers'] as $part) {
                    foreach ($out[$part] as $i => $element) {
                        $out[$part][$i] = array_intersect_key($element, $map['stored'][$part][$i]);
                        unset($out[$part][$i]['contentformat']);
                        foreach (['metadatajson', 'geometryjson'] as $json) {
                            if (isset($map['stored'][$part][$i][$json])) {
                                $out[$part][$i][$json] = json_decode((string) $element[$json], true);
                            }
                        }
                    }
                }
                array_walk($out['layout'], static fn(array &$part) => ksort($part));
                return $out;
            };
            $expected = $facts($map['stored'], json_encode($map['stored']['layout']));
            $state = \core_external\external_api::clean_returnvalue(
                get_workspace::execute_returns(),
                get_workspace::execute($instance->cmid)
            );
            $this->assertEquals($expected, $facts($state, $state['layoutjson']), $map['id']);
            $snapshot = (new local\service\snapshot_service())->create_submission(
                $instance,
                $workspace,
                $context,
                (int) $user->id
            )['snapshot'];
            $stored = json_decode($DB->get_field('vimipad_snapshot', 'snapshotjson', ['id' => $snapshot->id]), true);
            $this->assertSame($map['profile'], $stored['profile']);
            $this->assertEquals($expected, $facts($stored, json_encode($stored['layout'])), $map['id']);
            foreach (['json', 'xml'] as $format) {
                $file = (new local\service\export_service())->file($instance, $workspace, $format);
                $other = $gen->create_module('vimipad', ['course' => $course->id, 'defaultprofile' => $map['profile']]);
                $copy = (new local\service\workspace_service())
                    ->get_or_create_for_user($other, \context_module::instance($other->cmid), (int) $user->id);
                external\import_map::execute($other->cmid, (int) $copy->id, $file['content'], 'replace');
                $state = get_workspace::execute($other->cmid);
                $this->assertEquals($expected, $facts($state, $state['layoutjson']), "$map[id] as $format");
            }
            $restored[$instance->name] = [$map['id'], $facts, $expected];
            // The film of it ends with the same picture.
            $film = external\get_history::execute($instance->cmid, (int) $workspace->id, 'start', "s$snapshot->id");
            $this->assertFalse($film['begin']['contentgap'], $map['id']);
        }

        $this->setAdminUser();
        $copyid = $this->copy_course($course);
        foreach ($restored as $name => [$id, $facts, $expected]) {
            $instance = $DB->get_record('vimipad', ['course' => $copyid, 'name' => $name], '*', MUST_EXIST);
            $workspace = $DB->get_record('vimipad_workspace', ['vimipadid' => $instance->id], '*', MUST_EXIST);
            $state = (new local\service\snapshot_service())->build_normalized($workspace, $instance->defaultprofile);
            $this->assertEquals($expected, $facts($state, json_encode($state['layout'])), "$id restored");
            $stored = json_decode($DB->get_field('vimipad_snapshot', 'snapshotjson', ['workspaceid' => $workspace->id]), true);
            $this->assertEquals($expected, $facts($stored, json_encode($stored['layout'])), "$id restored, submission");
        }
    }

    /**
     * Back a course up with everything in it and restore it as another one.
     *
     * @param \stdClass $course The course.
     * @return int The id of the copy.
     */
    private function copy_course(\stdClass $course): int {
        global $CFG, $USER;
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
        $CFG->backup_file_logger_level = \backup::LOG_NONE;
        $backup = new \backup_controller(
            \backup::TYPE_1COURSE,
            $course->id,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            \backup::MODE_IMPORT,
            $USER->id
        );
        $backup->get_plan()->get_setting('users')->set_status(\backup_setting::NOT_LOCKED);
        $backup->get_plan()->get_setting('users')->set_value(true);
        $backup->execute_plan();
        $copyid = \restore_dbops::create_new_course($course->fullname, "{$course->shortname}_copy", $course->category);
        $restore = new \restore_controller(
            $backup->get_backupid(),
            $copyid,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            $USER->id,
            \backup::TARGET_NEW_COURSE
        );
        $backup->destroy();
        $restore->get_plan()->get_setting('users')->set_status(\backup_setting::NOT_LOCKED);
        $restore->get_plan()->get_setting('users')->set_value(true);
        $this->assertTrue($restore->execute_precheck());
        $restore->execute_plan();
        $restore->destroy();
        return $copyid;
    }
}
