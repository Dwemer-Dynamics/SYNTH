#!/usr/bin/env bash
# Installs or updates SYNTH on a DwemerDistro. Core runs it as root on install, update and repair, with
# the repository checkout as the only argument and the product's port in SYNTH_HTTP_PORT:
#
#   SYNTH_HTTP_PORT=8110 bash <checkout>/server/bin/distro-deploy.sh <checkout>
#
# It copies server/ (and protocol/ when present) to /var/www/html/synth, installs the Composer packages,
# prepares the synth database, /var/lib/synth state folders and writable log/cache directories, runs
# tools/bootstrap-database.php, installs the Apache site from examples/apache/synth-site.conf and
# /etc/init.d/synth (notify-server and worker supervisor lanes), then checks the health route. A repeat
# run keeps local config/config.inc.php, conf/conf.php, conf/extensions.json, logs, audio cache, voices,
# the database and /var/lib/synth. The site listens on every address: SYNTH must answer other machines
# on a trusted LAN (see install.txt section 7), so this script never limits it to this machine.
set -euo pipefail

fail() {
    echo "$1" >&2
    exit "${2:-1}"
}

[[ ${EUID} -eq 0 ]] || fail "Run this deployment script as root." 2

source_root=${1:-}
server_source="${source_root}/server"
if [[ -z ${source_root} || ! -f ${server_source}/index.php || ! -f ${server_source}/composer.json ]]; then
    fail "Usage: server/bin/distro-deploy.sh <absolute SYNTH checkout path>" 2
fi
http_port=${SYNTH_HTTP_PORT:-8110}
if [[ ! ${http_port} =~ ^[0-9]+$ ]] || (( http_port < 1024 || http_port > 65535 )); then
    fail "SYNTH_HTTP_PORT must be an integer from 1024 through 65535." 2
fi

deployed_root=/var/www/html/synth
runtime_user=www-data
database=synth
database_role=synth
secrets_dir=/etc/synth
site=synth.conf
ports_conf=/etc/apache2/ports.conf

for command in a2enmod a2ensite apache2ctl composer curl git install openssl php psql rsync runuser sed \
    service setpriv setsid ss; do
    command -v "${command}" >/dev/null || fail "Missing required command: ${command}"
done
php -r 'exit(PHP_VERSION_ID >= 80401 ? 0 : 1);' \
    || fail "SYNTH needs PHP 8.4.1 or newer (Debian 13). This distro has PHP $(php -r 'echo PHP_VERSION;'). Update DwemerDistro."
missing=()
for extension in pdo_pgsql pgsql gd curl mbstring zip intl xml pcntl posix; do
    php -m | grep -qix "${extension}" || missing+=("${extension}")
