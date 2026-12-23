<?php

declare(strict_types=1);

namespace Synth\Tests\WorldKnowledge;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\DriverManager;
use DomainException;
use Synth\Core\DbManager\Dao\GeneralSettingsDao;
use Synth\Core\DbManager\Dao\WorldknowledgeArticleDao;
use Synth\Core\DbManager\Dao\WorldknowledgeCatalogDao;
use Synth\Core\PlacedCharacter;
use Synth\Core\TurnRequest;
use Synth\Managers\CatalogSync\CatalogSync;
use Synth\Managers\DecisionManager\ChoiceQuestion;
use Synth\Managers\DecisionManager\ChoiceResult;
use Synth\Managers\WorldKnowledgeManager\WorldKnowledgeManager;
use Synth\Managers\WorldKnowledgeManager\WorldKnowledgeTopicRouter;
use Synth\Core\DbManager\Dao\WorldknowledgeAuditDao;
use Synth\Core\DbManager\Dao\WorldKnowledgeCatalogStateDao;
use Synth\Core\DbManager\Dao\WorldKnowledgeCustomDao;
use Synth\Core\DbManager\Dao\WorldKnowledgeGameplayContactDao;
use Synth\Core\DbManager\Dao\WorldKnowledgeGameplayStateDao;
use Synth\Core\DbManager\Dao\WorldKnowledgeReaderTagsDao;
use Synth\Core\DbManager\Dao\WorldKnowledgeSubjectDao;
use Synth\Core\DbManager\Dao\WorldKnowledgeUpdateDao;
use Synth\Core\DbManager\Dao\WorldKnowledgeUpdateRuleDao;
use Synth\Core\DbManager\Database;
use Synth\Core\DbManager\Editor\EditError;
use Synth\Core\Entities\System\WorldknowledgeArticle;
use Synth\Core\Entities\System\WorldknowledgeAudit;
use Synth\Core\Entities\System\WorldKnowledgeCatalogAdmin;
use Synth\Core\Entities\System\WorldKnowledgeCatalogState;
use Synth\Core\Entities\System\WorldKnowledgeCustom;
use Synth\Core\Entities\System\WorldKnowledgeCustomTransfer;
use Synth\Core\Entities\System\WorldKnowledgeLegacyReview;
use Synth\Core\Entities\System\WorldKnowledgeSubject;
use Synth\Managers\WorldKnowledgeManager\PersonSubjects;
use Synth\Managers\WorldKnowledgeManager\WorldKnowledgeImporter;
use Synth\Managers\WorldKnowledgeManager\WorldKnowledgeLibrary;
use Synth\Managers\WorldKnowledgeManager\WorldKnowledgeRules;

require_once dirname(__DIR__) . '/Fixtures/DatabaseTestCase.php';
require_once dirname(__DIR__, 2) . '/core/dbmanager/SchemaMigrations.php';
require_once dirname(__DIR__, 2) . '/core/entities/dialogue.php';
require_once dirname(__DIR__, 2) . '/managers/WorldKnowledgeManager/Native/worldknowledge_retrieval.php';
require_once dirname(__DIR__, 2) . '/managers/WorldKnowledgeManager/Native/worldknowledge_runtime.php';

/**
 * End-to-end PostgreSQL 17 verification for World Knowledge Phase 2A storage parity:
 * migration Version20270114100000 (fresh + pre-WK-2A upgrade + safe down/up), additive
 * core_worldknowledge_custom overlay, CatalogAdmin preview-digest sync & collision refusal,
 * CustomTransfer JSON export/import/remove, LegacyReview CSV/JSON conversion, DB-backed
 * PersonSubjects, bounded 1,000-slot request_id audit ring with zero PII, and WK-2B
 * dynamic update / gameplay cursor / contact tables.
 */
final class WorldKnowledgePhase2StorageTest extends \DatabaseTestCase
{
    private function freshPgDb(): \sql
    {
        if (\Synth\Bootstrap::db() instanceof \sql) {
            \Synth\Bootstrap::db()->close();
            \Synth\Bootstrap::forget('db');
        }
        \sql::resetConnection();
        $db = new \sql();
        \Synth\Bootstrap::set('db', $db);
        Database::boot($db);
        PersonSubjects::resetCache();

        return $db;
    }

    public function testFreshInstallPopulatesRowSha256SubjectsAndCatalogState(): void
    {
        $db = $this->freshPgDb();

        $migrations = $db->fetchAll('SELECT version FROM synth_meta.doctrine_migration_versions ORDER BY version');
        $versions = array_map(static fn (array $r): string => (string) $r['version'], is_array($migrations) ? $migrations : []);
        self::assertGreaterThanOrEqual(89, count($versions));
        self::assertContains('Synth\\Migrations\\Version20270114100000', $versions);

        // All 1,014 factory articles have deterministic 64-hex row_sha256 matching WorldKnowledgeImporter::rowSha256().
        $factoryCount = (int) ($db->fetchOne("SELECT COUNT(*) AS c FROM public.core_worldknowledge_article WHERE source_kind = 'factory' AND is_active")['c'] ?? 0);
        $missingSha = (int) ($db->fetchOne("SELECT COUNT(*) AS c FROM public.core_worldknowledge_article WHERE source_kind = 'factory' AND is_active AND (row_sha256 = '' OR row_sha256 !~ '^[a-f0-9]{64}$')")['c'] ?? -1);
        self::assertSame(1014, $factoryCount);
        self::assertSame(0, $missingSha);

        $sample = $db->fetchOne("SELECT canonical_topic, aliases, retrieval_phrases, topic_desc, knowledge_class, topic_desc_basic, knowledge_class_basic, tags, category, row_sha256 FROM public.core_worldknowledge_article WHERE source_kind = 'factory' AND canonical_topic = 'diamond_city' LIMIT 1");
        self::assertIsArray($sample);
        $expectedSha = WorldKnowledgeImporter::rowSha256([
            'topic' => (string) $sample['canonical_topic'],
            'aliases' => (string) ($sample['aliases'] ?? ''),
            'retrieval_phrases' => (string) ($sample['retrieval_phrases'] ?? ''),
            'topic_desc' => (string) ($sample['topic_desc'] ?? ''),
            'knowledge_class' => (string) ($sample['knowledge_class'] ?? ''),
            'topic_desc_basic' => (string) ($sample['topic_desc_basic'] ?? ''),
            'knowledge_class_basic' => (string) ($sample['knowledge_class_basic'] ?? ''),
            'tags' => (string) ($sample['tags'] ?? ''),
            'category' => (string) ($sample['category'] ?? ''),
        ]);
        self::assertSame($expectedSha, (string) $sample['row_sha256']);

        // K3 bindings from fallout_worldknowledge_subjects.csv (424 rows -> 423 unique base-record keys + 154 reader-tag topics).
        $subjectCount = WorldKnowledgeSubjectDao::current($db)->count();
        $readerTagCount = WorldKnowledgeReaderTagsDao::current($db)->count();
        self::assertSame(423, $subjectCount);
        self::assertSame(154, $readerTagCount);

        // Catalog state singleton records primary catalog and subjects supplement.
        $status = WorldKnowledgeCatalogState::status($db);
        self::assertSame('imported', $status['status']);
        self::assertSame('fallout-4-starter-official', $status['catalog_id']);
        self::assertSame(1014, $status['package_row_count']);
        self::assertSame(1014, $status['stored_articles']);
        self::assertSame(423, $status['subject_bindings']);
        self::assertSame(154, $status['reader_tag_topics']);
        self::assertArrayHasKey('subjects', $status['supplements']);
        self::assertSame(424, $status['supplements']['subjects']['csv_row_count']);
    }

