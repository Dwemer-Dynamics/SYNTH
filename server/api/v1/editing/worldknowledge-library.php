<?php

declare(strict_types=1);

/**
 * Serves the World Knowledge library API: both the 4-mode additive custom overlay contract
 * (factory / override / custom / new, backed by core_worldknowledge_custom via WorldKnowledgeCustom)
 * AND backwards-compatible legacy WorldKnowledgeLibrary writes.
 *
 * Additive 4-mode custom overlay routes:
 * - GET    edit/worldknowledge-library/{topic}         returns stock (factory) + custom overlay fields + mode
 *          ('factory' | 'override' | 'custom') + effective composed preview.
 * - POST   edit/worldknowledge-library/custom          creates additive overlay on stock topic or standalone custom_only topic.
 * - PATCH  edit/worldknowledge-library/{topic}         minimal PATCH diff on custom overlay (creates addition on first edit of stock topic).
 * - DELETE edit/worldknowledge-library/{topic}         removes custom overlay or standalone custom_only topic
 *          (supports optional preview_digest body via WorldKnowledgeCustomTransfer::remove()).
 *
 * Backwards-compatible legacy routes (preserved 100%):
 * - POST   edit/worldknowledge-library                 saves via WorldKnowledgeLibrary::save() when legacy fields are sent,
 *          or via WorldKnowledgeCustom::create() when additive overlay fields (basic_text/advanced_text/basic_tags/advanced_tags) are sent.
 * - POST   edit/worldknowledge-library/{entry_id}/remove   removes legacy custom entry_id.
 * - POST   edit/worldknowledge-library/{entry_id}/recover  recovers legacy custom entry_id.
 */

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/RequestBody.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';
require_once dirname(__DIR__, 3) . '/managers/WorldKnowledgeManager/Native/worldknowledge_topic.php';

use Synth\Core\DbManager\Dao\WorldknowledgeArticleDao;
use Synth\Core\DbManager\Dao\WorldKnowledgeCustomDao;
use Synth\Core\DbManager\Database;
use Synth\Core\DbManager\Editor\EditError;
use Synth\Core\Entities\System\WorldKnowledgeCustom;
use Synth\Core\Entities\System\WorldKnowledgeCustomTransfer;
use Synth\Managers\WorldKnowledgeManager\WorldKnowledgeLibrary;
use Synth\Managers\WorldKnowledgeManager\WorldKnowledgeRules;
use Synth\Managers\WorldKnowledgeManager\WorldKnowledgeUpdateRules;
use Synth\Managers\WorldKnowledgeManager\WorldKnowledgeValues;

