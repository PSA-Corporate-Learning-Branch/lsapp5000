#!/bin/bash
set -e

# Generate config.local.php for container storage paths
# This is needed because the volume mount shadows the file created during build
echo "Setting up container storage configuration..."
cat > /var/www/html/config.local.php << 'EOF'
<?php
// Container configuration - storage is in /var/www/data/
define('STORAGE_DIR', '/var/www/data/');
EOF
chown www-data:www-data /var/www/html/config.local.php

# Ensure claude user owns their home directory (for mounted volume)
chown -R claude:claude /home/claude

# Install Claude Code if not present (volume mount may shadow build-time install)
if [ ! -f /home/claude/.claude/local/bin/claude ]; then
    echo "Installing Claude Code for claude user..."
    su - claude -c 'curl -fsSL https://claude.ai/install.sh | bash'
fi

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
if [ ! -s /var/www/data/course_management.db ] && [ -d /var/www/html/legacy-data ]; then
    echo "Initializing database..."
    cd /var/www/html

    # Apply schema first to create tables
    echo "Applying database schema..."
    sqlite3 /var/www/data/course_management.db < database/schema.sql

    # Import data from CSV/JSON files
    echo "Importing data..."
    STORAGE_DIR=/var/www/data/ php tools/clean_and_import.php

    # Set proper ownership
    chown www-data:www-data /var/www/data/course_management.db

    echo "Database initialization complete."
fi

# Start Apache in foreground
exec apache2-foreground
