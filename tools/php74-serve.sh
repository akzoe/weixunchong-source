#!/usr/bin/env bash
# Isolated HTTP test runtime; production-equivalent PHP without touching :8080.
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
BIND="${1:-127.0.0.1:8788}"
PORT="${BIND##*:}"
if [[ "$BIND" != "127.0.0.1:$PORT" || ! "$PORT" =~ ^[0-9]+$ || "$PORT" = "8080" ]]; then
    echo "php74-serve: require a loopback test port other than 8080" >&2
    exit 2
fi
TEST_CONFIG="${APP_CONFIG_PATH:-$ROOT/.env.php.test}"
php -r '$c=@include $argv[1];exit(is_array($c)&&preg_match("/_test$/",$c["DB_NAME"]??"")&&($c["ENV"]??"")==="testing"?0:1);' "$TEST_CONFIG" || {
    echo "php74-serve: require a testing *_test configuration" >&2; exit 2;
}
export ENV=testing
export APP_CONFIG_PATH="$TEST_CONFIG"
mkdir -p "$ROOT/tmp"
RUNTIME_DIR="$(mktemp -d "$ROOT/tmp/$(date +%Y%m%d_%H%M%S)_verify-runtime_${PORT}_$$_XXXXXX")"
chmod 0700 "$RUNTIME_DIR"
export WXC_VERIFY_RUNTIME_DIR="$RUNTIME_DIR"
RUNTIME_PID=""
CONTAINER=""
stop_runtime() {
    local rc=$?
    trap - EXIT TERM INT
    if [ -n "$CONTAINER" ]; then docker stop --time 2 "$CONTAINER" >/dev/null 2>&1 || true; fi
    if [ -n "$RUNTIME_PID" ]; then
        kill "$RUNTIME_PID" 2>/dev/null || true
        for attempt in {1..20}; do kill -0 "$RUNTIME_PID" 2>/dev/null || break; sleep 0.1; done
        kill -KILL "$RUNTIME_PID" 2>/dev/null || true
        wait "$RUNTIME_PID" 2>/dev/null || true
    fi
    rm -rf -- "$RUNTIME_DIR"
    exit "$rc"
}
trap stop_runtime EXIT
trap 'exit 143' TERM
trap 'exit 130' INT
php -r 'echo json_encode(["root"=>$argv[1],"port"=>$argv[2],"pid"=>$argv[3],"runtime_dir"=>$argv[4]]);' "$ROOT" "$PORT" "$$" "$RUNTIME_DIR" > "$RUNTIME_DIR/runtime.json"
LOCAL_PHP="${WXC_PHP74_BIN:-$(command -v php)}"
if [ -x "$LOCAL_PHP" ] && "$LOCAL_PHP" -r 'exit(PHP_VERSION === "7.4.33" ? 0 : 1);' 2>/dev/null; then
    echo "php74-serve: runtime=7.4.33 local port=$PORT"
    "$LOCAL_PHP" -S "$BIND" -t "$ROOT" "$ROOT/tools/php-dev-router.php" &
    RUNTIME_PID=$!
    wait "$RUNTIME_PID"
    exit $?
fi
IMAGE="${WXC_PHP74_CI_IMAGE:-weixunchong/php74-ci:7.4.33-v1}"
docker image inspect "$IMAGE" >/dev/null
VERSION="$(docker run --rm "$IMAGE" php -r 'echo PHP_VERSION;')"
[ "$VERSION" = "7.4.33" ] || { echo "php74-serve: wrong runtime $VERSION" >&2; exit 2; }
OPTIONS=()
for key in DEBUG_AUTO_LOGIN DASHBOARD_TICKET_SECRET CUSTOMER_WECHAT_ID CUSTOMER_SUPPORT_EMAIL \
    DASHBOARD_CONFIG_PATH SNAPSHOT_TEST_USERNAME SNAPSHOT_TEST_PASSWORD_HASH DASHBOARD_ADMIN_SECONDARY_PASSWORD_HASH; do
    value="${!key-}"
    if [ "$key" = "DASHBOARD_CONFIG_PATH" ] && [ -n "$value" ]; then
        case "$value" in "$ROOT"/*) value="/workspace/${value#"$ROOT"/}" ;; *) echo "php74-serve: test dashboard config must belong to this checkout" >&2; exit 2 ;; esac
    fi
    [ -z "$value" ] || OPTIONS+=(--env "$key=$value")
done
echo "php74-serve: runtime=$VERSION docker port=$PORT"
CONTAINER="wxc-php74-http-$PORT-$$"
docker run --rm --name "$CONTAINER" \
    --label "wxc.verify.root=$ROOT" --label "wxc.verify.port=$PORT" \
    --user "$(id -u):$(id -g)" --env HOME=/tmp/home --env ENV=testing \
    --env APP_CONFIG_PATH=/workspace/.env.php.test --env DB_HOST=host.docker.internal \
    --env "WXC_VERIFY_RUNTIME_DIR=/workspace/${RUNTIME_DIR#"$ROOT"/}" \
    --add-host=host.docker.internal:host-gateway --publish "127.0.0.1:$PORT:$PORT" \
    --volume "$ROOT:/workspace" --volume "$TEST_CONFIG:/workspace/.env.php.test:ro" \
    --workdir /workspace "${OPTIONS[@]}" "$IMAGE" \
    php -S "0.0.0.0:$PORT" -t /workspace /workspace/tools/php-dev-router.php &
RUNTIME_PID=$!
wait "$RUNTIME_PID"
