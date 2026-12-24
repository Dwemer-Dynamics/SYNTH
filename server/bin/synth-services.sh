#!/bin/bash
# Runs, starts, stops and checks the SYNTH background services: the worker supervisor lanes (speech, automations, general incl. sentiments)
# and the notify-server (bin/notify-server.php), behind the heartbeat port the web side probes.
#
# Usage: synth-services.sh run|start|stop|restart|status
#   run     the foreground supervisor (what the web auto-start runs); holds the heartbeat port
#   start   launches "run" detached ($SYNTH_BACKGROUND_START_SCRIPT instead, when set) and waits for the port
#   stop    sends TERM to the running supervisor, which stops its lanes and the notify-server
#   status  heartbeat port, supervisor pid and notify-server check
#
# Settings come from the environment, as before: SYNTH_BACKGROUND_PORT, SYNTH_BACKGROUND_STATE_DIR, TMPDIR,
# SYNTH_NOTIFY_*, SYNTH_NOTIFY_SERVER and SYNTH_LEGACY_MANAGER. Use the same environment for every command
# (for example through the install's start wrapper) so they find the same port and state directory.
# Output goes to log/service.log.

SERVER_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
# Share the PHP probe's default and existing environment override; never bind Dialectic's port by accident.
PORT="$(php -r 'require $argv[1]; echo synthBackgroundProcessorPort();' "$SERVER_ROOT/workers/Supervisor/Native/background_processor.php")" || exit 1
SERVICE_LOG="$SERVER_ROOT/log/service.log"
FALLBACK_SERVICE_LOG="${TMPDIR:-/tmp}/synth_service.log"
LOG_DIR="$(dirname "$SERVICE_LOG")"
STATE_DIR="$(php -r 'require $argv[1]; echo synthBackgroundProcessorStateDirectory();' "$SERVER_ROOT/workers/Supervisor/Native/background_processor.php")" || exit 1
PID_FILE="$STATE_DIR/synth_background_processor.pid"

# Prints the pid of the running supervisor, if the pid file names a live one.
supervisor_pid() {
    local pid
    pid="$(cat "$PID_FILE" 2>/dev/null)" || return 1
    [[ "$pid" =~ ^[1-9][0-9]*$ ]] && kill -0 "$pid" 2>/dev/null || return 1
    grep -qaE 'synth-services\.sh|service/start\.sh' "/proc/$pid/cmdline" 2>/dev/null || return 1
    echo "$pid"
}

services_status() {
    local pid
    if nc -z 127.0.0.1 "$PORT" 2>/dev/null; then echo "heartbeat port $PORT: listening"; else echo "heartbeat port $PORT: closed"; fi
    if pid="$(supervisor_pid)"; then echo "supervisor: running (pid $pid)"; else echo "supervisor: no pid in $PID_FILE"; fi
    if php "$SERVER_ROOT/bin/notify-server.php" --check >/dev/null 2>&1; then echo "notify-server: answering"; else echo "notify-server: not answering"; fi
}

services_start() {
    if nc -z 127.0.0.1 "$PORT" 2>/dev/null; then
        echo "already running"
        return 0
    fi
    local launch=(bash "$SERVER_ROOT/bin/synth-services.sh" run)
    if [ -n "${SYNTH_BACKGROUND_START_SCRIPT:-}" ]; then launch=(bash "$SYNTH_BACKGROUND_START_SCRIPT"); fi
    if command -v setsid >/dev/null; then launch=(setsid "${launch[@]}"); fi
    nohup "${launch[@]}" >/dev/null 2>&1 </dev/null &
    for _ in $(seq 1 20); do
        sleep 0.5
        if nc -z 127.0.0.1 "$PORT" 2>/dev/null; then echo "started"; return 0; fi
    done
    echo "not listening on port $PORT yet; see $SERVICE_LOG"
    return 1
}

services_stop() {
    local pid
    if ! pid="$(supervisor_pid)"; then
        echo "not running (no supervisor pid in $PID_FILE)"
        return 0
    fi
    kill -TERM "$pid"
    # The supervisor stops its lanes and notify-server, each within a few seconds.
    for _ in $(seq 1 60); do
        kill -0 "$pid" 2>/dev/null || { echo "stopped"; return 0; }
        sleep 0.25
    done
    echo "supervisor pid $pid did not stop within 15 seconds"
    return 1
}

