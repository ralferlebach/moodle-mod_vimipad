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

namespace mod_vimipad\local\operation;

/**
 * Operation type catalogue and payload schema validation.
 *
 * Every write to a workspace goes through a typed operation whose payload is
 * validated here before it is applied. Internal (\mod_vimipad\local).
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class operation_type {
    /** @var string Create a node. */
    public const NODE_CREATE = 'node_create';

    /** @var string Update a node's label/type/content. */
    public const NODE_UPDATE = 'node_update';

    /** @var string Soft-delete a node. */
    public const NODE_DELETE = 'node_delete';

    /** @var string Create a relation between two nodes. */
    public const RELATION_CREATE = 'relation_create';

    /** @var string Update a relation's type/label/direction. */
    public const RELATION_UPDATE = 'relation_update';

    /** @var string Soft-delete a relation. */
    public const RELATION_DELETE = 'relation_delete';

    /** @var string Retarget a relation's source and/or target node. */
    public const RELATION_RETARGET = 'relation_retarget';

    /** @var string Create (or revive) a container. */
    public const CONTAINER_CREATE = 'container_create';

    /** @var string Update a container's label/type/geometry/metadata. */
    public const CONTAINER_UPDATE = 'container_update';

    /** @var string Soft-delete a container and drop its memberships. */
    public const CONTAINER_DELETE = 'container_delete';

    /** @var string Add an item (node|relation|container) to a container. */
    public const MEMBERSHIP_ADD = 'membership_add';

    /** @var string Remove an item from a container. */
    public const MEMBERSHIP_REMOVE = 'membership_remove';

    /** @var string Give several containers a new place or size at once, as tidying up does. */
    public const ARRANGE = 'arrange';

    /** @var string[] How a change can come about. A client can claim the first three. */
    public const ORIGINS = ['edit', 'undo', 'redo', 'import', 'arrange'];

    /**
     * All known operation types.
     *
     * @return string[]
     */
    public static function all(): array {
        return [
            self::NODE_CREATE, self::NODE_UPDATE, self::NODE_DELETE,
            self::RELATION_CREATE, self::RELATION_UPDATE, self::RELATION_DELETE,
            self::RELATION_RETARGET,
            self::CONTAINER_CREATE, self::CONTAINER_UPDATE, self::CONTAINER_DELETE,
            self::MEMBERSHIP_ADD, self::MEMBERSHIP_REMOVE,
            self::ARRANGE,
        ];
    }

    /**
     * Whether the given string is a known operation type.
     *
     * @param string $type The operation type.
     * @return bool
     */
    public static function is_known(string $type): bool {
        return in_array($type, self::all(), true);
    }

    /** @var int Longest element type (matches the char(64) columns). */
    private const MAX_TYPE = 64;

    /** @var int Longest stable id (matches the char(40) columns). */
    private const MAX_STABLEID = 40;

    /**
     * Whether a value can name the type of an element.
     *
     * Every type a diagram form defines is such a name. Which of them a map uses is
     * not checked here, because an activity can change its form.
     *
     * @param string $value The element type.
     * @return bool
     */
    public static function is_element_type(string $value): bool {
        return self::is_identifier($value, self::MAX_TYPE);
    }

    /**
     * Whether a value can be the stable id of a stored element.
     *
     * More generous than what the server assigns today, so that older maps stay usable.
     *
     * @param string $value The stable id.
     * @return bool
     */
    public static function is_stored_id(string $value): bool {
        return self::is_identifier($value, self::MAX_STABLEID);
    }

    /**
     * Whether a value is a plain identifier: letters, digits, underscores and hyphens.
     *
     * @param string $value The value.
     * @param int $max The greatest length.
     * @return bool
     */
    private static function is_identifier(string $value, int $max): bool {
        return $value !== '' && strlen($value) <= $max && clean_param($value, PARAM_ALPHANUMEXT) === $value;
    }

    /**
     * Validate a decoded payload for the given operation type.
     *
     * Checks required keys and scalar types only; referential checks (e.g.
     * that a source node exists) happen in the processor within the
     * transaction.
     *
     * @param string $type The operation type.
     * @param array $payload The decoded payload.
     * @return void
     * @throws \invalid_parameter_exception If the payload is malformed.
     */
    public static function validate_payload(string $type, array $payload): void {
        switch ($type) {
            case self::NODE_CREATE:
                self::require_string($payload, 'type');
                self::optional_string($payload, 'stableid');
                self::optional_string($payload, 'label');
                self::optional_string($payload, 'content');
                self::validate_node_metadata($payload);
                self::assert_allowed($payload, ['type', 'stableid', 'label', 'content', 'metadatajson']);
                break;
            case self::NODE_UPDATE:
                self::require_string($payload, 'stableid');
                self::optional_string($payload, 'label');
                self::optional_string($payload, 'type');
                self::optional_string($payload, 'content');
                self::validate_node_metadata($payload);
                self::assert_allowed($payload, ['stableid', 'label', 'type', 'content', 'metadatajson']);
                break;
            case self::NODE_DELETE:
                self::require_string($payload, 'stableid');
                self::assert_allowed($payload, ['stableid']);
                break;
            case self::RELATION_CREATE:
                self::require_string($payload, 'sourceid');
                self::require_string($payload, 'targetid');
                self::require_string($payload, 'type');
                self::optional_string($payload, 'stableid');
                self::optional_string($payload, 'label');
                self::validate_direction($payload);
                self::validate_relation_metadata($payload);
                self::assert_allowed(
                    $payload,
                    ['sourceid', 'targetid', 'type', 'stableid', 'label', 'direction', 'metadatajson']
                );
                break;
            case self::RELATION_UPDATE:
                self::require_string($payload, 'stableid');
                self::optional_string($payload, 'type');
                self::optional_string($payload, 'label');
                self::validate_direction($payload);
                self::validate_relation_metadata($payload);
                self::assert_allowed($payload, ['stableid', 'type', 'label', 'direction', 'metadatajson']);
                break;
            case self::RELATION_DELETE:
                self::require_string($payload, 'stableid');
                self::assert_allowed($payload, ['stableid']);
                break;
            case self::RELATION_RETARGET:
                self::require_string($payload, 'stableid');
                if (!array_key_exists('newsource', $payload) && !array_key_exists('newtarget', $payload)) {
                    throw new \invalid_parameter_exception('relation_retarget requires newsource or newtarget');
                }
                foreach (['newsource', 'newtarget'] as $end) {
                    if (array_key_exists($end, $payload)) {
                        self::require_string($payload, $end);
                    }
                }
                self::assert_allowed($payload, ['stableid', 'newsource', 'newtarget']);
                break;
            case self::CONTAINER_CREATE:
                self::require_string($payload, 'type');
                self::optional_string($payload, 'stableid');
                self::optional_string($payload, 'label');
                self::optional_string($payload, 'geometryjson');
                self::optional_string($payload, 'metadatajson');
                self::assert_allowed($payload, ['type', 'stableid', 'label', 'geometryjson', 'metadatajson']);
                break;
            case self::CONTAINER_UPDATE:
                self::require_string($payload, 'stableid');
                self::optional_string($payload, 'type');
                self::optional_string($payload, 'label');
                self::optional_string($payload, 'geometryjson');
                self::optional_string($payload, 'metadatajson');
                self::assert_allowed($payload, ['stableid', 'type', 'label', 'geometryjson', 'metadatajson']);
                break;
            case self::CONTAINER_DELETE:
                self::require_string($payload, 'stableid');
                self::assert_allowed($payload, ['stableid']);
                break;
            case self::MEMBERSHIP_ADD:
                self::require_string($payload, 'containerstableid');
                self::require_string($payload, 'itemstableid');
                self::validate_itemtype($payload);
                self::optional_string($payload, 'role');
                if (\core_text::strlen($payload['role'] ?? '') > 64) {
                    throw new \invalid_parameter_exception('Invalid field: role');
                }
                self::validate_sortorder($payload);
                self::assert_allowed(
                    $payload,
                    ['containerstableid', 'itemtype', 'itemstableid', 'role', 'sortorder']
                );
                break;
            case self::MEMBERSHIP_REMOVE:
                self::require_string($payload, 'containerstableid');
                self::require_string($payload, 'itemstableid');
                self::validate_itemtype($payload);
                self::assert_allowed($payload, ['containerstableid', 'itemtype', 'itemstableid']);
                break;
            case self::ARRANGE:
                self::assert_allowed($payload, ['containers']);
                if (!is_array($payload['containers'] ?? null) || $payload['containers'] === []) {
                    throw new \invalid_parameter_exception('arrange requires containers');
                }
                foreach ($payload['containers'] as $container) {
                    if (!is_array($container)) {
                        throw new \invalid_parameter_exception('Invalid field: containers');
                    }
                    self::require_string($container, 'stableid');
                    self::require_string($container, 'geometryjson');
                    self::assert_allowed($container, ['stableid', 'geometryjson']);
                }
                break;
            default:
                throw new \invalid_parameter_exception('Unknown operation type: ' . $type);
        }
    }

    /**
     * A valid payload in the one form in which it is logged.
     *
     * Other people get the logged payload when their editor asks for changes, and the history of
     * the map is replayed from it. So it has to say what was stored, not how it was asked for.
     *
     * @param array $payload The validated payload.
     * @param string|null $stableid The id a new element got, null for any other change.
     * @return array
     */
    public static function canonical_payload(array $payload, ?string $stableid): array {
        if ($stableid !== null) {
            $payload['stableid'] = $stableid;
        }
        foreach (['direction', 'sortorder'] as $number) {
            if (array_key_exists($number, $payload)) {
                $payload[$number] = (int) $payload[$number];
            }
        }
        return $payload;
    }

    /**
     * Validate an optional node metadatajson style payload, if present.
     *
     * @param array $payload The payload.
     * @return void
     * @throws \invalid_parameter_exception
     */
    private static function validate_node_metadata(array $payload): void {
        if (!array_key_exists('metadatajson', $payload)) {
            return;
        }
        if (!is_string($payload['metadatajson'])) {
            throw new \invalid_parameter_exception('Invalid field type: metadatajson');
        }
        \mod_vimipad\local\style\node_style::validate_metadata($payload['metadatajson']);
    }

    /**
     * Validate the optional relation direction against its enum domain.
     *
     * Domain: -1 (arrow to source), 0 (undirected), 1 (source to target),
     * 2 (bidirectional).
     *
     * @param array $payload The payload.
     * @return void
     * @throws \invalid_parameter_exception
     */
    private static function validate_direction(array $payload): void {
        if (!array_key_exists('direction', $payload)) {
            return;
        }
        $direction = $payload['direction'];
        if (!is_int($direction) && !(is_string($direction) && preg_match('/^-?\d+$/D', $direction))) {
            throw new \invalid_parameter_exception('Invalid field type: direction');
        }
        if (!in_array((int) $direction, [-1, 0, 1, 2], true)) {
            throw new \invalid_parameter_exception('Invalid relation direction: ' . $direction);
        }
    }

    /**
     * Validate an optional relation metadatajson field, if present.
     *
     * @param array $payload The payload.
     * @return void
     * @throws \invalid_parameter_exception
     */
    private static function validate_relation_metadata(array $payload): void {
        if (!array_key_exists('metadatajson', $payload)) {
            return;
        }
        if (!is_string($payload['metadatajson'])) {
            throw new \invalid_parameter_exception('Invalid field type: metadatajson');
        }
        if ($payload['metadatajson'] !== '') {
            json_decode($payload['metadatajson']);
            if (json_last_error() !== JSON_ERROR_NONE) {
                throw new \invalid_parameter_exception('Invalid JSON: metadatajson');
            }
        }
    }

    /**
     * Validate the membership itemtype against its enum domain (node, relation,
     * container).
     *
     * @param array $payload The payload.
     * @return void
     * @throws \invalid_parameter_exception
     */
    private static function validate_itemtype(array $payload): void {
        self::require_string($payload, 'itemtype');
        if (!in_array($payload['itemtype'], ['node', 'relation', 'container'], true)) {
            throw new \invalid_parameter_exception('Invalid membership itemtype: ' . $payload['itemtype']);
        }
    }

    /**
     * Validate the optional membership sortorder (int or numeric string), if
     * present.
     *
     * @param array $payload The payload.
     * @return void
     * @throws \invalid_parameter_exception
     */
    private static function validate_sortorder(array $payload): void {
        if (!array_key_exists('sortorder', $payload)) {
            return;
        }
        $value = $payload['sortorder'];
        if (!is_int($value) && !(is_string($value) && preg_match('/^-?\d+$/D', $value))) {
            throw new \invalid_parameter_exception('Invalid field type: sortorder');
        }
    }

    /**
     * Reject any payload key outside the allowed set for the operation type.
     *
     * @param array $payload The payload.
     * @param string[] $allowed The allowed keys.
     * @return void
     * @throws \invalid_parameter_exception
     */
    private static function assert_allowed(array $payload, array $allowed): void {
        $unknown = array_diff(array_keys($payload), $allowed);
        if (!empty($unknown)) {
            throw new \invalid_parameter_exception('Unexpected payload field(s): ' . implode(', ', $unknown));
        }
    }

    /**
     * Assert that a required key is present and a non-empty string.
     *
     * @param array $payload The payload.
     * @param string $key The key to check.
     * @return void
     * @throws \invalid_parameter_exception
     */
    private static function require_string(array $payload, string $key): void {
        if (!isset($payload[$key]) || !is_string($payload[$key]) || $payload[$key] === '') {
            throw new \invalid_parameter_exception('Missing or invalid required field: ' . $key);
        }
    }

    /**
     * Assert that an optional key, if present, is a string.
     *
     * @param array $payload The payload.
     * @param string $key The key to check.
     * @return void
     * @throws \invalid_parameter_exception
     */
    private static function optional_string(array $payload, string $key): void {
        if (!array_key_exists($key, $payload)) {
            return;
        }
        // Text is stored as it was entered. Only what Moodle takes for no text is refused, such as a
        // null byte: a web service that returns it fails, and nobody could open the map any more.
        if (!is_string($payload[$key]) || fix_utf8($payload[$key]) !== $payload[$key]) {
            throw new \invalid_parameter_exception('Invalid field type: ' . $key);
        }
    }
}
