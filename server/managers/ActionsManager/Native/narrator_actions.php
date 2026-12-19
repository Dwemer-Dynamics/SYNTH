<?php

require_once __DIR__ . DIRECTORY_SEPARATOR . 'synth_command_payload.php';
require_once dirname(__DIR__, 3).'/lib' . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'game_plugins.php';
require_once dirname(__DIR__, 3).'/managers/MessageHandler/Native/synth_protocol_state.php';

function synthNarratorActionRequestIsActive(): bool
{
    $role=synth_protocol_owned_response_role();
    if ($role!==null) return $role==='narrator';
    if (!empty(\Synth\Bootstrap::config('DIRECT_NARRATOR_DIALOGUE'))) {
        return true;
    }

    $requestType = strtolower(trim(strval(\Synth\Bootstrap::gameRequest()[0] ?? '')));
    return in_array($requestType, ['narrator_inputtext', 'narration', 'narrator_welcome', 'narrator_quest_comment'], true);
}

function synthNarratorActionParameterArray(array $decodedAction): array
{
    $parameter = $decodedAction['parameter'] ?? null;
    if (is_array($parameter)) {
        return $parameter;
    }

    $parameterString = trim(strval($decodedAction['parameter_string'] ?? ''));
    if ($parameterString !== '' && $parameterString[0] === '{') {
        $decoded = json_decode($parameterString, true);
        if (is_array($decoded)) {
            return $decoded;
        }
    }

    if ($parameterString !== '') {
        return ['target' => $parameterString];
    }

    return [];
}

function synthNarratorPlayerName(): string
{
    $playerName = trim(strval(\Synth\Bootstrap::config('PLAYER_NAME') ?? ''));
    return $playerName !== '' ? $playerName : 'Player';
}

function synthNarratorTargetIsPlayer($target): bool
{
    $target = strtolower(trim(strval($target)));
    if ($target === '') {
        return false;
    }

    if (in_array($target, ['player', '#player_name#', 'me', 'sole survivor', 'vault dweller'], true)) {
        return true;
    }

    return $target === strtolower(synthNarratorPlayerName());
}

function synthNarratorNormalizeTarget($target, bool $defaultToPlayer = true): array
{
    $target = trim(strval($target));
    if (($target === '' && $defaultToPlayer) || synthNarratorTargetIsPlayer($target)) {
        return [
            'name' => synthNarratorPlayerName(),
            'refid' => '0x00000014',
            'is_player' => true,
        ];
    }

    return [
        'name' => $target,
        'refid' => '',
        'is_player' => false,
    ];
}

function synthNarratorClampAmount($value, int $default, int $maximum): int
{
    if (!is_numeric($value)) {
        return $default;
    }

    return max(1, min($maximum, intval(round(floatval($value)))));
}

function synthNarratorResolveItem(string $requestedName): ?array
{
    $requestedName = trim($requestedName);
    if ($requestedName === '' || !\Synth\Bootstrap::has('db')) {
        return null;
    }

    $db = \Synth\Bootstrap::db();
    try {
        $rows = \Synth\Core\DbManager\Dao\ItemDescriptionDao::current($db)->similarByName($requestedName);
    } catch (Throwable $e) {
        if (class_exists('Logger')) {
            Logger::warn('[narrator-actions] Item lookup failed: ' . $e->getMessage());
        }
        return null;
    }

    if (!is_array($rows) || count($rows) === 0) {
        return null;
    }

    $best = $rows[0];
    $exact = !empty($best['exact_match']);
    $score = floatval($best['score'] ?? 0);
    if (!$exact && $score < 0.30) {
        return null;
    }

    if (!$exact && isset($rows[1])) {
        $secondScore = floatval($rows[1]['score'] ?? 0);
        if ($secondScore > 0 && abs($score - $secondScore) < 0.03) {
            return null;
        }
    }

    $plugin = synthNormalizePluginName($best['plugin'] ?? '');
    $baseId = synthNormalizeLocalFormId($best['baseid'] ?? '');
    $stableKey = synthBuildStableFormReference($plugin, $baseId);
    $runtimeFormId = $stableKey !== ''
        ? synthResolveStableFormReferenceToRuntimeFormId($stableKey)
        : synthNormalizeRuntimeFormId($best['baseid'] ?? '');

    if ($runtimeFormId === null || $runtimeFormId === '') {
        return null;
    }

    return [
        'name' => trim(strval($best['name'] ?? $requestedName)),
        'plugin' => $plugin,
        'local_formid' => $baseId,
        'stable_key' => $stableKey,
        'runtime_formid' => '0x' . strtoupper($runtimeFormId),
    ];
}

