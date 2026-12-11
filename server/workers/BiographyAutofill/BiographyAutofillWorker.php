<?php

/**
 * Writes a first biography for NPCs that have none, once they have answered enough lines in their playthrough (chevo's
 * biography-autofill worker).
 *
 * It is the automatic trigger of BiographyGenerator, not a second generator: every check of the generator still applies
 * (the profile connector, profile lock, actor link, no biography text, no biography template), and the conditional write
 * never replaces authored text. It runs only while BIOGRAPHY_AUTOFILL_ENABLED is on.
 *
 * An NPC is due when it was the addressed NPC of at least BIOGRAPHY_AUTOFILL_MIN_LINES delivered replies (history 'chat'
 * rows) in its actor's playthrough. Nothing is kept but the biography and an attempt record: once it is written the NPC
 * is no longer blank, so it is never due again. Locking the profile keeps an NPC out. One NPC is written per unit, with
 * no transaction open while the model is asked. A failed answer holds that NPC back (10 minutes, doubling, at most a
 * day) and stops the run, so the supervisor backs off and other NPCs are never stuck behind it.
 */
declare(strict_types=1);

namespace Synth\Workers\BiographyAutofill;

use RuntimeException;
use Synth\Core\Entities\System\NpcBiographyGeneration;
use Synth\Managers\CharacterManager\BiographyGenerator;
use Synth\Workers\RuntimeWorker;
use Throwable;

final class BiographyAutofillWorker extends RuntimeWorker
{
    public const NAME = 'biography-autofill';

    // NPCs counted for pendingUnits(); the rest wait for a later run.
    private const MAX_CANDIDATES = 50;

    private ?BiographyGenerator $generator = null;

    public function name(): string
    {
        return self::NAME;
    }

    public function description(): string
    {
        return 'Writes a first biography for blank, unlocked NPCs that answered enough lines (LLM); authored text is never replaced.';
    }

    /** Replaces the generator; used by tests. */
    public function withGenerator(BiographyGenerator $generator): self
    {
        $this->generator = $generator;

        return $this;
    }

    protected function countPending(object $db): int
    {
        if (!$this->enabled()) {
            return 0;
        }

        return count(NpcBiographyGeneration::findAutofillCandidates(self::minLines(), self::MAX_CANDIDATES));
    }

    protected function runUnit(object $db): int
    {
        if (!$this->enabled()) {
            return 0;
        }
        $candidate = NpcBiographyGeneration::findAutofillCandidates(self::minLines(), 1)[0] ?? null;
        if ($candidate === null) {
            return 0;
        }
        $npcId = $candidate['npc_id'];
        try {
            $refusal = $this->generator()->generate($npcId,
                static fn (\Closure $write): bool => (bool) $db->withManagementTransaction(static fn (): bool => $write()));
        } catch (Throwable $error) {
            // Only a fixed code is stored: a provider may echo private prompt text in its message.
            $code = $error instanceof RuntimeException && preg_match('/^[a-z_]{1,64}$/D', $error->getMessage()) === 1
                ? $error->getMessage() : 'provider_failed';
            NpcBiographyGeneration::recordFailure($npcId, $code);
            \Logger::warn("[biography-autofill] npc:{$npcId} got no first biography ({$code}); it waits before the next attempt.");
            throw $error;
        }
        if ($refusal === null) {
            \Logger::info("[biography-autofill] npc:{$npcId} got a first biography after {$candidate['lines']} lines.");
        } elseif ($refusal === BiographyGenerator::NO_CONNECTOR) {
            return 0;
        }

        // A refused NPC (locked or written meanwhile) no longer matches the candidate query, so the next unit moves on.
        return 1;
    }

    protected function loadNative(string $enginePath): void
    {
        require_once $enginePath . 'core/dbmanager/Legacy/llm_connector.class.php';
    }

    /** Whether the switch is on and a profile connector is set. */
    private function enabled(): bool
    {
        return filter_var(\Synth\Bootstrap::config('BIOGRAPHY_AUTOFILL_ENABLED') ?? false, FILTER_VALIDATE_BOOLEAN)
            && $this->generator()->connectorId() !== null;
    }

    /** BIOGRAPHY_AUTOFILL_MIN_LINES, kept within 10..100. */
    private static function minLines(): int
    {
        return max(10, min(100, (int) (\Synth\Bootstrap::config('BIOGRAPHY_AUTOFILL_MIN_LINES') ?? 40)));
    }

    private function generator(): BiographyGenerator
    {
        return $this->generator ??= new BiographyGenerator();
    }
}