if (!function_exists('synthDispatchWorldKnowledgeLibraryApi')) {
    /**
     * Pure testable dispatcher for edit/worldknowledge-library routes.
     *
     * @param array<string, mixed> $query
     * @param array<string, mixed>|null $body
     * @return array{status: int, body: array<string, mixed>, allow?: string}
     */
    function synthDispatchWorldKnowledgeLibraryApi(
        string $method,
        string $route,
        array $query = [],
        ?array $body = null,
        ?object $db = null
    ): array {
        $parts = array_map('rawurldecode', explode('/', trim($route, '/')));
        if (count($parts) < 2 || $parts[0] !== 'edit' || $parts[1] !== 'worldknowledge-library') {
            return ['status' => 404, 'body' => ['ok' => false, 'error' => 'Route not found', 'code' => 'not_found']];
        }
        if ($query !== []) {
            return ['status' => 400, 'body' => ['ok' => false, 'error' => 'This route accepts no query parameters.', 'code' => 'unknown_parameter']];
        }

        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        try {
            // 1. Legacy remove / recover on numeric entry_id: POST edit/worldknowledge-library/{entry_id}/remove|recover
            if (count($parts) === 4 && in_array($parts[3], ['remove', 'recover'], true)) {
                if ($method !== 'POST') {
                    return ['status' => 405, 'allow' => 'POST', 'body' => ['ok' => false, 'error' => 'Method not allowed', 'code' => 'method_not_allowed']];
                }
                if ($body !== null && $body !== []) {
                    throw EditError::invalid('Send an empty JSON object.', 'bad_body');
                }
                $library = new WorldKnowledgeLibrary(WorldknowledgeArticleDao::current($db));
                $parts[3] === 'remove' ? $library->remove($parts[2]) : $library->recover($parts[2]);

                return ['status' => 200, 'body' => ['ok' => true, 'entry_id' => (int) $parts[2], 'active' => $parts[3] === 'recover']];
            }

            // 2. Explicit additive create: POST edit/worldknowledge-library/custom
            //    (GET/HEAD/PATCH/DELETE on /custom fall through to the {topic} handler below.)
            if ($method === 'POST' && count($parts) === 3 && $parts[2] === 'custom') {
                if (!is_array($body)) {
                    return ['status' => 400, 'body' => ['ok' => false, 'error' => 'Send a JSON object.', 'code' => 'bad_body']];
                }
                $saved = WorldKnowledgeCustom::create($body, $now, null, $db);

                return ['status' => 201, 'body' => ['ok' => true, 'mode' => $saved->toArray()['kind'] === WorldKnowledgeCustom::KIND_ADDITION ? 'override' : 'custom', 'item' => $saved->toArray()]];
            }

            // 3. Topic-addressed 4-mode additive overlay: GET | PATCH | DELETE edit/worldknowledge-library/{topic}
            if (count($parts) === 3) {
                $topic = \synthWorldKnowledgeNormalizeCanonicalTopic($parts[2]);
                if ($topic === '') {
                    return ['status' => 400, 'body' => ['ok' => false, 'error' => 'Invalid topic.', 'code' => 'invalid_topic']];
                }

                if (in_array($method, ['GET', 'HEAD'], true)) {
                    $payload = synthWorldKnowledgeLibraryInspectTopic($topic, $db);
                    if ($payload === null) {
                        return ['status' => 404, 'body' => ['ok' => false, 'error' => "Topic {$topic} not found.", 'code' => 'not_found']];
                    }

                    return ['status' => 200, 'body' => ['ok' => true] + $payload];
                }

                if ($method === 'PATCH') {
                    if (!is_array($body)) {
                        return ['status' => 400, 'body' => ['ok' => false, 'error' => 'Send a JSON object.', 'code' => 'bad_body']];
                    }
                    $existingCustom = WorldKnowledgeCustom::find($topic, $db);
                    if ($existingCustom === null) {
                        // First additive edit on a stock topic: create the addition overlay cleanly.
                        $created = WorldKnowledgeCustom::create(['topic' => $topic] + $body, $now, null, $db);
                        $inspected = synthWorldKnowledgeLibraryInspectTopic($topic, $db);

                        return ['status' => 200, 'body' => ['ok' => true, 'created' => true, 'item' => $created->toArray()] + ($inspected ?? [])];
                    }
                    $updated = WorldKnowledgeCustom::update($topic, $body, $now, null, $db);
                    $inspected = synthWorldKnowledgeLibraryInspectTopic($topic, $db);

                    return ['status' => 200, 'body' => ['ok' => true, 'created' => false, 'item' => $updated->toArray()] + ($inspected ?? [])];
                }

                if ($method === 'DELETE') {
                    if (is_array($body) && isset($body['preview_digest'])) {
                        $removed = WorldKnowledgeCustomTransfer::remove([
                            'operation' => 'one',
                            'topic' => $topic,
                            'preview_digest' => $body['preview_digest'],
                        ], true, $db);

                        return ['status' => 200, 'body' => ['ok' => true] + $removed];
                    }
                    if (WorldKnowledgeCustom::find($topic, $db) === null) {
                        return ['status' => 404, 'body' => ['ok' => false, 'error' => "No custom overlay exists for {$topic}.", 'code' => 'not_found']];
                    }
                    WorldKnowledgeCustom::remove($topic, null, $db);

                    return ['status' => 200, 'body' => ['ok' => true, 'topic' => $topic, 'removed' => true]];
                }

                return ['status' => 405, 'allow' => 'GET, HEAD, PATCH, DELETE', 'body' => ['ok' => false, 'error' => 'Method not allowed', 'code' => 'method_not_allowed']];
            }

            // 4. Root collection: POST edit/worldknowledge-library
            if (count($parts) === 2) {
                if ($method !== 'POST') {
                    return ['status' => 405, 'allow' => 'POST', 'body' => ['ok' => false, 'error' => 'Method not allowed', 'code' => 'method_not_allowed']];
                }
                if (!is_array($body)) {
                    return ['status' => 400, 'body' => ['ok' => false, 'error' => 'Send a JSON object.', 'code' => 'bad_body']];
                }

                // Detect additive overlay payload (uses basic_text/advanced_text/basic_tags/advanced_tags)
                // vs. legacy WorldKnowledgeLibrary payload (uses topic_desc/knowledge_class/origin).
                $additiveKeys = ['basic_text', 'basic_tags', 'advanced_text', 'advanced_tags'];
                $isAdditive = array_intersect(array_keys($body), $additiveKeys) !== []
                    && !array_key_exists('topic_desc', $body)
                    && !array_key_exists('topic_desc_basic', $body)
                    && !array_key_exists('origin', $body);

                if ($isAdditive) {
                    $saved = WorldKnowledgeCustom::create($body, $now, null, $db);

                    return ['status' => 201, 'body' => ['ok' => true, 'mode' => $saved->toArray()['kind'] === WorldKnowledgeCustom::KIND_ADDITION ? 'override' : 'custom', 'item' => $saved->toArray()]];
                }

                $library = new WorldKnowledgeLibrary(WorldknowledgeArticleDao::current($db));

                return ['status' => 200, 'body' => ['ok' => true] + $library->save($body)];
            }

            return ['status' => 404, 'body' => ['ok' => false, 'error' => 'Route not found', 'code' => 'not_found']];
        } catch (EditError $refused) {
            return ['status' => $refused->getStatus(), 'body' => ['ok' => false, 'error' => $refused->getMessage(), 'code' => $refused->errorCode()]];
        } catch (\InvalidArgumentException $bad) {
            return ['status' => 400, 'body' => ['ok' => false, 'error' => $bad->getMessage(), 'code' => 'invalid_input']];
        } catch (\DomainException $conflict) {
            return ['status' => 409, 'body' => ['ok' => false, 'error' => $conflict->getMessage(), 'code' => 'conflict']];
        }
    }
}

