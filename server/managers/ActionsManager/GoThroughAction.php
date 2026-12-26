<?php

/**
 * Go through: walk to one nearby load door, hatch, gate, elevator or building exit, go through it and stay on the
 * other side.
 *
 * The game attests at most MAX_TARGETS nearby load doors on the turn (ways_out / go_through_targets), each as
 * {rid, name, distance}, where name says where the door leads. Entrances sharing a name are offered once, as the
 * nearest. Both the first call's summary and the agreed-order question name the ways out (up to MAX_AGREED nearest),
 * so an NPC told to go outside, inside, down or out picks go_through rather than follow_player.
 */
declare(strict_types=1);

namespace Synth\Managers\ActionsManager;

final class GoThroughAction
{
    public const CODE = 'GoThrough';
    public const ACTION = 'go_through';
    public const CAPABILITY = 'action.go_through';
    public const TARGET_FIELD = 'target';
    public const ALT_TARGET_FIELD = 'action_target';
    public const RESULT_FIELD = 'go_through';

    /** Wire key carrying attested nearby load doors on context or event payloads. */
    public const TARGETS_KEY = 'ways_out';
    /** Alternative wire key accepted for compatibility. */
    public const ALT_TARGETS_KEY = 'go_through_targets';

    /** Maximum entrances one turn may attest. A longer list offers nothing. */
    public const MAX_TARGETS = 12;

    /** Maximum entrances (nearest first) offered to the agreed-order question. */
    public const MAX_AGREED = 6;

    /** Longest accepted entrance label in bytes. */
    public const MAX_NAME_BYTES = 160;

    /** Furthest accepted entrance in Fallout 4 game units. */
    public const CANDIDATE_RANGE = 4096.0;

    /** Canonical player runtime ID (8 uppercase hex digits). */
    private const PLAYER_RID = '00000014';

    /** Accepted receipt reasons for go_through (applied + refused/cancelled). */
    public const RECEIPT_REASONS = [
        'went_through',
        'entrance_unavailable',
        'no_free_slot',
        'out_of_reach',
        'interrupted',
        'actors_unavailable',
        'binding_mismatch',
        'superseded',
        'replaced',
        'helper_unavailable',
    ];

    /** Short summary (<= 80 characters) shown on the first call before entrance names are appended. */
    public const SUMMARY = 'Go outside, inside, down or out by a door, alone or first, not follow_player.';

    /** Base description for GoThrough (Fallout 4 load doors, hatches, gates, elevators, building exits). */
    public const DESCRIPTION = 'Walk to one door, hatch, gate, elevator or building exit near you, go through it and stay on the other side. '
        . 'Use it when you agree to go in, get inside, get out, go down or leave this place now, also when you will '
        . 'rest or wait there afterwards. Name the entrance with the exact offered name; it says where it leads. '
        . 'To go outside, out or to leave this building, name one that starts with "Outside", never a basement or a room. '
        . 'To lead the way to a far location use Travel_To instead.';

    /**
     * Opt-in built-in declaration for GoThrough (offered only when the client attests nearby load doors).
     */
    public static function declaration(): ActionDeclaration
    {
        return new ActionDeclaration(
            code: self::CODE,
            family: 'movement',
            capability: self::CAPABILITY,
            promptName: 'Go_Through',
            description: self::DESCRIPTION,
            returnMessage: '#SYNTH_NAME# goes through #TARGET#.',
            scopes: ['npc', 'follower'],
            activated: true,
            parameters: [
                'type' => 'object',
                'properties' => [
                    'target' => [
                        'type' => 'string',
                        'description' => 'The exact name of one offered entrance.',
                    ],
                ],
                'required' => ['target'],
            ],
            receipt: 'action_result',
            confirmation: ActionDeclaration::CONFIRM_NONE,
            cooldownSeconds: 0,
            dispatch: 'plugin_command',
        );
    }

    /**
     * Base action row shape used by prompt/resolver callers.
     *
     * @return list<array<string, mixed>>
     */
    public static function actions(): array
    {
        return [[
            'code' => self::CODE,
            'name' => self::ACTION,
            'summary' => self::SUMMARY,
            'description' => self::DESCRIPTION,
            'arguments' => [
                'target' => 'The exact name of one offered entrance.',
            ],
            'fields' => [
                'target' => self::ALT_TARGET_FIELD,
            ],
        ]];
    }

