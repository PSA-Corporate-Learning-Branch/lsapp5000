# Database Schema

> This page is generated from `database/schema.sql` by `tools/gen_schema_doc.php`. Do not edit it by hand — re-run the generator after a schema change. `database/schema.sql` is the canonical source.

The application uses SQLite. The main database holds 97 tables plus 3 FTS5 search tables and 1 views. Audit triggers (`audit_*`) mirror row changes into `audit_log`; they are numerous and generated alongside the tables, so they are not enumerated here — see the `CREATE TRIGGER audit_*` statements in `database/schema.sql`.

## Table groups

- **Core** — `classes`, `classes_notes`, `classes_people`, `courses`, `courses_links`, `courses_notes`, `courses_people`, `people`, `venues`
- **Taxonomies** — `audiences`, `completion_models`, `course_technologies`, `courses_course_technologies`, `courses_hosting_platforms`, `courses_learning_outcomes`, `courses_related_courses`, `delivery_methods`, `hosting_platforms`, `learning_outcomes`, `link_types`, `ministries`, `relationship_types`, `topics`
- **Partners & platforms** — `courses_development_partners`, `development_partners`, `partner_aliases`, `partner_contacts`, `partners`, `platforms`
- **Teams & functions** — `course_team_roles`, `functions`, `functions_people`, `functions_teams`, `teams`
- **Change requests** — `classes_changes`, `courses_changes`, `courses_changes_categories`, `courses_changes_comments`, `courses_changes_files`, `courses_changes_links`, `courses_changes_timeline`
- **Footer links** — `link_categories`, `links`
- **Access, settings & tokens** — `access_requests`, `app_settings`, `calendar_tokens`
- **Sync & audit** — `audit_log`, `course_changes`, `sync_runs`
- **Email & notifications** — `email_log`, `email_queue`, `email_templates`, `notification_digest_items`
- **Page feedback** — `page_feedback_attachments`, `page_feedback_comment_mentions`, `page_feedback_comments`, `page_feedback_relationships`, `page_feedback_sync_runs`, `page_feedback_threads`
- **Scheduling** — `course_scheduling_config`, `course_scheduling_notes`, `scheduling_assignments`, `scheduling_classes`, `scheduling_frequencies`, `scheduling_terms`
- **Leave calendar** — `holiday_calendar`, `leave_entries`, `leave_types`
- **Learner tracking** — `cohort_completions`, `cohort_enrollments`, `cohort_sessions`, `cohorts`, `completions`, `enrollments`, `facilitators`, `learners`, `scorm_data`, `session_attendance`, `sessions`
- **GitHub repo index** — `github_repos`, `repo_files`, `repo_index_runs`, `repo_links`
- **Documentation & tasks** — `course_repo_conversion_jobs`, `documentation_write_limits`, `github_docs`, `scheduled_tasks`
- **Other domains** — `resource_reviews`, `saved_queries`
- **Other tables** — `change_notification_bundles`, `doc_section_pages`, `doc_section_teams`, `doc_sections`, `documentation_bookmarks`, `documentation_page_owners`, `elm_course_stats`, `functions_documentation`

## Core

### `classes`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `class_id` | TEXT |  |  | PK |
| `status` | TEXT |  |  |  |
| `requested` | TEXT |  |  |  |
| `requested_by_person_id` | INTEGER |  |  | → people(id) |
| `dedicated` | TEXT |  |  |  |
| `course_id` | TEXT |  |  | → courses(course_id) |
| `course_name` | TEXT |  |  |  |
| `item_code` | TEXT |  |  |  |
| `start_date` | TEXT |  |  |  |
| `end_date` | TEXT |  |  |  |
| `times` | TEXT |  |  |  |
| `min_enroll` | INTEGER |  |  |  |
| `max_enroll` | INTEGER |  |  |  |
| `ship_date` | TEXT |  |  |  |
| `webinar_link` | TEXT |  |  |  |
| `webinar_date` | TEXT |  |  |  |
| `course_days` | TEXT |  |  |  |
| `enrolled` | INTEGER |  |  |  |
| `reserved_seats` | INTEGER |  |  |  |
| `pending_approval` | INTEGER |  |  |  |
| `waitlisted` | INTEGER |  |  |  |
| `dropped` | INTEGER |  |  |  |
| `venue_id` | INTEGER |  |  | → venues(venue_id) |
| `venue_name` | TEXT |  |  |  |
| `venue_city` | TEXT |  |  |  |
| `venue_address` | TEXT |  |  |  |
| `venue_postal_code` | TEXT |  |  |  |
| `venue_contact_name` | TEXT |  |  |  |
| `venue_phone` | TEXT |  |  |  |
| `venue_email` | TEXT |  |  |  |
| `venue_attention` | TEXT |  |  |  |
| `request_notes` | TEXT |  |  |  |
| `boxes` | INTEGER |  |  |  |
| `weight` | REAL |  |  |  |
| `courier` | TEXT |  |  |  |
| `tracking_out` | TEXT |  |  |  |
| `tracking_in` | TEXT |  |  |  |
| `attendance_returned` | TEXT |  |  |  |
| `evaluations_returned` | TEXT |  |  |  |
| `venue_notified` | TEXT |  |  |  |
| `modified` | TEXT |  |  |  |
| `modified_by_person_id` | INTEGER |  |  | → people(id) |
| `assigned_person_id` | INTEGER |  |  | → people(id) |
| `delivery_method` | TEXT |  |  |  |
| `region` | TEXT |  |  |  |
| `shipping_status` | TEXT |  |  |  |
| `pickup_in` | TEXT |  |  |  |
| `venue_cost` | TEXT |  |  |  |
| `venue_beo` | TEXT |  |  |  |
| `start_time` | TEXT |  |  |  |
| `end_time` | TEXT |  |  |  |
| `course_color` | TEXT |  |  |  |
| `evaluations_sent` | TEXT |  |  |  |
| `evaluations_link` | TEXT |  |  |  |

**Constraints:**
- `CHECK(status IN ('Active', 'Inactive', 'Closed', 'Cancelled', 'Deleted', 'Pending', 'Requested', 'Concluded'))`
- `CHECK(region IN ('LM', 'NBC', 'SBC', 'VI'))`

**Indexes:** `idx_classes_courseid`, `idx_classes_venueid`

### `classes_notes`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | TEXT |  |  | PK |
| `class_id` | TEXT |  |  | → classes(class_id) |
| `date` | TEXT |  |  |  |
| `noted_by_person_id` | INTEGER |  |  | → people(id) |
| `note` | TEXT |  |  |  |

**Indexes:** `idx_classes_notes_classid`

### `classes_people`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `class_id` | TEXT |  |  | PK → classes(class_id) |
| `role` | TEXT |  |  | PK |
| `person_id` | INTEGER | NOT NULL |  | PK → people(id) |
| `date` | TEXT |  |  | PK |
| `ended_at` | TEXT |  |  |  |

**Indexes:** `idx_classes_people_active`, `idx_classes_people_classid`, `idx_classes_people_one_active`, `idx_classes_people_person_id`

### `courses`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `course_id` | TEXT |  |  | PK |
| `status` | TEXT |  |  |  |
| `course_name` | TEXT |  |  |  |
| `course_short` | TEXT |  |  |  |
| `item_code` | TEXT |  |  |  |
| `class_days` | TEXT |  |  |  |
| `elm` | TEXT |  |  |  |
| `pre_work` | TEXT |  |  |  |
| `post_work` | TEXT |  |  |  |
| `course_notes` | TEXT |  |  |  |
| `requested` | TEXT |  |  |  |
| `requested_by_person_id` | INTEGER |  |  | → people(id) |
| `effective_date` | TEXT |  |  |  |
| `course_description` | TEXT |  |  |  |
| `course_abstract` | TEXT |  |  |  |
| `prerequisites` | TEXT |  |  |  |
| `keywords` | TEXT |  |  |  |
| `project_number` | TEXT |  |  |  |
| `responsibility` | TEXT |  |  |  |
| `service_line` | TEXT |  |  |  |
| `stob` | TEXT |  |  |  |
| `min_enroll` | INTEGER |  |  |  |
| `max_enroll` | INTEGER |  |  |  |
| `start_time` | TEXT |  |  |  |
| `end_time` | TEXT |  |  |  |
| `color` | TEXT |  |  |  |
| `featured` | INTEGER | NOT NULL | `0` |  |
| `evaluations_link` | TEXT |  |  |  |
| `learninghub_partner_id` | INTEGER |  |  | → partners(id) |
| `alchemer` | TEXT |  |  |  |
| `topic_id` | INTEGER |  |  | → topics(id) |
| `audience_id` | INTEGER |  |  | → audiences(id) |
| `delivery_method_id` | INTEGER |  |  | → delivery_methods(id) |
| `levels` | TEXT |  |  |  |
| `reporting` | TEXT |  |  |  |
| `path_lan` | TEXT |  |  |  |
| `path_staging` | TEXT |  |  |  |
| `path_live` | TEXT |  |  |  |
| `path_nik` | TEXT |  |  |  |
| `elm_course_id` | TEXT |  |  |  |
| `modified_at` | TEXT |  |  |  |
| `modified_by_person_id` | INTEGER |  |  | → people(id) |
| `platform` | TEXT |  |  |  |
| `hub_published` | INTEGER | NOT NULL | `0` |  |
| `registration_link` | TEXT |  |  |  |
| `course_name_slug` | TEXT |  |  |  |
| `open_access_optin` | INTEGER |  | `0` |  |
| `hub_include_sync` | INTEGER | NOT NULL | `1` |  |
| `hub_persistent` | INTEGER | NOT NULL | `0` |  |
| `hub_persist_state` | TEXT |  |  |  |
| `hub_persist_message` | TEXT |  |  |  |
| `hub_expires_at` | TEXT |  |  |  |
| `repository_url` | TEXT |  |  |  |
| `legacy_content_folder` | TEXT |  |  |  |
| `chefs_form_id` | TEXT |  |  |  |
| `legacy_content_source` | TEXT | NOT NULL | `'learning'` |  |
| `completion_model` | TEXT |  | `'undefined'` |  |
| `revoke_access_on_completion` | INTEGER |  | `0` |  |
| `repo_publish_target` | TEXT |  |  |  |
| `repo_published_at` | TEXT |  |  |  |
| `repo_published_ref` | TEXT |  |  |  |

