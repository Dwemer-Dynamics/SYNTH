<?php

require_once __DIR__ . '/../../lib/autoload.php';
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'management_request_guard.php';

if (!defined('SYNTH_NPC_MANAGER_NO_DISPATCH')) {
    ob_start();
}

$enginePath = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR;
\Synth\Bootstrap::set('ENGINE_PATH', $enginePath);

require_once $enginePath . 'lib' . DIRECTORY_SEPARATOR . 'runtime_bootstrap.php';
if (!defined('SYNTH_NPC_MANAGER_NO_DISPATCH')) {
    synthRuntimeBootstrap($enginePath, [
        'load_general_settings' => true,
        'load_stt_connector' => false,
        'load_tts_connector' => false,
        'load_player_name' => true,
        'load_narrator' => true,
    ]);
}

require_once $enginePath . 'lib/legacy_logger.php';
require_once $enginePath . 'managers/ContextManager/Native/utils_game_timestamp.php';
require_once $enginePath . 'managers/MessageHandler/Native/eventlog_helper.php';

function synthNpcManagerRespond(array $payload, int $status = 200): void
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function synthNpcManagerDao(): \Synth\Core\DbManager\Dao\NpcManagerDao
{
    return new \Synth\Core\DbManager\Dao\NpcManagerDao(\Synth\Bootstrap::db());
}

function synthNpcManagerFindNpc(array $input): array
{
    $id = intval($input['id'] ?? 0);
    if ($id <= 0) {
        throw new InvalidArgumentException('NPC id is required');
    }
    $row = synthNpcManagerDao()->npc($id);
    if (!is_array($row)) {
        throw new InvalidArgumentException('NPC not found');
    }
    return $row;
}

function synthNpcManagerList(): array
{
    $page = max(1, intval($_GET['page'] ?? 1));
    $limit = max(1, min(100, intval($_GET['limit'] ?? 40)));
    $offset = ($page - 1) * $limit;
    $search = trim((string)($_GET['search'] ?? ''));
    [$countRow, $rows] = synthNpcManagerDao()->npcPage($search, $limit, $offset);

    return [
        'npcs' => array_map(static function ($row) {
            return [
                'id' => intval($row['id'] ?? 0),
                'name' => trim((string)($row['npc_name'] ?? 'Unknown NPC')),
            ];
        }, (array)$rows),
        'pagination' => [
            'page' => $page,
            'limit' => $limit,
            'total' => intval($countRow['total'] ?? 0),
        ],
    ];
}

function synthNpcManagerEventRecipients($people): array
{
    $recipients = [];
    foreach (explode('|', trim((string)$people, '|')) as $recipient) {
        $recipient = trim((string)$recipient);
        if ($recipient !== '' && !in_array($recipient, $recipients, true)) {
            $recipients[] = $recipient;
        }
    }
    return $recipients;
}

function synthNpcManagerHistory(array $input): array
{
    $npc = synthNpcManagerFindNpc($input);
    $npcName = trim((string)($npc['npc_name'] ?? ''));
    $limit = max(1, min(100, intval($input['limit'] ?? 100)));
    $selectedEventType = trim((string)($input['event_type'] ?? ''));
    $hiddenEventTypes = synthGetPersistedEventLogHiddenTypes(\Synth\Bootstrap::db());
    // Keep NPC History aligned with the PHP Adventure Log's default narrative event list.
    $allowedEventTypes = [
        'im_alive',
        'chat',
        'infoaction',
        'rpg_lvlup',
        'rechat',
        'quest',
        'itemfound',
        'inputtext',
        'goodnight',
        'goodmorning',
        'death',
        'combatendmighty',
        'combatend',
        'lockpicked',
    ];
    $peopleWhere = synthBuildNpcEventLogPeopleWhereClause(\Synth\Bootstrap::db(), $npcName, 'a.people');
    $visibleWhere = synthBuildVisibleEventLogWhereClause(
        \Synth\Bootstrap::db(),
        $selectedEventType,
        $hiddenEventTypes
    );
    $rows = synthNpcManagerDao()->history($allowedEventTypes, $visibleWhere, $peopleWhere, $limit);
    $visibleTypesWhere = synthBuildVisibleEventLogWhereClause(\Synth\Bootstrap::db(), '', $hiddenEventTypes);
    $eventTypes = synthNpcManagerDao()->historyTypeCounts($allowedEventTypes, $visibleTypesWhere, $peopleWhere);

    $events = array_map(static function ($row) {
        $gamets = intval($row['gamets'] ?? 0);
        return [
            'rowid' => intval($row['rowid'] ?? 0),
            'type' => (string)($row['type'] ?? ''),
            'data' => (string)($row['data'] ?? ''),
            'recipients' => synthNpcManagerEventRecipients($row['people'] ?? ''),
            'gamets' => $gamets,
            'fallout_time' => $gamets > 0 ? convert_gamets2fallout_long_date2($gamets) : '',
            'local_time' => !empty($row['localts']) ? gmdate('d-m-Y H:i:s', intval($row['localts'])) : '',
            'localts' => intval($row['localts'] ?? 0),
            'ts' => intval($row['ts'] ?? 0),
            'manual_injection' => strtolower((string)($row['type'] ?? '')) === 'inputtext'
                && (string)($row['sess'] ?? '') === 'npc_editor',
        ];
    }, (array)$rows);

    $mergedEvents = $events;

    $eventTypeOptions = array_map(static function ($row) {
        return [
            'type' => (string)($row['type'] ?? ''),
            'total' => intval($row['total'] ?? 0),
        ];
    }, (array)$eventTypes);

    return [
        'npc' => ['id' => intval($npc['id'] ?? 0), 'name' => $npcName],
        'events' => $mergedEvents,
        'relationship_change_count' => 0,
        'filters' => [
            'selected_event_type' => $selectedEventType,
            'hidden_event_types' => $hiddenEventTypes,
            'event_types' => $eventTypeOptions,
        ],
    ];
}

