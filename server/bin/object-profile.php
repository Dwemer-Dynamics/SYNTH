<?php

/**
 * Fill missing profile fields for an existing Item NPC, once.
 *
 *   php bin/object-profile.php [--dry-run] <npc_id> [description]
 *   php bin/object-profile.php --help
 */
declare(strict_types=1);

use Synth\Core\DbManager\Dao\NpcDao;
use Synth\Core\DbManager\Database;
use Synth\Core\Entities\System\NpcBiographyGeneration;
use Synth\Managers\CharacterManager\BiographyGenerator;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$usage = "Usage: php bin/object-profile.php [--dry-run] <npc_id> [description]\n"
    . "Fill missing biography/profile fields for an existing Item NPC without replacing authored text.\n"
    . "Options:\n"
    . "  --dry-run   Inspect the Item NPC and report missing fields without calling a model or writing.\n"
    . "  -h, --help  Show this help text.\n";

$args = array_slice($argv, 1);
$dryRun = false;
$positional = [];
foreach ($args as $arg) {
    if ($arg === '-h' || $arg === '--help') {
        echo $usage;
        exit(0);
    }
    if ($arg === '--dry-run') {
        $dryRun = true;
        continue;
    }
    if (str_starts_with($arg, '-')) {
        fwrite(STDERR, "Unknown option '{$arg}'.\n{$usage}");
        exit(1);
    }
    $positional[] = $arg;
}

$id = filter_var($positional[0] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($id === false || count($positional) > 2) {
    fwrite(STDERR, $usage);
    exit(1);
}
$description = $positional[1] ?? null;

require_once __DIR__ . '/../lib/autoload.php';
require_once __DIR__ . '/../lib/runtime_bootstrap.php';

synthRuntimeBootstrapIfNeeded(dirname(__DIR__), ['run_db_updates' => false]);
$db = \Synth\Bootstrap::db();
Database::boot($db);

if (!NpcDao::current($db)->isObjectNpc((int) $id)) {
    fwrite(STDERR, "No Item NPC with that NPC ID.\n");
    exit(1);
}

$generator = new BiographyGenerator();

if ($dryRun) {
    $subject = NpcBiographyGeneration::findSubject((int) $id);
    if ($subject === null) {
        fwrite(STDERR, "No Item NPC with that NPC ID.\n");
        exit(1);
    }
    $existing = is_array($subject['existing'] ?? null) ? $subject['existing'] : [];
    $missing = array_values(array_diff(NpcBiographyGeneration::OBJECT_FIELDS, array_keys($existing)));
    echo json_encode([
        'npc_id' => (int) $id,
        'name' => (string) $subject['name'],
        'object_complete' => (bool) ($subject['object_complete'] ?? false),
        'missing_fields' => $missing,
        'base_label' => $description !== null && trim($description) !== '' ? trim($description) : ($subject['base_label'] ?? null),
        'connector_configured' => $generator->connectorId() !== null,
    ], JSON_UNESCAPED_SLASHES) . "\n";
    exit(0);
}

$publish = method_exists($db, 'withManagementTransaction')
    ? static fn (\Closure $write): bool => (bool) $db->withManagementTransaction(static fn (): bool => $write())
    : null;
$refusal = $generator->generate((int) $id, $publish, $description);

if ($refusal === null) {
    echo "Filled missing object profile fields.\n";
    exit(0);
}
if ($refusal === BiographyGenerator::HAS_BIOGRAPHY) {
    echo "Object profile already complete.\n";
    exit(0);
}

fwrite(STDERR, "Could not fill object profile ({$refusal}).\n");
exit(1);
