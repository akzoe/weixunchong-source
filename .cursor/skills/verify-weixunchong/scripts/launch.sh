#!/usr/bin/env bash
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
# shellcheck source=lib.sh
source "$SCRIPT_DIR/lib.sh"

WITH_LOGIN_GATE=0
FOREGROUND=0
PREPARE_DB="${WXC_VERIFY_PREPARE_DB:-1}"

usage() {
    cat <<'EOF'
Usage: bash .cursor/skills/verify-weixunchong/scripts/launch.sh [--with-login-gate] [--skip-db] [--foreground]

  --with-login-gate  also start DEBUG_AUTO_LOGIN=0 on :8789 for /app/login
  --skip-db          skip test MySQL prep/seed (legal pages and home GET still work)
  --foreground       keep php -S in this shell. Use when a sandbox reaps double-fork daemons.

Env: WXC_VERIFY_PORT (default 8788), WXC_VERIFY_LOGIN_PORT (default 8789)
Refuse: port 8080 (human preview), a busy shared test-DB lock, a foreign listener on the verify port.
EOF
}

for arg in "$@"; do
    case "$arg" in
        --with-login-gate) WITH_LOGIN_GATE=1 ;;
        --foreground) FOREGROUND=1 ;;
        --skip-db) PREPARE_DB=0 ;;
        --prepare-db) PREPARE_DB=1 ;;
        -h|--help) usage; exit 0 ;;
        *) echo "error: unknown argument $arg" >&2; usage >&2; exit 2 ;;
    esac
done

if [ "$VERIFY_PORT" = "8080" ] || [ "$VERIFY_LOGIN_PORT" = "8080" ]; then
    echo "error: port 8080 is the human preview (tools/start-dev-server.sh). Use 8788." >&2
    exit 2
fi

if [ "$VERIFY_PORT" = "$VERIFY_LOGIN_PORT" ]; then
    echo "error: WXC_VERIFY_PORT and WXC_VERIFY_LOGIN_PORT must differ" >&2
    exit 2
fi

ENV_FILE="${APP_CONFIG_PATH:-$VERIFY_ROOT/.env.php.test}"
case "$ENV_FILE" in
    /*) ;;
    *) ENV_FILE="$PWD/$ENV_FILE" ;;
esac
if [ ! -f "$ENV_FILE" ]; then
    if [ ! -f "$VERIFY_ROOT/tests/.env.php.test.example" ]; then
        echo "error: missing $ENV_FILE and tests/.env.php.test.example" >&2
        exit 2
    fi
    cp "$VERIFY_ROOT/tests/.env.php.test.example" "$ENV_FILE"
    echo "created $ENV_FILE from tests/.env.php.test.example"
fi

db_name="$(php -r '$c=include $argv[1]; echo (string)($c["DB_NAME"] ?? "");' "$ENV_FILE")"
if ! [[ "$db_name" =~ _test$ ]]; then
    echo "error: $ENV_FILE DB_NAME must end with _test (got '$db_name')" >&2
    exit 2
fi

if [ -f "$VERIFY_RUN_FILE" ]; then
    old_pid="$(json_get "$VERIFY_RUN_FILE" server_pid || true)"
    old_base="$(json_get "$VERIFY_RUN_FILE" base || true)"
    if pid_alive "$old_pid" && is_our_php_server "$old_pid"; then
        echo "error: verification server already running at $old_base (pid $old_pid). Run scripts/cleanup.sh first, or scripts/doctor.sh." >&2
        exit 2
    fi
    echo "removing stale run file"
    rm -f "$VERIFY_RUN_FILE"
fi

claim_port() {
    local port="$1"
    local listener
    listener="$(port_listener_pid "$port" || true)"
    if [ -z "$listener" ]; then
        return 0
    fi
    if is_our_php_server "$listener"; then
        echo "stopping leftover verify server on :$port (pid $listener)"
        stop_pid "$listener" "leftover php -S :$port"
        return 0
    fi
    echo "error: port $port is already in use by pid $listener, which is not this repo's php-dev-router.php" >&2
    exit 2
}

claim_port "$VERIFY_PORT"
if [ "$WITH_LOGIN_GATE" = "1" ]; then
    claim_port "$VERIFY_LOGIN_PORT"
fi

mkdir -p "$VERIFY_ROOT/tmp"
PROCESS_DIR="$(mktemp -d "$VERIFY_ROOT/tmp/$(date +%Y%m%d_%H%M%S)_verify_XXXXXX")"
RUN_ID="${PROCESS_DIR##*/}"
EVIDENCE_DIR="$VERIFY_SKILL_DIR/evidence/$RUN_ID"
mkdir -p "$EVIDENCE_DIR" "$VERIFY_SKILL_DIR/run"

