<?php

/**
 * The image gallery's Reimagine tools (R13d; formerly ui/cmd/gallery_tool_convert_style_{gpt,replicate,or}.php): one
 * gallery picture is sent to an image provider and the answer is saved as a new gallery picture. Each runs only when the
 * player presses its button and costs money on the provider's account:
 *
 * - gpt         OpenAI image edits (gpt-image-1.5), with the key labelled "openai";
 * - replicate   Replicate flux-kontext-dev, with the key labelled "replicate";
 * - openrouter  OpenRouter: Gemini describes the picture, then Gemini image draws it again, with the key labelled "openrouter".
 *
 * The source must be a JPEG or PNG inside the gallery; a picture named by a reference id (0001C1A4.png) adds the NPC's gender
 * and race as a hint. Keys are read server-side and never answered or logged; provider errors are reduced to fixed messages.
 */
declare(strict_types=1);

namespace Synth\Managers\ImageGallery;

use InvalidArgumentException;
use RuntimeException;
use Synth\Core\Entities\System\Npc;

final class Reimagine
{
    public const PROVIDERS = ['gpt' => 'openai', 'replicate' => 'replicate', 'openrouter' => 'openrouter'];
    public const MAX_HINT = 1000;
    private const MAX_SOURCE = 20 * 1024 * 1024;
    private const MAX_ANSWER = 40 * 1024 * 1024;
    private const STYLE = 'Convert image-0 to a semi-realistic style, like a high-quality CGI render. Reimagine the whole picture, '
        . 'while preserving details like tattoos, skin color, eye color, hair style, hair color, clothing, make-up, body proportions and environment.';

    public function __construct(private readonly ImageGallery $gallery)
    {
    }

    /**
     * Reimagines one gallery picture and answers the new picture's gallery path.
     * @throws InvalidArgumentException for an unknown provider, a bad source or hint, or a missing key
     * @throws RuntimeException when the provider fails or answers no picture
     */
    public function run(string $provider, string $path, string $hint): string
    {
        if (!isset(self::PROVIDERS[$provider])) {
            throw new InvalidArgumentException('Unknown Reimagine tool.');
        }
        if (mb_strlen($hint, 'UTF-8') > self::MAX_HINT) {
            throw new InvalidArgumentException('The hint must be at most ' . self::MAX_HINT . ' characters.');
        }
        $file = $this->gallery->resolve($path, ['jpg', 'jpeg', 'png']);
        if (filesize($file) > self::MAX_SOURCE) {
            throw new InvalidArgumentException('The picture is larger than 20 MB.');
        }
        $bytes = (string) file_get_contents($file);
        $info = @getimagesizefromstring($bytes);
        $mime = is_array($info) ? ($info['mime'] ?? '') : '';
        if (!in_array($mime, ['image/png', 'image/jpeg'], true)) {
            throw new InvalidArgumentException('The file is not a JPEG or PNG picture.');
        }
        $key = trim((string) (((new \Synth\Core\DbManager\Connectors\ApiBadge())->getByLabel(self::PROVIDERS[$provider]) ?: [])['api_key'] ?? ''));
        if ($key === '') {
            throw new InvalidArgumentException('Save an API key labelled "' . self::PROVIDERS[$provider] . '" under API Keys first.');
        }
        $prompt = trim(self::STYLE . ' ' . self::npcHint($file) . ' ' . trim($hint));

        $picture = match ($provider) {
            'gpt' => $this->gpt($key, $bytes, $mime, $prompt),
            'replicate' => $this->replicate($key, $bytes, $mime, trim($hint) !== '' ? trim($hint) : $prompt),
            default => $this->openRouter($key, $bytes, $mime, trim($hint)),
        };

        return $this->gallery->store($picture, 'image_' . $provider . '_');
    }

    /** "The person in the picture is a female human" for a picture named by an NPC's reference id, else ''. */
    private static function npcHint(string $file): string
    {
        $name = pathinfo($file, PATHINFO_FILENAME);
        if (preg_match('/\A[0-9A-F]{8}\z/i', $name) !== 1) {
            return '';
        }
        $npc = Npc::genderAndRaceByRefid(strtoupper($name));

        return $npc === null ? '' : 'Hint: the person in the picture is a ' . trim(($npc['gender'] ?? '') . ' ' . ($npc['race'] ?? '')) . '.';
    }

    private function gpt(string $key, string $bytes, string $mime, string $prompt): string
    {
        $answer = self::call('https://api.openai.com/v1/images/edits', ['Authorization: Bearer ' . $key], [
            'image[0]' => new \CURLStringFile($bytes, $mime === 'image/png' ? 'source.png' : 'source.jpg', $mime),
            'model' => 'gpt-image-1.5',
            'input_fidelity' => 'high',
            'prompt' => $prompt,
        ]);
        $picture = base64_decode((string) ($answer['data'][0]['b64_json'] ?? ''), true);
        if ($picture === false || $picture === '') {
            throw new RuntimeException('no_picture');
        }

        return $picture;
    }

