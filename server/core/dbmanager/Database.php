<?php

/**
 * Sets up database access once per process: creates the shared Doctrine EntityManager and hands it to every DAO, so
 * application code only works with the system entity classes. Ported from the CHIM Evolution persistence model.
 *
 * SYNTH differs in one respect: the EntityManager rides the legacy PostgreSQL session (SharedSessionDriver), so a DAO
 * can run inside a legacy-owned transaction. That session is passed to boot() until the last legacy caller is gone.
 */
declare(strict_types=1);

namespace Synth\Core\DbManager;

use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use Synth\Core\DbManager\Dao\ActionCustomDao;
use Synth\Core\DbManager\Dao\ActionDao;
use Synth\Core\DbManager\Dao\ActionIntentDao;
use Synth\Core\DbManager\Dao\ActionIssuedDao;
use Synth\Core\DbManager\Dao\ActionReceiptDao;
use Synth\Core\DbManager\Dao\ActionResultDao;
use Synth\Core\DbManager\Dao\ActorActivationDao;
use Synth\Core\DbManager\Dao\ActorEventBatchDao;
use Synth\Core\DbManager\Dao\ActorIdentityDao;
use Synth\Core\DbManager\Dao\AiQuestDao;
use Synth\Core\DbManager\Dao\AuditRequestDao;
use Synth\Core\DbManager\Dao\AutomationDao;
use Synth\Core\DbManager\Dao\AutomationFeedDao;
use Synth\Core\DbManager\Dao\AutomationLibraryDao;
use Synth\Core\DbManager\Dao\AutomationRunDao;
use Synth\Core\DbManager\Dao\BglActivityDao;
use Synth\Core\DbManager\Dao\BglCombatEncounterDao;
use Synth\Core\DbManager\Dao\BglEncounterDao;
use Synth\Core\DbManager\Dao\BglEnrollmentDao;
use Synth\Core\DbManager\Dao\BglHistoryDao;
use Synth\Core\DbManager\Dao\BglLifeDao;
use Synth\Core\DbManager\Dao\BglNavGraphDao;
use Synth\Core\DbManager\Dao\BglPositionDao;
use Synth\Core\DbManager\Dao\CatalogVersionDao;
use Synth\Core\DbManager\Dao\CharacterCreationDao;
use Synth\Core\DbManager\Dao\CharacterGenerateJobDao;
use Synth\Core\DbManager\Dao\CharacterGenerationDao;
use Synth\Core\DbManager\Dao\CharacterGenerationFieldDao;
use Synth\Core\DbManager\Dao\CharacterGenerationRevisionDao;
use Synth\Core\DbManager\Dao\ChatPanelDao;
use Synth\Core\DbManager\Dao\ConfigPresetDao;
use Synth\Core\DbManager\Dao\ConfigSettingDao;
use Synth\Core\DbManager\Dao\ContextEventDao;
use Synth\Core\DbManager\Dao\DatabaseAdminDao;
use Synth\Core\DbManager\Dao\DialogueOriginPolicyDao;
use Synth\Core\DbManager\Dao\DialogueRouteDao;
use Synth\Core\DbManager\Dao\DialogueUtteranceDao;
use Synth\Core\DbManager\Dao\DiaryControlRevisionDao;
use Synth\Core\DbManager\Dao\DiaryInputDao;
use Synth\Core\DbManager\Dao\DiaryInputSourceDao;
use Synth\Core\DbManager\Dao\DiaryJobResultDao;
use Synth\Core\DbManager\Dao\DiaryResultDao;
use Synth\Core\DbManager\Dao\DirectorAudioAttemptDao;
use Synth\Core\DbManager\Dao\DirectorNoteDao;
use Synth\Core\DbManager\Dao\DirectorSceneDao;
use Synth\Core\DbManager\Dao\EventRemovalDao;
use Synth\Core\DbManager\Dao\ExtensionDataDao;
use Synth\Core\DbManager\Dao\FactionDao;
use Synth\Core\DbManager\Dao\FactionExportDao;
use Synth\Core\DbManager\Dao\FactionOverrideDao;
use Synth\Core\DbManager\Dao\FavoriteSettingsDao;
use Synth\Core\DbManager\Dao\GestureClipDao;
use Synth\Core\DbManager\Dao\GestureVariantChoiceDao;
use Synth\Core\DbManager\Dao\HistoryEventDao;
use Synth\Core\DbManager\Dao\HistoryRollbackDao;
use Synth\Core\DbManager\Dao\InteractCompositionDao;
use Synth\Core\DbManager\Dao\ItemDescriptionCustomDao;
use Synth\Core\DbManager\Dao\ItemDescriptionDao;
use Synth\Core\DbManager\Dao\ItemDescriptionRequestDao;
use Synth\Core\DbManager\Dao\IttConnectorDao;
use Synth\Core\DbManager\Dao\LibraryRemovedDao;
use Synth\Core\DbManager\Dao\LlmConnectorDao;
use Synth\Core\DbManager\Dao\LlmRequestLogDao;
use Synth\Core\DbManager\Dao\LocationCatalogStateDao;
use Synth\Core\DbManager\Dao\LocationDao;
use Synth\Core\DbManager\Dao\LocationLegacyDao;
use Synth\Core\DbManager\Dao\LocationOverrideDao;
use Synth\Core\DbManager\Dao\LocationPlaceDao;
use Synth\Core\DbManager\Dao\LocationStateDao;
use Synth\Core\DbManager\Dao\LogDao;
use Synth\Core\DbManager\Dao\McpAccessPolicyDao;
use Synth\Core\DbManager\Dao\MediaRequestLogDao;
use Synth\Core\DbManager\Dao\MediaObjectDao;
use Synth\Core\DbManager\Dao\MemoryBatchControlDao;
use Synth\Core\DbManager\Dao\MemoryBatchControlEventDao;
use Synth\Core\DbManager\Dao\MemoryBatchDao;
use Synth\Core\DbManager\Dao\MemoryBatchRebuildDao;
use Synth\Core\DbManager\Dao\MemoryBatchSourceDao;
use Synth\Core\DbManager\Dao\MemoryBatchSummarySourceDao;
use Synth\Core\DbManager\Dao\MemoryDao;
use Synth\Core\DbManager\Dao\MemoryEditAuditDao;
use Synth\Core\DbManager\Dao\MemoryLogDao;
use Synth\Core\DbManager\Dao\MemorySummaryDao;
use Synth\Core\DbManager\Dao\MemorySummaryRevisionDao;
use Synth\Core\DbManager\Dao\MessageQueueDao;
use Synth\Core\DbManager\Dao\MiddletermControlRevisionDao;
use Synth\Core\DbManager\Dao\MiddletermInputDao;
use Synth\Core\DbManager\Dao\MiddletermRegenerationApprovalDao;
use Synth\Core\DbManager\Dao\MiddletermReplacementDao;
use Synth\Core\DbManager\Dao\MiddletermResultDao;
use Synth\Core\DbManager\Dao\MusicConnectorDao;
use Synth\Core\DbManager\Dao\SongDao;
use Synth\Core\DbManager\Dao\MiddletermSourceDao;
use Synth\Core\DbManager\Dao\NarratorContextStateDao;
use Synth\Core\DbManager\Dao\NarratorDefinitionDao;
use Synth\Core\DbManager\Dao\NarratorDefinitionRevisionDao;
use Synth\Core\DbManager\Dao\NarratorDiaryDao;
use Synth\Core\DbManager\Dao\NarratorDynamicProfileDao;
use Synth\Core\DbManager\Dao\NarratorLaneHeadDao;
use Synth\Core\DbManager\Dao\NarratorOfferDao;
use Synth\Core\DbManager\Dao\NarratorPendingOutputDao;
use Synth\Core\DbManager\Dao\NarratorStateDao;
use Synth\Core\DbManager\Dao\NarratorTranscriptCursorDao;
use Synth\Core\DbManager\Dao\NarratorTranscriptEntryDao;
use Synth\Core\DbManager\Dao\NpcActorDao;
use Synth\Core\DbManager\Dao\NpcBiographyGenerationDao;
use Synth\Core\DbManager\Dao\NpcBiographyTemplateActorDao;
use Synth\Core\DbManager\Dao\NpcBiographyTemplateCustomDao;
use Synth\Core\DbManager\Dao\NpcBiographyTemplateDao;
use Synth\Core\DbManager\Dao\NpcDao;
use Synth\Core\DbManager\Dao\NpcHistoryDao;
use Synth\Core\DbManager\Dao\NpcPerceptionDao;
use Synth\Core\DbManager\Dao\NpcPlaceDao;
use Synth\Core\DbManager\Dao\NpcProfileRefreshRequestDao;
use Synth\Core\DbManager\Dao\NpcProfileRevisionDao;
use Synth\Core\DbManager\Dao\NpcProfileRuleDao;
use Synth\Core\DbManager\Dao\NpcRuntimeActorDao;
use Synth\Core\DbManager\Dao\NpcScheduleDao;
use Synth\Core\DbManager\Dao\NpcSentimentDao;
use Synth\Core\DbManager\Dao\NpcSentimentRecalculationDao;
use Synth\Core\DbManager\Dao\SentimentDecisionCacheDao;
use Synth\Core\DbManager\Dao\NpcTaskDao;
use Synth\Core\DbManager\Dao\PlaythroughDeleteDao;
use Synth\Core\DbManager\Dao\PlaythroughProfileDao;
use Synth\Core\DbManager\Dao\PluginManifestRevisionDao;
use Synth\Core\DbManager\Dao\PluginsDao;
use Synth\Core\DbManager\Dao\PrivateThoughtDao;
use Synth\Core\DbManager\Dao\ProfileDao;
use Synth\Core\DbManager\Dao\PromptDao;
use Synth\Core\DbManager\Dao\ProtocolEventDao;
use Synth\Core\DbManager\Dao\QuestDao;
use Synth\Core\DbManager\Dao\QuestMilestoneDao;
use Synth\Core\DbManager\Dao\QuestShadowDecisionDao;
use Synth\Core\DbManager\Dao\QuestWitnessDao;
use Synth\Core\DbManager\Dao\ReadableDao;
use Synth\Core\DbManager\Dao\RechatChainDao;
use Synth\Core\DbManager\Dao\RechatContinuationDao;
use Synth\Core\DbManager\Dao\RechatSelectionDao;
use Synth\Core\DbManager\Dao\RelationshipActorControlDao;
use Synth\Core\DbManager\Dao\RelationshipActorControlEventDao;
use Synth\Core\DbManager\Dao\RelationshipConfigDao;
use Synth\Core\DbManager\Dao\RelationshipEvalQueueDao;
use Synth\Core\DbManager\Dao\RelationshipEvaluationDao;
use Synth\Core\DbManager\Dao\RelationshipEvaluationSourceDao;
use Synth\Core\DbManager\Dao\RelationshipInitQueueDao;
use Synth\Core\DbManager\Dao\RelationshipInteractionEvaluationDao;
use Synth\Core\DbManager\Dao\RelationshipInteractionPriorDao;
use Synth\Core\DbManager\Dao\RelationshipInteractionResultDao;
use Synth\Core\DbManager\Dao\RelationshipInteractionResultPriorDao;
use Synth\Core\DbManager\Dao\RelationshipResponseInputDao;
use Synth\Core\DbManager\Dao\RelationshipResponseSourceDao;
use Synth\Core\DbManager\Dao\RelationshipResultDao;
use Synth\Core\DbManager\Dao\RelationshipResultPriorDao;
use Synth\Core\DbManager\Dao\RelationshipRevisionDao;
use Synth\Core\DbManager\Dao\RelationshipRevisionSourceDao;
use Synth\Core\DbManager\Dao\ReplyRatingDao;
use Synth\Core\DbManager\Dao\RequestExecutionDao;
use Synth\Core\DbManager\Dao\ResponseLogDao;
use Synth\Core\DbManager\Dao\RuntimeContextDao;
use Synth\Core\DbManager\Dao\RuntimeSessionDao;
use Synth\Core\DbManager\Dao\SchemaCatalogDao;
use Synth\Core\DbManager\Dao\SocialTaskClaimDao;
use Synth\Core\DbManager\Dao\SocialTaskEventDao;
use Synth\Core\DbManager\Dao\SocialTaskInputDao;
use Synth\Core\DbManager\Dao\SpectatorPolicyDao;
use Synth\Core\DbManager\Dao\SpeechDao;
use Synth\Core\DbManager\Dao\SttConnectorDao;
use Synth\Core\DbManager\Dao\TtsConnectorDao;
use Synth\Core\DbManager\Dao\TtsFillerDao;
use Synth\Core\DbManager\Dao\TtsPronunciationDao;
use Synth\Core\DbManager\Dao\VisionLookDao;
use Synth\Core\DbManager\Dao\VisualContextDao;
use Synth\Core\DbManager\Dao\VisualDescriptionRevisionDao;
use Synth\Core\DbManager\Dao\VisualResultDao;
use Synth\Core\DbManager\Dao\WaitDiaryConsentDao;
use Synth\Core\DbManager\Dao\WebSettingsDao;
use Synth\Core\DbManager\Dao\WorkerJobDao;
use Synth\Core\DbManager\Dao\WorldKnowledgeCatalogStateDao;
use Synth\Core\DbManager\Dao\WorldKnowledgeCustomDao;
use Synth\Core\DbManager\Dao\WorldKnowledgeDeathTallyDao;
use Synth\Core\DbManager\Dao\WorldKnowledgeGameplayContactDao;
use Synth\Core\DbManager\Dao\WorldKnowledgeGameplayDao;
use Synth\Core\DbManager\Dao\WorldKnowledgeGameplayStateDao;
use Synth\Core\DbManager\Dao\WorldKnowledgeReaderTagsDao;
use Synth\Core\DbManager\Dao\WorldKnowledgeSubjectDao;
use Synth\Core\DbManager\Dao\WorldKnowledgeUpdateDao;
use Synth\Core\DbManager\Dao\WorldKnowledgeUpdateRuleDao;
use Synth\Core\DbManager\Dao\WorldknowledgeArticleDao;
use Synth\Core\DbManager\Dao\WorldknowledgeAuditDao;
use Synth\Core\DbManager\Dao\WorldknowledgeCatalogDao;
use Synth\Core\DbManager\Dao\WorldspaceDao;
use Synth\Core\DbManager\Types\PreciseDateTimeType;
use Synth\Core\Doctrine\EntityManagerFactory;

