<?php

/**
 * Binds a v2 world_reaction trigger to the world event it comments on.
 *
 * The event must be one this session already stored (WorldEventHistory), of a kind the catalog comments on, at most
 * FRESH_MS old, and this must be the first trigger that claims it. The line is about the stored event only: the
 * client sends nothing but its ID.
 */
declare(strict_types=1);

namespace Synth\Managers\ContextManager;

use RuntimeException;
use Synth\Core\DbManager\Dao\HistoryEventDao;
use Synth\Core\DbManager\Dao\ProtocolEventDao;
use Synth\Managers\Fallout4\PerkDescriptions;
use Synth\Managers\PromptManager\PromptDefaults;

final class WorldEventComment
{
    // The world_events kinds that get a comment; each is a row of EventCommentCatalog.
    public const KINDS = ['downed', 'fast_travel', 'container_exchange', 'item_picked_up', 'furniture_used', 'location_cleared',
        'terminal_hacked', 'lock_picked', 'items_crafted', 'settlement_built', 'items_harvested', 'player_addicted',
        'object_activated', 'player_perk_gained', 'player_illness', 'player_magazine_read', 'player_speech_challenge',
        'weather_radstorm_started'];
    public const FRESH_MS = 60000;

    // High-interest Fallout 4 consumables that warrant companion awareness/reactions (excludes mundane water/food).
    private const CONSUMABLE_PATTERNS = [
        'chem' => '/\b(?:psycho(?:[- ]?jet|buff|tats)?|ultra\s+jet|jet\s+fuel|jet|buff(?:out|jet|tats)|med[- ]?x|(?:berry|grape|orange)?\s*mentats|overdrive|fury|calmex(?:\s+silk)?|day\s+tripper|daddy[- ]?o|x[- ]?cell|mysterious\s+serum|stealth\s+boy)\b/i',
        'rad_aid' => '/\b(?:rad[- ]?away|rad[- ]?x|addictol|fixer)\b/i',
        'medical' => '/\b(?:(?:super\s+)?stimpak|refreshing\s+beverage|antibiotics)\b/i',
        'alcohol' => '/\b(?:whiskey|vodka|bourbon|moonshine|bobrov(?:\'s)?\s+best(?:\s+moonshine)?|dirty\s+wastelander|rum|wine|scotch|gin|tequila|amontillado|firebelly|nuka[- ]?cola\s+dark)\b/i',
    ];

    private const CONSUMABLE_CATEGORY_LABELS = [
        'chem' => 'chem',
        'rad_aid' => 'anti-radiation aid',
        'medical' => 'medical aid',
        'alcohol' => 'strong alcohol',
    ];

    /**
     * The bound comment, or null when the event is unknown, stale, not commented on, already claimed, or the Sole
     * Survivor is not calm and alive now.
     *
     * @param object $db The request's database connection.
     * @param array<string, mixed> $event The admitted world_reaction trigger.
     * @param array<string, mixed> $context synth_protocol_current_context() for it.
     * @return array{event_id: string, kind: string, input_event: array<string, mixed>, text: string}|null
     * @throws RuntimeException When the history read failed.
     */
    public static function bind($db, array $event, array $context): ?array
    {
        $eventId = (string) $event['payload']['event_id'];
        $player = $context['player'];
        $playthrough = (string) $player['playthrough_id'];
        $row = HistoryEventDao::current($db)->worldEventEvidence((string) $event['session_id'], (int) $event['generation'], $playthrough, $eventId);
        if ($row === false) {
            throw new RuntimeException('world_reaction_history_read_failed');
        }
        if ($row === null) {
            return null;
        }
        $party = json_decode((string) $row['party'], true, flags: JSON_THROW_ON_ERROR);
        $input = $party['input_event'] ?? null;
        $kind = is_array($input) ? EventCommentCatalog::canonical($input['kind'] ?? null) : null;
        $identity = array_intersect_key($player, array_flip(['form_id', 'origin_plugin', 'playthrough_id']));
        if (($party['schema'] ?? '') !== 'synth.world.event.v1' || ($party['player'] ?? null) != $identity || !is_array($input)
            || !is_string($kind) || !in_array($kind, self::KINDS, true) || !is_int($party['capture_age_ms'] ?? null)
            || $party['capture_age_ms'] + (float) $row['elapsed_ms'] > self::FRESH_MS || !self::playerCalm($context)) {
            return null;
        }
        $first = ProtocolEventDao::current($db)->firstReactionRequestId((string) $event['session_id'], (int) $event['generation'], $eventId, $playthrough);
        if ($first === false) {
            throw new RuntimeException('world_reaction_claim_read_failed');
        }
        if ($first !== $event['request_id']) {
            return null;
        }

        return ['event_id' => $eventId, 'kind' => $kind, 'input_event' => $input,
            'text' => EventCommentCatalog::fact($kind, self::slots($input, (string) $player['display_name']))];
    }

