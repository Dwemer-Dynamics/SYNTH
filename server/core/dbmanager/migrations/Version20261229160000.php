<?php

// Link delivered typed lines to their originating attempt without retaining request content.
declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261229160000 extends AbstractMigration {
    // Pruning the log must never remove speech history.
    public function getDescription(): string {
        return 'Record optional dialogue call and primary plan evidence on utterances';
    }

    // Old lines deliberately have no evidence. Never infer it from turn order.
    public function up(Schema $schema): void {
        // A lost ledger can leave both columns in place. The owner verifies their shape before commit.
        $this->connection->executeStatement('LOCK TABLE public.core_dialogue_utterance IN ACCESS EXCLUSIVE MODE');
        if ($this->connection->fetchOne("SELECT 1 FROM pg_attribute
            WHERE attrelid = 'public.core_dialogue_utterance'::regclass AND NOT attisdropped
              AND attname IN ('prompt_call_id', 'prompt_plan_sha256')")) {
            return;
        }
        $this->addSql('ALTER TABLE public.core_dialogue_utterance
            ADD COLUMN prompt_call_id bigint, ADD COLUMN prompt_plan_sha256 text');
    }

    // Retain empty columns for ledger replay. Refuse to orphan populated evidence.
    public function down(Schema $schema): void {
        $this->connection->executeStatement('LOCK TABLE public.core_dialogue_utterance IN ACCESS EXCLUSIVE MODE');
        $this->connection->executeStatement('SET LOCAL row_security = off');
        $this->abortIf((bool) $this->connection->fetchOne('SELECT 1 FROM public.core_dialogue_utterance
            WHERE prompt_call_id IS NOT NULL OR prompt_plan_sha256 IS NOT NULL LIMIT 1'),
            'Cannot downgrade while dialogue call evidence exists.');
    }
}
