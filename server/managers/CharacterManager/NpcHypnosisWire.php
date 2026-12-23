<?php

/**
 * In-game Hypnosis (npc.hypnosis.v1, protocol/v2/schemas/npc-hypnosis.schema.json): the flat game's `/hypnosis <instruction>`
 * and `/hypnosis undo` for the NPC the player addresses, after the player's Yes in the game.
 *
 * The event names the actor by its game identity; only an NPC the game has registered for the session's playthrough is
 * hypnotised (a runtime 0xFF actor or an unregistered one is not_found). Apply is NpcHypnosis::apply, the same logic and
 * model call as the NPC editor's Hypnosis. Undo is the profile-history Revert of POST /edit/npc/{id}/profile-revisions with
 * the apply's undo token, refused as stale_revision once anything changed since. Everything stays off while
 * NPC_HYPNOSIS_ENABLED is off: the init does not grant it and an event is refused as disabled before any lookup or call.
 *
 * The api/v2 Dispatcher runs this after the committed request claim, outside any transaction, so the model call holds no
 * database lock; a retry of the same request_id is answered request_pending or replayed by the claim, never called twice.
 */
declare(strict_types=1);

namespace Synth\Managers\CharacterManager;

use DomainException;
use RuntimeException;
use Synth\Core\DbManager\Dao\GeneralSettingsDao;
use Synth\Core\DbManager\Dao\RuntimeSessionDao;
use Synth\Core\Entities\System\Npc;
use Synth\Core\Entities\System\NpcProfileRevision;

final class NpcHypnosisWire
{
    public const CAPABILITY = 'npc.hypnosis.v1';
    public const APPLIED = 'npc_hypnosis_applied';
    public const UNDONE = 'npc_hypnosis_undone';
    // Undo refused because the profile changed after the Hypnosis it would undo (or it was already undone).
    public const STALE_REVISION = 'stale_revision';
    // The model gave no usable answer; nothing was stored.
    public const NOT_GENERATED = 'not_generated';

    /** Flat or VR 1.2.72 v2 lane that listed the capability; v1 and older VR runtimes never may. */
    public static function supported(array $event): bool
    {
        $laneOk = ($event['runtime_variant'] ?? '') === 'flat'
            || (($event['runtime_variant'] ?? '') === 'vr' && ($event['runtime_version'] ?? '') === '1.2.72');
        return ($event['protocol_version'] ?? 1) === 2 && $laneOk
            && in_array(self::CAPABILITY, $event['capabilities'] ?? [], true);
    }

    /** The init grant: a supported init while NPC_HYPNOSIS_ENABLED is on. */
    public static function isOffered(?object $db, array $event): bool
    {
        return ($event['type'] ?? '') === 'init' && self::supported($event) && self::settings($db, [])['enabled'];
    }

    /**
     * Trust-boundary shape of an npc_hypnosis payload whose actor ingress already validated.
     *
     * @throws DomainException With the issue code.
     */
    public static function validatePayload(array $payload): array
    {
        $apply = ($payload['action'] ?? null) === 'apply';
        if (!$apply && ($payload['action'] ?? null) !== 'undo') throw new DomainException('invalid_action');
        $keys = array_keys($payload);
        sort($keys);
        if ($keys !== ($apply ? ['action', 'actor', 'instruction'] : ['action', 'actor', 'undo'])) throw new DomainException('unknown_or_missing_field');
        $form = strtoupper((string) $payload['actor']['form_id']);
        if ($form === '0X00000014' || $form === '0X00000000') throw new DomainException('actor_not_npc');
        if ($apply) {
            $instruction = $payload['instruction'];
            if (!is_string($instruction) || preg_match('/[\x00-\x1F\x7F]/', $instruction) === 1) throw new DomainException('invalid_instruction');
            try {
                NpcHypnosis::instructionOf($instruction);
            } catch (\InvalidArgumentException) {
                throw new DomainException('invalid_instruction');
            }
            return $payload;
        }
        $undo = $payload['undo'];
        if (!is_array($undo) || count($undo) !== 2) throw new DomainException('invalid_undo');
        foreach (['revision_id', 'expected_revision'] as $key) {
            if (!is_int($undo[$key] ?? null) || $undo[$key] < 1 || $undo[$key] > 9007199254740991) throw new DomainException('invalid_undo');
        }
        // A Hypnosis undo token names the change it made as both the revision to put back and the witness.
        if ($undo['revision_id'] !== $undo['expected_revision']) throw new DomainException('invalid_undo');

        return $payload;
    }

