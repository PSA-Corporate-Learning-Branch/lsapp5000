# Database Schema

SQLite database schema for LSApp. The main database is `course_management.db`. Newsletters use a separate `newsletters.db` and content inventory uses `content_inventory.db`.

## Entity Relationship Overview

```
people ──────┬── courses_people ── courses
             ├── functions_people ── functions
             ├── teams (via Role)
             ├── leave_entries ── leave_types
             ├── api_tokens
             └── access_requests

courses ─────┬── classes ── venues
             ├── courses_people ── people
             ├── courses_development_partners ── development_partners
             ├── courses_changes ─┬── courses_changes_comments
             │                    ├── courses_changes_timeline
             │                    ├── courses_changes_links
             │                    └── courses_changes_files
             ├── resource_reviews
             ├── topics (via topic_id)
             ├── audiences (via audience_id)
             ├── delivery_methods (via delivery_method_id)
             └── partners (via LearningHubPartner)

partners ──── partner_contacts

email_templates ──┬── email_log
                  └── notification_digest_items ── people
```

---

## Core Entities

### people

Staff, instructors, and application users.

| Column | Type | Notes |
|--------|------|-------|
| IDIR | TEXT | **PK**. Windows login identifier |
| Role | TEXT | FK to teams.id — team assignment |
| Name | TEXT | Official name from employee directory |
| preferred_name | TEXT | User-chosen display name |
| first_name | TEXT | From demographic API |
| last_name | TEXT | From demographic API |
| Email | TEXT | |
| Status | TEXT | Active, Inactive, Requested |
| Phone | TEXT | |
| Title | TEXT | Job title |
| Super | TEXT | "1" or "Yes" = superadmin |
| Director | TEXT | Director designation label |
| Pronouns | TEXT | |
| Colors | TEXT | Insights Discovery scores (enabled\|blue\|green\|yellow\|red) |
| iStore | TEXT | iStore access info |
| kepler | TEXT | Kepler server access |
| level1_program | TEXT | Org hierarchy from demographic API |
| level2_division | TEXT | Org hierarchy from demographic API |
| level3_branch | TEXT | Branch from demographic API — used for team auto-assignment |
| jobcode_desc | TEXT | Classification from demographic API |
| GUID | TEXT | Employee GUID from demographic API |
| last_audited_at | TEXT | Last demographic API sync timestamp |
| audit_flag | TEXT | null = clean, "not_found" = API lookup failed |
| profile_image | TEXT | Filename of cropped profile photo (in storage/uploads/profile-images/) |
| flex_schedule | TEXT | EDO/flex day pattern (e.g., `fri-odd`, `mon-every`). See [Leave Calendar](leave-calendar.md) |
| contractor_org | TEXT | Non-null marks the row as a contractor — excluded from demographic audits |
| role_level | INTEGER | RBAC tier: `0` User, `1` Admin, `2` Super |
| last_accessed_at | TEXT | Updated on each authenticated request — drives the "never" / "6+ months ago" badges on the people directory |
| email_notification_mode | TEXT NOT NULL DEFAULT `'instant'` | `'instant'` (default) or `'daily_digest'` — per-person opt-in for the daily notification digest |

### courses

Course definitions with LearningHUB publishing fields.

