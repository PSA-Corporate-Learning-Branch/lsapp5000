# Email Template Catalog

The notification templates seeded in `database/schema.sql` (45 as of this writing — the seed block is canonical; this page can lag). Each is editable via the admin UI at `Settings > Email Notifications > Email Templates`.

## Partner Lifecycle

| Slug | Event | Recipients | Purpose |
|------|-------|------------|---------|
| `partner-request-team-notify` | `partner.requested` | Superusers | Notify admins of a new partner request |
| `partner-request-confirmation` | `partner.requested` | Submitter | Confirm receipt to the person who submitted |
| `partner-approved-team-notify` | `partner.approved` | Superusers | Notify admins that a partner was approved |
| `partner-approved-welcome` | `partner.approved` | Dynamic (partner contacts) | Welcome email to approved partner's contacts |

## Partner Contact Access Requests

| Slug | Event | Recipients | Purpose |
|------|-------|------------|---------|
| `partner-contact-request-confirmation` | `partner.contact_requested` | Submitter | Confirm receipt of contact access request |
| `partner-contact-request-team-notify` | `partner.contact_requested` | Function (Partnership Mgmt) | Notify partnership management of contact request |
| `partner-contact-approved-welcome` | `partner.contact_approved` | Dynamic (requester email) | Welcome newly approved contact to their dashboard |
| `partner-contact-approved-team-notify` | `partner.contact_approved` | Function (Partnership Mgmt) | Notify partnership management of contact approval |

## Partner Course Submissions

| Slug | Event | Recipients | Purpose |
|------|-------|------------|---------|
| `partner-course-submitted-confirmation` | `partner.course_submitted` | Submitter | Confirm course submission to the partner contact |
| `partner-course-submitted-team-notify` | `partner.course_submitted` | Function (Partnership Mgmt) | Notify partnership management of new submission |
| `partner-course-approved` | `partner.course_approved` | Dynamic (partner contacts) | Tell partner their course is approved, live within 24hrs |
| `partner-course-published-team-notify` | `partner.course_approved` | Function (Partnership Mgmt) | Notify partnership management of published course |

## Onboarding and Access Requests

| Slug | Event | Recipients | Purpose |
|------|-------|------------|---------|
| `account-created-welcome` | `account.created` | Submitter | Welcome email when account is activated |
| `account-created-admin-notify` | `account.created` | Function (Onboarding) | Notify onboarding team of new account |
| `account-requested-confirmation` | `account.requested` | Submitter | Confirm access request received |
| `account-requested-admin-notify` | `account.requested` | Function (Onboarding) | Notify onboarding team of pending request |

## Course Requests

| Slug | Event | Recipients | Purpose |
|------|-------|------------|---------|
| `course-requested-confirmation` | `course.requested` | Submitter | Confirm new course request to requester |
| `course-requested-admin-notify` | `course.requested` | Superusers | Notify admins of new course request |
| `course-requested-team-notify` | `course.requested.team` | Dynamic (team members) | Notify team members added to the course |

## Course Change Requests

| Slug | Event | Recipients | Purpose |
|------|-------|------------|---------|
| `course-change-created-confirmation` | `course.change.created` | Submitter | Confirm change request submitted |
| `course-change-created-pool` | `course.change.created` | Function (Developer Pool) | Notify developer pool of new request |
| `course-change-created-assignee` | `course.change.created` | Dynamic (assignee) | Notify assignee of new request |
| `course-change-comment` | `course.change.comment` | Dynamic (stakeholders) | Notify stakeholders of new comment |
| `course-change-assigned` | `course.change.assigned` | Dynamic (assignee) | Notify assignee when request is claimed |
| `course-change-progress` | `course.change.progress` | Dynamic (stakeholders) | Notify stakeholders of progress update |
| `course-change-closed` | `course.change.closed` | Dynamic (stakeholders) | Notify stakeholders when request is closed |

## Course Updates

| Slug | Event | Recipients | Purpose |
|------|-------|------------|---------|
| `course-updated-team-notify` | `course.updated` | Dynamic (steward + developer) | Notify the course steward and developer when a course is edited |
| `course-updated-confirmation` | `course.updated` | Submitter | Confirm to the editor that their changes were saved |
| `course-updated-telemetry` | `course.updated` | Function (Telemetry Monitoring) | Notify the telemetry monitoring function of a course edit |

## Course Site / Repo Conversion

| Slug | Event | Recipients | Purpose |
|------|-------|------------|---------|
| `course-repo-converted` | `course.repo.converted` | Submitter (requestor) | Tell the requestor their legacy folder→GitHub repo conversion is done and the course is linked |
| `course-repo-conversion-failed` | `course.repo.conversion_failed` | Submitter (requestor) | Tell the requestor the conversion failed, with the reason, so they can retry |

