# Course Change Request Import System

## Overview
Successfully implemented a JSON import system for course change requests, integrating 106 existing change requests from individual JSON files into the database.

## Implementation Details

### 1. Created Import Script (`import_change_requests.php`)
- Processes JSON files from `data/course-change-requests/` directory
- Handles complex nested data structures
- Imports into multiple related tables
- Provides detailed progress feedback

### 2. Data Mapping
The script handles the following data mappings:

#### Main Change Request Data
- `changeid` → Prefixed with 'CHG' for consistency
- `courseid` → Links to course table
- `category` → Type of change request
- `description` → Detailed description
- `scope` → Minor/Moderate/Major
- `urgent` → Boolean flag
- `progress` → Current status
- `approval_status` → Approval state
- `assign_to` → Assigned person
- `created_by` → Request creator
- `date_created` / `date_modified` → Timestamps

#### Timeline Data
- Each change request can have multiple timeline entries
- Tracks field changes over time
- Handles complex values by JSON encoding arrays/objects
- Preserves complete change history

#### File References
- Tracks uploaded files associated with change requests
- Maintains original filename references
- Links files to their change requests

#### Links
- Stores related URLs
- Optional descriptions for each link

### 3. Integration with Setup Process
- Added to `clean_and_import.php` main import flow
- Runs automatically during setup
- Part of complete database initialization

### 4. Data Imported
From 106 JSON files:
- **106** change requests created
- **638** timeline entries tracking changes
- **15** file references preserved
- **44** related links stored

### 5. File Naming Convention
JSON files follow pattern: `course-[COURSEID]-change-[CHANGEID].json`
- Example: `course-20200207152552-change-6896798f08161.json`
- CourseID: 20200207152552
- ChangeID: 6896798f08161 (stored as CHG6896798f08161)

## Features

### Robust Error Handling
- Validates JSON parsing
- Handles missing fields gracefully
- Reports skipped files with reasons
- Transaction-based for data integrity

### Update or Insert Logic
- Checks if change request exists
- Updates existing records
- Inserts new records
- Clears and re-imports related data (timeline, files, links)

### Progress Reporting
- Shows files being processed
- Progress indicators every 10 files
- Detailed summary at completion
- Error reporting for troubleshooting

## Usage

### Standalone Import
```bash
php import_change_requests.php
```

### As Part of Full Setup
```bash
./setup.sh
# OR
php clean_and_import.php
```

### Adding New Change Requests
Place new JSON files in `data/course-change-requests/` following the naming convention, then run the import script.

## Database Tables Updated

1. **courses_changes** - Main change request records
2. **courses_changes_timeline** - Historical changes
3. **courses_changes_files** - File attachments
4. **courses_changes_links** - Related URLs
5. **courses_changes_comments** - Ready for comments (not in JSON data)

## Benefits

- **Historical Preservation**: All existing change requests preserved
- **Relationship Integrity**: Maintains links to courses
- **Complete History**: Timeline tracks all changes
- **File References**: Preserves attachment information
- **Automated Import**: Part of standard setup process
- **Idempotent**: Safe to run multiple times

## Future Enhancements

1. **File Migration**: Copy actual files to uploads directory if available
2. **Comment Import**: Add support for comments if present in JSON
3. **Validation Report**: Generate detailed validation report
4. **Incremental Import**: Only import new/changed files
5. **Export Function**: Ability to export back to JSON format

The change request import system successfully preserves all historical data while integrating seamlessly with the new database structure and CSRF-protected web interface.