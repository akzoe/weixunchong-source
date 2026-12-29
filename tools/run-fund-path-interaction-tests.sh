#!/usr/bin/env bash
#
# tools/run-fund-path-interaction-tests.sh
#
# Canonical admin/browser fund-path interaction subset (health deep links,
# refund second-password dialog). Requires dev server + seeded fixtures.
#
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

EVIDENCE_DIR="${WXC_ADMIN_EVIDENCE_DIR:-tmp/fund-path-interaction}"
export WXC_ADMIN_EVIDENCE_DIR="$EVIDENCE_DIR"
mkdir -p "$EVIDENCE_DIR"

echo "[fund-path:interaction] evidence -> $EVIDENCE_DIR"

bash tools/run-interaction-e2e.sh 2>&1 | tee "$EVIDENCE_DIR/interaction-e2e.log"
exit "${PIPESTATUS[0]}"