case "${1:-}" in
    run) ;;
    start) services_start; exit $? ;;
    stop) services_stop; exit $? ;;
    restart) services_stop || exit 1; services_start; exit $? ;;
    status) services_status; exit 0 ;;
    *) echo "Usage: $0 run|start|stop|restart|status" >&2; exit 2 ;;
esac

mkdir -p "$STATE_DIR" || exit 1
LOCK_FILE="$STATE_DIR/synth_background_processor.lock"

# Ensure new files are group-readable/writable for dwemer + www-data workflows.
umask 0002

# Prevent concurrent web requests from starting duplicate manager loops before
# the heartbeat listener has finished binding its port.
exec 9>"$LOCK_FILE"
if ! flock -n 9; then
    echo "An instance of the SYNTH background processor is already starting or running."
    exit 1
fi

mkdir -p "$LOG_DIR" 2>/dev/null
if ! touch "$SERVICE_LOG" 2>/dev/null; then
    SERVICE_LOG="$FALLBACK_SERVICE_LOG"
    touch "$SERVICE_LOG" 2>/dev/null || true
fi

# Check if port is in use
if nc -z 127.0.0.1 "$PORT" 2>/dev/null; then
    echo "An instance of the script is already running."
    exit 1
fi
# Lets "synth-services.sh stop" find this process.
{ echo "$$" > "$PID_FILE"; } 2>/dev/null

# Keep one socket bound for the lifetime of the manager. The previous one-shot
# listener briefly released the port after every health probe, which produced
# false connection-refused warnings while the processor was healthy.
nc -lk -s 127.0.0.1 -p "$PORT" </dev/null &>/dev/null 9>&- &
LISTENER_PID=$!

# Bound termination of an owned child, including one stopped or stuck outside PHP signal handling.
stop_service_child() {
    local child_pid="$1"
    local stop_ticks="${2:-20}"
    local stop_tick
    [[ "$child_pid" =~ ^[1-9][0-9]*$ ]] || return
    kill "$child_pid" 2>/dev/null
    for ((stop_tick=0; stop_tick<stop_ticks; stop_tick++)); do
        if ! kill -0 "$child_pid" 2>/dev/null; then break; fi
        sleep 0.05
    done
    if kill -0 "$child_pid" 2>/dev/null; then kill -KILL "$child_pid" 2>/dev/null; fi
    wait "$child_pid" 2>/dev/null
    return 0
}

# Runtime. The default is the worker supervisor (bin/worker-supervisor.php, one process per lane in
# WorkerRegistry::LANES). SYNTH_LEGACY_MANAGER=1 or "run --legacy-manager" starts the previous runtime instead
# (the shell speech loop plus workers/Legacy/manager.php); it is kept for one release and then removed.
LEGACY_MANAGER=0
if [ "${SYNTH_LEGACY_MANAGER:-0}" = "1" ] || [ "${2:-}" = "--legacy-manager" ]; then
    LEGACY_MANAGER=1
elif [ ! -f "$SERVER_ROOT/vendor/autoload.php" ]; then
    echo "[START] vendor/autoload.php is missing; starting the legacy manager instead of the worker supervisor." >> "$SERVICE_LOG"
    LEGACY_MANAGER=1
fi

TTS_SUPERVISOR_PID=""
GENERAL_LANE_PID=""
AUTOMATIONS_LANE_PID=""
AUTOMATION_MODELS_LANE_PID=""
NOTIFY_PID=""
MANAGER_PID=""
SLEEP_PID=""

