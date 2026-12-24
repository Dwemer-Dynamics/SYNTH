<?php

/**
 * Entry point for reading sentiment relationships (NPC -> player) for prompts, workers, CLI and the NPC editor.
 *
 * Reads settings through ConfigManager (core_config_setting) plus NPC/profile metadata overrides with safe defaults,
 * so Sentiments operates standalone even before schema-level UI settings are added.
 */
declare(strict_types=1);

namespace Synth\Managers\SentimentManager;

use Synth\Core\DbManager\Dao\NpcSentimentDao;
use Synth\Core\Entities\System\NpcSentiment;
use Synth\Managers\ConfigManager\ConfigManager;

final class SentimentManager
{
    public const KEY_ENABLED = 'SENTIMENTS_ENABLED';
    public const KEY_CONNECTOR_ID = 'SENTIMENTS_CONNECTOR_ID';
    public const KEY_EVALUATIONS_PER_PASS = 'SENTIMENTS_EVALUATIONS_PER_PASS';
    public const KEY_REQUESTS_PER_HOUR = 'SENTIMENTS_REQUESTS_PER_HOUR';
    public const KEY_BACKFILL = 'SENTIMENTS_BACKFILL';
    public const KEY_BACKFILL_DAYS = 'SENTIMENTS_BACKFILL_DAYS';

    public const GENERIC_PLAYER_NAME = 'Player';

    /**
     * Resolves the player's name for $playthroughId: configured player name wins when set, otherwise the character
     * name reported by the game for that playthrough. When neither is known, match is '' and display is 'Player'.
     *
     * @return array{match: string, display: string}
     */
    public static function playerNamesFor(string $playthroughId, ?ConfigManager $config = null, ?object $db = null): array
    {
        $configured = self::configuredPlayerName($config, $db);
        if ($configured !== '') {
            return ['match' => $configured, 'display' => $configured];
        }
        $saveName = trim(NpcSentimentDao::current($db)->playerCharacterName($playthroughId));

        return ['match' => $saveName, 'display' => $saveName === '' ? self::GENERIC_PLAYER_NAME : $saveName];
    }

    /**
     * Tells whether Sentiment Relationships are enabled for $npcId (NPC -> profile -> global -> true).
     */
    public static function enabledFor(?ConfigManager $config, int $npcId, ?object $db = null): bool
    {
        $raw = self::resolveNpcRaw(
            $config,
            $npcId,
            self::KEY_ENABLED,
            ['sentiments_enabled', 'relationships.sentiments.enabled'],
            $db
        );

        return $raw === null ? true : self::toBool($raw);
    }

    /**
     * Tells whether Sentiment Relationships are enabled globally (independent of NPC overrides).
     */
    public static function globalEnabled(?ConfigManager $config = null, ?object $db = null): bool
    {
        $raw = self::readGlobalRaw($config, self::KEY_ENABLED, $db);

        return $raw === null ? true : self::toBool($raw);
    }

    /**
     * Returns the current feelings of $npcId toward the player at $gamets, or null when no snapshot exists.
     *
     * @return array{vector: array<string, int>, labels: list<array<string, mixed>>, evaluations: int, gamets: int, updated_gamets: int, fade: array<string, mixed>|null}|null
     */
    public static function currentTowardPlayer(
        string $playthroughId,
        int $npcId,
        int $gamets,
        ?SentimentParameters $parameters = null,
        ?object $db = null
    ): ?array {
        $snapshot = NpcSentiment::latestTowardPlayer($playthroughId, $npcId, $db);
        if ($snapshot === null || !is_array($snapshot['state']['anchor'] ?? null)) {
            return null;
        }
        $at = max($gamets, (int) $snapshot['cursor_gamets']);

        return [
            'vector' => SentimentEngine::vectorAt($snapshot['state'], $at, $parameters),
            'labels' => SentimentEngine::labelsAt($snapshot['state'], $at, 0, $parameters),
            'evaluations' => (int) ($snapshot['state']['interactions'] ?? 0),
            'gamets' => $at,
            'updated_gamets' => (int) $snapshot['cursor_gamets'],
            'fade' => SentimentReport::fade($snapshot['state'], $at, $parameters ?? new SentimentParameters()),
        ];
    }

    /**
     * Returns the formatted prompt block for one NPC toward the player, or null when disabled or empty.
     */
    public static function promptBlock(
        ?ConfigManager $config,
        string $playthroughId,
        int $npcId,
        int $gamets,
        string $npcName,
        string $playerName,
        ?object $db = null
    ): ?string {
        if (!self::enabledFor($config, $npcId, $db)) {
            return null;
        }
        $parameters = SentimentParameters::forNpc($config, $npcId, $db);
        $current = self::currentTowardPlayer($playthroughId, $npcId, $gamets, $parameters, $db);

        return $current === null
            ? null
            : self::formatPrompt(
                $current['vector'],
                $current['labels'],
                $npcName,
                $playerName,
                $parameters->promptMinFeeling,
                $parameters->promptFeelings
            );
    }

