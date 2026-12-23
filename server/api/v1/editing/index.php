<?php

declare(strict_types=1);

/**
 * Serves /api/v1/edit: the generic edit API, in the shape of chevo's `api/v1/edit` (one self-describing surface a UI
 * or an MCP client builds on). EntityCatalog lists every entity; `config` (ConfigManager settings) keeps its own code
 * below, `api-badge` goes through ApiBadgeEditor, and every other entity through EntityEditor.
 *
 * Routes (`$route` is `edit` or `edit/...`):
 * - GET    /edit                         describes every entity.
 * - GET    /edit/{entity}/_schema        describes one entity.
 * - GET    /edit/{entity}                lists records (limit, offset, order, q, filter[column]);
 *                                        config takes `?scope=general` instead.
 * - POST   /edit/profile/import          creates a profile and its referenced connectors atomically.
 * - POST   /edit/{entity}                creates a record from a JSON object of column => value.
 * - GET    /edit/{entity}/{key...}       reads one record; a composite key uses one segment per key column.
 * - PATCH  /edit/{entity}/{key...}       changes the columns given in a JSON object.
 *                                        For profile, pass ?expected_revision= from the list or read result.
 *                                        A stale profile returns 409 stale_revision. Read it again before editing.
 *   Authored descriptions and biographies require expected_revision=absent on POST and the displayed revision on
 *   PATCH and DELETE. GET the collection with exact=1 and all key columns to check authored presence after a lost reply.
 * - DELETE /edit/{entity}/{key...}       deletes the record.
 * - GET    /edit/{kind}-connector/_setup describes what an llm, tts, stt or itt connector needs (ConnectorReadiness).
 * - GET    /edit/{kind}-connector/{id}/readiness
 *                                        says whether one saved connector is configured, incomplete or disabled.
 * - PUT    /edit/profile/{id}/default    makes the profile the default NPC or Narrator profile, from
 *                                        {"role": "npc"|"narrator"} (ProfileDefaults); returns the profile.
 * - GET    /edit/npc-profile-rule/preview[?rule={id}]
 *                                        what each rule catches and decides among stored NPCs; with rule, the NPCs that
 *                                        rule catches (at most 200) and the rules above it that take some.
 * - POST   /edit/npc-profile-rule/order  {"rules": [{"id", "priority"}, ...]} top first: priorities 10 apart in one
 *                                        transaction (409 stale_rules when the rules changed since they were read).
 * - GET    /edit/npc-profile-rule/apply-preview[?include_assigned=1]
 *                                        the NPCs Apply would change (at most 500), never locked ones.
 * - POST   /edit/npc-profile-rule/apply  {"items": [{"id", "profile_id", "expected_profile_id"}]}: sets each profile
 *                                        through the NPC save path unless locked or changed since; undo posts it back.
 * - POST   /edit/profile-starters/preview {}: each starter profile (status missing, current, upgradable or edited) with
 *                                        its changes, the default NPC profile it copies, the follower profile and the
 *                                        revision create and remove need (ProfileStarters).
 * - POST   /edit/profile-starters/create {"expected_revision"}: creates the missing starters, upgrades unedited older ones
 *                                        and sets FOLLOWER_PROFILE_ID to the Followers starter when it is None, in one
 *                                        transaction (409 stale_revision when anything changed since the preview).
 * - POST   /edit/profile-starters/remove {"expected_revision"}: deletes the starters (409 reference when an NPC, rule or
 *                                        the Narrator uses one) and sets FOLLOWER_PROFILE_ID back to None if it pointed there.
 * - GET    /edit/npc/{id}/profile-revisions
 *                                        the NPC's recorded profile changes, newest first (at most 30), the witness
 *                                        `revision`, the current profile, `locked` and the Update now state (`refresh`).
 * - POST   /edit/npc/{id}/profile-revisions
 *                                        {"revision_id", "expected_revision"}: puts back the profile from before that
 *                                        change (409 profile_locked or stale_revision; 404 revision_not_found).
 * - POST   /edit/npc/{id}/profile-refresh {}: asks the game to update the NPC's dynamic profile now (202; `woken` says
 *                                        whether the wake-up channel took the hint; 409 no_actor).
 * - POST   /edit/npc/{id}/travel {"action": "visit"|"teleport"|"return"}
 *                                        Visit, Bring here or Send back in the loaded game (NpcTravel): 200 {"state":
 *                                        done|blocked|no_return|full, "can_return"} or {"state": "unavailable"} when the
 *                                        game did not confirm (the move may or may not have happened; never retried);
 *                                        409 session_not_active, no_actor or game_paused.
 * - POST   /edit/npc/{id}/say {"text"}   Say a line (1 to 500 characters) in the loaded game: 200 {"state": sent|not_sent|
 *                                        unavailable}; a sent line is written once to the event log; 429 rate_limited;
 *                                        409 as for travel.
 *
 * A PATCH of an NPC records the change of its authored profile text in core_npc_profile_revision in the same transaction
 * (NpcProfileRevision). Send dynamic_profile_fields (a list, empty to inherit) instead of a full metadata column
 * to edit that override without replacing a newer portrait. Send private_thoughts_enabled (boolean, null to inherit)
 * or a template relationship_seed (object) without extended_data to preserve newer memory settings.
 * recollections_enabled and auto_greeting_enabled (boolean, null to inherit) work the same way.
 *
 * The NPC list also takes npc_own[]=recollections|auto_greeting (the NPC's own setting is on) and npc_created=1 (made with
 * Create Character, or added or imported here and not bound to a game actor).
 *
 * Deleting the default NPC or Narrator profile answers 409 default_profile. JSON columns return secret-named keys as ""
 * and keep the stored secret when a write leaves the key out or sends "" (EntityEditor).
 * For a submitted list with stored secrets, preserve its order and public fields. Each protected entry must
 * be distinguishable by public content. Ambiguous matches and changed lists return 400 invalid_value.
 *
 * Entity, column, order, filter, method and key are all checked against server-side allowlists (EntityCatalog and the
 * entity's mapping) before anything is read or written, and keys are converted to their column types. Every request
 * passes the dashboard's management guard (allowed host, same-origin). A POST, PATCH or DELETE on an EntityCatalog
 * entity also needs LocalAccess::allows() (a web-server login, or a loopback peer naming this machine) and the
 * header "X-Synth-Request: edit-api" with a JSON body, which no cross-site form can send. Config writes keep their
 * existing rules. Answers carry a fixed message and code, never exception text; failures log only the exception class.
 *
 * There is no rate limit or submission cap on these routes beyond the 1 MiB body limit; they are management routes
 * for this machine.
 */

