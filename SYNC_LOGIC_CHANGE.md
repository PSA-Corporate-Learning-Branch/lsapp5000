# Sync Logic Change - Keep Courses Active

## Change Summary
Modified the sync behavior to **never deactivate courses** that are missing from the external feed. Instead, courses are kept active but removed from the Learning Hub display.

## Before (Previous Behavior)
When a course was not found in the PSA Learning System feed:
- **Courses with persistence flag**: Kept visible but marked as inactive
- **Courses without persistence**: **DEACTIVATED** (Status → 'Inactive', HUBInclude → 'No')

```php
// OLD LOGIC
if (strtolower($existing['HubIncludePersist']) === 'yes') {
    // Keep visible but mark as inactive
    UPDATE courses SET HubIncludePersistState = 'Inactive'
} else {
    // DEACTIVATE THE COURSE
    UPDATE courses SET Status = 'Inactive', HUBInclude = 'No'
}
```

## After (New Behavior)
When a course is not found in the PSA Learning System feed:
- **All courses**: Keep active but remove from Hub display
- **Status remains 'Active'** - course is still available in the system
- **HUBInclude set to 'No'** - hidden from Learning Hub but still functional

```php
// NEW LOGIC
if (strtolower($existing['HubIncludePersist']) === 'yes') {
    // Keep visible but mark as inactive (unchanged)
    UPDATE courses SET HubIncludePersistState = 'Inactive'
} else {
    // KEEP ACTIVE BUT REMOVE FROM HUB
    UPDATE courses SET HUBInclude = 'No', HubIncludeSync = 'No'
    // Status stays 'Active'
}
```

## Benefits

### 1. Data Preservation
- **No data loss**: Courses remain fully functional
- **Historical integrity**: Course records and relationships preserved
- **Class continuity**: Existing classes can continue normally

### 2. User Experience
- **No broken links**: Course URLs continue to work
- **Search functionality**: Courses still discoverable in internal search
- **Reporting accuracy**: All historical data remains available

### 3. Administrative Control
- **Manual oversight**: Administrators can review before permanent deactivation
- **Reversible**: Easy to re-include courses if they return to feed
- **Audit trail**: Clear distinction between "not in feed" vs "intentionally deactivated"

## Implementation Details

### Code Changes
- **File**: `sync/elm-course-sync.php`
- **Lines modified**: ~297-318
- **Statistics updated**: Changed from "deactivated" to "removed from hub"

### Database Impact
Courses missing from feed now only have these fields updated:
```sql
UPDATE courses SET
    HUBInclude = 'No',           -- Hide from Learning Hub
    HubIncludeSync = 'No',       -- Mark as not synced
    Modified = [timestamp]       -- Track when changed
WHERE CourseID = [course_id]

-- Status remains 'Active' - this is the key change
```

### Logging Changes
- **Old log**: "DEACTIVATED: [course]"
- **New log**: "REMOVED FROM HUB: [course]"
- **Status line**: "Status: 'Active' → 'Active' (unchanged)"

## Use Cases

### Scenario 1: Course Temporarily Unavailable
- **Issue**: Course temporarily removed from external system for updates
- **Before**: Course deactivated, classes disrupted, links broken
- **After**: Course stays active, only hidden from new enrollments via Hub

### Scenario 2: Course Provider Changes
- **Issue**: External system restructures course offerings
- **Before**: Mass deactivations require manual reactivation later
- **After**: Courses remain active, can be easily re-included when provider resolves issues

### Scenario 3: Technical Issues
- **Issue**: External feed has technical problems or incomplete data
- **Before**: Working courses get deactivated due to sync issues
- **After**: Courses remain functional, sync issues don't impact operations

## Migration Notes

### Existing Deactivated Courses
If courses were previously deactivated by sync, consider reactivating them:

```sql
-- Find recently deactivated courses
SELECT CourseID, CourseName, Modified
FROM courses
WHERE Status = 'Inactive'
AND Platform = 'PSA Learning System'
AND Modified > datetime('now', '-7 days');

-- Reactivate if appropriate
UPDATE courses SET
    Status = 'Active',
    HUBInclude = 'No',  -- Keep hidden from Hub initially
    Modified = datetime('now')
WHERE CourseID IN ([list of course IDs]);
```

### Monitoring
Monitor courses with `HUBInclude = 'No'` to identify:
- Courses that should be permanently retired
- Courses that might return to external feed
- Courses that need manual review

## Future Considerations

### 1. Automated Cleanup
Could implement automated cleanup for courses that have been out of feed for extended periods:
```sql
-- Find courses out of sync for 6+ months
SELECT CourseID, CourseName, Modified
FROM courses
WHERE HUBInclude = 'No'
AND HubIncludeSync = 'No'
AND Modified < datetime('now', '-6 months');
```

### 2. Enhanced Reporting
- Dashboard showing courses "active but not in Hub"
- Alerts for courses removed from feed
- Trends analysis of feed stability

### 3. Granular Control
- Per-course override flags for sync behavior
- Category-based sync policies
- Partner-specific sync rules

This change makes the sync process more conservative and data-preserving, reducing the risk of accidentally losing course functionality due to external feed issues.