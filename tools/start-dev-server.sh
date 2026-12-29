#!/usr/bin/env bash
# 本地预览服务 — 长期驻留端口
# 使用方式：./tools/start-dev-server.sh
# 停止：./tools/stop-dev-server.sh
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT"

PORT="${WXC_DEV_PORT:-8080}"
HOST="${WXC_DEV_HOST:-127.0.0.1}"
if [ "$HOST" != "127.0.0.1" ]; then
    echo "错误：WXC_DEV_HOST must be 127.0.0.1"
    exit 2
fi
PID_FILE="/tmp/wxc-php-dev-${PORT}.pid"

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

echo "启动 PHP dev server → http://${HOST}:${PORT}/app/"
php -S "${HOST}:${PORT}" -t "$ROOT" "$ROOT/tools/php-dev-router.php" >/tmp/wxc-php-dev.log 2>&1 &
echo "$!" >"$PID_FILE"

sleep 2

if ! curl -sf -o /dev/null "http://${HOST}:${PORT}/app/"; then
    echo "错误：dev server 未响应，见 /tmp/wxc-php-dev.log"
    cat /tmp/wxc-php-dev.log
    rm -f "$PID_FILE"
    exit 2
fi

echo ""
echo "✅ 本地预览已启动"
echo "   前台：http://${HOST}:${PORT}/app/"
echo "   后台：http://${HOST}:${PORT}/app/admin"
echo "   进程：见 $PID_FILE"
echo ""
echo "停止：./tools/stop-dev-server.sh"