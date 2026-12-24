<?php

/**
 * Turns one NPC's stored SYNTH context events and diary entries into the ordered items SentimentEngine evaluates.
 *
 * Phase 1 covers NPC -> player:
 * - Dialogue chain (rows sharing chain_id with >= 1 NPC -> player line): evaluated together, other lines as context.
 * - Private reflection (bgl.thought or written diary entry mentioning the player).
 * - Combat start (npc.action combat_start, NPC actor, player target).
 * - Transfer (trade or Caps transfer between NPC and player; no model call, records Transactional evidence).
 *
 * A chain is evaluated only once its last line is at least SETTLE_SECONDS (120s) old. The first unsettled chain
 * stops emission so nothing later is evaluated out of chronological order.
 */
declare(strict_types=1);

namespace Synth\Managers\SentimentManager;

final class SentimentSources
{
    public const SETTLE_SECONDS = 120;
    public const CHAIN_CONTEXT_LINES = 24;
    /** Fallout 4 Bottlecap FormID (0x0000000F). */
    public const CAPS_FORM_ID = '0000000F';

    /** Generic player phrases substituted with the save's player name. */
    public const GENERIC_PLAYER_WORDS = '/(?<![\p{L}\p{N}])(?:the\s+player(?:\s+character)?|the\s+sole\s+survivor)(?![\p{L}\p{N}])/iu';

    /**
     * @param int $npcId The NPC whose feelings are evaluated (core_npc.id).
     * @param string $npcName Display name of the NPC.
     * @param string $playerName Display name of the player.
     * @param string $playerMatchName Known player name for this save, or '' when unknown.
     */
    public function __construct(
        private readonly int $npcId,
        private readonly string $npcName,
        private readonly string $playerName,
        private readonly string $playerMatchName,
        private readonly ?int $actorIdentityId = null,
    ) {
    }

    /**
     * Returns items in chronological order, each carrying its cursor, stopping before the first unsettled chain.
     *
     * @param list<array<string, mixed>> $events Rows from NpcSentimentDao::findSentimentSources(), oldest first.
     * @param list<array<string, mixed>> $diaries Rows from NpcSentimentDao::findWrittenDiariesAfter(), oldest first.
     * @return list<array<string, mixed>>
     */
    public function items(array $events, array $diaries, int $now): array
    {
        $chains = [];
        $items = [];
        foreach ($events as $row) {
            $kind = $this->kindOf($row);
            if ($kind === 'line') {
                $line = $this->line($row);
                if ($line === null) {
                    $items[] = ['kind' => 'skip', 'events' => [$row]];
                    continue;
                }
                $chainKey = $row['chain_id'] ?? ('event:' . $row['id']);
                if (!isset($chains[$chainKey])) {
                    $chains[$chainKey] = count($items);
                    $items[] = ['kind' => 'chain', 'lines' => [], 'events' => []];
                }
                $item = &$items[$chains[$chainKey]];
                $item['lines'][] = $line;
                $item['events'][] = $row;
                unset($item);
                continue;
            }
            $item = match ($kind) {
                'thought' => $this->thought($row),
                'combat' => $this->combat($row),
                'transfer' => $this->transfer($row),
                default => null,
            };
            $items[] = $item ?? ['kind' => 'skip'];
            $items[array_key_last($items)]['events'] = [$row];
        }

        $ordered = [];
        foreach ($items as $item) {
            $last = $item['events'][array_key_last($item['events'])];
            if ($item['kind'] === 'chain') {
                $recordedAt = strtotime((string) ($last['recorded_at'] ?? ''));
                if ($recordedAt !== false && $now - $recordedAt < self::SETTLE_SECONDS) {
                    $first = $item['events'][0];
                    $ordered[] = [
                        'kind' => 'wait',
                        'gamets' => (int) $first['gamets'],
                        'gametm' => (int) ($first['gametm'] ?? 0),
                        'order' => (int) $first['id'],
                    ];
                    break;
                }
            }
            $ordered[] = $item + [
                'gamets' => (int) $last['gamets'],
                'gametm' => (int) ($last['gametm'] ?? 0),
                'order' => (int) $last['id'],
                'cursor' => [
                    'type' => 'event',
                    'id' => (int) $last['id'],
                    'gamets' => (int) $last['gamets'],
                    'gametm' => (int) ($last['gametm'] ?? 0),
                ],
            ];
        }

        foreach ($diaries as $diary) {
            $ordered[] = [
                'kind' => $this->mentionsPlayer((string) $diary['text']) ? 'reflection' : 'skip',
                'thought' => false,
                'text' => $this->named(trim((string) $diary['text'])),
                'gamets' => (int) $diary['gamets'],
                'gametm' => (int) ($diary['gametm'] ?? 0),
                'order' => (int) $diary['id'],
                'id' => (int) $diary['id'],
                'cursor' => [
                    'type' => 'diary',
                    'id' => (int) $diary['id'],
                    'gamets' => (int) $diary['gamets'],
                    'gametm' => (int) ($diary['gametm'] ?? 0),
                ],
            ];
        }

        usort($ordered, static fn (array $a, array $b): int => [
            $a['gamets'],
            $a['gametm'],
            isset($a['cursor']) && $a['cursor']['type'] === 'diary',
            $a['order'],
        ] <=> [
            $b['gamets'],
            $b['gametm'],
            isset($b['cursor']) && $b['cursor']['type'] === 'diary',
            $b['order'],
        ]);

        $result = [];
        foreach ($ordered as $item) {
            if ($item['kind'] === 'wait') {
                break;
            }
            unset($item['events'], $item['order']);
            $result[] = $item;
        }

        return $result;
    }

