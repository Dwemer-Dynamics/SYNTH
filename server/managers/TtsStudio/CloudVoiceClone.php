<?php

declare(strict_types=1);

namespace Synth\Managers\TtsStudio;

use Synth\Bootstrap;
use Synth\Core\Entities\System\WorkerJob;
use Synth\Managers\ConfigManager\ConfigManager;

/** One automatic upload per connector, credential, workspace, sample and clone language. */
final class CloudVoiceClone
{
    public static function sampleName(string $driver, string $hash, ?array $inputs = null): string
    {
        $inputs ??= Bootstrap::config('SYNTH_ACTIVE_TTS_PLAN')['inputs'] ?? [
            'PATCH_OVERRIDE_TTS_LANGUAGE' => Bootstrap::config('PATCH_OVERRIDE_TTS_LANGUAGE'),
            'TTS' => Bootstrap::config('TTS'),
        ];
        $language = $driver === 'inworld'
            ? mapLanguageToInworld(inworldCloneLanguage($inputs), logUnknown: false)
            : ($inputs['PATCH_OVERRIDE_TTS_LANGUAGE'] ?? $inputs['TTS'][strtoupper($driver)]['language'] ?? 'en');
        return self::identity($hash, $language);
    }

    private static function identity(string $hash, mixed $language): string
    {
        return 'synth_' . hash('sha256', json_encode([$hash, $language], JSON_THROW_ON_ERROR));
    }

    /** Older records hashed the raw input. Include its exact spelling and all standard aliases. */
    private static function legacyInworldNames(string $hash): array
    {
        $raw = inworldCloneLanguage();
        $language = mapLanguageToInworld($raw, logUnknown: false);
        [$short, $region] = explode('-', $language);
        $hasShort = mapLanguageToInworld($short, logUnknown: false) === $language;
        $spellings = static fn (string $pair): array => [
            strtolower($pair), strtoupper($pair), ucfirst(strtolower($pair)), lcfirst(strtoupper($pair)),
        ];
        $aliases = [$raw];
        if ($language === 'en-US') $aliases[] = '';
        foreach ($spellings($short) as $code) {
            if ($hasShort) $aliases[] = $code;
            foreach ($spellings($region) as $area) {
                $aliases[] = $code . '-' . $area;
                $aliases[] = $code . '_' . $area;
            }
        }
        $names = [];
        foreach ($aliases as $alias) $names[self::identity($hash, $alias)] = true;
        return array_keys($names);
    }

    /** Pin Studio and ordinary driver uploads just as a queued speech plan pins its sample. */
    public static function sync(string $driver, string $voice, array $config, string $path, string $retryId = ''): string|false
    {
        if (Bootstrap::has('SYNTH_ACTIVE_TTS_PLAN')) {
            return synth_get_planned_cloud_voice($driver, $voice, $config, $retryId);
        }
        $snapshot = synth_voice_clone_snapshot($path, dirname(__DIR__, 2));
        if ($snapshot === null) return self::fail($driver, 'The voice sample could not be saved for cloning.');
        $name = self::sampleName($driver, $snapshot['sha256']);
        return self::resolve($driver, $voice, $config, $snapshot, $name, $retryId);
    }