| Column | Type | Notes |
|--------|------|-------|
| CourseID | TEXT | **PK** |
| Status | TEXT | Active, Inactive, Requested |
| CourseName | TEXT | |
| CourseShort | TEXT | Short display name |
| ItemCode | TEXT | ELM item code |
| CourseDescription | TEXT | Full description |
| CourseAbstract | TEXT | Short abstract |
| Prerequisites | TEXT | |
| Keywords | TEXT | Search keywords |
| Category | TEXT | Course categories (comma-separated) |
| Method | TEXT | Legacy text delivery method |
| Topics | TEXT | Legacy text topic name |
| Audience | TEXT | Legacy text audience name |
| topic_id | INTEGER | FK to topics.id — normalized |
| audience_id | INTEGER | FK to audiences.id — normalized |
| delivery_method_id | INTEGER | FK to delivery_methods.id — normalized |
| LearningHubPartner | INTEGER | FK to partners.id |
| Platform | TEXT | Learning platform name |
| ELMCourseID | TEXT | PeopleSoft/ELM course identifier |
| hub_published | INTEGER | The publish gate. `1`/`0`. Stage 3 publishes only rows where this is `1`. Everything else in this set is layered on top of this. |
| hub_expires_at | TEXT | Optional auto-drop date. When this date has passed, Stage 3 excludes the course from the feed via a WHERE clause. Applies to all courses, not just persistent ones — especially useful for non-PSA-Learning-System courses added by corporate partners. |
| HubIncludeSync | TEXT | Overrides ELM URL construction. `'No'` makes Stage 3 fall back to `RegistrationLink` instead of building the ELM deep-link for PSA Learning System courses. Used for HUB courses where the public ELM URL must be suppressed. |
| hub_persistent | INTEGER | Admin escape hatch. `1` tells the sync to keep this course on the HUB even after it drops out of the ELM feed (instead of stripping it). |
| hub_persist_state | TEXT | Live state for persistent courses. Sync sets `'inactive'` when a persistent course drops out of ELM. Only meaningful when `hub_persistent = 1`. CHECK: `'active'`/`'inactive'`/NULL. |
| hub_persist_message | TEXT | Message shown in place of a registration link for a persisted course. Only emitted when `hub_persistent = 1`. |
| RegistrationLink | TEXT | Custom registration URL |
| CourseNameSlug | TEXT | URL-safe slug |
| Featured | TEXT | Yes/1 = featured course |
| Color | TEXT | Display color |
| MinEnroll | INTEGER | |
| MaxEnroll | INTEGER | |
| Modified | TEXT | Last modified date |
| Requested | TEXT | Request date |
| RequestedBy | TEXT | Person who requested |
| EvaluationsLink | TEXT | Link to evaluations |
| elearning | TEXT | eLearning path info |
| ClassTimes | TEXT | Default class times |
| ClassDays | TEXT | Default class days |
| StartTime | TEXT | Default start time |
| EndTime | TEXT | Default end time |
| ELM | TEXT | ELM reference |
| PreWork | TEXT | Pre-work materials |
| PostWork | TEXT | Post-work materials |
| MinMax | TEXT | |
| CourseNotes | TEXT | Internal notes |
| EffectiveDate | TEXT | |
| WeShip | TEXT | Shipping required |
| ProjectNumber | TEXT | |
| Responsibility | TEXT | |
| ServiceLine | TEXT | |
| STOB | TEXT | Financial coding |
| Alchemer | TEXT | Survey link |
| Levels | TEXT | |
| Reporting | TEXT | |
| PathLAN | TEXT | Network file paths |
| PathStaging | TEXT | |
| PathLive | TEXT | |
| PathNIK | TEXT | |
| PathTeams | TEXT | |
| isMoodle | TEXT | |
| OpenAccessOptin | TEXT | |
| repo_publish_target | TEXT | Course-site publish side. CHECK: `'private'`/`'public'`/NULL. See [Course Repo Publishing](../guides/course-repo-publishing.md). |
| repo_published_at | TEXT | Timestamp of the last successful course-site publish (`datetime('now','localtime')`). |
| repo_published_ref | TEXT | Short SHA of the published repo snapshot. |

**Foreign keys:** LearningHubPartner -> partners(id), topic_id -> topics(id), audience_id -> audiences(id), delivery_method_id -> delivery_methods(id)

### classes

Scheduled course instances with enrolment tracking and logistics.

| Column | Type | Notes |
|--------|------|-------|
| ClassID | TEXT | **PK** |
| CourseID | TEXT | FK to courses |
| Status | TEXT | Confirmed, Tentative, Cancelled |
| StartDate | TEXT | |
| EndDate | TEXT | |
| StartTime | TEXT | |
| EndTime | TEXT | |
| DeliveryMethod | TEXT | Classroom, Webinar, etc. |
| Enrolled | INTEGER | Current enrolment count |
| ReservedSeats | INTEGER | |
| PendingApproval | INTEGER | |
| Waitlisted | INTEGER | |
| Dropped | INTEGER | |
| MinEnroll | INTEGER | |
| MaxEnroll | INTEGER | |
| VenueID | INTEGER | FK to venues |
| VenueName | TEXT | Denormalized venue name |
| VenueCity | TEXT | Denormalized venue city |
| Facilitating | TEXT | Facilitator name(s) |
| Assigned | TEXT | Assigned staff |
| WebinarLink | TEXT | |
| RequestNotes | TEXT | |
| ItemCode | TEXT | |
| Requested | TEXT | Request date |
| RequestedBy | TEXT | |
| ShipDate | TEXT | Material shipping |
| Shipper | TEXT | |
| Boxes | INTEGER | |
| Weight | REAL | |
| Courier | TEXT | |
| TrackingOut | TEXT | |
| TrackingIn | TEXT | |
| AttendanceReturned | TEXT | |
| EvaluationsReturned | TEXT | |
| Modified | TEXT | |
| ModifiedBy | TEXT | |

