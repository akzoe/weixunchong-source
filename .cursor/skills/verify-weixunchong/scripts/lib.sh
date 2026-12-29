#!/usr/bin/env bash
set -euo pipefail

resolve_repo_root() {
    local d="$1"
    while [ "$d" != "/" ]; do
        if [ -f "$d/README.md" ] && [ -f "$d/index.php" ] && [ -f "$d/tools/php-dev-router.php" ]; then
            printf '%s\n' "$d"
            return 0
        fi
        d="$(dirname "$d")"
    done
    echo "error: could not find Weixunchong repo root from $1" >&2
    return 1
}

VERIFY_SKILL_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
VERIFY_ROOT="$(resolve_repo_root "$VERIFY_SKILL_DIR")"
VERIFY_RUN_FILE="$VERIFY_SKILL_DIR/run/current.json"
VERIFY_HOST="${WXC_VERIFY_HOST:-127.0.0.1}"
VERIFY_PORT="${WXC_VERIFY_PORT:-8788}"
VERIFY_LOGIN_PORT="${WXC_VERIFY_LOGIN_PORT:-8789}"

if [ "$VERIFY_HOST" != "127.0.0.1" ]; then
    echo "error: WXC_VERIFY_HOST must be 127.0.0.1" >&2
    exit 2
fi

pid_alive() {
    local pid="${1:-}"
    if ! [[ "$pid" =~ ^[1-9][0-9]*$ ]] || ! kill -0 "$pid" 2>/dev/null; then
        return 1
    fi
    local state=""
    if [ -r "/proc/$pid/stat" ]; then
        state="$(sed -n 's/^[0-9]* (.*) \([A-Za-z]\).*/\1/p' "/proc/$pid/stat")"
    elif command -v ps >/dev/null 2>&1; then
        state="$(ps -p "$pid" -o stat= 2>/dev/null || true)"
    fi
    [[ "$state" != *Z* ]]
}

is_our_php_server() {
    local pid="${1:-}"
    local command
    command="$(ps -p "$pid" -o command= 2>/dev/null || true)"
    if [[ "$command" == *"php -S "* ]] && [[ "$command" == *"-t $VERIFY_ROOT"* ]] && [[ "$command" == *"php-dev-router.php"* ]]; then return 0; fi
    if [[ "$command" == *"bash $VERIFY_ROOT/tools/php74-serve.sh 127.0.0.1:"* ]]; then return 0; fi
    [[ "$command" == *"docker run "* ]] && [[ "$command" == *"$VERIFY_ROOT:/workspace"* ]] && [[ "$command" == *"/workspace/tools/php-dev-router.php"* ]]
}

is_our_docker_port() {
    local port="$1" container
    container="$(docker ps --filter "label=wxc.verify.root=$VERIFY_ROOT" --filter "label=wxc.verify.port=$port" --format '{{.ID}}' 2>/dev/null)"
    [ -n "$container" ] && [ "$(docker port "$container" "$port/tcp" 2>/dev/null)" = "127.0.0.1:$port" ]
}

port_listener_pid() {
    local port="$1"
    lsof -nP -iTCP:"$port" -sTCP:LISTEN 2>/dev/null | awk 'NR==2 { print $2 }'
}

json_get() {
    local file="$1"
    local key="$2"
    python3 -c 'import json,sys; d=json.load(open(sys.argv[1],encoding="utf-8")); v=d.get(sys.argv[2],"");
print("true" if v is True else "false" if v is False else "" if v is None else v)' "$file" "$key"
}

write_current_json() {
    python3 -c 'import json,os,sys
path=sys.argv[1]
payload=json.loads(os.environ["VERIFY_CURRENT_JSON"])
os.makedirs(os.path.dirname(path), exist_ok=True)
json.dump(payload, open(path,"w",encoding="utf-8"), indent=2, ensure_ascii=False)
open(path,"a",encoding="utf-8").write("\n")' "$VERIFY_RUN_FILE"
}

stop_pid() {
    local pid="${1:-}"
    local label="${2:-process}"
    if ! pid_alive "$pid"; then
        return 0
    fi
    echo "stopping $label pid $pid"
    kill "$pid" 2>/dev/null || true
    local i
    for i in {1..50}; do
        pid_alive "$pid" || return 0
        sleep 0.1
    done
    if pid_alive "$pid"; then
        echo "error: $label pid $pid did not exit" >&2
        return 1
    fi
}

stop_verify_stack() {
    local server_pid="$1" login_pid="$2" lock_pid="$3" failed=0
    stop_pid "$server_pid" "verify php -S" || failed=1
    stop_pid "$login_pid" "login-gate php -S" || failed=1
    if [ "$failed" = 1 ]; then
        return 1
    fi
    stop_pid "$lock_pid" "test-db lock"
}

remove_current_run() {
    if [ -f "$VERIFY_RUN_FILE" ] && [ "$(json_get "$VERIFY_RUN_FILE" run_id)" = "$1" ]; then
        rm -f "$VERIFY_RUN_FILE"
    fi
}