    /**
     * True when the wire event is an owned flat v2 player turn advertising action.go_through.
     *
     * @param array<string, mixed> $event
     */
    public static function supported(array $event): bool
    {
        return ($event['protocol_version'] ?? 1) === 2
            && ($event['runtime_variant'] ?? '') === 'flat'
            && in_array($event['type'] ?? '', ['input_text', 'input_audio'], true)
            && in_array($event['payload']['control']['mode'] ?? 'STANDARD', ['STANDARD', 'WHISPER', 'CLOSE', 'SHOUT'], true)
            && count(array_diff(['dialogue.turn_ownership', self::CAPABILITY], $event['capabilities'] ?? [])) === 0;
    }

    /**
     * Validates and freezes attested load doors from $source (context payload, event or raw map), sorted nearest first.
     * Any duplicate rid is dropped completely; duplicate names keep only the nearest entrance.
     *
     * @param array<string, mixed> $source
     * @return list<array{rid: string, name: string, distance: float}>
     */
    public static function candidates(array $source, string $ownerRid = '', ?array $context = null): array
    {
        $raw = $source['payload'][self::TARGETS_KEY]
            ?? $source['payload'][self::ALT_TARGETS_KEY]
            ?? $source[self::TARGETS_KEY]
            ?? $source[self::ALT_TARGETS_KEY]
            ?? null;
        if (!is_array($raw) && is_array($context)) {
            $raw = $context['payload'][self::TARGETS_KEY]
                ?? $context['payload'][self::ALT_TARGETS_KEY]
                ?? $context[self::TARGETS_KEY]
                ?? $context[self::ALT_TARGETS_KEY]
                ?? null;
        }
        if (!is_array($raw) && $context === null && function_exists('synth_protocol_current_context')) {
            $db = \Synth\Bootstrap::db() ?? null;
            if (is_object($db) && isset($source['session_id'])) {
                $liveContext = \synth_protocol_current_context($db, $source);
                if (is_array($liveContext)) {
                    $raw = $liveContext['payload'][self::TARGETS_KEY]
                        ?? $liveContext['payload'][self::ALT_TARGETS_KEY]
                        ?? $liveContext[self::TARGETS_KEY]
                        ?? $liveContext[self::ALT_TARGETS_KEY]
                        ?? null;
                }
            }
        }
        if (!is_array($raw) || !array_is_list($raw) || $raw === [] || count($raw) > self::MAX_TARGETS) {
            return [];
        }
        $normalizedOwner = self::normalizeRid($ownerRid);
        $valid = [];
        $ridCounts = [];
        foreach ($raw as $row) {
            $typed = self::typedRow($row, $normalizedOwner);
            if ($typed === null) {
                continue;
            }
            $ridCounts[$typed['rid']] = ($ridCounts[$typed['rid']] ?? 0) + 1;
            $valid[] = $typed;
        }
        // Drop any reference listed more than once (ambiguous attestation).
        $uniqueRids = array_values(array_filter(
            $valid,
            static fn (array $row): bool => ($ridCounts[$row['rid']] ?? 0) === 1
        ));
        usort($uniqueRids, static fn (array $a, array $b): int => ($a['distance'] ?? INF) <=> ($b['distance'] ?? INF));

        // Entrances sharing a case-insensitive name are offered once, as the nearest.
        $seenNames = [];
        $kept = [];
        foreach ($uniqueRids as $row) {
            $key = mb_strtolower($row['name'], 'UTF-8');
            if (isset($seenNames[$key])) {
                continue;
            }
            $seenNames[$key] = true;
            $kept[] = $row;
        }

        return $kept;
    }

