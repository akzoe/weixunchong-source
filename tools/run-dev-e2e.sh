#!/usr/bin/env bash
# Local E2E stack: optional test MySQL, PHP built-in server, run-all.js
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
if [ "${WXC_TEST_DB_LOCK_HELD:-0}" != "1" ]; then
    exec php "$ROOT/tools/with-test-db-lock.php" bash "$0" "$@"
fi
cd "$ROOT"

PORT="${WXC_DEV_PORT:-8765}"
HOST="${WXC_DEV_HOST:-127.0.0.1}"
BASE="http://${HOST}:${PORT}"
if ! php -r '$socket = @stream_socket_server($argv[1], $errno, $error); if ($socket === false) exit(1); fclose($socket);' "tcp://${HOST}:${PORT}"; then
    echo "run-dev-e2e: port is already in use: ${HOST}:${PORT}" >&2
    exit 2
fi
START_MYSQL="${WXC_DEV_START_MYSQL:-0}"

if [ "$START_MYSQL" = "1" ] && command -v docker >/dev/null 2>&1; then
    bash "$ROOT/tools/start-mysql-test-docker.sh"
fi

if [ ! -f "$ROOT/.env.php.test" ]; then
    echo "提示：复制 tests/.env.php.test.example → .env.php.test（集成/E2E 需要 DB 时）"
fi

export APP_CONFIG_PATH="${APP_CONFIG_PATH:-$ROOT/.env.php.test}"
export ENV="${ENV:-testing}"
export DEBUG_AUTO_LOGIN="${DEBUG_AUTO_LOGIN:-1}"
export DASHBOARD_TICKET_SECRET="${DASHBOARD_TICKET_SECRET:-test_dashboard_ticket_secret}"
export DASHBOARD_CONFIG_PATH="${DASHBOARD_CONFIG_PATH:-$ROOT/tests/integration/fixtures/dashboard_config_test.php}"

# Admin 密码登录 E2E（tests/e2e/dashboard-security.js）所需运行时凭证：默认匹配
# admin-auth-helper 的 explicit_test_admin / explicit_test_password / test_sec_pass。
# EnvConfig 的 env 覆盖优先于文件，故 admin/config/config.php 与 DashboardConfig 均生效。
# 仅本地测试注入（env 可覆盖），不写任何文件/库，进程退出即消失。否则 .env.php.test
# 缺 DASHBOARD_ADMIN_* 时该 priority-1 admin E2E 本地恒 401 假失败。
export SNAPSHOT_TEST_USERNAME="${SNAPSHOT_TEST_USERNAME:-explicit_test_admin}"
if [ -z "${SNAPSHOT_TEST_PASSWORD_HASH:-}" ]; then
    SNAPSHOT_TEST_PASSWORD_HASH="$(php -r 'echo password_hash("explicit_test_password", PASSWORD_DEFAULT);')"
    export SNAPSHOT_TEST_PASSWORD_HASH
fi
if [ -z "${DASHBOARD_ADMIN_SECONDARY_PASSWORD_HASH:-}" ]; then
    DASHBOARD_ADMIN_SECONDARY_PASSWORD_HASH="$(php -r 'echo password_hash("test_sec_pass", PASSWORD_DEFAULT);')"
    export DASHBOARD_ADMIN_SECONDARY_PASSWORD_HASH
fi

bash "$ROOT/tools/php74-exec.sh" tests/tools/seed-test-user.php

echo "启动 PHP dev server → ${BASE}/app/"
APP_CONFIG_PATH="$APP_CONFIG_PATH" bash "$ROOT/tools/php74-serve.sh" "${HOST}:${PORT}" >/tmp/wxc-php-dev.log 2>&1 &
server_pid=$!

cleanup() {
    kill "$server_pid" 2>/dev/null || true
    wait "$server_pid" 2>/dev/null || true
}
trap cleanup EXIT

http_200() {
    [ "$(curl -s -o /dev/null -w '%{http_code}' --max-time 1 "$1")" = "200" ]
}
for attempt in {1..30}; do
    if http_200 "${BASE}/app/"; then break; fi
    sleep 1
done

if ! http_200 "${BASE}/app/"; then
    echo "错误：dev server 未响应，见 /tmp/wxc-php-dev.log"
    exit 2
fi

export TEST_BASE_URL="$BASE"
WXC_E2E_PHP_CONTAINER="$(docker ps --filter "label=wxc.verify.root=$ROOT" --filter "label=wxc.verify.port=$PORT" --format '{{.ID}}')"
WXC_E2E_HTTP_PID="$server_pid"
export WXC_E2E_PHP_CONTAINER WXC_E2E_HTTP_PID
set +e
node "$ROOT/tests/e2e/run-all.js"
status=$?
set -e

exit "$status"