    /**
     * Extracts the evaluation input of a chain item: combined NPC -> player lines plus context lines.
     *
     * @param array<string, mixed> $item
     * @return array{text: string, history: list<array<string, mixed>>, mood: ?string, intensity: ?string, context: string}|null
     */
    public static function chainInput(array $item): ?array
    {
        $evaluated = array_values(array_filter(
            $item['lines'] ?? [],
            static fn (array $line): bool => ($line['to_player'] ?? false) && ($line['by_npc'] ?? false)
        ));
        if ($evaluated === []) {
            return null;
        }
        $history = [];
        foreach ($item['lines'] as $line) {
            if (!(($line['to_player'] ?? false) && ($line['by_npc'] ?? false))) {
                $history[] = [
                    'speaker' => $line['speaker'],
                    'listener' => $line['listener'],
                    'text' => $line['text'],
                    'mood' => $line['mood'],
                ];
            }
        }
        $mood = null;
        $intensity = null;
        foreach ($evaluated as $line) {
            if ($line['mood'] !== null) {
                $mood = $line['mood'];
                $intensity = $line['intensity'];
            }
        }
        $contexts = array_values(array_unique(array_column($evaluated, 'context')));

        return [
            'text' => implode("\n", array_column($evaluated, 'text')),
            'history' => array_slice($history, -self::CHAIN_CONTEXT_LINES),
            'mood' => $mood,
            'intensity' => $intensity,
            'context' => implode(' ', $contexts),
        ];
    }

    /**
     * Substitutes generic player words ("the player", "the sole survivor") with $playerName when known.
     */
    public static function substitutePlayerName(string $text, string $playerName): string
    {
        $playerName = trim($playerName);
        if ($playerName === '') {
            return $text;
        }

        return (string) preg_replace(self::GENERIC_PLAYER_WORDS, $playerName, $text);
    }

    /**
     * Classifies a normalized event row into line, thought, combat, transfer, or skip.
     *
     * @param array<string, mixed> $row
     */
    private function kindOf(array $row): string
    {
        $type = (string) ($row['event_type'] ?? '');
        $payload = is_array($row['payload'] ?? null) ? $row['payload'] : [];

        return match ($type) {
            'dialogue', 'menu_dialogue', 'bgl.conversation', 'chat', 'inputtext', 'inputtext_s', 'rechat' => 'line',
            'bgl.thought' => 'thought',
            'npc.action' => match ($payload['action'] ?? null) {
                'combat_start' => 'combat',
                'items_transferred' => 'transfer',
                default => 'skip',
            },
            'world_event' => match ($payload['kind'] ?? null) {
                'container_exchange', 'items_transferred' => 'transfer',
                'combat_start' => 'combat',
                default => 'skip',
            },
            default => 'skip',
        };
    }