if (!function_exists('synthWorldKnowledgeLibraryInspectTopic')) {
    /**
     * Returns stock + custom overlay + computed 4-mode metadata ('factory' | 'override' | 'custom') for one topic.
     *
     * @return array<string, mixed>|null
     */
    function synthWorldKnowledgeLibraryInspectTopic(string $topic, ?object $db = null): ?array
    {
        $conn = \Synth\Managers\WorldKnowledgeManager\WorldKnowledgeUpdateRules::connection($db);
        $factoryRow = $conn->fetchAssociative(
            "SELECT canonical_topic, topic, aliases, retrieval_phrases, topic_desc, knowledge_class,
                    topic_desc_basic, knowledge_class_basic, tags, category, catalog_id, catalog_version, row_sha256
             FROM public.core_worldknowledge_article
             WHERE source_kind = 'factory' AND is_active = true AND canonical_topic = :topic
             LIMIT 1",
            ['topic' => $topic]
        );
        $customEntity = WorldKnowledgeCustomDao::current($db)->find($topic);
        $custom = $customEntity !== null ? $customEntity->toArray() : null;

        if ($factoryRow === false && $custom === null) {
            return null;
        }

        $stock = $factoryRow !== false ? [
            'topic' => (string) $factoryRow['canonical_topic'],
            'aliases' => (string) ($factoryRow['aliases'] ?? ''),
            'retrieval_phrases' => (string) ($factoryRow['retrieval_phrases'] ?? ''),
            'basic_text' => (string) ($factoryRow['topic_desc_basic'] ?? ''),
            'basic_tags' => (string) ($factoryRow['knowledge_class_basic'] ?? ''),
            'advanced_text' => (string) ($factoryRow['topic_desc'] ?? ''),
            'advanced_tags' => (string) ($factoryRow['knowledge_class'] ?? ''),
            'tags' => (string) ($factoryRow['tags'] ?? ''),
            'category' => (string) ($factoryRow['category'] ?? ''),
            'catalog_version' => (string) ($factoryRow['catalog_version'] ?? ''),
            'row_sha256' => (string) ($factoryRow['row_sha256'] ?? ''),
        ] : null;

        $mode = $stock !== null
            ? ($custom !== null ? 'override' : 'factory')
            : 'custom';
        $source = $custom !== null
            ? (($custom['source'] ?? 'manual') === 'manual' ? 'manual' : 'custom')
            : 'stock';

        // Composed additive preview (factory + custom).
        $joinText = static function (?string $base, ?string $add): string {
            $b = trim((string) $base);
            $a = trim((string) $add);
            if ($b === '') {
                return $a;
            }
            if ($a === '') {
                return $b;
            }

            return $b . "\n\n" . $a;
        };

        $effective = [
            'topic' => $topic,
            'source' => $stock !== null
                ? ($custom !== null ? WorldKnowledgeRules::SOURCE_FACTORY_CUSTOM : WorldKnowledgeRules::SOURCE_FACTORY)
                : WorldKnowledgeRules::SOURCE_CUSTOM,
            'standalone' => $stock === null,
            'basic_text' => $joinText($stock['basic_text'] ?? null, $custom['basic_text'] ?? null),
            'basic_tags' => WorldKnowledgeUpdateRules::mergeTags($stock['basic_tags'] ?? null, $custom['basic_tags'] ?? null),
            'advanced_text' => $joinText($stock['advanced_text'] ?? null, $custom['advanced_text'] ?? null),
            'advanced_tags' => WorldKnowledgeUpdateRules::mergeTags($stock['advanced_tags'] ?? null, $custom['advanced_tags'] ?? null),
            'aliases' => $stock !== null ? ($stock['aliases'] ?? '') : (string) ($custom['aliases'] ?? ''),
            'tags' => $stock !== null ? ($stock['tags'] ?? '') : (string) ($custom['tags'] ?? ''),
            'category' => $stock !== null ? ($stock['category'] ?? '') : (string) ($custom['category'] ?? ''),
        ];

        return [
            'topic' => $topic,
            'mode' => $mode,
            'source' => $source,
            'stock' => $stock,
            'custom' => $custom,
            'effective' => $effective,
        ];
    }
}

