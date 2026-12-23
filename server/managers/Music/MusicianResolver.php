<?php

/**
 * Option B Fallout 4 musician detection and final eligibility gate.
 *
 * Combines:
 * - Layer 1: Curated stock Fallout 4 canonical musicians (Magnolia, RedEye).
 * - Layer 2: NPC biography / occupation / tags with verified Fallout 4 false-positive guards
 *            (e.g., Railroad courier Drummer Boy 000678CE and WRVR radio play voice actors).
 * - Layer 3: Live client physical safety & role probe (performer_role: 'musician' | 'other').
 * - Layer 4: Global MUSIC_RESTRICT + Profile/NPC MUSIC_PERFORMER ('auto' | 'allow' | 'deny').
 */
declare(strict_types=1);

namespace Synth\Managers\Music;

use Synth\Managers\ConfigManager\ConfigManager;

final class MusicianResolver
{
    /**
     * Layer 1: Curated canonical Fallout 4 musicians keyed by lowercase "<origin_plugin>:<8-hex-form-id>".
     */
    public const CANONICAL_MUSICIANS = [
        'fallout4.esm:0002268a' => 'Magnolia',
        'dlcnukaworld.esm:0000a5b2' => 'RedEye',
    ];

    /** Known non-musician stock Fallout 4 NPCs whose names contain musical words (false-positive guard). */
    private const EXCLUDED_NON_MUSICIANS = [
        'fallout4.esm:000678ce' => 'Drummer Boy',
    ];

    /**
     * Explicit comma/semicolon tag tokens marking a musician.
     * Note: 'bard' is included strictly as an internal mod-compatibility tag token for modded Fallout 4 NPCs;
     * it is never surfaced in SYNTH UI copy, settings, database columns, API routes, or prompts.
     */
    private const TAG_TOKENS = [
        'musician',
        'singer',
        'songwriter',
        'vocalist',
        'performer',
        'bard', // internal mod-compatibility tag token for modded Fallout 4 NPCs
    ];

    /** Unambiguous musical-role words matched in prose (core/skills/bio). Excludes bare 'drummer' and bare 'performer'. */
    private const PROSE_PATTERN = '/\b(?:musician|singer|songwriter|vocalist|guitarist|pianist|jazz\s+singer|lounge\s+singer|cabaret\s+singer|troubadour|plays\s+guitar|live\s+music)\b/i';

    /** Structured occupation field pattern (allows 'performer' in explicit occupation, excludes radio/voice actors and Drummer Boy). */
    private const OCCUPATION_PATTERN = '/\b(?:musician|singer|songwriter|vocalist|guitarist|pianist|jazz\s+singer|lounge\s+singer|cabaret\s+singer|troubadour|performer)\b/i';
    private const OCCUPATION_EXCLUDE_PATTERN = '/\b(?:voice\s+actor|radio\s+(?:actor|host|play)|drummer\s+boy|courier|theme[- ]park\s+actor)\b/i';

    /** Normalize plugin + FormID into "<plugin>:<8-hex-digits>" or null if incomplete. */
    public static function canonicalKey(?string $plugin, ?string $formId): ?string
    {
        $cleanPlugin = strtolower(trim((string) $plugin));
        $cleanForm = strtolower(trim((string) $formId));
        if ($cleanPlugin === '' || $cleanForm === '') {
            return null;
        }
        if (str_starts_with($cleanForm, '0x')) {
            $cleanForm = substr($cleanForm, 2);
        }
        if (preg_match('/^[0-9a-f]{1,8}$/D', $cleanForm) !== 1) {
            return null;
        }

        return $cleanPlugin . ':' . str_pad($cleanForm, 8, '0', STR_PAD_LEFT);
    }

    /** Layer 1: Check whether an actor identity matches a curated canonical Fallout 4 musician. */
    public static function isCanonicalMusician(array $npcIdentity): bool
    {
        $key = self::canonicalKey(
            is_string($npcIdentity['base_origin_plugin'] ?? null)
                ? $npcIdentity['base_origin_plugin']
                : (is_string($npcIdentity['origin_plugin'] ?? null) ? $npcIdentity['origin_plugin'] : null),
            is_string($npcIdentity['base_form_id'] ?? null)
                ? $npcIdentity['base_form_id']
                : (is_string($npcIdentity['form_id'] ?? null) ? $npcIdentity['form_id'] : null)
        );

        return $key !== null && isset(self::CANONICAL_MUSICIANS[$key]);
    }

