#!/usr/bin/env bash
# Remote post-rsync cleanup (runs on server via deploy.sh).
exit 78  # Disabled in the source snapshot.
set -euo pipefail

REMOTE_PATH="${REMOTE_PATH:?REMOTE_PATH required}"

# A previously deployed file may be owned by the sender's macOS UID (not root).
# Normalize ownership within the app tree after rsync, preserving file modes.
chown -R www:www "$REMOTE_PATH"
rm -rf "$REMOTE_PATH/tasks"
rm -f "$REMOTE_PATH/ambition-state.json" "$REMOTE_PATH/audit-report.md" "$REMOTE_PATH/findings.json"
# The root PHPUnit result cache was historically rsynced. Remove only this known
# disposable test artifact; do not touch production runtime caches or data.
rm -f "$REMOTE_PATH/.phpunit.result.cache"

for rel in vendor/phpunit vendor/phpstan vendor/bin/phpunit vendor/bin/phpstan; do
    if [ -e "$REMOTE_PATH/$rel" ] || [ -L "$REMOTE_PATH/$rel" ]; then
        echo "Development dependency remains in production payload: $rel" >&2
        exit 1
    fi
done

for prune_name in weui-remote-prune.paths; do
    PRUNE_LIST="$REMOTE_PATH/deploy/$prune_name"
    if [ -f "$PRUNE_LIST" ]; then
        echo "Removing excluded unsafe ${prune_name%-remote-prune.paths} demo/tooling artifacts from remote app tree..."
        while IFS= read -r rel || [ -n "$rel" ]; do
            case "$rel" in
                ''|'#'*) continue ;;
            esac
            target="$REMOTE_PATH/$rel"
            if [ -e "$target" ]; then
                rm -rf "$target"
            fi
        done < "$PRUNE_LIST"
    fi
done

LEGACY_LIST="$REMOTE_PATH/deploy/legacy-remote-dirs.txt"
if [ -f "$LEGACY_LIST" ]; then
    while IFS= read -r dir || [ -n "$dir" ]; do
        case "$dir" in
            ''|'#'*) continue ;;
        esac
        if [ -d "$REMOTE_PATH/$dir" ]; then
            rm -rf "$REMOTE_PATH/$dir"
            echo "  removed $dir"
        fi
    done < "$LEGACY_LIST"
fi
