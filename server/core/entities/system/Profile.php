<?php

// A connector profile (the connectors one NPC or the narrator uses) as pages and managers see it, copied out of the mapped row so changing it never touches the database.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Editor\NameLookup;
use Synth\Core\Entities\Base\AbstractProfile;


/** One row of core_profiles. */
final class Profile extends AbstractProfile
{
    use CopiesMappedEntity;

    /** Return only the names and IDs available to dashboard search. */
    public static function searchNames(string $query): array {
        return NameLookup::search('profile', $query);
    }

    /** Copies a loaded row into an untracked system object. */
    public static function fromMapped(AbstractProfile $mapped): self
    {
        return self::copyOf($mapped);
    }

    /** The row id. */
    public function id(): int
    {
        return $this->id;
    }

    /**
     * The backup dialogue connectors a stored core_profiles row opted in to, in order; empty when it has none.
     *
     * Only a profile whose metadata sets LLM_FALLBACK_ENABLED to true has them: llm_fallback_id, then the metadata's
     * LLM_FALLBACK_2_ID and LLM_FALLBACK_3_ID (the three backups the profile editor offers). Any value PHP reads as boolean
     * true counts, including the string "1" the editor stores. Unset, invalid and repeated IDs and the primary connector
     * are left out, so the list holds only connectors that differ from the one tried first.
     *
     * @param array<string, mixed> $row the row as read with SELECT *; metadata may be a JSON string or an array
     * @return list<int>
     */
    public static function dialogueFallbackConnectorIds(array $row): array
    {
        $metadata = is_string($row['metadata'] ?? null) ? json_decode($row['metadata'], true) : ($row['metadata'] ?? null);
        if (!is_array($metadata)
            || filter_var($metadata['LLM_FALLBACK_ENABLED'] ?? null, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) !== true) {
            return [];
        }
        $primary = (int) ($row['llm_primary_id'] ?? 0);
        $ids = [];
        foreach ([$row['llm_fallback_id'] ?? null, $metadata['LLM_FALLBACK_2_ID'] ?? null, $metadata['LLM_FALLBACK_3_ID'] ?? null] as $value) {
            $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id !== false && $id !== $primary && !in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /** Moves the profiles Quickstart's TTS choice covers to the chosen connector (ProfileDao::applyQuickstartTts). */
    public static function applyQuickstartTts(int $previousId, int $selectedId): void
    {
        \Synth\Core\DbManager\Dao\ProfileDao::current()->applyQuickstartTts($previousId, $selectedId);
    }

    /** How many profiles override at least one of these settings (ProfileDao::countSettingOverrides). */
    public static function countSettingOverrides(array $keys): int
    {
        return \Synth\Core\DbManager\Dao\ProfileDao::current()->countSettingOverrides($keys);
    }
}
