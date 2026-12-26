<?php

declare(strict_types=1);

namespace Synth\Managers\ExtensionManager;

// Section-based rendering boundary for extension prompt sections.
// Escapes every line, omits empty sections, refuses core/reserved section tag collisions,
// and places rendered sections at volatile section boundaries without mutating static cacheable prompt heads.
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

    // Anchors that belong to the static cacheable prompt prefix; volatile injection places sections anchored to
    // these at the start of the post-history volatile system message instead of mutating messages[0].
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
    ];

    // Markdown heading labels produced by synthFormatPromptHeadSection() for anchor tags.
    private const MARKDOWN_HEADING_TITLES = [
        'available_actions_list' => 'Available Actions',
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
     * Accepts either a plain list of text lines or ['lines' => list<string>, 'after' => anchor].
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
        if (array_diff(array_keys($entry), ['after', 'lines']) !== []) {
            return null;
        }
        $lines = $entry['lines'] ?? null;
        if (!is_array($lines) || !array_is_list($lines)) {
            return null;
        }
        foreach ($lines as $line) {
            if (!is_string($line)) {
                return null;
            }
        }
        $after = $entry['after'] ?? null;
        if ($after !== null && (!is_string($after) || !self::isValidAnchor($after))) {
            return null;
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
     * Inserts validated extension sections into an ordered map of core prompt sections by tag.
     *
     * Each extension section is placed immediately after its anchor tag (or appended at the end when unanchored
     * or when its anchor is absent). No extension section may take a core section tag or any tag in $reserved.
     *
     * @param array<string, string> $system Rendered core sections keyed by tag, in prompt order.
     * @param array<string, mixed> $extensionSections Map of section name => lines or ['after' => tag, 'lines' => lines].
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
            } else {
                $trailing[] = ['name' => $name, 'rendered' => $rendered];
            }
        }

        if ($anchored === [] && $trailing === []) {
            return $system;
        }

        $result = [];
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
        $written = [];
        foreach ($extensionSections as $name => $raw) {
            if (!is_string($name)) {
                continue;
            }
            $entry = self::normalizeEntry($raw);
            if ($entry === null) {
                continue;
            }
            $rendered = self::renderOne($name, $entry['lines'], $reserved, $markdown);
            if ($rendered !== '') {
                $written[] = $rendered;
            }
        }

        return implode("\n\n", $written);
    }

    /**
     * Renders and inserts extension sections at the exact section boundary inside volatile system prompt content.
     *
     * Sections anchored to a volatile core section present in $volatileContent are placed immediately after that
     * section boundary. Sections anchored to static-head tags are placed at the start of the volatile content
     * (never mutating the static cacheable prompt head). Unanchored sections are appended cleanly after a blank line.
     *
     * @param array<string, mixed> $extensionSections
     * @param list<string> $reserved
     */
    public static function injectIntoVolatileContent(
        string $volatileContent,
        array $extensionSections,
        array $reserved = [],
        bool $markdown = false
    ): string {
        if ($extensionSections === []) {
            return $volatileContent;
        }

        $leading = [];
        $anchored = [];
        $trailing = [];
        foreach ($extensionSections as $name => $raw) {
            if (!is_string($name)) {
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
            if ($after !== null && in_array($after, self::STATIC_HEAD_ANCHORS, true)) {
                $leading[] = $rendered;
            } elseif ($after !== null) {
                $anchored[$after][] = $rendered;
            } else {
                $trailing[] = $rendered;
            }
        }

        if ($leading === [] && $anchored === [] && $trailing === []) {
            return $volatileContent;
        }

        $content = trim(str_replace(["\r\n", "\r"], "\n", $volatileContent));
        if ($content === '') {
            $all = [...$leading];
            foreach ($anchored as $group) {
                foreach ($group as $item) {
                    $all[] = $item;
                }
            }
            foreach ($trailing as $item) {
                $all[] = $item;
            }
            return implode("\n\n", $all);
        }

        foreach ($anchored as $anchor => $group) {
            $block = implode("\n\n", $group);
            $inserted = self::insertAfterAnchorInText($content, $anchor, $block);
            if ($inserted !== null) {
                $content = $inserted;
            } else {
                $trailing[] = $block;
            }
        }

        $parts = [];
        if ($leading !== []) {
            $parts[] = implode("\n\n", $leading);
        }
        $parts[] = $content;
        if ($trailing !== []) {
            $parts[] = implode("\n\n", $trailing);
        }

        return implode("\n\n", $parts);
    }

    /**
     * Injects rendered extension sections into a built message list without mutating messages[0].
     *
     * When a post-history volatile system message exists (role === 'system' at index > 0), sections are placed at its
     * section boundary. Otherwise a separate system message is spliced right before the final message (or appended
     * after messages[0] when the list has only one system message), keeping the static cacheable prompt head intact.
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

        $volatileIndex = null;
        for ($i = count($messages) - 1; $i >= 1; $i--) {
            if (($messages[$i]['role'] ?? null) === 'system' && is_string($messages[$i]['content'] ?? null)) {
                $volatileIndex = $i;
                break;
            }
        }

        if ($volatileIndex !== null) {
            $updated = self::injectIntoVolatileContent(
                $messages[$volatileIndex]['content'],
                $extensionSections,
                $reserved,
                $markdown
            );
            if ($updated !== $messages[$volatileIndex]['content']) {
                $messages[$volatileIndex]['content'] = $updated;
            }
            return $messages;
        }

        $block = self::injectIntoVolatileContent('', $extensionSections, $reserved, $markdown);
        if ($block === '') {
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

    /**
     * Inserts $block right after the XML closing tag or Markdown section boundary of $anchor in $content.
     * Returns null when $anchor is not present in $content.
     */
    private static function insertAfterAnchorInText(string $content, string $anchor, string $block): ?string
    {
        $closeTag = "</{$anchor}>";
        $closePos = strpos($content, $closeTag);
        if ($closePos !== false) {
            $afterPos = $closePos + strlen($closeTag);
            $before = rtrim(substr($content, 0, $afterPos));
            $rest = ltrim(substr($content, $afterPos));
            return $rest === ''
                ? $before . "\n\n" . $block
                : $before . "\n\n" . $block . "\n\n" . $rest;
        }

        $headingTitle = self::MARKDOWN_HEADING_TITLES[$anchor]
            ?? ucwords(str_replace(['_', '-'], ' ', strtolower($anchor)));
        $headingPattern = '/^#\s+' . preg_quote($headingTitle, '/') . '[ \t]*$/im';
        if (preg_match($headingPattern, $content, $match, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }

        $sectionStart = $match[0][1] + strlen($match[0][0]);
        if (preg_match('/\n#\s+/', $content, $nextHeading, PREG_OFFSET_CAPTURE, $sectionStart) === 1) {
            $insertAt = $nextHeading[0][1];
            $before = rtrim(substr($content, 0, $insertAt));
            $rest = ltrim(substr($content, $insertAt));
            return $before . "\n\n" . $block . "\n\n" . $rest;
        }

        return rtrim($content) . "\n\n" . $block;
    }
}
