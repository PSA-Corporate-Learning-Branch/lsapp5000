#!/bin/sh
set -eu
DEMO_SCRIPT_DIR=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)
php "$DEMO_SCRIPT_DIR/seed.php"
printf '\nOpen http://127.0.0.1:8424/lsapp/analytics/\nDeck: http://127.0.0.1:8424/deck\n\n'
exec php -S 127.0.0.1:8424 "$DEMO_SCRIPT_DIR/router.php"
