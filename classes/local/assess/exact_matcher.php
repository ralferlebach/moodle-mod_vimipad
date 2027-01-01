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
 * Normalised exact matcher: case-, space- and diacritic-insensitive equality.
 *
 * The default matcher. Returns 1.0 when the normalised labels are identical and
 * 0.0 otherwise, so scorers built on it behave as a strict concept/proposition
 * overlap until a fuzzier matcher is supplied.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class exact_matcher implements matcher {
    /** @var string[] Labels in the form in which they are compared, by the label. A map is compared label by label. */
    private array $normalised = [];

    /**
     * 1.0 if the normalised labels are equal, else 0.0.
     *
     * @param string $a The first label.
     * @param string $b The second label.
     * @return float
     */
    public function weight(string $a, string $b): float {
        $na = $this->normalised[$a] ??= self::normalise($a);
        $nb = $this->normalised[$b] ??= self::normalise($b);
        if ($na === '' || $nb === '') {
            return 0.0;
        }
        return $na === $nb ? 1.0 : 0.0;
    }

    /**
     * Lower-case, collapse whitespace and strip diacritics for comparison.
     *
     * Letters without a counterpart in ASCII stay as they are. Replacing them, as
     * iconv() does with a question mark, would make any two words of the same length
     * equal in Cyrillic, Greek, Arabic, Chinese, Japanese or Korean.
     *
     * @param string $value The raw label.
     * @return string
     */
    public static function normalise(string $value): string {
        static $plain = [];

        $value = \core_text::strtolower(trim($value));
        // One spelling for letters that can be written in one or two code points.
        $value = \Normalizer::normalize($value, \Normalizer::FORM_KC) ?: $value;
        $value = preg_replace_callback('/[^\x00-\x7F]/u', static function (array $match) use (&$plain): string {
            $character = $match[0];
            if (!isset($plain[$character])) {
                $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT', $character);
                $plain[$character] = $ascii === false || $ascii === '' || str_contains($ascii, '?') ? $character : $ascii;
            }
            return $plain[$character];
        }, $value) ?? $value;
        return trim(preg_replace('/\s+/u', ' ', $value) ?? $value);
    }
}