**Constraints:**
- `CHECK(status IN ('Active', 'Inactive', 'Draft', 'Requested'))`
- `CHECK(featured IN (0, 1))`
- `CHECK(levels IN ('All Employees', 'Complementary', 'Core', 'Executive', 'Mandatory'))`
- `CHECK(hub_published IN (0, 1))`
- `CHECK(open_access_optin IN (0, 1))`
- `CHECK(hub_include_sync IN (0, 1))`
- `CHECK(hub_persistent IN (0, 1))`
- `CHECK(hub_persist_state IN ('active', 'inactive'))`
- `CHECK(revoke_access_on_completion IN (0, 1))`
- `CHECK(repo_publish_target IN ('private', 'public'))`

**Indexes:** `idx_courses_audience_id`, `idx_courses_delivery_method_id`, `idx_courses_topic_id`

### `courses_links`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `course_id` | TEXT | NOT NULL |  | → courses(course_id) |
| `url` | TEXT | NOT NULL |  |  |
| `link_type_id` | INTEGER |  |  | → link_types(id) |
| `description` | TEXT |  |  |  |
| `created_by_id` | INTEGER |  |  | → people(id) |
| `created_at` | TEXT | NOT NULL | `datetime('now', 'localtime')` |  |
| `updated_at` | TEXT |  |  |  |
| `sort_order` | INTEGER |  | `0` |  |

**Indexes:** `idx_courses_links_courseid`, `idx_courses_links_created_by_id`, `idx_courses_links_link_type_id`

### `courses_notes`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `course_id` | TEXT | NOT NULL |  | → courses(course_id) |
| `note` | TEXT | NOT NULL |  |  |
| `created_by_id` | INTEGER | NOT NULL |  | → people(id) |
| `created_at` | TEXT | NOT NULL | `datetime('now', 'localtime')` |  |
| `updated_at` | TEXT |  |  |  |

**Indexes:** `idx_courses_notes_courseid`, `idx_courses_notes_created_by_id`

### `courses_people`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `course_id` | TEXT |  |  | PK → courses(course_id) |
| `role` | TEXT |  |  | PK |
| `person_id` | INTEGER | NOT NULL |  | PK → people(id) |
| `date` | TEXT |  |  | PK |
| `ended_at` | TEXT |  |  |  |

**Indexes:** `idx_courses_people_active`, `idx_courses_people_courseid`, `idx_courses_people_one_active`, `idx_courses_people_person_id`

### `people`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `idir` | TEXT | NOT NULL |  |  |
| `id` | INTEGER |  |  | PK |
| `role` | TEXT |  |  |  |
| `name` | TEXT |  |  |  |
| `email` | TEXT |  |  |  |
| `status` | TEXT |  |  |  |
| `phone` | TEXT |  |  |  |
| `title` | TEXT |  |  |  |
| `super` | TEXT |  |  |  |
| `director` | TEXT |  |  |  |
| `pronouns` | TEXT |  |  |  |
| `colors` | TEXT |  |  |  |
| `istore` | TEXT |  |  |  |
| `kepler` | TEXT |  |  |  |
| `last_audited_at` | TEXT |  |  |  |
| `audit_flag` | TEXT |  |  |  |
| `level1_program` | TEXT |  |  |  |
| `level2_division` | TEXT |  |  |  |
| `level3_branch` | TEXT |  |  |  |
| `jobcode_desc` | TEXT |  |  |  |
| `preferred_name` | TEXT |  |  |  |
| `first_name` | TEXT |  |  |  |
| `last_name` | TEXT |  |  |  |
| `guid` | TEXT |  |  |  |
| `profile_image` | TEXT |  |  |  |
| `github_handle` | TEXT |  |  |  |
| `github_commits` | INTEGER |  | `0` |  |
| `github_prs` | INTEGER |  | `0` |  |
| `github_issues` | INTEGER |  | `0` |  |
| `github_last_synced` | TEXT |  |  |  |
| `last_accessed_at` | TEXT |  |  |  |
| `contractor_org` | TEXT |  |  |  |
| `role_level` | INTEGER | NOT NULL | `0` |  |
| `flex_schedule` | TEXT |  |  |  |
| `email_notification_mode` | TEXT | NOT NULL | `'instant'` |  |
| `annual_vacation_days` | INTEGER | NOT NULL | `20` |  |
| `is_external` | INTEGER | NOT NULL | `0` |  |
| `account_type` | TEXT | NOT NULL | `'staff'` |  |
| `dashboard_widgets` | TEXT |  |  |  |

**Constraints:**
- `CHECK(status IN ('Active', 'Inactive', 'On Hold'))`
- `CHECK(role_level IN (0, 1, 2))`
- `CHECK(email_notification_mode IN ('instant', 'daily_digest'))`
- `CHECK(is_external IN (0, 1))`
- `CHECK(account_type IN ('staff', 'partner', 'external'))`

**Indexes:** `idx_people_idir_nocase`, `idx_people_role`

### `venues`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `venue_id` | INTEGER |  |  | PK |
| `venue_name` | TEXT |  |  |  |
| `contact_name` | TEXT |  |  |  |
| `business_phone` | TEXT |  |  |  |
| `address` | TEXT |  |  |  |
| `city` | TEXT |  |  |  |
| `state_province` | TEXT |  |  |  |
| `zip_postal` | TEXT |  |  |  |
| `email` | TEXT |  |  |  |
| `cancellation_policy` | TEXT |  |  |  |
| `active` | INTEGER | NOT NULL | `0` |  |
| `union_status` | TEXT |  |  |  |
| `region` | TEXT |  |  |  |
| `votes` | INTEGER |  |  |  |

**Constraints:**
- `CHECK(active IN (0, 1))`

## Taxonomies

### `audiences`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `name` | TEXT | NOT NULL |  |  |
| `description` | TEXT |  |  |  |
| `slug` | TEXT |  |  |  |
| `display_order` | INTEGER |  | `0` |  |
| `created_at` | DATETIME |  | `datetime('now', 'localtime')` |  |

**Indexes:** `idx_audiences_name`

### `completion_models`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `slug` | TEXT | NOT NULL |  |  |
| `name` | TEXT | NOT NULL |  |  |
| `description` | TEXT |  |  |  |
| `badge_class` | TEXT |  |  |  |
| `display_order` | INTEGER | NOT NULL | `0` |  |
| `is_active` | INTEGER | NOT NULL | `1` |  |
| `is_public` | INTEGER | NOT NULL | `0` |  |
| `enables_enrollment` | INTEGER | NOT NULL | `1` |  |
| `enables_completion_tracking` | INTEGER | NOT NULL | `1` |  |
| `enables_cohorts` | INTEGER | NOT NULL | `0` |  |
| `default_completion_mode` | TEXT |  |  |  |
| `default_publish_target` | TEXT |  |  |  |
| `repo_template` | TEXT |  |  |  |
| `created_at` | TEXT | NOT NULL | `datetime('now', 'localtime')` |  |
| `updated_at` | TEXT |  |  |  |

**Constraints:**
- `CHECK(is_active IN (0, 1))`
- `CHECK(is_public IN (0, 1))`
- `CHECK(enables_enrollment IN (0, 1))`
- `CHECK(enables_completion_tracking IN (0, 1))`
- `CHECK(enables_cohorts IN (0, 1))`
- `CHECK(default_completion_mode IN ('content', 'attendance', 'hybrid'))`
- `CHECK(default_publish_target IN ('private', 'public'))`

**Indexes:** `idx_completion_models_active`

### `course_technologies`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `slug` | TEXT | NOT NULL |  |  |
| `name` | TEXT | NOT NULL |  |  |
| `description` | TEXT |  |  |  |
| `badge_class` | TEXT |  |  |  |
| `display_order` | INTEGER | NOT NULL | `0` |  |
| `is_active` | INTEGER | NOT NULL | `1` |  |
| `created_at` | TEXT | NOT NULL | `datetime('now', 'localtime')` |  |
| `updated_at` | TEXT |  |  |  |

**Constraints:**
- `CHECK(is_active IN (0, 1))`

**Indexes:** `idx_course_technologies_active`

### `courses_course_technologies`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `course_id` | TEXT | NOT NULL |  | PK → courses(course_id) |
| `course_technology_id` | INTEGER | NOT NULL |  | PK → course_technologies(id) |

**Indexes:** `idx_courses_course_technologies_tech`

### `courses_hosting_platforms`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `course_id` | TEXT | NOT NULL |  | PK → courses(course_id) |
| `hosting_platform_id` | INTEGER | NOT NULL |  | PK → hosting_platforms(id) |

**Indexes:** `idx_courses_hosting_platforms_platform`

### `courses_learning_outcomes`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `course_id` | TEXT | NOT NULL |  | PK → courses(course_id) |
| `learning_outcome_id` | INTEGER | NOT NULL |  | PK → learning_outcomes(id) |
| `display_order` | INTEGER | NOT NULL | `0` |  |
| `created_at` | TEXT | NOT NULL | `datetime('now', 'localtime')` |  |

