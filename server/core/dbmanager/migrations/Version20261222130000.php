<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261222130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep Spectator policy, runtime acknowledgements and original request admissions';
    }

    public static function statements(): array
    {
        return [
            <<<'SQL'
            DO $upgrade$
            DECLARE
                pristine boolean;
            BEGIN
                LOCK TABLE public.core_runtime_session, public.core_request_execution, public.core_config_setting
                    IN ACCESS EXCLUSIVE MODE;
                SELECT NOT EXISTS (
                    SELECT FROM pg_attribute WHERE NOT attisdropped
                    AND attrelid IN ('public.core_config_setting'::regclass, 'public.core_runtime_session'::regclass,
                                     'public.core_request_execution'::regclass)
                    AND attname IN ('spectator_epoch', 'spectator_revision', 'spectator_enabled',
                                    'spectator_generation', 'spectator_verifier', 'spectator_applied', 'spectator_context_sequence')
                ) INTO pristine;
                IF pristine THEN
                    ALTER TABLE public.core_config_setting ADD COLUMN spectator_epoch uuid;
                    ALTER TABLE public.core_config_setting ADD COLUMN spectator_revision bigint;
                    ALTER TABLE public.core_runtime_session ADD COLUMN spectator_epoch uuid;
                    ALTER TABLE public.core_runtime_session ADD COLUMN spectator_generation bigint;
                    ALTER TABLE public.core_runtime_session ADD COLUMN spectator_verifier text;
                    ALTER TABLE public.core_runtime_session ADD COLUMN spectator_applied bigint;
                    ALTER TABLE public.core_request_execution ADD COLUMN spectator_epoch uuid;
                    ALTER TABLE public.core_request_execution ADD COLUMN spectator_revision bigint;
                    ALTER TABLE public.core_request_execution ADD COLUMN spectator_enabled boolean;
                    ALTER TABLE public.core_request_execution ADD COLUMN spectator_context_sequence bigint;

                    INSERT INTO public.core_config_setting (scope, config_key, config_value, spectator_epoch, spectator_revision)
                    VALUES ('general', 'player.spectator', '0', gen_random_uuid(), 0)
                    ON CONFLICT (scope, config_key) DO UPDATE SET
                        config_value = '0', spectator_epoch = EXCLUDED.spectator_epoch, spectator_revision = 0
                    WHERE lower(trim(core_config_setting.config_value)) IN ('0','false','no','off');
                END IF;

                IF EXISTS (
                    SELECT FROM (VALUES
                        ('public.core_config_setting'::regclass, 'spectator_epoch', 'uuid'::regtype),
                        ('public.core_config_setting'::regclass, 'spectator_revision', 'bigint'::regtype),
                        ('public.core_runtime_session'::regclass, 'spectator_epoch', 'uuid'::regtype),
                        ('public.core_runtime_session'::regclass, 'spectator_generation', 'bigint'::regtype),
                        ('public.core_runtime_session'::regclass, 'spectator_verifier', 'text'::regtype),
                        ('public.core_runtime_session'::regclass, 'spectator_applied', 'bigint'::regtype),
                        ('public.core_request_execution'::regclass, 'spectator_epoch', 'uuid'::regtype),
                        ('public.core_request_execution'::regclass, 'spectator_revision', 'bigint'::regtype),
                        ('public.core_request_execution'::regclass, 'spectator_enabled', 'boolean'::regtype),
                        ('public.core_request_execution'::regclass, 'spectator_context_sequence', 'bigint'::regtype)
                    ) AS expected(rel, col, typ)
                    LEFT JOIN pg_attribute a ON a.attrelid = rel AND a.attname = col AND NOT a.attisdropped
                    JOIN pg_class t ON t.oid = rel
                    WHERE a.attname IS NULL OR a.atttypid <> typ OR a.atttypmod <> -1 OR a.attnotnull
                       OR a.atthasdef OR a.atthasmissing OR a.attgenerated <> '' OR a.attidentity <> ''
                       OR t.relkind <> 'r' OR t.relpersistence <> 'p'
                ) THEN
                    RAISE EXCEPTION 'Incompatible Spectator storage';
                END IF;
                IF NOT EXISTS (
                    SELECT FROM public.core_config_setting WHERE scope = 'general' AND config_key = 'player.spectator'
                    AND spectator_epoch IS NOT NULL AND spectator_revision >= 0
                    AND config_value = (spectator_revision % 2)::text
                ) THEN
                    RAISE EXCEPTION 'Missing, unversioned active or malformed Spectator policy';
                END IF;
            END $upgrade$
            SQL,
        ];
    }

    public function up(Schema $schema): void
    {
        foreach (self::statements() as $statement) {
            $this->addSql($statement);
        }
    }

    // Keep settings when reverting the migration ledger.
    public function down(Schema $schema): void
    {
    }
}
