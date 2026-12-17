<?php

// Retain the first source of each observed Fallout faction alias.
declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Synth\Core\Doctrine\SchemaCheck;

final class Version20261229130000 extends AbstractMigration {
    // Describe the scope without implying a complete game export.
    public function getDescription(): string {
        return 'Retain observed faction aliases and index the latest init event';
    }

    // Never repair a partial installation or backfill from mutable actor state.
    public function up(Schema $schema): void {
        if ($this->connection->fetchOne("SELECT to_regclass('public.core_faction_observation')") !== null) {
            return;
        }
        $this->addSql(<<<'SQL'
            CREATE TABLE public.core_faction_observation (
                plugin text NOT NULL CHECK (plugin = lower(plugin) AND plugin ~ '^[^/|[:cntrl:]]{1,251}[.](esp|esm|esl)$' AND strpos(plugin, chr(92)) = 0),
                local_formid text NOT NULL CHECK (local_formid ~ '^00[A-F0-9]{6}$' AND local_formid <> '00000000'),
                game_name text NOT NULL CHECK (game_name = btrim(game_name) AND octet_length(game_name) BETWEEN 1 AND 255),
                editor_id text NOT NULL CHECK (editor_id = btrim(editor_id) AND octet_length(editor_id) <= 255),
                session_id text NOT NULL CHECK (session_id ~ '^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$'),
                generation bigint NOT NULL CHECK (generation > 0),
                snapshot_sequence bigint NOT NULL CHECK (snapshot_sequence > 0),
                runtime_variant text NOT NULL CHECK (runtime_variant IN ('flat','vr')),
                init_sha256 text NOT NULL CHECK (init_sha256 ~ '^[a-f0-9]{64}$'),
                observation text NOT NULL CHECK (observation IN ('effective','base_only')),
                PRIMARY KEY (plugin,local_formid,game_name,editor_id)
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX core_faction_latest_init ON public.core_protocol_event (id DESC) WHERE event_type = 'init'
            SQL);
    }

    // Verify both objects before Doctrine records an existing installation on replay.
    public function postUp(Schema $schema): void {
        require_once dirname(__DIR__).'/SchemaCheck.php';
        SchemaCheck::verifyFactionStorage($this->connection);
    }

    // Keep empty storage for replay and never strand observations on downgrade.
    public function down(Schema $schema): void {
        $this->connection->executeStatement('LOCK TABLE public.core_faction_observation IN ACCESS EXCLUSIVE MODE');
        $this->connection->executeStatement('SET LOCAL row_security = off');
        $this->abortIf((bool) $this->connection->fetchOne('SELECT 1 FROM public.core_faction_observation LIMIT 1'),
            'Cannot downgrade while faction observations exist.');
    }
}
