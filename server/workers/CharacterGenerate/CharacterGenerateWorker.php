<?php

/**
 * Answers Create Character AI drafts (managers/CharacterManager/CharacterCreator): one queued job per unit, one model call on the
 * profile connector, with no transaction open while the model is asked. The in-game menu polls the job by id. A job older than 80
 * seconds is no longer claimed: the menu has stopped waiting for it. A busy model (a player turn on a single-model setup)
 * puts the job back and skips the run, as the other model workers do.
 */
declare(strict_types=1);

namespace Synth\Workers\CharacterGenerate;

use Synth\Core\Entities\System\CharacterGenerateJob;
use Synth\Managers\CharacterManager\CharacterCreator;
use Synth\Workers\RuntimeWorker;

final class CharacterGenerateWorker extends RuntimeWorker
{
    public const NAME = 'character-generate';

    public function name(): string
    {
        return self::NAME;
    }

    public function description(): string
    {
        return 'Writes the AI drafts the in-game Create Character menu asked for (LLM); nothing is stored as a character.';
    }

    protected function countPending(object $db): int
    {
        return CharacterGenerateJob::pendingCount();
    }

    protected function runUnit(object $db): int
    {
        $job = CharacterGenerateJob::claim();
        if ($job === null) {
            return 0;
        }
        try {
            $draft = CharacterCreator::createDefault()->draft(json_decode($job['request'], true, 16, JSON_THROW_ON_ERROR));
            CharacterGenerateJob::finish($job['job_id'], json_encode($draft, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), null);
        } catch (\Synth\Drivers\Llm\ModelBusy $busy) {
            CharacterGenerateJob::requeue($job['job_id']);
            throw $busy;
        } catch (\DomainException $refused) {
            CharacterGenerateJob::finish($job['job_id'], null, $refused->getMessage());
        } catch (\Throwable $failed) {
            \Logger::error('[character-generate] ' . get_class($failed));
            CharacterGenerateJob::finish($job['job_id'], null, 'The model gave no usable character. Try again.');
        }

        return 1;
    }
}
