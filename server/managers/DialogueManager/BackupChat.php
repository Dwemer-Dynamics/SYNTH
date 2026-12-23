<?php

declare(strict_types=1);

namespace Synth\Managers\DialogueManager;

use Synth\Bootstrap;
use Synth\Drivers\Llm\FirstTextDeadline;
use Synth\Managers\ConfigManager\ConfigManager;

/**
 * The global Backup Chat Model (CORE_CONNECTOR_CHAT_BACKUP), tried once after an NPC's chat model fails, and
 * Switch To Backup After (CHAT_BACKUP_AFTER_SECONDS), which also counts a silent model as failed.
 */
final class BackupChat
{
    public const CONNECTOR = 'CORE_CONNECTOR_CHAT_BACKUP';
    public const AFTER = 'CHAT_BACKUP_AFTER_SECONDS';
    public const MAX_SECONDS = 120;

    /**
     * A profile's own backups, then the global one. A profile that turned backups off gets none.
     *
     * @param list<int> $own
     * @param array<string, mixed>|string|null $metadata the profile's metadata, as stored or decoded
     * @return list<int>
     */
    public static function ids(array $own, array|string|null $metadata, int $primary): array
    {
        $metadata = is_string($metadata) ? json_decode($metadata, true) : $metadata;
        if (is_array($metadata) && array_key_exists('LLM_FALLBACK_ENABLED', $metadata)
            && !filter_var($metadata['LLM_FALLBACK_ENABLED'], FILTER_VALIDATE_BOOLEAN)) {
            return $own;
        }
        $global = ConfigManager::shared()->getInt('general', self::CONNECTOR, 0);
        return $global > 0 && $global !== $primary && !in_array($global, $own, true) ? [...$own, $global] : $own;
    }

    /**
     * The backups the event route may still try for a profile, in order; null when the profile turned them off.
     *
     * @param array<string, mixed> $profile
     * @return list<int>|null
     */
    public static function chain(array $profile): ?array
    {
        $metadata = $profile['metadata'] ?? [];
        $metadata = is_string($metadata) ? json_decode($metadata, true) : $metadata;
        $metadata = is_array($metadata) ? $metadata : [];
        if (array_key_exists('LLM_FALLBACK_ENABLED', $metadata)
            && !filter_var($metadata['LLM_FALLBACK_ENABLED'], FILTER_VALIDATE_BOOLEAN)) {
            return null;
        }
        $first = class_exists('LLMRandomizer')
            ? \LLMRandomizer::getConnectorIdForField($profile, 'llm_fallback_id') : ($profile['llm_fallback_id'] ?? null);
        $ids = [];
        foreach ([$first, $metadata['LLM_FALLBACK_2_ID'] ?? null, $metadata['LLM_FALLBACK_3_ID'] ?? null] as $value) {
            $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id && !in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }

        return self::ids($ids, $metadata, 0);
    }

    /** Starts the first-words deadline for the event route's next request when a backup is still untried. */
    public static function armCurrent(): ?FirstTextDeadline
    {
        $profile = Bootstrap::config('SYNTH_CORE_CURRENT_PROFILE_DATA');
        $seconds = is_array($profile) ? self::afterSeconds() : 0;
        if ($seconds < 1) {
            return null;
        }
        $tried = [...array_map('intval', (array) (Bootstrap::config('SYNTH_LLM_ATTEMPTED_CONNECTOR_IDS') ?? [])),
            (int) (Bootstrap::config('SYNTH_CORE_CURRENT_CONNECTOR_DATA')['id'] ?? 0)];

        return array_diff(self::chain($profile) ?? [], $tried) ? FirstTextDeadline::arm($seconds) : null;
    }

    public static function afterSeconds(): int
    {
        return max(0, min(self::MAX_SECONDS, ConfigManager::shared()->getInt('general', self::AFTER, 0)));
    }
}
