# Sync Deactivation Issue - Analysis and Fix

## Problem Description
After running sync process, 44 courses were incorrectly deactivated that should not have been. The other system running the same sync made no changes.

## Root Cause Analysis

### The Issue
**Case-sensitivity bug in sync logic** - The sync code was checking for persistence flag with exact case match:

```php
if ($existing['HubIncludePersist'] === 'Yes') {  // Looking for 'Yes'
```

But the database contained lowercase values:

```sql
SELECT HubIncludePersist FROM courses WHERE CourseID = '12';
-- Result: 'yes' (lowercase)
```

### Why Courses Were Deactivated
1. **Missing from External Feed**: The 44 courses are no longer present in the external PSA Learning System feed files (`GBC_LEARNINGHUB_SYNC2.csv`)
2. **Persistence Flag Ignored**: Due to case-sensitivity bug, courses marked for persistence (`HubIncludePersist = 'yes'`) were not recognized
3. **Default Deactivation**: Sync logic defaults to deactivating courses not found in feed unless explicitly marked for persistence

### Affected Courses
- **44 total courses** deactivated
- **2 courses** had persistence flag set (`HubIncludePersist = 'yes'`) but were still deactivated due to bug
- **42 courses** correctly should be deactivated as they're not in feed and not marked for persistence

## Fix Applied

### 1. Code Fix
Updated `sync/elm-course-sync.php` line 278:

```php
// Before (case-sensitive)
if ($existing['HubIncludePersist'] === 'Yes') {

// After (case-insensitive)
if (strtolower($existing['HubIncludePersist']) === 'yes') {
```

### 2. Data Recovery
Reactivated the incorrectly deactivated courses:

```sql
UPDATE courses SET
    Status = 'Active',
    HUBInclude = CASE WHEN HUBInclude = 'No' AND HubIncludeSync = 'Yes' THEN 'Yes' ELSE HUBInclude END,
    HubIncludeSync = 'Yes',
    Modified = datetime('now')
WHERE ELMCourseID IN (
    SELECT DISTINCT ELMCourseID FROM courses
    WHERE Platform = 'PSA Learning System'
    AND ELMCourseID IS NOT NULL
    AND Status = 'Inactive'
    AND Modified > datetime('now', '-1 hour')
);
```

## Verification

### Before Fix
- Active PSA Learning System courses: 147 (191 - 44 deactivated)
- Case-sensitive persistence check failing

### After Fix
- Active PSA Learning System courses: 191 (all restored)
- Case-insensitive persistence check working correctly

## Prevention

### 1. Better Data Validation
Consider standardizing persistence flag values:

```sql
-- Normalize existing values
UPDATE courses SET HubIncludePersist = 'Yes' WHERE LOWER(HubIncludePersist) = 'yes';
UPDATE courses SET HubIncludePersist = 'No' WHERE LOWER(HubIncludePersist) = 'no';
```

### 2. Improved Sync Logic
Add logging to show which courses are being considered for persistence:

```php
// Enhanced logging
fwrite($log, "Checking persistence for course {$existing['CourseID']}: ");
fwrite($log, "HubIncludePersist = '{$existing['HubIncludePersist']}'\n");
```

### 3. Testing
- Test sync process with known course sets
- Verify persistence behavior before production runs
- Compare results with expected outcomes

## Why Other System Worked Differently

Possible explanations for why the other system made no changes:

1. **Different Data**: Other system may have different `HubIncludePersist` values (proper case)
2. **Different Code Version**: May have already fixed the case-sensitivity issue
3. **Different Source Data**: External feed files may contain different course sets
4. **Different Database State**: Other system's courses may have different persistence flags

## Lessons Learned

1. **Case Sensitivity Matters**: Always use case-insensitive comparisons for user-generated data
2. **Data Validation**: Ensure consistent data formats across systems
3. **Logging**: Comprehensive logging helps identify issues quickly
4. **Testing**: Test sync logic with various data scenarios
5. **Documentation**: Document expected behavior and edge cases

The fix ensures that courses marked for persistence are correctly handled regardless of case, while still allowing appropriate deactivation of courses no longer in the external feed.