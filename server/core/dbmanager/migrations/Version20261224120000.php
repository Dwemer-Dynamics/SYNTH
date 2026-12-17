<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261224120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add named NPC dialogue modes without changing existing profile slots';
    }

    /** Statements shared with the schema owner. */
    public static function statements(): array
    {
        return [
            <<<'SQL'
            CREATE TABLE IF NOT EXISTS public.core_chat_mode (
                id serial PRIMARY KEY,
                mode_key text NOT NULL UNIQUE,
                name text NOT NULL,
                connector_id integer REFERENCES public.core_llm_connector(id) ON DELETE SET NULL,
                position integer NOT NULL DEFAULT 0 CHECK (position BETWEEN 0 AND 999),
                icon text NOT NULL DEFAULT 'chat' CHECK (icon IN ('chat','bolt','shield','star','heart','brain','moon','sun')),
                color text NOT NULL DEFAULT '' CHECK (color = '' OR color ~ '^#[0-9a-fA-F]{6}$'),
                in_rotation boolean NOT NULL DEFAULT true,
                CONSTRAINT core_chat_mode_key_check CHECK (mode_key ~ '^[a-z][a-z0-9_]{0,31}$' AND mode_key <> 'rotate'),
                CONSTRAINT core_chat_mode_length_check CHECK (length(name) BETWEEN 1 AND 40),
                CONSTRAINT core_chat_mode_name_check CHECK (name ~ '[^[:space:]]' AND name !~ '[[:cntrl:]]|##')
            )
            SQL,
            <<<'SQL'
            CREATE OR REPLACE FUNCTION public.synth_chat_mode_guard() RETURNS trigger LANGUAGE plpgsql AS $guard$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    IF OLD.mode_key = 'standard' THEN
                        RAISE EXCEPTION 'Standard cannot be deleted' USING ERRCODE = '23514';
                    END IF;
                    RETURN OLD;
                END IF;
                -- PostgreSQL space classes vary with locale. Include non-breaking and Unicode spaces from the wire contract.
                IF NEW.name !~ U&'[^[:space:]\00A0\1680\2000-\200A\2028\2029\202F\205F\3000\FEFF]' THEN
                    RAISE EXCEPTION 'A chat mode needs a visible name' USING ERRCODE = '23514';
                END IF;
                IF TG_OP = 'UPDATE' THEN
                    IF NEW.mode_key IS DISTINCT FROM OLD.mode_key THEN
                        RAISE EXCEPTION 'Chat mode keys cannot be changed' USING ERRCODE = '23514';
                    END IF;
                    RETURN NEW;
                END IF;
                -- Serialize simultaneous additions from different dashboard tabs.
                PERFORM pg_advisory_xact_lock(hashtext('synth.core_chat_mode'));
                IF (SELECT count(*) FROM public.core_chat_mode) >= 8 THEN
                    RAISE EXCEPTION 'At most eight chat modes' USING ERRCODE = '23514';
                END IF;
                IF NEW.mode_key IS NULL THEN
                    NEW.mode_key := 'm_' || left(replace(gen_random_uuid()::text, '-', ''), 24);
                END IF;
                RETURN NEW;
            END;
            $guard$
            SQL,
            'DROP TRIGGER IF EXISTS synth_chat_mode_guard ON public.core_chat_mode',
            'CREATE TRIGGER synth_chat_mode_guard BEFORE INSERT OR UPDATE OF mode_key, name OR DELETE ON public.core_chat_mode
                FOR EACH ROW EXECUTE FUNCTION public.synth_chat_mode_guard()',
            // A replay must not resurrect Powerful after the user removes it.
            "INSERT INTO public.core_chat_mode (mode_key, name, position, icon)
                SELECT * FROM (VALUES ('standard','Standard',0,'chat'), ('powerful','Powerful',1,'shield')) AS seed
                WHERE NOT EXISTS (SELECT 1 FROM public.core_chat_mode)",
        ];
    }

    public function up(Schema $schema): void
    {
        foreach (self::statements() as $statement) {
            $this->addSql($statement);
        }
    }

    // As with other SYNTH migrations, reverting the ledger keeps the user's data.
    public function down(Schema $schema): void
    {
    }
}
