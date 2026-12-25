<?php

/**
 * The image gallery's Animate tool (R13e; formerly ui/cmd/gallery_tool_animate_replicate.php): one gallery picture becomes a
 * short video (about 7 seconds, 480p) saved in the gallery as MP4. It runs only when the player presses Animate and confirms,
 * and costs money on two provider accounts:
 *
 * 1. OpenRouter (key labelled "openrouter"): a vision model writes the scene, movement and camera directions;
 * 2. Replicate (key labelled "replicate"): wan-2.2-i2v-fast turns the picture and those directions into the video.
 *
 * Only the fixed provider hosts are called: the prediction is followed only on https://api.replicate.com/v1/predictions/ and
 * the video fetched only over HTTPS from *.replicate.delivery. Keys are read server-side and never answered or logged; the
 * classic tool's disable_safety_checker flag is dropped, as Reimagine's was in R13d.
 */
declare(strict_types=1);

namespace Synth\Managers\ImageGallery;

use InvalidArgumentException;
use RuntimeException;

final class Animate
{
    public const MAX_HINT = 1000;
    private const MAX_SOURCE = 20 * 1024 * 1024;
    /** After Replicate's own wait, the prediction is read again at most this many times, POLL_SECONDS apart. */
    private const POLLS = 8;
    private const POLL_SECONDS = 15;
    private const DEFAULT_ACTION = 'Combine elements from the image (like characters or animals) to describe their actions, such as running or waving, '
        . 'or mundane things like arranging hair or clothes, or checking weapons. Control intensity and speed with adjectives like "quickly" or "slowly".';

    public function __construct(private readonly ImageGallery $gallery)
    {
    }

    /**
     * Animates one gallery picture and answers the new video's gallery path.
     * @throws InvalidArgumentException for a bad source or hint, or a missing key
     * @throws RuntimeException when a provider fails or answers no video
     */
    public function run(string $path, string $hint): string
    {
        return $this->runFile($this->gallery->resolve($path, ['jpg', 'jpeg', 'png']), $hint);
    }

    /** Animates one image file on disk (gallery upload or PipVision capture) and answers the new video's gallery path. */
    public function runFile(string $file, string $hint): string
    {
        if (mb_strlen($hint, 'UTF-8') > self::MAX_HINT) {
            throw new InvalidArgumentException('The hint must be at most ' . self::MAX_HINT . ' characters.');
        }
        if (!is_file($file) || filesize($file) > self::MAX_SOURCE) {
            throw new InvalidArgumentException('The picture is missing or larger than 20 MB.');
        }
        $bytes = (string) file_get_contents($file);
        $info = @getimagesizefromstring($bytes);
        $mime = is_array($info) ? ($info['mime'] ?? '') : '';
        if (!in_array($mime, ['image/png', 'image/jpeg', 'image/webp'], true)) {
            throw new InvalidArgumentException('The file is not a JPEG, PNG or WebP picture.');
        }
        $keys = [];
        foreach (['openrouter', 'replicate'] as $label) {
            $keys[$label] = trim((string) (((new \Synth\Core\DbManager\Connectors\ApiBadge())->getByLabel($label) ?: [])['api_key'] ?? ''));
            if ($keys[$label] === '') {
                throw new InvalidArgumentException('Animate needs API keys labelled "openrouter" and "replicate". Save the "' . $label . '" key under API Keys first.');
            }
        }
        $image = 'data:' . $mime . ';base64,' . base64_encode($bytes);
        $action = trim($hint) !== '' ? trim($hint) : self::DEFAULT_ACTION;

        $described = Reimagine::call('https://openrouter.ai/api/v1/chat/completions',
            ['Authorization: Bearer ' . $keys['openrouter'], 'Content-Type: application/json'],
            json_encode(['model' => 'qwen/qwen3-vl-235b-a22b-instruct', 'messages' => [['role' => 'user', 'content' => [
                ['type' => 'text', 'text' => "You're an AI movie director creating a short video sequence.\nAnalyze the attached image.\n"
                    . "Write a detailed description, using concise words and keywords (1 paragraph).\n"
                    . "Then add another short paragraph, using concise words and keywords, creating a Movement/Action Description:\n{$action}\n"
                    . "Then add another very short simple paragraph, using concise words and keywords, creating a single Camera Movement: "
                    . 'for specific lens effects, use phrases like "camera pushes forward" or "camera moves left"; to keep the shot steady, '
                    . 'add "fixed lens". Camera Tilt Up, Camera Tilt Down, Handheld Shot, Following Shot, Orbiting Shot.'],
                ['type' => 'image_url', 'image_url' => ['url' => $image]],
            ]]]], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $description = trim((string) ($described['choices'][0]['message']['content'] ?? ''));
        if ($description === '') {
            throw new RuntimeException('no_description');
        }

        $replicate = ['Authorization: Bearer ' . $keys['replicate'], 'Content-Type: application/json', 'Prefer: wait'];
        $prediction = Reimagine::call('https://api.replicate.com/v1/models/wan-video/wan-2.2-i2v-fast/predictions', $replicate,
            json_encode(['input' => ['prompt' => $description, 'image' => $image, 'num_inference_steps' => 30, 'num_frames' => 121,
                'resolution' => '480p', 'sample_shift' => 12, 'frames_per_second' => 16, 'interpolate_output' => true,
                'lora_scale_transformer' => 1, 'lora_scale_transformer_2' => 1, 'go_fast' => true]], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        // A long generation answers before the video is ready: read the prediction again on Replicate's API host only.
        $poll = (string) ($prediction['urls']['get'] ?? '');
        for ($n = 0; empty($prediction['output']) && $n < self::POLLS; $n++) {
            if (in_array($prediction['status'] ?? '', ['failed', 'canceled'], true)
                || preg_match('#\Ahttps://api\.replicate\.com/v1/predictions/[A-Za-z0-9]+\z#D', $poll) !== 1) {
                throw new RuntimeException('provider_failed');
            }
            sleep(self::POLL_SECONDS);
            $prediction = self::read($poll, $replicate);
        }
        $output = $prediction['output'] ?? null;
        $url = is_array($output) ? ($output[0] ?? null) : $output;
        $host = is_string($url) ? strtolower((string) parse_url($url, PHP_URL_HOST)) : '';
        if (!is_string($url) || !str_starts_with($url, 'https://') || ($host !== 'replicate.delivery' && !str_ends_with($host, '.replicate.delivery'))) {
            throw new RuntimeException('no_video');
        }

        return $this->gallery->storeVideo(Reimagine::fetch($url), 'video_replicate_');
    }

    /**
     * One GET of a Replicate prediction; the decoded JSON answer.
     * @param list<string> $headers
     * @return array<string, mixed>
     */
    private static function read(string $url, array $headers): array
    {
        $curl = curl_init($url);
        curl_setopt_array($curl, [CURLOPT_HTTPHEADER => $headers, CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 90, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION => false]);
        $text = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);
        $answer = is_string($text) && strlen($text) <= 1024 * 1024 ? json_decode($text, true) : null;
        if ($status < 200 || $status >= 300 || !is_array($answer)) {
            throw new RuntimeException($status === 401 || $status === 403 ? 'provider_key' : 'provider_failed', $status);
        }

        return $answer;
    }
}
