#!/bin/bash

# Capture screenshots using fake test data.
# Seeds a separate test database, starts the dev server against it,
# runs the Playwright capture, then stops the server.
# Your real database is never touched.

set -e

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
PROJECT_DIR="$(dirname "$SCRIPT_DIR")"
PORT="${SCREENSHOT_PORT:-8399}"
TEST_DB="$PROJECT_DIR/storage/test_course_management.db"
TEST_CI_DB="$PROJECT_DIR/storage/test_content_inventory.db"

echo "=== Screenshot Capture ==="
echo ""

# Step 1: Seed test database
echo "Seeding test database..."
php "$SCRIPT_DIR/seed-lighthouse-data.php"
echo ""

# Step 2: Start dev server with test database
echo "Starting dev server on port $PORT..."
SERVER_LOG="${TMPDIR:-/tmp}/screenshot-server.log"
DATABASE_PATH="$TEST_DB" \
CONTENT_INVENTORY_DB_PATH="$TEST_CI_DB" \
DEV_USER="lighthouse-user" \
php -S "localhost:$PORT" "$PROJECT_DIR/dev_router.php" > "$SERVER_LOG" 2>&1 &
SERVER_PID=$!
sleep 2

# Verify server started
if ! kill -0 $SERVER_PID 2>/dev/null; then
    echo "ERROR: Server failed to start"
    exit 1
fi

echo "Server running (PID $SERVER_PID)"

# Step 3: Capture screenshots. The || keeps set -e from aborting here on
# failure — cleanup and the server-log dump below must still run.
echo ""
RESULT=0
SCREENSHOT_BASE_URL="http://localhost:$PORT/lsapp" node "$SCRIPT_DIR/capture-screenshots.js" || RESULT=$?

# Step 4: Stop server. kill/wait report nonzero for a SIGTERM'd child; without
# the || true guards, set -e turns a clean shutdown into exit code 143.
echo ""
echo "Stopping server..."
kill $SERVER_PID 2>/dev/null || true
wait $SERVER_PID 2>/dev/null || true

# Step 5: Clean up test databases
rm -f "$TEST_DB" "$TEST_CI_DB"
echo "Cleaned up test databases"

if [ $RESULT -ne 0 ]; then
    echo ""
    echo "Some screenshots failed (exit code $RESULT)"
    echo ""
    echo "--- PHP server log (last 60 lines) ---"
    tail -60 "$SERVER_LOG"
    exit $RESULT
fi

echo ""
echo "Done! Screenshots saved to docs/screenshots/"
