<?php

namespace Synth\Api\V1\GameEndpoints;

use Synth\Managers\ListenerManager\GameDataRecords;

// POST /api/v1/npc/add and /api/v1/plugins/manifest: one game data record (JSON with a `type`), answered with
// synth.gamedata.response.v1. Moved from the former root gamedata.php unchanged (coercive typing, as it ran there);
// the record handlers are ListenerManager\GameDataRecords. It updates database metadata only, never a model request.
final class GameData
{
    public static function serve(string $root): void
    {
        error_reporting(E_ALL);
        ini_set('display_errors', '0'); // Don't output errors to response body
        require_once($root . "/lib/runtime_bootstrap.php");
        synthRuntimeBootstrap($root, [
            'load_general_settings' => true,
            'load_stt_connector' => false,
            'load_player_name' => true,
            'load_narrator' => true,
            'run_db_updates' => false,
        ]);
        \Synth\Bootstrap::set('db', \Synth\Bootstrap::db() ?? new \sql());
        require_once($root . "/lib/core/activity_status.php");
        require_once($root . "/lib/core/game_plugins.php");
        require_once($root . "/managers/ListenerManager/Native/synth_runtime.php");
        require_once($root . "/lib/legacy_logger.php");
        require_once($root . "/lib/settings.php");
        require_once($root . "/managers/SaveState/Native/save_rollback.php");
        require_once($root . "/managers/Conversation/Rechat/auto_greeting.php");
        require_once($root . "/managers/WorldKnowledgeManager/Fallout/fallout_stats.php");

        $requestStart = microtime(true);

        // Only accept POST requests
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            \Logger::warn("[gamedata.php] Rejected non-POST request" . \Logger::formatContext([
                "method" => $_SERVER['REQUEST_METHOD'] ?? "",
            ]));
            self::respond(405, false, "Method Not Allowed", [
                "method" => $_SERVER['REQUEST_METHOD'] ?? "",
            ]);
            exit;
        }

        // Game data transport is JSON-only.
        $contentType = strtolower(strval($_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? ''));
        if (strpos($contentType, 'application/json') === false) {
            \Logger::warn("[gamedata.php] Rejected non-JSON request" . \Logger::formatContext([
                "content_type" => $contentType,
            ]));
            self::respond(415, false, "Unsupported Media Type", [
                "expected" => "application/json",
                "content_type" => $contentType,
            ]);
            exit;
        }

        // Parse JSON body
        $json = file_get_contents('php://input');
        try {
            $data = json_decode(
                $json,
                true,
                512,
                JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE
            );
        } catch (\JsonException $e) {
            \Logger::error("[gamedata.php] Invalid JSON request" . \Logger::formatContext([
                "bytes" => strlen($json),
                "json_error" => $e->getMessage(),
                "payload" => \Logger::summarizePayload($json),
            ]));
            self::respond(400, false, "Invalid JSON", [
                "bytes" => strlen($json),
                "json_error" => $e->getMessage(),
            ]);
            exit;
        }

        if (!is_array($data) || !isset($data['type'])) {
            \Logger::error("[gamedata.php] Bad request - missing type field" . \Logger::formatContext([
                "bytes" => strlen($json),
                "payload" => \Logger::summarizePayload($json),
            ]));
            self::respond(400, false, "Missing type field", [
                "bytes" => strlen($json),
            ]);
            exit;
        }

        if (!empty($data['request_id'])) {
            \Logger::setRequestId((string)$data['request_id']);
        } else {
            \Logger::bootstrapRequestId("gd");
        }

        \Logger::phaseStart("gamedata", [
            "type" => $data['type'] ?? "",
            "actor" => $data['actor_name'] ?? "",
            "actor_type" => $data['actor_type'] ?? "",
        ]);
        \Logger::debug("[gamedata.php] Payload summary" . \Logger::formatContext([
            "type" => $data['type'] ?? "",
            "payload" => \Logger::summarizePayload($data),
        ]));

        // Unclaimed telemetry must never infer a save load and prune shared gameplay history.

        // Validate required fields (skipped for actorless types)
        if (!in_array($data['type'], GameDataRecords::ACTORLESS_TYPES)) {
            if (!isset($data['actor_name']) || !isset($data['actor_type'])) {
                \Logger::error("[gamedata.php] Bad request - missing actor_name or actor_type" . \Logger::formatContext([
                    "type" => $data['type'] ?? "",
                    "payload" => \Logger::summarizePayload($data),
                ]));
                \Logger::phaseEnd("gamedata", ["status" => "bad_request"], "warn");
                self::respond(400, false, "Missing actor_name or actor_type", [
                    "type" => $data['type'] ?? "",
                ]);
                exit;
            }
        }

        $npcMaster = new \Synth\Core\DbManager\Characters\NpcMaster();

        try {
            $responseExtra = GameDataRecords::apply($data, $npcMaster);
            if ($responseExtra === null) {
                \Logger::error("[gamedata.php] Bad request - unknown type" . \Logger::formatContext([
                    "type" => $data['type'],
                    "payload" => \Logger::summarizePayload($data),
                ]));
                \Logger::phaseEnd("gamedata", ["status" => "unknown_type"], "warn");
                self::respond(400, false, "Unknown type", [
                    "type" => $data['type'],
                ]);
                exit;
            }

            \Logger::phaseEnd("gamedata", [
                "status" => "ok",
                "type" => $data['type'] ?? "",
                "elapsed_total_ms" => round((microtime(true) - $requestStart) * 1000, 2),
            ]);
            self::respond(200, true, "", array_merge([
                "type" => $data['type'] ?? "",
                "elapsed_total_ms" => round((microtime(true) - $requestStart) * 1000, 2),
            ], $responseExtra));
        } catch (\Exception $e) {
            \Logger::error("[gamedata.php] Error processing request" . \Logger::formatContext([
                "type" => $data['type'] ?? "",
                "error" => $e->getMessage(),
            ]));
            \Logger::phaseEnd("gamedata", [
                "status" => "error",
                "type" => $data['type'] ?? "",
                "elapsed_total_ms" => round((microtime(true) - $requestStart) * 1000, 2),
            ], "error");
            self::respond(500, false, "Internal Server Error", [
                "type" => $data['type'] ?? "",
            ]);
        }
    }

    private static function respond(int $statusCode, bool $ok, string $error = '', array $extra = []): void
    {
        if (PHP_SAPI !== 'cli' && !headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
        }
        http_response_code($statusCode);

        $payload = array_merge([
            'schema' => 'synth.gamedata.response.v1',
            'request_id' => class_exists('Logger') ? \Logger::getRequestId() : '',
            'ok' => $ok,
            'status' => $ok ? 'OK' : 'ERROR',
        ], $extra);

        if ($error !== '') {
            $payload['error'] = $error;
        }

        echo json_encode(
            $payload,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
        ) . PHP_EOL;
    }
}
