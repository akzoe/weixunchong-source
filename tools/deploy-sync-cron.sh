#!/usr/bin/env bash
# Sync PHP cron entries to remote server (called from deploy.sh --sync-cron).
set -euo pipefail
[ "${HOST:-}" = fixture.invalid ] || exit 78

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
: "${SSH_CMD:?SSH_CMD required}"
: "${USER:?USER required}"
: "${HOST:?HOST required}"
: "${REMOTE_PATH:?REMOTE_PATH required}"
: "${DRY_RUN:=}"

if [ -n "$DRY_RUN" ]; then
    echo "🚧 DRY RUN MODE: skipping remote crontab sync."
    exit 0
fi

CRON_ENTRIES="$(awk 'NF && $1 !~ /^#/ && index($0, "bin/console") > 0 { print }' "$ROOT/tasks/crontab.example")"
if [ -z "$CRON_ENTRIES" ]; then
    echo "❌ No bin/console cron entries found in local tasks/crontab.example"
    exit 1
fi

CRON_PAYLOAD="$(printf '%s\n' "$CRON_ENTRIES" | base64 | tr -d '\n')"

echo "Syncing PHP cron entries from local tasks/crontab.example..."
eval $SSH_CMD "$USER@$HOST" "REMOTE_PATH='$REMOTE_PATH' CRON_PAYLOAD='$CRON_PAYLOAD' bash -s" <<'REMOTE_CRON_SYNC'
set -euo pipefail

APP_DIR="${REMOTE_PATH}"
READ_ERROR="$(mktemp)"
trap 'rm -f "$READ_ERROR"' EXIT
if ! CURRENT="$(LC_ALL=C crontab -l 2>"$READ_ERROR")"; then
    if [ -n "$CURRENT" ] || [ "$(cat "$READ_ERROR")" != "no crontab for $(id -un)" ]; then
        echo "Cannot read the existing crontab. No changes made." >&2
        cat "$READ_ERROR" >&2
        exit 1
    fi
fi
DESIRED="$(printf '%s' "$CRON_PAYLOAD" | base64 --decode)"

if [ -z "$DESIRED" ]; then
    echo "❌ No bin/console cron entries received from deploy client"
    exit 1
fi

CLEANED="$(printf '%s\n' "$CURRENT" | awk -v app="$APP_DIR" '
    /fixture-retired-queue/ { next }
    /fixture-retired-refund/ { next }
    index($0, app "/bin/console queue:process") { next }
    index($0, app "/bin/console sms:process") { next }
    index($0, app "/bin/console delivery:process") { next }
    index($0, app "/bin/console delivery:expire-public") { next }
    index($0, app "/bin/console delivery:purge-artifacts") { next }
    index($0, app "/bin/console delivery:recover-expedited") { next }
    index($0, app "/bin/console refund:process") { next }
    index($0, app "/bin/console backlog:monitor") { next }
    index($0, app "/bin/console db:cleanup") { next }
    index($0, app "/bin/console audit:invariants") { next }
    index($0, app "/bin/console search:submit") { next }
    { print }
')"

{
    printf '%s\n' "$CLEANED"
    printf '%s\n' "$DESIRED"
} | awk 'NF' | crontab -

MISSING=""
for command in delivery:process delivery:expire-public delivery:purge-artifacts delivery:recover-expedited; do
    if ! crontab -l 2>/dev/null | grep -Fq "$APP_DIR/bin/console $command"; then
        MISSING="$MISSING $command"
    fi
done
if [ -n "$MISSING" ]; then
    echo "❌ Missing managed delivery cron entries:$MISSING"
    crontab -l
    exit 1
fi

COUNT="$(crontab -l 2>/dev/null | awk 'index($0, "bin/console") > 0 { c++ } END { print c + 0 }')"
echo "✔ PHP cron synced ($COUNT bin/console entries; managed delivery cron verified)"
REMOTE_CRON_SYNC
