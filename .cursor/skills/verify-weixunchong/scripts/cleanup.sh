#!/usr/bin/env bash
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
# shellcheck source=lib.sh
source "$SCRIPT_DIR/lib.sh"

if [ ! -f "$VERIFY_RUN_FILE" ]; then
    echo "no run file; nothing to stop"
    exit 0
fi

run_id="$(json_get "$VERIFY_RUN_FILE" run_id)"
server_pid="$(json_get "$VERIFY_RUN_FILE" server_pid)"
login_pid="$(json_get "$VERIFY_RUN_FILE" login_server_pid)"
lock_pid="$(json_get "$VERIFY_RUN_FILE" lock_pid)"
pid_file="$(json_get "$VERIFY_RUN_FILE" pid_file)"
login_pid_file="$(json_get "$VERIFY_RUN_FILE" login_pid_file)"
lock_pid_file="$(json_get "$VERIFY_RUN_FILE" lock_pid_file)"
evidence_dir="$(json_get "$VERIFY_RUN_FILE" evidence_dir)"

for pid in "$server_pid" "$login_pid"; do
    if pid_alive "$pid" && ! is_our_php_server "$pid"; then
        echo "error: refusing to kill pid $pid — not this repo's php-dev-router.php" >&2
        exit 2
    fi
done
if [ -z "$run_id" ] || [ "$(json_get "$VERIFY_RUN_FILE" run_id)" != "$run_id" ]; then
    echo "error: verification run missing or changed during cleanup" >&2
    exit 2
fi

stop_verify_stack "$server_pid" "$login_pid" "$lock_pid"
rm -f "$pid_file" "$login_pid_file" "$lock_pid_file"
remove_current_run "$run_id"
echo "stopped verification processes"
if [ -n "$evidence_dir" ]; then
    echo "evidence kept at $evidence_dir"
fi
