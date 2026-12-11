#!/usr/bin/env bash
# Restart or health-check the wake-up and game-RPC channel (bin/notify-server.php) of a deployed Synthserver.
#
#   sudo bash tools/notify-server-wsl.sh restart /var/www/html/Synthserver
#   sudo bash tools/notify-server-wsl.sh check /var/www/html/Synthserver
#
# restart stops only the channel started from that target, starts a new one as www-data detached from the caller, and waits
# up to 5 seconds for `notify-server.php --check` to pass. Exit 0 when healthy, 1 when not. bin/synth-services.sh also keeps one
# running; when this one is already answering, synth-services.sh leaves it alone.
set -u

ACTION="${1:-}"
TARGET="${2:-}"
EXPECTED_TARGET="/var/www/html/Synthserver"

if [ "$TARGET" != "$EXPECTED_TARGET" ]; then
    echo "Refusing unexpected target '$TARGET'. Expected '$EXPECTED_TARGET'." >&2
    exit 2
fi
SCRIPT="$TARGET/bin/notify-server.php"
if [ ! -f "$SCRIPT" ]; then
    echo "No notification channel at $SCRIPT." >&2
    exit 2
fi

check() {
    sudo -u www-data php "$SCRIPT" --check
}

case "$ACTION" in
    check)
        check
        exit $?
        ;;
    restart)
        pkill -f -x "php $SCRIPT" 2>/dev/null
        for _ in 1 2 3 4 5 6 7 8 9 10; do
            pgrep -f -x "php $SCRIPT" >/dev/null || break
            sleep 0.2
        done
        install -d -m 0755 -o www-data -g www-data "$TARGET/log"
        sudo -u www-data setsid nohup php "$SCRIPT" >> "$TARGET/log/notify-server.log" 2>&1 < /dev/null &
        for _ in 1 2 3 4 5 6 7 8 9 10; do
            sleep 0.5
            if check >/dev/null 2>&1; then
                check
                exit 0
            fi
        done
        check
        exit 1
        ;;
    *)
        echo "Usage: $0 restart|check $EXPECTED_TARGET" >&2
        exit 2
        ;;
esac
