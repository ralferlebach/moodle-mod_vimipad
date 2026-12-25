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

// All scorers go through the same maps here, those added later as well. No annotation
// could name them.
// phpcs:disable moodle.PHPUnit.TestCaseCovers

use mod_vimipad\local\assess\matcher_factory;
use mod_vimipad\local\assess\prompt_scorer;
use mod_vimipad\local\assess\registry;
use mod_vimipad\local\assess\rouge;
use mod_vimipad\local\assess\scorer;
use mod_vimipad\local\assess\submission;
use mod_vimipad\local\assess\tuple_text;

/**
 * What every way of scoring has to keep to, whatever map it gets.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class scorer_contract_test extends \advanced_testcase {
    /**
     * Maps from empty to complete, and from sound to broken.
     *
     * @return submission[]
     */
    private static function maps(): array {
        $node = static fn(string $id, ?string $label, ?string $content = null): array =>
            ['stableid' => $id, 'label' => $label, 'content' => $content];
        $relation = static fn(string $from, string $to, ?string $label): array =>
            ['sourceid' => $from, 'targetid' => $to, 'label' => $label];
        $member = static fn(string $box, string $item, string $type = 'node'): array =>
            ['containerstableid' => $box, 'itemstableid' => $item, 'itemtype' => $type];
        $data = [
            'nothing' => [],
            'one concept' => ['nodes' => [$node('a', 'Water')]],
            'no words' => ['nodes' => [$node('a', ''), $node('b', null), $node('c', '+')], 'relations' => [
                $relation('a', 'b', ''), $relation('c', 'c', null), $relation('c', 'gone', 'x'),
            ], 'containers' => [['stableid' => 'k']]],
            'complete' => [
                'nodes' => [
                    $node('a', 'Water cycle', 'Water moves through the air and the ground.'), $node('b', 'Rain', 'Falling water.'),
                    $node('c', 'River', 'Flowing water in the ground.'), $node('d', 'Sea'),
                ],
                'relations' => [$relation('a', 'b', 'has part'), $relation('a', 'c', ''), $relation('c', 'd', 'flows into')],
                'containers' => [
                    ['stableid' => 'k', 'label' => 'On the ground'], ['stableid' => 'l', 'label' => ''], ['stableid' => 'm'],
                ],
                'memberships' => [
                    $member('k', 'c'), $member('k', 'd'), $member('l', 'b'), $member('gone', 'a'), $member('k', 'gone'),
                    $member('k', 'r', 'relation'), [],
                ],
            ],
            'similar' => [
                'nodes' => [
                    $node('a', 'water cycles', 'Water moves.'), $node('b', 'Snow', 'Falling ice.'), $node('c', 'rivers'),
                    $node('d', 'Sea', 'Salty.'), $node('e', 'Sea'),
                ],
                'relations' => [$relation('a', 'b', ''), $relation('a', 'c', 'has part'), $relation('d', 'c', 'gets from')],
                'containers' => [['stableid' => 'k', 'label' => 'Ground'], ['stableid' => 'l', 'label' => 'Sky']],
                'memberships' => [$member('k', 'c'), $member('l', 'b'), $member('l', 'a')],
            ],
            'a ring' => [
                'nodes' => [$node('a', 'Water cycle'), $node('b', 'Rain')],
                'relations' => [$relation('a', 'b', 'x'), $relation('b', 'a', 'y')],
            ],
            'something else' => [
                'nodes' => [$node('a', 'Fuse', 'A wire that melts.'), $node('b', 'Current')],
                'relations' => [$relation('a', 'b', 'limits')],
                'containers' => [['stableid' => 'k', 'label' => 'Box']], 'memberships' => [$member('k', 'a')],
            ],
        ];
        return array_map(static fn(array $map): submission => submission::from_snapshot_data($map), $data);
    }

    /**
     * The scorers that work without asking a service.
     *
     * @return array[]
     */
    public static function scorer_provider(): array {
        return array_map(
            static fn(scorer $scorer): array => [$scorer],
            array_filter(registry::all(), static fn(scorer $scorer): bool => !$scorer->uses_ai())
        );
    }

    /**
     * A score is between nothing and everything, the model solution itself gets the best
     * one there is, and no map breaks the calculation.
     *
     * @dataProvider scorer_provider
     * @param scorer $scorer The scorer.
     * @return void
     */
    public function test_any_map_against_any_other(scorer $scorer): void {
        $this->assertNotSame('', $scorer->get_name());
        foreach (array_keys(matcher_factory::menu()) as $mode) {
            $matcher = matcher_factory::create($mode);
            foreach (self::maps() as $wanted => $reference) {
                $best = $scorer->score($reference, [$reference], $matcher);
                foreach (self::maps() as $given => $submission) {
                    $result = $scorer->score($submission, [$reference], $matcher);
                    $case = $scorer->get_key() . " in mode $mode: $given for $wanted";
                    $this->assertGreaterThanOrEqual(0.0, $result->score, $case);
                    $this->assertLessThanOrEqual(1.0, $result->score, $case);
                    $this->assertSame($best->informational, $result->informational, $case);
                    if (!$result->informational) {
                        $this->assertLessThanOrEqual($best->score + 0.0001, $result->score, $case);
                    }
                    foreach ([$result->concepts, $result->propositions] as $breakdown) {
                        $this->assertSame([], array_diff(array_keys($breakdown), ['matched', 'missing', 'extra']), $case);
                    }
                    // The same question gets the same answer.
                    $this->assertEquals($result, $scorer->score($submission, [$reference], $matcher), $case);
                }
            }
            $alone = $scorer->score(self::maps()['complete'], [], $matcher);
            $this->assertTrue($alone->informational || $alone->score === 0.0, $scorer->get_key());
        }
    }

    /**
     * What is alike is alike both ways, itself entirely, and nothing not at all.
     *
     * @return void
     */
    public function test_matchers(): void {
        $labels = ['Water', 'water', ' Water ', 'Watre', 'water cycle', 'cycle of water', '+', '', 'Fuß', 'fuss', '水', '水の循環'];
        foreach (array_keys(matcher_factory::menu()) as $mode) {
            $matcher = matcher_factory::create($mode);
            foreach ($labels as $one) {
                foreach ($labels as $other) {
                    $weight = $matcher->weight($one, $other);
                    $this->assertEqualsWithDelta($weight, $matcher->weight($other, $one), 0.0001, "$mode: $one, $other");
                    $this->assertTrue($weight >= 0.0 && $weight <= 1.0, "$mode: $one, $other");
                }
                $this->assertSame(trim($one) === '' ? 0.0 : 1.0, $matcher->weight($one, $one), "$mode: $one");
            }
        }
    }

    /**
     * The text measures at their ends.
     *
     * @return void
     */
    public function test_rouge_at_its_ends(): void {
        [$short, $long] = [['a'], ['a', 'b', 'c']];
        foreach ([1, 2] as $size) {
            $this->assertSame(0.0, rouge::rouge_n([], $long, $size));
            $this->assertSame(0.0, rouge::rouge_n($long, [], $size));
            $this->assertSame(0.0, rouge::rouge_n(['x', 'y'], $long, $size));
            $this->assertSame(1.0, rouge::rouge_n($long, $long, $size));
        }
        $this->assertSame(0.0, rouge::rouge_n($short, $long, 2));
        $this->assertSame(0.0, rouge::rouge_n($long, $long, 0));
        $this->assertSame(0.5, rouge::rouge_n($short, $long, 1));
        foreach ([[[], $long], [$long, []], [['x'], $long]] as [$one, $other]) {
            $this->assertSame(0.0, rouge::rouge_l($one, $other));
        }
        $this->assertSame(1.0, rouge::rouge_l($long, $long));
    }

    /**
     * A map in words, and the question to the AI built from it, for any map.
     *
     * @return void
     */
    public function test_maps_in_words(): void {
        $maps = self::maps();
        $this->assertSame(get_string('tuple:empty', 'mod_vimipad'), tuple_text::render($maps['nothing']));
        $words = tuple_text::render($maps['complete']);
        foreach (['Water cycle, Rain, River, Sea', 'River flows into Sea.', get_string('tuple:relates', 'mod_vimipad')] as $part) {
            $this->assertStringContainsString($part, $words);
        }
        foreach (registry::all() as $scorer) {
            if ($scorer instanceof prompt_scorer) {
                foreach ($maps as $submission) {
                    $this->assertStringContainsString(
                        tuple_text::render($submission),
                        $scorer->build_prompt($submission, [$maps['complete']])
                    );
                    $this->assertNotSame('', $scorer->build_prompt($submission, []));
                }
            }
        }
    }
}
