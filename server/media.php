<?php

declare(strict_types=1);

// Game entry point: a permanent shim at the plugin's fixed URL. The endpoint is Synth\Api\V1\GameEndpoints\Media.
require_once __DIR__ . '/lib/autoload.php';
\Synth\Api\V1\GameEndpoints\Media::serve(__DIR__);
