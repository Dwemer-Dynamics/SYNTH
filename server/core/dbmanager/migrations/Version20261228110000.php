<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261228110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Serialize recent history confirmation with writers in its save and session';
    }

    public static function statements(): array
    {
        return [
            <<<'SQL'
            CREATE OR REPLACE FUNCTION public.synth_recent_history_writer() RETURNS trigger
            LANGUAGE plpgsql AS $guard$
            BEGIN
                IF TG_OP <> 'INSERT' THEN
                    PERFORM pg_advisory_xact_lock_shared(hashtextextended('recent:save:' || OLD.playthrough_id, 0));
                    PERFORM pg_advisory_xact_lock_shared(hashtextextended('recent:session:' || OLD.session_id, 0));
                END IF;
                IF TG_OP = 'INSERT' OR (TG_OP = 'UPDATE' AND
                    (NEW.playthrough_id, NEW.session_id) IS DISTINCT FROM (OLD.playthrough_id, OLD.session_id)) THEN
                    PERFORM pg_advisory_xact_lock_shared(hashtextextended('recent:save:' || NEW.playthrough_id, 0));
                    PERFORM pg_advisory_xact_lock_shared(hashtextextended('recent:session:' || NEW.session_id, 0));
                END IF;
                IF TG_OP = 'DELETE' THEN RETURN OLD; END IF;
                RETURN NEW;
            END;
            $guard$
            SQL,
            'DROP TRIGGER IF EXISTS synth_recent_history_writer ON public.core_history_event',
            'CREATE TRIGGER synth_recent_history_writer BEFORE INSERT OR UPDATE OR DELETE ON public.core_history_event
                FOR EACH ROW EXECUTE FUNCTION public.synth_recent_history_writer()',
            'DROP TRIGGER IF EXISTS synth_recent_history_writer ON public.core_runtime_context',
            'CREATE TRIGGER synth_recent_history_writer BEFORE INSERT OR UPDATE OR DELETE ON public.core_runtime_context
                FOR EACH ROW EXECUTE FUNCTION public.synth_recent_history_writer()',
        ];
    }

    public function up(Schema $schema): void
    {
        foreach (self::statements() as $statement) {
            $this->addSql($statement);
        }
    }

    public function down(Schema $schema): void
    {
        // Ledger rollback retains the installed schema, including both writer guards.
    }
}
