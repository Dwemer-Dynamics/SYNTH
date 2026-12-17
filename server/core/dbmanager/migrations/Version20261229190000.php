<?php

// Keep native favorite receipts independent of the session's Globals switch draft.

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Synth\Core\Doctrine\SchemaCheck;

final class Version20261229190000 extends AbstractMigration {
    // Existing switch grants confer no favorite edit rights.
    public function getDescription(): string {
        return 'Add a revocable favorite receipt to the native Globals grant';
    }

    // Freeze the relation before inspecting it. A lost ledger can leave either valid grant shape.
    // Down always requires the complete current grant, including the column it will discard.
    private function lockAndVerifyGrant(bool $allowMissingReceipt): void {
        $this->connection->executeStatement('LOCK TABLE ONLY public.core_native_globals_edit IN ACCESS EXCLUSIVE MODE');
        require_once __DIR__.'/../SchemaCheck.php';
        $check = SchemaCheck::forTree();
        $migrations = $check->loadManifest()['migrations'];
        $entries = [$migrations['Version20261229150000']];
        if (!$allowMissingReceipt || $this->connection->fetchOne(<<<'SQL'
            SELECT 1 FROM pg_attribute WHERE attrelid = 'public.core_native_globals_edit'::regclass
              AND attname = 'favorite_nonce' AND NOT attisdropped
            SQL)) {
            $entries[] = $migrations['Version20261229190000'];
        }
        $check->verifyNativeGrant('Globals', $entries, $check->liveStructure($this->connection));
    }

    // Revoke receipts only on a pending migration. Fail before the runner records an incomplete replay.
    public function up(Schema $schema): void {
        $this->lockAndVerifyGrant(allowMissingReceipt: true);
        $this->addSql('ALTER TABLE ONLY public.core_native_globals_edit ADD COLUMN IF NOT EXISTS favorite_nonce uuid');
        $this->addSql('UPDATE ONLY public.core_native_globals_edit SET favorite_nonce = NULL WHERE favorite_nonce IS NOT NULL');
        $this->addSql(<<<'SQL'
            DO $$
            BEGIN
                IF EXISTS (SELECT FROM ONLY public.core_native_globals_edit WHERE favorite_nonce IS NOT NULL) THEN
                    RAISE EXCEPTION 'Native favorite receipt revocation failed';
                END IF;
            END $$
            SQL);
    }

    // Preserve the previous owner's switch drafts and refuse to drop dependent storage.
    public function down(Schema $schema): void {
        $this->lockAndVerifyGrant(allowMissingReceipt: false);
        $this->abortIf((bool) $this->connection->fetchOne(<<<'SQL'
            SELECT 1 FROM pg_attribute a JOIN pg_depend d ON d.refobjid = a.attrelid AND d.refobjsubid = a.attnum
            WHERE a.attrelid = 'public.core_native_globals_edit'::regclass AND a.attname = 'favorite_nonce'
              AND d.refclassid = 'pg_class'::regclass
            SQL), 'Cannot revert dependent native favorite receipt storage.');
        $this->addSql('ALTER TABLE ONLY public.core_native_globals_edit DROP COLUMN favorite_nonce');
    }
}