**Indexes:** `idx_courses_learning_outcomes_outcome`

### `courses_related_courses`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `course_id` | TEXT | NOT NULL |  | PK → courses(course_id) |
| `related_course_id` | TEXT | NOT NULL |  | PK → courses(course_id) |
| `relationship_type_id` | INTEGER | NOT NULL |  | PK → relationship_types(id) |
| `created_at` | TEXT | NOT NULL | `datetime('now', 'localtime')` |  |

**Constraints:**
- `CHECK(course_id <> related_course_id)`

**Indexes:** `idx_courses_related_courses_related`, `idx_courses_related_courses_type`

### `delivery_methods`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `name` | TEXT | NOT NULL |  |  |
| `description` | TEXT |  |  |  |
| `slug` | TEXT |  |  |  |
| `display_order` | INTEGER |  | `0` |  |
| `created_at` | DATETIME |  | `datetime('now', 'localtime')` |  |

**Indexes:** `idx_delivery_methods_name`

### `hosting_platforms`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `slug` | TEXT | NOT NULL |  |  |
| `name` | TEXT | NOT NULL |  |  |
| `description` | TEXT |  |  |  |
| `badge_class` | TEXT |  |  |  |
| `display_order` | INTEGER | NOT NULL | `0` |  |
| `is_active` | INTEGER | NOT NULL | `1` |  |
| `created_at` | TEXT | NOT NULL | `datetime('now', 'localtime')` |  |
| `updated_at` | TEXT |  |  |  |

**Constraints:**
- `CHECK(is_active IN (0, 1))`

**Indexes:** `idx_hosting_platforms_active`

### `learning_outcomes`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `name` | TEXT | NOT NULL |  |  |
| `description` | TEXT |  |  |  |
| `slug` | TEXT |  |  |  |
| `display_order` | INTEGER |  | `0` |  |
| `created_at` | DATETIME |  | `datetime('now', 'localtime')` |  |

### `link_types`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `name` | TEXT | NOT NULL |  |  |
| `description` | TEXT |  |  |  |
| `slug` | TEXT |  |  |  |
| `url_type` | TEXT | NOT NULL | `'url'` |  |
| `display_order` | INTEGER |  | `0` |  |
| `created_at` | DATETIME |  | `datetime('now', 'localtime')` |  |

**Constraints:**
- `CHECK(url_type IN ('url', 'path'))`

### `ministries`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `acronym` | TEXT | NOT NULL |  |  |
| `name` | TEXT | NOT NULL |  |  |
| `sector` | TEXT | NOT NULL |  |  |
| `is_active` | INTEGER | NOT NULL | `1` |  |
| `created_at` | TEXT | NOT NULL | `datetime('now', 'localtime')` |  |
| `updated_at` | TEXT | NOT NULL | `datetime('now', 'localtime')` |  |

**Constraints:**
- `CHECK(length(trim(acronym)) > 0)`
- `CHECK(length(trim(name)) > 0)`
- `CHECK(length(trim(sector)) > 0)`
- `CHECK(is_active IN (0, 1))`

### `relationship_types`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `name` | TEXT | NOT NULL |  |  |
| `inverse_name` | TEXT |  |  |  |
| `description` | TEXT |  |  |  |
| `slug` | TEXT |  |  |  |
| `directionality` | TEXT | NOT NULL | `'directional'` |  |
| `display_order` | INTEGER |  | `0` |  |
| `created_at` | DATETIME |  | `datetime('now', 'localtime')` |  |

**Constraints:**
- `CHECK(directionality IN ('directional', 'symmetric'))`

### `topics`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `name` | TEXT | NOT NULL |  |  |
| `description` | TEXT |  |  |  |
| `slug` | TEXT |  |  |  |
| `display_order` | INTEGER |  | `0` |  |
| `created_at` | DATETIME |  | `datetime('now', 'localtime')` |  |

**Indexes:** `idx_topics_name`

## Partners & platforms

### `courses_development_partners`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `course_id` | TEXT | NOT NULL |  | → courses(course_id) |
| `development_partner_id` | INTEGER | NOT NULL |  | → development_partners(id) |

**Indexes:** `idx_courses_devpartners_course`, `idx_courses_devpartners_partner`

### `development_partners`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `status` | TEXT |  | `'active'` |  |
| `type` | TEXT |  | `'development'` |  |
| `name` | TEXT | NOT NULL |  |  |
| `description` | TEXT |  |  |  |
| `url` | TEXT |  |  |  |
| `contact_name` | TEXT |  |  |  |
| `contact_email` | TEXT |  |  |  |

**Constraints:**
- `CHECK(status IN ('active', 'inactive'))`
- `CHECK(type IN ('development', 'external', 'government'))`

### `partner_aliases`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `alias` | TEXT |  |  | PK |
| `partner_id` | INTEGER | NOT NULL |  | → partners(id) |
| `source` | TEXT |  |  |  |
| `notes` | TEXT |  |  |  |
| `created_at` | TEXT |  | `datetime('now', 'localtime')` |  |

**Indexes:** `idx_partner_aliases_partner`

### `partner_contacts`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `partner_id` | INTEGER |  |  | → partners(id) |
| `person_id` | INTEGER | NOT NULL |  | → people(id) |
| `role` | TEXT |  |  |  |
| `added_at` | TEXT |  |  |  |
| `retired_at` | TEXT |  |  |  |

**Indexes:** `idx_partner_contacts_partner_id`, `idx_partner_contacts_person_id`, `uq_partner_contacts_active`

### `partners`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `name` | TEXT |  |  |  |
| `slug` | TEXT |  |  |  |
| `description` | TEXT |  |  |  |
| `link` | TEXT |  |  |  |
| `employee_facing_contact` | TEXT |  |  |  |
| `status` | TEXT |  | `'active'` |  |

**Constraints:**
- `CHECK(status IN ('requested', 'active', 'inactive', 'rejected'))`

### `platforms`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | TEXT |  |  | PK |
| `name` | TEXT | NOT NULL |  |  |
| `description` | TEXT |  |  |  |
| `link` | TEXT |  |  |  |
| `slug` | TEXT |  |  |  |
| `display_order` | INTEGER |  | `0` |  |
| `created_at` | DATETIME |  | `datetime('now', 'localtime')` |  |

## Teams & functions

### `course_team_roles`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `name` | TEXT | NOT NULL |  |  |
| `description` | TEXT |  |  |  |
| `importance` | TEXT | NOT NULL | `'optional'` |  |
| `sort_order` | INTEGER |  | `0` |  |

**Constraints:**
- `CHECK(importance IN ('required', 'recommended', 'optional'))`

### `functions`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `category` | TEXT | NOT NULL |  |  |
| `name` | TEXT | NOT NULL |  |  |
| `description` | TEXT |  |  |  |

### `functions_people`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `function_id` | INTEGER | NOT NULL |  | PK → functions(id) |
| `person_id` | INTEGER | NOT NULL |  | PK → people(id) |

**Indexes:** `idx_functions_people_function`, `idx_functions_people_person_id`

### `functions_teams`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `function_id` | INTEGER | NOT NULL |  | PK → functions(id) |
| `team_id` | TEXT | NOT NULL |  | PK → teams(id) |

### `teams`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | TEXT |  |  | PK |
| `name` | TEXT | NOT NULL |  |  |
| `description` | TEXT |  |  |  |
| `is_branch` | INTEGER |  | `1` |  |
| `sort_order` | INTEGER |  | `0` |  |
| `level3_branch` | TEXT |  |  |  |
| `parent_team_id` | TEXT |  |  | → teams(id) |

**Constraints:**
- `CHECK(is_branch IN (0, 1))`

## Change requests

### `classes_changes`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | TEXT |  |  | PK |
| `class_id` | TEXT |  |  | → classes(class_id) |
| `course_name` | TEXT |  |  |  |
| `start_date` | TEXT |  |  |  |
| `city` | TEXT |  |  |  |
| `date_requested` | TEXT |  |  |  |
| `requested_by_person_id` | INTEGER |  |  | → people(id) |
| `status` | TEXT |  |  |  |
| `completed_by_person_id` | INTEGER |  |  | → people(id) |
| `completed_date` | TEXT |  |  |  |
| `request` | TEXT |  |  |  |
| `request_type` | TEXT |  |  |  |
| `response` | TEXT |  |  |  |
| `scheduled` | TEXT |  |  |  |

**Indexes:** `idx_classes_changes_classid`

### `courses_changes`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `changeid` | TEXT |  |  | PK |
| `courseid` | TEXT | NOT NULL |  | → courses(course_id) |
| `category` | TEXT | NOT NULL |  |  |
| `description` | TEXT |  |  |  |
| `scope` | TEXT |  |  |  |
| `urgent` | INTEGER |  | `0` |  |
| `progress` | TEXT |  | `'Not Started'` |  |
| `approval_status` | TEXT |  |  |  |
| `assign_to_id` | INTEGER |  |  | → people(id) |
| `crm_ticket_reference` | TEXT |  |  |  |
| `date_created` | INTEGER |  | `strftime('%s', 'now')` |  |
| `date_modified` | INTEGER |  | `strftime('%s', 'now')` |  |
| `created_by_id` | INTEGER |  |  | → people(id) |
| `modified_by_id` | INTEGER |  |  | → people(id) |
| `github_issue_number` | INTEGER |  |  |  |
| `github_issue_url` | TEXT |  |  |  |

**Constraints:**
- `CHECK(scope IN ('Minor', 'Moderate', 'Major', 'Unknown'))`
- `CHECK(progress IN ('Not Started', 'In Progress', 'In Review', 'Ready to Publish', 'Closed'))`
- `CHECK(approval_status IN ('Pending', 'Approved', 'On Hold', 'Not Required', 'Denied', ''))`

