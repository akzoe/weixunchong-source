#!/usr/bin/env bash
# 本地预览模式 — 测试库 + 自动登录 + fixture，可直达各页面无需完成上一步。
#
# 用法：
#   ./tools/start-dev-preview.sh
#
# 可选：
#   WXC_DEV_PORT=8080          端口（默认 8080）
#   WXC_DEV_START_MYSQL=1      测试库不可达时启动 Docker MySQL
#   WXC_SKIP_INTEGRATION_DB_PREP=1  跳过迁移（库已就绪时）
#
# 停止：./tools/stop-dev-server.sh
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
if [ "${WXC_TEST_DB_LOCK_HELD:-0}" != "1" ]; then
    exec php "$ROOT/tools/with-test-db-lock.php" bash "$0" "$@"
fi
cd "$ROOT"

PORT="${WXC_DEV_PORT:-8080}"
HOST="${WXC_DEV_HOST:-127.0.0.1}"
export APP_CONFIG_PATH="${APP_CONFIG_PATH:-$ROOT/.env.php.test}"
if [ "$HOST" != "127.0.0.1" ]; then
    echo "错误：WXC_DEV_HOST must be 127.0.0.1"
    exit 2
fi
BASE="http://${HOST}:${PORT}"
REPO_KEY="$(printf '%s' "$ROOT" | shasum | cut -c1-12)"
RUNTIME_PREFIX="/tmp/wxc-dev-preview-${REPO_KEY}-${PORT}"
PID_FILE="${RUNTIME_PREFIX}.pid"
LOG_FILE="${RUNTIME_PREFIX}.log"
MANIFEST="${RUNTIME_PREFIX}.manifest.json"

if [ "${WXC_DEV_START_MYSQL:-0}" = "1" ]; then
    bash "$ROOT/tools/prepare-integration-db.sh"
else
    WXC_REQUIRE_READY_TEST_DB=1 bash "$ROOT/tools/prepare-integration-db.sh"
fi

export ENV="testing"
export DEBUG_MODE="1"
export DEBUG_AUTO_LOGIN="1"
export WXC_DEV_PREVIEW="1"
export DASHBOARD_TICKET_SECRET="${DASHBOARD_TICKET_SECRET:-test_dashboard_ticket_secret}"
export CUSTOMER_WECHAT_ID="${CUSTOMER_WECHAT_ID:-WXC_SUPPORT_TEST}"
export CUSTOMER_SUPPORT_EMAIL="${CUSTOMER_SUPPORT_EMAIL:-support@example.invalid}"
export DASHBOARD_CONFIG_PATH="${DASHBOARD_CONFIG_PATH:-$ROOT/tests/integration/fixtures/dashboard_config_ix_test.php}"
export SNAPSHOT_TEST_USERNAME="${SNAPSHOT_TEST_USERNAME:-explicit_test_admin}"
if [ -z "${SNAPSHOT_TEST_PASSWORD_HASH:-}" ]; then
    SNAPSHOT_TEST_PASSWORD_HASH="$(php -r 'echo password_hash("explicit_test_password", PASSWORD_DEFAULT);')"
    export SNAPSHOT_TEST_PASSWORD_HASH
fi
if [ -z "${DASHBOARD_ADMIN_SECONDARY_PASSWORD_HASH:-}" ]; then
    DASHBOARD_ADMIN_SECONDARY_PASSWORD_HASH="$(php -r 'echo password_hash("test_sec_pass", PASSWORD_DEFAULT);')"
    export DASHBOARD_ADMIN_SECONDARY_PASSWORD_HASH
fi

php "$ROOT/tests/tools/seed-test-user.php" >/dev/null
php "$ROOT/tests/tools/seed-interaction-fixtures.php" | tee "$MANIFEST" >/dev/null

if [ -f "$PID_FILE" ]; then
    old_pid="$(cat "$PID_FILE" 2>/dev/null || true)"
    if [ -n "$old_pid" ] && kill -0 "$old_pid" 2>/dev/null; then
        command="$(ps -p "$old_pid" -o command= 2>/dev/null || true)"
        if [[ "$command" != *"php -S "* || "$command" != *"-t $ROOT"* || "$command" != *"php-dev-router.php"* ]]; then
            echo "错误：PID 文件未指向本仓库 dev server，已保留：$PID_FILE"
            exit 2
        fi
        echo "停止已有 server (pid $old_pid)…"
        kill "$old_pid" 2>/dev/null || true
        sleep 1
    fi
    rm -f "$PID_FILE"
fi

echo "启动预览 dev server → ${BASE}/app/"
(
    export APP_CONFIG_PATH ENV DEBUG_MODE DEBUG_AUTO_LOGIN WXC_DEV_PREVIEW
    export WXC_DEV_PREVIEW_MANIFEST="$MANIFEST"
    export DASHBOARD_TICKET_SECRET DASHBOARD_CONFIG_PATH
    export SNAPSHOT_TEST_USERNAME SNAPSHOT_TEST_PASSWORD_HASH
    export DASHBOARD_ADMIN_SECONDARY_PASSWORD_HASH
    export CUSTOMER_WECHAT_ID CUSTOMER_SUPPORT_EMAIL
    exec php -S "${HOST}:${PORT}" -t "$ROOT" "$ROOT/tools/php-dev-router.php"
) >"$LOG_FILE" 2>&1 &
SERVER_PID="$!"
echo "$SERVER_PID" >"$PID_FILE"

stop_preview_server() {
    if kill -0 "$SERVER_PID" 2>/dev/null; then
        kill "$SERVER_PID" 2>/dev/null || true
        wait "$SERVER_PID" 2>/dev/null || true
    fi
    rm -f "$PID_FILE"
}

sleep 2

if ! curl -sf -o /dev/null "${BASE}/app/"; then
    echo "错误：dev server 未响应，见 $LOG_FILE"
    cat "$LOG_FILE" || true
    stop_preview_server
    exit 2
fi

HUB="${BASE}/app/__dev_preview__"
if ! curl -sf -o /dev/null "$HUB"; then
    echo "错误：预览导航页未响应，见 $LOG_FILE"
    cat "$LOG_FILE" || true
    stop_preview_server
    exit 2
fi

echo ""
echo "✅ 本地预览模式已启动（临时访问权限已开启）"
echo "   导航页：${HUB}"
echo "   前台：${BASE}/app/"
echo "   后台：${BASE}/app/admin （账号 explicit_test_admin / explicit_test_password）"
echo "   fixture manifest：${MANIFEST}"
echo "   进程：$PID_FILE"
echo ""
echo "说明：DEBUG_AUTO_LOGIN 已启用，CheckoutGuard 等会话可由导航页直达链接签发。"
echo "停止：./tools/stop-dev-server.sh"

if command -v open >/dev/null 2>&1; then
    open -a Cursor "cursor://vscode.simple-browser/show?url=$(python3 -c "import urllib.parse; print(urllib.parse.quote('${HUB}', safe=''))")" 2>/dev/null \
        || open "$HUB" 2>/dev/null \
        || true
fi
