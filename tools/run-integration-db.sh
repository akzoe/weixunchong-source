#!/usr/bin/env bash
# Integration tests against Docker test MySQL + .env.php.test
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
if [ "${WXC_TEST_DB_LOCK_HELD:-0}" != "1" ]; then
    exec php "$ROOT/tools/with-test-db-lock.php" bash "$0" "$@"
fi
cd "$ROOT"

bash "$ROOT/tools/prepare-integration-db.sh"

# A controller/legacy adapter can exit(0) and terminate PHPUnit before its final
# result. Exit status alone must not produce a release receipt for a partial run.
mkdir -p "$ROOT/tmp"
REPORT="tmp/$(date +%Y%m%d_%H%M%S)_integration_$$.xml"
REPORT_OWNED=1
previous=""
for argument in "$@"; do
    if [ "$previous" = "--log-junit" ]; then REPORT="$argument"; REPORT_OWNED=0; fi
    case "$argument" in --log-junit=*) REPORT="${argument#--log-junit=}"; REPORT_OWNED=0 ;; esac
    previous="$argument"
done
cleanup_report() { [ "$REPORT_OWNED" = "0" ] || rm -f "$REPORT"; }
trap cleanup_report EXIT
WXC_REQUIRE_INTEGRATION_DB=1 bash "$ROOT/tools/run-phpunit.sh" --testsuite integration --exclude-group flaky --log-junit "$REPORT" "$@"
php -r '
$report = is_file($argv[1]) ? @simplexml_load_file($argv[1]) : false;
$suites = $report !== false ? $report->xpath("/testsuites/testsuite") : [];
$suite = $suites[0] ?? null;
if ($suite === null || (int)$suite["tests"] < 1 || (int)$suite["errors"] > 0
    || (int)$suite["failures"] > 0 || (int)$suite["skipped"] > 0) {
    fwrite(STDERR, "integration: missing/incomplete JUnit report, failures, or skipped database tests\n");
    exit(1);
}
echo "integration: finalized ", (int)$suite["tests"], " tests, zero skips\n";
' "$REPORT"