**Foreign keys:** CourseID -> courses(CourseID), VenueID -> venues(VenueID)

### venues

Training locations.

| Column | Type | Notes |
|--------|------|-------|
| VenueID | INTEGER | **PK** (auto) |
| VenueName | TEXT | |
| ContactName | TEXT | |
| BusinessPhone | TEXT | |
| Address | TEXT | |
| City | TEXT | |
| StateProvince | TEXT | |
| ZIPPostal | TEXT | |
| email | TEXT | |
| CancellationPolicy | TEXT | |
| Active | TEXT | Yes/No |
| UnionStatus | TEXT | |
| Region | TEXT | |
| Votes | INTEGER | |

---

## Teams & Functions

### teams

Team definitions with demographic API branch mapping and hierarchy.

| Column | Type | Notes |
|--------|------|-------|
| id | TEXT | **PK**. e.g., Operations, Leaders, Coaching |
| name | TEXT | Display name |
| description | TEXT | Short description shown on dashboard |
| is_branch | INTEGER | 1 = branch team (shown in UI), 0 = internal/external |
| sort_order | INTEGER | Display order |
| level3_branch | TEXT | Maps to demographic API level3_branch value for auto-assignment |
| parent_team_id | TEXT | FK to teams(id) — hierarchy (e.g., Coaching -> Leaders) |

### functions

Organizational function definitions for role mapping.

| Column | Type | Notes |
|--------|------|-------|
| id | INTEGER | **PK** (auto) |
| category | TEXT | Function category |
| name | TEXT | Function name |
| description | TEXT | |

### functions_people

Junction table assigning people to organizational functions.

| Column | Type | Notes |
|--------|------|-------|
| function_id | INTEGER | FK to functions(id), cascade delete |
| person_id | TEXT | FK to people(IDIR) |

**PK:** (function_id, person_id)

---

## Taxonomies

### topics

Learning topic taxonomy with course counts.

| Column | Type | Notes |
|--------|------|-------|
| id | INTEGER | **PK** (auto) |
| name | TEXT | Unique |
| description | TEXT | |
| slug | TEXT | URL-safe identifier |
| display_order | INTEGER | Sort order |
| created_at | DATETIME | |

### audiences

Learner audience taxonomy. Same structure as topics.

### delivery_methods

Delivery method taxonomy. Same structure as topics.

---

## Partners

### partners

LearningHUB learning partners (from JSON seed data).

| Column | Type | Notes |
|--------|------|-------|
| id | INTEGER | **PK** |
| name | TEXT | |
| slug | TEXT | |
| description | TEXT | |
| link | TEXT | |
| employee_facing_contact | TEXT | |
| admin_contact_name | TEXT | Internal admin contact |
| admin_contact_email | TEXT | |
| admin_contact_phone | TEXT | |
| status | TEXT | active/inactive |

### partner_contacts

Normalized contacts for partners.

| Column | Type | Notes |
|--------|------|-------|
| id | INTEGER | **PK** (auto) |
| partner_id | INTEGER | FK to partners(id) |
| idir | TEXT | |
| email | TEXT | |
| name | TEXT | |
| title | TEXT | |
| role | TEXT | |
| added_at | TEXT | |

### development_partners

Development partners (distinct from LearningHUB partners).

| Column | Type | Notes |
|--------|------|-------|
| id | INTEGER | **PK** (auto) |
| status | TEXT | active/inactive |
| type | TEXT | Partner type |
| name | TEXT | |
| description | TEXT | |
| url | TEXT | |
| contact_name | TEXT | |
| contact_email | TEXT | |

### courses_development_partners

Junction table linking courses to development partners.

| Column | Type | Notes |
|--------|------|-------|
| id | INTEGER | **PK** (auto) |
| course_id | TEXT | FK to courses(CourseID) |
| development_partner_id | INTEGER | FK to development_partners(id), cascade delete |

---

## Junction Tables

