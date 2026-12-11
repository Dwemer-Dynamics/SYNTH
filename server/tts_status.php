<?php

// Game entry point: a permanent shim at the plugin's fixed URL. The endpoint is Synth\Api\V1\GameEndpoints\TtsStatus.
require_once __DIR__ . '/lib/autoload.php';
\Synth\Api\V1\GameEndpoints\TtsStatus::serve(__DIR__, strval($_GET['cache_key'] ?? ''));
