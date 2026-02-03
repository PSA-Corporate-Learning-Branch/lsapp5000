#!/bin/bash
set -e

# Generate container auth config if DEV_REMOTE_USER is set
if [ -n "$DEV_REMOTE_USER" ]; then
    echo "Setting up authentication for: $DEV_REMOTE_USER"
    cat > /var/www/html/container_auth.php << EOF
<?php
// Container authentication - set REMOTE_USER from environment
if (!isset(\$_SERVER['REMOTE_USER'])) {
    \$_SERVER['REMOTE_USER'] = '${DEV_REMOTE_USER}';
}
EOF
else
    # Create empty file if no dev user specified
    echo "<?php // No DEV_REMOTE_USER set" > /var/www/html/container_auth.php
fi

# Ensure proper permissions
chown www-data:www-data /var/www/html/container_auth.php

# Initialize database if it doesn't exist and source data is available
if [ ! -f /var/www/data/course_management.db ] && [ -d /var/www/html/data ]; then
    echo "Initializing database..."
    cd /var/www/html
    STORAGE_DIR=/var/www/data/ php clean_and_import.php || true
fi

# Start Apache in foreground
exec apache2-foreground
