<?php

// Store immutable vendor observations separately from transactions and simulated purses.

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270112120700 extends AbstractMigration {
    /** A later accepted snapshot must cover a sample before another turn can recall it. */
    public function getDescription(): string {
        return 'Keep scoped vendor chest samples and displayed barter terms';
    }

    /** Keep observations append-only across branches, including multiple reads of a single snapshot. */
    public function up(Schema $schema): void {
        $this->addSql(<<<'SQL'
            CREATE TABLE public.core_bgl_merchant_sample (
                session_id text NOT NULL,
                generation bigint NOT NULL,
                context_sequence bigint NOT NULL,
                context_request text NOT NULL,
                context_hash text NOT NULL,
                actor_id bigint NOT NULL,
                player_id bigint NOT NULL,
                playthrough_id text NOT NULL,
                input_request text,
                sample_id text NOT NULL,
                stock jsonb NOT NULL,
                displays jsonb NOT NULL,
                observed_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                PRIMARY KEY (sample_id, actor_id),
                CHECK (jsonb_array_length(stock) BETWEEN 0 AND 6 AND jsonb_array_length(displays) BETWEEN 0 AND 4
                    AND (stock <> '[]' OR displays <> '[]') AND (input_request IS NOT NULL OR displays = '[]'))
            )
            SQL);
        $this->addSql('CREATE INDEX bgl_merchant_recent ON public.core_bgl_merchant_sample
            (playthrough_id, actor_id, player_id, observed_at DESC)');
    }

    /** A downgrade would lose observed terms. */
    public function down(Schema $schema): void {
        throw new \RuntimeException('Restore the backup from before merchant observations.');
    }
}