    /**
     * Prompt hook for TurnPromptBuilder: returns an XML <sentiments> block for the current dialogue turn, or ''.
     * Never throws; skips narrator turns, spectator turns, and NPCs with sentiments disabled or unlearned.
     */
    public static function promptBlockForCurrentTurn(?object $db = null): string
    {
        try {
            if (\Synth\Managers\ContextManager\Spectator::npcTurn()) {
                return '';
            }
            $npcName = trim((string) (\Synth\Bootstrap::config('SYNTH_NAME') ?? ''));
            if ($npcName === '' || strcasecmp($npcName, 'The Narrator') === 0) {
                return '';
            }
            if (function_exists('synth_protocol_response_is_narrator') && \synth_protocol_response_is_narrator($npcName)) {
                return '';
            }
            $npcData = \Synth\Bootstrap::config('SYNTH_CORE_CURRENT_NPC_DATA');
            $npcId = is_array($npcData) && isset($npcData['id']) ? (int) $npcData['id'] : 0;
            $dao = NpcSentimentDao::current($db);
            if ($npcId <= 0) {
                $matches = $dao->findNpcsByName($npcName);
                if (count($matches) === 1) {
                    $npcId = $matches[0]['id'];
                }
            }
            if ($npcId <= 0) {
                return '';
            }
            $targetIdentity = \Synth\Bootstrap::config('SYNTH_INPUT_TARGET_IDENTITY');
            $playerIdentity = \Synth\Bootstrap::config('SYNTH_PLAYER_IDENTITY');
            $playthroughId = '';
            if (is_array($targetIdentity) && is_string($targetIdentity['playthrough_id'] ?? null)) {
                $playthroughId = trim($targetIdentity['playthrough_id']);
            } elseif (is_array($playerIdentity) && is_string($playerIdentity['playthrough_id'] ?? null)) {
                $playthroughId = trim($playerIdentity['playthrough_id']);
            }
            if ($playthroughId === '') {
                $playthroughId = (string) ($dao->activePlaythroughId() ?? '');
            }
            if ($playthroughId === '') {
                return '';
            }
            $gameRequest = \Synth\Bootstrap::config('gameRequest');
            $gamets = is_array($gameRequest) && isset($gameRequest[2]) && is_numeric($gameRequest[2])
                ? (int) $gameRequest[2]
                : (int) ($dao->findLatestGamets($playthroughId) ?? 0);
            $playerName = trim((string) (\Synth\Bootstrap::config('PLAYER_NAME') ?? ''));
            if ($playerName === '') {
                $playerName = self::playerNamesFor($playthroughId, null, $db)['display'];
            }
            $block = self::promptBlock(null, $playthroughId, $npcId, $gamets, $npcName, $playerName, $db);

            return $block === null ? '' : "\n\n<sentiments>\n{$block}\n</sentiments>";
        } catch (\Throwable $exception) {
            if (class_exists(\Synth\Lib\Logger::class)) {
                \Synth\Lib\Logger::log(\Synth\Lib\Logger::WARN, 'SentimentManager', "Sentiment feelings left out of turn prompt: {$exception->getMessage()}");
            }

            return '';
        }
    }

    /**
     * Computes where a never-evaluated pair begins reading according to SENTIMENTS_BACKFILL ('all'|'days'|'now').
     *
     * @return array{id: int, gamets: int, gametm: int}|null
     */
    public static function backfillStart(?ConfigManager $config, string $playthroughId, ?object $db = null): ?array
    {
        $mode = strtolower(trim((string) (self::readGlobalRaw($config, self::KEY_BACKFILL, $db) ?? 'all')));
        if ($mode !== 'days' && $mode !== 'now') {
            return null;
        }
        $dao = NpcSentimentDao::current($db);
        $latest = $dao->findLatestGamets($playthroughId);
        if ($latest === null) {
            return null;
        }
        if ($mode === 'now') {
            return $dao->findLatestEventAtOrBefore($playthroughId, null);
        }
        $rawDays = self::readGlobalRaw($config, self::KEY_BACKFILL_DAYS, $db);
        $days = is_numeric($rawDays) && (float) $rawDays > 0 ? (float) $rawDays : 30.0;
        $from = $latest - (int) round($days * SentimentRules::GAMETS_PER_DAY);

        return $dao->findLatestEventAtOrBefore($playthroughId, $from);
    }

