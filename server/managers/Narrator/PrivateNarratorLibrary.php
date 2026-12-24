<?php

/**
 * The private narrator library on the Narration page (R13c; formerly ui/core/narrator_private_definitions.php): named
 * narrators that only the player hears. Saving creates a new immutable revision and retires replies that are still
 * waiting on the older one; it never changes what an existing save applied. Players apply a revision in game with
 * Select narrator. The narrator settings (NarratorSettings) are unrelated and unchanged.
 */
declare(strict_types=1);

namespace Synth\Managers\Narrator;

use Synth\Core\DbManager\Dao\NarratorDefinitionDao;
use Synth\Core\DbManager\Dao\NarratorDefinitionRevisionDao;
use Synth\Core\DbManager\Dao\NarratorDynamicProfileDao;
use Synth\Core\DbManager\Dao\NarratorLaneHeadDao;
use Synth\Core\DbManager\Dao\NarratorOfferDao;
use Synth\Managers\Notification\NotifyPublisher;
use Synth\Core\DbManager\Dao\NarratorPendingOutputDao;
use Synth\Core\DbManager\Dao\ProfileDao;
use Synth\Core\DbManager\Dao\RequestExecutionDao;

final class PrivateNarratorLibrary
{
    /** field => maximum length in characters. */
    public const FIELDS = ['name' => 64, 'personality' => 4000, 'background' => 4000, 'style' => 2000, 'voice' => 128];
    public const MAX_ACTIVE = 16;
    // A definition is a private narrator or a talking object (docs/TALKING-OBJECTS.md); the scope is fixed at creation.
    public const SCOPES = ['narrator', 'object'];
    public const OBJECT_HINT_CHARS = 200;
    // Playthrough rosters the page lists, newest first.
    public const MAX_ROSTERS = 20;
    // Retired narrators the page lists, newest first.
    public const MAX_RETIRED = 50;
    public const IMPORT_FORMAT = 'synth-narrators';
    // A full export of long narrators fits; a larger file is refused before it is read as JSON.
    public const IMPORT_MAX_BYTES = 1048576;

