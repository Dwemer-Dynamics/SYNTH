<?php
// Kept for existing instructions: validates, or with --apply force-imports, every shipped catalog pack through
// bin/catalog-sync.php. --fill-empty-profiles is passed through.
if (PHP_SAPI!=='cli') { http_response_code(404);exit; }
$apply=in_array('--apply',$argv,true);
$arguments=$apply ? array_merge(['import','--force'],in_array('--fill-empty-profiles',$argv,true) ? ['--fill-empty-profiles'] : []) : ['verify'];
passthru(implode(' ',array_map('escapeshellarg',array_merge([PHP_BINARY,dirname(__DIR__).'/bin/catalog-sync.php'],$arguments))),$status);
exit($status);
