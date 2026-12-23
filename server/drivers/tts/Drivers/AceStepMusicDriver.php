<?php

// Generate one operator-requested recording using the local ACE-Step music service.
declare(strict_types=1);

namespace Synth\Drivers\Tts\Drivers;

use Closure;
use RuntimeException;

final class AceStepMusicDriver {
    // The transport seam allows offline playback of recorded service responses.
    public function __construct(private readonly ?Closure $transport = null) {}

    // Submit exactly once. Only poll the returned job and never follow a provider-selected origin.
    public function generate(string $style, string $lyrics, int $seconds, ?Closure $beforeSubmit = null): string {
        if (!is_executable('/usr/bin/ffmpeg')) {
            throw new RuntimeException('FFmpeg is required before submission');
        }
        $request = $this->transport ?? $this->request(...);
        $payload = ['prompt' => $style, 'lyrics' => $lyrics, 'audio_duration' => $seconds,
            'batch_size' => 1, 'audio_format' => 'mp3', 'use_format' => false];
        // Check consent after preparation, immediately before handing off to the transport.
        if ($this->transport !== null) {
            $beforeSubmit?->__invoke();
            $response = $request('/release_task', $payload);
        } else {
            $response = $this->request('/release_task', $payload, $beforeSubmit);
        }
        $job = json_decode($response, true, 16, JSON_THROW_ON_ERROR);
        $id = $job['data']['task_id'] ?? null;
        if (!is_string($id) || $id === '' || strlen($id) > 256) {
            throw new RuntimeException('Music request refused');
        }
        $deadline = hrtime(true) + 300_000_000_000;
        while (hrtime(true) < $deadline) {
            sleep(2);
            $body = $request('/query_result', ['task_id_list' => [$id]]);
            $rows = json_decode($body, true, 16, JSON_THROW_ON_ERROR)['data'] ?? null;
            if (!is_array($rows) || count($rows) !== 1 || ($rows[0]['task_id'] ?? null) !== $id) {
                throw new RuntimeException('Unexpected music task');
            }
            $state = $rows[0];
            if (($state['status'] ?? null) === 0) {
                continue;
            }
            if (($state['status'] ?? null) !== 1) {
                throw new RuntimeException('Generation failed');
            }
            $result = json_decode($state['result'], true, 16, JSON_THROW_ON_ERROR);
            $file = $result[0]['file'] ?? '';
            if (!is_string($file) || !preg_match('~^/v1/audio\?path=[a-zA-Z0-9%._/+:-]{1,2048}$~D', $file)) {
                throw new RuntimeException('Unexpected audio reference');
            }
            return self::decode($request($file, null));
        }
        throw new RuntimeException('Music task timed out');
    }

    // Bypass environment proxies. Bound both JSON and audio before buffering them.
    private function request(string $path, ?array $payload, ?Closure $beforeSubmit = null): string {
        $handle = curl_init('http://127.0.0.1:8026'.$path);
        $body = '';
        $limit = $payload === null ? 10_000_000 : 262144;
        curl_setopt_array($handle, [
            CURLOPT_PROXY => '', CURLOPT_FOLLOWLOCATION => false, CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 20, CURLOPT_FAILONERROR => true,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body, $limit): int {
                if (strlen($body) + strlen($chunk) > $limit) {
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        if ($payload !== null) {
            curl_setopt_array($handle, [CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                CURLOPT_POSTFIELDS => json_encode($payload, JSON_THROW_ON_ERROR)]);
        }
        $beforeSubmit?->__invoke();
        if (!curl_exec($handle) || curl_getinfo($handle, CURLINFO_RESPONSE_CODE) !== 200) {
            throw new RuntimeException('Local music service unavailable');
        }
        return $body;
    }

    // Force MP3 input and raw mono PCM output. One extra second exposes overlong results to validation.
    private static function decode(string $mp3): string {
        $input = tmpfile();
        $output = tmpfile();
        if (!$input || !$output || fwrite($input, $mp3) !== strlen($mp3) || !rewind($input)) {
            throw new RuntimeException('Cannot stage music');
        }
        // Reopen the staged descriptor as a seekable file so the decoder can trim MP3 padding.
        $process = proc_open(['/usr/bin/ffmpeg', '-nostdin', '-v', 'error', '-xerror', '-f', 'mp3',
            '-protocol_whitelist', 'file', '-i', '/proc/self/fd/0', '-vn', '-t', '181', '-ac', '1', '-ar', '24000',
            '-f', 's16le', 'pipe:1'], [$input, $output, ['file', '/dev/null', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Cannot start FFmpeg');
        }
        try {
            $deadline = hrtime(true) + 30_000_000_000;
            while (($state = proc_get_status($process))['running']) {
                if (hrtime(true) >= $deadline) {
                    proc_terminate($process, 9);
                    throw new RuntimeException('Music conversion timed out');
                }
                usleep(50000);
            }
            if ($state['exitcode'] !== 0 || !rewind($output)) {
                throw new RuntimeException('Invalid MP3');
            }
            $pcm = stream_get_contents($output);
            $size = strlen($pcm);
            if ($size < 3 * 24000 * 2) {
                throw new RuntimeException('Generated recording shorter than three seconds');
            }
            return 'RIFF'.pack('V', 36 + $size).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, 24000, 48000, 2, 16)
                .'data'.pack('V', $size).$pcm;
        } finally {
            proc_close($process);
        }
    }
}