    /**
     * Formats the human-readable ways-out sentence appended to the description and first-call summary.
     *
     * @param list<array{rid: string, name: string, distance: float}> $entrances
     */
    public static function listing(array $entrances): string
    {
        $parts = [];
        foreach ($entrances as $entrance) {
            if (is_int($entrance['distance'] ?? null) || is_float($entrance['distance'] ?? null)) {
                $meters = max(1, (int) round($entrance['distance'] / 70.0));
                $parts[] = "{$entrance['name']} ({$meters} m away)";
            } else {
                $parts[] = $entrance['name'];
            }
        }

        return $parts === [] ? '' : 'Ways in and out near you: ' . implode(', ', $parts) . '.';
    }

    /**
     * The unique offered entrance labels, nearest first.
     *
     * @param list<array{rid: string, name: string, distance: float}> $entrances
     * @return list<string>
     */
    public static function labels(array $entrances): array
    {
        $seen = [];
        $labels = [];
        foreach ($entrances as $entrance) {
            $name = $entrance['name'] ?? null;
            if (!is_string($name) || trim($name) === '') {
                continue;
            }
            $folded = mb_strtolower($name, 'UTF-8');
            if (isset($seen[$folded])) {
                continue;
            }
            $seen[$folded] = true;
            $labels[] = $name;
        }

        return $labels;
    }

    /**
     * Attaches the frozen entrances as a closed choice to an action row (naming them in both description and summary).
     *
     * @param array<string, mixed> $row
     * @param list<array{rid: string, name: string, distance: float}> $entrances
     * @return array<string, mixed>
     */
    public static function rowFor(array $row, array $entrances): array
    {
        $labels = self::labels($entrances);
        if ($labels === []) {
            return $row;
        }
        $listing = self::listing($entrances);
        foreach (['description', 'summary'] as $field) {
            if (is_string($row[$field] ?? null)) {
                $row[$field] = rtrim($row[$field]) . ' ' . $listing;
            }
        }
        $encoded = json_encode($labels, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (is_string($row['description'] ?? null)) {
            $row['description'] = rtrim($row['description']) . ' Accepted entrances: ' . $encoded . '.';
        }
        $row['choices'] = $labels;
        if (!isset($row['arguments']) || !is_array($row['arguments'])) {
            $row['arguments'] = [];
        }
        $row['arguments']['target'] = 'Exactly one of: ' . $encoded . '.';
        if (isset($row['parameters']['properties']['target']) && is_array($row['parameters']['properties']['target'])) {
            $row['parameters']['properties']['target']['enum'] = $labels;
            $row['parameters']['properties']['target']['description'] = 'Exactly one of: ' . $encoded . '.';
        }

        return $row;
    }

    /**
     * Picks one offered label by exact case-insensitive trimmed match, or null.
     *
     * @param list<string> $labels
     */
    public static function pickLabel(mixed $value, array $labels): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $trimmed = trim($value);
        if ($trimmed === '') {
            return null;
        }
        foreach ($labels as $label) {
            if (mb_strtolower($label, 'UTF-8') === mb_strtolower($trimmed, 'UTF-8')) {
                return $label;
            }
        }

        return null;
    }

    /**
     * Resolves a reply against the frozen entrances. Only one exact offered label selects; nothing else does.
     *
     * @param array<string, mixed> $reply
     * @param list<array{rid: string, name: string, distance: float}> $entrances
     * @return array{entrance_rid: string}|null
     */
    public static function selection(array $reply, array $entrances): ?array
    {
        $rawTarget = $reply[self::ALT_TARGET_FIELD] ?? $reply[self::TARGET_FIELD] ?? null;
        $label = self::pickLabel($rawTarget, self::labels($entrances));
        if ($label === null) {
            return null;
        }
        foreach ($entrances as $entrance) {
            if ($entrance['name'] === $label) {
                return ['entrance_rid' => $entrance['rid']];
            }
        }

        return null;
    }

    /**
     * The orders ActionResolver::agreedOrder() may pick for a reply that agreed in words only (up to MAX_AGREED).
     *
     * @param list<array{rid: string, name: string, distance: float}> $entrances
     * @return array<string, string> Order id => entrance label, nearest first.
     */
    public static function agreedOrders(array $entrances): array
    {
        $orders = [];
        foreach (array_slice(self::labels($entrances), 0, self::MAX_AGREED) as $index => $label) {
            $orders[self::ACTION . '_' . ($index + 1)] = $label;
        }

        return $orders;
    }

