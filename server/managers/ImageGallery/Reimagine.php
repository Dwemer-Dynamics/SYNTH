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
    public const PROVIDERS = ['gpt' => 'openai', 'replicate' => 'replicate', 'openrouter' => 'openrouter', 'comfyui' => ''];
    public const MAX_HINT = 1000;
    private const MAX_SOURCE = 20 * 1024 * 1024;
    private const MAX_ANSWER = 40 * 1024 * 1024;
    private const STYLE = 'Convert image-0 to a semi-realistic style, like a high-quality CGI render. Reimagine the whole picture, '
        . 'while preserving details like tattoos, skin color, eye color, hair style, hair color, clothing, make-up, body proportions and environment.';
    private const TRAITS_INSTRUCTION = 'List only clearly visible distinctive facial and appearance traits in one short comma-separated line: '
        . 'freckles, moles, scars, tattoos, warpaint, skin tone, eye color and gaze, hair color and style, unusual lip color, and distinctive eyewear or headwear. '
        . 'If none stand out, answer NONE. Plain text only, no preamble.';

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
        $file = $this->gallery->resolve($path, ['jpg', 'jpeg', 'png']);

        return $this->runFile($provider, $file, $hint, false)['path'];
    }

    /**
     * Reimagines one image file on disk (gallery upload or PipVision capture), optionally extracting ITT distinctive traits first.
     *
     * @return array{path: string, traits: ?string}
     */
    public function runFile(string $provider, string $file, string $hint, bool $readTraits = false, string $root = ''): array
    {
        if (!isset(self::PROVIDERS[$provider])) {
            throw new InvalidArgumentException('Unknown Reimagine tool.');
        }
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

        $traits = null;
        if ($readTraits && $root !== '') {
            $traits = self::extractTraits($file, $root);
        }

        $extraHint = trim($hint);
        if ($traits !== null && $traits !== '') {
            $extraHint = trim($extraHint . ' Keep these distinctive traits: ' . $traits . '.');
        }

        if ($provider === 'comfyui') {
            $picture = $this->comfyui($bytes, $mime, $extraHint, $root);
            return ['path' => $this->gallery->store($picture, 'image_comfyui_'), 'traits' => $traits];
        }

        $key = trim((string) (((new \Synth\Core\DbManager\Connectors\ApiBadge())->getByLabel(self::PROVIDERS[$provider]) ?: [])['api_key'] ?? ''));
        if ($key === '') {
            throw new InvalidArgumentException('Save an API key labelled "' . self::PROVIDERS[$provider] . '" under API Keys first.');
        }
        $prompt = trim(self::STYLE . ' ' . self::npcHint($file) . ' ' . $extraHint);

        $picture = match ($provider) {
            'gpt' => $this->gpt($key, $bytes, $mime, $prompt),
            'replicate' => $this->replicate($key, $bytes, $mime, $extraHint !== '' ? $extraHint : $prompt),
            default => $this->openRouter($key, $bytes, $mime, $extraHint),
        };

        return ['path' => $this->gallery->store($picture, 'image_' . $provider . '_'), 'traits' => $traits];
    }

    private static function extractTraits(string $file, string $root): ?string
    {
        require_once $root . '/drivers/itt/Native/itt_service.php';
        $result = \Synth\Managers\VisualContext\VisionLooks::describe($file, [
            'instruction' => self::TRAITS_INSTRUCTION,
        ]);
        $text = trim((string) ($result['description'] ?? ''));
        if ($text === '' || strcasecmp(trim($text, " .\t\n"), 'NONE') === 0) {
            return null;
        }

        return mb_substr($text, 0, 500, 'UTF-8');
    }

    private function comfyui(string $bytes, string $mime, string $hint, string $root): string
    {
        $base = 'http://127.0.0.1:8188';
        $ext = $mime === 'image/png' ? 'png' : 'jpg';
        $uploadName = 'synth_' . gmdate('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
        $ch = curl_init($base . '/upload/image');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => [
                'image' => new \CURLStringFile($bytes, $uploadName, $mime),
                'overwrite' => 'true',
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 30,
        ]);
        $uploadRaw = curl_exec($ch);
        $uploadStatus = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if (!is_string($uploadRaw) || $uploadStatus < 200 || $uploadStatus >= 300) {
            throw new InvalidArgumentException('Local ComfyUI did not answer at http://127.0.0.1:8188. Start ComfyUI on this server first.');
        }
        $uploaded = json_decode($uploadRaw, true);
        $serverFile = is_array($uploaded) && is_string($uploaded['name'] ?? null) ? $uploaded['name'] : $uploadName;

        $workflowPath = $root . '/tools/comfyui-workflow/FalloutCharacterConversion.json';
        if (!is_file($workflowPath)) {
            $workflowPath = $root . '/tools/comfyui-workflow/CharacterConversion.json';
        }
        if (!is_file($workflowPath)) {
            throw new InvalidArgumentException('No ComfyUI workflow JSON is installed under server/tools/comfyui-workflow/.');
        }
        $workflow = json_decode((string) file_get_contents($workflowPath), true);
        if (!is_array($workflow)) {
            throw new RuntimeException('provider_failed');
        }
        foreach ($workflow as &$node) {
            if (!is_array($node) || !is_array($node['inputs'] ?? null)) {
                continue;
            }
            if (($node['class_type'] ?? '') === 'LoadImage' && isset($node['inputs']['image'])) {
                $node['inputs']['image'] = $serverFile;
            }
            if ($hint !== '' && isset($node['inputs']['text']) && is_string($node['inputs']['text'])
                && str_contains(strtolower((string) ($node['class_type'] ?? '')), 'cliptextencode')) {
                $node['inputs']['text'] = trim($node['inputs']['text'] . ' ' . $hint);
                break;
            }
        }
        unset($node);

        $ch = curl_init($base . '/prompt');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode(['prompt' => $workflow], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 30,
        ]);
        $promptRaw = curl_exec($ch);
        $promptStatus = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        $promptData = is_string($promptRaw) ? json_decode($promptRaw, true) : null;
        $promptId = is_array($promptData) && is_string($promptData['prompt_id'] ?? null) ? $promptData['prompt_id'] : '';
        if ($promptStatus < 200 || $promptStatus >= 300 || $promptId === '') {
            throw new RuntimeException('provider_failed');
        }

        for ($i = 0; $i < 90; $i++) {
            sleep(2);
            $ch = curl_init($base . '/history/' . rawurlencode($promptId));
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 15]);
            $histRaw = curl_exec($ch);
            curl_close($ch);
            $hist = is_string($histRaw) ? json_decode($histRaw, true) : null;
            $outputs = is_array($hist[$promptId]['outputs'] ?? null) ? $hist[$promptId]['outputs'] : null;
            if (!$outputs) {
                continue;
            }
            foreach ($outputs as $out) {
                $img = $out['images'][0] ?? null;
                if (is_array($img) && is_string($img['filename'] ?? null)) {
                    $q = http_build_query([
                        'filename' => $img['filename'],
                        'subfolder' => (string) ($img['subfolder'] ?? ''),
                        'type' => (string) ($img['type'] ?? 'output'),
                    ]);
                    $ch = curl_init($base . '/view?' . $q);
                    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 30]);
                    $imgBytes = curl_exec($ch);
                    $imgStatus = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                    curl_close($ch);
                    if (is_string($imgBytes) && $imgStatus === 200 && $imgBytes !== '') {
                        return $imgBytes;
                    }
                }
            }
            throw new RuntimeException('no_picture');
        }

        throw new RuntimeException('provider_failed');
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
