#!/usr/bin/env bash
#
# tools/check-css-tokens.sh
#
# Purpose:
#   守护 assets/css/ 与 admin/assets/css/ 下的 CSS 文件的硬编码 hex color：
#   新文件禁止引入硬编码 hex；已有文件通过 baseline 豁免（渐进迁移到 token）。
#
#   Token 定义层（semantics.css / tokens.css）允许 hex，是设计系统的色值锚点。
#
# Usage:
#   ./tools/check-css-tokens.sh            检查模式：新文件含 hex 则非零退出
#   ./tools/check-css-tokens.sh --update   刷新 baseline（新增豁免文件时使用）
#
# CI hook:
#   CI 的 lint/check 阶段调用；失败应 block merge。
#
# Rationale:
#   硬编码 hex 色值散布会导致主题切换 / 品牌换肤需要改 N 处文件。
#   理想做法是全量替换为 var(--ds-color-*)，但存量规模较大，先设门槛防止扩散。
#
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
BASELINE="$ROOT/tools/check-css-tokens.baseline.txt"

cd "$ROOT"

# 列出含 hex color 的 CSS 文件
# 排除：semantics.css / tokens.css（token 定义层，允许 hex）
current_files() {
    # No hard-coded colors is a passing state. `grep -r` returns 1 when it
    # finds no matches, so keep the function successful under `set -e`.
    grep -rlE --include='*.css' "#[0-9a-fA-F]{3,6}\b" assets/css/ admin/assets/css/ 2>/dev/null \
        | grep -vE "(semantics\.css|tokens\.css)$" \
        | LC_ALL=C sort || true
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
    echo "   Run: ./tools/check-css-tokens.sh --update"
    exit 2
fi

current_tmp=$(mktemp)
trap 'rm -f "$current_tmp"' EXIT
current_files > "$current_tmp"

# 找出新增文件：当前有、baseline 无
new_files=$(LC_ALL=C comm -23 "$current_tmp" <(LC_ALL=C sort "$BASELINE") || true)

if [ -n "$new_files" ]; then
    echo "❌ New CSS files with hardcoded hex color (token violation):"
    echo "$new_files" | sed 's/^/    /'
    echo ""
    echo "Fix: 改用 var(--ds-color-*) 或 var(--weui-*) 语义 token"
    echo "     或若确需加入豁免名单，运行 ./tools/check-css-tokens.sh --update"
    exit 1
fi

echo "✓ check-css-tokens passed (baseline tracks $(wc -l < "$BASELINE" | tr -d ' ') files)"
exit 0
