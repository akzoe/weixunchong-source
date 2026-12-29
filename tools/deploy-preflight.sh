#!/usr/bin/env bash
# Local deploy safety checks before rsync.
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT"

CONFIG_DIR="${DEPLOY_CONFIG_DIR:-${APP_CONFIG_DIR:-$HOME/.config/weixunchong/$(basename "$ROOT")}}}"

echo "Running deploy hygiene preflight..."

if [ -f "$ROOT/.env.php" ] || [ -f "$ROOT/env.php" ]; then
    echo "❌ Refusing to deploy in-tree env secret file; move it to $CONFIG_DIR/.env.php or set DEPLOY_ENV_PHP/APP_CONFIG_PATH"
    exit 1
fi

if find assets/css -type f \( -name '*.backup' -o -name '*.generated' \) 2>/dev/null | grep -q .; then
    echo "❌ Refusing to deploy generated/backup CSS artifacts"
    exit 1
fi

if git ls-files --others --exclude-standard database/migrations/*.sql 2>/dev/null | grep -q .; then
    echo "❌ Refusing to deploy untracked database migrations; review and commit or remove them first"
    git ls-files --others --exclude-standard database/migrations/*.sql 2>/dev/null
    exit 1
fi

ASSET_ARTIFACTS=$(find assets -type f \( \
    -name '*.php' -o -name '*.phtml' -o -name '*.phar' -o \
    -name '*.sql' -o -name '*.db' -o -name '*.sqlite' -o -name '*.sqlite3' \
    \) 2>/dev/null \
    | grep -v '^assets/weui/php/' \
    | grep -v '^assets/weui/.*\.sql$' \
    || true)
if [ -n "$ASSET_ARTIFACTS" ]; then
    echo "❌ Refusing to deploy executable/database artifacts under assets/"
    echo "$ASSET_ARTIFACTS" | sed 's#^\./##'
    exit 1
fi

if [ "${WXC_SKIP_PHP8_SYNTAX_PRECHECK:-0}" = "1" ]; then
    echo "✔ PHP 7.4 compatibility pre-check skipped (covered by release verification)"
else
    echo "Running PHP 7.4 compatibility pre-check..."
    PHP8_HITS=$(grep -rnP \
        -e '(?<![>:\w])match\s*\(' \
        -e '\?->' \
        -e '\breadonly\s+(public|private|protected)\s+' \
        -e '^\s*enum\s+\w+' \
        -e ':\s*(mixed|never)\b' \
        -e 'function\s+__construct\s*\([^)]*\b(private|protected|public)\s+' \
        --include='*.php' \
        controllers core views config 2>/dev/null \
        | grep -vE '(^|/)(vendor|node_modules)/' \
        | grep -vE 'function\s+match\s*\(' || true)
    if [ -n "$PHP8_HITS" ]; then
        echo "❌ PHP 8-only syntax detected (生产是 PHP 7.4，会 500):"
        echo "$PHP8_HITS"
        echo "请改用 switch 或数组映射替代 match；nullsafe ?-> 改 isset+->。构造器属性提升改成显式属性赋值。"
        exit 1
    fi
fi

echo "✔ Deploy hygiene preflight passed"
