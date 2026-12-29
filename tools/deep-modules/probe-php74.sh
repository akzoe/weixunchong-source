#!/usr/bin/env bash
# Prove every deep-module gate direction under the pinned PHP 7.4.33 runtime.
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
IMAGE="${WXC_PHP74_CI_IMAGE:-weixunchong/php74-ci:7.4.33-v1}"
PHP74_BIN="${WXC_PHP74_BIN:-}"
APP_INTERNAL_PROBE="$ROOT/config/deep-modules-internal-probe.php"
TEST_INTERNAL_PROBE="$ROOT/tests/DeepModulesInternalProbe.php"
TEST_FIXTURE_PROBE="$ROOT/tests/DeepModulesTestFixtureProbe.php"
PRODUCTION_TEST_PROBE="$ROOT/core/modules/PaymentOperations/DeepModulesTestInversionProbe.php"
CYCLE_A_DIR="$ROOT/core/modules/DeepModulesProbeCycleA"
CYCLE_B_DIR="$ROOT/core/modules/DeepModulesProbeCycleB"
CYCLE_A_FILE="$CYCLE_A_DIR/DeepModulesProbeCycleA.php"
CYCLE_B_FILE="$CYCLE_B_DIR/DeepModulesProbeCycleB.php"

cleanup() {
    rm -f -- \
        "$APP_INTERNAL_PROBE" \
        "$TEST_INTERNAL_PROBE" \
        "$TEST_FIXTURE_PROBE" \
        "$PRODUCTION_TEST_PROBE" \
        "$CYCLE_A_FILE" \
        "$CYCLE_B_FILE"
    rmdir "$CYCLE_A_DIR" "$CYCLE_B_DIR" 2>/dev/null || true
}

for probe_path in \
    "$APP_INTERNAL_PROBE" \
    "$TEST_INTERNAL_PROBE" \
    "$TEST_FIXTURE_PROBE" \
    "$PRODUCTION_TEST_PROBE" \
    "$CYCLE_A_DIR" \
    "$CYCLE_B_DIR"
do
    if [ -e "$probe_path" ]; then
        echo "deep-modules-probe: refusing to overwrite $probe_path" >&2
        exit 2
    fi
done
trap cleanup EXIT HUP INT TERM

[ -f "$ROOT/composer.phar" ] && [ -f "$ROOT/vendor/autoload.php" ] || {
    echo "deep-modules-probe: Composer and root development dependencies are required" >&2
    exit 2
}

if [ -n "$PHP74_BIN" ]; then
    [ -x "$PHP74_BIN" ] || {
        echo "deep-modules-probe: WXC_PHP74_BIN must be an executable path" >&2
        exit 2
    }
    [ "$("$PHP74_BIN" -r 'echo PHP_VERSION;')" = "7.4.33" ] || {
        echo "deep-modules-probe: WXC_PHP74_BIN must run PHP 7.4.33" >&2
        exit 2
    }
else
    command -v docker >/dev/null 2>&1 || {
        echo "deep-modules-probe: Docker is required" >&2
        exit 2
    }
    docker info >/dev/null 2>&1 || {
        echo "deep-modules-probe: Docker daemon is not available" >&2
        exit 2
    }
    docker build --tag "$IMAGE" "$ROOT/tools/docker/php74" >/dev/null
fi

run_php74() {
    if [ -n "$PHP74_BIN" ]; then
        [ "${1:-}" = "php" ] || {
            echo "deep-modules-probe: local runtime only accepts PHP commands" >&2
            return 2
        }
        shift
        "$PHP74_BIN" "$@"
        return
    fi

    docker run --rm \
        --user "$(id -u):$(id -g)" \
        --network none \
        --env HOME=/tmp/home \
        --env COMPOSER_HOME=/tmp/composer \
        --env COMPOSER_CACHE_DIR=/tmp/composer-cache \
        --volume "$ROOT:/workspace" \
        --workdir /workspace \
        "$IMAGE" \
        bash -euo pipefail -c '
            mkdir -p "$HOME"
            git config --global --add safe.directory /workspace
            test "$(php -r "echo PHP_VERSION;")" = "7.4.33"
            exec "$@"
        ' bash "$@"
}

expect_exit() {
    local label="$1"
    local expected="$2"
    shift 2

    echo "deep-modules-probe: $label (expect $expected)"
    set +e
    run_php74 "$@"
    local actual=$?
    set -e
    echo "deep-modules-probe: $label exit=$actual"
    if [ "$actual" -ne "$expected" ]; then
        echo "deep-modules-probe: expected $expected, got $actual" >&2
        exit 1
    fi
}

expect_exit "clean combined gate before probes" 0 php composer.phar deep-modules

cat > "$APP_INTERNAL_PROBE" <<'PHP'
<?php

return \ChannelLogger::class;
PHP
expect_exit "application to module implementation" 1 php composer.phar deep-modules:boundaries
rm -f -- "$APP_INTERNAL_PROBE"
expect_exit "application boundary restored" 0 php composer.phar deep-modules:boundaries

