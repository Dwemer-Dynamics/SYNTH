<?php

// One recorded change of an NPC's authored profile (core_npc_profile_revision) as pages and managers see it, and the
// fixed list of profile fields a change records and a revert writes back.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\NpcProfileRevisionDao;
use Synth\Core\Entities\Base\AbstractNpcProfileRevision;

/** One row of core_npc_profile_revision. */
final class NpcProfileRevision extends AbstractNpcProfileRevision
{
    use CopiesMappedEntity;

    /**
     * The core_npc columns a change records: the authored profile text. Name, favorite, lock, voice, profile assignment,
     * dynamic profile switch, metadata, extended data and the legacy relationships text are left out.
     */
    public const FIELDS = [
        'prompt_head', 'core', 'base', 'npc_static_bio', 'personality', 'occupation', 'appearance', 'skills',
        'speechstyle', 'goals', 'emote_moods', 'worldknowledge_tags', 'tags',
    ];

    /** The roleplay text the in-game Profile edits, keyed as the page names it, with its core_npc column. */
    public const ROLEPLAY = ['personality' => 'personality', 'background' => 'npc_static_bio', 'speech' => 'speechstyle',
        'goals' => 'goals'];

    /** UTF-8 bytes per roleplay field the in-game editor reads and writes; longer text stays a dashboard edit. */
    public const ROLEPLAY_LIMIT = 4000;

    /** Who made a change: the NPC editor, a revert there, a game request, or other server work (AI Generate, templates). */
    public const SOURCES = ['web', 'revert', 'game', 'server'];

    /** Changes kept per NPC; older ones are dropped. */
    public const RETENTION = 30;

    /** Copies a loaded row into an untracked system object. */
    public static function fromMapped(AbstractNpcProfileRevision $mapped): self
    {
        return self::copyOf($mapped);
    }

    /** Generation owns only supplied profile text and its completion flags. Keep explicit blanks as clears. */
    public static function saveGenerated(string $name, array $fields, bool $stamp, ?string $source, int $gamets, ?array $attempt = null): bool {
        $changes = array_intersect_key($fields, array_flip(self::FIELDS));
        if (!$changes) {
            return false;
        }
        foreach ($changes as $field => $value) {
            if ($value !== null && !is_string($value)) {
                return false;
            }
            if ($value === '') {
                $changes[$field] = null;
            }
        }
        $target = (new \Synth\Core\DbManager\Characters\NpcMaster())->getByName($name);
        if (!$target || $target['actor_identity_id'] !== null
            || ($attempt !== null && ($attempt['id'] !== (int) $target['id'] || empty($attempt['job'])))) {
            return false;
        }
        $flags = [];
        if ($source === 'manual' || $source === 'auto') {
            $flags = [
                'auto_profile_pending' => false,
                'auto_profile_generated' => true,
                'auto_profile_generated_by' => $source,
                'auto_profile_generated_at_gamets' => $gamets,
            ];
        }
        NpcProfileRevisionDao::current()->saveGenerated(
            (int) $target['id'], $name, $changes, $flags, $stamp ? $gamets : null, $attempt['job'] ?? null
        );

        return true;
    }

    /** The allowlisted fields of a row, each text or null; an empty text counts as null. @return array<string, ?string> */
    public static function profileOf(array $row): array
    {
        $profile = [];
        foreach (self::FIELDS as $field) {
            $value = $row[$field] ?? null;
            $profile[$field] = is_scalar($value) && (string) $value !== '' ? (string) $value : null;
        }

        return $profile;
    }

    /** The allowlisted fields whose values differ. @return list<string> */
    public static function changedFields(array $before, array $after): array
    {
        $before = self::profileOf($before);
        $after = self::profileOf($after);

        return array_values(array_filter(self::FIELDS, static fn (string $field): bool => $before[$field] !== $after[$field]));
    }

    /**
     * An NPC's recorded changes, newest first, with the witness a revert must send and the current profile.
     *
     * @return array{npc_id: int, revision: int, retention: int, current: array<string, ?string>, locked: bool, versions: list<array<string, mixed>>}|null
     */
    public static function history(int $npcId): ?array
    {
        $dao = NpcProfileRevisionDao::current();
        $current = $dao->currentProfile($npcId);
        if ($current === null) {
            return null;
        }

        return ['npc_id' => $npcId, 'revision' => $dao->witness($npcId), 'retention' => self::RETENTION,
            'current' => $current['profile'], 'locked' => $current['locked'], 'versions' => $dao->listForNpc($npcId)];
    }

    /** Runs one NPC editor write and records the profile change it made. */
    public static function recordedEdit(int $npcId, \Closure $write, ?array &$change = null): mixed
    {
        return NpcProfileRevisionDao::current()->withRecordedEdit($npcId, 'web', $write, $change);
    }

    /**
     * Puts back the profile the NPC had before one recorded change.
     *
     * @return array{outcome: string, revision: int}
     */
    public static function revert(int $npcId, int $revisionId, int $expectedRevision): array
    {
        return NpcProfileRevisionDao::current()->revert($npcId, $revisionId, $expectedRevision);
    }

    /**
     * Stores a Hypnosis answer while the profile is still the one read before the model call; see the DAO.
     *
     * @return array{outcome: string, revision: int}
     */
    public static function hypnotize(int $npcId, int $expectedRevision, array $expected, array $values): array
    {
        return NpcProfileRevisionDao::current()->hypnotize($npcId, $expectedRevision, $expected, $values);
    }

    /** Whether an unlocked, non-object NPC has no appearance yet; see the DAO. */
    public static function wantsAppearance(int $npcId, bool $createdOnly): bool
    {
        return NpcProfileRevisionDao::current()->wantsAppearance($npcId, $createdOnly);
    }

    /** Writes a described appearance while the NPC still wants one; see the DAO. */
    public static function fillAppearance(int $npcId, bool $createdOnly, string $appearance): bool
    {
        return NpcProfileRevisionDao::current()->fillAppearance($npcId, $createdOnly, $appearance);
    }

    /** Assignment and middle-term memory have a separate witness from authored biography history. */
    public static function chatProfile(array $request): array
    {
        return NpcProfileRevisionDao::current()->chatProfile($request);
    }

    /** Keep comparison, one selection and its confirmed readback on the same session. */
    public static function modelSelection(array $owner, \Closure $project): array {
        return NpcProfileRevisionDao::current()->modelSelection($owner, $project);
    }

    /** Resolve the settings target inside the acknowledged scene. */
    public static function inspectProfiles(array $request): array
    {
        ['active' => $active, 'default' => $default, 'rows' => $rows, 'edit' => $edit] =
            NpcProfileRevisionDao::current()->inspectProfiles($request);
        $profiles = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            if ($row['slot'] <= 0 && $id !== ($active ?: $default)) {
                continue;
            }
            $profiles[] = [
                'id' => $id, 'label' => (string) $row['label'], 'slot' => max(0, (int) $row['slot']),
                'current' => $id === ($active ?: $default), 'default' => $id === $default,
                'models' => [isset($row['first']), isset($row['second']), isset($row['third']), isset($row['fourth'])],
                'rotation' => filter_var($row['rotation'], FILTER_VALIDATE_BOOLEAN),
                'memory' => in_array(strtolower(trim($row['memory'] ?? '')), ['1','t','true','yes','on'], true),
                'backups' => count(Profile::dialogueFallbackConnectorIds($row)),
            ];
        }
        return ['assigned' => $active !== 0, 'profiles' => $profiles, 'edit' => $edit];
    }
}
