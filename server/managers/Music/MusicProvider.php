<?php

/**
 * Requests one sung arrangement and downloads the finished audio without forwarding credentials.
 * Supports ElevenLabs Music, Suno, MiniMax Music (via fal.ai), local ACE-Step, and optional
 * fail-closed ElevenLabs two-stem vocal separation + Voice Changer v2 singing remix.
 */
declare(strict_types=1);

namespace Synth\Managers\Music;

use Closure;
use CURLFile;
use CURLStringFile;
use RuntimeException;
use ZipArchive;

final class MusicProvider
{
    public const ELEVEN_BASE = 'https://api.elevenlabs.io/v1/';
    public const SUNO_BASE = 'https://apibox.erweima.ai/api/v1/generate';
    public const MINIMAX_ENDPOINT = 'https://fal.run/fal-ai/minimax-music/v2.6';
    public const MAX_BYTES = 24 * 1024 * 1024;
    public const DEFAULT_DEADLINE_SECONDS = 180.0;

    private readonly string $singingKey;
    private readonly string $endpoint;
    private readonly string $key;
    private readonly float $deadline;

    /** @var (Closure(string, ?array, array, array): string)|null */
    private static ?Closure $defaultTransport = null;
    /** @var (Closure(list<string>, float, string): int)|null */
    private static ?Closure $defaultFfmpeg = null;
    /** @var (Closure(string): string)|null */
    private static ?Closure $defaultDnsResolver = null;
    /** @var (Closure(int): void)|null */
    private static ?Closure $defaultSleeper = null;

    /** Test seams for offline verification. */
    public static function setTestSeams(
        ?Closure $transport = null,
        ?Closure $ffmpeg = null,
        ?Closure $dnsResolver = null,
        ?Closure $sleeper = null
    ): void {
        self::$defaultTransport = $transport;
        self::$defaultFfmpeg = $ffmpeg;
        self::$defaultDnsResolver = $dnsResolver;
        self::$defaultSleeper = $sleeper;
    }

    public static function resetTestSeams(): void
    {
        self::$defaultTransport = null;
        self::$defaultFfmpeg = null;
        self::$defaultDnsResolver = null;
        self::$defaultSleeper = null;
    }

    /** Resolve one key for the exact destination before spending credits on lyrics. */
    public function __construct(
        private readonly string $provider,
        private readonly string $localUrl,
        private readonly Closure $cancelled,
        private readonly string $voice = '',
        private readonly ?Closure $checkSettings = null,
        private readonly ?Closure $transport = null,
        private readonly ?Closure $ffmpeg = null,
        private readonly ?Closure $dnsResolver = null,
        private readonly ?Closure $sleeper = null,
        float $deadlineSeconds = self::DEFAULT_DEADLINE_SECONDS,
        private readonly string $sapi = PHP_SAPI
    ) {
        $this->deadline = microtime(true) + max(1.0, $deadlineSeconds);

        if ($voice !== '' && (!extension_loaded('zip') || preg_match('/^[a-zA-Z0-9_-]{1,128}$/D', $voice) !== 1)) {
            throw new RuntimeException('Singing conversion requires PHP zip and a valid voice ID.');
        }

        if ($voice !== '') {
            try {
                $this->singingKey = MusicKeyResolver::resolve('eleven');
            } catch (RuntimeException) {
                throw new RuntimeException('Configure an ElevenLabs key before converting vocals.');
            }
        } else {
            $this->singingKey = '';
        }

        if ($provider === 'ace'
            && preg_match('~^(?:http://(?:localhost|127\.0\.0\.1|\[::1\])|https://(?:[a-z0-9.-]+|\[::1\]))(?::([0-9]{1,5}))?$~iD', $localUrl, $m) !== 1) {
            throw new RuntimeException('Invalid ACE-Step origin.');
        }
        if ($provider === 'ace' && isset($m[1]) && $m[1] !== '' && ((int) $m[1] < 1 || (int) $m[1] > 65535)) {
            throw new RuntimeException('Invalid ACE-Step origin.');
        }

        $this->endpoint = match ($provider) {
            'eleven' => self::ELEVEN_BASE . 'music?output_format=mp3_44100_128',
            'minimax' => self::MINIMAX_ENDPOINT,
            'suno' => self::SUNO_BASE,
            'ace' => $localUrl . '/release_task',
            default => throw new RuntimeException('Unknown music provider.'),
        };

        // A local ACE-Step server needs no key, so none is looked up or sent.
        $this->key = $provider === 'ace' ? '' : MusicKeyResolver::resolve($provider);
    }