    /**
     * Classifies a Fallout 4 consumable display name into a reactive category ('chem', 'rad_aid', 'medical', 'alcohol'),
     * or null for mundane food/water/other items that should not trigger companion remarks.
     */
    public static function consumableCategory(string $displayName): ?string
    {
        $clean = trim($displayName);
        if ($clean === '') {
            return null;
        }
        foreach (self::CONSUMABLE_PATTERNS as $category => $pattern) {
            if (preg_match($pattern, $clean) === 1) {
                return $category;
            }
        }

        return null;
    }

    /** Whether a consumed Fallout 4 item is noteworthy enough for a reactive companion comment. */
    public static function isNotableConsumable(string $displayName): bool
    {
        return self::consumableCategory($displayName) !== null;
    }

    /** Human-readable category label for a noteworthy Fallout 4 consumable, or null for mundane food/water. */
    public static function consumableCategoryLabel(string $displayName): ?string
    {
        $category = self::consumableCategory($displayName);

        return $category !== null ? (self::CONSUMABLE_CATEGORY_LABELS[$category] ?? $category) : null;
    }

    /**
     * Filters a list of consumed items (strings or arrays with 'display_name'/'name' and optional 'count') down to
     * high-interest Fallout 4 chems, RadAway/Rad-X, Addictol, Stimpaks, and strong alcohol.
     *
     * @param array<int, mixed> $items
     * @return list<string>
     */
    public static function notableConsumables(array $items): array
    {
        $notable = [];
        $seen = [];
        foreach ($items as $item) {
            if (is_string($item)) {
                $name = trim($item);
                $count = 1;
            } elseif (is_array($item)) {
                $rawName = $item['display_name'] ?? $item['name'] ?? '';
                $name = is_string($rawName) || is_int($rawName) || is_float($rawName) ? trim((string) $rawName) : '';
                $rawCount = $item['count'] ?? 1;
                $count = is_int($rawCount) || is_numeric($rawCount) ? max(1, (int) $rawCount) : 1;
            } else {
                continue;
            }
            if ($name === '' || !self::isNotableConsumable($name)) {
                continue;
            }
            $key = strtolower($name);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $notable[] = $count > 1 ? $name . ' x' . $count : $name;
        }

        return $notable;
    }

    /**
     * Extracts noteworthy consumables from a raw `player_consumed` payload (JSON with items/item/text or plain string).
     *
     * @return list<string>
     */
    public static function notableConsumablesFromPayload(string $rawPayload): array
    {
        $raw = trim($rawPayload);
        if ($raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            $candidates = [];
            if (is_array($decoded['items'] ?? null)) {
                $candidates = array_merge($candidates, $decoded['items']);
            }
            if (is_array($decoded['item'] ?? null) || is_string($decoded['item'] ?? null)) {
                $candidates[] = $decoded['item'];
            }
            if ($candidates !== []) {
                return self::notableConsumables($candidates);
            }
            $rawText = $decoded['text'] ?? '';
            $text = is_string($rawText) ? trim($rawText) : '';

            return $text !== '' ? self::extractNotableFromText($text) : [];
        }

        return self::extractNotableFromText($raw);
    }

    /**
     * Extracts distinct noteworthy consumable names mentioned inside free-form payload text.
     *
     * @return list<string>
     */
    private static function extractNotableFromText(string $text): array
    {
        $found = [];
        $seen = [];
        foreach (self::CONSUMABLE_PATTERNS as $pattern) {
            if (preg_match_all($pattern, $text, $matches) > 0) {
                foreach ($matches[0] as $hit) {
                    $name = trim((string) $hit);
                    $key = strtolower($name);
                    if ($name !== '' && !isset($seen[$key])) {
                        $seen[$key] = true;
                        $found[] = $name;
                    }
                }
            }
        }

        return $found;
    }

    /**
     * Evaluates a consumed-item batch for a reactive companion comment without touching the database.
     * Returns null when the batch contains only mundane food/water, or a structured summary otherwise.
     *
     * @param array<int, mixed> $items
     * @return array{kind: string, items: list<string>, text: string}|null
     */
    public static function evaluateConsumableComment(array $items, string $playerName): ?array
    {
        $notable = self::notableConsumables($items);
        if ($notable === []) {
            return null;
        }
        $safePlayer = trim((string) preg_replace('/[\x00-\x1F\x7F{}|]+/u', ' ', $playerName));
        if ($safePlayer === '') {
            $safePlayer = 'the Sole Survivor';
        }
        $consumed = trim((string) preg_replace('/[\x00-\x1F\x7F{}|]+/u', ' ', self::formatConsumableList($notable)));

        return [
            'kind' => 'player_consumed',
            'items' => $notable,
            'text' => 'You have just watched ' . mb_substr($safePlayer, 0, 80) . ' use ' . mb_substr($consumed, 0, 80) . '.',
        ];
    }

