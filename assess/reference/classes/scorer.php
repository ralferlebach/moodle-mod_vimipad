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

namespace vimipadassess_reference;

use mod_vimipad\local\assess\matcher;
use mod_vimipad\local\assess\result;
use mod_vimipad\local\assess\scorer as base_scorer;
use mod_vimipad\local\assess\submission;

/**
 * Scores a submission by comparing its concepts and propositions to a reference.
 *
 * Concepts and propositions (source–relation–target triples) are matched against
 * the reference solution through the supplied matcher, yielding precision/recall
 * F1 per dimension. Proposition endpoints must match in the same direction; the
 * relation label contributes but weighs less than the endpoints. The overall
 * score favours propositions, the didactically richer signal; a reference without
 * any is compared by its concepts only. Everything is a
 * suggestion with a full matched/missing/extra breakdown.
 *
 * @package    vimipadassess_reference
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class scorer extends base_scorer {
    /** @var float Best-weight threshold above which an item counts as matched (for the breakdown). */
    private const MATCH_THRESHOLD = 0.5;

    /** @var float Weight of the concept dimension in the overall score. */
    private const WEIGHT_CONCEPTS = 0.4;

    /** @var float Weight of the proposition dimension in the overall score. */
    private const WEIGHT_PROPOSITIONS = 0.6;

    /**
     * The subplugin key.
     *
     * @return string
     */
    public function get_key(): string {
        return 'reference';
    }

    /**
     * The localised display name.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('pluginname', 'vimipadassess_reference');
    }

    /**
     * Whether this scorer can handle the given diagram profile.
     *
     * @param string $profile The profile key.
     * @return bool
     */
    public function supports_profile(string $profile): bool {
        // Every profile has concepts and (possibly unlabelled) relations.
        return true;
    }

    /**
     * Score a submission against the (first) reference solution.
     *
     * @param submission $submission The submission to score.
     * @param submission[] $references The reference solution(s), may be empty.
     * @param matcher $matcher The label matcher to use.
     * @return result The suggested score and breakdown.
     */
    public function score(submission $submission, array $references, matcher $matcher): result {
        if (empty($references)) {
            return new result(
                0.0,
                ['concepts' => 0.0, 'propositions' => 0.0],
                ['matched' => [], 'missing' => [], 'extra' => $submission->concept_labels()],
                ['matched' => [], 'missing' => [], 'extra' => array_map([self::class, 'propstr'], $submission->propositions)]
            );
        }

        $reference = reset($references);

        // The concepts are also the ends of the propositions. A map can have thousands of them,
        // so each label is compared with each only once.
        $subnumbers = self::numbers($submission);
        $refnumbers = self::numbers($reference);
        $weights = [];
        foreach ($subnumbers as $label => $i) {
            foreach ($refnumbers as $candidate => $j) {
                $weights[$i][$j] = $matcher->weight((string) $label, (string) $candidate);
            }
        }
        [$conceptf1, $cmatched, $cmissing, $cextra] = $this->compare_labels(
            $submission->concept_labels(),
            $reference->concept_labels(),
            $weights
        );
        [$propf1, $pmatched, $pmissing, $pextra] = $this->compare_propositions(
            array_values($submission->propositions),
            array_values($reference->propositions),
            [$subnumbers, $refnumbers, $weights],
            $matcher
        );

        // Only what the reference contains can be asked for. Without relations in it,
        // the concepts alone decide, and an identical map gets the full score.
        $score = empty($reference->propositions)
            ? $conceptf1
            : self::WEIGHT_CONCEPTS * $conceptf1 + self::WEIGHT_PROPOSITIONS * $propf1;

        return new result(
            $score,
            ['concepts' => $conceptf1, 'propositions' => $propf1],
            ['matched' => $cmatched, 'missing' => $cmissing, 'extra' => $cextra],
            ['matched' => $pmatched, 'missing' => $pmissing, 'extra' => $pextra]
        );
    }

    /**
     * The distinct labels of a map, numbered. The concepts come first and in order.
     *
     * @param submission $map The map.
     * @return array<string|int,int> The numbers by label.
     */
    private static function numbers(submission $map): array {
        $ends = [];
        foreach ($map->propositions as $proposition) {
            $ends[$proposition['source']] = $proposition['source'];
            $ends[$proposition['target']] = $proposition['target'];
        }
        return array_flip(array_values(array_unique([...$map->concept_labels(), ...array_values($ends)])));
    }

    /**
     * Compare two label sets, returning [f1, matched, missing, extra].
     *
     * @param string[] $sub Submission labels.
     * @param string[] $ref Reference labels.
     * @param array[] $weights How well they match, by their numbers.
     * @return array{0: float, 1: string[], 2: string[], 3: string[]}
     */
    private function compare_labels(array $sub, array $ref, array $weights): array {
        $bestsub = array_fill(0, count($sub), 0.0);
        $bestref = array_fill(0, count($ref), 0.0);
        foreach (array_keys($bestsub) as $i) {
            foreach (array_keys($bestref) as $j) {
                $weight = $weights[$i][$j];
                $bestsub[$i] = max($bestsub[$i], $weight);
                $bestref[$j] = max($bestref[$j], $weight);
            }
        }
        return $this->breakdown($sub, $ref, $bestsub, $bestref);
    }

    /**
     * Compare two proposition sets, returning [f1, matched, missing, extra].
     *
     * Endpoints must both match in the same direction; the relation label then
     * modulates the weight (unlabelled on both sides counts as a match). The labels of
     * the relations are compared only where they can still make a difference.
     *
     * @param array[] $sub Submission propositions.
     * @param array[] $ref Reference propositions.
     * @param array $ends The numbers of the labels on both sides, and how well these match.
     * @param matcher $matcher The matcher.
     * @return array{0: float, 1: string[], 2: string[], 3: string[]}
     */
    private function compare_propositions(array $sub, array $ref, array $ends, matcher $matcher): array {
        [$subnumbers, $refnumbers, $weights] = $ends;
        $refends = array_map(
            static fn(array $candidate): array => [$refnumbers[$candidate['source']], $refnumbers[$candidate['target']]],
            $ref
        );
        $bestsub = array_fill(0, count($sub), 0.0);
        $bestref = array_fill(0, count($ref), 0.0);
        foreach ($sub as $i => $proposition) {
            $sources = $weights[$subnumbers[$proposition['source']]] ?? [];
            $targets = $weights[$subnumbers[$proposition['target']]] ?? [];
            foreach ($refends as $j => [$source, $target]) {
                $atmost = $sources[$source] * $targets[$target];
                if ($atmost <= $bestsub[$i] && $atmost <= $bestref[$j]) {
                    continue;
                }
                $relation = $this->relation_weight($proposition['relation'], $ref[$j]['relation'], $matcher);
                $weight = $atmost * (0.5 + 0.5 * $relation);
                $bestsub[$i] = max($bestsub[$i], $weight);
                $bestref[$j] = max($bestref[$j], $weight);
            }
        }
        return $this->breakdown(
            array_map([self::class, 'propstr'], $sub),
            array_map([self::class, 'propstr'], $ref),
            $bestsub,
            $bestref
        );
    }

    /**
     * The F1 value of a comparison, and what was found, is missing or superfluous.
     *
     * @param string[] $sub What the submission has.
     * @param string[] $ref What the reference has.
     * @param float[] $bestsub The best weight of each part of the submission.
     * @param float[] $bestref The best weight of each part of the reference.
     * @return array{0: float, 1: string[], 2: string[], 3: string[]}
     */
    private function breakdown(array $sub, array $ref, array $bestsub, array $bestref): array {
        $precision = $sub === [] ? 0.0 : array_sum($bestsub) / count($sub);
        $recall = $ref === [] ? 0.0 : array_sum($bestref) / count($ref);
        $f1 = ($precision + $recall) > 0 ? (2 * $precision * $recall) / ($precision + $recall) : 0.0;

        $matched = [];
        $missing = [];
        foreach ($ref as $j => $name) {
            if ($bestref[$j] >= self::MATCH_THRESHOLD) {
                $matched[] = $name;
            } else {
                $missing[] = $name;
            }
        }
        $extra = array_values(array_filter(
            $sub,
            static fn(int $i): bool => $bestsub[$i] < self::MATCH_THRESHOLD,
            ARRAY_FILTER_USE_KEY
        ));
        return [$f1, $matched, $missing, $extra];
    }

    /**
     * The relation-label contribution: unlabelled↔unlabelled = 1.0, mixed = 0.5.
     *
     * @param string $a One relation label.
     * @param string $b The other relation label.
     * @param matcher $matcher The matcher.
     * @return float
     */
    private function relation_weight(string $a, string $b, matcher $matcher): float {
        if ($a === '' && $b === '') {
            return 1.0;
        }
        if ($a === '' || $b === '') {
            return 0.5;
        }
        return $matcher->weight($a, $b);
    }

    /**
     * Render a proposition as "source → relation → target" for the breakdown.
     *
     * @param array $proposition The proposition.
     * @return string
     */
    public static function propstr(array $proposition): string {
        $relation = $proposition['relation'] !== '' ? $proposition['relation'] : '—';
        return $proposition['source'] . ' → ' . $relation . ' → ' . $proposition['target'];
    }
}
