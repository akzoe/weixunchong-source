#!/usr/bin/env bash
set -euo pipefail

PROJECT_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$PROJECT_ROOT"
PHPUNIT_ROOT="tools/phpunit"
PHPUNIT_BIN="$PHPUNIT_ROOT/vendor/bin/phpunit"
PHP74="$PROJECT_ROOT/tools/php74-exec.sh"

if [ -f composer.phar ]; then
    COMPOSER_BIN="$PHP74 composer.phar"
elif command -v composer >/dev/null 2>&1; then
    COMPOSER_BIN="$PHP74 $(command -v composer)"
else
    echo "run-phpunit: composer.phar or composer is required" >&2
    exit 1
fi

if [ ! -x "$PHPUNIT_BIN" ]; then
    $COMPOSER_BIN install --working-dir="$PHPUNIT_ROOT" --no-interaction --no-progress
fi

# 应用类经根 vendor/autoload 加载；worktree 里 vendor 缺席会让全量单测
# 以数百个 "Class not found" 噪声失败淹没真实信号——先拦在源头。
if [ ! -f vendor/autoload.php ]; then
    echo "run-phpunit: vendor/autoload.php 缺失——先 composer install（worktree 需各装各的）" >&2
    exit 1
fi

# PHP 7.4 CI image has no Node. Host Node runs JS behavior tests before Docker PHPUnit.
run_js_behavior_tests_if_needed() {
    if [ "${WXC_SKIP_HOST_JS_VM:-0}" = "1" ]; then
        return 0
    fi
    local args=" $* "
    if [[ "$args" == *" --testsuite integration"* || "$args" == *"--testsuite=integration"* ]]; then
        return 0
    fi
    if [[ "${WXC_REQUIRE_HOST_JS_VM:-0}" != 1 && "$args" != *"HomeInteraction"* ]] \
        && [[ "$args" == *" --filter "* || "$args" == *"--filter="* ]]; then
        return 0
    fi
    if ! command -v node >/dev/null 2>&1; then
        echo "run-phpunit: node is required for JavaScript behavior tests" >&2
        exit 1
    fi
    PHOTO_UPLOADER_JS="$PROJECT_ROOT/assets/js/components/photo-uploader.js" \
        node "$PROJECT_ROOT/tests/unit/photo-uploader-behavior.js"
    PHOTO_PREVIEW_JS="$PROJECT_ROOT/assets/js/components/photo-preview.js" \
        node "$PROJECT_ROOT/tests/unit/photo-preview-lifecycle.js"
    PUBLISH_CITY_PICKER_JS="$PROJECT_ROOT/assets/js/pages/publish-city-picker.js" \
        node "$PROJECT_ROOT/tests/unit/publish-city-picker-behavior.js"
    node "$PROJECT_ROOT/tests/unit/csrf-interceptor-behavior.js"
    node --test "$PROJECT_ROOT"/tests/unit/*.behavior.test.js
    node "$PROJECT_ROOT/tests/e2e/run-all.preflight.test.js"
}

run_js_behavior_tests_if_needed "$@"

exec "$PHP74" "$PHPUNIT_BIN" "$@"
