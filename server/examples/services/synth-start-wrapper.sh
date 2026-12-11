#!/bin/bash
# Example start wrapper for a second SYNTH install beside the default one (install root-owned, for example as
# /var/lib/synth-second/bin/start.sh, and name it in Apache with SetEnv SYNTH_BACKGROUND_START_SCRIPT).
# It runs bin/synth-services.sh with this install's own heartbeat port, state and temp directories and
# notification ports, so its workers never share the defaults (12348, 8091/8092, locks in /tmp).
# Give Apache the same SYNTH_BACKGROUND_PORT, SYNTH_BACKGROUND_STATE_DIR and SYNTH_NOTIFY_* values.
[ "$(id -un)" = www-data ] || { echo "run as www-data" >&2; exit 1; }
SERVER_ROOT=/var/www/html/SynthserverSecond
export SYNTH_BACKGROUND_PORT=12358
export SYNTH_BACKGROUND_STATE_DIR=/var/lib/synth-second/state
export TMPDIR=/var/lib/synth-second/tmp
export SYNTH_NOTIFY_HOST=127.0.0.1 SYNTH_NOTIFY_PORT=18191 SYNTH_NOTIFY_INTERNAL_PORT=18192
cd "$SERVER_ROOT" || exit 1
exec bash "$SERVER_ROOT/bin/synth-services.sh" run
