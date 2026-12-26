<?php

// Reads core_runtime_context and fences native settings changes against load replacement.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Synth\Core\Doctrine\SchemaMigrations;
use Synth\Core\Entities\Base\AbstractRuntimeContext;

/** Finds rows of core_runtime_context. */
class RuntimeContextDao
{
    use UsesEntityManager;
    use FailSoftQueries;

    /**
     * Fallout 4 transferable item RE::ENUM_FORM_ID values (CommonLibF4 ENUM_FORM_ID.h):
     * ARMO=29 (0x1D), BOOK=30 (0x1E), MISC=35 (0x23), WEAP=43 (0x2B), AMMO=44 (0x2C), KEYM=47 (0x2F), ALCH=48 (0x30).
     * Mirrors client/src/fallout/commonlib_actions.hpp transfer allowlist.
     *
     * @var list<string>
     */
    public const INTERACT_TRANSFER_FORM_TYPES = ['29', '30', '35', '43', '44', '47', '48'];

    /** Refuse recovery while the native save owns this session, even after its HTTP caller has gone. */
    public function withGlobalsRead(string $session, bool $negotiate, \Closure $work): array
    {
        $read = function (bool $editable) use ($session, $work): array {
            $db = $this->connection();
            // Only a writable management transaction can publish a new edit owner.
            $editable = $editable && $db->fetchOne('SHOW transaction_read_only') === 'off';
            $sql = $editable ? 'SELECT pg_try_advisory_xact_lock(hashtext(?))::int'
                : 'SELECT pg_try_advisory_xact_lock_shared(hashtext(?))::int';
            if (!$db->fetchOne($sql, [$session])) {
                throw new \DomainException();
            }
            if ($editable) {
                $db->executeStatement("SET LOCAL lock_timeout = '250ms'");
            }
            return $work($editable);
        };

        // Never hand out a grant whose transaction the caller could still roll back.
        $driver = $this->connection()->getDriver();
        if ($driver instanceof \Synth\Core\Doctrine\SharedSessionDriver && !$driver->session()->isTransactionIdle()) {
            return $read(false);
        }
        return $this->inTransaction(static fn (): array => $read($negotiate));
    }

    /** Under the exclusive session guard, replace the owner on negotiation and successful save only. */
    public function globalsOwner(string $session, bool $rotate): string
    {
        $sql = $rotate
            ? 'INSERT INTO public.core_native_globals_edit (session_id, nonce) VALUES (?, gen_random_uuid())
               ON CONFLICT (session_id) DO UPDATE SET nonce=EXCLUDED.nonce RETURNING nonce'
            : 'SELECT nonce FROM public.core_native_globals_edit WHERE session_id=? FOR UPDATE NOWAIT';
        $owner = $this->connection()->fetchOne($sql, [$session]);
        if (!$owner) {
            throw new \DomainException();
        }
        return $owner;
    }

    /** Never join a caller's transaction or hold the migration pin across requests. */
    public function probeFavoriteStorage(): bool {
        $db = $this->connection();
        $driver = $db->getDriver();
        if ($db->isTransactionActive()
            || ($driver instanceof \Synth\Core\Doctrine\SharedSessionDriver && !$driver->session()->isTransactionIdle())) {
            return false;
        }

        // Bound waits on the ledger. Issuance and save must still acquire their own pins.
        return $this->inTransaction(function () use ($db): bool {
            $db->executeStatement("SET LOCAL lock_timeout = '250ms'");
            $db->executeStatement("SET LOCAL statement_timeout = '500ms'");
            return $this->favoriteStorageReady();
        });
    }

    // Pin the migration owner before any session or setting lock. A retained column cannot authorize a receipt.
    // Compare the full version list so a ledger hole or a newer, incompatible owner also closes this path.
    private function favoriteStorageReady(): bool {
        require_once __DIR__ . '/../SchemaMigrations.php';
        $db = $this->connection();
        if (!SchemaMigrations::pinRecordedVersion($db, SchemaMigrations::BASELINE_VERSION)) {
            return false;
        }
        $versions = array_map(static fn (string $path): string => 'Synth\\Migrations\\' . basename($path, '.php'),
            glob(__DIR__ . '/../migrations/Version*.php', GLOB_NOSORT) ?: []);
        $recorded = $db->fetchFirstColumn('SELECT version FROM ' . SchemaMigrations::METADATA_TABLE);
        sort($versions, SORT_STRING);
        sort($recorded, SORT_STRING);
        if ($versions !== $recorded) {
            return false;
        }

        // Only an ordinary, independently writable UUID on the original session grant is safe.
        return (bool) $db->fetchOne(<<<'SQL'
            SELECT 1 FROM pg_catalog.pg_class t
             WHERE t.oid=to_regclass('public.core_native_globals_edit') AND t.relkind='r' AND t.relpersistence='p'
               AND NOT t.relrowsecurity AND NOT t.relhasrules AND NOT t.relhassubclass AND NOT t.relispartition
               AND current_setting('transaction_read_only')='off'
               AND EXISTS (SELECT FROM pg_catalog.pg_class l JOIN pg_catalog.pg_index k ON k.indrelid=l.oid
                             JOIN pg_catalog.pg_attribute v ON v.attrelid=l.oid AND v.attnum=k.indkey[0]
                            WHERE l.oid=to_regclass('synth_meta.doctrine_migration_versions')
                              AND l.relkind='r' AND l.relpersistence='p' AND NOT l.relrowsecurity
                              AND k.indisprimary AND k.indisvalid AND k.indnkeyatts=1 AND v.attname='version'
                              AND v.atttypid='varchar'::regtype)
               AND has_table_privilege(t.oid,'SELECT')
               AND NOT EXISTS (SELECT FROM pg_catalog.pg_trigger WHERE tgrelid=t.oid AND NOT tgisinternal)
               AND (SELECT count(*)=1 AND bool_and(i.indisprimary AND i.indisvalid AND i.indisready)
                      FROM pg_catalog.pg_index i WHERE i.indrelid=t.oid)
               AND (SELECT array_agg(a.attname::text || ':' || a.atttypid::regtype::text ORDER BY a.attname)
                      FROM pg_catalog.pg_attribute a WHERE a.attrelid=t.oid AND a.attnum>0 AND NOT a.attisdropped
                     HAVING bool_and(a.attnotnull=(a.attname<>'favorite_nonce') AND NOT a.atthasdef
                         AND NOT a.atthasmissing AND a.attgenerated='' AND a.attidentity=''
                         AND (a.attname<>'favorite_nonce' OR has_column_privilege(t.oid,a.attnum,'UPDATE'))))
                   = ARRAY['favorite_nonce:uuid','nonce:uuid','session_id:text']
               AND (SELECT array_agg(pg_get_constraintdef(c.oid) ORDER BY c.contype)
                      FROM pg_catalog.pg_constraint c WHERE c.conrelid=t.oid
                     HAVING bool_and(c.convalidated AND NOT c.condeferrable
                         AND (c.contype<>'f' OR c.confrelid=to_regclass('public.core_runtime_session'))))
                   = ARRAY['FOREIGN KEY (session_id) REFERENCES core_runtime_session(session_id) ON DELETE CASCADE',
                           'PRIMARY KEY (session_id)']
            SQL);
    }

