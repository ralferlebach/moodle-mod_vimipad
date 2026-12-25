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

use mod_vimipad\api\score;
use mod_vimipad\api\value;
use mod_vimipad\local\assess\matcher_factory;
use mod_vimipad\local\service\export_service;
use mod_vimipad\local\service\import_service;
use mod_vimipad\local\service\snapshot_service;

/**
 * What must hold for every map, tried on many generated ones.
 *
 * The maps come from a fixed seed, so a failure can be repeated; the message names the
 * number of the map. Labels are drawn from several scripts, because the comparison of
 * labels has to work in every language the plugin is used in.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @group      property
 * @covers     \mod_vimipad\api\score
 * @covers     \mod_vimipad\api\value
 * @covers     \mod_vimipad\local\assess\submission
 * @covers     \mod_vimipad\local\assess\exact_matcher
 * @covers     \mod_vimipad\local\assess\levenshtein_matcher
 * @covers     \mod_vimipad\local\assess\token_matcher
 * @covers     \mod_vimipad\local\assess\rouge
 * @covers     \vimipadassess_reference\scorer
 * @covers     \vimipadassess_sms\scorer
 * @covers     \vimipadassess_text\scorer
 * @covers     \vimipadassess_tree\scorer
 * @covers     \mod_vimipad\local\service\export_service
 * @covers     \mod_vimipad\local\service\import_service
 */
final class property_test extends \advanced_testcase {
    /** @var string[] Letters of the scripts, all in lower case. */
    private const SCRIPTS = [
        'latin' => 'abcdefghijklmnopqrstuvwxyzäöüßéñçåø',
        'cyrillic' => 'абвгдежзийклмнопрстуфхцчшщьюяєіїґ',
        'greek' => 'αβγδεζηθικλμνξοπρστυφχψω',
        'arabic' => 'ابتثجحخدذرزسشصضطظعغفقكلمنهوي',
        'chinese' => '水火木金土日月山川田人口目手足心力刀弓車',
        'japanese' => 'あいうえおかがきぎくぐけげこごさざしじ',
        'korean' => '가나다라마바사아자차카타파하거너더러머버',
    ];

    /** @var int How many maps to try. */
    private const TRIALS = 84;

    protected function setUp(): void {
        parent::setUp();
        mt_srand(20261223);
    }

    /**
     * The script for a trial: every script gets its turn.
     *
     * @param int $trial The number of the trial.
     * @return string
     */
    private function script(int $trial): string {
        return array_keys(self::SCRIPTS)[$trial % count(self::SCRIPTS)];
    }

    /**
     * A word.
     *
     * @param string $script The script.
     * @param int $length The number of letters.
     * @return string
     */
    private function word(string $script, int $length): string {
        $letters = mb_str_split(self::SCRIPTS[$script], 1, 'UTF-8');
        $word = '';
        while ($length-- > 0) {
            $word .= $letters[mt_rand(0, count($letters) - 1)];
        }
        return $word;
    }

    /**
     * A map with distinct labels. Everything optional is sometimes missing.
     *
     * @param string $script The script of its labels.
     * @return array The map as decoded JSON.
     */
    private function map(string $script): array {
        $map = ['profile' => 'conceptmap', 'nodes' => [], 'relations' => [], 'containers' => [], 'memberships' => []];
        $count = mt_rand(1, 7);
        $labels = [];
        while (count($labels) < $count) {
            $label = $this->word($script, mt_rand(3, 9));
            $labels[$label] = mt_rand(0, 3) === 0 ? $label . ' ' . $this->word($script, 4) : $label;
        }
        foreach (array_values($labels) as $i => $label) {
            $text = $this->word($script, 5) . str_repeat(' ' . $this->word($script, 6), mt_rand(0, 4));
            $map['nodes'][] = [
                'stableid' => 'node_' . str_pad((string) $i, 12, '0', STR_PAD_LEFT), 'type' => 'concept', 'label' => $label,
                'content' => mt_rand(0, 2) === 0 ? $text : '',
            ];
        }
        for ($i = mt_rand(0, $count > 1 ? 6 : 0); $i > 0; $i--) {
            $source = mt_rand(0, $count - 1);
            $target = ($source + mt_rand(1, $count - 1)) % $count;
            $map['relations'][] = [
                'stableid' => 'rel_' . str_pad((string) $i, 12, '0', STR_PAD_LEFT), 'type' => 'link', 'direction' => 1,
                'sourceid' => $map['nodes'][$source]['stableid'], 'targetid' => $map['nodes'][$target]['stableid'],
                'label' => mt_rand(0, 1) ? $this->word($script, 5) : '',
            ];
        }
        for ($i = mt_rand(0, 2); $i > 0; $i--) {
            $id = 'cont_' . str_pad((string) $i, 12, '0', STR_PAD_LEFT);
            $map['containers'][] = [
                'stableid' => $id, 'type' => 'group', 'label' => $this->word($script, 4),
                'geometryjson' => '{"x":0,"y":0,"w":400,"h":300}',
            ];
            foreach ($map['nodes'] as $node) {
                if (mt_rand(0, 1)) {
                    $map['memberships'][] = [
                        'containerstableid' => $id, 'itemtype' => 'node', 'itemstableid' => $node['stableid'],
                    ];
                }
            }
        }
        return $map;
    }

