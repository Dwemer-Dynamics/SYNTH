<?php

namespace Synth\Api\V1\GameEndpoints;

use Synth\Managers\SpeechManager\Transcription as SpeechTranscription;

// POST /api/v1/speech/transcribe and /api/v1/narrator/transcribe: one multipart recording (synth.stt.v1 metadata plus
// the file), answered with synth.stt.response.v1. Moved from the former root stt.php unchanged (coercive typing, as it
// ran there); the connector call is SpeechManager\Transcription.
final class Transcription
{
    public static function serve(string $root): void
    {
        $path = $root . DIRECTORY_SEPARATOR;
        require_once($path . "lib" .DIRECTORY_SEPARATOR."runtime_bootstrap.php");
        synthRuntimeBootstrap($path, [
            'load_general_settings' => true,
            'load_stt_connector' => true,
            'run_db_updates' => false,
        ]);
        require_once($path . "managers/ServerStatus/Native/auditing.php");
        require_once($path . "lib/legacy_logger.php");

        $startTime = microtime(true);
        // The root script ran at global scope, where this was the runtime's startTime.
        \Synth\Bootstrap::set('startTime', $startTime);
        \Logger::bootstrapRequestId("stt");
        \Logger::trace("Audit run ID: " . \Synth\Bootstrap::config("AUDIT_RUNID"). " (STT) started: ".$startTime);
        \Synth\Bootstrap::set('AUDIT_RUNID_REQUEST', "STT");
        $sttMetadata = self::decodeMetadata();
        \Logger::phaseStart("stt", [
            "connector" => \Synth\Bootstrap::config("STTFUNCTION") ?? "",
            "file_bytes" => intval($_FILES["file"]["size"] ?? 0),
            "game" => $sttMetadata["game"] ?? "fo4",
        ]);

        if (empty($_FILES["file"]["tmp_name"])) {
            \Logger::error("STT error, no data given");
            \Logger::phaseEnd("stt", ["status" => "missing_file"], "error");
            self::respond(400, false, '', 'No audio file given');
            exit;
        }

        $text = SpeechTranscription::transcribe($path, $root, $_FILES["file"]["tmp_name"]);

        $text = trim((string)$text);
        if ($text === '') {
            \Logger::phaseEnd("stt", [
                "status" => "empty_transcript",
                "connector" => \Synth\Bootstrap::config("STTFUNCTION") ?? "",
                "text_length" => 0,
            ], "warn");
            self::respond(422, false, '', 'empty_transcript');
            exit;
        }

        \Logger::phaseEnd("stt", [
            "status" => "ok",
            "connector" => \Synth\Bootstrap::config("STTFUNCTION") ?? "",
            "text_length" => strlen($text),
            "preview" => \Logger::summarizePayload($text, 120),
        ]);
        self::respond(200, true, $text);
        // The root script ended with a blank line after its closing tag, so a successful answer carried one more newline.
        echo "\n";
    }

    private static function respond(int $statusCode, bool $ok, string $text = '', string $error = ''): void
    {
        if (PHP_SAPI !== 'cli' && !headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
        }

        http_response_code($statusCode);

        $payload = [
            'schema' => 'synth.stt.response.v1',
            'request_id' => class_exists('Logger') ? \Logger::getRequestId() : '',
            'ok' => $ok,
            'text' => $text,
        ];

        if ($error !== '') {
            $payload['error'] = $error;
        }

        echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL;
    }

    private static function decodeMetadata(): array
    {
        $method = strtoupper(strval($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if ($method !== 'POST') {
            self::respond(405, false, '', 'Method Not Allowed');
            exit;
        }

        $rawMetadata = trim(strval($_POST['metadata'] ?? ''));
        if ($rawMetadata === '') {
            self::respond(400, false, '', 'Missing STT metadata');
            exit;
        }

        $metadata = json_decode($rawMetadata, true);
        if (!is_array($metadata)) {
            self::respond(400, false, '', 'Invalid STT metadata JSON');
            exit;
        }

        $schema = trim(strval($metadata['schema'] ?? ''));
        if ($schema !== 'synth.stt.v1') {
            self::respond(400, false, '', 'Unsupported STT metadata schema');
            exit;
        }

        return [
            'game' => trim(strval($metadata['game'] ?? 'fo4')),
        ];
    }
}
