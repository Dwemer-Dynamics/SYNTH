<?php

/**
 * How one NPC currently sees the player: the evaluator's newest published state toward the player character.
 *
 * Status (chevo's RelationshipSession::currentPlayerAttitude):
 * - applied: a learned state exists (affinity and type);
 * - neutral: nothing learned yet, or the newest revision is a reset (affinity 0, type neutral);
 * - not_loaded: the playthrough is not the one the game has loaded (affinity and type null). Only the editor read checks this.
 *
 * A player pair has no authored row, so no authored baseline applies. The read takes the newest revision of the pair whose
 * history row still exists in that playthrough; it does not replay save branch visibility, which only a native request can.
 * No evidence, reason or prompt is part of the answer.
 */
declare(strict_types=1);

namespace Synth\Managers\Relationships;

use Synth\Core\DbManager\Dao\RelationshipConfigDao;

final class RelationshipPlayerAttitude
{
    public function __construct(private readonly RelationshipConfigDao $dao)
    {
    }

    public static function current(?object $db = null): self
    {
        return new self(RelationshipConfigDao::current($db));
    }

    /**
     * The editor read: not_found when the playthrough or the source character is unknown, otherwise the attitude.
     *
     * @return array{outcome: string, exists: array{playthrough: bool, source_character: bool}, attitude?: array{status: string, affinity: ?int, type: ?string}}
     */
    public function read(string $playthroughId, int $sourceCharacterId): array
    {
        $playthrough = $this->dao->playthroughKnown($playthroughId);
        $source = $this->dao->characters($playthroughId, [$sourceCharacterId])[$sourceCharacterId] ?? null;
        $exists = ['playthrough' => $playthrough, 'source_character' => $source !== null && !$source['player']];
        if (in_array(false, $exists, true)) {
            return ['outcome' => 'not_found', 'exists' => $exists];
        }
        if ($this->dao->loadedPlaythroughId() !== $playthroughId) {
            return ['outcome' => 'accepted', 'exists' => $exists, 'attitude' => ['status' => 'not_loaded', 'affinity' => null, 'type' => null]];
        }

        return ['outcome' => 'accepted', 'exists' => $exists, 'attitude' => $this->attitude($playthroughId, $sourceCharacterId)];
    }

    /**
     * The attitude in a playthrough that is known to be loaded (a native request's own): applied or neutral.
     *
     * @return array{status: string, affinity: int, type: string}
     */
    public function attitude(string $playthroughId, int $sourceCharacterId): array
    {
        $player = $this->dao->playerCharacterId($playthroughId);
        $state = $player === null || $player === $sourceCharacterId ? null
            : $this->dao->latestEvaluatedState($playthroughId, $sourceCharacterId, $player);
        if ($state === null || $state['affinity'] === null || $state['type'] === null) {
            return ['status' => 'neutral', 'affinity' => 0, 'type' => 'neutral'];
        }

        return ['status' => 'applied', 'affinity' => $state['affinity'], 'type' => $state['type']];
    }

    /**
     * The native prompt's view (owner decision 2026-12-08, behind RELATIONSHIP_SYSTEM_ENABLED): the responder's current
     * attitude toward the player as situation data, or null when relationships are off or the read fails.
     *
     * @return array{type: string, affinity: int}|null
     */
    public static function forPrompt(?object $db, string $playthroughId, int $sourceCharacterId): ?array
    {
        if (!function_exists('synthRelationshipSettingEnabled')) {
            require_once __DIR__ . '/Native/relationship_runtime.php';
        }
        if (!synthRelationshipSettingEnabled() || $playthroughId === '' || $sourceCharacterId < 1) {
            return null;
        }
        try {
            $attitude = self::current($db)->attitude($playthroughId, $sourceCharacterId);
        } catch (\Throwable) {
            // Optional context: an unreadable attitude leaves the prompt as it was, never a guess.
            return null;
        }

        return ['type' => $attitude['type'], 'affinity' => $attitude['affinity']];
    }
}