    /**
     * Whether a scorer has something to compare in a reference.
     *
     * @param string $key The scorer.
     * @param array $map The reference.
     * @return bool
     */
    private function comparable(string $key, array $map): bool {
        return match ($key) {
            'reference' => true,
            'tree' => $map['relations'] !== [],
            'sms' => $map['memberships'] !== [],
            'text' => array_filter(array_column($map['nodes'], 'content')) !== [],
        };
    }

    /**
     * The same map scores in full, in any order, however labels are matched, and every
     * other pair of maps scores between nothing and everything.
     */
    public function test_scores(): void {
        $modes = [score::MATCH_EXACT, score::MATCH_FUZZY, score::MATCH_TOKEN];
        $scorers = score::reference_scorers();
        $this->assertEqualsCanonicalizing(['reference', 'sms', 'text', 'tree'], $scorers);
        $tried = array_fill_keys($scorers, 0);
        $previous = $this->map('latin');
        for ($trial = 0; $trial < self::TRIALS; $trial++) {
            $map = $this->map($this->script($trial));
            $shuffled = $map;
            foreach (['nodes', 'relations', 'containers', 'memberships'] as $part) {
                shuffle($shuffled[$part]);
            }
            // Three ways of matching and seven scripts: every pair of them comes up.
            $mode = $modes[$trial % 3];
            foreach ($scorers as $key) {
                $what = "map $trial, scorer $key, matching $mode: " . json_encode($map, JSON_UNESCAPED_UNICODE);
                if ($this->comparable($key, $map)) {
                    $same = score::fraction(json_encode($shuffled), json_encode($map), $key, $mode);
                    $this->assertEqualsWithDelta(1.0, $same, 0.0001, $what);
                    $tried[$key]++;
                }
                $other = score::fraction(json_encode($previous), json_encode($map), $key, $mode);
                $this->assertTrue($other >= 0.0 && $other <= 1.0, $what);
            }
            $previous = $map;
        }
        $this->assertGreaterThan(30, min($tried));
    }

    /**
     * Different words of the same length are no match, in any script.
     */
    public function test_other_words_do_not_match(): void {
        $exact = matcher_factory::create(matcher_factory::MODE_EXACT);
        $token = matcher_factory::create(matcher_factory::MODE_TOKEN);
        $fuzzy = matcher_factory::create(matcher_factory::MODE_LEVENSHTEIN);
        foreach (self::SCRIPTS as $script => $letters) {
            // Two halves of the alphabet, so that the words share no letter.
            $letters = mb_str_split($script === 'latin' ? substr($letters, 0, 26) : $letters, 1, 'UTF-8');
            $half = intdiv(count($letters), 2);
            for ($trial = 0; $trial < 20; $trial++) {
                [$a, $b] = ['', ''];
                for ($i = mt_rand(1, 9); $i > 0; $i--) {
                    $a .= $letters[mt_rand(0, $half - 1)];
                    $b .= $letters[mt_rand($half, 2 * $half - 1)];
                }
                foreach ([$exact, $token, $fuzzy] as $matcher) {
                    $this->assertSame(0.0, $matcher->weight($a, $b), "$script: $a, $b");
                    $this->assertSame(1.0, $matcher->weight($a, " $a "), "$script: $a");
                }
                $map = fn(string $label): string => json_encode([
                    'nodes' => [['stableid' => 'n1', 'label' => $label]], 'relations' => [],
                ]);
                $this->assertSame(0.0, score::fraction($map($a), $map($b)), "$script: $a, $b");
            }
        }
    }