    /** The switch snapshot already locked this grant. Only a star read issues a new receipt. */
    private function favoriteOwner(string $session, bool $issue): string {
        $sql = $issue
            ? 'UPDATE public.core_native_globals_edit SET favorite_nonce=gen_random_uuid() WHERE session_id=? RETURNING favorite_nonce'
            : 'SELECT favorite_nonce FROM public.core_native_globals_edit WHERE session_id=?';
        $nonce = $this->connection()->fetchOne($sql, [$session]);
        if (!$nonce) {
            throw new \DomainException();
        }
        return $nonce;
    }

    /** Serialize the short comparison and write, including absent keys and newly arriving publications. */
    public function withGlobalsLock(string $session, string $scope, array $keys, \Closure $work, bool $favorites = false): array
    {
        return $this->inTransaction(function () use ($session, $scope, $keys, $work, $favorites): array {
            $db = $this->connection();
            $db->executeStatement("SET LOCAL lock_timeout = '250ms'");
            if ($favorites && !$this->favoriteStorageReady()) {
                throw new \DomainException();
            }
            if (!$this->sessionLocks($session)) {
                throw new \RuntimeException('Load busy.');
            }

            $present = $db->fetchFirstColumn(
                'SELECT config_key FROM public.core_config_setting WHERE scope=? AND config_key=ANY(CAST(? AS text[]))
                 ORDER BY config_key FOR UPDATE NOWAIT',
                [$scope, '{'.implode(',', $keys).'}']
            );
            $missing = array_diff($keys, $present);
            if ($missing !== []) {
                // Reserve absent primary keys without publishing defaults. Even after this transaction deletes
                // its own inserts, conflicting unique-index probes wait for its outcome. Never adopt a racing row.
                $names = '{'.implode(',', $missing).'}';
                $reserved = $db->fetchFirstColumn(
                    'INSERT INTO public.core_config_setting (scope, config_key)
                     SELECT ?, k FROM unnest(CAST(? AS text[])) AS k ORDER BY k
                     ON CONFLICT (scope, config_key) DO NOTHING RETURNING config_key',
                    [$scope, $names]
                );
                if (count($reserved) !== count($missing)) {
                    throw new \DomainException();
                }
                $db->executeStatement(
                    'DELETE FROM public.core_config_setting WHERE scope=? AND config_key=ANY(CAST(? AS text[]))',
                    [$scope, $names]
                );
            }
            // Defer issuance until the caller has validated this session and locked its switch grant.
            if ($favorites) {
                return $work(fn (bool $issue): string => $this->favoriteOwner($session, $issue));
            }
            return $work();
        });
    }

    // Follow claim order (RequestExecutionDao then FactionDao). Only init needs the exclusive load lock.
    private function sessionLocks(string $session): bool
    {
        $db = $this->connection();
        return (bool) $db->fetchOne('SELECT pg_try_advisory_xact_lock(hashtext(?))::int', [$session])
            && (bool) $db->fetchOne('SELECT pg_try_advisory_xact_lock_shared(1178682196, 1)::int');
    }

    /**
     * withGlobalsLock's session guard for a write that already runs in its own transaction (an NPC edit records its
     * history in one): the same session and load locks, then the locked owner check, all held until that commit.
     */
    public function guardOpenTransaction(array $request): bool
    {
        return $this->sessionLocks($request['session_id']) && $this->canReadGlobals($request, true);
    }

