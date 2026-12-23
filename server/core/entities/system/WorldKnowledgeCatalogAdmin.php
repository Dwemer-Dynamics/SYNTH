<?php

// Reviews and explicitly syncs the bundled World Knowledge catalog and supplements using preview-digest atomic locks.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use DateTimeImmutable;
use DateTimeZone;
use ErrorException;
use InvalidArgumentException;
use Synth\Core\DbManager\Dao\WorldknowledgeArticleDao;
use Synth\Core\DbManager\Dao\WorldKnowledgeCatalogStateDao;
use Synth\Core\DbManager\Editor\EditError;
use Synth\Managers\WorldKnowledgeManager\WorldKnowledgeImporter;

final class WorldKnowledgeCatalogAdmin
{
    /** Reads marker, row counts and exact supplied categories together under the lock. */
    public static function status(?object $db = null): array
    {
        $stateDao = WorldKnowledgeCatalogStateDao::current($db);
        $articleDao = WorldknowledgeArticleDao::current($db);

        return $stateDao->withLock(static function () use ($articleDao, $db): array {
            $status = self::statusSnapshot($db);
            $status['categories'] = $articleDao->categories();

            return $status;
        });
    }

    /** Validates the bundled catalog again and binds explicit apply to the reviewed preview_digest. */
    public static function bundled(array $body, bool $apply, ?object $db = null, ?string $rootPath = null): array
    {
        if (array_diff(array_keys($body), $apply ? ['preview_digest'] : []) !== []
            || ($apply && (!is_string($body['preview_digest'] ?? null) || preg_match('/\A[0-9a-f]{64}\z/', $body['preview_digest']) !== 1))) {
            throw new InvalidArgumentException('Preview accepts an empty object; apply requires only the reviewed preview_digest.');
        }

        set_error_handler(static function (int $severity): never {
            throw new ErrorException('Bundled World Knowledge package cannot be read.', 0, $severity);
        }, E_WARNING);
        try {
            $bundled = WorldKnowledgeImporter::loadBundled($rootPath);
            $package = $bundled['primary'];
        } catch (InvalidArgumentException|ErrorException|\RuntimeException) {
            throw EditError::invalid('The bundled World Knowledge package is unavailable or failed validation. No changes were made.');
        } finally {
            restore_error_handler();
        }

        $stateDao = WorldKnowledgeCatalogStateDao::current($db);
        $articleDao = WorldknowledgeArticleDao::current($db);

        return $stateDao->withLock(static function () use ($package, $bundled, $body, $apply, $articleDao, $db): array {
            $status = self::statusSnapshot($db);
            $metadata = array_intersect_key($package, array_flip(['catalog_id', 'catalog_version', 'articles_sha256', 'manifest_sha256', 'row_count']));
            $plan = WorldKnowledgeCatalogState::planImport($package, null, $db);
            sort($plan['collisions'], SORT_STRING);

            $supplementPlans = [];
            foreach ($bundled['supplements'] as $name => $supplement) {
                $supplementPlans[$name] = WorldKnowledgeCatalogState::planImport($supplement, $name, $db);
                sort($supplementPlans[$name]['collisions'], SORT_STRING);
            }

            $checksums = $articleDao->checksums();
            ksort($checksums, SORT_STRING);
            $digest = hash('sha256', json_encode([$metadata, $status, $plan, $supplementPlans, $checksums], JSON_THROW_ON_ERROR));

            if ($apply && !hash_equals($digest, $body['preview_digest'])) {
                throw EditError::conflict('The package or catalog changed. Review the bundled catalog again.');
            }
            if ($apply && !$plan['would_import']) {
                throw EditError::conflict('Custom-only topics collide with the bundled package. Resolve them explicitly; no catalog rows were changed.');
            }
            $supplementBlocked = array_filter($supplementPlans, static fn (array $supplementPlan): bool =>
                $supplementPlan['collisions'] !== []
                || $supplementPlan['owned_elsewhere'] !== []
                || $supplementPlan['subject_unknown_topics'] !== []);
            if ($apply && $supplementBlocked !== []) {
                throw EditError::conflict('Topics of a bundled supplement collide with your custom-only topics or another package. Resolve them explicitly; no catalog rows were changed.');
            }

            $inSync = $status['catalog_version'] === $metadata['catalog_version']
                && $status['articles_sha256'] === $metadata['articles_sha256']
                && $status['manifest_sha256'] === $metadata['manifest_sha256']
                && $status['package_row_count'] === $metadata['row_count']
                && $plan['inserted'] === 0 && $plan['updated'] === 0 && $plan['would_import'];

            $supplementSync = [];
            foreach ($bundled['supplements'] as $name => $supplement) {
                $stored = $status['supplements'][$name] ?? [];
                $supplementSync[$name] = ($stored['catalog_version'] ?? null) === $supplement['catalog_version']
                    && ($stored['articles_sha256'] ?? null) === $supplement['articles_sha256']
                    && $supplementPlans[$name]['inserted'] === 0 && $supplementPlans[$name]['updated'] === 0
                    && $supplementPlans[$name]['subjects']['inserted'] === 0 && $supplementPlans[$name]['subjects']['updated'] === 0
                    && $supplementPlans[$name]['reader_tags']['inserted'] === 0 && $supplementPlans[$name]['reader_tags']['updated'] === 0;
            }
            $supplementsInSync = !in_array(false, $supplementSync, true);

            $result = null;
            $supplementResults = [];
            if ($apply) {
                $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
                $result = $inSync
                    ? [
                        'catalog_version' => $metadata['catalog_version'],
                        'inserted' => 0,
                        'updated' => 0,
                        'unchanged' => $plan['unchanged'],
                        'kept_absent' => $plan['kept_absent'],
                        'custom_rows' => array_sum($status['custom_rows']),
                    ]
                    : WorldKnowledgeCatalogState::importCatalog($package, $now, null, $db);

                foreach ($bundled['supplements'] as $name => $supplement) {
                    $supplementResults[$name] = $supplementSync[$name]
                        ? ['catalog_version' => $supplement['catalog_version'], 'inserted' => 0, 'updated' => 0]
                        : WorldKnowledgeCatalogState::importCatalog($supplement, $now, $name, $db);
                }
            }

            return [
                'applied' => $apply,
                'validation' => 'passed',
                'package' => $metadata,
                'plan' => $plan,
                'supplement_plans' => $supplementPlans,
                'supplement_results' => $supplementResults,
                'was_in_sync' => $inSync && $supplementsInSync,
                'in_sync' => $apply || ($inSync && $supplementsInSync),
                'preview_digest' => $digest,
                'result' => $result,
                'status' => $apply ? self::statusSnapshot($db) : $status,
            ];
        });
    }

    /** @return array<string, mixed> */
    private static function statusSnapshot(?object $db): array
    {
        $status = WorldKnowledgeCatalogState::status($db);
        ksort($status['custom_rows'], SORT_STRING);
        $status['imported_at'] = WorldKnowledgeCatalogState::current($db)?->getImportedAt()?->format('Y-m-d\TH:i:s.uP');

        return $status;
    }
}