    /** Whether the private narrator tables are installed. */
    public static function ready(): bool
    {
        try {
            return PrivateNarratorProtocol::schemaReady(\Synth\Bootstrap::db());
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * The live narrators by name, each with its newest revisions, the profiles a narrator may use, and each playthrough's
     * roster (the narrators its newest game session applied and selected; retired in game with /narrator retire). retired
     * lists the narrators retired most recently, for reading only.
     * @return array{ready: bool, narrators: list<array<string, mixed>>, profiles: list<array{id: int, label: string}>, rosters: list<array<string, mixed>>, retired: list<array<string, mixed>>, max: int}
     */
    public static function read(): array
    {
        if (!self::ready()) {
            return ['ready' => false, 'narrators' => [], 'profiles' => [], 'rosters' => [], 'offers' => [], 'retired' => [], 'max' => self::MAX_ACTIVE];
        }
        $db = \Synth\Bootstrap::db();
        $revisions = [];
        foreach (NarratorDefinitionRevisionDao::current($db)->recent(200) as $row) {
            $revisions[$row['definition_id']][] = ['revision_id' => (int) $row['revision_id'], 'name' => (string) $row['name'],
                'created_at' => substr((string) $row['created_at'], 0, 16)];
        }
        $fields = static fn(array $row): array => ['definition_id' => (string) $row['definition_id'],
            'narrator_actions_enabled' => in_array($row['narrator_actions_enabled'], [true, 't', 1, '1'], true),
            'revision_id' => (int) $row['revision_id'], 'name' => (string) $row['name'], 'personality' => (string) $row['personality'],
            'background' => (string) $row['background'], 'style' => (string) $row['style'], 'voice' => (string) $row['voice'],
            'profile_id' => $row['profile_id'] === null ? null : (int) $row['profile_id'],
            // An empty behaviour stays a JSON object.
            'behaviour' => (object) NarratorBehaviour::of($row)];
        $narrators = [];
        foreach (NarratorDefinitionDao::current($db)->currentWithRevisionCounts() as $row) {
            $narrators[] = $fields($row) + ['scope' => (string) $row['scope'], 'object_hint' => (string) ($row['object_hint'] ?? ''),
                'revisions' => (int) $row['revisions'], 'history' => $revisions[$row['definition_id']] ?? []];
        }
        usort($narrators, static fn(array $a, array $b): int => strcasecmp($a['name'], $b['name']));
        $profiles = array_map(static fn(array $row): array => ['id' => (int) $row['id'], 'label' => (string) ($row['label'] ?? '')],
            ProfileDao::current($db)->idLabels() ?: []);

        $rosters = NarratorLaneHeadDao::current($db)->rosters(self::MAX_ROSTERS);
        $dynamicDao = NarratorDynamicProfileDao::current($db);
        $dynamicReady = $dynamicDao->storageReady();
        foreach ($rosters as &$rosterRow) {
            $rosterRow['dynamic_profiles'] = $dynamicReady
                ? (object) $dynamicDao->settingsForPlaythrough($rosterRow['playthrough_id'])
                : (object) [];
        }
        unset($rosterRow);

        return ['ready' => true, 'narrators' => $narrators, 'profiles' => $profiles,
            'rosters' => $rosters,
            'offers' => NarratorOfferDao::current($db)->pendingByState(),
            'retired' => array_map(static fn(array $row): array => $fields($row) + ['retired_at' => substr((string) $row['retired_at'], 0, 16)],
                NarratorDefinitionDao::current($db)->retired(self::MAX_RETIRED)), 'max' => self::MAX_ACTIVE];
    }

    /**
     * Saves a new narrator ($definitionId null) or a new revision of one; returns [definition id, revision id].
     * @param array<string, mixed> $input the FIELDS, expected_revision for edits, profile_id (null or 0 for the default narrator
     *     profile), scope ('narrator' or 'object'; set on creation, an edit may only repeat it), object_hint (objects only) and
     *     behaviour (NarratorBehaviour; without it an edit keeps the previous revision's)
     * @throws \InvalidArgumentException when a field is invalid; \DomainException when the library refuses the change
     */
    public static function save(?string $definitionId, array $input): array
    {
        if ($definitionId !== null && !PrivateNarratorProtocol::validDefinitionId($definitionId)) {
            throw new \InvalidArgumentException('Unknown narrator definition.');
        }
        $expected = $input['expected_revision'] ?? null;
        if ($definitionId === null ? $expected !== null : !PrivateNarratorProtocol::validRecordId($expected)) {
            throw new \InvalidArgumentException('Reload the page and use the displayed revision when editing a narrator.');
        }
        [$fields, $profileId, $scope, $hint, $actionsEnabled, $behaviour] = self::validated($input);
        if (!self::ready()) {
            throw new \DomainException('Private narrator tables are not installed. Run the database update first.');
        }
        $db = \Synth\Bootstrap::db();
        return $db->withManagementTransaction(static function () use ($db, $definitionId, $fields, $profileId, $expected, $scope, $hint, $actionsEnabled, $behaviour): array {
            $definitions = NarratorDefinitionDao::current($db);
            $id = $definitionId;
            if ($id === null) {
                $scope ??= 'narrator';
                if ($scope === 'object') {
                    throw new \InvalidArgumentException('Talking objects have been retired in favour of Item NPCs. Create an Item NPC in game or manage Item NPCs under SYNTH NPCs.');
                }
                $definitions->lockLibrary();
                self::requireRoom($definitions, $scope, 1);
                $id = 'nd-' . bin2hex(random_bytes(16));
                $definitions->insertDefinition($id, $scope, null);
            }
            // The definition row lock serializes concurrent edits into one linear revision chain.
            $current = $definitions->lockLiveForRevision($id);
            if ($current === null || $current['prior'] !== $expected) {
                throw new \DomainException('This narrator changed or was removed. Refresh rosters and reopen the current narrator.');
            }
            if ($scope !== null && $scope !== $current['scope']) {
                throw new \InvalidArgumentException('A narrator\'s scope is fixed when it is created.');
            }
            self::requireScopeFields($current['scope'], $hint, $actionsEnabled, $behaviour);
            if ($definitionId !== null && $current['scope'] === 'object') {
                $definitions->setObjectHint($id, $hint);
            }
            $revisionId = NarratorDefinitionRevisionDao::current($db)->insertRevision($id, $current['prior'], $fields['name'],
                $fields['personality'], $fields['background'], $fields['style'], $fields['voice'], $profileId, $actionsEnabled,
                $behaviour === null ? null : NarratorBehaviour::encode($behaviour));
            self::retireReplies($id);

            return [$id, $revisionId];
        });
    }

    /**
     * Creates every narrator of a narrator export, or none. A profile is matched by its exact label; without one match the
     * narrator uses the default narrator profile. Nothing already in the library is changed.
     * @param mixed $file {format: IMPORT_FORMAT, version: 1, narrators: list of the FIELDS, profile, scope, object_hint,
     *     narrator_actions_enabled and behaviour}
     * @return array{created: list<string>, unmatched: list<string>} definition ids, and the names whose profile was not found
     * @throws \InvalidArgumentException when the file is not an export or an entry is invalid; \DomainException when the library is full
     */
    public static function import(mixed $file): array
    {
        if (!is_array($file) || ($file['format'] ?? null) !== self::IMPORT_FORMAT || !is_array($file['narrators'] ?? null)
            || !array_is_list($file['narrators'])) {
            throw new \InvalidArgumentException('This file is not a narrator export.');
        }
        if (($file['version'] ?? null) !== 1) {
            throw new \InvalidArgumentException('This narrator export has a version this server does not know.');
        }
        if ($file['narrators'] === [] || count($file['narrators']) > 2 * self::MAX_ACTIVE) {
            throw new \InvalidArgumentException('A narrator export holds 1 to ' . 2 * self::MAX_ACTIVE . ' narrators.');
        }
        if (!self::ready()) {
            throw new \DomainException('Private narrator tables are not installed. Run the database update first.');
        }
        $db = \Synth\Bootstrap::db();
        $profiles = [];
        foreach (ProfileDao::current($db)->idLabels() ?: [] as $row) {
            $profiles[(string) ($row['label'] ?? '')][] = (int) $row['id'];
        }
        $rows = [];
        $unmatched = [];
        foreach ($file['narrators'] as $index => $entry) {
            $name = is_array($entry) && is_string($entry['name'] ?? null) ? trim($entry['name']) : '';
            if ($name === '') {
                throw new \InvalidArgumentException('A narrator in this file has no name.');
            }
            $label = $entry['profile'] ?? null;
            $matches = is_string($label) ? ($profiles[$label] ?? []) : [];
            if ($label !== null && count($matches) !== 1) {
                $unmatched[] = mb_substr($name, 0, self::FIELDS['name']);
            }
            unset($entry['profile']);
            $known = [...array_keys(self::FIELDS), 'scope', 'object_hint', 'narrator_actions_enabled', 'behaviour'];
            if (array_diff(array_keys($entry), $known) !== []) {
                throw new \InvalidArgumentException('Narrator ' . ($index + 1) . ' in this file has settings this server does not know.');
            }
            try {
                [$fields, , $scope, $hint, $actionsEnabled, $behaviour] = self::validated($entry);
                $scope ??= 'narrator';
                if ($scope === 'object') {
                    throw new \InvalidArgumentException('Talking objects have been retired in favour of Item NPCs.');
                }
                self::requireScopeFields($scope, $hint, $actionsEnabled, $behaviour);
            } catch (\InvalidArgumentException $invalid) {
                throw new \InvalidArgumentException('Narrator ' . ($index + 1) . ' in this file: ' . $invalid->getMessage());
            }
            $rows[] = [$fields, count($matches) === 1 ? $matches[0] : null, $scope, $hint, $actionsEnabled, $behaviour];
        }
        $created = $db->withManagementTransaction(static function () use ($db, $rows): array {
            $definitions = NarratorDefinitionDao::current($db);
            $definitions->lockLibrary();
            foreach (array_count_values(array_column($rows, 2)) as $scope => $count) {
                self::requireRoom($definitions, $scope, $count);
            }
            $ids = [];
            foreach ($rows as [$fields, $profileId, $scope, $hint, $actionsEnabled, $behaviour]) {
                $ids[] = $id = 'nd-' . bin2hex(random_bytes(16));
                $definitions->insertDefinition($id, $scope, $hint);
                NarratorDefinitionRevisionDao::current($db)->insertRevision($id, null, $fields['name'], $fields['personality'],
                    $fields['background'], $fields['style'], $fields['voice'], $profileId, $actionsEnabled,
                    $behaviour === null ? null : NarratorBehaviour::encode($behaviour));
            }

            return $ids;
        });

        return ['created' => $created, 'unmatched' => $unmatched];
    }

    // Refuses $adding more definitions of $scope when the library would pass its limit. The caller holds the library lock.
    private static function requireRoom(NarratorDefinitionDao $definitions, string $scope, int $adding): void
    {
        if ($definitions->countActive($scope) + $adding > self::MAX_ACTIVE) {
            throw new \DomainException('Retire ' . ($scope === 'object' ? 'a talking object' : 'a narrator')
                . ' before creating another; the library holds ' . self::MAX_ACTIVE . '.');
        }
    }

    // Actions and behaviour belong to narrators, the hint to talking objects.
    private static function requireScopeFields(string $scope, ?string $hint, ?bool $actionsEnabled, ?array $behaviour): void
    {
        if ($actionsEnabled !== null && $scope === 'object') {
            throw new \InvalidArgumentException('Talking objects cannot offer actions.');
        }
        if ($behaviour !== null && $scope === 'object') {
            throw new \InvalidArgumentException('Talking objects have no behaviour settings.');
        }
        if ($hint !== null && $scope !== 'object') {
            throw new \InvalidArgumentException('Only a talking object has an object hint.');
        }
    }

    /**
     * The checked authored values of a save or an import entry; null marks an omitted optional value.
     * @param array<string, mixed> $input
     * @return array{array<string, string>, ?int, ?string, ?string, ?bool, ?array<string, mixed>} fields, profile, scope, hint, actions, behaviour
     */
    private static function validated(array $input): array
    {
        $fields = [];
        foreach (self::FIELDS as $field => $limit) {
            $value = $input[$field] ?? '';
            if (!is_string($value)) {
                throw new \InvalidArgumentException(ucfirst($field) . ' must be text.');
            }
            $value = trim(str_replace("\r\n", "\n", $value));
            if (mb_strlen($value) > $limit || str_contains($value, "\0") || preg_match('//u', $value) !== 1) {
                throw new \InvalidArgumentException(ucfirst($field) . ' is too long or invalid.');
            }
            $fields[$field] = $value;
        }
        if ($fields['name'] === '') {
            throw new \InvalidArgumentException('A narrator needs a name.');
        }
        $profileId = $input['profile_id'] ?? null;
        if ($profileId !== null && !is_int($profileId)) {
            throw new \InvalidArgumentException('profile_id must be a whole number or null.');
        }
        $profileId = $profileId !== null && $profileId > 0 ? $profileId : null;
        $scope = $input['scope'] ?? null;
        if ($scope !== null && !in_array($scope, self::SCOPES, true)) {
            throw new \InvalidArgumentException('Scope must be narrator or object.');
        }
        $actionsEnabled = $input['narrator_actions_enabled'] ?? null;
        if (array_key_exists('narrator_actions_enabled', $input) && !is_bool($actionsEnabled)) {
            throw new \InvalidArgumentException('Narrator actions must be on or off.');
        }
        $hint = $input['object_hint'] ?? null;
        if ($hint !== null) {
            if (!is_string($hint)) {
                throw new \InvalidArgumentException('Object hint must be text.');
            }
            $hint = trim(str_replace("\r\n", "\n", $hint));
            if (mb_strlen($hint) > self::OBJECT_HINT_CHARS || str_contains($hint, "\0") || preg_match('//u', $hint) !== 1) {
                throw new \InvalidArgumentException('Object hint is too long or invalid.');
            }
            $hint = $hint === '' ? null : $hint;
        }
        $behaviour = array_key_exists('behaviour', $input) ? NarratorBehaviour::validated($input['behaviour']) : null;

        return [$fields, $profileId, $scope, $hint, $actionsEnabled, $behaviour];
    }

    /**
     * Retires one narrator. Saves that already use it keep their revision.
     * @throws \InvalidArgumentException for a malformed id; \DomainException when it is already retired
     */
    public static function retire(string $definitionId, mixed $expected): void
    {
        if (!PrivateNarratorProtocol::validRecordId($expected)) {
            throw new \InvalidArgumentException('Reload the page before retiring a narrator.');
        }
        if (!PrivateNarratorProtocol::validDefinitionId($definitionId)) {
            throw new \InvalidArgumentException('Unknown narrator definition.');
        }
        if (!self::ready()) {
            throw new \DomainException('Private narrator tables are not installed. Run the database update first.');
        }
        $db = \Synth\Bootstrap::db();
        $db->withManagementTransaction(static function () use ($db, $definitionId, $expected): void {
            $definitions = NarratorDefinitionDao::current($db);
            $current = $definitions->lockLiveForRevision($definitionId);
            if ($current === null || $current['prior'] !== $expected) {
                throw new \DomainException('This narrator changed or was removed. Refresh rosters and review it before retiring.');
            }
            if (!$definitions->retire($definitionId)) {
                throw new \DomainException('Narrator is already retired.');
            }
            self::retireReplies($definitionId);
        });
    }

    // An edit or retirement invalidates replies that were generated from an older revision and are not heard yet.
    private static function retireReplies(string $definitionId): void
    {
        $db = \Synth\Bootstrap::db();
        NarratorDefinitionDao::current($db)->bumpEditGeneration($definitionId);
        RequestExecutionDao::current($db)->cancelNarratorTurnsAwaitingDefinition($definitionId);
        NarratorPendingOutputDao::current($db)->cancelForDefinition($definitionId);
    }

    // Talking objects are never selected, offered or invited; the player binds them in game instead.
    private static function narratorsOnly(array $rows): array
    {
        return array_values(array_filter($rows, static fn(array $row): bool => $row['scope'] === 'narrator'));
    }

    /** The browser must name the exact roster it displayed. The write checks it again under lock. */
    private static function target(array $input): array
    {
        if (!is_string($input['playthrough_id'] ?? null)
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D', $input['playthrough_id']) !== 1
            || !PrivateNarratorProtocol::validRecordId($input['state_id'] ?? null)) {
            throw new \InvalidArgumentException('Choose a playthrough and save.');
        }
        foreach (NarratorLaneHeadDao::current()->rosters(self::MAX_ROSTERS) as $roster) {
            if ($roster['playthrough_id'] === $input['playthrough_id'] && $roster['state_id'] === $input['state_id']) {
                return $roster;
            }
        }
        throw new \DomainException('The loaded save changed. Reload the roster.');
    }

    /** Switching keeps the applied revision. Updating keeps the selection. Both require the player's answer. */
    public static function offer(string $definitionId, array $input): int
    {
        if (!PrivateNarratorProtocol::validDefinitionId($definitionId) || (array_key_exists('switch', $input) && !is_bool($input['switch']))
            || !PrivateNarratorProtocol::validRecordId($input['revision_id'] ?? null)) {
            throw new \InvalidArgumentException('Choose a narrator and revision.');
        }
        $roster = self::target($input);
        $applied = array_column($roster['applied'], 'revision_id', 'definition_id')[$definitionId] ?? null;
        $live = array_column(self::narratorsOnly(NarratorDefinitionDao::current()->currentWithRevisionCounts()), 'revision_id', 'definition_id');
        $switch = $input['switch'] ?? false;
        if ($applied === null || !isset($live[$definitionId])
            || ($switch ? ($roster['selected'] === $definitionId || $input['revision_id'] !== $applied)
                : ($input['revision_id'] !== (int) $live[$definitionId] || $applied >= $input['revision_id']))) {
            throw new \DomainException('That selection or revision is unavailable. Reload the roster.');
        }
        $id = NarratorOfferDao::current()->create($roster['playthrough_id'], $definitionId, $input['revision_id'], $roster['state_id'], $switch);
        NotifyPublisher::publish('narrator.offer');
        return $id;
    }

    /** Only non-selected, applied library narrators can be invited. No guests are enabled by default. */
    public static function conversation(array $input): int
    {
        $included = $input['included'] ?? null;
        if (!is_array($included) || !array_is_list($included) || count($included) > self::MAX_ACTIVE
            || !PrivateNarratorProtocol::validRecordId($input['revision'] ?? null, 0)
            || !is_int($input['chance'] ?? null) || $input['chance'] < 0 || $input['chance'] > 100
            || !in_array($input['limit'] ?? null, [1, 2, 3], true) || !in_array($input['automatic'] ?? 'lead', ['lead', 'decide'], true)) {
            throw new \InvalidArgumentException('Check the guests, chance, reply limit and automatic comments.');
        }
        $roster = self::target($input);
        $allowed = array_intersect(array_column($roster['applied'], 'definition_id'),
            array_column(self::narratorsOnly(NarratorDefinitionDao::current()->currentWithRevisionCounts()), 'definition_id'));
        $prior = $roster['conversation']['included'] ?? [];
        foreach ($included as $id) {
            if (!in_array($id, $prior, true) && (!in_array($id, $allowed, true) || $id === $roster['selected'])) {
                throw new \InvalidArgumentException('Choose another available narrator from this save.');
            }
        }
        return NarratorOfferDao::current()->saveConversation($roster['playthrough_id'], $roster['state_id'], $input['revision'],
            ['included' => array_values(array_unique($included)), 'chance' => $input['chance'], 'limit' => $input['limit'],
                'automatic' => $input['automatic'] ?? 'lead']);
    }

    /**
     * Saves per-playthrough, per-narrator dynamic profile consent (enabled + allowed fields).
     * Never copies consent to a new or duplicated narrator; starts off by default.
     *
     * @param array<string, mixed> $input
     * @return array{definition_id: string, enabled: bool, fields: list<string>, revision: int}
     */
    public static function dynamicProfile(array $input): array
    {
        $definitionId = $input['definition_id'] ?? null;
        if (!PrivateNarratorProtocol::validDefinitionId($definitionId) || !is_bool($input['enabled'] ?? null)) {
            throw new \InvalidArgumentException('Choose a narrator and valid dynamic profile settings.');
        }
        $fields = NarratorDynamicProfile::validateFields($input['fields'] ?? null);
        $revision = $input['revision'] ?? null;
        if ($revision !== null && !PrivateNarratorProtocol::validRecordId($revision, 0)) {
            throw new \InvalidArgumentException('Reload the narrator and try again.');
        }
        $roster = self::target($input);
        $live = array_column(self::narratorsOnly(NarratorDefinitionDao::current()->currentWithRevisionCounts()), 'definition_id');
        if (!in_array($definitionId, $live, true)) {
            throw new \DomainException('Choose a live narrator for dynamic profile updates.');
        }
        $saved = NarratorDynamicProfileDao::current()->saveSetting(
            $roster['playthrough_id'],
            (string) $definitionId,
            $input['enabled'],
            $fields,
            $revision
        );

        return ['definition_id' => (string) $definitionId] + $saved;
    }
}