    /**
     * Metadata-only key status for connector reads. Never returns secrets or makes network calls.
     *
     * @param array<string, mixed> $row
     */
    public static function keyStatus(array $row): string
    {
        return MusicKeyResolver::keyStatus($row);
    }

    /**
     * Each connector produces a mixed vocal and accompaniment recording.
     *
     * @param array<string, mixed> $options
     */
    public function generate(string $lyrics, array $options): string
    {
        // Recheck settings once per submission, never on each progress callback.
        ($this->checkSettings)?->__invoke();

        if ($this->provider === 'eleven') {
            return $this->request($this->endpoint, [
                'model_id' => $options['model'],
                'composition_plan' => [
                    'chunks' => [[
                        'text' => "[Verse]\n" . $lyrics,
                        'duration_ms' => ((int) $options['duration']) * 1000,
                        'positive_styles' => [(string) $options['style'], 'solo vocals'],
                        'negative_styles' => ['electronic', 'instrumental only'],
                    ]],
                ],
            ], ['xi-api-key: ' . $this->key]);
        }

        if ($this->provider === 'minimax') {
            $result = $this->json($this->endpoint, [
                'prompt' => (string) $options['style'],
                'lyrics' => "[verse]\n" . $lyrics,
            ], ['Authorization: Key ' . $this->key]);

            return $this->download((string) ($result['audio']['url'] ?? ''));
        }

        $local = $this->provider === 'ace';
        $headers = $local ? [] : ['Authorization: Bearer ' . $this->key];
        $job = $local
            ? $this->json($this->endpoint, [
                'prompt' => (string) $options['style'],
                'lyrics' => "[verse]\n" . $lyrics,
                'audio_duration' => (int) $options['duration'],
                'batch_size' => 1,
                'audio_format' => 'mp3',
                'use_format' => false,
            ], $headers)
            : $this->json($this->endpoint, [
                'model' => (string) $options['model'],
                'customMode' => true,
                'instrumental' => false,
                'prompt' => $lyrics,
                'style' => (string) $options['style'],
                'title' => 'Wasteland ballad',
                'duration' => (int) $options['duration'],
            ], $headers);

        $id = $local ? ($job['data']['task_id'] ?? null) : ($job['data']['taskId'] ?? null);
        if (!is_string($id) || $id === '' || strlen($id) > 256) {
            throw new RuntimeException('Music request refused.');
        }

        // Never retry a paid submission; poll only the returned task ID within the shared 180s deadline.
        while (!$this->expired()) {
            $this->pause(2);
            if ($this->expired()) {
                break;
            }
            if ($local) {
                $poll = $this->json($this->localUrl . '/query_result', ['task_id_list' => [$id]], $headers);
                $state = $poll['data'][0] ?? [];
                if (($state['status'] ?? null) === 0) {
                    continue;
                }
                $result = json_decode((string) ($state['result'] ?? '[]'), true, 16, JSON_THROW_ON_ERROR);
                $file = $result[0]['file'] ?? '';
                if (($state['status'] ?? null) !== 1 || !is_string($file) || !str_starts_with($file, '/v1/audio?path=')) {
                    throw new RuntimeException('Local song unavailable.');
                }

                return $this->request($this->localUrl . $file, null, $headers);
            }

            $poll = $this->json($this->endpoint . '/record-info?taskId=' . rawurlencode($id), null, $headers);
            $state = $poll['data'] ?? [];
            if (in_array($state['status'] ?? '', ['PENDING', 'TEXT_SUCCESS', 'FIRST_SUCCESS'], true)) {
                continue;
            }
            if (($state['status'] ?? '') !== 'SUCCESS') {
                throw new RuntimeException('Song generation failed.');
            }
            $song = $state['response']['sunoData'][0] ?? [];

            return $this->download((string) ($song['audio_url'] ?? $song['audioUrl'] ?? ''));
        }

        throw new RuntimeException('Song expired.');
    }