    /** Check whether an actor identity is explicitly excluded as a known Fallout 4 false positive (e.g., Drummer Boy). */
    public static function isExcludedFalsePositive(array $npcIdentity, array $npcProfile = []): bool
    {
        $key = self::canonicalKey(
            is_string($npcIdentity['base_origin_plugin'] ?? null)
                ? $npcIdentity['base_origin_plugin']
                : (is_string($npcIdentity['origin_plugin'] ?? null) ? $npcIdentity['origin_plugin'] : null),
            is_string($npcIdentity['base_form_id'] ?? null)
                ? $npcIdentity['base_form_id']
                : (is_string($npcIdentity['form_id'] ?? null) ? $npcIdentity['form_id'] : null)
        );
        if ($key !== null && isset(self::EXCLUDED_NON_MUSICIANS[$key])) {
            return true;
        }
        $name = strtolower(trim((string) ($npcProfile['npc_name'] ?? $npcProfile['name'] ?? $npcIdentity['name'] ?? '')));

        return $name === 'drummer boy';
    }

    /**
     * Layer 2: Inspect resolved NPC biography, occupation, and tags for musician signals.
     *
     * @param array<string, mixed> $npcProfile
     * @param array<string, mixed> $npcIdentity
     */
    public static function matchesBiography(array $npcProfile, array $npcIdentity = []): bool
    {
        // Explicit tags always take precedence if an operator manually tagged the NPC.
        $tagSources = [
            $npcProfile['worldknowledge_tags'] ?? null,
            $npcProfile['tags'] ?? null,
            is_array($npcProfile['metadata'] ?? null) ? ($npcProfile['metadata']['tags'] ?? null) : null,
        ];
        foreach ($tagSources as $rawTags) {
            foreach (self::parseTags($rawTags) as $token) {
                if (in_array($token, self::TAG_TOKENS, true)) {
                    return true;
                }
            }
        }

        if (self::isExcludedFalsePositive($npcIdentity, $npcProfile)) {
            return false;
        }

        // Structured occupation field.
        $occupation = trim((string) (
            $npcProfile['occupation']
            ?? (is_array($npcProfile['metadata'] ?? null) ? ($npcProfile['metadata']['occupation'] ?? '') : '')
        ));
        if ($occupation !== ''
            && preg_match(self::OCCUPATION_EXCLUDE_PATTERN, $occupation) !== 1
            && preg_match(self::OCCUPATION_PATTERN, $occupation) === 1) {
            return true;
        }

        // Free-form prose fields (core, skills, bio): strict unambiguous music terms only.
        foreach (['core', 'skills', 'bio', 'npc_static_bio'] as $field) {
            $text = trim((string) ($npcProfile[$field] ?? ''));
            if ($text !== '' && preg_match(self::PROSE_PATTERN, $text) === 1) {
                return true;
            }
        }

        return false;
    }

    /** Combined Layers 1 + 2 + 3: true when the actor qualifies as a musician under MUSIC_PERFORMER=auto. */
    public static function isEffectiveMusician(?string $clientRole, array $npcIdentity = [], array $npcProfile = []): bool
    {
        if ($clientRole === 'musician') {
            return true;
        }
        if (self::isCanonicalMusician($npcIdentity)) {
            return true;
        }

        return self::matchesBiography($npcProfile, $npcIdentity);
    }

    /**
     * Final Option B eligibility gate.
     *
     * Requires BOTH:
     * 1. Live client physical safety (wire $clientRole === 'musician' or 'other')
     * 2. Active MUSIC_CONNECTOR_ID > 0
     * Then applies Profile/NPC MUSIC_PERFORMER ('auto' | 'allow' | 'deny') + global MUSIC_RESTRICT.
     *
     * @param array<string, mixed>|null $profileSettings
     * @param array<string, mixed>|null $npcSettings
     * @param array<string, mixed> $npcIdentity
     * @param array<string, mixed> $npcProfile
     */
    public static function canPerform(
        ConfigManager $config,
        ?string $clientRole,
        ?array $profileSettings = null,
        ?array $npcSettings = null,
        array $npcIdentity = [],
        array $npcProfile = []
    ): bool {
        if (!in_array($clientRole, ['musician', 'other'], true)) {
            return false;
        }
        if ((int) $config->effective('MUSIC_CONNECTOR_ID') <= 0) {
            return false;
        }

        $policy = (string) ($config->explain('MUSIC_PERFORMER', $profileSettings, $npcSettings)['value'] ?? 'auto');

        return match ($policy) {
            'allow' => true,
            'deny' => false,
            'auto' => self::isEffectiveMusician($clientRole, $npcIdentity, $npcProfile)
                || !((bool) $config->effective('MUSIC_RESTRICT')),
            default => false,
        };
    }

    /** @return list<string> */
    private static function parseTags(mixed $raw): array
    {
        if (is_array($raw)) {
            $tokens = $raw;
        } elseif (is_string($raw) && trim($raw) !== '') {
            $tokens = preg_split('/[,;]+/', $raw, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        } else {
            return [];
        }
        $out = [];
        foreach ($tokens as $token) {
            if (is_string($token)) {
                $clean = strtolower(trim($token));
                if ($clean !== '') {
                    $out[] = $clean;
                }
            }
        }

        return $out;
    }
}
