<?php

// Stores authored or overridden dynamic World Knowledge rules (public.core_worldknowledge_update_rule).

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use DomainException;
use Synth\Core\Entities\Base\AbstractWorldknowledgeUpdateRule;

final class WorldKnowledgeUpdateRuleDao
{
    use UsesEntityManager;

    public const STATUS_ACTIVE = 'active';
    public const STATUS_DISABLED = 'disabled';
    public const ORIGIN_MANUAL = 'manual';
    public const ORIGIN_IMPORT = 'import';
    public const MAX_ROWS = 2000;

    public function find(string $ruleId): ?AbstractWorldknowledgeUpdateRule
    {
        return $this->fresh()->find(AbstractWorldknowledgeUpdateRule::class, $ruleId);
    }

    /** @return list<AbstractWorldknowledgeUpdateRule> */
    public function findAll(int $limit = self::MAX_ROWS): array
    {
        return array_values(
            $this->fresh()->getRepository(AbstractWorldknowledgeUpdateRule::class)->findBy([], ['ruleId' => 'ASC'], max(1, $limit))
        );
    }

    /** @return array<string, array{rule: array<string, mixed>, status: string, origin: string, updated_at: string}> */
    public function all(): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT rule_id, rule, status, origin, updated_at FROM public.core_worldknowledge_update_rule '
            . 'ORDER BY created_at, rule_id LIMIT ' . self::MAX_ROWS
        );
        $all = [];
        foreach ($rows as $row) {
            $rule = json_decode((string) $row['rule'], true);
            if (is_array($rule)) {
                $all[(string) $row['rule_id']] = [
                    'rule' => $rule,
                    'status' => (string) $row['status'],
                    'origin' => (string) $row['origin'],
                    'updated_at' => (string) $row['updated_at'],
                ];
            }
        }

        return $all;
    }

    /**
     * Writes validated rules as authored, replacing rows with matching IDs.
     *
     * @param list<array<string, mixed>> $rules
     * @param array<string, string> $statuses
     */
    public function saveAll(array $rules, array $statuses = [], string $origin = self::ORIGIN_MANUAL): void
    {
        $origin = $origin === self::ORIGIN_IMPORT ? self::ORIGIN_IMPORT : self::ORIGIN_MANUAL;
        $connection = $this->connection();
        $run = static function () use ($connection, $rules, $statuses, $origin): void {
            $count = (int) $connection->fetchOne('SELECT count(*) FROM public.core_worldknowledge_update_rule');
            foreach ($rules as $rule) {
                $exists = $connection->fetchOne(
                    'SELECT 1 FROM public.core_worldknowledge_update_rule WHERE rule_id = :id',
                    ['id' => $rule['id']]
                ) !== false;
                if (!$exists && ++$count > self::MAX_ROWS) {
                    throw new DomainException('worldknowledge_update_rule_limit');
                }
                $connection->executeStatement(
                    'INSERT INTO public.core_worldknowledge_update_rule (rule_id, rule, status, origin) '
                    . 'VALUES (:id, CAST(:rule AS jsonb), :status, :origin) '
                    . 'ON CONFLICT (rule_id) DO UPDATE SET rule = EXCLUDED.rule, status = EXCLUDED.status, '
                    . 'origin = EXCLUDED.origin, updated_at = CURRENT_TIMESTAMP',
                    [
                        'id' => $rule['id'],
                        'rule' => json_encode($rule, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                        'status' => ($statuses[(string) $rule['id']] ?? self::STATUS_ACTIVE) === self::STATUS_DISABLED
                            ? self::STATUS_DISABLED : self::STATUS_ACTIVE,
                        'origin' => $origin,
                    ]
                );
            }
        };

        $driver = $connection->getDriver();
        $alreadyInTx = $driver instanceof \Synth\Core\Doctrine\SharedSessionDriver
            ? ($driver->session()->isTransactionIdle() === false)
            : $connection->isTransactionActive();
        if ($alreadyInTx) {
            $run();
        } elseif ($driver instanceof \Synth\Core\Doctrine\SharedSessionDriver) {
            $session = $driver->session();
            if (method_exists($session, 'withManagementTransaction')) {
                $session->withManagementTransaction(static function () use ($run): void {
                    $run();
                });
            } else {
                $tx = new SessionTransactionDao($session);
                if ($tx->begin() === false) {
                    throw new \RuntimeException('Unable to begin World Knowledge rule transaction.');
                }
                try {
                    $run();
                    if ($tx->commit() === false) {
                        throw new \RuntimeException('Unable to commit World Knowledge rule transaction.');
                    }
                } catch (\Throwable $error) {
                    $tx->rollback();
                    throw $error;
                }
            }
        } else {
            $this->inTransaction($run);
        }
    }

    /**
     * @param array<string, mixed>|null $bundled
     */
    public function setStatus(string $ruleId, string $status, ?array $bundled = null): bool
    {
        $connection = $this->connection();
        $changed = $connection->executeStatement(
            'UPDATE public.core_worldknowledge_update_rule SET status = :status, updated_at = CURRENT_TIMESTAMP WHERE rule_id = :id',
            ['status' => $status, 'id' => $ruleId]
        );
        if ($changed > 0) {
            return true;
        }
        if ($bundled === null || $status === self::STATUS_ACTIVE) {
            return $bundled !== null;
        }
        $connection->executeStatement(
            'INSERT INTO public.core_worldknowledge_update_rule (rule_id, rule, status) '
            . 'VALUES (:id, CAST(:rule AS jsonb), :status) ON CONFLICT (rule_id) DO NOTHING',
            [
                'id' => $ruleId,
                'rule' => json_encode($bundled, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'status' => $status,
            ]
        );

        return true;
    }

    public function delete(string $ruleId): bool
    {
        return $this->connection()->executeStatement(
            'DELETE FROM public.core_worldknowledge_update_rule WHERE rule_id = :id',
            ['id' => $ruleId]
        ) > 0;
    }
}
