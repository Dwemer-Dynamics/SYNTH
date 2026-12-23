<?php

/**
 * Names the standing consent an automatic NPC diary may use.
 *
 * party_wait covers a finished wait of a party member, nearby_wait that of any other NPC near
 * the player, and nearby_sleep a sleep. No scope stands in for another. A grant's digest does
 * not include its scope.
 */
declare(strict_types=1);

namespace Synth\Managers\Diary;

enum DiaryConsentScope: string
{
    case PartyWait = 'party_wait';
    case NearbyWait = 'nearby_wait';
    case NearbySleep = 'nearby_sleep';

    /** The scope an automatic diary of this reason needs; null for a manual diary, which needs none. */
    public static function forReason(string $reason): ?self
    {
        return match ($reason) {
            'wait' => self::PartyWait,
            'nearby_wait' => self::NearbyWait,
            'sleep', 'nearby_sleep' => self::NearbySleep,
            default => null,
        };
    }

    /** The scope named by this exact value; refuses any other text. */
    public static function fromExact(mixed $value): self
    {
        $scope = is_string($value) ? self::tryFrom($value) : null;
        if ($scope === null) {
            throw new DiaryConsentRefused(DiaryConsentRefused::INVALID, 'The scope must be party_wait, nearby_wait or nearby_sleep.');
        }

        return $scope;
    }
}
