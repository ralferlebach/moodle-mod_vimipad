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

/**
 * Tests for the public scoring facade.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_vimipad\api\score
 */
final class api_score_test extends \advanced_testcase {
    /**
     * Build a serialised snapshot map from concept labels and relation triples.
     *
     * @param array $concepts Concept labels.
     * @param array $relations Triples: each [sourcelabel, relationlabel, targetlabel].
     * @return string JSON snapshot.
     */
    private function map(array $concepts, array $relations = []): string {
        $ids = [];
        $nodes = [];
        foreach ($concepts as $i => $label) {
            $id = 'n' . $i;
            $ids[$label] = $id;
            $nodes[] = ['stableid' => $id, 'label' => $label];
        }
        $rels = [];
        foreach ($relations as $rel) {
            [$source, $label, $target] = $rel;
            $rels[] = [
                'sourceid' => $ids[$source] ?? $source,
                'targetid' => $ids[$target] ?? $target,
                'label' => $label,
            ];
        }
        return json_encode(['profile' => 'conceptmap', 'nodes' => $nodes, 'relations' => $rels]);
    }

    /**
     * A response identical to the reference scores a perfect mark.
     *
     * @return void
     */
    public function test_full_match_scores_one(): void {
        $this->resetAfterTest();
        $map = $this->map(['Water', 'Ice'], [['Water', 'freezes to', 'Ice']]);

        $result = score::against_reference($map, $map);
        $this->assertIsArray($result);
        $this->assertEqualsWithDelta(1.0, $result['score'], 0.0001);
        $this->assertSame(1.0, score::fraction($map, $map));
    }

    /**
     * A weaker response scores below a perfect response.
     *
     * @return void
     */
    public function test_partial_match_scores_lower(): void {
        $this->resetAfterTest();
        $reference = $this->map(
            ['Water', 'Ice', 'Steam'],
            [['Water', 'freezes to', 'Ice'], ['Water', 'boils to', 'Steam']]
        );
        $weak = $this->map(['Water', 'Ice'], [['Water', 'freezes to', 'Ice']]);

        $full = score::fraction($reference, $reference);
        $partial = score::fraction($weak, $reference);

        $this->assertNotNull($partial);
        $this->assertGreaterThan(0.0, $partial);
        $this->assertLessThan($full, $partial);
    }

    /**
     * The breakdown lists a missing proposition the response did not reproduce.
     *
     * @return void
     */
    public function test_breakdown_reports_missing(): void {
        $this->resetAfterTest();
        $reference = $this->map(
            ['Water', 'Ice', 'Steam'],
            [['Water', 'freezes to', 'Ice'], ['Water', 'boils to', 'Steam']]
        );
        $weak = $this->map(['Water', 'Ice'], [['Water', 'freezes to', 'Ice']]);

        $result = score::against_reference($weak, $reference);
        $this->assertIsArray($result);
        $this->assertArrayHasKey('missing', $result['concepts']);
        $this->assertContains('Steam', $result['concepts']['missing']);
    }

    /**
     * Invalid JSON on either side yields null rather than an error.
     *
     * @return void
     */
    public function test_invalid_json_returns_null(): void {
        $this->resetAfterTest();
        $map = $this->map(['A']);
        $this->assertNull(score::against_reference('not json', $map));
        $this->assertNull(score::against_reference($map, 'not json'));
        $this->assertNull(score::fraction('', $map));
    }

    /**
     * An unknown scorer key yields null.
     *
     * @return void
     */
    public function test_unknown_scorer_returns_null(): void {
        $this->resetAfterTest();
        $map = $this->map(['A']);
        $this->assertNull(score::against_reference($map, $map, 'no_such_scorer'));
    }

    /**
     * The reference-scorer list includes the reference scorer and excludes AI scorers.
     *
     * @return void
     */
    public function test_reference_scorers_list(): void {
        $this->resetAfterTest();
        $keys = score::reference_scorers();
        $this->assertContains('reference', $keys);
        $this->assertNotContains('llm', $keys);
    }
    /**
     * The mean of several peer fractions.
     *
     * @covers \mod_vimipad\api\score::aggregate_fractions
     * @return void
     */
    public function test_aggregate_mean(): void {
        $this->assertEqualsWithDelta(0.5, score::aggregate_fractions([0.2, 0.4, 0.9]), 0.0001);
        $this->assertEqualsWithDelta(0.7, score::aggregate_fractions([0.7]), 0.0001);
    }