if (!isset($route, $method)) {
    return;
}

(static function () use ($route, $method): void {
    if (!headers_sent()) {
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }
    $write = !in_array($method, ['GET', 'HEAD'], true);
    if (PHP_SAPI !== 'cli') {
        if (!\Synth\Lib\LocalAccess::allows($_SERVER, synthManagementConfiguredHosts())
            || synthManagementRequestRefusal($_SERVER, 'browser', $write) !== null) {
            synthApiRefuse(403, 'Request not allowed', 'forbidden');
            return;
        }
        if ($write && ($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? '') !== 'edit-api') {
            synthApiRefuse(403, 'Request not allowed', 'forbidden');
            return;
        }
    }

    $body = null;
    if ($write) {
        $limit = 262144;
        $hasBody = $method !== 'DELETE' || ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0);
        if ($hasBody) {
            $status = \Synth\Lib\RequestBody::refusalStatus($_SERVER, $limit);
            if ($status !== null) {
                synthApiRefuse($status, $status === 411 ? 'Content-Length is required' : 'The request body is too large',
                    $status === 411 ? 'length_required' : 'too_large');
                return;
            }
            if (strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))[0])) !== 'application/json') {
                synthApiRefuse(415, 'The request body must be application/json', 'bad_body');
                return;
            }
            \Synth\Lib\RequestBody::limit($limit);
            $raw = \Synth\Lib\RequestBody::read();
            try {
                $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true, 16, JSON_THROW_ON_ERROR) : null;
            } catch (\JsonException) {
                $decoded = null;
            }
            if (!is_array($decoded) || ($decoded !== [] && array_is_list($decoded)) || !str_starts_with(ltrim((string) $raw), '{')) {
                synthApiRefuse(400, 'The request body must be a JSON object', 'bad_body');
                return;
            }
            $body = $decoded;
        }
    }

    try {
        synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
        Database::boot(\Synth\Bootstrap::db());
        $result = synthDispatchWorldKnowledgeLibraryApi((string) $method, (string) $route, $_GET, $body, \Synth\Bootstrap::db());
        if (isset($result['allow']) && !headers_sent()) {
            header('Allow: ' . $result['allow']);
        }
        synthApiSend($result['status'], $result['body']);
    } catch (\Throwable $error) {
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'edit', 'world knowledge library request failed: ' . get_class($error));
        synthApiRefuse(500, 'The article could not be saved. A change may or may not have been stored.', 'edit_failed');
    }
})();
