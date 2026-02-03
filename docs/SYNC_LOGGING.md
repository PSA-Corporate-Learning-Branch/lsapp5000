# Sync Logging Implementation

## Overview
The sync process now logs all changes to database tables instead of just text files. This enables rich querying and display of sync history and course-specific changes.

## Database Schema

### `sync_runs` table
Tracks each synchronization run with summary statistics:
- `sync_id` - Primary key
- `started_at`, `completed_at` - Timestamps
- `status` - 'running', 'completed', 'error'
- Statistics: `feed_courses_processed`, `database_courses_checked`, `new_courses`, `updated_courses`, etc.
- `error_message` - For failed runs
- `log_file_path` - Backup text log location

### `course_changes` table
Tracks individual field changes for courses:
- `change_id` - Primary key
- `sync_id` - Links to sync run
- `course_id` - Links to courses table
- `change_type` - 'new', 'updated', 'reactivated', 'removed_from_hub', 'persisted_inactive'
- `field_name` - Which field changed (e.g., 'CourseName', 'CourseDescription')
- `old_value`, `new_value` - Before/after values
- `change_reason` - Why the change occurred

## Change Types

1. **new** - Course added from feed
2. **updated** - Field value changed
3. **reactivated** - Inactive course became active again
4. **removed_from_hub** - Course no longer in feed, removed from learning hub
5. **persisted_inactive** - Course no longer in feed but marked to persist

## Files Modified

### Core Sync Script
- `sync/elm-course-sync.php` - Enhanced with database logging functions

### Database Schema
- `sync_logging_schema.sql` - Table definitions
- Applied to main database: `course_management.db`

### UI Components
- `sync_history.php` - Full sync history page
- `includes/course_changes_widget.php` - Reusable widget for course pages
- `test_course_changes.php` - Example integration

## Usage Examples

### View All Sync History
```
https://yoursite.com/sync_history.php
```

### View Changes for Specific Course
```
https://yoursite.com/sync_history.php?course_id=COURSE001
```

### Integrate Widget into Course Page
```php
<?php
require_once 'includes/course_changes_widget.php';

// In your course detail page:
renderCourseChangesWidget($db, $courseId, 5); // Show last 5 changes
?>
```

## Database Queries

### Get recent changes for a course
```sql
SELECT cc.*, sr.started_at
FROM course_changes cc
JOIN sync_runs sr ON cc.sync_id = sr.sync_id
WHERE cc.course_id = 'COURSE001'
ORDER BY cc.created_at DESC;
```

### Get sync run statistics
```sql
SELECT
    sync_id,
    started_at,
    new_courses + updated_courses + reactivated_courses as total_changes
FROM sync_runs
ORDER BY started_at DESC;
```

### Find courses with recent updates
```sql
SELECT DISTINCT cc.course_id, cc.course_name, COUNT(*) as change_count
FROM course_changes cc
WHERE cc.created_at >= datetime('now', '-7 days')
  AND cc.change_type IN ('updated', 'new', 'reactivated')
GROUP BY cc.course_id, cc.course_name
ORDER BY change_count DESC;
```

## Benefits

1. **Detailed Change Tracking** - Every field change is logged with before/after values
2. **Course-Specific History** - Easy to see what changed for any course
3. **Rich Querying** - SQL queries for analysis and reporting
4. **UI Integration** - Widget can show changes on course pages
5. **Audit Trail** - Complete history of sync operations
6. **Performance** - Indexed for fast queries by course or date

## Backward Compatibility

- Text file logging is still maintained as backup
- Existing sync process flow unchanged
- All change detection logic preserved