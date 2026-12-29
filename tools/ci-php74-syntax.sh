#!/usr/bin/env bash
# Lint every PHP file in the deployment payload with PHP 7.4.
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
PHP_BIN="${PHP_BIN:-php}"
LIST_ONLY="${1:-}"

cd "$ROOT"

# These Composer packages declare PHP 7 support while shipping PHP 8-only
# conditional sources. Symfony polyfill bootstrap80.php is selected only on
# PHP 8, and Attribute classes are autoloaded only when that runtime feature
# exists. Keep them in the deployment payload; only downgrade a PHP 7 parser
# rejection after it matches this allowlist, so parse-compatible files and all
# other vendor/application sources still receive the normal lint verdict.
# PHP 7 autoload smoke must still run: php bin/console list
is_php8_conditional_vendor_source() {
    case "$1" in
        vendor/symfony/polyfill-*/bootstrap80.php|vendor/symfony/*/Attribute/*.php)
            return 0
            ;;
        *)
            return 1
            ;;
    esac
}

if [ "$LIST_ONLY" != "--list" ] && ! command -v "$PHP_BIN" >/dev/null 2>&1; then
    echo "ci-php74-syntax: PHP binary not found: $PHP_BIN" >&2
    exit 1
fi
if ! command -v rsync >/dev/null 2>&1; then
    echo "ci-php74-syntax: rsync is required to resolve the deployment payload" >&2
    exit 1
fi

if [ "$LIST_ONLY" != "--list" ]; then
    version="$("$PHP_BIN" -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION.".".PHP_RELEASE_VERSION;')"
    major="$("$PHP_BIN" -r 'echo PHP_MAJOR_VERSION;')"
    minor="$("$PHP_BIN" -r 'echo PHP_MINOR_VERSION;')"

    if [ "$major" != "7" ] || [ "$minor" != "4" ]; then
        echo "ci-php74-syntax: expected PHP 7.4.x, got PHP $version" >&2
        exit 1
    fi

    echo "ci-php74-syntax: using PHP $version"
fi

fail=0
deployment_php_files=0
linted_php_files=0
skipped_conditional_sources=0
while IFS= read -r file; do
    case "$file" in
        *.php)
            deployment_php_files=$((deployment_php_files + 1))
            if [ "$LIST_ONLY" = "--list" ]; then
                printf '%s\n' "$file"
            elif "$PHP_BIN" -l "$ROOT/$file" >/dev/null 2>&1; then
                linted_php_files=$((linted_php_files + 1))
            elif is_php8_conditional_vendor_source "$file"; then
                skipped_conditional_sources=$((skipped_conditional_sources + 1))
                echo "ci-php74-syntax: skipping conditional PHP 8 source: $file"
            else
                linted_php_files=$((linted_php_files + 1))
                echo "Syntax error: $file" >&2
                "$PHP_BIN" -l "$ROOT/$file" >&2 || true
                fail=1
            fi
            ;;
    esac
done < <(
    rsync -an \
        --ignore-times \
        --exclude-from='.deployignore' \
        --out-format=%n \
        ./ "$ROOT/tmp/php74-payload/" \
        | LC_ALL=C sort
)

if [ "$deployment_php_files" -eq 0 ]; then
    echo "ci-php74-syntax: deployment payload contains no PHP files" >&2
    exit 1
fi
if [ "$LIST_ONLY" = "--list" ]; then
    exit 0
fi
if [ "$fail" -ne 0 ]; then
    echo "ci-php74-syntax: failed ($linted_php_files linted, $skipped_conditional_sources conditional sources skipped, $deployment_php_files deployment PHP files)" >&2
    exit 1
fi

echo "ci-php74-syntax: OK ($linted_php_files linted, $skipped_conditional_sources conditional sources skipped, $deployment_php_files deployment PHP files)"