    /**
     * Applies or undoes one Hypnosis for the claimed event.
     *
     * @param object $db The legacy sql session; no transaction may be open.
     * @param array<string, mixed> $config Server configuration, read when a setting has no stored value.
     * @return array{0: string, 1: array{changed: bool, fields: list<string>, shadowed: list<string>|null, undo: array{revision_id: int, expected_revision: int}|null}}
     * @throws DomainException With the terminal code; nothing was stored.
     */
    public static function handle(object $db, array $config, array $event): array
    {
        $settings = self::settings($db, $config);
        if (!$settings['enabled']) throw new DomainException(NpcHypnosis::DISABLED);
        $payload = $event['payload'];
        $actor = $payload['actor'];
        $form = strtoupper((string) $actor['form_id']);
        // Runtime (0xFF) actors have no stable editor row to rewrite.
        if (str_starts_with($form, '0XFF') || !RuntimeSessionDao::current($db)->isActive((string) $event['session_id'], (string) $actor['playthrough_id'])) {
            throw new DomainException(NpcHypnosis::NOT_FOUND);
        }
        $npcId = Npc::editorIdForActor($db, (string) $actor['playthrough_id'], '0x' . substr($form, 2), (string) $actor['origin_plugin'], '');
        if ($npcId === null) throw new DomainException(NpcHypnosis::NOT_FOUND);

        if ($payload['action'] === 'apply') {
            try {
                $result = (new NpcHypnosis(null, $settings['connector'], true))->apply($npcId, $payload['instruction']);
            } catch (RuntimeException) {
                throw new DomainException(self::NOT_GENERATED);
            }
            \Logger::info('[npc_hypnosis] applied npc_id=' . $npcId . ' changed=' . ($result['changed'] ? 'true' : 'false'));

            return [self::APPLIED, $result];
        }
        $undo = $payload['undo'];
        $reverted = NpcProfileRevision::revert($npcId, $undo['revision_id'], $undo['expected_revision']);
        $refusal = match ($reverted['outcome']) {
            'reverted', 'unchanged' => null,
            'locked' => NpcHypnosis::LOCKED,
            'stale' => self::STALE_REVISION,
            default => NpcHypnosis::NOT_FOUND,
        };
        if ($refusal !== null) throw new DomainException($refusal);
        \Logger::info('[npc_hypnosis] undone npc_id=' . $npcId . ' outcome=' . $reverted['outcome']);

        return [self::UNDONE, ['changed' => $reverted['outcome'] === 'reverted', 'fields' => NpcHypnosis::FIELDS, 'shadowed' => null, 'undo' => null]];
    }

    /**
     * NPC_HYPNOSIS_ENABLED and CORE_CONNECTOR_PROFILES (else CORE_CONNECTOR_LARGE): the stored general setting, else the configuration file's value.
     *
     * @return array{enabled: bool, connector: int}
     */
    private static function settings(?object $db, array $config): array
    {
        $keys = ['NPC_HYPNOSIS_ENABLED', 'CORE_CONNECTOR_PROFILES', 'CORE_CONNECTOR_LARGE'];
        $stored = [];
        if ($db !== null) {
            try {
                $stored = GeneralSettingsDao::current($db)->values($keys);
            } catch (RuntimeException) {
                $stored = [];
            }
        }
        $value = static fn (string $key) => $stored[$key] ?? $config[$key] ?? \Synth\Bootstrap::config($key);

        return ['enabled' => filter_var($value('NPC_HYPNOSIS_ENABLED') ?? false, FILTER_VALIDATE_BOOLEAN),
            'connector' => (int) ($value('CORE_CONNECTOR_PROFILES') ?: $value('CORE_CONNECTOR_LARGE'))];
    }
}
