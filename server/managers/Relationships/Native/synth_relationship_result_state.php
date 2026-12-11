<?php

require_once __DIR__.'/synth_relationship_interaction_state.php';
require_once __DIR__.'/synth_relationship_manual_state.php';

// Results and revisions share an acyclic dependency graph; an invalid input invalidates every descendant.
function synth_relationship_result_state_cte(): string
{
    return \Synth\Core\DbManager\Dao\RelationshipHistorySql::resultState();
}
