#!/usr/bin/env bash
#
# tools/run-fund-path-tests.sh
#
# Purpose:
#   Fast fund/security regression subset for Wave 1 buy → pay → voucher →
#   refund / subject-guard / public-404 / wxpreview bootstrap contracts.
#   Invoked by `composer test:fund-path` and by `composer ci` via ci:checks.
#
# Usage:
#   bash tools/run-fund-path-tests.sh
#   composer run-script test:fund-path
#
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

# PHPUnit 9 uses only the first positional file. Match exact classes in one run.
classes=(
  BuySuccessPageGateContractTest
  AccountSubjectWriteGuardTest
  VoucherRefundControllerRepositoryBoundaryTest
  PageErrorRenderingContractTest
  BusinessFlowDocumentationContractTest
  RouterContractTest
  WxpreviewBootstrapParityContractTest
)
filter="$(IFS='|'; echo "${classes[*]}")"
mkdir -p tmp
report_dir="$(mktemp -d "tmp/$(date +%Y%m%d_%H%M%S)_fund_path.XXXXXX")"
report="$report_dir/results.xml"
trap 'rm -f "$report"; rmdir "$report_dir"' EXIT

WXC_REQUIRE_HOST_JS_VM=1 bash tools/run-phpunit.sh --testsuite unit \
  --filter "/^($filter)::/" --fail-on-empty-test-suite --log-junit "$report"

# A nonempty suite can still silently lose a class after a rename or a bad filter.
php -r '
$xml = is_file($argv[1]) ? simplexml_load_file($argv[1]) : false;
if ($xml === false || $xml->getName() !== "testsuites") {
    fwrite(STDERR, "fund-path: missing or incomplete JUnit report\n");
    exit(1);
}
$seen = [];
foreach ($xml->xpath("//testcase") as $case) {
    if (!isset($case->skipped)) {
        $seen[(string) $case["class"]] = true;
    }
}
$missing = array_diff(array_slice($argv, 2), array_keys($seen));
if ($missing) {
    fwrite(STDERR, "fund-path: missing test classes: " . implode(", ", $missing) . "\n");
    exit(1);
}
' "$report" "${classes[@]}"
