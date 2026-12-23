<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

// Readable paper notes (managers/ReadingManager, docs/READABLE-NOTES.md): a deduplicated body catalogue plus typed,
// insert-only read and share grants. Each grant is keyed by the data-free core_history_event marker its claimed request
// published under the session lock, so saved branches see it through the existing insertion frontiers
// (native_history_scopes). The marker has no people, so no generic history, diary or memory reader shows it; a body is
// reachable only through a grant row.
// - core_note_revision: one body per stable note key and SHA-256; a changed body under the same key is a new revision.
// - core_note_read: one private read per claimed note_read request, owned by the bound player identity.
// - core_note_share: one explicit hand-over of one exact read revision to the snapshot's addressed target. It names the
//   core_readable row (kind note) written for that revision, so the recipient can have it read aloud.
// A trigger checks that each grant names its own request's marker in the same save lane and that a share hands over the
// sharer's own read; grants and revisions are never updated or deleted. Every statement is idempotent.
final class Version20261210140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add core_note_revision, core_note_read and core_note_share for private readable notes';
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
            CREATE TABLE IF NOT EXISTS public.core_note_revision (
                id bigserial NOT NULL,
                note_key text NOT NULL,
                body_sha256 text NOT NULL,
                body text NOT NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT core_note_revision_pkey PRIMARY KEY (id),
                CONSTRAINT core_note_revision_key_body_key UNIQUE (note_key, body_sha256),
                CONSTRAINT core_note_revision_key_check CHECK (note_key ~ '^[^/\\:[:cntrl:]]+\.(esm|esp|esl):[0-9A-F]{8}$' AND char_length(note_key) <= 273),
                CONSTRAINT core_note_revision_sha_check CHECK (body_sha256 ~ '^[0-9a-f]{64}$'),
                CONSTRAINT core_note_revision_body_check CHECK (octet_length(body) >= 1 AND octet_length(body) <= 16384)
            )
            SQL,
            <<<'SQL'
            CREATE TABLE IF NOT EXISTS public.core_note_read (
                history_event_id bigint NOT NULL,
                session_id text NOT NULL,
                request_id text NOT NULL,
                generation bigint NOT NULL,
                context_sequence bigint NOT NULL,
                playthrough_id text NOT NULL,
                reader_identity_id bigint NOT NULL,
                revision_id bigint NOT NULL,
                title text,
                runtime_variant text NOT NULL,
                client_version text NOT NULL,
                runtime_version text NOT NULL,
                CONSTRAINT core_note_read_pkey PRIMARY KEY (history_event_id),
                CONSTRAINT core_note_read_request_key UNIQUE (session_id, request_id),
                CONSTRAINT core_note_read_generation_check CHECK (generation > 0),
                CONSTRAINT core_note_read_context_check CHECK (context_sequence > 0),
                CONSTRAINT core_note_read_title_check CHECK (title IS NULL OR (octet_length(title) >= 1 AND octet_length(title) <= 255)),
                CONSTRAINT core_note_read_variant_check CHECK (runtime_variant = 'flat'),
                CONSTRAINT core_note_read_history_fkey FOREIGN KEY (history_event_id) REFERENCES public.core_history_event(id),
                CONSTRAINT core_note_read_request_fkey FOREIGN KEY (session_id, request_id) REFERENCES public.core_request_execution(session_id, request_id),
                CONSTRAINT core_note_read_context_fkey FOREIGN KEY (session_id, generation, context_sequence) REFERENCES public.core_runtime_context(session_id, generation, snapshot_sequence),
                CONSTRAINT core_note_read_reader_fkey FOREIGN KEY (reader_identity_id) REFERENCES public.core_actor_identity(id),
                CONSTRAINT core_note_read_revision_fkey FOREIGN KEY (revision_id) REFERENCES public.core_note_revision(id)
            )
            SQL,
            'CREATE INDEX IF NOT EXISTS core_note_read_reader_history ON public.core_note_read (reader_identity_id, session_id, generation, history_event_id DESC)',
            <<<'SQL'
            CREATE TABLE IF NOT EXISTS public.core_note_share (
                history_event_id bigint NOT NULL,
                session_id text NOT NULL,
                request_id text NOT NULL,
                generation bigint NOT NULL,
                context_sequence bigint NOT NULL,
                playthrough_id text NOT NULL,
                sharer_identity_id bigint NOT NULL,
                recipient_identity_id bigint NOT NULL,
                read_history_event_id bigint NOT NULL,
                revision_id bigint NOT NULL,
                readable_id bigint NOT NULL,
                mode text NOT NULL,
                runtime_variant text NOT NULL,
                client_version text NOT NULL,
                runtime_version text NOT NULL,
                CONSTRAINT core_note_share_pkey PRIMARY KEY (history_event_id),
                CONSTRAINT core_note_share_request_key UNIQUE (session_id, request_id),
                CONSTRAINT core_note_share_generation_check CHECK (generation > 0),
                CONSTRAINT core_note_share_context_check CHECK (context_sequence > 0),
                CONSTRAINT core_note_share_mode_check CHECK (mode IN ('STANDARD', 'WHISPER', 'CLOSE')),
                CONSTRAINT core_note_share_variant_check CHECK (runtime_variant = 'flat'),
                CONSTRAINT core_note_share_recipient_check CHECK (recipient_identity_id <> sharer_identity_id),
                CONSTRAINT core_note_share_order_check CHECK (read_history_event_id < history_event_id),
                CONSTRAINT core_note_share_history_fkey FOREIGN KEY (history_event_id) REFERENCES public.core_history_event(id),
                CONSTRAINT core_note_share_request_fkey FOREIGN KEY (session_id, request_id) REFERENCES public.core_request_execution(session_id, request_id),
                CONSTRAINT core_note_share_context_fkey FOREIGN KEY (session_id, generation, context_sequence) REFERENCES public.core_runtime_context(session_id, generation, snapshot_sequence),
                CONSTRAINT core_note_share_sharer_fkey FOREIGN KEY (sharer_identity_id) REFERENCES public.core_actor_identity(id),
                CONSTRAINT core_note_share_recipient_fkey FOREIGN KEY (recipient_identity_id) REFERENCES public.core_actor_identity(id),
                CONSTRAINT core_note_share_read_fkey FOREIGN KEY (read_history_event_id) REFERENCES public.core_note_read(history_event_id),
                CONSTRAINT core_note_share_revision_fkey FOREIGN KEY (revision_id) REFERENCES public.core_note_revision(id),
                CONSTRAINT core_note_share_readable_fkey FOREIGN KEY (readable_id) REFERENCES public.core_readable(id)
            )
            SQL,
            'CREATE INDEX IF NOT EXISTS core_note_share_recipient_history ON public.core_note_share (recipient_identity_id, session_id, generation, history_event_id DESC)',
            <<<'SQL'
            CREATE OR REPLACE FUNCTION public.core_note_grant_guard() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP <> 'INSERT' THEN
                    RAISE EXCEPTION 'readable note grants are immutable';
                END IF;
                IF NOT EXISTS (SELECT 1 FROM public.core_history_event h WHERE h.id = NEW.history_event_id
                        AND h.session_id = NEW.session_id AND h.generation = NEW.generation
                        AND h.context_sequence = NEW.context_sequence AND h.request_id = NEW.request_id
                        AND h.playthrough_id = NEW.playthrough_id
                        AND h.event_payload->>'type' = (CASE TG_TABLE_NAME WHEN 'core_note_read' THEN 'note_read' ELSE 'note_share' END)
                        AND COALESCE(h.event_payload->>'people', '') = '') THEN
                    RAISE EXCEPTION 'readable note grant has no matching history marker';
                END IF;
                IF TG_TABLE_NAME = 'core_note_share' AND NOT EXISTS (SELECT 1 FROM public.core_note_read r
                        WHERE r.history_event_id = NEW.read_history_event_id AND r.reader_identity_id = NEW.sharer_identity_id
                            AND r.revision_id = NEW.revision_id AND r.playthrough_id = NEW.playthrough_id) THEN
                    RAISE EXCEPTION 'readable note share does not hand over the sharer''s read';
                END IF;
                RETURN NEW;
            END
            $$
            SQL,
            'CREATE OR REPLACE TRIGGER core_note_read_guard BEFORE INSERT OR UPDATE OR DELETE ON public.core_note_read FOR EACH ROW EXECUTE FUNCTION public.core_note_grant_guard()',
            'CREATE OR REPLACE TRIGGER core_note_share_guard BEFORE INSERT OR UPDATE OR DELETE ON public.core_note_share FOR EACH ROW EXECUTE FUNCTION public.core_note_grant_guard()',
            'CREATE OR REPLACE TRIGGER core_note_revision_guard BEFORE UPDATE OR DELETE ON public.core_note_revision FOR EACH ROW EXECUTE FUNCTION public.core_note_grant_guard()',
        ];
    }

    public function up(Schema $schema): void
    {
        foreach (self::statements() as $statement) {
            $this->addSql($statement);
        }
    }

    // As for the other migrations here, revertTo() removes only the ledger record; the tables, guard and grants stay.
    public function down(Schema $schema): void
    {
    }
}
