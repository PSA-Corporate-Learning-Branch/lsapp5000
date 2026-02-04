# PHP 8.4 with Apache for course management application
FROM docker.io/library/php:8.4-apache

# Install SQLite and other dependencies
RUN apt-get update && apt-get install -y \
    libsqlite3-dev \
    sqlite3 \
    curl \
    git \
    && docker-php-ext-install pdo pdo_sqlite \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/*

# Create non-root user for Claude Code (can't use --dangerously-skip-permissions as root)
RUN useradd -m -s /bin/bash claude \
    && usermod -aG www-data claude

# Install Claude Code CLI for the claude user (native installer)
USER claude
RUN curl -fsSL https://claude.ai/install.sh | bash
USER root

# Enable Apache modules
RUN a2enmod rewrite

# Set working directory
WORKDIR /var/www/html

# Copy application files
COPY . /var/www/html/

# Create storage directory structure and set permissions
RUN mkdir -p /var/www/data/sync/logs /var/www/data/uploads/course-changes \
    && chown -R www-data:www-data /var/www/data \
    && chmod -R 755 /var/www/data

# Copy local config for container paths
RUN echo "<?php\ndefine('STORAGE_DIR', '/var/www/data/');" > /var/www/html/config.local.php

# Copy and set up entrypoint
COPY container/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh

# Set permissions for web server (group-writable so claude user can edit)
RUN chown -R www-data:www-data /var/www/html \
    && chmod -R 775 /var/www/html \
    && chown -R www-data:www-data /var/www/data \
    && chmod -R 775 /var/www/data

# Expose port 80
EXPOSE 80

# Health check
HEALTHCHECK --interval=30s --timeout=3s --start-period=5s --retries=3 \
    CMD curl -f http://localhost/ || exit 1

ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