**Indexes:** `idx_changes_courseid`, `idx_changes_date`, `idx_changes_progress`, `idx_courses_changes_assign_to_id`, `idx_courses_changes_created_by_id`, `idx_courses_changes_modified_by_id`

### `courses_changes_categories`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `category` | TEXT | NOT NULL |  |  |
| `summary` | TEXT |  |  |  |
| `guidance` | TEXT |  |  |  |
| `active` | INTEGER |  | `1` |  |
| `sort_order` | INTEGER |  | `0` |  |

**Constraints:**
- `CHECK(active IN (0, 1))`

### `courses_changes_comments`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `changeid` | TEXT | NOT NULL |  | → courses_changes(changeid) |
| `comment` | TEXT | NOT NULL |  |  |
| `created_by_id` | INTEGER |  |  | → people(id) |
| `created_at` | INTEGER |  | `strftime('%s', 'now')` |  |

**Indexes:** `idx_changes_comments_created_by_id`, `idx_comments_changeid`

### `courses_changes_files`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `changeid` | TEXT | NOT NULL |  | → courses_changes(changeid) |
| `filename` | TEXT | NOT NULL |  |  |
| `original_filename` | TEXT |  |  |  |
| `uploaded_at` | INTEGER |  | `strftime('%s', 'now')` |  |
| `uploaded_by_id` | INTEGER |  |  | → people(id) |

**Indexes:** `idx_changes_files_uploaded_by_id`, `idx_files_changeid`

### `courses_changes_links`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `changeid` | TEXT | NOT NULL |  | → courses_changes(changeid) |
| `url` | TEXT | NOT NULL |  |  |
| `description` | TEXT |  |  |  |
| `created_at` | INTEGER |  | `strftime('%s', 'now')` |  |

**Indexes:** `idx_links_changeid`

### `courses_changes_timeline`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `changeid` | TEXT | NOT NULL |  | → courses_changes(changeid) |
| `field` | TEXT | NOT NULL |  |  |
| `previous_value` | TEXT |  |  |  |
| `new_value` | TEXT |  |  |  |
| `changed_by_id` | INTEGER |  |  | → people(id) |
| `changed_at` | INTEGER |  | `strftime('%s', 'now')` |  |

**Indexes:** `idx_changes_timeline_changed_by_id`, `idx_timeline_changeid`

## Footer links

### `link_categories`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `name` | TEXT | NOT NULL |  |  |
| `parent_id` | INTEGER |  |  | → link_categories(id) |
| `sort_order` | INTEGER |  | `0` |  |

### `links`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `category_id` | INTEGER | NOT NULL |  | → link_categories(id) |
| `title` | TEXT | NOT NULL |  |  |
| `url` | TEXT | NOT NULL |  |  |
| `description` | TEXT |  |  |  |
| `sort_order` | INTEGER |  | `0` |  |

**Indexes:** `idx_links_category`

## Access, settings & tokens

### `access_requests`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `idir` | TEXT | NOT NULL |  |  |
| `kind` | TEXT | NOT NULL | `'staff'` |  |
| `partner_id` | INTEGER |  |  | → partners(id) |
| `name` | TEXT |  |  |  |
| `email` | TEXT |  |  |  |
| `title` | TEXT |  |  |  |
| `phone` | TEXT |  |  |  |
| `department` | TEXT |  |  |  |
| `division` | TEXT |  |  |  |
| `branch` | TEXT |  |  |  |
| `api_response_json` | TEXT |  |  |  |
| `status` | TEXT | NOT NULL | `'Pending'` |  |
| `reviewed_by` | TEXT |  |  |  |
| `reviewed_at` | TEXT |  |  |  |
| `created_at` | TEXT | NOT NULL | `datetime('now', 'localtime')` |  |

**Constraints:**
- `CHECK(kind IN ('staff', 'partner_contact'))`
- `CHECK(status IN ('Pending', 'Approved', 'Denied'))`

**Indexes:** `idx_access_requests_idir`, `idx_access_requests_kind`, `idx_access_requests_status`, `uq_access_requests_scope`

### `app_settings`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `key` | TEXT |  |  | PK |
| `value` | TEXT |  |  |  |

### `calendar_tokens`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `token_hash` | TEXT | NOT NULL |  |  |
| `person_id` | INTEGER | NOT NULL |  | → people(id) |
| `scope` | TEXT | NOT NULL | `'firehose'` |  |
| `label` | TEXT |  |  |  |
| `created_at` | TEXT | NOT NULL | `datetime('now', 'localtime')` |  |
| `revoked_at` | TEXT |  |  |  |
| `expires_at` | TEXT |  |  |  |

**Constraints:**
- `CHECK(scope = 'firehose' OR scope LIKE 'course:%' OR scope LIKE 'team:%')`

**Indexes:** `idx_calendar_tokens_hash`, `idx_calendar_tokens_person`

## Sync & audit

### `audit_log`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `event_type` | TEXT | NOT NULL |  |  |
| `entity_type` | TEXT | NOT NULL |  |  |
| `entity_id` | TEXT |  |  |  |
| `action` | TEXT | NOT NULL |  |  |
| `actor` | TEXT |  |  |  |
| `ip_address` | TEXT |  |  |  |
| `changes_json` | TEXT |  |  |  |
| `context_json` | TEXT |  |  |  |
| `created_at` | TEXT | NOT NULL | `datetime('now', 'localtime')` |  |

**Indexes:** `idx_audit_log_actor`, `idx_audit_log_created`, `idx_audit_log_entity`

### `course_changes`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `change_id` | INTEGER |  |  | PK |
| `sync_id` | INTEGER | NOT NULL |  | → sync_runs(sync_id) |
| `course_id` | TEXT | NOT NULL |  | → courses(course_id) |
| `elm_course_id` | TEXT |  |  |  |
| `course_name` | TEXT |  |  |  |
| `change_type` | TEXT | NOT NULL |  |  |
| `field_name` | TEXT |  |  |  |
| `old_value` | TEXT |  |  |  |
| `new_value` | TEXT |  |  |  |
| `change_reason` | TEXT |  |  |  |
| `created_at` | DATETIME |  | `datetime('now', 'localtime')` |  |

**Indexes:** `idx_course_changes_course_id`, `idx_course_changes_created_at`, `idx_course_changes_sync_id`

### `sync_runs`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `sync_id` | INTEGER |  |  | PK |
| `sync_type` | TEXT | NOT NULL | `'course'` |  |
| `started_at` | DATETIME | NOT NULL |  |  |
| `completed_at` | DATETIME |  |  |  |
| `status` | TEXT | NOT NULL | `'running'` |  |
| `feed_courses_processed` | INTEGER |  | `0` |  |
| `database_courses_checked` | INTEGER |  | `0` |  |
| `new_courses` | INTEGER |  | `0` |  |
| `updated_courses` | INTEGER |  | `0` |  |
| `reactivated_courses` | INTEGER |  | `0` |  |
| `unchanged_courses` | INTEGER |  | `0` |  |
| `removed_from_hub` | INTEGER |  | `0` |  |
| `classes_parsed` | INTEGER |  | `0` |  |
| `classes_updated` | INTEGER |  | `0` |  |
| `error_message` | TEXT |  |  |  |
| `log_file_path` | TEXT |  |  |  |
| `created_at` | DATETIME |  | `datetime('now', 'localtime')` |  |

**Constraints:**
- `CHECK(sync_type IN ('course', 'enrolment'))`

**Indexes:** `idx_sync_runs_started_at`

## Email & notifications

### `email_log`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `template_id` | INTEGER |  |  | → email_templates(id) |
| `template_slug` | TEXT |  |  |  |
| `event_trigger` | TEXT |  |  |  |
| `recipients` | TEXT |  |  |  |
| `subject` | TEXT |  |  |  |
| `body_preview` | TEXT |  |  |  |
| `status` | TEXT | NOT NULL |  |  |
| `ches_tx_id` | TEXT |  |  |  |
| `error_message` | TEXT |  |  |  |
| `context_json` | TEXT |  |  |  |
| `sent_by` | TEXT |  |  |  |
| `sent_at` | DATETIME |  | `datetime('now', 'localtime')` |  |

**Constraints:**
- `CHECK(status IN ('sent', 'failed', 'skipped', 'queued', 'deferred'))`

**Indexes:** `idx_email_log_event`, `idx_email_log_sent_at`, `idx_email_log_status`, `idx_email_log_template`

### `email_queue`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `recipient_email` | TEXT | NOT NULL |  |  |
| `recipient_name` | TEXT |  |  |  |
| `subject` | TEXT | NOT NULL |  |  |
| `body_text` | TEXT | NOT NULL |  |  |
| `body_html` | TEXT |  |  |  |
| `status` | TEXT |  | `'pending'` |  |
| `attempts` | INTEGER |  | `0` |  |
| `max_attempts` | INTEGER |  | `3` |  |
| `last_error` | TEXT |  |  |  |
| `ches_tx_id` | TEXT |  |  |  |
| `context_json` | TEXT |  |  |  |
| `created_at` | DATETIME |  | `datetime('now', 'localtime')` |  |
| `sent_at` | DATETIME |  |  |  |

**Constraints:**
- `CHECK(status IN ('pending', 'sent', 'failed'))`

**Indexes:** `idx_email_queue_created`, `idx_email_queue_status`

