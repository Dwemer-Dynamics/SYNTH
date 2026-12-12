<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

// Background Life drive mode and caps economy (managers/BglManager, P31): chevo's per-NPC Background Life rules
// (bgl.control, bgl.job, merchants) and its core_bgl_ledger and core_bgl_history in SYNTH's shape.
//
// core_bgl_npc_rule is the player's choice per roster NPC and playthrough: its drive (what it does with its days; `none`
// keeps it observed only), its job (what a work shift earns) and the shop it keeps (`none`, or the kind of merchant it is).
// A setting, not a save's state: a loaded earlier save keeps the rules.
//
// core_bgl_activity is the one thing a driven NPC did in an inner-life run (core_bgl_run): a work shift, a sale or a purchase
// (caps and goods moved off screen, never in the game), a trip, a visit to another roster NPC, or a rest. `refused` keeps
// the server's refusal code and moved nothing. `goods_count` and `caps` are the change for the NPC itself; with
// `other_form_id` set on a sale or purchase the merchant's caps move the other way. It records the load it was written in, as
// core_bgl_run does, so a loaded earlier save hides it and the purse it adds up to.
//
// Created only when missing, so a fresh install and an upgrade both get them empty. Uses addSql() only, like every migration
// here.
final class Version20261218100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add core_bgl_npc_rule and core_bgl_activity (Background Life drive mode and caps economy)';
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
            CREATE TABLE IF NOT EXISTS public.core_bgl_npc_rule (
                id bigserial NOT NULL,
                playthrough_id text NOT NULL,
                npc_form_id text NOT NULL,
                drive text NOT NULL DEFAULT 'none',
                job text NOT NULL DEFAULT 'none',
                merchant text NOT NULL DEFAULT 'none',
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT core_bgl_npc_rule_pkey PRIMARY KEY (id),
                CONSTRAINT core_bgl_npc_rule_npc_check CHECK (npc_form_id ~ '^0x[0-9A-F]{8}$'),
                CONSTRAINT core_bgl_npc_rule_drive_check CHECK (drive IN ('none', 'work', 'trade', 'socialize', 'travel', 'rest')),
                CONSTRAINT core_bgl_npc_rule_job_check CHECK (job IN ('none', 'farmer', 'scavenger', 'laborer', 'guard', 'mechanic',
                    'doctor', 'bartender', 'caravan')),
                CONSTRAINT core_bgl_npc_rule_merchant_check CHECK (merchant IN ('none', 'general', 'weapons', 'armor', 'chems', 'food',
                    'clothing'))
            )
            SQL,
            'CREATE UNIQUE INDEX IF NOT EXISTS core_bgl_npc_rule_npc_idx ON public.core_bgl_npc_rule (playthrough_id, npc_form_id)',
            <<<'SQL'
            CREATE TABLE IF NOT EXISTS public.core_bgl_activity (
                id bigserial NOT NULL,
                run_id bigint NOT NULL,
                playthrough_id text NOT NULL,
                npc_form_id text NOT NULL,
                npc_name text NOT NULL,
                action text NOT NULL,
                status text NOT NULL,
                refusal text,
                place_name text NOT NULL DEFAULT '',
                other_form_id text,
                other_name text,
                goods text,
                goods_count integer NOT NULL DEFAULT 0,
                caps integer NOT NULL DEFAULT 0,
                reason text,
                gamets bigint NOT NULL,
                session_id text NOT NULL,
                generation bigint NOT NULL,
                context_sequence bigint NOT NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT core_bgl_activity_pkey PRIMARY KEY (id),
                CONSTRAINT core_bgl_activity_npc_check CHECK (npc_form_id ~ '^0x[0-9A-F]{8}$' AND length(npc_name) >= 1
                    AND length(npc_name) <= 128),
                CONSTRAINT core_bgl_activity_action_check CHECK (action IN ('work', 'sell', 'buy', 'travel', 'socialize', 'rest')),
                CONSTRAINT core_bgl_activity_status_check CHECK (status IN ('done', 'refused')),
                CONSTRAINT core_bgl_activity_refusal_check CHECK ((status = 'refused') = (refusal IS NOT NULL)
                    AND (refusal IS NULL OR refusal ~ '^[a-z_]{1,64}$')),
                CONSTRAINT core_bgl_activity_place_check CHECK (length(place_name) <= 128),
                CONSTRAINT core_bgl_activity_other_check CHECK ((other_form_id IS NULL) = (other_name IS NULL)
                    AND (other_form_id IS NULL OR (other_form_id ~ '^0x[0-9A-F]{8}$' AND other_form_id <> npc_form_id
                    AND length(other_name) >= 1 AND length(other_name) <= 128))),
                CONSTRAINT core_bgl_activity_goods_check CHECK (goods IS NULL OR goods IN ('food', 'water', 'chems', 'ammo', 'scrap',
                    'weapons', 'armor', 'clothing')),
                CONSTRAINT core_bgl_activity_amount_check CHECK (abs(goods_count) <= 100 AND abs(caps) <= 10000
                    AND (status = 'done' OR (goods_count = 0 AND caps = 0))),
                CONSTRAINT core_bgl_activity_reason_check CHECK (reason IS NULL OR length(reason) <= 200),
                CONSTRAINT core_bgl_activity_time_check CHECK (gamets > 0),
                CONSTRAINT core_bgl_activity_run_fkey FOREIGN KEY (run_id) REFERENCES public.core_bgl_run (id) ON DELETE CASCADE,
                CONSTRAINT core_bgl_activity_context_fkey FOREIGN KEY (session_id, generation, context_sequence)
                    REFERENCES public.core_runtime_context (session_id, generation, snapshot_sequence) ON DELETE CASCADE
            )
            SQL,
            'CREATE INDEX IF NOT EXISTS core_bgl_activity_npc_idx ON public.core_bgl_activity (playthrough_id, npc_form_id, id)',
            'CREATE INDEX IF NOT EXISTS core_bgl_activity_other_idx ON public.core_bgl_activity (playthrough_id, other_form_id, id)',
            'CREATE INDEX IF NOT EXISTS core_bgl_activity_run_idx ON public.core_bgl_activity (run_id)',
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
