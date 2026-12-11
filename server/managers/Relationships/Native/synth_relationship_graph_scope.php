<?php

// Expand only through saved paired publications. These private scopes validate dependencies, not raw-history access.
function synth_relationship_graph_scope_cte(): string
{
    return \Synth\Core\DbManager\Dao\RelationshipHistorySql::graphScope();
}
