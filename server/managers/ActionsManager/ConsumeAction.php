<?php

/**
 * Consume action helpers, including missing-item detection and next-prompt outcome wording (#245).
 *
 * When a dialogue reply asks the NPC to consume an item that the NPC does not carry in its observed inventory,
 * missingItem() keeps only a short plain item name (never a FormID, never unsafe text, and never when any
 * offered consumable shares a 3+ letter word with it). The server refuses the impossible Consume action,
 * records a refused ActionReceipt ('item_missing') for the next prompt's <action_outcomes>, and optionally
 * attaches action_feedback/action_feedback_item for clients that advertise 'action.consume_feedback.v1'.
 */
declare(strict_types=1);

namespace Synth\Managers\ActionsManager;

final class ConsumeAction
{
    public const ACTION = 'consume';
    public const CODE = 'Consume';

    /** The action_feedback code on the reply's closing line when the named item is not carried. */
    public const FEEDBACK = 'item_missing';

    /** The closing-line field beside FEEDBACK: the item name the game shows in its notice. */
    public const FEEDBACK_ITEM_FIELD = 'action_feedback_item';

    /** Client capability for showing the closing-line item_missing HUD notice. */
    public const FEEDBACK_CAPABILITY = 'action.consume_feedback.v1';

    /** ActionReceipt refusal reason recorded for the next prompt's <action_outcomes>. */
    public const RECEIPT_REASON_NOT_CARRIED = 'item_missing';

    /** The longest missing item name kept. The game refuses a longer one. */
    public const MAX_MISSING_ITEM_BYTES = 40;

    /** A plain item name: letters, digits, spaces, apostrophes, hyphens and periods. */
    private const MISSING_ITEM_PATTERN = "/\A[\p{L}\p{N}][\p{L}\p{N} '.\-]*\z/u";

    /** Ends the unfulfilled intent of a missing item, after "consume: <item>". */
    private const MISSING_INTENT_SUFFIX = ' (not carried)';

    /** Fallout 4 ALCH (ingestible: food, drink, chems, aid) form type. */
    private const FO4_FORM_TYPE_ALCH = 47;

    /**
     * Extracts offered consumable forms from a captured actor state or inventory payload.
     *
     * Accepts either SYNTH v2 actor_states entries (`inventory` with `display_name`, `form_id`, `form_type`)
     * or normalized form lists (`items` with `name`, `base_rid`, `consume_kind`).
     *
     * @param array<string, mixed>|null $source
     * @return list<array{base_rid: string, base_plugin: string, consume_kind: string, name: string}>
     */
    public static function offeredForms(?array $source): array
    {
        if (!is_array($source)) {
            return [];
        }
        $rows = is_array($source['inventory'] ?? null)
            ? $source['inventory']
            : (is_array($source['items'] ?? null) ? $source['items'] : []);
        $forms = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $count = isset($row['count']) && is_numeric($row['count']) ? (int) $row['count'] : 1;
            if ($count <= 0) {
                continue;
            }
            $name = trim((string) ($row['display_name'] ?? $row['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $formType = isset($row['form_type']) && is_numeric($row['form_type']) ? (int) $row['form_type'] : null;
            $consumeKind = is_string($row['consume_kind'] ?? null) ? trim($row['consume_kind']) : '';
            if ($formType !== null && $formType !== self::FO4_FORM_TYPE_ALCH && $consumeKind === '') {
                continue;
            }
            $rawId = (string) ($row['base_rid'] ?? $row['form_id'] ?? '');
            $forms[] = [
                'base_rid' => strtoupper((string) preg_replace('/^0x/i', '', trim($rawId))),
                'base_plugin' => (string) ($row['base_plugin'] ?? $row['origin_plugin'] ?? ''),
                'consume_kind' => $consumeKind !== '' ? $consumeKind : 'aid',
                'name' => $name,
            ];
        }

        return $forms;
    }

    /**
     * Returns the item a consume request named when the NPC carries nothing like it, or null.
     *
     * Keeps only a short plain name (MISSING_ITEM_PATTERN, MAX_MISSING_ITEM_BYTES), never a base FormID,
     * and returns null when any offered form shares a word of three or more letters with it (because then
     * the NPC may carry it and the action was declined for another reason).
     *
     * @param list<array{base_rid?: string, base_plugin?: string, consume_kind?: string, name: string}> $forms
     */
    public static function missingItem(mixed $named, array $forms): ?string
    {
        if (!is_string($named) || self::baseRidIn($named) !== null) {
            return null;
        }
        $name = trim(preg_replace('/\s+/u', ' ', $named) ?? '');
        if ($name === '' || strlen($name) > self::MAX_MISSING_ITEM_BYTES || preg_match(self::MISSING_ITEM_PATTERN, $name) !== 1) {
            return null;
        }
        $words = static fn (string $text): array => array_filter(
            preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text, 'UTF-8')) ?: [],
            static fn (string $word): bool => mb_strlen($word, 'UTF-8') >= 3
        );
        $namedWords = $words($name);
        foreach ($forms as $form) {
            if (array_intersect($namedWords, $words((string) ($form['name'] ?? ''))) !== []) {
                return null;
            }
        }

        return $name;
    }

    /** The unfulfilled intent stored for a missing item, read back by missingIntentItem(). */
    public static function missingIntent(string $item): string
    {
        return self::ACTION . ': ' . $item . self::MISSING_INTENT_SUFFIX;
    }

    /** The item of an intent missingIntent() wrote, or null for any other intent. */
    public static function missingIntentItem(string $intent): ?string
    {
        $prefix = self::ACTION . ': ';
        if (!str_starts_with($intent, $prefix) || !str_ends_with($intent, self::MISSING_INTENT_SUFFIX)) {
            return null;
        }
        $item = substr($intent, strlen($prefix), -strlen(self::MISSING_INTENT_SUFFIX));

        return self::missingItem($item, []);
    }

    /** Prompt outcome sentence telling the NPC it does not carry the missing item. */
    public static function promptOutcomeLine(string $item): string
    {
        return 'You meant to consume ' . $item . ', but you carry none: you have no ' . $item . ' left.';
    }

    /** Reads one exact base FormID from $text, or null when $text is not a FormID. */
    public static function baseRidIn(string $text): ?string
    {
        if (preg_match('/\A(?:0x)?([0-9a-f]{8})\z/i', trim($text), $match) === 1) {
            return strtoupper($match[1]);
        }

        return null;
    }
}
