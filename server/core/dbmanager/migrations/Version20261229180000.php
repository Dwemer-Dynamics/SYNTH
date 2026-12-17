<?php

// Preserve historical positions separately from receipt-bound Background Life samples.

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261229180000 extends AbstractMigration {
    // Existing membership alone cannot establish which actor was selected.
    public function getDescription(): string {
        return 'Bind Background Life position samples to verified enrollment grants';
    }

    // A ledger-only downgrade leaves all objects intact. Never replace a guard on replay.
    // The owner verifies the complete manifest before committing either path.
    public function up(Schema $schema): void {
        if ($this->connection->fetchOne("SELECT to_regclass('public.core_bgl_position_snapshot') IS NOT NULL")) {
            return;
        }

        $this->addSql(<<<'SQL'
            -- Every plugin and spelling of a form shares one guard.
            CREATE FUNCTION public.bgl_form_key(scope_id text, form text)
            RETURNS bigint LANGUAGE sql IMMUTABLE STRICT AS $$
                SELECT hashtextextended('synth-bgl-owner:' || scope_id || ':' || upper(form), 0)
            $$
            SQL);
        $this->addSql(<<<'SQL'
            -- Writers share locks with other writers, including opposite-order multi-row changes.
            -- Ignore observation-only updates. A move affects both the source and destination.
            CREATE FUNCTION public.guard_bgl_identity_write() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'UPDATE' AND (OLD.id, OLD.game, OLD.playthrough_id, OLD.full_form_id, OLD.origin_plugin)
                    IS NOT DISTINCT FROM (NEW.id, NEW.game, NEW.playthrough_id, NEW.full_form_id, NEW.origin_plugin) THEN
                    RETURN NEW;
                END IF;
                IF TG_OP <> 'INSERT' AND OLD.game = 'fo4' THEN
                    PERFORM pg_advisory_xact_lock_shared(public.bgl_form_key(OLD.playthrough_id, OLD.full_form_id));
                END IF;
                IF TG_OP <> 'DELETE' AND NEW.game = 'fo4' THEN
                    PERFORM pg_advisory_xact_lock_shared(public.bgl_form_key(NEW.playthrough_id, NEW.full_form_id));
                END IF;
                RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
            END $$
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TRIGGER guard_bgl_identity_write
            BEFORE INSERT OR UPDATE OR DELETE ON public.core_actor_identity
            FOR EACH ROW EXECUTE FUNCTION public.guard_bgl_identity_write()
            SQL);
        $this->addSql(<<<'SQL'
            -- Take the guard before the separate, fresh READ COMMITTED query. Never queue behind a writer.
            CREATE FUNCTION public.bgl_snapshot_owner(scope_id text, form text, plugin text)
            RETURNS bigint LANGUAGE plpgsql VOLATILE STRICT AS $$
            BEGIN
                IF current_setting('transaction_isolation') <> 'read committed'
                   OR NOT pg_try_advisory_xact_lock(public.bgl_form_key(scope_id, form)) THEN
                    RAISE lock_not_available USING MESSAGE = 'Snapshot owner unavailable';
                END IF;
                RETURN (
                    SELECT CASE WHEN count(*) = 1 AND min(id) > 0
                                     AND min(full_form_id) = form AND min(origin_plugin) = plugin THEN min(id) END
                      FROM public.core_actor_identity
                     WHERE game = 'fo4' AND playthrough_id = scope_id AND upper(full_form_id) = upper(form)
                );
            END $$
            SQL);
        $this->addSql(<<<'SQL'
            -- Never infer a grant from an existing membership or tracking update.
            ALTER TABLE public.core_bgl_enrollment ADD snapshot_actor_identity_id bigint
            SQL);
        $this->addSql(<<<'SQL'
            CREATE FUNCTION public.bind_bgl_snapshot_owner() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE
                expected_id bigint := NEW.snapshot_actor_identity_id;
            BEGIN
                NEW.snapshot_actor_identity_id := NULL;
                IF expected_id > 0 AND NEW.state = 'enrolled' AND (TG_OP = 'INSERT' OR OLD.state = 'removed')
                   AND NEW.npc_form_id ~ '^0x(?!FF|00000014|00000000)[0-9A-F]{8}$' THEN
                    -- Do not delay normal enrollment or guess ownership while identities are changing.
                    BEGIN
                        IF public.bgl_snapshot_owner(NEW.playthrough_id, NEW.npc_form_id, NEW.npc_plugin)
                                IS DISTINCT FROM expected_id THEN
                            -- Roll back the inner block to release the form guard on a refused grant.
                            RAISE no_data_found;
                        END IF;
                        NEW.snapshot_actor_identity_id := expected_id;
                    EXCEPTION WHEN lock_not_available OR no_data_found THEN
                        RETURN NEW;
                    END;
                END IF;
                RETURN NEW;
            END $$
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TRIGGER bind_bgl_snapshot_owner
            BEFORE INSERT OR UPDATE OF state, playthrough_id, npc_form_id, npc_plugin, snapshot_actor_identity_id
            ON public.core_bgl_enrollment FOR EACH ROW EXECUTE FUNCTION public.bind_bgl_snapshot_owner()
            SQL);
        $this->addSql(<<<'SQL'
            -- Only new samples carry receipt evidence.
            CREATE TABLE public.core_bgl_position_snapshot (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                playthrough_id text NOT NULL,
                npc_form_id text NOT NULL,
                npc_plugin text NOT NULL,
                enrollment_id bigint NOT NULL,
                enrollment_revision timestamptz NOT NULL,
                session_id text NOT NULL,
                generation bigint NOT NULL,
                context_request_id text NOT NULL,
                context_sequence bigint NOT NULL,
                history_event_id bigint NOT NULL,
                request_id text NOT NULL,
                player_identity_id bigint NOT NULL CHECK (player_identity_id > 0),
                actor_identity_id bigint NOT NULL CHECK (actor_identity_id > 0 AND actor_identity_id <> player_identity_id),
                context_event_sha256 text NOT NULL CHECK (context_event_sha256 ~ '^[0-9a-f]{64}$'),
                sample jsonb NOT NULL,
                UNIQUE (session_id, request_id, npc_form_id)
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX ON public.core_bgl_position_snapshot (playthrough_id, npc_form_id, id DESC)
            SQL);
    }

    // Keep samples, nullable grants and both guards together across a ledger revert.
    public function down(Schema $schema): void {
    }
}
