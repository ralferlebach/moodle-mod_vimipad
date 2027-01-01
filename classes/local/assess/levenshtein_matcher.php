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

namespace mod_vimipad\local\assess;

/**
 * Fuzzy matcher based on normalised edit distance.
 *
 * Tolerates typos and minor spelling variation: the weight is the Levenshtein
 * similarity (1 - distance / longer length) of the normalised labels, so close
 * spellings score high and unrelated labels score near zero. Below a small floor
 * the weight is clamped to zero to avoid crediting coincidental overlap.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class levenshtein_matcher implements matcher {
    /** @var float Similarities below this floor count as no match. */
    private const FLOOR = 0.5;

    /** @var string[] Labels in the form in which they are compared, by the label. */
    private array $normalised = [];

    /**
     * The normalised edit-distance similarity between two labels.
     *
     * @param string $a The first label.
     * @param string $b The second label.
     * @return float
     */
    public function weight(string $a, string $b): float {
        $na = $this->normalised[$a] ??= exact_matcher::normalise($a);
        $nb = $this->normalised[$b] ??= exact_matcher::normalise($b);
        if ($na === '' || $nb === '') {
            return 0.0;
        }
        if ($na === $nb) {
            return 1.0;
        }
        $longest = max(\core_text::strlen($na), \core_text::strlen($nb));
        $distance = self::distance($na, $nb);
        // Longer texts are no labels to be compared letter by letter.
        if ($longest > 255 || $distance === null) {
            return 0.0;
        }
        $similarity = 1.0 - ($distance / $longest);
        return $similarity >= self::FLOOR ? $similarity : 0.0;
    }

    /**
     * The edit distance in characters.
     *
     * PHP's levenshtein() counts bytes. Two different Cyrillic letters share their
     * first byte and would pass for half the same, so every character is given a byte
     * of its own first.
     *
     * @param string $a The first normalised label.
     * @param string $b The second normalised label.
     * @return int|null The distance, or null if the labels have more than 256 different characters.
     */
    private static function distance(string $a, string $b): ?int {
        $codes = [];
        $bytes = [];
        foreach ([$a, $b] as $index => $label) {
            $bytes[$index] = '';
            foreach (mb_str_split($label, 1, 'UTF-8') as $character) {
                $codes[$character] ??= count($codes);
                if ($codes[$character] > 255) {
                    return null;
                }
                $bytes[$index] .= chr($codes[$character]);
            }
        }
        return levenshtein($bytes[0], $bytes[1]);
    }
}
