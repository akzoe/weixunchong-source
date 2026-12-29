#!/usr/bin/env bash
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
# shellcheck source=lib.sh
source "$SCRIPT_DIR/lib.sh"

if [ ! -f "$VERIFY_RUN_FILE" ]; then
    echo "FAIL: no run file at $VERIFY_RUN_FILE — start with scripts/launch.sh" >&2
    exit 2
fi

base="$(json_get "$VERIFY_RUN_FILE" base)"
port="$(json_get "$VERIFY_RUN_FILE" port)"
server_pid="$(json_get "$VERIFY_RUN_FILE" server_pid)"
app_config="$(json_get "$VERIFY_RUN_FILE" app_config_path)"
evidence_dir="$(json_get "$VERIFY_RUN_FILE" evidence_dir)"
db_prepared="$(json_get "$VERIFY_RUN_FILE" db_prepared)"
login_base="$(json_get "$VERIFY_RUN_FILE" login_base)"
login_pid="$(json_get "$VERIFY_RUN_FILE" login_server_pid)"
root="$(json_get "$VERIFY_RUN_FILE" root)"
debug_auto_login="$(json_get "$VERIFY_RUN_FILE" debug_auto_login)"

fail=0
report() {
    local ok="$1"
    local msg="$2"
    if [ "$ok" = "1" ]; then
        echo "PASS  $msg"
    else
        echo "FAIL  $msg"
        fail=1
    fi
}

if [ "$port" = "8080" ]; then
    report 0 "port is 8080 (human preview). Do not drive this instance."
else
    report 1 "port $port is the isolated verify port"
fi

if [ "$root" = "$VERIFY_ROOT" ]; then
    report 1 "run file root matches this checkout"
else
    report 0 "run file root $root != $VERIFY_ROOT"
fi

if pid_alive "$server_pid" && is_our_php_server "$server_pid"; then
    report 1 "php -S pid $server_pid is this repo's php-dev-router.php"
else
    report 0 "php -S pid $server_pid is missing or not this repo's router"
fi

listener="$(port_listener_pid "$port" || true)"
listener_parent="$(ps -p "${listener:-0}" -o ppid= 2>/dev/null | tr -d ' ' || true)"
if [ "$listener" = "$server_pid" ] || { is_our_php_server "$server_pid" && is_our_docker_port "$port"; } || { [ "$listener_parent" = "$server_pid" ] && is_our_php_server "$listener"; }; then
    report 1 "port $port is owned by pid $server_pid"
else
    report 0 "port $port listener pid '$listener' != server pid $server_pid"
fi

case "$app_config" in
    *.env.php.test) report 1 "APP_CONFIG_PATH is test config $app_config" ;;
    *) report 0 "APP_CONFIG_PATH is not .env.php.test: $app_config" ;;
esac

tmp="$(mktemp)"
status="$(curl -sS -o "$tmp" -w '%{http_code}' "$base/app/" || true)"
if [ "$status" = "200" ]; then
    report 1 "GET $base/app/ → 200"
else
    report 0 "GET $base/app/ → $status"
fi

if grep -q 'id="buyForm"' "$tmp" && grep -q '微寻宠' "$tmp"; then
    report 1 "home HTML contains 微寻宠 and #buyForm"
else
    report 0 "home HTML missing 微寻宠 or #buyForm"
fi
rm -f "$tmp"

legal_status="$(curl -sS -o /dev/null -w '%{http_code}' "$base/app/public/legal/agreement.html" || true)"
if [ "$legal_status" = "200" ]; then
    report 1 "GET $base/app/public/legal/agreement.html → 200"
else
    report 0 "GET legal agreement → $legal_status"
fi

if [ -n "$login_base" ]; then
    if pid_alive "$login_pid"; then
        report 1 "login-gate pid $login_pid is alive at $login_base"
    else
        report 0 "login-gate pid $login_pid is dead"
    fi
fi

if [ ! -d "$evidence_dir" ]; then
    mkdir -p "$evidence_dir"
fi
report 1 "evidence dir $evidence_dir"

pending_pay_order="$(json_get "$VERIFY_RUN_FILE" pending_pay_order)"
public_id="$(json_get "$VERIFY_RUN_FILE" public_id)"
if [ "$db_prepared" = "true" ]; then
    orders_tmp="$(mktemp)"
    orders_status="$(curl -sS -o "$orders_tmp" -w '%{http_code}' "$base/app/orders?status=todo" || true)"
    if [ "$orders_status" = "200" ] && grep -q '继续支付' "$orders_tmp"; then
        report 1 "GET $base/app/orders?status=todo contains 继续支付"
    else
        report 0 "GET $base/app/orders?status=todo missing 继续支付 (status=$orders_status)"
    fi
    rm -f "$orders_tmp"
    if [ -n "$public_id" ]; then
        public_tmp="$(mktemp)"
        public_status="$(curl -sS -o "$public_tmp" -w '%{http_code}' "$base/p/$public_id" || true)"
        if [ "$public_status" = "200" ] && grep -q '公开样例猫' "$public_tmp"; then
            report 1 "GET $base/p/$public_id → 200 公开样例猫"
        else
            report 0 "GET $base/p/$public_id → $public_status (need 公开样例猫)"
        fi
        rm -f "$public_tmp"
    else
        report 0 "db_prepared but run file missing public_id"
    fi
fi

echo ""
echo "base=$base"
echo "login_base=${login_base:-}"
echo "debug_auto_login=$debug_auto_login"
echo "db_prepared=$db_prepared"
echo "pending_pay_order=${pending_pay_order:-}"
echo "public_id=${public_id:-}"
echo "evidence_dir=$evidence_dir"
echo "config=$app_config"

if [ "$fail" -ne 0 ]; then
    echo ""
    echo "doctor: instance is not safe to drive"
    exit 2
fi
echo ""
echo "doctor: instance is safe to drive"
