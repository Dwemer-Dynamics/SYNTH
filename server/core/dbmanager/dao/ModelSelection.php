<?php

// Atomic, single-field model selection for the direct flat Settings panel.
declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Synth\Core\Doctrine\SchemaMigrations;

trait ModelSelection {
    /** Pin the latest flat load and its exact publication before issuing or consuming a grant. */
    public function modelSelection(array $owner, \Closure $project): array {
        $db = $this->connection();
        $driver = $db->getDriver();
        if ($db->isTransactionActive() || ($driver instanceof \Synth\Core\Doctrine\SharedSessionDriver
            && !$driver->session()->isTransactionIdle())) {
            throw new \DomainException();
        }
        return $this->inTransaction(function () use ($db, $owner, $project): array {
            require_once __DIR__ . '/../SchemaMigrations.php';
            $db->executeStatement("SET LOCAL lock_timeout = '250ms'");
            $context = RuntimeContextDao::current();
            $session = $owner['session_id'];
            if (!SchemaMigrations::pinRecordedVersion($db, \Synth\Migrations\Version20261229170000::class)
                || !$this->profileOwnershipReady()
                || !$db->fetchOne('SELECT pg_try_advisory_xact_lock(hashtext(?))::int', [$session])
                || !$db->fetchOne('SELECT pg_try_advisory_xact_lock_shared(1178682196, 1)::int')
                || !$context->canReadGlobals($owner, true)
                || ($init = $context->globalsRevision($owner, true, 'general', [])) === '') {
                throw new \DomainException();
            }

            // Lock only the displayed rows. A concurrent new slot owner hits the unique index.
            $nonce = $db->fetchOne('SELECT nonce FROM public.core_native_profiles_edit WHERE session_id=? FOR UPDATE NOWAIT', [$session]);
            $rows = $this->modelRows();
            $result = $project($rows, $init, $nonce, false);
            if (isset($result['change'])) {
                $this->writeSelection($rows['settings'], ...$result['change']);
                $rows = $this->modelRows();
            }
            // Every recovery read and successful save retires the previous owner, including unchanged snapshots.
            $next = $db->fetchOne('INSERT INTO public.core_native_profiles_edit (session_id, nonce) VALUES (?, gen_random_uuid())
                ON CONFLICT (session_id) DO UPDATE SET nonce=EXCLUDED.nonce RETURNING nonce', [$session]);
            if (!$next || !$context->canReadGlobals($owner, true)
                || $context->globalsRevision($owner, true, 'general', []) !== $init) {
                throw new \DomainException();
            }
            return $project($rows, $init, $next, true);
        });
    }

    /** Read only choice data and row witnesses. Endpoint and driver information stays inside the server. */
    private function modelRows(): array {
        $db = $this->connection();
        $rows = [];
        foreach (['llm', 'tts', 'itt', 'stt'] as $kind) {
            $extra = $kind === 'llm' ? ', id AS connector_id, driver, url, model' : '';
            $rows[$kind] = $db->fetchAllAssociative("SELECT id, left(label,80) AS label, xmin::text AS version,
                ctid::text AS tuple $extra FROM public.core_{$kind}_connector ORDER BY id LIMIT 201 FOR SHARE NOWAIT");
        }
        $rows['modes'] = $db->fetchAllAssociative('SELECT id, mode_key, left(name,80) AS label, connector_id,
            xmin::text AS version, ctid::text AS tuple FROM public.core_chat_mode ORDER BY position,id LIMIT 9 FOR SHARE NOWAIT');
        $rows['profiles'] = $db->fetchAllAssociative("SELECT id, left(label,80) AS label, slot, tts_connector_id,
            llm_primary_id, llm_secondary_id, llm_tertiary_id, llm_quaternary_id, llm_fallback_id,
            metadata->>'LLM_FALLBACK_2_ID' AS second, metadata->>'LLM_FALLBACK_3_ID' AS third,
            metadata->>'LLM_FALLBACK_ENABLED' AS enabled, metadata->>'PROFILE_ITT_ID' AS vision,
            (SELECT json_object_agg(key,value) FROM jsonb_each_text(CASE WHEN jsonb_typeof(metadata)='object'
                THEN metadata ELSE '{}'::jsonb END) WHERE starts_with(key,'CHAT_MODE_CONNECTOR_')) AS overrides,
            xmin::text AS version, ctid::text AS tuple FROM public.core_profiles ORDER BY id LIMIT 257 FOR SHARE NOWAIT");
        $rows['settings'] = $db->fetchAllAssociative("SELECT scope, config_key, config_value, xmin::text AS version,
            ctid::text AS tuple FROM public.core_config_setting WHERE (scope='player' AND config_key='tts_connector_id')
            OR (scope='general' AND config_key IN ('GLOBAL_STT_CONNECTOR_ID','GLOBAL_ITT_CONNECTOR_ID','BGL_LIFE_CONNECTOR'))
            ORDER BY scope,config_key FOR SHARE NOWAIT");
        return $rows;
    }

    /** Map only fixed field names to columns. Never displace a different slot owner or replace unrelated metadata. */
    private function writeSelection(array $settings, int $profile, string $field, int $value, ?array $mode): void {
        $db = $this->connection();
        $column = match ($field) {
            'slot' => 'slot', 'voice' => 'tts_connector_id', 'fallback' => 'llm_fallback_id',
            'primary' => 'llm_primary_id', 'secondary' => 'llm_secondary_id',
            'tertiary' => 'llm_tertiary_id', 'fourth' => 'llm_quaternary_id', default => null,
        };
        if ($profile && $column !== null) {
            $count = $db->executeStatement("UPDATE public.core_profiles SET $column=NULLIF(?,0) WHERE id=?", [$value, $profile]);
        } elseif ($profile && (in_array($field, ['vision', 'second', 'third'], true) || $mode)) {
            $key = match ($field) {
                'vision' => 'PROFILE_ITT_ID', 'second' => 'LLM_FALLBACK_2_ID', 'third' => 'LLM_FALLBACK_3_ID',
                default => 'CHAT_MODE_CONNECTOR_' . $mode['mode_key'],
            };
            $count = $db->executeStatement("UPDATE public.core_profiles SET metadata=CASE WHEN ?=0
                THEN metadata - CAST(? AS text) ELSE coalesce(metadata,'{}'::jsonb) ||
                jsonb_build_object(CAST(? AS text),CAST(? AS text)) END
                WHERE id=? AND (metadata IS NULL OR jsonb_typeof(metadata)='object')", [$value, $key, $key, $value, $profile]);
        } elseif (!$profile && $mode) {
            $count = $db->executeStatement('UPDATE public.core_chat_mode SET connector_id=NULLIF(?,0) WHERE id=?', [$value, $mode['id']]);
        } else {
            [$scope, $key] = match ($field) {
                'player' => ['player', 'tts_connector_id'], 'speech' => ['general', 'GLOBAL_STT_CONNECTOR_ID'],
                'vision' => ['general', 'GLOBAL_ITT_CONNECTOR_ID'], 'life' => ['general', 'BGL_LIFE_CONNECTOR'],
            };
            // A missing row cannot be locked. Never adopt or overwrite a competing insert, even of the same value.
            $present = in_array($key, array_column($settings, 'config_key'), true);
            $count = $present
                ? (int) ConfigSettingDao::using($this->entityManager)->upsert($scope, $key, (string) $value)
                : $db->executeStatement('INSERT INTO public.core_config_setting (scope,config_key,config_value)
                    VALUES (?,?,?) ON CONFLICT (scope,config_key) DO NOTHING', [$scope, $key, (string) $value]);
        }
        if ($count !== 1) {
            throw new \DomainException();
        }
    }
}