cat > "$TEST_INTERNAL_PROBE" <<'PHP'
<?php

final class DeepModulesInternalProbe
{
    public function implementationClass(): string
    {
        return \ChannelLogger::class;
    }
}
PHP
expect_exit "test to module implementation" 1 php composer.phar deep-modules:boundaries
rm -f -- "$TEST_INTERNAL_PROBE"
expect_exit "test boundary restored" 0 php composer.phar deep-modules:boundaries

cat > "$TEST_FIXTURE_PROBE" <<'PHP'
<?php

final class DeepModulesTestFixtureProbe
{
}
PHP
cat > "$PRODUCTION_TEST_PROBE" <<'PHP'
<?php

return \DeepModulesTestFixtureProbe::class;
PHP
expect_exit "production to test class" 1 php composer.phar deep-modules:boundaries
rm -f -- "$TEST_FIXTURE_PROBE" "$PRODUCTION_TEST_PROBE"
expect_exit "production to test class restored" 0 php composer.phar deep-modules:boundaries

cat > "$TEST_FIXTURE_PROBE" <<'PHP'
<?php

function deep_modules_test_fixture_probe(): string
{
    return 'test-only';
}
PHP
cat > "$PRODUCTION_TEST_PROBE" <<'PHP'
<?php

return deep_modules_test_fixture_probe();
PHP
expect_exit "production to test function" 1 php composer.phar deep-modules:boundaries
rm -f -- "$TEST_FIXTURE_PROBE" "$PRODUCTION_TEST_PROBE"
expect_exit "production to test function restored" 0 php composer.phar deep-modules:boundaries

cat > "$TEST_FIXTURE_PROBE" <<'PHP'
<?php

const DEEP_MODULES_TEST_FIXTURE_PROBE = 'test-only';
PHP
cat > "$PRODUCTION_TEST_PROBE" <<'PHP'
<?php

return DEEP_MODULES_TEST_FIXTURE_PROBE;
PHP
expect_exit "production to test constant" 1 php composer.phar deep-modules:boundaries
rm -f -- "$TEST_FIXTURE_PROBE" "$PRODUCTION_TEST_PROBE"
expect_exit "production to test constant restored" 0 php composer.phar deep-modules:boundaries

cat > "$TEST_FIXTURE_PROBE" <<'PHP'
<?php

return 'test-only';
PHP
cat > "$PRODUCTION_TEST_PROBE" <<'PHP'
<?php

return require dirname(__DIR__, 3) . '/tests/DeepModulesTestFixtureProbe.php';
PHP
expect_exit "production includes test" 1 php composer.phar deep-modules:boundaries
rm -f -- "$TEST_FIXTURE_PROBE" "$PRODUCTION_TEST_PROBE"
expect_exit "production includes test restored" 0 php composer.phar deep-modules:boundaries

mkdir "$CYCLE_A_DIR" "$CYCLE_B_DIR"
cat > "$CYCLE_A_FILE" <<'PHP'
<?php

final class DeepModulesProbeCycleA
{
    public function next(): DeepModulesProbeCycleB
    {
        return new DeepModulesProbeCycleB();
    }
}
PHP
cat > "$CYCLE_B_FILE" <<'PHP'
<?php

final class DeepModulesProbeCycleB
{
    public function next(): DeepModulesProbeCycleA
    {
        return new DeepModulesProbeCycleA();
    }
}
PHP
expect_exit "A to B to A cycle" 1 php composer.phar deep-modules:cycles
rm -f -- "$CYCLE_A_FILE" "$CYCLE_B_FILE"
rmdir "$CYCLE_A_DIR" "$CYCLE_B_DIR"
expect_exit "cycle restored" 0 php composer.phar deep-modules:cycles

expect_exit "boundary modules-root escape" 2 \
    php tools/deep-modules/check-module-boundaries.php --modules-root=..
expect_exit "cycle modules-root escape" 2 \
    php tools/deep-modules/check-module-cycles.php --modules-root=..

expect_exit "clean combined gate after probes" 0 php composer.phar deep-modules

for probe_path in \
    "$APP_INTERNAL_PROBE" \
    "$TEST_INTERNAL_PROBE" \
    "$TEST_FIXTURE_PROBE" \
    "$PRODUCTION_TEST_PROBE" \
    "$CYCLE_A_DIR" \
    "$CYCLE_B_DIR"
do
    if [ -e "$probe_path" ]; then
        echo "deep-modules-probe: probe residue remains at $probe_path" >&2
        exit 1
    fi
done
if find "$ROOT" -maxdepth 1 -name '.deptrac.deep-modules.*' -print -quit | grep -q .; then
    echo "deep-modules-probe: temporary Deptrac config remains" >&2
    exit 1
fi

echo "deep-modules-probe: all PHP 7.4.33 pass/fail/pass probes passed"
