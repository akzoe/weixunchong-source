#!/usr/bin/env bash
# A11y 审计一键 runner：测试库 + 已登录/匿名双 dev server + axe-core 审计。
#
#   bash tools/run-a11y-e2e.sh
#
# 可选：WXC_A11Y_PORT（默认 8772）、WXC_A11Y_LOGIN_PORT（默认 8773）。
# 仅打本地测试库；seeder 拒绝非 *_test 库；axe-audit 拒绝指向生产。
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
if [ "${WXC_TEST_DB_LOCK_HELD:-0}" != "1" ]; then
    exec php "$ROOT/tools/with-test-db-lock.php" bash "$0" "$@"
fi
cd "$ROOT"

PORT="${WXC_A11Y_PORT:-8772}"
LOGIN_PORT="${WXC_A11Y_LOGIN_PORT:-8773}"
HOST="127.0.0.1"
BASE="http://${HOST}:${PORT}"
LOGIN_BASE="http://${HOST}:${LOGIN_PORT}"
PID_FILE="${TMPDIR:-/tmp}/wxc-a11y-dev-${PORT}.pid"
LOGIN_PID_FILE="${TMPDIR:-/tmp}/wxc-a11y-login-${LOGIN_PORT}.pid"
LOG_FILE="${TMPDIR:-/tmp}/wxc-a11y-dev-${PORT}.log"
LOGIN_LOG_FILE="${TMPDIR:-/tmp}/wxc-a11y-login-${LOGIN_PORT}.log"

for port in "$PORT" "$LOGIN_PORT"; do
    if ! php -r '$socket = @stream_socket_server($argv[1], $errno, $error); if ($socket === false) exit(1); fclose($socket);' "tcp://${HOST}:${port}"; then
        echo "run-a11y-e2e: port is already in use: ${HOST}:${port}" >&2
        exit 2
    fi
done

# 1) 测试库就绪 + 迁移到干净基线
bash "$ROOT/tools/prepare-integration-db.sh"

export APP_CONFIG_PATH="${APP_CONFIG_PATH:-$ROOT/.env.php.test}"
export ENV="${ENV:-testing}"
export DEBUG_AUTO_LOGIN="${DEBUG_AUTO_LOGIN:-1}"
export DASHBOARD_TICKET_SECRET="${DASHBOARD_TICKET_SECRET:-test_dashboard_ticket_secret}"
export DASHBOARD_CONFIG_PATH="${DASHBOARD_CONFIG_PATH:-$ROOT/tests/integration/fixtures/dashboard_config_test.php}"

bash "$ROOT/tools/php74-exec.sh" tests/tools/seed-test-user.php >/dev/null

# 2) 启动已登录业务页和匿名登录页两个 adapter
for pid_file in "$PID_FILE" "$LOGIN_PID_FILE"; do
    if [ -f "$pid_file" ]; then
        old_pid="$(cat "$pid_file" 2>/dev/null || true)"
        [ -n "$old_pid" ] && kill "$old_pid" 2>/dev/null || true
        rm -f "$pid_file"
    fi
done

echo "启动 dev server → ${BASE}/app/"
bash "$ROOT/tools/php74-serve.sh" "${HOST}:${PORT}" >"$LOG_FILE" 2>&1 &
SERVER_PID=$!
echo "$SERVER_PID" >"$PID_FILE"

echo "启动匿名 login server → ${LOGIN_BASE}/app/login"
DEBUG_AUTO_LOGIN=0 bash "$ROOT/tools/php74-serve.sh" "${HOST}:${LOGIN_PORT}" >"$LOGIN_LOG_FILE" 2>&1 &
LOGIN_SERVER_PID=$!
echo "$LOGIN_SERVER_PID" >"$LOGIN_PID_FILE"

cleanup() {
    local rc=$?
    [ -n "${SERVER_PID:-}" ] && kill "$SERVER_PID" 2>/dev/null || true
    [ -n "${SERVER_PID:-}" ] && wait "$SERVER_PID" 2>/dev/null || true
    [ -n "${LOGIN_SERVER_PID:-}" ] && kill "$LOGIN_SERVER_PID" 2>/dev/null || true
    [ -n "${LOGIN_SERVER_PID:-}" ] && wait "$LOGIN_SERVER_PID" 2>/dev/null || true
    rm -f "$PID_FILE" "$LOGIN_PID_FILE"
    return $rc
}
trap cleanup EXIT

http_200() {
    [ "$(curl -s -o /dev/null -w '%{http_code}' --max-time 1 "$1")" = "200" ]
}
for attempt in {1..30}; do
    if http_200 "${BASE}/app/" && http_200 "${LOGIN_BASE}/app/login"; then break; fi
    sleep 1
done
if ! http_200 "${BASE}/app/"; then
    echo "错误：dev server 未响应，见 $LOG_FILE"
    cat "$LOG_FILE" || true
    exit 2
fi
if ! http_200 "${LOGIN_BASE}/app/login"; then
    echo "错误：匿名 login server 未响应，见 $LOGIN_LOG_FILE"
    cat "$LOGIN_LOG_FILE" || true
    exit 2
fi

# 3) 跑 axe 审计（脚本内部会 seed fixture）
export TEST_BASE_URL="$BASE"
export TEST_LOGIN_BASE_URL="$LOGIN_BASE"
set +e
node "$ROOT/tests/a11y/axe-audit.js"
status=$?
set -e

exit "$status"
