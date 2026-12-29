#!/usr/bin/env bash
#
# 为 composer ci / deploy gate / 集成测试准备 Docker 或本地测试 MySQL。
#
# 用法：
#   bash tools/prepare-integration-db.sh
#
# 跳过（调用方已自行 reset 测试库时）：
#   WXC_SKIP_INTEGRATION_DB_PREP=1
#

set -euo pipefail

if [ "${WXC_SKIP_INTEGRATION_DB_PREP:-0}" = "1" ]; then
    echo "WXC_SKIP_INTEGRATION_DB_PREP=1: skipped integration DB prep."
    exit 0
fi

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
if [ "${WXC_TEST_DB_LOCK_HELD:-0}" != "1" ]; then
    exec php "$ROOT/tools/with-test-db-lock.php" bash "$0" "$@"
fi
cd "$ROOT"

# Default to the repo test env. A shell APP_CONFIG_PATH for production
# (common in deploy/agent sessions) must not hijack integration MySQL.
ENV_FILE="$ROOT/.env.php.test"
if [ -n "${APP_CONFIG_PATH:-}" ] && [ -f "$APP_CONFIG_PATH" ]; then
    _test_db_name="$(php -r '$c=@include $argv[1]; echo is_array($c)?(string)($c["DB_NAME"]??""):"";' -- "$APP_CONFIG_PATH" 2>/dev/null || true)"
    case "$_test_db_name" in
        *_test) ENV_FILE="$APP_CONFIG_PATH" ;;
    esac
    unset _test_db_name
fi
EXAMPLE="$ROOT/tests/.env.php.test.example"

if [ ! -f "$ENV_FILE" ]; then
    if [ ! -f "$EXAMPLE" ]; then
        echo "错误：未找到 ${EXAMPLE}"
        exit 1
    fi
    cp "$EXAMPLE" "$ENV_FILE"
    echo "已创建 .env.php.test（默认对齐 Docker：127.0.0.1:13306 / wxc_test）"
fi

export APP_CONFIG_PATH="$ENV_FILE"

db_probe() {
    php -r '
$cfg = include getenv("APP_CONFIG_PATH");
$host = $cfg["DB_HOST"] ?? "127.0.0.1";
$user = $cfg["DB_USERNAME"] ?? ($cfg["DB_USER"] ?? "root");
$pass = $cfg["DB_PASSWORD"] ?? ($cfg["DB_PASS"] ?? "");
$db   = (string) ($cfg["DB_NAME"] ?? "");
$port = (int) ($cfg["DB_PORT"] ?? 3306);
$timeout = max(1, min(5, (int) ($cfg["DB_CONNECT_TIMEOUT"] ?? 2)));
if ($db === "" || !preg_match("/_test$/", $db)) {
    exit(1);
}
mysqli_report(MYSQLI_REPORT_OFF);
$m = mysqli_init();
if (!$m) {
    exit(1);
}
$m->options(MYSQLI_OPT_CONNECT_TIMEOUT, $timeout);
$m->real_connect($host, $user, $pass, $db, $port);
exit($m->connect_error ? 1 : 0);
' 2>/dev/null
}

db_endpoint() {
    php -r '
$cfg = include getenv("APP_CONFIG_PATH");
echo ($cfg["DB_HOST"] ?? "127.0.0.1") . ":" . ($cfg["DB_PORT"] ?? 3306) . "/" . ($cfg["DB_NAME"] ?? "");
'
}

db_port() {
    php -r '
$cfg = include getenv("APP_CONFIG_PATH");
echo (int) ($cfg["DB_PORT"] ?? 3306);
'
}

# 13306 是 Docker 测试库。即使已经能连也要跑 start 脚本，过期容器才会被重建。
if [ "$(db_port)" = "13306" ] && [ "${WXC_REQUIRE_READY_TEST_DB:-0}" != "1" ]; then
    bash "$ROOT/tools/start-mysql-test-docker.sh"
fi

if db_probe; then
    echo "✔ 测试库可连接：$(db_endpoint)"
else
    if [ "${WXC_REQUIRE_READY_TEST_DB:-0}" = "1" ]; then
        echo "错误：测试库不可连接（$(db_endpoint)）。设置 WXC_DEV_START_MYSQL=1 后可启动 Docker MySQL。"
        exit 2
    fi
    echo "测试库不可连接（$(db_endpoint)），尝试启动 Docker MySQL…"
    bash "$ROOT/tools/start-mysql-test-docker.sh"
    if ! db_probe; then
        echo "错误：Docker MySQL 已启动但仍无法连接 $(db_endpoint)"
        echo "请检查 .env.php.test 是否与 tools/start-mysql-test-docker.sh 默认端口/账号一致。"
        exit 2
    fi
fi

bash "$ROOT/tests/tools/reset-db.sh" "$ENV_FILE"
echo "✔ Integration DB ready"
