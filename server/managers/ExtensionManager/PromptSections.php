<?php

declare(strict_types=1);

namespace Synth\Managers\ExtensionManager;

// Extension text is escaped before rendering. The dialogue builder inserts it by core section key
// after history so the first system message stays cacheable.
final class PromptSections
{
    // Core prompt sections an extension section may anchor after.
    public const ANCHORS = [
        'world',
        'character',
        'inventory',
        'knowledge',
        'memories',
        'rumors',
        'general_instructions',
        'available_actions_list',
        'nearby_actors',
        'nearby_creatures',
        'nearby_items',
        'adventuring_party',
        'points_of_interest',
    ];

    // Anchors that live in SYNTH's immutable static cacheable prompt prefix (messages[0]).
    // When withExtensionSections() operates on the post-history volatile core section map (where these keys are
    // intentionally absent to preserve prompt-cache prefix hits), sections anchored here are placed at the start
    // of the volatile section map instead of mutating messages[0].
    private const STATIC_HEAD_ANCHORS = [
        'character',
        'inventory',
    ];

    // Core prompt section tags that extensions may never claim or overwrite.
    public const RESERVED_TAGS = [
        'roleplay_instructions',
        'shared_roleplay_guidance',
        'player_background',
        'player_identity',
        'standing_orders',
        'quest_journal',
        'letter_correspondence',
        'scene_notes',
        'inventory',
        'character',
        'world',
        'player_condition',
        'knowledge',
        'memories',
        'rumors',
        'first_meeting',
        'general_instructions',
        'available_actions_list',
        'nearby_actors',
        'nearby_creatures',
        'nearby_items',
        'in_sight',
        'adventuring_party',
        'points_of_interest',
        'history_timestamps',
        'context_guidance',
        'player_character',
        'group',
        'middle_term_memory',
        'activity',
        'condition',
        'scene_observation',
        'visual_context',
        'fallout_context',
        'world_state',
        'nearby_actor_states',
        'nearby_audience_observation',
        'current_observed_equipment',
        'character_form_context',
        'latest_diary_entry',
        'quest_knowledge',
        'shared_notes',
        'recent_reads',
        'volatile_character',
        'combat',
        'group_descriptions',
        'actors_nearby',
        'nearby_observations',
        'plugin_injections',
    ];

    public const TAG_PATTERN = '/^[a-z][a-z0-9_]{0,40}$/D';

    /**
     * Tells whether a section tag name is reserved by core prompt rendering.
     *
     * @param list<string> $extraReserved
     */
    public static function isReservedTag(string $tag, array $extraReserved = []): bool
    {
        return in_array($tag, self::RESERVED_TAGS, true) || in_array($tag, $extraReserved, true);
    }

    /**
     * Tells whether a tag name is a valid anchor core section.
     */
    public static function isValidAnchor(string $anchor): bool
    {
        return in_array($anchor, self::ANCHORS, true);
    }

    /**
     * Normalizes a single extension section entry into ['after' => ?string, 'lines' => list<string>], or null when invalid.
     *
     * Strictly accepts only two shapes:
     * 1. Anchored: ['after' => validAnchor, 'lines' => list<string>] — both keys required.
     * 2. Unanchored legacy list (SYNTH API 1.0-1.4, used by shipped extensions/talk-awareness): list<string>,
     *    appended cleanly after the volatile core sections.
     *
     * @return array{after: ?string, lines: list<string>}|null
     */
    public static function normalizeEntry(mixed $entry): ?array
    {
        if (!is_array($entry)) {
            return null;
        }
        if (array_is_list($entry)) {
            foreach ($entry as $line) {
                if (!is_string($line)) {
                    return null;
                }
            }
            return ['after' => null, 'lines' => $entry];
        }
        if (count($entry) !== 2 || !array_key_exists('after', $entry) || !array_key_exists('lines', $entry)) {
            return null;
        }
        $after = $entry['after'];
        $lines = $entry['lines'];
        if (!is_string($after) || !self::isValidAnchor($after)) {
            return null;
        }
        if (!is_array($lines) || !array_is_list($lines)) {
            return null;
        }
        foreach ($lines as $line) {
            if (!is_string($line)) {
                return null;
            }
        }

        return ['after' => $after, 'lines' => $lines];
    }

