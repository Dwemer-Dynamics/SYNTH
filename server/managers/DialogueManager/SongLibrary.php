<?php

// Read a server-curated repertoire only for the exact placed performer in the claimed turn.
declare(strict_types=1);

namespace Synth\Managers\DialogueManager;

use Synth\Core\PlacedCharacter;
use Synth\Core\TurnOutput;
use Synth\Core\TurnRejected;
use Synth\Core\TurnRequest;
use Synth\Drivers\Tts\WaveSilence;

final class SongLibrary {
    private const MAX_PCM = 24000 * 2 * 180;

    // Operators opt a performer in by installing recordings outside the web root.
    public function __construct(private readonly object $db, private readonly string $root = '/var/lib/synth/songs') {}

    // Reserve only the explicit typed command. Never infer consent from generated speech.
    public static function requested(array $event): bool {
        return preg_match('~^/song(?:\s|$)~D', trim($event['payload']['text'] ?? '')) === 1;
    }

    // Both actors must be present once in the same snapshot. A conflicting runtime binding is unsafe.
    private static function state(array $states, array $identity): array {
        $match = null;
        foreach ($states as $state) {
            $actor = $state['actor'] ?? [];
            if (strcasecmp($actor['form_id'] ?? '', $identity['form_id']) !== 0) continue;
            if ($match !== null || ($actor['playthrough_id'] ?? null) !== $identity['playthrough_id']
                || strcasecmp($actor['origin_plugin'] ?? '', $identity['origin_plugin']) !== 0
                || isset($actor['runtime_actor_id']) || isset($identity['runtime_actor_id'])) {
                throw new TurnRejected('song_actor_unavailable');
            }
            $match = $state;
        }
        // Only an observed conversation hold explains a restrained performer.
        $held = ($match['life_state'] ?? null) === 'restrained' && ($match['conversation_held'] ?? null) === true
            && strcasecmp($identity['form_id'], '0x00000014') !== 0;
        if (($match['alive'] ?? null) !== true || ($match['disabled'] ?? null) !== false
            || (!$held && ($match['life_state'] ?? null) !== 'alive') || ($match['in_combat'] ?? null) !== false) {
            throw new TurnRejected('song_actor_unavailable');
        }
        return $match;
    }

    // Derive every directory from registered identities. Only the final recording name comes from input.
    public function select(TurnRequest $request, PlacedCharacter $character): array {
        $payload = $request->event['payload'];
        if (!preg_match('~^/song ([a-z0-9][a-z0-9_-]{0,47})$~D', $request->text(), $parts)
            || isset($payload['audience_intent']) || ($payload['control']['mode'] ?? 'STANDARD') !== 'STANDARD') {
            throw new TurnRejected('song_request_invalid');
        }
        $player = $request->context['player'];
        $speaker = $character->identity;
        $save = $speaker['playthrough_id'];
        $profile = (string) ($character->profile['id'] ?? '');
        if ($speaker !== $request->context['target'] || $player['playthrough_id'] !== $save
            || strcasecmp($player['form_id'], '0x00000014') !== 0 || strcasecmp($speaker['form_id'], $player['form_id']) === 0
            || !\synth_protocol_valid_id($save) || !preg_match('/^[1-9][0-9]*$/D', $profile) || $character->identityId < 1) {
            throw new TurnRejected('song_actor_unavailable');
        }
        $states = $request->context['payload']['actor_states'] ?? [];
        self::state($states, $player);
        $actor = self::state($states, $speaker);
        if (($actor['posture'] ?? null) !== 'normal' || ($actor['hostile_to_player'] ?? null) !== false
            || ($actor['weapon_drawn'] ?? null) !== false) {
            throw new TurnRejected('song_actor_unavailable');
        }

        $name = $parts[1];
        $path = $this->root.'/'.$save.'/'.$profile.'/'.$character->identityId.'/'.$name.'.wav';
        // A curated entry always wins, including a broken link or invalid recording.
        $generated = !file_exists($path) && !is_link($path);
        if ($generated) {
            $path = dirname($path).'/generated/'.$name.'.wav';
        }
        return [$name, self::read($path, $generated)];
    }

    // Apply the identical media policy to operator previews and game requests.
    public static function read(string $path, bool $requireGeneratedDuration = false): string {
        // Reject symlinks and special files. Read at most one byte beyond a canonical three-minute clip.
        if (realpath($path) !== $path || !is_file($path)) throw new TurnRejected('song_unavailable');
        $wav = @file_get_contents($path, false, null, 0, 45 + self::MAX_PCM);
        $size = is_string($wav) ? strlen($wav) - 44 : 0;
        if ($size < ($requireGeneratedDuration ? 48000 * 3 : 2) || $size > self::MAX_PCM || $size % 2 !== 0
            || substr($wav, 0, 44) !== 'RIFF'.pack('V', 36 + $size).'WAVEfmt '
                .pack('VvvVVvv', 16, 1, 1, 24000, 48000, 2, 16).'data'.pack('V', $size)
            || WaveSilence::isSilent($wav)) {
            throw new TurnRejected('song_media_invalid');
        }
        return $wav;
    }

    // Publish immutable media through the normal speech transport. The line owns delivery, even for a cache hit.
    public function speech(string $wav, string $lineId, TurnOutput $output): array {
        $root = dirname(__DIR__, 2);
        require_once $root.'/drivers/tts/Native/media_store.php';
        $output->assertActive();
        $media = \synth_media_publish_bytes($root, $wav, 'audio/wav');
        $output->assertActive();
        \synth_media_register($this->db, $media);
        unset($media['path']);
        return ['schema' => 'synth.speech.v1', 'utterance_id' => $lineId, 'status' => 'ready',
            'cache_key' => substr($media['sha256'], 0, 32), 'deadline_ms' => 30000,
            'media' => ['schema' => 'synth.media.v1'] + $media];
    }
}