    public static function resolve(string $driver, string $voice, array $config, array $snapshot, string $name, string $retryId): string|false
    {
        if (!in_array($driver, ['inworld', 'cartesia'], true)) return false;
        $suffix = $driver === 'inworld' ? 'Inworld' : 'Cartesia';
        $getCached = 'getCached' . $suffix . 'VoiceId';
        $path = $snapshot['path'] ?? '';
        if (is_link($path) || !is_file($path) || !hash_equals($snapshot['sha256'], (string) @hash_file('sha256', $path))) {
            return self::fail($driver, 'The saved voice sample is unavailable or has changed.');
        }
        // A sync racing deletion must not reuse the old ID or wait to upload a replacement.
        $bindings = self::bindingLock($driver, LOCK_SH, wait: false);
        if (!$bindings) return false;
        $cached = $getCached($voice, $config);
        if ($cached !== '' && $cached !== $retryId) return $cached;
        if ($driver === 'cartesia' && !function_exists('indexCartesiaVoices')) {
            return self::fail($driver, 'The installed driver cannot verify the complete voice list.');
        }

        $prefix = $driver === 'inworld' ? getInworldVoiceCachePrefix($config) : getCartesiaVoiceCachePrefix($config);
        $lockPrefix = dirname($path) . '/' . $driver . '-clone-';
        $lock = self::lock($driver, $lockPrefix . hash('sha256', $prefix . $name) . '.lock', LOCK_EX);
        if (!$lock) return false;
        $records = [$name => $lock];
        try {
            $cached = $getCached($voice, $config);
            if ($cached !== '' && $cached !== $retryId) return $cached;

            // Take the canonical lock first. Never create or replace an old alias record.
            if ($driver === 'inworld') {
                foreach (self::legacyInworldNames($snapshot['sha256']) as $alias) {
                    if ($alias === $name) continue;
                    $legacyPath = $lockPrefix . hash('sha256', $prefix . $alias) . '.lock';
                    if (is_link($legacyPath)) return self::fail($driver, 'The voice clone record is invalid.');
                    if (!file_exists($legacyPath)) continue;
                    $record = is_file($legacyPath) ? @fopen($legacyPath, 'r+b') : false;
                    if ($record === false) return self::fail($driver, 'The voice clone record is unavailable.');
                    $records[$alias] = $record;
                    if (!flock($record, LOCK_EX | LOCK_NB)) return self::fail($driver, 'The voice clone is busy.');
                }
            }

            // Every nonempty record, including a legacy failure timestamp, needs its own positive match.
            $pending = [];
            $labels = [];
            foreach ($records as $key => $record) {
                $stat = fstat($record);
                if ($stat === false) return self::fail($driver, 'The voice clone record could not be read.');
                $labels[$key] = $driver === 'inworld' ? substr($key, 0, 60) : $key;
                if ($stat['size'] !== 0) $pending[$key] = $record;
            }
            // Keep every preflight ID, including voices with unrelated or ambiguous names.
            $voices = $driver === 'inworld' ? listExistingInworldWorkspaceVoices($config) : listExistingCartesiaVoices($config);
            if ($voices === null) return false;
            $index = $driver === 'inworld' ? indexInworldWorkspaceVoices($voices) : indexCartesiaVoices($voices);
            $remote = self::lookup($driver, $index, $labels, $voice, $retryId, $pending);
            if ($remote === false) return false;
            // An exact retry ID can still be used, but does not reconcile a separate pending upload.
            if ($remote !== '' && $remote === $retryId) return $remote;
            if (function_exists('synth_protocol_assert_request_active')) synth_protocol_assert_request_active();
            $created = $remote === '';
            if ($created) {
                if ($pending || $retryId !== '') {
                    return self::fail($driver, 'The previous voice could not be verified. No new clone was submitted.');
                }
                if (is_link($path) || !hash_equals($snapshot['sha256'], (string) @hash_file('sha256', $path))) {
                    return self::fail($driver, 'The saved voice sample changed before cloning.');
                }
                // Sync before entering provider code. Failure, cancellation and process exit all leave it set.
                if (fwrite($lock, 'pending') !== 7 || !fflush($lock) || !fsync($lock)) {
                    return self::fail($driver, 'The voice clone attempt could not be recorded.');
                }
                $clone = 'cloneVoiceTo' . $suffix;
                $remote = $clone($labels[$name], $path, $config);
                if (!is_string($remote) || trim($remote) === '') return false;
                if (isset($index['id'][$remote])) {
                    return self::fail($driver, 'The provider returned an existing voice ID. Check the account before rebuilding.');
                }
                if (function_exists('synth_protocol_assert_request_active')) synth_protocol_assert_request_active();
            }
            // A successful POST can precede visibility. Only a later positive listing retires its marker.
            $trackSample = $created || ($driver === 'inworld' && !Bootstrap::has('SYNTH_ACTIVE_TTS_PLAN'));
            if (!self::bind($driver, $voice, $config, $cached, $remote, $trackSample ? $snapshot['sha256'] : '',
                $created ? $name : '')) return false;
            foreach ($pending as $record) {
                if (!self::clearPending($driver, $record)) return false;
            }
            return $remote;
        } finally {
            foreach ($records as $record) fclose($record);
            fclose($bindings);
        }
    }

