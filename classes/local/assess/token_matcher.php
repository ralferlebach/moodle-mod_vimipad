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
 * Word-overlap matcher for multi-word labels.
 *
 * Compares labels as sets of words (Jaccard similarity), so word order and
 * filler words matter less: "cell membrane" and "membrane of the cell" score
 * highly. Suited to activities where phrasing varies but the key terms recur.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class token_matcher implements matcher {
    /** @var array[] For each label its normalised form and its distinct words as keys. Taking a label apart is what costs time. */
    private array $labels = [];

    /**
     * The Jaccard word-overlap of two labels.
     *
     * @param string $a The first label.
     * @param string $b The second label.
     * @return float
     */
    public function weight(string $a, string $b): float {
        [$na, $ta] = $this->labels[$a] ??= self::parts($a);
        [$nb, $tb] = $this->labels[$b] ??= self::parts($b);
        if ($na !== '' && $na === $nb) {
            // Also labels without a word in them, such as "+".
            return 1.0;
        }
        $common = count(array_intersect_key($ta, $tb));
        return $common === 0 ? 0.0 : $common / (count($ta) + count($tb) - $common);
    }

    /**
     * What is compared of a label.
     *
     * @param string $value The raw label.
     * @return array The normalised label, and its distinct words as keys.
     */
    private static function parts(string $value): array {
        $normalised = exact_matcher::normalise($value);
        $words = preg_split('/[^\p{L}\p{M}\p{N}]+/u', $normalised, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        return [$normalised, array_fill_keys($words, true)];
    }
}