function synthNarratorActionFailure(string $action, string $reason): void
{
    if (class_exists('Logger')) {
        Logger::warn('[narrator-actions] Rejected narrator action' . Logger::formatContext([
            'action' => $action,
            'reason' => $reason,
        ]));
    }

    if (function_exists('synth_buffer_command_response_line')) {
        $command = synthEncodeCommandAction('DebugNotification', [
            'message' => "Narrator action {$action} failed: {$reason}.",
        ]);
        synth_buffer_command_response_line('The Narrator', $command, [
            'message' => "Narrator action {$action} failed: {$reason}.",
        ]);
    }
}

function synthPrepareNarratorPluginAction(string $action, array $parameters): ?array
{
    $parameters['action_source'] = 'narrator';
    $parameters['authority'] = 'narrator';

    if ($action === 'ReadQuests') {
        return $parameters;
    }

    if ($action === 'SpawnCaps') {
        $target = synthNarratorNormalizeTarget($parameters['target'] ?? '', true);
        $parameters['target'] = $target['name'];
        if ($target['refid'] !== '') {
            $parameters['target_refid'] = $target['refid'];
        }
        $parameters['amount'] = synthNarratorClampAmount($parameters['amount'] ?? null, 1, 1000000);
        return $parameters;
    }

    if ($action === 'SpawnItem') {
        $item = synthNarratorResolveItem(trim(strval($parameters['item'] ?? '')));
        if ($item === null) {
            synthNarratorActionFailure($action, 'item could not be resolved uniquely from World Descriptions');
            return null;
        }

        $target = synthNarratorNormalizeTarget($parameters['target'] ?? '', true);
        $parameters['target'] = $target['name'];
        if ($target['refid'] !== '') {
            $parameters['target_refid'] = $target['refid'];
        }
        $parameters['item'] = $item['name'];
        $parameters['item_baseid'] = $item['runtime_formid'];
        $parameters['item_plugin'] = $item['plugin'];
        $parameters['item_stable_key'] = $item['stable_key'];
        $parameters['amount'] = synthNarratorClampAmount($parameters['amount'] ?? null, 1, 100);
        return $parameters;
    }

    if ($action === 'TeleportActor') {
        $destinationName = trim(strval($parameters['location'] ?? ($parameters['item'] ?? '')));
        $destination = function_exists('synthResolveLocationForTravelAction')
            ? synthResolveLocationForTravelAction($destinationName)
            : null;
        if (!is_array($destination)) {
            synthNarratorActionFailure($action, 'destination could not be resolved from synchronized locations');
            return null;
        }

        // A teleport is the player's fast travel to a discovered map marker (the game checks discovery and combat).
        $target = synthNarratorNormalizeTarget($parameters['target'] ?? '', true);
        if (!$target['is_player']) {
            synthNarratorActionFailure($action, 'only the player can fast travel');
            return null;
        }
        $parameters['target'] = $target['name'];
        if ($target['refid'] !== '') {
            $parameters['target_refid'] = $target['refid'];
        }
        $parameters['location'] = $destination['name'];
        $parameters['location_refid'] = $destination['formid_hex'];
        return $parameters;
    }

    if ($action === 'KillTarget') {
        $target = synthNarratorNormalizeTarget($parameters['target'] ?? '', false);
        if ($target['name'] === '') {
            synthNarratorActionFailure($action, 'target is required');
            return null;
        }
        $parameters['target'] = $target['name'];
        if ($target['refid'] !== '') {
            $parameters['target_refid'] = $target['refid'];
        }
        return $parameters;
    }

    return null;
}

function synthInvokeNarratorRolemasterInstruction(string $instruction): bool
{
    if (\Synth\Managers\ContextManager\Spectator::enabled(\Synth\Bootstrap::db())) return false;
    if (!function_exists('exec')) {
        return false;
    }

    $managerPath = realpath(dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'workers' . DIRECTORY_SEPARATOR . 'Legacy' . DIRECTORY_SEPARATOR . 'manager.php');
    if ($managerPath === false || !is_file($managerPath)) {
        return false;
    }

    $phpCandidates = [];
    $phpBinDir = rtrim(strval(defined('PHP_BINDIR') ? PHP_BINDIR : ''), "/\\");
    if ($phpBinDir !== '') {
        $phpCandidates[] = $phpBinDir . DIRECTORY_SEPARATOR . (stripos(PHP_OS, 'WIN') === 0 ? 'php.exe' : 'php');
    }

    $phpBinary = trim(strval(defined('PHP_BINARY') ? PHP_BINARY : ''));
    if ($phpBinary !== '' && strpos(strtolower(basename(str_replace('\\', '/', $phpBinary))), 'php') === 0) {
        $phpCandidates[] = $phpBinary;
    }
    $phpCandidates[] = stripos(PHP_OS, 'WIN') === 0 ? 'php.exe' : 'php';

    $attempts = [];
    foreach (array_values(array_unique($phpCandidates)) as $candidate) {
        if (\Synth\Managers\ContextManager\Spectator::enabled(\Synth\Bootstrap::db())) return false;
        $output = [];
        $returnCode = 0;
        $command = escapeshellarg($candidate) . ' ' . escapeshellarg($managerPath)
            . ' rolemaster instruction ' . escapeshellarg($instruction) . ' notify 2>&1';
        exec($command, $output, $returnCode);
        if ($returnCode === 0) {
            return true;
        }
        $attempts[] = 'php=' . $candidate . ' rc=' . $returnCode . ' output=' . implode(' || ', $output);
    }

    if (class_exists('Logger')) {
        Logger::error('[narrator-actions] Director rolemaster launch failed: ' . implode(' ### ', $attempts));
    }
    return false;
}

