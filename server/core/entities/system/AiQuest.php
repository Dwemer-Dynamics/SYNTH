<?php

// The authored AI quests of a playthrough, as managers read and write them (core_ai_quest*).

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\AiQuestDao;
use Synth\Core\DbManager\Dao\RelationshipConfigDao;

/** Authored quests: revisions, activation, the steps reached, and the playthrough NPCs they can name. */
final class AiQuest
{
    /** @return list<array{quest_id: string, latest_revision: int, definition: array<string, mixed>, active_revision: ?int, activated_at: ?string, updated_at: string}> */
    public static function listForPlaythrough(string $playthroughId): array
    {
        return AiQuestDao::current()->listForPlaythrough($playthroughId);
    }

    /**
     * @param list<int> $characterIds
     * @return array{outcome: string, quest_id?: string, revision?: int, reason?: string}
     */
    public static function saveRevision(string $playthroughId, ?string $questId, ?int $expectedRevision, array $definition, array $characterIds): array
    {
        return AiQuestDao::current()->saveRevision($playthroughId, $questId, $expectedRevision, $definition, $characterIds);
    }

    /** @return array{outcome: string, reason?: string} */
    public static function activate(string $playthroughId, string $questId, int $revision): array
    {
        return AiQuestDao::current()->activate($playthroughId, $questId, $revision);
    }

    public static function stop(string $playthroughId, string $questId): bool
    {
        return AiQuestDao::current()->stop($playthroughId, $questId);
    }

    /** Current playthrough and load identity for the editor's confirmation. */
    public static function loadedSession(): ?array
    {
        return AiQuestDao::current()->loadedSession();
    }

    /** @param list<array{quest_id: string, active_revision: int, activated_at: string}> $active */
    public static function activationFingerprint(array $session, array $active): string
    {
        return AiQuestDao::activationFingerprint($session, $active);
    }

    /** Confirmation token or stopped count, or null if the load or activation list changed. */
    public static function stopAll(array $verifiedSession, string $fingerprint, ?string $token): ?array
    {
        return AiQuestDao::current()->stopAll($verifiedSession, $fingerprint, $token);
    }

    /** The game's Stop AI Quests: stopped count, or null when the asking session is not the loaded game. */
    public static function stopAllForGame(string $sessionId, int $generation): ?int
    {
        return AiQuestDao::current()->stopAllForGame($sessionId, $generation);
    }

    public static function delete(string $playthroughId, string $questId): bool
    {
        return AiQuestDao::current()->delete($playthroughId, $questId);
    }

    public static function restart(string $playthroughId, string $questId): int
    {
        return AiQuestDao::current()->restart($playthroughId, $questId);
    }

    /**
     * The active quests of a playthrough (only those naming $characterId when given); $db is the request's legacy session.
     *
     * @return list<array{quest_id: string, revision: int, activated_at: string, definition: array<string, mixed>}>
     */
    public static function activeDefinitions(?object $db, string $playthroughId, ?int $characterId = null): array
    {
        return AiQuestDao::current($db)->activeDefinitions($playthroughId, $characterId);
    }

    /**
     * @param list<array{quest_id: string, revision: int}> $quests
     * @return array<string, array<int, string>>
     */
    public static function reachedSteps(?object $db, array $quests, int $gamets): array
    {
        return AiQuestDao::current($db)->reachedSteps($quests, $gamets);
    }

    /** @return array<string, int> */
    public static function activationGamets(?object $db, string $playthroughId, string $sessionId, int $generation): array
    {
        return AiQuestDao::current($db)->activationGamets($playthroughId, $sessionId, $generation);
    }

    /** @return array<string, array<int, int>> */
    public static function authorStepGamets(?object $db, string $playthroughId, string $sessionId, int $generation): array
    {
        return AiQuestDao::current($db)->authorStepGamets($playthroughId, $sessionId, $generation);
    }

    public static function recordStep(?object $db, string $questId, int $revision, string $activatedAt, int $stepIndex,
        string $stepId, int $characterId, string $source, string $requestId, int $gamets): bool
    {
        return AiQuestDao::current($db)->recordStep($questId, $revision, $activatedAt, $stepIndex, $stepId, $characterId,
            $source, $requestId, $gamets);
    }

    public static function characterId(?object $db, string $playthroughId, string $formId, string $originPlugin): ?int
    {
        return AiQuestDao::current($db)->characterId($playthroughId, $formId, $originPlugin);
    }

    /**
     * @param list<int> $ids
     * @return array<int, array{name: string, form_id: string}>
     */
    public static function characters(?object $db, string $playthroughId, array $ids): array
    {
        return AiQuestDao::current($db)->characters($playthroughId, $ids);
    }

    public static function gaveSince(?object $db, string $formId, string $since): bool
    {
        return AiQuestDao::current($db)->gaveSince($formId, $since);
    }

    /** The playthroughs that have actors, newest first. @return list<array{playthrough_id: string, characters: int}> */
    public static function playthroughs(): array
    {
        return RelationshipConfigDao::current()->playthroughs();
    }

    /** The playthrough of the newest active runtime session, or null. */
    public static function loadedPlaythroughId(): ?string
    {
        return RelationshipConfigDao::current()->loadedPlaythroughId();
    }

    /** The playthrough's non-player actors a quest can name, by name. @return list<array{id: int, name: string}> */
    public static function nonPlayerCharacters(string $playthroughId): array
    {
        return RelationshipConfigDao::current()->nonPlayerCharacters($playthroughId);
    }
}
