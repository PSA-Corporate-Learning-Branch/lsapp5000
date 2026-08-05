#!/bin/bash

# Setup script for course management database
# Creates database if it doesn't exist and imports CSV data

# Get the project root (parent of scripts directory)
SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
PROJECT_ROOT="$(dirname "$SCRIPT_DIR")"
cd "$PROJECT_ROOT"

# Storage directory (can be overridden by environment variable)
STORAGE_DIR="${STORAGE_DIR:-./storage}"

# Derived paths
DB_FILE="$STORAGE_DIR/course_management.db"
SYNC_DIR="$STORAGE_DIR/sync"
SYNC_LOGS_DIR="$STORAGE_DIR/sync/logs"
UPLOADS_DIR="$STORAGE_DIR/uploads"

# Schema files
SCHEMA_FILE="database/schema.sql"
LOG_SCHEMA_FILE="sync/schema.sql"
IMPORT_SCRIPT="tools/import_csv_data.php"

echo "Course Management Database Setup"
echo "================================"
echo
echo "Storage directory: $STORAGE_DIR"
echo

# Install the tiered CI hooks (one-time per clone)
if [ -d ".git" ] && [ -d ".githooks" ]; then
    current_hooks_path=$(git config --get core.hooksPath || echo "")
    if [ "$current_hooks_path" != ".githooks" ]; then
        echo "Installing git hooks (.githooks/)..."
        git config core.hooksPath .githooks
        echo "  → 'git commit' style-checks staged PHP files (~1s)."
        echo "  → 'git push' runs 'composer ci:fast' (~2 min)."
        echo "  → The full suite and the a11y audit run on Actions."
        echo "  → Bypass with '--no-verify' (last resort)."
        echo
    fi
fi

# Check if required files exist
if [ ! -f "$SCHEMA_FILE" ]; then
    echo "Error: Schema file '$SCHEMA_FILE' not found!"
    exit 1
fi

if [ ! -f "$IMPORT_SCRIPT" ]; then
    echo "Error: Import script '$IMPORT_SCRIPT' not found!"
    exit 1
fi

# Create storage directories
echo "Creating storage directories..."
mkdir -p "$STORAGE_DIR"
mkdir -p "$SYNC_DIR"
mkdir -p "$SYNC_LOGS_DIR"
mkdir -p "$UPLOADS_DIR"
mkdir -p "$UPLOADS_DIR/course-changes"
echo "✓ Storage directories created"
echo

# Check if database already exists
if [ -f "$DB_FILE" ]; then
    echo "Database '$DB_FILE' already exists."
    read -p "Do you want to recreate it? This will delete all existing data! (y/N): " -n 1 -r
    echo
    if [[ ! $REPLY =~ ^[Yy]$ ]]; then
        echo "Setup cancelled."
        exit 0
    fi
    echo "Removing existing database..."
    rm -f "$DB_FILE"
fi

# Check for required commands
if ! command -v sqlite3 &> /dev/null; then
    echo "Error: sqlite3 is not installed. Please install SQLite3 first."
    exit 1
fi

if ! command -v php &> /dev/null; then
    echo "Error: PHP is not installed. Please install PHP first."
    exit 1
fi

# Create database with schema
echo "Creating database with schema..."
if sqlite3 "$DB_FILE" < "$SCHEMA_FILE"; then
    echo "✓ Database created successfully"
else
    echo "✗ Failed to create database"
    exit 1
fi

# Apply sync logging schema if available
if [ -f "$LOG_SCHEMA_FILE" ]; then
    echo "Applying sync logging schema..."
    if sqlite3 "$DB_FILE" < "$LOG_SCHEMA_FILE"; then
        echo "✓ Sync logging tables created"
    else
        echo "✗ Failed to apply sync logging schema"
        exit 1
    fi
else
    echo "Warning: Sync logging schema file '$LOG_SCHEMA_FILE' not found. Logging tables will be missing."
fi

# Verify database was created
if [ ! -f "$DB_FILE" ]; then
    echo "Error: Database file was not created!"
    exit 1
fi

# Check for data files (source data in data/ directory)
echo
echo "Checking for data files..."
DATA_DIR="legacy-data/"
CSV_FILES=("people.csv" "venues.csv" "courses.csv" "classes.csv" "changes-class.csv" "notes.csv" "course-people.csv" "development-partners.csv" "courses-devpartners.csv" "funmap-functions.csv" "functional-map-people.csv")
JSON_FILES=("partners.json" "platforms.json" "course-change-guidance.json")
MISSING_FILES=()

# Check CSV files
for csv in "${CSV_FILES[@]}"; do
    if [ -f "${DATA_DIR}${csv}" ]; then
        echo "✓ Found: ${DATA_DIR}${csv}"
    else
        echo "✗ Missing: ${DATA_DIR}${csv}"
        MISSING_FILES+=("${DATA_DIR}${csv}")
    fi
done

# Check JSON files
for json in "${JSON_FILES[@]}"; do
    if [ -f "${DATA_DIR}${json}" ]; then
        echo "✓ Found: ${DATA_DIR}${json}"
    else
        echo "✗ Missing: ${DATA_DIR}${json}"
        MISSING_FILES+=("${DATA_DIR}${json}")
    fi
done

