<?php

// Reads and writes core_gesture_variant_choice, the owner's gesture switches.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Doctrine\DBAL\ParameterType;

final class GestureVariantChoiceDao
{
    use UsesEntityManager;

    /** @return array<string, bool> */
    public function all(): array
    {
        $choices = [];
        foreach ($this->connection()->fetchAllAssociative(
            'SELECT donor_identity, enabled::int AS enabled FROM public.core_gesture_variant_choice') as $row) {
            $choices[(string) $row['donor_identity']] = (int) $row['enabled'] === 1;
        }

        return $choices;
    }

    public function save(string $cue, bool $enabled): void
    {
        $this->connection()->executeStatement(
            'INSERT INTO public.core_gesture_variant_choice (donor_identity, enabled) VALUES (?, ?)
             ON CONFLICT (donor_identity) DO UPDATE SET enabled = EXCLUDED.enabled, updated_at = now()',
            [$cue, $enabled], [ParameterType::STRING, ParameterType::BOOLEAN]
        );
    }

    public function forget(string $cue): void
    {
        $this->connection()->executeStatement('DELETE FROM public.core_gesture_variant_choice WHERE donor_identity = ?', [$cue]);
    }
}
