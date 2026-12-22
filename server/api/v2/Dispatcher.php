<?php

namespace Synth\Api\V2;

// Thin v2 dispatch for explicit native dialogue: conversation-intent typed turns and speech receipts.
// main.php selects it from the single validated wire event before api/v2/pipeline.php is loaded; every
// other event, including unmarked typed text, keeps the legacy pipeline. synth_api_v2_dispatch() in dispatch.php
// forwards here.
use Synth\Drivers\Llm\ModelSlot;
use Synth\Bootstrap;
use Synth\Managers\LocationManager\LocationCatalog;
use Synth\Managers\LocationManager\LocationStore;
use Synth\Managers\NpcRegistration\RuntimeActorService;

require_once dirname(__DIR__, 2).'/managers/ListenerManager/Native/request.php';
require_once dirname(__DIR__, 2).'/managers/MessageHandler/Native/synth_protocol_state.php';
require_once dirname(__DIR__, 2).'/workers/Player2/Native/player2_health.php';
require_once dirname(__DIR__, 2).'/bootstrap.php';

final class Dispatcher
{
    // Claim, replay and pending semantics are the shared canonical ones. A conversation turn owns its own
    // terminal output; a receipt is acknowledged with its stored state or refused with a specific code.
    public static function dispatch(string $root, array $event, string $route): void
    {
        $app = Bootstrap::boot($root);
        $output = new ProtocolOutput($app->db, $event);
        $output->open();
        $legacy = static fn(callable $call) => self::legacyScope($app, $call);
        // Request-wide only the start-line server version used by the shared frame encoders.
        if (array_key_exists('SYNTH_SERVER_VERSION', $app->config)) \Synth\Bootstrap::set('SYNTH_SERVER_VERSION', $app->config['SYNTH_SERVER_VERSION']);
        try {
            // Keyed upserts only: a replay changes nothing, so the catalog takes no request claim (docs/LOCATION-CATALOG.md).
            if ($route === 'location_catalog') { self::locationCatalog($app, $output, $event); return; }
            // A save signal carries no turn: it is validated and recorded through the session manager, takes no request claim
            // and replays freely (the record is idempotent per save).
            if ($route === 'save_created') { self::saveCreated($app, $output, $event); return; }
            // Keep or Delete of the history recorded after the loaded save: no turn and no request claim. A repeated check or
            // Keep answers the same; a repeated Delete finds nothing left (managers/SaveState/SaveRollback).
            if ($route === 'save_rollback') {
                [$code, $detail] = $legacy(fn() => \Synth\Managers\SaveState\SaveRollback::handle($event));
                $output->ack($code, $detail === '' ? [] : ['detail' => $detail]);
                return;
            }
            // Runtime actor registration, retirement and post-load sync: validated by ingress, checked against the session and
            // written in their own transactions; idempotent, so no request claim (RuntimeActorService).
            if ($route === 'runtime_actor') { self::runtimeActor($app, $output, $event); return; }
            // Object NPCs: checked against the session like the runtime actor messages, written in one transaction, no request
            // claim; a repeated registration is refused as object_npc_exists (NpcRegistration\ObjectNpcWire).
            if ($route === 'npc_add') {
                try { [$code, $details] = $legacy(fn() => \Synth\Managers\NpcRegistration\ObjectNpcWire::handle($app->db, $event)); }
                catch (\DomainException $error) { $output->terminal($error->getMessage()); return; }
                foreach ($details as $index => $detail) {
                    $output->emit('status', 'status:'.($index + 1), ['code' => $code, 'detail' => json_encode($detail, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)]);
                }
                $output->complete();
                return;
            }
            // `/place` and the Utilities Custom Location card: checked against the session, written in one transaction under the
            // playthrough's lock, no request claim; a repeated create is refused as name_taken (LocationManager\LocationPlaceWire).
            if ($route === 'place_name') {
                $answer = $legacy(fn() => \Synth\Managers\LocationManager\LocationPlaceWire::handle($app->db, $event));
                $output->ack($answer[0], ['detail' => $answer[1]] + (isset($answer[2]) ? ['place_state' => $answer[2]] : []));
                return;
            }
            $legacy(synthPlayer2HealthMarkGameActivity(...));
            $claim = synth_protocol_claim_request($app->db, $event, true);
            if (($claim['status'] ?? '') === 'replay') { synth_protocol_emit_replay($claim); return; }
            if ($claim['status'] === 'narrator_state_changed') { $output->terminal('narrator_state_changed'); return; }
            if (($claim['status'] ?? '') === 'pending') {
                synth_reject_json_request(409, 'An identical request is already being processed', [
                    'code' => 'request_pending', 'retryable' => true]);
            }
            // The one explicit owner of every persistence and admission write below, returned by the committed claim
            // itself; no request global is claimed. It is bound to the output before liveness is checked, so a
            // cancellation or supersession since the claim is still concluded (recorded) as this claim's cancelled outcome.
            $owner = $claim['owner'];
            $output->claimed($owner);
            $output->assertActive();
            if ($route === 'narrator') {
                ModelSlot::during(ModelSlot::PLAYER, fn () => $app->privateNarrator($output, $owner, $legacy)->handle($event), $app->db);
                return;
            }
            // Readable notes: a private read or an explicit share, recorded under this claim (ReadingManager\ReadableNotes).
            if ($route === 'note') {
                try { $state = \Synth\Managers\ReadingManager\ReadableNotes::handle($app->db, $owner); }
                catch (\DomainException $error) {
                    $output->terminal(str_starts_with($error->getMessage(), 'note_') ? $error->getMessage() : 'note_refused');
                    return;
                }
                $output->ack($event['type'].'_accepted', ['detail' => $state]);
                return;
            }
            // In-game Hypnosis: the model call runs after the committed claim with no transaction open, so a retry of this
            // request_id is answered request_pending above or replayed, never called again (CharacterManager\NpcHypnosisWire).
            if ($route === 'npc_hypnosis') {
                try { [$code, $result] = $legacy(fn() => \Synth\Managers\CharacterManager\NpcHypnosisWire::handle($app->db, $app->config, $owner->event)); }
                catch (\DomainException $error) { $output->terminal($error->getMessage()); return; }
                $output->ack($code, ['detail' => json_encode($result, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)]);
                return;
            }
            if ($route === 'conversation') {
                require_once dirname(__DIR__, 2).'/managers/ContextManager/Native/synth_control.php';
                synth_control_note_talk_slot($app->db, $event);
                ModelSlot::during(ModelSlot::PLAYER, fn () => $app->dialogue($output, $owner, $legacy)->converse($event, $owner), $app->db);
                return;
            }
            try { $state = $app->receipts($owner)->receipt($event); }
            catch (\DomainException $error) {
                $output->terminal(in_array($error->getMessage(), ['receipt_conflict', 'receipt_owner_mismatch'], true)
                    ? $error->getMessage() : 'receipt_invalid');
                return;
            }
            $output->ack('speech_receipt_accepted', ['detail' => $state]);
        } catch (\SYNTHProtocolCancelled) {
            $output->cancelled();
        } catch (\Throwable) {
            \Logger::error('[request] backend_request_failed');
            $output->failed();
        }
    }

