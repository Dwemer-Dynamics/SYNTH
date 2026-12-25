<?php

/**
 * Batch tester for SYNTH's active NPC reply and background LLM connectors (POST /api/v1/health/llm).
 *
 * Deduplicates shared connector assignments so each unique connector is probed at most once, behind a file lock
 * (returning 429 if another test is already running).
 */
declare(strict_types=1);

namespace Synth\Managers\ServerStatus;

use Closure;
use Synth\Core\DbManager\Characters\CoreProfile;
use Synth\Core\DbManager\Connectors\LLMConnector;
use Synth\Drivers\Llm\LlmWrapper;
use Synth\Managers\ConfigManager\ConfigManager;
use Throwable;

final class ReplyModelTest
{
    public const LOCK_FILENAME = 'connector-test.lock';

    /**
     * Acquires a non-blocking exclusive lock and executes $callback, returning 429 status metadata if busy.
     *
     * @param Closure(): array<string, mixed> $callback
     * @return array{http_status: int, body: array<string, mixed>}
     */
    public static function withLock(string $lockPath, Closure $callback): array
    {
        $dir = dirname($lockPath);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $handle = @fopen($lockPath, 'c') ?: @fopen($lockPath, 'r');
        if ($handle === false) {
            return ['http_status' => 503, 'body' => ['ok' => false, 'error' => 'Test lock unavailable.', 'code' => 'lock_unavailable']];
        }
        try {
            $wouldBlock = false;
            if (!flock($handle, LOCK_EX | LOCK_NB, $wouldBlock)) {
                return [
                    'http_status' => $wouldBlock ? 429 : 503,
                    'body' => [
                        'ok' => false,
                        'error' => $wouldBlock ? 'Another connector test is already running. Try again shortly.' : 'Test lock unavailable.',
                        'code' => $wouldBlock ? 'busy' : 'lock_unavailable',
                    ],
                ];
            }

            return ['http_status' => 200, 'body' => $callback()];
        } finally {
            @flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * Collects deduplicated active reply/background connector routes.
     *
     * @param array<string, mixed>|null $defaultProfile
     * @param array<string, mixed> $settings
     * @return list<array{roles: list<string>, id: ?int, skip: ?string}>
     */
    public static function collectRoutes(?array $defaultProfile, array $settings): array
    {
        $routes = [];
        $add = static function (string $role, ?int $id, ?string $skip = null) use (&$routes): void {
            $validId = ($id !== null && $id > 0) ? $id : null;
            $key = ($skip !== null || $validId === null) ? 'role:' . $role : 'conn:' . $validId;
            if (!isset($routes[$key])) {
                $routes[$key] = ['roles' => [], 'id' => $validId, 'skip' => $skip];
            }
            $routes[$key]['roles'][] = $role;
        };

        $intOf = static fn (mixed $v): ?int => (is_numeric($v) && (int) $v > 0) ? (int) $v : null;
        $boolOf = static fn (mixed $v): bool => $v === true || in_array(strtolower(trim((string) $v)), ['1', 'true', 'yes', 'on'], true);

        $primaryId = $defaultProfile !== null ? $intOf($defaultProfile['llm_primary_id'] ?? null) : null;
        $add('Dialogue (Standard)', $primaryId, $defaultProfile === null ? 'No default NPC profile found.' : null);

        if ($defaultProfile !== null) {
            $fastId = $intOf($defaultProfile['llm_secondary_id'] ?? null);
            if ($fastId !== null) {
                $add('Fast', $fastId);
            }
            $powerfulId = $intOf($defaultProfile['llm_tertiary_id'] ?? null);
            if ($powerfulId !== null) {
                $add('Powerful', $powerfulId);
            }
            $profileBackupId = $intOf($defaultProfile['llm_fallback_id'] ?? null);
            if ($profileBackupId !== null && $profileBackupId !== $primaryId) {
                $add('Profile Backup', $profileBackupId);
            }
        }

        $globalBackupId = $intOf($settings['CORE_CONNECTOR_CHAT_BACKUP'] ?? null);
        if ($globalBackupId !== null) {
            $add('Global Backup', $globalBackupId, $globalBackupId === $primaryId ? 'Same as Dialogue. Choose a different backup.' : null);
        }

        $smallId = $intOf($settings['CORE_CONNECTOR_SMALL'] ?? null);
        if ($smallId !== null) {
            $add('Small Tasks', $smallId);
        }
        $largeId = $intOf($settings['CORE_CONNECTOR_LARGE'] ?? null);
        if ($largeId !== null) {
            $add('Large Tasks', $largeId);
        }

        if (!$boolOf($settings['DECISIONS_ENABLED'] ?? true)) {
            $add('Decisions', null, 'Decisions are off.');
        } else {
            $decisionId = $intOf($settings['CORE_CONNECTOR_DECISION'] ?? null) ?? $smallId;
            if ($decisionId !== null) {
                $add('Decisions', $decisionId);
            }
        }

        if ($boolOf($settings['BGL_ENABLED'] ?? false) && $boolOf($settings['BGL_LIFE_ENABLED'] ?? false)) {
            $bglId = $intOf($settings['BGL_LIFE_CONNECTOR'] ?? null) ?? $largeId ?? $primaryId;
            $add('Background Life', $bglId);
        }

        return array_values($routes);
    }

    /**
     * Runs the batch reply-model test across all deduplicated active routes.
     *
     * @param (Closure(array<string, mixed>): array{status: string, ms?: int, message?: string})|null $probe Test seam
     * @param list<array{roles: list<string>, id: ?int, skip: ?string}>|null $overrideRoutes Test seam
     * @param array<int, array<string, mixed>>|null $overrideConnectors Test seam
     * @return array{ok: true, results: list<array<string, mixed>>, dialogue_ready: bool}
     */
    public static function run(
        ?Closure $probe = null,
        ?array $overrideRoutes = null,
        ?array $overrideConnectors = null
    ): array {
        if ($overrideRoutes === null) {
            $profiles = (new CoreProfile())->readAll();
            $defaultProfile = null;
            foreach ($profiles as $profile) {
                if (!empty($profile['default_npc'])) {
                    $defaultProfile = $profile;
                    break;
                }
            }
            $config = ConfigManager::shared();
            $keys = [
                'CORE_CONNECTOR_CHAT_BACKUP', 'CORE_CONNECTOR_SMALL', 'CORE_CONNECTOR_LARGE',
                'CORE_CONNECTOR_DECISION', 'DECISIONS_ENABLED', 'BGL_ENABLED', 'BGL_LIFE_ENABLED',
                'BGL_LIFE_CONNECTOR',
            ];
            $settings = [];
            foreach ($keys as $key) {
                try {
                    $settings[$key] = $config->effective($key);
                } catch (Throwable) {
                    $settings[$key] = null;
                }
            }
            $routes = self::collectRoutes($defaultProfile, $settings);
        } else {
            $routes = $overrideRoutes;
        }

        $connectorStore = $overrideConnectors === null ? new LLMConnector() : null;
        $probeFn = $probe ?? self::probeConnector(...);
        $results = [];

        foreach ($routes as $route) {
            $id = $route['id'];
            $connector = null;
            if ($id !== null) {
                $connector = $overrideConnectors !== null
                    ? ($overrideConnectors[$id] ?? null)
                    : ($connectorStore?->getById($id) ?: null);
            }
            $entry = [
                'roles' => $route['roles'],
                'connector_id' => $id,
                'name' => is_array($connector) ? (string) ($connector['label'] ?? ("Connector #{$id}")) : ($id ? "Connector #{$id}" : ''),
                'model' => is_array($connector) ? (string) ($connector['model'] ?? '') : '',
            ];
            if ($route['skip'] !== null || !is_array($connector)) {
                $entry['status'] = 'skip';
                $entry['message'] = $route['skip'] ?? ($id !== null ? 'Connector missing. Choose another.' : 'No usable connector assigned.');
                $results[] = $entry;
                continue;
            }
            $started = hrtime(true);
            try {
                $outcome = $probeFn($connector);
                $entry['status'] = in_array($outcome['status'] ?? '', ['pass', 'fail', 'skip'], true) ? $outcome['status'] : 'fail';
                if ($entry['status'] !== 'skip') {
                    $entry['ms'] = isset($outcome['ms']) && is_int($outcome['ms'])
                        ? $outcome['ms']
                        : (int) round((hrtime(true) - $started) / 1e6);
                }
                if (isset($outcome['message']) && is_string($outcome['message']) && $outcome['message'] !== '') {
                    $entry['message'] = $outcome['message'];
                }
            } catch (Throwable $error) {
                $entry['status'] = 'fail';
                $entry['ms'] = (int) round((hrtime(true) - $started) / 1e6);
                $entry['message'] = 'No usable reply. Check the model, API key and provider status.';
            }
            $results[] = $entry;
        }

        $dialogueReady = $results !== [] && ($results[0]['status'] ?? '') === 'pass';

        return [
            'ok' => true,
            'results' => $results,
            'dialogue_ready' => $dialogueReady,
        ];
    }

    /**
     * Sends one minimal probe prompt through SYNTH's LLM driver.
     *
     * @param array<string, mixed> $connector
     * @return array{status: string, message?: string}
     */
    private static function probeConnector(array $connector): array
    {
        $driverName = strtolower(trim((string) ($connector['driver'] ?? '')));
        if ($driverName === '' || !LlmWrapper::hasLegacyConnector($driverName)) {
            return ['status' => 'skip', 'message' => 'Unsupported or unconfigured driver.'];
        }
        $keyStore = dirname(__DIR__, 2) . '/core/dbmanager/SharedApiKeyStore.php';
        if (is_file($keyStore)) {
            require_once $keyStore;
        }
        $llmConnector = new LLMConnector();
        try {
            $llmConnector->setOldGlobals($connector);
        } catch (\DomainException) {
            return ['status' => 'fail', 'message' => 'Connector configuration or API key is missing or invalid.'];
        }
        \Synth\Bootstrap::set('SYNTH_CORE_CURRENT_CONNECTOR_DATA', $connector);
        \Synth\Bootstrap::set('CURRENT_CONNECTOR', $driverName);
        \Synth\Bootstrap::set('gameRequest', ['connector_test']);
        \Synth\Bootstrap::set('COMMAND_PROMPT', '');
        \Synth\Bootstrap::set('BASE_FUNCTIONS', []);
        \Synth\Bootstrap::set('FORCE_MAX_TOKENS', 12);

        $provider = $llmConnector->getConnector($connector);
        if (!method_exists($provider, 'fast_request')) {
            return ['status' => 'skip', 'message' => 'Driver does not support quick probe requests.'];
        }
        $reply = $provider->fast_request(
            [['role' => 'user', 'content' => 'Reply OK.']],
            ['MAX_TOKENS' => 12, 'TIMEOUT' => 8],
            'connector_test'
        );
        if (!is_string($reply) || trim($reply) === '') {
            return ['status' => 'fail', 'message' => 'Provider returned an empty reply.'];
        }

        return ['status' => 'pass'];
    }
}
