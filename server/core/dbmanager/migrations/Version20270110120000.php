<?php

// A selection affects future loads only. Preserve the actual client evidence on each context.
declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270110120000 extends AbstractMigration {
    public function getDescription(): string {
        return 'Bind reviewed history to one game save and freeze each load parent';
    }

    public function up(Schema $schema): void {
        $this->addSql('ALTER TABLE public.core_runtime_context ADD COLUMN history_parent jsonb');
        $this->addSql('ALTER TABLE public.core_timeline_archive ADD COLUMN selected_save text');
        $this->addSql('CREATE UNIQUE INDEX timeline_selected_save ON public.core_timeline_archive (selected_save) WHERE selected_save IS NOT NULL');
    }

    public function down(Schema $schema): void {
        throw new \RuntimeException('Downgrade would discard history bindings.');
    }
}
