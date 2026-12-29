#!/usr/bin/env bash
# Keep release verification on the canonical PHP 7.4.33 runtime.
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
PHP74="$ROOT/tools/php74-exec.sh"

VERSION="$("$PHP74" -r 'echo PHP_VERSION;')"
MAJOR="$("$PHP74" -r 'echo PHP_MAJOR_VERSION;')"
MINOR="$("$PHP74" -r 'echo PHP_MINOR_VERSION;')"

if [ "$MAJOR" != "7" ] || [ "$MINOR" != "4" ]; then
    echo "ci-php74-runtime: expected PHP 7.4.x, got PHP $VERSION" >&2
    exit 1
fi

echo "ci-php74-runtime: using PHP $VERSION"
