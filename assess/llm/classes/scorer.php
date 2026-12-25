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

namespace vimipadassess_llm;

use mod_vimipad\local\assess\matcher;
use mod_vimipad\local\assess\prompt;
use mod_vimipad\local\assess\prompt_scorer;
use mod_vimipad\local\assess\result;
use mod_vimipad\local\assess\scorer as base_scorer;
use mod_vimipad\local\assess\submission;
use mod_vimipad\local\assess\tuple_text;
use mod_vimipad\local\policy\limits;

/**
 * Scores a submission with a language model via Moodle's AI subsystem.
 *
 * The map is rendered to text (tuple-to-text) and, with any reference solution,
 * placed in a prompt that asks the model for a 0–100 match score and a short
 * justification. Because it calls the AI subsystem it runs on demand, never
 * automatically, and its output is explicitly a suggestion for the teacher.
 * Prompt building and reply interpretation are kept deterministic and testable;
 * the model call itself is performed by the assess service.
 *
 * @package    vimipadassess_llm
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class scorer extends base_scorer implements prompt_scorer {
    /**
     * The subplugin key.
     *
     * @return string
     */
    public function get_key(): string {
        return 'llm';
    }

    /**
     * The localised display name.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('pluginname', 'vimipadassess_llm');
    }

    /**
     * Whether this scorer can handle the given diagram profile.
     *
     * @param string $profile The profile key.
     * @return bool
     */
    public function supports_profile(string $profile): bool {
        return true;
    }

    /**
     * A reference is helpful but not required; the model can judge on its own.
     *
     * @return bool
     */
    public function requires_reference(): bool {
        return false;
    }

    /**
     * This scorer calls the AI subsystem and therefore runs on demand.
     *
     * @return bool
     */
    public function uses_ai(): bool {
        return true;
    }

    /**
     * Not used directly: AI scorers run through the assess service on demand.
     *
     * @param submission $submission The submission.
     * @param submission[] $references The reference solution(s).
     * @param matcher $matcher The matcher (unused).
     * @return result An empty informational result.
     */
    public function score(submission $submission, array $references, matcher $matcher): result {
        return new result(0.0, [], self::emptybreakdown(), self::emptybreakdown(), [], true);
    }

    /**
     * Build the prompt sent to the language model.
     *
     * @param submission $submission The submission to assess.
     * @param submission[] $references The reference solution(s), may be empty.
     * @return string
     */
    public function build_prompt(submission $submission, array $references): string {
        $material = [];
        if (!empty($references)) {
            $material[get_string('prompt:reference', 'vimipadassess_llm')] = tuple_text::render(reset($references));
        }
        $material[get_string('prompt:studentmap', 'vimipadassess_llm')] = tuple_text::render($submission);
        return prompt::build([
            get_string('prompt:intro', 'vimipadassess_llm'),
            get_string('prompt:instruction', 'vimipadassess_llm'),
        ], $material, limits::MAX_AI_PROMPT);
    }

    /**
     * Interpret the model's reply into a result.
     *
     * The prompt asks for one line "SCORE: N" with a whole number from 0 to 100, and only
     * such a line gives a score. "SCORE: 80/100" and "SCORE: 80%" say the same. Anything
     * else means that there is no score: no such line, lines that differ, or one with
     * anything but such a number. It is not guessed at, not cut to size and not taken
     * for 0. The word counts wherever it stands, so a reply that quotes a score from the
     * map next to its own is ambiguous.
     *
     * @param string $airesponse The raw model reply.
     * @param submission $submission The submission that was assessed.
     * @param submission[] $references The reference solution(s).
     * @return result
     */
    public function interpret(string $airesponse, submission $submission, array $references): result {
        // Models like to print the line in bold.
        $line = '/\bSCORE\b[ \t*_\x60]*[:=]([^\n]*)/iu';
        preg_match_all($line, $airesponse, $matches);
        $values = array_values(array_unique(array_map(
            static fn(string $value): string => preg_replace('~\s*(/\s*100|%)$~', '', trim($value, " \t\r.*_\x60")),
            $matches[1]
        )));
        if ($values === []) {
            $reason = 'missing';
        } else if (count($values) > 1) {
            $reason = 'ambiguous';
        } else if (!preg_match('/^\d{1,3}$/', $values[0]) || (int) $values[0] > 100) {
            $reason = 'invalid';
        } else {
            $score = (int) $values[0] / 100.0;
            $rationale = trim(preg_replace($line, '', $airesponse), " \t\r\n*_\x60#");
            return new result(
                $score,
                ['ai' => $score],
                self::emptybreakdown(),
                self::emptybreakdown(),
                ['rationale' => $rationale === '' ? trim($airesponse) : $rationale]
            );
        }
        return result::without_score(
            get_string('ai:noscore' . $reason, 'mod_vimipad'),
            ['rationale' => trim($airesponse)]
        );
    }

    /**
     * An empty matched/missing/extra breakdown.
     *
     * @return array
     */
    private static function emptybreakdown(): array {
        return ['matched' => [], 'missing' => [], 'extra' => []];
    }
}
