#!/usr/bin/env bash
set -euo pipefail

printf '%s\n' 'Deployment disabled in the source snapshot.' >&2
exit 78

# The remaining contract runs only in isolated test copies with fake transports.
ROOT="$(cd "$(dirname "$0")" && pwd)"
cd "$ROOT"

DRY_RUN=""
SYNC_CRON=0
SYNC_NGINX=0
NGINX_ONLY=0

for arg in "$@"; do
    case "$arg" in
        --dry-run) DRY_RUN="--dry-run" ;;
        --sync-cron) SYNC_CRON=1 ;;
        --sync-nginx) SYNC_NGINX=1 ;;
        --nginx-only) NGINX_ONLY=1; SYNC_NGINX=1 ;;
        --help|-h)
            echo "Usage: ./deploy.sh [--dry-run] [--sync-cron] [--sync-nginx] [--nginx-only]"
            echo "  --dry-run      Preview rsync only; skip CI, remote writes, health checks"
            echo "  --sync-cron    Sync PHP cron from tasks/crontab.example"
            echo "  --sync-nginx   Sync deploy/nginx-rewrite.conf and reload nginx"
            echo "  --nginx-only   Skip app rsync; nginx sync only"
            exit 0
            ;;
        *)
            echo "ERROR: unknown option: $arg"
            exit 1
            ;;
    esac
done

