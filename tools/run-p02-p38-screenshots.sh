#!/usr/bin/env bash
# P01–P38 旅程截图（兼容旧脚本名）：测试库 + dev server(:8771) + login server(:8772) → tmp/e2e-screenshots/p02-p38/
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
if [ "${WXC_TEST_DB_LOCK_HELD:-0}" != "1" ]; then
    exec php "$ROOT/tools/with-test-db-lock.php" bash "$0" "$@"
fi
cd "$ROOT"

PORT="${WXC_IX_PORT:-8771}"
LOGIN_PORT="${WXC_IX_LOGIN_PORT:-8772}"
HOST="127.0.0.1"
BASE="http://${HOST}:${PORT}"
LOGIN_BASE="http://${HOST}:${LOGIN_PORT}"
PID_FILE="${TMPDIR:-/tmp}/wxc-p38-dev-${PORT}.pid"
LOGIN_PID_FILE="${TMPDIR:-/tmp}/wxc-p38-login-${LOGIN_PORT}.pid"
LOG_FILE="${TMPDIR:-/tmp}/wxc-p38-dev-${PORT}.log"
LOGIN_LOG_FILE="${TMPDIR:-/tmp}/wxc-p38-login-${LOGIN_PORT}.log"

export APP_CONFIG_PATH="${APP_CONFIG_PATH:-$ROOT/.env.php.test}"
export ENV="${ENV:-testing}"
export DEBUG_AUTO_LOGIN="${DEBUG_AUTO_LOGIN:-1}"
export DASHBOARD_TICKET_SECRET="${DASHBOARD_TICKET_SECRET:-test_dashboard_ticket_secret}"
export DASHBOARD_CONFIG_PATH="${DASHBOARD_CONFIG_PATH:-$ROOT/tests/integration/fixtures/dashboard_config_ix_test.php}"
export SNAPSHOT_TEST_USERNAME="${SNAPSHOT_TEST_USERNAME:-explicit_test_admin}"
if [ -z "${SNAPSHOT_TEST_PASSWORD_HASH:-}" ]; then
  SNAPSHOT_TEST_PASSWORD_HASH="$(php -r 'echo password_hash("explicit_test_password", PASSWORD_DEFAULT);')"
  export SNAPSHOT_TEST_PASSWORD_HASH
fi

bash "$ROOT/tools/prepare-integration-db.sh"
php "$ROOT/tests/tools/seed-test-user.php" >/dev/null

start_server() {
  local port=$1 pidfile=$2 logfile=$3 extra_env=$4
  if [ -f "$pidfile" ]; then
    old_pid="$(cat "$pidfile" 2>/dev/null || true)"
    [ -n "$old_pid" ] && kill "$old_pid" 2>/dev/null || true
    rm -f "$pidfile"
  fi
  env $extra_env bash "$ROOT/tools/php74-serve.sh" "${HOST}:${port}" >"$logfile" 2>&1 &
  echo $! >"$pidfile"
}

start_server "$PORT" "$PID_FILE" "$LOG_FILE" ""
start_server "$LOGIN_PORT" "$LOGIN_PID_FILE" "$LOGIN_LOG_FILE" "DEBUG_AUTO_LOGIN=0"

cleanup() {
  local rc=$?
  for f in "$PID_FILE" "$LOGIN_PID_FILE"; do
  if [ -f "$f" ]; then
    pid="$(cat "$f" 2>/dev/null || true)"
    [ -n "$pid" ] && kill "$pid" 2>/dev/null || true
    rm -f "$f"
  fi
  done
  return $rc
}
trap cleanup EXIT

for attempt in {1..30}; do
  if curl -sf --max-time 1 -o /dev/null "${BASE}/app/" && curl -sf --max-time 1 -o /dev/null "${LOGIN_BASE}/app/login"; then break; fi
  sleep 1
done
curl -sf -o /dev/null "${BASE}/app/" || { echo "dev server 未响应"; cat "$LOG_FILE"; exit 2; }
curl -sf -o /dev/null "${LOGIN_BASE}/app/login" || { echo "login server 未响应"; cat "$LOGIN_LOG_FILE"; exit 2; }

export TEST_BASE_URL="$BASE"
export LOGIN_BASE_URL="$LOGIN_BASE"
export E2E_EVIDENCE_DIR="${E2E_EVIDENCE_DIR:-$ROOT/tmp/e2e-screenshots/p02-p38}"

node "$ROOT/tools/e2e-chrome/p02-p38-screenshots.js"
echo "截图目录: $E2E_EVIDENCE_DIR"
