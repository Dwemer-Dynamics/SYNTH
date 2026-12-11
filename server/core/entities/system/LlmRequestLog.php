<?php

// One logged LLM request, as application code and the replay tool see it.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use DateTimeImmutable;
use Synth\Core\DbManager\Dao\LlmRequestLogDao;
use Synth\Core\Entities\Base\AbstractLlmRequestLog;


/** One row of core_llm_request_log, copied out of the loaded entity. */
final class LlmRequestLog extends AbstractLlmRequestLog
{
    use CopiesMappedEntity;

    /** Copies a loaded row into an untracked system object. */
    public static function fromMapped(AbstractLlmRequestLog $mapped): self
    {
        return self::copyOf($mapped);
    }

    /** True once the request ended, whatever the outcome. */
    public function isFinished(): bool
    {
        return $this->status !== self::STATUS_RUNNING;
    }

    /**
     * Recorded cost of [$start, $end) as USD decimal strings: the overall count and total, and one total per purpose. A
     * request with no cost figure counts as missing, never as a zero, and a missing total stays null.
     *
     * @return array{request_count: int, missing_cost_count: int, zero_cost_count: int, currency: string,
     *     total_amount: ?string, totals: list<array{purpose: ?string, amount: ?string, request_count: int}>}
     */
    public static function costBreakdown(DateTimeImmutable $start, DateTimeImmutable $end): array
    {
        $summary = ['request_count' => 0, 'missing_cost_count' => 0, 'zero_cost_count' => 0, 'currency' => 'USD',
            'total_amount' => null, 'totals' => []];
        foreach (LlmRequestLogDao::current()->costBreakdown($start, $end) as $row) {
            if ($row['overall'] === 1) {
                $summary['request_count'] = $row['requests'];
                $summary['missing_cost_count'] = $row['requests'] - $row['recorded'];
                $summary['zero_cost_count'] = $row['zeros'];
                $summary['total_amount'] = $row['total'];
            } else {
                $summary['totals'][] = ['purpose' => $row['purpose'], 'amount' => $row['total'], 'request_count' => $row['recorded']];
            }
        }

        return $summary;
    }

    /** @return list<array{purpose: string, requests: int}> the recorded purposes, for the Request Logs filter */
    public static function purposes(): array
    {
        return LlmRequestLogDao::current()->purposes();
    }

    /** One logged request by id, or null (the Server Logs Diagnose assistant). */
    public static function findById(int $id): ?self
    {
        $mapped = LlmRequestLogDao::current()->find($id);

        return $mapped === null ? null : self::fromMapped($mapped);
    }

    /** @return list<self> the newest logged requests, newest first */
    public static function recent(int $limit): array
    {
        return array_map(self::fromMapped(...), LlmRequestLogDao::current()->recent($limit));
    }

    /** True when the stored driver input is whole, so a replay sends what was originally sent. */
    public function isReplayable(): bool
    {
        return !$this->requestTruncated && is_array($this->request['messages'] ?? null);
    }
}
