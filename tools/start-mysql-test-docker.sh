#!/usr/bin/env bash
#
# 启动本地测试 MySQL（Docker），与 tests/.env.php.test.example / reset-db.sh 约定一致。
#
# 用法：
#   bash tools/start-mysql-test-docker.sh
#
# 环境变量（可选）：
#   WXC_TEST_MYSQL_CONTAINER  容器名，默认 wxc-mysql-test
#   WXC_TEST_MYSQL_PORT       宿主机端口，默认 13306（与常见 .env.php.test 一致）
#   WXC_TEST_MYSQL_ROOT_PASS  root 密码，默认 test_password_123
#   WXC_TEST_MYSQL_USER       应用用户，默认 wxc_test
#   WXC_TEST_MYSQL_PASS       应用用户密码，默认 test_password_123
#   WXC_TEST_MYSQL_IMAGE      镜像，默认 mysql:5.7.44（生产基准：5.7.44-log）
#   WXC_TEST_MYSQL_MEMORY     容器内存上限，默认 512m（防 amd64 镜像在 Rosetta 下吃光宿主机）
#   WXC_TEST_MYSQL_CPUS       容器 CPU 上限，默认 1
#

set -euo pipefail

CONTAINER="${WXC_TEST_MYSQL_CONTAINER:-wxc-mysql-test}"
HOST_PORT="${WXC_TEST_MYSQL_PORT:-13306}"
ROOT_PASS="${WXC_TEST_MYSQL_ROOT_PASS:-test_password_123}"
APP_USER="${WXC_TEST_MYSQL_USER:-wxc_test}"
APP_PASS="${WXC_TEST_MYSQL_PASS:-test_password_123}"
IMAGE="${WXC_TEST_MYSQL_IMAGE:-mysql:5.7.44}"
MEMORY="${WXC_TEST_MYSQL_MEMORY:-512m}"
CPUS="${WXC_TEST_MYSQL_CPUS:-1}"
DB_NAME="weixunchong_test"

# 与项目一致：utf8mb4。资源帽只改会空闲吃内存的两项；max_connections 走 5.7 默认 151。
MYSQLD_ARGS=(
    --character-set-server=utf8mb4
    --collation-server=utf8mb4_unicode_ci
    --performance-schema=OFF
    --innodb-buffer-pool-size=64M
)

if ! command -v docker >/dev/null 2>&1; then
    echo "错误：未安装 docker CLI"
    exit 1
fi

docker_daemon_ready() {
    local timeout="${1:-8}"
    docker info >/dev/null 2>&1 &
    local pid=$!
    local waited=0
    while kill -0 "$pid" 2>/dev/null; do
        if [ "$waited" -ge "$timeout" ]; then
            kill "$pid" 2>/dev/null || true
            wait "$pid" 2>/dev/null || true
            return 1
        fi
        sleep 1
        waited=$((waited + 1))
    done
    wait "$pid"
}

if ! docker_daemon_ready 8; then
    echo "错误：Docker 守护进程未运行或未在 8s 内就绪。请先启动 Docker Desktop，再重试。"
    exit 2
fi

container_needs_recreate() {
    local cmd memory
    cmd="$(docker inspect -f '{{join .Config.Cmd " "}}' "${CONTAINER}")"
    memory="$(docker inspect -f '{{.HostConfig.Memory}}' "${CONTAINER}")"
    [ "$cmd" != "${MYSQLD_ARGS[*]}" ] && return 0
    [ "${memory:-0}" -eq 0 ] && return 0
    return 1
}

if docker ps -a --format '{{.Names}}' | grep -qx "${CONTAINER}"; then
    if container_needs_recreate; then
        echo "容器配置过期（缺测试库资源帽），正在重建 ${CONTAINER}…"
        docker rm -f "${CONTAINER}" >/dev/null
    elif ! docker ps --format '{{.Names}}' | grep -qx "${CONTAINER}"; then
        echo "容器已存在：${CONTAINER}"
        echo "正在启动…"
        docker start "${CONTAINER}" >/dev/null
    else
        echo "容器已存在：${CONTAINER}"
    fi
fi

if ! docker ps -a --format '{{.Names}}' | grep -qx "${CONTAINER}"; then
    echo "创建并启动 ${IMAGE} → ${CONTAINER} (127.0.0.1:${HOST_PORT})"
    docker run -d \
        --name "${CONTAINER}" \
        --memory="${MEMORY}" \
        --memory-swap="${MEMORY}" \
        --cpus="${CPUS}" \
        -p "127.0.0.1:${HOST_PORT}:3306" \
        -e "MYSQL_ROOT_PASSWORD=${ROOT_PASS}" \
        -e "MYSQL_DATABASE=${DB_NAME}" \
        -e "MYSQL_USER=${APP_USER}" \
        -e "MYSQL_PASSWORD=${APP_PASS}" \
        "${IMAGE}" \
        "${MYSQLD_ARGS[@]}"
fi

mysql_root_ready() {
    # mysqladmin ping 在入口临时实例上也会成功，必须用带密码的 SELECT 判断 init 完成。
    docker exec "${CONTAINER}" env MYSQL_PWD="${ROOT_PASS}" mysql -uroot -Nse "SELECT 1" >/dev/null 2>&1
}

echo "等待 MySQL 就绪…"
for _ in $(seq 1 90); do
    if mysql_root_ready; then
        break
    fi
    sleep 1
done

if ! mysql_root_ready; then
    echo "错误：MySQL 在容器内未就绪，请执行：docker logs ${CONTAINER}"
    exit 3
fi

docker exec "${CONTAINER}" env MYSQL_PWD="${ROOT_PASS}" mysql -uroot -e \
    "CREATE DATABASE IF NOT EXISTS \`${DB_NAME}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"

if ! docker exec "${CONTAINER}" env MYSQL_PWD="${ROOT_PASS}" mysql -uroot -Nse \
    "SELECT VERSION()" 2>/dev/null | grep -Eq '^5\.7\.44(?:-|$)'; then
    echo "错误：测试容器版本必须是 MySQL 5.7.44，与生产基准不一致。"
    echo "请删除旧容器后重试：docker rm -f ${CONTAINER}"
    exit 4
fi

echo "✔ MySQL 已就绪（5.7.44 基准）"
echo "  容器: ${CONTAINER}"
echo "  限额: memory=${MEMORY} cpus=${CPUS}  performance_schema=OFF innodb_buffer_pool=64M"
echo "  连接: 127.0.0.1:${HOST_PORT}  user=${APP_USER}  database=${DB_NAME}"
echo ""
echo "下一步："
echo "  cp tests/.env.php.test.example .env.php.test   # 若尚未配置"
echo "  bash tests/tools/reset-db.sh                   # 应用全部迁移"
