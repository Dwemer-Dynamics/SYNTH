<?php

// Keep dashboard comparisons and writes on the same management session.
declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

final class WebSettingsDao {
    use UsesEntityManager;

    /** Publish the callback result only after commit. */
    public function write(\Closure $work): array {
        try {
            return $this->inTransaction(function () use ($work): array {
                $this->connection()->executeStatement("SET LOCAL lock_timeout = '500ms'");
                return $work();
            });
        } catch (\Doctrine\DBAL\Exception $error) {
            // The shared driver does not always retain SQLSTATE.
            if ($error->getPrevious()?->getCode() === '55P03' || str_contains($error->getMessage(), 'lock timeout')) {
                throw new \DomainException('Settings are busy. Try again shortly.', 503, $error);
            }
            throw $error;
        }
    }

    /** A missing row is distinct from a stored NULL. */
    public function image(string $key, bool $lock): ?array {
        return $this->connection()->fetchAssociative(
            "SELECT config_value, xmin::text AS version FROM public.core_config_setting
             WHERE scope = 'general' AND config_key = ?".($lock ? ' FOR UPDATE' : ''),
            [$key]
        ) ?: null;
    }

    /** Claim missing keys after comparison. A racing insert must never become an upsert target. */
    public function reserve(array $missing): void {
        foreach ($missing as $key) {
            if ($this->connection()->executeStatement(
                "INSERT INTO public.core_config_setting (scope, config_key) VALUES ('general', ?)
                 ON CONFLICT (scope, config_key) DO NOTHING", [$key]
            ) !== 1) {
                throw new \DomainException('Settings changed. Reload Global Settings.', 409);
            }
        }
    }
}
