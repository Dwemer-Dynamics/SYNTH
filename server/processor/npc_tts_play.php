<?php

// Game entry point: a permanent shim at the plugin's fixed URL. The endpoint is Synth\Api\V1\GameEndpoints\NpcTtsPlay.
require_once __DIR__ . '/../lib/autoload.php';
\Synth\Api\V1\GameEndpoints\NpcTtsPlay::serve(dirname(__DIR__));
