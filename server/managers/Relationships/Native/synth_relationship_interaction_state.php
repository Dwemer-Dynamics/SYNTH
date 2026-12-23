<?php

require_once __DIR__.'/synth_relationship_pair_evidence.php';

// Accepted paired evidence is checked against its original context, not current administrative controls.
function synth_relationship_interaction_state_cte(): string
{
    return \Synth\Core\DbManager\Dao\RelationshipHistorySql::interactionState();
}
