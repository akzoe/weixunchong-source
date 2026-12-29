#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
scripts=.cursor/skills/verify-weixunchong/scripts
source "$scripts/lib.sh"
errors=0
reject() {
    if grep -nE "$1" "${@:2}"; then errors=1; fi
}
if pid_alive 0; then
    printf '%s\n' '进程检查必须拒绝 PID 0。' >&2
    errors=1
fi
reject 'stop_pid .*test-db lock.*\|\| true|wait "\$SERVER_PID" "\$LOGIN_SERVER_PID"|/tmp/wxc-verify-' "$scripts/launch.sh" "$scripts/cleanup.sh"
reject '^[[:space:]]*#[^!]|PHP_MINOR_VERSION' tools/php74-exec.sh "$scripts/lib.sh"
reject 'sys_get_temp_dir\(\)|/tmp/wxc-verify-' tests/unit/TestHarnessContractTest.php
reject '/app/buy/success\?order_number=' tools/dev-preview-hub.php
reject 'waitSelector:.*\[data-material-card\].*,[[:space:]]*\.(order-list|order-detail|account)-page' tools/e2e-chrome/p02-p38-screenshots.js
if ! grep -Fq 'bash "$ROOT/tests/tools/reset-db.sh" "$ENV_FILE"' tools/prepare-integration-db.sh; then
    printf '%s\n' '准备脚本必须把已检查的配置交给重置脚本。' >&2
    errors=1
fi
for script in tools/php74-exec.sh "$scripts/launch.sh"; do
    if ! grep -Fq '/*) ;;' "$script" || ! grep -Fq '"$PWD/' "$script"; then
        printf '%s\n' "$script 必须在切换目录前固定相对配置路径。" >&2
        errors=1
    fi
done
exit "$errors"