### courses_people

Links courses to people (instructors, developers).

| Column | Type | Notes |
|--------|------|-------|
| CourseID | TEXT | FK to courses |
| IDIR | TEXT | FK to people |
| Role | TEXT | Person's role on the course |
| Date | TEXT | Association date |

**PK:** (CourseID, IDIR, Role, Date)

### classes_changes

Class-level change request tracking.

| Column | Type | Notes |
|--------|------|-------|
| creqID | TEXT | **PK** |
| ClassID | TEXT | FK to classes |
| CourseName | TEXT | |
| Field | TEXT | Changed field name |
| ChangeFrom | TEXT | Old value |
| ChangeTo | TEXT | New value |
| ReasonForChange | TEXT | |
| ChangeMadeBy | TEXT | |
| DateOfChange | TEXT | |

### classes_notes

Notes on classes.

| Column | Type | Notes |
|--------|------|-------|
| creqID | TEXT | **PK** |
| ClassID | TEXT | FK to classes |
| Note | TEXT | |

---

## Course Change Requests

### courses_changes

Structured course modification requests.

| Column | Type | Notes |
|--------|------|-------|
| changeid | TEXT | **PK** (CHG-...) |
| courseid | TEXT | FK to courses |
| category | TEXT | FK to courses_changes_categories |
| description | TEXT | |
| scope | TEXT | Minor, Moderate, Major (CHECK) |
| urgent | INTEGER | 0 or 1 |
| progress | TEXT | Not Started, In Progress, etc. |
| approval_status | TEXT | |
| assign_to | TEXT | IDIR of assignee |
| crm_ticket_reference | TEXT | |
| date_created | INTEGER | Unix timestamp |
| date_modified | INTEGER | Unix timestamp |
| created_by | TEXT | |
| modified_by | TEXT | |

### courses_changes_categories

Predefined categories for change requests.

| Column | Type | Notes |
|--------|------|-------|
| id | INTEGER | **PK** (auto) |
| category | TEXT | Unique name |
| guidance | TEXT | Help text for the category |
| active | INTEGER | 1 = active |
| sort_order | INTEGER | |

### courses_changes_comments

| Column | Type | Notes |
|--------|------|-------|
| id | INTEGER | **PK** (auto) |
| changeid | TEXT | FK to courses_changes, cascade delete |
| comment | TEXT | |
| created_by | TEXT | |
| created_at | INTEGER | Unix timestamp |

### courses_changes_timeline

Field-level change history.

| Column | Type | Notes |
|--------|------|-------|
| id | INTEGER | **PK** (auto) |
| changeid | TEXT | FK to courses_changes, cascade delete |
| field | TEXT | |
| previous_value | TEXT | |
| new_value | TEXT | |
| changed_by | TEXT | |
| changed_at | INTEGER | Unix timestamp |

### courses_changes_links

URLs associated with change requests.

| Column | Type | Notes |
|--------|------|-------|
| id | INTEGER | **PK** (auto) |
| changeid | TEXT | FK to courses_changes, cascade delete |
| url | TEXT | |
| description | TEXT | |
| created_at | INTEGER | Unix timestamp |

### courses_changes_files

File attachments on change requests.

| Column | Type | Notes |
|--------|------|-------|
| id | INTEGER | **PK** (auto) |
| changeid | TEXT | FK to courses_changes, cascade delete |
| filename | TEXT | Stored filename |
| original_filename | TEXT | Original upload name |
| uploaded_at | INTEGER | Unix timestamp |
| uploaded_by | TEXT | |

---

## Resource Reviews

### resource_reviews

Learning resource alignment reviews against BCPS learning principles.

