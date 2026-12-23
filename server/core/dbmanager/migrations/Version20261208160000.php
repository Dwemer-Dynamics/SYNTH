<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

// Action receipts and action metadata, in chevo's shape (managers/ActionsManager, P06a).
// - core_action_receipt keeps one terminal outcome per action: the game's receipt for an action it was sent (applied,
//   refused, cancelled, expired, failed), or the server's refusal of an action it never sent (cooldown,
//   confirm_unavailable). ContextManager/NpcActionOutcomes shows the recent ones in <action_outcomes>. SYNTH keys a
//   receipt by the wire action_id (core_action_intent) instead of chevo's message id, and its actor by name and form ID.
// - core_action_metadata is chevo's sparse, revision-checked per-action override store. Nothing reads or writes it yet:
//   action policy stays code-owned (ActionDefinitions) until a policy editor is decided.
// Every statement is idempotent, so a re-run changes nothing. No existing row is touched.
final class Version20261208160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add core_action_receipt and core_action_metadata';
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
            CREATE TABLE IF NOT EXISTS public.core_action_receipt (
                action_id text NOT NULL,
                origin_request_id text NOT NULL,
                session_id text NOT NULL,
                generation bigint NOT NULL,
                actor_name text NOT NULL,
                actor_form_id text,
                action text NOT NULL,
                outcome text NOT NULL,
                reason text,
                game_seconds bigint DEFAULT 0 NOT NULL,
                created_at timestamptz DEFAULT clock_timestamp() NOT NULL,
                CONSTRAINT core_action_receipt_pkey PRIMARY KEY (action_id),
                CONSTRAINT core_action_receipt_action_id_check CHECK (action_id ~ '^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$'),
                CONSTRAINT core_action_receipt_action_check CHECK (action ~ '^[A-Z][A-Za-z]{1,63}$'),
                CONSTRAINT core_action_receipt_outcome_check CHECK (outcome IN ('applied', 'refused', 'cancelled', 'expired', 'failed', 'unknown')),
                CONSTRAINT core_action_receipt_reason_check CHECK (reason IS NULL OR reason ~ '^[a-z][a-z0-9_]{0,31}$'),
                CONSTRAINT core_action_receipt_actor_check CHECK (length(actor_name) BETWEEN 1 AND 128),
                CONSTRAINT core_action_receipt_generation_check CHECK (generation >= 0),
                CONSTRAINT core_action_receipt_game_seconds_check CHECK (game_seconds >= 0)
            )
            SQL,
            'CREATE INDEX IF NOT EXISTS core_action_receipt_actor_recent ON public.core_action_receipt USING btree (session_id, lower(actor_name), created_at DESC)',
            <<<'SQL'
            CREATE TABLE IF NOT EXISTS public.core_action_metadata (
                owner text NOT NULL,
                action_id text NOT NULL,
                revision bigint NOT NULL,
                overrides jsonb NOT NULL,
                updated_at timestamptz DEFAULT CURRENT_TIMESTAMP NOT NULL,
                CONSTRAINT core_action_metadata_pkey PRIMARY KEY (owner, action_id),
                CONSTRAINT core_action_metadata_owner CHECK (owner ~ '^[a-z][a-z0-9_]{0,31}$'),
                CONSTRAINT core_action_metadata_action CHECK (action_id ~ '^[a-z][a-z0-9_]{0,63}$'),
                CONSTRAINT core_action_metadata_revision CHECK (revision >= 1),
                CONSTRAINT core_action_metadata_overrides CHECK (jsonb_typeof(overrides) = 'object' AND octet_length(overrides::text) <= 4000)
            )
            SQL,
        ];
    }

    public function up(Schema $schema): void
    {
        foreach (self::statements() as $statement) {
            $this->addSql($statement);
        }
    }

    // As for the other migrations here, revertTo() removes only the ledger record; the tables stay.
    public function down(Schema $schema): void
    {
    }
}
