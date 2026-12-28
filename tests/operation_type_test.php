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

use mod_vimipad\local\operation\operation_type;

/**
 * Tests for operation payload contract validation.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_vimipad\local\operation\operation_type
 */
final class operation_type_test extends \advanced_testcase {
    /**
     * Well-formed payloads validate without error.
     *
     * @return void
     */
    public function test_valid_payloads_pass(): void {
        operation_type::validate_payload('node_create', ['type' => 'concept', 'label' => 'Energy']);
        operation_type::validate_payload('node_update', ['stableid' => 'node_aaaaaaaaaaaa', 'label' => 'New']);
        operation_type::validate_payload('relation_create', [
            'sourceid' => 'node_aaaaaaaaaaaa', 'targetid' => 'node_bbbbbbbbbbbb',
            'type' => 'link', 'direction' => -1,
        ]);
        operation_type::validate_payload('relation_update', ['stableid' => 'rel_cccccccccccc', 'direction' => 2]);
        $this->assertTrue(true);
    }

    /**
     * A direction outside the enum domain is rejected.
     *
     * @return void
     */
    public function test_invalid_direction_rejected(): void {
        $this->expectException(\invalid_parameter_exception::class);
        operation_type::validate_payload('relation_update', ['stableid' => 'rel_cccccccccccc', 'direction' => 5]);
    }

    /**
     * A non-string label on a node update is rejected.
     *
     * @return void
     */
    public function test_wrong_field_type_rejected(): void {
        $this->expectException(\invalid_parameter_exception::class);
        operation_type::validate_payload('node_update', ['stableid' => 'node_aaaaaaaaaaaa', 'label' => ['x']]);
    }

    /**
     * Unknown payload keys are rejected.
     *
     * @return void
     */
    public function test_unknown_field_rejected(): void {
        $this->expectException(\invalid_parameter_exception::class);
        operation_type::validate_payload('node_delete', ['stableid' => 'node_aaaaaaaaaaaa', 'sneaky' => 1]);
    }

    /**
     * Malformed relation metadata JSON is rejected.
     *
     * @return void
     */
    public function test_invalid_relation_metadata_rejected(): void {
        $this->expectException(\invalid_parameter_exception::class);
        operation_type::validate_payload('relation_update', [
            'stableid' => 'rel_cccccccccccc', 'metadatajson' => '{not valid',
        ]);
    }

    /**
     * Payloads with one fault each.
     *
     * @return array
     */
    public static function fault_provider(): array {
        $relation = ['sourceid' => 'a', 'targetid' => 'b', 'type' => 'link'];
        $member = ['containerstableid' => 'c', 'itemtype' => 'node', 'itemstableid' => 'n'];
        return [
            'no such operation' => ['workspace_drop', []],
            'without type' => ['node_create', ['label' => 'x']],
            'empty type' => ['node_create', ['type' => '']],
            'unknown field' => ['node_create', ['type' => 'concept', 'workspaceid' => 5]],
            'metadata of a concept is no text' => ['node_update', ['stableid' => 'a', 'metadatajson' => []]],
            'content is no text' => ['node_update', ['stableid' => 'a', 'content' => 5]],
            'delete with more than an id' => ['node_delete', ['stableid' => 'a', 'label' => 'x']],
            'direction is no number' => ['relation_create', $relation + ['direction' => 'left']],
            'direction is a list' => ['relation_create', $relation + ['direction' => [1]]],
            'metadata of a relation is no text' => ['relation_create', $relation + ['metadatajson' => 5]],
            'metadata of a relation is no JSON' => ['relation_update', ['stableid' => 'a', 'metadatajson' => '{']],
            'retarget to nowhere' => ['relation_retarget', ['stableid' => 'a']],
            'retarget to a list' => ['relation_retarget', ['stableid' => 'a', 'newsource' => []]],
            'geometry is no text' => ['container_create', ['type' => 'group', 'geometryjson' => []]],
            'container without id' => ['container_update', ['label' => 'x']],
            'member of an unknown kind' => ['membership_add', ['itemtype' => 'user'] + $member],
            'order is no number' => ['membership_add', $member + ['sortorder' => 'first']],
            'removal with a role' => ['membership_remove', $member + ['role' => 'x']],
        ];
    }

    /**
     * Each of them is refused.
     *
     * @dataProvider fault_provider
     * @param string $type The operation.
     * @param array $payload Its payload.
     */
    public function test_faults(string $type, array $payload): void {
        $this->expectException(\invalid_parameter_exception::class);
        operation_type::validate_payload($type, $payload);
    }

    /**
     * What the browser sends for relations, containers and memberships is accepted.
     */
    public function test_other_valid_payloads(): void {
        $member = ['containerstableid' => 'c', 'itemtype' => 'node', 'itemstableid' => 'n'];
        foreach (
            [
                ['relation_create', ['sourceid' => 'a', 'targetid' => 'b', 'type' => 'link', 'direction' => '1',
                    'metadatajson' => '{}']],
                ['relation_update', ['stableid' => 'a', 'metadatajson' => '']],
                ['relation_retarget', ['stableid' => 'a', 'newtarget' => 'b']],
                ['relation_delete', ['stableid' => 'a']],
                ['container_create', ['type' => 'group', 'geometryjson' => '{}']],
                ['container_update', ['stableid' => 'c', 'label' => 'x']],
                ['container_delete', ['stableid' => 'c']],
                ['membership_add', $member + ['sortorder' => '-1', 'role' => 'x']],
                ['membership_remove', $member],
            ] as [$type, $payload]
        ) {
            operation_type::validate_payload($type, $payload);
        }
        $this->addToAssertionCount(9);
    }
}
