<?php

// Owns core_item_description_request: the items the game reported without a description, the worker's claim of one, and
// the hourly count of model calls. The description itself goes to core_item_description_custom (ItemDescriptionCustomDao).

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Synth\Core\Entities\Base\AbstractItemDescriptionRequest;

/** Queues items for an automatic description and records each attempt. */
final class ItemDescriptionRequestDao
{
    use UsesEntityManager;

    // A claimed request whose worker never finished becomes due again after this long.
    private const CLAIM_LEASE = "interval '10 minutes'";
    // A failed request may be queued again by the game after this long.
    private const RETRY_DELAY = "interval '24 hours'";

    /** One row by its primary key, or null. */
    public function find(string $plugin, string $baseid): ?AbstractItemDescriptionRequest
    {
        return $this->fresh()->find(AbstractItemDescriptionRequest::class, ['plugin' => $plugin, 'baseid' => $baseid]);
    }

    /**
     * Queues an item once. A described or still queued item is never queued again; a failed one only after its retry
     * time. New items are refused while $maxQueued are already waiting. Returns queued, pending, described, tried or full.
     */
    public function admit(string $plugin, string $baseid, string $name, string $formType, string $gameData, int $maxQueued): string
    {
        $db = $this->connection();
        $changed = $db->executeStatement(
            'INSERT INTO public.core_item_description_request AS target (plugin, baseid, name, form_type, game_data) '
            .'SELECT ?, ?, ?, ?, CAST(? AS jsonb) '
            ."WHERE (SELECT count(*) FROM public.core_item_description_request WHERE state = 'queued') < ? "
            .'ON CONFLICT (plugin, baseid) DO UPDATE SET name = EXCLUDED.name, form_type = EXCLUDED.form_type, '
            ."game_data = EXCLUDED.game_data, state = 'queued', requested_at = now(), retry_after = NULL "
            ."WHERE target.state = 'failed' AND target.retry_after <= now()",
            [$plugin, $baseid, $name, $formType, $gameData, $maxQueued]
        );
        if ($changed === 1) {
            return 'queued';
        }
        $state = $db->fetchOne('SELECT state FROM public.core_item_description_request WHERE plugin = ? AND baseid = ?', [$plugin, $baseid]);

        return match ($state) {
            'queued' => 'pending',
            'described' => 'described',
            'failed' => 'tried',
            default => 'full',
        };
    }

    /** Queued requests the worker may claim now. */
    public function dueCount(): int
    {
        return (int) $this->connection()->fetchOne(
            "SELECT count(*) FROM public.core_item_description_request WHERE state = 'queued' "
            .'AND (attempted_at IS NULL OR attempted_at < now() - '.self::CLAIM_LEASE.')'
        );
    }

    /** Model calls started in the last hour (every claim is one). */
    public function attemptsInLastHour(): int
    {
        return (int) $this->connection()->fetchOne(
            "SELECT count(*) FROM public.core_item_description_request WHERE attempted_at > now() - interval '1 hour'"
        );
    }

    /**
     * Claims the oldest due request for one attempt and returns it, or null when none is due. The claim is committed before
     * the model is asked, so a crashed run costs one attempt of the hourly budget and never loops.
     *
     * @return array{plugin: string, baseid: string, name: string, form_type: string, game_data: string}|null
     */
    public function claimNext(): ?array
    {
        $row = $this->connection()->fetchAssociative(
            'UPDATE public.core_item_description_request SET attempts = attempts + 1, attempted_at = now() '
            .'WHERE (plugin, baseid) = (SELECT plugin, baseid FROM public.core_item_description_request '
            ."WHERE state = 'queued' AND (attempted_at IS NULL OR attempted_at < now() - ".self::CLAIM_LEASE.') '
            .'ORDER BY requested_at, plugin, baseid LIMIT 1 FOR UPDATE SKIP LOCKED) '
            .'RETURNING plugin, baseid, name, form_type, game_data::text AS game_data'
        );

        return $row === false ? null : array_map('strval', $row);
    }

    /** Closes a claimed request: described for good, or failed until its retry time. */
    public function finish(string $plugin, string $baseid, bool $described): void
    {
        $this->connection()->executeStatement(
            $described
                ? "UPDATE public.core_item_description_request SET state = 'described', retry_after = NULL WHERE plugin = ? AND baseid = ?"
                : "UPDATE public.core_item_description_request SET state = 'failed', retry_after = now() + ".self::RETRY_DELAY
                    .' WHERE plugin = ? AND baseid = ?',
            [$plugin, $baseid]
        );
    }
}