    private function replicate(string $key, string $bytes, string $mime, string $prompt): string
    {
        $answer = self::call('https://api.replicate.com/v1/models/black-forest-labs/flux-kontext-dev/predictions',
            ['Authorization: Bearer ' . $key, 'Content-Type: application/json', 'Prefer: wait'],
            json_encode(['input' => ['prompt' => $prompt, 'input_image' => 'data:' . $mime . ';base64,' . base64_encode($bytes),
                'output_format' => 'png', 'num_inference_steps' => 30]], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $output = $answer['output'] ?? null;
        $url = is_array($output) ? ($output[0] ?? null) : $output;
        // The answer names a file on the provider's delivery host; nothing else is fetched.
        $host = is_string($url) ? strtolower((string) parse_url($url, PHP_URL_HOST)) : '';
        if (!is_string($url) || !str_starts_with($url, 'https://') || ($host !== 'replicate.delivery' && !str_ends_with($host, '.replicate.delivery'))) {
            throw new RuntimeException('no_picture');
        }

        return self::fetch($url);
    }

    private function openRouter(string $key, string $bytes, string $mime, string $hint): string
    {
        $headers = ['Authorization: Bearer ' . $key, 'Content-Type: application/json'];
        $source = 'data:' . $mime . ';base64,' . base64_encode($bytes);
        $described = self::call('https://openrouter.ai/api/v1/chat/completions', $headers, json_encode(['model' => 'google/gemini-2.5-flash',
            'messages' => [['role' => 'user', 'content' => [
                ['type' => 'text', 'text' => 'Describe the attached image in detail. Focus on the scene, objects, people, style, mood, and any notable features.'],
                ['type' => 'image_url', 'image_url' => ['url' => $source]],
            ]]]], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $description = trim((string) ($described['choices'][0]['message']['content'] ?? ''));
        if ($description === '') {
            throw new RuntimeException('no_description');
        }
        $drawn = self::call('https://openrouter.ai/api/v1/chat/completions', $headers, json_encode(['model' => 'google/gemini-2.5-flash-image-preview',
            'messages' => [['role' => 'user', 'content' => [
                ['type' => 'text', 'text' => 'Transform this description into a cinematic, ultra-photorealistic image with a 16:9 aspect ratio. Render the scene '
                    . 'with incredible detail, a shallow depth of field, and dynamic, natural lighting that casts realistic shadows and highlights, with rich '
                    . "colors and textures that create a compelling, lifelike atmosphere. {$hint}\n\nDescription: {$description}. Use the same image size as the attached image."],
                ['type' => 'image_url', 'image_url' => ['url' => 'data:image/png;base64,' . base64_encode(self::pixelated($bytes))]],
            ]]]], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $data = (string) ($drawn['choices'][0]['message']['images'][0]['image_url']['url'] ?? '');
        $picture = base64_decode((string) preg_replace('#\Adata:image/[a-z]+;base64,#i', '', $data), true);
        if ($picture === false || $picture === '') {
            throw new RuntimeException('no_picture');
        }

        return $picture;
    }

    /** The picture pixelated in 8-pixel blocks as PNG (the classic tool's composition guide), or the picture itself without GD. */
    private static function pixelated(string $bytes): string
    {
        $image = function_exists('imagecreatefromstring') ? @imagecreatefromstring($bytes) : false;
        if ($image === false || !imagefilter($image, IMG_FILTER_PIXELATE, 8, true)) {
            return $bytes;
        }
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    /**
     * One POST to a provider; the decoded JSON answer. Animate uses it too.
     * @param list<string> $headers
     * @param array<string, mixed>|string $body
     * @return array<string, mixed>
     */
    public static function call(string $url, array $headers, array|string $body): array
    {
        $curl = curl_init($url);
        curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_TIMEOUT => 240, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS]);
        $text = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);
        $answer = is_string($text) && strlen($text) <= self::MAX_ANSWER ? json_decode($text, true) : null;
        if ($status < 200 || $status >= 300 || !is_array($answer) || isset($answer['error'])) {
            throw new RuntimeException($status === 401 || $status === 403 ? 'provider_key' : 'provider_failed', $status);
        }

        return $answer;
    }

    /** Downloads one generated picture or video (HTTPS only, at most MAX_ANSWER bytes, no redirects). Animate uses it too. */
    public static function fetch(string $url): string
    {
        $curl = curl_init($url);
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_TIMEOUT => 120,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION => false, CURLOPT_MAXFILESIZE => self::MAX_ANSWER]);
        $bytes = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);
        if (!is_string($bytes) || $status !== 200 || strlen($bytes) > self::MAX_ANSWER) {
            throw new RuntimeException('provider_failed');
        }

        return $bytes;
    }
}
