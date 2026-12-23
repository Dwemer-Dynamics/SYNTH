<?php

declare(strict_types=1);

namespace Synth\Managers\Diary;

use LogicException;
use Synth\Managers\ConfigManager\ConfigManager;

final class DiaryConnector
{
    private const PLAYER_DEFAULTS = ['CORE_CONNECTOR_SUMMARY', 'CORE_CONNECTOR_PLAYER', 'CORE_CONNECTOR_PROFILES'];

    // Read only the saved global. Reject read errors instead of falling through to a different player model.
    public static function environment(array $settings = []): array
    {
        $stored = ConfigManager::shared()->getMany('general', ['CORE_CONNECTOR_DIARY']);
        $settings['CORE_CONNECTOR_DIARY'] = $stored['CORE_CONNECTOR_DIARY'] ?? null;

        return $settings;
    }

    /** Null leaves the profile in control. A failed forced selection must not expose another destination. */
    public static function forcedId(): ?int
    {
        require_once dirname(__DIR__, 2) . '/drivers/llm/Native/llm_randomizer.php';
        return \LLMRandomizer::diaryForcedId();
    }

    /** @return array{0: int, 1: string} Connector id and source for the editor and the legacy writer. */
    public static function npc(array $profile): array
    {
        return self::select('npc', [], $profile, self::environment(), self::forcedId());
    }

    /**
     * Select once, before looking up the connector. Only the player's inherited defaults permit a legacy driver.
     *
     * @return array{0: int, 1: string}
     */
    public static function select(string $role, array $character, array $profile, array $environment, ?int $effectiveId = null): array
    {
        $global = $environment['CORE_CONNECTOR_DIARY'] ?? null;
        // Previously no profile meant no diary. Only opting in to a global model opens that path.
        if ($role === 'npc' && !$profile && empty($global)) {
            return [0, 'none'];
        }
        if ($role !== 'player' && $effectiveId !== null) {
            return [$effectiveId, 'player2'];
        }
        $explicit = $role === 'player' ? ($character['diary_connector_id'] ?? null) : ($profile['diary_connector_id'] ?? null);
        if ($explicit !== null && !(is_string($explicit) && trim($explicit) === '')) {
            return [self::id($explicit), $role === 'player' ? 'player_diary' : 'profile_diary'];
        }
        if ($role === 'narrator') {
            return [(int) ($profile['connector_id'] ?? 0), 'narrator_profile'];
        }
        if (!in_array($global, [null, '', '0', 0], true)) {
            return [self::id($global), 'global'];
        }
        if ($role === 'player') {
            $large = (int) ($environment['CORE_CONNECTOR_LARGE'] ?? 0);
            foreach (self::PLAYER_DEFAULTS as $key) {
                $value = trim((string) ($environment[$key] ?? ''));
                // An unset writer model uses the Large Tasks Model everywhere else, so the player's diary does too.
                if ($large > 0 && $key !== 'CORE_CONNECTOR_PLAYER' && ($value === '' || $value === '0')) {
                    return [$large, $key];
                }
                if ($value !== '') {
                    return [(int) $value, $key];
                }
            }
        }

        return [0, 'none'];
    }

    public static function allowsLegacy(string $source): bool
    {
        return $source === 'none' || in_array($source, self::PLAYER_DEFAULTS, true);
    }

    // A numeric prefix alone must never select a different stored connector.
    private static function id(mixed $value): int
    {
        if (is_string($value)) {
            $value = trim($value);
        }
        if ((!is_int($value) && !is_string($value)) || !preg_match('/^[1-9][0-9]{0,9}$/D', (string) $value)
            || (int) $value > 2147483647) {
            throw new LogicException('Invalid diary connector.');
        }

        return (int) $value;
    }
}
