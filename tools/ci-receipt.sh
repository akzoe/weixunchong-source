#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
ACTION="${1:-}"
RECEIPT="${WXC_CI_RECEIPT:-$ROOT/tmp/release-ci.receipt}"
MAX_AGE="${WXC_CI_RECEIPT_MAX_AGE_SECONDS:-1800}"
RECEIPT_VERSION="2"
RECEIPT_PROFILE="release-v2"

receipt_value() {
    local key="$1"
    awk -F= -v key="$key" '
        $1 == key {
            count++
            sub(/^[^=]*=/, "")
            value=$0
        }
        END {
            if (count != 1) exit 1
            print value
        }
    ' "$RECEIPT"
}

git_state() {
    HEAD_SHA="$(git rev-parse HEAD 2>/dev/null)" || return 1
    TREE_SHA="$(git rev-parse 'HEAD^{tree}' 2>/dev/null)" || return 1
    LOCK_SHA="$(git hash-object composer.lock 2>/dev/null)" || return 1
}

is_clean() {
    local status
    status="$(git status --porcelain --untracked-files=normal 2>/dev/null)" || return 1
    [ -z "$status" ]
}

write_receipt() {
    if [ "${WXC_RELEASE_VERIFIED:-0}" != "1" ]; then
        rm -f "$RECEIPT"
        echo "ci-receipt: refusing write without completed release verification" >&2
        return 1
    fi
    if ! git_state || ! is_clean; then
        rm -f "$RECEIPT"
        echo "ci-receipt: not recorded because the Git worktree is not an exact clean commit" >&2
        return 1
    fi

    local temporary="${RECEIPT}.tmp.$$"
    mkdir -p "$(dirname "$RECEIPT")"
    umask 077
    {
        printf 'version=%s\n' "$RECEIPT_VERSION"
        printf 'profile=%s\n' "$RECEIPT_PROFILE"
        printf 'head=%s\n' "$HEAD_SHA"
        printf 'tree=%s\n' "$TREE_SHA"
        printf 'composer_lock=%s\n' "$LOCK_SHA"
        printf 'created_at=%s\n' "$(date +%s)"
    } > "$temporary"
    mv "$temporary" "$RECEIPT"
    echo "ci-receipt: recorded ${HEAD_SHA}"
}

verify_receipt() {
    case "$MAX_AGE" in
        ''|*[!0-9]*) return 1 ;;
    esac
    [ -f "$RECEIPT" ] || return 1
    git_state && is_clean || return 1

    local version profile head tree lock created now age
    version="$(receipt_value version)" || return 1
    profile="$(receipt_value profile)" || return 1
    head="$(receipt_value head)" || return 1
    tree="$(receipt_value tree)" || return 1
    lock="$(receipt_value composer_lock)" || return 1
    created="$(receipt_value created_at)" || return 1
    case "$created" in
        ''|*[!0-9]*) return 1 ;;
    esac

    now="$(date +%s)"
    age=$((now - created))
    [ "$version" = "$RECEIPT_VERSION" ] || return 1
    [ "$profile" = "$RECEIPT_PROFILE" ] || return 1
    [ "$head" = "$HEAD_SHA" ] || return 1
    [ "$tree" = "$TREE_SHA" ] || return 1
    [ "$lock" = "$LOCK_SHA" ] || return 1
    [ "$age" -ge 0 ] && [ "$age" -le "$MAX_AGE" ] || return 1
}

cd "$ROOT"
case "$ACTION" in
    write) write_receipt ;;
    verify) verify_receipt ;;
    *) echo "Usage: $0 write|verify" >&2; exit 2 ;;
esac
