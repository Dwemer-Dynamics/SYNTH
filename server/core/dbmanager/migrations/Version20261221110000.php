<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261221110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Anchor private NPC editor events in save history with one searchable copy per recipient';
    }

    public function isTransactional(): bool
    {
        return true;
    }

    public function up(Schema $schema): void
    {
        // Match the entire validated predecessor before replacing it, including its delivery policy.
        $this->connection->executeStatement('LOCK TABLE public.core_history_event IN ACCESS EXCLUSIVE MODE');
        $original = $this->connection->fetchOne(<<<'SQL'
            SELECT pg_get_constraintdef(oid) FROM pg_constraint
            WHERE conrelid = 'public.core_history_event'::regclass AND conname = 'history_request_or_manual'
              AND contype = 'c' AND convalidated
            SQL);
        $expected = <<<'SQL'
            CHECK (((request_id IS NOT NULL) OR ((COALESCE((event_payload ->> 'type'::text), ''::text) = ANY (ARRAY['relationship_manual'::text, 'visual_manual'::text, 'diary_control'::text, 'middleterm_control'::text, 'middleterm_regeneration'::text])) AND (NOT ((event_payload ->> 'delivery_state'::text) IS DISTINCT FROM 'derived'::text)))))
            SQL;
        $this->abortIf($original !== $expected, 'Unexpected manual history constraint');
        $extended = str_replace("'middleterm_regeneration'::text", "'middleterm_regeneration'::text, 'npc_editor'::text", $expected);
        $this->addSql('ALTER TABLE public.core_history_event DROP CONSTRAINT history_request_or_manual, '
            .'ADD CONSTRAINT history_request_or_manual '.$extended);
        $this->addSql(<<<'SQL'
            CREATE TABLE public.core_npc_editor_memory (
                history_event_id bigint NOT NULL REFERENCES public.core_history_event(id),
                actor_identity_id bigint NOT NULL REFERENCES public.core_actor_identity(id),
                body text NOT NULL CHECK (char_length(body) BETWEEN 1 AND 4000 AND body ~ '[^[:space:]]'),
                native_vec tsvector GENERATED ALWAYS AS (to_tsvector('english'::regconfig, body)) STORED,
                PRIMARY KEY (history_event_id, actor_identity_id)
            )
            SQL);
        $this->addSql('CREATE INDEX npc_editor_owner ON public.core_npc_editor_memory (actor_identity_id, history_event_id DESC)');
        $this->addSql('CREATE INDEX npc_editor_search ON public.core_npc_editor_memory USING gin (native_vec)');
    }

    // Ledger rollback keeps private notes, their history anchors and the constraint that admits them.
    public function down(Schema $schema): void
    {
    }
}
