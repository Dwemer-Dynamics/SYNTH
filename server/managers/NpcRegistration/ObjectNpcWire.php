<?php

/**
 * Item NPCs (npc.object.v1, protocol/v2/schemas/npc-add.schema.json): turns one exact Fallout 4 world object (loose item,
 * terminal, radio/activator, container, furniture, light or movable static) into a public or private NPC, and lists the
 * playthrough's Item NPCs after a load so the client can route typed and push-to-talk lines to them.
 *
 * `npc_add` with action `register` names the item by its game identity (`actor`, whose display_name is the chosen name) and
 * by its talking-object binding (`binding`, NarratorObjectIdentity). The NPC is an ordinary core_npc row bound to that actor
 * identity, so the dialogue pipeline, memories and history treat it like any NPC; the row also keeps the binding, a random
 * game voice chosen once, and is never offered actions (ActionsManager\TurnActionScope). An item that is a talking object of
 * this playthrough is refused, and the talking-object side refuses an object NPC (Narrator\PrivateNarratorManager).
 *
 * Like the runtime actor messages, it is not bound to a turn: the session must be active in the payload's playthrough, at the
 * event's generation, with the capability negotiated at init. The write is one transaction; nothing calls a model.
 */
declare(strict_types=1);

namespace Synth\Managers\NpcRegistration;

require_once dirname(__DIR__) . '/ListenerManager/Native/synth_ingress.php';

use DomainException;
use Synth\Core\DbManager\Dao\NpcActorDao;
use Synth\Core\DbManager\Dao\NpcDao;
use Synth\Core\DbManager\Dao\NpcRuntimeActorDao;
use Synth\Core\DbManager\Dao\ProfileDao;
use Synth\Core\DbManager\Dao\RuntimeSessionDao;
use Synth\Managers\Narrator\NarratorObjectIdentity;
use Synth\Managers\TtsStudio\VoiceSampleStore;

final class ObjectNpcWire
{
    public const CAPABILITY = 'npc.object.v1';
    public const REGISTERED = 'object_npc_registered';
    public const LISTED = 'object_npc_listed';
    public const MAX_PER_PLAYTHROUGH = 32;
    public const MAX_NAME = 120;
    public const MAX_BIO = 2000;
    public const MAX_VOICE_ID = 128;
    public const MAX_BASE_NAME = 128;
    // Generic Fallout 4 vanilla voice types, accepted for explicit selection and used when no local voice sample exists.
    public const GAME_VOICES = ['maleeventoned', 'maleboston', 'malerough', 'maleold', 'maleyoungeager', 'malebrute',
        'femaleeventoned', 'femaleboston', 'femalerough', 'femaleold', 'femaleyoungeager'];

    /** Any flat or VR v2 lane that listed the capability; v1 never may. */
    public static function supported(array $event): bool
    {
        return ($event['protocol_version'] ?? 1) === 2
            && in_array($event['runtime_variant'] ?? '', ['flat', 'vr'], true)
            && in_array(self::CAPABILITY, $event['capabilities'] ?? [], true);
    }

