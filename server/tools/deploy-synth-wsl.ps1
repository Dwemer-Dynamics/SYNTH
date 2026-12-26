param(
    [string]$Distro = "DwemerAI4Skyrim3",
    [string]$Target = "/var/www/html/synth"
)

$ErrorActionPreference = "Stop"

$sourceRoot = (Resolve-Path (Join-Path $PSScriptRoot "..")).Path.Replace('\', '/')
$sourceLinux = (& wsl.exe -d $Distro -- wslpath -a -u -- $sourceRoot).Trim()
$expectedTarget = "/var/www/html/synth"
if ($Target -ne $expectedTarget) {
    throw "Refusing unexpected deployment target '$Target'. Expected '$expectedTarget'."
}

# Read-only: refuse an unpatched PHP CLI or Apache PHP runtime in this distro before creating or syncing anything.
& wsl.exe -d $Distro -- sudo bash "$sourceLinux/tools/check-php-runtime-security.sh"
if ($LASTEXITCODE -ne 0) {
    throw "PHP runtime security preflight failed in WSL distro '$Distro'; nothing was deployed. Update the distro's PHP packages, restart Apache and PHP-FPM, then deploy again."
}

# Read-only: the dependency install below runs Composer as the unprivileged nobody user through sudo, so look for it
# on that same PATH before touching the deployment target.
& wsl.exe -d $Distro -- sudo -u nobody sh -c 'command -v composer >/dev/null'
if ($LASTEXITCODE -ne 0) {
    throw "Composer is missing from the install user's PATH in WSL distro '$Distro'. Install Composer with the distribution's package manager, then retry."
}

& wsl.exe -d $Distro -- sudo install -d -m 0755 -o www-data -g www-data $Target
if ($LASTEXITCODE -ne 0) { throw "Failed to create the SYNTH server deployment directory." }

# Production PHP dependencies come only from the tracked composer.lock, installed with the distro's own PHP and
# Composer as an unprivileged user in a private staging directory (no plugins, no package scripts). They are
# synchronized before the source, so an install or upgrade never serves new code against an older vendor tree.
$vendorStage = (& wsl.exe -d $Distro -- sudo mktemp -d /tmp/synth-vendor.XXXXXXXX | Out-String).Trim()
if ($LASTEXITCODE -ne 0 -or $vendorStage -notmatch '^/tmp/synth-vendor\.[A-Za-z0-9]{8}$') {
    throw "Failed to create the dependency staging directory; nothing was deployed."
}
try {
    # composer.json classmaps application folders, so Composer runs in a copy of the source tree without secrets,
    # Git metadata or existing vendor trees.
    & wsl.exe -d $Distro -- sudo rsync -a --chmod=D0700,F0600 --exclude=.git --exclude=/vendor/ --exclude=unittests/vendor/ `
        --exclude=.env --exclude='.env.*' --exclude=conf/conf.php --include=/conf/conf_loader.php `
        --exclude='/conf/conf_*.php' "$sourceLinux/" "$vendorStage/"
    if ($LASTEXITCODE -ne 0) { throw "Failed to copy the checkout into the dependency staging directory; nothing was deployed." }
    & wsl.exe -d $Distro -- sudo test -f "$vendorStage/composer.json" -a -f "$vendorStage/composer.lock"
    if ($LASTEXITCODE -ne 0) { throw "composer.json or composer.lock is missing from the checkout; nothing was deployed." }
    & wsl.exe -d $Distro -- sudo chown -R nobody:nogroup $vendorStage
    if ($LASTEXITCODE -ne 0) { throw "Failed to prepare the dependency staging directory; nothing was deployed." }
    $composer = @('sudo', '-u', 'nobody', 'env', "COMPOSER_HOME=$vendorStage/.composer",
        "COMPOSER_CACHE_DIR=$vendorStage/.cache", 'composer', "--working-dir=$vendorStage")
    & wsl.exe -d $Distro -- @composer validate --no-check-publish --no-check-all
    if ($LASTEXITCODE -ne 0) { throw "composer.lock does not match composer.json; nothing was deployed." }
    & wsl.exe -d $Distro -- @composer install --no-dev --no-interaction --no-progress --prefer-dist `
        --no-plugins --no-scripts --optimize-autoloader
    if ($LASTEXITCODE -ne 0) { throw "Failed to install the locked production dependencies; nothing was deployed." }
    & wsl.exe -d $Distro -- @composer check-platform-reqs --no-dev
    if ($LASTEXITCODE -ne 0) { throw "This distro's PHP does not meet the locked dependency requirements; nothing was deployed." }
    & wsl.exe -d $Distro -- sudo rsync -a --delete "$vendorStage/vendor/" "$Target/vendor/"
    if ($LASTEXITCODE -ne 0) { throw "Failed to synchronize the production dependencies." }
} finally {
    & wsl.exe -d $Distro -- sudo rm -rf --one-file-system -- $vendorStage
}

# Exclusions protect destination state from --delete and keep local test jobs/worktree metadata out of runtime.
& wsl.exe -d $Distro -- sudo rsync -a `
    --delete `
    --exclude=.git `
    --exclude=.github/ `
    --exclude=.env `
    --exclude='.env.*' `
    --exclude=.phpunit.result.cache `
    --exclude=/vendor/ `
    --exclude=unittests/vendor/ `
    --exclude=config/config.inc.php `
    --exclude='config/*.local.php' `
    --exclude=conf/conf.php `
    --include=/conf/conf_loader.php `
    --exclude='/conf/conf_*.php' `
    --exclude=conf/character_map.json `
    --exclude=conf/extensions.json `
    --exclude=log/ `
    --exclude=logs/ `
    --exclude=soundcache/ `
    --exclude=cache/ `
    --exclude=media/ `
    --exclude=db/ `
    --exclude=uploads/ `
    --exclude=tmp/ `
    --exclude=data/tmp/ `
    --exclude=data/bgl-maps/ `
    --exclude=data/pictures/ `
    --exclude=data/extensions/ `
    --exclude=ui/tmp/ `
    --exclude=ui/data/manualbackup/ `
    --exclude='data/CurrentModel_*.json' `
    --exclude=data/.manager.state.json `
    --exclude=data/pipeline_status.json `
    --exclude=data/voice_sync_status.json `
    --exclude=data/pictures/gallery/ `
    --exclude=data/plugin_packages/ `
    --exclude=data/voices/ `
    --exclude=/protocol/ `
    "$sourceLinux/" "$Target/"
if ($LASTEXITCODE -ne 0) { throw "Failed to synchronize the SYNTH server source." }

# The protocol schemas live once at the repository root, beside server/; the server reads them from its own protocol/.
& wsl.exe -d $Distro -- sudo rsync -a --delete "$sourceLinux/../protocol/" "$Target/protocol/"
if ($LASTEXITCODE -ne 0) { throw "Failed to synchronize the protocol schemas." }

& wsl.exe -d $Distro -- sudo install -d -m 2775 -o www-data -g www-data "$Target/soundcache"
if ($LASTEXITCODE -ne 0) { throw "Failed to prepare the SYNTH server soundcache directory." }

& wsl.exe -d $Distro -- sudo install -d -m 0750 -o www-data -g www-data `
    "$Target/log" "$Target/logs" "$Target/soundcache/media" `
    "$Target/data/tmp" "$Target/data/tmp/voice_uploads" "$Target/data/tmp/npc_tts_jobs" `
    "$Target/data/tmp/npc_tts_status" "$Target/data/bgl-maps" "$Target/data/extensions" `
    "$Target/cache" "$Target/media" "$Target/db" "$Target/uploads" "$Target/data/plugin_packages"
if ($LASTEXITCODE -ne 0) { throw "Failed to prepare the SYNTH server runtime directories." }

& wsl.exe -d $Distro -- sudo install -d -m 2775 -o www-data -g www-data `
    "$Target/data/pictures" "$Target/data/pictures/gallery" "$Target/data/pictures/profile"
if ($LASTEXITCODE -ne 0) { throw "Failed to prepare the SYNTH server picture directories." }

& wsl.exe -d $Distro -- sudo install -d -m 2770 -o www-data -g www-data "$Target/data/voices"
if ($LASTEXITCODE -ne 0) { throw "Failed to prepare the SYNTH server voice directory." }

& wsl.exe -d $Distro -- bash -lc "if [ ! -f '$Target/config/config.inc.php' ] && [ ! -f '$Target/conf/conf.php' ]; then sudo cp '$Target/conf/conf.sample.php' '$Target/conf/conf.php'; fi"
if ($LASTEXITCODE -ne 0) { throw "Failed to initialize the SYNTH server configuration." }

& wsl.exe -d $Distro -- sudo chown -R www-data:www-data $Target
if ($LASTEXITCODE -ne 0) { throw "Failed to apply the SYNTH server runtime ownership." }

# Rsync preserves the Windows source-root mode, so restore least-privilege runtime modes afterward.
& wsl.exe -d $Distro -- sudo chmod 0755 $Target
if ($LASTEXITCODE -ne 0) { throw "Failed to apply the SYNTH server root directory permissions." }

& wsl.exe -d $Distro -- sudo chmod 0750 `
    "$Target/log" "$Target/logs" "$Target/soundcache/media" `
    "$Target/data/tmp" "$Target/data/tmp/voice_uploads" "$Target/data/tmp/npc_tts_jobs" `
    "$Target/data/tmp/npc_tts_status" "$Target/data/bgl-maps" "$Target/data/extensions" `
    "$Target/cache" "$Target/media" "$Target/db" "$Target/uploads" "$Target/data/plugin_packages"
if ($LASTEXITCODE -ne 0) { throw "Failed to apply the SYNTH server runtime directory permissions." }

& wsl.exe -d $Distro -- sudo chmod 2775 `
    "$Target/soundcache" "$Target/data/pictures" "$Target/data/pictures/gallery" "$Target/data/pictures/profile"
if ($LASTEXITCODE -ne 0) { throw "Failed to apply the SYNTH server shared directory permissions." }

& wsl.exe -d $Distro -- sudo chmod 2770 "$Target/data/voices"
if ($LASTEXITCODE -ne 0) { throw "Failed to apply the SYNTH server voice directory permissions." }

& wsl.exe -d $Distro -- bash -lc "sudo find '$Target/data/voices' -maxdepth 1 -type f \( -name '*.wav' -o -name '*.json' -o -name '.*.lock' \) -exec chmod 0660 {} +"
if ($LASTEXITCODE -ne 0) { throw "Failed to apply the SYNTH server voice file permissions." }

& wsl.exe -d $Distro -- bash -lc "if [ -f '$Target/config/config.inc.php' ]; then sudo chmod 0640 '$Target/config/config.inc.php'; fi; if [ -f '$Target/conf/conf.php' ]; then sudo chmod 0640 '$Target/conf/conf.php'; fi"
if ($LASTEXITCODE -ne 0) { throw "Failed to protect the SYNTH server configuration." }

& wsl.exe -d $Distro -- sudo -u www-data php "$Target/tools/bootstrap-database.php"
if ($LASTEXITCODE -ne 0) { throw "SYNTH server database bootstrap or schema verification failed." }

$apacheSource = "$sourceLinux/tools/apache/synth.conf"
& wsl.exe -d $Distro -- sudo install -m 0644 $apacheSource /etc/apache2/sites-available/synth.conf
if ($LASTEXITCODE -ne 0) { throw "Failed to install the SYNTH server Apache site." }

& wsl.exe -d $Distro -- sudo a2ensite synth.conf
if ($LASTEXITCODE -ne 0) { throw "Failed to enable the SYNTH server Apache site." }

& wsl.exe -d $Distro -- sudo apache2ctl configtest
if ($LASTEXITCODE -ne 0) { throw "Apache rejected the SYNTH server site configuration." }

& wsl.exe -d $Distro -- sudo apache2ctl graceful
if ($LASTEXITCODE -ne 0) { throw "Failed to reload Apache." }

# Restart the wake-up and game-RPC channel from the new code and check it answers. The plugin polls without it, so an
# unhealthy channel is a warning, not a failed deploy.
& wsl.exe -d $Distro -- sudo bash "$Target/tools/notify-server-wsl.sh" restart $Target
if ($LASTEXITCODE -ne 0) {
    Write-Warning "The notification channel (bin/notify-server.php) did not answer its health check; see $Target/log/notify-server.log. The plugin falls back to polling."
}

Write-Host "SYNTH server deployed to $Target on http://127.0.0.1:8110/synth/."
