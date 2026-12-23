<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261228130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Serialize recent history checks with session initialization, retirement and save binding';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('DROP TRIGGER IF EXISTS synth_recent_history_writer ON public.core_runtime_session');
        $this->addSql('CREATE TRIGGER synth_recent_history_writer BEFORE INSERT OR UPDATE OR DELETE ON public.core_runtime_session
            FOR EACH ROW EXECUTE FUNCTION public.synth_recent_history_writer()');
    }

    public function down(Schema $schema): void
    {
        // Preserve the writer guard across ledger recovery, like the history and context guards.
    }
}
