<?php

declare(strict_types=1);

use Synth\Api\V1\GameEndpoints\GameData;
use Synth\Api\V1\LegacyEntry;

// POST /api/v1/npc/add: an actor profile record, handled by GameEndpoints\GameData (the former gamedata.php).
LegacyEntry::requireGameDataType(['actor_profile']);
GameData::serve(LegacyEntry::root());
