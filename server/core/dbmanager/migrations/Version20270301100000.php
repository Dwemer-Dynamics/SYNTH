<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

// Background Life (CHIM 4 parity: managers/BglManager/README.md, Drive mode). A driven NPC may change its own sleep or work
// hours in a run (NPC_ROUTINES_BACKGROUND), stored as the activity `plan`. Widens one check; no rows change.
final class Version20270301100000 extends AbstractMigration
{
    private const ACTIONS = "'work', 'sell', 'buy', 'travel', 'socialize', 'rest'";

    public function getDescription(): string
    {
        return 'Allow the plan action in core_bgl_activity';
    }

    public function isTransactional(): bool
    {
        return true;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE public.core_bgl_activity DROP CONSTRAINT IF EXISTS core_bgl_activity_action_check');
        $this->addSql('ALTER TABLE public.core_bgl_activity ADD CONSTRAINT core_bgl_activity_action_check CHECK (action IN ('
            . self::ACTIONS . ", 'plan'))");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE FROM public.core_bgl_activity WHERE action = 'plan'");
        $this->addSql('ALTER TABLE public.core_bgl_activity DROP CONSTRAINT IF EXISTS core_bgl_activity_action_check');
        $this->addSql('ALTER TABLE public.core_bgl_activity ADD CONSTRAINT core_bgl_activity_action_check CHECK (action IN ('
            . self::ACTIONS . '))');
    }
}
