#!/usr/bin/env bash
#
# Run Lighthouse and/or axe-core accessibility audits locally.
#
# Usage:
#   ./scripts/run-a11y-local.sh                                       # Run all, all pages
#   ./scripts/run-a11y-local.sh lighthouse                            # Lighthouse only
#   ./scripts/run-a11y-local.sh axe                                   # axe-core only
#   ./scripts/run-a11y-local.sh keyboard                              # keyboard/focus only
#   ./scripts/run-a11y-local.sh pa11y                                 # Pa11y (2nd engine, advisory)
#   ./scripts/run-a11y-local.sh axe --pages "Dashboard,Course View"   # Targeted pages
#   ./scripts/run-a11y-local.sh both --pages "course.php"             # Filter by path
#
# "both" runs lighthouse + axe + keyboard + pa11y. axe is the gate; the keyboard
# harness drives Tab/Enter/Escape for focus management (what axe can't see); Pa11y
# is an advisory second engine (HTML CodeSniffer — a different ruleset from axe).
#
# Prerequisites:
#   npm install  (installs lighthouse, chrome-launcher, @axe-core/playwright, playwright)
#   npx playwright install chromium  (for axe-core)
#

set -e

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
PROJECT_DIR="$(dirname "$SCRIPT_DIR")"
PORT=8399
MODE="${1:-both}"
# Remaining args (e.g. --pages "Dashboard,Course View") are forwarded to audit scripts
shift 2>/dev/null || true
EXTRA_ARGS="$*"

cd "$PROJECT_DIR"

# Check node_modules
if [ ! -d "node_modules" ]; then
    echo "Installing Node dependencies..."
    npm install
fi

# Seed dedicated audit databases so local runs match CI coverage.
php scripts/seed-lighthouse-data.php

# Start PHP dev server on a dedicated port using the seeded audit databases
echo "Starting PHP server on port $PORT..."
DATABASE_PATH="$PROJECT_DIR/storage/test_course_management.db" \
NEWSLETTER_DB_PATH="$PROJECT_DIR/storage/test_newsletters.db" \
CONTENT_INVENTORY_DB_PATH="$PROJECT_DIR/storage/test_content_inventory.db" \
SURVEYS_DB_PATH="$PROJECT_DIR/storage/test_surveys.db" \
LSAPP_A11Y_TEST_MODE=1 \
APP_BASE_PATH="" \
php -S "localhost:$PORT" scripts/ci_router.php > /tmp/lsapp-lighthouse.log 2>&1 &
PHP_PID=$!

# Ensure cleanup on exit
cleanup() {
    echo "Stopping PHP server (PID $PHP_PID)..."
    kill "$PHP_PID" 2>/dev/null || true
}
trap cleanup EXIT

# Wait for server
sleep 2
HTTP_CODE=$(curl -sL -o /dev/null -w "%{http_code}" "http://localhost:$PORT/" 2>/dev/null || echo "000")
if [ "$HTTP_CODE" != "200" ]; then
    echo "Server failed to start (HTTP $HTTP_CODE). Log:"
    cat /tmp/lsapp-lighthouse.log
    exit 1
fi
echo "Server running (HTTP $HTTP_CODE)"

export LIGHTHOUSE_BASE_URL="http://localhost:$PORT"
export LIGHTHOUSE_BASE_PATH=""
export LIGHTHOUSE_A11Y_THRESHOLD=100
export AXE_BASE_URL="http://localhost:$PORT"
export AXE_BASE_PATH=""

EXIT_CODE=0

if [ "$MODE" = "both" ] || [ "$MODE" = "lighthouse" ]; then
    echo ""
    echo "=== Running Lighthouse ==="
    npm run lighthouse -- $EXTRA_ARGS || EXIT_CODE=1
fi

if [ "$MODE" = "both" ] || [ "$MODE" = "axe" ]; then
    echo ""
    echo "=== Running axe-core ==="
    npm run axe -- $EXTRA_ARGS || EXIT_CODE=1
fi

if [ "$MODE" = "both" ] || [ "$MODE" = "keyboard" ]; then
    echo ""
    echo "=== Running keyboard/focus audit ==="
    # The keyboard harness uses its own representative page set (it cannot take a
    # --pages filter), so only run it for unfiltered "both"/"keyboard" invocations.
    if [ -z "$EXTRA_ARGS" ]; then
        npm run keyboard || EXIT_CODE=1
    else
        echo "(skipped: keyboard audit has a fixed page set and ignores --pages)"
    fi
fi

if [ "$MODE" = "both" ] || [ "$MODE" = "pa11y" ]; then
    echo ""
    echo "=== Running Pa11y (second engine, advisory) ==="
    # Advisory: HTML CodeSniffer is a different ruleset from axe; it reports for
    # triage and does not gate (PA11Y_GATING unset). Does not affect EXIT_CODE.
    npm run pa11y -- $EXTRA_ARGS || true
fi

exit $EXIT_CODE
