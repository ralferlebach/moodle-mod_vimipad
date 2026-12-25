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

use mod_vimipad\local\assess\exact_matcher;
use mod_vimipad\local\assess\levenshtein_matcher;
use mod_vimipad\local\assess\matcher_factory;
use mod_vimipad\local\assess\token_matcher;

/**
 * Tests for the label matchers and their factory.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_vimipad\local\assess\matcher_factory
 * @covers     \mod_vimipad\local\assess\exact_matcher
 * @covers     \mod_vimipad\local\assess\levenshtein_matcher
 * @covers     \mod_vimipad\local\assess\token_matcher
 */
final class matcher_test extends \advanced_testcase {
    /**
     * Exact matching is case- and accent-insensitive but otherwise strict.
     *
     * @return void
     */
    public function test_exact(): void {
        $matcher = new exact_matcher();
        $this->assertEqualsWithDelta(1.0, $matcher->weight('Photosynthese', ' photosynthese '), 0.0001);
        $this->assertSame(0.0, $matcher->weight('Plant', 'Plnt'));
    }

    /**
     * Fuzzy matching credits typos but not unrelated words.
     *
     * @return void
     */
    public function test_levenshtein(): void {
        $matcher = new levenshtein_matcher();
        $this->assertEqualsWithDelta(1.0, $matcher->weight('Plant', 'plant'), 0.0001);
        $this->assertGreaterThan(0.7, $matcher->weight('Photosynthesis', 'Photosynthese'));
        $this->assertSame(0.0, $matcher->weight('Plant', 'Aeroplane hangar'));
    }

    /**
     * Word-overlap matching ignores order and filler words.
     *
     * @return void
     */
    public function test_token(): void {
        $matcher = new token_matcher();
        $this->assertEqualsWithDelta(1.0, $matcher->weight('cell membrane', 'membrane cell'), 0.0001);
        $this->assertGreaterThan(0.6, $matcher->weight('cell membrane', 'membrane of cell'));
        $this->assertEqualsWithDelta(0.5, $matcher->weight('cell membrane', 'the membrane of the cell'), 0.0001);
        $this->assertSame(0.0, $matcher->weight('nucleus', 'ribosome'));
    }

    /**
     * Pairs of labels in several scripts, and how alike they are letter by letter.
     *
     * @return array[]
     */
    public static function script_provider(): array {
        return [
            'accent' => ['Bäume', 'baume', 1.0, 1.0],
            'two spellings of one letter' => ["Caf\u{e9}", "cafe\u{301}", 1.0, 1.0],
            'sharp s' => ['Straße', 'STRASSE', 1.0, 1.0],
            'subscript' => ['H₂O', 'H2O', 1.0, 1.0],
            'Cyrillic, other word' => ['Вода', 'Ліси', 0.0, 0.0],
            'Cyrillic, capital' => ['Вода', 'вода', 1.0, 1.0],
            'Cyrillic, one letter wrong' => ['Клітина', 'Клітена', 0.0, 6 / 7],
            'Cyrillic, one quite different letter wrong' => ['корова', 'копова', 0.0, 5 / 6],
            'Greek, other word' => ['νερό', 'φωτς', 0.0, 0.0],
            'Arabic, other word' => ['ماء', 'نور', 0.0, 0.0],
            'Chinese, other word' => ['水', '火', 0.0, 0.0],
            'Japanese, voiced sound' => ['かき', 'がき', 0.0, 0.5],
            'Korean' => ['세포막', '세포막', 1.0, 1.0],
            'signs only' => ['+', '+', 1.0, 1.0],
        ];
    }

    /**
     * Labels are compared by their letters in every script.
     *
     * @dataProvider script_provider
     * @param string $a One label.
     * @param string $b The other.
     * @param float $exact The weight for exact and for word matching.
     * @param float $fuzzy The weight for fuzzy matching.
     */
    public function test_scripts(string $a, string $b, float $exact, float $fuzzy): void {
        $this->assertSame($exact, (new exact_matcher())->weight($a, $b));
        $this->assertSame($exact, (new token_matcher())->weight($a, $b));
        $this->assertEqualsWithDelta($fuzzy, (new levenshtein_matcher())->weight($a, $b), 0.0001);
    }

    /**
     * Words are found in every script, in any order and next to others.
     */
    public function test_words_in_every_script(): void {
        $matcher = new token_matcher();
        $this->assertSame(1.0, $matcher->weight('клітинна мембрана', 'Мембрана, клітинна'));
        $this->assertSame(0.5, $matcher->weight('клітинна мембрана', 'мембрана'));
        $this->assertEqualsWithDelta(1 / 3, $matcher->weight('غشاء الخلية', 'نواة الخلية'), 0.0001);
        $this->assertSame(0.0, $matcher->weight('細胞 膜', '核 水'));
    }

    /**
     * Labels too long or too varied to be compared letter by letter are no match.
     */
    public function test_fuzzy_limits(): void {
        $fuzzy = new levenshtein_matcher();
        $long = str_repeat('a', 256);
        $this->assertSame(0.0, $fuzzy->weight($long, $long . 'b'));
        $this->assertSame(1.0, $fuzzy->weight($long, $long));
        $varied = implode('', array_map(static fn(int $i): string => mb_chr(0x4E00 + $i, 'UTF-8'), range(0, 254)));
        $this->assertGreaterThan(0.9, $fuzzy->weight($varied, mb_substr($varied, 1)));
        $this->assertSame(0.0, $fuzzy->weight($varied, mb_substr($varied, 2) . '永遠'));
    }

    /**
     * The factory maps modes to the right matcher and defaults to exact.
     *
     * @return void
     */
    public function test_factory(): void {
        $this->assertInstanceOf(exact_matcher::class, matcher_factory::create(matcher_factory::MODE_EXACT));
        $this->assertInstanceOf(levenshtein_matcher::class, matcher_factory::create(matcher_factory::MODE_LEVENSHTEIN));
        $this->assertInstanceOf(token_matcher::class, matcher_factory::create(matcher_factory::MODE_TOKEN));
        $this->assertInstanceOf(exact_matcher::class, matcher_factory::create(99));
    }
}