| Column | Type | Notes |
|--------|------|-------|
| review_id | TEXT | **PK** (REV-...) |
| status | TEXT | Draft, Completed (CHECK) |
| created_at | TEXT | |
| created_by | TEXT | |
| updated_at | TEXT | |
| updated_by | TEXT | |
| resource_type | TEXT | |
| course_id | TEXT | FK to courses (optional) |
| resource_name | TEXT | |
| resource_owner | TEXT | |
| delivery_method | TEXT | |
| duration | TEXT | |
| audience | TEXT | |
| topic | TEXT | |
| learning_outcomes | TEXT | |
| notes | TEXT | |
| measurable_outcomes | TEXT | |
| organizational_baseline | TEXT | |
| learning_metric | TEXT | |
| support_changing_skills | TEXT | |
| principle_learner_centre | TEXT | Yes, No, Yes & No (CHECK) |
| principle_learner_centre_support | TEXT | |
| principle_business_priority | TEXT | Yes, No, Yes & No (CHECK) |
| principle_business_priority_support | TEXT | |
| principle_available_jit | TEXT | Yes, No, Yes & No (CHECK) |
| principle_available_jit_support | TEXT | |
| principle_empower_growth | TEXT | Yes, No, Yes & No (CHECK) |
| principle_empower_growth_support | TEXT | |
| principle_promote_connectedness | TEXT | Yes, No, Yes & No (CHECK) |
| principle_promote_connectedness_support | TEXT | |
| principle_anchor_content | TEXT | Yes, No, Yes & No (CHECK) |
| principle_anchor_content_support | TEXT | |
| principle_encourage_reflection | TEXT | Yes, No, Yes & No (CHECK) |
| principle_encourage_reflection_support | TEXT | |
| principle_overall_percent | INTEGER | 25, 50, 75, 100 (CHECK) |
| meets_accessibility | TEXT | Yes, No (CHECK) |
| meets_accessibility_detail | TEXT | |
| missing_content | TEXT | Yes, No (CHECK) |
| missing_content_detail | TEXT | |
| reduces_risk | TEXT | Yes, No (CHECK) |
| reduces_risk_detail | TEXT | |
| significant_reach | TEXT | Yes, No (CHECK) |
| significant_reach_detail | TEXT | |
| recommended_updates | TEXT | Critical Updates, If Time Allows (CHECK) |
| recommended_updates_detail | TEXT | |
| uncompleted_update_risk | TEXT | |
| resource_redirect | TEXT | Yes, No (CHECK) |
| resource_redirect_detail | TEXT | |

---

## Saved Queries

### saved_queries

Superadmin SQL query editor with parameterized execution.

| Column | Type | Notes |
|--------|------|-------|
| id | INTEGER | **PK** (auto) |
| name | TEXT | |
| description | TEXT | |
| sql_text | TEXT | SELECT-only SQL with {param} placeholders |
| parameters_json | TEXT | JSON array of parameter definitions |
| created_by | TEXT | |
| updated_by | TEXT | |
| created_at | TEXT | |
| updated_at | TEXT | |

---

## API Tokens

### api_tokens

Bearer tokens for programmatic API access. Stored as SHA-256 hashes.

| Column | Type | Notes |
|--------|------|-------|
| id | INTEGER | **PK** (auto) |
| token_hash | TEXT | SHA-256 hash of plaintext token (UNIQUE) |
| idir | TEXT | FK to people(IDIR) |
| name | TEXT | User-friendly token name |
| created_at | DATETIME | |
| last_used_at | DATETIME | Updated on each API request |
| expires_at | DATETIME | Optional expiry |
| rate_limit | INTEGER | Requests per minute (default 60) |

### api_rate_limits

Sliding-window rate limiting for API tokens.

| Column | Type | Notes |
|--------|------|-------|
| token_id | INTEGER | FK to api_tokens(id), cascade delete |
| window_start | DATETIME | |
| request_count | INTEGER | Default 1 |

**PK:** (token_id, window_start)

---

## Sync & Audit

### sync_runs

Execution log for ELM data sync operations.

| Column | Type | Notes |
|--------|------|-------|
| sync_id | INTEGER | **PK** (auto) |
| started_at | DATETIME | |
| completed_at | DATETIME | |
| status | TEXT | running, completed, error |
| feed_courses_processed | INTEGER | |
| database_courses_checked | INTEGER | |
| new_courses | INTEGER | |
| updated_courses | INTEGER | |
| reactivated_courses | INTEGER | |
| unchanged_courses | INTEGER | |
| removed_from_hub | INTEGER | |
| error_message | TEXT | |
| log_file_path | TEXT | |
| created_at | DATETIME | |

### course_changes

Field-level change log from sync operations (distinct from courses_changes).

| Column | Type | Notes |
|--------|------|-------|
| change_id | INTEGER | **PK** (auto) |
| sync_id | INTEGER | FK to sync_runs |
| course_id | TEXT | FK to courses |
| elm_course_id | TEXT | |
| course_name | TEXT | |
| change_type | TEXT | new, updated, reactivated, removed |
| field_name | TEXT | |
| old_value | TEXT | |
| new_value | TEXT | |
| change_reason | TEXT | |
| created_at | DATETIME | |