### `email_templates`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `slug` | TEXT | NOT NULL |  |  |
| `event_trigger` | TEXT | NOT NULL |  |  |
| `name` | TEXT | NOT NULL |  |  |
| `description` | TEXT |  |  |  |
| `subject` | TEXT | NOT NULL |  |  |
| `body_html` | TEXT |  |  |  |
| `body_text` | TEXT |  |  |  |
| `recipient_type` | TEXT | NOT NULL |  |  |
| `recipient_function_id` | INTEGER |  |  | → functions(id) |
| `from_email` | TEXT |  | `'Corporate.Learning.NoReply@gov.bc.ca'` |  |
| `is_active` | INTEGER |  | `1` |  |
| `allow_daily_digest` | INTEGER | NOT NULL | `0` |  |
| `created_at` | DATETIME |  | `datetime('now', 'localtime')` |  |
| `updated_at` | DATETIME |  | `datetime('now', 'localtime')` |  |

**Constraints:**
- `CHECK(recipient_type IN ('function', 'submitter', 'dynamic', 'superusers'))`
- `CHECK(is_active IN (0, 1))`
- `CHECK(allow_daily_digest IN (0, 1))`

**Indexes:** `idx_email_templates_event`, `idx_email_templates_slug`

### `notification_digest_items`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `person_id` | INTEGER | NOT NULL |  | → people(id) |
| `recipient_email` | TEXT | NOT NULL |  |  |
| `template_id` | INTEGER |  |  | → email_templates(id) |
| `template_slug` | TEXT | NOT NULL |  |  |
| `event_trigger` | TEXT | NOT NULL |  |  |
| `source_subject` | TEXT | NOT NULL |  |  |
| `source_body_text` | TEXT |  |  |  |
| `source_body_html` | TEXT |  |  |  |
| `context_json` | TEXT |  |  |  |
| `digest_date` | TEXT | NOT NULL |  |  |
| `status` | TEXT | NOT NULL | `'pending'` |  |
| `email_queue_id` | INTEGER |  |  |  |
| `batched_at` | TEXT |  |  |  |
| `last_error` | TEXT |  |  |  |
| `created_at` | TEXT | NOT NULL | `datetime('now', 'localtime')` |  |

**Constraints:**
- `CHECK(status IN ('pending', 'batched', 'skipped', 'failed'))`

**Indexes:** `idx_notification_digest_items_pending`, `idx_notification_digest_items_person`, `idx_notification_digest_items_person_id`

## Page feedback

### `page_feedback_attachments`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `thread_id` | INTEGER | NOT NULL |  | → page_feedback_threads(id) |
| `comment_id` | INTEGER |  |  | → page_feedback_comments(id) |
| `filename` | TEXT | NOT NULL |  |  |
| `mime_type` | TEXT | NOT NULL |  |  |
| `size_bytes` | INTEGER | NOT NULL |  |  |
| `storage_path` | TEXT | NOT NULL |  |  |
| `sha256` | TEXT | NOT NULL |  |  |
| `created_by` | TEXT | NOT NULL |  |  |
| `created_at` | TEXT | NOT NULL | `datetime('now', 'localtime')` |  |

**Indexes:** `idx_page_feedback_attachments_sha`, `idx_page_feedback_attachments_thread`

### `page_feedback_comment_mentions`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `comment_id` | INTEGER | NOT NULL |  | → page_feedback_comments(id) |
| `mentioned_idir` | TEXT | NOT NULL |  |  |
| `notified_at` | TEXT |  |  |  |
| `skip_reason` | TEXT |  |  |  |
| `created_at` | TEXT | NOT NULL | `datetime('now', 'localtime')` |  |

**Indexes:** `idx_page_feedback_comment_mentions_idir`

### `page_feedback_comments`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `thread_id` | INTEGER | NOT NULL |  | → page_feedback_threads(id) |
| `body` | TEXT | NOT NULL |  |  |
| `created_by` | TEXT | NOT NULL |  |  |
| `created_at` | TEXT | NOT NULL | `datetime('now', 'localtime')` |  |
| `updated_at` | TEXT |  |  |  |
| `source` | TEXT | NOT NULL | `'local'` |  |
| `github_comment_id` | INTEGER |  |  |  |
| `github_comment_url` | TEXT |  |  |  |
| `github_last_synced_at` | TEXT |  |  |  |
| `sync_status` | TEXT | NOT NULL | `'pending'` |  |
| `sync_error` | TEXT |  |  |  |

**Constraints:**
- `CHECK(source IN ('local', 'github'))`
- `CHECK(sync_status IN ('pending', 'synced', 'error'))`

**Indexes:** `idx_page_feedback_comments_thread`

### `page_feedback_relationships`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `source_id` | INTEGER | NOT NULL |  | → page_feedback_threads(id) |
| `target_id` | INTEGER | NOT NULL |  | → page_feedback_threads(id) |
| `type` | TEXT | NOT NULL |  |  |
| `created_by` | TEXT | NOT NULL |  |  |
| `created_at` | TEXT | NOT NULL | `datetime('now', 'localtime')` |  |
| `github_synced` | INTEGER | NOT NULL | `0` |  |
| `github_last_synced_at` | TEXT |  |  |  |
| `sync_error` | TEXT |  |  |  |

**Constraints:**
- `CHECK(type IN ('parent', 'blocks'))`
- `CHECK(github_synced IN (0, 1))`
- `CHECK(source_id <> target_id)`

**Indexes:** `idx_page_feedback_relationships_source`, `idx_page_feedback_relationships_target`

### `page_feedback_sync_runs`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `direction` | TEXT | NOT NULL |  |  |
| `status` | TEXT | NOT NULL |  |  |
| `started_at` | TEXT | NOT NULL | `datetime('now', 'localtime')` |  |
| `finished_at` | TEXT |  |  |  |
| `items_processed` | INTEGER | NOT NULL | `0` |  |
| `items_failed` | INTEGER | NOT NULL | `0` |  |
| `log_json` | TEXT |  |  |  |

**Constraints:**
- `CHECK(direction IN ('push', 'pull', 'repair'))`
- `CHECK(status IN ('running', 'success', 'partial', 'error'))`

### `page_feedback_threads`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `site_key` | TEXT | NOT NULL | `'lsapp'` |  |
| `page_url` | TEXT | NOT NULL |  |  |
| `page_path` | TEXT | NOT NULL |  |  |
| `page_title` | TEXT |  |  |  |
| `selector` | TEXT |  |  |  |
| `selector_text` | TEXT |  |  |  |
| `selector_hash` | TEXT |  |  |  |
| `anchor_text_before` | TEXT |  |  |  |
| `anchor_text_after` | TEXT |  |  |  |
| `x` | INTEGER |  |  |  |
| `y` | INTEGER |  |  |  |
| `anchor_offset_x` | REAL |  |  |  |
| `anchor_offset_y` | REAL |  |  |  |
| `anchor_strategies` | TEXT |  |  |  |
| `viewport_width` | INTEGER |  |  |  |
| `viewport_height` | INTEGER |  |  |  |
| `scroll_x` | INTEGER | NOT NULL | `0` |  |
| `scroll_y` | INTEGER | NOT NULL | `0` |  |
| `note_title` | TEXT |  |  |  |
| `note_body` | TEXT | NOT NULL |  |  |
| `original_text` | TEXT |  |  |  |
| `proposed_text` | TEXT |  |  |  |
| `priority` | TEXT | NOT NULL | `'normal'` |  |
| `status` | TEXT | NOT NULL | `'new'` |  |
| `visibility` | TEXT | NOT NULL | `'internal'` |  |
| `created_by` | TEXT | NOT NULL |  |  |
| `created_at` | TEXT | NOT NULL | `datetime('now', 'localtime')` |  |
| `updated_at` | TEXT |  |  |  |
| `resolved_at` | TEXT |  |  |  |
| `resolved_by` | TEXT |  |  |  |
| `github_owner` | TEXT |  |  |  |
| `github_repo` | TEXT |  |  |  |
| `github_issue_number` | INTEGER |  |  |  |
| `github_issue_url` | TEXT |  |  |  |
| `github_issue_node_id` | TEXT |  |  |  |
| `github_state` | TEXT |  |  |  |
| `github_labels_json` | TEXT |  |  |  |
| `github_assignees_json` | TEXT |  |  |  |
| `github_milestone_number` | INTEGER |  |  |  |
| `github_last_synced_at` | TEXT |  |  |  |
| `sync_status` | TEXT | NOT NULL | `'pending'` |  |
| `sync_error` | TEXT |  |  |  |

**Constraints:**
- `CHECK(priority IN ('low', 'normal', 'high', 'critical'))`
- `CHECK(status IN ('new', 'backlog', 'in_progress', 'closed', 'archived'))`
- `CHECK(visibility IN ('internal', 'team'))`
- `CHECK(sync_status IN ('pending', 'synced', 'error', 'orphaned'))`

**Indexes:** `idx_page_feedback_threads_created_by`, `idx_page_feedback_threads_issue`, `idx_page_feedback_threads_path_status`, `idx_page_feedback_threads_sync_status`

## Scheduling

### `course_scheduling_config`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `course_id` | TEXT |  |  | PK → courses(course_id) |
| `frequency_id` | INTEGER |  |  | → scheduling_frequencies(id) |
| `webinar_platform` | TEXT |  |  |  |
| `tech_support` | TEXT |  |  |  |
| `facilitator_signup` | TEXT |  |  |  |
| `updated_at` | TEXT |  |  |  |

### `course_scheduling_notes`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `course_id` | TEXT | NOT NULL |  | → courses(course_id) |
| `note` | TEXT | NOT NULL |  |  |
| `created_by_id` | INTEGER | NOT NULL |  | → people(id) |
| `created_at` | TEXT | NOT NULL | `datetime('now', 'localtime')` |  |
| `updated_at` | TEXT |  |  |  |

