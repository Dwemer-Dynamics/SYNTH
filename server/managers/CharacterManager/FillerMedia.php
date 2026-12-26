<?php

declare(strict_types=1);

namespace Synth\Managers\CharacterManager;

use Synth\Bootstrap;
use Synth\Core\AdmittedTurn;
use Synth\Core\CharacterKey;
use Synth\Core\Entities\System\TtsFiller;
use Synth\Core\PlacedCharacter;
use Synth\Core\TurnRequest;
use Synth\Drivers\Tts\ProfileSpeechDriver;
use Synth\Lib\RequestBody;

// One local, consumable admission per exact wire request. No bytes in the public media store.
final class FillerMedia
{
    private function __construct(private ?string $path) {}

    // The lookup key itself is never stored. Separate hosts or isolated temp directories simply miss.
    private static function path(string $key): string
    {
        $euidSuffix = function_exists('posix_geteuid') ? '-' . posix_geteuid() : '';
        $dir = sys_get_temp_dir().'/synth-filler-'.hash('sha256', __DIR__).$euidSuffix;
        if (!is_dir($dir)) {
            error_clear_last();
            if (!@mkdir($dir, 0700) && !is_dir($dir)) {
                $ioError = error_get_last()['message'] ?? 'mkdir failed';
                throw new \RuntimeException('Filler directory creation failed: ' . $ioError);
            }
        }
        if (is_link($dir) || !is_dir($dir) || (function_exists('posix_geteuid') && fileowner($dir) !== posix_geteuid())
            || (PHP_OS_FAMILY !== 'Windows' && (fileperms($dir) & 0777) !== 0700)) {
            throw new \RuntimeException('Filler directory failed ownership or permission check (0700 required)');
        }
        return $dir.'/'.hash('sha256', $key);
    }

    /**
     * Publishes a filler ticket for an ordinary unmarked input_text / input_audio turn on the v2 pipeline,
     * mirroring DialogueManager::converse() so cached fillers cover pre-first-line latency in normal gameplay.
     */
    public static function offerForTurn(
        object $db,
        ?\SYNTHClaimedRequest $owner,
        array $npcRow,
        array $profileRow,
        array $connectorRow
    ): ?self {
        if ($owner === null) {
            return null;
        }
        try {
            require_once dirname(__DIR__, 2) . '/core/entities/dialogue.php';
            $event = $owner->event;
            if (($event['protocol_version'] ?? 0) !== 2
                || !in_array($event['type'] ?? '', ['input_text', 'input_audio'], true)
                || !in_array('dialogue.filler.v1', $event['capabilities'] ?? [], true)) {
                return null;
            }
            $context = \synth_protocol_original_context($db, $event);
            $target = is_array($context['target'] ?? null) ? $context['target'] : null;
            if (!is_array($context) || $target === null) {
                return null;
            }
            $key = CharacterKey::of($target);
            $npcId = (int) ($npcRow['id'] ?? 0);
            $actorIdentityId = (int) ($npcRow['actor_identity_id'] ?? 0);
            $profileId = (int) ($profileRow['id'] ?? 0);
            if ($key === null || $npcId <= 0 || $actorIdentityId <= 0 || $profileId <= 0) {
                return null;
            }
            // Only offer fillers when the resolved speaker matches the addressed target identity.
            if (function_exists('synth_protocol_actor_identity_id')
                && \synth_protocol_actor_identity_id($db, $target) !== $actorIdentityId) {
                return null;
            }
            $npcForm = trim((string) ($npcRow['form_id'] ?? ''));
            $npcPlugin = trim((string) ($npcRow['origin_plugin'] ?? ''));
            if ($npcForm !== '' && strcasecmp($npcForm, (string) ($target['form_id'] ?? '')) !== 0) {
                return null;
            }
            if ($npcPlugin !== '' && strcasecmp($npcPlugin, (string) ($target['origin_plugin'] ?? '')) !== 0) {
                return null;
            }
            $speech = ProfileSpeechDriver::profileSettings($npcRow, $profileRow, [
                'LANG_LLM_XTTS' => Bootstrap::config('LANG_LLM_XTTS') ?? false,
                'TTS_FFMPEG_FILTERS' => Bootstrap::config('TTS_FFMPEG_FILTERS') ?? [],
            ]);
            if ($speech === null) {
                return null;
            }
            $character = new PlacedCharacter($key, $target, $actorIdentityId, $npcRow, $profileRow, $connectorRow);
            $turn = new AdmittedTurn(new TurnRequest($event, $context), $character, $speech);
            return self::offer($owner, $turn);
        } catch (\Throwable $failure) {
            \Synth\Lib\Logger::log(\Synth\Lib\Logger::WARN, 'FillerMedia', 'Skipping filler offer: ' . $failure::class);
            return null;
        }
    }

