# Development container for LSApp
FROM docker.io/library/php:8.4-apache

# Install dependencies
RUN apt-get update && apt-get install -y \
    libsqlite3-dev \
    sqlite3 \
    curl \
    git \
    unzip \
    && docker-php-ext-install pdo pdo_sqlite \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/*

# Install Composer
RUN curl -sS https://getcomposer.org/installer | php -- --install-dir=/usr/local/bin --filename=composer

# Enable Apache modules
RUN a2enmod rewrite

# Set working directory
WORKDIR /var/www/html

# Create storage directory structure
RUN mkdir -p /var/www/data/sync/logs /var/www/data/uploads/course-changes \
    && chown -R www-data:www-data /var/www/data \
    && chmod -R 755 /var/www/data

# Create config.local.php for container paths
RUN echo "<?php\ndefine('STORAGE_DIR', '/var/www/data/');" > /var/www/html/config.local.php \
    && chown www-data:www-data /var/www/html/config.local.php

# Create .env for dev authentication
RUN echo "DEV_REMOTE_USER=lighthouse-user" > /var/www/html/.env \
    && chown www-data:www-data /var/www/html/.env

# Allow www-data to own the workspace for development
RUN usermod -u 1000 www-data && groupmod -g 1000 www-data

EXPOSE 80