    /** Publish the ID and its ownership together, without overriding a concurrent selection. */
    private static function bind(string $driver, string $voice, array $config, string $expected, string $id,
        string $hash = '', string $name = '', bool $rebuild = false): bool
    {
        $prefix = $driver === 'inworld' ? getInworldVoiceCachePrefix($config) : getCartesiaVoiceCachePrefix($config);
        $key = $prefix . synth_planned_cloud_voice_cache_name($driver, $voice);
        $metaKey = $driver === 'inworld' ? getInworldVoiceMetadataKey($voice, $config) : getCartesiaVoiceMetadataKey($voice, $config);
        $settings = ConfigManager::shared();
        $guard = self::bindingLock($driver, LOCK_EX, 'publish:' . $key);
        if (!$guard) return false;
        try {
            $current = trim((string) $settings->get('conf', $key, ''));
            if (!$rebuild && $current === $id) return true;
            if ($current !== $expected) return self::fail($driver, 'The cached voice changed during lookup.');
            $meta = ['voice_id' => $id, 'managed' => $rebuild || $name !== '', 'sample_sha256' => $hash, 'created_at' => gmdate('c')];
            if ($rebuild || $name !== '') $meta['sample_name'] = $name;
            return $settings->setMany('conf', [$key => $id, $metaKey => json_encode($meta, JSON_THROW_ON_ERROR)])
                || self::fail($driver, 'The voice binding could not be saved.');
        } finally {
            fclose($guard);
        }
    }

    // Keep the returned handle alive through the last use of the selected ID.
    public static function speechPin(string $driver)
    {
        $pin = self::bindingLock($driver, LOCK_SH, wait: false);
        if (!$pin) throw new \RuntimeException('Cloud voice maintenance is in progress. Retry speech shortly.');
        return $pin;
    }

    /** Only a confirmed Studio request may remove a managed ID. Rebuild never enters this path. */
    public static function deleteManaged(string $driver, string $voice, array $config, string $id): bool
    {
        if (!preg_match('/^[A-Za-z0-9_-][A-Za-z0-9_.-]{0,255}$/D', $id)) {
            return self::fail($driver, 'Refresh Studio and confirm the exact provider ID before deleting.');
        }
        $iw = $driver === 'inworld';
        $credential = trim((string) ($config['api_key'] ?? ''));
        if ($credential === '' || ($iw && (normalizeInworldWorkspaceName($config['workspace'] ?? '') === ''
            || !inworldVoiceIdMatchesWorkspace($id, $config['workspace'])))) {
            return self::fail($driver, 'Check the selected connector and workspace, then refresh Studio.');
        }
        $guard = self::bindingLock($driver, LOCK_EX, wait: false);
        if (!$guard) return self::fail($driver, 'Voice bindings are busy or unavailable. Finish speech and syncing, then retry.');
        try {
            $prefix = $iw ? getInworldVoiceCachePrefix($config) : getCartesiaVoiceCachePrefix($config);
            $key = $prefix . synth_planned_cloud_voice_cache_name($driver, $voice);
            $metaKey = $iw ? getInworldVoiceMetadataKey($voice, $config) : getCartesiaVoiceMetadataKey($voice, $config);
            $settings = ConfigManager::shared();
            $raw = (string) $settings->get('conf', $metaKey, '');
            $meta = json_decode($raw, true);
            if (($meta['managed'] ?? null) !== true || ($meta['voice_id'] ?? '') !== $id) {
                return self::fail($driver, 'This ID is no longer marked as made by SYNTH. Refresh Studio or use Forget to unlink locally.');
            }
            // Recheck after listing, before dispatching the single DELETE.
            $check = static function () use ($driver, $key, $metaKey, $id, $raw): bool {
                try {
                    $reason = WorkerJob::voiceDeletionBlocker(Bootstrap::db(), $driver, $key, $metaKey, $id, $raw);
                } catch (\Throwable) {
                    $reason = 'Cannot verify speech jobs and aliases. Check server updates and database access, then retry.';
                }
                return $reason === '' || self::fail($driver, $reason);
            };
            if (!$check()) return false;
            $voices = $iw ? listExistingInworldWorkspaceVoices($config) : listExistingCartesiaVoices($config);
            $visible = false;
            foreach ($voices ?? [] as $row) {
                if (($iw ? $row['voiceId'] : $row['id']) === $id && (!$iw || ($row['source'] ?? 'IVC') === 'IVC')) {
                    $visible = true;
                    break;
                }
            }
            if (!$visible) return self::fail($driver, 'Cannot verify this ID in the provider account. Check it there before retrying or using Forget.');
            if (!$check()) return false;
            if (function_exists('synth_protocol_assert_request_active')) synth_protocol_assert_request_active();
            $url = $iw ? 'https://api.inworld.ai/voices/v1/voices/' : 'https://api.cartesia.ai/voices/';
            $header = $iw ? "Authorization: Basic {$credential}" : "X-API-Key: {$credential}\r\nCartesia-Version: 2026-03-01";
            $context = stream_context_create(['http' => ['method' => 'DELETE', 'follow_location' => false,
                'header' => $header . "\r\nAccept: application/json\r\n", 'ignore_errors' => true, 'timeout' => 30]]);
            $response = @synth_speech_fetch($url . rawurlencode($id), $context, $http_response_header);
            $code = $iw ? inworldHttpStatus($http_response_header ?? []) : synth_cartesia_http_status($http_response_header[0] ?? '');
            Bootstrap::forget(strtoupper($driver) . '_REMOTE_VOICES_CACHE');
            if ($response === false || !in_array($code, [200, 204], true) || !self::deletionConfirmed($response, $id)) {
                return self::fail($driver, 'Deletion was not confirmed. Check the ID at the provider before retrying. Use Forget if already removed.');
            }
            if (!$settings->delete('conf', $key) || !$settings->delete('conf', $metaKey)) {
                return self::fail($driver, 'Remote voice deleted. Local cleanup failed. Refresh Studio and forget any remaining link.');
            }
            return true;
        } finally {
            fclose($guard);
        }
    }

