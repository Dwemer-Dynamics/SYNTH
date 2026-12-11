<?php

namespace Synth\Api\V1\GameEndpoints;

use Synth\Managers\TtsStudio\VoiceSampleImport;

// POST /vsx.php: the plugin's voice sample upload or probe (synth.voice_sample.v1/v2 metadata plus a multipart file).
// Moved from the root script unchanged (coercive typing, as it ran there); the import is TtsStudio\VoiceSampleImport.
// Audio stays in the user's runtime, not the package.
final class VoiceSample
{
    public static function serve(string $root): void
    {
        ob_start();
        ini_set('display_errors', '0');
        $path = $root . DIRECTORY_SEPARATOR;
        \Synth\Bootstrap::set('ENGINE_PATH', $path);
        require_once $path . 'lib/RequestBody.php';
        require_once $path . 'managers/TtsStudio/Native/voice_sample.php';
        require_once $path . 'lib/runtime_bootstrap.php';
        require_once $path . 'drivers/tts/Native/fuz_convert.php';
        require_once $path . 'managers/TtsStudio/Native/voice_clone_sync.php';

        $status = 500;
        $response = ['schema' => 'synth.voice_sample.response.v1', 'request_id' => '', 'ok' => false];
        try {
            if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') throw new \RuntimeException('Method Not Allowed', 405);
            // The declared length is settled before the upload is parsed: a sample is at most 8 MiB plus multipart framing.
            $bodyStatus = \Synth\Lib\RequestBody::refusalStatus($_SERVER, 8388608 + 65536);
            if ($bodyStatus === 411) throw new \RuntimeException('Content-Length is required', 411);
            if ($bodyStatus === 413) throw new \RuntimeException('Voice upload is too large (8 MiB maximum)', 413);
            $raw = $_POST['metadata'] ?? '';
            if (!is_string($raw)) throw new \InvalidArgumentException('Invalid voice sample metadata');
            // Echo only bounded ownership fields, including for validation failures.
            $envelope = strlen($raw) <= 8192 ? json_decode($raw, true) : null;
            if (is_array($envelope) && ($envelope['schema'] ?? '') === 'synth.voice_sample.v2') {
                $response['schema'] = 'synth.voice_sample.response.v2';
                $response['request_id'] = is_string($envelope['request_id'] ?? null) ? substr($envelope['request_id'], 0, 128) : '';
                $response['generation'] = is_int($envelope['generation'] ?? null)
                    && $envelope['generation'] >= 1 && $envelope['generation'] <= 9007199254740991
                    ? $envelope['generation'] : 0;
            }
            $metadata = synth_voice_sample_metadata($raw);
            synthRuntimeBootstrap($path, [
                'load_general_settings' => true, 'load_stt_connector' => false,
                'load_tts_connector' => 'pockettts', 'load_player_name' => false,
            ]);
            VoiceSampleImport::checkSession($metadata);
            $imported = VoiceSampleImport::import($path, $metadata);
            $status = 200;
            $response += $imported;
            $response['ok'] = true;
        } catch (\InvalidArgumentException | \JsonException $error) {
            $status = 400;
            $response['error'] = $error->getMessage();
            \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'SYNTH VSX', 'Rejected sample: ' . $error->getMessage());
        } catch (\Throwable $error) {
            $status = in_array($error->getCode(), [404, 405, 409, 411, 413, 423], true) ? $error->getCode() : 500;
            $response['error'] = $status === 500 ? 'Voice import failed; check server logs' : $error->getMessage();
            \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'SYNTH VSX', $error->getMessage());
        }
        ob_clean();
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($response, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL;
    }
}