    /**
     * Extracts a normalized spoken line, supporting both structured characters_present and SYNTH data text.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>|null
     */
    private function line(array $row): ?array
    {
        $payload = is_array($row['payload'] ?? null) ? $row['payload'] : [];
        $present = is_array($row['characters_present'] ?? null) ? $row['characters_present'] : [];
        $text = trim((string) ($payload['text'] ?? ''));
        $speaker = $this->side($present, 'speaker');
        $listener = $this->side($present, 'listener');
        $speakerLabel = trim((string) ($payload['speaker_name'] ?? ''));
        $listenerLabel = trim((string) ($payload['listener_name'] ?? ''));

        // Fallback parsing for native SYNTH core_context_event chat/inputtext rows ("Name: line").
        if ($text === '' && is_string($row['data'] ?? null) && trim($row['data']) !== '') {
            $raw = trim($row['data']);
            if (preg_match('/^([^:]{1,80}):\s*(.+)$/su', $raw, $m) === 1) {
                $parsedSpeaker = trim($m[1]);
                $text = trim($m[2]);
                if ($speakerLabel === '') {
                    $speakerLabel = $parsedSpeaker;
                }
                if ($speaker === null) {
                    if (strcasecmp($parsedSpeaker, $this->npcName) === 0) {
                        $speaker = $this->npcId;
                    } elseif ($this->isPlayerName($parsedSpeaker) || in_array($row['event_type'], ['inputtext', 'inputtext_s'], true)) {
                        $speaker = 'player';
                    }
                }
                if ($listener === null) {
                    if ($speaker === $this->npcId) {
                        $listener = 'player';
                    } elseif ($speaker === 'player') {
                        $listener = $this->npcId;
                    }
                }
            } else {
                $text = $raw;
            }
        }

        if ($text === '' || ($row['event_type'] === 'menu_dialogue' && preg_match('/\A[A-Z0-9_]+\z/', $text) === 1)) {
            return null;
        }
        $mood = trim((string) ($payload['mood'] ?? ''));
        $topic = trim((string) ($payload['topic'] ?? ''));

        return [
            'speaker' => $this->named($speakerLabel) ?: $this->nameOf($speaker),
            'listener' => $this->named($listenerLabel) ?: $this->nameOf($listener),
            'text' => $this->named($text),
            'mood' => $mood === '' ? null : $mood,
            'intensity' => $mood !== '' && isset($payload['emotion_intensity']) ? (string) $payload['emotion_intensity'] : null,
            'by_npc' => $speaker === $this->npcId,
            'to_player' => $listener === 'player',
            'context' => match ($row['event_type']) {
                'menu_dialogue' => 'Real in-game menu dialogue' . ($topic === '' ? '.' : ' (topic: ' . $topic . ').'),
                'bgl.conversation' => 'Real NPC-to-NPC conversation.',
                default => 'Real in-game dialogue.',
            },
            'gamets' => (int) $row['gamets'],
        ];
    }

    /**
     * A background thought naming the player, or null.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>|null
     */
    private function thought(array $row): ?array
    {
        $payload = is_array($row['payload'] ?? null) ? $row['payload'] : [];
        $text = trim((string) ($payload['text'] ?? ($row['data'] ?? '')));
        $present = is_array($row['characters_present'] ?? null) ? $row['characters_present'] : [];
        if ($text === '' || $this->side($present, 'actor') !== $this->npcId || !$this->mentionsPlayer($text)) {
            return null;
        }

        return ['kind' => 'reflection', 'thought' => true, 'text' => $this->named($text), 'id' => (int) $row['id']];
    }

    /**
     * A combat_start with this NPC as actor and the player as target, or null.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>|null
     */
    private function combat(array $row): ?array
    {
        $present = is_array($row['characters_present'] ?? null) ? $row['characters_present'] : [];
        if ($this->side($present, 'actor') !== $this->npcId || $this->side($present, 'target') !== 'player') {
            return null;
        }

        return ['kind' => 'combat', 'id' => (int) $row['id']];
    }

