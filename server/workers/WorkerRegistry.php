<?php

/**
 * Lists the background workers by their command-line name.
 */
declare(strict_types=1);

namespace Synth\Workers;

use InvalidArgumentException;
use Synth\Workers\Automations\AutomationModelsWorker;
use Synth\Workers\Automations\AutomationsWorker;
use Synth\Workers\BiographyAutofill\BiographyAutofillWorker;
use Synth\Workers\BglLetters\BglLettersWorker;
use Synth\Workers\BglLife\BglLifeWorker;
use Synth\Workers\BglTrack\BglTrackWorker;
use Synth\Workers\CharacterGenerate\CharacterGenerateWorker;
use Synth\Workers\ExtensionEvents\ExtensionEventsWorker;
use Synth\Workers\ItemDescriptions\ItemDescriptionsWorker;
use Synth\Workers\Memory\MemoryWorker;
use Synth\Workers\Memory\MiddleTermWorker;
use Synth\Workers\MemoryContext\MemoryContextWorker;
use Synth\Workers\MemoryEmbedding\MemoryEmbeddingWorker;
use Synth\Workers\MemorySources\MemorySourcesWorker;
use Synth\Workers\Player2\Player2HealthWorker;
use Synth\Workers\Profiles\DynamicProfileWorker;
use Synth\Workers\Profiles\ProfileAutofillWorker;
use Synth\Workers\Relationships\RelationshipWorker;
use Synth\Workers\Sentiments\SentimentWorker;
use Synth\Workers\GameplayWorldKnowledge\GameplayWorldKnowledgeWorker;
use Synth\Workers\RumorJudge\RumorJudgeWorker;
use Synth\Workers\RumorScan\RumorScanWorker;
use Synth\Workers\Speech\SpeechWorker;
use Synth\Workers\TimelinePrune\TimelinePruneWorker;
use Synth\Workers\WaitDiary\WaitDiaryWorker;

final class WorkerRegistry
{
    // Every worker, by name. A new worker is added here and nowhere else.
    private const WORKERS = [
        WaitDiaryWorker::NAME => WaitDiaryWorker::class,
        MemoryContextWorker::NAME => MemoryContextWorker::class,
        MemorySourcesWorker::NAME => MemorySourcesWorker::class,
        MemoryEmbeddingWorker::NAME => MemoryEmbeddingWorker::class,
        MiddleTermWorker::NAME => MiddleTermWorker::class,
        RelationshipWorker::NAME => RelationshipWorker::class,
        SentimentWorker::NAME => SentimentWorker::class,
        DynamicProfileWorker::NAME => DynamicProfileWorker::class,
        BiographyAutofillWorker::NAME => BiographyAutofillWorker::class,
        BglTrackWorker::NAME => BglTrackWorker::class,
        BglLifeWorker::NAME => BglLifeWorker::class,
        BglLettersWorker::NAME => BglLettersWorker::class,
        Player2HealthWorker::NAME => Player2HealthWorker::class,
        SpeechWorker::NAME => SpeechWorker::class,
        ProfileAutofillWorker::NAME => ProfileAutofillWorker::class,
        ExtensionEventsWorker::NAME => ExtensionEventsWorker::class,
        GameplayWorldKnowledgeWorker::NAME => GameplayWorldKnowledgeWorker::class,
        RumorScanWorker::NAME => RumorScanWorker::class,
        RumorJudgeWorker::NAME => RumorJudgeWorker::class,
        ItemDescriptionsWorker::NAME => ItemDescriptionsWorker::class,
        CharacterGenerateWorker::NAME => CharacterGenerateWorker::class,
        AutomationsWorker::NAME => AutomationsWorker::class,
        AutomationModelsWorker::NAME => AutomationModelsWorker::class,
        TimelinePruneWorker::NAME => TimelinePruneWorker::class,
        // The former name of memory-context, in no lane; kept so older launch scripts still work.
        MemoryWorker::NAME => MemoryWorker::class,
    ];