    /**
     * CLI-only operator command to create a persistent ElevenLabs account voice from one local WAV sample.
     *
     * @return array<string, mixed>
     */
    public function cloneAuthorisedWav(string $name, string $path): array
    {
        if ($this->sapi !== 'cli' || $this->provider !== 'eleven' || !is_file($path) || !stream_is_local($path)
            || trim($name) === '' || mb_strlen($name) > 100) {
            throw new RuntimeException('Invalid voice sample.');
        }
        $wav = file_get_contents($path, false, null, 0, self::MAX_BYTES + 1);
        if (!is_string($wav) || $wav === '' || strlen($wav) > self::MAX_BYTES
            || !str_starts_with($wav, 'RIFF') || substr($wav, 8, 4) !== 'WAVE') {
            throw new RuntimeException('Expected a WAV file.');
        }
        $result = $this->json(self::ELEVEN_BASE . 'voices/add', [
            'name' => $name,
            'files' => new CURLStringFile($wav, 'voice.wav', 'audio/wav'),
        ], ['xi-api-key: ' . $this->key]);
        if (!is_string($result['voice_id'] ?? null) || preg_match('/^[a-zA-Z0-9_-]{1,128}$/D', $result['voice_id']) !== 1) {
            throw new RuntimeException('No voice ID returned.');
        }

        return $result;
    }