function synthNpcManagerResolveEventRecipients(array $input, array $npc): array
{
    $ids = [intval($npc['id'] ?? 0)];
    $requestedIds = is_array($input['recipient_ids'] ?? null) ? $input['recipient_ids'] : [];
    foreach ($requestedIds as $requestedId) {
        $requestedId = intval($requestedId);
        if ($requestedId > 0 && !in_array($requestedId, $ids, true)) {
            $ids[] = $requestedId;
        }
    }
    if (count($ids) > 12) {
        throw new InvalidArgumentException('An event can include at most 12 NPCs');
    }

    $recipients = [];
    foreach ($ids as $id) {
        $row = $id === intval($npc['id'] ?? 0) ? $npc : synthNpcManagerFindNpc(['id' => $id]);
        $name = trim((string)($row['npc_name'] ?? ''));
        if ($name === '' || strpos($name, '|') !== false) {
            throw new InvalidArgumentException('One of the selected NPC names cannot be used for event routing');
        }
        $recipients[] = ['id' => intval($row['id'] ?? 0), 'name' => $name];
    }
    return $recipients;
}

function synthNpcManagerInjectEvent(array $input): array
{
    $npc = synthNpcManagerFindNpc($input);
    $eventText = trim((string)($input['event'] ?? ''));
    if (strlen($eventText) >= 2 && $eventText[0] === '(' && substr($eventText, -1) === ')') {
        $eventText = trim(substr($eventText, 1, -1));
    }
    if ($eventText === '') {
        throw new InvalidArgumentException('Event text is required');
    }
    $eventLength = function_exists('mb_strlen') ? mb_strlen($eventText, 'UTF-8') : strlen($eventText);
    if ($eventLength > 4000) {
        throw new InvalidArgumentException('Event text must be 4000 characters or fewer');
    }

    $recipients = synthNpcManagerResolveEventRecipients($input, $npc);
    $people = '|' . implode('|', array_column($recipients, 'name')) . '|';
    $rowId = synthNpcManagerDao()->insertEvent([
        'ts' => max(0, intval(DataLastKnownTS())) + 1,
        'gamets' => max(0, intval(DataLastKnownGameTS())),
        'type' => 'inputtext',
        'data' => '(' . $eventText . ')',
        'sess' => 'npc_editor',
        'localts' => time(),
        'people' => $people,
        'location' => '',
        'party' => '[]',
    ]);
    if ($rowId <= 0) {
        throw new RuntimeException('Event could not be injected');
    }

    return [
        'message' => 'Event injected for ' . implode(', ', array_column($recipients, 'name')) . '.',
        'rowid' => $rowId,
        'recipients' => $recipients,
    ];
}

