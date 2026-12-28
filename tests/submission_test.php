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

use mod_vimipad\local\assess\submission;

/**
 * Tests for reading a frozen map as concepts, statements and submaps.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_vimipad\local\assess\submission
 */
final class submission_test extends \basic_testcase {
    /**
     * Labels are trimmed; statements and submaps skip what has no label.
     */
    public function test_reads_a_snapshot(): void {
        $submission = submission::from_snapshot_data([
            'profile' => 'flow',
            'nodes' => [
                ['stableid' => 'a', 'label' => ' Water ', 'content' => ' H2O '],
                ['stableid' => 'b', 'label' => 'Ice'],
                ['stableid' => 'c', 'label' => 'Ice', 'content' => ' '],
                ['stableid' => 'd', 'label' => ''],
            ],
            'relations' => [
                ['sourceid' => 'a', 'targetid' => 'b', 'label' => ' becomes '],
                ['sourceid' => 'a', 'targetid' => 'd', 'label' => 'leads nowhere'],
                ['sourceid' => 'a', 'targetid' => 'missing', 'label' => 'dangling'],
            ],
            'containers' => [['stableid' => 'box', 'label' => ' States ']],
            'memberships' => [
                ['itemtype' => 'node', 'containerstableid' => 'box', 'itemstableid' => 'b'],
                ['itemtype' => 'node', 'containerstableid' => 'box', 'itemstableid' => 'd'],
                ['itemtype' => 'node', 'containerstableid' => 'other', 'itemstableid' => 'a'],
                ['itemtype' => 'container', 'containerstableid' => 'box', 'itemstableid' => 'a'],
            ],
        ]);

        $this->assertSame('flow', $submission->profile);
        $this->assertSame(['Water', 'Ice'], $submission->concept_labels());
        $this->assertSame([['source' => 'Water', 'relation' => 'becomes', 'target' => 'Ice']], $submission->propositions);
        $this->assertSame([['label' => 'States', 'concepts' => ['Ice']]], $submission->submaps);
        $this->assertSame(['Water'], $submission->described_labels());
        $this->assertSame('H2O', $submission->description_for_label('Water'));
        $this->assertSame('', $submission->description_for_label('Ice'));
    }

    /**
     * An empty map is an empty submission, not an error.
     */
    public function test_empty_map(): void {
        $submission = submission::from_snapshot_data([]);
        $this->assertSame('conceptmap', $submission->profile);
        $this->assertSame([], $submission->concept_labels());
        $this->assertSame([], $submission->propositions);
    }
}
