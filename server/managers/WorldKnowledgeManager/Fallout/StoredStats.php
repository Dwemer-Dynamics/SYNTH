<?php

// Home's shared Fallout counters. Individual settings can survive a partial update.
declare(strict_types=1);

namespace Synth\Managers\WorldKnowledgeManager\Fallout;

require_once __DIR__ . '/fallout_stats.php';

final class StoredStats
{
    /**
     * Keep missing counters distinct from stored zeros. An empty result must encode as {}.
     *
     * @param array<string, string> $settings
     */
    public static function grouped(array $settings): array|\stdClass
    {
        $groups = [];
        $hasValue = false;
        foreach (synthFalloutStatCategories() as $category => $names) {
            foreach ($names as $name) {
                // The importer stores decimal integers. Reject malformed text before casting.
                $raw = $settings[$name] ?? '';
                $value = null;
                if (preg_match('/\A(?:0|[1-9][0-9]{0,9})\z/', $raw) === 1 && (int) $raw <= 2147483647) {
                    $value = (int) $raw;
                    $hasValue = true;
                }
                $groups[$category][$name] = $value;
            }
        }

        return $hasValue ? $groups : new \stdClass();
    }
}
