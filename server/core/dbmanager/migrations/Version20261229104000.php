<?php

/** Install the shared filler library once, preserving later user choices across upgrades. */
declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Synth\Core\Doctrine\SchemaCheck;

final class Version20261229104000 extends AbstractMigration {
    /** Describe this change in the migration list. */
    public function getDescription(): string {
        return 'Add a global TTS Studio filler library with twelve built-in lines';
    }

    /** The client accepts short UTF-8 text, bounded in bytes. Only this migration marks lines as shipped. */
    public function up(Schema $schema): void {
        // Ledger replay validates retained storage in postUp. Never reseed or advance its identity.
        if ($this->connection->fetchOne("SELECT to_regclass('public.core_tts_filler')") !== null) {
            return;
        }
        $this->addSql(<<<'SQL'
            CREATE TABLE public.core_tts_filler (
                id INTEGER GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                line TEXT NOT NULL CHECK (octet_length(line) BETWEEN 1 AND 64 AND line = btrim(line)),
                shipped BOOLEAN NOT NULL DEFAULT FALSE,
                enabled BOOLEAN NOT NULL DEFAULT TRUE,
                revision INTEGER NOT NULL DEFAULT 1
            )
            SQL);
        $this->addSql('CREATE UNIQUE INDEX core_tts_filler_line ON public.core_tts_filler (lower(line))');
        $this->addSql(<<<'SQL'
            INSERT INTO public.core_tts_filler (line, shipped) VALUES
                ('Hmm...', TRUE), ('Uh...', TRUE), ('Well...', TRUE),
                ('Let me think...', TRUE), ('One moment...', TRUE), ('Let''s see...', TRUE),
                ('Ah...', TRUE), ('Er...', TRUE), ('Now then...', TRUE),
                ('Give me a moment...', TRUE), ('How shall I put this...', TRUE), ('Let me see...', TRUE)
            SQL);
    }

    // Reject extra constraints (especially cascading foreign keys) as well as missing evidence.
    public function postUp(Schema $schema): void
    {
        require_once dirname(__DIR__).'/SchemaCheck.php';
        $this->connection->executeStatement('LOCK TABLE public.core_tts_filler IN SHARE MODE');
        $check = SchemaCheck::forTree();
        $entry = $check->loadManifest()['migrations']['Version20261229104000'] ?? [];
        $expected = $check->expectedStructure(['migrations' => [$entry]]);
        $actual = array_filter($check->liveStructure($this->connection), static fn (string $line): bool =>
            str_starts_with(explode('|', $line, 2)[1], 'public|core_tts_filler|'));
        // The shared inventory omits identity generation and index validity.
        $valid = $this->connection->fetchOne(<<<'SQL'
            SELECT 1 FROM pg_attribute
            WHERE attrelid = 'public.core_tts_filler'::regclass AND attname = 'id' AND attidentity = 'a'
              AND NOT EXISTS (SELECT 1 FROM pg_index WHERE indrelid = 'public.core_tts_filler'::regclass AND NOT indisvalid)
            SQL);
        $this->abortIf(!$valid || $expected === [] || count($actual) !== count($expected) || array_diff($expected, $actual) !== [],
            'TTS filler storage does not match its migration.');
    }

    /** Keep untouched storage on ledger rollback and refuse to abandon user choices. */
    public function down(Schema $schema): void {
        $this->connection->executeStatement('LOCK TABLE public.core_tts_filler IN ACCESS EXCLUSIVE MODE');
        $this->connection->executeStatement('SET LOCAL row_security = off');
        $this->abortIf((bool) $this->connection->fetchOne(
            'SELECT 1 FROM public.core_tts_filler WHERE NOT shipped OR NOT enabled OR revision <> 1 LIMIT 1'
        ), 'Cannot downgrade with custom filler lines or changed preferences.');
    }
}
