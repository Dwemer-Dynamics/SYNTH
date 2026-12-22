<?php

/** Tie dashboard reads to the saved player for the active load. */

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\AutomationDao;
use Synth\Core\DbManager\Dao\RuntimeSessionDao;

/** Settings reads only the selected generation's player and that playthrough's durable rows. */
final class Automation {
    /** Scope a Known page to the completed flat receipt and the saved player of the current load. */
    public static function knownSnapshot(array $input, \Closure $read): array {
        return AutomationDao::current()->loadedSnapshot(static function (array $load, array $context) use ($input, $read): array {
            $generation = (int) $load['active_generation'];
            $sequence = (int) $context['snapshot_sequence'];
            if ($load['session_id'] !== $input['session_id'] || $load['playthrough_id'] !== $input['playthrough_id']
                || $generation !== $input['generation'] || $sequence !== $input['context_sequence']
                || !RuntimeContext::canReadGlobals($input, false, array_key_exists('profile', $input),
                    knownCards: str_ends_with($input['type'], '.v3'))) {
                throw new \DomainException();
            }
            $player = RuntimeContext::savedPlayerIdentityId($load['session_id'], $generation, $sequence);
            if ($player < 1 || (string) $player !== (string) $context['player_identity_id']) {
                throw new \DomainException();
            }

            return $read($load['playthrough_id'], $player, (string) $context['history_event_id'], $context['anchor']);
        });
    }

    /** Require a saved player before reading playthrough records. */
    public static function read(object $db, array $load): ?array {
        $dao = AutomationDao::current($db);
        $context = $dao->context($load);
        if ($context === null) {
            return null;
        }
        $sequence = (int) $context['snapshot_sequence'];
        $player = RuntimeContext::savedPlayerIdentityId($load['session_id'], (int) $load['active_generation'], $sequence);
        if ($player < 1) {
            return null;
        }
        $context['capabilities'] = json_decode($context['capabilities'], true, 8, JSON_THROW_ON_ERROR);

        $context['hours_available'] = $context['runtime_variant'] === 'flat'
            && in_array('context.saved_anchor', $context['capabilities'], true)
            && $dao->hoursPlayer($load, $context, false) !== null;

        return $context + $dao->entries($load, $context) + ['player' => $player];
    }

    /** Withdraw only the commitment confirmed for this verified load. */
    public static function drop(array $load, string $id, string $revision): bool {
        return AutomationDao::shared()->drop($load, $id, $revision);
    }

    /** Remove only the saved activity identified by the confirmation digest. */
    public static function cancelRoutine(array $load, string $id, string $revision): bool {
        return AutomationDao::shared()->cancelRoutine($load, $id, $revision);
    }

    /** Bind the review to the same generation whose load was probed. Check its stored init under the session lock. */
    public static function routineHours(int $id, array $hours, \Closure $review, \Closure $verifyLoad, ?string $expected): ?array {
        return self::routineEdit($id, $hours, $review, $verifyLoad, $expected);
    }

    /** Share the load and schedule guards across hours and destination changes. */
    public static function routineEdit(int $id, array $input, \Closure $review, \Closure $verifyLoad, ?string $expected,
        int $placeLimit = 0): ?array {
        $load = AiQuest::loadedSession();
        if ($load === null) {
            return null;
        }
        $checkedReview = static function (array $context, array $owner, array $slots, int $id, array $input) use ($load, $review): ?array {
            $session = RuntimeSessionDao::shared()->visualValidationRow($load['session_id']);
            if (($session['protocol_version'] ?? null) !== '2' || $session['active_generation'] !== $load['active_generation']
                || $session['playthrough_id'] !== $load['playthrough_id'] || $session['state'] !== 'active') {
                return null;
            }

            return $review($context, $owner, $slots, $id, $input);
        };

        return AutomationDao::shared()->routineEdit($id, $input, $checkedReview,
            static fn (array $current): bool => $current === $load && $verifyLoad($current), $expected, $placeLimit);
    }

    /** Keep social visits on the same player and snapshot. */
    public static function visits(object $db, array $load, array $context): array {
        return AutomationDao::current($db)->visits($db, $load, (int) $context['snapshot_sequence'], $context['player']);
    }

    /** Keep the context callback on the admitting connection and dashboard writes on their own transaction. */
    public static function errands(?object $db, array $load, ?array $event, ?string $task, \Closure $apply, bool $status): ?array {
        return AutomationDao::current($db)->errandView($load, $event, $task, $apply, $status);
    }
}