### audit_log

Automatic change tracking via SQLite triggers on all business tables.

| Column | Type | Notes |
|--------|------|-------|
| id | INTEGER | **PK** (auto) |
| event_type | TEXT | e.g., people.updated, courses.inserted |
| entity_type | TEXT | Table name |
| entity_id | TEXT | Primary key of changed row |
| action | TEXT | insert, update, delete |
| actor | TEXT | IDIR of user or "cli"/"system" |
| ip_address | TEXT | |
| changes_json | TEXT | JSON diff for updates (old/new values) |
| context_json | TEXT | Full row snapshot for inserts/deletes |
| created_at | TEXT | |

**Triggers exist on:** people, venues, courses, classes, topics, audiences, delivery_methods, teams, partners, partner_contacts, development_partners, courses_changes, resource_reviews, saved_queries, scheduling_terms, scheduling_classes, scheduling_assignments, leave_types, leave_entries, holiday_calendar

---

## Tentative Class Scheduling

### scheduling_terms

Planning periods for tentative class schedules. Status lifecycle: `draft` → `open` → `finalized` → `submitted`.

| Column | Type | Notes |
|--------|------|-------|
| `id` | INTEGER | PK (auto) |
| `name` | TEXT | e.g., "2026 Sep-Dec" |
| `start_date` | TEXT | First day of term |
| `end_date` | TEXT | Last day of term |
| `status` | TEXT | `draft`, `open`, `finalized`, `submitted` (CHECK) |
| `notes` | TEXT | Coordinator notes |
| `created_by` | TEXT | FK to people(IDIR) |
| `created_at`, `updated_at` | TEXT | Timestamps |

### scheduling_classes

Tentative class sessions within a term. Not real classes until submitted.

| Column | Type | Notes |
|--------|------|-------|
| `id` | INTEGER | PK (auto) |
| `term_id` | INTEGER | FK to scheduling_terms (cascade delete) |
| `CourseID` | TEXT | FK to courses |
| `start_date` | TEXT | Session date |
| `start_time`, `end_time` | TEXT | HH:mm format |
| `time_slot` | INTEGER | 1-5 slot ordering within a day |
| `series_id` | TEXT | Shared ID for recurring class groups |
| `delivery_method`, `dedicated`, `venue_city`, `webinar_link`, `platform` | TEXT | Class details |
| `min_enroll`, `max_enroll` | INTEGER | Enrollment bounds |
| `notes` | TEXT | Session notes |
| `created_by` | TEXT | IDIR |
| `created_at`, `updated_at` | TEXT | Timestamps |

### scheduling_assignments

Facilitator, tech, and onboard staff assignments with confirmation workflow.

| Column | Type | Notes |
|--------|------|-------|
| `id` | INTEGER | PK (auto) |
| `scheduling_class_id` | INTEGER | FK to scheduling_classes (cascade delete) |
| `IDIR` | TEXT | FK to people |
| `role` | TEXT | `facilitator`, `tech`, `onboard` (CHECK) |
| `status` | TEXT | `pending`, `confirmed`, `declined` (CHECK) |
| `tech_type` | TEXT | `full` or `start` (tech role only) |
| `tech_hours` | REAL | Workload hours (tech role only) |
| `responded_at` | TEXT | When the person responded |
| `response_note` | TEXT | Optional note |
| `assigned_by` | TEXT | IDIR of assigner |
| `assigned_at` | TEXT | Timestamp |

UNIQUE constraint: `(scheduling_class_id, IDIR, role)`.

### scheduling_frequencies

Normalized frequency lookup used by `course_scheduling_config` and (eventually) course-level auto-scheduling. `recurrence_pattern` values must be one of the four supported by `generateRecurrenceDates()` in `includes/scheduling_service.php` so a frequency can expand into a tentative class series. Audit triggers record all changes.

| Column | Type | Notes |
|--------|------|-------|
| `id` | INTEGER | PK (auto) |
| `slug` | TEXT | Unique machine-readable key (e.g. `weekly`) |
| `label` | TEXT | Display label (e.g. `Weekly`) |
| `recurrence_pattern` | TEXT | `daily` \| `weekly` \| `biweekly` \| `monthly` (CHECK) |
| `display_order` | INTEGER | Sort order in pickers |
| `is_active` | INTEGER | 0/1 — inactive rows are hidden from pickers |
| `description` | TEXT | Optional explainer |
| `created_at`, `updated_at` | TEXT | Timestamps |