# Stop and reap the children this supervisor owns, even while a manager tick is busy.
cleanup_service_children() {
    trap - EXIT TERM INT
    for child_pid in "$LISTENER_PID" "$TTS_SUPERVISOR_PID" "$GENERAL_LANE_PID" "$AUTOMATIONS_LANE_PID" "$AUTOMATION_MODELS_LANE_PID" "$NOTIFY_PID" "$MANAGER_PID" "$SLEEP_PID"; do
        if [[ "$child_pid" =~ ^[1-9][0-9]*$ ]]; then kill "$child_pid" 2>/dev/null; fi
    done
    for child_pid in "$LISTENER_PID" "$TTS_SUPERVISOR_PID" "$GENERAL_LANE_PID" "$AUTOMATIONS_LANE_PID" "$AUTOMATION_MODELS_LANE_PID" "$NOTIFY_PID" "$MANAGER_PID" "$SLEEP_PID"; do
        # The nested lane supervisors have their own one-second child shutdown bound.
        stop_service_child "$child_pid" 40
    done
}

# Keep one lane supervisor running: restart it after $2 seconds whenever it exits.
# Speech deadlines cannot wait for slower profile/memory tasks, so speech is a lane of its own.
run_worker_lane() {
    local lane="$1"
    local restart_delay="$2"
    shift 2
    (
        exec 9>&-
        trap 'stop_service_child "$lane_pid"; exit' TERM INT
        while true; do
            php "$SERVER_ROOT/bin/worker-supervisor.php" --lane="$lane" "$@" &>> "$SERVICE_LOG" &
            lane_pid=$!
            wait "$lane_pid"
            lane_pid=""
            sleep "$restart_delay" &
            lane_pid=$!
            wait "$lane_pid"
            lane_pid=""
        done
    ) &
}

# Keep the wake-up and game-RPC channel (bin/notify-server.php) running beside the workers. One that already answers (for
# example one the deploy started) is left alone; a stopped one is started again within 5 seconds. SYNTH_NOTIFY_SERVER=0 turns
# this off, and without the channel the plugin polls exactly as before.
run_notify_server() {
    (
        exec 9>&-
        trap 'stop_service_child "$notify_pid"; exit' TERM INT
        while true; do
            if ! php "$SERVER_ROOT/bin/notify-server.php" --check >/dev/null 2>&1; then
                php "$SERVER_ROOT/bin/notify-server.php" &>> "$SERVICE_LOG" &
                notify_pid=$!
                wait "$notify_pid"
                notify_pid=""
            fi
            sleep 5 &
            notify_pid=$!
            wait "$notify_pid"
            notify_pid=""
        done
    ) &
}
if [ "${SYNTH_NOTIFY_SERVER:-1}" != "0" ]; then
    run_notify_server
    NOTIFY_PID=$!
fi

if [ "$LEGACY_MANAGER" = "1" ]; then
# Speech deadlines cannot wait for slower profile/memory tasks in the manager.
(
    exec 9>&-
    trap 'stop_service_child "$tts_pid"; exit' TERM INT
    while true; do
        php "$SERVER_ROOT/workers/Speech/tts_dispatch.php" --loop &>> "$SERVICE_LOG" &
        tts_pid=$!
        wait "$tts_pid"
        tts_pid=""
        sleep 1 &
        tts_pid=$!
        wait "$tts_pid"
        tts_pid=""
    done
) &
TTS_SUPERVISOR_PID=$!

trap cleanup_service_children EXIT
trap 'exit 0' TERM INT

# Main loop
while true; do
    php "$SERVER_ROOT/workers/Legacy/manager.php" &>> "$SERVICE_LOG" 9>&- &
    MANAGER_PID=$!
    wait "$MANAGER_PID"
    MANAGER_PID=""
    sleep 5 &
    SLEEP_PID=$!
    wait "$SLEEP_PID"
    SLEEP_PID=""
done
fi

# Default runtime: a speech lane (a 10-second dispatch window, restarted after 1 second) and a general lane.
run_worker_lane speech 1 --max-seconds=10
TTS_SUPERVISOR_PID=$!
# One automations run lasts up to a minute and acts each second; the model answers scripts wait for have a lane of their own.
run_worker_lane automations 5 --max-seconds=60
AUTOMATIONS_LANE_PID=$!
run_worker_lane automationmodels 5
AUTOMATION_MODELS_LANE_PID=$!
run_worker_lane general 5
GENERAL_LANE_PID=$!

trap cleanup_service_children EXIT
trap 'exit 0' TERM INT

# The lanes restart their own supervisors; this process only has to stay alive, which keeps the heartbeat port bound.
wait "$GENERAL_LANE_PID"
