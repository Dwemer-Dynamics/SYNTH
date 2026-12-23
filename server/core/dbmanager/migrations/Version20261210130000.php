<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

// core_vision_look keeps PipVision looks, chevo's core_vision_description in SYNTH's shape (managers/VisualContext/VisionLooks):
// one row per place or NPC. A place look (subject_kind 'location', subject_key '<worldspace>|<location>' in lower case) is
// shared by every playthrough (playthrough_id ''); an NPC look (subject_kind 'npc', subject_key the core_npc id) belongs to
// one playthrough. description is written from a capture, authored by the player on the Looks page; prompts show authored
// while it has text. A locked row never takes a new description. worn is the equipment the game reported the NPC wearing
// when the description was made. source_capture_id names the core_visual_context row the text came from; it has no
// foreign key, so deleting the capture keeps the look. Created only when missing, so a fresh install and an upgrade both
// get it empty. Uses addSql() only, like every migration here.
final class Version20261210130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add core_vision_look, the PipVision looks of places and NPCs';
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
            CREATE TABLE IF NOT EXISTS public.core_vision_look (
                id bigserial NOT NULL,
                subject_kind text NOT NULL,
                subject_key text NOT NULL,
                playthrough_id text NOT NULL DEFAULT '',
                subject_name text NOT NULL,
                description text NOT NULL DEFAULT '',
                authored text,
                locked boolean NOT NULL DEFAULT false,
                worn text NOT NULL DEFAULT '',
                source_capture_id bigint,
                described_at timestamptz,
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT core_vision_look_pkey PRIMARY KEY (id),
                CONSTRAINT core_vision_look_kind_check CHECK (subject_kind IN ('npc', 'location')),
                CONSTRAINT core_vision_look_scope_check CHECK (subject_kind = 'npc' OR playthrough_id = ''),
                CONSTRAINT core_vision_look_text_check CHECK (length(description) <= 12000 AND length(worn) <= 2000
                    AND (authored IS NULL OR length(authored) <= 12000))
            )
            SQL,
            'CREATE UNIQUE INDEX IF NOT EXISTS core_vision_look_subject_idx ON public.core_vision_look (subject_kind, subject_key, playthrough_id)',
        ];
    }

    public function up(Schema $schema): void
    {
        foreach (self::statements() as $statement) {
            $this->addSql($statement);
        }
    }

    // As for the other migrations here, revertTo() removes only the ledger record; the table stays.
    public function down(Schema $schema): void
    {
    }
}