require_once __DIR__ . '/../../../lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/RequestBody.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';
require_once dirname(__DIR__, 3) . '/managers/ConfigManager/ConfigManager.php';

use Synth\Core\DbManager\Editor\ApiBadgeEditor;
use Synth\Core\DbManager\Editor\ConnectorKeyBinding;
use Synth\Core\DbManager\Editor\ConnectorReadiness;
use Synth\Core\DbManager\Editor\EditError;
use Synth\Core\DbManager\Editor\EntityCatalog;
use Synth\Core\DbManager\Editor\EntityEditor;
use Synth\Managers\WorldKnowledgeManager\NpcKnowledgeTags;
use Synth\Core\DbManager\Editor\ProfileDefaults;
use Synth\Core\Entities\System\Npc;
use Synth\Core\Entities\System\NpcProfileRefreshRequest;
use Synth\Core\Entities\System\NpcProfileRevision;
use Synth\Managers\CharacterManager\ProfileRefresh;
use Synth\Managers\Diary\NpcDiarySettings;
use Synth\Managers\ConfigManager\ConfigManager;
use Synth\Managers\ConfigManager\RuntimeLaneSettings;
use Synth\Managers\ConfigManager\WebSettings;

if (!function_exists('synthEditServeEntity')) {
/**
 * Serves one request on an EntityCatalog entity other than config. $parts are the decoded segments after /edit.
 *
 * @param list<string> $parts
 */
function synthEditServeEntity(array $parts, string $method, string $route): void
{
    $entityName = $parts[0];
    $key = array_slice($parts, 1);
    $answerMethods = static function (array $allowed) use ($method): bool {
        if (in_array($method, $allowed, true)) {
            return true;
        }
        header('Allow: ' . implode(', ', $allowed));
        synthApiRefuse(405, 'Method not allowed');

        return false;
    };

    try {
        // Starter profiles (ProfileStarters): POST preview reads; create and remove write in one transaction. All three
        // take the same write gate as every other edit API write. profile-starters is not an entity, so it shadows none.
        if ($entityName === 'profile-starters') {
            if (count($key) !== 1 || !in_array($key[0], ['preview', 'create', 'remove'], true)) {
                throw EditError::notFound('Route not found');
            }
            if (!$answerMethods(['POST'])) {
                return;
            }
            if (PHP_SAPI !== 'cli' && (
                !\Synth\Lib\LocalAccess::allows($_SERVER, synthManagementConfiguredHosts())
                || synthManagementRequestRefusal($_SERVER, 'browser', true) !== null
                || ($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? '') !== 'edit-api'
            )) {
                synthApiRefuse(403, 'Request not allowed', 'forbidden');
                return;
            }
            if ($_GET !== []) {
                throw EditError::invalid('This route accepts no query parameters.', 'unknown_parameter');
            }
            $values = synthEditReadBody();
            if ($values === null) {
                return;
            }
            synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
            \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());
            $starters = new \Synth\Managers\NpcRegistration\ProfileStarters(\Synth\Core\DbManager\Database::getEntityManager()->getConnection());
            header('Cache-Control: no-store');
            synthApiSend(200, ['ok' => true] + match ($key[0]) {
                'preview' => $starters->preview($values),
                'create' => $starters->create($values),
                'remove' => $starters->remove($values),
            });
            return;
        }

        if (!EntityCatalog::has($entityName)) {
            throw EditError::notFound('Unknown entity', 'unknown_entity');
        }
        $isKeys = $entityName === EntityCatalog::API_BADGE;

        if ($key === ['_schema']) {
            if ($answerMethods(['GET', 'HEAD'])) {
                $entity = $isKeys ? ApiBadgeEditor::describe() : (new EntityEditor())->describe($entityName);
                synthApiSend(200, ['ok' => true, 'entity' => $entity]
                    + ($entityName === 'profile' ? ['profile_references' => '1.1'] : []));
            }
            return;
        }

        // Connector setup (/edit/{connector}/_setup) and readiness (/edit/{connector}/{id}/readiness), for
        // EntityCatalog::CONNECTORS only. Both answer from stored data: no provider request, no secret in the answer.
        if (in_array($entityName, EntityCatalog::CONNECTORS, true)
            && ($key === ['_setup'] || (count($key) === 2 && $key[1] === 'readiness'))) {
            if (!$answerMethods(['GET', 'HEAD'])) {
                return;
            }
            if ($_GET !== []) {
                throw EditError::invalid('Connector setup and readiness accept no query parameters.', 'unknown_parameter');
            }
            $id = null;
            if ($key !== ['_setup']) {
                if (preg_match('/^[1-9][0-9]{0,9}$/D', $key[0]) !== 1 || (int) $key[0] > 2147483647) {
                    throw EditError::invalid('A connector is named by its numeric id.', 'invalid_key');
                }
                $id = (int) $key[0];
            }
            synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
            \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());
            $type = (string) ConnectorReadiness::typeOf($entityName);
            $readiness = ConnectorReadiness::createDefault(
                \Synth\Core\DbManager\Database::getEntityManager()->getConnection(),
                new \Synth\Core\DbManager\Dao\ApiBadgeDao(\Synth\Bootstrap::db())
            );
            $answer = ['ok' => true, 'entity' => $entityName];
            if ($id !== null) {
                $answer['connector'] = $readiness->inspect($type, $id);
            }
            header('Cache-Control: no-store');
            synthApiSend(200, $answer + $readiness->setup($type));
            return;
        }
        if (in_array($entityName, EntityCatalog::CONNECTORS, true) && (($key[0] ?? null) === '_setup' || ($key[1] ?? null) === 'readiness')) {
            throw EditError::notFound('Route not found');
        }

        // Key binding (/edit/{connector}/{id}/key): the one writer of the server-set key columns (ConnectorKeyBinding).
        // It takes the same write gate as every other edit API write.
        if (in_array($entityName, EntityCatalog::CONNECTORS, true) && count($key) === 2 && $key[1] === 'key') {
            if (!$answerMethods(['PUT'])) {
                return;
            }
            if (PHP_SAPI !== 'cli' && (
                !\Synth\Lib\LocalAccess::allows($_SERVER, synthManagementConfiguredHosts())
                || synthManagementRequestRefusal($_SERVER, 'browser', true) !== null
                || ($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? '') !== 'edit-api'
            )) {
                synthApiRefuse(403, 'Request not allowed', 'forbidden');
                return;
            }
            if ($_GET !== []) {
                throw EditError::invalid('A key binding accepts no query parameters.', 'unknown_parameter');
            }
            if (preg_match('/^[1-9][0-9]{0,9}$/D', $key[0]) !== 1 || (int) $key[0] > 2147483647) {
                throw EditError::invalid('A connector is named by its numeric id.', 'invalid_key');
            }
            $values = synthEditReadBody();
            if ($values === null) {
                return;
            }
            if (array_keys($values) !== ['key']) {
                throw EditError::invalid('A key binding is a JSON object holding only "key".', 'unknown_column');
            }
            synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
            \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());
            $binding = new ConnectorKeyBinding(
                \Synth\Core\DbManager\Database::getEntityManager()->getConnection(),
                new \Synth\Core\DbManager\Dao\ApiBadgeDao(\Synth\Bootstrap::db())
            );
            $bound = $binding->bind((string) ConnectorReadiness::typeOf($entityName), (int) $key[0], $values['key']);
            synthApiSend(200, ['ok' => true, 'id' => (int) $key[0], 'key' => $bound]);
            return;
        }

        // Default move (/edit/profile/{id}/default): the one writer of the server-set default flags (ProfileDefaults).
        // It takes the same write gate as every other edit API write.
        if ($entityName === 'profile' && count($key) === 2 && $key[1] === 'default') {
            if (!$answerMethods(['PUT'])) {
                return;
            }
            if (PHP_SAPI !== 'cli' && (
                !\Synth\Lib\LocalAccess::allows($_SERVER, synthManagementConfiguredHosts())
                || synthManagementRequestRefusal($_SERVER, 'browser', true) !== null
                || ($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? '') !== 'edit-api'
            )) {
                synthApiRefuse(403, 'Request not allowed', 'forbidden');
                return;
            }
            if ($_GET !== []) {
                throw EditError::invalid('A default move accepts no query parameters.', 'unknown_parameter');
            }
            if (preg_match('/^[1-9][0-9]{0,9}$/D', $key[0]) !== 1 || (int) $key[0] > 2147483647) {
                throw EditError::invalid('A profile is named by its numeric id.', 'invalid_key');
            }
            $values = synthEditReadBody();
            if ($values === null) {
                return;
            }
            if (array_keys($values) !== ['role']) {
                throw EditError::invalid('A default move is a JSON object holding only "role".', 'unknown_column');
            }
            synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
            \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());
            $connection = \Synth\Core\DbManager\Database::getEntityManager()->getConnection();
            (new ProfileDefaults($connection))->make((int) $key[0], $values['role']);
            synthApiSend(200, ['ok' => true, 'item' => (new EntityEditor($connection))->read('profile', [$key[0]])]);
            return;
        }

        // Profile rules ladder (NpcProfileRuleLadder): GET preview and apply-preview read; POST order and apply write and
        // take the same write gate as every other edit API write. Rule IDs are numeric, so these names never shadow a rule.
        if ($entityName === 'npc-profile-rule' && count($key) === 1 && in_array($key[0], ['preview', 'apply-preview', 'order', 'apply'], true)) {
            $writes = in_array($key[0], ['order', 'apply'], true);
            if (!$answerMethods($writes ? ['POST'] : ['GET', 'HEAD'])) {
                return;
            }
            $query = $_GET;
            $values = [];
            if ($writes) {
                if (PHP_SAPI !== 'cli' && (
                    !\Synth\Lib\LocalAccess::allows($_SERVER, synthManagementConfiguredHosts())
                    || synthManagementRequestRefusal($_SERVER, 'browser', true) !== null
                    || ($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? '') !== 'edit-api'
                )) {
                    synthApiRefuse(403, 'Request not allowed', 'forbidden');
                    return;
                }
                if ($query !== []) {
                    throw EditError::invalid('This route accepts no query parameters.', 'unknown_parameter');
                }
                $values = synthEditReadBody();
                if ($values === null) {
                    return;
                }
            } elseif (array_diff(array_keys($query), [$key[0] === 'preview' ? 'rule' : 'include_assigned']) !== []) {
                throw EditError::invalid('Unknown query parameter.', 'unknown_parameter');
            }
            $ruleId = null;
            if (isset($query['rule'])) {
                if (!is_string($query['rule']) || preg_match('/^[1-9][0-9]{0,9}$/D', $query['rule']) !== 1 || (int) $query['rule'] > 2147483647) {
                    throw EditError::invalid('A rule is named by its numeric id.', 'invalid_key');
                }
                $ruleId = (int) $query['rule'];
            }
            $includeAssigned = $query['include_assigned'] ?? '0';
            if (!in_array($includeAssigned, ['0', '1'], true)) {
                throw EditError::invalid('include_assigned is 0 or 1.', 'invalid_value');
            }
            synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
            \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());
            $ladder = new \Synth\Managers\NpcRegistration\NpcProfileRuleLadder();
            header('Cache-Control: no-store');
            synthApiSend(200, ['ok' => true] + match ($key[0]) {
                'preview' => $ladder->preview($ruleId),
                'apply-preview' => $ladder->applyPreview($includeAssigned === '1'),
                'order' => $ladder->order($values),
                'apply' => $ladder->apply($values),
            });
            return;
        }

        if ($entityName === 'npc' && count($key) === 2 && $key[1] === 'observations') {
            if (!$answerMethods(['GET', 'HEAD'])) return;
            if (preg_match('/^[1-9][0-9]{0,9}$/D', $key[0]) !== 1 || (int) $key[0] > 2147483647) {
                throw EditError::invalid('An NPC is named by its numeric id.', 'invalid_key');
            }
            if ($_GET !== []) throw EditError::invalid('This route accepts no query parameters.', 'unknown_parameter');
            header('Cache-Control: no-store');
            synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
            \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());
            $data = \Synth\Managers\CharacterManager\NpcObservations::read((int) $key[0]);
            synthApiSend(200, ['ok' => true, 'observation' => $data]);
            return;
        }

        // NPC profile history and Update now (P13b): GET profile-revisions lists the recorded changes and the Update now
        // state, POST profile-revisions puts back the profile from before one change, POST profile-refresh asks the game
        // to update the dynamic profile now. They take the same write gate as every other edit API write.
        if ($entityName === 'npc' && count($key) === 2 && in_array($key[1], ['profile-revisions', 'profile-refresh'], true)) {
            $revisions = $key[1] === 'profile-revisions';
            if (!$answerMethods($revisions ? ['GET', 'HEAD', 'POST'] : ['POST'])) {
                return;
            }
            if (preg_match('/^[1-9][0-9]{0,9}$/D', $key[0]) !== 1 || (int) $key[0] > 2147483647) {
                throw EditError::invalid('An NPC is named by its numeric id.', 'invalid_key');
            }
            if ($_GET !== []) {
                throw EditError::invalid('This route accepts no query parameters.', 'unknown_parameter');
            }
            $values = [];
            if ($method === 'POST') {
                if (PHP_SAPI !== 'cli' && (
                    !\Synth\Lib\LocalAccess::allows($_SERVER, synthManagementConfiguredHosts())
                    || synthManagementRequestRefusal($_SERVER, 'browser', true) !== null
                    || ($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? '') !== 'edit-api'
                )) {
                    synthApiRefuse(403, 'Request not allowed', 'forbidden');
                    return;
                }
                $values = synthEditReadBody();
                if ($values === null) {
                    return;
                }
            }
            synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
            \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());
            $npcId = (int) $key[0];
            header('Cache-Control: no-store');
            if ($method !== 'POST') {
                $history = NpcProfileRevision::history($npcId);
                if ($history === null) {
                    throw EditError::notFound('No record has this key.', 'record_not_found');
                }
                $refresh = NpcProfileRefreshRequest::forNpc($npcId);
                $iso = static fn (?\DateTimeInterface $at): ?string => $at?->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
                synthApiSend(200, ['ok' => true] + $history + ['refresh' => $refresh === null ? null
                    : ['requested_at' => $iso($refresh['requested_at']), 'sent_at' => $iso($refresh['sent_at'])]]);
                return;
            }
            if (!$revisions) {
                if ($values !== []) {
                    throw EditError::invalid('Update now takes an empty JSON object.', 'unknown_column');
                }
                try {
                    $woken = ProfileRefresh::request($npcId);
                } catch (\DomainException $refused) {
                    throw $refused->getMessage() === 'no_actor'
                        ? EditError::conflict('The game has not registered this NPC yet.', 'no_actor')
                        : EditError::notFound('No record has this key.', 'record_not_found');
                }
                synthApiSend(202, ['ok' => true, 'npc_id' => $npcId, 'woken' => $woken]);
                return;
            }
            $names = array_keys($values);
            sort($names);
            if ($names !== ['expected_revision', 'revision_id'] || !is_int($values['revision_id']) || $values['revision_id'] < 1
                || !is_int($values['expected_revision']) || $values['expected_revision'] < 0) {
                throw EditError::invalid('A revert is {"revision_id": <id>, "expected_revision": <revision>}.', 'bad_body');
            }
            $reverted = NpcProfileRevision::revert($npcId, $values['revision_id'], $values['expected_revision']);
            match ($reverted['outcome']) {
                'not_found' => throw EditError::notFound('No record has this key.', 'record_not_found'),
                'no_revision' => throw EditError::notFound('This NPC has no such recorded change.', 'revision_not_found'),
                'locked' => throw EditError::conflict('Unlock the NPC profile before reverting it.', 'profile_locked'),
                'stale' => throw EditError::conflict('The profile changed since the list was read. Read it again.', 'stale_revision'),
                default => null,
            };
            synthApiSend(200, ['ok' => true, 'changed' => $reverted['outcome'] === 'reverted', 'revision' => $reverted['revision']]);
            return;
        }

        // NPC editor game actions (managers/ContextManager/NpcTravel): POST travel moves in the loaded game, POST say hands it
        // one line. They take the same write gate as every other edit API write and answer only fixed states.
        if ($entityName === 'npc' && count($key) === 2 && in_array($key[1], ['travel', 'say'], true)) {
            if (!$answerMethods(['POST'])) {
                return;
            }
            if (preg_match('/^[1-9][0-9]{0,9}$/D', $key[0]) !== 1 || (int) $key[0] > 2147483647) {
                throw EditError::invalid('An NPC is named by its numeric id.', 'invalid_key');
            }
            if ($_GET !== []) {
                throw EditError::invalid('This route accepts no query parameters.', 'unknown_parameter');
            }
            if (PHP_SAPI !== 'cli' && (
                !\Synth\Lib\LocalAccess::allows($_SERVER, synthManagementConfiguredHosts())
                || synthManagementRequestRefusal($_SERVER, 'browser', true) !== null
                || ($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? '') !== 'edit-api'
            )) {
                synthApiRefuse(403, 'Request not allowed', 'forbidden');
                return;
            }
            $values = synthEditReadBody();
            if ($values === null) {
                return;
            }
            header('Cache-Control: no-store');
            $field = $key[1] === 'travel' ? 'action' : 'text';
            if (array_keys($values) !== [$field] || !is_string($values[$field])) {
                throw EditError::invalid($field === 'action' ? 'A move is {"action": "visit"|"teleport"|"return"}.'
                    : 'A line is {"text": "..."} of 1 to 500 characters.', 'bad_body');
            }
            synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
            \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());
            try {
                $actions = \Synth\Managers\ContextManager\NpcTravel::createDefault();
                $answer = $field === 'action' ? $actions->travel((int) $key[0], $values['action'])
                    : $actions->say((int) $key[0], $values['text']);
            } catch (\InvalidArgumentException) {
                throw EditError::invalid($field === 'action' ? 'Unknown move.' : 'A line is 1 to 500 characters.', 'bad_body');
            }
            $state = $answer['state'];
            match ($state) {
                'inactive' => throw EditError::conflict('No loaded game is connected for this session. Load the game and try again.',
                    'session_not_active'),
                'no_actor' => throw EditError::conflict('This NPC is not in the loaded playthrough.', 'no_actor'),
                'paused' => throw EditError::conflict('The game is paused or in a menu.', 'game_paused'),
                default => null,
            };
            if ($state === 'rate_limited') {
                synthApiRefuse(429, 'Wait a few seconds before the next line.', 'rate_limited');
                return;
            }
            if ($state === 'unavailable') {
                \Synth\Lib\Logger::log(\Synth\Lib\Logger::WARN, 'edit', 'npc ' . $key[1] . ' unavailable: '
                    . preg_replace('/[^A-Za-z0-9_]/', '', (string) ($answer['reason'] ?? 'unknown')));
                $answer = ['state' => 'unavailable'];
            }
            synthApiSend(200, ['ok' => true, 'npc_id' => (int) $key[0]] + $answer);
            return;
        }

        $importProfile = $entityName === 'profile' && $key === ['import'];
        if ($importProfile && !$answerMethods(['POST'])) {
            return;
        }
        if (!$importProfile && !$answerMethods($key === [] ? ['GET', 'HEAD', 'POST'] : ['GET', 'HEAD', 'PATCH', 'DELETE'])) {
            return;
        }

        $values = [];
        if (!in_array($method, ['GET', 'HEAD'], true)) {
            if (PHP_SAPI !== 'cli' && (
                !\Synth\Lib\LocalAccess::allows($_SERVER, synthManagementConfiguredHosts())
                || synthManagementRequestRefusal($_SERVER, 'browser', true) !== null
                || ($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? '') !== 'edit-api'
            )) {
                synthApiRefuse(403, 'Request not allowed', 'forbidden');
                return;
            }
            if ($method !== 'DELETE') {
                $values = synthEditReadBody($importProfile, in_array($entityName, ['profile', 'llm-connector', 'tts-connector'], true), $entityName === 'npc');
                if ($values === null) {
                    return;
                }
            }
        }

        synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
        \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());
        $query = $_GET;

        if ($isKeys) {
            $keys = new ApiBadgeEditor(new \Synth\Core\DbManager\Dao\ApiBadgeDao(\Synth\Bootstrap::db()));
            if ($key !== [] && count($key) !== 2) {
                throw EditError::invalid('An API key is named /shared/<uuid> or /local/<id>.', 'invalid_key');
            }
            if ($key === []) {
                if ($method === 'POST') {
                    synthApiSend(201, ['ok' => true, 'item' => $keys->create($values)]);
                } else {
                    synthApiSend(200, ['ok' => true, 'entity' => $entityName] + $keys->list($query));
                }
            } elseif ($method === 'PATCH') {
                synthApiSend(200, ['ok' => true, 'item' => $keys->update($key[0], $key[1], $values)]);
            } elseif ($method === 'DELETE') {
                $keys->delete($key[0], $key[1], $query);
                synthApiSend(200, ['ok' => true, 'deleted' => true]);
            } else {
                synthApiSend(200, ['ok' => true, 'item' => $keys->read($key[0], $key[1])]);
            }
            return;
        }

        if ($entityName === 'chat-mode' && $key === ['selection']) {
            if (!$answerMethods(['GET', 'HEAD', 'PATCH'])) {
                return;
            }
            if ($query !== []) {
                throw EditError::invalid('Selection accepts no query parameters.', 'unknown_parameter');
            }
            if ($method === 'PATCH') {
                if (array_keys($values) !== ['key'] || !is_string($values['key'])) {
                    throw EditError::invalid('Choose a chat mode.', 'bad_body');
                }
                try {
                    \Synth\Managers\CharacterManager\ChatModes::select(\Synth\Managers\ConfigManager\ConfigManager::shared(), $values['key']);
                } catch (\DomainException) {
                    throw EditError::invalid('This chat mode no longer exists.', 'unknown_chat_mode');
                }
            }
            synthApiSend(200, ['ok' => true] + \Synth\Managers\CharacterManager\ChatModes::state());
            return;
        }

        $editor = EntityEditor::createDefault();
        // Earlier editors reject this extra field before writing an import or profile.
        if ($entityName === 'profile' && in_array($method, ['POST', 'PATCH'], true)
            && array_key_exists('_profile_references', $values)) {
            if ($values['_profile_references'] !== '1.1') {
                throw EditError::invalid('Unsupported profile references.', 'bad_body');
            }
            unset($values['_profile_references']);
        }
        // Bind the browser's copy request to the assigned ID without persisting transport fields.
        if ($entityName === 'profile' && $method === 'POST' && ($importProfile || $key === [])
            && array_key_exists('_copy_request', $values)) {
            $request = $values['_copy_request'];
            if (!is_string($request) || !preg_match('/^[a-f0-9]{32}$/D', $request)) {
                throw EditError::invalid('Invalid profile copy request.', 'invalid_value');
            }
            unset($values['_copy_request']);
            if ($query !== []) {
                throw EditError::invalid('Profile copies accept no query parameters.', 'unknown_parameter');
            }
            $copy = $importProfile ? $editor->importProfile($values) : ['item' => $editor->create($entityName, $values)];
            synthApiSend(201, ['ok' => true, 'copy_request' => $request, 'copy_id' => $copy['item']['id']] + $copy);
            return;
        }
        if ($importProfile) {
            if ($query !== []) {
                throw EditError::invalid('Profile import accepts no query parameters.', 'unknown_parameter');
            }
            synthApiSend(201, ['ok' => true] + $editor->importProfile($values));
            return;
        }
        $library = in_array($entityName, EntityEditor::LIBRARY, true);
        // Route the exclusive diary operation before creation or any other NPC field handler.
        if ($entityName === 'npc' && array_intersect(array_keys($values), [
            'diary_overrides', 'expected_profile_id', 'expected_profile_revision',
        ])) {
            if ($method !== 'PATCH' || $query !== [] || !preg_match('#^edit/npc/([1-9][0-9]{0,9})$#D', $route, $match)
                || (int) $match[1] > 2147483647) {
                throw EditError::invalid('Use one saved NPC ID without query parameters.', 'invalid_key');
            }
            synthApiSend(200, ['ok' => true] + NpcDiarySettings::edit((int) $match[1], $values));
            return;
        }
        if ($library && $key === [] && $method === 'POST') {
            if ($query !== ['expected_revision' => 'absent']) {
                throw EditError::invalid('Create requires expected_revision=absent.', 'invalid_revision');
            }
            synthApiSend(201, ['ok' => true, 'changed' => true, 'item' => $editor->create($entityName, $values)]);
            return;
        }
        if ($library && $key === [] && array_key_exists('exact', $query)) {
            $columns = $editor->keyColumns($entityName);
            if ($query['exact'] !== '1' || count($query) !== count($columns) + 1) {
                throw EditError::invalid('Supply the exact authored key.', 'invalid_key');
            }
            $item = $editor->libraryRow($entityName, array_map(static fn ($column) => $query[$column] ?? null, $columns));
            $answer = ['ok' => true, 'absent' => $item === null, 'item' => $item];
            if ($item === null && $entityName === 'npc-biography-template-custom') {
                $answer['insert_name'] = $editor->biographyInsertName($query['npc_name']);
            }
            synthApiSend(200, $answer);
            return;
        }
        if ($key === []) {
            if ($method === 'POST') {
                $item = $editor->create($entityName, $values);
                synthApiSend(201, ['ok' => true, 'item' => $entityName === 'npc' ? NpcKnowledgeTags::editorRow($item) : $item]);
            } else {
                synthApiSend(200, ['ok' => true, 'entity' => $entityName] + $editor->list($entityName, $query));
            }
            return;
        }
        $revision = null;
        // Profile and Library writes use the revision displayed by the editor.
        if (($entityName === 'profile' || $library) && in_array($method, ['PATCH', 'DELETE'], true)
            && is_string($query['expected_revision'] ?? null)) {
            $revision = $query['expected_revision'];
            unset($query['expected_revision']);
        }
        if ($query !== []) {
            throw EditError::invalid('A single record accepts no query parameters.', 'unknown_parameter');
        }
        if ($method === 'PATCH' && $entityName === 'npc' && preg_match('/^[1-9][0-9]{0,9}$/D', $key[0] ?? '') === 1 && (int) $key[0] <= 2147483647) {
            // An NPC edit records what it changed in the NPC's profile history, in the same transaction.
            $item = \Synth\Managers\ExtensionManager\CommittedEvents::editNpc((int) $key[0], static function () use ($editor, $key, $values): array {
                $thoughts = array_key_exists('private_thoughts_enabled', $values);
                $seed = array_key_exists('relationship_seed', $values);
                if ($thoughts || $seed) {
                    if (count($key) !== 1 || array_key_exists('extended_data', $values)
                        || ($thoughts && $values['private_thoughts_enabled'] !== null && !is_bool($values['private_thoughts_enabled']))
                        || ($seed && (!is_array($values['relationship_seed']) || array_is_list($values['relationship_seed'])))) {
                        throw EditError::invalid('Send a boolean or null for private thoughts or a relationship object without extended data.', 'invalid_value');
                    }
                    if ($thoughts && !Npc::setPrivateThoughts((int) $key[0], $values['private_thoughts_enabled'])) {
                        $editor->read('npc', $key); // Missing rows retain the usual 404.
                        throw EditError::conflict('NPC extended data is not an object.', 'invalid_extended_data');
                    }
                    if ($seed && !Npc::setRelationshipSeed((int) $key[0], $values['relationship_seed'])) {
                        $editor->read('npc', $key);
                        throw EditError::conflict('NPC extended data is not an object.', 'invalid_extended_data');
                    }
                    unset($values['private_thoughts_enabled'], $values['relationship_seed']);
                    if ($values === []) {
                        return $editor->read('npc', $key);
                    }
                }
                foreach (['recollections_enabled' => 'middle_term_enabled', 'auto_greeting_enabled' => 'salutation_after_a_while'] as $field => $stored) {
                    if (!array_key_exists($field, $values)) {
                        continue;
                    }
                    if (count($key) !== 1 || array_key_exists('extended_data', $values)
                        || ($values[$field] !== null && !is_bool($values[$field]))) {
                        throw EditError::invalid('Send a boolean or null for ' . $field . ' without extended data.', 'invalid_value');
                    }
                    if (!Npc::setOwnSwitch((int) $key[0], $stored, $values[$field])) {
                        $editor->read('npc', $key);
                        throw EditError::conflict('NPC extended data is not an object.', 'invalid_extended_data');
                    }
                    unset($values[$field]);
                    if ($values === []) {
                        return $editor->read('npc', $key);
                    }
                }
                if (array_key_exists('dynamic_profile_fields', $values)) {
                    $fields = $values['dynamic_profile_fields'];
                    $allowed = ['personality', 'occupation', 'skills', 'speechstyle', 'goals'];
                    if (count($key) !== 1 || array_key_exists('metadata', $values) || !is_array($fields) || !array_is_list($fields)
                        || count($fields) > count($allowed) || array_filter($fields, static fn ($field) => !in_array($field, $allowed, true))
                        || count(array_unique($fields)) !== count($fields)) {
                        throw EditError::invalid('Send a list of dynamic profile fields without metadata.', 'invalid_value');
                    }
                    if (!Npc::setDynamicProfileFields((int) $key[0], $fields)) {
                        throw EditError::notFound('No record has this key.', 'record_not_found');
                    }
                    unset($values['dynamic_profile_fields']);
                    if ($values === []) {
                        return $editor->read('npc', $key);
                    }
                }

                return $editor->update('npc', $key, $values);
            });
            synthApiSend(200, ['ok' => true, 'item' => NpcKnowledgeTags::editorRow($item)]);
        } elseif ($method === 'PATCH') {
            $item = $editor->update($entityName, $key, $values, $revision);
            synthApiSend(200, ['ok' => true, 'item' => $item] + ($library ? ['changed' => $item['revision'] !== $revision] : []));
        } elseif ($method === 'DELETE') {
            $editor->delete($entityName, $key, $revision);
            synthApiSend(200, ['ok' => true, 'deleted' => true] + ($library ? ['changed' => true] : []));
        } else {
            $item = $editor->read($entityName, $key);
            synthApiSend(200, ['ok' => true, 'item' => $entityName === 'npc' ? NpcKnowledgeTags::editorRow($item) : $item]);
        }
    } catch (EditError $refused) {
        synthApiRefuse($refused->getStatus(), $refused->getMessage(), $refused->errorCode());
    } catch (\Throwable $error) {
        // Database and driver messages can hold stored values; only the class is logged.
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'edit', 'entity api failed: ' . get_class($error));
        synthApiRefuse(500, 'The edit could not be completed', 'edit_failed');
    }
}
}

