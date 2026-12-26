<?php

// One row of core_npc as pages and managers see it, copied out of the mapped row so changing it never touches the database.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\NpcDao;
use Synth\Core\DbManager\Dao\NpcRuntimeActorDao;
use Synth\Core\DbManager\Editor\NameLookup;
use Synth\Core\Entities\Base\AbstractNpc;

/** One row of core_npc. */
final class Npc extends AbstractNpc
{
    use CopiesMappedEntity;

    /** Check the saved NPC and profile inside the caller's recorded edit. */
    public static function lockDiarySettings(int $id, array $values): void {
        NpcDao::current()->lockDiarySettings($id, $values);
    }

    /** Keep the locked settings update on the same session as the saved read. */
    public static function writeDiaryOverrides(int $id, array $values): bool {
        return NpcDao::current()->writeDiaryOverrides($id, $values);
    }

    /** Read the selected saved row and its assigned profile together for the settings manager. */
    public static function savedSettings(int $id): ?array {
        return NpcDao::current()->savedSettings($id);
    }

    /** Return only the names and IDs available to dashboard search. */
    public static function searchNames(string $query): array {
        return NameLookup::search('npc', $query);
    }

    /** The last delivered speaker, or $npc's own last line, with only the public fields needed by Global Settings. */
    public static function previewSpeaker(array $session, ?int $npc = null): ?array
    {
        return NpcDao::current()->previewSpeaker($session, $npc);
    }

    /** NPCs who spoke in the loaded game, for the Prompt Preview picker. @return list<array{id: int, name: string}> */
    public static function previewSpeakers(array $session): array
    {
        return NpcDao::current()->previewSpeakers($session);
    }

    /** @return array{form_id: string, origin_plugin: string, name: string}|null */
    public static function liveActor(int $id, string $playthrough): ?array
    {
        return NpcDao::current()->liveActor($id, $playthrough);
    }

    /** @return list<array{id: int, name: string, form_id: string, origin_plugin: string}> */
    public static function linkedActors(string $playthrough, int $limit): array
    {
        return NpcDao::current()->linkedActors($playthrough, $limit);
    }

    public static function knowledgeReader(int $id, string $playthrough): ?array
    {
        return NpcDao::current()->knowledgeReader($id, $playthrough);
    }

    /** Copies a loaded row into an untracked system object. */
    public static function fromMapped(AbstractNpc $mapped): self
    {
        return self::copyOf($mapped);
    }

    /**
     * Removes a legacy NPC's middle-term digest so the legacy middleterm pass rebuilds it; returns the row id and the removed digest
     * (JSON text or null), or null when no legacy row has this name (MemorySync).
     *
     * @return array{id: int|string, digest: ?string}|null
     */
    public static function takeLegacyMiddletermDigest(string $npcName): ?array
    {
        return NpcDao::current()->takeLegacyMiddletermDigest($npcName);
    }

    /** Whether an NPC has this name, ignoring case (the Narrator page keeps the narrator's name apart). */
    public static function nameExists(string $name): bool
    {
        return NpcDao::current()->rowByNameIgnoreCase($name) !== null;
    }

    /** The names of the NPCs a playthrough can meet, at most $limit; $db is the request's legacy session. @return list<string> */
    public static function namesForPlaythrough(?object $db, string $playthroughId, int $limit): array
    {
        return NpcDao::current($db)->namesForPlaythrough($playthroughId, $limit);
    }

    /** The lore access tags (comma-separated) of the characters with this name; '' when there are none. */
    public static function knowledgeTags(?object $db, string $playthroughId, string $name): string
    {
        return NpcDao::current($db)->knowledgeTags($playthroughId, $name);
    }

    /**
     * The characters whose own row or profile sets one of two on/off settings, as stored text.
     *
     * @return list<array{npc_name: string, learns: ?string, tracked: ?string}>
     */
    public static function learningSwitches(?object $db, string $playthroughId, string $learnsKey, string $trackedKey): array
    {
        return NpcDao::current($db)->learningSwitches($playthroughId, $learnsKey, $trackedKey);
    }

    /** Only one character linked to the observed identity can own a death or return. */
    public static function registeredEventActor(object $db, string $playthrough, array $actor): ?int {
        if (($actor['playthrough_id'] ?? null) !== $playthrough || strtoupper($actor['form_id']) === '0X00000014') {
            return null;
        }
        $rows = NpcDao::current($db)->linkedToActor($actor['form_id'], $actor['origin_plugin'], $playthrough);
        // A global profile still needs a link in this save. A name or bare reference cannot supply it.
        if (count($rows) !== 1 || ($rows[0]['scope_playthrough_id'] ?? $playthrough) !== $playthrough
            || $rows[0]['npc_name'] === 'The Narrator') {
            return null;
        }

        return (int) $rows[0]['actor_identity_id'];
    }

    /** Resolve an existing editor row only. A runtime form is a hint, never a substitute for the co-save UUID. */
    public static function editorIdForActor(object $db, string $playthrough, string $form, string $plugin, string $runtime): ?int
    {
        if (str_starts_with($form, '0xFF')) {
            $mapped = NpcRuntimeActorDao::current($db)->find($playthrough, $runtime);
            if ($mapped === null) {
                return null;
            }
            $actor = NpcRuntimeActor::fromMapped($mapped);

            return $actor->status() === 'active' && $actor->lastFormId() === substr($form, 2) ? $actor->characterId() : null;
        }
        $dao = NpcDao::current($db);
        $rows = str_starts_with($form, 'local-')
            ? $dao->linkedToPlacement(substr($form, 6), $plugin, $playthrough)
            : $dao->linkedToActor($form, $plugin, $playthrough);

        // Check scope after counting so an inconsistent second link still blocks the editor.
        if (count($rows) !== 1 || ($rows[0]['scope_playthrough_id'] ?? $playthrough) !== $playthrough) {
            return null;
        }
        return isset($rows[0]['id']) ? (int) $rows[0]['id'] : null;
    }

