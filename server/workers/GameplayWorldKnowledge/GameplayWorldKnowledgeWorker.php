<?php

/**
 * Cursor-driven Gameplay World Knowledge worker: processes new events, relationship changes,
 * Background Life encounters/letters, and due rumor spread steps into core_worldknowledge_update
 * and core_worldknowledge_gameplay_contact inside short database-only transactions.
 *
 * When WORLDKNOWLEDGE_GAMEPLAY is off, advances cursors past new play so nothing from that
 * window is learned retroactively once re-enabled.
 */
declare(strict_types=1);

namespace Synth\Workers\GameplayWorldKnowledge;

use Closure;
use Synth\Managers\WorldKnowledgeManager\WorldKnowledgeGameplaySettings;
use Synth\Managers\WorldKnowledgeManager\WorldKnowledgeWorldState;
use Synth\Workers\RuntimeWorker;

final class GameplayWorldKnowledgeWorker extends RuntimeWorker
{
    public const NAME = 'gameplay-worldknowledge';
    private const PENDING_CAP = 10000;

    /**
     * @param (Closure(): object)|null $runtime Replaces runtime boot in tests.
     * @param array<string, string|true> $options CLI options; none used.
     * @param WorldKnowledgeGameplaySettings|null $settings Optional settings override for tests.
     * @param string|null $playthroughId Optional explicit playthrough override for tests.
     */
    public function __construct(
        ?Closure $runtime = null,
        array $options = [],
        private readonly ?WorldKnowledgeGameplaySettings $settings = null,
        private readonly ?string $playthroughId = null,
    ) {
        parent::__construct($runtime, $options);
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function description(): string
    {
        return 'Processes cursor-driven Gameplay World Knowledge: contacts, acquaintances, lore heard, books read, BGL encounters/letters, deaths, crimes, and rumor spread.';
    }

    protected function countPending(object $db): int
    {
        $settings = $this->resolvedSettings();
        if (!$settings->enabled) {
            return 0;
        }
        $playthrough = $this->playthroughId ?? WorldKnowledgeWorldState::activePlaythroughId($db);
        if ($playthrough === null || $playthrough === '') {
            return 0;
        }

        return GameplayWorldKnowledgeBatch::pendingCount($playthrough, $db, self::PENDING_CAP);
    }

    protected function runUnit(object $db): int
    {
        $settings = $this->resolvedSettings();
        $playthrough = $this->playthroughId ?? WorldKnowledgeWorldState::activePlaythroughId($db);
        if ($playthrough === null || $playthrough === '') {
            return 0;
        }

        $batch = new GameplayWorldKnowledgeBatch($playthrough, $settings, $db);
        if (!$settings->enabled) {
            $batch->skipToLatest();

            return 0;
        }

        return $batch->run() ? 1 : 0;
    }

    private function resolvedSettings(): WorldKnowledgeGameplaySettings
    {
        return $this->settings ?? WorldKnowledgeGameplaySettings::load();
    }
}