    /** An older still-active session must never edit the latest load's server settings. */
    public function globalsRevision(array $request, bool $lock, string $scope, array $keys): string
    {
        // Include row versions so an administrator changing a value and changing it back invalidates the draft.
        return (string) $this->connection()->fetchOne(
            "SELECT p.id::text || ':' || COALESCE((
                SELECT jsonb_object_agg(config_key, xmin::text)::text FROM public.core_config_setting
                WHERE scope=? AND config_key=ANY(CAST(? AS text[]))), '{}')
             FROM public.core_protocol_event p
             JOIN public.core_request_execution e ON e.session_id=p.session_id AND e.generation=p.generation
                AND e.request_id=p.request_id AND e.turn_id=p.turn_id AND e.event_type='init'
                AND e.request_sha256=p.event_sha256 AND e.state='complete'
             WHERE p.id=(SELECT max(id) FROM public.core_protocol_event WHERE event_type='init')
                AND p.session_id=? AND p.generation=? AND p.event_type='init'
                AND p.canonical_event->>'protocol_version'='2' AND p.canonical_event->>'runtime_variant'='flat'
                AND p.canonical_event->>'type'='init' AND p.canonical_event->>'generation'=p.generation::text
                AND p.canonical_event->>'session_id'=p.session_id AND p.canonical_event->>'turn_id'=p.turn_id
                AND p.canonical_event->>'request_id'=p.request_id".($lock ? ' FOR SHARE OF p, e NOWAIT' : ''),
            [$scope, '{'.implode(',', $keys).'}', $request['session_id'], $request['generation']]
        );
    }

    /** Require the exact completed publication and the menu capabilities from this flat session. */
    public function canReadGlobals(array $request, bool $lock = false, bool $knownProfiles = false, bool $exchange = false,
        bool $vrSuggestions = false, bool $knownCards = false): bool
    {
        // A headset draft cannot authorize a profile, exchange or global settings read.
        if ($vrSuggestions && ($exchange || $knownProfiles || $knownCards || ($request['type'] ?? '') !== 'chat.suggestions.v1')) {
            return false;
        }
        $lane = $vrSuggestions
            ? "r.runtime_variant='vr' AND p.canonical_event->>'runtime_version'='1.2.72'
                AND r.capabilities @> '[\"control.menu\",\"dialogue.vr_suggestions.v1\"]'::jsonb"
            : "r.runtime_variant='flat' AND r.capabilities @> '[\"control.menu\",\"menu.profile_scene.v1\"]'::jsonb";
        // The wheel may only ask about the placed target of this exact completed publication.
        $recipient = $exchange ? <<<'SQL'
             AND r.capabilities @> '["action.inventory_observation","dialogue.turn_ownership","action.transfer_inventory",
                 "action.give_item_to","action.open_inventory","action.gift_menu_inventory"]'::jsonb
             AND upper(c.context_payload#>>'{player,form_id}')='0X00000014'
             AND lower(c.context_payload#>>'{player,origin_plugin}')='fallout4.esm'
             AND c.context_payload#>>'{target,playthrough_id}'=r.playthrough_id
             AND upper(c.context_payload#>>'{target,form_id}')=upper(?)
             AND lower(c.context_payload#>>'{target,origin_plugin}')=lower(?)
             AND NOT jsonb_exists(c.context_payload->'target','runtime_actor_id')
             AND EXISTS (SELECT 1 FROM public.core_actor_identity npc WHERE npc.id=c.target_identity_id
                 AND npc.game=r.game AND npc.playthrough_id=r.playthrough_id
                 AND upper(npc.full_form_id)=upper(c.context_payload#>>'{target,form_id}')
                 AND lower(npc.origin_plugin)=lower(c.context_payload#>>'{target,origin_plugin}'))
            SQL
            : '';
        $binding = [];
        if ($exchange && str_starts_with($request['type'], 'interact.')) {
            $transferTypesSql = "'" . implode("','", self::INTERACT_TRANSFER_FORM_TYPES) . "'";
            $recipient .= " AND r.capabilities @> '[\"action.check_inventory\",\"action.player_item_inventory\"]'::jsonb";
            // The offer opens the chooser even with no movable item, so a player can still describe an action.
            // A comparison or transfer still needs an acknowledged row the published inventory can authorize.
            if ($request['type'] !== 'interact.offer.v1') $recipient .= <<<SQL
                 AND EXISTS (SELECT 1 FROM jsonb_array_elements(c.context_payload->'actor_states') s
                     CROSS JOIN LATERAL jsonb_array_elements(s->'inventory') i
                     WHERE s->'actor' = c.context_payload->'player' AND s->>'inventory_observation' = 'complete'
                         AND i->>'equipped' = 'false' AND i->>'form_type' IN ({$transferTypesSql})
                         AND i->>'form_id' ~ '^0x(?!FF|00000000|0000000F)[A-F0-9]{8}$')
                SQL;
            if ($request['type'] === 'interact.give.v1') {
                $recipient .= <<<'SQL'
                     AND jsonb_exists(r.capabilities, 'action.take_item_from_player')
                     AND (SELECT jsonb_agg(s->'teammate') FROM jsonb_array_elements(c.context_payload->'actor_states') s
                         WHERE s->'actor' = c.context_payload->'target') = jsonb_build_array(?::boolean)
                     AND EXISTS (SELECT 1 FROM public.core_action permission
                         WHERE permission.code_name = 'TakeItemFromPlayer'
                             AND permission.is_activated AND permission.game_function
                             AND CASE WHEN ?::boolean THEN permission.available_to_followers ELSE permission.available_to_npc END
                         FOR SHARE OF permission NOWAIT)
                    SQL;
                // Exactly one published target must match the boolean bound to the grant.
                $teammate = $request['recipient_teammate'] ? 'true' : 'false';
                $binding = [$teammate, $teammate];
            }
            if (in_array($request['type'], ['interact.compare.v1', 'interact.give.v1'], true)) {
                // The native unique ID stays local authority. Require one matching unequipped published base.
                $recipient .= <<<SQL
                     AND (SELECT count(*) = 1 AND bool_and(lower(i->>'origin_plugin') = lower(?) AND i->>'count' = ?
                         AND i->>'equipped' = 'false' AND i->>'form_type' IN ({$transferTypesSql})
                         AND i->>'form_id' ~ '^0x(?!FF|00000000|0000000F)[A-F0-9]{8}$')
                         FROM jsonb_array_elements(c.context_payload->'actor_states') s
                         CROSS JOIN LATERAL jsonb_array_elements(s->'inventory') i
                         WHERE s->'actor' = c.context_payload->'player' AND s->>'inventory_observation' = 'complete'
                         AND upper(i->>'form_id') = upper(?))
                    SQL;
                array_push($binding, $request['plugin'], (string) $request['quantity'], $request['item']);
            }
        }
        return (bool) $this->connection()->fetchOne(
            "SELECT 1 FROM public.core_runtime_session r
             JOIN public.core_runtime_context c ON c.session_id = r.session_id AND c.generation = r.active_generation
                AND c.playthrough_id = r.playthrough_id AND c.history_event_id IS NOT NULL
             JOIN public.core_protocol_event p ON p.session_id = c.session_id AND p.generation = c.generation
                AND p.request_id = ? AND p.event_type = 'context' AND p.canonical_event->>'protocol_version' = '2'
                AND p.canonical_event->>'runtime_variant' = r.runtime_variant AND p.canonical_event->>'type' = 'context'
                AND p.canonical_event->>'session_id' = p.session_id AND p.canonical_event->>'request_id' = p.request_id
                AND p.canonical_event->>'generation' = p.generation::text AND p.canonical_event->>'turn_id' = p.turn_id
                AND p.canonical_event->'payload' = c.context_payload
             JOIN public.core_request_execution e ON e.session_id = p.session_id AND e.request_id = p.request_id
                AND e.generation = p.generation AND e.turn_id = p.turn_id AND e.event_type = 'context'
                AND e.request_sha256 = p.event_sha256 AND e.state = 'complete'
             JOIN public.core_actor_identity a ON a.id=c.player_identity_id AND a.game=r.game
                AND a.playthrough_id=r.playthrough_id AND upper(a.full_form_id)=upper(c.context_payload#>>'{player,form_id}')
                AND lower(a.origin_plugin)=lower(c.context_payload#>>'{player,origin_plugin}')
             WHERE r.session_id=? AND r.active_generation=? AND r.playthrough_id=? AND r.state='active'
                AND r.game='fo4' AND $lane
                AND (r.active_turn_id IS NULL OR (
                    EXISTS (SELECT 1 FROM public.core_request_execution done
                        WHERE done.session_id = r.session_id AND done.generation = r.active_generation
                          AND done.turn_id = r.active_turn_id AND done.state IN ('complete', 'failed', 'cancelled'))
                    AND NOT EXISTS (SELECT 1 FROM public.core_request_execution live
                        WHERE live.session_id = r.session_id AND live.generation = r.active_generation
                          AND live.turn_id = r.active_turn_id AND live.state IN ('claimed', 'streaming'))
                ))
                ".($knownProfiles ? "AND jsonb_exists(r.capabilities, 'menu.known_profiles.v2')" : "")."
                ".($knownCards ? "AND jsonb_exists(r.capabilities, 'menu.known_cards.v3')" : "")."
                AND r.playthrough_id <> 'unknown' AND r.playthrough_id NOT LIKE 'unbound:%'
                AND c.snapshot_sequence=? AND c.context_payload->>'snapshot_sequence'=c.snapshot_sequence::text
                AND c.context_payload->>'playthrough_id'=r.playthrough_id
                AND c.context_payload#>>'{player,playthrough_id}'=r.playthrough_id
                AND NOT EXISTS (SELECT 1 FROM public.core_runtime_context newer WHERE newer.session_id=c.session_id
                    AND newer.generation=c.generation AND newer.snapshot_sequence>c.snapshot_sequence) $recipient ".($lock ? ' FOR SHARE OF r, c, p, e, a NOWAIT' : ''),
            [$request['context_request_id'], $request['session_id'], $request['generation'],
                $request['playthrough_id'], $request['context_sequence'],
                ...($exchange ? [$request['form_id'], $request['origin_plugin']] : []), ...$binding]
        );
    }

    // A lost response leaves a spent claim. Only an identical terminal report is idempotent.
    public function recordInteract(array $request, bool $terminal): void {
        $this->withGlobalsRead($request['session_id'], true, function (bool $editable) use ($request, $terminal): array {
            if (!$editable) {
                throw new \DomainException();
            }
            $db = $this->connection();
            $key = [$request['session_id'], $request['generation'], $request['context_sequence']];
            if ($terminal) {
                $proof = array_intersect_key($request, array_flip(['verified', 'donor_after', 'recipient_after']));
                $binding = ['type' => 'interact.give.v1'] + array_diff_key($request, $proof);
                $json = json_encode($proof, JSON_THROW_ON_ERROR);
                $changed = $db->executeStatement(
                    'UPDATE public.core_interact_transfer SET outcome = ?::jsonb
                     WHERE session_id = ? AND generation = ? AND sequence = ? AND binding = ?::jsonb
                       AND (outcome IS NULL OR outcome = ?::jsonb)',
                    [$json, ...$key, json_encode($binding, JSON_THROW_ON_ERROR), $json]
                );
            } else {
                if (!$this->canReadGlobals($request, lock: true, exchange: true)) {
                    throw new \DomainException();
                }
                $changed = $db->executeStatement(
                    'INSERT INTO public.core_interact_transfer (session_id, generation, sequence, binding)
                     VALUES (?, ?, ?, ?::jsonb) ON CONFLICT DO NOTHING',
                    [...$key, json_encode($request, JSON_THROW_ON_ERROR)]
                );
            }
            if ($changed !== 1) {
                throw new \DomainException();
            }
            return [];
        });
    }

    /** Read only the newest load. Never fall through to a previous save when its replacement has no observations. */
    public function addressedSnapshots(int $npcId): array
    {
        return $this->connection()->fetchAllAssociative(<<<'SQL'
            WITH last_init AS (
                SELECT session_id, generation, canonical_event->>'runtime_variant' AS variant
                FROM public.core_protocol_event WHERE event_type='init' ORDER BY id DESC LIMIT 1
            )
            SELECT a.id AS actor_id, a.full_form_id, a.origin_plugin, a.playthrough_id,
                   c.received_at,
                   jsonb_build_object('playthrough_id', c.context_payload->'playthrough_id',
                       'target', c.context_payload->'target',
                       'actor_states', (SELECT jsonb_agg(actor_state)
                           FROM jsonb_array_elements(c.context_payload->'actor_states') AS states(actor_state)
                           WHERE upper(actor_state#>>'{actor,form_id}')=upper(a.full_form_id)
                             AND lower(actor_state#>>'{actor,origin_plugin}')=lower(a.origin_plugin)
                             AND actor_state#>>'{actor,playthrough_id}'=a.playthrough_id)) AS context_payload
            FROM last_init i
            JOIN public.core_runtime_session r ON r.session_id=i.session_id AND r.active_generation=i.generation
                AND r.game='fo4' AND r.state='active' AND r.runtime_variant=i.variant
            JOIN public.core_npc n ON n.id=? AND (n.scope_playthrough_id IS NULL OR n.scope_playthrough_id=r.playthrough_id)
            JOIN public.core_actor_identity a ON a.id=n.actor_identity_id AND a.game=r.game AND a.playthrough_id=r.playthrough_id
            JOIN LATERAL (
                SELECT player_identity_id, playthrough_id, context_payload->'loaded_context' AS anchor
                FROM public.core_runtime_context WHERE session_id=i.session_id AND generation=i.generation
                ORDER BY snapshot_sequence DESC LIMIT 1
            ) latest ON latest.playthrough_id=r.playthrough_id
            JOIN public.core_runtime_context c ON c.session_id=i.session_id AND c.generation=i.generation
                AND c.playthrough_id=r.playthrough_id AND c.target_identity_id=a.id AND c.player_identity_id<>a.id
                AND c.player_identity_id=latest.player_identity_id
                AND (c.context_payload->'loaded_context') IS NOT DISTINCT FROM latest.anchor
                AND c.context_payload->>'snapshot_sequence'=c.snapshot_sequence::text
            WHERE NOT EXISTS (
                SELECT 1 FROM public.core_actor_identity other
                WHERE other.game=a.game AND other.playthrough_id=a.playthrough_id AND other.id<>a.id
                  AND lower(other.origin_plugin)=lower(a.origin_plugin)
                  AND upper(other.full_form_id) NOT LIKE '0XFF%'
                  AND right(upper(other.full_form_id), CASE WHEN upper(other.full_form_id) LIKE '0XFE%' THEN 3 ELSE 6 END)
                    = right(upper(a.full_form_id), CASE WHEN upper(a.full_form_id) LIKE '0XFE%' THEN 3 ELSE 6 END)
            ) AND (c.snapshot_sequence::text IN (
                SELECT p.canonical_event->>'context_sequence'
                FROM last_init i JOIN public.core_protocol_event p ON p.session_id=i.session_id AND p.generation=i.generation
                JOIN public.core_request_execution e ON e.session_id=p.session_id AND e.request_id=p.request_id
                    AND e.generation=p.generation AND e.turn_id=p.turn_id AND e.event_type=p.event_type
                    AND e.request_sha256=p.event_sha256 AND e.state='complete' AND COALESCE(e.error_code,'')=''
                WHERE p.event_type IN ('input_text','input_audio')
                  AND p.canonical_event->>'protocol_version'='2' AND p.canonical_event->>'runtime_variant'=i.variant
                  AND jsonb_exists(p.canonical_event->'capabilities','dialogue.turn_ownership')
                  AND NOT jsonb_exists(p.canonical_event->'payload','audience_intent')
                  AND p.canonical_event#>>'{payload,control,mode}' IN ('STANDARD','WHISPER','CLOSE','SHOUT')
            )) IS TRUE
            ORDER BY c.snapshot_sequence DESC LIMIT 8
            SQL, [$npcId]);
    }

    /** One row by its primary key, or null. */
    public function find(string $sessionId, int|string $generation, int|string $snapshotSequence): ?AbstractRuntimeContext
    {
        return $this->fresh()->find(AbstractRuntimeContext::class, ['sessionId' => $sessionId, 'generation' => $generation, 'snapshotSequence' => $snapshotSequence]);
    }

    /** The target identity, playthrough and context payload of one saved snapshot (the owner a memory job writes for), or null. @return array<string, mixed>|null */
    public function memoryOwner(string $sessionId, int|string $generation, int|string $snapshotSequence): ?array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT target_identity_id,playthrough_id,context_payload
        FROM public.core_runtime_context WHERE session_id=? AND generation=? AND snapshot_sequence=?',
            [$sessionId, $generation, $snapshotSequence]
        );

        return $row === false ? null : $row;
    }

    /** The player identity of one saved snapshot, or 0 when there is none. */
    public function playerIdentityId(string $sessionId, int|string $generation, int|string $snapshotSequence): int
    {
        return (int) $this->connection()->fetchOne(
            'SELECT player_identity_id FROM public.core_runtime_context WHERE session_id=? AND generation=? AND snapshot_sequence=?',
            [$sessionId, $generation, $snapshotSequence]
        );
    }

    /** The acknowledged history event of one context snapshot, or 0 when there is none (or the statement fails). */
    public function historyEventId(string $sessionId, int $generation, int $sequence): int
    {
        try {
            $value = $this->connection()->fetchOne(
                'SELECT history_event_id FROM public.core_runtime_context WHERE session_id = ? AND generation = ? AND snapshot_sequence = ?',
                [$sessionId, $generation, $sequence]
            );
        } catch (\Doctrine\DBAL\Exception $error) {
            return 0;
        }

        return $value === false ? 0 : (int) $value;
    }

    /**
     * The context snapshot (with its session's runtime variant) that a regeneration approval may be recorded against: an active
     * save, an acknowledged snapshot and a non-player actor of the same playthrough. Null when none. Throws when the statement fails.
     *
     * @return array<string, mixed>|null
     */
    public function approvalScope(string $sessionId, int|string $generation, int|string $sequence, int|string $actorId): ?array
    {
        $row = $this->connection()->fetchAssociative(
            "SELECT c.*,r.runtime_variant FROM public.core_runtime_context c
             JOIN public.core_runtime_session r USING(session_id)
             JOIN public.core_actor_identity a ON a.id = :actor AND a.game='fo4' AND a.playthrough_id=c.playthrough_id
             WHERE c.session_id = :session AND c.generation = :generation AND c.snapshot_sequence = :sequence
                AND r.state='active' AND r.active_generation=c.generation AND r.playthrough_id=c.playthrough_id
                AND c.history_event_id IS NOT NULL AND c.player_identity_id IS NOT NULL AND a.id<>c.player_identity_id",
            ['session' => $sessionId, 'generation' => $generation, 'sequence' => $sequence, 'actor' => $actorId]
        );

        return $row === false ? null : $row;
    }

    /**
     * The saved context a loaded save names (payload, playthrough, session, generation, snapshot sequence and history event id),
     * only when its session ran in this runtime variant; null when there is none.
     *
     * @return array<string, mixed>|null
     */
    public function loadedContext(string $sessionId, string $playthroughId, int $generation, int $sequence, string $runtimeVariant): ?array
    {
        $row = $this->connection()->fetchAssociative(
            "SELECT c.context_payload, c.playthrough_id, c.session_id, c.generation, c.snapshot_sequence, c.history_event_id
               FROM public.core_runtime_context c JOIN public.core_runtime_session r USING (session_id)
              WHERE c.session_id = ? AND c.generation = ? AND c.snapshot_sequence = ?
                AND c.playthrough_id = ? AND r.runtime_variant = ?",
            [$sessionId, $generation, $sequence, $playthroughId, $runtimeVariant]
        );

        return $row === false ? null : $row;
    }

    /**
     * The newest snapshot of a generation with its target's display name (null without one); null when there is none or the statement
     * fails (the legacy fetchOne contract: the history reader then answers without a target).
     *
     * @return array<string, mixed>|null
     */
    public function newestTarget(string $sessionId, int $generation): ?array
    {
        try {
            $row = $this->connection()->fetchAssociative(
                "SELECT snapshot_sequence, target_identity_id, player_identity_id, history_event_id, context_payload->'target'->>'display_name' AS target
                   FROM public.core_runtime_context
                  WHERE session_id = ? AND generation = ? ORDER BY snapshot_sequence DESC LIMIT 1",
                [$sessionId, $generation]
            );
        } catch (\Doctrine\DBAL\Exception $error) {
            return null;
        }

        return $row === false ? null : $row;
    }

    /**
     * The payload of an earlier snapshot of the same player (the one $currentSequence belongs to) in this playthrough: null when
     * there is none, false when the read failed.
     */
    public function witnessPayload(string $sessionId, int $generation, string $playthroughId, int $sequence, int $currentSequence): string|null|false
    {
        try {
            $value = $this->connection()->fetchOne(
                "SELECT context_payload FROM public.core_runtime_context
                  WHERE session_id = ? AND generation = ? AND playthrough_id = ? AND snapshot_sequence = ?
                    AND player_identity_id=(SELECT player_identity_id FROM public.core_runtime_context
                      WHERE session_id = ? AND generation = ? AND playthrough_id = ? AND snapshot_sequence = ?)",
                [$sessionId, $generation, $playthroughId, $sequence, $sessionId, $generation, $playthroughId, $currentSequence]
            );
        } catch (\Doctrine\DBAL\Exception) {
            return false;
        }

        return $value === false ? null : (string) $value;
    }

    /**
     * The newest snapshot of a session generation for a protocol v2 context: its sequence ('latest'), playthrough and the loaded
     * save anchor of its payload (JSON text, or null); null when there is none or the statement fails (the legacy fetchOne
     * contract: the caller's insert then reports the failure).
     *
     * @return array<string, mixed>|null
     */
    public function latestSnapshot(string $sessionId, int $generation): ?array
    {
        try {
            $row = $this->connection()->fetchAssociative(
                "SELECT snapshot_sequence AS latest, playthrough_id, context_payload->'loaded_context' AS loaded_context
                   FROM public.core_runtime_context WHERE session_id = ? AND generation = ?
                  ORDER BY snapshot_sequence DESC LIMIT 1",
                [$sessionId, $generation]
            );
        } catch (\Doctrine\DBAL\Exception $error) {
            return null;
        }

        return $row === false ? null : $row;
    }

    /**
     * The context payload of exactly snapshot $sequence of a session generation (the frozen capture a protocol v2 request names),
     * only while that session is active on this generation and the snapshot's playthrough. Never another snapshot. Null when there
     * is none or the statement fails (the legacy fetchOne contract: the shared session has logged the failure).
     *
     * @return array<string, mixed>|null
     */
    public function frozenCapture(string $sessionId, int $generation, int $sequence): ?array
    {
        try {
            $row = $this->connection()->fetchAssociative(
                "SELECT c.context_payload
                   FROM public.core_runtime_context c
                   JOIN public.core_runtime_session r ON r.session_id=c.session_id
                    AND r.active_generation=c.generation AND r.playthrough_id=c.playthrough_id AND r.state='active'
                  WHERE c.session_id = ? AND c.generation = ? AND c.snapshot_sequence = ?",
                [$sessionId, $generation, $sequence]
            );
        } catch (\Doctrine\DBAL\Exception) {
            return null;
        }

        return $row === false ? null : $row;
    }

    /**
     * The newest snapshot of a session generation that names a player identity (protocol v1), with that player's and the target's
     * form id, plugin and display name and the player's playthrough; the target columns are null without a target identity.
     * Null when there is none or the statement fails (the legacy fetchOne contract: the shared session has logged the failure).
     *
     * @return array<string, mixed>|null
     */
    public function latestCapture(string $sessionId, int $generation): ?array
    {
        try {
            $row = $this->connection()->fetchAssociative(
                "SELECT c.context_payload,
                        p.full_form_id AS player_form_id, p.origin_plugin AS player_plugin,
                        p.playthrough_id, p.display_name AS player_name,
                        t.full_form_id AS target_form_id, t.origin_plugin AS target_plugin,
                        t.display_name AS target_name
                   FROM public.core_runtime_context c
                   JOIN public.core_actor_identity p ON p.id=c.player_identity_id
                   LEFT JOIN public.core_actor_identity t ON t.id=c.target_identity_id
                  WHERE c.session_id = ? AND c.generation = ?
                  ORDER BY c.snapshot_sequence DESC LIMIT 1",
                [$sessionId, $generation]
            );
        } catch (\Doctrine\DBAL\Exception) {
            return null;
        }

        return $row === false ? null : $row;
    }

    /** The playthrough and target identity of one snapshot; null when there is none. @return array<string, mixed>|null */
    public function snapshotTarget(string $sessionId, int $generation, int $sequence): ?array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT playthrough_id, target_identity_id FROM public.core_runtime_context WHERE session_id = ? AND generation = ? AND snapshot_sequence = ?',
            [$sessionId, $generation, $sequence]
        );

        return $row === false ? null : $row;
    }

    /**
     * The newest snapshot sequence of a legacy (protocol v1) context in this playthrough, as ['latest' => ?string]; null when the
     * statement fails (the legacy fetchOne contract: the caller's insert then reports the failure).
     *
     * @return array<string, mixed>|null
     */
    public function latestSequenceInPlaythrough(string $sessionId, int $generation, string $playthroughId): ?array
    {
        try {
            $row = $this->connection()->fetchAssociative(
                'SELECT MAX(snapshot_sequence) AS latest FROM public.core_runtime_context
                  WHERE session_id = ? AND generation = ? AND playthrough_id = ?',
                [$sessionId, $generation, $playthroughId]
            );
        } catch (\Doctrine\DBAL\Exception $error) {
            return null;
        }

        return $row === false ? null : $row;
    }

    /**
     * Stores an acknowledged context snapshot. With $freezeHistoryFrontier its history_event_id is the newest history event id of
     * this playthrough in the session generation (0 when none); otherwise NULL. False when the statement fails.
     */
    public function insertSnapshot(string $sessionId, int $generation, int $sequence, string $playthroughId, int $playerIdentityId, ?int $targetIdentityId, string $audienceJson, string $contextJson, bool $freezeHistoryFrontier,
        ?bool &$rejectedAnchor = null): bool
    {
        $frontier = $freezeHistoryFrontier
            ? '(SELECT COALESCE(MAX(id),0) FROM public.core_history_event WHERE session_id = ? AND generation = ? AND playthrough_id = ?)'
            : 'NULL';
        $parameters = [$sessionId, $generation, $sequence, $playthroughId, $playerIdentityId, $targetIdentityId, $audienceJson, $contextJson];
        if ($freezeHistoryFrontier) {
            array_push($parameters, $sessionId, $generation, $playthroughId);
        }

        [$parent, $world] = TimelineStateDao::using($this->entityManager)
            ->admitHistory($sessionId, $generation, $playthroughId, $playerIdentityId, $contextJson, $freezeHistoryFrontier);
        // Also fence admission consumers that use the event directly instead of a history query.
        $rejectedAnchor = $parent === 'null';
        array_push($parameters, $parent, $world);
        return $this->tryStatement(
            "INSERT INTO public.core_runtime_context
                (session_id, generation, snapshot_sequence, playthrough_id, player_identity_id,
                 target_identity_id, audience_identity_ids, context_payload, history_event_id, history_parent, history_world)
             VALUES (?, ?, ?, ?, ?, ?, CAST(? AS jsonb), CAST(? AS jsonb), {$frontier}, CAST(? AS jsonb), ?)",
            $parameters
        );
    }

    // Admission already holds the session lock. Serialize first captures across sessions for this playthrough.
    public function firstCaptureInPlaythrough(string $playthroughId): bool {
        $connection = $this->connection();
        $connection->fetchOne('SELECT pg_advisory_xact_lock(hashtext(?), hashtext(?))', ['synth.playthrough.started', $playthroughId]);
        // A separate statement sees the winner's committed snapshot after the lock wait at READ COMMITTED.
        return $connection->fetchOne(
            'SELECT 1 FROM public.core_runtime_context WHERE playthrough_id = ? LIMIT 1',
            [$playthroughId]
        ) === false;
    }

    /**
     * Finishes a snapshot's history frontier: the newest id among the observation events this request captured for it (never lower
     * than the stored one). False when the statement fails.
     */
    public function finalizeHistoryFrontier(string $sessionId, int $generation, int $sequence, string $playthroughId, string $requestId): bool
    {
        return $this->tryStatement(
            "UPDATE public.core_runtime_context c
                SET history_event_id=GREATEST(c.history_event_id,COALESCE((
                    SELECT MAX(h.id) FROM public.core_history_event h
                     WHERE h.session_id=c.session_id AND h.generation=c.generation
                       AND h.playthrough_id=c.playthrough_id AND h.context_sequence=c.snapshot_sequence
                       AND h.request_id = ?
                       AND h.event_payload->>'type' IN ('world_context','nearby_items','points_of_interest','quest_observation','quest_events','player_event','reading_event','world_event','actor_equipment','actor_resurrection','player_consume','backgroundchat')
                ),0))
                WHERE c.session_id = ? AND c.generation = ? AND c.snapshot_sequence = ? AND c.playthrough_id = ?",
            [$requestId, $sessionId, $generation, $sequence, $playthroughId]
        );
    }

    /** Rows ordered by primary key, at most $limit. @return list<AbstractRuntimeContext> */
    public function findAll(int $limit = 1000): array
    {
        return array_values($this->fresh()->getRepository(AbstractRuntimeContext::class)->findBy([], ['sessionId' => 'ASC', 'generation' => 'ASC', 'snapshotSequence' => 'ASC'], max(1, $limit)));
    }

    /**
     * The player identity of one context snapshot, only when it is a fo4 actor of the snapshot's playthrough whose form id, origin plugin
     * and playthrough match the snapshot's saved player; 0 when there is none.
     */
    public function savedPlayerIdentityId(string $sessionId, int $generation, int $snapshotSequence): int
    {
        $id = $this->connection()->fetchOne(
            "SELECT c.player_identity_id FROM public.core_runtime_context c JOIN public.core_actor_identity a
                ON a.id=c.player_identity_id AND a.game='fo4' AND a.playthrough_id=c.playthrough_id
                    AND upper(a.full_form_id)=upper(c.context_payload#>>'{player,form_id}')
                    AND lower(a.origin_plugin)=lower(c.context_payload#>>'{player,origin_plugin}')
                    AND a.playthrough_id=c.context_payload#>>'{player,playthrough_id}'
             WHERE c.session_id=? AND c.generation=? AND c.snapshot_sequence=?",
            [$sessionId, $generation, $snapshotSequence]
        );

        return $id === false || $id === null ? 0 : (int) $id;
    }

    /**
     * The fresh scene context a rechat child names, with the previous and root contexts and the parent event it continues.
     * Parameters, in order: session id, generation, scene context sequence, turn id, child request id, child canonical event
     * JSON, parent request id, child context sequence, child event sha256, runtime variant, 't'|'f' (also accept the child's
     * own failed, unrevoked execution). [] when there is none, null when the read fails.
     *
     * @return array<string, mixed>|null
     */
    public function sceneContext(array $parameters): ?array
    {
        return $this->rowOrNull("SELECT fresh.context_payload,previous.context_payload AS previous_context,
            p.canonical_event AS parent_event,root.context_payload AS root_context
        FROM public.core_runtime_context fresh
        JOIN public.core_runtime_session s ON s.session_id=fresh.session_id
            AND s.active_generation=fresh.generation AND s.playthrough_id=fresh.playthrough_id AND s.state='active'
        JOIN public.core_request_execution child ON child.session_id=s.session_id
            AND child.request_id=:p5 AND child.generation=fresh.generation AND child.turn_id=:p4
        JOIN public.core_protocol_event cp ON cp.session_id=child.session_id AND cp.request_id=child.request_id
            AND cp.generation=child.generation AND cp.turn_id=child.turn_id AND cp.event_type=child.event_type
            AND cp.event_sha256=child.request_sha256 AND cp.canonical_event=:p6::jsonb AND cp.event_sha256=:p9
        JOIN public.core_protocol_event p ON p.session_id=s.session_id AND p.request_id=:p7
            AND p.generation=child.generation AND p.turn_id=child.turn_id
            AND p.canonical_event->>'context_sequence'=:p8::text
        JOIN public.core_request_execution parent ON parent.session_id=p.session_id AND parent.request_id=p.request_id
            AND parent.generation=p.generation AND parent.turn_id=p.turn_id AND parent.event_type=p.event_type
            AND parent.request_sha256=p.event_sha256 AND parent.state='complete'
        JOIN public.core_runtime_context previous ON previous.session_id=fresh.session_id
            AND previous.generation=fresh.generation AND previous.playthrough_id=fresh.playthrough_id
            AND previous.player_identity_id=fresh.player_identity_id
            AND previous.snapshot_sequence=COALESCE((p.canonical_event#>>'{payload,scene_context_sequence}')::bigint,:p8::bigint)
        JOIN public.core_runtime_context root ON root.session_id=fresh.session_id AND root.generation=fresh.generation
            AND root.playthrough_id=fresh.playthrough_id AND root.snapshot_sequence=:p8::bigint
        WHERE fresh.session_id=:p1 AND fresh.generation=:p2 AND fresh.snapshot_sequence=:p3
            AND fresh.snapshot_sequence>previous.snapshot_sequence AND s.runtime_variant=:p10
            AND (child.state IN ('claimed','streaming','complete') OR (:p11::boolean AND child.state='failed'
                AND COALESCE(child.error_code,'') NOT IN ('turn_cancelled','request_cancelled','superseded_turn')))
            AND fresh.received_at BETWEEN child.claimed_at-interval '10 seconds' AND child.claimed_at", $parameters);
    }

    /** The context of an earlier snapshot of the same player and playthrough as a later one. [] when none, null when the read fails. @return array<string, mixed>|null */
    public function previousSnapshotContext(string $sessionId, int $generation, int $previousSequence, int $freshSequence): ?array
    {
        return $this->rowOrNull("SELECT previous.context_payload
            FROM public.core_runtime_context previous JOIN public.core_runtime_context fresh
                ON fresh.session_id=previous.session_id AND fresh.generation=previous.generation
                AND fresh.playthrough_id=previous.playthrough_id AND fresh.player_identity_id=previous.player_identity_id
            WHERE previous.session_id=:p1 AND previous.generation=:p2 AND previous.snapshot_sequence=:p3
                AND fresh.snapshot_sequence=:p4", [$sessionId, $generation, $previousSequence, $freshSequence]);
    }

    /**
     * Playthrough and receive time of the newest accepted game context whose session and player identity agree on the
     * playthrough and game; null when there is none.
     *
     * @return array{playthrough_id: string, received_at: string}|null
     */
    public function latestAcceptedForPlayer(): ?array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT c.playthrough_id, c.received_at FROM public.core_runtime_context c
             JOIN public.core_runtime_session s ON s.session_id = c.session_id AND s.playthrough_id = c.playthrough_id
             JOIN public.core_actor_identity p ON p.id = c.player_identity_id AND p.playthrough_id = c.playthrough_id AND p.game = s.game
             ORDER BY c.received_at DESC, c.snapshot_sequence DESC, c.session_id ASC LIMIT 1'
        );

        return $row === false ? null : $row;
    }

    /**
     * The context payload of the newest earlier snapshot that completed or partly observed the active quests, for a context whose
     * session is active and whose target actor is active, when it is the snapshot with sequence $previousSequence; null otherwise.
     */
    public function previousQuestContextPayload(string $sessionId, int $generation, int $sequence, int $previousSequence): ?string
    {
        $payload = $this->connection()->fetchOne(
            "SELECT p.context_payload
             FROM public.core_runtime_context c
             JOIN public.core_runtime_session r ON r.session_id = c.session_id AND r.active_generation = c.generation
                AND r.playthrough_id = c.playthrough_id AND r.state = 'active'
             JOIN public.core_actor_activation a ON a.session_id = c.session_id AND a.generation = c.generation
                AND a.actor_identity_id = c.target_identity_id AND a.state = 'active'
             JOIN public.core_runtime_context p ON p.session_id = c.session_id AND p.generation = c.generation
                AND p.playthrough_id = c.playthrough_id AND p.player_identity_id = c.player_identity_id AND p.snapshot_sequence = ?
             WHERE c.session_id = ? AND c.generation = ? AND c.snapshot_sequence = ?
               AND p.snapshot_sequence = (SELECT max(q.snapshot_sequence) FROM public.core_runtime_context q
                WHERE q.session_id = c.session_id AND q.generation = c.generation AND q.playthrough_id = c.playthrough_id
                  AND q.player_identity_id = c.player_identity_id AND q.snapshot_sequence < c.snapshot_sequence
                  AND q.context_payload->>'active_quests_observation' IN ('complete', 'partial'))",
            [$previousSequence, $sessionId, $generation, $sequence]
        );

        return $payload === false ? null : (string) $payload;
    }

    /**
     * The context payload of the snapshot a claimed or streaming request answers, with the age of that frame in milliseconds and
     * whether it is fresh (received within ten seconds before the claim, the claim within thirty seconds). Null unless the event
     * is the stored canonical event of the request, the request is live and the session's active turn is this one.
     *
     * @return array<string, mixed>|null
     */
    public function combatFrame(string $sessionId, string $requestId, string $turnId, int $generation, int $sequence, string $canonicalJson, string $sha256): ?array
    {
        $row = $this->connection()->fetchAssociative(
            "SELECT c.context_payload,
                    GREATEST(0, FLOOR(EXTRACT(EPOCH FROM (clock_timestamp() - c.received_at)) * 1000)) AS combat_frame_age_ms,
                    (c.received_at <= e.claimed_at AND c.received_at >= e.claimed_at - INTERVAL '10 seconds'
                     AND e.claimed_at >= clock_timestamp() - INTERVAL '30 seconds') AS combat_frame_fresh
             FROM public.core_protocol_event p
             JOIN public.core_request_execution e USING (session_id, request_id)
             JOIN public.core_runtime_session r USING (session_id)
             JOIN public.core_runtime_context c ON c.session_id = p.session_id AND c.generation = p.generation AND c.snapshot_sequence = ?
             WHERE p.session_id = ? AND p.request_id = ? AND p.generation = ? AND p.turn_id = ?
               AND p.canonical_event = CAST(? AS jsonb) AND p.event_sha256 = ? AND e.request_sha256 = ?
               AND e.state IN ('claimed', 'streaming') AND COALESCE(e.error_code, '') NOT IN ('turn_cancelled', 'request_cancelled')
               AND r.state = 'active' AND r.active_generation = ? AND r.active_turn_id = ? AND r.active_turn_sequence = ?
               AND r.playthrough_id = c.playthrough_id",
            [$sequence, $sessionId, $requestId, $generation, $turnId, $canonicalJson, $sha256, $sha256, $generation, $turnId, $sequence]
        );

        return $row === false ? null : $row;
    }

    /** Whether this snapshot is the newest of its generation, received within the last five seconds, in the active flat session. */
    public function jevCaptureFresh(string $sessionId, int $generation, int $sequence): bool
    {
        return $this->connection()->fetchOne(
            "SELECT 1 FROM public.core_runtime_context c
             JOIN public.core_runtime_session r ON r.session_id = c.session_id
             WHERE c.session_id = ? AND c.generation = ? AND c.snapshot_sequence = ?
               AND r.state = 'active' AND r.active_generation = c.generation AND r.runtime_variant = 'flat'
               AND c.playthrough_id = r.playthrough_id
               AND c.received_at <= clock_timestamp() AND c.received_at >= clock_timestamp() - INTERVAL '5 seconds'
               AND NOT EXISTS (SELECT 1 FROM public.core_runtime_context newer
                   WHERE newer.session_id = c.session_id AND newer.generation = c.generation AND newer.snapshot_sequence > c.snapshot_sequence)",
            [$sessionId, $generation, $sequence]
        ) !== false;
    }

    /** How far the snapshot's target stood from the player, in game units; null when the snapshot does not say. */
    public function targetDistance(string $sessionId, int $generation, int $sequence): ?float
    {
        $distance = $this->connection()->fetchOne(
            "SELECT s->>'distance' FROM public.core_runtime_context c
                CROSS JOIN LATERAL jsonb_array_elements(c.context_payload->'actor_states') s
              WHERE c.session_id = ? AND c.generation = ? AND c.snapshot_sequence = ? AND s->'actor' = c.context_payload->'target'
              LIMIT 1",
            [$sessionId, $generation, $sequence]
        );

        return is_numeric($distance) ? (float) $distance : null;
    }

    /**
     * The context payload of one snapshot, decoded, whether or not its session is still active (a PipVision capture's
     * context, read for the equipment the game observed). Null when there is none or it is not an object.
     *
     * @return array<string, mixed>|null
     */
    public function payload(string $sessionId, int $generation, int $sequence): ?array
    {
        $json = $this->connection()->fetchOne(
            'SELECT context_payload FROM public.core_runtime_context WHERE session_id = ? AND generation = ? AND snapshot_sequence = ?',
            [$sessionId, $generation, $sequence]
        );
        $payload = is_string($json) ? json_decode($json, true) : null;

        return is_array($payload) && !array_is_list($payload) ? $payload : null;
    }
}
