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
     * roster (the narrators its newest game session applied and selected; retired in game with /narrator retire).
     * @return array{ready: bool, narrators: list<array<string, mixed>>, profiles: list<array{id: int, label: string}>, rosters: list<array<string, mixed>>, max: int}
     */
    public static function read(): array
    {
        if (!self::ready()) {
            return ['ready' => false, 'narrators' => [], 'profiles' => [], 'rosters' => [], 'offers' => [], 'max' => self::MAX_ACTIVE];
        }
        $db = \Synth\Bootstrap::db();
        $revisions = [];
        foreach (NarratorDefinitionRevisionDao::current($db)->recent(200) as $row) {
            $revisions[$row['definition_id']][] = ['revision_id' => (int) $row['revision_id'], 'name' => (string) $row['name'],
                'created_at' => substr((string) $row['created_at'], 0, 16)];
        }
        $narrators = [];
        foreach (NarratorDefinitionDao::current($db)->currentWithRevisionCounts() as $row) {
            $narrators[] = ['definition_id' => (string) $row['definition_id'], 'scope' => (string) $row['scope'],
                'narrator_actions_enabled' => in_array($row['narrator_actions_enabled'], [true, 't', 1, '1'], true),
                'object_hint' => (string) ($row['object_hint'] ?? ''), 'revision_id' => (int) $row['revision_id'],
                'revisions' => (int) $row['revisions'], 'name' => (string) $row['name'], 'personality' => (string) $row['personality'],
                'background' => (string) $row['background'], 'style' => (string) $row['style'], 'voice' => (string) $row['voice'],
                'profile_id' => $row['profile_id'] === null ? null : (int) $row['profile_id'],
                'history' => $revisions[$row['definition_id']] ?? []];
        }
        usort($narrators, static fn(array $a, array $b): int => strcasecmp($a['name'], $b['name']));
        $profiles = array_map(static fn(array $row): array => ['id' => (int) $row['id'], 'label' => (string) ($row['label'] ?? '')],
            ProfileDao::current($db)->idLabels() ?: []);

        return ['ready' => true, 'narrators' => $narrators, 'profiles' => $profiles,
            'rosters' => NarratorLaneHeadDao::current($db)->rosters(self::MAX_ROSTERS),
            'offers' => NarratorOfferDao::current($db)->pendingByState(), 'max' => self::MAX_ACTIVE];
    }

    /**
     * Saves a new narrator ($definitionId null) or a new revision of one; returns [definition id, revision id].
     * @param array<string, mixed> $input the FIELDS, expected_revision for edits, profile_id (null or 0 for the default narrator
     *     profile), scope ('narrator' or 'object'; set on creation, an edit may only repeat it) and object_hint (objects only)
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
        if (!self::ready()) {
            throw new \DomainException('Private narrator tables are not installed. Run the database update first.');
        }
        $db = \Synth\Bootstrap::db();
        return $db->withManagementTransaction(static function () use ($db, $definitionId, $fields, $profileId, $expected, $scope, $hint, $actionsEnabled): array {
            $definitions = NarratorDefinitionDao::current($db);
            $id = $definitionId;
            if ($id === null) {
                $scope ??= 'narrator';
                $definitions->lockLibrary();
                if ($definitions->countActive($scope) >= self::MAX_ACTIVE) {
                    throw new \DomainException('Retire ' . ($scope === 'object' ? 'a talking object' : 'a narrator')
                        . ' before creating another; the library holds ' . self::MAX_ACTIVE . '.');
                }
                $id = 'nd-' . bin2hex(random_bytes(16));
                $definitions->insertDefinition($id, $scope, $scope === 'object' ? $hint : null);
            }
            // The definition row lock serializes concurrent edits into one linear revision chain.
            $current = $definitions->lockLiveForRevision($id);
            if ($current === null || $current['prior'] !== $expected) {
                throw new \DomainException('This narrator changed or was removed. Refresh rosters and reopen the current narrator.');
            }
            if ($scope !== null && $scope !== $current['scope']) {
                throw new \InvalidArgumentException('A narrator\'s scope is fixed when it is created.');
            }
            if ($actionsEnabled !== null && $current['scope'] === 'object') {
                throw new \InvalidArgumentException('Talking objects cannot offer actions.');
            }
            if ($hint !== null && $current['scope'] !== 'object') {
                throw new \InvalidArgumentException('Only a talking object has an object hint.');
            }
            if ($definitionId !== null && $current['scope'] === 'object') {
                $definitions->setObjectHint($id, $hint);
            }
            $revisionId = NarratorDefinitionRevisionDao::current($db)->insertRevision($id, $current['prior'], $fields['name'],
                $fields['personality'], $fields['background'], $fields['style'], $fields['voice'], $profileId, $actionsEnabled);
            self::retireReplies($id);

            return [$id, $revisionId];
        });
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
}
