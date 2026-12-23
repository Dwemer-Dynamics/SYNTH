<?php

// Keep native catalogue evidence separate from actor observations and market data.

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Synth\Core\Doctrine\SchemaCheck;

final class Version20261229140000 extends AbstractMigration {
    // The digest includes the init session, generation and loaded manifest.
    public function getDescription(): string {
        return 'Store Fallout faction identities and labels per acknowledged init';
    }

    // Retain all distinct aliases so a quieter replay cannot erase restrictive evidence.
    public function up(Schema $schema): void {
        // A missing ledger entry can leave populated storage behind. Verify it in postUp.
        if ($this->connection->fetchOne("SELECT to_regclass('public.core_faction_export')") !== null) {
            return;
        }
        $this->addSql(<<<'SQL'
            CREATE TABLE public.core_faction_export (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                init_sha256 text NOT NULL CHECK (init_sha256 ~ '^[a-f0-9]{64}$'),
                plugin text NOT NULL CHECK (plugin = lower(plugin) AND octet_length(plugin) <= 255
                    AND plugin ~ '^[^/|[:cntrl:]]+[.](esp|esm|esl)$' AND strpos(plugin, chr(92)) = 0),
                local_formid text NOT NULL CHECK (local_formid ~ '^00[A-F0-9]{6}$' AND local_formid <> '00000000'),
                game_name text NOT NULL CHECK (octet_length(game_name) <= 255 AND game_name !~ '[[:cntrl:]]'),
                editor_id text NOT NULL CHECK (editor_id COLLATE "C" ~ '^[!-~]{0,255}$'),
                CONSTRAINT core_faction_export_alias UNIQUE (init_sha256,plugin,local_formid,game_name,editor_id)
            )
            SQL);
    }

    // Refuse partial storage before Doctrine records a replay.
    public function postUp(Schema $schema): void {
        require_once dirname(__DIR__).'/SchemaCheck.php';
        SchemaCheck::verifyFactionStorage($this->connection, includeExport: true);
    }

    // Keep empty storage for replay and never strand aliases on downgrade.
    public function down(Schema $schema): void {
        $this->connection->executeStatement('LOCK TABLE public.core_faction_export IN ACCESS EXCLUSIVE MODE');
        $this->connection->executeStatement('SET LOCAL row_security = off');
        $this->abortIf((bool) $this->connection->fetchOne('SELECT 1 FROM public.core_faction_export LIMIT 1'),
            'Cannot downgrade while faction exports exist.');
    }
}
