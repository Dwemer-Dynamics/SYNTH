<?php

declare(strict_types=1);

use Synth\Managers\GameRpc\ActiveQuests;
use Synth\Managers\GameRpc\GameNotConnectedException;
use Synth\Managers\GameRpc\GameRpcException;
use Synth\Managers\GameRpc\GameTimeoutException;
use Synth\Managers\GameRpc\RpcLoopback;

// GET /api/v1/quests/active[?session_id=...&playthrough_id=...]: the connected game's active quests, read live over game RPC
// (`quests.active`) for the local Active Quests view and narrator quest comments. Local only: a request from another address is
// refused before anything is read. Without session_id the one game bound to the channel is asked. 503 means no game (or a game
// that does not offer the read), 504 a game that did not answer in time; the body never carries internal detail.

$synthQuestsRemote = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
if (!in_array($synthQuestsRemote, ['127.0.0.1', '::1'], true)) {
    synthApiRefuse(403, 'Forbidden');
    return;
}

$synthQuestsParam = static function (string $name): ?string {
    $value = $_GET[$name] ?? null;
    if ($value === null) {
        return null;
    }

    return is_string($value) && $value !== '' && strlen($value) <= 128 ? $value : '';
};
$synthQuestsSession = $synthQuestsParam('session_id');
$synthQuestsPlaythrough = $synthQuestsParam('playthrough_id');
if ($synthQuestsSession === '' || $synthQuestsPlaythrough === '') {
    synthApiRefuse(400, 'Invalid parameters');
    return;
}
if ($synthQuestsSession === null) {
    $synthQuestsBound = RpcLoopback::boundSessions();
    if (count($synthQuestsBound) !== 1) {
        synthApiRefuse(count($synthQuestsBound) === 0 ? 503 : 400, count($synthQuestsBound) === 0 ? 'No game connected' : 'Name the session');
        return;
    }
    $synthQuestsSession = $synthQuestsBound[0];
}

try {
    $synthQuestsResult = ActiveQuests::live()->read($synthQuestsSession, $synthQuestsPlaythrough);
} catch (GameNotConnectedException) {
    synthApiRefuse(503, 'No game connected');
    return;
} catch (GameTimeoutException) {
    synthApiRefuse(504, 'The game did not answer in time');
    return;
} catch (GameRpcException) {
    synthApiRefuse(502, 'The game read failed');
    return;
}

synthApiSend(200, ['schema' => 'synth.quests.active.v1', 'ok' => true] + $synthQuestsResult);
