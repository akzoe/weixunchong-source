#!/usr/bin/env bash
# Verify the exact deployment payload with an isolated PHP 7.4.33 runtime.
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
IMAGE="${WXC_PHP74_CI_IMAGE:-weixunchong/php74-ci:7.4.33-v1}"

command -v docker >/dev/null 2>&1 || {
    echo "ci-php74-docker: Docker is required" >&2
    exit 1
}
command -v rsync >/dev/null 2>&1 || {
    echo "ci-php74-docker: host rsync is required" >&2
    exit 1
}
docker info >/dev/null 2>&1 || {
    echo "ci-php74-docker: Docker daemon is not available" >&2
    exit 1
}
[ -f "$ROOT/composer.phar" ] || {
    echo "ci-php74-docker: composer.phar is required" >&2
    exit 1
}

# Docker bind-mounts the workspace into the PHP 7.4 container. The default
# $TMPDIR (/var/folders on macOS, /tmp on Linux) is NOT shared into the Colima
# VM, so a mount from there appears empty in the container and composer.phar is
# missing. Default the temp root to the repo-local tmp/ (excluded by
# .deployignore, and under $HOME which Colima mounts via virtiofs); override
# with WXC_PHP74_CI_TMPDIR on runners where a different shared dir is required.
CI_TMPDIR="${WXC_PHP74_CI_TMPDIR:-$ROOT/tmp}"
mkdir -p "$CI_TMPDIR"
TEMP_ROOT="$(mktemp -d "$CI_TMPDIR/wxc-php74-ci.XXXXXX")"
WORKSPACE="$TEMP_ROOT/workspace"

cleanup() {
    chmod -R u+w "$TEMP_ROOT" 2>/dev/null || true
    rm -rf -- "$TEMP_ROOT"
}
trap cleanup EXIT

mkdir -p "$WORKSPACE/tools" "$WORKSPACE/tests/unit" "$WORKSPACE/tests/support"
rsync -a --delete \
    --exclude='/vendor/' \
    --exclude-from="$ROOT/.deployignore" \
    "$ROOT/" "$WORKSPACE/"
cp "$ROOT/composer.json" "$ROOT/composer.lock" "$ROOT/composer.phar" "$ROOT/.deployignore" "$WORKSPACE/"
cp "$ROOT/tools/ci-php74-syntax.sh" "$ROOT/tools/assert-posix-mkdir-0775.php" "$WORKSPACE/tools/"
cp "$ROOT/tests/unit/ArchitectureGuardTest.php" "$WORKSPACE/tests/unit/"
cp "$ROOT/tests/support/ArchitectureFinding.php" "$WORKSPACE/tests/support/"

echo "ci-php74-docker: building pinned PHP 7.4.33 verifier"
docker build --tag "$IMAGE" "$ROOT/tools/docker/php74"

echo "ci-php74-docker: installing locked production dependencies"
docker run --rm \
    --user "$(id -u):$(id -g)" \
    --env COMPOSER_HOME=/tmp/composer \
    --env COMPOSER_CACHE_DIR=/tmp/composer-cache \
    --volume "$WORKSPACE:/workspace" \
    --workdir /workspace \
    "$IMAGE" \
    bash -euo pipefail -c '
        php composer.phar install --no-dev --no-interaction --prefer-dist --optimize-autoloader
        PHP_BIN=php bash tools/ci-php74-syntax.sh
        php -l tests/support/ArchitectureFinding.php
        php -l tests/unit/ArchitectureGuardTest.php
        php -l tools/assert-posix-mkdir-0775.php
        WXC_POSIX_MKDIR_ROOT=/tmp php tools/assert-posix-mkdir-0775.php
        php bin/console list >/dev/null
    '

echo "ci-php74-docker: PHP 7.4.33 deployment verification passed"