    public function testUpgradeFromPreWk2AMigratesCustomRowsLosslesslyAndSupportsSafeDown(): void
    {
        $settings = \synthTestDatabaseSettings();
        $upgradeDbName = 'wk2a_upgrade_' . bin2hex(random_bytes(4));
        $admin = self::connectToAdminDatabase();
        $created = pg_query($admin, "CREATE DATABASE {$upgradeDbName} OWNER dwemer");
        self::assertNotFalse($created, 'Failed to create temporary upgrade test database.');
        pg_query($admin, "ALTER DATABASE {$upgradeDbName} SET search_path TO synth, synth_meta, public");
        pg_close($admin);

        try {
            $owner = \Synth\Core\Doctrine\SchemaMigrations::connect([
                'host' => $settings['host'],
                'port' => $settings['port'],
                'dbname' => $upgradeDbName,
                'username' => $settings['user'],
                'password' => $settings['password'],
            ]);
            $connection = DriverManager::getConnection([
                'driver' => 'pgsql',
                'host' => $settings['host'],
                'port' => (int) $settings['port'],
                'dbname' => $upgradeDbName,
                'user' => $settings['user'],
                'password' => $settings['password'],
            ]);
            try {
                // Bootstrap and revert to exact pre-WK-2A floor (Version20270113120900, 88 migrations).
                $owner->migrate();
                $owner->revertTo('Synth\\Migrations\\Version20270113120900');

                $preCount = (int) $connection->fetchOne('SELECT COUNT(*) FROM synth_meta.doctrine_migration_versions');
                self::assertSame(88, $preCount);
                self::assertFalse((bool) $connection->fetchOne("SELECT to_regclass('public.core_worldknowledge_custom') IS NOT NULL"));

                // Insert both a stock-replacing custom row (over an active factory topic) and a standalone custom row.
                $factoryTopic = (string) $connection->fetchOne(
                    "SELECT canonical_topic FROM public.core_worldknowledge_article WHERE source_kind = 'factory' AND is_active ORDER BY canonical_topic LIMIT 1"
                );
                self::assertNotSame('', $factoryTopic);

                $connection->executeStatement(
                    "DELETE FROM public.core_worldknowledge_article WHERE source_kind = 'custom' AND canonical_topic = ?",
                    [$factoryTopic]
                );
                $connection->executeStatement(
                    "INSERT INTO public.core_worldknowledge_article
                        (topic, aliases, canonical_topic, topic_desc, knowledge_class, topic_desc_basic, knowledge_class_basic, tags, category, source_kind, is_active)
                     VALUES
                        (?, 'local alias', ?, 'Added advanced stock overlay note.', 'minutemen', 'Added basic stock overlay note.', 'commonwealth', 'custom_tag', 'location', 'custom', TRUE),
                        ('bunker_seven_archive', 'bunker seven', 'bunker_seven_archive', 'Pre-war telemetry archive beneath Natick.', 'brotherhood_of_steel', 'Rumor of a sealed pre-war bunker.', 'common', 'archive', 'location', 'custom', TRUE)",
                    [$factoryTopic, $factoryTopic]
                );

                // Upgrade to Version20270114100000.
                $owner->migrate();

                // Stock-replacing custom row migrated as kind='addition', source='legacy', zero data lost.
                $addition = $connection->fetchAssociative(
                    'SELECT topic, kind, source, basic_text, basic_tags, advanced_text, advanced_tags, aliases, tags, category, provenance FROM public.core_worldknowledge_custom WHERE topic = ?',
                    [$factoryTopic]
                );
                self::assertIsArray($addition);
                self::assertSame('addition', $addition['kind']);
                self::assertSame('legacy', $addition['source']);
                self::assertSame('Added basic stock overlay note.', $addition['basic_text']);
                self::assertSame('commonwealth', $addition['basic_tags']);
                self::assertSame('Added advanced stock overlay note.', $addition['advanced_text']);
                self::assertSame('minutemen', $addition['advanced_tags']);
                self::assertSame('local alias', $addition['aliases']);
                self::assertSame('custom_tag', $addition['tags']);
                self::assertSame('location', $addition['category']);

                // Standalone custom row migrated as kind='custom_only', source='legacy', zero data lost.
                $standalone = $connection->fetchAssociative(
                    "SELECT topic, kind, source, basic_text, basic_tags, advanced_text, advanced_tags, aliases, tags, category FROM public.core_worldknowledge_custom WHERE topic = 'bunker_seven_archive'"
                );
                self::assertIsArray($standalone);
                self::assertSame('custom_only', $standalone['kind']);
                self::assertSame('legacy', $standalone['source']);
                self::assertSame('Rumor of a sealed pre-war bunker.', $standalone['basic_text']);
                self::assertSame('common', $standalone['basic_tags']);
                self::assertSame('Pre-war telemetry archive beneath Natick.', $standalone['advanced_text']);
                self::assertSame('brotherhood_of_steel', $standalone['advanced_tags']);
                self::assertSame('bunker seven', $standalone['aliases']);

                // Migrated rows in core_worldknowledge_article are cleanly marked inactive (preserved for down()).
                $stillActive = (int) $connection->fetchOne(
                    "SELECT COUNT(*) FROM public.core_worldknowledge_article WHERE source_kind = 'custom' AND is_active AND canonical_topic IN (?, 'bunker_seven_archive')",
                    [$factoryTopic]
                );
                self::assertSame(0, $stillActive);

                // Factory rows received deterministic row_sha256 backfill.
                $unhashed = (int) $connection->fetchOne(
                    "SELECT COUNT(*) FROM public.core_worldknowledge_article WHERE source_kind = 'factory' AND row_sha256 !~ '^[a-f0-9]{64}$'"
                );
                self::assertSame(0, $unhashed);

                // synth.worldknowledge_effective composes factory + addition and surfaces custom_only.
                $effectiveAddition = $connection->fetchAssociative(
                    'SELECT topic_desc_basic, topic_desc FROM synth.worldknowledge_effective WHERE canonical_topic = ?',
                    [$factoryTopic]
                );
                self::assertIsArray($effectiveAddition);
                self::assertStringContainsString('Added basic stock overlay note.', (string) $effectiveAddition['topic_desc_basic']);
                self::assertStringContainsString('Added advanced stock overlay note.', (string) $effectiveAddition['topic_desc']);

                $effectiveStandalone = $connection->fetchAssociative(
                    "SELECT topic_desc_basic, source_kind FROM synth.worldknowledge_effective WHERE canonical_topic = 'bunker_seven_archive'"
                );
                self::assertIsArray($effectiveStandalone);
                self::assertSame('custom', $effectiveStandalone['source_kind']);
                self::assertSame('Rumor of a sealed pre-war bunker.', $effectiveStandalone['topic_desc_basic']);

                // Safe down() rolls back cleanly and restores legacy custom rows to active state.
                $owner->revertTo('Synth\\Migrations\\Version20270113120900');
                self::assertFalse((bool) $connection->fetchOne("SELECT to_regclass('public.core_worldknowledge_custom') IS NOT NULL"));
                $restored = (int) $connection->fetchOne(
                    "SELECT COUNT(*) FROM public.core_worldknowledge_article WHERE source_kind = 'custom' AND is_active AND canonical_topic IN (?, 'bunker_seven_archive')",
                    [$factoryTopic]
                );
                self::assertSame(2, $restored);

                // Re-running up() succeeds cleanly and idempotently.
                $owner->migrate();
                self::assertSame(
                    2,
                    (int) $connection->fetchOne(
                        "SELECT COUNT(*) FROM public.core_worldknowledge_custom WHERE topic IN (?, 'bunker_seven_archive')",
                        [$factoryTopic]
                    )
                );
            } finally {
                $connection->close();
                $owner->close();
            }
        } finally {
            $adminCleanup = self::connectToAdminDatabase();
            pg_query($adminCleanup, "DROP DATABASE IF EXISTS {$upgradeDbName} WITH (FORCE)");
            pg_close($adminCleanup);
        }
    }