function synthNpcManagerDeleteEvent(array $input): array
{
    $npc = synthNpcManagerFindNpc($input);
    $rowId = intval($input['rowid'] ?? 0);
    if ($rowId <= 0) {
        throw new InvalidArgumentException('Invalid event row');
    }

    $npcName = trim((string)($npc['npc_name'] ?? ''));
    $peopleWhere = synthBuildNpcEventLogPeopleWhereClause(\Synth\Bootstrap::db(), $npcName, 'a.people');
    $visibleWhere = synthBuildVisibleEventLogWhereClause(\Synth\Bootstrap::db());
    $event = synthNpcManagerDao()->visibleEvent($rowId, $visibleWhere, $peopleWhere);
    if (!$event) {
        throw new InvalidArgumentException('Event is not available in this NPC history');
    }

    $result = synthDeleteEventLogRow(\Synth\Bootstrap::db(), $rowId);
    if (empty($result['ok'])) {
        throw new RuntimeException((string)($result['message'] ?? 'Event could not be deleted'));
    }
    return ['message' => 'Event deleted.', 'rowid' => $rowId];
}

function synthNpcManagerReadCsrfToken(): string
{
    $token = synthManagementCsrfToken();
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    return $token;
}

/**
 * Validates same-origin, Content-Type, body size, JSON object structure, and CSRF token for POST mutations.
 *
 * @param array<string, mixed> $server
 * @param callable(mixed): bool|null $csrfValidator
 * @return array{ok: true, input: array<string, mixed>}|array{ok: false, status: int, error: string}
 */
function synthNpcManagerValidatePostRequest(array $server, string $rawBody, ?callable $csrfValidator = null): array
{
    $refusal = synthManagementRequestRefusal($server, 'browser', true);
    if ($refusal !== null) {
        return ['ok' => false, 'status' => 403, 'error' => $refusal];
    }
    $contentType = strtolower(trim(explode(';', (string)($server['CONTENT_TYPE'] ?? ''))[0]));
    if ($contentType !== 'application/json') {
        return ['ok' => false, 'status' => 415, 'error' => 'Send a JSON request.'];
    }
    if (strlen($rawBody) > 65536) {
        return ['ok' => false, 'status' => 413, 'error' => 'Request is too large.'];
    }
    $input = json_decode($rawBody, true, 16);
    if (!is_array($input) || array_is_list($input)) {
        return ['ok' => false, 'status' => 400, 'error' => 'Invalid JSON request'];
    }
    $token = $input['csrf_token'] ?? ($server['HTTP_X_CSRF_TOKEN'] ?? null);
    if ($csrfValidator !== null) {
        $valid = (bool)$csrfValidator($token);
    } else {
        $valid = synthManagementCsrfValid($token);
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
    }
    if (!$valid) {
        return ['ok' => false, 'status' => 403, 'error' => 'Reload the page and try again.'];
    }
    return ['ok' => true, 'input' => $input];
}

if (!defined('SYNTH_NPC_MANAGER_NO_DISPATCH')) {
    try {
        $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if ($method === 'GET') {
            $operation = strtolower(trim((string)($_GET['operation'] ?? '')));
            if ($operation === 'list') {
                synthNpcManagerRespond(['success' => true, 'csrf_token' => synthNpcManagerReadCsrfToken(), 'data' => synthNpcManagerList()]);
            }
            if ($operation === 'history') {
                synthNpcManagerRespond(['success' => true, 'csrf_token' => synthNpcManagerReadCsrfToken(), 'data' => synthNpcManagerHistory($_GET)]);
            }
            throw new InvalidArgumentException('Unsupported NPC manager operation');
        }
        if ($method !== 'POST') {
            header('Allow: GET, POST');
            synthNpcManagerRespond(['success' => false, 'error' => 'GET or POST is required'], 405);
        }
        $rawBody = (string)file_get_contents('php://input', false, null, 0, 65537);
        $checked = synthNpcManagerValidatePostRequest($_SERVER, $rawBody);
        if (!$checked['ok']) {
            synthNpcManagerRespond(['success' => false, 'error' => $checked['error']], $checked['status']);
        }
        $input = $checked['input'];
        $operation = strtolower(trim((string)($input['operation'] ?? '')));
        if ($operation === 'inject_event') {
            synthNpcManagerRespond(['success' => true, 'data' => synthNpcManagerInjectEvent($input)]);
        }
        if ($operation === 'delete_event') {
            synthNpcManagerRespond(['success' => true, 'data' => synthNpcManagerDeleteEvent($input)]);
        }
        throw new InvalidArgumentException('Unsupported NPC manager operation');
    } catch (InvalidArgumentException $error) {
        synthNpcManagerRespond(['success' => false, 'error' => $error->getMessage()], 400);
    } catch (Throwable $error) {
        Logger::error('SYNTH NPC manager API failed: ' . $error->getMessage());
        synthNpcManagerRespond(['success' => false, 'error' => 'Unable to process NPC manager request'], 500);
    }
}
