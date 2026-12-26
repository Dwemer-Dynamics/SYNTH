<?php

// RuntimeActorService: the server side of the runtime_actor_register, _retire and _sync messages (capability
// identity.runtime_actors; docs/RUNTIME-ACTORS.md, section 5). The payload is already shape-checked by the ingress
// (RuntimeActorWire). Here the playthrough is checked against the session that sent it: the session must be active in
// exactly that playthrough, at the event's generation, and must have negotiated the capability at init. Each write runs in
// its own database transaction, which also resolves the pending references that waited for the actor, so a character, its
// actor row and the events that named it change together or not at all. Nothing in a transaction calls the network or a model.

declare(strict_types=1);

namespace Synth\Managers\NpcRegistration;

use Synth\Core\DbManager\Dao\ContextEventDao;
use Synth\Core\DbManager\Dao\NpcActorDao;
use Synth\Core\DbManager\Dao\NpcDao;
use Synth\Core\DbManager\Dao\NpcRuntimeActorDao;
use Synth\Core\DbManager\Dao\PluginManifestRevisionDao;
use Synth\Core\DbManager\Dao\RuntimeSessionDao;
use Synth\Managers\ReferenceResolver\PendingReferences;
use Synth\Managers\ReferenceResolver\ReferenceResolver;

/** Registers, retires and syncs runtime actors for one validated v2 event. */
final class RuntimeActorService
{
    public const STATUS_CODE = 'runtime_actor_result';

    /** @param object $db the legacy session every DAO here runs on (it owns BEGIN and COMMIT) */
    public function __construct(
        private readonly object $db,
        private readonly NpcRegistration $registration,
        private readonly NpcRuntimeActorDao $runtimeActors,
        private readonly RuntimeSessionDao $sessions,
        private readonly PendingReferences $pending,
    ) {
    }

    /** The service over one legacy database session. */
    public static function over(object $db, int $maxPerPlaythrough = NpcRegistration::MAX_PER_PLAYTHROUGH): self
    {
        // The request path does not run Database::boot(); the runtime actor entity needs the project's column types.
        \Synth\Core\DbManager\Database::registerTypes();
        $runtimeActors = NpcRuntimeActorDao::current($db);
        $actors = NpcActorDao::current($db);
        $resolver = new ReferenceResolver($actors, $runtimeActors, PluginManifestRevisionDao::current($db));

        return new self($db, new NpcRegistration($actors, $runtimeActors, NpcDao::current($db), $maxPerPlaythrough), $runtimeActors,
            RuntimeSessionDao::current($db), new PendingReferences(ContextEventDao::current($db), $resolver));
    }

    /**
     * Handles one runtime_actor_* event and returns the result details in request order (one per registered actor, one for a
     * retire or a sync), each matching runtime-actor-result.schema.json.
     *
     * @return list<array<string, mixed>>
     */
    public function handle(array $event): array
    {
        $payload = $event['payload'];
        $playthrough = (string) $payload['playthrough_id'];
        $refusal = $this->sessionRefusal($event, $playthrough);
        if ($event['type'] === 'runtime_actor_register') {
            $actors = array_key_exists('actor', $payload) ? [$payload['actor']] : $payload['actors'];
            $results = [];
            foreach ($actors as $actor) {
                $result = $refusal !== null
                    ? self::result('register', 'rejected', $refusal, $actor['runtime_actor_id'])
                    : $this->transaction(fn (): array => $this->registerOne($playthrough, $actor, (string) $event['session_id']));
                $results[] = $result;
                // Only a committed new character qualifies. Refresh, re-adoption and refusal never register a new NPC.
                if ($result['status'] === RegistrationResult::REGISTERED) {
                    \Synth\Managers\ExtensionManager\ExtensionManager::publish(
                        \Synth\Managers\ExtensionManager\Hooks::NPC_REGISTERED,
                        ['playthrough_id' => $playthrough, 'runtime_actor_id' => $result['runtime_actor_id'],
                            'actor_ref' => $result['actor_ref']]
                    );
                }
                if (($result['status'] ?? null) !== 'rejected' && is_string($result['actor_ref'] ?? null)
                    && str_starts_with($result['actor_ref'], 'chr:')) {
                    $npcId = (int) substr($result['actor_ref'], 4);
                    if ($npcId > 0) {
                        $this->seedSentiments($playthrough, $npcId);
                    }
                }
            }

            return $results;
        }
        if ($event['type'] === 'runtime_actor_retire') {
            $id = strtolower((string) $payload['runtime_actor_id']);
            if ($refusal !== null) {
                return [self::result('retire', 'rejected', $refusal, $id)];
            }

            return [$this->transaction(fn (): array => $this->runtimeActors->find($playthrough, $id) === null
                ? self::result('retire', 'rejected', 'unknown_actor', $id)
                : ($this->registration->retireRuntime($playthrough, $id, (string) $payload['reason'])
                    ? self::result('retire', 'retired', null, $id)
                    : self::result('retire', 'rejected', 'invalid_identity', $id)))];
        }
        if ($refusal !== null) {
            return [self::result('sync', 'rejected', $refusal) + ['rebound' => 0, 'not_in_save' => 0, 'ignored' => count($payload['actors'])]];
        }

        return [$this->transaction(function () use ($playthrough, $payload): array {
            $known = $this->runtimeActors->activeIds($playthrough);
            // Every active row steps aside first, so two listed actors that swapped form ids never meet the active-form index;
            // the listed ones become active again at their new form id.
            foreach ($known as $id) {
                $this->runtimeActors->setStatus($playthrough, $id, 'not_in_save');
            }
            $counts = $this->registration->syncRuntime($playthrough, $payload['actors'], $known);

            return self::result('sync', 'synced', null) + $counts;
        })];
    }