if (!function_exists('synthEditReadBody')) {
// Keep named fields accessible to existing validators. Only empty and sequential numeric-key
// objects need an explicit object type to survive PHP's JSON encoder.
function synthEditObjectFields(mixed $value): mixed
{
    if (!is_array($value) && !is_object($value)) {
        return $value;
    }
    $fields = array_map('synthEditObjectFields', (array) $value);

    return is_object($value) && array_is_list($fields) ? (object) $fields : $fields;
}

/**
 * Reads a write body: a JSON object of at most 1 MiB sent as application/json. Answers the refusal itself and
 * returns null when the body is not acceptable.
 *
 * @return array<string, mixed>|null
 */
function synthEditReadBody(bool $importProfile = false, bool $preserveObjects = false, bool $npc = false): ?array
{
    $limit = 1048576;
    $status = \Synth\Lib\RequestBody::refusalStatus($_SERVER, $limit);
    if ($status !== null) {
        synthApiRefuse($status, $status === 411 ? 'Content-Length is required' : 'The request body is too large',
            $status === 411 ? 'length_required' : 'too_large');
        return null;
    }
    $type = strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))[0]));
    if ($type !== 'application/json') {
        synthApiRefuse(415, 'The request body must be application/json', 'bad_body');
        return null;
    }
    \Synth\Lib\RequestBody::limit($limit);
    $raw = \Synth\Lib\RequestBody::read();
    try {
        $preserveObjects = $importProfile || $preserveObjects;
        $body = is_string($raw) && $raw !== '' ? json_decode($raw, !$preserveObjects, 32, JSON_THROW_ON_ERROR) : null;
        if ($importProfile && is_object($body) && !is_array($body->llm_connectors ?? null)) {
            synthApiRefuse(422, 'LLM connectors must be a JSON array.', 'bad_body');
            return null;
        }
        if ($preserveObjects && is_object($body)) {
            $body = (array) synthEditObjectFields($body);
        }
        // No valid diary string contains a colon. Count separators before duplicate keys can go unnoticed.
        if ($npc && is_array($body) && array_key_exists('diary_overrides', $body)
            && (!is_array($body['diary_overrides']) || substr_count($raw, ':') !== 4 + count($body['diary_overrides']))) {
            synthApiRefuse(400, 'Invalid diary edit body.', 'invalid_diary_edit');
            return null;
        }
        // Associative decoding alone turns {} and objects with numeric keys into lists.
        if (is_array($body) && array_key_exists('dynamic_profile_fields', $body)
            && !is_array(json_decode($raw, false, 32, JSON_THROW_ON_ERROR)->dynamic_profile_fields ?? null)) {
            synthApiRefuse(422, 'Dynamic profile fields must be a JSON array.', 'invalid_value');
            return null;
        }
    } catch (\JsonException) {
        $body = null;
    }
    if (!is_array($body) || ($body !== [] && array_is_list($body)) || (is_string($raw) && !str_starts_with(ltrim($raw), '{'))) {
        synthApiRefuse(400, 'The request body must be a JSON object', 'bad_body');
        return null;
    }

    return $body;
}
}