**Indexes:** `idx_course_scheduling_notes_course_id`, `idx_course_scheduling_notes_created_by_id`

### `scheduling_assignments`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `scheduling_class_id` | INTEGER | NOT NULL |  | → scheduling_classes(id) |
| `person_id` | INTEGER | NOT NULL |  | → people(id) |
| `role` | TEXT | NOT NULL | `'facilitator'` |  |
| `status` | TEXT | NOT NULL | `'pending'` |  |
| `responded_at` | TEXT |  |  |  |
| `response_note` | TEXT |  |  |  |
| `tech_type` | TEXT |  |  |  |
| `tech_hours` | REAL |  |  |  |
| `assigned_by` | TEXT | NOT NULL |  |  |
| `assigned_at` | TEXT | NOT NULL | `datetime('now', 'localtime')` |  |

**Constraints:**
- `CHECK(role IN ('facilitator', 'tech', 'onboard'))`
- `CHECK(status IN ('pending', 'confirmed', 'declined'))`
- `CHECK(tech_type IS NULL OR tech_type IN ('full', 'start'))`

**Indexes:** `idx_scheduling_assignments_class`, `idx_scheduling_assignments_person_id`

### `scheduling_classes`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `term_id` | INTEGER | NOT NULL |  | → scheduling_terms(id) |
| `course_id` | TEXT | NOT NULL |  | → courses(course_id) |
| `start_date` | TEXT | NOT NULL |  |  |
| `start_time` | TEXT | NOT NULL | `'09:00'` |  |
| `end_time` | TEXT | NOT NULL | `'12:00'` |  |
| `time_slot` | INTEGER | NOT NULL | `1` |  |
| `delivery_method` | TEXT |  |  |  |
| `dedicated` | TEXT |  | `'ELM'` |  |
| `venue_city` | TEXT |  |  |  |
| `webinar_link` | TEXT |  |  |  |
| `platform` | TEXT |  |  |  |
| `min_enroll` | INTEGER |  |  |  |
| `max_enroll` | INTEGER |  |  |  |
| `notes` | TEXT |  |  |  |
| `series_id` | TEXT |  |  |  |
| `created_by` | TEXT | NOT NULL |  |  |
| `created_at` | TEXT | NOT NULL | `datetime('now', 'localtime')` |  |
| `updated_at` | TEXT |  |  |  |

**Indexes:** `idx_scheduling_classes_date`, `idx_scheduling_classes_series`, `idx_scheduling_classes_term`

### `scheduling_frequencies`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `slug` | TEXT | NOT NULL |  |  |
| `label` | TEXT | NOT NULL |  |  |
| `recurrence_pattern` | TEXT | NOT NULL |  |  |
| `display_order` | INTEGER | NOT NULL | `0` |  |
| `is_active` | INTEGER | NOT NULL | `1` |  |
| `description` | TEXT |  |  |  |
| `created_at` | TEXT | NOT NULL | `datetime('now', 'localtime')` |  |
| `updated_at` | TEXT |  |  |  |

**Constraints:**
- `CHECK(recurrence_pattern IN ('daily','weekly','biweekly','monthly'))`

### `scheduling_terms`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `name` | TEXT | NOT NULL |  |  |
| `start_date` | TEXT | NOT NULL |  |  |
| `end_date` | TEXT | NOT NULL |  |  |
| `status` | TEXT | NOT NULL | `'draft'` |  |
| `notes` | TEXT |  |  |  |
| `created_by_id` | INTEGER | NOT NULL |  | → people(id) |
| `created_at` | TEXT | NOT NULL | `datetime('now', 'localtime')` |  |
| `updated_at` | TEXT |  |  |  |

**Constraints:**
- `CHECK(status IN ('draft', 'open', 'finalized', 'submitted'))`

**Indexes:** `idx_scheduling_terms_created_by_id`

## Leave calendar

### `holiday_calendar`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `date` | TEXT | NOT NULL |  |  |
| `name` | TEXT | NOT NULL |  |  |
| `active` | INTEGER | NOT NULL | `1` |  |

**Indexes:** `idx_holiday_calendar_date`

### `leave_entries`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `person_id` | INTEGER | NOT NULL |  | → people(id) |
| `leave_type_id` | INTEGER | NOT NULL |  | → leave_types(id) |
| `start_date` | TEXT | NOT NULL |  |  |
| `end_date` | TEXT | NOT NULL |  |  |
| `start_portion` | TEXT | NOT NULL | `'full'` |  |
| `end_portion` | TEXT | NOT NULL | `'full'` |  |
| `notes` | TEXT |  |  |  |
| `source` | TEXT | NOT NULL | `'manual'` |  |
| `created_by_id` | INTEGER |  |  | → people(id) |
| `created_at` | TEXT | NOT NULL | `datetime('now', 'localtime')` |  |
| `updated_at` | TEXT |  |  |  |

**Constraints:**
- `CHECK(start_portion IN ('full', 'am', 'pm'))`
- `CHECK(end_portion IN ('full', 'am', 'pm'))`
- `CHECK(source IN ('manual', 'import'))`

**Indexes:** `idx_leave_entries_created_by_id`, `idx_leave_entries_dates`, `idx_leave_entries_person_id`, `idx_leave_entries_type`

### `leave_types`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `code` | TEXT | NOT NULL |  |  |
| `name` | TEXT | NOT NULL |  |  |
| `color` | TEXT | NOT NULL | `'#0d6efd'` |  |
| `counts_against_vacation` | INTEGER | NOT NULL | `0` |  |
| `active` | INTEGER | NOT NULL | `1` |  |
| `display_order` | INTEGER | NOT NULL | `0` |  |

## Learner tracking

### `cohort_completions`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `cohort_enrollment_id` | INTEGER | NOT NULL |  | → cohort_enrollments(id) |
| `completed_at` | TEXT | NOT NULL | `datetime('now', 'localtime')` |  |
| `completion_type` | TEXT | NOT NULL |  |  |
| `completed_by` | TEXT |  |  |  |
| `sessions_total` | INTEGER |  |  |  |
| `sessions_attended` | INTEGER |  |  |  |
| `sessions_required` | INTEGER |  |  |  |
| `content_completed_at` | TEXT |  |  |  |
| `posted_to_elm` | INTEGER |  | `0` |  |
| `posted_at` | TEXT |  |  |  |
| `post_response` | TEXT |  |  |  |
| `notes` | TEXT |  |  |  |

**Constraints:**
- `CHECK(completion_type IN ('content', 'attendance', 'hybrid', 'admin'))`
- `CHECK(posted_to_elm IN (0, 1))`

### `cohort_enrollments`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `cohort_id` | INTEGER | NOT NULL |  | → cohorts(id) |
| `learner_guid` | TEXT | NOT NULL |  | → learners(guid) |
| `elm_enrolment_id` | TEXT |  |  |  |
| `status` | TEXT |  | `'active'` |  |
| `created_at` | TEXT | NOT NULL | `datetime('now', 'localtime')` |  |
| `updated_at` | TEXT |  |  |  |

**Constraints:**
- `CHECK(status IN ('active', 'completed', 'withdrawn'))`

**Indexes:** `idx_cohort_enrollments_cohort`, `idx_cohort_enrollments_learner`

### `cohort_sessions`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `cohort_id` | INTEGER | NOT NULL |  | → cohorts(id) |
| `name` | TEXT | NOT NULL |  |  |
| `session_number` | INTEGER | NOT NULL |  |  |
| `session_date` | TEXT |  |  |  |
| `duration_minutes` | INTEGER |  |  |  |
| `location` | TEXT |  |  |  |
| `meeting_link` | TEXT |  |  |  |
| `materials` | TEXT |  |  |  |
| `notes` | TEXT |  |  |  |
| `created_at` | TEXT | NOT NULL | `datetime('now', 'localtime')` |  |

**Indexes:** `idx_cohort_sessions_cohort`, `idx_cohort_sessions_date`

### `cohorts`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `course_id` | TEXT | NOT NULL |  | → courses(course_id) |
| `name` | TEXT | NOT NULL |  |  |
| `elm_course_id` | TEXT |  |  |  |
| `completion_mode` | TEXT |  | `'attendance'` |  |
| `sessions_required` | INTEGER |  |  |  |
| `auto_complete` | INTEGER |  | `1` |  |
| `excused_counts` | INTEGER |  | `1` |  |
| `facilitator_name` | TEXT |  |  |  |
| `facilitator_email` | TEXT |  |  |  |
| `start_date` | TEXT |  |  |  |
| `end_date` | TEXT |  |  |  |
| `notes` | TEXT |  |  |  |
| `active` | INTEGER |  | `1` |  |
| `created_at` | TEXT | NOT NULL | `datetime('now', 'localtime')` |  |
| `updated_at` | TEXT |  |  |  |

**Constraints:**
- `CHECK(completion_mode IN ('content', 'attendance', 'hybrid'))`
- `CHECK(auto_complete IN (0, 1))`
- `CHECK(excused_counts IN (0, 1))`
- `CHECK(active IN (0, 1))`

**Indexes:** `idx_cohorts_course`, `idx_cohorts_elm_course_id`

### `completions`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `enrollment_id` | INTEGER | NOT NULL |  | → enrollments(id) |
| `completed_at` | TEXT | NOT NULL | `datetime('now', 'localtime')` |  |
| `posted_to_elm` | INTEGER |  | `0` |  |
| `posted_at` | TEXT |  |  |  |
| `post_response` | TEXT |  |  |  |

**Constraints:**
- `CHECK(posted_to_elm IN (0, 1))`

