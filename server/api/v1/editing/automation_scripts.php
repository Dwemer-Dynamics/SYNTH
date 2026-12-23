<?php

/**
 * The scripts and triggers of the Automations page (managers/AutomationManager).
 *
 * GET  edit/automation-scripts           what runs now, the triggers of the loaded playthrough and every saved script
 * GET  …/game                            whether the loaded game can run scripts, and why not
 * GET  …/words                           event types, place types, live readings and starters, for the page's forms
 * GET  …/script?name=                    one saved script with its program
 * GET  …/names?kind=npc|place&q=         up to 20 names for a pick list
 * POST …/stop, …/trigger, …/trigger/add, …/trigger/edit, …/starter, …/script/run, …/script/save, …/script/delete
 */

declare(strict_types=1);

use Synth\Core\Entities\System\AutomationFeed;
use Synth\Core\Entities\System\AutomationLibrary;
use Synth\Core\Entities\System\AutomationRun;
use Synth\Lib\LocalAccess;
use Synth\Lib\RequestBody;
use Synth\Managers\AutomationManager\AutomationGame;
use Synth\Managers\AutomationManager\ScriptLibrary;
use Synth\Managers\AutomationManager\Scripts;
use Synth\Managers\AutomationManager\ScriptStarters;
use Synth\Managers\AutomationManager\ScriptTriggers;
use Synth\Managers\AutomationManager\ScriptValidator;
use Synth\Managers\AutomationManager\TriggerFilter;
use Synth\Managers\ContextManager\AdventureJournal;
use Synth\Managers\LocationManager\LocationTags;

$reads = ['', 'game', 'words', 'script', 'names'];
$writes = ['stop', 'trigger', 'trigger/add', 'trigger/edit', 'starter', 'script/run', 'script/save', 'script/delete'];
$part = isset($route, $method) && preg_match('#\Aedit/automation-scripts(?:/(.+))?\z#', $route, $match) === 1 ? ($match[1] ?? '') : null;
if ($part === null || !in_array($part, [...$reads, ...$writes], true)) {
    http_response_code(404);
    return;
}

require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
if (PHP_SAPI !== 'cli' && synthManagementRequestRefusal($_SERVER, 'browser') !== null) {
    synthApiRefuse(403, 'Request not allowed', 'forbidden');
    return;
}
$write = in_array($part, $writes, true);
if (!in_array($method, $write ? ['POST'] : ['GET', 'HEAD'], true)) {
    header('Allow: ' . ($write ? 'POST' : 'GET, HEAD'));
    synthApiRefuse(405, 'Method not allowed', 'method_not_allowed');
    return;
}
$input = [];
if ($write) {
    if (!LocalAccess::allows($_SERVER, synthManagementConfiguredHosts())
        || synthManagementRequestRefusal($_SERVER, 'browser', true) !== null
        || ($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? '') !== 'edit-api') {
        synthApiRefuse(403, 'Request not allowed', 'forbidden');
        return;
    }
    // A whole script travels only to script/save.
    $limit = $part === 'script/save' ? 262144 : 16384;
    $status = RequestBody::refusalStatus($_SERVER, $limit);
    if ($status !== null) {
        synthApiRefuse($status, 'A bounded request body is required.', 'bad_length');
        return;
    }
    if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') {
        synthApiRefuse(415, 'The request body must be application/json.', 'bad_body');
        return;
    }
    RequestBody::limit($limit);
    $raw = RequestBody::read();
    $input = is_string($raw) ? json_decode($raw, true, 64) : null;
    if (!is_array($input) || ($input !== [] && array_is_list($input))) {
        synthApiRefuse(400, 'The request body must be a JSON object.', 'bad_body');
        return;
    }
}

/** Why no script can run, for the player; null for a game that is ready. */
$gameReason = static fn (AutomationGame|string $game): ?string => match ($game) {
    AutomationGame::NO_LOAD => 'No game is loaded. Load a save in Fallout 4, then try again.',
    AutomationGame::NOT_CONNECTED => 'Fallout 4 is not connected right now. Start the game and load a save, then try again.',
    AutomationGame::UNSUPPORTED => 'This version of the game plugin cannot run scripts. They need the current SYNTH plugin for Fallout 4; Fallout 4 VR cannot run them yet.',
    default => null,
};

/** A refusal in plain words: the field path a script's author needs ("filter: ", "program[0].actor: ") is dropped. */
$plain = static function (string $message): string {
    $text = (string) preg_replace('/\A[a-z_]+(?:\[\d+\])*(?:\.[a-z_]+(?:\[\d+\])*)*: /', '', $message);
    // A path after an earlier part of the sentence, as in "With the defaults: program[0].actor: …".
    $text = (string) preg_replace('/(?<=: )[a-z_]+(?:\[\d+\]|\.[a-z_]+)+: /', '', $text);

    return $text === $message ? $message : mb_strtoupper(mb_substr($text, 0, 1)) . mb_substr($text, 1);
};

