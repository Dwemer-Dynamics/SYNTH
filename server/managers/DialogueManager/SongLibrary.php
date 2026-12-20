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
    public const AMBIENT_SUFFIX = 'ambient-song';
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
        $folder = $this->performer($player, $speaker, $request->context['target'],
            $request->context['payload']['actor_states'] ?? [], (string) ($character->profile['id'] ?? ''), $character->identityId);
        if (preg_match('~^/song list ([1-9][0-9]{0,4})$~D', $request->text(), $page)) {
            return [self::repertoire($folder, (int) $page[1]), null];
        }
        if (preg_match('~^/song (request|compose) ~', $request->text())) {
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
        return $this->recording($folder, $parts[1]);
    }

    // Apply the same physical and identity checks to typed requests and scheduled reprises.
    private function performer(array $player, array $speaker, array $target, array $states, string $profile, int $id): string {
        $save = $speaker['playthrough_id'];
        if ($speaker !== $target || $player['playthrough_id'] !== $save
            || strcasecmp($player['form_id'], '0x00000014') !== 0 || strcasecmp($speaker['form_id'], $player['form_id']) === 0
            || !\synth_protocol_valid_id($save) || !preg_match('/^[1-9][0-9]*$/D', $profile) || $id < 1) {
            throw new TurnRejected('song_actor_unavailable');
        }
        self::state($states, $player);
        $actor = self::state($states, $speaker);
        if (($actor['posture'] ?? null) !== 'normal' || ($actor['hostile_to_player'] ?? null) !== false
            || ($actor['weapon_drawn'] ?? null) !== false) {
            throw new TurnRejected('song_actor_unavailable');
        }

        return $this->root.'/'.$save.'/'.$profile.'/'.$id;
    }

    // Only published tracks are playable. Drafts and pending requests are never candidates.
    private function recording(string $folder, string $name): array {
        $path = $folder.'/'.$name.'.wav';
        // A curated entry always wins, including a broken link or invalid recording.
        $generated = !file_exists($path) && !is_link($path);
        if ($generated) {
            $path = dirname($path).'/generated/'.$name.'.wav';
        }
        return [$name, self::read($path, $generated)];
    }

    // Work only from the supplied words. The same score must be reproducible at consent and enqueue.
    private static function compose(string $refrain, int $seconds): string {
        $line = rtrim($refrain, " .!?");
        $hook = preg_match('/[.!?…]$/u', $refrain) ? $refrain : $refrain.'.';
        $phrases = preg_split('/\s*[,;:—]\s*/u', $line, -1, PREG_SPLIT_NO_EMPTY);
        if (count($phrases) >= 2) {
            // Interlock scenes in a round. A longer performance returns through the scenes in reverse.
            $round = [];
            foreach ($phrases as $index => $phrase) {
                $next = $phrases[($index + 1) % count($phrases)];
                $round[] = $phrase.' — '.$next.'.';
            }
            $answer = $seconds >= 45 ? implode('… ', array_reverse($phrases)).'. ' : '';
            return implode(' ', $round).' '.$hook.' '.$answer.$hook;
        }

        // A request becomes a question, a memory and a promise. Inflect the actual verb and object.
        $past = [
            'bring' => 'brought', 'build' => 'built', 'carry' => 'carried', 'cross' => 'crossed',
            'find' => 'found', 'follow' => 'followed', 'hold' => 'held', 'keep' => 'kept',
            'leave' => 'left', 'light' => 'lit', 'raise' => 'raised', 'ride' => 'rode',
            'save' => 'saved', 'sing' => 'sang', 'take' => 'took', 'walk' => 'walked',
        ];
        [$verb, $object] = array_pad(explode(' ', $line, 2), 2, '');
        $verb = strtolower($verb);
        if (isset($past[$verb]) && trim($object) !== '' && !str_ends_with($refrain, '?')
            && !preg_match('/\b(me|my|mine|you|your|us|our|and|or)\b/i', $object)) {
            $memory = $past[$verb].' '.$object;
            $promise = $verb.' '.$object;
            $reply = $seconds >= 25 ? "I $memory alone. $hook Who will $promise? " : "$hook ";
            return "Who $memory? ".$reply."Together we’ll $promise. $hook";
        }

        // Carry a first-person memory forward, retaining the narrator and the object of the action.
        if (preg_match('/^(I|We) ([a-z]+) (.+)$/i', $line, $story)) {
            [, $voice, $action, $object] = $story;
            $base = array_search(strtolower($action), $past, true);
            if ($base !== false && !preg_match('/\b(and|or|yesterday|ago|last)\b/i', $object)) {
                $subject = strcasecmp($voice, 'I') === 0 ? 'I' : 'we';
                $answer = $seconds >= 25 ? "Will $subject $base $object again? " : '';
                return "$hook ".$answer.ucfirst($subject)." will $base $object again. $hook";
            }
        }

        // For an image with a setting, move the setting to the downbeat on the return.
        if (preg_match('/^(.+?) (under|above|by|beneath|over|beyond|beside|across|along|through|at|in) (.+)$/iu', $line, $parts)) {
            [, $image, $relation, $place] = $parts;
            $answer = $seconds >= 30 ? "{$place}… {$image}… " : '';
            return "{$image}… $hook $answer$relation $place — $image. $hook";
        }

        // Build an echo from the language of the request, without guessing its grammar.
        $words = preg_split('/\s+/u', $line, -1, PREG_SPLIT_NO_EMPTY);
        if (count($words) < 2) {
            if (preg_match('/^[a-z]{2,10}$/i', $line)) {
                return $hook.' '.implode(' — ', str_split(strtoupper($line))).". $hook";
            }
            return "$hook $hook";
        }
        $pivot = (int) ceil(count($words) / 2);
        $call = implode(' ', array_slice($words, 0, $pivot));
        $response = implode(' ', array_slice($words, $pivot));
        $bridge = $seconds >= 30 ? "{$response}… {$call}… " : '';
        return "{$call}… $hook $bridge{$response}… $hook";
    }

    // Keep the same bounded grammar when the operator reopens untrusted game input.
    public static function parseRequest(string $text): array {
        // Expand before saving so historical requests retain their exact words.
        if (preg_match('~^/song compose ([a-z0-9][a-z0-9_-]{0,47}) ([1-9][0-9]{1,2}) ([^|\[\]]{1,120})$~Du', $text, $parts)) {
            $refrain = trim($parts[3]);
            if (!preg_match('/[\p{L}\p{N}]/u', $refrain) || preg_match('/\p{C}/u', $text)) {
                throw new TurnRejected('song_request_invalid');
            }
            $text = "/song request $parts[1] $parts[2] acoustic folk, soft guitar and solo vocals|"
                .self::compose($refrain, (int) $parts[2]);
        }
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
        return $this->publish($wav, $lineId, $output->assertActive(...));
    }

    // Each lane supplies its own cancellation guard around the shared immutable media store.
    private function publish(string $wav, string $lineId, callable $active): array {
        $root = dirname(__DIR__, 2);
        require_once $root.'/drivers/tts/Native/media_store.php';
        $active();
        $media = \synth_media_publish_bytes($root, $wav, 'audio/wav');
        $active();
        \synth_media_register($this->db, $media);
        unset($media['path']);
        return ['schema' => 'synth.speech.v1', 'utterance_id' => $lineId, 'status' => 'ready',
            'cache_key' => substr($media['sha256'], 0, 32), 'deadline_ms' => 30000,
            'media' => ['schema' => 'synth.media.v1'] + $media];
    }

    // Only a successfully bound idle NPC exchange can replace its normal model turn.
    // The route writer rechecks the live claim, speaker and listener before sending the line.
    public function ambient(array $event): bool {
        if (($event['type'] ?? '') !== 'trigger' || ($event['payload']['kind'] ?? '') !== 'bored'
            || ($event['protocol_version'] ?? null) !== 2
            || !in_array('dialogue.ambient_npc', $event['capabilities'] ?? [], true)
            || !in_array('dialogue.audio', $event['capabilities'], true)
            || !($pair = \synth_ambient_npc_projection($event))) return false;

        $line = $event['request_id'].':'.self::AMBIENT_SUFFIX;
        if (!\synth_protocol_valid_id($line)) return false;
        $speaker = $pair['speaker'];
        $states = \Synth\Bootstrap::config('SYNTH_TURN_ACTOR_STATES');
        require_once dirname(__DIR__).'/CharacterManager/Native/synth_character_forms.php';
        $state = \synth_character_owned_state($states, $speaker);
        if ($state === null || \synth_character_speech_policy($state) !== '') return false;
        try {
            $folder = $this->performer(\Synth\Bootstrap::config('SYNTH_PLAYER_IDENTITY'), $speaker,
                \Synth\Bootstrap::config('SYNTH_INPUT_TARGET_IDENTITY'), $states,
                (string) $pair['profile_id'], $pair['actor_identity_id']);
        } catch (TurnRejected) {
            return false;
        }
        $choice = $folder.'/.ambient-song';
        if (realpath($choice) !== $choice || !is_file($choice)) return false;
        $lock = @fopen($folder, 'r');
        if (!$lock) return false;
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) return false;
            clearstatcache(true);
            if (realpath($choice) !== $choice || !is_file($choice)
                || !preg_match('/^([a-z0-9][a-z0-9_-]{0,47}) ([a-f0-9]{64})\n?$/D',
                    (string) @file_get_contents($choice, false, null, 0, 115), $match)) return false;
            try {
                [$name, $wav] = $this->recording($folder, $match[1]);
            } catch (TurnRejected) {
                return false;
            }
            if (!hash_equals($match[2], hash('sha256', $wav))) return false;
            \synth_protocol_assert_request_active();
            $owner = hash('sha256', $speaker['playthrough_id'].'/'.$pair['actor_identity_id']);
            if (!$this->reserve($owner)) return false;
            // After reservation, cancellation or failure is terminal. Never retry through the model.
            $speech = $this->publish($wav, $line, \synth_protocol_assert_request_active(...));
            \synth_protocol_assert_request_active();
            \synth_protocol_ensure_response_started();
            \synth_protocol_write_response_line('dialogue', ['speaker' => $speaker, 'text' => '[Song: '.$name.']',
                'speech' => $speech], self::AMBIENT_SUFFIX, ['speech_role' => 'npc']);
            return true;
        } finally {
            fclose($lock);
        }
    }

    // One pre-provisioned ledger for all profiles, sessions and playthroughs.
    // Claims survive UTC midnight for cooldown. Fail closed on damage or contention.
    private function reserve(string $owner): bool {
        $path = $this->root.'/.ambient-plays';
        if (realpath($path) !== $path || !is_file($path)) return false;
        $log = @fopen($path, 'r+b');
        if (!$log) return false;
        try {
            if (!flock($log, LOCK_EX | LOCK_NB) || fgets($log, 16) !== "plays-v1\n") return false;
            $now = time();
            $today = intdiv($now, 86400);
            $count = 0;
            while (($row = fgets($log, 80)) !== false) {
                if (!preg_match('/^([0-9]{10}) ([a-f0-9]{64})\n$/D', $row, $m)) return false;
                $when = (int) $m[1];
                if ($when > $now || ($owner === $m[2] && $now - $when < 300)) return false;
                if (intdiv($when, 86400) === $today && ++$count >= 5) return false;
            }
            $claim = "$now $owner\n";
            return feof($log) && fseek($log, 0, SEEK_END) === 0
                && fwrite($log, $claim) === strlen($claim) && fflush($log) && fsync($log);
        } finally {
            fclose($log);
        }
    }
}
