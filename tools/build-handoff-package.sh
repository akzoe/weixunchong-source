#!/usr/bin/env bash
# Build the trial/continued-development handoff package.
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT"

OUT="${1:-tmp/pkg_1.zip}"

case "$OUT" in
    tmp/*.zip) ;;
    *)
        echo "ERROR: handoff package must be written under tmp/*.zip"
        exit 1
        ;;
esac

mkdir -p "$(dirname "$OUT")"
# Build beside the destination; publish only after every acceptance guard passes.
BUILD_DIR="$(mktemp -d "$(dirname "$OUT")/.handoff-build.XXXXXX")"
CANDIDATE="$BUILD_DIR/package.zip"
trap 'rm -rf "$BUILD_DIR"' EXIT

EXCLUDES=(
    './.git/*'
    './vendor/*'
    './tools/phpunit/vendor/*'
    './node_modules/*'
    './logs/*'
    './core/logs/*'
    '*.log'
    '*/__pycache__/*'
    '*.pyc'
    './error_log'
    './upload/*'
    './uploads/*'
    './core/upload/*'
    './rate_limit/*'
    './core/rate_limit/*'
    './cache/*'
    './storage/*'
    './controllers/wxpreview/cache/*'
    './.phpunit.cache/*'
    './.venv/*'
    './.omc/*'
    './.sisyphus/*'
    './.task/*'
    './.claude/*'
    './.cursor/*'
    './.hermes/*'
    './.ralph/*'
    './.od-skills/*'
    './.understand-anything/*'
    './.vscode/*'
    './.idea/*'
    './.playwright-cli/*'
    './.playwright-mcp/*'
    './.codegraph/*'
    './.githooks/*'
    './scripts/*'
    './.agent/*'
    './.agents/*'
    './.wf-drafts/*'
    './.agent-quality/*'
    './tmp/*'
    './.DS_Store'
    '*/.DS_Store'
    './filemap.tsv'
    './.mcp.json'
    './.cursorignore'
    './.env.php'
    './.env.php.test'
    './env.php'
    './.env'
    './.env.ssh'
    './config.local.php'
    './cert/*'
    './controllers/weixin/WXCertUtil/cert/*'
    './*.pem'
    './*.key'
    './*.crt'
    './*.cer'
    './*.p12'
    './*.pfx'
    './id_rsa'
    './id_ed25519'
    './id_ecdsa'
    './id_dsa'
)

EXCLUDES+=('./ops/private-config/*')

zip -qr "$CANDIDATE" . -x "${EXCLUDES[@]}"

# These reviewed files are exceptions, never whole-directory inclusions.
GOVERNANCE=(
    .cursor/skills/verify-weixunchong/features/payment-checkout.md
    .cursor/skills/verify-weixunchong/scripts/capture-page.js
    .cursor/skills/verify-weixunchong/scripts/cleanup.sh
    .cursor/skills/verify-weixunchong/scripts/daemonize.py
    .cursor/skills/verify-weixunchong/scripts/doctor.sh
    .cursor/skills/verify-weixunchong/scripts/hold-test-db-lock.php
    .cursor/skills/verify-weixunchong/scripts/launch.sh
    .cursor/skills/verify-weixunchong/scripts/lib.sh
    .cursor/skills/verify-weixunchong/scripts/playwright-env.js
    .cursor/skills/verify-weixunchong/scripts/submit-home-checkout.js
)
for path in "${GOVERNANCE[@]}"; do
    if [ ! -f "$path" ] || [ -L "$path" ]; then
        echo "ERROR: missing or symlinked governance entry: $path"
        exit 1
    fi
    parent="$(dirname "$path")"
    while [ "$parent" != "." ]; do
        if [ -L "$parent" ]; then
            echo "ERROR: symlinked governance parent: $parent"
            exit 1
        fi
        parent="$(dirname "$parent")"
    done
