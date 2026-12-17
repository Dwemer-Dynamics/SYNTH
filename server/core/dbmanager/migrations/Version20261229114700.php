<?php

// Keep faction edits across world refreshes and migration replays.

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Synth\Core\Doctrine\SchemaCheck;

final class Version20261229114700 extends AbstractMigration {
    // Identify the purpose of the separate table in migration listings.
    public function getDescription(): string {
        return 'Keep faction edits independent of replaceable Fallout world records';
    }

    // Preserve existing edits if the migration ledger needs rebuilding.
    public function up(Schema $schema): void {
        $this->addSql(<<<'SQL'
            CREATE TABLE IF NOT EXISTS public.core_faction_override (
                plugin text NOT NULL,
                local_formid text NOT NULL CHECK (local_formid ~ '^00[A-F0-9]{6}$'),
                custom_name varchar(128),
                custom_description varchar(480),
                visibility text CHECK (visibility IN ('public','secret','hidden')),
                revision bigint NOT NULL DEFAULT 1,
                PRIMARY KEY (plugin, local_formid)
            )
            SQL);
    }

    // A lost ledger can leave existing edits. Only recognize the exact override schema.
    public function postUp(Schema $schema): void {
        require_once dirname(__DIR__).'/SchemaCheck.php';
        $this->connection->executeStatement('LOCK TABLE public.core_faction_override IN SHARE MODE');
        $check = SchemaCheck::forTree();
        $entry = $check->loadManifest()['migrations']['Version20261229114700'] ?? [];
        $expected = $check->expectedStructure(['migrations' => [$entry]]);
        $actual = array_filter($check->liveStructure($this->connection), static fn (string $line): bool =>
            str_starts_with(explode('|', $line, 2)[1], 'public|core_faction_override|'));
        $this->abortIf($expected === [] || count($actual) !== count($expected) || array_diff($expected, $actual) !== [],
            'Faction override storage does not match its migration.');
    }

    // Ledger rollback keeps empty storage for replay and refuses to abandon any edit or reset.
    public function down(Schema $schema): void {
        $this->connection->executeStatement('LOCK TABLE public.core_faction_override IN ACCESS EXCLUSIVE MODE');
        $this->connection->executeStatement('SET LOCAL row_security = off');
        $this->abortIf((bool) $this->connection->fetchOne('SELECT 1 FROM public.core_faction_override LIMIT 1'),
            'Refusing to discard faction edits.');
    }
}