## Scheduling

| Slug | Event | Recipients | Purpose |
|------|-------|------------|---------|
| `scheduling-term-opened` | `scheduling.term_opened` | Dynamic (assigned facilitators) | Ask facilitators to confirm their tentative assignments |

## Leave Calendar

| Slug | Event | Recipients | Purpose |
|------|-------|------------|---------|
| `leave-weekly-digest` | `leave.weekly_digest` | Dynamic | Weekly team leave summary (sent Monday mornings by the leave digest task) |

## Daily Notification Digest

| Slug | Event | Recipients | Purpose |
|------|-------|------------|---------|
| `daily-notification-digest` | `notifications.daily_digest` | Dynamic (one opted-in recipient per send) | End-of-day summary email. Receives `{{digest_body}}`, `{{item_count}}`, `{{digest_date_display}}`, `{{profile_url}}`. Not itself digest-eligible. |

## Placeholder Tokens by Event

### Partner events (`partner.requested`, `partner.approved`)

`partner_name`, `contact_name`, `contact_email`, `submitter_email`, `admin_url`, `dashboard_url`, `approved_by`

### Partner contact events (`partner.contact_requested`, `partner.contact_approved`)

`partner_name`, `requester_name`, `requester_email`, `requester_idir`, `requester_title`, `submitter_email`, `dashboard_url`, `admin_url`, `approved_by`

### Partner course events (`partner.course_submitted`, `partner.course_approved`)

`course_name`, `partner_name`, `submitter_name`, `submitter_email`, `dashboard_url`, `admin_url`, `approved_by`

### Account events (`account.created`, `account.requested`)

`user_name`, `user_idir`, `user_email`, `user_title`, `user_division`, `user_branch`, `creation_method`, `app_url`, `profile_url`, `review_url`, `submitter_email`

### Course request events (`course.requested`, `course.requested.team`)

`course_name`, `course_id`, `requested_by`, `course_url`, `submitter_email`

### Course change events (`course.change.*`)

`changeid`, `course_name`, `category`, `scope`, `description_preview`, `creator_name`, `assignee_name`, `commenter_name`, `comment_preview`, `progress`, `view_url`, `submitter_email`

### Course update events (`course.updated`)

`course_name`, `course_id`, `modified_by_name`, `course_url`, `submitter_email`

### Course repo conversion events (`course.repo.converted`, `course.repo.conversion_failed`)

`course_name`, `repo_name`, `repo_url`, `course_url`, `error_message` (failure only), `submitter_email`

### Scheduling events (`scheduling.term_opened`)

`term_name`, `term_id`, `schedule_url`

### Daily digest template (`notifications.daily_digest`)

`digest_body` (pre-rendered grouped HTML/text), `item_count`, `plural_s`, `digest_date_display`, `profile_url`

## Digest-Eligible Templates

These templates have `allow_daily_digest = 1` by default:

- `content-scan-changes`
- `course-change-closed`
- `course-change-comment`
- `course-change-progress`
- `course-requested-team-notify`
- `course-updated-team-notify`
- `elm-sync-new-course`
- `page-feedback-closed-submitter`
- `page-feedback-mention`

Toggle on any template via the [template editor](../../guides/email/templates.md).

## Trigger Locations

| Event | Triggered In |
|-------|-------------|
| `partner.requested` | `learninghub/partners/new-partner-form.php` |
| `partner.approved` | `partners/index.php` |
| `partner.contact_requested` | `learninghub/partners/contact-request.php` |
| `partner.contact_approved` | `partners/index.php` |
| `partner.course_submitted` | `learninghub/partners/dashboard.php` |
| `partner.course_approved` | `partners/index.php` |
| `account.created` | `onboarding.php`, `people.php`, `includes/person_service.php` (admin Add Person) |
| `account.requested` | `onboarding.php` |
| `course.requested` | `course_request.php` |
| `course.requested.team` | `course_request.php` |
| `course.change.created` | `course-changes/controller.php` |
| `course.change.comment` | `course-changes/add-comment.php` |
| `course.change.assigned` | `course-changes/update-claim.php` |
| `course.change.progress` | `course-changes/update-progress.php` |
| `course.change.closed` | `course-changes/update-progress.php` |
| `course.updated` | `course_edit.php` |
| `course.repo.converted` | `includes/course_repo_convert_service.php` (via `tools/process_course_repo_conversions.php`) |
| `course.repo.conversion_failed` | `includes/course_repo_convert_service.php` (via `tools/process_course_repo_conversions.php`) |
| `scheduling.term_opened` | `includes/scheduling_service.php` |
| `leave.weekly_digest` | `tools/send_leave_digest.php` |
| `notifications.daily_digest` | `tools/process_daily_notification_digests.php` |