### `enrollments`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `learner_guid` | TEXT | NOT NULL |  | → learners(guid) |
| `course_id` | TEXT | NOT NULL |  | → courses(course_id) |
| `elm_enrolment_id` | INTEGER |  |  |  |
| `class_code` | TEXT |  |  |  |
| `status` | TEXT | NOT NULL | `'active'` |  |
| `enrolled_at` | TEXT | NOT NULL | `datetime('now', 'localtime')` |  |
| `updated_at` | TEXT | NOT NULL | `datetime('now', 'localtime')` |  |

**Constraints:**
- `CHECK(status IN ('active', 'suspended', 'completed'))`

**Indexes:** `idx_enrollments_course`, `idx_enrollments_learner`, `idx_enrollments_status`

### `facilitators`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `learner_guid` | TEXT | NOT NULL |  | → learners(guid) |
| `cohort_id` | INTEGER | NOT NULL |  | → cohorts(id) |
| `created_at` | TEXT | NOT NULL | `datetime('now', 'localtime')` |  |
| `created_by` | TEXT |  |  |  |

**Indexes:** `idx_facilitators_cohort`, `idx_facilitators_learner`

### `learners`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `guid` | TEXT |  |  | PK |
| `idir` | TEXT |  |  |  |
| `email` | TEXT |  |  |  |
| `first_name` | TEXT |  |  |  |
| `last_name` | TEXT |  |  |  |
| `created_at` | TEXT | NOT NULL | `datetime('now', 'localtime')` |  |
| `updated_at` | TEXT | NOT NULL | `datetime('now', 'localtime')` |  |

**Indexes:** `idx_learners_email`, `idx_learners_idir`

### `scorm_data`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `enrollment_id` | INTEGER | NOT NULL |  | → enrollments(id) |
| `lesson_status` | TEXT |  |  |  |
| `lesson_location` | TEXT |  |  |  |
| `score_raw` | REAL |  |  |  |
| `score_min` | REAL |  |  |  |
| `score_max` | REAL |  |  |  |
| `total_time` | TEXT |  |  |  |
| `suspend_data` | TEXT |  |  |  |
| `entry` | TEXT |  |  |  |
| `exit_status` | TEXT |  |  |  |
| `created_at` | TEXT | NOT NULL | `datetime('now', 'localtime')` |  |
| `updated_at` | TEXT | NOT NULL | `datetime('now', 'localtime')` |  |

**Indexes:** `idx_scorm_data_enrollment`

### `session_attendance`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `session_id` | INTEGER | NOT NULL |  | → cohort_sessions(id) |
| `learner_guid` | TEXT | NOT NULL |  | → learners(guid) |
| `status` | TEXT |  | `'unmarked'` |  |
| `marked_by` | TEXT |  |  |  |
| `marked_at` | TEXT |  |  |  |
| `notes` | TEXT |  |  |  |

**Constraints:**
- `CHECK(status IN ('unmarked', 'present', 'absent', 'excused'))`

**Indexes:** `idx_session_attendance_learner`, `idx_session_attendance_session`

### `sessions`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | TEXT |  |  | PK |
| `data` | TEXT | NOT NULL | `''` |  |
| `expires_at` | TEXT | NOT NULL |  |  |
| `updated_at` | TEXT | NOT NULL | `datetime('now', 'localtime')` |  |

**Indexes:** `idx_sessions_expires`

## GitHub repo index

### `github_repos`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `full_name` | TEXT | NOT NULL |  |  |
| `name` | TEXT | NOT NULL |  |  |
| `default_branch` | TEXT |  |  |  |
| `visibility` | TEXT |  |  |  |
| `archived` | INTEGER | NOT NULL | `0` |  |
| `size_kb` | INTEGER | NOT NULL | `0` |  |
| `pushed_at` | TEXT |  |  |  |
| `topics` | TEXT | NOT NULL | `''` |  |
| `enumerated_at` | TEXT | NOT NULL |  |  |
| `indexed_ref` | TEXT |  |  |  |
| `indexed_pushed_at` | TEXT |  |  |  |
| `indexed_at` | TEXT |  |  |  |
| `index_error` | TEXT |  |  |  |
| `exclude_from_index` | INTEGER | NOT NULL | `0` |  |

### `repo_files`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `repo_id` | INTEGER | NOT NULL |  | → github_repos(id) |
| `path` | TEXT | NOT NULL |  |  |
| `name` | TEXT | NOT NULL |  |  |
| `extension` | TEXT |  |  |  |
| `size_bytes` | INTEGER | NOT NULL | `0` |  |
| `content` | TEXT | NOT NULL | `''` |  |
| `content_hash` | TEXT | NOT NULL | `''` |  |
| `encoding` | TEXT |  |  |  |
| `indexed_at` | TEXT | NOT NULL |  |  |

### `repo_index_runs`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `run_type` | TEXT | NOT NULL | `'incremental'` |  |
| `started_at` | TEXT | NOT NULL |  |  |
| `completed_at` | TEXT |  |  |  |
| `repos_enumerated` | INTEGER | NOT NULL | `0` |  |
| `repos_indexed` | INTEGER | NOT NULL | `0` |  |
| `repos_failed` | INTEGER | NOT NULL | `0` |  |
| `files_indexed` | INTEGER | NOT NULL | `0` |  |
| `links_extracted` | INTEGER | NOT NULL | `0` |  |
| `worklist_remaining` | INTEGER | NOT NULL | `0` |  |
| `status` | TEXT | NOT NULL | `'running'` |  |
| `error_message` | TEXT |  |  |  |

### `repo_links`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `repo_id` | INTEGER | NOT NULL |  | → github_repos(id) |
| `repo_file_id` | INTEGER | NOT NULL |  | → repo_files(id) |
| `path` | TEXT | NOT NULL |  |  |
| `raw_target` | TEXT | NOT NULL |  |  |
| `normalized_target` | TEXT | NOT NULL |  |  |
| `link_type` | TEXT | NOT NULL |  |  |
| `context` | TEXT |  |  |  |
| `is_external` | INTEGER | NOT NULL | `0` |  |
| `is_broken` | INTEGER |  |  |  |
| `byte_offset` | INTEGER |  |  |  |
| `line_number` | INTEGER |  |  |  |
| `extracted_at` | TEXT | NOT NULL |  |  |

**Indexes:** `idx_repo_links_broken`, `idx_repo_links_external`, `idx_repo_links_file`, `idx_repo_links_normalized`, `idx_repo_links_repo`

## Documentation & tasks

### `course_repo_conversion_jobs`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `course_id` | TEXT | NOT NULL |  |  |
| `repo_name` | TEXT | NOT NULL |  |  |
| `description` | TEXT |  |  |  |
| `status` | TEXT | NOT NULL | `'pending'` |  |
| `message` | TEXT |  |  |  |
| `repo_url` | TEXT |  |  |  |
| `requested_by` | TEXT |  |  |  |
| `job_type` | TEXT | NOT NULL | `'convert'` |  |
| `created_at` | TEXT | NOT NULL | `datetime('now', 'localtime')` |  |
| `started_at` | TEXT |  |  |  |
| `finished_at` | TEXT |  |  |  |

**Constraints:**
- `CHECK(status IN ('pending', 'running', 'done', 'error', 'awaiting_approval'))`
- `CHECK(job_type IN ('convert', 'scaffold'))`

**Indexes:** `idx_course_repo_conversion_jobs_course`, `idx_course_repo_conversion_jobs_status`

### `documentation_write_limits`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `idir` | TEXT | NOT NULL |  | PK |
| `bucket_hour` | TEXT | NOT NULL |  | PK |
| `write_count` | INTEGER | NOT NULL | `0` |  |

### `github_docs`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `path` | TEXT | NOT NULL |  |  |
| `name` | TEXT | NOT NULL |  |  |
| `directory` | TEXT | NOT NULL |  |  |
| `title` | TEXT | NOT NULL |  |  |
| `content` | TEXT |  |  |  |
| `sha` | TEXT |  |  |  |
| `size` | INTEGER |  | `0` |  |
| `synced_at` | TEXT | NOT NULL | `datetime('now', 'localtime')` |  |

**Indexes:** `idx_github_docs_directory`

### `scheduled_tasks`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `key` | TEXT |  |  | PK |
| `label` | TEXT | NOT NULL |  |  |
| `command` | TEXT | NOT NULL |  |  |
| `schedule` | TEXT | NOT NULL |  |  |
| `platform` | TEXT |  | `'any'` |  |
| `enabled` | INTEGER |  | `1` |  |
| `last_run_at` | TEXT |  |  |  |
| `last_duration_seconds` | REAL |  |  |  |
| `last_exit_code` | INTEGER |  |  |  |
| `last_output` | TEXT |  |  |  |
| `next_run_at` | TEXT |  |  |  |
| `sort_order` | INTEGER |  | `0` |  |

**Constraints:**
- `CHECK(platform IN ('any', 'linux', 'windows'))`
- `CHECK(enabled IN (0, 1))`

**Indexes:** `idx_scheduled_tasks_enabled`

## Other domains