    public function testAdditiveOverlayRetrievalPhrasesAndLibraryReEditGuard(): void
    {
        $db = $this->freshPgDb();
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));

        // Creating an addition over stock topic refuses 'common' on advanced_tags.
        $refusedAdvancedCommon = false;
        try {
            WorldKnowledgeCustom::create([
                'topic' => 'diamond_city',
                'advanced_text' => 'Secret Mayor dossier.',
                'advanced_tags' => 'common',
            ], $now, null, $db);
        } catch (\InvalidArgumentException) {
            $refusedAdvancedCommon = true;
        }
        self::assertTrue($refusedAdvancedCommon);

        // Creating a valid addition layers additively over immutable factory row.
        $addition = WorldKnowledgeCustom::create([
            'topic' => 'diamond_city',
            'basic_text' => 'Caravans rest outside the main gate at dusk.',
            'basic_tags' => 'goodneighbor',
            'advanced_text' => 'Security quietly audits caravan manifests.',
            'advanced_tags' => 'diamond_city_security',
        ], $now, null, $db);
        self::assertSame(WorldKnowledgeCustom::KIND_ADDITION, $addition->getKind());
        self::assertSame(WorldKnowledgeCustom::SOURCE_MANUAL, $addition->getSource());

        // Creating a standalone custom_only topic allows blank tags -> defaults to 'common', and allows 'common' on advanced.
        $standalone = WorldKnowledgeCustom::create([
            'topic' => 'red_rocket_ledger',
            'basic_text' => 'An old service ledger near Sanctuary Hills.',
            'advanced_text' => 'Pre-war coolant invoices fill the back pages.',
            'advanced_tags' => 'common',
        ], $now, null, $db);
        self::assertSame(WorldKnowledgeCustom::KIND_CUSTOM_ONLY, $standalone->getKind());
        self::assertSame('common', $standalone->getBasicTags());
        self::assertSame('common', $standalone->getAdvancedTags());

        // Add a retrieval_phrase on diamond_city factory row and verify lightweight search index includes it and custom_only topics.
        $db->execQuery("UPDATE public.core_worldknowledge_article SET retrieval_phrases = 'great green jewel' WHERE source_kind = 'factory' AND canonical_topic = 'diamond_city'");
        $index = \synthWorldKnowledgeFetchSearchIndex($db);
        $groups = WorldKnowledgeRules::topicGroups($index, null, 'Tell me about the great green jewel and the red rocket ledger.');
        self::assertContains('diamond_city', $groups['line']);
        self::assertContains('red_rocket_ledger', $groups['line']);

        // Targeted fetch composes factory + addition additively and preserves custom_only standalone semantics.
        $fetched = \synthWorldKnowledgeFetchArticlesByTopics($db, ['diamond_city', 'red_rocket_ledger']);
        self::assertArrayHasKey('diamond_city', $fetched);
        self::assertSame('factory+custom', $fetched['diamond_city']['source_kind']);
        self::assertFalse($fetched['diamond_city']['standalone']);
        self::assertStringContainsString('baseball stadium', (string) $fetched['diamond_city']['topic_desc_basic']);
        self::assertStringContainsString('Caravans rest outside the main gate at dusk.', (string) $fetched['diamond_city']['topic_desc_basic']);
        self::assertStringContainsString('Security quietly audits caravan manifests.', (string) $fetched['diamond_city']['topic_desc']);

        self::assertArrayHasKey('red_rocket_ledger', $fetched);
        self::assertSame('custom', $fetched['red_rocket_ledger']['source_kind']);
        self::assertTrue($fetched['red_rocket_ledger']['standalone']);

        // WorldKnowledgeRules::selectArticle() produces 'factory+custom' from combinedFor().
        $combined = WorldknowledgeArticle::combinedFor(['diamond_city', 'red_rocket_ledger'], null, false, 0, false, true, $db);
        $dcArticle = WorldKnowledgeRules::selectArticle('diamond_city', $combined['diamond_city'], ['diamond_city_security']);
        self::assertNotNull($dcArticle);
        self::assertSame('factory+custom', $dcArticle['source']);
        self::assertSame('advanced', $dcArticle['access']);
        self::assertStringContainsString('Security quietly audits caravan manifests.', $dcArticle['content']);

        // R677 NB2: re-editing a custom article over a stock topic through WorldKnowledgeLibrary MUST NOT treat it as standalone.
        $library = new WorldKnowledgeLibrary(WorldknowledgeArticleDao::current($db));
        $stockRow = $db->fetchOne("SELECT entry_id FROM public.core_worldknowledge_article WHERE source_kind = 'factory' AND is_active AND canonical_topic = 'brotherhood_of_steel' LIMIT 1");
        self::assertIsArray($stockRow);
        $firstEdit = $library->save([
            'origin' => (int) $stockRow['entry_id'],
            'topic' => 'brotherhood_of_steel',
            'aliases' => '',
            'topic_desc' => 'First custom Brotherhood edit.',
            'knowledge_class' => 'brotherhood_of_steel',
            'topic_desc_basic' => 'Public Brotherhood summary.',
            'knowledge_class_basic' => 'common',
            'tags' => '',
            'category' => 'faction',
        ]);
        self::assertSame('replaced', $firstEdit['mode']);

        // Re-editing that custom entry_id with 'common' on knowledge_class must still be refused!
        $reEditRefused = false;
        try {
            $library->save([
                'origin' => $firstEdit['entry_id'],
                'topic' => 'brotherhood_of_steel',
                'aliases' => '',
                'topic_desc' => 'Second edit trying to smuggle common.',
                'knowledge_class' => 'common',
                'topic_desc_basic' => 'Public Brotherhood summary.',
                'knowledge_class_basic' => 'common',
                'tags' => '',
                'category' => 'faction',
            ]);
        } catch (EditError $error) {
            $reEditRefused = $error->errorCode() === 'invalid_tags';
        }
        self::assertTrue($reEditRefused, 'Re-editing a custom row over a stock article must keep rejecting common on advanced knowledge_class.');
    }

    public function testCatalogAdminPreviewDigestSyncAndCustomOnlyCollisionRefusal(): void
    {
        $db = $this->freshPgDb();

        // Preview succeeds and reports in_sync when catalog & subjects match bundled files.
        $preview = WorldKnowledgeCatalogAdmin::bundled([], false, $db);
        self::assertFalse($preview['applied']);
        self::assertSame('passed', $preview['validation']);
        self::assertTrue($preview['in_sync']);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $preview['preview_digest']);
        self::assertArrayHasKey('subjects', $preview['supplement_plans']);

        // Stale digest is refused with 409 conflict.
        $staleRefused = false;
        try {
            WorldKnowledgeCatalogAdmin::bundled(['preview_digest' => str_repeat('0', 64)], true, $db);
        } catch (EditError $error) {
            $staleRefused = $error->getStatus() === 409;
        }
        self::assertTrue($staleRefused);

        // Apply with exact reviewed preview_digest succeeds idempotently.
        $applied = WorldKnowledgeCatalogAdmin::bundled(['preview_digest' => $preview['preview_digest']], true, $db);
        self::assertTrue($applied['applied']);
        self::assertTrue($applied['was_in_sync']);

        // Collision refusal: a custom_only row sharing a bundled catalog topic blocks the entire sync atomically.
        $db->execQuery("DELETE FROM public.core_worldknowledge_article WHERE source_kind = 'factory' AND canonical_topic = 'diamond_city'");
        WorldKnowledgeCustom::create([
            'topic' => 'diamond_city',
            'basic_text' => 'Author custom_only topic colliding with stock diamond_city.',
        ], new DateTimeImmutable('now', new DateTimeZone('UTC')), null, $db);

        $collisionPreview = WorldKnowledgeCatalogAdmin::bundled([], false, $db);
        self::assertFalse($collisionPreview['plan']['would_import']);
        self::assertContains('diamond_city', $collisionPreview['plan']['collisions']);

        $collisionRefused = false;
        try {
            WorldKnowledgeCatalogAdmin::bundled(['preview_digest' => $collisionPreview['preview_digest']], true, $db);
        } catch (EditError $error) {
            $collisionRefused = $error->getStatus() === 409;
        }
        self::assertTrue($collisionRefused, 'CatalogAdmin must refuse sync when a custom_only topic collides with a bundled package topic.');
        self::assertFalse(WorldknowledgeArticleDao::current($db)->existsFactoryTopic('diamond_city'));
    }

    public function testCustomTransferJsonRoundTripAndLegacyReviewConverter(): void
    {
        $db = $this->freshPgDb();
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));

        // Clear any migrated legacy row first so export/import counts are deterministic.
        WorldKnowledgeCustomDao::current($db)->deleteAll();

        WorldKnowledgeCustom::create([
            'topic' => 'diamond_city',
            'basic_text' => 'Noodle stand stays open late.',
            'basic_tags' => 'goodneighbor',
        ], $now, null, $db);
        WorldKnowledgeCustom::create([
            'topic' => 'synth_field_manual',
            'basic_text' => 'Custom wasteland survival notes.',
        ], $now, null, $db);

        // Export native JSON.
        $exported = WorldKnowledgeCustomTransfer::export($db);
        self::assertSame(2, $exported['rows']);
        $decoded = json_decode($exported['document'], true, 64, JSON_THROW_ON_ERROR);
        self::assertSame(WorldKnowledgeImporter::CUSTOM_FORMAT, $decoded['format']);
        self::assertSame(1, $decoded['format_version']);
        $byTopic = array_column($decoded['rows'], null, 'topic');
        self::assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', (string) $byTopic['diamond_city']['factory_row_sha256']);
        self::assertNull($byTopic['synth_field_manual']['factory_row_sha256']);

        // Preview and apply removal of all authored rows with preview_digest.
        $removePreview = WorldKnowledgeCustomTransfer::remove(['operation' => 'all'], false, $db);
        self::assertFalse($removePreview['applied']);
        self::assertSame(2, $removePreview['removed']);
        $removeApply = WorldKnowledgeCustomTransfer::remove([
            'operation' => 'all',
            'preview_digest' => $removePreview['preview_digest'],
        ], true, $db);
        self::assertTrue($removeApply['applied']);
        self::assertSame(0, WorldKnowledgeCustomDao::current($db)->count());

        // Preview and apply import from the backup document restores both rows cleanly.
        $importPreview = WorldKnowledgeCustomTransfer::import(['document' => $removeApply['backup']], false, $db);
        self::assertFalse($importPreview['applied']);
        self::assertSame(2, $importPreview['inserted']);
        $importApply = WorldKnowledgeCustomTransfer::import([
            'document' => $importPreview['document'],
            'preview_digest' => $importPreview['preview_digest'],
        ], true, $db);
        self::assertTrue($importApply['applied']);
        self::assertSame(2, $importApply['inserted']);
        self::assertSame(2, WorldKnowledgeCustomDao::current($db)->count());

        // Re-importing identical document reports unchanged=2, inserted=0.
        $rePreview = WorldKnowledgeCustomTransfer::import(['document' => $importPreview['document']], false, $db);
        self::assertSame(0, $rePreview['inserted']);
        self::assertSame(2, $rePreview['unchanged']);

        // Legacy CSV converter: sorts clean append into additions, rewritten/unknown rows into review without writing DB.
        $factoryDc = WorldknowledgeArticleDao::current($db)->findByCanonicalTopic('diamond_city');
        self::assertNotNull($factoryDc);
        $dcArray = $factoryDc->toArray();
        $csvEscape = static fn (string $v): string => '"' . str_replace('"', '""', $v) . '"';
        $csvLines = [
            'topic,topic_desc,knowledge_class,topic_desc_basic,knowledge_class_basic',
            implode(',', [
                $csvEscape('diamond_city'),
                $csvEscape(trim((string) $dcArray['topic_desc']) . ' Extra appended security detail.'),
                $csvEscape(trim((string) $dcArray['knowledge_class']) . ', minutemen'),
                $csvEscape(trim((string) $dcArray['topic_desc_basic'])),
                $csvEscape(trim((string) $dcArray['knowledge_class_basic'])),
            ]),
            implode(',', [
                $csvEscape('unknown_legacy_station'),
                $csvEscape('Brand new topic not in factory catalog.'),
                $csvEscape('commonwealth'),
                $csvEscape('Basic text.'),
                $csvEscape('common'),
            ]),
        ];
        $converted = WorldKnowledgeLegacyReview::convert([
            'format' => 'csv',
            'document' => implode("\n", $csvLines),
        ]);
        self::assertTrue($converted['converted']);
        self::assertSame(2, $converted['summary']['legacy_rows']);
        self::assertSame(1, $converted['summary']['additions']);
        self::assertSame(1, $converted['summary']['review']);
        $additionsDoc = json_decode($converted['document'], true, 64, JSON_THROW_ON_ERROR);
        self::assertSame('diamond_city', $additionsDoc['rows'][0]['topic']);
        self::assertSame('Extra appended security detail.', $additionsDoc['rows'][0]['advanced_text']);
        self::assertSame('minutemen', $additionsDoc['rows'][0]['advanced_tags']);
        $reviewDoc = json_decode($converted['review_document'], true, 64, JSON_THROW_ON_ERROR);
        self::assertSame('unknown_legacy_station', $reviewDoc['rows'][0]['topic']);
        self::assertContains('not_in_catalog', $reviewDoc['rows'][0]['reasons']);
        // DB remained untouched by conversion.
        self::assertSame(2, WorldKnowledgeCustomDao::current($db)->count());
    }

    public function testDbBackedPersonSubjectsOwnArticleAndReaderTags(): void
    {
        $db = $this->freshPgDb();
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));

        // Insert a DB-only synthetic subject binding + reader tags not present in fallout_worldknowledge_subjects.csv.
        WorldKnowledgeSubjectDao::current($db)->saveRows(
            [['plugin' => 'fallout4.esm', 'formid' => '00FEDCBA', 'topic' => 'synthetic_test_scout']],
            [],
            'test-v1',
            $now
        );
        WorldKnowledgeReaderTagsDao::current($db)->saveReaderTags(
            ['synthetic_test_scout' => 'commonwealth, minutemen, bunker_hill'],
            [],
            'test-v1',
            $now
        );
        PersonSubjects::resetCache();

        $npc = [
            'npc_name' => 'Test Scout',
            'extended_data' => json_encode(['base_origin_plugin' => 'Fallout4.esm', 'baseid' => '0x00FEDCBA']),
        ];

        self::assertTrue(PersonSubjects::isOwnArticle(['canonical_topic' => 'synthetic_test_scout', 'category' => 'lore'], $npc, $db));
        self::assertFalse(PersonSubjects::isOwnArticle(['canonical_topic' => 'diamond_city', 'category' => 'location'], $npc, $db));
        self::assertSame(['commonwealth', 'minutemen', 'bunker_hill'], PersonSubjects::readerTags($npc, $db));

        // Verify WorldKnowledgeSubject::about() via core_npc + core_npc_actor.
        $npcId = (int) ($db->fetchOne(
            "INSERT INTO public.core_npc (npc_name) VALUES ('Test Scout') RETURNING id"
        )['id'] ?? 0);
        self::assertGreaterThan(0, $npcId);
        $db->execQuery(
            "INSERT INTO public.core_npc_actor (character_id, plugin, refid, base_plugin, base_formid, name)
             VALUES ({$npcId}, 'fallout4.esm', '00abcdef', 'fallout4.esm', '00fedcba', 'Test Scout')"
        );
        $about = WorldKnowledgeSubject::about($npcId, $db);
        self::assertSame(['synthetic_test_scout'], $about['topics']);
        self::assertContains('synthetic_test_scout', $about['tags']);
        self::assertContains('minutemen', $about['tags']);
        self::assertContains('bunker_hill', $about['tags']);
    }

    public function testBounded1000SlotAuditRingWrapAroundAndZeroPii(): void
    {
        $db = $this->freshPgDb();
        $db->execQuery('DELETE FROM public.core_worldknowledge_audit');

        $auditDao = WorldknowledgeAuditDao::current($db);
        $firstUuid = null;
        $lastUuid = null;
        for ($i = 1; $i <= 1025; $i++) {
            $uuid = sprintf('00000000-0000-4000-8000-%012d', $i);
            if ($i === 1) {
                $firstUuid = $uuid;
            }
            $lastUuid = $uuid;
            $routing = $i % 5 === 0 ? 'routed' : 'not_attempted';
            self::assertTrue($auditDao->recordRing($uuid, 'ok', $routing, [
                ['topic' => 'diamond_city', 'why' => 'named', 'decision' => 'included', 'access' => 'basic'],
            ]));
        }

        // Ring buffer strictly caps retained rows at 1,000.
        $total = (int) ($db->fetchOne('SELECT COUNT(*) AS c FROM public.core_worldknowledge_audit')['c'] ?? 0);
        self::assertSame(WorldknowledgeAudit::RETAINED, $total);

        // Oldest entry (1) was overwritten by wrap-around (1001); newest (1025) is retrievable by exact request_id.
        $firstPage = WorldknowledgeAudit::pageRing(10, 0, null, $firstUuid, $db);
        self::assertSame([], $firstPage['items']);

        $lastPage = WorldknowledgeAudit::pageRing(10, 0, 'routed', $lastUuid, $db);
        self::assertCount(1, $lastPage['items']);
        self::assertSame($lastUuid, $lastPage['items'][0]['request_id']);
        self::assertSame('routed', $lastPage['items'][0]['routing_outcome']);
        self::assertSame('diamond_city', $lastPage['items'][0]['topics'][0]['topic']);

        // synthWorldKnowledgeRecordAudit() never persists raw player input, NPC name, or NPC knowledge tags.
        $probeUuid = '11111111-2222-4333-8444-555555555555';
        \synthWorldKnowledgeRecordAudit($db, [
            'request_id' => $probeUuid,
            'status' => 'grounded',
            'request_type' => 'conversation',
            'npc_name' => 'Secret Informant',
            'input_text' => 'My private vault code is 88421',
            'normalized_input' => 'my private vault code is 88421',
            'context_tags' => ['secret_railroad_cell', 'minutemen'],
            'settings' => ['secret_key' => 'never_store'],
            'access_decisions' => [
                ['topic' => 'the_railroad', 'level' => 'basic', 'reason' => 'positive_class', 'source' => 'named', 'description' => 'Full body text'],
            ],
        ]);

        $stored = $db->fetchOne(
            "SELECT input_text, normalized_input, npc_name, context_tags, settings, request_id, topics
               FROM public.core_worldknowledge_audit WHERE request_id = '{$probeUuid}'"
        );
        self::assertIsArray($stored);
        self::assertSame('', (string) $stored['input_text']);
        self::assertSame('', (string) $stored['normalized_input']);
        self::assertNull($stored['npc_name']);
        self::assertSame('[]', (string) $stored['context_tags']);
        self::assertSame('{}', (string) $stored['settings']);
        self::assertStringNotContainsString('88421', json_encode($stored));
        self::assertStringNotContainsString('secret_railroad_cell', json_encode($stored));
        self::assertStringNotContainsString('Secret Informant', json_encode($stored));
    }

    public function testDynamicUpdateRuleAndGameplayCursorContactTables(): void
    {
        $db = $this->freshPgDb();
        $playthrough = 'pt-wk2a-storage-test';

        // Update rules CRUD.
        $ruleDao = WorldKnowledgeUpdateRuleDao::current($db);
        $ruleDao->saveAll([
            ['id' => 'fo4-test-rule-1', 'trigger' => 'quest_stage', 'appends' => [['topic' => 'diamond_city', 'basic_text' => 'Gate reinforced.']]],
        ]);
        $allRules = $ruleDao->all();
        self::assertArrayHasKey('fo4-test-rule-1', $allRules);
        self::assertSame('active', $allRules['fo4-test-rule-1']['status']);
        self::assertTrue($ruleDao->setStatus('fo4-test-rule-1', WorldKnowledgeUpdateRuleDao::STATUS_DISABLED));
        self::assertSame('disabled', $ruleDao->all()['fo4-test-rule-1']['status']);

        // Manual dynamic update + suppress/restore.
        $updateDao = WorldKnowledgeUpdateDao::current($db);
        $updateId = $updateDao->addManual($playthrough, [
            'topic' => 'diamond_city',
            'basic_text' => 'Guards doubled shifts around the market.',
            'gamets' => 12000,
        ]);
        self::assertGreaterThan(0, $updateId);
        $active = $updateDao->activeFor($playthrough, ['diamond_city'], true, false, 15000);
        self::assertCount(1, $active['diamond_city'] ?? []);
        self::assertTrue($updateDao->setStatus($playthrough, $updateId, WorldKnowledgeUpdateDao::STATUS_SUPPRESSED));
        self::assertSame([], $updateDao->activeFor($playthrough, ['diamond_city'], true, false, 15000));

        // Gameplay state cursors.
        $stateDao = WorldKnowledgeGameplayStateDao::current($db);
        $state = $stateDao->lockState($playthrough);
        self::assertSame(0, $state['last_event_id']);
        $state['last_event_id'] = 42;
        $state['last_party'] = [10, 20];
        $stateDao->saveState($playthrough, $state);
        $reloaded = $stateDao->lockState($playthrough);
        self::assertSame(42, $reloaded['last_event_id']);
        self::assertSame([10, 20], $reloaded['last_party']);

        // Gameplay contact days cascade cleanly when their source_event_id is deleted on save rewind.
        $eventId = (int) ($db->fetchOne(
            "INSERT INTO public.core_context_event (ts, gamets, type, data, sess, localts)
             VALUES (1, 10000000, 'dialogue', 'test', 'sess-1', 1) RETURNING rowid"
        )['rowid'] ?? 0);
        self::assertGreaterThan(0, $eventId);

        $contactDao = WorldKnowledgeGameplayContactDao::current($db);
        self::assertTrue($contactDao->addContact($playthrough, 25, 10, 'talk', 1, $eventId));
        self::assertFalse($contactDao->addContact($playthrough, 10, 25, 'talk', 1, $eventId));
        self::assertSame(1, $contactDao->contactDays($playthrough, 10, 25, 'talk'));

        $db->execQuery("DELETE FROM public.core_context_event WHERE rowid = {$eventId}");
        self::assertSame(0, $contactDao->contactDays($playthrough, 10, 25, 'talk'));
    }

    /**
     * B1 regression: bumping primary catalog version (1 modified + 1,013 unchanged) succeeds with 0 FK errors
     * and preserves 100% visibility across worldknowledge_effective, search index, retrieval, and dashboardFactoryCount();
     * importing a supplement package with article rows succeeds with 0 FK errors and surfaces primary + supplement together.
     */
    public function testPrimaryCatalogVersionUpgradeAndSupplementWithArticlesVisibility(): void
    {
        $db = $this->freshPgDb();
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $articleDao = WorldknowledgeArticleDao::current($db);
        $catalogDao = WorldknowledgeCatalogDao::current($db);

        $bundled = WorldKnowledgeImporter::loadBundled();
        $upgradedPrimary = $bundled['primary'];
        $originalVersion = $upgradedPrimary['catalog_version'];
        $upgradedPrimary['catalog_version'] = 'content-v7-probe-test';
        $upgradedPrimary['manifest']['catalog_version'] = 'content-v7-probe-test';

        // Modify exactly 1 row (diamond_city) and leave 1,013 rows unchanged.
        $modifiedCount = 0;
        foreach ($upgradedPrimary['rows'] as &$row) {
            if ($row['topic'] === 'diamond_city') {
                $row['basic_text'] .= ' Probe v7 market expansion note.';
                $row['row_sha256'] = WorldKnowledgeImporter::rowSha256([
                    'topic' => $row['topic'],
                    'aliases' => $row['aliases'],
                    'retrieval_phrases' => $row['retrieval_phrases'],
                    'topic_desc' => $row['advanced_text'],
                    'knowledge_class' => $row['advanced_tags'],
                    'topic_desc_basic' => $row['basic_text'],
                    'knowledge_class_basic' => $row['basic_tags'],
                    'tags' => $row['keywords'],
                    'category' => $row['category'],
                ]);
                $modifiedCount++;
            }
        }
        unset($row);
        self::assertSame(1, $modifiedCount);
        $upgradedPrimary['articles_sha256'] = hash('sha256', json_encode($upgradedPrimary['rows'], JSON_THROW_ON_ERROR));
        $upgradedPrimary['manifest_sha256'] = hash('sha256', json_encode($upgradedPrimary['manifest'], JSON_THROW_ON_ERROR));

        $result = WorldKnowledgeCatalogState::importCatalog($upgradedPrimary, $now, null, $db);
        self::assertSame('content-v7-probe-test', $result['catalog_version']);
        self::assertSame(0, $result['inserted']);
        self::assertSame(1, $result['updated']);
        self::assertSame(1013, $result['unchanged']);

        // Old primary catalog version was pruned with 0 FK errors; new version is active.
        self::assertNull($catalogDao->find($upgradedPrimary['catalog_id'], $originalVersion));
        $activeCatalog = $catalogDao->active();
        self::assertIsArray($activeCatalog);
        self::assertSame('content-v7-probe-test', $activeCatalog['catalog_version']);

        // All 1,014 articles remain 100% visible across effective view, dashboard count, search index, and targeted retrieval.
        $effectiveCount = (int) ($db->fetchOne("SELECT COUNT(*) AS c FROM synth.worldknowledge_effective WHERE source_kind = 'factory'")['c'] ?? 0);
        self::assertSame(1014, $effectiveCount);
        self::assertSame(1014, $articleDao->dashboardFactoryCount());

        $index = \synthWorldKnowledgeFetchSearchIndex($db);
        $indexByTopic = array_column($index, null, 'canonical_topic');
        self::assertArrayHasKey('diamond_city', $indexByTopic);
        self::assertArrayHasKey('goodneighbor', $indexByTopic);
        self::assertSame('content-v7-probe-test', $indexByTopic['diamond_city']['catalog_version']);
        self::assertSame('content-v7-probe-test', $indexByTopic['goodneighbor']['catalog_version']);

        $fetched = \synthWorldKnowledgeFetchArticlesByTopics($db, ['diamond_city', 'goodneighbor']);
        self::assertArrayHasKey('diamond_city', $fetched);
        self::assertArrayHasKey('goodneighbor', $fetched);
        self::assertStringContainsString('Probe v7 market expansion note.', (string) $fetched['diamond_city']['topic_desc_basic']);
        self::assertSame('content-v7-probe-test', $fetched['goodneighbor']['catalog_version']);

        // Import a supplement package containing new article rows (using default catalog_id to verify namespace isolation).
        $supplementRows = [
            [
                'topic' => 'acadia_observatory',
                'aliases' => 'Acadia',
                'retrieval_phrases' => 'island synth refuge',
                'basic_text' => 'Acadia is a fog-shrouded observatory on the Island.',
                'basic_tags' => 'common',
                'advanced_text' => 'DiMA leads a synth refuge inside the Acadia observatory.',
                'advanced_tags' => 'the_railroad',
                'keywords' => 'island, refuge',
                'category' => 'location',
            ],
            [
                'topic' => 'far_harbor_docks',
                'aliases' => 'Far Harbor',
                'retrieval_phrases' => 'harbor town fog condensers',
                'basic_text' => 'Far Harbor is a coastal town protected by fog condensers.',
                'basic_tags' => 'common',
                'advanced_text' => 'Captain Avery oversees the defense of the Far Harbor docks.',
                'advanced_tags' => 'minutemen',
                'keywords' => 'harbor, coast',
                'category' => 'location',
            ],
        ];
        foreach ($supplementRows as &$sRow) {
            $sRow['row_sha256'] = WorldKnowledgeImporter::rowSha256([
                'topic' => $sRow['topic'],
                'aliases' => $sRow['aliases'],
                'retrieval_phrases' => $sRow['retrieval_phrases'],
                'topic_desc' => $sRow['advanced_text'],
                'knowledge_class' => $sRow['advanced_tags'],
                'topic_desc_basic' => $sRow['basic_text'],
                'knowledge_class_basic' => $sRow['basic_tags'],
                'tags' => $sRow['keywords'],
                'category' => $sRow['category'],
            ]);
        }
        unset($sRow);
        $supplementSha = hash('sha256', json_encode($supplementRows, JSON_THROW_ON_ERROR));
        $supplementPkg = [
            'catalog_id' => $upgradedPrimary['catalog_id'],
            'catalog_version' => 'far_harbor-v1',
            'articles_sha256' => $supplementSha,
            'manifest_sha256' => $supplementSha,
            'row_count' => count($supplementRows),
            'rows' => $supplementRows,
            'subjects' => [],
            'reader_tags' => [],
        ];

        $suppResult = WorldKnowledgeCatalogState::importCatalog($supplementPkg, $now, 'far_harbor', $db);
        self::assertSame('far_harbor-v1', $suppResult['catalog_version']);
        self::assertSame(2, $suppResult['inserted']);

        // Primary (1,014) + supplement (2) = 1,016 articles all visible concurrently.
        $effectiveWithSupp = (int) ($db->fetchOne("SELECT COUNT(*) AS c FROM synth.worldknowledge_effective WHERE source_kind = 'factory'")['c'] ?? 0);
        self::assertSame(1016, $effectiveWithSupp);
        self::assertSame(1016, $articleDao->dashboardFactoryCount());

        $indexWithSupp = array_column(\synthWorldKnowledgeFetchSearchIndex($db), null, 'canonical_topic');
        self::assertArrayHasKey('diamond_city', $indexWithSupp);
        self::assertArrayHasKey('goodneighbor', $indexWithSupp);
        self::assertArrayHasKey('acadia_observatory', $indexWithSupp);
        self::assertArrayHasKey('far_harbor_docks', $indexWithSupp);

        $fetchedBoth = \synthWorldKnowledgeFetchArticlesByTopics($db, ['diamond_city', 'acadia_observatory', 'far_harbor_docks']);
        self::assertCount(3, $fetchedBoth);
        self::assertStringContainsString('fog-shrouded observatory', (string) $fetchedBoth['acadia_observatory']['topic_desc_basic']);

        // Primary active() still returns the primary catalog, not the supplement.
        self::assertSame('content-v7-probe-test', $catalogDao->active()['catalog_version']);

        // Upgrading supplement to far_harbor-v2 (1 modified + 1 unchanged) also succeeds cleanly with 0 FK errors.
        $supplementRows[0]['basic_text'] = 'Acadia is an observatory refuge high in the Island fog.';
        $supplementRows[0]['row_sha256'] = WorldKnowledgeImporter::rowSha256([
            'topic' => $supplementRows[0]['topic'],
            'aliases' => $supplementRows[0]['aliases'],
            'retrieval_phrases' => $supplementRows[0]['retrieval_phrases'],
            'topic_desc' => $supplementRows[0]['advanced_text'],
            'knowledge_class' => $supplementRows[0]['advanced_tags'],
            'topic_desc_basic' => $supplementRows[0]['basic_text'],
            'knowledge_class_basic' => $supplementRows[0]['basic_tags'],
            'tags' => $supplementRows[0]['keywords'],
            'category' => $supplementRows[0]['category'],
        ]);
        $suppV2Sha = hash('sha256', json_encode($supplementRows, JSON_THROW_ON_ERROR));
        $suppV2Result = WorldKnowledgeCatalogState::importCatalog([
            'catalog_id' => $upgradedPrimary['catalog_id'],
            'catalog_version' => 'far_harbor-v2',
            'articles_sha256' => $suppV2Sha,
            'manifest_sha256' => $suppV2Sha,
            'row_count' => count($supplementRows),
            'rows' => $supplementRows,
            'subjects' => [],
            'reader_tags' => [],
        ], $now, 'far_harbor', $db);
        self::assertSame(1, $suppV2Result['updated']);
        self::assertSame(1, $suppV2Result['unchanged']);
        self::assertSame(1016, $articleDao->dashboardFactoryCount());
    }

    /**
     * B2 + NB1 + NB2 regression on an isolated pre-WK-2A (Version20270113120900) database:
     * - B2: 1,250 legacy core_worldknowledge_audit PII rows are purged before slot NOT NULL;
     *       0 null-slot rows, 0 residual PII, 1,050 ring writes stay strictly at COUNT(*) === 1000.
     * - NB1: down() preserves edited legacy rows AND post-upgrade manual/import custom rows in core_worldknowledge_article.
     * - NB2: CatalogSync::readiness() detects 0 subject/reader_tag rows on upgraded DB and non-forced CatalogSync::sync() seeds them.
     */
    public function testUpgradePurgesLegacyAuditPiiPreservesCustomRowsOnDownAndSeedsSubjectsOnSync(): void
    {
        $settings = \synthTestDatabaseSettings();
        self::resetSharedTestConnection();

        $owner = \Synth\Core\Doctrine\SchemaMigrations::connect([
            'host' => $settings['host'],
            'port' => $settings['port'],
            'dbname' => self::$testDatabaseName,
            'username' => $settings['user'],
            'password' => $settings['password'],
        ]);
        $connection = DriverManager::getConnection([
            'driver' => 'pgsql',
            'host' => $settings['host'],
            'port' => (int) $settings['port'],
            'dbname' => self::$testDatabaseName,
            'user' => $settings['user'],
            'password' => $settings['password'],
        ]);
        try {
            // Revert the freshly bootstrapped test DB (which already has all 6 catalog packs synced in core_catalog_version)
            // to the exact pre-WK-2A floor (Version20270113120900, 88 migrations).
            $owner->revertTo('Synth\\Migrations\\Version20270113120900');

            // B2: Seed 1,250 pre-upgrade legacy audit rows containing raw PII.
            $connection->executeStatement('DELETE FROM public.core_worldknowledge_audit');
            $connection->executeStatement(<<<'SQL'
                INSERT INTO public.core_worldknowledge_audit (
                    algorithm_version, status, request_type, npc_name, input_text, normalized_input,
                    context_tags, tag_decisions, settings
                )
                SELECT
                    'legacy-v1',
                    'grounded',
                    'conversation',
                    'Preston Legacy PII ' || g,
                    'Secret launch code 99123 row ' || g,
                    'secret launch code 99123 row ' || g,
                    '["secret_minutemen_cell"]'::jsonb,
                    '[{"tag":"secret_minutemen_cell"}]'::jsonb,
                    '{"secret_setting":"alpha-99123"}'::jsonb
                  FROM generate_series(1, 1250) AS g
                SQL);
            self::assertSame(1250, (int) $connection->fetchOne('SELECT COUNT(*) FROM public.core_worldknowledge_audit'));

            // Seed one legacy custom row for NB1 edit-before-down verification.
            $connection->executeStatement(<<<'SQL'
                INSERT INTO public.core_worldknowledge_article
                    (topic, aliases, canonical_topic, topic_desc, knowledge_class, topic_desc_basic, knowledge_class_basic, tags, category, source_kind, is_active)
                VALUES
                    ('nb1_legacy_topic', 'nb1 legacy', 'nb1_legacy_topic', 'Old legacy advanced.', 'minutemen', 'Old legacy basic.', 'common', 'legacy', 'location', 'custom', TRUE)
                SQL);

            // Upgrade to Version20270114100000.
            $owner->migrate();

            // B2 assertions: 0 legacy null-slot rows, 0 residual PII, COUNT(*) <= 1000, slot is NOT NULL.
            $postUpgradeCount = (int) $connection->fetchOne('SELECT COUNT(*) FROM public.core_worldknowledge_audit');
            $nullSlots = (int) $connection->fetchOne('SELECT COUNT(*) FROM public.core_worldknowledge_audit WHERE slot IS NULL');
            $piiHits = (int) $connection->fetchOne(
                "SELECT COUNT(*) FROM public.core_worldknowledge_audit
                  WHERE coalesce(npc_name, '') LIKE '%Preston%'
                     OR input_text LIKE '%99123%'
                     OR normalized_input LIKE '%99123%'
                     OR context_tags::text LIKE '%secret_minutemen_cell%'
                     OR tag_decisions::text LIKE '%secret_minutemen_cell%'
                     OR settings::text LIKE '%alpha-99123%'"
            );
            self::assertLessThanOrEqual(1000, $postUpgradeCount);
            self::assertSame(0, $nullSlots);
            self::assertSame(0, $piiHits);

            // Verify schema constraint rejects NULL slot writes.
            $nullRejected = false;
            try {
                $connection->executeStatement(
                    "INSERT INTO public.core_worldknowledge_audit
                        (slot, algorithm_version, status, request_type, input_text, normalized_input)
                     VALUES (NULL, 'legacy-v1', 'no_match', 'conversation', '', '')"
                );
            } catch (\Throwable) {
                $nullRejected = true;
            }
            self::assertTrue($nullRejected, 'slot NOT NULL constraint must reject NULL slots');

            // Connect the runtime \sql session to the upgraded DB for ring writes (B2), CatalogSync (NB2), and custom edits (NB1).
            $upgradeSql = $this->freshPgDb();

            // B2: Write 1,050 ring rows -> exact COUNT(*) === 1000 and pageRing() never returns null-slot rows.
            $auditDao = WorldknowledgeAuditDao::current($upgradeSql);
            for ($i = 1; $i <= 1050; $i++) {
                $uuid = sprintf('22222222-0000-4000-8000-%012d', $i);
                self::assertTrue($auditDao->recordRing($uuid, 'ok', 'native', [
                    ['topic' => 'diamond_city', 'why' => 'named', 'decision' => 'included', 'access' => 'basic'],
                ]));
            }
            self::assertSame(1000, (int) ($upgradeSql->fetchOne('SELECT COUNT(*) AS c FROM public.core_worldknowledge_audit')['c'] ?? 0));
            self::assertSame(0, (int) ($upgradeSql->fetchOne('SELECT COUNT(*) AS c FROM public.core_worldknowledge_audit WHERE slot IS NULL')['c'] ?? -1));
            $page = WorldknowledgeAudit::pageRing(50, 0, null, null, $upgradeSql);
            self::assertCount(50, $page['items']);
            foreach ($page['items'] as $item) {
                self::assertIsInt($item['slot']);
                self::assertNotNull($item['request_id']);
            }

            // NB2: Upgraded DB starts with 0 subjects & 0 reader_tags -> readiness reports not ready,
            // then non-forced CatalogSync::sync() seeds them cleanly!
            $beforeReadiness = CatalogSync::readiness($upgradeSql);
            self::assertFalse($beforeReadiness['ready']);
            self::assertContains('worldknowledge_subjects', $beforeReadiness['empty']);
            self::assertContains('worldknowledge_reader_tags', $beforeReadiness['empty']);

            $serverRoot = dirname(__DIR__, 2);
            $syncReport = CatalogSync::sync($upgradeSql, $serverRoot, false);
            self::assertTrue($syncReport['readiness']['ready']);
            self::assertSame(423, $syncReport['readiness']['counts']['worldknowledge_subjects']);
            self::assertSame(154, $syncReport['readiness']['counts']['worldknowledge_reader_tags']);
            $wkStatus = WorldKnowledgeCatalogState::status($upgradeSql);
            self::assertSame(423, $wkStatus['subject_bindings']);
            self::assertSame(154, $wkStatus['reader_tag_topics']);
            self::assertArrayHasKey('subjects', $wkStatus['supplements']);

            // NB1: Modify migrated legacy row AND create post-upgrade manual + import rows before down().
            $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
            $customDao = WorldKnowledgeCustomDao::current($upgradeSql);
            $customDao->updateAuthored('nb1_legacy_topic', [
                'basic_text' => 'Updated legacy basic after upgrade.',
                'advanced_text' => 'Updated legacy advanced after upgrade.',
            ], $now);
            $customDao->insert([
                'topic' => 'nb1_manual_topic',
                'kind' => 'custom_only',
                'source' => 'manual',
                'basic_text' => 'Post-upgrade manual basic note.',
                'basic_tags' => 'common',
                'advanced_text' => 'Post-upgrade manual advanced note.',
                'advanced_tags' => 'minutemen',
                'aliases' => 'nb1 manual',
                'tags' => 'manual',
                'category' => 'location',
                'provenance' => ['origin' => 'test'],
            ], $now, $now);
            $customDao->insert([
                'topic' => 'nb1_import_topic',
                'kind' => 'custom_only',
                'source' => 'import',
                'basic_text' => 'Post-upgrade imported basic note.',
                'basic_tags' => 'common',
                'advanced_text' => null,
                'advanced_tags' => null,
                'aliases' => 'nb1 import',
                'tags' => 'import',
                'category' => 'concept',
                'provenance' => ['origin' => 'test_import'],
            ], $now, $now);

            $upgradeSql->close();
            \Synth\Bootstrap::forget('db');
            \sql::resetConnection();

            // NB1: Run down() and verify edited legacy + manual + import rows are ALL preserved in core_worldknowledge_article.
            $owner->revertTo('Synth\\Migrations\\Version20270113120900');
            $preserved = $connection->fetchAllAssociative(
                "SELECT canonical_topic, topic_desc_basic, topic_desc, aliases
                   FROM public.core_worldknowledge_article
                  WHERE source_kind = 'custom' AND is_active
                    AND canonical_topic IN ('nb1_legacy_topic', 'nb1_manual_topic', 'nb1_import_topic')
                  ORDER BY canonical_topic"
            );
            $byTopic = array_column($preserved, null, 'canonical_topic');
            self::assertCount(3, $byTopic);
            self::assertSame('Updated legacy basic after upgrade.', $byTopic['nb1_legacy_topic']['topic_desc_basic']);
            self::assertSame('Updated legacy advanced after upgrade.', $byTopic['nb1_legacy_topic']['topic_desc']);
            self::assertSame('Post-upgrade manual basic note.', $byTopic['nb1_manual_topic']['topic_desc_basic']);
            self::assertSame('Post-upgrade manual advanced note.', $byTopic['nb1_manual_topic']['topic_desc']);
            self::assertSame('Post-upgrade imported basic note.', $byTopic['nb1_import_topic']['topic_desc_basic']);

            // Re-running up() migrates all 3 preserved rows right back into core_worldknowledge_custom.
            $owner->migrate();
            self::assertSame(
                3,
                (int) $connection->fetchOne(
                    "SELECT COUNT(*) FROM public.core_worldknowledge_custom
                      WHERE topic IN ('nb1_legacy_topic', 'nb1_manual_topic', 'nb1_import_topic')"
                )
            );
        } finally {
            $connection->close();
            $owner->close();
        }
    }

    /**
     * B3 regression: synthWorldKnowledgeRecordAudit() accurately maps every WorldKnowledgeTopicRouter::OUTCOME_*
     * + native-match turns, and WorldKnowledgeManager propagates boundArticles() decisions (article_limit,
     * character_budget, duplicate_text) into the audit ring's topics JSON with zero PII.
     */
    public function testAuditRingMapsAllRouterOutcomesAndPropagatesBoundDecisions(): void
    {
        $db = $this->freshPgDb();
        $db->execQuery('DELETE FROM public.core_worldknowledge_audit');

        // 1. Direct mapping for every router outcome + native match.
        $cases = [
            ['uuid' => '33333333-0000-4000-8000-000000000001', 'fallback' => ['outcome' => WorldKnowledgeTopicRouter::OUTCOME_MATCHED, 'reason' => 'matched'], 'grounded' => [], 'expected' => 'routed'],
            ['uuid' => '33333333-0000-4000-8000-000000000002', 'fallback' => ['outcome' => WorldKnowledgeTopicRouter::OUTCOME_DISABLED, 'reason' => 'no_connector'], 'grounded' => [], 'expected' => 'no_connector'],
            ['uuid' => '33333333-0000-4000-8000-000000000003', 'fallback' => ['outcome' => WorldKnowledgeTopicRouter::OUTCOME_FAILED, 'reason' => ChoiceResult::REASON_TIMEOUT], 'grounded' => [], 'expected' => 'timeout'],
            ['uuid' => '33333333-0000-4000-8000-000000000004', 'fallback' => ['outcome' => WorldKnowledgeTopicRouter::OUTCOME_FAILED, 'reason' => ChoiceResult::REASON_CALL_FAILED], 'grounded' => [], 'expected' => 'error'],
            ['uuid' => '33333333-0000-4000-8000-000000000005', 'fallback' => ['outcome' => WorldKnowledgeTopicRouter::OUTCOME_FAILED, 'reason' => 'outside_shortlist'], 'grounded' => [], 'expected' => 'failed'],
            ['uuid' => '33333333-0000-4000-8000-000000000006', 'fallback' => ['outcome' => WorldKnowledgeTopicRouter::OUTCOME_SHORTLIST_EMPTY, 'reason' => 'shortlist_empty'], 'grounded' => [], 'expected' => 'no_shortlist'],
            ['uuid' => '33333333-0000-4000-8000-000000000007', 'fallback' => ['outcome' => WorldKnowledgeTopicRouter::OUTCOME_NONE, 'reason' => 'none'], 'grounded' => [], 'expected' => 'none'],
            ['uuid' => '33333333-0000-4000-8000-000000000008', 'fallback' => [], 'grounded' => [['topic' => 'diamond_city', 'source' => 'named', 'rank' => 0]], 'expected' => 'native'],
        ];

        foreach ($cases as $case) {
            \synthWorldKnowledgeRecordAudit($db, [
                'request_id' => $case['uuid'],
                'status' => 'grounded',
                'request_type' => 'conversation',
                'fallback' => $case['fallback'],
                'grounded_matches' => $case['grounded'],
                'access_decisions' => [],
            ]);
            $page = WorldknowledgeAudit::pageRing(5, 0, null, $case['uuid'], $db);
            self::assertCount(1, $page['items'], "Missing audit row for {$case['expected']}");
            self::assertSame($case['expected'], $page['items'][0]['routing_outcome']);
            self::assertNotSame('not_attempted', $page['items'][0]['routing_outcome']);
        }

        // 2. End-to-end WorldKnowledgeManager propagation of duplicate_text, article_limit, and character_budget.
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $customDao = WorldKnowledgeCustomDao::current($db);
        $dupText = 'Identical repeated chronicle text about the eastern sea wall.';
        $longBlock = str_repeat('Detailed archival chronicle of the northern relay station and its pre-war transmitters. ', 24);
        $customDao->insert([
            'topic' => 'bound_alpha_topic',
            'kind' => 'custom_only',
            'source' => 'manual',
            'basic_text' => $dupText,
            'basic_tags' => 'common',
            'advanced_text' => null,
            'advanced_tags' => null,
            'aliases' => 'bound alpha',
            'tags' => 'test',
            'category' => 'location',
            'provenance' => [],
        ], $now, $now);
        $customDao->insert([
            'topic' => 'bound_beta_topic',
            'kind' => 'custom_only',
            'source' => 'manual',
            'basic_text' => $dupText,
            'basic_tags' => 'common',
            'advanced_text' => null,
            'advanced_tags' => null,
            'aliases' => 'bound bravo',
            'tags' => 'test',
            'category' => 'location',
            'provenance' => [],
        ], $now, $now);
        $customDao->insert([
            'topic' => 'bound_gamma_topic',
            'kind' => 'custom_only',
            'source' => 'manual',
            'basic_text' => 'Gamma outpost sits north of the flooded quarry.',
            'basic_tags' => 'common',
            'advanced_text' => null,
            'advanced_tags' => null,
            'aliases' => 'bound gamma',
            'tags' => 'test',
            'category' => 'location',
            'provenance' => [],
        ], $now, $now);
        $customDao->insert([
            'topic' => 'bound_delta_topic',
            'kind' => 'custom_only',
            'source' => 'manual',
            'basic_text' => 'Delta outpost guards the southern rail bridge.',
            'basic_tags' => 'common',
            'advanced_text' => null,
            'advanced_tags' => null,
            'aliases' => 'bound delta',
            'tags' => 'test',
            'category' => 'location',
            'provenance' => [],
        ], $now, $now);

        $character = new PlacedCharacter(
            'chr:bound-test',
            ['display_name' => 'Private Scout PII'],
            1,
            [
                'npc_name' => 'Private Scout PII',
                'race' => 'HumanRace',
                'worldknowledge_tags' => 'commonwealth,secret_unit_tag',
                'metadata' => '{}',
                'extended_data' => '{}',
            ],
            ['id' => 1, 'label' => 'Test Profile', 'metadata' => '{"WORLDKNOWLEDGE_RESULT_LIMIT":2}'],
            []
        );

        // 2a. Trigger duplicate_text + article_limit (result_limit = 2).
        $limitUuid = '44444444-0000-4000-8000-000000000001';
        $managerLimit = new WorldKnowledgeManager($db, ['WORLDKNOWLEDGE_RESULT_LIMIT' => 2], new GeneralSettingsDao($db));
        $reqLimit = new TurnRequest(
            [
                'type' => 'input_text',
                'request_id' => $limitUuid,
                'payload' => ['text' => 'Tell me about bound alpha, bound bravo, bound gamma, and bound delta.'],
            ],
            [
                'player' => ['display_name' => 'Nora'],
                'payload' => [
                    'playthrough_id' => 'pt-b3-bound',
                    'world' => ['location' => 'Unknown', 'worldspace' => 'Unknown', 'game_time_ticks' => 1000],
                    'audience' => [],
                ],
            ]
        );
        $xmlLimit = $managerLimit->context($reqLimit, $character, []);
        self::assertStringContainsString('topic="bound_alpha_topic"', $xmlLimit);
        self::assertStringContainsString('topic="bound_gamma_topic"', $xmlLimit);

        $limitAudit = WorldknowledgeAudit::pageRing(5, 0, null, $limitUuid, $db);
        self::assertCount(1, $limitAudit['items']);
        self::assertSame('native', $limitAudit['items'][0]['routing_outcome']);
        $decisionsByTopic = array_column($limitAudit['items'][0]['topics'], 'decision', 'topic');
        self::assertSame('included', $decisionsByTopic['bound_alpha_topic'] ?? null);
        self::assertSame('duplicate_text', $decisionsByTopic['bound_beta_topic'] ?? null);
        self::assertSame('included', $decisionsByTopic['bound_gamma_topic'] ?? null);
        self::assertSame('article_limit', $decisionsByTopic['bound_delta_topic'] ?? null);
        $auditJson = json_encode($limitAudit['items'][0], JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('Private Scout PII', $auditJson);
        self::assertStringNotContainsString('secret_unit_tag', $auditJson);

        // 2b. Trigger character_budget (result_limit = 5 with 4 long articles exceeding MAX_TOTAL_CHARS).
        foreach (['budget_one_topic', 'budget_two_topic', 'budget_three_topic', 'budget_four_topic'] as $idx => $bTopic) {
            $customDao->insert([
                'topic' => $bTopic,
                'kind' => 'custom_only',
                'source' => 'manual',
                'basic_text' => "Section {$idx}: " . $longBlock,
                'basic_tags' => 'common',
                'advanced_text' => null,
                'advanced_tags' => null,
                'aliases' => str_replace('_', ' ', $bTopic),
                'tags' => 'test',
                'category' => 'location',
                'provenance' => [],
            ], $now, $now);
        }
        $budgetUuid = '44444444-0000-4000-8000-000000000002';
        $managerBudget = new WorldKnowledgeManager($db, ['WORLDKNOWLEDGE_RESULT_LIMIT' => 5], new GeneralSettingsDao($db));
        $reqBudget = new TurnRequest(
            [
                'type' => 'input_text',
                'request_id' => $budgetUuid,
                'payload' => ['text' => 'Tell me about budget one topic, budget two topic, budget three topic, and budget four topic.'],
            ],
            [
                'player' => ['display_name' => 'Nora'],
                'payload' => [
                    'playthrough_id' => 'pt-b3-budget',
                    'world' => ['location' => 'Unknown', 'worldspace' => 'Unknown', 'game_time_ticks' => 1000],
                    'audience' => [],
                ],
            ]
        );
        $budgetCharacter = new PlacedCharacter(
            'chr:bound-budget-test',
            ['display_name' => 'Private Scout PII'],
            1,
            [
                'npc_name' => 'Private Scout PII',
                'race' => 'HumanRace',
                'worldknowledge_tags' => 'commonwealth,secret_unit_tag',
                'metadata' => '{}',
                'extended_data' => '{}',
            ],
            ['id' => 1, 'label' => 'Test Profile', 'metadata' => '{"WORLDKNOWLEDGE_RESULT_LIMIT":5}'],
            []
        );
        $managerBudget->context($reqBudget, $budgetCharacter, []);
        $budgetAudit = WorldknowledgeAudit::pageRing(5, 0, null, $budgetUuid, $db);
        self::assertCount(1, $budgetAudit['items']);
        $budgetDecisions = array_column($budgetAudit['items'][0]['topics'], 'decision', 'topic');
        self::assertContains('character_budget', array_values($budgetDecisions));
    }

    /**
     * B4 regression: CatalogSync::sync($db, $root, true) enforces core_worldknowledge_catalog_state FOR UPDATE lock
     * and WorldKnowledgeCustomDao::customOnlyTopicsIn() collision refusal, leaving DB untouched with 0 split-brain rows.
     */
    public function testCatalogSyncRefusesCustomOnlyCollisionWithoutMutatingDatabase(): void
    {
        $db = $this->freshPgDb();
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));

        // Simulate a stock topic (abernathy_farm) authored as custom_only before factory sync.
        $db->execQuery("DELETE FROM public.core_worldknowledge_article WHERE source_kind = 'factory' AND canonical_topic = 'abernathy_farm'");
        WorldKnowledgeCustomDao::current($db)->insert([
            'topic' => 'abernathy_farm',
            'kind' => 'custom_only',
            'source' => 'manual',
            'basic_text' => 'Custom-only Abernathy chronicle authored before catalog sync.',
            'basic_tags' => 'common',
            'advanced_text' => null,
            'advanced_tags' => null,
            'aliases' => 'Abernathy',
            'tags' => 'farm',
            'category' => 'location',
            'provenance' => [],
        ], $now, $now);

        $serverRoot = dirname(__DIR__, 2);
        $caught = null;
        try {
            CatalogSync::sync($db, $serverRoot, true);
        } catch (DomainException $e) {
            $caught = $e;
        }
        self::assertInstanceOf(DomainException::class, $caught);
        self::assertStringContainsString(WorldKnowledgeCatalogState::COLLISION, $caught->getMessage());
        self::assertStringContainsString('abernathy_farm', $caught->getMessage());

        // DB left untouched: 0 factory rows for abernathy_farm (no split-brain), custom_only preserved, 0 duplicate search-index entries.
        $factoryMatches = (int) ($db->fetchOne("SELECT COUNT(*) AS c FROM public.core_worldknowledge_article WHERE source_kind = 'factory' AND is_active AND canonical_topic = 'abernathy_farm'")['c'] ?? -1);
        self::assertSame(0, $factoryMatches);
        $customRow = WorldKnowledgeCustomDao::current($db)->find('abernathy_farm');
        self::assertNotNull($customRow);
        self::assertSame('custom_only', $customRow->toArray()['kind']);

        $index = \synthWorldKnowledgeFetchSearchIndex($db);
        $abernathyEntries = array_values(array_filter(
            $index,
            static fn (array $entry): bool => $entry['canonical_topic'] === 'abernathy_farm'
        ));
        self::assertCount(1, $abernathyEntries);
        self::assertSame('custom', $abernathyEntries[0]['source_kind']);
    }

    /**
     * NB3 regression: WorldKnowledgeLegacyReview::convert() forwards custom $rootPath to
     * WorldKnowledgeImporter::reviewLegacy() so non-default bundled roots are respected end-to-end.
     */
    public function testLegacyReviewConvertForwardsCustomRootPath(): void
    {
        $tmpRoot = sys_get_temp_dir() . '/wk2a2_legacy_root_' . bin2hex(random_bytes(4));
        $dataDir = $tmpRoot . '/data';
        mkdir($dataDir, 0775, true);
        try {
            $serverData = dirname(__DIR__, 2) . '/data';
            $manifest = json_decode((string) file_get_contents($serverData . '/fallout_worldknowledge_manifest.json'), true, 512, JSON_THROW_ON_ERROR);
            $manifest['catalog_version'] = 'custom-root-v99';
            copy($serverData . '/' . basename((string) $manifest['csv_file']), $dataDir . '/' . basename((string) $manifest['csv_file']));
            $vocabFile = basename((string) $manifest['knowledge_vocabulary']['file']);
            copy($serverData . '/' . $vocabFile, $dataDir . '/' . $vocabFile);
            file_put_contents(
                $dataDir . '/fallout_worldknowledge_manifest.json',
                json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
            );

            $legacyJson = json_encode([[
                'topic' => 'custom_root_only_topic',
                'aliases' => 'custom root topic',
                'topic_desc' => 'Advanced text for custom root test.',
                'knowledge_class' => 'minutemen',
                'topic_desc_basic' => 'Basic text for custom root test.',
                'knowledge_class_basic' => 'common',
                'tags' => 'test',
                'category' => 'location',
            ]], JSON_THROW_ON_ERROR);

            $converted = WorldKnowledgeLegacyReview::convert([
                'format' => 'json',
                'document' => $legacyJson,
            ], $tmpRoot);

            self::assertTrue($converted['converted']);
            self::assertSame('custom-root-v99', $converted['catalog_version']);
            $importDoc = json_decode((string) $converted['document'], true, 512, JSON_THROW_ON_ERROR);
            $reviewDoc = json_decode((string) $converted['review_document'], true, 512, JSON_THROW_ON_ERROR);
            self::assertSame('custom-root-v99', $importDoc['catalog_version']);
            self::assertSame('custom-root-v99', $reviewDoc['catalog_version']);
            self::assertSame(1, $converted['summary']['review']);
            self::assertCount(1, $reviewDoc['rows']);
            self::assertSame('custom_root_only_topic', $reviewDoc['rows'][0]['topic']);
        } finally {
            foreach (glob($dataDir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dataDir);
            @rmdir($tmpRoot);
        }
    }
}
