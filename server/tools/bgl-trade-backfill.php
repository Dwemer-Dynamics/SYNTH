#!/usr/bin/env php
<?php

/**
 * Writes Background Life merchant deals stored before `bgl.trade` context events existed into public.core_context_event.
 *
 * Reads public.core_bgl_activity for settled `buy` and `sell` deals with an enrolled merchant (`other_form_id IS NOT NULL`)
 * and records each missing deal through BglEconomy::recordTrade(), private to the NPC and the merchant. Deals that already
 * have a matching `bgl.trade` event (same `activity_id` in context_metadata) are skipped, so the script is idempotent.
 * Local market sales, work shifts, and refused deals are left out.
 *
 * Usage:
 *   php server/tools/bgl-trade-backfill.php [--playthrough=<id> | --all] [--dry-run] [--help]
 */
declare(strict_types=1);

use Synth\Core\DbManager\Dao\BglLifeDao;
use Synth\Core\DbManager\Database;
use Synth\Managers\BglManager\BglEconomy;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit(1);
}

$options = getopt('h', ['help', 'playthrough:', 'all', 'dry-run']);
if ($options === false || isset($options['h']) || isset($options['help'])) {
    fwrite(STDOUT, implode("\n", [
        'Backfill Background Life merchant deals into private bgl.trade context events.',
        '',
        'Usage:',
        '  php server/tools/bgl-trade-backfill.php [--playthrough=<id> | --all] [--dry-run] [--help]',
        '',
        'Options:',
        '  --playthrough=<id>  Backfill a single playthrough ID.',
        '  --all               Backfill every playthrough with settled BGL merchant deals.',
        '  --dry-run           Print deals that would be written without modifying the database.',
        '  -h, --help          Show this help text and exit.',
        '',
    ]));
    exit(0);
}

$dryRun = isset($options['dry-run']);
$all = isset($options['all']);
$playthroughOpt = $options['playthrough'] ?? null;

$root = dirname(__DIR__);
require_once $root . '/lib/runtime_bootstrap.php';
synthRuntimeBootstrap($root, [
    'run_db_updates' => false,
    'load_general_settings' => false,
    'load_stt_connector' => false,
    'load_tts_connector' => false,
    'load_narrator' => false,
]);
$dao = BglLifeDao::current(null);

if ($all) {
    $playthroughs = $dao->playthroughsWithMerchantDeals();
} elseif (is_string($playthroughOpt) && trim($playthroughOpt) !== '') {
    $playthroughs = [trim($playthroughOpt)];
} else {
    $playthroughs = $dao->playthroughsWithMerchantDeals();
    if ($playthroughs === []) {
        fwrite(STDOUT, "0 deals found, 0 written, 0 skipped" . ($dryRun ? ' (dry run, nothing written)' : '') . ".\n");
        exit(0);
    }
}

$total = ['found' => 0, 'written' => 0, 'skipped' => 0];
foreach ($playthroughs as $playthroughId) {
    foreach ($dao->settledMerchantDealsMissingEvents($playthroughId) as $row) {
        $total['found']++;
        $count = abs((int) $row['goods_count']);
        $goods = (string) ($row['goods'] ?? 'goods');
        printf(
            "%s activity %d: %s %s %d %s with %s (%d caps, gamets %d)\n",
            $dryRun ? 'would write' : 'writing',
            $row['id'],
            $row['npc_name'],
            $row['action'],
            $count,
            $goods,
            $row['other_name'],
            abs((int) $row['caps']),
            $row['gamets']
        );
        if ($dryRun) {
            continue;
        }
        $load = [
            'session_id' => $row['session_id'],
            'generation' => $row['generation'],
            'sequence' => $row['sequence'],
            'gamets' => $row['gamets'],
        ];
        if (BglEconomy::recordTrade($playthroughId, $load, $row['npc_name'], $row, $row['id'], $row['run_id'])) {
            $total['written']++;
        } else {
            $total['skipped']++;
            fwrite(STDOUT, "  skipped: already recorded or incomplete merchant deal\n");
        }
    }
}

printf(
    "%d deals found, %d written, %d skipped%s.\n",
    $total['found'],
    $total['written'],
    $total['skipped'],
    $dryRun ? ' (dry run, nothing written)' : ''
);