    /**
     * Leaving something out of a perfect answer costs something.
     */
    public function test_leaving_out_costs(): void {
        for ($trial = 0; $trial < self::TRIALS; $trial++) {
            $map = $this->map($this->script($trial));
            $less = $map;
            $gone = array_pop($less['nodes'])['stableid'];
            $less['relations'] = array_filter(
                $less['relations'],
                fn(array $relation): bool => !in_array($gone, [$relation['sourceid'], $relation['targetid']], true)
            );
            $this->assertLessThan(1.0, score::fraction(json_encode($less), json_encode($map)), "map $trial");
        }
    }

    /**
     * Normalising a map is final: doing it again changes nothing.
     */
    public function test_normalising_is_final(): void {
        for ($trial = 0; $trial < self::TRIALS; $trial++) {
            $once = value::normalise(json_encode($this->map($this->script($trial))));
            $this->assertSame($once, value::normalise($once), "map $trial");
        }
    }

    /**
     * An exported map comes back from the import as it was, as JSON and as XML.
     */
    public function test_export_and_import(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $instance = $this->getDataGenerator()->create_module('vimipad', [
            'course' => $this->getDataGenerator()->create_course()->id,
        ]);
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_vimipad');
        $importer = new import_service();
        $exporter = new export_service();
        // What the map says, without the ids, which an import gives anew.
        $essence = function (int $workspaceid) use ($DB): array {
            $workspace = $DB->get_record('vimipad_workspace', ['id' => $workspaceid]);
            $map = (new snapshot_service())->build_normalized($workspace, 'conceptmap');
            $labels = array_column($map['nodes'], 'label', 'stableid') + array_column($map['containers'], 'label', 'stableid');
            $all = [];
            foreach ($map['nodes'] as $node) {
                $all[] = ['node', $node['label'], $node['content'], $node['type']];
            }
            foreach ($map['relations'] as $relation) {
                $all[] = ['relation', $labels[$relation['sourceid']], $relation['label'], $labels[$relation['targetid']]];
            }
            foreach ($map['containers'] as $container) {
                $all[] = ['container', $container['label'], $container['geometryjson']];
            }
            foreach ($map['memberships'] as $member) {
                $all[] = ['member', $labels[$member['containerstableid']], $labels[$member['itemstableid']]];
            }
            sort($all);
            return $all;
        };
        // The order in which the elements were made is part of the map.
        $order = fn(int $workspaceid, string $kind): array => array_column((new snapshot_service())->build_normalized(
            $DB->get_record('vimipad_workspace', ['id' => $workspaceid]),
            'conceptmap'
        )[$kind], 'label');
        for ($trial = 0; $trial < 14; $trial++) {
            $map = $this->map($this->script($trial));
            $first = $generator->create_workspace($instance, 2);
            $second = $generator->create_workspace($instance, 2);
            $document = json_encode(['generator' => 'mod_vimipad', 'formatversion' => 1, 'data' => $map]);
            $importer->import_json($document, $first, 2);
            $first = $DB->get_record('vimipad_workspace', ['id' => $first->id]);
            if ($trial % 2) {
                $importer->import_xml($exporter->export_xml($instance, $first, 'conceptmap'), $second, 2);
            } else {
                $importer->import_json($exporter->export_json($instance, $first, 'conceptmap'), $second, 2);
            }
            $this->assertCount(count($map['nodes']), array_filter($essence((int) $first->id), fn($row) => $row[0] === 'node'));
            $this->assertSame($essence((int) $first->id), $essence((int) $second->id), "map $trial");
            foreach (['nodes', 'relations', 'containers'] as $kind) {
                $this->assertSame($order((int) $first->id, $kind), $order((int) $second->id, $kind), "$kind of map $trial");
            }
        }
    }
}