    /**
     * The prompt entry of a bound world comment. $allowed is the chance roll's result (shouldTriggerRPGComment).
     *
     * @param array{kind: string, text: string} $comment
     * @return array{cue: list<string>, player_request: list<string>, extra: array<string, bool>}
     */
    public static function prompt(array $comment, string $template, bool $allowed): array
    {
        return [
            // Event comments run on the whole dialogue prompt (full profile, recollections, scene, and history) with no actions.
            'cue' => [EventCommentCatalog::commentDirective('npc_world_event_comment', $comment['text'], $template)],
            'player_request' => [$comment['text']],
            'extra' => ($allowed ? [] : ['dontuse' => true]) + ['full_dialogue_prompt' => true, 'disable_actions' => true],
        ];
    }

    // The Sole Survivor's own state in the captured context: alive and out of combat.
    private static function playerCalm(array $context): bool
    {
        $player = $context['player'];
        foreach ($context['payload']['actor_states'] ?? [] as $state) {
            $actor = $state['actor'] ?? [];
            if (is_array($actor) && strcasecmp((string) ($actor['form_id'] ?? ''), (string) $player['form_id']) === 0
                && strcasecmp((string) ($actor['origin_plugin'] ?? ''), (string) $player['origin_plugin']) === 0) {
                return ($state['alive'] ?? false) === true && ($state['in_combat'] ?? true) === false;
            }
        }
        return false;
    }

    /** @return array<string, string|int> The catalog slots of one stored world event. */
    private static function slots(array $input, string $playerName): array
    {
        $stacks = static fn (array $stacks): string => implode(', ', array_map(static fn (array $stack): string
            => $stack['display_name'] . ($stack['count'] > 1 ? ' x' . $stack['count'] : ''), $stacks));
        $exchange = [];
        if (($input['given'] ?? []) !== []) {
            $exchange[] = 'gave ' . $stacks($input['given']);
        }
        if (($input['taken'] ?? []) !== []) {
            $exchange[] = 'took ' . $stacks($input['taken']);
        }

        return [
            'player' => $playerName,
            'actor' => $input['actor']['display_name'] ?? '',
            'partner' => $input['actor']['display_name'] ?? '',
            'exchange' => implode('; ', $exchange),
            'item' => isset($input['object']) ? $input['object']['display_name'] . (($input['count'] ?? 1) > 1 ? ' x' . $input['count'] : '') : '',
            'object' => $input['object']['display_name'] ?? '',
            'destination' => $input['destination'] ?? '',
            'target' => isset($input['object']) ? 'the ' . $input['object']['display_name'] : '',
            'terminal' => isset($input['object']) ? 'the ' . $input['object']['display_name'] : '',
            'location' => $input['object']['display_name'] ?? '',
            'station' => isset($input['object']) ? 'the ' . $input['object']['display_name'] : '',
            'crafted' => $stacks($input['items'] ?? []) . (($input['truncated'] ?? false) && isset($input['items']) ? ' and more' : ''),
            'settlement' => $input['object']['display_name'] ?? '',
            'gathered' => $stacks($input['items'] ?? []) . (($input['truncated'] ?? false) && isset($input['items']) ? ' and more' : ''),
            'addiction' => $input['object']['display_name'] ?? '',
            'used' => isset($input['object']) ? 'the ' . $input['object']['display_name'] : '',
            'perk' => isset($input['object']) ? $input['object']['display_name']
                . (($input['rank'] ?? 1) > 1 ? ' (rank ' . $input['rank'] . ')' : '') : '',
            'perk_effect' => isset($input['object'])
                ? PerkDescriptions::describe($input['object']['origin_plugin'], $input['object']['form_id']) ?? '' : '',
            'illness' => $input['object']['display_name'] ?? '',
            'magazine' => $input['object']['display_name'] ?? '',
            'speech' => isset($input['actor'], $input['outcome'])
                ? ($input['outcome'] === 'succeeded' ? 'persuade ' : 'fail to persuade ') . $input['actor']['display_name'] : '',
            'hours' => isset($input['game_hours']) ? self::hours((float) $input['game_hours']) : '',
        ];
    }

    /** @param list<string> $items */
    private static function formatConsumableList(array $items): string
    {
        if ($items === []) {
            return '';
        }
        if (count($items) === 1) {
            return $items[0];
        }
        if (count($items) === 2) {
            return $items[0] . ' and ' . $items[1];
        }
        $last = array_pop($items);

        return implode(', ', $items) . ', and ' . $last;
    }

    // Travel time as words: "about 3.5 hours", or "less than an hour".
    private static function hours(float $hours): string
    {
        if ($hours < 1) {
            return 'less than an hour';
        }
        $text = rtrim(rtrim(number_format($hours, 1, '.', ''), '0'), '.');
        return 'about ' . $text . ' hour' . ($text === '1' ? '' : 's');
    }
}
