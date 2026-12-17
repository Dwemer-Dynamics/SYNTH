<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Synth\Core\Doctrine\SchemaCheck;

final class Version20261228150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Preserve Director audio spend attempts independently of request lifetime';
    }

    public function isTransactional(): bool
    {
        return true;
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE IF NOT EXISTS public.core_director_audio_attempt (
                session_id text NOT NULL,
                request_id text NOT NULL,
                request_sha256 text NOT NULL,
                attempt_id text NOT NULL,
                state text NOT NULL CHECK (state IN ('pending_or_uncertain', 'committed')),
                PRIMARY KEY (session_id, request_id)
            )
            SQL);
    }

    // Reject extra constraints (especially cascading foreign keys) as well as missing evidence.
    public function postUp(Schema $schema): void
    {
        require_once dirname(__DIR__).'/SchemaCheck.php';
        $this->connection->executeStatement('LOCK TABLE public.core_director_audio_attempt IN SHARE MODE');
        $check = SchemaCheck::forTree();
        $entry = $check->loadManifest()['migrations']['Version20261228150000'] ?? [];
        $expected = $check->expectedStructure(['migrations' => [$entry]]);
        $actual = array_filter($check->liveStructure($this->connection), static fn (string $line): bool =>
            str_starts_with(explode('|', $line, 2)[1], 'public|core_director_audio_attempt|'));
        $this->abortIf($expected === [] || count($actual) !== count($expected) || array_diff($expected, $actual) !== [],
            'Director audio attempt storage does not match its migration.');
    }

    // Keep empty storage on ledger rollback. Older writers cannot honor existing spend fences.
    public function down(Schema $schema): void
    {
        $this->connection->executeStatement('LOCK TABLE public.core_director_audio_attempt IN ACCESS EXCLUSIVE MODE');
        $this->connection->executeStatement('SET LOCAL row_security = off');
        $this->abortIf((bool) $this->connection->fetchOne('SELECT 1 FROM public.core_director_audio_attempt LIMIT 1'),
            'Cannot downgrade with Director audio attempts.');
    }
}