    /**
     * Replace only the isolated singer via ElevenLabs 2-stem separation + Voice Changer v2 singing mode + FFmpeg remix.
     * Strictly fail-closed: any error throws and NEVER leaves or publishes the unconverted mix.
     */
    public function convertSinging(string $mixPath, string $tempDir, int $originalDataBytes): void
    {
        if ($this->voice === '') {
            return;
        }
        $headers = ['xi-api-key: ' . $this->singingKey];
        ($this->checkSettings)?->__invoke();

        $archive = $this->request(self::ELEVEN_BASE . 'music/stem-separation?output_format=mp3_44100_128', [
            'file' => new CURLFile($mixPath, 'audio/wav', 'song.wav'),
            'stem_variation_id' => 'two_stems_v1',
        ], $headers);

        if (!is_dir($tempDir) && !@mkdir($tempDir, 0700, true) && !is_dir($tempDir)) {
            throw new RuntimeException('Cannot prepare singing mix directory.');
        }

        $prefix = rtrim($tempDir, '/\\') . DIRECTORY_SEPARATOR . 'music-conv-' . bin2hex(random_bytes(8));
        $paths = [
            'zip' => $prefix . '.zip',
            'instrumental' => $prefix . '-inst.mp3',
            'singer' => $prefix . '-singer.mp3',
            'remixed' => $prefix . '-mix.wav',
        ];

        try {
            $zip = new ZipArchive();
            if (file_put_contents($paths['zip'], $archive) !== strlen($archive)
                || $zip->open($paths['zip'], ZipArchive::RDONLY) !== true) {
                throw new RuntimeException('Invalid separated song.');
            }
            unset($archive);

            $stems = [];
            try {
                // Read strictly two bounded entries in memory; archive filenames are never used as local paths.
                if ($zip->numFiles !== 2) {
                    throw new RuntimeException('Expected two stems.');
                }
                for ($i = 0; $i < 2; ++$i) {
                    $info = $zip->statIndex($i);
                    if (!is_array($info) || ($info['size'] ?? 0) < 1 || $info['size'] > self::MAX_BYTES
                        || preg_match('/(?:^|[ _.-])(instrumentals?|backing|no[ _-]?vocals?|vocals?)\.mp3$/iD', basename((string) $info['name']), $match) !== 1) {
                        throw new RuntimeException('Unexpected stem.');
                    }
                    $role = str_starts_with(strtolower($match[1]), 'vocal') ? 'vocals' : 'instrumental';
                    $data = $zip->getFromIndex($i, self::MAX_BYTES);
                    if (isset($stems[$role]) || !is_string($data) || strlen($data) !== (int) $info['size']) {
                        throw new RuntimeException('Invalid stem data.');
                    }
                    $stems[$role] = $data;
                }
            } finally {
                $zip->close();
            }

            if (!isset($stems['vocals'], $stems['instrumental'])) {
                throw new RuntimeException('Missing vocal or instrumental stem.');
            }

            ($this->checkSettings)?->__invoke();
            $singer = $this->request(
                self::ELEVEN_BASE . 'voice-changer/' . $this->voice . '?output_format=mp3_44100_128',
                [
                    'audio' => new CURLStringFile($stems['vocals'], 'vocals.mp3', 'audio/mpeg'),
                    'model_id' => 'eleven_voice_changer_v2',
                    'voice_changer_mode' => 'singing',
                ],
                $headers
            );

            if (file_put_contents($paths['instrumental'], $stems['instrumental']) !== strlen($stems['instrumental'])
                || file_put_contents($paths['singer'], $singer) !== strlen($singer)
                || $this->expired()) {
                throw new RuntimeException('Cannot prepare singing mix.');
            }

            $status = $this->runFfmpeg([
                '-nostdin', '-y',
                '-protocol_whitelist', 'file', '-f', 'mp3', '-i', $paths['instrumental'],
                '-protocol_whitelist', 'file', '-f', 'mp3', '-i', $paths['singer'],
                '-filter_complex', '[0:a][1:a]amix=inputs=2:duration=shortest:normalize=0,alimiter=level=false:latency=true',
                '-map_metadata', '-1', '-t', '181', '-ac', '1', '-ar', '24000', '-c:a', 'pcm_s16le', '-f', 'wav',
                $paths['remixed'],
            ], 15.0, 'mix singing');

            if ($status !== 0 || $this->expired() || !is_file($paths['remixed'])) {
                throw new RuntimeException('Invalid singing mix.');
            }
            $remixedBytes = file_get_contents($paths['remixed']);
            if (!is_string($remixedBytes) || $remixedBytes === '') {
                throw new RuntimeException('Invalid singing mix.');
            }
            $format = SongRepertoire::validateWav($remixedBytes);
            $bytes = $format['dataBytes'];
            if ($bytes < 144_000 || $bytes > 8_640_000 || abs($bytes - $originalDataBytes) > 48_000) {
                throw new RuntimeException('Invalid singing mix.');
            }
            if (!@rename($paths['remixed'], $mixPath)) {
                if (file_put_contents($mixPath, $remixedBytes) !== strlen($remixedBytes)) {
                    throw new RuntimeException('Cannot finalize singing mix.');
                }
            }
        } catch (\Throwable $e) {
            // Fail closed: remove the unconverted mix so nothing can accidentally publish it.
            @unlink($mixPath);
            throw $e;
        } finally {
            foreach ($paths as $path) {
                @unlink($path);
            }
        }
    }

    /** Run FFmpeg via injected seam or direct proc_open (zero shell invocation). @param list<string> $args */
    public function runFfmpeg(array $args, float $timeoutSeconds, string $label): int
    {
        $runner = $this->ffmpeg ?? self::$defaultFfmpeg;
        if ($runner !== null) {
            return (int) $runner($args, $timeoutSeconds, $label);
        }

        return self::executeFfmpeg($args, $timeoutSeconds);
    }