    /**
     * Escapes text so extension data cannot close or open XML prompt sections.
     */
    public static function escape(string $text): string
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", $text);
        return htmlspecialchars($normalized, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Wraps escaped lines in an XML section, or returns '' when nothing remains after trimming.
     */
    public static function section(string $tag, string $content): string
    {
        return trim($content) === '' ? '' : "<{$tag}>\n{$content}\n</{$tag}>";
    }

    /**
     * Formats an XML section as Markdown when $markdown is true, escaping leading '#' on data lines
     * so extension text cannot forge headings or leak across sections while keeping '<' and '>' escaped.
     */
    public static function formatSection(string $tag, string $section, bool $markdown): string
    {
        $start = "<{$tag}>\n";
        $end = "\n</{$tag}>";
        if (!$markdown || !str_starts_with($section, $start) || !str_ends_with($section, $end)) {
            return $section;
        }
        $label = static fn (string $name): string => ucfirst(str_replace(['_', '-'], ' ', $name));
        $lines = [];
        foreach (explode("\n", substr($section, strlen($start), -strlen($end))) as $line) {
            $lines[] = (string) preg_replace('~^(\s*)#~', '$1\\#', $line);
        }

        return '## ' . $label($tag) . "\n" . str_replace(['&apos;', '&quot;'], ["'", '"'], implode("\n", $lines));
    }

    /**
     * Renders one validated extension section, returning '' when empty or reserved.
     *
     * @param list<string> $lines
     * @param list<string> $reserved
     */
    public static function renderOne(string $name, array $lines, array $reserved = [], bool $markdown = false): string
    {
        if (preg_match(self::TAG_PATTERN, $name) !== 1 || self::isReservedTag($name, $reserved)) {
            return '';
        }
        $escaped = implode("\n", array_map(self::escape(...), array_filter($lines, 'is_string')));
        $xml = self::section($name, $escaped);
        if ($xml === '') {
            return '';
        }

        return self::formatSection($name, $xml, $markdown);
    }

    /**
     * Inserts validated extension sections into an ordered map of core prompt sections by exact section key.
     *
     * Never scans rendered prompt text for tags or headings. Each anchored extension section is inserted
     * immediately after its anchor key when that key exists in $system. When $system holds only the volatile
     * core sections (because static-head sections such as `character` and `inventory` stay in the immutable
     * cacheable `messages[0]` prefix), sections anchored to STATIC_HEAD_ANCHORS are placed at the start of
     * the returned volatile map instead of mutating `messages[0]`. Legacy unanchored `list<string>` entries
     * are appended at the end. Short prompts without a core map accept all validated sections.
     *
     * No extension section may take a core section key already present in $system or any tag in $reserved.
     *
     * @param array<string, string> $system Rendered core sections keyed by tag, in prompt order.
     * @param array<string, mixed> $extensionSections Map of section name => list<string> or ['after' => anchor, 'lines' => list<string>].
     * @param list<string> $reserved Additional section tags extensions may not take.
     * @return array<string, string>
     */
    public static function withExtensionSections(
        array $system,
        array $extensionSections,
        array $reserved = [],
        bool $markdown = false
    ): array {
        if ($extensionSections === []) {
            return $system;
        }

        $leading = [];
        $anchored = [];
        $trailing = [];
        foreach ($extensionSections as $name => $raw) {
            if (!is_string($name) || preg_match(self::TAG_PATTERN, $name) !== 1) {
                continue;
            }
            if (array_key_exists($name, $system) || self::isReservedTag($name, $reserved)) {
                continue;
            }
            $entry = self::normalizeEntry($raw);
            if ($entry === null) {
                continue;
            }
            $rendered = self::renderOne($name, $entry['lines'], $reserved, $markdown);
            if ($rendered === '') {
                continue;
            }
            $after = $entry['after'];
            if ($after !== null && array_key_exists($after, $system)) {
                $anchored[$after][] = ['name' => $name, 'rendered' => $rendered];
            } elseif ($after !== null && in_array($after, self::STATIC_HEAD_ANCHORS, true)) {
                $leading[] = ['name' => $name, 'rendered' => $rendered];
            } elseif ($after === null || $system === []) {
                $trailing[] = ['name' => $name, 'rendered' => $rendered];
            }
        }

        if ($leading === [] && $anchored === [] && $trailing === []) {
            return $system;
        }

        $result = [];
        foreach ($leading as $item) {
            $result['extension:' . $item['name']] = $item['rendered'];
        }
        foreach ($system as $tag => $content) {
            $result[$tag] = $content;
            foreach ($anchored[$tag] ?? [] as $item) {
                $result['extension:' . $item['name']] = $item['rendered'];
            }
        }
        foreach ($trailing as $item) {
            $result['extension:' . $item['name']] = $item['rendered'];
        }

        return $result;
    }

    /**
     * Renders extension sections one after another, separated by blank lines, omitting empty or reserved sections.
     *
     * @param array<string, mixed> $extensionSections
     * @param list<string> $reserved
     */
    public static function renderBlock(array $extensionSections, array $reserved = [], bool $markdown = false): string
    {
        return implode("\n\n", self::withExtensionSections([], $extensionSections, $reserved, $markdown));
    }

    /**
     * Injects rendered extension sections into a built message list without scanning prompt text or mutating messages[0].
     *
     * Used for short/native prompts that have no keyed core section map:
     * when a post-history volatile system message exists (role === 'system' at index > 0), the rendered extension block
     * is appended cleanly to it; otherwise a dedicated system message is spliced right before the final message (or
     * appended after messages[0] when the list has only one system message).
     *
     * @param list<array<string, mixed>> $messages
     * @param array<string, mixed> $extensionSections
     * @param list<string> $reserved
     * @return list<array<string, mixed>>
     */
    public static function injectIntoMessages(
        array $messages,
        array $extensionSections,
        array $reserved = [],
        bool $markdown = false
    ): array {
        if ($messages === [] || $extensionSections === []) {
            return $messages;
        }

        $block = self::renderBlock($extensionSections, $reserved, $markdown);
        if ($block === '') {
            return $messages;
        }

        $volatileIndex = null;
        for ($i = count($messages) - 1; $i >= 1; $i--) {
            if (($messages[$i]['role'] ?? null) === 'system' && is_string($messages[$i]['content'] ?? null)) {
                $volatileIndex = $i;
                break;
            }
        }

        if ($volatileIndex !== null) {
            $existing = trim($messages[$volatileIndex]['content']);
            $messages[$volatileIndex]['content'] = $existing === '' ? $block : $existing . "\n\n" . $block;
            return $messages;
        }

        $extensionMessage = ['role' => 'system', 'content' => $block];
        if (count($messages) === 1 && ($messages[0]['role'] ?? null) === 'system') {
            $messages[] = $extensionMessage;
            return $messages;
        }

        array_splice($messages, count($messages) - 1, 0, [$extensionMessage]);
        return $messages;
    }
}