    // The workers each supervisor runs, in the order they feed each other. A lane is its own supervisor
    // process, so slow work in one lane never delays another. Speech has a lane of its own because its
    // deadlines are short. A worker in no lane runs only on demand (`bin/worker.php <name>`), like "profile".
    // The memory chain comes first: diaries and summaries, their copies and embeddings, then the digests that read them.
    public const LANES = [
        'general' => [
            // The in-game Create Character menu waits for its drafts, so they go first.
            CharacterGenerateWorker::NAME,
            WaitDiaryWorker::NAME,
            MemoryContextWorker::NAME,
            MemorySourcesWorker::NAME,
            MemoryEmbeddingWorker::NAME,
            MiddleTermWorker::NAME,
            RelationshipWorker::NAME,
            SentimentWorker::NAME,
            DynamicProfileWorker::NAME,
            BiographyAutofillWorker::NAME,
            BglTrackWorker::NAME,
            BglLifeWorker::NAME,
            BglLettersWorker::NAME,
            Player2HealthWorker::NAME,
            ExtensionEventsWorker::NAME,
            GameplayWorldKnowledgeWorker::NAME,
            RumorScanWorker::NAME,
            RumorJudgeWorker::NAME,
            ItemDescriptionsWorker::NAME,
            TimelinePruneWorker::NAME,
        ],
        'speech' => [SpeechWorker::NAME],
        // Scripts act every second and wait at most 20 seconds for a decision, so neither may wait behind the other or a slow job.
        'automations' => [AutomationsWorker::NAME],
        'automationmodels' => [AutomationModelsWorker::NAME],
    ];

    // Seconds between the end of one run and the start of the next, for workers that always ran on a timer:
    // the legacy manager ticked 5 seconds after each pass and the speech loop restarted after 1 second.
    // The extension-events queue is polled on the same 5-second tick, and so are the diary and summary jobs that tick ran.
    // bgl-letters asks the game for the courier's fee, whose answer the player waits on, on that tick too.
    // memory-sources and memory-embedding have no fixed cadence: they back off when idle or failing and become due as soon as
    // an earlier worker of the lane did work, or a wake signal (WorkerWake) names them.
    public const FIXED_SECONDS = [
        WaitDiaryWorker::NAME => 5,
        MemoryContextWorker::NAME => 5,
        RelationshipWorker::NAME => 5,
        MiddleTermWorker::NAME => 5,
        DynamicProfileWorker::NAME => 5,
        Player2HealthWorker::NAME => 5,
        SpeechWorker::NAME => 1,
        ExtensionEventsWorker::NAME => 5,
        BglLettersWorker::NAME => 5,
        AutomationsWorker::NAME => 5,
        // Housekeeping that reads every stored load.
        TimelinePruneWorker::NAME => 600,
    ];

    /**
     * Returns the names of every worker.
     *
     * @return array<int, string>
     */
    public static function names(): array
    {
        return [...array_keys(self::WORKERS), ...self::extensionWorkers()];
    }

    /**
     * The workers enabled extensions declare, as "<id>:<name>" (read from their manifests; no extension is loaded).
     * They run in the general lane. An extension that cannot be read adds none.
     *
     * @return list<string>
     */
    public static function extensionWorkers(?string $root = null): array
    {
        try {
            require_once dirname(__DIR__) . '/managers/ExtensionManager/ExtensionManager.php';

            return \Synth\Managers\ExtensionManager\ExtensionManager::forRoot($root ?? dirname(__DIR__))->workerNames();
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Returns the names of the workers a lane runs, or null when there is no such lane.
     *
     * @return list<string>|null
     */
    public static function lane(string $lane): ?array
    {
        $workers = self::LANES[$lane] ?? null;

        return $workers !== null && $lane === 'general' ? [...$workers, ...self::extensionWorkers()] : $workers;
    }

    /**
     * Creates the worker with this name, with its default settings.
     *
     * @param array<string, string|true> $options Command-line options for workers that take them, such as the "job" of the profile worker.
     * @throws InvalidArgumentException When no worker has this name.
     */
    public static function create(string $name, array $options = []): WorkerInterface
    {
        if (str_contains($name, ':')) {
            require_once dirname(__DIR__) . '/managers/ExtensionManager/ExtensionManager.php';

            return \Synth\Managers\ExtensionManager\ExtensionManager::forRoot(dirname(__DIR__))->createWorker($name);
        }
        if (!isset(self::WORKERS[$name])) {
            throw new InvalidArgumentException(
                "Unknown worker '{$name}'. Known workers: " . implode(', ', self::names()) . '.'
            );
        }
        $class = self::WORKERS[$name];

        return new $class(null, $options);
    }
}
