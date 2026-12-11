<?php

// Full administrative replacements have their own provenance, not fabricated dialogue/provider dependencies.
function synth_relationship_manual_state_cte(): string
{
    return \Synth\Core\DbManager\Dao\RelationshipHistorySql::manualState();
}