    // Publish only a complete ticket. An interrupted write must not block later offers.
    public static function offer(\SYNTHClaimedRequest $owner, AdmittedTurn $turn): ?self
    {
        try {
            $event = $owner->event;
            if (($event['protocol_version'] ?? 0) !== 2
                || !in_array('dialogue.filler.v1', $event['capabilities'], true)) return null;
            $expires = hrtime(true) + 3000000000;
            $ticket = FillerVoices::snapshot($owner, $turn);
            if (!$ticket) return null;
            $wire = RequestBody::read();
            if (!$wire || json_decode($wire, true, 64, JSON_THROW_ON_ERROR) !== $event) return null;
            $data = json_encode(compact('expires', 'ticket'), JSON_THROW_ON_ERROR);
            if (strlen($data) > 4096) return null;
            $path = self::path(hash('sha256', $wire));
            if (self::publishTicket($path, $data)) {
                return new self($path);
            }
        } catch (\Throwable $failure) {
            $detail = trim($failure->getMessage());
            \Synth\Lib\Logger::log(
                \Synth\Lib\Logger::WARN,
                'FillerMedia',
                'Filler offer failed: ' . $failure::class . ($detail !== '' ? ': ' . $detail : '')
            );
        }
        return null;
    }

    private static function publishTicket(string $path, string $data): bool
    {
        error_clear_last();
        $file = @fopen($path, 'xb');
        if (!$file) {
            $ioError = error_get_last()['message'] ?? 'unable to create ticket file';
            \Synth\Lib\Logger::log(\Synth\Lib\Logger::WARN, 'FillerMedia', 'Filler offer fopen failed: ' . $ioError);
            return false;
        }
        $published = false;
        try {
            $published = self::writeLockedTicket($file, $data);
            return $published;
        } finally {
            if (!$published) {
                @unlink($path);
            }
            fclose($file);
        }
    }

    /** @param resource $file */
    private static function writeLockedTicket($file, string $data): bool
    {
        error_clear_last();
        if (!@flock($file, LOCK_EX | LOCK_NB)) {
            $ioError = error_get_last()['message'] ?? 'could not acquire exclusive lock';
            \Synth\Lib\Logger::log(\Synth\Lib\Logger::WARN, 'FillerMedia', 'Filler offer flock failed: ' . $ioError);
            return false;
        }
        error_clear_last();
        $written = @fwrite($file, $data);
        if ($written !== strlen($data)) {
            $ioError = error_get_last()['message'] ?? ('short write (' . ($written === false ? 'false' : $written) . '/' . strlen($data) . ' bytes)');
            \Synth\Lib\Logger::log(\Synth\Lib\Logger::WARN, 'FillerMedia', 'Filler offer fwrite failed: ' . $ioError);
            return false;
        }
        error_clear_last();
        if (!@fflush($file)) {
            $ioError = error_get_last()['message'] ?? 'flush returned false';
            \Synth\Lib\Logger::log(\Synth\Lib\Logger::WARN, 'FillerMedia', 'Filler offer fflush failed: ' . $ioError);
            return false;
        }
        return true;
    }

    // A repeated close must never revoke another offer for the same wire request.
    public function close(): void
    {
        if ($this->path === null) return;
        try { @unlink($this->path); $this->path = null; } catch (\Throwable) {}
    }

    // Consume before any lookup. Lost responses, contention, cold lines and retries all mean silence.
    public static function take(string $key): ?string
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $key)) return null;
        $path = self::path($key);
        $file = @fopen($path, 'r+b');
        if (!$file) return null;
        try {
            if (!flock($file, LOCK_EX | LOCK_NB)) return null;
            $data = fread($file, 4097);
            if (!$data || strlen($data) > 4096 || !ftruncate($file, 0)) return null;
            // Keep the consumed inode open so closing and reoffering the same key cannot revive it.
            return self::resolve($key, $data, $file);
        } finally {
            fclose($file);
        }
    }

    // The nonblocking claim stays locked through cache lookup. Cancellation can still unlink it.
    private static function resolve(string $key, string $data, $file): ?string
    {
        $offer = json_decode($data, true, 8, JSON_THROW_ON_ERROR);
        $deadline = $offer['expires'];
        $waiting = static function () use ($file, $deadline): bool {
            $now = hrtime(true);
            return $now < $deadline && $deadline <= $now + 3000000000 && (fstat($file)['nlink'] ?? 0) === 1 && !connection_aborted();
        };
        if (!$waiting()) return null;
        $lines = array_values(array_filter(TtsFiller::library()['lines'], static fn($row) => $row['enabled']));
        if (!$lines) return null;
        $row = $lines[array_rand($lines)];
        $wav = FillerVoices::readTicket($offer['ticket'], (int) $row['id'], (int) $row['revision'],
            $deadline, [], $waiting);
        if ($wav === null || strlen($wav) > 32044 || strlen($wav) <= 44 || unpack('V', $wav, 24)[1] !== 16000) return null;
        $hashes = hash('sha256', $row['line'], true).hash('sha256', $wav, true);
        $packet = 'SF01'.hash('sha256', $key.$hashes, true).$hashes.$wav;
        return $waiting() ? $packet : null;
    }
}