    /**
     * A trade or Caps transfer between this NPC and the player, or null.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>|null
     */
    private function transfer(array $row): ?array
    {
        $present = is_array($row['characters_present'] ?? null) ? $row['characters_present'] : [];
        $payload = is_array($row['payload'] ?? null) ? $row['payload'] : [];
        $actor = $this->side($present, 'actor');
        $target = $this->side($present, 'target');

        // Support SYNTH world_event container_exchange format when characters_present is absent.
        if ($actor === null && $target === null && ($payload['kind'] ?? null) === 'container_exchange') {
            $other = trim((string) ($payload['actor'] ?? ''));
            if ($other !== '' && strcasecmp($other, $this->npcName) === 0) {
                $actor = 'player';
                $target = $this->npcId;
            }
        }

        if (!(($actor === $this->npcId && $target === 'player') || ($actor === 'player' && $target === $this->npcId))) {
            return null;
        }

        $caps = 0;
        $lists = [];
        if (is_array($payload['items'] ?? null)) {
            $lists[] = $payload['items'];
        }
        if (is_array($payload['given'] ?? null)) {
            $lists[] = $payload['given'];
        }
        if (is_array($payload['taken'] ?? null)) {
            $lists[] = $payload['taken'];
        }
        foreach ($lists as $items) {
            foreach ($items as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $formId = strtoupper(trim((string) ($item['form_id'] ?? '')));
                $itemName = strtolower(trim((string) ($item['name'] ?? '')));
                if ($formId === self::CAPS_FORM_ID || $formId === '0X0000000F' || $itemName === 'bottle cap' || $itemName === 'caps') {
                    $caps += max(1, (int) ($item['count'] ?? 1));
                }
            }
        }

        $trade = ($payload['trade'] ?? false) === true;
        if (!$trade && $caps === 0) {
            return null;
        }
        $giver = ($payload['direction'] ?? null) === 'take' ? $target : $actor;
        $from = $giver === 'player' ? $this->playerName : $this->npcName;
        $to = $giver === 'player' ? $this->npcName : $this->playerName;
        $evidence = $trade
            ? sprintf('Recorded trade event #%d between %s and %s.', $row['id'], $this->npcName, $this->playerName)
            : sprintf('Recorded transfer event #%d of %d Caps from %s to %s.', $row['id'], $caps, $from, $to);

        return ['kind' => 'transfer', 'id' => (int) $row['id'], 'evidence' => $evidence];
    }

    /**
     * Resolves the unique participant with $role: 'player', $this->npcId, another int ID, or null.
     *
     * @param list<array<string, mixed>> $present
     */
    private function side(array $present, string $role): int|string|null
    {
        $found = [];
        foreach ($present as $entry) {
            if (!is_array($entry) || ($entry['role'] ?? null) !== $role) {
                continue;
            }
            if (!empty($entry['player'])) {
                $found[] = 'player';
            } elseif (is_int($entry['npc_id'] ?? null)) {
                $found[] = $entry['npc_id'];
            } elseif (is_int($entry['character_id'] ?? null)) {
                $found[] = $entry['character_id'];
            } elseif ($this->actorIdentityId !== null && is_int($entry['actor_identity_id'] ?? null) && $entry['actor_identity_id'] === $this->actorIdentityId) {
                $found[] = $this->npcId;
            }
        }

        return count($found) === 1 ? $found[0] : null;
    }

    private function nameOf(int|string|null $side): string
    {
        return match (true) {
            $side === 'player' => $this->playerName,
            $side === $this->npcId => $this->npcName,
            default => 'Someone',
        };
    }

    private function named(string $text): string
    {
        return self::substitutePlayerName($text, $this->playerMatchName);
    }

    private function isPlayerName(string $name): bool
    {
        $clean = trim($name);
        if ($clean === '') {
            return false;
        }
        if (strcasecmp($clean, $this->playerName) === 0 || ($this->playerMatchName !== '' && strcasecmp($clean, $this->playerMatchName) === 0)) {
            return true;
        }

        return in_array(strtolower($clean), ['player', 'the player', 'sole survivor', 'the sole survivor'], true);
    }

    private function mentionsPlayer(string $text): bool
    {
        if (preg_match(self::GENERIC_PLAYER_WORDS, $text) === 1) {
            return true;
        }
        if ($this->playerMatchName === '') {
            return false;
        }
        $names = [$this->playerMatchName];
        $first = preg_split('/\s+/u', $this->playerMatchName)[0] ?? '';
        if (mb_strlen($first) >= 3 && $first !== $this->playerMatchName) {
            $names[] = $first;
        }
        foreach ($names as $name) {
            if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($name, '/') . '(?![\p{L}\p{N}])/iu', $text) === 1) {
                return true;
            }
        }

        return false;
    }
}
