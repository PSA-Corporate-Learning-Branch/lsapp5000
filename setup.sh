#!/bin/bash

# Setup script for course management database
# Creates database if it doesn't exist and imports CSV data

DB_FILE="course_management.db"
SCHEMA_FILE="schema.sql"
IMPORT_SCRIPT="clean_and_import.php"

echo "Course Management Database Setup"
echo "================================"
echo

# Check if required files exist
if [ ! -f "$SCHEMA_FILE" ]; then
    echo "Error: Schema file '$SCHEMA_FILE' not found!"
    exit 1
fi

if [ ! -f "$IMPORT_SCRIPT" ]; then
    echo "Error: Import script '$IMPORT_SCRIPT' not found!"
    exit 1
fi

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

# Verify database was created
if [ ! -f "$DB_FILE" ]; then
    echo "Error: Database file was not created!"
    exit 1
fi

# Check for data files
echo
echo "Checking for data files..."
DATA_DIR="data/"
CSV_FILES=("people.csv" "venues.csv" "courses.csv" "classes.csv" "changes-class.csv" "notes.csv" "course-people.csv")
JSON_FILES=("partners.json" "platforms.json")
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
    # Create uploads directory for course change requests
    echo
    echo "Setting up uploads directory..."
    UPLOAD_DIR="uploads/course-changes"
    if [ ! -d "$UPLOAD_DIR" ]; then
        mkdir -p "$UPLOAD_DIR"
        chmod 755 "$UPLOAD_DIR"
        echo "✓ Created uploads directory: $UPLOAD_DIR"
    else
        echo "✓ Uploads directory already exists: $UPLOAD_DIR"
    fi

    echo
    echo "✓ Setup completed successfully!"
    echo
    echo "Database: $DB_FILE"
    echo "Uploads: $UPLOAD_DIR"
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