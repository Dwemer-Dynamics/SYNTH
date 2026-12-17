<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

// Background Life navigation graphs (managers/BglManager, chevo's core_bgl_nav_graph in SYNTH's shape). One row per graph
// that bin/bgl-nav-graph.php read from a Fallout 4 load order's plugin files (managers/Fallout4/NavmeshReader), kept by its
// signature: `plugins` is the load order it was read from, `frames` its worldspaces and interior cells, `graph` the JSON
// text of its nodes, navmesh links and door links. The newest one stored is the one routes use; a few are kept.
//
// Created only when missing, so a fresh install and an upgrade both get it empty. Uses addSql() only, like every migration
// here.
final class Version20261225100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add core_bgl_nav_graph (Background Life navigation graphs read from the plugin files)';
    }

    public function isTransactional(): bool
    {
        return true;
    }

    /** The statements of up(). */
    public static function statements(): array
    {
        return [
            <<<'SQL'
            CREATE TABLE IF NOT EXISTS public.core_bgl_nav_graph (
                signature text NOT NULL,
                plugins jsonb NOT NULL,
                frames jsonb NOT NULL,
                graph text NOT NULL,
                node_count integer NOT NULL,
                edge_count integer NOT NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                last_seen_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT core_bgl_nav_graph_pkey PRIMARY KEY (signature),
                CONSTRAINT core_bgl_nav_graph_signature_check CHECK (signature ~ '^[0-9a-f]{16}$'),
                CONSTRAINT core_bgl_nav_graph_counts_check CHECK (node_count > 0 AND edge_count >= 0)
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

    // As for the other migrations here, revertTo() removes only the ledger record; the table stays.
    public function down(Schema $schema): void
    {
    }
}
