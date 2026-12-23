#!/usr/bin/env php
<?php

/**
 * Previews and prepares a manual NPC diary page after checking its Auto Diary settings.
 *
 * Usage (from server/):
 *   php tools/diary-request.php <npc_id|name> [--dry-run] [--yes]
 *
 * --dry-run prints the NPC's Auto Diary settings, full profile context (identity & factions),
 * latest recollection, and upgraded diary prompt without calling any external model provider.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This tool runs from the command line only.\n");
    exit(1);
}

$args = array_slice($argv, 1);
$dryRun = false;
$assumeYes = false;
$target = null;

foreach ($args as $arg) {
    if ($arg === '--dry-run') {
        $dryRun = true;
    } elseif ($arg === '--yes' || $arg === '-y') {
        $assumeYes = true;
    } elseif ($arg === '--help' || $arg === '-h') {
        fwrite(STDOUT, "Usage: php tools/diary-request.php <npc_id|name> [--dry-run] [--yes]\n");
        exit(0);
    } elseif (str_starts_with($arg, '--')) {
        fwrite(STDERR, "Unknown option: {$arg}\nUsage: php tools/diary-request.php <npc_id|name> [--dry-run] [--yes]\n");
        exit(2);
    } elseif ($target === null && trim($arg) !== '') {
        $target = trim($arg);
    } else {
        fwrite(STDERR, "Usage: php tools/diary-request.php <npc_id|name> [--dry-run] [--yes]\n");
        exit(2);
    }
}

if ($target === null) {
    fwrite(STDERR, "Usage: php tools/diary-request.php <npc_id|name> [--dry-run] [--yes]\n");
    exit(2);
}

$root = dirname(__DIR__);
require_once $root . '/lib/autoload.php';
require_once $root . '/lib/runtime_bootstrap.php';

use Synth\Core\DbManager\Dao\NpcDao;
use Synth\Core\DbManager\Dao\ProfileDao;
use Synth\Core\DbManager\Database;
use Synth\Managers\Diary\DiaryPage;
use Synth\Managers\Diary\NpcDiarySettings;

try {
    synthRuntimeBootstrap($root . DIRECTORY_SEPARATOR, [
        'run_db_updates' => false,
        'rotate_logs' => false,
        'load_general_settings' => true,
        'load_player_name' => true,
        'throw_db_connection_errors' => true,
    ]);
    $db = \Synth\Bootstrap::db();
    Database::boot($db);

    $conn = Database::getEntityManager()->getConnection();
    if (ctype_digit($target)) {
        $matches = $conn->fetchAllAssociative('SELECT * FROM public.core_npc WHERE id = ?', [(int) $target]);
    } else {
        $matches = $conn->fetchAllAssociative('SELECT * FROM public.core_npc WHERE lower(npc_name) = lower(?) ORDER BY id ASC', [$target]);
    }

    if (count($matches) !== 1) {
        if ($matches === []) {
            fwrite(STDERR, "NPC not found: {$target}\n");
        } else {
            fwrite(STDERR, "Multiple NPCs match; use an NPC ID:\n");
            foreach ($matches as $row) {
                fwrite(STDERR, sprintf("  %d  %s\n", (int) $row['id'], (string) $row['npc_name']));
            }
        }
        exit(1);
    }

    $npc = $matches[0];
    $npcId = (int) $npc['id'];
    $npcName = (string) $npc['npc_name'];
    $profile = isset($npc['profile_id']) && (int) $npc['profile_id'] > 0
        ? (ProfileDao::current($db)->rowById((int) $npc['profile_id']) ?? [])
        : [];
    $profileMeta = json_decode(($profile['metadata'] ?? '') === '' ? '{}' : (string) $profile['metadata'], true);
    $profileMeta = is_array($profileMeta) ? $profileMeta : [];
    $extended = json_decode(($npc['extended_data'] ?? '') === '' ? '{}' : (string) $npc['extended_data'], true);
    $extended = is_array($extended) ? $extended : [];

    $switches = NpcDiarySettings::switches($extended, $profileMeta);
    $historyLimit = DiaryPage::historyEventLimit($profileMeta, \Synth\Bootstrap::snapshot());
    $profileContext = DiaryPage::buildNpcProfileContext($npc);
    $recollection = DiaryPage::latestRecollection($npc);
    $prompt = DiaryPage::upgradeDiaryPrompt(
        (string) ($profileMeta['DIARY_PROMPT'] ?? \Synth\Bootstrap::config('DIARY_PROMPT') ?? ''),
        $npc,
        null,
        $recollection
    );

    printf("NPC #%d: %s\n", $npcId, $npcName);
    printf("auto_diary_enabled: %s\n", $switches['auto_diary_enabled']['effective'] ? 'on' : 'off');
    printf("auto_diary_wait_enabled: %s\n", $switches['auto_diary_wait_enabled']['effective'] ? 'on' : 'off');
    printf("auto_diary_nearby_enabled: %s\n", $switches['auto_diary_nearby_enabled']['effective'] ? 'on' : 'off');
    printf("diary_history_events: %d\n", $historyLimit);
    echo "\nProfile context:\n", ($profileContext !== '' ? $profileContext : '(empty)'), "\n";
    if ($recollection !== null) {
        echo "\nLatest recollection:\n", $recollection, "\n";
    }

    if ($dryRun) {
        echo "\nDry run complete; no provider call was made.\n";
        exit(0);
    }

    if (!$switches['auto_diary_enabled']['effective']) {
        fwrite(STDERR, "Auto Diary is off for this NPC; no diary was requested.\n");
        exit(1);
    }

    if (!$assumeYes) {
        echo "\nPreview prompt ready (" . strlen($prompt) . " bytes). Queue/confirm manual diary? [y/N] ";
        $answer = fgets(STDIN);
        if ($answer === false || !in_array(strtolower(trim($answer)), ['y', 'yes'], true)) {
            fwrite(STDERR, "Not confirmed; no diary was requested.\n");
            exit(1);
        }
    }

    echo "Manual diary preview confirmed for {$npcName} (NPC #{$npcId}). Use the in-game diary trigger or active session to persist it to the loaded save.\n";
    exit(0);
} catch (\Throwable $error) {
    fwrite(STDERR, 'Diary request failed (' . $error::class . '): ' . $error->getMessage() . "\n");
    exit(1);
}
