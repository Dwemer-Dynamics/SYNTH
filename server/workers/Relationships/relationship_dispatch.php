<?php

// Thin hook: the relationship dispatch pass lives in workers/Relationships/RelationshipRunner.php.
// Use a fresh CLI process so the manager cannot share its PostgreSQL socket or legacy request globals.
require_once __DIR__ . '/../../lib/autoload.php';
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
if ($argc!==1) {fwrite(STDERR,"Usage: php workers/Relationships/relationship_dispatch.php\n");exit(2);}
$enginePath=dirname(__DIR__, 2).DIRECTORY_SEPARATOR;
exit(\Synth\Workers\Relationships\RelationshipRunner::dispatch($enginePath));
