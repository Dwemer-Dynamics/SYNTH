<?php

// One row of core_playthrough_profile as pages and managers see it, copied out of the mapped row so changing it never touches the database.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\Entities\Base\AbstractPlaythroughProfile;

/** One row of core_playthrough_profile. */
final class PlaythroughProfile extends AbstractPlaythroughProfile
{
    use CopiesMappedEntity;

    /** Copies a loaded row into an untracked system object. */
    public static function fromMapped(AbstractPlaythroughProfile $mapped): self
    {
        return self::copyOf($mapped);
    }

    /** List inactive runtime ids or read the direct row counts for one of them. */
    public static function inactiveImpact(?string $id, string $after): ?array
    {
        return \Synth\Core\DbManager\Dao\PlaythroughProfileDao::shared()->inactiveImpact($id, $after);
    }

    /** List detached scopes independently of the runtime selector. */
    public static function timelines(string $after, bool $includeState = false, bool $deleted = false): array {
        return \Synth\Core\DbManager\Dao\TimelineArchiveDao::shared()->catalogue($after, $includeState, $deleted);
    }

    /** Review or commit moving copies to Recovery. @param list<string> $ids */
    public static function timelineRemove(array $ids, ?array $review): ?array {
        return \Synth\Core\DbManager\Dao\TimelineArchiveDao::shared()->remove($ids, $review);
    }

    /** Put a deleted copy back in the list. */
    public static function timelineRecover(string $id): ?array {
        return \Synth\Core\DbManager\Dao\TimelineArchiveDao::shared()->recover($id);
    }

    /** History kept after an older save was loaded, one row per abandoned line of play. */
    public static function otherTimelines(): array {
        return \Synth\Core\DbManager\Dao\TimelineBranchDao::shared()->hidden();
    }

    /** Friendly save labels keyed by playthrough_id. */
    public static function saveLabels(): array
    {
        return \Synth\Core\DbManager\Dao\PlaythroughProfileDao::shared()->saveLabels();
    }

    /** Sets or clears a friendly save name for a playthrough. */
    public static function renameSave(string $playthroughId, string $saveName): ?array
    {
        return \Synth\Core\DbManager\Dao\PlaythroughProfileDao::shared()->renameSave($playthroughId, $saveName);
    }

    /** Read one page of archived replies. */
    public static function timelineEntries(string $id, int $offset): array {
        return \Synth\Core\DbManager\Dao\TimelineArchiveDao::shared()->read($id, $offset);
    }

    /** Review or commit an inactive snapshot or its independent copy. */
    public static function timelineCapture(string $id, ?string $snapshot, string $label, ?array $review): ?array {
        return \Synth\Core\DbManager\Dao\TimelineArchiveDao::shared()->capture($id, $snapshot, $label, $review);
    }

    /** Review or commit a state copy or a restore with an undo copy. */
    public static function timelineState(string $source, ?string $archive, string $label, ?array $review, bool $branch = false): ?array {
        return \Synth\Core\DbManager\Dao\TimelineStateDao::shared()->change($source, $archive, $label, $review, $branch);
    }

    /** Review a history bookmark or change the matching save's future history parent. */
    public static function timelineHistory(string $source, ?string $archive, string $label, ?array $review): ?array {
        return \Synth\Core\DbManager\Dao\TimelineStateDao::shared()->history($source, $archive, $label, $review);
    }

    /** Why deleting an inactive runtime playthrough would be refused now ('active', 'not_found', 'stale'), or null. */
    public static function deleteRefusal(string $id, string $digest): ?string
    {
        return \Synth\Core\DbManager\Dao\PlaythroughDeleteDao::shared()->refusal($id, $digest);
    }

    /**
     * Deletes an inactive runtime playthrough's AI data when its impact counts still match $digest. The caller makes the
     * safety backup first. @return array<string, mixed>
     */
    public static function deleteInactive(string $id, string $digest): array
    {
        return \Synth\Core\DbManager\Dao\PlaythroughDeleteDao::shared()->delete($id, $digest);
    }
}