done
(( ${#missing[@]} == 0 )) || fail "Missing PHP extensions: ${missing[*]}. Install php-pgsql php-gd php-curl php-mbstring php-zip php-intl php-xml."
command -v ffmpeg >/dev/null || echo "Warning: ffmpeg is missing, so voice-sample conversion and TTS transcoding will fail until it is installed." >&2

version_file="${source_root}/version.txt"
product_version=$(sed -n "s/^    public const PRODUCT_VERSION = '\([0-9.]*\)';$/\1/p" "${server_source}/lib/ServerBuild.php")
if [[ ! -s ${version_file} || $(sed -n '1p' "${version_file}" | tr -d '\r') != "${product_version}" ]]; then
    echo "Warning: version.txt does not match PRODUCT_VERSION ${product_version} in lib/ServerBuild.php." >&2
fi

# Another service on the port would take SYNTH's address; SYNTH's own earlier site may hold it.
if ss -ltn | awk '{print $4}' | grep -Eq "(^|:)${http_port}$" \
    && ! grep -Eqs "<VirtualHost[[:space:]]+\*:${http_port}>" "/etc/apache2/sites-enabled/${site}"; then
    fail "Port ${http_port} is already used by another service."
fi

# Stop the processes before their code changes; Core starts them again only through this script or startup.
if [[ -x /etc/init.d/synth ]] && grep -q '^# synth-distro-init' /etc/init.d/synth; then
    service synth stop || fail "Could not stop the synth service."
fi

install -d -m 0755 "${deployed_root}"
commit=$(git -c "safe.directory=${source_root}" -C "${source_root}" rev-parse --short=12 HEAD 2>/dev/null || true)
# Local config, logs, caches, voices and installed packages stay; every other file follows the checkout.
rsync -a --delete --chown=root:root --chmod=Du=rwx,Dgo=rx,Fu=rw,Fgo=r \
    --exclude=/config/config.inc.php --exclude='/config/*.local.php' \
    --exclude=/conf/conf.php --exclude=/conf/extensions.json --exclude=/.env \
    --exclude=/log/ --exclude=/logs/ --exclude=/soundcache/ --exclude=/data/tmp/ --exclude=/data/voices/ \
    --exclude=/data/bgl-maps/ --exclude=/data/pictures/ \
    --exclude=/data/extensions/ --exclude=/vendor/ --exclude=/protocol/ --exclude=/build-info.json \
    --exclude=/tests/ --exclude=/testing/ --exclude=/phpunit.xml --exclude=/.phpunit.result.cache \
    --exclude=/.github/ --exclude='/tools/deploy-*.ps1' \
    "${server_source}/" "${deployed_root}/"
if [[ -d ${source_root}/protocol ]]; then
    rsync -a --delete --chown=root:root --chmod=Du=rwx,Dgo=rx,Fu=rw,Fgo=r \
        "${source_root}/protocol/" "${deployed_root}/protocol/"
fi
install -d -o "${runtime_user}" -g "${runtime_user}" -m 2775 "${deployed_root}/soundcache"
chown "${runtime_user}:${runtime_user}" "${deployed_root}/soundcache"
chmod 2775 "${deployed_root}/soundcache"
install -d -o "${runtime_user}" -g "${runtime_user}" -m 0750 \
    "${deployed_root}/log" "${deployed_root}/soundcache/media" \
    "${deployed_root}/data/tmp" "${deployed_root}/data/tmp/voice_uploads" \
    "${deployed_root}/data/tmp/npc_tts_jobs" "${deployed_root}/data/tmp/npc_tts_status" \
    "${deployed_root}/data/bgl-maps" "${deployed_root}/data/extensions"
chown "${runtime_user}:${runtime_user}" "${deployed_root}/data/bgl-maps" "${deployed_root}/soundcache/media"
chmod 0750 "${deployed_root}/data/bgl-maps" "${deployed_root}/soundcache/media"
# User portraits and PipVision gallery images must stay writable by Apache (www-data) and group-shared.
install -d -o "${runtime_user}" -g "${runtime_user}" -m 2775 \
    "${deployed_root}/data/pictures" "${deployed_root}/data/pictures/gallery" \
    "${deployed_root}/data/pictures/profile"
chown "${runtime_user}:${runtime_user}" "${deployed_root}/data/pictures" \
    "${deployed_root}/data/pictures/gallery" "${deployed_root}/data/pictures/profile"
chmod 2775 "${deployed_root}/data/pictures" \
    "${deployed_root}/data/pictures/gallery" "${deployed_root}/data/pictures/profile"
# Voice samples must be writable by Apache (www-data) and readable/traversable by dwemer (audiocpp_server, in group www-data).
install -d -o "${runtime_user}" -g "${runtime_user}" -m 2770 "${deployed_root}/data/voices"
chown "${runtime_user}:${runtime_user}" "${deployed_root}/data/voices"
chmod 2770 "${deployed_root}/data/voices"
find "${deployed_root}/data/voices" -maxdepth 1 -type f \( -name '*.wav' -o -name '*.json' -o -name '.*.lock' \) \
    -exec chown "${runtime_user}:${runtime_user}" {} + \
    -exec chmod 0660 {} +
if [[ -n ${commit} ]]; then
    printf '{"version":"git-%s"}\n' "${commit}" > "${deployed_root}/build-info.json"
    chmod 0644 "${deployed_root}/build-info.json"
fi
env COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_HOME=/root/.config/composer \
    composer install --working-dir="${deployed_root}" --no-dev --no-interaction --no-progress --optimize-autoloader

install -d -o "${runtime_user}" -g "${runtime_user}" -m 0750 /var/lib/synth /var/lib/synth/db-backups

# A new install gets its own role, database and config. An existing config keeps its database and password.
config="${deployed_root}/config/config.inc.php"
legacy_conf="${deployed_root}/conf/conf.php"
if [[ ! -f ${config} && ! -f ${legacy_conf} ]]; then
    install -d -m 0700 "${secrets_dir}"
    [[ -s ${secrets_dir}/database-password ]] || (umask 077 && openssl rand -hex 32 > "${secrets_dir}/database-password")
    database_password=$(< "${secrets_dir}/database-password")
    if runuser -u postgres -- psql -Atqc "SELECT 1 FROM pg_roles WHERE rolname='${database_role}'" | grep -qx 1; then
        runuser -u postgres -- psql -q -v ON_ERROR_STOP=1 -c "ALTER ROLE ${database_role} LOGIN PASSWORD '${database_password}'"
    else
        runuser -u postgres -- psql -q -v ON_ERROR_STOP=1 -c "CREATE ROLE ${database_role} LOGIN PASSWORD '${database_password}'"
    fi
    if ! runuser -u postgres -- psql -Atqc "SELECT 1 FROM pg_database WHERE datname='${database}'" | grep -qx 1; then
        runuser -u postgres -- createdb --template=template0 --owner="${database_role}" --encoding=UTF8 "${database}"
    fi
    sed -e "s/^    'database' => 'synth',$/    'database' => '${database}',/" \
        -e "s/^    'username' => 'dwemer',$/    'username' => '${database_role}',/" \
        -e "s/^    'password' => 'dwemer',$/    'password' => '${database_password}',/" \
        "${deployed_root}/config/config.inc.tmpl.php" > "${config}.new"
    grep -q "'password' => '${database_password}'," "${config}.new" || fail "Could not write ${config} from its template."
    chown root:"${runtime_user}" "${config}.new"
    chmod 0640 "${config}.new"
    mv -f "${config}.new" "${config}"
fi

# Read the configured database name so superuser extensions can be enabled before bootstrapping.
if [[ -f ${config} ]]; then
    database_name=$(runuser -u "${runtime_user}" -- php -r '$c = include $argv[1]; echo is_array($c) ? (string) ($c["database"] ?? "") : "";' "${config}")
else
    database_name=$(runuser -u "${runtime_user}" -- php -r 'require_once $argv[1] . "/lib/runtime_bootstrap.php"; echo synthDbSetting("SYNTH_DB_NAME", "synth");' "${deployed_root}")
fi
[[ ${database_name} =~ ^[A-Za-z_][A-Za-z0-9_]*$ ]] \
    || fail "Could not determine a usable SYNTH database name from local configuration."
runuser -u postgres -- psql -q -v ON_ERROR_STOP=1 -d "${database_name}" -c 'CREATE EXTENSION IF NOT EXISTS vector WITH SCHEMA public' \
    || fail "pgvector is missing. Install postgresql-17-pgvector for this PostgreSQL version."
runuser -u postgres -- psql -q -v ON_ERROR_STOP=1 -d "${database_name}" -c 'CREATE EXTENSION IF NOT EXISTS pg_trgm WITH SCHEMA public' \
    || fail "pg_trgm extension could not be enabled in ${database_name}."

(cd "${deployed_root}" && runuser -u "${runtime_user}" -- php tools/bootstrap-database.php) \
    || fail "tools/bootstrap-database.php failed; check PostgreSQL and local configuration."
(cd "${deployed_root}" && runuser -u "${runtime_user}" -- php bin/extensions.php validate >/dev/null) \
    || echo "Warning: bin/extensions.php validate reported an invalid extension; check Server Plugins in the dashboard." >&2

# Apache: ports.conf owns the Listen line (Core removes it with the site on uninstall).
# PHP's error_log goes to log/php-errors.log beside the service logs, where Server Logs reads it.
a2enmod rewrite proxy proxy_http proxy_wstunnel >/dev/null
sed -e '/^# Safe loopback default\./,/^Listen[[:space:]]/d' \
    -e '/^Listen[[:space:]]/d' \
    -e "s/<VirtualHost \*:8110>/<VirtualHost *:${http_port}>/" \
    -e "s/Require local/Require all granted/" \
    -e "/^<VirtualHost /a\\    <IfModule php_module>\\n        php_admin_value error_log ${deployed_root}/log/php-errors.log\\n    </IfModule>" \
    "${deployed_root}/examples/apache/synth-site.conf" > "/etc/apache2/sites-available/${site}"
chmod 0644 "/etc/apache2/sites-available/${site}"
sed -i -E "/^Listen[[:space:]]+((127\\.0\\.0\\.1|0\\.0\\.0\\.0):)?${http_port}$/d" "${ports_conf}"
printf 'Listen 0.0.0.0:%s\n' "${http_port}" >> "${ports_conf}"
a2ensite "${site}" >/dev/null
apache2ctl configtest
service apache2 restart

# A hand-made /etc/init.d/synth (a manual install's) is kept once in /etc/synth before it is replaced.
if [[ -e /etc/init.d/synth ]] && ! grep -q '^# synth-distro-init' /etc/init.d/synth && [[ ! -e ${secrets_dir}/init.d-synth.before-distro ]]; then
    install -d -m 0700 "${secrets_dir}"
    cp -p /etc/init.d/synth "${secrets_dir}/init.d-synth.before-distro"
    echo "Kept the earlier /etc/init.d/synth as ${secrets_dir}/init.d-synth.before-distro." >&2
fi
install -m 0755 "${deployed_root}/examples/services/synth-init" /etc/init.d/synth
sed "s#/var/www/html/synth/log/#${deployed_root}/log/#g" "${deployed_root}/examples/services/synth-logrotate" > /etc/logrotate.d/synth
chmod 0644 /etc/logrotate.d/synth
command -v update-rc.d >/dev/null && update-rc.d synth defaults >/dev/null
service synth start
sleep 1
service synth status >/dev/null || fail "The synth service exited during startup; see ${deployed_root}/log/*.out."

health=$(curl --fail --silent --show-error --max-time 20 "http://127.0.0.1:${http_port}/synth/api/v1/health") \
    || fail "SYNTH's health route did not answer on port ${http_port}."
[[ ${health} == *'"status":"ok"'* && ${health} == *"\"version\":\"${product_version}\""* ]] \
    || fail "Unexpected health response: ${health:0:300}"

echo "Deployed SYNTH ${product_version} (${commit:-unknown build}) to ${deployed_root}."
echo "Server UI: http://<this machine's address>:${http_port}/synth/ui/"