    // Accept empty acknowledgements and explicit success only. A refusal can arrive with HTTP 200.
    private static function deletionConfirmed(string $response, string $id): bool
    {
        if (trim($response) === '') return true;
        $body = json_decode($response);
        if (!is_object($body)) return $body === true;
        foreach ($body as $field => $value) {
            $valid = match ($field) {
                'success', 'deleted', 'ok' => $value === true,
                'status' => in_array($value, ['success', 'deleted', 'ok'], true),
                'id', 'voiceId' => $value === $id,
                default => false,
            };
            if (!$valid) return false;
        }
        return true;
    }

    /** Reject forget while any provider binding can still be published. */
    public static function forget(string $driver, callable $operation): string
    {
        $guard = self::bindingLock($driver, LOCK_EX, wait: false);
        if (!$guard) throw new \RuntimeException('The voice cache is busy. Wait for speech and syncing to finish, then retry.', 409);
        try {
            return $operation();
        } finally {
            fclose($guard);
        }
    }

    private static function clearPending(string $driver, $record): bool
    {
        return (ftruncate($record, 0) && fflush($record) && fsync($record))
            || self::fail($driver, 'The verified voice clone record could not be updated.');
    }

    // Refuse a competing Studio operation instead of queuing another paid rebuild.
    public static function withManagedBinding(string $driver, string $voice, array $config, callable $operation): string|bool
    {
        $prefix = $driver === 'inworld' ? getInworldVoiceCachePrefix($config) : getCartesiaVoiceCachePrefix($config);
        $key = $prefix . synth_planned_cloud_voice_cache_name($driver, $voice);
        $guard = self::bindingLock($driver, LOCK_EX, $key);
        if (!$guard) return false;
        try {
            // Cover preflight through publication, including connector-wide forget.
            $bindings = self::bindingLock($driver, LOCK_SH);
            if (!$bindings) return false;
            try {
                return $operation();
            } finally {
                fclose($bindings);
            }
        } finally {
            fclose($guard);
        }
    }

    // Always acquire the provider binding lock before a sample lock, including for legacy records.
    private static function bindingLock(string $driver, int $mode, ?string $operationKey = null, bool $wait = true)
    {
        if (!in_array($driver, ['cartesia', 'inworld'], true)) return false;
        $root = dirname(__DIR__, 2);
        $directory = $root . '/data/tmp/voice_uploads';
        if (!is_dir($directory)) @mkdir($directory, 0775, true);
        $path = realpath($directory);
        if (!$path || !str_starts_with($path, $root . DIRECTORY_SEPARATOR)) {
            return self::fail($driver, 'The voice clone directory is unavailable.');
        }
        if ($operationKey !== null) {
            return self::lock($driver, $path . '/' . $driver . '-managed-' . hash('sha256', $operationKey) . '.lock', $mode, false);
        }
        return self::lock($driver, $path . '/' . $driver . '-bindings.lock', $mode, $wait);
    }