    /**
     * Maps an agreed-order answer back to reply fields: action + target for an entrance id, else the order itself.
     *
     * @param list<array{rid: string, name: string, distance: float}> $entrances
     * @return array<string, string>
     */
    public static function agreedReply(string $order, array $entrances): array
    {
        $label = self::agreedOrders($entrances)[$order] ?? null;

        return $label === null
            ? ['action' => $order]
            : ['action' => self::ACTION, self::TARGET_FIELD => $label, self::ALT_TARGET_FIELD => $label];
    }

    /**
     * Builds the protocol v2 wire arguments for action.go_through (`door` plus optional `door_ref`).
     *
     * @param array<string, mixed> $reply
     * @param list<array{rid: string, name: string, distance: ?float, door_ref?: array{form_id: string, origin_plugin: string}}> $entrances
     * @return array{door: string, door_ref?: array{form_id: string, origin_plugin: string}}|null
     */
    public static function wireArguments(array $reply, array $entrances): ?array
    {
        $rawTarget = $reply[self::ALT_TARGET_FIELD] ?? $reply[self::TARGET_FIELD] ?? null;
        $label = self::pickLabel($rawTarget, self::labels($entrances));
        if ($label === null || strlen($label) > 128) {
            return null;
        }
        foreach ($entrances as $entrance) {
            if ($entrance['name'] === $label) {
                $args = ['door' => $entrance['name']];
                if (isset($entrance['door_ref']) && is_array($entrance['door_ref'])) {
                    $args['door_ref'] = $entrance['door_ref'];
                }

                return $args;
            }
        }

        return null;
    }

    /**
     * Builds the legacy action payload fields.
     *
     * @param array{entrance_rid: string} $selection
     * @return array{go_through: array{entrance_rid: string}}
     */
    public static function result(array $selection): array
    {
        return [self::RESULT_FIELD => ['entrance_rid' => $selection['entrance_rid']]];
    }