    /** `male` or `female` for the character linked to this wire speaker in its save, else null. */
    public static function genderOfActor(object $db, array $actor): ?string
    {
        $ids = [$actor['playthrough_id'] ?? null, $actor['form_id'] ?? null, $actor['origin_plugin'] ?? null];
        if (array_filter($ids, is_string(...)) !== $ids || str_starts_with($ids[1], '0xFF')) {
            return null;
        }
        $id = self::editorIdForActor($db, $ids[0], $ids[1], $ids[2], '');
        $gender = $id === null ? '' : strtolower(trim((string) (NpcDao::current($db)->row($id)['gender'] ?? '')));

        return in_array($gender, ['male', 'female'], true) ? $gender : null;
    }

    /** The whole row of one NPC, or null. @return array<string, mixed>|null */
    public static function row(int $id): ?array
    {
        return NpcDao::current()->row($id);
    }

    /** Preview or revalidate and apply a management action on one session. */
    public static function bulk(string $action, array $options, ?string $digest, #[\SensitiveParameter] string $key): array
    {
        return (new \Synth\Core\DbManager\Dao\NpcBulkDao(\Synth\Bootstrap::db()))->run($action, $options, $digest, $key);
    }

    /** Gender and race of the NPC with this reference id (the gallery's Reimagine hint), or null. @return array<string, mixed>|null */
    public static function genderAndRaceByRefid(string $refid): ?array
    {
        return NpcDao::current()->genderAndRaceByRefid($refid);
    }

    /** Sets one NPC's portrait (a path under data/pictures); false when the NPC does not exist. */
    public static function setPortrait(int $id, string $portrait): bool
    {
        return NpcDao::current()->setPortrait($id, $portrait);
    }

    /** @return array<string, list<array{id: int, name: string}>> */
    public static function portraitMediaMap(): array
    {
        return NpcDao::current()->portraitMediaMap();
    }

    /**
     * Lock the actor's NPC row FOR UPDATE, check any existing portrait before publishing a derivative when
     * $onlyIfMissing is true, and store the published media only when selected.
     *
     * @param callable(): string $publishMedia Produces and registers the derived portrait media_id when needed.
     * @return array{outcome: string, media_id: string, portrait: string}
     */
    public static function selectOrPublishCapturedPortrait(object $db, int $actorIdentityId, callable $publishMedia, bool $onlyIfMissing = false): array
    {
        $dao = NpcDao::current($db);
        $current = $dao->lockRowByActorIdentity($actorIdentityId);
        if ($current === null) {
            return ['outcome' => 'missing', 'media_id' => '', 'portrait' => ''];
        }

        // An existing portrait wins under the same row lock before any derivative JPEG is published.
        if ($onlyIfMissing) {
            $metadata = json_decode($current['metadata'] ?? '{}', true, 512, JSON_THROW_ON_ERROR);
            $existingPortrait = is_string($metadata['portrait'] ?? null) ? trim($metadata['portrait']) : '';
            $existingMediaId = is_string($metadata['portrait_media_id'] ?? null) ? trim($metadata['portrait_media_id']) : '';
            if ($existingPortrait !== '' || $existingMediaId !== '') {
                return ['outcome' => 'kept', 'media_id' => $existingMediaId, 'portrait' => $existingPortrait];
            }
        }

        $mediaId = (string) $publishMedia();
        if ($mediaId === '' || !$dao->setPortraitMedia((int) $current['id'], $mediaId)) {
            throw new \RuntimeException('NPC portrait metadata update failed.');
        }

        return ['outcome' => 'stored', 'media_id' => $mediaId, 'portrait' => ''];
    }

    /**
     * Resolve and lock the actor's NPC in the capture completion transaction before selecting the published media.
     * Returns ['outcome' => 'stored'|'kept'|'missing', 'media_id' => string, 'portrait' => string].
     *
     * @return array{outcome: string, media_id: string, portrait: string}
     */
    public static function selectCapturedPortrait(object $db, int $actorIdentityId, string $mediaId, bool $onlyIfMissing = false): array
    {
        return self::selectOrPublishCapturedPortrait($db, $actorIdentityId, static fn (): string => $mediaId, $onlyIfMissing);
    }

    /** Resolve and lock the actor's NPC in the capture completion transaction before selecting the published media. */
    public static function setCapturedPortrait(object $db, int $actorIdentityId, string $mediaId, bool $onlyIfMissing = false): bool
    {
        $result = self::selectCapturedPortrait($db, $actorIdentityId, $mediaId, $onlyIfMissing);
        if ($result['outcome'] === 'kept') {
            throw new \DomainException('The NPC already has a portrait.');
        }

        return $result['outcome'] === 'stored';
    }

    public static function setPrivateThoughts(int $id, ?bool $enabled): bool
    {
        return NpcDao::current()->setPrivateThoughts($id, $enabled);
    }

    public static function setOwnSwitch(int $id, string $key, ?bool $enabled): bool
    {
        return NpcDao::current()->setOwnSwitch($id, $key, $enabled);
    }

    /** @param list<string> $fields */
    public static function setDynamicProfileFields(int $id, array $fields): bool
    {
        return NpcDao::current()->setDynamicProfileFields($id, $fields);
    }

    /** How many NPCs override at least one of these settings (NpcDao::countSettingOverrides). */
    public static function countSettingOverrides(array $keys): int
    {
        return NpcDao::current()->countSettingOverrides($keys);
    }
}