(static function () use ($route, $method): void {
    /**
     * Every entity the API exposes: its scopes (with what each allows), the fields a PATCH may set, and its key.
     * Anything not listed answers 404.
     */
    $synthEditEntities = [
        'config' => [
            'label' => 'Configuration',
            'description' => 'Declared settings. Each has a fixed key; only its value can change.',
            'key' => 'key',
            'scopes' => ['general' => ['list', 'read', 'update']],
            'default_scope' => 'general',
            'writable_fields' => ['value'],
            'readable_fields' => ['key', 'value', 'default', 'type', 'description', 'readonly', 'global_only', 'source', 'revision'],
        ],
    ];

    if (!headers_sent()) {
        header('X-Content-Type-Options: nosniff');
    }
    // Same browser-origin defence as the dashboard; a read has no effect, so it is judged by host and origin evidence only.
    if (PHP_SAPI !== 'cli' && synthManagementRequestRefusal($_SERVER, 'browser') !== null) {
        synthApiRefuse(403, 'Request not allowed', 'forbidden');
        return;
    }

    $parts = array_map('rawurldecode', array_slice(explode('/', $route), 1));
    $entityName = $parts[0] ?? null;
    if ($entityName === 'worldknowledge-updates') {
        require __DIR__ . '/worldknowledge-updates.php';
        return;
    }
    if ($entityName === 'worldknowledge-audit') {
        require __DIR__ . '/worldknowledge-audit.php';
        return;
    }
    if ($entityName === 'worldknowledge-catalog') {
        require __DIR__ . '/worldknowledge-catalog.php';
        return;
    }
    if ($entityName === 'worldknowledge-custom-transfer') {
        require __DIR__ . '/worldknowledge-custom-transfer.php';
        return;
    }
    if ($entityName === 'worldknowledge-library') {
        require __DIR__ . '/worldknowledge-library.php';
        return;
    }
    if ($entityName === 'worldknowledge' && in_array($parts[1] ?? '', ['rumor', 'rumors'], true)) {
        require __DIR__ . '/worldknowledge-rumor.php';
        return;
    }
    if ($entityName !== null && $entityName !== 'config' && !in_array('', $parts, true)) {
        synthEditServeEntity($parts, $method, $route);
        return;
    }
    $key = $parts[1] ?? null;
    if (count($parts) > 2 || $entityName === '' || $key === '') {
        synthApiRefuse(404, 'Route not found', 'not_found');
        return;
    }

    $allowMethod = static function (array $allowed) use ($method): bool {
        if (in_array($method, $allowed, true)) {
            return true;
        }
        header('Allow: ' . implode(', ', $allowed));
        synthApiRefuse(405, 'Method not allowed');

        return false;
    };

    $describe = static function (string $name) use ($synthEditEntities): array {
        $entity = $synthEditEntities[$name];

        return [
            'name' => $name,
            'label' => $entity['label'],
            'description' => $entity['description'],
            'key' => [$entity['key']],
            'scopes' => $entity['scopes'],
            'default_scope' => $entity['default_scope'],
            'readable_fields' => $entity['readable_fields'],
            'writable_fields' => $entity['writable_fields'],
        ];
    };

    try {
        if ($entityName === null) {
            if (!$allowMethod(['GET', 'HEAD'])) {
                return;
            }
            // The mapping is read from the entity attributes, so the catalog is described without a database.
            synthApiSend(200, ['ok' => true, 'entities' => [
                ...array_map($describe, array_keys($synthEditEntities)),
                ApiBadgeEditor::describe(),
                ...(new EntityEditor())->describeAll(),
            ]]);
            return;
        }
        if (!isset($synthEditEntities[$entityName])) {
            synthApiRefuse(404, 'Unknown entity', 'unknown_entity');
            return;
        }
        $entity = $synthEditEntities[$entityName];

        synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
        $manager = ConfigManager::shared();

        if ($key === '_schema') {
            if (!$allowMethod(['GET', 'HEAD'])) {
                return;
            }
            synthApiSend(200, ['ok' => true, 'entity' => $describe($entityName) + ['settings' => array_values($manager->definitions())]]);
            return;
        }

        // The scope is an allowlisted query value; any other storage scope is refused, never passed on.
        $scope = $_GET['scope'] ?? $entity['default_scope'];
        if (!is_string($scope) || !isset($entity['scopes'][$scope])) {
            synthApiRefuse(400, 'Unknown scope', 'unknown_scope');
            return;
        }

        if ($key === null) {
            if (!$allowMethod(['GET', 'HEAD'])) {
                return;
            }
            $items = array_map(WebSettings::item(...), array_keys($manager->definitions()));
            // The connected game's lane lets the Settings page grey out what Fallout 4 VR cannot use.
            synthApiSend(200, ['ok' => true, 'entity' => $entityName, 'scope' => $scope, 'revision_version' => 1, 'items' => $items, 'total' => count($items)]
                + RuntimeLaneSettings::describe(\Synth\Bootstrap::db()));
            return;
        }

        if ($manager->definition($key) === null) {
            synthApiRefuse(404, 'Unknown setting', 'unknown_key');
            return;
        }

        if (!$allowMethod(['GET', 'HEAD', 'PATCH'])) {
            return;
        }
        if ($method === 'PATCH') {
            if (!in_array('update', $entity['scopes'][$scope], true)) {
                synthApiRefuse(405, 'This scope is read-only', 'read_only');
                return;
            }
            \Synth\Lib\RequestBody::limit(1048576);
            $raw = \Synth\Lib\RequestBody::read();
            if (!is_string($raw) || $raw === '' || strlen($raw) > 1048576 || !str_starts_with(ltrim($raw), '{')) {
                synthApiRefuse(400, 'The request body must be a JSON object of at most 1 MB', 'bad_body');
                return;
            }
            try {
                $body = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                synthApiRefuse(400, 'The request body must be valid JSON', 'bad_body');
                return;
            }
            if (!is_array($body) || !array_key_exists('value', $body)
                || array_diff(array_keys($body), ['value', 'expected_revision']) !== []
                || (array_key_exists('expected_revision', $body) && !is_string($body['expected_revision']))) {
                synthApiRefuse(400, 'Supply value and expected_revision', 'bad_field');
                return;
            }
            try {
                $updated = WebSettings::patch($key, $body['value'], $body['expected_revision'] ?? null);
            } catch (\DomainException $error) {
                $codes = [409 => 'stale_revision', 422 => 'invalid_value', 428 => 'revision_required', 503 => 'busy'];
                if (!isset($codes[$error->getCode()])) {
                    throw $error;
                }
                synthApiRefuse($error->getCode(), $error->getMessage(), $codes[$error->getCode()]);
                return;
            } catch (\InvalidArgumentException $error) {
                synthApiRefuse(400, $error->getMessage(), 'bad_field');
                return;
            }
        }

        synthApiSend(200, ['ok' => true, 'revision_version' => 1, 'item' => $updated ?? WebSettings::item($key)]);
    } catch (\Throwable $error) {
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'edit', 'api failed: ' . get_class($error));
        synthApiRefuse(500, 'The edit could not be completed', 'edit_failed');
    }
})();
