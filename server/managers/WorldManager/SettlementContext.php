<?php

// The player's settlements (context.settlements.v1): which settlements the player owns and, while the player is inside one,
// its workshop ratings (population, happiness, food, water, defense, beds), as the game read them from the workbench. Pure:
// it validates a context payload's `settlements` block, renders the prompt line and resolves a settlement the player named for
// Send_To_Settlement. Reading the stored context stays with the caller.

declare(strict_types=1);

namespace Synth\Managers\WorldManager;

final class SettlementContext
{
    public const CAPABILITY = 'context.settlements.v1';
    public const ACTION_CAPABILITY = 'action.send_to_settlement';
    public const CODE = 'SendToSettlement';
    public const MAX_OWNED = 64;
    public const MAX_NAME_BYTES = 128;
    /** The ratings of `current`, in wire order, with their upper bounds. */
    private const RATINGS = ['population' => 1000, 'happiness' => 100, 'food' => 10000, 'water' => 10000, 'defense' => 10000, 'beds' => 1000];

    /** True when this v2 event lists the settlements capability (flat or VR). */
    public static function supported(array $event): bool
    {
        return ($event['protocol_version'] ?? 1) === 2 && in_array(self::CAPABILITY, $event['capabilities'] ?? [], true);
    }

    /** True when this flat v2 player turn may send someone to a settlement. */
    public static function actionSupported(array $event): bool
    {
        return self::supported($event) && ($event['runtime_variant'] ?? '') === 'flat'
            && in_array(self::ACTION_CAPABILITY, $event['capabilities'] ?? [], true);
    }

    /**
     * Checks a context payload's `settlements` block exactly as context.schema.json does.
     *
     * @throws \DomainException
     */
    public static function validate(mixed $block): array
    {
        if (!is_array($block) || array_is_list($block) || array_diff(array_keys($block), ['owned', 'current']) !== []
            || !is_array($block['owned'] ?? null) || !array_is_list($block['owned']) || count($block['owned']) > self::MAX_OWNED)
            throw new \DomainException('invalid_settlements');
        foreach ($block['owned'] as $place) {
            if (!self::validPlace($place, [])) throw new \DomainException('invalid_settlements');
        }
        if (array_key_exists('current', $block) && !self::validPlace($block['current'], self::RATINGS))
            throw new \DomainException('invalid_settlements');
        return $block;
    }

    /**
     * The owned settlements of a stored context payload, as {name, form_id, origin_plugin}; empty when absent or malformed.
     *
     * @return list<array{name: string, form_id: string, origin_plugin: string}>
     */
    public static function owned(?array $payload): array
    {
        try {
            $block = self::validate($payload['settlements'] ?? null);
        } catch (\DomainException) {
            return [];
        }
        $owned = [];
        foreach ($block['owned'] as $place) {
            $owned[] = ['name' => $place['name'], 'form_id' => strtoupper(substr($place['location_ref']['form_id'], 2)),
                'origin_plugin' => $place['location_ref']['origin_plugin']];
        }
        return $owned;
    }

    /** One prompt line for the settlement the player is in, or '' when the player is in none of theirs. */
    public static function promptLine(?array $payload): string
    {
        try {
            $block = self::validate($payload['settlements'] ?? null);
        } catch (\DomainException) {
            return '';
        }
        $here = $block['current'] ?? null;
        if (!is_array($here)) return '';
        return sprintf('%s, the player\'s settlement: %d settlers, happiness %d%%, food %d, water %d, defense %d, beds %d.',
            $here['name'], $here['population'], $here['happiness'], $here['food'], $here['water'], $here['defense'], $here['beds']);
    }

    /**
     * Send_To_Settlement's wire arguments for the owned settlement named $name (exact, case-insensitive), or null.
     *
     * @return array{location: string, location_form_id: string, location_origin_plugin: string}|null
     */
    public static function wireArguments(?array $payload, string $name): ?array
    {
        $wanted = mb_strtolower(trim($name), 'UTF-8');
        if ($wanted === '') return null;
        $match = null;
        foreach (self::owned($payload) as $place) {
            if (mb_strtolower($place['name'], 'UTF-8') !== $wanted) continue;
            if ($match !== null) return null;
            $match = $place;
        }
        return $match === null ? null : ['location' => $match['name'], 'location_form_id' => '0x' . $match['form_id'],
            'location_origin_plugin' => $match['origin_plugin']];
    }

    /** The owned settlement names, for the action's description. @return list<string> */
    public static function names(?array $payload): array
    {
        return array_values(array_unique(array_map(static fn (array $place): string => $place['name'], self::owned($payload))));
    }

    /** @param array<string, int> $ratings the required rating fields and their bounds */
    private static function validPlace(mixed $place, array $ratings): bool
    {
        if (!is_array($place) || array_is_list($place)) return false;
        $keys = array_keys($place);
        $expected = array_merge(['name', 'location_ref'], array_keys($ratings));
        sort($keys);
        sort($expected);
        if ($keys !== $expected) return false;
        $name = $place['name'];
        $ref = $place['location_ref'];
        if (!is_string($name) || $name === '' || strlen($name) > self::MAX_NAME_BYTES || !mb_check_encoding($name, 'UTF-8')
            || preg_match('/[\x{0}-\x{1F}\x{7F}]/u', $name) === 1 || !is_array($ref)
            || array_diff(array_keys($ref), ['form_id', 'origin_plugin']) !== [] || count($ref) !== 2
            || !is_string($ref['form_id']) || preg_match('/\A0x[0-9A-Fa-f]{8}\z/', $ref['form_id']) !== 1 || hexdec(substr($ref['form_id'], 2)) === 0
            || !is_string($ref['origin_plugin']) || preg_match('/\A[^\/\\\\]{1,251}\.(esm|esp|esl)\z/', $ref['origin_plugin']) !== 1)
            return false;
        foreach ($ratings as $field => $maximum) {
            if (!is_int($place[$field]) || $place[$field] < 0 || $place[$field] > $maximum) return false;
        }
        return true;
    }
}
