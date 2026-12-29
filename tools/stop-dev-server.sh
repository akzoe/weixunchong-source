#!/usr/bin/env bash
# 停止本地预览服务
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
PORT="${WXC_DEV_PORT:-8080}"
REPO_KEY="$(printf '%s' "$ROOT" | shasum | cut -c1-12)"
PID_FILES=(
    "/tmp/wxc-dev-preview-${REPO_KEY}-${PORT}.pid"
    "/tmp/wxc-php-dev-${PORT}.pid"
)

stopped=0
failed=0
for PID_FILE in "${PID_FILES[@]}"; do
    [ -f "$PID_FILE" ] || continue

    old_pid="$(cat "$PID_FILE" 2>/dev/null || true)"
    if ! [[ "$old_pid" =~ ^[0-9]+$ ]] || ! kill -0 "$old_pid" 2>/dev/null; then
        rm -f "$PID_FILE"
        continue
    fi

    command="$(ps -p "$old_pid" -o command= 2>/dev/null || true)"
    if [[ "$command" != *"php -S "* || "$command" != *"-t $ROOT"* || "$command" != *"php-dev-router.php"* ]]; then
        echo "错误：PID 文件未指向本仓库 dev server，已保留：$PID_FILE"
        failed=1
        continue
    fi

    echo "停止 server (pid $old_pid)…"
    kill "$old_pid" 2>/dev/null || true
    for _ in {1..10}; do
        kill -0 "$old_pid" 2>/dev/null || break
        sleep 0.1
    done

    if kill -0 "$old_pid" 2>/dev/null; then
        echo "错误：server 未停止，已保留：$PID_FILE"
        failed=1
        continue
    fi

    rm -f "$PID_FILE"
    stopped=1
done

if [ "$failed" -ne 0 ]; then
    exit 2
fi
if [ "$stopped" -eq 1 ]; then
    echo "已停止"
else
    echo "没有找到运行中的 server"
fi