    /** @param list<string> $args */
    public static function executeFfmpeg(array $args, float $timeoutSeconds = 15.0): int
    {
        $binary = is_executable('/usr/bin/ffmpeg') ? '/usr/bin/ffmpeg' : 'ffmpeg';
        $cmd = array_merge([$binary], $args);
        $nullDev = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $process = @proc_open($cmd, [
            0 => ['file', $nullDev, 'r'],
            1 => ['file', $nullDev, 'w'],
            2 => ['file', $nullDev, 'w'],
        ], $pipes);
        if (!is_resource($process)) {
            return 127;
        }
        $deadline = microtime(true) + max(1.0, $timeoutSeconds);
        try {
            while (($state = proc_get_status($process))['running']) {
                if (microtime(true) >= $deadline) {
                    @proc_terminate($process, 9);
                    return 124;
                }
                usleep(25000);
            }

            return (int) ($state['exitcode'] ?? 1);
        } finally {
            @proc_close($process);
        }
    }

    /** Pin a public IPv4 address for returned HTTPS media links. Zero API headers, zero redirects, no private ranges. */
    private function download(string $url): string
    {
        if (preg_match('~^https://([a-z0-9.-]+)/[^\s\\\\]*$~iD', $url, $parts) !== 1) {
            throw new RuntimeException('Invalid music link.');
        }
        $host = strtolower($parts[1]);
        $resolver = $this->dnsResolver ?? self::$defaultDnsResolver;
        $address = $resolver !== null ? (string) $resolver($host) : gethostbyname($host);
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE) === false) {
            throw new RuntimeException('Invalid music host.');
        }

        return $this->request($url, null, [], ["{$host}:443:{$address}"]);
    }

    /** Share the 180s time limit across generation, polling, download, and conversion. */
    private function expired(): bool
    {
        return microtime(true) >= $this->deadline || ($this->cancelled)();
    }

    private function pause(int $seconds): void
    {
        $sleeper = $this->sleeper ?? self::$defaultSleeper;
        if ($sleeper !== null) {
            $sleeper($seconds);
            return;
        }
        sleep($seconds);
    }

    /**
     * @param array<string, mixed>|null $body
     * @param list<string> $headers
     * @return array<string, mixed>
     */
    private function json(string $url, ?array $body, array $headers): array
    {
        $decoded = json_decode($this->request($url, $body, $headers), true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new RuntimeException('Malformed music response.');
        }

        return $decoded;
    }

    /**
     * Bound the transfer size (24 MiB) and abort immediately when cancelled or expired.
     *
     * @param array<string, mixed>|null $body
     * @param list<string> $headers
     * @param list<string> $resolve
     */
    private function request(string $url, ?array $body, array $headers, array $resolve = []): string
    {
        if ($this->expired()) {
            throw new RuntimeException('Song cancelled.');
        }

        $transport = $this->transport ?? self::$defaultTransport;
        if ($transport !== null) {
            $bytes = (string) $transport($url, $body, $headers, $resolve);
            if ($bytes === '' || strlen($bytes) > self::MAX_BYTES) {
                throw new RuntimeException('Music transfer failed.');
            }

            return $bytes;
        }

        $handle = curl_init($url);
        if ($handle === false) {
            throw new RuntimeException('Music transfer failed.');
        }
        $bytes = '';
        $multipart = is_array($body) && (isset($body['file']) || isset($body['audio']) || isset($body['files']));
        if (!$multipart && $body !== null) {
            $headers[] = 'Content-Type: application/json';
        }
        curl_setopt_array($handle, [
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RESOLVE => $resolve,
            CURLOPT_PROXY => '',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => max(1, (int) ceil($this->deadline - microtime(true))),
            CURLOPT_NOPROGRESS => false,
            CURLOPT_XFERINFOFUNCTION => fn (): int => $this->expired() ? 1 : 0,
            CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$bytes): int {
                if (strlen($bytes) + strlen($chunk) > self::MAX_BYTES) {
                    return 0;
                }
                $bytes .= $chunk;

                return strlen($chunk);
            },
        ]);
        if ($body !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $multipart ? $body : json_encode($body, JSON_THROW_ON_ERROR));
        }
        try {
            $ok = curl_exec($handle);
            $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
            if (!$ok || $status !== 200 || $bytes === '') {
                throw new RuntimeException('Music transfer failed.');
            }
        } finally {
            curl_close($handle);
        }

        return $bytes;
    }
}