require_once __DIR__.'/EntityManagerFactory.php';

final class Database
{
    /**
     * DAO classes to configure, each with a static configure(EntityManagerInterface) method. A new DAO is added here.
     *
     * @var list<class-string>
     */
    public const DAOS = [
        ExtensionDataDao::class, LlmRequestLogDao::class, MediaRequestLogDao::class, ConfigSettingDao::class, NpcActorDao::class, NpcRuntimeActorDao::class, PluginManifestRevisionDao::class,
        LlmConnectorDao::class,
        TtsConnectorDao::class,
        SttConnectorDao::class,
        IttConnectorDao::class,
        ProfileDao::class, LocationDao::class, LocationStateDao::class, LocationCatalogStateDao::class, WorldspaceDao::class, RelationshipConfigDao::class,
        NpcDao::class,
        NpcHistoryDao::class,
        NpcBiographyTemplateDao::class,
        NpcBiographyTemplateActorDao::class,
        NpcBiographyTemplateCustomDao::class,
        NpcBiographyGenerationDao::class,
        ItemDescriptionRequestDao::class,
        LibraryRemovedDao::class,
        ReadableDao::class,
        NpcProfileRuleDao::class,
        NpcProfileRevisionDao::class,
        NpcProfileRefreshRequestDao::class,
        MessageQueueDao::class,
        GestureClipDao::class,
        GestureVariantChoiceDao::class,
        HistoryEventDao::class,
        ProtocolEventDao::class,
        RechatChainDao::class,
        RechatContinuationDao::class,
        RechatSelectionDao::class,
        DialogueOriginPolicyDao::class,
        DialogueRouteDao::class,
        DialogueUtteranceDao::class,
        RequestExecutionDao::class,
        DirectorAudioAttemptDao::class,
        DirectorSceneDao::class,
        FavoriteSettingsDao::class,
        WebSettingsDao::class,
        SpectatorPolicyDao::class,
        PromptDao::class,
        VisualContextDao::class,
        VisualResultDao::class,
        VisualDescriptionRevisionDao::class,
        MediaObjectDao::class,
        DiaryControlRevisionDao::class,
        DiaryInputSourceDao::class,
        DiaryInputDao::class,
        DiaryJobResultDao::class,
        DiaryResultDao::class,
        MemoryBatchControlEventDao::class,
        MemoryBatchControlDao::class,
        MemoryBatchRebuildDao::class,
        MemoryBatchSourceDao::class,
        MemoryBatchSummarySourceDao::class,
        MemoryBatchDao::class,
        MemoryEditAuditDao::class,
        McpAccessPolicyDao::class,
        EventRemovalDao::class,
        ReplyRatingDao::class,
        VisionLookDao::class,
        DatabaseAdminDao::class,
        HistoryRollbackDao::class,
        ChatPanelDao::class,
        MemorySummaryDao::class,
        MemorySummaryRevisionDao::class,
        MiddletermControlRevisionDao::class,
        MiddletermInputDao::class,
        MiddletermRegenerationApprovalDao::class,
        MiddletermReplacementDao::class,
        MiddletermResultDao::class,
        MiddletermSourceDao::class,
        \Synth\Core\DbManager\Dao\SavePointRecordDao::class,
        \Synth\Core\DbManager\Dao\TimelineArchiveDao::class,
        \Synth\Core\DbManager\Dao\TimelineBranchDao::class,
        \Synth\Core\DbManager\Dao\TimelineStateDao::class,
        PlaythroughProfileDao::class,
        PlaythroughDeleteDao::class,
        PrivateThoughtDao::class,
        ActorIdentityDao::class,
        ActorActivationDao::class,
        ActorEventBatchDao::class,
        RuntimeSessionDao::class,
        RuntimeContextDao::class,
        PluginsDao::class,
        CatalogVersionDao::class,
        ActionIssuedDao::class,
        ActionReceiptDao::class,
        NpcPerceptionDao::class,
        AuditRequestDao::class,
        ContextEventDao::class,
        DirectorNoteDao::class,
        LocationLegacyDao::class,
        LogDao::class,
        MemoryDao::class,
        MemoryLogDao::class,
        QuestDao::class,
        QuestMilestoneDao::class,
        QuestShadowDecisionDao::class,
        QuestWitnessDao::class,
        LocationPlaceDao::class,
        LocationOverrideDao::class,
        AiQuestDao::class,
        WorldKnowledgeGameplayDao::class,
        WorldKnowledgeDeathTallyDao::class,
        NpcPlaceDao::class,
        NpcScheduleDao::class,
        NpcSentimentDao::class,
        NpcSentimentRecalculationDao::class,
        SentimentDecisionCacheDao::class,
        AutomationDao::class, AutomationRunDao::class, AutomationLibraryDao::class, AutomationFeedDao::class,
        NpcTaskDao::class,
        BglEnrollmentDao::class,
        BglPositionDao::class,
        BglNavGraphDao::class,
        BglLifeDao::class,
        BglHistoryDao::class,
        BglCombatEncounterDao::class,
        BglEncounterDao::class,
        BglActivityDao::class,
        ResponseLogDao::class,
        SpeechDao::class,
        RelationshipActorControlEventDao::class,
        RelationshipActorControlDao::class,
        RelationshipEvaluationSourceDao::class,
        RelationshipEvaluationDao::class,
        RelationshipInteractionEvaluationDao::class,
        RelationshipInteractionPriorDao::class,
        RelationshipInteractionResultPriorDao::class,
        RelationshipInteractionResultDao::class,
        RelationshipResponseInputDao::class,
        RelationshipResponseSourceDao::class,
        RelationshipResultPriorDao::class,
        RelationshipResultDao::class,
        RelationshipRevisionSourceDao::class,
        RelationshipRevisionDao::class,
        SocialTaskClaimDao::class,
        SocialTaskEventDao::class,
        SocialTaskInputDao::class,
        RelationshipEvalQueueDao::class,
        RelationshipInitQueueDao::class,
        NarratorContextStateDao::class,
        NarratorDefinitionRevisionDao::class,
        NarratorDefinitionDao::class,
        NarratorDiaryDao::class,
        NarratorDynamicProfileDao::class,
        NarratorLaneHeadDao::class,
        NarratorOfferDao::class,
        NarratorPendingOutputDao::class,
        NarratorStateDao::class,
        NarratorTranscriptCursorDao::class,
        NarratorTranscriptEntryDao::class,
        CharacterGenerationFieldDao::class,
        CharacterGenerationDao::class,
        CharacterGenerationRevisionDao::class,
        ActionIntentDao::class,
        ActionResultDao::class,
        WorkerJobDao::class,
        ActionCustomDao::class,
        ActionDao::class,
        TtsFillerDao::class,
        TtsPronunciationDao::class,
        InteractCompositionDao::class,
        ItemDescriptionCustomDao::class,
        ItemDescriptionDao::class,
        FactionDao::class,
        FactionExportDao::class,
        FactionOverrideDao::class,
        ConfigPresetDao::class,
        WorldknowledgeAuditDao::class,
        WorldknowledgeCatalogDao::class,
        WorldknowledgeArticleDao::class,
        SchemaCatalogDao::class,
        WaitDiaryConsentDao::class,
        WorldKnowledgeCustomDao::class,
        WorldKnowledgeCatalogStateDao::class,
        WorldKnowledgeSubjectDao::class,
        WorldKnowledgeReaderTagsDao::class,
        WorldKnowledgeUpdateDao::class,
        WorldKnowledgeUpdateRuleDao::class,
        WorldKnowledgeGameplayStateDao::class,
        WorldKnowledgeGameplayContactDao::class,
        CharacterCreationDao::class,
        CharacterGenerateJobDao::class,
        MusicConnectorDao::class,
        SongDao::class,
    ];