done
# No unreviewed active knowledge may be silently omitted or exported.
for directory in .agent/lessons .agent/archive; do
    if [ -e "$directory" ] || [ -L "$directory" ]; then
        if [ -L "$directory" ] || [ -n "$(find "$directory" -mindepth 1 -print -quit)" ]; then
            echo "ERROR: 交接未覆盖: $directory contains knowledge not admitted to the exact portable allowlist"
            exit 1
        fi
    fi
done
zip -q "$CANDIDATE" "${GOVERNANCE[@]}"

LIST="$(unzip -Z1 "$CANDIDATE")"

require_entry() {
    local path="$1"
    if ! grep -Fxq "$path" <<< "$LIST"; then
        echo "ERROR: package missing required entry: $path"
        exit 1
    fi
}

reject_entry_regex() {
    local pattern="$1"
    local message="$2"
    if grep -Eq "$pattern" <<< "$LIST"; then
        echo "ERROR: package contains forbidden entry: $message"
        grep -E "$pattern" <<< "$LIST"
        exit 1
    fi
}

for required in \
    README.md LEGAL.md CONTEXT.md \
    "${GOVERNANCE[@]}" \
    index.php deploy.sh composer.json composer.lock composer.phar .env.php.example \
    phpunit.xml phpstan.neon package.json package-lock.json \
    tools/phpunit/composer.json tools/phpunit/composer.lock tools/run-phpunit.sh \
    assets/weui/css/weui.css assets/weui/css/weuix.css assets/weui/js/qrcode.js \
    assets/weui/js/lrz.min.js assets/weui/js/picker.city.js \
    assets/weui/js/city.data.js assets/weui/js/zepto.min.js \
    assets/weui/js/zepto.weui.js \
    tests/unit/DeploymentScriptContractTest.php tools/build-handoff-package.sh \
    database/run_migration.php
do
    require_entry "$required"
done

reject_entry_regex '(^|/)\.git/' '.git'
reject_entry_regex '(^|/)vendor/' 'vendor'
reject_entry_regex '(^|/)node_modules/' 'node_modules'
reject_entry_regex '(^|/)logs/' 'logs'
reject_entry_regex '(^|/)(upload|uploads)/' 'uploads'
reject_entry_regex '(^|/)(rate_limit|cache|storage)/' 'runtime data'
reject_entry_regex '(^|/)\.phpunit\.cache/|(^|/)\.venv/' 'local caches'
reject_entry_regex '(^|/)\.env\.php$|(^|/)\.env\.php\.test$|(^|/)env\.php$|(^|/)\.env$|(^|/)\.env\.ssh$|(^|/)config\.local\.php$' 'env/private config'
reject_entry_regex '\.(pem|key|crt|cer|p12|pfx)$|(^|/)id_(rsa|ed25519|ecdsa|dsa)$' 'cert/key material'
reject_entry_regex '(^|/)(\.omc|\.sisyphus|\.task|\.claude|\.hermes|\.ralph|\.od-skills|\.understand-anything|\.playwright-cli|\.playwright-mcp|\.codegraph)/' 'agent/cache directories'
reject_entry_regex '(^|/)(\.mcp\.json|\.cursorignore|filemap\.tsv)$|(^|/)\.githooks/' 'local agent configuration/hooks'
# Keep Cursor and operational namespaces denied except exact reviewed files.
while IFS= read -r entry; do
    case "$entry" in
        .agent/|.agent-quality/|scripts/|.cursor/) continue ;;
        .agent/*|.agents/*|.agent-quality/*|scripts/*|.cursor/*)
            admitted=0
            for allowed in "${GOVERNANCE[@]}"; do
                if [ "$entry" = "$allowed" ]; then admitted=1; break; fi
            done
            if [ "$admitted" -ne 1 ]; then
                echo "ERROR: package contains nonportable governance state: $entry"
                exit 1
            fi ;;
    esac
done <<< "$LIST"
reject_entry_regex '(^|/)\.DS_Store$' 'system cache'

reject_entry_regex '(^|/)ops/private-config/' 'ops/private-config'

mv -f "$CANDIDATE" "$OUT"
echo "✔ Built $OUT"
