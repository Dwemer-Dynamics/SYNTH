<?php

// v2 native dialogue routes over the validated wire event: see Synth\Api\V2\WireRouter (api/v2/WireRouter.php).
// main.php and the tests call this name.
function synth_api_v2_route(array $event): ?string { return \Synth\Api\V2\WireRouter::route($event); }