function synthExecuteNarratorDirectorCommand(array $parameters): bool
{
    $instruction = trim(strval($parameters['instruction'] ?? ($parameters['target'] ?? '')));
    if ($instruction === '') {
        synthNarratorActionFailure('DirectorCommand', 'instruction is required');
        return false;
    }

    if (!synthInvokeNarratorRolemasterInstruction($instruction)) {
        synthNarratorActionFailure('DirectorCommand', 'director service returned an error');
        return false;
    }

    if (\Synth\Bootstrap::has('db') && \Synth\Bootstrap::has('gameRequest') && is_object(\Synth\Bootstrap::db())) {
        (new \Synth\Core\DbManager\Dao\ActionOutputDao(\Synth\Bootstrap::db()))->recordIssued([
            'action' => 'DirectorCommand',
            'fullcall' => synthEncodeActionLine('The Narrator', 'DirectorCommand', $parameters),
            'actorname' => 'The Narrator',
            'ts' => \Synth\Bootstrap::gameRequest()[1] ?? time(),
            'gamets' => \Synth\Bootstrap::gameRequest()[2] ?? 0,
            'localts' => time(),
            'original' => $instruction,
        ]);
    }

    return true;
}

function synthPostProcessNarratorActions(array $actions): array
{
    if (!synthNarratorActionRequestIsActive()) {
        return $actions;
    }

    $processed = [];
    foreach ($actions as $key => $actionLine) {
        $decoded = synthDecodeActionLine(strval($actionLine));
        $action = trim(strval($decoded['action'] ?? ''));
        if ($action === '') {
            $processed[$key] = $actionLine;
            continue;
        }

        $parameters = synthNarratorActionParameterArray($decoded);
        $declared = \Synth\Managers\ActionsManager\ActionRegistry::find($action);
        // Bring NPC is the private narrator's alone (PrivateNarratorActions picks the NPC); this mode never sends it.
        if ($action === 'BringNpc') {
            continue;
        }
        if ($declared !== null && $declared->needsPlayerConfirm()) {
            // Cheat actions run only after the player's Yes (owner decision, 2026-12-08). A game that cannot ask the
            // player (v1, VR, no action.player_confirm) gets nothing, and the refusal is kept for the next turn.
            $admission = \Synth\Managers\ActionsManager\ActionResolver::admit($action,
                function_exists('synthGetNarratorRoleplayName') ? synthGetNarratorRoleplayName() : 'The Narrator');
            if (!$admission['admitted']) {
                continue;
            }
        }
        if ($action === 'DirectorCommand') {
            // Sent to the game as a confirmation; the server runs the director only on the confirming receipt
            // (synth_protocol_record_action_receipt).
            $instruction = trim(strval($parameters['instruction'] ?? ($parameters['target'] ?? '')));
            if ($instruction === '') {
                synthNarratorActionFailure('DirectorCommand', 'instruction is required');
                continue;
            }
            $processed[$key] = synthEncodeActionLine('The Narrator', 'DirectorCommand', ['instruction' => $instruction]);
            continue;
        }

        if (!in_array($action, ['ReadQuests', 'SpawnCaps', 'SpawnItem', 'TeleportActor', 'KillTarget'], true)) {
            $processed[$key] = $actionLine;
            continue;
        }

        $prepared = synthPrepareNarratorPluginAction($action, $parameters);
        if ($prepared === null) {
            continue;
        }

        $actor = trim(strval($decoded['actor'] ?? ''));
        if ($actor === '' || strcasecmp($actor, 'The Narrator') !== 0) {
            $actor = 'The Narrator';
        }
        $processed[$key] = synthEncodeActionLine($actor, $action, $prepared);
    }

    return $processed;
}