if [ ${#MISSING_FILES[@]} -gt 0 ]; then
    echo
    echo "Warning: Some data files are missing. Import may be incomplete."
    read -p "Continue anyway? (y/N): " -n 1 -r
    echo
    if [[ ! $REPLY =~ ^[Yy]$ ]]; then
        echo "Setup cancelled."
        exit 0
    fi
fi

# Import data (CSV and JSON)
echo
echo "Importing data files..."
echo "======================="
php "$IMPORT_SCRIPT"

if [ $? -eq 0 ]; then
    # Backfill normalized FK columns (topic_id, audience_id, delivery_method_id)
    # from the text columns populated by the CSV import
    echo
    echo "Normalizing taxonomy lookups..."
    php tools/migrate_normalize_lookups.php

    echo "Migrating course links to normalized table..."
    php tools/migrate_existing_links.php

    echo "Dropping legacy columns (post-link-migration cleanup)..."
    php tools/migrate_drop_dead_columns.php

    echo "Importing resource reviews from legacy JSON..."
    php tools/migrate_resource_reviews.php

    echo "Seeding email templates..."
    php tools/migrate_onboarding_email_templates.php
    php tools/migrate_onboarding_emails_v2.php
    php tools/migrate_partner_course_emails.php
    php tools/migrate_course_change_emails.php
    php tools/migrate_scheduled_tasks.php

    echo "Adding GitHub issue tracking to change requests..."
    php tools/migrate_change_request_github.php

    echo "Adding EvaluationsSent/EvaluationsLink to classes..."
    php tools/migrate_class_evaluations_columns.php

    echo "Adding ended_at to courses_people..."
    php tools/migrate_courses_people_ended_at.php

    echo "Adding legacy content folder to courses..."
    php tools/migrate_legacy_content_folder.php

    echo "Loading vacation seed data..."
    php tools/import_vacation_seed.php

    echo "Creating newsletters database schema..."
    php tools/migrate_newsletter_db.php
    php tools/migrate_newsletter_subscriber_audit.php
    php tools/migrate_newsletter_type.php
    php tools/migrate_newsletter_templates.php
    php tools/migrate_reconfirmation.php
    php tools/migrate_scheduled_campaigns.php

    echo "Importing legacy newsletter data..."
    php tools/import_newsletter_legacy.php

    echo "Creating surveys database schema..."
    php tools/migrate_surveys.php

    echo "Importing legacy survey data..."
    php tools/import_surveys_legacy.php

    echo "Creating content inventory database schema..."
    php tools/migrate_learning_inventory.php
    php tools/migrate_learning_inventory_deletion_queue.php
    php tools/migrate_content_inventory_source.php

    echo "Importing content inventory (Learning)..."
    php tools/import_content_inventory_csv.php --source=learning --csv=import-data/content_inventory.csv

    echo "Importing content inventory (Public / NonSSOLearning)..."
    php tools/import_content_inventory_csv.php --source=public --csv=import-data/nik_inventory.csv --scan-root='E:\WebSites\NonSSOLearning'
    echo

    echo "Seeding partner aliases..."
    php tools/migrate_add_partner_aliases.php
    php tools/import_partner_aliases.php

    echo "Restoring page feedback seed..."
    php tools/import_page_feedback.php

    # ── people.id migration (issue #78) ─────────────────────────────────────
    # On a fresh setup the schema is already at Phase 4 state (legacy IDIR
    # FK columns have been dropped from courses_people, functions_people,
    # api_tokens, etc.), so the only thing this step does is backfill the
    # people.id surrogate from rowid for any rows the CSV import left with
    # id=NULL. The Phase 2/4 migration scripts (tools/migrate_*_person_id.php
    # and tools/migrate_phase4_*.php) remain as standalone tools for stepping
    # up older Phase 1/2/3 databases — they are NOT run from setup.sh because
    # their idempotent path recreates audit triggers in the legacy format,
    # which would clobber the post-Phase-4 triggers seeded from schema.sql.
    echo "Backfilling people.id surrogate..."
    php tools/migrate_people_id_surrogate.php

    # Phase 6 (#78): promote people.id to the formal PRIMARY KEY. No-ops on a
    # fresh DB (schema.sql already builds it that way) and on re-runs. Must run
    # after the surrogate backfill so every row has an id before the rebuild.
    echo "Promoting people.id to primary key..."
    php tools/migrate_people_id_pk.php

    # #108: add is_external flag for external (shell) people rows. No-ops on a
    # fresh DB (schema.sql already defines it) and on re-runs.
    echo "Adding people.is_external flag..."
    php tools/migrate_people_is_external.php

    echo "Cleaning up FK orphans from legacy import..."
    php tools/cleanup_fk_orphans.php

    echo "Adding ON DELETE CASCADE to classes_changes/classes_notes..."
    php tools/migrate_fk_cascade.php

    echo "Adding CHECK constraints..."
    php tools/migrate_check_constraints.php

    echo "Migrating course changes 'In Review' status..."
    php tools/migrate_course_changes_progress_in_review.php

    echo "Migrating course link types..."
    php tools/migrate_link_types.php

    echo "Making registration_link first-class (retiring the 'Registration Link' type)..."
    php tools/migrate_registration_link_firstclass.php

    echo
    echo "✓ Setup completed successfully!"
    echo
    echo "Storage directory: $STORAGE_DIR"
    echo "Database: $DB_FILE"
    echo "Sync files: $SYNC_DIR"
    echo "Sync logs: $SYNC_LOGS_DIR"
    echo "Uploads: $UPLOADS_DIR"
    echo
    echo "The database now includes:"
    echo "  - Course management tables"
    echo "  - Change request system tables"
    echo "  - All data imported from CSV/JSON files"
    echo
    echo "You can now query your database with: sqlite3 $DB_FILE"
else
    echo
    echo "✗ Import failed. Check the error messages above."
    exit 1
fi