Managed via `/scheduling/frequencies.php` (admin).

### course_scheduling_config

Course-level scheduling preferences (1:1 with courses). Audit triggers record all changes. Editable in-place from the `course.php?tab=scheduling` tab. The "who schedules" role is stored in `courses_people` with `Role='Scheduler'` (see `course_team_roles`).

| Column | Type | Notes |
|--------|------|-------|
| `CourseID` | TEXT | PK, FK to courses |
| `frequency_id` | INTEGER | FK to `scheduling_frequencies` |
| `webinar_platform` | TEXT | Teams, Zoom (meeting tool, not LMS platform) |
| `tech_support` | TEXT | Free-text: when tech support is needed |
| `facilitator_signup` | TEXT | Free-text: how facilitators get assigned |
| `updated_at` | TEXT | Last update |

Seeded from `import-data/course_scheduling_config.json` via `tools/import_scheduling_config.php`. The importer maps legacy free-text `frequency` strings ("1x per month", "weekly", ...) to `scheduling_frequencies.slug`; unmatched values are left NULL and logged.

### course_scheduling_notes

Historical scheduling notes for a course (parallel to `courses_notes`). Used for tracking "why we scheduled X this way" over time. Audit triggers record all changes.

| Column | Type | Notes |
|--------|------|-------|
| `id` | INTEGER | PK (auto) |
| `CourseID` | TEXT | FK to courses |
| `Note` | TEXT | Note body |
| `created_by` | TEXT | IDIR of author (`migration` / `import` for seeded rows) |
| `created_at`, `updated_at` | TEXT | Timestamps |

---

## Email

### email_templates

Editable email notification templates with placeholder tokens.

| Column | Type | Notes |
|--------|------|-------|
| id | INTEGER | **PK** (auto) |
| slug | TEXT | Unique identifier |
| event_trigger | TEXT | e.g., partner.requested |
| name | TEXT | |
| description | TEXT | |
| subject | TEXT | Supports {{placeholder}} tokens |
| body_html | TEXT | |
| body_text | TEXT | |
| recipient_type | TEXT | function, submitter, dynamic, superusers (CHECK) |
| recipient_function_id | INTEGER | FK to functions(id) |
| from_email | TEXT | Default: Corporate.Learning.NoReply@gov.bc.ca |
| is_active | INTEGER | 1 = active |
| allow_daily_digest | INTEGER NOT NULL DEFAULT 0 | 1 = eligible for the opt-in daily digest instead of immediate send |
| created_at | DATETIME | |
| updated_at | DATETIME | |

### email_log

Audit trail of every email send attempt.

| Column | Type | Notes |
|--------|------|-------|
| id | INTEGER | **PK** (auto) |
| template_id | INTEGER | FK to email_templates |
| template_slug | TEXT | |
| event_trigger | TEXT | |
| recipients | TEXT | |
| subject | TEXT | |
| body_preview | TEXT | |
| status | TEXT | sent, failed, skipped, queued, deferred (CHECK) — `deferred` means the item was staged into `notification_digest_items` for a daily digest |
| ches_tx_id | TEXT | CHES transaction ID |
| error_message | TEXT | |
| context_json | TEXT | |
| sent_by | TEXT | |
| sent_at | DATETIME | |

### notification_digest_items

Per-person, per-day staging for opted-in daily digest recipients. Items are moved from `pending` to `batched` (and linked to a single bundled `email_queue` row) by `tools/process_daily_notification_digests.php` when the scheduler clock matches `app_settings.digest_send_time`.

| Column | Type | Notes |
|--------|------|-------|
| id | INTEGER | **PK** (auto) |
| person_idir | TEXT | FK to `people.IDIR` |
| recipient_email | TEXT | Email as originally resolved |
| template_id | INTEGER | FK to `email_templates` |
| template_slug | TEXT | |
| event_trigger | TEXT | Used to group items when rendering the digest body |
| source_subject | TEXT | Pre-rendered subject captured at event time |
| source_body_text | TEXT | |
| source_body_html | TEXT | |
| context_json | TEXT | Full context — digest renderer prefers `view_url` / `course_url` / `admin_url` / `review_url` / `schedule_url` / `profile_url` for the line item link |
| digest_date | TEXT | `YYYY-MM-DD` target date |
| status | TEXT | `pending`, `batched`, `skipped`, `failed` (CHECK). Only `pending` is processed |
| email_queue_id | INTEGER | Set to the bundled `email_queue` row when the digest is built |
| batched_at | TEXT | |
| last_error | TEXT | |
| created_at | TEXT | |

