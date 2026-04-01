#!/usr/bin/env bash
#
# Run Lighthouse and/or axe-core accessibility audits locally.
#
# Usage:
#   ./scripts/run-a11y-local.sh              # Run both Lighthouse and axe-core
#   ./scripts/run-a11y-local.sh lighthouse   # Lighthouse only
#   ./scripts/run-a11y-local.sh axe          # axe-core only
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

cd "$PROJECT_DIR"

# Check node_modules
if [ ! -d "node_modules" ]; then
    echo "Installing Node dependencies..."
    npm install
fi

# Start PHP dev server on a dedicated port using the existing dev database
echo "Starting PHP server on port $PORT..."
php -S "localhost:$PORT" dev_router.php > /tmp/lsapp-lighthouse.log 2>&1 &
PHP_PID=$!

# Ensure cleanup on exit
cleanup() {
    echo "Stopping PHP server (PID $PHP_PID)..."
    kill "$PHP_PID" 2>/dev/null || true
}
trap cleanup EXIT

# Wait for server
sleep 2
HTTP_CODE=$(curl -sL -o /dev/null -w "%{http_code}" "http://localhost:$PORT/lsapp/" 2>/dev/null || echo "000")
if [ "$HTTP_CODE" != "200" ]; then
    echo "Server failed to start (HTTP $HTTP_CODE). Log:"
    cat /tmp/lsapp-lighthouse.log
    exit 1
fi
echo "Server running (HTTP $HTTP_CODE)"

export LIGHTHOUSE_BASE_URL="http://localhost:$PORT"
export LIGHTHOUSE_BASE_PATH="/lsapp"
export LIGHTHOUSE_A11Y_THRESHOLD=100

EXIT_CODE=0

if [ "$MODE" = "both" ] || [ "$MODE" = "lighthouse" ]; then
    echo ""
    echo "=== Running Lighthouse ==="
    npm run lighthouse || EXIT_CODE=1
fi

if [ "$MODE" = "both" ] || [ "$MODE" = "axe" ]; then
    echo ""
    echo "=== Running axe-core ==="
    npm run axe || EXIT_CODE=1
fi

exit $EXIT_CODE