    /**
     * Formats relationship labels and top feelings into one concise private prompt instruction, or null when empty.
     *
     * @param array<string, int> $vector
     * @param list<array<string, mixed>> $labels
     */
    public static function formatPrompt(
        array $vector,
        array $labels,
        string $npcName,
        string $playerName,
        int $minFeeling = 15,
        int $maxFeelings = 5
    ): ?string {
        arsort($vector);
        $feelings = [];
        foreach ($vector as $dimension => $value) {
            if ($value > 0 && $value >= $minFeeling && count($feelings) < $maxFeelings) {
                $feelings[] = sprintf('%s %d/100', strtolower($dimension), $value);
            }
        }
        $names = array_values(array_unique(array_map(
            static fn (array $label): string => ($label['displayName'] ?? $label['type']) === $label['type']
                ? (string) $label['type']
                : "{$label['displayName']} ({$label['type']})",
            $labels
        )));
        if ($names === [] && $feelings === []) {
            return null;
        }
        $parts = [];
        if ($names !== []) {
            $parts[] = sprintf('What %s is to %s, from their shared history: %s.', $playerName, $npcName, implode(', ', $names));
        }
        if ($feelings !== []) {
            $parts[] = sprintf('%s\'s strongest feelings toward %s: %s.', $npcName, $playerName, implode(', ', $feelings));
        }
        $parts[] = 'Let this colour the reply and the actions you choose; never name these labels or numbers.';

        return implode(' ', $parts);
    }

    /**
     * Reads a global sentiment setting from ConfigManager (general scope) with safe Bootstrap fallback.
     */
    public static function readGlobalRaw(?ConfigManager $config, string $key, ?object $db = null): mixed
    {
        $mgr = $config ?? self::configManager($db);
        if ($mgr !== null) {
            $val = $mgr->get(ConfigManager::EDITABLE_SCOPE, $key);
            if ($val !== null) {
                return $val;
            }
        }

        return \Synth\Bootstrap::config($key);
    }

    /**
     * Reads a float parameter through NPC -> profile -> global -> default cascade, clamped to [$min, $max].
     *
     * @param list<string> $aliases
     */
    public static function readNpcFloat(
        ?ConfigManager $config,
        int $npcId,
        string $key,
        array $aliases,
        float $default,
        float $min,
        float $max,
        ?object $db = null
    ): float {
        $raw = self::resolveNpcRaw($config, $npcId, $key, $aliases, $db);
        if ($raw === null || !is_numeric($raw)) {
            return $default;
        }
        $value = (float) $raw;
        if (!is_finite($value)) {
            return $default;
        }

        return max($min, min($max, $value));
    }

    /**
     * Reads an integer parameter through NPC -> profile -> global -> default cascade, clamped to [$min, $max].
     *
     * @param list<string> $aliases
     */
    public static function readNpcInt(
        ?ConfigManager $config,
        int $npcId,
        string $key,
        array $aliases,
        int $default,
        int $min,
        int $max,
        ?object $db = null
    ): int {
        $raw = self::resolveNpcRaw($config, $npcId, $key, $aliases, $db);
        if ($raw === null || !is_numeric($raw)) {
            return $default;
        }

        return max($min, min($max, (int) $raw));
    }

    /**
     * Resolves a setting value narrowest-first: NPC extended_data -> NPC metadata -> Profile metadata -> Global.
     *
     * @param list<string> $aliases
     */
    private static function resolveNpcRaw(?ConfigManager $config, int $npcId, string $key, array $aliases, ?object $db = null): mixed
    {
        $keys = [$key, ...$aliases];
        $npc = $npcId > 0 ? NpcSentimentDao::current($db)->findNpc($npcId) : null;
        if ($npc !== null) {
            foreach ([$npc['extended_data'], $npc['metadata'], $npc['profile_metadata']] as $bag) {
                foreach ($keys as $candidate) {
                    if (array_key_exists($candidate, $bag) && $bag[$candidate] !== null && $bag[$candidate] !== '') {
                        return $bag[$candidate];
                    }
                }
            }
        }

        return self::readGlobalRaw($config, $key, $db);
    }

    private static function configuredPlayerName(?ConfigManager $config, ?object $db): string
    {
        $mgr = $config ?? self::configManager($db);
        if ($mgr !== null) {
            foreach (['player' => 'PLAYER_NAME', 'general' => 'PLAYER_NAME'] as $scope => $key) {
                $val = trim((string) ($mgr->get($scope, $key) ?? ''));
                if ($val !== '') {
                    return $val;
                }
            }
        }
        $boot = trim((string) (\Synth\Bootstrap::config('PLAYER_NAME') ?? ''));

        return $boot;
    }

    private static function configManager(?object $db): ?ConfigManager
    {
        try {
            return $db !== null ? ConfigManager::forSession($db) : ConfigManager::shared();
        } catch (\Throwable) {
            return null;
        }
    }

    private static function toBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return $value != 0;
        }

        return in_array(strtolower(trim((string) $value)), ['1', 'true', 'yes', 'on', 't'], true);
    }
}
