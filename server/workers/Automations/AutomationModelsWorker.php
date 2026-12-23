<?php

/** Answers what the running scripts ask a model, one question at a time, apart from the worker that moves the scripts. */
declare(strict_types=1);

namespace Synth\Workers\Automations;

use Synth\Core\Entities\System\AutomationRun;
use Synth\Managers\AutomationManager\ScriptModels;
use Synth\Managers\AutomationManager\Scripts;
use Synth\Workers\RuntimeWorker;

final class AutomationModelsWorker extends RuntimeWorker
{
    public const NAME = Scripts::MODEL_WORKER;

    public function name(): string
    {
        return self::NAME;
    }

    public function description(): string
    {
        return "Automations: answers a running script's decide and ask steps and writes its improvised lines (one LLM call each).";
    }

    protected function countPending(object $db): int
    {
        return AutomationRun::countJobs();
    }

    protected function runUnit(object $db): int
    {
        return ScriptModels::runNext() ? 1 : 0;
    }
}