    /** Why a session may not write runtime actors for this playthrough, or null when it may. */
    private function sessionRefusal(array $event, string $playthrough): ?string
    {
        $row = $this->sessions->activeInPlaythrough((string) $event['session_id'], $playthrough);
        if ($row === null) {
            $bound = $this->sessions->playthroughOf((string) $event['session_id']);

            return $bound !== null && $bound !== $playthrough && !str_starts_with($bound, 'unbound:') ? 'playthrough_mismatch' : 'session_inactive';
        }
        $capabilities = is_array($row['capabilities'] ?? null) ? $row['capabilities'] : json_decode((string) ($row['capabilities'] ?? ''), true);
        if ((int) ($row['active_generation'] ?? 0) !== (int) $event['generation']
            || !is_array($capabilities) || !in_array(RuntimeActorWire::CAPABILITY, $capabilities, true)) {
            return 'session_inactive';
        }

        return null;
    }

    /** One registration inside the caller's transaction. @param array<string, mixed> $actor @return array<string, mixed> */
    private function registerOne(string $playthrough, array $actor, string $sessionId): array
    {
        $id = strtolower((string) $actor['runtime_actor_id']);
        $existing = $this->runtimeActors->find($playthrough, $id);
        if ($existing !== null && in_array($existing->getStatus(), ['retired', 'replaced'], true)) {
            return self::result('register', 'rejected', 'rebind_required', $id);
        }
        // The form id is a hint (invariant 4): an active actor still holding it is no longer in the save under it.
        $holder = $this->runtimeActors->findActiveByFormId($playthrough, substr(strtoupper((string) $actor['form_id']), 2));
        if ($holder !== null && strtolower($holder->getRuntimeActorId()) !== $id) {
            $this->runtimeActors->setStatus($playthrough, $holder->getRuntimeActorId(), 'not_in_save');
        }
        $registered = $this->registration->registerRuntime(['playthrough_id' => $playthrough] + $actor, $sessionId);
        if (!$registered->isAccepted()) {
            return self::result('register', 'rejected', (string) $registered->reason, $id);
        }
        // A concurrent upsert can keep another transaction's character. Roll back the losing creation.
        if ($registered->status === RegistrationResult::REGISTERED
            && !\Synth\Core\Entities\System\NpcRuntimeActor::ownsRegistration($this->runtimeActors, $playthrough, $id, $registered->characterId)) {
            return self::result('register', 'rejected', 'rebind_required', $id);
        }
        $this->pending->resolveRuntimeActor($playthrough, $id);

        return self::result('register', $registered->status, null, $id) + ['actor_ref' => 'chr:'.$registered->characterId];
    }

    /** One result detail. @return array<string, mixed> */
    private static function result(string $operation, string $status, ?string $reason, ?string $runtimeActorId = null): array
    {
        $result = ['operation' => $operation];
        if ($runtimeActorId !== null) {
            $result['runtime_actor_id'] = strtolower($runtimeActorId);
        }

        return $result + ['status' => $status, 'reason' => $reason];
    }

    /** Seeds NPC -> NPC start sentiments from bio seeds after registration commits; never breaks registration. */
    private function seedSentiments(string $playthroughId, int $npcId): void
    {
        try {
            \Synth\Managers\SentimentManager\SentimentSeeds::seedAround(
                \Synth\Managers\ConfigManager\ConfigManager::forSession($this->db),
                $playthroughId,
                $npcId,
                $this->db
            );
        } catch (\Throwable $exception) {
            if (class_exists(\Synth\Lib\Logger::class)) {
                \Synth\Lib\Logger::log(\Synth\Lib\Logger::WARN, 'NpcRegistration', "Sentiment seeds of NPC {$npcId} not written: {$exception->getMessage()}");
            }
        }
    }

    /**
     * Runs one write in its own transaction on the legacy session. The invariant: a character row, its runtime actor row and
     * the events whose pending references now point at it are committed together or not at all; a rejected result stores
     * nothing, so its transaction is rolled back.
     */
    private function transaction(callable $work): array
    {
        (new \Synth\Core\DbManager\Dao\SessionTransactionDao($this->db))->begin();
        try {
            $result = $work();
            if (($result['status'] ?? null) === 'rejected') {
                (new \Synth\Core\DbManager\Dao\SessionTransactionDao($this->db))->rollback();

                return $result;
            }
            $commit = (new \Synth\Core\DbManager\Dao\SessionTransactionDao($this->db))->commit();
            if ($commit === false || ($commit !== true && pg_result_status($commit, PGSQL_STATUS_STRING) !== 'COMMIT')) {
                throw new \RuntimeException('Unable to confirm the runtime actor commit.');
            }

            return $result;
        } catch (\Throwable $error) {
            try {
                (new \Synth\Core\DbManager\Dao\SessionTransactionDao($this->db))->rollback();
            } catch (\Throwable) {
            }
            throw $error;
        }
    }
}
