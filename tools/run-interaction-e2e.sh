#!/usr/bin/env bash
# 全前台交互点测一键 runner：测试库 + dev server(:8771, 测试库 + DEBUG_AUTO_LOGIN) + Playwright 交互点测。
#
#   bash tools/run-interaction-e2e.sh
#
# 可选环境变量：
#   WXC_IX_PORT       dev server 端口（默认 8771）
#   WXC_IX_LOGIN_PORT 登录页专用 server 端口（默认 8772；DEBUG_AUTO_LOGIN=0，/app/login 可真实渲染协议门）
#   WXC_SKIP_INTEGRATION_DB_PREP=1  跳过测试库重置（库已就绪时）
#
# 仅打本地测试库；seeder 拒绝非 *_test 库；interaction-points.js 拒绝指向生产。
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
if [ "${WXC_TEST_DB_LOCK_HELD:-0}" != "1" ]; then
    exec php "$ROOT/tools/with-test-db-lock.php" bash "$0" "$@"
fi
cd "$ROOT"

PORT="${WXC_IX_PORT:-8771}"
HOST="127.0.0.1"
BASE="http://${HOST}:${PORT}"
PID_FILE="${TMPDIR:-/tmp}/wxc-ix-dev-${PORT}.pid"
LOG_FILE="${TMPDIR:-/tmp}/wxc-ix-dev-${PORT}.log"
LOGIN_PORT="${WXC_IX_LOGIN_PORT:-8772}"
LOGIN_BASE="http://${HOST}:${LOGIN_PORT}"
LOGIN_PID_FILE="${TMPDIR:-/tmp}/wxc-ix-login-${LOGIN_PORT}.pid"
LOGIN_LOG_FILE="${TMPDIR:-/tmp}/wxc-ix-login-${LOGIN_PORT}.log"

for port in "$PORT" "$LOGIN_PORT"; do
    if ! php -r '$socket = @stream_socket_server($argv[1], $errno, $error); if ($socket === false) exit(1); fclose($socket);' "tcp://${HOST}:${port}"; then
        echo "run-interaction-e2e: port is already in use: ${HOST}:${port}" >&2
        exit 2
    fi
done

# 1) 测试库就绪 + 迁移到干净基线
bash "$ROOT/tools/prepare-integration-db.sh"

# php74-serve gives this run private session/rate storage; preserve persistent buckets.

export APP_CONFIG_PATH="${APP_CONFIG_PATH:-$ROOT/.env.php.test}"
export ENV="${ENV:-testing}"
export DEBUG_AUTO_LOGIN="${DEBUG_AUTO_LOGIN:-1}"
export DASHBOARD_TICKET_SECRET="${DASHBOARD_TICKET_SECRET:-test_dashboard_ticket_secret}"
export CUSTOMER_WECHAT_ID="${CUSTOMER_WECHAT_ID:-WXC_SUPPORT_TEST}"
export CUSTOMER_SUPPORT_EMAIL="${CUSTOMER_SUPPORT_EMAIL:-support@example.invalid}"
# ix 专用 fixture：不覆盖 base_path（保持 /app/admin），admin 页内 tab/导航链接在 dev router 下可真实点击。
export DASHBOARD_CONFIG_PATH="${DASHBOARD_CONFIG_PATH:-$ROOT/tests/integration/fixtures/dashboard_config_ix_test.php}"
# admin 交互点测登录凭证（对齐 tools/run-dev-e2e.sh 与 tests/e2e/admin-auth-helper.js 默认值）
export SNAPSHOT_TEST_USERNAME="${SNAPSHOT_TEST_USERNAME:-explicit_test_admin}"
if [ -z "${SNAPSHOT_TEST_PASSWORD_HASH:-}" ]; then
    SNAPSHOT_TEST_PASSWORD_HASH="$(php -r 'echo password_hash("explicit_test_password", PASSWORD_DEFAULT);')"
    export SNAPSHOT_TEST_PASSWORD_HASH
fi

# 2) fixture
bash "$ROOT/tools/php74-exec.sh" tests/tools/seed-test-user.php >/dev/null

# 3) 启动 dev server
if [ -f "$PID_FILE" ]; then
    old_pid="$(cat "$PID_FILE" 2>/dev/null || true)"
    [ -n "$old_pid" ] && kill "$old_pid" 2>/dev/null || true
    rm -f "$PID_FILE"
fi
echo "启动 dev server → ${BASE}/app/"
bash "$ROOT/tools/php74-serve.sh" "${HOST}:${PORT}" >"$LOG_FILE" 2>&1 &
SERVER_PID=$!
echo "$SERVER_PID" >"$PID_FILE"

# 3b) 登录页专用 server：DEBUG_AUTO_LOGIN=0（env 覆盖 .env.php.test），
#     /app/login 才能真实渲染协议门（主 server 自动登录下恒 302 回 /app/）。
if [ -f "$LOGIN_PID_FILE" ]; then
    old_pid="$(cat "$LOGIN_PID_FILE" 2>/dev/null || true)"
    [ -n "$old_pid" ] && kill "$old_pid" 2>/dev/null || true
    rm -f "$LOGIN_PID_FILE"
fi
echo "启动 login server（无自动登录）→ ${LOGIN_BASE}/app/login"
DEBUG_AUTO_LOGIN=0 bash "$ROOT/tools/php74-serve.sh" "${HOST}:${LOGIN_PORT}" >"$LOGIN_LOG_FILE" 2>&1 &
LOGIN_SERVER_PID=$!
echo "$LOGIN_SERVER_PID" >"$LOGIN_PID_FILE"

cleanup() {
    # 捕获触发 trap 时的真实退出码并在末尾透传：否则末条件命令会经 bash EXIT-trap
    # 把 exit 0 泄漏成非零，导致全过却假失败。
    local rc=$?
    [ -n "${SERVER_PID:-}" ] && kill "$SERVER_PID" 2>/dev/null || true
    [ -n "${SERVER_PID:-}" ] && wait "$SERVER_PID" 2>/dev/null || true
    rm -f "$PID_FILE"
    [ -n "${LOGIN_SERVER_PID:-}" ] && kill "$LOGIN_SERVER_PID" 2>/dev/null || true
    [ -n "${LOGIN_SERVER_PID:-}" ] && wait "$LOGIN_SERVER_PID" 2>/dev/null || true
    rm -f "$LOGIN_PID_FILE"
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
    echo "错误：login server 未响应，见 $LOGIN_LOG_FILE"
    cat "$LOGIN_LOG_FILE" || true
    exit 2
fi

# 4) 跑交互点测（脚本内部会 seed fixture）
export TEST_BASE_URL="$BASE"
export LOGIN_BASE_URL="$LOGIN_BASE"
set +e
node "$ROOT/tools/e2e-chrome/interaction-points.js"
interaction_status=$?
refund_race_status=0
if [ -z "${IX_ONLY:-}" ] || [[ "refund-review-race" =~ ${IX_ONLY} ]]; then
    node "$ROOT/tools/e2e-chrome/refund-review-race.js"
    refund_race_status=$?
fi
set -e

status=$interaction_status
if [ "$refund_race_status" -ne 0 ]; then
    status=$refund_race_status
fi
exit "$status"