    /**
     * True when the fields are either a canonical wire go_through arguments object (`door`, optional `door_ref`)
     * or the legacy `{go_through: {entrance_rid}}` shape naming one canonical 8-hex uppercase runtime ID.
     *
     * @param array<string, mixed> $fields
     */
    public static function isResult(array $fields): bool
    {
        $through = $fields[self::RESULT_FIELD] ?? null;
        if (count($fields) === 1
            && is_array($through)
            && array_keys($through) === ['entrance_rid']
            && is_string($through['entrance_rid'])
            && preg_match('/\A[0-9A-F]{8}\z/', $through['entrance_rid']) === 1
            && $through['entrance_rid'] !== '00000000') {
            return true;
        }
        if (!isset($fields['door']) || !is_string($fields['door'])
            || array_diff(array_keys($fields), ['door', 'door_ref']) !== []) {
            return false;
        }
        $door = self::cleanName($fields['door']);
        if ($door === null || $door !== $fields['door'] || strlen($door) > 128) {
            return false;
        }
        if (array_key_exists('door_ref', $fields)) {
            $ref = $fields['door_ref'];
            if (!is_array($ref)) {
                return false;
            }
            $refKeys = array_keys($ref);
            sort($refKeys);
            if ($refKeys !== ['form_id', 'origin_plugin']
                || !is_string($ref['form_id'])
                || preg_match('/\A0x[0-9A-Fa-f]{8}\z/', $ref['form_id']) !== 1
                || strcasecmp($ref['form_id'], '0x00000000') === 0
                || !is_string($ref['origin_plugin'])
                || strlen($ref['origin_plugin']) > 255
                || preg_match('/\A[^\/\\\\]+\.(?:esm|esp|esl)\z/', $ref['origin_plugin']) !== 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * Receipt shape check for ActionReceipt::covers().
     *
     * @param array<string, mixed> $fields
     */
    public static function coversReceipt(array $fields, string $action): bool
    {
        return ($action === self::ACTION || $action === self::CODE) && self::isResult($fields);
    }

    /**
     * Validates one entrance row: either the legacy {distance, name, rid} shape or the Flat client ways_out shape
     * {name, door_ref: {form_id, origin_plugin}, destination_cell?, destination_worldspace?}.
     *
     * @return array{rid: string, name: string, distance: ?float, door_ref?: array{form_id: string, origin_plugin: string}}|null
     */
    private static function typedRow(mixed $row, string $ownerRid): ?array
    {
        if (!is_array($row)) {
            return null;
        }
        if (array_key_exists('rid', $row)) {
            $keys = array_keys($row);
            sort($keys);
            if ($keys !== ['distance', 'name', 'rid']) {
                return null;
            }
            $rid = $row['rid'];
            if (!is_string($rid) || preg_match('/\A[0-9A-F]{8}\z/', $rid) !== 1
                || $rid === '00000000' || $rid === self::PLAYER_RID || ($ownerRid !== '' && $rid === $ownerRid)) {
                return null;
            }
            $name = self::cleanName($row['name']);
            $distance = $row['distance'];
            if ($name === null || $name !== $row['name']
                || (!is_int($distance) && !is_float($distance))
                || !is_finite((float) $distance)
                || (float) $distance < 0.0 || (float) $distance > self::CANDIDATE_RANGE) {
                return null;
            }

            return ['rid' => $rid, 'name' => $name, 'distance' => (float) $distance];
        }

        // Flat client ways_out shape (protocol/v2/schemas/context.schema.json $defs/way_out).
        $allowedKeys = ['name', 'door_ref', 'destination_cell', 'destination_worldspace'];
        if (!array_key_exists('name', $row) || !array_key_exists('door_ref', $row)
            || array_diff(array_keys($row), $allowedKeys) !== []) {
            return null;
        }
        $name = self::cleanName($row['name']);
        if ($name === null || $name !== $row['name'] || strlen($name) > 128) {
            return null;
        }
        $doorRef = $row['door_ref'];
        if (!is_array($doorRef)) {
            return null;
        }
        $refKeys = array_keys($doorRef);
        sort($refKeys);
        if ($refKeys !== ['form_id', 'origin_plugin']
            || !is_string($doorRef['form_id'])
            || preg_match('/\A0x([0-9A-Fa-f]{8})\z/', $doorRef['form_id'], $match) !== 1) {
            return null;
        }
        $rid = strtoupper($match[1]);
        if ($rid === '00000000' || $rid === self::PLAYER_RID || ($ownerRid !== '' && $rid === $ownerRid)) {
            return null;
        }
        $originPlugin = $doorRef['origin_plugin'];
        if (!is_string($originPlugin) || trim($originPlugin) !== $originPlugin
            || $originPlugin === '' || strlen($originPlugin) > 255
            || preg_match('/\A[^\/\\\\]+\.(?:esm|esp|esl)\z/', $originPlugin) !== 1) {
            return null;
        }
        foreach (['destination_cell', 'destination_worldspace'] as $optionalField) {
            if (array_key_exists($optionalField, $row)) {
                $clean = self::cleanName($row[$optionalField]);
                if ($clean === null || $clean !== $row[$optionalField] || strlen($clean) > 128) {
                    return null;
                }
            }
        }

        return [
            'rid' => $rid,
            'name' => $name,
            'distance' => null,
            'door_ref' => [
                'form_id' => '0x' . $rid,
                'origin_plugin' => $originPlugin,
            ],
        ];
    }

    private static function normalizeRid(string $rid): string
    {
        $rid = strtoupper(trim($rid));
        if (str_starts_with($rid, '0X')) {
            $rid = substr($rid, 2);
        }

        return preg_match('/\A[0-9A-F]{8}\z/', $rid) === 1 ? $rid : '';
    }

    private static function cleanName(mixed $name): ?string
    {
        if (!is_string($name) || !mb_check_encoding($name, 'UTF-8')) {
            return null;
        }
        $clean = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        if ($clean === '' || strlen($clean) > self::MAX_NAME_BYTES
            || preg_match('/[\x{0}-\x{1F}\x{7F}-\x{9F}]/u', $clean) !== 0) {
            return null;
        }

        return $clean;
    }
}
