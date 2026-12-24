<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270306110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add Background Life combat encounter, participant, receipt, loot, and transition tables';
    }

    public function isTransactional(): bool
    {
        return true;
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE IF NOT EXISTS public.core_bgl_combat_encounter (
                encounter_id bigserial NOT NULL,
                playthrough_id text NOT NULL,
                encounter_key uuid NOT NULL,
                gamets bigint NOT NULL,
                state text NOT NULL,
                initiator_form_id text NOT NULL,
                target_form_id text NOT NULL,
                planned_result text NOT NULL,
                planned_winning_side text NOT NULL,
                result text,
                winning_side text,
                loot_status text NOT NULL DEFAULT 'locked',
                outcome_operation_id uuid NOT NULL,
                loot_operation_id uuid,
                expected_transition text,
                dispatch_session text,
                bound_session text,
                session_id text NOT NULL,
                generation bigint NOT NULL,
                context_sequence bigint NOT NULL,
                narrative text,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT core_bgl_combat_encounter_pkey PRIMARY KEY (encounter_id),
                CONSTRAINT core_bgl_combat_encounter_key_unique UNIQUE (playthrough_id, encounter_key),
                CONSTRAINT core_bgl_combat_encounter_actors_check CHECK (initiator_form_id <> target_form_id),
                CONSTRAINT core_bgl_combat_encounter_gamets_check CHECK (gamets >= 0),
                CONSTRAINT core_bgl_combat_encounter_state_check CHECK (state IN ('reserved', 'resolving', 'applied', 'loot_pending', 'complete', 'abandoned')),
                CONSTRAINT core_bgl_combat_encounter_planned_result_check CHECK (planned_result IN ('victory', 'draw', 'interrupted')),
                CONSTRAINT core_bgl_combat_encounter_planned_winning_side_check CHECK (planned_winning_side IN ('aggressor', 'defender', 'none')),
                CONSTRAINT core_bgl_combat_encounter_result_check CHECK (result IS NULL OR result IN ('victory', 'draw', 'interrupted')),
                CONSTRAINT core_bgl_combat_encounter_winning_side_check CHECK (winning_side IS NULL OR winning_side IN ('aggressor', 'defender', 'none')),
                CONSTRAINT core_bgl_combat_encounter_loot_status_check CHECK (loot_status IN ('locked', 'available', 'reserved', 'complete', 'not_available'))
            )
            SQL);
        $this->addSql('CREATE INDEX IF NOT EXISTS core_bgl_combat_encounter_session_state_idx ON public.core_bgl_combat_encounter (playthrough_id, bound_session, state, encounter_id)');
        $this->addSql('CREATE INDEX IF NOT EXISTS core_bgl_combat_encounter_ancestry_idx ON public.core_bgl_combat_encounter (playthrough_id, session_id, generation, context_sequence)');

        $this->addSql(<<<'SQL'
            CREATE TABLE IF NOT EXISTS public.core_bgl_combat_participant (
                participant_id bigserial NOT NULL,
                encounter_id bigint NOT NULL,
                playthrough_id text NOT NULL,
                npc_form_id text NOT NULL,
                npc_plugin text NOT NULL DEFAULT 'Fallout4.esm',
                npc_name text NOT NULL DEFAULT '',
                side text NOT NULL,
                intended_outcome text NOT NULL,
                applied_outcome text,
                status text NOT NULL DEFAULT 'pending',
                CONSTRAINT core_bgl_combat_participant_pkey PRIMARY KEY (participant_id),
                CONSTRAINT core_bgl_combat_participant_encounter_fkey FOREIGN KEY (encounter_id) REFERENCES public.core_bgl_combat_encounter (encounter_id) ON DELETE CASCADE,
                CONSTRAINT core_bgl_combat_participant_unique UNIQUE (encounter_id, npc_form_id),
                CONSTRAINT core_bgl_combat_participant_side_check CHECK (side IN ('aggressor', 'defender')),
                CONSTRAINT core_bgl_combat_participant_intended_check CHECK (intended_outcome IN ('unhurt', 'minor_wound', 'serious_wound', 'incapacitated', 'surrendered', 'escaped', 'dead')),
                CONSTRAINT core_bgl_combat_participant_applied_check CHECK (applied_outcome IS NULL OR applied_outcome IN ('unhurt', 'minor_wound', 'serious_wound', 'incapacitated', 'surrendered', 'escaped', 'dead')),
                CONSTRAINT core_bgl_combat_participant_status_check CHECK (status IN ('pending', 'applied', 'failed', 'abandoned'))
            )
            SQL);
        $this->addSql('CREATE INDEX IF NOT EXISTS core_bgl_combat_participant_npc_idx ON public.core_bgl_combat_participant (playthrough_id, npc_form_id, encounter_id)');

        $this->addSql(<<<'SQL'
            CREATE TABLE IF NOT EXISTS public.core_bgl_combat_receipt (
                receipt_id bigserial NOT NULL,
                encounter_id bigint NOT NULL,
                playthrough_id text NOT NULL,
                operation_id uuid NOT NULL,
                kind text NOT NULL,
                subject_key text NOT NULL,
                status text NOT NULL,
                detail text NOT NULL,
                gamets bigint NOT NULL,
                session_id text NOT NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT core_bgl_combat_receipt_pkey PRIMARY KEY (receipt_id),
                CONSTRAINT core_bgl_combat_receipt_encounter_fkey FOREIGN KEY (encounter_id) REFERENCES public.core_bgl_combat_encounter (encounter_id) ON DELETE CASCADE,
                CONSTRAINT core_bgl_combat_receipt_unique UNIQUE (operation_id, kind, subject_key),
                CONSTRAINT core_bgl_combat_receipt_kind_check CHECK (kind IN ('outcome', 'loot')),
                CONSTRAINT core_bgl_combat_receipt_status_check CHECK (status IN ('applied', 'partial', 'failed', 'refused', 'unknown')),
                CONSTRAINT core_bgl_combat_receipt_gamets_check CHECK (gamets >= 0)
            )
            SQL);
        $this->addSql('CREATE INDEX IF NOT EXISTS core_bgl_combat_receipt_encounter_idx ON public.core_bgl_combat_receipt (encounter_id, kind, receipt_id)');
        $this->addSql('CREATE INDEX IF NOT EXISTS core_bgl_combat_receipt_playthrough_gamets_idx ON public.core_bgl_combat_receipt (playthrough_id, gamets)');

        $this->addSql(<<<'SQL'
            CREATE TABLE IF NOT EXISTS public.core_bgl_combat_loot (
                loot_id bigserial NOT NULL,
                encounter_id bigint NOT NULL,
                playthrough_id text NOT NULL,
                operation_id uuid NOT NULL,
                source_form_id text NOT NULL,
                recipient_form_id text NOT NULL,
                item_plugin text NOT NULL,
                item_base_id text NOT NULL,
                item_name text NOT NULL DEFAULT '',
                requested_count integer NOT NULL,
                applied_count integer NOT NULL DEFAULT 0,
                status text NOT NULL DEFAULT 'pending',
                gamets bigint NOT NULL,
                CONSTRAINT core_bgl_combat_loot_pkey PRIMARY KEY (loot_id),
                CONSTRAINT core_bgl_combat_loot_encounter_fkey FOREIGN KEY (encounter_id) REFERENCES public.core_bgl_combat_encounter (encounter_id) ON DELETE CASCADE,
                CONSTRAINT core_bgl_combat_loot_unique UNIQUE (encounter_id, operation_id, source_form_id, recipient_form_id, item_plugin, item_base_id),
                CONSTRAINT core_bgl_combat_loot_requested_check CHECK (requested_count BETWEEN 1 AND 999),
                CONSTRAINT core_bgl_combat_loot_applied_check CHECK (applied_count BETWEEN 0 AND 999),
                CONSTRAINT core_bgl_combat_loot_status_check CHECK (status IN ('pending', 'applied', 'partial', 'failed', 'unknown')),
                CONSTRAINT core_bgl_combat_loot_gamets_check CHECK (gamets >= 0)
            )
            SQL);
        $this->addSql('CREATE INDEX IF NOT EXISTS core_bgl_combat_loot_encounter_idx ON public.core_bgl_combat_loot (encounter_id, loot_id)');

        $this->addSql(<<<'SQL'
            CREATE TABLE IF NOT EXISTS public.core_bgl_combat_transition (
                transition_id bigserial NOT NULL,
                encounter_id bigint NOT NULL,
                playthrough_id text NOT NULL,
                gamets bigint NOT NULL,
                session_id text NOT NULL,
                operation_id uuid NOT NULL,
                gate text NOT NULL,
                from_state text,
                to_state text NOT NULL,
                payload jsonb NOT NULL DEFAULT '{}'::jsonb,
                created_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT core_bgl_combat_transition_pkey PRIMARY KEY (transition_id),
                CONSTRAINT core_bgl_combat_transition_encounter_fkey FOREIGN KEY (encounter_id) REFERENCES public.core_bgl_combat_encounter (encounter_id) ON DELETE CASCADE,
                CONSTRAINT core_bgl_combat_transition_gamets_check CHECK (gamets >= 0),
                CONSTRAINT core_bgl_combat_transition_payload_check CHECK (jsonb_typeof(payload) = 'object')
            )
            SQL);
        $this->addSql('CREATE INDEX IF NOT EXISTS core_bgl_combat_transition_encounter_idx ON public.core_bgl_combat_transition (encounter_id, gamets, transition_id)');
        $this->addSql('CREATE INDEX IF NOT EXISTS core_bgl_combat_transition_playthrough_gamets_idx ON public.core_bgl_combat_transition (playthrough_id, gamets)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS public.core_bgl_combat_transition');
        $this->addSql('DROP TABLE IF EXISTS public.core_bgl_combat_loot');
        $this->addSql('DROP TABLE IF EXISTS public.core_bgl_combat_receipt');
        $this->addSql('DROP TABLE IF EXISTS public.core_bgl_combat_participant');
        $this->addSql('DROP TABLE IF EXISTS public.core_bgl_combat_encounter');
    }
}
