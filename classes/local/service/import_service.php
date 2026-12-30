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

namespace mod_vimipad\local\service;

use mod_vimipad\local\operation\operation_type;
use stdClass;

/**
 * Imports a ViMi Pad JSON export into a workspace.
 *
 * The counterpart to {@see export_service}. Nodes and relations from the
 * envelope are appended to the target workspace through the validated operation
 * path, so revisions advance and collaborators receive the changes. Imported
 * elements get fresh stable ids; relation endpoints are remapped accordingly.
 * The whole import is atomic. Internal (\mod_vimipad\local).
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class import_service {
    /** @var layout_service Stores the imported positions and sizes. */
    private layout_service $layouts;

    /** @var bool Whether replacing a map may remove elements a template lock protects. */
    private bool $bypasslocks;

    /**
     * Constructor.
     *
     * @param layout_service|null $layouts The layout store, or null for the usual one.
     * @param bool $bypasslocks True for users who manage the template: they replace a map
     *     together with its locks. Learners, for whom the locks are, cannot.
     */
    public function __construct(?layout_service $layouts = null, bool $bypasslocks = false) {
        $this->layouts = $layouts ?? new layout_service();
        $this->bypasslocks = $bypasslocks;
    }

    /**
     * Import a JSON export envelope into a workspace.
     *
     * @param string $json The JSON export document.
     * @param stdClass $workspace The target workspace record.
     * @param int $userid The acting user id.
     * @param string $mode 'append' (default) or 'replace'.
     * @return array{nodes: int, relations: int, containers: int, memberships: int} Counts of imported elements.
     * @throws \moodle_exception If the document is not a valid ViMi Pad export.
     */
    public function import_json(string $json, stdClass $workspace, int $userid, string $mode = 'append'): array {
        return $this->write_maps($this->parse_json($json), [(int) $workspace->id], $userid, $mode);
    }

    /**
     * Import one document into the maps of several groups, all or nothing.
     *
     * The document is parsed before anything is touched. The locks of all target
     * maps are held for the whole run, and every change, positions and sizes
     * included, happens in one transaction. A failure in the last group therefore
     * also undoes the first, and the import can simply be repeated.
     *
     * A group without a map gets one in the same transaction. If the import fails,
     * it still has none afterwards.
     *
     * The caller must have checked that the user may change the maps of these groups.
     *
     * @param string $document The JSON or XML export document.
     * @param stdClass $instance The vimipad instance record.
     * @param int[] $groupids The target groups.
     * @param int $userid The acting user id.
     * @param string $mode 'append' or 'replace'.
     * @return array{nodes: int, relations: int, containers: int, memberships: int} Totals over all maps.
     * @throws \moodle_exception If the document is invalid or a map cannot be written.
     */
    public function import_into_groups(
        string $document,
        stdClass $instance,
        array $groupids,
        int $userid,
        string $mode
    ): array {
        $data = self::is_xml($document) ? $this->parse_xml($document) : $this->parse_json($document);
        $service = new workspace_service();
        // A fixed order here as well, see write_maps().
        sort($groupids);
        $locks = [];
        try {
            $ids = [];
            $missing = [];
            foreach ($groupids as $groupid) {
                $workspace = $service->find_for_group($instance, $groupid);
                if ($workspace === null) {
                    // Held until after the commit: until then nobody else can see the
                    // new map, and would create a second one.
                    $lock = $service->lock_creation((int) $instance->id, null, $groupid);
                    if ($lock === null) {
                        throw new \moodle_exception('error:workspacelocked', 'mod_vimipad');
                    }
                    $locks[] = $lock;
                    $workspace = $service->find_for_group($instance, $groupid);
                }
                if ($workspace === null) {
                    $missing[] = $groupid;
                } else {
                    $ids[] = (int) $workspace->id;
                }
            }
            return $this->write_maps($data, $ids, $userid, $mode, static fn(): array => array_map(
                static fn(int $groupid): int => (int) $service->create_for_group($instance, $groupid)->id,
                $missing
            ));
        } finally {
            foreach (array_reverse($locks) as $lock) {
                $lock->release();
            }
        }
    }

    /**
     * Write a parsed document into maps: elements and layout of all of them, or
     * nothing at all.
     *
     * @param array $data The normalized data.
     * @param int[] $ids The target workspace ids.
     * @param int $userid The acting user id.
     * @param string $mode 'append' or 'replace'.
     * @param callable|null $create Creates further target maps inside the transaction and returns
     *     their ids. Nobody else can see these yet, so they need no write lock.
     * @return array{nodes: int, relations: int, containers: int, memberships: int} Totals over all maps.
     * @throws \moodle_exception If a map or its layout is busy or cannot be written.
     */
    private function write_maps(
        array $data,
        array $ids,
        int $userid,
        string $mode,
        ?callable $create = null
    ): array {
        global $DB;

        self::assert_complete($data);

        // A fixed order, so two of these running at once cannot each hold a lock
        // the other is waiting for.
        sort($ids);

        $totals = ['nodes' => 0, 'relations' => 0, 'containers' => 0, 'memberships' => 0];
        $revisions = [];
        $locks = [];
        try {
            foreach ($ids as $id) {
                $locks[] = \mod_vimipad\local\lock\workspace_writelock::acquire($id);
                \mod_vimipad\local\access::recheck_edit($id, $userid);
            }
            foreach ($ids as $id) {
                // Held until after the commit: a position saved from an open editor
                // in between would otherwise be merged into the old layout.
                $locks[] = layout_service::acquire_lock($id, self::default_profile($id));
            }

            $transaction = $DB->start_delegated_transaction();
            try {
                foreach ([...$ids, ...($create === null ? [] : $create())] as $id) {
                    // Read under the lock: the revision may have moved meanwhile.
                    $workspace = $DB->get_record('vimipad_workspace', ['id' => $id], '*', MUST_EXIST);
                    [$counts, $idmap, $revision] = $this->write_elements($data, $workspace, $userid, $mode);
                    if ($revision !== (int) $workspace->currentrevision) {
                        $revisions[$id] = $revision;
                    }
                    $this->write_layout(
                        $data,
                        $id,
                        self::default_profile($id),
                        $idmap,
                        $userid,
                        $mode,
                        (int) $workspace->currentrevision + 1
                    );
                    foreach ($counts as $kind => $count) {
                        $totals[$kind] += $count;
                    }
                }
                $transaction->allow_commit();
            } catch (\Throwable $e) {
                if ($transaction->is_disposed()) {
                    // The commit itself was refused: nothing left to undo here.
                    throw $e;
                }
                $transaction->rollback($e);
            }
        } finally {
            foreach (array_reverse($locks) as $lock) {
                $lock->release();
            }
        }

        self::log_changes($revisions, $userid);

        // Only now does everything really exist. One message per map with its final
        // revision, and none for an import that was undone. If the hub does not answer,
        // the other maps are left to polling instead of waiting for every one of them.
        foreach ($revisions as $id => $revision) {
            if (!push_service::publish($id, $revision)) {
                break;
            }
        }

        return $totals;
    }

    /**
     * Log one change per map that the import has changed, like the editor does for its changes.
     *
     * @param int[] $revisions The new revisions, by workspace id.
     * @param int $userid Who imported.
     * @return void
     */
    private static function log_changes(array $revisions, int $userid): void {
        global $DB;

        foreach ($revisions as $id => $revision) {
            $instanceid = (int) $DB->get_field('vimipad_workspace', 'vimipadid', ['id' => $id], MUST_EXIST);
            $cm = get_coursemodule_from_instance('vimipad', $instanceid, 0, false, MUST_EXIST);
            \mod_vimipad\event\map_updated::create([
                'context' => \context_module::instance($cm->id),
                'objectid' => $id,
                'userid' => $userid,
                'other' => ['operationtype' => 'import', 'revision' => $revision],
            ])->trigger();
        }
    }

    /**
     * The diagram form a map is stored under.
     *
     * @param int $workspaceid The workspace id.
     * @return string The profile key.
     */
    private static function default_profile(int $workspaceid): string {
        global $DB;

        return (string) $DB->get_field_sql(
            "SELECT v.defaultprofile
               FROM {vimipad} v
               JOIN {vimipad_workspace} w ON w.vimipadid = v.id
              WHERE w.id = ?",
            [$workspaceid],
            MUST_EXIST
        );
    }

    /**
     * Whether an import document is XML rather than JSON.
     *
     * @param string $document The document.
     * @return bool
     */
    public static function is_xml(string $document): bool {
        return str_starts_with(ltrim($document), '<');
    }

    /**
     * Parse a ViMi Pad JSON export into the normalized map structure.
     *
     * @param string $json The JSON document.
     * @return array The normalized data.
     * @throws \moodle_exception If the document is not a valid ViMi Pad export.
     */
    private function parse_json(string $json): array {
        if (strlen($json) > \mod_vimipad\local\policy\limits::MAX_IMPORT_BYTES) {
            throw new \moodle_exception('error:importtoolarge', 'mod_vimipad');
        }
        $envelope = json_decode($json, true);
        if (!is_array($envelope) || ($envelope['generator'] ?? '') !== 'mod_vimipad') {
            throw new \moodle_exception('error:importformat', 'mod_vimipad');
        }
        self::assert_supported_version($envelope['formatversion'] ?? null);
        $data = $envelope['data'] ?? null;
        if (!is_array($data)) {
            throw new \moodle_exception('error:importformat', 'mod_vimipad');
        }
        $data['layout'] = self::normalise_layout($data['layout'] ?? null);

        return $data;
    }

    /**
     * Import an XML export document into a workspace.
     *
     * @param string $xml The XML export document.
     * @param stdClass $workspace The target workspace record.
     * @param int $userid The acting user id.
     * @param string $mode 'append' (default) or 'replace'.
     * @return array{nodes: int, relations: int, containers: int, memberships: int} Counts of imported elements.
     * @throws \moodle_exception If the document is not a valid ViMi Pad export.
     */
    public function import_xml(string $xml, stdClass $workspace, int $userid, string $mode = 'append'): array {
        return $this->write_maps($this->parse_xml($xml), [(int) $workspace->id], $userid, $mode);
    }

    /**
     * Parse a ViMi Pad XML export into the normalized node/relation structure.
     *
     * @param string $xml The XML document.
     * @return array{nodes: array, relations: array, containers: array, memberships: array, layout: array|null}
     * @throws \moodle_exception If the document is not a valid ViMi Pad export.
     */
    private function parse_xml(string $xml): array {
        // Import documents are a trust boundary: cap the size and forbid any
        // network access during parsing (defence in depth; modern libxml does
        // not resolve external entities by default either).
        if (strlen($xml) > \mod_vimipad\local\policy\limits::MAX_IMPORT_BYTES) {
            throw new \moodle_exception('error:importtoolarge', 'mod_vimipad');
        }
        $previous = libxml_use_internal_errors(true);
        $doc = simplexml_load_string($xml, null, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (
            $doc === false
                || $doc->getName() !== 'vimipad'
                || (string) ($doc['generator'] ?? '') !== 'mod_vimipad'
        ) {
            throw new \moodle_exception('error:importformat', 'mod_vimipad');
        }
        $versionattr = (string) ($doc['formatversion'] ?? '');
        self::assert_supported_version($versionattr === '' ? null : $versionattr);

        $nodes = [];
        if (isset($doc->nodes)) {
            foreach ($doc->nodes->node as $node) {
                $nodes[] = self::element_to_array($node);
            }
        }
        $relations = [];
        if (isset($doc->relations)) {
            foreach ($doc->relations->relation as $relation) {
                $relations[] = self::element_to_array($relation);
            }
        }
        $containers = [];
        if (isset($doc->containers)) {
            foreach ($doc->containers->container as $container) {
                $containers[] = self::element_to_array($container);
            }
        }
        $memberships = [];
        if (isset($doc->memberships)) {
            foreach ($doc->memberships->membership as $membership) {
                $memberships[] = self::element_to_array($membership);
            }
        }

        $layoutjson = trim((string) ($doc->layout ?? ''));
        $layout = null;
        if ($layoutjson !== '') {
            $layout = json_decode($layoutjson, true);
            if ($layout === null && $layoutjson !== 'null') {
                throw new \moodle_exception('error:importformat', 'mod_vimipad');
            }
        }

        return [
            'nodes' => $nodes,
            'relations' => $relations,
            'containers' => $containers,
            'memberships' => $memberships,
            'layout' => self::normalise_layout($layout),
        ];
    }

    /**
     * Convert an XML record element's child elements to an associative array.
     *
     * @param \SimpleXMLElement $element The record element.
     * @return array<string,string>
     */
    private static function element_to_array(\SimpleXMLElement $element): array {
        $out = [];
        foreach ($element->children() as $child) {
            $out[$child->getName()] = (string) $child;
        }
        return $out;
    }

    /**
     * Import body, running inside the caller's lock and transaction. Uses
     * operation_service::apply_locked() because this method already owns the
     * lock (a re-entrant acquire could deadlock).
     *
     * @param array $data The normalized data (with 'nodes' and 'relations').
     * @param stdClass $workspace The target workspace record.
     * @param int $userid The acting user id.
     * @param string $mode 'append' (default) or 'replace'.
     * @return array [array $counts, array $idmap, int $revision] The counts of imported elements by
     *     kind, the map from exported to new stable ids, and the revision reached.
     */
    private function write_elements(array $data, stdClass $workspace, int $userid, string $mode = 'append'): array {
        global $DB;

        // The document has been checked, see assert_complete().
        $nodes = $data['nodes'] ?? [];
        $relations = $data['relations'] ?? [];

        if (!in_array($mode, ['append', 'replace'], true)) {
            // An unknown mode must not silently fall back to append.
            throw new \invalid_parameter_exception('Unknown import mode: ' . $mode);
        }

        $operationservice = new operation_service($this->bypasslocks);
        $revision = (int) $workspace->currentrevision;
        // However many elements there are, for whoever looks at the history it is one step.
        $batch = $revision + 1;
        $wsid = (int) $workspace->id;
        $idmap = [];
        $nodecount = 0;
        $relationcount = 0;

        if ($mode === 'replace') {
            // Remove the entire existing map first, so the import starts from a
            // clean workspace: nodes (deleting a node cascades to its
            // relations) and containers (deleting a container drops its
            // membership rows). The stored layout is replaced below.
            $existing = $DB->get_fieldset_select(
                'vimipad_node',
                'stableid',
                'workspaceid = :wsid AND deleted = 0',
                ['wsid' => $wsid]
            );
            foreach ($existing as $stableid) {
                $result = $operationservice->apply_locked(
                    $wsid,
                    $revision,
                    'node_delete',
                    ['stableid' => $stableid],
                    $userid,
                    'import',
                    $batch
                );
                $revision = (int) $result['revision'];
            }
            $existingcontainers = $DB->get_fieldset_select(
                'vimipad_container',
                'stableid',
                'workspaceid = :wsid AND deleted = 0',
                ['wsid' => $wsid]
            );
            foreach ($existingcontainers as $stableid) {
                $result = $operationservice->apply_locked(
                    $wsid,
                    $revision,
                    'container_delete',
                    ['stableid' => $stableid],
                    $userid,
                    'import',
                    $batch
                );
                $revision = (int) $result['revision'];
            }
        }

        foreach ($nodes as $node) {
            $payload = ['type' => (string) ($node['type'] ?? 'concept')];
            if (isset($node['label'])) {
                $payload['label'] = $node['label'];
            }
            if (isset($node['content'])) {
                $payload['content'] = $node['content'];
            }
            if (($node['metadatajson'] ?? '') !== '') {
                $payload['metadatajson'] = $node['metadatajson'];
            }

            $result = $operationservice->apply_locked(
                $wsid,
                $revision,
                'node_create',
                $payload,
                $userid,
                'import',
                $batch
            );
            $revision = (int) $result['revision'];
            if (isset($node['stableid'])) {
                $idmap[$node['stableid']] = $result['stableid'];
            }
            $nodecount++;
        }

        foreach ($relations as $relation) {
            $payload = [
                'sourceid' => $idmap[$relation['sourceid']],
                'targetid' => $idmap[$relation['targetid']],
                'type' => (string) ($relation['type'] ?? 'link'),
            ];
            if (isset($relation['label'])) {
                $payload['label'] = $relation['label'];
            }
            if (isset($relation['direction'])) {
                $payload['direction'] = (int) $relation['direction'];
            }
            if (($relation['metadatajson'] ?? '') !== '') {
                $payload['metadatajson'] = $relation['metadatajson'];
            }

            $result = $operationservice->apply_locked(
                $wsid,
                $revision,
                'relation_create',
                $payload,
                $userid,
                'import',
                $batch
            );
            $revision = (int) $result['revision'];
            // Map the relation's old stable id to its new one, so memberships
            // referencing a relation can be remapped (node and relation stable
            // ids share one namespace, so a single idmap is sufficient).
            if (isset($relation['stableid'])) {
                $idmap[$relation['stableid']] = $result['stableid'];
            }
            $relationcount++;
        }

        // Containers: create each (fresh stable ids), tracking old => new so
        // memberships can be remapped.
        $containeridmap = [];
        $containercount = 0;
        $containers = $data['containers'] ?? [];
        foreach ($containers as $container) {
            $payload = ['type' => (string) ($container['type'] ?? 'group')];
            foreach (['label', 'geometryjson', 'metadatajson'] as $field) {
                if (($container[$field] ?? '') !== '') {
                    $payload[$field] = $container[$field];
                }
            }
            $result = $operationservice->apply_locked(
                $wsid,
                $revision,
                'container_create',
                $payload,
                $userid,
                'import',
                $batch
            );
            $revision = (int) $result['revision'];
            if (isset($container['stableid'])) {
                $containeridmap[$container['stableid']] = $result['stableid'];
            }
            $containercount++;
        }

        // Memberships: remap the container and the member item onto the new
        // stable ids.
        $membershipcount = 0;
        foreach ($data['memberships'] ?? [] as $membership) {
            $item = $membership['itemstableid'];
            $payload = [
                'containerstableid' => $containeridmap[$membership['containerstableid']],
                'itemtype' => $membership['itemtype'],
                'itemstableid' => $membership['itemtype'] === 'container' ? $containeridmap[$item] : $idmap[$item],
            ];
            if (($membership['role'] ?? '') !== '') {
                $payload['role'] = $membership['role'];
            }
            if (isset($membership['sortorder'])) {
                $payload['sortorder'] = (int) $membership['sortorder'];
            }
            $result = $operationservice->apply_locked(
                $wsid,
                $revision,
                'membership_add',
                $payload,
                $userid,
                'import',
                $batch
            );
            $revision = (int) $result['revision'];
            $membershipcount++;
        }

        return [[
            'nodes' => $nodecount,
            'relations' => $relationcount,
            'containers' => $containercount,
            'memberships' => $membershipcount,
        ], $idmap, $revision];
    }

    /** @var array<string, string[]> What a document can say about each kind of element, as text. */
    private const TEXT_FIELDS = [
        'nodes' => ['label', 'content', 'metadatajson'],
        'relations' => ['label', 'metadatajson'],
        'containers' => ['label', 'geometryjson', 'metadatajson'],
        'memberships' => ['role'],
    ];

    /**
     * Refuse a document that cannot be imported completely, before anything is touched.
     *
     * An export never has two elements with one id, or a relation or a membership of something it
     * does not have. A file that does is damaged. To leave such parts out would look like success,
     * and with "replace" the map from before would be gone as well.
     *
     * @param array $data The normalized data.
     * @return void
     * @throws \moodle_exception If a part of the document is unusable.
     */
    private static function assert_complete(array $data): void {
        $ids = ['node' => [], 'relation' => [], 'container' => []];
        foreach (self::TEXT_FIELDS as $kind => $texts) {
            $elements = $data[$kind] ?? [];
            self::assert_format(is_array($elements));
            foreach ($elements as $element) {
                self::assert_format(is_array($element));
                foreach ($texts as $field) {
                    self::assert_format(!isset($element[$field]) || is_string($element[$field]));
                }
                foreach (['direction', 'sortorder'] as $field) {
                    self::assert_format(!isset($element[$field])
                        || (is_scalar($element[$field]) && preg_match('/^-?\d{1,9}$/D', (string) $element[$field])));
                }
                if ($kind === 'memberships') {
                    $itemtype = $element['itemtype'] ?? null;
                    self::assert_format(is_string($itemtype) && isset($ids[$itemtype]));
                    self::assert_reference($element['containerstableid'] ?? null, $ids['container']);
                    self::assert_reference($element['itemstableid'] ?? null, $ids[$itemtype]);
                    continue;
                }
                $type = $element['type'] ?? null;
                self::assert_format($type === null || (is_string($type) && operation_type::is_element_type($type)));
                if ($kind === 'relations') {
                    self::assert_reference($element['sourceid'] ?? null, $ids['node']);
                    self::assert_reference($element['targetid'] ?? null, $ids['node']);
                }
                $id = $element['stableid'] ?? null;
                if ($id !== null) {
                    // Nodes and relations share one table of ids, also in the layout.
                    self::assert_format((is_string($id) || is_int($id)) && $id !== '');
                    $taken = $kind === 'containers' ? $ids['container'] : $ids['node'] + $ids['relation'];
                    self::assert_format(!isset($taken[$id]));
                    $ids[substr($kind, 0, -1)][$id] = true;
                }
            }
        }
    }

    /**
     * Refuse a reference to something the document does not have.
     *
     * @param mixed $id The reference.
     * @param array $known The ids of the kind it refers to, as keys.
     * @return void
     * @throws \moodle_exception If there is no such element.
     */
    private static function assert_reference(mixed $id, array $known): void {
        self::assert_format((is_string($id) || is_int($id)) && isset($known[$id]));
    }

    /**
     * Refuse the document unless a condition holds.
     *
     * @param bool $holds The condition.
     * @return void
     * @throws \moodle_exception If it does not.
     */
    private static function assert_format(bool $holds): void {
        if (!$holds) {
            throw new \moodle_exception('error:importformat', 'mod_vimipad');
        }
    }

    /**
     * Reject export documents with an unsupported format version.
     *
     * Version 1 is the only supported format. A missing version is read as 1
     * (all real exports carry it; the tolerance keeps hand-written documents
     * working); anything else is rejected instead of being silently
     * misinterpreted.
     *
     * @param mixed $version The declared format version, or null when absent.
     * @return void
     * @throws \moodle_exception If the version is present but unsupported.
     */
    private static function assert_supported_version(mixed $version): void {
        if ($version === null) {
            return;
        }
        if (!is_numeric($version) || (int) $version !== export_service::FORMAT_VERSION) {
            throw new \moodle_exception('error:importversion', 'mod_vimipad');
        }
    }

    /**
     * Bring the layout of a document into one form, and refuse a broken one.
     *
     * A layout that cannot be read is an error like any other unreadable part of
     * the document. Importing the elements without it would look like success.
     *
     * @param mixed $layout The layout as found in the document.
     * @return array The layout with 'v', 'pos', 'size' and 'route'.
     * @throws \moodle_exception If the layout is malformed.
     */
    private static function normalise_layout(mixed $layout): array {
        if ($layout === null || $layout === []) {
            return ['v' => 1, 'pos' => [], 'size' => [], 'route' => []];
        }
        if (!is_array($layout)) {
            throw new \moodle_exception('error:invalidlayout', 'mod_vimipad');
        }
        layout_service::assert_valid(json_encode($layout));
        if (!array_intersect_key($layout, ['v' => 1, 'pos' => 1, 'size' => 1, 'route' => 1])) {
            // The oldest exports hold the bare positions.
            $layout = ['pos' => $layout];
        }
        return [
            'v' => $layout['v'] ?? 1,
            'pos' => $layout['pos'] ?? [],
            'size' => $layout['size'] ?? [],
            'route' => $layout['route'] ?? [],
        ];
    }

    /**
     * Store the imported layout, remapped from the exported stable ids to the
     * freshly assigned ones. In append mode the layout is merged so existing
     * positions are preserved; in replace mode it replaces the stored layout
     * entirely (an import without layout clears it), matching the replace
     * semantics of the map itself.
     *
     * The caller holds the layout lock and the transaction.
     *
     * @param array $data The normalized data.
     * @param int $workspaceid The target workspace id.
     * @param string $profile The diagram profile.
     * @param array $idmap Old stable id => new stable id.
     * @param int $userid The acting user id.
     * @param string $mode 'append' or 'replace'.
     * @param int $batch The step it is a part of.
     * @return void
     */
    private function write_layout(
        array $data,
        int $workspaceid,
        string $profile,
        array $idmap,
        int $userid,
        string $mode,
        int $batch
    ): void {
        $pos = self::remap_layout_map($data['layout']['pos'], $idmap);
        $size = self::remap_layout_map($data['layout']['size'], $idmap);
        $route = self::remap_layout_map($data['layout']['route'], $idmap);
        if ($mode !== 'replace' && empty($pos) && empty($size)) {
            return;
        }
        $this->layouts->save_locked(
            $workspaceid,
            $profile,
            json_encode(['v' => $data['layout']['v'], 'pos' => $pos, 'size' => $size] + ($route ? ['route' => $route] : [])),
            '',
            $userid,
            $mode === 'replace' ? 'replace' : 'merge',
            [],
            'import',
            $batch
        );
    }

    /**
     * Remap a layout map (stable id => value) onto the imported stable ids,
     * dropping entries whose node is not part of the document.
     *
     * @param array $map The stable-id-keyed map.
     * @param array $idmap Old stable id => new stable id.
     * @return array The remapped map.
     */
    private static function remap_layout_map(array $map, array $idmap): array {
        $out = [];
        foreach ($map as $oldid => $value) {
            if (isset($idmap[$oldid])) {
                $out[$idmap[$oldid]] = $value;
            }
        }
        return $out;
    }
}
