<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

// Authored relationship signals (docs/AUTHORED-RELATIONSHIPS.md#signals): one jsonb object per directed pair in
// core_relationship_config, the author's recent interaction, best and worst memory and their deltas.
// - Existing rows get the empty object (three empty texts and two null deltas); no other column or row changes.
// - The check keeps exactly the five keys: texts of at most 240 characters, deltas null or an integer from -100 to 100.
// - Signals are never read for a prompt; RelationshipConfigDao::readForPrompt() does not select them.
// Every statement is idempotent, so a re-run changes nothing.
final class Version20261208170000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add signals to core_relationship_config';
    }

    public function isTransactional(): bool
    {
        return true;
    }

    /** The statements of up(). */
    public static function statements(): array
    {
        return [
            <<<'SQL'
            ALTER TABLE public.core_relationship_config ADD COLUMN IF NOT EXISTS signals jsonb
                DEFAULT '{"last": "", "best": "", "worst": "", "best_delta": null, "worst_delta": null}'::jsonb NOT NULL
            SQL,
            <<<'SQL'
            DO $$
            BEGIN
                IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid = 'public.core_relationship_config'::regclass
                        AND conname = 'core_relationship_config_signals_check') THEN
                    ALTER TABLE public.core_relationship_config ADD CONSTRAINT core_relationship_config_signals_check CHECK (
                        jsonb_typeof(signals) = 'object'
                        AND signals ?& ARRAY['last', 'best', 'worst', 'best_delta', 'worst_delta']
                        AND (signals - ARRAY['last', 'best', 'worst', 'best_delta', 'worst_delta']) = '{}'::jsonb
                        AND jsonb_typeof(signals->'last') = 'string' AND char_length(signals->>'last') <= 240
                        AND jsonb_typeof(signals->'best') = 'string' AND char_length(signals->>'best') <= 240
                        AND jsonb_typeof(signals->'worst') = 'string' AND char_length(signals->>'worst') <= 240
                        AND jsonb_typeof(signals->'best_delta') IN ('null', 'number')
                        AND jsonb_typeof(signals->'worst_delta') IN ('null', 'number')
                        AND (jsonb_typeof(signals->'best_delta') = 'null' OR ((signals->>'best_delta')::numeric BETWEEN -100 AND 100
                            AND (signals->>'best_delta')::numeric = trunc((signals->>'best_delta')::numeric)))
                        AND (jsonb_typeof(signals->'worst_delta') = 'null' OR ((signals->>'worst_delta')::numeric BETWEEN -100 AND 100
                            AND (signals->>'worst_delta')::numeric = trunc((signals->>'worst_delta')::numeric)))
                    );
                END IF;
            END
            $$
            SQL,
        ];
    }

    public function up(Schema $schema): void
    {
        foreach (self::statements() as $statement) {
            $this->addSql($statement);
        }
    }

    // As for the other migrations here, revertTo() removes only the ledger record; the column stays, because removing it would
    // delete what authors wrote.
    public function down(Schema $schema): void
    {
    }
}