### `resource_reviews`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `review_id` | TEXT |  |  | PK |
| `status` | TEXT | NOT NULL | `'Draft'` |  |
| `created_at` | TEXT | NOT NULL | `datetime('now', 'localtime')` |  |
| `created_by` | TEXT | NOT NULL |  |  |
| `updated_at` | TEXT |  |  |  |
| `updated_by` | TEXT |  |  |  |
| `resource_type` | TEXT | NOT NULL |  |  |
| `course_id` | TEXT |  |  | → courses(course_id) |
| `resource_name` | TEXT | NOT NULL |  |  |
| `resource_owner` | TEXT |  |  |  |
| `delivery_method` | TEXT |  |  |  |
| `duration` | TEXT |  |  |  |
| `audience` | TEXT |  |  |  |
| `topic` | TEXT |  |  |  |
| `learning_outcomes` | TEXT |  |  |  |
| `notes` | TEXT |  |  |  |
| `measurable_outcomes` | TEXT |  |  |  |
| `organizational_baseline` | TEXT |  |  |  |
| `learning_metric` | TEXT |  |  |  |
| `support_changing_skills` | TEXT |  |  |  |
| `principle_learner_centre` | TEXT |  |  |  |
| `principle_learner_centre_support` | TEXT |  |  |  |
| `principle_business_priority` | TEXT |  |  |  |
| `principle_business_priority_support` | TEXT |  |  |  |
| `principle_available_jit` | TEXT |  |  |  |
| `principle_available_jit_support` | TEXT |  |  |  |
| `principle_empower_growth` | TEXT |  |  |  |
| `principle_empower_growth_support` | TEXT |  |  |  |
| `principle_promote_connectedness` | TEXT |  |  |  |
| `principle_promote_connectedness_support` | TEXT |  |  |  |
| `principle_anchor_content` | TEXT |  |  |  |
| `principle_anchor_content_support` | TEXT |  |  |  |
| `principle_encourage_reflection` | TEXT |  |  |  |
| `principle_encourage_reflection_support` | TEXT |  |  |  |
| `principle_overall_percent` | INTEGER |  |  |  |
| `meets_accessibility` | TEXT |  |  |  |
| `meets_accessibility_detail` | TEXT |  |  |  |
| `missing_content` | TEXT |  |  |  |
| `missing_content_detail` | TEXT |  |  |  |
| `reduces_risk` | TEXT |  |  |  |
| `reduces_risk_detail` | TEXT |  |  |  |
| `significant_reach` | TEXT |  |  |  |
| `significant_reach_detail` | TEXT |  |  |  |
| `recommended_updates` | TEXT |  |  |  |
| `recommended_updates_detail` | TEXT |  |  |  |
| `uncompleted_update_risk` | TEXT |  |  |  |
| `resource_redirect` | TEXT |  |  |  |
| `resource_redirect_detail` | TEXT |  |  |  |

**Constraints:**
- `CHECK(status IN ('Draft', 'Completed'))`
- `CHECK(principle_learner_centre IN ('Yes', 'No', 'Yes & No'))`
- `CHECK(principle_business_priority IN ('Yes', 'No', 'Yes & No'))`
- `CHECK(principle_available_jit IN ('Yes', 'No', 'Yes & No'))`
- `CHECK(principle_empower_growth IN ('Yes', 'No', 'Yes & No'))`
- `CHECK(principle_promote_connectedness IN ('Yes', 'No', 'Yes & No'))`
- `CHECK(principle_anchor_content IN ('Yes', 'No', 'Yes & No'))`
- `CHECK(principle_encourage_reflection IN ('Yes', 'No', 'Yes & No'))`
- `CHECK(principle_overall_percent IN (25, 50, 75, 100))`
- `CHECK(meets_accessibility IN ('Yes', 'No'))`
- `CHECK(missing_content IN ('Yes', 'No'))`
- `CHECK(reduces_risk IN ('Yes', 'No'))`
- `CHECK(significant_reach IN ('Yes', 'No'))`
- `CHECK(recommended_updates IN ('Critical Updates', 'If Time Allows'))`
- `CHECK(resource_redirect IN ('Yes', 'No'))`

**Indexes:** `idx_reviews_course_id`, `idx_reviews_created_by`, `idx_reviews_resource_type`, `idx_reviews_status`

### `saved_queries`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `name` | TEXT | NOT NULL |  |  |
| `description` | TEXT |  |  |  |
| `sql_text` | TEXT | NOT NULL |  |  |
| `parameters_json` | TEXT |  |  |  |
| `created_by` | TEXT | NOT NULL |  |  |
| `updated_by` | TEXT |  |  |  |
| `created_at` | TEXT | NOT NULL | `datetime('now', 'localtime')` |  |
| `updated_at` | TEXT | NOT NULL | `datetime('now', 'localtime')` |  |

**Indexes:** `idx_saved_queries_name`

## Other tables

### `change_notification_bundles`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `changeid` | TEXT | NOT NULL |  |  |
| `recipient_email` | TEXT | NOT NULL |  |  |
| `person_id` | INTEGER |  |  |  |
| `window_start` | INTEGER | NOT NULL |  |  |
| `due_at` | INTEGER | NOT NULL |  |  |
| `payload_json` | TEXT | NOT NULL |  |  |
| `status` | TEXT | NOT NULL | `'pending'` |  |
| `email_queue_id` | INTEGER |  |  |  |
| `digest_item_id` | INTEGER |  |  |  |
| `last_error` | TEXT |  |  |  |

**Constraints:**
- `CHECK(status IN ('pending', 'queued', 'digest', 'skipped'))`

**Indexes:** `idx_change_notification_due`, `idx_change_notification_recipient`

### `doc_section_pages`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `section_id` | INTEGER | NOT NULL |  | PK → doc_sections(id) |
| `doc_path` | TEXT | NOT NULL |  | PK |
| `sort_order` | INTEGER | NOT NULL | `0` |  |

**Indexes:** `idx_doc_section_pages_path`

### `doc_section_teams`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `section_id` | INTEGER | NOT NULL |  | PK → doc_sections(id) |
| `team_id` | TEXT | NOT NULL |  | PK → teams(id) |

**Indexes:** `idx_doc_section_teams_team`

### `doc_sections`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `name` | TEXT | NOT NULL |  |  |
| `description` | TEXT |  |  |  |
| `sort_order` | INTEGER | NOT NULL | `0` |  |
| `created_at` | TEXT | NOT NULL | `datetime('now', 'localtime')` |  |
| `updated_at` | TEXT | NOT NULL | `datetime('now', 'localtime')` |  |

### `documentation_bookmarks`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `person_id` | INTEGER | NOT NULL |  | PK → people(id) |
| `doc_path` | TEXT | NOT NULL |  | PK |
| `created_at` | TEXT | NOT NULL | `datetime('now', 'localtime')` |  |

**Indexes:** `idx_documentation_bookmarks_person`

### `documentation_page_owners`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `doc_path` | TEXT |  |  | PK |
| `person_id` | INTEGER | NOT NULL |  | → people(id) |
| `claimed_at` | TEXT | NOT NULL | `datetime('now', 'localtime')` |  |

**Indexes:** `idx_documentation_page_owners_person`

### `elm_course_stats`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | INTEGER |  |  | PK |
| `sync_run_id` | INTEGER | NOT NULL |  | → sync_runs(sync_id) |
| `captured_at` | TEXT | NOT NULL |  |  |
| `item_code` | TEXT | NOT NULL |  |  |
| `course_item_code` | TEXT |  |  |  |
| `course_name` | TEXT |  |  |  |
| `start_date` | TEXT |  |  |  |
| `end_date` | TEXT |  |  |  |
| `type` | TEXT |  |  |  |
| `facility` | TEXT |  |  |  |
| `city` | TEXT |  |  |  |
| `class_status` | TEXT |  |  |  |
| `min_enroll` | INTEGER |  |  |  |
| `max_enroll` | INTEGER |  |  |  |
| `enrolled` | INTEGER |  | `0` |  |
| `reserved_seats` | INTEGER |  | `0` |  |
| `pending_approval` | INTEGER |  | `0` |  |
| `waitlisted` | INTEGER |  | `0` |  |
| `dropped` | INTEGER |  | `0` |  |
| `denied` | INTEGER |  | `0` |  |
| `completed` | INTEGER |  | `0` |  |
| `not_completed` | INTEGER |  | `0` |  |
| `in_progress` | INTEGER |  | `0` |  |
| `planned` | INTEGER |  | `0` |  |
| `waived` | INTEGER |  | `0` |  |
| `enroll_date` | TEXT |  |  |  |
| `drop_date` | TEXT |  |  |  |
| `reminder_date` | TEXT |  |  |  |
| `last_waitlist_date` | TEXT |  |  |  |
| `raw_json` | TEXT |  |  |  |

**Indexes:** `idx_elm_course_stats_course_item`, `idx_elm_course_stats_item`, `idx_elm_course_stats_run`

### `functions_documentation`

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `function_id` | INTEGER | NOT NULL |  | PK → functions(id) |
| `doc_path` | TEXT | NOT NULL |  | PK |
| `added_at` | TEXT | NOT NULL | `datetime('now', 'localtime')` |  |

## Full-text search tables

FTS5 virtual tables backing global and per-subsystem search. Each mirrors columns from its base table and is kept in sync by triggers.

`courses_fts`, `github_docs_fts`, `repo_files_fts`

## Views

`elm_course_stats_latest`

## Separate databases

These run as independent SQLite files to avoid lock contention and audit overhead, reached through `getSecondaryDb()` in `includes/secondary_db.php`. They have no single canonical schema file (migration scripts build them), so the tables below are introspected from the live database when present.

### `newsletters`

`email_campaigns`, `email_queue`, `last_sync`, `newsletter_templates`, `newsletters`, `subscription_history`, `subscriptions`

### `content_inventory`

`content_change_log`, `content_index_runs`, `deletion_queue`, `file_contents`, `file_contents_fts`, `file_links`, `files`, `scan_changes`, `scan_dirs`, `scan_runs`, `summary_by_accessed_year`, `summary_by_extension`, `summary_by_folder`, `summary_by_modified_year`

### `surveys`

`responses`, `surveys`, `sync_runs`

## Related

- [Subsystem Inventory](subsystem-inventory.md) — sub-apps, integrations, and scheduled tasks
- [Migration Runbook](../development/migrations.md) — how the schema evolves in existing databases
