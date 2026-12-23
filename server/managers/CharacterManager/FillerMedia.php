<?php

declare(strict_types=1);

namespace Synth\Managers\CharacterManager;

use Synth\Core\AdmittedTurn;
use Synth\Core\Entities\System\TtsFiller;
use Synth\Lib\RequestBody;

// One local, consumable admission per exact wire request. No bytes in the public media store.
final class FillerMedia
{
    private function __construct(private ?string $path) {}

    // The lookup key itself is never stored. Separate hosts or isolated temp directories simply miss.
    private static function path(string $key): string
    {
        $dir = sys_get_temp_dir().'/synth-filler-'.hash('sha256', __DIR__);
        if (!is_dir($dir)) @mkdir($dir, 0700);
        if (is_link($dir) || !is_dir($dir) || fileowner($dir) !== posix_geteuid()
            || (fileperms($dir) & 0777) !== 0700) throw new \RuntimeException();
        return $dir.'/'.hash('sha256', $key);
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
            $file = @fopen($path, 'xb');
            if (!$file) return null;
            $published = false;
            try {
                if (flock($file, LOCK_EX | LOCK_NB) && fwrite($file, $data) === strlen($data) && fflush($file)) {
                    $published = true;
                    return new self($path);
                }
            } finally {
                if (!$published) @unlink($path);
                fclose($file);
            }
        } catch (\Throwable) {}
        return null;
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