    /** Keep the original inode so waiting workers always see the same pending record. */
    private static function lock(string $driver, string $lockPath, int $mode, bool $wait = true)
    {
        if (is_link($lockPath)) return self::fail($driver, 'The voice clone record is invalid.');
        $lock = is_file($lockPath) ? false : @fopen($lockPath, 'x+b');
        if ($lock !== false) {
            @chmod($lockPath, 0660);
        } elseif (is_file($lockPath) && !is_link($lockPath)) {
            $lock = @fopen($lockPath, 'r+b');
        }
        if ($lock === false) return self::fail($driver, 'The voice clone record is unavailable.');
        $deadline = microtime(true) + 45;
        while (!flock($lock, $mode | LOCK_NB, $blocked)) {
            if (function_exists('synth_protocol_assert_request_active')) synth_protocol_assert_request_active();
            if (!$wait || !$blocked || microtime(true) >= $deadline) return self::fail($driver, 'The voice clone is busy.');
            usleep(100000);
        }
        if (function_exists('synth_protocol_assert_request_active')) synth_protocol_assert_request_active();
        return $lock;
    }

    /** Rediscover a remote-only selection without ever invoking the upload path. */
    public static function remoteOnly(string $driver, string $voice, array $config, string $retryId = ''): string|false
    {
        $bindings = self::bindingLock($driver, LOCK_SH);
        if (!$bindings) return false;
        try {
            $suffix = $driver === 'inworld' ? 'Inworld' : 'Cartesia';
            $getCached = 'getCached' . $suffix . 'VoiceId';
            $cached = $getCached($voice, $config);
            if ($cached !== '' && $cached !== $retryId) return $cached;
            $find = 'getExisting' . $suffix . 'VoiceIdByName';
            $id = $find($voice, $config, fresh: true, retryId: $retryId);
            if ($id === '') return self::fail($driver, "Voice sample not found for {$voice}.");
            if ($id === false || $id === $retryId) return $id;
            if (!self::bind($driver, $voice, $config, $cached, $id)) return false;
            return $id;
        } finally {
            fclose($bindings);
        }
    }

    /** Captured plans can still pin any previous ID outside the configuration store. */
    public static function publishRebuild(string $driver, string $voice, array $config, string $oldId,
        string $replacement, string $sampleHash): bool
    {
        if (!self::bind($driver, $voice, $config, $oldId, $replacement, $sampleHash, rebuild: true)) {
            \Logger::warn("The new {$driver} clone was kept remotely but could not be linked.");
            return false;
        }
        if ($oldId !== '') \Logger::warn("The previous {$driver} voice was kept because queued speech may still use it.");
        return true;
    }

    /** A fresh complete list serves both legacy Studio names and the shared sample label. */
    private static function lookup(string $driver, array $index, array $labels, string $voice, string $retryId, array $pending): string|false
    {
        $sampleOnly = $pending || Bootstrap::has('SYNTH_ACTIVE_TTS_PLAN');
        $deadline = $sampleOnly ? Bootstrap::config('SYNTH_CLOUD_VOICE_LOOKUP_DEADLINE') : null;
        if ($deadline !== null && microtime(true) >= $deadline) {
            return self::fail($driver, 'The voice lookup timed out.');
        }
        if (isset($index['id'][$retryId])) return $retryId;
        $match = $driver === 'inworld' ? 'matchInworldVoiceId' : 'matchCartesiaVoiceId';
        if (!$sampleOnly) {
            $remote = $match($voice, $index);
            if ($remote !== '') return $remote;
        }
        $remote = '';
        foreach ($labels as $key => $label) {
            $id = $match($label, $index);
            if ($id === false) return false;
            if ($id === '' && isset($pending[$key])) return '';
            if ($id === '') continue;
            if ($remote !== '' && $remote !== $id) {
                return self::fail($driver, 'Several Inworld voices match this sample. Use the exact voice ID.');
            }
            $remote = $id;
        }
        return $remote;
    }

    private static function fail(string $driver, string $message): false
    {
        if ($driver === 'inworld') setInworldLastError($message);
        else setCartesiaLastError($message);
        return false;
    }
}