/** What runs now, the triggers with game times and owners, and the saved scripts without their programs. */
$overview = static function (?string $playthrough): array {
    $scripts = AutomationLibrary::scripts();
    $owners = array_column($scripts, 'plugin', 'name');
    $journal = new AdventureJournal();
    $clock = static function (int|string|null $gamets) use ($journal): ?array {
        $time = explode(' ', $journal->dateTimeOf($gamets) ?? '');

        return count($time) === 2 ? ['date' => $time[0], 'time' => $time[1]] : null;
    };
    $triggers = $playthrough === null ? [] : array_map(static fn (array $trigger): array => array_merge($trigger, [
        'owner' => $trigger['plugin'] ?? 'player',
        'script_owner' => $owners[$trigger['script']] ?? null,
        'last_fired' => $clock($trigger['last_fired_gamets']),
        'history' => array_map(static fn (array $entry): array => $entry + ($clock($entry['gamets'] ?? null) ?? []), $trigger['history']),
    ]), ScriptTriggers::overview($playthrough));

    return [
        'playthrough' => $playthrough,
        'running' => $playthrough === null ? [] : array_map(Scripts::report(...), AutomationRun::active($playthrough)),
        'triggers' => $triggers,
        'scripts' => array_map(static fn (array $script): array => array_diff_key($script, ['program' => 1, 'hidden' => 1]), $scripts),
    ];
};

try {
    synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
    \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());
    $playthrough = Scripts::playthrough();
    // Saved scripts belong to no playthrough; everything else that is written does.
    if ($write && $playthrough === null && $part !== 'script/delete') {
        synthApiRefuse(409, 'No playthrough is active. Load a save first.', 'no_playthrough');
        return;
    }
    $names = $playthrough === null ? null : Scripts::names($playthrough);
    $text = static fn (string $key): string => is_string($_GET[$key] ?? null) ? trim($_GET[$key]) : '';
    $scriptName = is_string($input['name'] ?? null) ? $input['name'] : '';
    $id = is_string($input['id'] ?? null) ? $input['id'] : '';
    $result = match ($part) {
        '' => $overview($playthrough),
        'game' => ['reason' => $gameReason(AutomationGame::connect())],
        'words' => ['events' => TriggerFilter::eventTypes(), 'place_types' => LocationTags::TAGS,
            'reads' => [...ScriptValidator::READS, ...ScriptValidator::NPC_READS], 'starters' => ScriptStarters::list(),
            'values' => array_combine(TriggerFilter::EVENTS, array_map(TriggerFilter::values(...), TriggerFilter::EVENTS))],
        'script' => ['script' => array_diff_key(ScriptLibrary::show($text('name')), ['hidden' => 1])],
        'names' => ['names' => $text('q') === '' ? [] : array_values(array_unique(array_column($text('kind') === 'place'
            ? AutomationFeed::catalogPlaces($text('q'), 20)
            : ($playthrough === null ? [] : AutomationFeed::npcsNamed($playthrough, $text('q'), 20)), 'name')))],
        'stop' => Scripts::stop($playthrough, $id) ? [] : throw new InvalidArgumentException('That script is not running any more.'),
        'trigger' => match ($input['action'] ?? null) {
            'on', 'off' => (static function () use ($playthrough, $id, $input): array {
                ScriptTriggers::switchTo($playthrough, $id, $input['action'] === 'on');

                return [];
            })(),
            'remove' => ScriptTriggers::remove($playthrough, $id) ? [] : throw new InvalidArgumentException('That trigger is gone already.'),
            default => throw new InvalidArgumentException('Choose on, off or remove.'),
        },
        'trigger/add' => ScriptTriggers::add($playthrough, $names, $input['event'] ?? null, $input['filter'] ?? null, $input['script'] ?? null,
            $input['args'] ?? null, $input['once'] ?? false, $input['cooldown_minutes'] ?? 0),
        'trigger/edit' => ScriptTriggers::edit($playthrough, $names, $id, $input['filter'] ?? null, $input['args'] ?? null,
            $input['once'] ?? null, $input['cooldown_minutes'] ?? null),
        'starter' => ScriptStarters::add($playthrough, $names, $id, $input['args'] ?? null, $input),
        'script/run' => is_string($game = AutomationGame::connect()) ? throw new InvalidArgumentException((string) $gameReason($game))
            : Scripts::runSaved($game, $scriptName, $input['args'] ?? null, 'player:automations'),
        'script/save' => ScriptLibrary::save($names, $scriptName, $input['description'] ?? '', $input['params'] ?? [], $input['program'] ?? null,
            ($input['replace'] ?? false) === true),
        'script/delete' => ScriptLibrary::delete($scriptName) + ['runs_stopped' => $playthrough === null ? 0
            : AutomationRun::finishNamed($playthrough, $scriptName, 'its script was deleted')],
    };
    synthApiSend(200, ['schema' => 'synth.automation_scripts.v1', 'ok' => true] + $result);
} catch (InvalidArgumentException $error) {
    // The script editor keeps the path, so a mistake in a long script can be found.
    synthApiRefuse(400, $part === 'script/save' ? $error->getMessage() : $plain($error->getMessage()), 'refused');
} catch (Throwable $error) {
    \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'edit', 'Automation scripts request failed: ' . get_class($error));
    synthApiRefuse(500, 'Automations request failed.', 'request_failed');
}