No audit triggers (high-volume churn, self-auditing via `status` / `batched_at`).

---

## Access Control

### access_requests

User onboarding access requests.

| Column | Type | Notes |
|--------|------|-------|
| id | INTEGER | **PK** (auto) |
| idir | TEXT | Unique — one request per IDIR |
| name | TEXT | |
| email | TEXT | |
| title | TEXT | |
| phone | TEXT | |
| department | TEXT | |
| division | TEXT | |
| branch | TEXT | |
| api_response_json | TEXT | Demographic API response stored for reference |
| status | TEXT | Pending, Approved, Denied (CHECK) |
| reviewed_by | TEXT | |
| reviewed_at | TEXT | |
| created_at | TEXT | |

### app_settings

Key-value store for application settings. Values ending in `_encrypted` are encrypted with libsodium.

| Column | Type | Notes |
|--------|------|-------|
| key | TEXT | **PK** |
| value | TEXT | Plaintext or encrypted (base64 nonce+ciphertext) |

---

## Reference Tables

### platforms

Learning platforms (from JSON seed data).

| Column | Type | Notes |
|--------|------|-------|
| id | TEXT | **PK** |
| name | TEXT | |
| link | TEXT | |

---

## Full-Text Search

### courses_fts (FTS5 Virtual Table)

Full-text search index for courses. Auto-maintained by triggers on the courses table.

**Indexed columns:** CourseID, CourseName, CourseShort, CourseDescription, CourseAbstract, Topics, Keywords, Prerequisites

**Triggers:** courses_fts_insert (AFTER INSERT), courses_fts_update (AFTER UPDATE), courses_fts_delete (AFTER DELETE)

---

## Leave Calendar

### leave_types

Canonical leave type definitions. Seeded with 7 defaults.

| Column | Type | Notes |
|--------|------|-------|
| id | INTEGER | **PK** |
| code | TEXT | Unique short code (e.g., VAC, EDO, PAR) |
| name | TEXT | Display name |
| color | TEXT | Hex color for calendar cells |
| counts_against_vacation | INTEGER | 1 = vacation, 0 = other |
| active | INTEGER | 1 = available, 0 = hidden |
| display_order | INTEGER | Sort order |

### leave_entries

Leave records — one row per absence period.

| Column | Type | Notes |
|--------|------|-------|
| id | INTEGER | **PK** |
| person_idir | TEXT | FK to people |
| leave_type_id | INTEGER | FK to leave_types |
| start_date | TEXT | Y-m-d |
| end_date | TEXT | Y-m-d |
| start_portion | TEXT | `full`, `am`, or `pm` |
| end_portion | TEXT | `full`, `am`, or `pm` |
| notes | TEXT | |
| source | TEXT | `manual` or `import` |
| created_by | TEXT | FK to people |
| created_at | TEXT | |
| updated_at | TEXT | |

**Indexes:** person_idir, (start_date, end_date), leave_type_id

### holiday_calendar

Statutory holidays rendered on the calendar.

| Column | Type | Notes |
|--------|------|-------|
| id | INTEGER | **PK** |
| date | TEXT | Y-m-d, **UNIQUE** |
| name | TEXT | Holiday name |
| active | INTEGER | 1 = shown, 0 = hidden |

**Index:** date

Seeded with BC stat holidays for 2025-2027. See [Leave Calendar Reference](leave-calendar.md) for full details.

---

## Separate Databases

### newsletters.db

Newsletter and campaign management (separate database to avoid lock contention).

**Tables:** newsletters, subscriptions, subscription_history, email_campaigns, email_queue, newsletter_templates, last_sync

See `includes/newsletter_db.php` for connection.

### content_inventory.db

Production /Learning folder content inventory (separate database for scanner writes).

**Tables:** files, deletion_queue, scan_runs, summary_by_extension, summary_by_folder, summary_by_modified_year, summary_by_accessed_year

See `includes/content_inventory_db.php` for connection.
