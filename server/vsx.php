<?php

// Game entry point: a permanent shim at the plugin's fixed URL. The endpoint is Synth\Api\V1\GameEndpoints\VoiceSample.
require_once __DIR__ . '/lib/autoload.php';
\Synth\Api\V1\GameEndpoints\VoiceSample::serve(__DIR__);