_GIT_COMMON_DIR="$(git rev-parse --git-common-dir 2>/dev/null || true)"
if [ -n "$_GIT_COMMON_DIR" ]; then
    case "$_GIT_COMMON_DIR" in
        /*) ;;
        *) _GIT_COMMON_DIR="$ROOT/$_GIT_COMMON_DIR" ;;
    esac
    _REPOSITORY_NAME="$(basename "$(dirname "$_GIT_COMMON_DIR")")"
else
    _REPOSITORY_NAME="$(basename "$PWD")"
fi
APP_NAME="${DEPLOY_APP_NAME:-$_REPOSITORY_NAME}"
CONFIG_DIR="${DEPLOY_CONFIG_DIR:-${APP_CONFIG_DIR:-$HOME/.config/weixunchong/$APP_NAME}}"
ENV_PHP="${DEPLOY_ENV_PHP:-${APP_CONFIG_PATH:-$CONFIG_DIR/.env.php}}"

_php_get() {
    ENV_PHP_FILE="$ENV_PHP" ENV_PHP_KEY="$1" php -r '
        $cfg = include getenv("ENV_PHP_FILE");
        $key = getenv("ENV_PHP_KEY");
        echo isset($cfg[$key]) ? $cfg[$key] : "";
    ' 2>/dev/null
}

readonly HOST="192.0.2.42"
if [ "${DEPLOY_HOST:-$HOST}" != "$HOST" ]; then
    echo "ERROR: DEPLOY_HOST must be $HOST" >&2
    exit 1
fi

if [ -f "$ENV_PHP" ]; then
    _ENV_HOST="$(_php_get SSH_HOST)"
    if [ "${_ENV_HOST:-$HOST}" != "$HOST" ]; then
        echo "ERROR: SSH_HOST must be $HOST" >&2
        exit 1
    fi
    _ENV_PORT="$(_php_get SSH_PORT)"
    _ENV_USER="$(_php_get SSH_USER)"
    _ENV_REMOTE_PATH="$(_php_get SSH_REMOTE_PATH)"
    _ENV_KEY_FILE="$(_php_get SSH_KEY_PATH)"
    _ENV_AUTH_METHOD="$(_php_get SSH_AUTH_METHOD)"
    _ENV_PASSWORD="$(_php_get SSH_PASSWORD)"
    _ENV_HEALTH_URL="$(_php_get DEPLOY_HEALTH_URL)"
    _ENV_NGINX_REWRITE="$(_php_get SSH_NGINX_REWRITE_PATH)"
    echo "✔ Loaded SSH config from $ENV_PHP"
else
    echo "⚠️  External env PHP not found at $ENV_PHP, using defaults"
fi

PORT="${DEPLOY_PORT:-${_ENV_PORT:-22}}"
USER="${DEPLOY_USER:-${_ENV_USER:-root}}"
REMOTE_PATH="${DEPLOY_PATH:-${_ENV_REMOTE_PATH:-/srv/example.invalid/app}}"
KEY_FILE="${DEPLOY_KEY:-${_ENV_KEY_FILE:-$CONFIG_DIR/.env.ssh}}"
AUTH_METHOD="${_ENV_AUTH_METHOD:-key}"
SSH_PASSWORD_VAL="${_ENV_PASSWORD:-}"
HEALTH_CHECK_URL="${DEPLOY_HEALTH_URL:-${_ENV_HEALTH_URL:-https://example.invalid/app/}}"
NGINX_REWRITE_REMOTE="${DEPLOY_NGINX_REWRITE_PATH:-${_ENV_NGINX_REWRITE:-/etc/nginx/example.invalid.conf}}"
NGINX_REWRITE_LOCAL="$ROOT/deploy/nginx-rewrite.conf"

EXPECTED_REMOTE_PATH="/srv/example.invalid/app"
if [ -z "$REMOTE_PATH" ] || [ "$REMOTE_PATH" = "/" ] || [ "$REMOTE_PATH" != "$EXPECTED_REMOTE_PATH" ]; then
    echo "ERROR: REMOTE_PATH must be $EXPECTED_REMOTE_PATH, got '${REMOTE_PATH:-<empty>}'"
    exit 1
fi

if [ "$AUTH_METHOD" = "password" ] && command -v sshpass &>/dev/null && [ -n "$SSH_PASSWORD_VAL" ]; then
    SSH_CMD="sshpass -p '$SSH_PASSWORD_VAL' ssh -p $PORT -o StrictHostKeyChecking=accept-new"
    RSYNC_SSH="sshpass -p '$SSH_PASSWORD_VAL' ssh -p $PORT -o StrictHostKeyChecking=accept-new"
else
    SSH_CMD="ssh -i \"$KEY_FILE\" -p $PORT -o StrictHostKeyChecking=accept-new"
    RSYNC_SSH="ssh -i $KEY_FILE -p $PORT -o StrictHostKeyChecking=accept-new"
fi

SSH_CONTROL_PATH="/tmp/wxc-deploy-${PPID}-%C"
SSH_CONTROL_OPTIONS="-o ControlMaster=auto -o ControlPersist=30s -o ControlPath=$SSH_CONTROL_PATH"
SSH_CMD="$SSH_CMD $SSH_CONTROL_OPTIONS"
RSYNC_SSH="$RSYNC_SSH $SSH_CONTROL_OPTIONS"
DEPLOY_RETRY_DELAY_SECONDS="${DEPLOY_RETRY_DELAY_SECONDS:-3}"
case "$DEPLOY_RETRY_DELAY_SECONDS" in
    ''|*[!0-9]*)
        echo "ERROR: DEPLOY_RETRY_DELAY_SECONDS must be a non-negative integer"
        exit 1
        ;;
esac

detect_composer_bin() {
    if [ -f composer.phar ]; then echo "php composer.phar"; return 0; fi
    if command -v composer &>/dev/null; then echo "composer"; return 0; fi
    return 1
}

COMPOSER_BIN=""
VENDOR_RSYNC_SRC=""

assert_no_dev_vendor() {
    local vendor_dir="$1"
    local rel
    for rel in phpunit phpstan bin/phpunit bin/phpstan; do
        if [ -e "$vendor_dir/$rel" ] || [ -L "$vendor_dir/$rel" ]; then
            echo "❌ Development dependency must not enter the production payload: $vendor_dir/$rel"
            return 1
        fi
    done
}

cleanup_deploy_workspace() {
    local status=$?
    trap - EXIT
    eval $SSH_CMD -O exit "$USER@$HOST" >/dev/null 2>&1 || true
    exit "$status"
}
trap cleanup_deploy_workspace EXIT

production_lock_hash() {
    if [ -f composer.lock ]; then
        git hash-object composer.lock 2>/dev/null && return 0
        shasum -a 256 composer.lock | awk '{print $1}'
        return 0
    fi
    shasum -a 256 composer.json | awk '{print $1}'
}

prepare_production_vendor() {
    [ -f composer.json ] || return 0

    if [ "${DEPLOY_SKIP_COMPOSER:-0}" = "1" ]; then
        assert_no_dev_vendor "$ROOT/vendor" || {
            echo "❌ DEPLOY_SKIP_COMPOSER=1 requires a production-only vendor"
            return 1
        }
        VENDOR_RSYNC_SRC="$ROOT/vendor"
        return 0
    fi

    local cache_root stamp lock_hash stage vendor_out layout_stamp
    cache_root="$ROOT/tmp/vendor-prod"
    stage="$cache_root/project"
    vendor_out="$stage/vendor"
    stamp="$cache_root/.wxc-lock-hash"
    lock_hash="$(production_lock_hash)"
    layout_stamp="${lock_hash}"$'\n'"layout=in-project-vendor"
    COMPOSER_BIN="$(detect_composer_bin)" || {
        echo "❌ Production vendor preparation requires Composer"
        return 1
    }
    if [ -f "$stamp" ] && [ -f "$vendor_out/autoload.php" ] \
        && [ "$(cat "$stamp")" = "$layout_stamp" ] && assert_no_dev_vendor "$vendor_out"; then
        echo "Reusing production dependencies and refreshing the application class map..."
    else
        echo "Preparing production vendor cache..."
        rm -rf "$stage"
    fi
    rm -f "$stamp"
    mkdir -p "$stage"
    cp "$ROOT/composer.json" "$stage/"
    if [ -f "$ROOT/composer.lock" ]; then
        cp "$ROOT/composer.lock" "$stage/"
    fi
    ln -sfn "$ROOT/core" "$stage/core"
    ln -sfn "$ROOT/controllers" "$stage/controllers"
    COMPOSER_VENDOR_DIR="$vendor_out" $COMPOSER_BIN --working-dir="$stage" install --no-dev --optimize-autoloader --no-interaction --quiet \
        || { echo "❌ composer install --no-dev failed"; return 1; }
    assert_no_dev_vendor "$vendor_out" || return 1
    printf '%s\n' "$layout_stamp" > "$stamp"
    VENDOR_RSYNC_SRC="$vendor_out"
}

run_transport_phase() {
    local label="$1"
    shift
    local attempt=1
    local started_at finished_at duration exit_code

    while [ "$attempt" -le 2 ]; do
        started_at=$(date +%s)
        if "$@"; then
            exit_code=0
        else
            exit_code=$?
        fi
        finished_at=$(date +%s)
        duration=$((finished_at - started_at))
        echo "phase=$label attempt=$attempt exit=$exit_code duration=${duration}s"

        if [ "$exit_code" -eq 0 ]; then
            return 0
        fi
        if [ "$exit_code" -ne 255 ]; then
            echo "❌ $label failed with non-transport exit $exit_code; not retrying"
            return "$exit_code"
        fi
        if [ "$attempt" -eq 2 ]; then
            echo "❌ $label transport failure exhausted 2 attempts"
            return "$exit_code"
        fi

        echo "⚠️  $label transport failure (exit 255); retrying once after ${DEPLOY_RETRY_DELAY_SECONDS}s"
        sleep "$DEPLOY_RETRY_DELAY_SECONDS"
        attempt=$((attempt + 1))
    done
}

run_remote_post() {
    eval $SSH_CMD "$USER@$HOST" "REMOTE_PATH='$REMOTE_PATH' bash -s" < "$ROOT/deploy/remote-post.sh"
}

reload_nginx_remote() {
    eval $SSH_CMD "$USER@$HOST" "bash -s" <<'REMOTE_NGINX_RELOAD'
set -e
nginx -t
/usr/sbin/nginx -s reload 2>/dev/null || nginx -s reload 2>/dev/null || systemctl reload nginx 2>/dev/null || service nginx reload
REMOTE_NGINX_RELOAD
}

run_release_verification_gate() {
    if [ -n "$DRY_RUN" ] || [ "$NGINX_ONLY" -eq 1 ]; then
        echo "🚧 DRY RUN/NGINX-ONLY: skipped release verification predeploy gate."
        return 0
    fi
    if bash tools/ci-receipt.sh verify >/dev/null 2>&1; then
        echo "✔ Reusing verified release receipt; skipped duplicate composer ci"
        return 0
    fi
    local composer_bin
    composer_bin="$(detect_composer_bin)" || { echo "❌ release verification predeploy gate requires composer"; exit 1; }
    echo "Running release verification predeploy gate..."
    $composer_bin ci || { echo "❌ release verification predeploy gate failed"; exit 1; }
    bash tools/ci-receipt.sh verify || { echo "❌ release verification predeploy gate failed: missing or invalid receipt"; exit 1; }
    echo "✔ release verification predeploy gate passed"
}

sync_nginx_rewrite() {
    [ -f "$NGINX_REWRITE_LOCAL" ] || { echo "❌ Missing $NGINX_REWRITE_LOCAL"; return 1; }
    echo "Syncing nginx rewrite → $NGINX_REWRITE_REMOTE ..."
    run_transport_phase "nginx-rsync" \
        rsync -az $DRY_RUN -e "$RSYNC_SSH" "$NGINX_REWRITE_LOCAL" "$USER@$HOST:$NGINX_REWRITE_REMOTE" \
        || return 1
    if [ -n "$DRY_RUN" ]; then
        echo "🚧 DRY RUN: skipped remote nginx -t / reload"
        return 0
    fi
    run_transport_phase "nginx-reload" reload_nginx_remote || return $?
    echo "✔ nginx rewrite synced and reloaded"
}

verify_legacy_notify_410() {
    local legacy_url="${HEALTH_CHECK_URL%/app/*}/app/controllers/notify-voucher.php"
    local code
    code=$(curl -s -o /dev/null -w "%{http_code}" --max-time 10 -X POST "$legacy_url")
    if [ "$code" = "410" ]; then
        echo "✔ Legacy notify-voucher POST returns 410"
        return 0
    fi
    echo "❌ Legacy notify-voucher POST returned HTTP $code (expected 410): $legacy_url"
    return 1
}

parse_health_status() {
    php -r '
$body = stream_get_contents(STDIN);
$data = json_decode($body, true);
if (!is_array($data) || !isset($data["status"]) || !is_scalar($data["status"])) exit(2);
echo (string) $data["status"];
'
}

health_fail() {
    if [ "${DEPLOY_ALLOW_DEGRADED_HEALTH:-0}" = "1" ]; then
        echo "⚠️  $1 (DEPLOY_ALLOW_DEGRADED_HEALTH=1 override)"
        return 0
    fi
    echo "❌ $1"
    exit 1
}

run_health_checks() {
    local code body status dashboard_url
    echo "Running health check..."
    code=$(curl -s -o /dev/null -w "%{http_code}" --max-time 10 "$HEALTH_CHECK_URL")
    if [ "$code" != "200" ] && [ "$code" != "302" ]; then
        health_fail "Frontend health check FAILED (HTTP $code)"
    else
        echo "✔ Frontend health check passed (HTTP $code)"
    fi

    dashboard_url="${HEALTH_CHECK_URL%/app/*}/app/admin/health.php"
    body=$(curl -s --max-time 15 "$dashboard_url")
    if ! status=$(printf '%s' "$body" | parse_health_status); then
        health_fail "Dashboard health check FAILED: invalid JSON/status"
    elif [ "$status" != "ok" ]; then
        health_fail "Dashboard health check FAILED: $body"
    else
        echo "✔ Dashboard health check passed (status: ok)"
    fi
}

if [ ! -f "$KEY_FILE" ] && [ -f "$ENV_PHP" ]; then
    ENV_PHP_FILE="$ENV_PHP" SSH_KEY_FILE="$KEY_FILE" php -r '
        $cfg = include getenv("ENV_PHP_FILE");
        if (!empty($cfg["SSH_PRIVATE_KEY"])) {
            file_put_contents(getenv("SSH_KEY_FILE"), $cfg["SSH_PRIVATE_KEY"]);
        }
    ' 2>/dev/null
fi
[ -f "$KEY_FILE" ] || { echo "❌ Key file $KEY_FILE not found!"; exit 1; }
chmod 600 "$KEY_FILE"

if [ "$NGINX_ONLY" -eq 0 ] && [ "$SYNC_NGINX" -eq 0 ] && [ "${DEPLOY_SKIP_NGINX:-0}" != "1" ]; then
    SYNC_NGINX=1
fi

echo "========================================"
echo "   Weixunchong Deployment"
echo "   Target: $USER@$HOST:$REMOTE_PATH"
echo "========================================"

if [ "$NGINX_ONLY" -eq 0 ]; then
    run_release_verification_gate
    WXC_SKIP_PHP8_SYNTAX_PRECHECK=1 bash "$ROOT/tools/deploy-preflight.sh"
    prepare_production_vendor

    RSYNC_EXIT=0
    run_transport_phase "app-rsync" rsync -az --no-owner --no-group $DRY_RUN \
        --delete \
        --exclude-from='.deployignore' \
        --exclude vendor/ \
        -e "$RSYNC_SSH" \
        ./ \
        "$USER@$HOST:$REMOTE_PATH" \
        || RSYNC_EXIT=$?

    if [ "$RSYNC_EXIT" -eq 0 ] && [ -n "$VENDOR_RSYNC_SRC" ]; then
        run_transport_phase "vendor-rsync" rsync -az --no-owner --no-group $DRY_RUN \
            --delete \
            --exclude '.wxc-lock-hash' \
            -e "$RSYNC_SSH" \
            "$VENDOR_RSYNC_SRC/" \
            "$USER@$HOST:$REMOTE_PATH/vendor/" \
            || RSYNC_EXIT=$?
    fi

    if [ "$RSYNC_EXIT" -ne 0 ]; then
        echo "❌ Deployment Failed!"
        exit "$RSYNC_EXIT"
    fi

    if [ -z "$DRY_RUN" ]; then
        echo "Running remote post-deploy cleanup..."
        run_transport_phase "remote-post" run_remote_post || exit $?
    fi
fi

if [ "$SYNC_NGINX" -eq 1 ]; then
    sync_nginx_rewrite || exit 1
    if [ -z "$DRY_RUN" ]; then
        verify_legacy_notify_410 || exit 1
    fi
fi

if [ "$NGINX_ONLY" -eq 0 ] && [ -z "$DRY_RUN" ]; then
    run_health_checks
fi

if [ "$SYNC_CRON" -eq 1 ]; then
    export SSH_CMD USER HOST REMOTE_PATH DRY_RUN
    bash "$ROOT/tools/deploy-sync-cron.sh"
fi

echo "✅ Deployment Completed Successfully!"
