<?php

namespace Synth\Managers\CharacterManager;

// What TurnProfileLoader::load() leaves for the rest of the legacy dialogue pipeline: the speaker's NPC, profile and
// connector rows, and the legacy objects and values the pipeline (processor/comm.php, the rechat paths, the prompt
// includes) still reads as globals. A value the load did not set is null, as an unset global reads.
final class TurnProfile
{
    public $currentNpcData = null;
    public $currentProfileData = null;
    public $currentConnectorData = null;
    public $npcMaster = null;
    public $profile = null;
    public $connector = null;
    public $narrator = null;
    public $narratorData = null;
    public $connectorSlot = null;
    public $connectorId = null;
    public $activeProfile = null;
    public $result = null;
    public $isNarratorScopedRequest = null;
}
