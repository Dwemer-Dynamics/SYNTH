<?php

declare(strict_types=1);

use Synth\Api\V1\GameEndpoints\GameData;
use Synth\Api\V1\LegacyEntry;

// POST /api/v1/plugins/manifest: the loaded plugin list, handled by GameEndpoints\GameData (the former gamedata.php).
LegacyEntry::requireGameDataType(['loaded_plugins']);
GameData::serve(LegacyEntry::root());
