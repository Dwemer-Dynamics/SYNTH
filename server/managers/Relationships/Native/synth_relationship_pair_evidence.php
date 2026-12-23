<?php

require_once __DIR__.'/synth_relationship_responder.php';

// Private saved-pair proof. Never add these receipts to ordinary speech/history sources.
// A ready hashed publication proves acceptance; mutable cancellation timestamps do not.
function synth_relationship_pair_evidence_cte(): string
{
    return \Synth\Core\DbManager\Dao\RelationshipHistorySql::pairEvidence();
}
