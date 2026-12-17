<?php

// Preserve explicit server context checkpoints independently of mutable session bindings.
declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Synth\Core\Doctrine\SchemaCheck;

final class Version20261229123000 extends AbstractMigration {
    /** Identify the storage boundary in migration output. */
    public function getDescription(): string {
        return 'Retain immutable server context checkpoint identities';
    }

    /** Never reconstruct historical checkpoints from sessions during installation or replay. */
    public function up(Schema $schema): void {
        if ($this->connection->fetchOne("SELECT to_regclass('public.core_context_checkpoint')") !== null) {
            return;
        }
        // An anchor can be claimed only once, even if the session is rebound to another playthrough.
        $this->addSql(<<<'SQL'
            CREATE TABLE public.core_context_checkpoint (
                checkpoint_id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                playthrough_id text NOT NULL CHECK (playthrough_id ~ '^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$'
                    AND playthrough_id <> 'unknown' AND playthrough_id NOT LIKE 'unbound:%'),
                session_id text NOT NULL CHECK (session_id ~ '^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$'),
                generation bigint NOT NULL CHECK (generation > 0),
                snapshot_sequence bigint NOT NULL CHECK (snapshot_sequence > 0),
                history_event_id bigint NOT NULL CHECK (history_event_id >= 0),
                runtime_variant text NOT NULL CHECK (runtime_variant IN ('flat', 'vr')),
                client_version text NOT NULL CHECK (client_version ~ '^[!-~]{1,64}$'),
                runtime_version text NOT NULL CHECK (runtime_version ~ '^[!-~]{1,64}$'),
                request_id text NOT NULL CHECK (request_id ~ '^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$'),
                event_sha256 text NOT NULL CHECK (event_sha256 ~ '^[a-f0-9]{64}$'),
                receipt_digest bytea NOT NULL CHECK (octet_length(receipt_digest) = 32),
                player_identity_id bigint NOT NULL CHECK (player_identity_id > 0),
                target_identity_id bigint NOT NULL CHECK (target_identity_id > 0 AND target_identity_id <> player_identity_id),
                UNIQUE (session_id, generation, snapshot_sequence),
                UNIQUE (session_id, request_id)
            )
            SQL);
        $this->addSql('CREATE INDEX core_context_checkpoint_owner ON public.core_context_checkpoint (playthrough_id, checkpoint_id)');
        $this->addSql(<<<'SQL'
            CREATE FUNCTION public.reject_checkpoint_change() RETURNS trigger LANGUAGE plpgsql
            AS $$BEGIN RAISE EXCEPTION 'Server checkpoints are immutable'; END;$$
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TRIGGER immutable_checkpoint BEFORE UPDATE OR DELETE OR TRUNCATE ON public.core_context_checkpoint
            FOR EACH STATEMENT EXECUTE FUNCTION public.reject_checkpoint_change()
            SQL);
    }

    /** Check retained storage and its write guard before accepting a ledger replay. */
    public function postUp(Schema $schema): void {
        require_once dirname(__DIR__).'/SchemaCheck.php';
        $this->connection->executeStatement('LOCK TABLE public.core_context_checkpoint IN SHARE MODE');
        $check = SchemaCheck::forTree();
        $entry = $check->loadManifest()['migrations']['Version20261229123000'];
        $expected = $check->expectedStructure(['migrations' => [$entry]]);
        $actual = array_filter($check->liveStructure($this->connection), static fn (string $line): bool =>
            str_starts_with(explode('|', $line, 2)[1], 'public|core_context_checkpoint|'));
        // The shared inventory omits trigger definitions, row security and persistence.
        $guard = $this->connection->fetchOne(<<<'SQL'
            SELECT 1 FROM pg_class c JOIN pg_trigger t ON t.tgrelid = c.oid JOIN pg_proc p ON p.oid = t.tgfoid
            WHERE c.oid = 'public.core_context_checkpoint'::regclass AND c.relpersistence = 'p' AND c.relkind = 'r'
              AND NOT c.relrowsecurity AND t.tgname = 'immutable_checkpoint' AND t.tgenabled = 'O' AND t.tgtype = 58
              AND t.tgqual IS NULL AND t.tgattr = ''::int2vector AND NOT t.tgisinternal
              AND p.oid = 'public.reject_checkpoint_change()'::regprocedure
              AND p.prosrc = 'BEGIN RAISE EXCEPTION ''Server checkpoints are immutable''; END;'
              AND NOT EXISTS (SELECT 1 FROM pg_inherits WHERE inhrelid = c.oid OR inhparent = c.oid)
              AND NOT EXISTS (SELECT 1 FROM pg_index WHERE indrelid = c.oid AND NOT indisvalid)
            SQL);
        $this->abortIf(!$guard || !$expected || count($actual) !== count($expected) || array_diff($expected, $actual),
            'Server checkpoint storage does not match its migration.');
    }

    /** Keep the empty table on rollback and refuse to abandon any retained owner. */
    public function down(Schema $schema): void {
        $this->connection->executeStatement('LOCK TABLE public.core_context_checkpoint IN ACCESS EXCLUSIVE MODE');
        $this->connection->executeStatement('SET LOCAL row_security = off');
        $this->abortIf((bool) $this->connection->fetchOne('SELECT 1 FROM public.core_context_checkpoint LIMIT 1'),
            'Cannot downgrade while server checkpoints exist.');
    }
}