PID_FILE="$PROCESS_DIR/${VERIFY_PORT}.pid"
LOGIN_PID_FILE="$PROCESS_DIR/login-${VERIFY_LOGIN_PORT}.pid"
LOCK_PID_FILE="$PROCESS_DIR/dblock-${VERIFY_PORT}.pid"
LOG_FILE="$PROCESS_DIR/${VERIFY_PORT}.log"
LOGIN_LOG_FILE="$PROCESS_DIR/login-${VERIFY_LOGIN_PORT}.log"
LOCK_PID=""
SERVER_PID=""
LOGIN_SERVER_PID=""
LOGIN_BASE=""
DB_PREPARED=false
KEEP_LOCK=0
finish_launch() {
    local rc=$?
    trap - EXIT TERM INT
    if [ "$KEEP_LOCK" != 1 ]; then
        if ! stop_verify_stack "$SERVER_PID" "$LOGIN_SERVER_PID" "$LOCK_PID"; then
            echo "error: verification cleanup failed; process records kept at $PROCESS_DIR" >&2
            exit 1
        fi
        rm -f "$PID_FILE" "$LOGIN_PID_FILE" "$LOCK_PID_FILE"
        remove_current_run "$RUN_ID"
    fi
    exit "$rc"
}
trap finish_launch EXIT
trap 'exit 143' TERM
trap 'exit 130' INT

export APP_CONFIG_PATH="$ENV_FILE"
export ENV="${ENV:-testing}"
export DEBUG_AUTO_LOGIN="${DEBUG_AUTO_LOGIN:-1}"
export DASHBOARD_TICKET_SECRET="${DASHBOARD_TICKET_SECRET:-test_dashboard_ticket_secret}"
export DASHBOARD_CONFIG_PATH="${DASHBOARD_CONFIG_PATH:-$VERIFY_ROOT/tests/integration/fixtures/dashboard_config_test.php}"
export SNAPSHOT_TEST_USERNAME="${SNAPSHOT_TEST_USERNAME:-explicit_test_admin}"
if [ -z "${SNAPSHOT_TEST_PASSWORD_HASH:-}" ]; then
    SNAPSHOT_TEST_PASSWORD_HASH="$(php -r 'echo password_hash("explicit_test_password", PASSWORD_DEFAULT);')"
    export SNAPSHOT_TEST_PASSWORD_HASH
fi

if [ "$PREPARE_DB" = "1" ]; then
    LOCK_PID="$(
        python3 "$SCRIPT_DIR/daemonize.py" --pid-file "$LOCK_PID_FILE" --log-file "$PROCESS_DIR/dblock.log" -- php "$SCRIPT_DIR/hold-test-db-lock.php" "$VERIFY_ROOT" "$LOCK_PID_FILE"
    )"
    sleep 0.4
    if ! pid_alive "$LOCK_PID"; then
        cat "$PROCESS_DIR/dblock.log" >&2 || true
        echo "error: could not hold the shared weixunchong_test lock. Another local e2e/test run owns the DB. Wait or skip with --skip-db for HTTP-only features." >&2
        exit 2
    fi
    export WXC_TEST_DB_LOCK_HELD=1
    if bash "$VERIFY_ROOT/tools/prepare-integration-db.sh"; then
        bash "$VERIFY_ROOT/tools/php74-exec.sh" tests/tools/seed-test-user.php >/dev/null
        bash "$VERIFY_ROOT/tools/php74-exec.sh" tests/tools/seed-interaction-fixtures.php > "$EVIDENCE_DIR/fixtures.json"
        PENDING_PAY_ORDER="$(python3 -c 'import json,sys; print(json.load(open(sys.argv[1],encoding="utf-8")).get("pendingPayOrder") or "")' "$EVIDENCE_DIR/fixtures.json")"
        PUBLIC_ID="$(python3 -c 'import json,sys; print(json.load(open(sys.argv[1],encoding="utf-8")).get("publicId") or "")' "$EVIDENCE_DIR/fixtures.json")"
        if [ -z "$PENDING_PAY_ORDER" ] || [ -z "$PUBLIC_ID" ]; then
            echo "error: seed-interaction-fixtures.php did not print pendingPayOrder and publicId" >&2
            cat "$EVIDENCE_DIR/fixtures.json" >&2 || true
            exit 2
        fi
        DB_PREPARED=true
        echo "test DB prepared and seeded"
        echo "  continue-pay order: $PENDING_PAY_ORDER"
        echo "  public page: /p/$PUBLIC_ID"
    else
        echo "warning: test DB prep failed; legal pages still work, orders/checkout/user will not" >&2
        DB_PREPARED=false
    fi