    /**
     * The median is robust to a single outlier.
     *
     * @covers \mod_vimipad\api\score::aggregate_fractions
     * @return void
     */
    public function test_aggregate_median(): void {
        // Odd count: middle value.
        $this->assertEqualsWithDelta(
            0.4,
            score::aggregate_fractions([0.1, 0.4, 1.0], score::AGG_MEDIAN),
            0.0001
        );
        // Even count: mean of the two middle values.
        $this->assertEqualsWithDelta(
            0.35,
            score::aggregate_fractions([0.2, 0.3, 0.4, 0.9], score::AGG_MEDIAN),
            0.0001
        );
    }

    /**
     * The trimmed mean drops one lowest and one highest value.
     *
     * @covers \mod_vimipad\api\score::aggregate_fractions
     * @return void
     */
    public function test_aggregate_trimmed_mean(): void {
        // 0.0 and 1.0 are dropped; mean of 0.4, 0.5, 0.6 = 0.5.
        $this->assertEqualsWithDelta(
            0.5,
            score::aggregate_fractions([0.0, 0.4, 0.5, 0.6, 1.0], score::AGG_TRIMMED),
            0.0001
        );
        // With fewer than three values nothing is trimmed.
        $this->assertEqualsWithDelta(
            0.5,
            score::aggregate_fractions([0.3, 0.7], score::AGG_TRIMMED),
            0.0001
        );
    }

    /**
     * Values are clamped, non-numeric entries ignored, empty input yields null.
     *
     * @covers \mod_vimipad\api\score::aggregate_fractions
     * @return void
     */
    public function test_aggregate_clamps_and_guards(): void {
        // 1.5 clamps to 1.0, -0.5 clamps to 0.0, 'x' ignored: mean of 1.0, 0.0, 0.5.
        $this->assertEqualsWithDelta(
            0.5,
            score::aggregate_fractions([1.5, -0.5, 0.5, 'x']),
            0.0001
        );
        $this->assertNull(score::aggregate_fractions([]));
        $this->assertNull(score::aggregate_fractions(['nope', null]));
    }

    /**
     * Peer comparison is just fraction() with a peer map as the reference.
     *
     * @covers \mod_vimipad\api\score::fraction
     * @return void
     */
    public function test_peer_comparison_via_fraction(): void {
        $this->resetAfterTest();
        $author = $this->map(
            ['Water', 'Ice'],
            [['Water', 'freezes to', 'Ice']]
        );
        // A reviewer reproducing the author's map scores a perfect peer match.
        $this->assertEqualsWithDelta(1.0, score::fraction($author, $author), 0.0001);
    }

    /**
     * How alike two maps are does not depend on which of them comes first.
     *
     * @covers \mod_vimipad\api\score::similarity
     */
    public function test_similarity(): void {
        $this->resetAfterTest();
        $maps = [
            $this->map([]),
            $this->map(['Water', 'Ice']),
            $this->map(['Ice', 'Water', 'Steam']),
            $this->map(['Water', 'Ice'], [['Water', 'freezes to', 'Ice']]),
            $this->map(['Ice', 'cold water'], [['cold water', 'to', 'Ice'], ['Ice', 'melts to', 'cold water']]),
            $this->map(['Stone', 'Sand'], [['Stone', 'becomes', 'Sand']]),
        ];
        foreach ($maps as $one) {
            foreach ($maps as $other) {
                $lower = min(
                    score::fraction($one, $other, 'reference', score::MATCH_TOKEN),
                    score::fraction($other, $one, 'reference', score::MATCH_TOKEN)
                );
                $this->assertEqualsWithDelta($lower, score::similarity($one, $other), 0.000001, "$one $other");
            }
        }
        $this->assertEqualsWithDelta(1.0, score::similarity($maps[4], $maps[4]), 0.000001);
        $this->assertNull(score::similarity('nonsense', $maps[1]));
        $this->assertNull(score::similarity($maps[1], ''));
    }
}
