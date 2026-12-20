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
    public function select(TurnRequest $request, PlacedCharacter $character, ?TurnOutput $output = null): array {
        $payload = $request->event['payload'];
        if (isset($payload['audience_intent']) || ($payload['control']['mode'] ?? 'STANDARD') !== 'STANDARD') {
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

        $folder = $this->root.'/'.$save.'/'.$profile.'/'.$character->identityId;
        if (preg_match('~^/song list ([1-9][0-9]{0,4})$~D', $request->text(), $page)) {
            return [self::repertoire($folder, (int) $page[1]), null];
        }
        if (str_starts_with($request->text(), '/song request ')) {
            $spec = self::parseRequest($request->text());
            $id = $request->event['request_id'] ?? null;
            if (!\synth_protocol_valid_id($id)) {
                throw new TurnRejected('song_request_invalid');
            }
            return [self::enqueue($folder, $spec, $id, $output), null];
        }
        if (!preg_match('~^/song ([a-z0-9][a-z0-9_-]{0,47})$~D', $request->text(), $parts)) {
            throw new TurnRejected('song_request_invalid');
        }
        $name = $parts[1];
        $path = $folder.'/'.$name.'.wav';
        // A curated entry always wins, including a broken link or invalid recording.
        $generated = !file_exists($path) && !is_link($path);
        if ($generated) {
            $path = dirname($path).'/generated/'.$name.'.wav';
        }
        return [$name, self::read($path, $generated)];
    }

    // Keep the same bounded grammar when the operator reopens untrusted game input.
    public static function parseRequest(string $text): array {
        if (!preg_match('~^/song request ([a-z0-9][a-z0-9_-]{0,47}) ([1-9][0-9]{1,2}) ([^|]+)\|(.+)$~Du', $text, $m)
            || (int) $m[2] > 180 || strlen($m[3]) > 512 || strlen($m[4]) > 6000
            || trim($m[3]) === '' || trim($m[4]) === '' || preg_match('/\p{C}/u', $text)) {
            throw new TurnRejected('song_request_invalid');
        }
        return ['name' => $m[1], 'seconds' => (int) $m[2], 'style' => trim($m[3]), 'lyrics' => trim($m[4])];
    }

    // Only a pre-provisioned slot is writable by the server. Never replace a pending request.
    private static function enqueue(string $folder, array $spec, string $id, ?TurnOutput $output): string {
        $slot = $folder.'/request.txt';
        if (realpath($slot) !== $slot || !is_file($slot)) {
            throw new TurnRejected('song_unavailable');
        }
        $lock = @fopen($folder, 'r');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            throw new TurnRejected('song_unavailable');
        }
        try {
            clearstatcache(true);
            $name = $spec['name'];
            foreach (["$folder/$name.wav", "$folder/generated/$name.wav", "$folder/generated/$name.draft.wav"] as $path) {
                if (file_exists($path) || is_link($path)) {
                    throw new TurnRejected('song_unavailable');
                }
            }
            $body = $id."\n/song request $name ".$spec['seconds'].' '.$spec['style'].'|'.$spec['lyrics'];
            if (filesize($slot) !== 0) {
                throw new TurnRejected('song_unavailable');
            }
            $output?->assertActive();
            $file = @fopen($slot, 'r+');
            if (!$file || fwrite($file, $body) !== strlen($body) || !fsync($file)) {
                throw new TurnRejected('song_unavailable');
            }
            fclose($file);
            return "[Song request saved for operator review: $name. Generation requires approval.]";
        } finally {
            fclose($lock);
        }
    }

    // Page names only. Playback still checks the current file and actor on a fresh turn.
    private static function repertoire(string $folder, int $page): string {
        $names = [];
        foreach ([$folder, $folder.'/generated'] as $dir) {
            if (realpath($dir) !== $dir || !is_dir($dir) || !is_readable($dir)) {
                continue;
            }
            foreach (new \DirectoryIterator($dir) as $entry) {
                if (preg_match('/^([a-z0-9][a-z0-9_-]{0,47})\.wav$/D', $entry->getFilename(), $m)
                    && !isset($names[$m[1]])) {
                    $names[$m[1]] = !$entry->isLink() && $entry->isFile();
                }
            }
        }
        $tracks = array_keys(array_filter($names));
        sort($tracks, SORT_STRING);
        $items = array_slice($tracks, ($page - 1) * 4, 4);
        return $items ? "[Songs $page/".ceil(count($tracks) / 4).': '.implode(', ', $items).']' : '[No songs on this page.]';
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