fi

start_php_listen() {
    local port="$1"
    local pid_file="$2"
    local log_file="$3"
    : > "$log_file"
    bash "$VERIFY_ROOT/tools/php74-serve.sh" "${VERIFY_HOST}:${port}" >>"$log_file" 2>&1 &
    printf '%s\n' "$!" > "$pid_file"
}

echo "starting PHP verify server → http://${VERIFY_HOST}:${VERIFY_PORT}/app/"
if [ "$FOREGROUND" = "1" ]; then
    start_php_listen "$VERIFY_PORT" "$PID_FILE" "$LOG_FILE"
    SERVER_PID="$(cat "$PID_FILE")"
else
    SERVER_PID="$(
        python3 "$SCRIPT_DIR/daemonize.py" --pid-file "$PID_FILE" --log-file "$LOG_FILE" -- bash "$VERIFY_ROOT/tools/php74-serve.sh" "${VERIFY_HOST}:${VERIFY_PORT}"
    )"
fi

if [ "$WITH_LOGIN_GATE" = "1" ]; then
    echo "starting login-gate server → http://${VERIFY_HOST}:${VERIFY_LOGIN_PORT}/app/login"
    if [ "$FOREGROUND" = "1" ]; then
        DEBUG_AUTO_LOGIN=0 start_php_listen "$VERIFY_LOGIN_PORT" "$LOGIN_PID_FILE" "$LOGIN_LOG_FILE"
        LOGIN_SERVER_PID="$(cat "$LOGIN_PID_FILE")"
    else
        LOGIN_SERVER_PID="$(
            DEBUG_AUTO_LOGIN=0 python3 "$SCRIPT_DIR/daemonize.py" --pid-file "$LOGIN_PID_FILE" --log-file "$LOGIN_LOG_FILE" -- bash "$VERIFY_ROOT/tools/php74-serve.sh" "${VERIFY_HOST}:${VERIFY_LOGIN_PORT}"
        )"
    fi
    LOGIN_BASE="http://${VERIFY_HOST}:${VERIFY_LOGIN_PORT}"
fi

wait_for_server() {
    local label="$1" url="$2" log="$3" attempt
    for attempt in {1..10}; do
        if curl -sf --max-time 3 -o /dev/null "$url"; then
            return 0
        fi
        sleep 0.3
    done
    echo "error: $label server did not answer $url — see $log" >&2
    cat "$log" >&2 || true
    return 2
}

export BASE="http://${VERIFY_HOST}:${VERIFY_PORT}"
wait_for_server verify "$BASE/app/" "$LOG_FILE"
if [ -n "$LOGIN_BASE" ]; then
    wait_for_server login-gate "$LOGIN_BASE/app/login" "$LOGIN_LOG_FILE"
fi

export LOGIN_BASE ENV_FILE SERVER_PID LOGIN_SERVER_PID LOCK_PID PID_FILE LOGIN_PID_FILE LOCK_PID_FILE LOG_FILE LOGIN_LOG_FILE EVIDENCE_DIR RUN_ID DB_PREPARED
VERIFY_CURRENT_JSON="$(
    BASE="$BASE" LOGIN_BASE="$LOGIN_BASE" VERIFY_ROOT="$VERIFY_ROOT" VERIFY_SKILL_DIR="$VERIFY_SKILL_DIR" \
    VERIFY_HOST="$VERIFY_HOST" VERIFY_PORT="$VERIFY_PORT" VERIFY_LOGIN_PORT="$VERIFY_LOGIN_PORT" \
    SERVER_PID="$SERVER_PID" LOGIN_SERVER_PID="${LOGIN_SERVER_PID}" LOCK_PID="${LOCK_PID}" \
    PID_FILE="$PID_FILE" LOGIN_PID_FILE="$LOGIN_PID_FILE" LOCK_PID_FILE="$LOCK_PID_FILE" \
    LOG_FILE="$LOG_FILE" LOGIN_LOG_FILE="$LOGIN_LOG_FILE" ENV_FILE="$ENV_FILE" \
    DEBUG_AUTO_LOGIN="$DEBUG_AUTO_LOGIN" DB_PREPARED="$DB_PREPARED" EVIDENCE_DIR="$EVIDENCE_DIR" RUN_ID="$RUN_ID" \
    PENDING_PAY_ORDER="${PENDING_PAY_ORDER:-}" PUBLIC_ID="${PUBLIC_ID:-}" \
    python3 -c 'import json,os
