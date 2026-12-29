#!/usr/bin/env bash
#
# tools/check-raw-echo.sh
#
# Purpose:
#   守护 views/ 下 PHP 模板中的裸 `<?=` 用法：新文件禁止引入，已有文件通过 baseline 豁免。
#   这是"新代码禁止裸 <?=、存量技术债不追溯"的机械拦截。
#
# Usage:
#   ./tools/check-raw-echo.sh            检查模式：新文件含 <?= 则非零退出
#   ./tools/check-raw-echo.sh --update   刷新 baseline（新增豁免文件时使用）
#
# CI hook:
#   在 CI 的 lint/check 阶段调用；失败应 block merge。
#
# Rationale:
#   裸 <?= 输出未转义用户数据会导致 XSS。理想做法是全量替换为
#   <?= htmlspecialchars($v, ENT_QUOTES, 'UTF-8') ?>，但存量规模大，
#   先设门槛防止继续扩散。
#
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
BASELINE="$ROOT/tools/check-raw-echo.baseline.txt"

cd "$ROOT"

# 列出 views/ 下所有包含裸 <?= 的 .php 文件（排除 AGENTS.md 等文档）
# 用相对路径，便于跨机器稳定
current_files() {
    grep -rl --include='*.php' '<?=' views/ 2>/dev/null | LC_ALL=C sort
}

mode="${1:-check}"

if [ "$mode" = "--update" ]; then
    current_files > "$BASELINE"
    count=$(wc -l < "$BASELINE" | tr -d ' ')
    echo "✓ Baseline refreshed: $count files tracked"
    exit 0
fi

if [ ! -f "$BASELINE" ]; then
    echo "❌ Missing baseline: $BASELINE"
    echo "   Run: ./tools/check-raw-echo.sh --update"
    exit 2
fi

current_tmp=$(mktemp)
trap 'rm -f "$current_tmp"' EXIT
current_files > "$current_tmp"

# 找出新增文件：当前有、baseline 无
new_files=$(LC_ALL=C comm -23 "$current_tmp" <(LC_ALL=C sort "$BASELINE") || true)

if [ -n "$new_files" ]; then
    echo "❌ New files with raw <?= detected (XSS risk):"
    echo "$new_files" | sed 's/^/    /'
    echo ""
    echo "Fix: 用 <?= htmlspecialchars(\$v, ENT_QUOTES, 'UTF-8') ?> 替代裸 <?="
    echo "     或若确需加入豁免名单，运行 ./tools/check-raw-echo.sh --update"
    exit 1
fi

total=$(wc -l < "$current_tmp" | tr -d ' ')
echo "✓ No new files with raw <?= ($total files within baseline)"
