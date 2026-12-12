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
            $narrators[] = ['definition_id' => (string) $row['definition_id'], 'revision_id' => (int) $row['revision_id'],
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
            'offers' => NarratorOfferDao::current($db)->pendingByPlaythrough(), 'max' => self::MAX_ACTIVE];
    }

    /**
     * Saves a new narrator ($definitionId null) or a new revision of one; returns [definition id, revision id].
     * @param array<string, mixed> $input the FIELDS and profile_id (null or 0 for the default narrator profile)
     * @throws \InvalidArgumentException when a field is invalid; \DomainException when the library refuses the change
     */
    public static function save(?string $definitionId, array $input): array
    {
        if ($definitionId !== null && !PrivateNarratorProtocol::validDefinitionId($definitionId)) {
            throw new \InvalidArgumentException('Unknown narrator definition.');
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
        if (!self::ready()) {
            throw new \DomainException('Private narrator tables are not installed. Run the database update first.');
        }
        $db = \Synth\Bootstrap::db();
        if ($profileId !== null && !ProfileDao::current($db)->exists($profileId)) {
            throw new \InvalidArgumentException('Choose an existing profile or leave it on the default narrator profile.');
        }

        return $db->withManagementTransaction(static function () use ($db, $definitionId, $fields, $profileId): array {
            $definitions = NarratorDefinitionDao::current($db);
            $id = $definitionId;
            if ($id === null) {
                $definitions->lockLibrary();
                if ($definitions->countActive() >= self::MAX_ACTIVE) {
                    throw new \DomainException('Retire a narrator before creating another; the library holds ' . self::MAX_ACTIVE . '.');
                }
                $id = 'nd-' . bin2hex(random_bytes(16));
                $definitions->insertDefinition($id);
            }
            // The definition row lock serializes concurrent edits into one linear revision chain.
            $current = $definitions->lockLiveForRevision($id);
            if ($current === null) {
                throw new \DomainException('That narrator was retired or removed.');
            }
            $revisionId = NarratorDefinitionRevisionDao::current($db)->insertRevision($id, $current['prior'], $fields['name'],
                $fields['personality'], $fields['background'], $fields['style'], $fields['voice'], $profileId);
            self::retireReplies($id);

            return [$id, $revisionId];
        });
    }

    /**
     * Retires one narrator. Saves that already use it keep their revision.
     * @throws \InvalidArgumentException for a malformed id; \DomainException when it is already retired
     */
    public static function retire(string $definitionId): void
    {
        if (!PrivateNarratorProtocol::validDefinitionId($definitionId)) {
            throw new \InvalidArgumentException('Unknown narrator definition.');
        }
        if (!self::ready()) {
            throw new \DomainException('Private narrator tables are not installed. Run the database update first.');
        }
        $db = \Synth\Bootstrap::db();
        $db->withManagementTransaction(static function () use ($db, $definitionId): void {
            if (!NarratorDefinitionDao::current($db)->retire($definitionId)) {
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

    /**
     * Sends the library's newest revision of a narrator to a playthrough whose latest game session applied an older one
     * (light web pairing). The game shows it on its next narrator state, woken by the narrator.offer hint, and only the
     * player's answer there changes the save. Returns the offer id.
     * @throws \InvalidArgumentException when an id is malformed; \DomainException when the playthrough has no older revision
     */
    public static function offer(string $definitionId, string $playthroughId): int
    {
        if (!PrivateNarratorProtocol::validDefinitionId($definitionId)) {
            throw new \InvalidArgumentException('Unknown narrator.');
        }
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D', $playthroughId) !== 1) {
            throw new \InvalidArgumentException('Unknown playthrough.');
        }
        $db = \Synth\Bootstrap::db();
        $latest = null;
        foreach (NarratorDefinitionDao::current($db)->currentWithRevisionCounts() as $row) {
            if ((string) $row['definition_id'] === $definitionId) $latest = (int) $row['revision_id'];
        }
        if ($latest === null) {
            throw new \DomainException('That narrator is retired or does not exist.');
        }
        $applied = null;
        foreach (NarratorLaneHeadDao::current($db)->rosters(self::MAX_ROSTERS) as $roster) {
            if ($roster['playthrough_id'] !== $playthroughId) continue;
            foreach ($roster['applied'] as $item) {
                if ($item['definition_id'] === $definitionId) $applied = $item['revision_id'];
            }
        }
        if ($applied === null) {
            throw new \DomainException('That playthrough has not applied this narrator.');
        }
        if ($applied >= $latest) {
            throw new \DomainException('That playthrough already uses the newest revision.');
        }
        $offerId = NarratorOfferDao::current($db)->create($playthroughId, $definitionId, $latest);
        // Without the wake-up channel the game still finds the update on its next narrator request.
        NotifyPublisher::publish('narrator.offer');
        return $offerId;
    }
}
