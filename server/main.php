<?php

// Game entry point: a permanent shim. The v2 wire router (api/v2) serves the native routes itself; every other event
// runs the legacy runtime here, at global scope as before, and its family is chosen by Synth\Api\V2\PipelineRouter.
error_reporting(E_ALL);
ini_set("display_errors", "0");

require_once __DIR__ . DIRECTORY_SEPARATOR . "lib" . DIRECTORY_SEPARATOR . "autoload.php";

$synthIngressEvent = null;
$synthAdmission = null;
try {
    if (\Synth\Api\V2\MainEntry::serve(__DIR__, $synthIngressEvent, $synthAdmission)) {
        require __DIR__ . DIRECTORY_SEPARATOR . "api" . DIRECTORY_SEPARATOR . "v2" . DIRECTORY_SEPARATOR . "pipeline.php";
    }
} catch (Throwable $e) {
    \Synth\Api\V2\MainEntry::recover($e);
} finally {
    unset($synthAdmission);
}
