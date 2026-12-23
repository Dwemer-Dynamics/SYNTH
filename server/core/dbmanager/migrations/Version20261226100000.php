<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Synth\Core\Doctrine\SchemaCheck;

final class Version20261226100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store one versioned Director scene journal per request execution';
    }

    public function isTransactional(): bool
    {
        return true;
    }

    public static function statements(): array
    {
        return [
            <<<'SQL'
            CREATE TABLE IF NOT EXISTS public.core_director_scene (
                session_id text NOT NULL,
                request_id text NOT NULL,
                scene_id text NOT NULL UNIQUE CHECK (scene_id ~ '^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$'),
                journal text NOT NULL CHECK (octet_length(journal) BETWEEN 1 AND 262144),
                checksum text NOT NULL CHECK (checksum ~ '^[0-9a-f]{64}$'),
                cancelled boolean NOT NULL DEFAULT false,
                PRIMARY KEY (session_id, request_id),
                FOREIGN KEY (session_id, request_id) REFERENCES public.core_request_execution
                    (session_id, request_id) ON DELETE CASCADE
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

    // A retained journal must still enforce the storage contract before its ledger entry returns.
    public function postUp(Schema $schema): void
    {
        require_once dirname(__DIR__).'/SchemaCheck.php';
        $this->connection->executeStatement('LOCK TABLE public.core_director_scene IN ACCESS SHARE MODE');
        $check = SchemaCheck::forTree();
        $entry = $check->loadManifest()['migrations']['Version20261226100000'] ?? [];
        $expected = $check->expectedStructure(['migrations' => [$entry]]);
        $this->abortIf($expected === [] || array_diff($expected, $check->liveStructure($this->connection)) !== [],
            'Director scene storage does not match its migration.');
    }

    // Ledger rollback keeps the journal, including cancellation fences.
    public function down(Schema $schema): void
    {
    }
}
