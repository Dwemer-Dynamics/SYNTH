<?php

// One row of core_response_log as pages and managers see it, copied out of the mapped row so changing it never touches the database.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\ResponseLogDao;
use Synth\Core\Entities\Base\AbstractResponseLog;

/** One row of core_response_log. */
final class ResponseLog extends AbstractResponseLog
{
    use CopiesMappedEntity;

    /** Copies a loaded row into an untracked system object. */
    public static function fromMapped(AbstractResponseLog $mapped): self
    {
        return self::copyOf($mapped);
    }

    /**
     * The Response Queue view: queue totals and the newest $limit lines, newest first. Read-only.
     *
     * @return array{summary: array{total: int, pending: int, delivered: int, latest_localts: ?int},
     *     items: list<array{rowid: int, localts: int, sent: int, actor: ?string, action: ?string, tag: ?string, text: ?string}>}
     */
    public static function queueView(int $limit): array
    {
        $dao = ResponseLogDao::current();
        $summary = $dao->queueSummary();
        $int = static fn (mixed $value): int => (int) ($value ?? 0);

        return [
            'summary' => ['total' => $int($summary['total'] ?? 0), 'pending' => $int($summary['pending'] ?? 0),
                'delivered' => $int($summary['delivered'] ?? 0),
                'latest_localts' => isset($summary['latest_localts']) ? (int) $summary['latest_localts'] : null],
            'items' => array_map(static fn (array $row): array => [
                'rowid' => $int($row['rowid']), 'localts' => $int($row['localts']), 'sent' => $int($row['sent']),
                'actor' => $row['actor'], 'action' => $row['action'], 'tag' => $row['tag'], 'text' => $row['text'],
            ], $dao->newest(max(1, min(500, $limit)))),
        ];
    }
}