login_pid=os.environ.get("LOGIN_SERVER_PID") or ""
lock_pid=os.environ.get("LOCK_PID") or ""
pending=os.environ.get("PENDING_PAY_ORDER") or ""
public_id=os.environ.get("PUBLIC_ID") or ""
print(json.dumps({
  "schema": 1,
  "root": os.environ["VERIFY_ROOT"],
  "skill_dir": os.environ["VERIFY_SKILL_DIR"],
  "base": os.environ["BASE"],
  "login_base": os.environ.get("LOGIN_BASE") or None,
  "host": os.environ["VERIFY_HOST"],
  "port": int(os.environ["VERIFY_PORT"]),
  "login_port": int(os.environ["VERIFY_LOGIN_PORT"]),
  "server_pid": int(os.environ["SERVER_PID"]),
  "login_server_pid": int(login_pid) if login_pid else None,
  "lock_pid": int(lock_pid) if lock_pid else None,
  "pid_file": os.environ["PID_FILE"],
  "login_pid_file": os.environ["LOGIN_PID_FILE"],
  "lock_pid_file": os.environ["LOCK_PID_FILE"],
  "log_file": os.environ["LOG_FILE"],
  "login_log_file": os.environ["LOGIN_LOG_FILE"],
  "app_config_path": os.environ["ENV_FILE"],
  "debug_auto_login": os.environ.get("DEBUG_AUTO_LOGIN","1"),
  "db_prepared": os.environ["DB_PREPARED"] == "true",
  "pending_pay_order": pending or None,
  "public_id": public_id or None,
  "evidence_dir": os.environ["EVIDENCE_DIR"],
  "run_id": os.environ["RUN_ID"],
}))'
)"
export VERIFY_CURRENT_JSON
write_current_json

# 前台模式脚本退出即服务结束，锁与后端进程必须随 EXIT trap 一起释放；
# 后台模式则由 cleanup.sh 负责停服务与放锁，这里解除 trap 以免脚本退出时误清理
if [ "$FOREGROUND" != "1" ]; then
    KEEP_LOCK=1
fi
echo ""
echo "verify server ready"
echo "  front:  http://${VERIFY_HOST}:${VERIFY_PORT}/app/"
if [ -n "$LOGIN_BASE" ]; then
    echo "  login:  ${LOGIN_BASE}/app/login"
fi
echo "  pid:    $SERVER_PID  ($PID_FILE)"
echo "  log:    $LOG_FILE"
echo "  config: $ENV_FILE"
echo "  db:     $db_name  prepared=$DB_PREPARED"
if [ -n "${PENDING_PAY_ORDER:-}" ]; then
    echo "  continue-pay: http://${VERIFY_HOST}:${VERIFY_PORT}/app/orders?status=todo"
fi
if [ -n "${PUBLIC_ID:-}" ]; then
    echo "  public: http://${VERIFY_HOST}:${VERIFY_PORT}/p/${PUBLIC_ID}"
fi
echo "  evidence: $EVIDENCE_DIR"
echo "  doctor: bash $SCRIPT_DIR/doctor.sh"
echo "  stop:   bash $SCRIPT_DIR/cleanup.sh"

if [ "$FOREGROUND" = "1" ]; then
    echo "foreground: waiting on php -S pid $SERVER_PID${LOGIN_SERVER_PID:+ and login $LOGIN_SERVER_PID}"
    if [ -n "${LOGIN_SERVER_PID:-}" ]; then
        while pid_alive "$SERVER_PID" && pid_alive "$LOGIN_SERVER_PID"; do
            sleep 0.2
        done
        if pid_alive "$SERVER_PID"; then
            wait "$LOGIN_SERVER_PID"
        else
            wait "$SERVER_PID"
        fi
    else
        wait "$SERVER_PID"
    fi
fi
