#!/usr/bin/env bash
#
# 重置本地测试数据库（weixunchong_test）到迁移后的干净基线
#
# 用法：
#   bash tests/tools/reset-db.sh
#
# 依赖：
#   1. 已创建 tests/.env.php.test（从 tests/.env.php.test.example 复制）
#   2. DB_NAME 必须以 _test 结尾（防串库）
#   3. 本地 MySQL / MariaDB 已运行
#
# 注意：
#   - 本脚本会 DROP + CREATE 整个数据库，请确认 DB_NAME 是测试库
#

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROJECT_ROOT="$(cd "${SCRIPT_DIR}/../.." && pwd)"
if [ "${WXC_TEST_DB_LOCK_HELD:-0}" != "1" ]; then
    exec php "$PROJECT_ROOT/tools/with-test-db-lock.php" bash "$0" "$@"
fi
ENV_FILE="${1:-${PROJECT_ROOT}/.env.php.test}"

if [[ ! -f "${ENV_FILE}" ]]; then
    echo "错误：未找到 ${ENV_FILE}"
    echo "请先执行：cp tests/.env.php.test.example .env.php.test"
    exit 1
fi

# 从 .env.php.test 提取 DB 配置
_php_get() {
    php -r '$cfg = include $argv[1]; echo $cfg[$argv[2]] ?? "";' -- "$ENV_FILE" "$1"
}

DB_HOST="$(_php_get DB_HOST)"
DB_PORT="$(_php_get DB_PORT)"
DB_USER="$(_php_get DB_USERNAME)"
DB_PASS="$(_php_get DB_PASSWORD)"
DB_NAME="$(_php_get DB_NAME)"
DB_PORT="${DB_PORT:-3306}"

if [[ ! "${DB_NAME}" =~ _test$ ]]; then
    echo "错误：DB_NAME='${DB_NAME}' 必须以 '_test' 结尾（防串库）"
    exit 2
fi

# 选择 MySQL 客户端：优先本地 mysql，降级到 docker exec（容器名可通过 WXC_TEST_MYSQL_CONTAINER 覆盖）
if command -v mysql >/dev/null 2>&1; then
    run_mysql() {
        MYSQL_PWD="${DB_PASS}" mysql --protocol=TCP -h"${DB_HOST}" -P"${DB_PORT}" -u"${DB_USER}" "$@"
    }
    echo "使用本地 mysql 客户端"
elif docker ps --format '{{.Names}}' 2>/dev/null | grep -q "^${WXC_TEST_MYSQL_CONTAINER:-wxc-mysql-test}$"; then
    CONTAINER="${WXC_TEST_MYSQL_CONTAINER:-wxc-mysql-test}"
    if [[ "$DB_HOST" != 127.0.0.1 && "$DB_HOST" != localhost ]] || [[ "$(docker port "$CONTAINER" 3306/tcp)" != "127.0.0.1:$DB_PORT" ]]; then
        echo "错误：所选测试库与本机测试容器地址不一致" >&2
        exit 3
    fi
    run_mysql() {
        docker exec -i "${CONTAINER}" env MYSQL_PWD="${DB_PASS}" mysql -u"${DB_USER}" "$@"
    }
    echo "降级使用 docker exec ${CONTAINER}"
else
    echo "错误：找不到 mysql 客户端，也没有运行中的容器 '${WXC_TEST_MYSQL_CONTAINER:-wxc-mysql-test}'"
    echo "请安装 mysql-client，或运行 WXC_DEV_START_MYSQL=1 bash tools/run-dev-e2e.sh 启动测试 MySQL 容器"
    exit 3
fi

echo "重置测试库：${DB_NAME} @ ${DB_HOST}:${DB_PORT}"

DB_IDENTIFIER="${DB_NAME//\`/\`\`}"
run_mysql <<SQL
DROP DATABASE IF EXISTS \`${DB_IDENTIFIER}\`;
CREATE DATABASE \`${DB_IDENTIFIER}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
SQL

echo "应用迁移：database/run_migration.php"
APP_CONFIG_PATH="${ENV_FILE}" php "${PROJECT_ROOT}/database/run_migration.php"

echo "✔ 测试库已重置：${DB_NAME}"