    // Location catalog export: the event is already shape-validated by ingress. LocationStore writes the valid records in one
    // transaction and reports per-record refusals in the acknowledgement. A request from a session that is not the active
    // generation writes nothing and fails, so the client counts that batch as failed (docs/LOCATION-CATALOG.md).
    private static function locationCatalog(Bootstrap $app, ProtocolOutput $output, array $event): void
    {
        $store = new LocationStore($app->db);
        $stored = $store->store($event);
        if ($stored === null) { $output->terminal('location_catalog_session_inactive'); return; }
        LocationCatalog::logRequest($event, $stored);
        $output->ack('location_catalog_accepted', ['detail' => LocationCatalog::detail($stored)]);
        // A first entry while the catalog still needs a sync wakes the game to export (throttled; best effort, after the answer).
        if ($event['payload']['mode'] === 'upsert') {
            try { $store->requestSyncIfNeeded(); } catch (\Throwable) { \Logger::warn('[location_catalog] sync_hint_failed'); }
        }
    }

    // The player made a save. SessionManager owns the meaning (SaveState holds the save policy); nothing is stored yet, so
    // the acknowledgement only confirms the signal was accepted for the named playthrough.
    private static function saveCreated(Bootstrap $app, ProtocolOutput $output, array $event): void
    {
        $app->sessions()->saveCreated($event);
        $output->ack('save_created_accepted');
    }

    // identity.runtime_actors: one runtime_actor_result status line per registered actor (one for a retire or a sync), each
    // carrying its runtime-actor-result.schema.json detail as JSON, then the end of the stream.
    private static function runtimeActor(Bootstrap $app, ProtocolOutput $output, array $event): void
    {
        $results = RuntimeActorService::over($app->db)->handle($event);
        foreach ($results as $index => $result) {
            $output->emit('status', 'status:'.($index + 1), ['code' => RuntimeActorService::STATUS_CODE,
                'detail' => json_encode($result, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)]);
        }
        $output->complete();
    }

    // Legacy compatibility for one adapter call: the game-activity marker (player2 health options), the TTS
    // connector/NPC voice resolver, API-badge credential lookup, speech plan capture and worker launch read the
    // shared connection and voice directories from runtime globals. Only these named values are installed, only for
    // that call, then restored. No claimed request or event is ever installed: persistence authority is the
    // explicit owner. Retire each entry when its consumer accepts explicit inputs.
    private static function legacyScope(Bootstrap $app, callable $call)
    {
        $values = ['db' => $app->db];
        foreach (['SYNTH_VOICE_SAMPLE_DIR', 'VOICE_SAMPLE_DIR', 'VOICE_DIR'] as $key) {
            if (array_key_exists($key, $app->config)) $values[$key] = $app->config[$key];
        }
        $previous = [];
        foreach ($values as $key => $value) {
            if (\Synth\Bootstrap::exists($key)) $previous[$key] = \Synth\Bootstrap::config($key);
            \Synth\Bootstrap::set($key, $value);
        }
        try {
            return $call();
        } finally {
            foreach ($values as $key => $_) {
                if (array_key_exists($key, $previous)) \Synth\Bootstrap::set($key, $previous[$key]);
                else \Synth\Bootstrap::forget($key);
            }
        }
    }
}
