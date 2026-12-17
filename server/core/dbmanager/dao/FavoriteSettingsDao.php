<?php

// Store only the shared Common list. Ordinary configuration writes cannot change this row.
declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

final class FavoriteSettingsDao {
    use UsesEntityManager;

    private const ROW = "scope = 'meta' AND config_key = 'ui.favorite_settings'";

    /** A missing row and an explicitly empty list have different meanings. */
    public function read(bool $lock = false): ?array {
        $row = $this->connection()->fetchAssociative(
            'SELECT config_value, xmin::text AS version FROM public.core_config_setting WHERE '
            . self::ROW . ($lock ? ' FOR UPDATE' : '')
        );
        return $row === false ? null : $row;
    }

    /** Compare under lock and verify the stored result before committing. */
    public function change(\Closure $change, bool $join): array {
        $db = $this->connection();
        $active = $db->getDriver() instanceof \Synth\Core\Doctrine\SharedSessionDriver
            ? pg_transaction_status($db->getNativeConnection()) === PGSQL_TRANSACTION_INTRANS
            : $db->isTransactionActive();
        // Flat edits must join the caller's session and switch locks. Web edits own their commit.
        if ($active !== $join) {
            throw new \LogicException('Unexpected favorite settings transaction.');
        }
        $write = function () use ($change): array {
            $before = $this->read(true);
            $value = $change($before);
            // A missing row cannot be locked. Only the successful inserter may acknowledge a first edit.
            $sql = $before === null
                ? "INSERT INTO public.core_config_setting (scope, config_key, config_value)
                   VALUES ('meta', 'ui.favorite_settings', ?) ON CONFLICT (scope, config_key) DO NOTHING"
                : 'UPDATE public.core_config_setting SET config_value = ?, updated_at = CURRENT_TIMESTAMP WHERE ' . self::ROW;
            if ($this->connection()->executeStatement($sql, [$value]) !== 1) {
                throw new \DomainException();
            }
            $after = $this->read();
            if (($after['config_value'] ?? null) !== $value) {
                throw new \RuntimeException('Favorite settings readback failed.');
            }
            return $after;
        };
        return $join ? $write() : $this->inTransaction($write);
    }
}