    /** Column types the entities use beyond Doctrine's own, by name. */
    public const TYPES = [
        PreciseDateTimeType::NAME => PreciseDateTimeType::class,
    ];

    private static ?EntityManagerInterface $entityManager = null;

    /**
     * Creates the EntityManager on the legacy session and configures every DAO.
     *
     * Calling it again in the same process does nothing, so every entry point can call it without checking whether
     * another part already did.
     */
    public static function boot(object $legacySession): void
    {
        if (self::$entityManager !== null) {
            return;
        }

        self::bootWith(EntityManagerFactory::forSharedSession($legacySession));
    }

    /**
     * Configures every DAO with an EntityManager created elsewhere, such as the one a test builds. Replaces any
     * EntityManager set up before.
     */
    public static function bootWith(EntityManagerInterface $entityManager): void
    {
        self::registerTypes();
        self::$entityManager = $entityManager;

        foreach (self::DAOS as $daoClass) {
            $daoClass::configure($entityManager);
        }
    }

    /**
     * Returns the shared EntityManager, for tools that need Doctrine itself.
     *
     * @throws LogicException When boot() has not been called.
     */
    public static function getEntityManager(): EntityManagerInterface
    {
        return self::$entityManager ?? throw new LogicException('Database::boot() must be called before the database is used.');
    }

    /**
     * Makes the project's own column types known to Doctrine.
     *
     * Doctrine keeps types in one list for the whole process, so each type is added once.
     */
    public static function registerTypes(): void
    {
        foreach (self::TYPES as $name => $typeClass) {
            if (!Type::hasType($name)) {
                Type::addType($name, $typeClass);
            }
        }
    }

    /**
     * Forgets the EntityManager and static ConfigSettingDao. For tests that boot more than once; production code never calls it.
     */
    public static function reset(): void
    {
        self::$entityManager = null;
        ConfigSettingDao::reset();
    }
}
