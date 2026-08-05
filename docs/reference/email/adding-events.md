# Adding New Email Events

How to wire up a new event trigger so the system sends emails when it fires.

## Steps

### 1. Define the event name

Use dot notation: `entity.action` or `entity.action.detail`.

Examples: `course.change.reopened`, `partner.contact_rejected`, `scheduling.assignment_declined`

### 2. Create the template(s)

Insert rows into `email_templates` via a migration script or directly in the admin UI. Define:

- `slug` — unique kebab-case identifier
- `event_trigger` — the event name from step 1
- `name`, `description` — human-readable
- `subject`, `body_html`, `body_text` — with `{{placeholder}}` tokens
- `recipient_type` — `function`, `superusers`, `submitter`, or `dynamic`
- `recipient_function_id` — required if type is `function`
- `from_email` — sender address (defaults to `Corporate.Learning.NoReply@gov.bc.ca`)
- `is_active` — 1 to enable
- `allow_daily_digest` — 1 if this is an internal FYI notification suitable for daily bundling

Multiple templates can share an event trigger (e.g., one confirmation to the submitter and one notification to admins).

### 3. Trigger the event in code

Call `triggerEmailEvent()` at the appropriate point:

    require_once __DIR__ . '/includes/email_service.php';

    triggerEmailEvent('course.change.reopened', [
        'course_name'     => $courseName,
        'category'        => $category,
        'submitter_email' => $userEmail,
        'view_url'        => absoluteUrl('/course-changes/view.php?id=' . $changeId), // email links must be absolute (#246/#248)
    ]);

For dynamic recipients, pass the third argument:

    triggerEmailEvent('scheduling.assignment_declined', $context, [$facilitatorEmail]);

The context array keys become the `{{placeholder}}` tokens available in the template.

### 4. Add to schema.sql

So fresh installs get the template seeded automatically. Add an `INSERT INTO email_templates` in the seed data section of `database/schema.sql`.

### 5. Add to tests/setup.sql

Mirror the seed row for the test database.

### 6. Update the placeholder reference panel

In `settings/email-template-edit.php`, add the new event's placeholder tokens to the reference sidebar so template editors know what tokens are available.

### 7. Create a migration script

For existing databases, create a migration in `tools/` that inserts the new template(s) using `INSERT OR IGNORE` (safe to run multiple times). Follow the pattern of existing migrations like `tools/migrate_course_change_emails.php`.

## Checklist

- [ ] Event name defined (dot notation)
- [ ] Template(s) inserted into `email_templates` (migration + schema.sql + tests/setup.sql)
- [ ] `triggerEmailEvent()` called at the right code point
- [ ] Placeholder reference panel updated in template editor
- [ ] Tested with email redirect active
- [ ] Verified in email log after triggering the event
- [ ] Testing 5678
