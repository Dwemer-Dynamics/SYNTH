<?php

/**
 * The player's live standing with the four major Fallout 4 factions (Brotherhood of Steel, Institute, Railroad,
 * Minutemen), as <player_faction_standing> in NPC and narrator prompts.
 *
 * The game reads it for a fixed list of Fallout4.esm factions and sends it as context.player_standing under
 * context.player_standing.v1 (granted as status player_standing: true; protocol/v2/README.md). Member is flat only,
 * rank is the Brotherhood's BoSPlayerRank global, hostile is the faction's player-enemy flag or an enemy reaction with
 * PlayerFaction. The block is read from the turn's own context snapshot and stores nothing. Without a live reading the
 * prompt keeps today's quest-milestone knowledge only.
 */
declare(strict_types=1);

namespace Synth\Managers\ContextManager;

use DomainException;

final class PlayerStanding
{
    public const CAPABILITY = 'context.player_standing.v1';
    private const LABELS = ['brotherhood_of_steel' => 'Brotherhood of Steel', 'institute' => 'Institute',
        'railroad' => 'Railroad', 'minutemen' => 'Minutemen'];

    /** True for a v2 flat or VR init or context that listed the capability. */
    public static function isOffered(array $event): bool
    {
        return ($event['protocol_version'] ?? 1) === 2 && in_array($event['runtime_variant'] ?? '', ['flat', 'vr'], true)
            && in_array(self::CAPABILITY, $event['capabilities'] ?? [], true);
    }

    /** A context may carry the reading only under the capability; VR never reports membership. */
    public static function isAllowedOn(array $event): bool
    {
        if (!self::isOffered($event)) return false;
        if (($event['runtime_variant'] ?? '') !== 'vr') return true;
        foreach ($event['payload']['player_standing']['factions'] ?? [] as $row)
            if (is_array($row) && array_key_exists('member', $row)) return false;
        return true;
    }

    /**
     * Checks the closed context.player_standing shape (context.schema.json) and returns it unchanged.
     *
     * @throws DomainException invalid_player_standing
     */
    public static function validate(mixed $value): array
    {
        $fail = static fn() => throw new DomainException('invalid_player_standing');
        if (!is_array($value) || array_is_list($value) || array_diff(array_keys($value), ['observation', 'factions']) !== []
            || !in_array($value['observation'] ?? null, ['complete', 'partial'], true)
            || !is_array($value['factions'] ?? null) || !array_is_list($value['factions'])
            || $value['factions'] === [] || count($value['factions']) > 4) $fail();
        $seen = [];
        foreach ($value['factions'] as $row) {
            if (!is_array($row) || array_diff(array_keys($row), ['faction', 'member', 'rank', 'hostile']) !== []
                || !is_string($row['faction'] ?? null) || !isset(self::LABELS[$row['faction']]) || isset($seen[$row['faction']])
                || !is_bool($row['hostile'] ?? null)
                || (array_key_exists('member', $row) && !is_bool($row['member']))
                || (array_key_exists('rank', $row) && ($row['faction'] !== 'brotherhood_of_steel'
                    || !is_int($row['rank']) || $row['rank'] < 0 || $row['rank'] > 15))) $fail();
            if ($value['observation'] === 'complete' && !array_key_exists('member', $row)) $fail();
            $seen[$row['faction']] = true;
        }
        if ($value['observation'] === 'complete' && count($seen) !== 4) $fail();
        return $value;
    }

    /** The <player_faction_standing> section for the turn's context payload, or '' without a live reading. */
    public static function promptSection(?array $payload, string $playerName): string
    {
        $standing = $payload['player_standing'] ?? null;
        if (!is_array($standing) || !is_array($standing['factions'] ?? null)) return '';
        $lines = [];
        foreach ($standing['factions'] as $row) {
            if (!is_array($row) || !isset(self::LABELS[$row['faction'] ?? ''])) continue;
            $member = $row['member'] ?? null;
            $parts = [$member === true ? 'member' : ($member === false ? 'not a member' : 'membership unknown')];
            if (is_int($row['rank'] ?? null) && $row['rank'] > 0) $parts[] = 'promotion level ' . $row['rank'];
            $parts[] = ($row['hostile'] ?? false) === true ? 'hostile to ' . $playerName : 'not hostile';
            $lines[] = '- ' . self::LABELS[$row['faction']] . ': ' . implode(', ', $parts) . '.';
        }
        if ($lines === []) return '';
        return "\n\n<player_faction_standing>\n{$playerName}'s standing with the major factions, read live from the game:\n"
            . implode("\n", $lines)
            . "\nThis live reading outranks anything quest progress suggests about these factions."
            . "\n</player_faction_standing>";
    }
}