    /** The init grant: a supported init on a schema that has the object NPC binding. */
    public static function isOffered(?object $db, array $event): bool
    {
        if (($event['type'] ?? '') !== 'init' || !self::supported($event) || $db === null) return false;
        try {
            NpcDao::current($db)->objectNpcs('synth-probe', 1);
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Resolves an explicit voice_id against Fallout 4 generic vanilla voices or playable local VoiceSampleStore samples.
     * Returns the canonical voice ID, or null when malformed or unknown.
     */
    public static function resolveVoice(mixed $voiceId, ?string $voicesDir = null): ?string
    {
        if (!is_string($voiceId) || strlen($voiceId) < 1 || strlen($voiceId) > self::MAX_VOICE_ID
            || preg_match('/^[A-Za-z0-9_.-]{1,128}$/D', $voiceId) !== 1 || str_contains($voiceId, '..')) {
            return null;
        }
        $lower = strtolower($voiceId);
        if (in_array($lower, self::GAME_VOICES, true)) {
            return $lower;
        }
        foreach (self::playableLocalVoices($voicesDir) as $sampleVoice) {
            if ($sampleVoice === $voiceId || strcasecmp($sampleVoice, $voiceId) === 0) {
                return $sampleVoice;
            }
        }

        return null;
    }

    /**
     * Trust-boundary shape of an npc_add payload whose actor ingress already validated.
     *
     * @throws DomainException With the issue code.
     */
    public static function validatePayload(array $payload, ?string $voicesDir = null): array
    {
        if (($payload['kind'] ?? null) !== 'object') throw new DomainException('invalid_kind');
        $register = ($payload['action'] ?? null) === 'register';
        if (!$register && ($payload['action'] ?? null) !== 'list') throw new DomainException('invalid_action');
        $keys = array_keys($payload);
        if ($register) {
            $required = ['action', 'actor', 'binding', 'kind', 'playthrough_id'];
            $optional = ['base_name', 'bio', 'private', 'voice_id'];
            if (array_diff($required, $keys) !== [] || array_diff($keys, array_merge($required, $optional)) !== []) {
                throw new DomainException('unknown_or_missing_field');
            }
        } else {
            sort($keys);
            if ($keys !== ['action', 'kind', 'playthrough_id']) throw new DomainException('unknown_or_missing_field');
        }
        if (!is_string($payload['playthrough_id']) || preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D', $payload['playthrough_id']) !== 1)
            throw new DomainException('invalid_playthrough');
        if (!$register) return $payload;
        $payload['binding'] = NarratorObjectIdentity::validate($payload['binding'], 'payload.binding');
        // A runtime-created (0xFF) item has no plugin to link; v1 refuses it at the trust boundary as the schema does.
        if ($payload['binding']['ref_plugin'] === null) throw new DomainException('runtime_reference');
        $name = $payload['actor']['display_name'] ?? null;
        if (!is_string($name) || trim($name) === '' || mb_strlen($name) > self::MAX_NAME || preg_match('/[\x00-\x1F\x7F]/', $name) === 1)
            throw new DomainException('invalid_name');
        if (($payload['actor']['playthrough_id'] ?? null) !== $payload['playthrough_id']) throw new DomainException('playthrough_mismatch');
        if (array_key_exists('bio', $payload) && (!is_string($payload['bio']) || mb_strlen($payload['bio']) > self::MAX_BIO
            || preg_match('/[\x00-\x1F\x7F]/', $payload['bio']) === 1)) throw new DomainException('invalid_bio');
        if (array_key_exists('private', $payload) && !is_bool($payload['private'])) throw new DomainException('invalid_private');
        if (array_key_exists('base_name', $payload)) {
            if (!is_string($payload['base_name']) || mb_strlen($payload['base_name']) > self::MAX_BASE_NAME
                || preg_match('/[\x00-\x1F\x7F]/', $payload['base_name']) === 1) {
                throw new DomainException('invalid_base_name');
            }
            $payload['base_name'] = trim($payload['base_name']);
        }
        if (array_key_exists('voice_id', $payload)) {
            $resolved = self::resolveVoice($payload['voice_id'], $voicesDir);
            if ($resolved === null) throw new DomainException('invalid_voice_id');
            $payload['voice_id'] = $resolved;
        }

        return $payload;
    }

    /**
     * Registers or lists for one validated event.
     *
     * @return array{0: string, 1: list<array<string, mixed>>} the status code and one JSON detail per status line: the new NPC,
     *     or each listed object NPC (a status detail holds at most 1024 bytes, so a listing is one line per NPC)
     * @throws DomainException With the terminal code; nothing was stored.
     */
    public static function handle(object $db, array $event, ?string $voicesDir = null): array
    {
        $payload = $event['payload'];
        $playthrough = (string) $payload['playthrough_id'];
        $row = RuntimeSessionDao::current($db)->activeInPlaythrough((string) $event['session_id'], $playthrough);
        $capabilities = is_array($row['capabilities'] ?? null) ? $row['capabilities'] : json_decode((string) ($row['capabilities'] ?? ''), true);
        if ($row === null || (int) ($row['active_generation'] ?? 0) !== (int) $event['generation']
            || !is_array($capabilities) || !in_array(self::CAPABILITY, $capabilities, true)) {
            throw new DomainException('object_npc_unavailable');
        }
        $npcs = NpcDao::current($db);
        if ($payload['action'] === 'list') return [self::LISTED, $npcs->objectNpcs($playthrough, self::MAX_PER_PLAYTHROUGH)];

        if (array_key_exists('private', $payload) && !is_bool($payload['private'])) {
            throw new DomainException('object_npc_invalid');
        }
        $isPrivate = (bool) ($payload['private'] ?? false);
        if (array_key_exists('voice_id', $payload)) {
            $voice = self::resolveVoice($payload['voice_id'], $voicesDir);
            if ($voice === null) throw new DomainException('object_npc_invalid');
        } else {
            $voice = self::voice($voicesDir);
        }

        $baseName = is_string($payload['base_name'] ?? null) && trim($payload['base_name']) !== ''
            ? trim($payload['base_name']) : null;
        $registration = new NpcRegistration(NpcActorDao::current($db), NpcRuntimeActorDao::current($db), $npcs);
        $result = $registration->registerObject($playthrough, $payload['actor'], $payload['binding'], trim((string) ($payload['bio'] ?? '')),
            $voice, ProfileDao::current($db)->defaultNpcId(), $isPrivate, $baseName);
        if (!$result->isAccepted()) {
            throw new DomainException(match ($result->reason) {
                'talking_object' => 'object_npc_talking_object',
                'exists' => 'object_npc_exists',
                'registry_full' => 'object_npc_limit',
                'runtime_reference' => 'object_npc_runtime_reference',
                default => 'object_npc_invalid',
            });
        }
        $settings = $npcs->objectSettings($result->characterId) ?? [
            NpcDao::PRIVATE_OBJECT => $isPrivate,
            NpcDao::TALK_WHILE_CARRIED => true,
        ];
        \Logger::info('[object_npc] registered npc_id='.$result->characterId.' private='.($settings[NpcDao::PRIVATE_OBJECT] ? '1' : '0').' voice='.$voice);

        $detail = [
            'character_id' => $result->characterId,
            'name' => trim((string) $payload['actor']['display_name']),
            'binding' => $payload['binding'],
        ];
        if ($settings[NpcDao::PRIVATE_OBJECT]) {
            $detail[NpcDao::PRIVATE_OBJECT] = true;
        }
        if (!$settings[NpcDao::TALK_WHILE_CARRIED]) {
            $detail[NpcDao::TALK_WHILE_CARRIED] = false;
        }

        return [self::REGISTERED, [$detail]];
    }

    /** @return list<string> */
    private static function playableLocalVoices(?string $voicesDir = null): array
    {
        $voices = [];
        foreach (VoiceSampleStore::listSamples($voicesDir ?? dirname(__DIR__, 2).'/data/voices') as $sample) {
            $voice = (string) ($sample['voice_id'] ?? '');
            if ($voice !== '' && !empty($sample['playable']) && !preg_match('/nodialogue|donotrecord/i', $voice)) $voices[] = $voice;
        }

        return $voices;
    }

    // One random game voice, chosen once at registration: a local voice sample when the server has any, else a vanilla voice type.
    private static function voice(?string $voicesDir = null): string
    {
        $voices = self::playableLocalVoices($voicesDir);

        return $voices === [] ? self::GAME_VOICES[random_int(0, count(self::GAME_VOICES) - 1)] : $voices[random_int(0, count($voices) - 1)];
    }
}
