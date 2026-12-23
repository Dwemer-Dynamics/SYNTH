<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

// Acknowledged delivery for core_message_queue (managers/MessageHandler/README.md, "Every outbound message"):
// - ack_required: the message stays fetchable after its first delivery until the client acknowledges it (at-least-once).
//   Rows of a session that negotiated `message.outbox` set it; every other row keeps the exactly-once fetch.
// - acknowledged_at: when the client acknowledged the message. An acknowledged message is never returned again.
// - notify_clients: whether the message is announced on the wake-up channel. A reply's lines are announced once, by its
//   last line, so retryNotifications() never announces the others.
// No status is added: an acknowledged message stays `delivered`. Uses addSql() only, like every migration here, and every
// statement is idempotent: a fresh install and an upgrade end in the same structure, and existing rows keep today's behaviour.
final class Version20261210150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add acknowledged delivery to core_message_queue (ack_required, acknowledged_at, notify_clients)';
    }

    public function isTransactional(): bool
    {
        return true;
    }

    /** The statements of up(). */
    public static function statements(): array
    {
        return [
            'ALTER TABLE public.core_message_queue ADD COLUMN IF NOT EXISTS ack_required boolean NOT NULL DEFAULT false',
            'ALTER TABLE public.core_message_queue ADD COLUMN IF NOT EXISTS acknowledged_at timestamptz NULL',
            'ALTER TABLE public.core_message_queue ADD COLUMN IF NOT EXISTS notify_clients boolean NOT NULL DEFAULT true',
        ];
    }

    public function up(Schema $schema): void
    {
        foreach (self::statements() as $statement) {
            $this->addSql($statement);
        }
    }

    // As for the other migrations here, revertTo() removes only the ledger record; the columns stay.
    public function down(Schema $schema): void
    {
    }
}
