-- SQLite Database Schema
-- Generated from CSV and JSON files

-- Enable foreign keys
PRAGMA foreign_keys = ON;

-- People table (snake_case post-Phase-E #83).
CREATE TABLE people (
    idir TEXT NOT NULL,
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    role TEXT,
    name TEXT,
    email TEXT,
    status TEXT CHECK(status IN ('Active', 'Inactive', 'On Hold')),
    phone TEXT,
    title TEXT,
    super TEXT,
    director TEXT,
    pronouns TEXT,
    colors TEXT,
    istore TEXT,
    kepler TEXT,
    last_audited_at TEXT,
    audit_flag TEXT,
    level1_program TEXT,
    level2_division TEXT,
    level3_branch TEXT,
    jobcode_desc TEXT,
    preferred_name TEXT,
    first_name TEXT,
    last_name TEXT,
    guid TEXT,
    profile_image TEXT,
    github_handle TEXT,
    github_commits INTEGER DEFAULT 0,
    github_prs INTEGER DEFAULT 0,
    github_issues INTEGER DEFAULT 0,
    github_last_synced TEXT,
    last_accessed_at TEXT,
    contractor_org TEXT,
    -- Authorization tier: 0=user, 1=admin, 2=super. -1 is getUserRoleLevel()'s
    -- "not authenticated" sentinel and is never stored.
    role_level INTEGER NOT NULL DEFAULT 0 CHECK(role_level IN (0, 1, 2)),
    flex_schedule TEXT,
    email_notification_mode TEXT NOT NULL DEFAULT 'instant' CHECK(email_notification_mode IN ('instant', 'daily_digest')),
    annual_vacation_days INTEGER NOT NULL DEFAULT 20,
    -- Shell rows for external assignees (people not in the directory). Marked here
    -- rather than via status because the status CHECK only allows Active/Inactive/
    -- On Hold. Excluded from active-staff pickers and the people audit. (#108)
    is_external INTEGER NOT NULL DEFAULT 0 CHECK(is_external IN (0, 1)),
    -- What KIND of account this is, orthogonal to role_level (what it may DO).
    -- 'staff'    directory staff — the historical meaning of a people row
    -- 'partner'  learning-partner administrator; authenticates, but requireAuth()
    --            bounces them to the LearningHUB instead of the internal app
    -- 'external' shell row for an external assignee who never signs in
    -- Introduced by #453 so partner admins can share one identity store with
    -- everyone else without inheriting role_level 0's reach. Supersedes
    -- is_external, which is retained one more phase for its existing readers.
    account_type TEXT NOT NULL DEFAULT 'staff'
        CHECK(account_type IN ('staff', 'partner', 'external')),
    -- Personal dashboard layout: a `slug:width` CSV in display order, e.g.
    -- 'week-calendar:12,top-facilitators:6'. NULL means "never customized" and
    -- renders defaultDashboardLayout(); the string 'none' means "removed every
    -- widget" and renders an empty dashboard. Parsed by includes/dashboard_widgets.php,
    -- which whitelists slugs against its registry, so an unparseable value
    -- degrades to the default rather than breaking the page. (#264)
    dashboard_widgets TEXT
);
CREATE UNIQUE INDEX idx_people_idir_nocase ON people(idir COLLATE NOCASE);

-- Venues table
CREATE TABLE venues (
    venue_id INTEGER PRIMARY KEY,
    venue_name TEXT,
    contact_name TEXT,
    business_phone TEXT,
    address TEXT,
    city TEXT,
    state_province TEXT,
    zip_postal TEXT,
    email TEXT,
    cancellation_policy TEXT,
    active INTEGER NOT NULL DEFAULT 0 CHECK(active IN (0, 1)),
    union_status TEXT,
    region TEXT,
    votes INTEGER
);

-- Topics lookup table
CREATE TABLE topics (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL UNIQUE,
    description TEXT,
    slug TEXT,
    display_order INTEGER DEFAULT 0,
    created_at DATETIME DEFAULT (datetime('now', 'localtime'))
);

-- Populate topics
INSERT INTO topics (id, name, description, slug, display_order) VALUES
(1, 'Being a Public Service Employee', 'Unique to the public service or public service context. Might not be found outside of the PS. Might address our responsibilities & expectations as BCPS employees.', 'being-a-public-service-employee', 0),
(2, 'Communication and Facilitation', 'Skills and techniques for effective communication, presentation, and facilitation in the workplace.', 'communication-and-facilitation', 10),
(3, 'Equity, Diversity and Inclusion', 'Equity, diversity, accessibility, anti-racism, and inclusion. Does not include courses where Indigenous learning is the primary focus.', 'equity-diversity-and-inclusion', 20),
(4, 'Ethics and Integrity', 'Conceptual approach to ethical principles, practices, and procedures.', 'ethics-and-integrity', 30),
(5, 'Finance and Accounting', 'The recording and summarizing of business and financial transactions including analyzing, forecasting, verifying, and reporting the results.', 'finance-and-accounting', 40),
(6, 'Health, Safety and Well-Being', 'The legislative, contractual, and operational requirements around safety and health, as well as our overall physical, mental and social well-being.', 'health-safety-and-well-being', 50),
(8, 'Human Resources Management', 'Day-to-day management of operational and administrative aspects of HR such as managing and processing STIIP, Time & Leave, performance development, labour relations, etc.', 'human-resources-management', 60),
(9, 'IT and Digital', 'Digital ways of working in the BCPS including how to use and work with tech tools.', 'it-and-digital', 70),
(10, 'Indigenous Learning', 'Supports government commitments to reconciliation.', 'indigenous-learning', 80),
(11, 'Information Management', 'Modernized information use and management in the BC public service context. Familiarizing yourself with the integrated legislation and policy surrounding information management.', 'information-management', 90),
(12, 'Innovation', 'Learning that promotes innovative ways of working in the BCPS.', 'innovation', 100),
(13, 'Leadership', 'Fosters the desired organizational culture within the BCPS, including practicing leadership skills regardless of position.', 'leadership', 110),
(14, 'Policy and Regulation', 'How to write, develop, and implement policy and key government documents such as briefing notes, business cases, and treasury board and cabinet operation submissions.', 'policy-and-regulation', 120),
(15, 'Procurement and Contract Management', 'Legislative requirements and conceptual approach to procurement and contract management principles, practices, and procedures.', 'procurement-and-contract-management', 130),
(16, 'Project Management', 'Design, communication, execution, and evaluation of projects, including Agile, Lean and Change Management.', 'project-management', 140),
(17, 'Respectful Workplaces', 'Creating and maintaining respectful, inclusive, and psychologically safe workplace environments.', 'respectful-workplaces', 150);

-- Audiences lookup table
CREATE TABLE audiences (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL UNIQUE,
    description TEXT,
    slug TEXT,
    display_order INTEGER DEFAULT 0,
    created_at DATETIME DEFAULT (datetime('now', 'localtime'))
);

-- Populate audiences
INSERT INTO audiences (id, name, description, slug, display_order) VALUES
(1, 'All Employees', 'All BCPS employees (whether they supervise or not).', 'all-employees', 0),
(2, 'Executive', 'ADMs, DMs, Executive Leads.', 'executive', 10),
(4, 'People Leaders', 'Any BCPS member with direct reports.', 'people-leaders', 20),
(6, 'Senior Leaders', 'Directors, Bands 4-6.', 'senior-leaders', 30);

-- Delivery Methods lookup table
CREATE TABLE delivery_methods (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL UNIQUE,
    description TEXT,
    slug TEXT,
    display_order INTEGER DEFAULT 0,
    created_at DATETIME DEFAULT (datetime('now', 'localtime'))
);

-- Populate delivery methods
INSERT INTO delivery_methods (id, name, description, slug, display_order) VALUES
(1, 'Blended', 'An offering with any combination of self-paced learning plus live virtual or classroom sessions.', 'blended', 0),
(3, 'Classroom', 'Learning that takes place in a physical location with in-person presence required.', 'classroom', 10),
(4, 'Curated Pathway', 'These eLearning items step you through to a specific learning goal with a collection of readings, courses, activities and media chosen by BC Public Service subject-matter experts.', 'curated-pathway', 20),
(5, 'Webinar', 'A live presentation that includes interaction with learners via Q & As, polls, or other engagement techniques.', 'webinar', 30),
(6, 'eLearning', 'Broadly refers to all formal online learning. This includes live sessions and self-paced courses.', 'elearning', 40);

-- Course link types (taxonomy for courses_links)
CREATE TABLE link_types (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL UNIQUE,
    description TEXT,
    slug TEXT,
    url_type TEXT NOT NULL DEFAULT 'url' CHECK(url_type IN ('url', 'path')),
    display_order INTEGER DEFAULT 0,
    created_at DATETIME DEFAULT (datetime('now', 'localtime'))
);

-- NB: there is deliberately no 'Registration Link' type. Registration lives in
-- the first-class courses.registration_link column (edited on course_edit.php /
-- the course request wizard), not as a course link. id 2 is left unused.
INSERT INTO link_types (id, name, slug, url_type, display_order) VALUES
(1, 'ELM Direct Link', 'elm-direct-link', 'url', 0),
(3, 'Evaluations Link', 'evaluations-link', 'url', 20),
(4, 'Production Path', 'production-path', 'path', 30),
(5, 'LAN Path', 'lan-path', 'path', 40),
(6, 'Kepler (NIK) Path', 'kepler-nik-path', 'path', 50),
(7, 'Staging Path', 'staging-path', 'path', 60),
(8, 'eLearning / Webinar Link', 'elearning-webinar-link', 'url', 70),
(9, 'Repository', 'repository', 'url', 80);

-- Course-to-course relationship types (CRUD-managed taxonomy).
--
-- `name` is the OUTGOING label shown on the course that owns the edge
-- ("Prerequisite"); `inverse_name` is the label shown on the far course
-- ("Prerequisite for"). A `symmetric` type reads the same from both ends
-- (e.g. Series) and leaves `inverse_name` null. Mirrors the link_types shape
-- with one typed CHECK column (directionality) in place of url_type.
CREATE TABLE relationship_types (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL UNIQUE,
    inverse_name TEXT,
    description TEXT,
    slug TEXT,
    directionality TEXT NOT NULL DEFAULT 'directional' CHECK(directionality IN ('directional', 'symmetric')),
    display_order INTEGER DEFAULT 0,
    created_at DATETIME DEFAULT (datetime('now', 'localtime'))
);

INSERT INTO relationship_types (name, inverse_name, description, slug, directionality, display_order) VALUES
('Prerequisite', 'Prerequisite for', 'A course that should be completed before this one.', 'prerequisite', 'directional', 10),
('Series', NULL, 'Courses that belong to the same series.', 'series', 'symmetric', 20);

-- Learning outcomes: what a learner should be able to do after a course.
-- Shared across courses (many-to-many via courses_learning_outcomes) and
-- created on first use from the course page — no seed data; rows arrive via
-- tools/import_course_objectives.php and the course.php outcome picker.
CREATE TABLE learning_outcomes (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL UNIQUE,
    description TEXT,
    slug TEXT,
    display_order INTEGER DEFAULT 0,
    created_at DATETIME DEFAULT (datetime('now', 'localtime'))
);

-- Courses table.
--
-- Final post-Phase-E.1 shape: snake_case columns on a plain `courses` table.
-- See docs/assessments/overall-technical/database-normalization-review-addendum-2026-05-19.md
-- for the rename history.
CREATE TABLE courses (
    course_id TEXT PRIMARY KEY,
    status TEXT CHECK(status IN ('Active', 'Inactive', 'Draft', 'Requested')),
    course_name TEXT,
    course_short TEXT,
    item_code TEXT,
    class_days TEXT,
    elm TEXT,
    pre_work TEXT,
    post_work TEXT,
    course_notes TEXT,
    requested TEXT,
    requested_by_person_id INTEGER REFERENCES people(id),
    effective_date TEXT,
    course_description TEXT,
    course_abstract TEXT,
    prerequisites TEXT,
    keywords TEXT,
    project_number TEXT,
    responsibility TEXT,
    service_line TEXT,
    stob TEXT,
    min_enroll INTEGER,
    max_enroll INTEGER,
    start_time TEXT,
    end_time TEXT,
    color TEXT,
    featured INTEGER NOT NULL DEFAULT 0 CHECK(featured IN (0, 1)),
    evaluations_link TEXT,
    learninghub_partner_id INTEGER,
    alchemer TEXT,
    topic_id INTEGER,
    audience_id INTEGER,
    delivery_method_id INTEGER,
    levels TEXT CHECK(levels IN ('All Employees', 'Complementary', 'Core', 'Executive', 'Mandatory')),
    reporting TEXT,
    path_lan TEXT,
    path_staging TEXT,
    path_live TEXT,
    path_nik TEXT,
    elm_course_id TEXT,
    modified_at TEXT,
    modified_by_person_id INTEGER REFERENCES people(id),
    platform TEXT,
    hub_published INTEGER NOT NULL DEFAULT 0 CHECK(hub_published IN (0, 1)),
    registration_link TEXT,
    course_name_slug TEXT,
    open_access_optin INTEGER DEFAULT 0 CHECK(open_access_optin IN (0, 1)),
    hub_include_sync INTEGER NOT NULL DEFAULT 1 CHECK(hub_include_sync IN (0, 1)),  -- PSALS only: 1 = the ELM sync manages this course; 0 = a person excluded it. Only the course edit form changes it — the sync reads it, never writes it (#575).
    hub_persistent INTEGER NOT NULL DEFAULT 0 CHECK(hub_persistent IN (0, 1)),
    hub_persist_state TEXT CHECK(hub_persist_state IN ('active', 'inactive')),
    hub_persist_message TEXT,
    hub_expires_at TEXT,
    repository_url TEXT,
    legacy_content_folder TEXT,
    chefs_form_id TEXT,
    legacy_content_source TEXT NOT NULL DEFAULT 'learning',
    completion_model TEXT DEFAULT 'undefined',  -- completion-model slug; validated app-side against completion_models.slug (see includes/completion_model_service.php). NB: distinct from cohorts.completion_mode (content/attendance/hybrid) — this is the rigor/shape of how completion is determined, that is the evidence basis for a cohort. Hosting platform(s) live in the courses_hosting_platforms junction (multi-select; replaced the former is_moodle flag).
    revoke_access_on_completion INTEGER DEFAULT 0 CHECK(revoke_access_on_completion IN (0, 1)),
    repo_publish_target TEXT CHECK(repo_publish_target IN ('private', 'public')),
    repo_published_at TEXT,
    repo_published_ref TEXT,
    FOREIGN KEY (learninghub_partner_id) REFERENCES partners(id),
    FOREIGN KEY (topic_id) REFERENCES topics(id),
    FOREIGN KEY (audience_id) REFERENCES audiences(id),
    FOREIGN KEY (delivery_method_id) REFERENCES delivery_methods(id)
);

-- Classes storage table.
--
-- All columns use snake_case. (Phase E.2 closeout dropped the compatibility
-- view that briefly re-exposed legacy PascalCase identifiers — see
-- docs/assessments/overall-technical/database-normalization-review-addendum-2026-05-19.md.)
--
-- Point-in-time snapshots: course_name, item_code, course_days, and all
-- venue_* columns capture the course/venue state at class creation time.
-- They are NOT synced from courses/venues — divergence from the current
-- parent record is expected for historical classes. The course_id and
-- venue_id FKs exist as integrity guards, not as live join sources.
-- Application code must not "sync back" snapshot columns after creation.
-- See feedback_classes_delivery_snapshot in the project memory.
CREATE TABLE classes (
    class_id TEXT PRIMARY KEY,
    status TEXT CHECK(status IN ('Active', 'Inactive', 'Closed', 'Cancelled', 'Deleted', 'Pending', 'Requested', 'Concluded')),
    requested TEXT,
    requested_by_person_id INTEGER REFERENCES people(id),
    dedicated TEXT,
    course_id TEXT,
    course_name TEXT,
    item_code TEXT,
    start_date TEXT,
    end_date TEXT,
    times TEXT,
    min_enroll INTEGER,
    max_enroll INTEGER,
    ship_date TEXT,
    webinar_link TEXT,
    webinar_date TEXT,
    course_days TEXT,
    enrolled INTEGER,
    reserved_seats INTEGER,
    pending_approval INTEGER,
    waitlisted INTEGER,
    dropped INTEGER,
    venue_id INTEGER,
    venue_name TEXT,
    venue_city TEXT,
    venue_address TEXT,
    venue_postal_code TEXT,
    venue_contact_name TEXT,
    venue_phone TEXT,
    venue_email TEXT,
    venue_attention TEXT,
    request_notes TEXT,
    boxes INTEGER,
    weight REAL,
    courier TEXT,
    tracking_out TEXT,
    tracking_in TEXT,
    attendance_returned TEXT,
    evaluations_returned TEXT,
    venue_notified TEXT,
    modified TEXT,
    modified_by_person_id INTEGER REFERENCES people(id),
    assigned_person_id INTEGER REFERENCES people(id),
    delivery_method TEXT,
    region TEXT CHECK(region IN ('LM', 'NBC', 'SBC', 'VI')),
    shipping_status TEXT,
    pickup_in TEXT,
    venue_cost TEXT,
    venue_beo TEXT,
    start_time TEXT,
    end_time TEXT,
    course_color TEXT,
    evaluations_sent TEXT,
    evaluations_link TEXT,
    FOREIGN KEY (course_id) REFERENCES courses(course_id),
    FOREIGN KEY (venue_id) REFERENCES venues(venue_id)
);

-- Classes Changes table (service request log)
CREATE TABLE classes_changes (
    id TEXT PRIMARY KEY,
    class_id TEXT,
    course_name TEXT,
    start_date TEXT,
    city TEXT,
    date_requested TEXT,
    requested_by_person_id INTEGER REFERENCES people(id),
    status TEXT,
    completed_by_person_id INTEGER REFERENCES people(id),
    completed_date TEXT,
    request TEXT,
    request_type TEXT,
    response TEXT,
    scheduled TEXT,
    FOREIGN KEY (class_id) REFERENCES classes(class_id) ON DELETE CASCADE
);

-- Classes Notes table
CREATE TABLE classes_notes (
    id TEXT PRIMARY KEY,
    class_id TEXT,
    date TEXT,
    noted_by_person_id INTEGER REFERENCES people(id),
    note TEXT,
    FOREIGN KEY (class_id) REFERENCES classes(class_id) ON DELETE CASCADE
);

-- Course links (normalized, replaces hardcoded link fields over time)
CREATE TABLE courses_links (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    course_id TEXT NOT NULL,
    url TEXT NOT NULL,
    link_type_id INTEGER REFERENCES link_types(id),
    description TEXT,
    created_by_id INTEGER REFERENCES people(id),
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    updated_at TEXT,
    sort_order INTEGER DEFAULT 0,
    FOREIGN KEY (course_id) REFERENCES courses(course_id)
);
CREATE INDEX idx_courses_links_courseid ON courses_links(course_id);
CREATE INDEX idx_courses_links_created_by_id ON courses_links(created_by_id);
CREATE INDEX idx_courses_links_link_type_id ON courses_links(link_type_id);

-- Course notes
CREATE TABLE courses_notes (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    course_id TEXT NOT NULL,
    note TEXT NOT NULL,
    created_by_id INTEGER NOT NULL REFERENCES people(id),
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    updated_at TEXT,
    FOREIGN KEY (course_id) REFERENCES courses(course_id)
);
CREATE INDEX idx_courses_notes_created_by_id ON courses_notes(created_by_id);
CREATE INDEX idx_courses_notes_courseid ON courses_notes(course_id);

-- Courses People table (junction table)
CREATE TABLE courses_people (
    course_id TEXT,
    role TEXT,
    person_id INTEGER NOT NULL REFERENCES people(id),
    date TEXT,
    ended_at TEXT,
    PRIMARY KEY (course_id, person_id, role, date),
    FOREIGN KEY (course_id) REFERENCES courses(course_id)
);
CREATE INDEX idx_courses_people_active ON courses_people(course_id, role) WHERE ended_at IS NULL;
-- One active assignment per (course, person, role). `date` is in the PRIMARY
-- KEY, so re-adding someone already on a team inserts a second row instead of
-- conflicting, and course.php reads the team with no DISTINCT — the duplicate
-- renders twice. Partial on ended_at IS NULL so a retired row leaves the index:
-- steward -> retire -> return years later keeps every stint. role is in the key
-- because one person can hold several roles on a course; person_id is in the key
-- because several people can share a role. (Do NOT make the index above unique —
-- that one is (course_id, role) and would cap each role at one person.)
CREATE UNIQUE INDEX idx_courses_people_one_active ON courses_people(course_id, person_id, role) WHERE ended_at IS NULL;
CREATE INDEX idx_courses_people_person_id ON courses_people(person_id);

-- Classes People junction (mirrors courses_people; role values: 'Facilitator', etc.)
CREATE TABLE classes_people (
    class_id TEXT,
    role TEXT,
    person_id INTEGER NOT NULL REFERENCES people(id),
    date TEXT,
    ended_at TEXT,
    PRIMARY KEY (class_id, person_id, role, date),
    FOREIGN KEY (class_id) REFERENCES classes(class_id)
);
CREATE INDEX idx_classes_people_active ON classes_people(class_id, role) WHERE ended_at IS NULL;
-- Twin of idx_courses_people_one_active; see the note there.
CREATE UNIQUE INDEX idx_classes_people_one_active ON classes_people(class_id, person_id, role) WHERE ended_at IS NULL;
CREATE INDEX idx_classes_people_person_id ON classes_people(person_id);
CREATE INDEX idx_classes_people_classid ON classes_people(class_id);

-- Partners table (from JSON)
CREATE TABLE partners (
    id INTEGER PRIMARY KEY,
    name TEXT,
    slug TEXT,
    description TEXT,
    link TEXT,
    employee_facing_contact TEXT,
    -- Lifecycle: requested -> active | rejected, and active <-> inactive.
    -- All four are written by the app and offered in the admin edit dropdown
    -- (partners/index.php). The CHECK once listed only active/inactive — those
    -- were the only values present in the data when it was written — which made
    -- every new partner request fail at the INSERT. Enumerate this from the
    -- code that writes it, never from a snapshot of rows.
    status TEXT DEFAULT 'active' CHECK(status IN ('requested', 'active', 'inactive', 'rejected'))
);

-- Partner Aliases table — maps ELM Keyword Type 1039 codes (and other
-- external strings) to canonical partner records. Replaces the previously
-- hardcoded mapPartnerCode() array in sync/process.php. Audit triggers are
-- intentionally omitted for now; an admin UI can add them when introduced.
CREATE TABLE partner_aliases (
    alias TEXT PRIMARY KEY,
    partner_id INTEGER NOT NULL,
    source TEXT,
    notes TEXT,
    created_at TEXT DEFAULT (datetime('now', 'localtime')),
    FOREIGN KEY (partner_id) REFERENCES partners(id)
);
CREATE INDEX idx_partner_aliases_partner ON partner_aliases(partner_id);

-- Partner Contacts edge table (normalized from JSON). Employees, partner
-- accounts absent from the demographic API, and no-IDIR external contacts all
-- have people rows; this table stores only their relationship to a partner.
CREATE TABLE partner_contacts (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    partner_id INTEGER,
    -- NOT NULL since #453 phase 3b. A contact that resolves to nobody grants
    -- nothing — LearningHUB authorization joins through this column — so a NULL
    -- here was never a valid state, only an undetected one. It is what locked
    -- out 48 contacts.
    person_id INTEGER NOT NULL REFERENCES people(id),
    -- Partner-scoped role: 'CLP Admin' | 'CLP Committee member' | ''.
    -- This is the only attribute of the relationship itself; identity
    -- (idir/name/email/title) lives on `people` and used to be duplicated here.
    role TEXT,
    added_at TEXT,
    retired_at TEXT,
    FOREIGN KEY (partner_id) REFERENCES partners(id)
);
CREATE INDEX idx_partner_contacts_person_id ON partner_contacts(person_id);
-- One active contact row per person per partner. Re-adding somebody who is
-- already a contact should be a no-op, not a second row that doubles them up in
-- every display and every notification.
CREATE UNIQUE INDEX IF NOT EXISTS uq_partner_contacts_active
    ON partner_contacts(partner_id, person_id) WHERE retired_at IS NULL;

-- BEGIN decommissioned partner access
-- Every active contact grants portal access, regardless of its role label.
CREATE TRIGGER IF NOT EXISTS partner_decommission_retire_contacts
AFTER UPDATE OF status ON partners
WHEN NEW.status = 'inactive'
BEGIN
    UPDATE partner_contacts
       SET retired_at = datetime('now', 'localtime')
     WHERE partner_id = NEW.id AND retired_at IS NULL;
END;

CREATE TRIGGER IF NOT EXISTS partner_contacts_reject_inactive_insert
BEFORE INSERT ON partner_contacts
WHEN NEW.retired_at IS NULL
 AND EXISTS (SELECT 1 FROM partners WHERE id = NEW.partner_id AND status = 'inactive')
BEGIN
    SELECT RAISE(ABORT, 'Cannot grant access to an inactive partner');
END;

CREATE TRIGGER IF NOT EXISTS partner_contacts_reject_inactive_restore
BEFORE UPDATE OF partner_id, retired_at ON partner_contacts
WHEN NEW.retired_at IS NULL
 AND EXISTS (SELECT 1 FROM partners WHERE id = NEW.partner_id AND status = 'inactive')
BEGIN
    SELECT RAISE(ABORT, 'Cannot grant access to an inactive partner');
END;
-- END decommissioned partner access

-- BEGIN course partner assignment history
-- Partner names are snapshots: keep the history readable after rename/deletion.
-- This is a history ledger itself, not another audit_* table.
CREATE TABLE IF NOT EXISTS course_partner_history (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    course_id TEXT NOT NULL REFERENCES courses(course_id) ON DELETE CASCADE,
    from_partner_id INTEGER REFERENCES partners(id) ON DELETE SET NULL,
    from_partner_name TEXT,
    to_partner_id INTEGER REFERENCES partners(id) ON DELETE SET NULL,
    to_partner_name TEXT,
    changed_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    changed_by TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_course_partner_history_course ON course_partner_history(course_id, id);
CREATE TRIGGER IF NOT EXISTS course_partner_assignment_history
AFTER UPDATE OF learninghub_partner_id ON courses
WHEN OLD.learninghub_partner_id IS NOT NEW.learninghub_partner_id
BEGIN
    INSERT INTO course_partner_history (
        course_id, from_partner_id, from_partner_name, to_partner_id, to_partner_name, changed_by
    ) VALUES (
        NEW.course_id,
        OLD.learninghub_partner_id,
        (SELECT name FROM partners WHERE id = OLD.learninghub_partner_id),
        NEW.learninghub_partner_id,
        (SELECT name FROM partners WHERE id = NEW.learninghub_partner_id),
        audit_actor()
    );
END;
-- END course partner assignment history

-- Development Partners table (from CSV)
CREATE TABLE development_partners (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    status TEXT DEFAULT 'active' CHECK(status IN ('active', 'inactive')),
    type TEXT DEFAULT 'development' CHECK(type IN ('development', 'external', 'government')),
    name TEXT NOT NULL,
    description TEXT,
    url TEXT,
    contact_name TEXT,
    contact_email TEXT
);

-- Courses-Development Partners junction table (from CSV)
CREATE TABLE courses_development_partners (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    course_id TEXT NOT NULL,
    development_partner_id INTEGER NOT NULL,
    FOREIGN KEY (course_id) REFERENCES courses(course_id),
    FOREIGN KEY (development_partner_id) REFERENCES development_partners(id) ON DELETE CASCADE,
    UNIQUE(course_id, development_partner_id)
);

-- Functions table (functional map)
CREATE TABLE functions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    category TEXT NOT NULL,
    name TEXT NOT NULL,
    description TEXT
);

-- Functions-People junction table
CREATE TABLE functions_people (
    function_id INTEGER NOT NULL,
    person_id INTEGER NOT NULL REFERENCES people(id),
    PRIMARY KEY (function_id, person_id),
    FOREIGN KEY (function_id) REFERENCES functions(id) ON DELETE CASCADE
);
CREATE INDEX idx_functions_people_person_id ON functions_people(person_id);

-- Functions-Teams junction table
CREATE TABLE functions_teams (
    function_id INTEGER NOT NULL,
    team_id TEXT NOT NULL,
    PRIMARY KEY (function_id, team_id),
    FOREIGN KEY (function_id) REFERENCES functions(id) ON DELETE CASCADE,
    FOREIGN KEY (team_id) REFERENCES teams(id)
);

-- Documentation pages linked to a function (#328). Mirrors functions_people /
-- functions_teams (and is audited like them). doc_path is a soft reference to
-- github_docs.path; a doc rename cascades via renameFunctionDocumentation().
CREATE TABLE functions_documentation (
    function_id INTEGER NOT NULL,
    doc_path TEXT NOT NULL,
    added_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    PRIMARY KEY (function_id, doc_path),
    FOREIGN KEY (function_id) REFERENCES functions(id) ON DELETE CASCADE
);

-- Platforms table
CREATE TABLE platforms (
    id TEXT PRIMARY KEY,
    name TEXT NOT NULL UNIQUE,
    description TEXT,
    link TEXT,
    slug TEXT,
    display_order INTEGER DEFAULT 0,
    created_at DATETIME DEFAULT (datetime('now', 'localtime'))
);

-- Real external registration platforms are imported from platforms.json. The one
-- built-in, non-external option is "No registration": an explicit, intentional
-- value meaning the course needs no enrolment (appropriate for Resource/Public
-- completion). Distinct from an empty platform, which means "not yet triaged"
-- and is what course.php flags as a missing-registration warning/danger.
INSERT INTO platforms (id, name, slug, display_order) VALUES
 ('no-registration', 'No registration', 'no-registration', 0);


-- Teams table
CREATE TABLE teams (
    id TEXT PRIMARY KEY,
    name TEXT NOT NULL,
    description TEXT,
    is_branch INTEGER DEFAULT 1 CHECK(is_branch IN (0, 1)),
    sort_order INTEGER DEFAULT 0,
    level3_branch TEXT,
    parent_team_id TEXT REFERENCES teams(id)
);

-- Populate teams
INSERT INTO teams (id, name, is_branch, sort_order, level3_branch, parent_team_id) VALUES
('ExecutiveDirector', 'Executive Director', 1, 0, NULL, NULL),
('Operations', 'Operations & Technology', 1, 10, 'Corp Learning - Ops & Tech', NULL),
('Employees', 'Corp Learning All Employees', 1, 20, 'Corp Learning - All EEs', NULL),
('Leaders', 'Corp Learning People Leaders', 1, 30, 'Corp Learning - People Leaders', NULL),
('Governance', 'Planning, Evaluation & Governance', 1, 40, 'Corp Learning - Gov, Eval & Pl', NULL),
('Coaching', 'Coaching Services', 1, 50, NULL, 'Leaders'),
('LeadershipDev', 'Leadership Development', 1, 60, NULL, 'Leaders'),
('Internal', 'Internal', 0, 70, NULL, NULL),
('External', 'External', 0, 80, NULL, NULL);

-- Create indexes for better performance
CREATE INDEX idx_classes_courseid ON classes(course_id);
CREATE INDEX idx_classes_venueid ON classes(venue_id);
CREATE INDEX idx_classes_changes_classid ON classes_changes(class_id);
CREATE INDEX idx_classes_notes_classid ON classes_notes(class_id);
CREATE INDEX idx_courses_people_courseid ON courses_people(course_id);
CREATE INDEX idx_partner_contacts_partner_id ON partner_contacts(partner_id);
CREATE INDEX idx_topics_name ON topics(name);
CREATE INDEX idx_audiences_name ON audiences(name);
CREATE INDEX idx_delivery_methods_name ON delivery_methods(name);
CREATE INDEX idx_people_role ON people(role);
CREATE INDEX idx_courses_devpartners_course ON courses_development_partners(course_id);
CREATE INDEX idx_courses_devpartners_partner ON courses_development_partners(development_partner_id);
CREATE INDEX idx_functions_people_function ON functions_people(function_id);
CREATE INDEX idx_courses_topic_id ON courses(topic_id);
CREATE INDEX idx_courses_audience_id ON courses(audience_id);
CREATE INDEX idx_courses_delivery_method_id ON courses(delivery_method_id);

-- FTS5 Virtual Table for Full-Text Search
CREATE VIRTUAL TABLE courses_fts USING fts5(
    course_id UNINDEXED,
    course_name,
    course_short,
    item_code,
    course_description,
    course_abstract,
    keywords,
    prerequisites,
    content='courses',
    content_rowid='rowid'
);

-- FTS Triggers to keep the FTS table in sync.
CREATE TRIGGER courses_fts_insert AFTER INSERT ON courses BEGIN
    INSERT INTO courses_fts(rowid, course_id, course_name, course_short, item_code, course_description, course_abstract, keywords, prerequisites)
    VALUES (new.rowid, new.course_id, new.course_name, new.course_short, new.item_code, new.course_description, new.course_abstract, new.keywords, new.prerequisites);
END;

CREATE TRIGGER courses_fts_update AFTER UPDATE ON courses BEGIN
    INSERT INTO courses_fts(courses_fts, rowid, course_id, course_name, course_short, item_code, course_description, course_abstract, keywords, prerequisites)
    VALUES ('delete', old.rowid, old.course_id, old.course_name, old.course_short, old.item_code, old.course_description, old.course_abstract, old.keywords, old.prerequisites);
    INSERT INTO courses_fts(rowid, course_id, course_name, course_short, item_code, course_description, course_abstract, keywords, prerequisites)
    VALUES (new.rowid, new.course_id, new.course_name, new.course_short, new.item_code, new.course_description, new.course_abstract, new.keywords, new.prerequisites);
END;

CREATE TRIGGER courses_fts_delete AFTER DELETE ON courses BEGIN
    INSERT INTO courses_fts(courses_fts, rowid, course_id, course_name, course_short, item_code, course_description, course_abstract, keywords, prerequisites)
    VALUES ('delete', old.rowid, old.course_id, old.course_name, old.course_short, old.item_code, old.course_description, old.course_abstract, old.keywords, old.prerequisites);
END;

-- =====================================================
-- COMPLETION MODELS (data-driven; joined to courses.completion_model by slug)
-- =====================================================
-- Defines the delivery model each course follows (catalog/simple/advanced/cohort/
-- resource, plus admin-added models). The slug is the join key to
-- courses.completion_model. Capability flags are declarative: app code reads them to
-- choose among existing behaviours — adding a model that needs a genuinely new
-- behaviour is still a code change. Managed via taxonomy.php?tab=completion_models.
--
-- NB: "completion model" (the rigor/shape of how a course is completed) is a
-- DIFFERENT axis from cohorts.completion_mode (content/attendance/hybrid, the
-- evidence basis for a cohort completion). The names look alike; they are not
-- the same thing. See includes/completion_model_service.php.
CREATE TABLE completion_models (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    slug TEXT NOT NULL UNIQUE,                 -- join key to courses.completion_model; locked once referenced
    name TEXT NOT NULL,                        -- display label, e.g. "Cohort / Facilitated"
    description TEXT,
    badge_class TEXT,                          -- Bootstrap -subtle variant, e.g. 'bg-primary-subtle'
    display_order INTEGER NOT NULL DEFAULT 0,
    is_active INTEGER NOT NULL DEFAULT 1 CHECK(is_active IN (0, 1)),
    is_public INTEGER NOT NULL DEFAULT 0 CHECK(is_public IN (0, 1)),                               -- resource -> 1
    enables_enrollment INTEGER NOT NULL DEFAULT 1 CHECK(enables_enrollment IN (0, 1)),
    enables_completion_tracking INTEGER NOT NULL DEFAULT 1 CHECK(enables_completion_tracking IN (0, 1)),
    enables_cohorts INTEGER NOT NULL DEFAULT 0 CHECK(enables_cohorts IN (0, 1)),
    default_completion_mode TEXT CHECK(default_completion_mode IN ('content', 'attendance', 'hybrid')),
    default_publish_target TEXT CHECK(default_publish_target IN ('private', 'public')),
    repo_template TEXT,                        -- template-set name for repo scaffolding (Phase B); NULL = no repo offered
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    updated_at TEXT
);

CREATE INDEX idx_completion_models_active ON completion_models(is_active, display_order);

-- Seed the canonical models. 'undefined' is the default for courses whose
-- completion model has not yet been defined (the ~300 existing courses) and is
-- the courses.completion_model default.
INSERT INTO completion_models
 (slug, name, description, badge_class, display_order, is_active,
  is_public, enables_enrollment, enables_completion_tracking, enables_cohorts,
  default_completion_mode, default_publish_target, repo_template) VALUES
 ('undefined','Undefined',               'This course has not had its completion model defined.',                     'bg-secondary-subtle', 0, 1, 0, 0, 0, 0, NULL,         NULL,      NULL),
 ('simple',   'Simple / Self-paced',     'Self-paced content; the learner self-certifies completion.',               'bg-secondary-subtle', 1, 1, 0, 1, 1, 0, 'content',    'private', 'simple'),
 ('advanced', 'Advanced / Requirements', 'Self-paced with completion requirements (quiz, SCORM, or H5P).',           'bg-info-subtle',      2, 1, 0, 1, 1, 0, 'content',    'private', 'advanced'),
 ('cohort',   'Cohort / Facilitated',    'Facilitated group learning; attendance-based completion.',                 'bg-primary-subtle',   3, 1, 0, 1, 1, 1, 'attendance', 'private', 'cohort'),
 ('resource', 'Resource / Public',       'Public reference content; no authentication, enrollment, or tracking.',    'bg-warning-subtle',   4, 1, 1, 0, 0, 0, NULL,         'public',  'resource');

-- =====================================================
-- COURSE TECH TAXONOMIES — Hosting Platform + Course Technology
-- =====================================================
-- Two data-driven course taxonomies added alongside the completion_models rename,
-- both managed via taxonomy.php (tabs hosting_platforms / course_technologies).
--
-- hosting_platforms — WHERE a course's content lives/runs (Moodle, a standalone
--   website, GitHub Pages). Single-select; slug is the soft FK joined to
--   courses.hosting_platform. Replaces the former boolean courses.is_moodle
--   ("is it a Moodle course?" == hosting_platform = 'moodle'). DISTINCT from the
--   `platforms` taxonomy, which is the *registration* platform / system of record
--   (e.g. PSA Learning System / ELM).
CREATE TABLE hosting_platforms (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    slug TEXT NOT NULL UNIQUE,                 -- join key to courses.hosting_platform; locked once referenced
    name TEXT NOT NULL,
    description TEXT,
    badge_class TEXT,                          -- Bootstrap -subtle variant
    display_order INTEGER NOT NULL DEFAULT 0,
    is_active INTEGER NOT NULL DEFAULT 1 CHECK(is_active IN (0, 1)),
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    updated_at TEXT
);
CREATE INDEX idx_hosting_platforms_active ON hosting_platforms(is_active, display_order);

INSERT INTO hosting_platforms (slug, name, description, badge_class, display_order) VALUES
 ('moodle',       'Moodle',             'Hosted in Moodle (registration via the PSA Learning System / ELM).', 'bg-primary-subtle',   0),
 ('website',      'Standalone website', 'Served as a standalone website outside any LMS.',                    'bg-secondary-subtle', 1),
 ('github-pages', 'GitHub Pages',       'Published as a static site via GitHub Pages.',                       'bg-info-subtle',      2);

-- course_technologies — WHAT a course is built with (H5P, Articulate, SCORM
--   package, custom JavaScript). MULTI-select via the courses_course_technologies
--   junction. Orthogonal to hosting_platform: one H5P package can be SCORM-wrapped
--   and hosted in Moodle simultaneously.
CREATE TABLE course_technologies (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    slug TEXT NOT NULL UNIQUE,
    name TEXT NOT NULL,
    description TEXT,
    badge_class TEXT,
    display_order INTEGER NOT NULL DEFAULT 0,
    is_active INTEGER NOT NULL DEFAULT 1 CHECK(is_active IN (0, 1)),
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    updated_at TEXT
);
CREATE INDEX idx_course_technologies_active ON course_technologies(is_active, display_order);

INSERT INTO course_technologies (slug, name, description, badge_class, display_order) VALUES
 ('h5p',       'H5P',                  'Interactive HTML5 content (reports completion via xAPI).', 'bg-info-subtle',      0),
 ('storyline', 'Articulate Storyline', 'Articulate Storyline-authored content.',                  'bg-secondary-subtle', 1),
 ('rise',      'Articulate Rise',      'Articulate Rise-authored content.',                        'bg-secondary-subtle', 2),
 ('scorm',     'SCORM package',        'Content packaged to the SCORM standard.',                  'bg-primary-subtle',   3),
 ('custom-js', 'Custom JavaScript',    'Bespoke JavaScript-driven content.',                       'bg-warning-subtle',   4);

-- Junction: courses <-> course_technologies (multi-select).
CREATE TABLE courses_course_technologies (
    course_id TEXT NOT NULL,
    course_technology_id INTEGER NOT NULL,
    PRIMARY KEY (course_id, course_technology_id),
    FOREIGN KEY (course_id) REFERENCES courses(course_id) ON DELETE CASCADE,
    FOREIGN KEY (course_technology_id) REFERENCES course_technologies(id) ON DELETE CASCADE
);
CREATE INDEX idx_courses_course_technologies_tech ON courses_course_technologies(course_technology_id);

-- Junction: courses <-> courses (typed, directed pairwise relationships).
--
-- An edge (course_id -> related_course_id) is "owned" by course_id. For a
-- DIRECTIONAL type it reads one way on each course (e.g. course_id has
-- prerequisite related_course_id; related_course_id is a prerequisite FOR
-- course_id). For a SYMMETRIC type a single canonical row is stored with the
-- pair ordered course_id < related_course_id (enforced in the service layer)
-- and it reads the same on both courses. CHECK forbids self-relation; both
-- course FKs cascade so edges vanish when either endpoint course is deleted.
CREATE TABLE courses_related_courses (
    course_id TEXT NOT NULL,
    related_course_id TEXT NOT NULL,
    relationship_type_id INTEGER NOT NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    PRIMARY KEY (course_id, related_course_id, relationship_type_id),
    FOREIGN KEY (course_id) REFERENCES courses(course_id) ON DELETE CASCADE,
    FOREIGN KEY (related_course_id) REFERENCES courses(course_id) ON DELETE CASCADE,
    FOREIGN KEY (relationship_type_id) REFERENCES relationship_types(id) ON DELETE CASCADE,
    CHECK (course_id <> related_course_id)
);
CREATE INDEX idx_courses_related_courses_related ON courses_related_courses(related_course_id);
CREATE INDEX idx_courses_related_courses_type ON courses_related_courses(relationship_type_id);

-- Learning outcomes junction (one course -> many outcomes, ordered).
-- display_order preserves each course's pedagogical sequence; new adds append.
CREATE TABLE courses_learning_outcomes (
    course_id TEXT NOT NULL,
    learning_outcome_id INTEGER NOT NULL,
    display_order INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    PRIMARY KEY (course_id, learning_outcome_id),
    FOREIGN KEY (course_id) REFERENCES courses(course_id) ON DELETE CASCADE,
    FOREIGN KEY (learning_outcome_id) REFERENCES learning_outcomes(id) ON DELETE CASCADE
);
CREATE INDEX idx_courses_learning_outcomes_outcome ON courses_learning_outcomes(learning_outcome_id);

-- Junction: courses <-> hosting_platforms (MULTI-select). A course can be hosted
-- in more than one place at once — e.g. in Moodle for a SCORM component AND on a
-- standalone server. Replaced the former single courses.hosting_platform scalar.
CREATE TABLE courses_hosting_platforms (
    course_id TEXT NOT NULL,
    hosting_platform_id INTEGER NOT NULL,
    PRIMARY KEY (course_id, hosting_platform_id),
    FOREIGN KEY (course_id) REFERENCES courses(course_id) ON DELETE CASCADE,
    FOREIGN KEY (hosting_platform_id) REFERENCES hosting_platforms(id) ON DELETE CASCADE
);
CREATE INDEX idx_courses_hosting_platforms_platform ON courses_hosting_platforms(hosting_platform_id);

-- =====================================================
-- COURSE CHANGE REQUEST SYSTEM TABLES
-- =====================================================

-- Main change requests table
CREATE TABLE IF NOT EXISTS courses_changes (
    changeid TEXT PRIMARY KEY,
    courseid TEXT NOT NULL,
    category TEXT NOT NULL,
    description TEXT,
    scope TEXT CHECK(scope IN ('Minor', 'Moderate', 'Major', 'Unknown')),
    urgent INTEGER DEFAULT 0,
    progress TEXT DEFAULT 'Not Started' CHECK(progress IN ('Not Started', 'In Progress', 'In Review', 'Ready to Publish', 'Closed')),
    approval_status TEXT CHECK(approval_status IN ('Pending', 'Approved', 'On Hold', 'Not Required', 'Denied', '')),
    assign_to_id INTEGER REFERENCES people(id),
    crm_ticket_reference TEXT,
    date_created INTEGER DEFAULT (strftime('%s', 'now')),
    date_modified INTEGER DEFAULT (strftime('%s', 'now')),
    created_by_id INTEGER REFERENCES people(id),
    modified_by_id INTEGER REFERENCES people(id),
    github_issue_number INTEGER,
    github_issue_url TEXT,
    FOREIGN KEY (courseid) REFERENCES courses(course_id)
);

-- Categories for change requests
CREATE TABLE IF NOT EXISTS courses_changes_categories (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    category TEXT NOT NULL UNIQUE,
    summary TEXT,
    guidance TEXT,
    active INTEGER DEFAULT 1 CHECK(active IN (0, 1)),
    sort_order INTEGER DEFAULT 0
);

-- Categories are imported from legacy-data/course-change-guidance.json during setup

-- Comments/notes for change requests
CREATE TABLE IF NOT EXISTS courses_changes_comments (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    changeid TEXT NOT NULL,
    comment TEXT NOT NULL,
    created_by_id INTEGER REFERENCES people(id),
    created_at INTEGER DEFAULT (strftime('%s', 'now')),
    FOREIGN KEY (changeid) REFERENCES courses_changes(changeid) ON DELETE CASCADE
);

-- Timeline/history tracking
CREATE TABLE IF NOT EXISTS courses_changes_timeline (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    changeid TEXT NOT NULL,
    field TEXT NOT NULL,
    previous_value TEXT,
    new_value TEXT,
    changed_by_id INTEGER REFERENCES people(id),
    changed_at INTEGER DEFAULT (strftime('%s', 'now')),
    FOREIGN KEY (changeid) REFERENCES courses_changes(changeid) ON DELETE CASCADE
);

-- Links associated with change requests
CREATE TABLE IF NOT EXISTS courses_changes_links (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    changeid TEXT NOT NULL,
    url TEXT NOT NULL,
    description TEXT,
    created_at INTEGER DEFAULT (strftime('%s', 'now')),
    FOREIGN KEY (changeid) REFERENCES courses_changes(changeid) ON DELETE CASCADE
);

-- Files associated with change requests
CREATE TABLE IF NOT EXISTS courses_changes_files (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    changeid TEXT NOT NULL,
    filename TEXT NOT NULL,
    original_filename TEXT,
    uploaded_at INTEGER DEFAULT (strftime('%s', 'now')),
    uploaded_by_id INTEGER REFERENCES people(id),
    FOREIGN KEY (changeid) REFERENCES courses_changes(changeid) ON DELETE CASCADE
);

-- Create indexes for better performance
CREATE INDEX IF NOT EXISTS idx_changes_courseid ON courses_changes(courseid);
CREATE INDEX IF NOT EXISTS idx_changes_progress ON courses_changes(progress);
CREATE INDEX IF NOT EXISTS idx_changes_date ON courses_changes(date_created);
CREATE INDEX IF NOT EXISTS idx_comments_changeid ON courses_changes_comments(changeid);
CREATE INDEX IF NOT EXISTS idx_timeline_changeid ON courses_changes_timeline(changeid);
CREATE INDEX IF NOT EXISTS idx_links_changeid ON courses_changes_links(changeid);
CREATE INDEX IF NOT EXISTS idx_files_changeid ON courses_changes_files(changeid);
CREATE INDEX IF NOT EXISTS idx_courses_changes_created_by_id ON courses_changes(created_by_id);
CREATE INDEX IF NOT EXISTS idx_courses_changes_modified_by_id ON courses_changes(modified_by_id);
CREATE INDEX IF NOT EXISTS idx_courses_changes_assign_to_id ON courses_changes(assign_to_id);
CREATE INDEX IF NOT EXISTS idx_changes_comments_created_by_id ON courses_changes_comments(created_by_id);
CREATE INDEX IF NOT EXISTS idx_changes_timeline_changed_by_id ON courses_changes_timeline(changed_by_id);
CREATE INDEX IF NOT EXISTS idx_changes_files_uploaded_by_id ON courses_changes_files(uploaded_by_id);

-- Audit triggers for course change categories
CREATE TRIGGER audit_changes_categories_ins AFTER INSERT ON courses_changes_categories BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses_changes_categories.inserted', 'courses_changes_categories', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'category', NEW.category, 'summary', NEW.summary,
            'guidance', NEW.guidance, 'active', NEW.active, 'sort_order', NEW.sort_order));
END;
CREATE TRIGGER audit_changes_categories_upd AFTER UPDATE ON courses_changes_categories BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('courses_changes_categories.updated', 'courses_changes_categories', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'category', OLD.category, 'summary', OLD.summary,
                'guidance', OLD.guidance, 'active', OLD.active, 'sort_order', OLD.sort_order),
            json_object('id', NEW.id, 'category', NEW.category, 'summary', NEW.summary,
                'guidance', NEW.guidance, 'active', NEW.active, 'sort_order', NEW.sort_order)));
END;
CREATE TRIGGER audit_changes_categories_del AFTER DELETE ON courses_changes_categories BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses_changes_categories.deleted', 'courses_changes_categories', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'category', OLD.category, 'summary', OLD.summary,
            'guidance', OLD.guidance, 'active', OLD.active, 'sort_order', OLD.sort_order));
END;

-- =====================================================
-- RESOURCE REVIEW SYSTEM
-- =====================================================

CREATE TABLE IF NOT EXISTS resource_reviews (
    review_id TEXT PRIMARY KEY,
    status TEXT NOT NULL DEFAULT 'Draft' CHECK(status IN ('Draft', 'Completed')),
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    created_by TEXT NOT NULL,
    updated_at TEXT,
    updated_by TEXT,

    -- Part 1: Overview
    resource_type TEXT NOT NULL,
    course_id TEXT,
    resource_name TEXT NOT NULL,
    resource_owner TEXT,
    delivery_method TEXT,
    duration TEXT,
    audience TEXT,
    topic TEXT,
    learning_outcomes TEXT,
    notes TEXT,

    -- Part 2: Priorities and Impact
    measurable_outcomes TEXT,
    organizational_baseline TEXT,
    learning_metric TEXT,
    support_changing_skills TEXT,

    -- Part 3: BCPS Learning Principles
    principle_learner_centre TEXT CHECK(principle_learner_centre IN ('Yes', 'No', 'Yes & No')),
    principle_learner_centre_support TEXT,
    principle_business_priority TEXT CHECK(principle_business_priority IN ('Yes', 'No', 'Yes & No')),
    principle_business_priority_support TEXT,
    principle_available_jit TEXT CHECK(principle_available_jit IN ('Yes', 'No', 'Yes & No')),
    principle_available_jit_support TEXT,
    principle_empower_growth TEXT CHECK(principle_empower_growth IN ('Yes', 'No', 'Yes & No')),
    principle_empower_growth_support TEXT,
    principle_promote_connectedness TEXT CHECK(principle_promote_connectedness IN ('Yes', 'No', 'Yes & No')),
    principle_promote_connectedness_support TEXT,
    principle_anchor_content TEXT CHECK(principle_anchor_content IN ('Yes', 'No', 'Yes & No')),
    principle_anchor_content_support TEXT,
    principle_encourage_reflection TEXT CHECK(principle_encourage_reflection IN ('Yes', 'No', 'Yes & No')),
    principle_encourage_reflection_support TEXT,
    principle_overall_percent INTEGER CHECK(principle_overall_percent IN (25, 50, 75, 100)),

    -- Part 4: Continuous Improvement
    meets_accessibility TEXT CHECK(meets_accessibility IN ('Yes', 'No')),
    meets_accessibility_detail TEXT,
    missing_content TEXT CHECK(missing_content IN ('Yes', 'No')),
    missing_content_detail TEXT,
    reduces_risk TEXT CHECK(reduces_risk IN ('Yes', 'No')),
    reduces_risk_detail TEXT,
    significant_reach TEXT CHECK(significant_reach IN ('Yes', 'No')),
    significant_reach_detail TEXT,
    recommended_updates TEXT CHECK(recommended_updates IN ('Critical Updates', 'If Time Allows')),
    recommended_updates_detail TEXT,
    uncompleted_update_risk TEXT,
    resource_redirect TEXT CHECK(resource_redirect IN ('Yes', 'No')),
    resource_redirect_detail TEXT,

    FOREIGN KEY (course_id) REFERENCES courses(course_id)
);

CREATE INDEX IF NOT EXISTS idx_reviews_status ON resource_reviews(status);
CREATE INDEX IF NOT EXISTS idx_reviews_created_by ON resource_reviews(created_by);
CREATE INDEX IF NOT EXISTS idx_reviews_course_id ON resource_reviews(course_id);
CREATE INDEX IF NOT EXISTS idx_reviews_resource_type ON resource_reviews(resource_type);

-- Sync logging tables -----------------------------------------------------

CREATE TABLE IF NOT EXISTS sync_runs (
    sync_id INTEGER PRIMARY KEY AUTOINCREMENT,
    sync_type TEXT NOT NULL DEFAULT 'course' CHECK(sync_type IN ('course', 'enrolment')),
    started_at DATETIME NOT NULL,
    completed_at DATETIME,
    status TEXT NOT NULL DEFAULT 'running',
    feed_courses_processed INTEGER DEFAULT 0,
    database_courses_checked INTEGER DEFAULT 0,
    new_courses INTEGER DEFAULT 0,
    updated_courses INTEGER DEFAULT 0,
    reactivated_courses INTEGER DEFAULT 0,
    unchanged_courses INTEGER DEFAULT 0,
    removed_from_hub INTEGER DEFAULT 0,
    classes_parsed INTEGER DEFAULT 0,
    classes_updated INTEGER DEFAULT 0,
    error_message TEXT,
    log_file_path TEXT,
    created_at DATETIME DEFAULT (datetime('now', 'localtime'))
);

CREATE TABLE IF NOT EXISTS course_changes (
    change_id INTEGER PRIMARY KEY AUTOINCREMENT,
    sync_id INTEGER NOT NULL,
    course_id TEXT NOT NULL,
    elm_course_id TEXT,
    course_name TEXT,
    change_type TEXT NOT NULL,
    field_name TEXT,
    old_value TEXT,
    new_value TEXT,
    change_reason TEXT,
    created_at DATETIME DEFAULT (datetime('now', 'localtime')),
    FOREIGN KEY (sync_id) REFERENCES sync_runs(sync_id),
    FOREIGN KEY (course_id) REFERENCES courses(course_id)
);

CREATE INDEX IF NOT EXISTS idx_course_changes_course_id ON course_changes(course_id);
CREATE INDEX IF NOT EXISTS idx_course_changes_sync_id ON course_changes(sync_id);
CREATE INDEX IF NOT EXISTS idx_course_changes_created_at ON course_changes(created_at);
CREATE INDEX IF NOT EXISTS idx_sync_runs_started_at ON sync_runs(started_at);

-- ELM enrolment feed snapshot (#375). The full GBC_CURRENT_COURSE_INFO export
-- landed verbatim on every enrolment sync — one row per offering (item code)
-- per run. Captures EVERY offering, including external partner offerings that
-- have no matching class row, and ALL enrollment-status buckets, so downstream
-- reports (the weekly partner-stats saved query) can include data the classes
-- table never holds. The enrolment sync still updates matched classes; this is
-- the faithful landing zone it stopped discarding. Machine-written cache — NO
-- audit triggers (like github_repos/repo_files). See docs/guides/data-sync.md.
CREATE TABLE IF NOT EXISTS elm_course_stats (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    sync_run_id INTEGER NOT NULL,          -- provenance: which enrolment run landed this
    captured_at TEXT NOT NULL,             -- "as of" timestamp
    item_code TEXT NOT NULL,               -- offering code, verbatim (e.g. ITEM-2804-4)
    course_item_code TEXT,                 -- derived course code (ITEM-2804) for the courses join
    course_name TEXT,
    start_date TEXT,                       -- feed values landed verbatim (no ingest cleanup)
    end_date TEXT,
    type TEXT,
    facility TEXT,
    city TEXT,
    class_status TEXT,
    min_enroll INTEGER,
    max_enroll INTEGER,
    enrolled INTEGER DEFAULT 0,
    reserved_seats INTEGER DEFAULT 0,
    pending_approval INTEGER DEFAULT 0,
    waitlisted INTEGER DEFAULT 0,
    dropped INTEGER DEFAULT 0,
    denied INTEGER DEFAULT 0,
    completed INTEGER DEFAULT 0,
    not_completed INTEGER DEFAULT 0,
    in_progress INTEGER DEFAULT 0,
    planned INTEGER DEFAULT 0,
    waived INTEGER DEFAULT 0,
    enroll_date TEXT,
    drop_date TEXT,
    reminder_date TEXT,
    last_waitlist_date TEXT,
    raw_json TEXT,                          -- verbatim source rows: fidelity + schema-drift insurance
    FOREIGN KEY (sync_run_id) REFERENCES sync_runs(sync_id)
);

CREATE INDEX IF NOT EXISTS idx_elm_course_stats_run ON elm_course_stats(sync_run_id);
CREATE INDEX IF NOT EXISTS idx_elm_course_stats_item ON elm_course_stats(item_code);
CREATE INDEX IF NOT EXISTS idx_elm_course_stats_course_item ON elm_course_stats(course_item_code);

-- Convenience read surface: offerings from the most recent COMPLETED enrolment
-- run. The weekly partner-stats saved query reads this so it needs no run-picking
-- logic; LEFT JOIN courses on course_item_code for partner/platform attribution.
CREATE VIEW IF NOT EXISTS elm_course_stats_latest AS
SELECT s.*
FROM elm_course_stats s
WHERE s.sync_run_id = (
    SELECT MAX(sync_id) FROM sync_runs
    WHERE sync_type = 'enrolment' AND status = 'completed'
);

-- Application settings (key-value store)
CREATE TABLE IF NOT EXISTS app_settings (
    key TEXT PRIMARY KEY,
    value TEXT
);

-- =====================================================
-- EMAIL NOTIFICATION SYSTEM TABLES
-- =====================================================

-- Email templates — editable templates with placeholder tokens
CREATE TABLE IF NOT EXISTS email_templates (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    slug TEXT NOT NULL UNIQUE,
    event_trigger TEXT NOT NULL,
    name TEXT NOT NULL,
    description TEXT,
    subject TEXT NOT NULL,
    body_html TEXT,
    body_text TEXT,
    recipient_type TEXT NOT NULL CHECK(recipient_type IN ('function', 'submitter', 'dynamic', 'superusers')),
    recipient_function_id INTEGER,
    from_email TEXT DEFAULT 'Corporate.Learning.NoReply@gov.bc.ca',
    is_active INTEGER DEFAULT 1 CHECK(is_active IN (0, 1)),
    allow_daily_digest INTEGER NOT NULL DEFAULT 0 CHECK(allow_daily_digest IN (0, 1)),
    created_at DATETIME DEFAULT (datetime('now', 'localtime')),
    updated_at DATETIME DEFAULT (datetime('now', 'localtime')),
    FOREIGN KEY (recipient_function_id) REFERENCES functions(id)
);

-- Email log — audit trail of every send attempt
CREATE TABLE IF NOT EXISTS email_log (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    template_id INTEGER,
    template_slug TEXT,
    event_trigger TEXT,
    recipients TEXT,
    subject TEXT,
    body_preview TEXT,
    status TEXT NOT NULL CHECK(status IN ('sent', 'failed', 'skipped', 'queued', 'deferred')),
    ches_tx_id TEXT,
    error_message TEXT,
    context_json TEXT,
    sent_by TEXT,
    sent_at DATETIME DEFAULT (datetime('now', 'localtime')),
    FOREIGN KEY (template_id) REFERENCES email_templates(id)
);

CREATE INDEX IF NOT EXISTS idx_email_templates_event ON email_templates(event_trigger);
CREATE INDEX IF NOT EXISTS idx_email_templates_slug ON email_templates(slug);
CREATE INDEX IF NOT EXISTS idx_email_log_event ON email_log(event_trigger);
CREATE INDEX IF NOT EXISTS idx_email_log_status ON email_log(status);
CREATE INDEX IF NOT EXISTS idx_email_log_sent_at ON email_log(sent_at);
CREATE INDEX IF NOT EXISTS idx_email_log_template ON email_log(template_id);

-- Email queue — outbound emails pending delivery via CHES
CREATE TABLE IF NOT EXISTS email_queue (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    recipient_email TEXT NOT NULL,
    recipient_name TEXT,
    subject TEXT NOT NULL,
    body_text TEXT NOT NULL,
    body_html TEXT,
    status TEXT DEFAULT 'pending' CHECK(status IN ('pending', 'sent', 'failed')),
    attempts INTEGER DEFAULT 0,
    max_attempts INTEGER DEFAULT 3,
    last_error TEXT,
    ches_tx_id TEXT,
    context_json TEXT,
    created_at DATETIME DEFAULT (datetime('now', 'localtime')),
    sent_at DATETIME
);

CREATE INDEX IF NOT EXISTS idx_email_queue_status ON email_queue(status);
CREATE INDEX IF NOT EXISTS idx_email_queue_created ON email_queue(created_at);

-- Notification digest items — deferred notifications awaiting a daily digest
CREATE TABLE IF NOT EXISTS notification_digest_items (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    person_id INTEGER NOT NULL REFERENCES people(id),
    recipient_email TEXT NOT NULL,
    template_id INTEGER,
    template_slug TEXT NOT NULL,
    event_trigger TEXT NOT NULL,
    source_subject TEXT NOT NULL,
    source_body_text TEXT,
    source_body_html TEXT,
    context_json TEXT,
    digest_date TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'pending'
        CHECK(status IN ('pending', 'batched', 'skipped', 'failed')),
    email_queue_id INTEGER,
    batched_at TEXT,
    last_error TEXT,
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    FOREIGN KEY (template_id) REFERENCES email_templates(id)
);
CREATE INDEX IF NOT EXISTS idx_notification_digest_items_person_id ON notification_digest_items(person_id);

CREATE INDEX IF NOT EXISTS idx_notification_digest_items_pending
    ON notification_digest_items(status, digest_date, person_id);
CREATE INDEX IF NOT EXISTS idx_notification_digest_items_person
    ON notification_digest_items(person_id, digest_date);

-- =====================================================
-- ACCESS REQUESTS (onboarding)
-- =====================================================

CREATE TABLE IF NOT EXISTS access_requests (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    idir TEXT NOT NULL,
    -- What is being requested (#453 phase 4). 'staff' is the original onboarding
    -- flow: somebody wants an LSApp account. 'partner_contact' is a request to
    -- administer one learning partner in the LearningHUB, and carries partner_id.
    -- The two queues are reviewed in different places and grant different things,
    -- so every read MUST filter on kind — a partner request surfacing in the
    -- staff approval queue would let an admin grant an internal account by
    -- mistake.
    kind TEXT NOT NULL DEFAULT 'staff'
        CHECK(kind IN ('staff', 'partner_contact')),
    partner_id INTEGER REFERENCES partners(id),
    name TEXT,
    email TEXT,
    title TEXT,
    phone TEXT,
    department TEXT,
    division TEXT,
    branch TEXT,
    api_response_json TEXT,
    status TEXT NOT NULL DEFAULT 'Pending'
        CHECK(status IN ('Pending', 'Approved', 'Denied')),
    reviewed_by TEXT,
    reviewed_at TEXT,
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
);

CREATE INDEX IF NOT EXISTS idx_access_requests_status ON access_requests(status);
CREATE INDEX IF NOT EXISTS idx_access_requests_idir ON access_requests(idir);
CREATE INDEX IF NOT EXISTS idx_access_requests_kind ON access_requests(kind, status);
-- A person gets one staff request, and one request per partner. `idir` alone was
-- UNIQUE, which cannot express that: it would block a CLPA administering two
-- partners, and collide a partner request with that same person's staff
-- onboarding request.
--
-- COALESCE is load-bearing. A plain UNIQUE(idir, kind, partner_id) would NOT
-- constrain staff rows at all, because SQLite treats NULLs as distinct in a
-- unique index — two staff requests for the same person would both be accepted,
-- and onboarding.php reads its single row with LIMIT 1.
CREATE UNIQUE INDEX IF NOT EXISTS uq_access_requests_scope
    ON access_requests(idir COLLATE NOCASE, kind, COALESCE(partner_id, 0));

-- Calendar subscription tokens: per-user, revocable bearer credentials for the
-- public iCal class feed. Replaces embedding IDIR/network passwords in the
-- subscription URL. Only the sha256 hash of the token is stored; the plaintext
-- is shown to the owner once. `scope` selects which shared feed the token serves
-- (the whole-org firehose, or a single course/team) — there is no per-person
-- content. Tokens are independently revocable and carry an expiry.
CREATE TABLE IF NOT EXISTS calendar_tokens (
    id           INTEGER PRIMARY KEY AUTOINCREMENT,
    token_hash   TEXT NOT NULL UNIQUE,
    person_id    INTEGER NOT NULL REFERENCES people(id) ON DELETE CASCADE,
    scope        TEXT NOT NULL DEFAULT 'firehose'
        CHECK(scope = 'firehose' OR scope LIKE 'course:%' OR scope LIKE 'team:%'),
    label        TEXT,
    created_at   TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    revoked_at   TEXT,
    expires_at   TEXT
);

CREATE INDEX IF NOT EXISTS idx_calendar_tokens_hash ON calendar_tokens(token_hash);
CREATE INDEX IF NOT EXISTS idx_calendar_tokens_person ON calendar_tokens(person_id);

-- Page feedback / annotation threads
CREATE TABLE IF NOT EXISTS page_feedback_threads (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    site_key TEXT NOT NULL DEFAULT 'lsapp',
    page_url TEXT NOT NULL,
    page_path TEXT NOT NULL,
    page_title TEXT,
    selector TEXT,
    selector_text TEXT,
    selector_hash TEXT,
    anchor_text_before TEXT,
    anchor_text_after TEXT,
    x INTEGER,
    y INTEGER,
    anchor_offset_x REAL,
    anchor_offset_y REAL,
    -- Layered anchoring payload (JSON). Capture-time fallbacks tried in
    -- order at render time: label-relative (nearest heading + offset
    -- within its containing block) and a text-fragment snippet. The
    -- primary `selector` is still preferred when stable; this column
    -- only kicks in when the structural walk would otherwise orphan.
    anchor_strategies TEXT,
    viewport_width INTEGER,
    viewport_height INTEGER,
    scroll_x INTEGER NOT NULL DEFAULT 0,
    scroll_y INTEGER NOT NULL DEFAULT 0,
    note_title TEXT,
    note_body TEXT NOT NULL,
    -- Optional "suggested edit" fields. When original_text is set, the pin
    -- carries a text-change proposal: original_text is the verbatim
    -- selection at submit time, proposed_text is the user's replacement
    -- (may be empty to mean "remove this text"). Both NULL on plain pins.
    original_text TEXT,
    proposed_text TEXT,
    priority TEXT NOT NULL DEFAULT 'normal'
        CHECK(priority IN ('low', 'normal', 'high', 'critical')),
    status TEXT NOT NULL DEFAULT 'new'
        CHECK(status IN ('new', 'backlog', 'in_progress', 'closed', 'archived')),
    visibility TEXT NOT NULL DEFAULT 'internal'
        CHECK(visibility IN ('internal', 'team')),
    created_by TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    updated_at TEXT,
    resolved_at TEXT,
    resolved_by TEXT,
    github_owner TEXT,
    github_repo TEXT,
    github_issue_number INTEGER,
    github_issue_url TEXT,
    github_issue_node_id TEXT,
    github_state TEXT,
    github_labels_json TEXT,
    github_assignees_json TEXT,
    github_milestone_number INTEGER,
    github_last_synced_at TEXT,
    sync_status TEXT NOT NULL DEFAULT 'pending'
        CHECK(sync_status IN ('pending', 'synced', 'error', 'orphaned')),
    sync_error TEXT
);

CREATE INDEX IF NOT EXISTS idx_page_feedback_threads_path_status
    ON page_feedback_threads(page_path, status);
CREATE INDEX IF NOT EXISTS idx_page_feedback_threads_issue
    ON page_feedback_threads(github_owner, github_repo, github_issue_number);
CREATE INDEX IF NOT EXISTS idx_page_feedback_threads_sync_status
    ON page_feedback_threads(sync_status);
CREATE INDEX IF NOT EXISTS idx_page_feedback_threads_created_by
    ON page_feedback_threads(created_by);

CREATE TABLE IF NOT EXISTS page_feedback_comments (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    thread_id INTEGER NOT NULL,
    body TEXT NOT NULL,
    created_by TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    updated_at TEXT,
    source TEXT NOT NULL DEFAULT 'local'
        CHECK(source IN ('local', 'github')),
    github_comment_id INTEGER,
    github_comment_url TEXT,
    github_last_synced_at TEXT,
    sync_status TEXT NOT NULL DEFAULT 'pending'
        CHECK(sync_status IN ('pending', 'synced', 'error')),
    sync_error TEXT,
    FOREIGN KEY (thread_id) REFERENCES page_feedback_threads(id) ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_page_feedback_comments_thread
    ON page_feedback_comments(thread_id);

CREATE TABLE IF NOT EXISTS page_feedback_comment_mentions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    comment_id INTEGER NOT NULL,
    mentioned_idir TEXT NOT NULL,
    notified_at TEXT,
    skip_reason TEXT,
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    UNIQUE (comment_id, mentioned_idir),
    FOREIGN KEY (comment_id) REFERENCES page_feedback_comments(id) ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_page_feedback_comment_mentions_idir
    ON page_feedback_comment_mentions(mentioned_idir);

CREATE TABLE IF NOT EXISTS page_feedback_sync_runs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    direction TEXT NOT NULL CHECK(direction IN ('push', 'pull', 'repair')),
    status TEXT NOT NULL CHECK(status IN ('running', 'success', 'partial', 'error')),
    started_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    finished_at TEXT,
    items_processed INTEGER NOT NULL DEFAULT 0,
    items_failed INTEGER NOT NULL DEFAULT 0,
    log_json TEXT
);

CREATE TABLE IF NOT EXISTS page_feedback_attachments (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    thread_id INTEGER NOT NULL,
    comment_id INTEGER,
    filename TEXT NOT NULL,
    mime_type TEXT NOT NULL,
    size_bytes INTEGER NOT NULL,
    storage_path TEXT NOT NULL,
    sha256 TEXT NOT NULL,
    created_by TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    FOREIGN KEY (thread_id) REFERENCES page_feedback_threads(id) ON DELETE CASCADE,
    FOREIGN KEY (comment_id) REFERENCES page_feedback_comments(id) ON DELETE SET NULL
);

CREATE INDEX IF NOT EXISTS idx_page_feedback_attachments_thread
    ON page_feedback_attachments(thread_id);
CREATE INDEX IF NOT EXISTS idx_page_feedback_attachments_sha
    ON page_feedback_attachments(sha256);

-- Thread-to-thread relationships modeled after GitHub Issues' Relationships
-- panel: a thread can have at most one parent, an arbitrary number of
-- "blocks" links to other threads, and the inverse views ("sub-issues",
-- "blocked by") are derived at read time. Only two stored types because
-- each pair is symmetric — storing both sides would require a sync
-- invariant we don't need.
CREATE TABLE IF NOT EXISTS page_feedback_relationships (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    source_id INTEGER NOT NULL,
    target_id INTEGER NOT NULL,
    type TEXT NOT NULL CHECK(type IN ('parent', 'blocks')),
    created_by TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    -- GraphQL push state. Phase 7 ships local-only; the columns are seeded
    -- so the eventual GitHub-side mirror doesn't require another migration.
    github_synced INTEGER NOT NULL DEFAULT 0 CHECK(github_synced IN (0, 1)),
    github_last_synced_at TEXT,
    sync_error TEXT,
    UNIQUE(source_id, target_id, type),
    FOREIGN KEY (source_id) REFERENCES page_feedback_threads(id) ON DELETE CASCADE,
    FOREIGN KEY (target_id) REFERENCES page_feedback_threads(id) ON DELETE CASCADE,
    CHECK(source_id <> target_id)
);

CREATE INDEX IF NOT EXISTS idx_page_feedback_relationships_source
    ON page_feedback_relationships(source_id, type);
CREATE INDEX IF NOT EXISTS idx_page_feedback_relationships_target
    ON page_feedback_relationships(target_id, type);

-- Page feedback app_settings keys (configured at runtime, not pre-seeded):
--   page_feedback_enabled              '1' to enable GitHub sync, '0' or unset to disable
--   page_feedback_github_owner         GitHub org/user that owns the issue tracker repo
--   page_feedback_github_repo          GitHub repo name that receives feedback issues
--   page_feedback_github_labels_default Comma-separated default labels added to every issue
--   page_feedback_public_base_url      Optional public URL prefix used when rebuilding page links

-- =====================================================
-- AUDIT EVENT LOG
-- =====================================================

CREATE TABLE IF NOT EXISTS audit_log (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    event_type TEXT NOT NULL,
    entity_type TEXT NOT NULL,
    entity_id TEXT,
    action TEXT NOT NULL,
    actor TEXT,
    ip_address TEXT,
    changes_json TEXT,
    context_json TEXT,
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
);

CREATE INDEX IF NOT EXISTS idx_audit_log_entity ON audit_log(entity_type, entity_id);
CREATE INDEX IF NOT EXISTS idx_audit_log_created ON audit_log(created_at);
CREATE INDEX IF NOT EXISTS idx_audit_log_actor ON audit_log(actor);


-- Shared ministry directory (#547). Acronym is the feed key; IDs remain stable.
-- Missing ministries are marked inactive, never deleted by the weekly sync.
CREATE TABLE IF NOT EXISTS ministries (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    acronym TEXT NOT NULL COLLATE NOCASE UNIQUE CHECK(length(trim(acronym)) > 0),
    name TEXT NOT NULL CHECK(length(trim(name)) > 0),
    sector TEXT NOT NULL CHECK(length(trim(sector)) > 0),
    is_active INTEGER NOT NULL DEFAULT 1 CHECK(is_active IN (0, 1)),
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    updated_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
);

-- =====================================================
-- SCHEDULED TASKS
-- =====================================================

CREATE TABLE IF NOT EXISTS scheduled_tasks (
    key TEXT PRIMARY KEY,
    label TEXT NOT NULL,
    command TEXT NOT NULL,
    schedule TEXT NOT NULL,
    platform TEXT DEFAULT 'any' CHECK(platform IN ('any', 'linux', 'windows')),
    enabled INTEGER DEFAULT 1 CHECK(enabled IN (0, 1)),
    last_run_at TEXT,
    last_duration_seconds REAL,
    last_exit_code INTEGER,
    last_output TEXT,
    next_run_at TEXT,
    sort_order INTEGER DEFAULT 0
);

CREATE INDEX IF NOT EXISTS idx_scheduled_tasks_enabled ON scheduled_tasks(enabled);

INSERT OR IGNORE INTO scheduled_tasks (key, label, command, schedule, platform, sort_order) VALUES
    ('email_queue',              'Process Email Queue',           'tools/process_email_queue.php --batch=30',    '* * * * *',    'any',     1),
    ('newsletter_email_queue',   'Process Newsletter Email Queue','newsletters/process_email_queue.php',         '* * * * *',    'any',     2),
    ('scheduled_campaigns',      'Process Scheduled Campaigns',   'tools/process-scheduled-campaigns.php',       '*/15 * * * *', 'any',     3),
    ('subscriber_audit',         'Newsletter Subscriber Audit',   'tools/newsletter-subscriber-audit.php',       '0 * * * *',    'any',     4),
    ('people_audit',             'People Audit',                  'tools/people-audit.php',                      '0 6 * * *',    'any',     5),
    ('github_docs_sync',         'GitHub Docs Sync',              'tools/github-docs-sync.php',                  '0 */6 * * *',  'any',     6),
    ('unassigned_reminder',      'Unassigned Changes Reminder',   'tools/unassigned-changes-reminder.php',       '0 9 * * 1',   'any',     7),
    ('content_folder_scan',      'Content Folder Scan',           'tools/content-folder-scan.php',               '*/5 * * * *', 'windows', 8),
    ('content_inventory_trash',  'Content Inventory Trash Mover', 'tools/content-inventory-trash.php',           '0 3 * * *',   'windows', 9),
    ('content_inventory_purge',  'Content Inventory Purge',       'tools/content-inventory-purge.php --days=30', '0 4 * * 0',   'windows', 10),
    ('sqlite_backup',            'SQLite Backup',                 'tools/sqlite-backup.php',                     '15 1 * * *',  'any',     11),
    ('sqlite_backup_health',     'SQLite Backup Health Monitor',  'tools/sqlite-backup-health.php',              '0 20 * * *',  'any',     12),
    ('leave_digest',             'Weekly Leave Digest',           'tools/send_leave_digest.php',                 '0 7 * * 1',   'any',     13),
    ('daily_notification_digest','Daily Notification Digest',     'tools/process_daily_notification_digests.php','* * * * *',    'any',     14),
    ('page_feedback_push',       'Page Feedback Push',            'tools/page-feedback-push.php',                '*/5 * * * *', 'any',     15),
    ('page_feedback_pull',       'Page Feedback Pull',            'tools/page-feedback-pull.php',                '*/15 * * * *','any',     16),
    ('page_feedback_repair',     'Page Feedback Repair',          'tools/page-feedback-repair.php',              '0 */2 * * *', 'any',     17),
    ('page_feedback_auto_close', 'Page Feedback Auto-Close',      'tools/page-feedback-auto-close.php',          '* * * * *',   'any',     18),
    ('open_access_publish',      'Open Access Publisher',         'tools/publish_open_access.php',               '*/30 * * * *','any',     19),
    ('course_repo_conversion',   'Course Repo Conversion',        'tools/process_course_repo_conversions.php',   '* * * * *',   'any',     20),
    ('ical_publish',             'Calendar Feed Publisher',       'tools/publish_ical_feeds.php',                '*/5 * * * *', 'any',     21),
    ('content_index',            'Content Index',                 'tools/content-index.php',                     '*/10 * * * *','windows', 22),
    ('repo_index',               'GitHub Repo Index',             'tools/repo-index.php',                        '*/15 * * * *','any',     23),
    ('survey_course_sync',       'Course Survey Sync',            'tools/survey-course-sync.php',                '0 * * * *',   'any',     24),
    ('ministry_sync',            'Ministry Directory Sync',        'tools/ministry-sync.php',                     '0 5 * * 1',   'any',     25);

-- Course "convert legacy content folder to GitHub repo" job queue.
-- Each row is a one-off background job: the course page enqueues it (instant);
-- the scheduler-run worker packages the folder and creates the repo (minutes),
-- which is far too long to hold a web request open. No audit triggers — this is
-- a transient operational queue, not an audited domain entity.
CREATE TABLE IF NOT EXISTS course_repo_conversion_jobs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    course_id TEXT NOT NULL,
    repo_name TEXT NOT NULL,
    description TEXT,
    status TEXT NOT NULL DEFAULT 'pending' CHECK(status IN ('pending', 'running', 'done', 'error', 'awaiting_approval')),
    message TEXT,
    repo_url TEXT,
    requested_by TEXT,
    job_type TEXT NOT NULL DEFAULT 'convert' CHECK(job_type IN ('convert', 'scaffold')),
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    started_at TEXT,
    finished_at TEXT
);

CREATE INDEX IF NOT EXISTS idx_course_repo_conversion_jobs_status ON course_repo_conversion_jobs(status);
CREATE INDEX IF NOT EXISTS idx_course_repo_conversion_jobs_course ON course_repo_conversion_jobs(course_id);


-- Seed default email templates
INSERT OR IGNORE INTO email_templates (slug, event_trigger, name, description, subject, body_html, body_text, recipient_type, from_email) VALUES
('partner-request-team-notify', 'partner.requested', 'Partner Request — Team Notification',
 'Notifies superusers when a new partner request is submitted.',
 'New Learning Partner Request: {{partner_name}}',
 '<h2>New Learning Partner Request</h2><p>A new learning partner request has been submitted.</p><p><strong>Partner:</strong> {{partner_name}}</p><p><strong>Contact:</strong> {{contact_name}} ({{contact_email}})</p><p><a href="{{admin_url}}">Review this request</a></p>',
 'New Learning Partner Request\n\nPartner: {{partner_name}}\nContact: {{contact_name}} ({{contact_email}})\n\nReview: {{admin_url}}',
 'superusers', 'Corporate.Learning.NoReply@gov.bc.ca'),

('partner-request-confirmation', 'partner.requested', 'Partner Request — Submitter Confirmation',
 'Confirms receipt of a partner request to the person who submitted it.',
 'Your Learning Partner Request Has Been Received',
 '<h2>Thank You for Your Request</h2><p>We have received your request to become a Learning Partner for <strong>{{partner_name}}</strong>.</p><p>Our team will review your request and follow up with next steps.</p>',
 'Thank you for your request to become a Learning Partner for {{partner_name}}.\n\nOur team will review your request and follow up with next steps.',
 'submitter', 'Corporate.Learning.NoReply@gov.bc.ca'),

('partner-approved-team-notify', 'partner.approved', 'Partner Approved — Team Notification',
 'Notifies superusers when a partner is approved.',
 'Learning Partner Approved: {{partner_name}}',
 '<h2>Partner Approved</h2><p><strong>{{partner_name}}</strong> has been approved as a Learning Partner by {{approved_by}}.</p><p><a href="{{dashboard_url}}">View partner details</a></p>',
 'Partner Approved: {{partner_name}}\nApproved by: {{approved_by}}\n\nView: {{dashboard_url}}',
 'superusers', 'Corporate.Learning.NoReply@gov.bc.ca'),

('partner-approved-welcome', 'partner.approved', 'Partner Approved — Welcome Email',
 'Sends a welcome email to the partner contacts after approval.',
 'Welcome to BC Public Service Learning Partners — {{partner_name}}',
 '<h2>Welcome to Learning Partners</h2><p>Congratulations! <strong>{{partner_name}}</strong> has been approved as a BC Public Service Learning Partner.</p><p>You can manage your courses and partnership details through the <a href="{{dashboard_url}}">Partner Dashboard</a>.</p>',
 'Welcome to Learning Partners!\n\n{{partner_name}} has been approved as a BC Public Service Learning Partner.\n\nPartner Dashboard: {{dashboard_url}}',
 'dynamic', 'Corporate.Learning.NoReply@gov.bc.ca'),

-- Partner course submission and approval templates
('partner-course-submitted-confirmation', 'partner.course_submitted', 'Partner Course Submitted — Confirmation',
 'Confirms receipt of a course submission to the partner contact who submitted it.',
 'Course Submitted for Review: {{course_name}}',
 '<h2>Course Submitted for Review</h2><p>Your course <strong>{{course_name}}</strong> has been submitted for review on behalf of <strong>{{partner_name}}</strong>.</p><p>Our team will review your submission and follow up as soon as possible. You can continue to edit the course details on your <a href="{{dashboard_url}}">Partner Dashboard</a> while it is under review.</p>',
 'Course Submitted for Review\n\nYour course "{{course_name}}" has been submitted for review on behalf of {{partner_name}}.\n\nOur team will review your submission and follow up as soon as possible.\n\nPartner Dashboard: {{dashboard_url}}',
 'submitter', 'Corporate.Learning.NoReply@gov.bc.ca'),

('partner-course-submitted-team-notify', 'partner.course_submitted', 'Partner Course Submitted — Team Notification',
 'Notifies the Partnership Management function group when a partner submits a course for review.',
 'New Partner Course Submission: {{course_name}} ({{partner_name}})',
 '<h2>New Partner Course Submission</h2><p><strong>{{partner_name}}</strong> has submitted a new course for review.</p><p><strong>Course:</strong> {{course_name}}</p><p><strong>Submitted by:</strong> {{submitter_name}}</p><p><a href="{{admin_url}}">Review this course</a></p>',
 'New Partner Course Submission\n\nPartner: {{partner_name}}\nCourse: {{course_name}}\nSubmitted by: {{submitter_name}}\n\nReview: {{admin_url}}',
 'function', 'Corporate.Learning.NoReply@gov.bc.ca'),

('partner-course-approved', 'partner.course_approved', 'Partner Course Approved — Partner Notification',
 'Notifies partner contacts that their course has been approved and will be published.',
 'Course Approved: {{course_name}}',
 '<h2>Your Course Has Been Approved</h2><p>Great news! Your course <strong>{{course_name}}</strong> has been approved for the LearningHUB.</p><p>It will be published and available to BC Public Service employees within 24 hours.</p><p>You can manage your courses at any time from your <a href="{{dashboard_url}}">Partner Dashboard</a>.</p><p>Thank you for your contribution to learning in the BC Public Service!</p>',
 'Your Course Has Been Approved\n\nGreat news! Your course "{{course_name}}" has been approved for the LearningHUB.\n\nIt will be published and available to BC Public Service employees within 24 hours.\n\nPartner Dashboard: {{dashboard_url}}\n\nThank you for your contribution to learning in the BC Public Service!',
 'dynamic', 'Corporate.Learning.NoReply@gov.bc.ca'),

('partner-course-published-team-notify', 'partner.course_approved', 'Partner Course Published — Team Notification',
 'Notifies the Partnership Management function group when a partner course is approved/published.',
 'Partner Course Published: {{course_name}} ({{partner_name}})',
 '<h2>Partner Course Published</h2><p><strong>{{course_name}}</strong> from <strong>{{partner_name}}</strong> has been approved by {{approved_by}} and will be published to the LearningHUB.</p>',
 'Partner Course Published\n\nCourse: {{course_name}}\nPartner: {{partner_name}}\nApproved by: {{approved_by}}',
 'function', 'Corporate.Learning.NoReply@gov.bc.ca'),

('partner-contact-request-confirmation', 'partner.contact_requested', 'Partner Contact Request — Requester Confirmation',
 'Confirms receipt of a contact access request to the person who submitted it.',
 'Your Access Request Has Been Received — {{partner_name}}',
 '<h2>Access Request Received</h2><p>We have received your request to manage courses for <strong>{{partner_name}}</strong> on the LearningHUB.</p><p>Our team will review your request and follow up with next steps.</p>',
 'Access Request Received\n\nWe have received your request to manage courses for {{partner_name}} on the LearningHUB.\n\nOur team will review your request and follow up with next steps.',
 'submitter', 'Corporate.Learning.NoReply@gov.bc.ca'),

('partner-contact-request-team-notify', 'partner.contact_requested', 'Partner Contact Request — Team Notification',
 'Notifies the partnership management team when someone requests to be added as a contact for an existing partner.',
 'Partner Contact Request: {{partner_name}}',
 '<h2>Partner Contact Request</h2><p>Someone has requested access to manage courses for <strong>{{partner_name}}</strong>.</p><table border="1" cellpadding="8" cellspacing="0" style="border-collapse:collapse;font-family:Arial,sans-serif;"><tr><td><strong>Name</strong></td><td>{{requester_name}}</td></tr><tr><td><strong>Email</strong></td><td>{{requester_email}}</td></tr><tr><td><strong>IDIR</strong></td><td>{{requester_idir}}</td></tr><tr><td><strong>Title</strong></td><td>{{requester_title}}</td></tr></table><p><a href="{{admin_url}}">Review in Partners Admin</a></p>',
 'Partner Contact Request\n\nPartner: {{partner_name}}\nName: {{requester_name}}\nEmail: {{requester_email}}\nIDIR: {{requester_idir}}\nTitle: {{requester_title}}\n\nReview: {{admin_url}}',
 'function', 'Corporate.Learning.NoReply@gov.bc.ca'),

('partner-contact-approved-welcome', 'partner.contact_approved', 'Partner Contact Approved — Welcome',
 'Welcomes a newly approved contact to their partner dashboard.',
 'You Now Have Access to {{partner_name}} on the LearningHUB',
 '<h2>Access Approved</h2><p>You have been added as a contact for <strong>{{partner_name}}</strong> on the LearningHUB.</p><p>You can now manage courses for this partner from your <a href="{{dashboard_url}}">Partner Dashboard</a>.</p>',
 'Access Approved\n\nYou have been added as a contact for {{partner_name}} on the LearningHUB.\n\nPartner Dashboard: {{dashboard_url}}',
 'dynamic', 'Corporate.Learning.NoReply@gov.bc.ca'),

('partner-contact-approved-team-notify', 'partner.contact_approved', 'Partner Contact Approved — Team Notification',
 'Notifies the partnership management team when a contact request is approved.',
 'Partner Contact Approved: {{requester_name}} → {{partner_name}}',
 '<h2>Partner Contact Approved</h2><p><strong>{{requester_name}}</strong> has been approved as a contact for <strong>{{partner_name}}</strong> by {{approved_by}}.</p>',
 'Partner Contact Approved\n\nName: {{requester_name}}\nPartner: {{partner_name}}\nApproved by: {{approved_by}}',
 'function', 'Corporate.Learning.NoReply@gov.bc.ca');

-- Set recipient_function_id for function-type templates (Corporate Learning Partnership Management)
UPDATE email_templates SET recipient_function_id = (SELECT id FROM functions WHERE name = 'Corporate Learning Partnership Management')
WHERE recipient_type = 'function' AND recipient_function_id IS NULL
  AND slug IN ('partner-course-submitted-team-notify', 'partner-course-published-team-notify',
               'partner-contact-request-team-notify', 'partner-contact-approved-team-notify');

-- Onboarding templates
INSERT OR IGNORE INTO email_templates (slug, event_trigger, name, description, subject, body_html, body_text, recipient_type, from_email) VALUES
('account-created-welcome', 'account.created', 'Account Activated — Welcome',
 'Sent to the new user when their account is activated.',
 'Welcome to LSApp — Your Account is Active',
 '<h2>Welcome to LSApp</h2><p>Hi {{user_name}},</p><p>Your account has been activated and you can start using LSApp right away:</p><p><a href="{{app_url}}">{{app_url}}</a></p><p><a href="{{profile_url}}">View your profile</a></p>',
 'Welcome to LSApp\n\nHi {{user_name}},\n\nYour account has been activated.\n\nAccess: {{app_url}}\nProfile: {{profile_url}}',
 'submitter', 'Corporate.Learning.NoReply@gov.bc.ca'),

('account-created-admin-notify', 'account.created', 'Account Activated — Admin Notification',
 'Notifies the admin team when a new account is created.',
 'New Account Activated: {{user_name}} ({{user_idir}})',
 '<h2>New Account Activated</h2><p>A new account has been activated in LSApp.</p><ul><li>Name: {{user_name}}</li><li>IDIR: {{user_idir}}</li><li>Email: {{user_email}}</li><li>Title: {{user_title}}</li><li>Method: {{creation_method}}</li></ul><p><a href="{{profile_url}}">View profile</a></p>',
 'New Account Activated\n\nName: {{user_name}}\nIDIR: {{user_idir}}\nEmail: {{user_email}}\nTitle: {{user_title}}\nMethod: {{creation_method}}\n\nView profile: {{profile_url}}',
 'dynamic', 'Corporate.Learning.NoReply@gov.bc.ca'),

('account-requested-confirmation', 'account.requested', 'Access Requested — Confirmation',
 'Confirms to the user that their access request has been submitted.',
 'Your LSApp Access Request Has Been Received',
 '<h2>Access Request Received</h2><p>Hi {{user_name}},</p><p>Your access request has been submitted. A team member will review it and you will be notified once approved.</p>',
 'Access Request Received\n\nHi {{user_name}},\n\nYour access request has been submitted. You will be notified once approved.',
 'submitter', 'Corporate.Learning.NoReply@gov.bc.ca'),

('account-requested-admin-notify', 'account.requested', 'Access Requested — Admin Notification',
 'Notifies the admin team when a new access request is submitted.',
 'New Access Request: {{user_name}} ({{user_idir}})',
 '<h2>New Access Request</h2><p>A new access request has been submitted.</p><ul><li>Name: {{user_name}}</li><li>IDIR: {{user_idir}}</li><li>Email: {{user_email}}</li><li>Title: {{user_title}}</li></ul><p><a href="{{review_url}}">Review pending requests</a></p>',
 'New Access Request\n\nName: {{user_name}}\nIDIR: {{user_idir}}\nEmail: {{user_email}}\n\nReview: {{review_url}}',
 'dynamic', 'Corporate.Learning.NoReply@gov.bc.ca'),

-- Course request templates
('course-requested-confirmation', 'course.requested', 'Course Requested — Confirmation',
 'Confirms to the requester that their new course request has been submitted.',
 'Course Request Submitted: {{course_name}}',
 '<h2>Course Request Submitted</h2><p>Your new course request for <strong>{{course_name}}</strong> has been submitted successfully.</p><p>A member of the Corporate Learning team will review your request. You can view the course details at any time:</p><p><a href="{{course_url}}">View Course</a></p>',
 'Course Request Submitted\n\nYour new course request for "{{course_name}}" has been submitted successfully.\n\nView course: {{course_url}}',
 'submitter', 'Corporate.Learning.NoReply@gov.bc.ca'),

('course-requested-admin-notify', 'course.requested', 'Course Requested — Admin Notification',
 'Notifies admins when a new course request is submitted.',
 'New Course Request: {{course_name}}',
 '<h2>New Course Request</h2><p><strong>{{requested_by}}</strong> has submitted a new course request.</p><p><strong>Course:</strong> {{course_name}}</p><p><a href="{{course_url}}">Review this course</a></p>',
 'New Course Request\n\nRequested by: {{requested_by}}\nCourse: {{course_name}}\n\nReview: {{course_url}}',
 'superusers', 'Corporate.Learning.NoReply@gov.bc.ca'),

('course-requested-team-notify', 'course.requested.team', 'Course Requested — Team Notification',
 'Notifies assigned team members when they are added to a new course request.',
 'You have been added to a new course: {{course_name}}',
 '<h2>New Course Team Assignment</h2><p>You have been added to the team for a new course request: <strong>{{course_name}}</strong>.</p><p>Requested by: {{requested_by}}</p><p><a href="{{course_url}}">View Course</a></p>',
 'New Course Team Assignment\n\nYou have been added to the team for a new course request: "{{course_name}}".\n\nRequested by: {{requested_by}}\n\nView course: {{course_url}}',
 'dynamic', 'Corporate.Learning.NoReply@gov.bc.ca'),

-- Course change request templates
('course-change-created-confirmation', 'course.change.created', 'Change Request Created — Confirmation',
 'Confirms to the creator that their course change request has been submitted.',
 'Change Request Submitted: {{course_name}} — {{category}}',
 '<h2>Change Request Submitted</h2><p>Your change request for <strong>{{course_name}}</strong> has been submitted.</p><p><strong>Category:</strong> {{category}}<br><strong>Scope:</strong> {{scope}}<br><strong>Assigned to:</strong> {{assignee_name}}</p><p>{{description_preview}}</p><p><a href="{{view_url}}">View Change Request</a></p>',
 'Change Request Submitted\n\nCourse: {{course_name}}\nCategory: {{category}}\nScope: {{scope}}\nAssigned to: {{assignee_name}}\n\n{{description_preview}}\n\nView: {{view_url}}',
 'submitter', 'Corporate.Learning.NoReply@gov.bc.ca'),

('course-change-created-pool', 'course.change.created', 'Course Change Created — Developer Pool',
 'Notifies the developer pool when a new course change request is created.',
 'New Course Change Request: {{course_name}} ({{category}})',
 '<h2>New Course Change Request</h2><p>A new <strong>{{category}}</strong> request has been created for <strong>{{course_name}}</strong>.</p><p><strong>Scope:</strong> {{scope}}<br><strong>Created by:</strong> {{creator_name}}</p><p>{{description_preview}}</p><p><a href="{{view_url}}">View Change Request</a></p>',
 'New Course Change Request\n\nCategory: {{category}}\nCourse: {{course_name}}\nScope: {{scope}}\nCreated by: {{creator_name}}\n\n{{description_preview}}\n\nView: {{view_url}}',
 'function', 'Corporate.Learning.NoReply@gov.bc.ca'),

('course-change-created-assignee', 'course.change.created', 'Course Change Created — Assignee Notification',
 'Notifies the assigned person when a course change request is created and assigned to them.',
 'Course Change Assigned to You: {{course_name}} ({{category}})',
 '<h2>Course Change Request Assigned to You</h2><p>A <strong>{{category}}</strong> request for <strong>{{course_name}}</strong> has been assigned to you by {{creator_name}}.</p><p><strong>Scope:</strong> {{scope}}</p><p>{{description_preview}}</p><p><a href="{{view_url}}">View Change Request</a></p>',
 'Course Change Request Assigned to You\n\nCategory: {{category}}\nCourse: {{course_name}}\nScope: {{scope}}\nAssigned by: {{creator_name}}\n\n{{description_preview}}\n\nView: {{view_url}}',
 'dynamic', 'Corporate.Learning.NoReply@gov.bc.ca'),

('course-change-comment', 'course.change.comment', 'Change Request — New Comment',
 'Notifies stakeholders when a new comment is added to a course change request.',
 'New Comment on Change Request: {{course_name}} — {{category}}',
 '<h2>New Comment</h2><p><strong>{{commenter_name}}</strong> commented on the change request for <strong>{{course_name}}</strong> ({{category}}):</p><blockquote>{{comment_preview}}</blockquote><p><a href="{{view_url}}">View Change Request</a></p>',
 'New Comment\n\n{{commenter_name}} commented on the change request for "{{course_name}}" ({{category}}):\n\n"{{comment_preview}}"\n\nView: {{view_url}}',
 'dynamic', 'Corporate.Learning.NoReply@gov.bc.ca'),

('course-change-assigned', 'course.change.assigned', 'Change Request — Assigned',
 'Notifies the assignee when a course change request is claimed or assigned to them.',
 'Change Request Assigned to You: {{course_name}} — {{category}}',
 '<h2>Change Request Assigned</h2><p>A change request for <strong>{{course_name}}</strong> has been assigned to you.</p><p><strong>Category:</strong> {{category}}<br><strong>Scope:</strong> {{scope}}</p><p><a href="{{view_url}}">View Change Request</a></p>',
 'Change Request Assigned\n\nA change request for "{{course_name}}" has been assigned to you.\n\nCategory: {{category}}\nScope: {{scope}}\n\nView: {{view_url}}',
 'dynamic', 'Corporate.Learning.NoReply@gov.bc.ca'),

('course-change-progress', 'course.change.progress', 'Change Request — Progress Updated',
 'Notifies stakeholders when a course change request progress is updated.',
 'Change Request Updated: {{course_name}} — {{progress}}',
 '<h2>Change Request Updated</h2><p>The change request for <strong>{{course_name}}</strong> ({{category}}) has been updated to <strong>{{progress}}</strong>.</p><p><a href="{{view_url}}">View Change Request</a></p>',
 'Change Request Updated\n\nCourse: {{course_name}}\nCategory: {{category}}\nProgress: {{progress}}\n\nView: {{view_url}}',
 'dynamic', 'Corporate.Learning.NoReply@gov.bc.ca'),

('course-change-closed', 'course.change.closed', 'Change Request — Closed',
 'Notifies stakeholders when a course change request is closed.',
 'Change Request Closed: {{course_name}} — {{category}}',
 '<h2>Change Request Closed</h2><p>The change request for <strong>{{course_name}}</strong> ({{category}}) has been closed.</p><p><a href="{{view_url}}">View Change Request</a></p>',
 'Change Request Closed\n\nCourse: {{course_name}}\nCategory: {{category}}\n\nView: {{view_url}}',
 'dynamic', 'Corporate.Learning.NoReply@gov.bc.ca'),

-- Course updated templates
('course-updated-team-notify', 'course.updated', 'Course Updated — Team Notification',
 'Notifies the course steward and developer when a course is edited.',
 'Course Updated: {{course_name}}',
 '<h2>Course Updated</h2><p><strong>{{course_name}}</strong> has been updated by {{modified_by_name}}.</p><p><a href="{{course_url}}">View course</a></p>',
 'Course Updated\n\nCourse: {{course_name}}\nUpdated by: {{modified_by_name}}\n\nView: {{course_url}}',
 'dynamic', 'Corporate.Learning.NoReply@gov.bc.ca'),

('course-updated-confirmation', 'course.updated', 'Course Updated — Editor Confirmation',
 'Confirms to the person who edited a course that the changes were saved.',
 'Course Updated: {{course_name}}',
 '<h2>Course Updated</h2><p>Your changes to <strong>{{course_name}}</strong> have been saved.</p><p><a href="{{course_url}}">View course</a></p>',
 'Course Updated\n\nYour changes to {{course_name}} have been saved.\n\nView: {{course_url}}',
 'submitter', 'Corporate.Learning.NoReply@gov.bc.ca'),

('course-updated-telemetry', 'course.updated', 'Course Updated — Telemetry Monitoring',
 'Notifies the Telemetry Monitoring function when a course is edited.',
 'Course Updated: {{course_name}}',
 '<h2>Course Updated</h2><p><strong>{{course_name}}</strong> has been updated by {{modified_by_name}}.</p><p><a href="{{course_url}}">View course</a></p>',
 'Course Updated\n\nCourse: {{course_name}}\nUpdated by: {{modified_by_name}}\n\nView: {{course_url}}',
 'function', 'Corporate.Learning.NoReply@gov.bc.ca'),

('scheduling-term-opened', 'scheduling.term_opened', 'Scheduling — Confirm Your Assignments',
 'Sent to facilitators when a scheduling term is opened for confirmation.',
 'Action Required: Confirm Your Class Schedule — {{term_name}}',
 '<h2>Schedule Confirmation Needed</h2><p>The scheduling term <strong>{{term_name}}</strong> has been opened for confirmation.</p><p>Please review your tentative class assignments and confirm or decline each one:</p><p><a href="{{schedule_url}}">View My Assignments</a></p>',
 'Schedule Confirmation Needed\n\nThe scheduling term "{{term_name}}" has been opened for confirmation.\n\nPlease review your assignments:\n{{schedule_url}}',
 'dynamic', 'Corporate.Learning.NoReply@gov.bc.ca'),
('leave-weekly-digest', 'leave.weekly_digest', 'Weekly Leave Digest',
 'Sent every Monday morning showing who is off this coming week.',
 'Leave Calendar — Week of {{week_start_formatted}}',
 '<h2>Leave Calendar</h2><p>Week of <strong>{{week_start_formatted}}</strong> to <strong>{{week_end_formatted}}</strong></p><p>{{total_away}} people away this week.</p>{{digest_html}}<p style="margin-top:16px;"><a href="{{calendar_url}}">View Team Calendar</a></p>',
 'Leave Calendar — Week of {{week_start_formatted}} to {{week_end_formatted}}\n\n{{total_away}} people away this week.\n{{digest_text}}\nView calendar: {{calendar_url}}',
 'dynamic', 'Corporate.Learning.NoReply@gov.bc.ca'),

('daily-notification-digest', 'notifications.daily_digest', 'Daily Notification Digest',
 'Rolls up opted-in internal notifications into one daily email per person.',
 'Your LSApp daily digest — {{item_count}} update{{plural_s}}',
 '<h2>Your LSApp daily digest for {{digest_date_display}}</h2><p>Here are the internal LSApp notifications from today, grouped by type. You''re receiving this as a digest because your profile is set to <strong>Daily digest</strong>.</p>{{digest_body}}<hr><p style="font-size:smaller;color:#666;">To return to immediate delivery, update your profile at <a href="{{profile_url}}">{{profile_url}}</a>.</p>',
 'Your LSApp daily digest for {{digest_date_display}}\n\n{{digest_body}}\n\nTo return to immediate delivery, update your profile at {{profile_url}}.',
 'dynamic', 'Corporate.Learning.NoReply@gov.bc.ca'),

('page-feedback-closed-submitter', 'page_feedback.closed', 'Page Feedback Closed — Submitter Notification',
 'Notifies the person who submitted a piece of page feedback that it has been closed.',
 'Your feedback was closed: {{feedback_title}}',
 '<h2>Your feedback was closed</h2><p>Hi {{submitter_name}},</p><p>Your feedback on <strong>{{page_title}}</strong> has been closed by {{closed_by}}.</p><blockquote>{{feedback_title}}</blockquote><p><a href="{{view_url}}">View the feedback thread</a></p>',
 'Your feedback was closed\n\nHi {{submitter_name}},\n\nYour feedback on "{{page_title}}" has been closed by {{closed_by}}.\n\n"{{feedback_title}}"\n\nView: {{view_url}}',
 'submitter', 'Corporate.Learning.NoReply@gov.bc.ca'),

('page-feedback-mention', 'page_feedback.mentioned', 'Page Feedback — Mention Notification',
 'Notifies a person when they are @mentioned in a page feedback comment.',
 '{{commenter_name}} mentioned you in feedback: {{feedback_title}}',
 '<h2>You were mentioned in feedback</h2><p>Hi {{mentioned_name}},</p><p><strong>{{commenter_name}}</strong> mentioned you in a feedback thread on <em>{{feedback_title}}</em>.</p><p>Their comment:</p><blockquote>{{comment_preview}}</blockquote><p><a href="{{view_url}}">View the feedback thread</a></p>',
 'You were mentioned in feedback\n\nHi {{mentioned_name}},\n\n{{commenter_name}} mentioned you in a feedback thread on "{{feedback_title}}".\n\nTheir comment:\n\n"{{comment_preview}}"\n\nView: {{view_url}}',
 'dynamic', 'Corporate.Learning.NoReply@gov.bc.ca');

-- Course repo conversion (async folder→repo job) — notify the requestor.
INSERT OR IGNORE INTO email_templates (slug, event_trigger, name, description, subject, body_html, body_text, recipient_type, from_email) VALUES
('course-repo-converted', 'course.repo.converted', 'Course Repo Conversion — Complete',
 'Notifies the person who requested a folder→repo conversion that the repository is ready.',
 'Your course repository “{{repo_name}}” is ready',
 '<h2>Your course repository is ready</h2><p>The content folder for <strong>{{course_name}}</strong> has been packaged into a new GitHub repository.</p><p><strong>Repository:</strong> <a href="{{repo_url}}">{{repo_url}}</a></p><p>The course is now linked to it — you can publish it as a course site from the course page.</p><p><a href="{{course_url}}">Open the course</a></p>',
 'Your course repository is ready\n\nThe content folder for {{course_name}} has been packaged into a new GitHub repository.\n\nRepository: {{repo_url}}\n\nThe course is now linked to it — you can publish it as a course site from the course page.\n\nOpen the course: {{course_url}}',
 'submitter', 'Corporate.Learning.NoReply@gov.bc.ca'),

('course-repo-conversion-failed', 'course.repo.conversion_failed', 'Course Repo Conversion — Failed',
 'Notifies the person who requested a folder→repo conversion that it did not complete.',
 'Course repository conversion failed: {{repo_name}}',
 '<h2>Course repository conversion failed</h2><p>The conversion of the content folder for <strong>{{course_name}}</strong> into the repository <code>{{repo_name}}</code> did not complete.</p><p><strong>Reason:</strong> {{error_message}}</p><p>You can retry from the course page.</p><p><a href="{{course_url}}">Open the course</a></p>',
 'Course repository conversion failed\n\nThe conversion of the content folder for {{course_name}} into the repository {{repo_name}} did not complete.\n\nReason: {{error_message}}\n\nYou can retry from the course page: {{course_url}}',
 'submitter', 'Corporate.Learning.NoReply@gov.bc.ca');

-- Course repo scaffolding (async create-repo-with-starter-template job) — notify the requestor.
INSERT OR IGNORE INTO email_templates (slug, event_trigger, name, description, subject, body_html, body_text, recipient_type, from_email) VALUES
('course-repo-scaffolded', 'course.repo.scaffolded', 'Course Repo Scaffold — Complete',
 'Notifies the person who requested a new course repository that it was created and seeded with a starter template.',
 'Your course repository “{{repo_name}}” is ready',
 '<h2>Your course repository is ready</h2><p>A new GitHub repository for <strong>{{course_name}}</strong> has been created and seeded with the starter template for its course model.</p><p><strong>Repository:</strong> <a href="{{repo_url}}">{{repo_url}}</a></p><p>The course is now linked to it — add content and publish it as a course site from the course page.</p><p><a href="{{course_url}}">Open the course</a></p>',
 'Your course repository is ready\n\nA new GitHub repository for {{course_name}} has been created and seeded with the starter template for its course model.\n\nRepository: {{repo_url}}\n\nThe course is now linked to it — add content and publish it from the course page.\n\nOpen the course: {{course_url}}',
 'submitter', 'Corporate.Learning.NoReply@gov.bc.ca'),

('course-repo-scaffold-failed', 'course.repo.scaffold_failed', 'Course Repo Scaffold — Failed',
 'Notifies the person who requested a new course repository that creation did not complete.',
 'Course repository creation failed: {{repo_name}}',
 '<h2>Course repository creation failed</h2><p>Creating the repository <code>{{repo_name}}</code> for <strong>{{course_name}}</strong> did not complete.</p><p><strong>Reason:</strong> {{error_message}}</p><p>You can retry from the course page.</p><p><a href="{{course_url}}">Open the course</a></p>',
 'Course repository creation failed\n\nCreating the repository {{repo_name}} for {{course_name}} did not complete.\n\nReason: {{error_message}}\n\nYou can retry from the course page: {{course_url}}',
 'submitter', 'Corporate.Learning.NoReply@gov.bc.ca'),

('documentation-page-updated', 'documentation.page_updated', 'Documentation Page Updated — Owner Notification',
 'Notifies the owner of a documentation page when someone else edits it in the hub.',
 'Documentation updated: {{page_title}}',
 '<h2>A page you own was updated</h2><p><strong>{{editor_name}}</strong> updated the documentation page you own, <strong>{{page_title}}</strong> (<code>{{page_path}}</code>), on {{updated_at}}.</p><p><a href="{{view_url}}">View the page</a> to review the change.</p>',
 'A page you own was updated\n\n{{editor_name}} updated the documentation page you own, {{page_title}} ({{page_path}}), on {{updated_at}}.\n\nView the page: {{view_url}}',
 'dynamic', 'Corporate.Learning.NoReply@gov.bc.ca'),

-- ELM course sync alert
('course-sync-duplicate-detected', 'course.sync.duplicate_detected', 'ELM Course Sync — Duplicate Detected',
 'Alerts superusers when the ELM course sync finds a feed course that matches an existing LSApp course by name but not by Item Code, so no duplicate is created.',
 'ELM Course Sync — {{count}} potential duplicate(s) detected',
 '<h2>ELM Course Sync — Potential Duplicates</h2><p>{{count}} course(s) in the ELM feed matched an existing LSApp course by name but not by Item Code, so they were <strong>not</strong> created as duplicates.</p>{{collision_table}}<p><strong>To resolve:</strong> confirm each pair is the same course, then paste the ELM Item Code into the matching LSApp course. The next sync will update it in place.</p><p>Sync completed: {{sync_time}}</p>',
 'ELM Course Sync — Potential Duplicates\n\n{{count}} course(s) in the ELM feed matched an existing LSApp course by name but not by Item Code, so they were NOT created as duplicates.\n\n{{collision_list}}\nTo resolve: paste the ELM Item Code into the matching LSApp course; the next sync will update it in place.\n\nSync completed: {{sync_time}}',
 'superusers', 'Corporate.Learning.NoReply@gov.bc.ca');

-- Class bulk date requests (class-bulk-insert.php): confirm to the requestor, plus a
-- dormant Learning Support Team notification the team can enable later by choosing a
-- function group and setting it Active on the email templates settings page.
INSERT OR IGNORE INTO email_templates
    (slug, event_trigger, name, description, subject, body_html, body_text, recipient_type, recipient_function_id, from_email, is_active) VALUES
('class-bulk-requested-confirmation', 'class.bulk_requested', 'Class Dates Requested — Requestor Confirmation',
 'Confirms to the requestor that their new class date request(s) were received and will be processed by the Learning Support Team.',
 'Class date request received: {{course_name}}',
 '<h2>Class date request received</h2><p>Hi {{requestor_name}},</p><p>Thank you — your request for <strong>{{request_count}} class date(s)</strong> for <strong>{{course_name}}</strong> has been received.</p>{{request_summary}}<p>The Learning Support Team (LST) will review and process your request. No further action is needed from you right now. You can view the course at any time:</p><p><a href="{{course_url}}">View the course</a></p><p>Submitted: {{submitted_at}}</p>',
 'Class date request received\n\nHi {{requestor_name}},\n\nThank you — your request for {{request_count}} class date(s) for "{{course_name}}" has been received.\n\n{{request_list}}\nThe Learning Support Team (LST) will review and process your request. No further action is needed from you right now.\n\nView the course: {{course_url}}\n\nSubmitted: {{submitted_at}}',
 'submitter', NULL, 'Corporate.Learning.NoReply@gov.bc.ca', 1),

('class-bulk-requested-lst', 'class.bulk_requested', 'Class Dates Requested — Learning Support Team',
 'Dormant notification to the Learning Support Team when class dates are requested. Inactive until a function group is selected and the template is set Active on the email templates settings page.',
 'New class date request: {{course_name}} ({{request_count}})',
 '<h2>New class date request</h2><p><strong>{{requestor_name}}</strong> has requested <strong>{{request_count}} class date(s)</strong> for <strong>{{course_name}}</strong>.</p>{{request_summary}}<p><a href="{{course_url}}">Open the course</a></p><p>Submitted: {{submitted_at}}</p>',
 'New class date request\n\n{{requestor_name}} has requested {{request_count}} class date(s) for "{{course_name}}".\n\n{{request_list}}\nOpen the course: {{course_url}}\n\nSubmitted: {{submitted_at}}',
 'function', NULL, 'Corporate.Learning.NoReply@gov.bc.ca', 0);

-- Content inventory scan changes (#282): summary notification for the File System
-- Audits function group. Seeded dormant with no function id (function rows are not
-- seeded here); tools/migrate_scan_change_log.php creates the function on live
-- databases, wires recipient_function_id, and activates the template.
INSERT OR IGNORE INTO email_templates
    (slug, event_trigger, name, description, subject, body_html, body_text, recipient_type, recipient_function_id, from_email, is_active) VALUES
('content-scan-changes', 'content.scan_changes', 'Content Scan — Filesystem Changes',
 'Summary of filesystem changes (added/updated/removed files) recorded by a completed content inventory scan. Sent to the File System Audits function group; dormant until a function group is wired and the template is set Active.',
 'Content inventory: {{total_count}} filesystem change(s) — {{source_label}}',
 '<h2>Filesystem changes detected</h2><p>The {{run_date}} content scan of <strong>{{source_label}}</strong> recorded <strong>{{added_count}} added</strong>, <strong>{{updated_count}} updated</strong>, and <strong>{{removed_count}} removed</strong> file(s).</p>{{top_folders_html}}<p><a href="{{report_url}}">View the full change report</a></p>',
 'Filesystem changes detected\n\nThe {{run_date}} content scan of {{source_label}} recorded {{added_count}} added, {{updated_count}} updated, and {{removed_count}} removed file(s).\n\n{{top_folders_text}}\nView the full change report: {{report_url}}',
 'function', NULL, 'Corporate.Learning.NoReply@gov.bc.ca', 0);

-- ELM course sync notifications (#317). Both seeded DORMANT (inactive, no
-- function group wired) — tools/migrate_elm_sync_provenance.php resolves the
-- function groups by name, wires recipient_function_id, and activates them.
-- The run summary is deliberately NOT digest-eligible: it is a heartbeat
-- whose absence signals the sync stopped running.
INSERT OR IGNORE INTO email_templates
    (slug, event_trigger, name, description, subject, body_html, body_text, recipient_type, recipient_function_id, from_email, is_active, allow_daily_digest) VALUES
('elm-sync-new-course', 'course.sync.new_course', 'ELM Course Sync — New Course Added',
 'Notifies the New Partner ELM Course Monitor function group whenever the ELM sync creates a brand-new catalog course (a partner submission arriving via the PSA Learning System feed) — new courses must never be silent additions.',
 'New ELM course in the catalog: {{course_name}} ({{item_code}})',
 '<h2>New course from the PSA Learning System feed</h2><p>The ELM course sync created a new course in the catalog:</p><p><strong>{{course_name}}</strong><br>Item Code: {{item_code}}<br>Partner: {{partner_name}}</p><p><a href="{{course_url}}">Open the course in LSApp</a></p><p>Sync run: {{sync_time}}</p>',
 'New course from the PSA Learning System feed\n\nCourse: {{course_name}}\nItem Code: {{item_code}}\nPartner: {{partner_name}}\n\nOpen the course: {{course_url}}\n\nSync run: {{sync_time}}',
 'function', NULL, 'Corporate.Learning.NoReply@gov.bc.ca', 0, 1),
('elm-enrolment-sync-heartbeat', 'enrolment.sync.run_completed', 'ELM Enrolment Sync — Run Summary (Heartbeat)',
 'Run summary sent to the Telemetry Monitoring function group on EVERY ELM enrolment sync run — its absence is the signal that the enrolment sync is not running. Includes the export file''s own timestamp: a stale export is a warning even when the sync runs.',
 'ELM enrolment sync ran {{run_date}}: {{classes_updated}} of {{classes_parsed}} classes updated',
 '<h2>ELM enrolment sync completed</h2><p>Run at <strong>{{sync_time}}</strong>.</p><ul><li><strong>{{classes_parsed}}</strong> class(es) in the ELM export</li><li><strong>{{classes_updated}}</strong> updated with new enrolment numbers</li><li>Export file dated <strong>{{export_modified_at}}</strong></li></ul><p><a href="{{history_url}}">View the enrolment sync tab</a></p>',
 'ELM enrolment sync completed\n\nRun at {{sync_time}}.\n\nClasses in export: {{classes_parsed}}\nClasses updated: {{classes_updated}}\nExport file dated: {{export_modified_at}}\n\nEnrolment sync tab: {{history_url}}',
 'function', NULL, 'Corporate.Learning.NoReply@gov.bc.ca', 0, 0),
('elm-sync-run-summary', 'course.sync.run_completed', 'ELM Course Sync — Run Summary (Heartbeat)',
 'Run summary sent to the Telemetry Monitoring function group on EVERY ELM course sync run — its absence is the signal that the sync is not running.',
 'ELM course sync ran {{run_date}}: {{new_count}} new / {{updated_count}} updated / {{swept_count}} swept',
 '<h2>ELM course sync completed</h2><p>Run at <strong>{{sync_time}}</strong> — {{feed_count}} course(s) in the feed.</p><ul><li><strong>{{new_count}}</strong> new</li><li><strong>{{updated_count}}</strong> updated</li><li><strong>{{unchanged_count}}</strong> unchanged</li><li><strong>{{swept_count}}</strong> removed/persisted from the hub</li></ul><p><a href="{{history_url}}">View sync history</a></p>',
 'ELM course sync completed\n\nRun at {{sync_time}} — {{feed_count}} course(s) in the feed.\n\nNew: {{new_count}}\nUpdated: {{updated_count}}\nUnchanged: {{unchanged_count}}\nRemoved/persisted: {{swept_count}}\n\nSync history: {{history_url}}',
 'function', NULL, 'Corporate.Learning.NoReply@gov.bc.ca', 0, 0);

-- Initial daily-digest allowlist: low-risk internal FYI templates only
UPDATE email_templates SET allow_daily_digest = 1 WHERE slug IN (
    'course-change-comment',
    'course-change-progress',
    'course-change-closed',
    'course-updated-team-notify',
    'course-requested-team-notify',
    'page-feedback-closed-submitter',
    'page-feedback-mention',
    'content-scan-changes',
    'documentation-page-updated'
);

-- =====================================================
-- AUDIT TRIGGERS
-- =====================================================
-- Automatic audit logging via database triggers. Every INSERT, UPDATE, and
-- DELETE on business tables writes to audit_log. Triggers call three custom
-- SQLite functions registered by the PHP application in db_connection.php:
--   audit_actor()  — authenticated user or 'cli'/'system'
--   audit_ip()     — client IP or 'cli'
--   audit_diff()   — computes field-level diff, returns NULL if no change
--
-- INSERT/DELETE store a full row snapshot in context_json.
-- UPDATE stores only changed fields in changes_json via audit_diff().
--
-- IMPORTANT: Triggers explicitly list columns in json_object() calls.
-- When adding, renaming, or removing columns from any audited table,
-- the corresponding triggers below MUST be updated to include the new
-- columns. Also update tests/setup.sql and create a migration script
-- to drop/recreate the triggers on existing databases.
--
-- PostgreSQL migration: replace with a single generic trigger function
-- using row_to_json(OLD/NEW) and current_setting() for actor/IP.

-- topics
CREATE TRIGGER audit_topics_ins AFTER INSERT ON topics BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('topics.inserted', 'topics', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'name', NEW.name, 'description', NEW.description, 'slug', NEW.slug, 'display_order', NEW.display_order));
END;
CREATE TRIGGER audit_topics_upd AFTER UPDATE ON topics BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('topics.updated', 'topics', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'name', OLD.name, 'description', OLD.description, 'slug', OLD.slug, 'display_order', OLD.display_order),
            json_object('id', NEW.id, 'name', NEW.name, 'description', NEW.description, 'slug', NEW.slug, 'display_order', NEW.display_order)));
END;
CREATE TRIGGER audit_topics_del AFTER DELETE ON topics BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('topics.deleted', 'topics', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'name', OLD.name));
END;

-- audiences
CREATE TRIGGER audit_audiences_ins AFTER INSERT ON audiences BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('audiences.inserted', 'audiences', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'name', NEW.name, 'description', NEW.description, 'slug', NEW.slug, 'display_order', NEW.display_order));
END;
CREATE TRIGGER audit_audiences_upd AFTER UPDATE ON audiences BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('audiences.updated', 'audiences', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'name', OLD.name, 'description', OLD.description, 'slug', OLD.slug, 'display_order', OLD.display_order),
            json_object('id', NEW.id, 'name', NEW.name, 'description', NEW.description, 'slug', NEW.slug, 'display_order', NEW.display_order)));
END;
CREATE TRIGGER audit_audiences_del AFTER DELETE ON audiences BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('audiences.deleted', 'audiences', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'name', OLD.name));
END;

-- delivery_methods
CREATE TRIGGER audit_delivery_methods_ins AFTER INSERT ON delivery_methods BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('delivery_methods.inserted', 'delivery_methods', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'name', NEW.name, 'description', NEW.description, 'slug', NEW.slug, 'display_order', NEW.display_order));
END;
CREATE TRIGGER audit_delivery_methods_upd AFTER UPDATE ON delivery_methods BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('delivery_methods.updated', 'delivery_methods', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'name', OLD.name, 'description', OLD.description, 'slug', OLD.slug, 'display_order', OLD.display_order),
            json_object('id', NEW.id, 'name', NEW.name, 'description', NEW.description, 'slug', NEW.slug, 'display_order', NEW.display_order)));
END;
CREATE TRIGGER audit_delivery_methods_del AFTER DELETE ON delivery_methods BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('delivery_methods.deleted', 'delivery_methods', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'name', OLD.name));
END;

-- completion_models
CREATE TRIGGER audit_completion_models_ins AFTER INSERT ON completion_models BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('completion_models.inserted', 'completion_models', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'slug', NEW.slug, 'name', NEW.name, 'description', NEW.description,
            'badge_class', NEW.badge_class, 'display_order', NEW.display_order, 'is_active', NEW.is_active,
            'is_public', NEW.is_public, 'enables_enrollment', NEW.enables_enrollment,
            'enables_completion_tracking', NEW.enables_completion_tracking, 'enables_cohorts', NEW.enables_cohorts,
            'default_completion_mode', NEW.default_completion_mode, 'default_publish_target', NEW.default_publish_target,
            'repo_template', NEW.repo_template));
END;
CREATE TRIGGER audit_completion_models_upd AFTER UPDATE ON completion_models BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('completion_models.updated', 'completion_models', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'slug', OLD.slug, 'name', OLD.name, 'description', OLD.description,
                'badge_class', OLD.badge_class, 'display_order', OLD.display_order, 'is_active', OLD.is_active,
                'is_public', OLD.is_public, 'enables_enrollment', OLD.enables_enrollment,
                'enables_completion_tracking', OLD.enables_completion_tracking, 'enables_cohorts', OLD.enables_cohorts,
                'default_completion_mode', OLD.default_completion_mode, 'default_publish_target', OLD.default_publish_target,
                'repo_template', OLD.repo_template),
            json_object('id', NEW.id, 'slug', NEW.slug, 'name', NEW.name, 'description', NEW.description,
                'badge_class', NEW.badge_class, 'display_order', NEW.display_order, 'is_active', NEW.is_active,
                'is_public', NEW.is_public, 'enables_enrollment', NEW.enables_enrollment,
                'enables_completion_tracking', NEW.enables_completion_tracking, 'enables_cohorts', NEW.enables_cohorts,
                'default_completion_mode', NEW.default_completion_mode, 'default_publish_target', NEW.default_publish_target,
                'repo_template', NEW.repo_template)));
END;
CREATE TRIGGER audit_completion_models_del AFTER DELETE ON completion_models BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('completion_models.deleted', 'completion_models', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'slug', OLD.slug, 'name', OLD.name));
END;

-- hosting_platforms
CREATE TRIGGER audit_hosting_platforms_ins AFTER INSERT ON hosting_platforms BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('hosting_platforms.inserted', 'hosting_platforms', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'slug', NEW.slug, 'name', NEW.name, 'description', NEW.description,
            'badge_class', NEW.badge_class, 'display_order', NEW.display_order, 'is_active', NEW.is_active));
END;
CREATE TRIGGER audit_hosting_platforms_upd AFTER UPDATE ON hosting_platforms BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('hosting_platforms.updated', 'hosting_platforms', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'slug', OLD.slug, 'name', OLD.name, 'description', OLD.description,
                'badge_class', OLD.badge_class, 'display_order', OLD.display_order, 'is_active', OLD.is_active),
            json_object('id', NEW.id, 'slug', NEW.slug, 'name', NEW.name, 'description', NEW.description,
                'badge_class', NEW.badge_class, 'display_order', NEW.display_order, 'is_active', NEW.is_active)));
END;
CREATE TRIGGER audit_hosting_platforms_del AFTER DELETE ON hosting_platforms BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('hosting_platforms.deleted', 'hosting_platforms', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'slug', OLD.slug, 'name', OLD.name));
END;

-- course_technologies
CREATE TRIGGER audit_course_technologies_ins AFTER INSERT ON course_technologies BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('course_technologies.inserted', 'course_technologies', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'slug', NEW.slug, 'name', NEW.name, 'description', NEW.description,
            'badge_class', NEW.badge_class, 'display_order', NEW.display_order, 'is_active', NEW.is_active));
END;
CREATE TRIGGER audit_course_technologies_upd AFTER UPDATE ON course_technologies BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('course_technologies.updated', 'course_technologies', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'slug', OLD.slug, 'name', OLD.name, 'description', OLD.description,
                'badge_class', OLD.badge_class, 'display_order', OLD.display_order, 'is_active', OLD.is_active),
            json_object('id', NEW.id, 'slug', NEW.slug, 'name', NEW.name, 'description', NEW.description,
                'badge_class', NEW.badge_class, 'display_order', NEW.display_order, 'is_active', NEW.is_active)));
END;
CREATE TRIGGER audit_course_technologies_del AFTER DELETE ON course_technologies BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('course_technologies.deleted', 'course_technologies', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'slug', OLD.slug, 'name', OLD.name));
END;

-- courses_course_technologies (junction; insert/delete only)
CREATE TRIGGER audit_courses_course_technologies_ins AFTER INSERT ON courses_course_technologies BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses_course_technologies.inserted', 'courses', NEW.course_id, 'insert', audit_actor(), audit_ip(),
        json_object('course_id', NEW.course_id, 'course_technology_id', NEW.course_technology_id));
END;
CREATE TRIGGER audit_courses_course_technologies_del AFTER DELETE ON courses_course_technologies BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses_course_technologies.deleted', 'courses', OLD.course_id, 'delete', audit_actor(), audit_ip(),
        json_object('course_id', OLD.course_id, 'course_technology_id', OLD.course_technology_id));
END;

-- courses_related_courses (junction; insert/delete only — rows are immutable)
CREATE TRIGGER audit_courses_related_courses_ins AFTER INSERT ON courses_related_courses BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses_related_courses.inserted', 'courses', NEW.course_id, 'insert', audit_actor(), audit_ip(),
        json_object('course_id', NEW.course_id, 'related_course_id', NEW.related_course_id, 'relationship_type_id', NEW.relationship_type_id));
END;
CREATE TRIGGER audit_courses_related_courses_del AFTER DELETE ON courses_related_courses BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses_related_courses.deleted', 'courses', OLD.course_id, 'delete', audit_actor(), audit_ip(),
        json_object('course_id', OLD.course_id, 'related_course_id', OLD.related_course_id, 'relationship_type_id', OLD.relationship_type_id));
END;

-- learning_outcomes
CREATE TRIGGER audit_learning_outcomes_ins AFTER INSERT ON learning_outcomes BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('learning_outcomes.inserted', 'learning_outcomes', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'name', NEW.name, 'description', NEW.description, 'slug', NEW.slug, 'display_order', NEW.display_order));
END;
CREATE TRIGGER audit_learning_outcomes_upd AFTER UPDATE ON learning_outcomes BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('learning_outcomes.updated', 'learning_outcomes', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'name', OLD.name, 'description', OLD.description, 'slug', OLD.slug, 'display_order', OLD.display_order),
            json_object('id', NEW.id, 'name', NEW.name, 'description', NEW.description, 'slug', NEW.slug, 'display_order', NEW.display_order)));
END;
CREATE TRIGGER audit_learning_outcomes_del AFTER DELETE ON learning_outcomes BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('learning_outcomes.deleted', 'learning_outcomes', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'name', OLD.name));
END;

-- courses_learning_outcomes (junction; insert/delete only — reorders rewrite rows)
CREATE TRIGGER audit_courses_learning_outcomes_ins AFTER INSERT ON courses_learning_outcomes BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses_learning_outcomes.inserted', 'courses', NEW.course_id, 'insert', audit_actor(), audit_ip(),
        json_object('course_id', NEW.course_id, 'learning_outcome_id', NEW.learning_outcome_id, 'display_order', NEW.display_order));
END;
CREATE TRIGGER audit_courses_learning_outcomes_del AFTER DELETE ON courses_learning_outcomes BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses_learning_outcomes.deleted', 'courses', OLD.course_id, 'delete', audit_actor(), audit_ip(),
        json_object('course_id', OLD.course_id, 'learning_outcome_id', OLD.learning_outcome_id, 'display_order', OLD.display_order));
END;

-- courses_hosting_platforms (junction; insert/delete only)
CREATE TRIGGER audit_courses_hosting_platforms_ins AFTER INSERT ON courses_hosting_platforms BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses_hosting_platforms.inserted', 'courses', NEW.course_id, 'insert', audit_actor(), audit_ip(),
        json_object('course_id', NEW.course_id, 'hosting_platform_id', NEW.hosting_platform_id));
END;
CREATE TRIGGER audit_courses_hosting_platforms_del AFTER DELETE ON courses_hosting_platforms BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses_hosting_platforms.deleted', 'courses', OLD.course_id, 'delete', audit_actor(), audit_ip(),
        json_object('course_id', OLD.course_id, 'hosting_platform_id', OLD.hosting_platform_id));
END;

-- link_types
CREATE TRIGGER audit_link_types_ins AFTER INSERT ON link_types BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('link_types.inserted', 'link_types', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'name', NEW.name, 'description', NEW.description, 'slug', NEW.slug, 'url_type', NEW.url_type, 'display_order', NEW.display_order));
END;
CREATE TRIGGER audit_link_types_upd AFTER UPDATE ON link_types BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('link_types.updated', 'link_types', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'name', OLD.name, 'description', OLD.description, 'slug', OLD.slug, 'url_type', OLD.url_type, 'display_order', OLD.display_order),
            json_object('id', NEW.id, 'name', NEW.name, 'description', NEW.description, 'slug', NEW.slug, 'url_type', NEW.url_type, 'display_order', NEW.display_order)));
END;
CREATE TRIGGER audit_link_types_del AFTER DELETE ON link_types BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('link_types.deleted', 'link_types', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'name', OLD.name));
END;

-- relationship_types
CREATE TRIGGER audit_relationship_types_ins AFTER INSERT ON relationship_types BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('relationship_types.inserted', 'relationship_types', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'name', NEW.name, 'inverse_name', NEW.inverse_name, 'description', NEW.description, 'slug', NEW.slug, 'directionality', NEW.directionality, 'display_order', NEW.display_order));
END;
CREATE TRIGGER audit_relationship_types_upd AFTER UPDATE ON relationship_types BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('relationship_types.updated', 'relationship_types', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'name', OLD.name, 'inverse_name', OLD.inverse_name, 'description', OLD.description, 'slug', OLD.slug, 'directionality', OLD.directionality, 'display_order', OLD.display_order),
            json_object('id', NEW.id, 'name', NEW.name, 'inverse_name', NEW.inverse_name, 'description', NEW.description, 'slug', NEW.slug, 'directionality', NEW.directionality, 'display_order', NEW.display_order)));
END;
CREATE TRIGGER audit_relationship_types_del AFTER DELETE ON relationship_types BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('relationship_types.deleted', 'relationship_types', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'name', OLD.name));
END;

-- people (snake_case JSON payload)
CREATE TRIGGER audit_people_ins AFTER INSERT ON people BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('people.inserted', 'people', NEW.idir, 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'idir', NEW.idir, 'role', NEW.role, 'name', NEW.name, 'preferred_name', NEW.preferred_name, 'email', NEW.email,
            'status', NEW.status, 'phone', NEW.phone, 'title', NEW.title, 'super', NEW.super,
            'director', NEW.director, 'pronouns', NEW.pronouns, 'colors', NEW.colors,
            'istore', NEW.istore, 'kepler', NEW.kepler,
            'level1_program', NEW.level1_program, 'level2_division', NEW.level2_division,
            'level3_branch', NEW.level3_branch, 'jobcode_desc', NEW.jobcode_desc,
            'guid', NEW.guid, 'audit_flag', NEW.audit_flag, 'profile_image', NEW.profile_image,
            'github_handle', NEW.github_handle, 'contractor_org', NEW.contractor_org, 'role_level', NEW.role_level,
            'flex_schedule', NEW.flex_schedule, 'email_notification_mode', NEW.email_notification_mode,
            'annual_vacation_days', NEW.annual_vacation_days, 'is_external', NEW.is_external,
            'account_type', NEW.account_type,
            'dashboard_widgets', NEW.dashboard_widgets));
END;
CREATE TRIGGER audit_people_upd AFTER UPDATE ON people BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('people.updated', 'people', NEW.idir, 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'idir', OLD.idir, 'role', OLD.role, 'name', OLD.name, 'preferred_name', OLD.preferred_name, 'email', OLD.email,
                'status', OLD.status, 'phone', OLD.phone, 'title', OLD.title, 'super', OLD.super,
                'director', OLD.director, 'pronouns', OLD.pronouns, 'colors', OLD.colors,
                'istore', OLD.istore, 'kepler', OLD.kepler,
                'level1_program', OLD.level1_program, 'level2_division', OLD.level2_division,
                'level3_branch', OLD.level3_branch, 'jobcode_desc', OLD.jobcode_desc,
                'guid', OLD.guid, 'audit_flag', OLD.audit_flag, 'profile_image', OLD.profile_image,
                'github_handle', OLD.github_handle, 'contractor_org', OLD.contractor_org, 'role_level', OLD.role_level,
                'flex_schedule', OLD.flex_schedule, 'email_notification_mode', OLD.email_notification_mode,
                'annual_vacation_days', OLD.annual_vacation_days, 'is_external', OLD.is_external,
                'account_type', OLD.account_type,
                'dashboard_widgets', OLD.dashboard_widgets),
            json_object('id', NEW.id, 'idir', NEW.idir, 'role', NEW.role, 'name', NEW.name, 'preferred_name', NEW.preferred_name, 'email', NEW.email,
                'status', NEW.status, 'phone', NEW.phone, 'title', NEW.title, 'super', NEW.super,
                'director', NEW.director, 'pronouns', NEW.pronouns, 'colors', NEW.colors,
                'istore', NEW.istore, 'kepler', NEW.kepler,
                'level1_program', NEW.level1_program, 'level2_division', NEW.level2_division,
                'level3_branch', NEW.level3_branch, 'jobcode_desc', NEW.jobcode_desc,
                'guid', NEW.guid, 'audit_flag', NEW.audit_flag, 'profile_image', NEW.profile_image,
                'github_handle', NEW.github_handle, 'contractor_org', NEW.contractor_org, 'role_level', NEW.role_level,
                'flex_schedule', NEW.flex_schedule, 'email_notification_mode', NEW.email_notification_mode,
                'annual_vacation_days', NEW.annual_vacation_days, 'is_external', NEW.is_external,
                'account_type', NEW.account_type,
                'dashboard_widgets', NEW.dashboard_widgets)));
END;
CREATE TRIGGER audit_people_del AFTER DELETE ON people BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('people.deleted', 'people', OLD.idir, 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'idir', OLD.idir, 'role', OLD.role, 'name', OLD.name, 'preferred_name', OLD.preferred_name, 'email', OLD.email,
            'status', OLD.status, 'phone', OLD.phone, 'title', OLD.title, 'super', OLD.super,
            'director', OLD.director, 'pronouns', OLD.pronouns, 'colors', OLD.colors,
            'istore', OLD.istore, 'kepler', OLD.kepler,
            'level1_program', OLD.level1_program, 'level2_division', OLD.level2_division,
            'level3_branch', OLD.level3_branch, 'jobcode_desc', OLD.jobcode_desc,
            'guid', OLD.guid, 'audit_flag', OLD.audit_flag, 'profile_image', OLD.profile_image,
            'github_handle', OLD.github_handle, 'contractor_org', OLD.contractor_org, 'role_level', OLD.role_level,
            'flex_schedule', OLD.flex_schedule, 'email_notification_mode', OLD.email_notification_mode,
            'annual_vacation_days', OLD.annual_vacation_days, 'is_external', OLD.is_external,
            'account_type', OLD.account_type,
            'dashboard_widgets', OLD.dashboard_widgets));
END;

-- venues
CREATE TRIGGER audit_venues_ins AFTER INSERT ON venues BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('venues.inserted', 'venues', CAST(NEW.venue_id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('venue_id', NEW.venue_id, 'venue_name', NEW.venue_name, 'contact_name', NEW.contact_name,
            'business_phone', NEW.business_phone, 'address', NEW.address, 'city', NEW.city,
            'state_province', NEW.state_province, 'zip_postal', NEW.zip_postal, 'email', NEW.email,
            'cancellation_policy', NEW.cancellation_policy, 'active', NEW.active,
            'union_status', NEW.union_status, 'region', NEW.region, 'votes', NEW.votes));
END;
CREATE TRIGGER audit_venues_upd AFTER UPDATE ON venues BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('venues.updated', 'venues', CAST(NEW.venue_id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('venue_id', OLD.venue_id, 'venue_name', OLD.venue_name, 'contact_name', OLD.contact_name,
                'business_phone', OLD.business_phone, 'address', OLD.address, 'city', OLD.city,
                'state_province', OLD.state_province, 'zip_postal', OLD.zip_postal, 'email', OLD.email,
                'cancellation_policy', OLD.cancellation_policy, 'active', OLD.active,
                'union_status', OLD.union_status, 'region', OLD.region, 'votes', OLD.votes),
            json_object('venue_id', NEW.venue_id, 'venue_name', NEW.venue_name, 'contact_name', NEW.contact_name,
                'business_phone', NEW.business_phone, 'address', NEW.address, 'city', NEW.city,
                'state_province', NEW.state_province, 'zip_postal', NEW.zip_postal, 'email', NEW.email,
                'cancellation_policy', NEW.cancellation_policy, 'active', NEW.active,
                'union_status', NEW.union_status, 'region', NEW.region, 'votes', NEW.votes)));
END;
CREATE TRIGGER audit_venues_del AFTER DELETE ON venues BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('venues.deleted', 'venues', CAST(OLD.venue_id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('venue_id', OLD.venue_id, 'venue_name', OLD.venue_name, 'contact_name', OLD.contact_name,
            'business_phone', OLD.business_phone, 'address', OLD.address, 'city', OLD.city,
            'state_province', OLD.state_province, 'zip_postal', OLD.zip_postal, 'email', OLD.email,
            'cancellation_policy', OLD.cancellation_policy, 'active', OLD.active,
            'union_status', OLD.union_status, 'region', OLD.region, 'votes', OLD.votes));
END;

-- courses audit triggers fire on courses (the storage table) with snake_case
-- column refs and snake_case JSON keys. Historical audit_log rows written
-- before the Phase E.1 rename retain their PascalCase keys.
-- (json_object args are split into batches of <=25 cols via json_patch to
-- stay under SQLite's 127-arg limit.)
CREATE TRIGGER audit_courses_ins AFTER INSERT ON courses BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses.inserted', 'courses', NEW.course_id, 'insert', audit_actor(), audit_ip(),
        json_patch(json_patch(
            json_object('course_id', NEW.course_id, 'status', NEW.status, 'course_name', NEW.course_name,
                'course_short', NEW.course_short, 'item_code', NEW.item_code,
                'class_days', NEW.class_days, 'elm', NEW.elm, 'pre_work', NEW.pre_work, 'post_work', NEW.post_work,
                'course_notes', NEW.course_notes,
                'requested', NEW.requested, 'requested_by_person_id', NEW.requested_by_person_id, 'effective_date', NEW.effective_date,
                'course_description', NEW.course_description, 'course_abstract', NEW.course_abstract,
                'prerequisites', NEW.prerequisites, 'keywords', NEW.keywords),
            json_object('project_number', NEW.project_number, 'responsibility', NEW.responsibility,
                'service_line', NEW.service_line, 'stob', NEW.stob, 'min_enroll', NEW.min_enroll,
                'max_enroll', NEW.max_enroll, 'start_time', NEW.start_time, 'end_time', NEW.end_time,
                'color', NEW.color, 'featured', NEW.featured,
                'evaluations_link', NEW.evaluations_link, 'learninghub_partner_id', NEW.learninghub_partner_id,
                'alchemer', NEW.alchemer,
                'topic_id', NEW.topic_id, 'audience_id', NEW.audience_id,
                'delivery_method_id', NEW.delivery_method_id, 'levels', NEW.levels)),
            json_object('reporting', NEW.reporting,
                'path_live', NEW.path_live,
                'elm_course_id', NEW.elm_course_id,
                'modified_at', NEW.modified_at, 'modified_by_person_id', NEW.modified_by_person_id,
                'platform', NEW.platform, 'hub_published', NEW.hub_published,
                'registration_link', NEW.registration_link, 'course_name_slug', NEW.course_name_slug,
                'hub_expires_at', NEW.hub_expires_at, 'open_access_optin', NEW.open_access_optin,
                'hub_include_sync', NEW.hub_include_sync, 'hub_persistent', NEW.hub_persistent,
                'hub_persist_message', NEW.hub_persist_message,
                'hub_persist_state', NEW.hub_persist_state,
                'repository_url', NEW.repository_url, 'legacy_content_folder', NEW.legacy_content_folder, 'legacy_content_source', NEW.legacy_content_source,
                'chefs_form_id', NEW.chefs_form_id,
                'completion_model', NEW.completion_model, 'revoke_access_on_completion', NEW.revoke_access_on_completion,
                'repo_publish_target', NEW.repo_publish_target, 'repo_published_at', NEW.repo_published_at, 'repo_published_ref', NEW.repo_published_ref)));
END;
CREATE TRIGGER audit_courses_upd AFTER UPDATE ON courses BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('courses.updated', 'courses', NEW.course_id, 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_patch(json_patch(
                json_object('course_id', OLD.course_id, 'status', OLD.status, 'course_name', OLD.course_name,
                    'course_short', OLD.course_short, 'item_code', OLD.item_code,
                    'class_days', OLD.class_days, 'elm', OLD.elm, 'pre_work', OLD.pre_work, 'post_work', OLD.post_work,
                    'course_notes', OLD.course_notes,
                    'requested', OLD.requested, 'requested_by_person_id', OLD.requested_by_person_id, 'effective_date', OLD.effective_date,
                    'course_description', OLD.course_description, 'course_abstract', OLD.course_abstract,
                    'prerequisites', OLD.prerequisites, 'keywords', OLD.keywords),
                json_object('project_number', OLD.project_number, 'responsibility', OLD.responsibility,
                    'service_line', OLD.service_line, 'stob', OLD.stob, 'min_enroll', OLD.min_enroll,
                    'max_enroll', OLD.max_enroll, 'start_time', OLD.start_time, 'end_time', OLD.end_time,
                    'color', OLD.color, 'featured', OLD.featured,
                    'evaluations_link', OLD.evaluations_link, 'learninghub_partner_id', OLD.learninghub_partner_id,
                    'alchemer', OLD.alchemer,
                    'topic_id', OLD.topic_id, 'audience_id', OLD.audience_id,
                    'delivery_method_id', OLD.delivery_method_id, 'levels', OLD.levels)),
                json_object('reporting', OLD.reporting,
                    'path_live', OLD.path_live,
                    'elm_course_id', OLD.elm_course_id,
                    'modified_at', OLD.modified_at, 'modified_by_person_id', OLD.modified_by_person_id,
                    'platform', OLD.platform, 'hub_published', OLD.hub_published,
                    'registration_link', OLD.registration_link, 'course_name_slug', OLD.course_name_slug,
                    'hub_expires_at', OLD.hub_expires_at, 'open_access_optin', OLD.open_access_optin,
                    'hub_include_sync', OLD.hub_include_sync, 'hub_persistent', OLD.hub_persistent,
                    'hub_persist_message', OLD.hub_persist_message,
                    'hub_persist_state', OLD.hub_persist_state,
                    'repository_url', OLD.repository_url, 'legacy_content_folder', OLD.legacy_content_folder, 'legacy_content_source', OLD.legacy_content_source,
                    'chefs_form_id', OLD.chefs_form_id,
                    'completion_model', OLD.completion_model, 'revoke_access_on_completion', OLD.revoke_access_on_completion,
                    'repo_publish_target', OLD.repo_publish_target, 'repo_published_at', OLD.repo_published_at, 'repo_published_ref', OLD.repo_published_ref)),
            json_patch(json_patch(
                json_object('course_id', NEW.course_id, 'status', NEW.status, 'course_name', NEW.course_name,
                    'course_short', NEW.course_short, 'item_code', NEW.item_code,
                    'class_days', NEW.class_days, 'elm', NEW.elm, 'pre_work', NEW.pre_work, 'post_work', NEW.post_work,
                    'course_notes', NEW.course_notes,
                    'requested', NEW.requested, 'requested_by_person_id', NEW.requested_by_person_id, 'effective_date', NEW.effective_date,
                    'course_description', NEW.course_description, 'course_abstract', NEW.course_abstract,
                    'prerequisites', NEW.prerequisites, 'keywords', NEW.keywords),
                json_object('project_number', NEW.project_number, 'responsibility', NEW.responsibility,
                    'service_line', NEW.service_line, 'stob', NEW.stob, 'min_enroll', NEW.min_enroll,
                    'max_enroll', NEW.max_enroll, 'start_time', NEW.start_time, 'end_time', NEW.end_time,
                    'color', NEW.color, 'featured', NEW.featured,
                    'evaluations_link', NEW.evaluations_link, 'learninghub_partner_id', NEW.learninghub_partner_id,
                    'alchemer', NEW.alchemer,
                    'topic_id', NEW.topic_id, 'audience_id', NEW.audience_id,
                    'delivery_method_id', NEW.delivery_method_id, 'levels', NEW.levels)),
                json_object('reporting', NEW.reporting,
                    'path_live', NEW.path_live,
                    'elm_course_id', NEW.elm_course_id,
                    'modified_at', NEW.modified_at, 'modified_by_person_id', NEW.modified_by_person_id,
                    'platform', NEW.platform, 'hub_published', NEW.hub_published,
                    'registration_link', NEW.registration_link, 'course_name_slug', NEW.course_name_slug,
                    'hub_expires_at', NEW.hub_expires_at, 'open_access_optin', NEW.open_access_optin,
                    'hub_include_sync', NEW.hub_include_sync, 'hub_persistent', NEW.hub_persistent,
                    'hub_persist_message', NEW.hub_persist_message,
                    'hub_persist_state', NEW.hub_persist_state,
                    'repository_url', NEW.repository_url, 'legacy_content_folder', NEW.legacy_content_folder, 'legacy_content_source', NEW.legacy_content_source,
                    'chefs_form_id', NEW.chefs_form_id,
                    'completion_model', NEW.completion_model, 'revoke_access_on_completion', NEW.revoke_access_on_completion,
                    'repo_publish_target', NEW.repo_publish_target, 'repo_published_at', NEW.repo_published_at, 'repo_published_ref', NEW.repo_published_ref))));
END;
CREATE TRIGGER audit_courses_del AFTER DELETE ON courses BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses.deleted', 'courses', OLD.course_id, 'delete', audit_actor(), audit_ip(),
        json_patch(json_patch(
            json_object('course_id', OLD.course_id, 'status', OLD.status, 'course_name', OLD.course_name,
                'course_short', OLD.course_short, 'item_code', OLD.item_code,
                'class_days', OLD.class_days, 'elm', OLD.elm, 'pre_work', OLD.pre_work, 'post_work', OLD.post_work,
                'course_notes', OLD.course_notes,
                'requested', OLD.requested, 'requested_by_person_id', OLD.requested_by_person_id, 'effective_date', OLD.effective_date,
                'course_description', OLD.course_description, 'course_abstract', OLD.course_abstract,
                'prerequisites', OLD.prerequisites, 'keywords', OLD.keywords),
            json_object('project_number', OLD.project_number, 'responsibility', OLD.responsibility,
                'service_line', OLD.service_line, 'stob', OLD.stob, 'min_enroll', OLD.min_enroll,
                'max_enroll', OLD.max_enroll, 'start_time', OLD.start_time, 'end_time', OLD.end_time,
                'color', OLD.color, 'featured', OLD.featured,
                'evaluations_link', OLD.evaluations_link, 'learninghub_partner_id', OLD.learninghub_partner_id,
                'alchemer', OLD.alchemer,
                'topic_id', OLD.topic_id, 'audience_id', OLD.audience_id,
                'delivery_method_id', OLD.delivery_method_id, 'levels', OLD.levels)),
            json_object('reporting', OLD.reporting,
                'path_live', OLD.path_live,
                'elm_course_id', OLD.elm_course_id,
                'modified_at', OLD.modified_at, 'modified_by_person_id', OLD.modified_by_person_id,
                'platform', OLD.platform, 'hub_published', OLD.hub_published,
                'registration_link', OLD.registration_link, 'course_name_slug', OLD.course_name_slug,
                'hub_expires_at', OLD.hub_expires_at, 'open_access_optin', OLD.open_access_optin,
                'hub_include_sync', OLD.hub_include_sync, 'hub_persistent', OLD.hub_persistent,
                'hub_persist_message', OLD.hub_persist_message,
                'hub_persist_state', OLD.hub_persist_state,
                'repository_url', OLD.repository_url, 'legacy_content_folder', OLD.legacy_content_folder, 'legacy_content_source', OLD.legacy_content_source,
                'chefs_form_id', OLD.chefs_form_id,
                'completion_model', OLD.completion_model, 'revoke_access_on_completion', OLD.revoke_access_on_completion,
                'repo_publish_target', OLD.repo_publish_target, 'repo_published_at', OLD.repo_published_at, 'repo_published_ref', OLD.repo_published_ref)));
END;

-- classes (JSON keys are snake_case; historical audit_log rows written before
-- the Phase E.2 rename retain PascalCase keys. Split json_object into batches
-- via json_patch to stay under SQLite's 100-arg limit.)
CREATE TRIGGER audit_classes_ins AFTER INSERT ON classes BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('classes.inserted', 'classes', NEW.class_id, 'insert', audit_actor(), audit_ip(),
        json_patch(json_patch(
            json_object('class_id', NEW.class_id, 'status', NEW.status, 'requested', NEW.requested,
                'requested_by_person_id', NEW.requested_by_person_id, 'dedicated', NEW.dedicated, 'course_id', NEW.course_id,
                'course_name', NEW.course_name, 'item_code', NEW.item_code, 'start_date', NEW.start_date,
                'end_date', NEW.end_date, 'times', NEW.times, 'min_enroll', NEW.min_enroll,
                'max_enroll', NEW.max_enroll, 'ship_date', NEW.ship_date,
                'webinar_link', NEW.webinar_link, 'webinar_date', NEW.webinar_date, 'course_days', NEW.course_days,
                'enrolled', NEW.enrolled),
            json_object('reserved_seats', NEW.reserved_seats,
                'pending_approval', NEW.pending_approval, 'waitlisted', NEW.waitlisted,
                'dropped', NEW.dropped, 'venue_id', NEW.venue_id, 'venue_name', NEW.venue_name,
                'venue_city', NEW.venue_city, 'venue_address', NEW.venue_address,
                'venue_postal_code', NEW.venue_postal_code, 'venue_contact_name', NEW.venue_contact_name,
                'venue_phone', NEW.venue_phone, 'venue_email', NEW.venue_email,
                'venue_attention', NEW.venue_attention, 'request_notes', NEW.request_notes,
                'boxes', NEW.boxes, 'weight', NEW.weight,
                'courier', NEW.courier, 'tracking_out', NEW.tracking_out)),
            json_object('tracking_in', NEW.tracking_in,
                'attendance_returned', NEW.attendance_returned, 'evaluations_returned', NEW.evaluations_returned,
                'venue_notified', NEW.venue_notified, 'modified', NEW.modified, 'modified_by_person_id', NEW.modified_by_person_id,
                'assigned_person_id', NEW.assigned_person_id, 'delivery_method', NEW.delivery_method,
                'region', NEW.region, 'shipping_status', NEW.shipping_status, 'pickup_in', NEW.pickup_in,
                'venue_cost', NEW.venue_cost, 'venue_beo', NEW.venue_beo,
                'start_time', NEW.start_time, 'end_time', NEW.end_time, 'course_color', NEW.course_color,
                'evaluations_sent', NEW.evaluations_sent, 'evaluations_link', NEW.evaluations_link)));
END;
CREATE TRIGGER audit_classes_upd AFTER UPDATE ON classes BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('classes.updated', 'classes', NEW.class_id, 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_patch(json_patch(
                json_object('class_id', OLD.class_id, 'status', OLD.status, 'requested', OLD.requested,
                    'requested_by_person_id', OLD.requested_by_person_id, 'dedicated', OLD.dedicated, 'course_id', OLD.course_id,
                    'course_name', OLD.course_name, 'item_code', OLD.item_code, 'start_date', OLD.start_date,
                    'end_date', OLD.end_date, 'times', OLD.times, 'min_enroll', OLD.min_enroll,
                    'max_enroll', OLD.max_enroll, 'ship_date', OLD.ship_date,
                    'webinar_link', OLD.webinar_link, 'webinar_date', OLD.webinar_date, 'course_days', OLD.course_days,
                    'enrolled', OLD.enrolled),
                json_object('reserved_seats', OLD.reserved_seats,
                    'pending_approval', OLD.pending_approval, 'waitlisted', OLD.waitlisted,
                    'dropped', OLD.dropped, 'venue_id', OLD.venue_id, 'venue_name', OLD.venue_name,
                    'venue_city', OLD.venue_city, 'venue_address', OLD.venue_address,
                    'venue_postal_code', OLD.venue_postal_code, 'venue_contact_name', OLD.venue_contact_name,
                    'venue_phone', OLD.venue_phone, 'venue_email', OLD.venue_email,
                    'venue_attention', OLD.venue_attention, 'request_notes', OLD.request_notes,
                    'boxes', OLD.boxes, 'weight', OLD.weight,
                    'courier', OLD.courier, 'tracking_out', OLD.tracking_out)),
                json_object('tracking_in', OLD.tracking_in,
                    'attendance_returned', OLD.attendance_returned, 'evaluations_returned', OLD.evaluations_returned,
                    'venue_notified', OLD.venue_notified, 'modified', OLD.modified, 'modified_by_person_id', OLD.modified_by_person_id,
                    'assigned_person_id', OLD.assigned_person_id, 'delivery_method', OLD.delivery_method,
                    'region', OLD.region, 'shipping_status', OLD.shipping_status, 'pickup_in', OLD.pickup_in,
                    'venue_cost', OLD.venue_cost, 'venue_beo', OLD.venue_beo,
                    'start_time', OLD.start_time, 'end_time', OLD.end_time, 'course_color', OLD.course_color,
                    'evaluations_sent', OLD.evaluations_sent, 'evaluations_link', OLD.evaluations_link)),
            json_patch(json_patch(
                json_object('class_id', NEW.class_id, 'status', NEW.status, 'requested', NEW.requested,
                    'requested_by_person_id', NEW.requested_by_person_id, 'dedicated', NEW.dedicated, 'course_id', NEW.course_id,
                    'course_name', NEW.course_name, 'item_code', NEW.item_code, 'start_date', NEW.start_date,
                    'end_date', NEW.end_date, 'times', NEW.times, 'min_enroll', NEW.min_enroll,
                    'max_enroll', NEW.max_enroll, 'ship_date', NEW.ship_date,
                    'webinar_link', NEW.webinar_link, 'webinar_date', NEW.webinar_date, 'course_days', NEW.course_days,
                    'enrolled', NEW.enrolled),
                json_object('reserved_seats', NEW.reserved_seats,
                    'pending_approval', NEW.pending_approval, 'waitlisted', NEW.waitlisted,
                    'dropped', NEW.dropped, 'venue_id', NEW.venue_id, 'venue_name', NEW.venue_name,
                    'venue_city', NEW.venue_city, 'venue_address', NEW.venue_address,
                    'venue_postal_code', NEW.venue_postal_code, 'venue_contact_name', NEW.venue_contact_name,
                    'venue_phone', NEW.venue_phone, 'venue_email', NEW.venue_email,
                    'venue_attention', NEW.venue_attention, 'request_notes', NEW.request_notes,
                    'boxes', NEW.boxes, 'weight', NEW.weight,
                    'courier', NEW.courier, 'tracking_out', NEW.tracking_out)),
                json_object('tracking_in', NEW.tracking_in,
                    'attendance_returned', NEW.attendance_returned, 'evaluations_returned', NEW.evaluations_returned,
                    'venue_notified', NEW.venue_notified, 'modified', NEW.modified, 'modified_by_person_id', NEW.modified_by_person_id,
                    'assigned_person_id', NEW.assigned_person_id, 'delivery_method', NEW.delivery_method,
                    'region', NEW.region, 'shipping_status', NEW.shipping_status, 'pickup_in', NEW.pickup_in,
                    'venue_cost', NEW.venue_cost, 'venue_beo', NEW.venue_beo,
                    'start_time', NEW.start_time, 'end_time', NEW.end_time, 'course_color', NEW.course_color,
                    'evaluations_sent', NEW.evaluations_sent, 'evaluations_link', NEW.evaluations_link))));
END;
CREATE TRIGGER audit_classes_del AFTER DELETE ON classes BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('classes.deleted', 'classes', OLD.class_id, 'delete', audit_actor(), audit_ip(),
        json_patch(json_patch(
            json_object('class_id', OLD.class_id, 'status', OLD.status, 'requested', OLD.requested,
                'requested_by_person_id', OLD.requested_by_person_id, 'dedicated', OLD.dedicated, 'course_id', OLD.course_id,
                'course_name', OLD.course_name, 'item_code', OLD.item_code, 'start_date', OLD.start_date,
                'end_date', OLD.end_date, 'times', OLD.times, 'min_enroll', OLD.min_enroll,
                'max_enroll', OLD.max_enroll, 'ship_date', OLD.ship_date,
                'webinar_link', OLD.webinar_link, 'webinar_date', OLD.webinar_date, 'course_days', OLD.course_days,
                'enrolled', OLD.enrolled),
            json_object('reserved_seats', OLD.reserved_seats,
                'pending_approval', OLD.pending_approval, 'waitlisted', OLD.waitlisted,
                'dropped', OLD.dropped, 'venue_id', OLD.venue_id, 'venue_name', OLD.venue_name,
                'venue_city', OLD.venue_city, 'venue_address', OLD.venue_address,
                'venue_postal_code', OLD.venue_postal_code, 'venue_contact_name', OLD.venue_contact_name,
                'venue_phone', OLD.venue_phone, 'venue_email', OLD.venue_email,
                'venue_attention', OLD.venue_attention, 'request_notes', OLD.request_notes,
                'boxes', OLD.boxes, 'weight', OLD.weight,
                'courier', OLD.courier, 'tracking_out', OLD.tracking_out)),
            json_object('tracking_in', OLD.tracking_in,
                'attendance_returned', OLD.attendance_returned, 'evaluations_returned', OLD.evaluations_returned,
                'venue_notified', OLD.venue_notified, 'modified', OLD.modified, 'modified_by_person_id', OLD.modified_by_person_id,
                'assigned_person_id', OLD.assigned_person_id, 'delivery_method', OLD.delivery_method,
                'region', OLD.region, 'shipping_status', OLD.shipping_status, 'pickup_in', OLD.pickup_in,
                'venue_cost', OLD.venue_cost, 'venue_beo', OLD.venue_beo,
                'start_time', OLD.start_time, 'end_time', OLD.end_time, 'course_color', OLD.course_color,
                'evaluations_sent', OLD.evaluations_sent, 'evaluations_link', OLD.evaluations_link)));
END;

-- classes_changes
CREATE TRIGGER audit_classes_changes_ins AFTER INSERT ON classes_changes BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('classes_changes.inserted', 'classes_changes', NEW.id, 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'class_id', NEW.class_id, 'course_name', NEW.course_name,
            'start_date', NEW.start_date, 'city', NEW.city, 'date_requested', NEW.date_requested,
            'requested_by_person_id', NEW.requested_by_person_id, 'status', NEW.status,
            'completed_by_person_id', NEW.completed_by_person_id, 'completed_date', NEW.completed_date,
            'request', NEW.request, 'request_type', NEW.request_type, 'response', NEW.response,
            'scheduled', NEW.scheduled));
END;
CREATE TRIGGER audit_classes_changes_upd AFTER UPDATE ON classes_changes BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('classes_changes.updated', 'classes_changes', NEW.id, 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'class_id', OLD.class_id, 'course_name', OLD.course_name,
                'start_date', OLD.start_date, 'city', OLD.city, 'date_requested', OLD.date_requested,
                'requested_by_person_id', OLD.requested_by_person_id, 'status', OLD.status,
                'completed_by_person_id', OLD.completed_by_person_id, 'completed_date', OLD.completed_date,
                'request', OLD.request, 'request_type', OLD.request_type, 'response', OLD.response,
                'scheduled', OLD.scheduled),
            json_object('id', NEW.id, 'class_id', NEW.class_id, 'course_name', NEW.course_name,
                'start_date', NEW.start_date, 'city', NEW.city, 'date_requested', NEW.date_requested,
                'requested_by_person_id', NEW.requested_by_person_id, 'status', NEW.status,
                'completed_by_person_id', NEW.completed_by_person_id, 'completed_date', NEW.completed_date,
                'request', NEW.request, 'request_type', NEW.request_type, 'response', NEW.response,
                'scheduled', NEW.scheduled)));
END;
CREATE TRIGGER audit_classes_changes_del AFTER DELETE ON classes_changes BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('classes_changes.deleted', 'classes_changes', OLD.id, 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'class_id', OLD.class_id, 'course_name', OLD.course_name,
            'start_date', OLD.start_date, 'city', OLD.city, 'date_requested', OLD.date_requested,
            'requested_by_person_id', OLD.requested_by_person_id, 'status', OLD.status,
            'completed_by_person_id', OLD.completed_by_person_id, 'completed_date', OLD.completed_date,
            'request', OLD.request, 'request_type', OLD.request_type, 'response', OLD.response,
            'scheduled', OLD.scheduled));
END;

-- classes_notes
CREATE TRIGGER audit_classes_notes_ins AFTER INSERT ON classes_notes BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('classes_notes.inserted', 'classes_notes', NEW.id, 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'class_id', NEW.class_id, 'date', NEW.date,
            'noted_by_person_id', NEW.noted_by_person_id, 'note', NEW.note));
END;
CREATE TRIGGER audit_classes_notes_upd AFTER UPDATE ON classes_notes BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('classes_notes.updated', 'classes_notes', NEW.id, 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'class_id', OLD.class_id, 'date', OLD.date,
                'noted_by_person_id', OLD.noted_by_person_id, 'note', OLD.note),
            json_object('id', NEW.id, 'class_id', NEW.class_id, 'date', NEW.date,
                'noted_by_person_id', NEW.noted_by_person_id, 'note', NEW.note)));
END;
CREATE TRIGGER audit_classes_notes_del AFTER DELETE ON classes_notes BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('classes_notes.deleted', 'classes_notes', OLD.id, 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'class_id', OLD.class_id, 'date', OLD.date,
            'noted_by_person_id', OLD.noted_by_person_id, 'note', OLD.note));
END;

-- courses_links
CREATE TRIGGER audit_courses_links_ins AFTER INSERT ON courses_links BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses_links.inserted', 'courses_links', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'course_id', NEW.course_id, 'url', NEW.url, 'link_type_id', NEW.link_type_id,
            'description', NEW.description, 'created_by_id', NEW.created_by_id));
END;
CREATE TRIGGER audit_courses_links_upd AFTER UPDATE ON courses_links BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('courses_links.updated', 'courses_links', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'course_id', OLD.course_id, 'url', OLD.url, 'link_type_id', OLD.link_type_id,
                'description', OLD.description, 'sort_order', OLD.sort_order,
                'created_by_id', OLD.created_by_id),
            json_object('id', NEW.id, 'course_id', NEW.course_id, 'url', NEW.url, 'link_type_id', NEW.link_type_id,
                'description', NEW.description, 'sort_order', NEW.sort_order,
                'created_by_id', NEW.created_by_id)));
END;
CREATE TRIGGER audit_courses_links_del AFTER DELETE ON courses_links BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses_links.deleted', 'courses_links', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'course_id', OLD.course_id, 'url', OLD.url, 'link_type_id', OLD.link_type_id,
            'description', OLD.description, 'created_by_id', OLD.created_by_id));
END;

-- courses_notes
CREATE TRIGGER audit_courses_notes_ins AFTER INSERT ON courses_notes BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses_notes.inserted', 'courses_notes', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'course_id', NEW.course_id, 'note', NEW.note,
            'created_by_id', NEW.created_by_id, 'created_at', NEW.created_at));
END;
CREATE TRIGGER audit_courses_notes_upd AFTER UPDATE ON courses_notes BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('courses_notes.updated', 'courses_notes', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'course_id', OLD.course_id, 'note', OLD.note,
                'created_by_id', OLD.created_by_id, 'updated_at', OLD.updated_at),
            json_object('id', NEW.id, 'course_id', NEW.course_id, 'note', NEW.note,
                'created_by_id', NEW.created_by_id, 'updated_at', NEW.updated_at)));
END;
CREATE TRIGGER audit_courses_notes_del AFTER DELETE ON courses_notes BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses_notes.deleted', 'courses_notes', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'course_id', OLD.course_id, 'note', OLD.note,
            'created_by_id', OLD.created_by_id, 'created_at', OLD.created_at));
END;

-- courses_people (composite PK)
CREATE TRIGGER audit_courses_people_ins AFTER INSERT ON courses_people BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses_people.inserted', 'courses_people', NEW.course_id || ':' || CAST(NEW.person_id AS TEXT), 'insert',
        audit_actor(), audit_ip(),
        json_object('course_id', NEW.course_id, 'role', NEW.role, 'person_id', NEW.person_id,
            'date', NEW.date, 'ended_at', NEW.ended_at));
END;
CREATE TRIGGER audit_courses_people_upd AFTER UPDATE ON courses_people BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('courses_people.updated', 'courses_people', NEW.course_id || ':' || CAST(NEW.person_id AS TEXT), 'update',
        audit_actor(), audit_ip(),
        audit_diff(
            json_object('course_id', OLD.course_id, 'role', OLD.role, 'person_id', OLD.person_id,
                'date', OLD.date, 'ended_at', OLD.ended_at),
            json_object('course_id', NEW.course_id, 'role', NEW.role, 'person_id', NEW.person_id,
                'date', NEW.date, 'ended_at', NEW.ended_at)));
END;
CREATE TRIGGER audit_courses_people_del AFTER DELETE ON courses_people BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses_people.deleted', 'courses_people', OLD.course_id || ':' || CAST(OLD.person_id AS TEXT), 'delete',
        audit_actor(), audit_ip(),
        json_object('course_id', OLD.course_id, 'role', OLD.role, 'person_id', OLD.person_id,
            'date', OLD.date, 'ended_at', OLD.ended_at));
END;

-- classes_people (composite PK)
CREATE TRIGGER audit_classes_people_ins AFTER INSERT ON classes_people BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('classes_people.inserted', 'classes_people', NEW.class_id || ':' || CAST(NEW.person_id AS TEXT), 'insert',
        audit_actor(), audit_ip(),
        json_object('class_id', NEW.class_id, 'role', NEW.role, 'person_id', NEW.person_id,
            'date', NEW.date, 'ended_at', NEW.ended_at));
END;
CREATE TRIGGER audit_classes_people_upd AFTER UPDATE ON classes_people BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('classes_people.updated', 'classes_people', NEW.class_id || ':' || CAST(NEW.person_id AS TEXT), 'update',
        audit_actor(), audit_ip(),
        audit_diff(
            json_object('class_id', OLD.class_id, 'role', OLD.role, 'person_id', OLD.person_id,
                'date', OLD.date, 'ended_at', OLD.ended_at),
            json_object('class_id', NEW.class_id, 'role', NEW.role, 'person_id', NEW.person_id,
                'date', NEW.date, 'ended_at', NEW.ended_at)));
END;
CREATE TRIGGER audit_classes_people_del AFTER DELETE ON classes_people BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('classes_people.deleted', 'classes_people', OLD.class_id || ':' || CAST(OLD.person_id AS TEXT), 'delete',
        audit_actor(), audit_ip(),
        json_object('class_id', OLD.class_id, 'role', OLD.role, 'person_id', OLD.person_id,
            'date', OLD.date, 'ended_at', OLD.ended_at));
END;

-- partners
CREATE TRIGGER audit_partners_ins AFTER INSERT ON partners BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('partners.inserted', 'partners', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'name', NEW.name, 'slug', NEW.slug, 'description', NEW.description,
            'link', NEW.link, 'employee_facing_contact', NEW.employee_facing_contact,
            'status', NEW.status));
END;
CREATE TRIGGER audit_partners_upd AFTER UPDATE ON partners BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('partners.updated', 'partners', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'name', OLD.name, 'slug', OLD.slug, 'description', OLD.description,
                'link', OLD.link, 'employee_facing_contact', OLD.employee_facing_contact,
                'status', OLD.status),
            json_object('id', NEW.id, 'name', NEW.name, 'slug', NEW.slug, 'description', NEW.description,
                'link', NEW.link, 'employee_facing_contact', NEW.employee_facing_contact,
                'status', NEW.status)));
END;
CREATE TRIGGER audit_partners_del AFTER DELETE ON partners BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('partners.deleted', 'partners', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'name', OLD.name, 'slug', OLD.slug, 'description', OLD.description,
            'link', OLD.link, 'employee_facing_contact', OLD.employee_facing_contact,
            'status', OLD.status));
END;

-- partner_contacts
CREATE TRIGGER audit_partner_contacts_ins AFTER INSERT ON partner_contacts BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('partner_contacts.inserted', 'partner_contacts', CAST(NEW.id AS TEXT), 'insert',
        audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'partner_id', NEW.partner_id, 'person_id', NEW.person_id,
            'role', NEW.role, 'added_at', NEW.added_at, 'retired_at', NEW.retired_at));
END;
CREATE TRIGGER audit_partner_contacts_upd AFTER UPDATE ON partner_contacts BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('partner_contacts.updated', 'partner_contacts', CAST(NEW.id AS TEXT), 'update',
        audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'partner_id', OLD.partner_id, 'person_id', OLD.person_id,
                'role', OLD.role, 'added_at', OLD.added_at, 'retired_at', OLD.retired_at),
            json_object('id', NEW.id, 'partner_id', NEW.partner_id, 'person_id', NEW.person_id,
                'role', NEW.role, 'added_at', NEW.added_at, 'retired_at', NEW.retired_at)));
END;
CREATE TRIGGER audit_partner_contacts_del AFTER DELETE ON partner_contacts BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('partner_contacts.deleted', 'partner_contacts', CAST(OLD.id AS TEXT), 'delete',
        audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'partner_id', OLD.partner_id, 'person_id', OLD.person_id,
            'role', OLD.role, 'added_at', OLD.added_at, 'retired_at', OLD.retired_at));
END;

-- development_partners
CREATE TRIGGER audit_dev_partners_ins AFTER INSERT ON development_partners BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('development_partners.inserted', 'development_partners', CAST(NEW.id AS TEXT), 'insert',
        audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'status', NEW.status, 'type', NEW.type, 'name', NEW.name,
            'description', NEW.description, 'url', NEW.url,
            'contact_name', NEW.contact_name, 'contact_email', NEW.contact_email));
END;
CREATE TRIGGER audit_dev_partners_upd AFTER UPDATE ON development_partners BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('development_partners.updated', 'development_partners', CAST(NEW.id AS TEXT), 'update',
        audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'status', OLD.status, 'type', OLD.type, 'name', OLD.name,
                'description', OLD.description, 'url', OLD.url,
                'contact_name', OLD.contact_name, 'contact_email', OLD.contact_email),
            json_object('id', NEW.id, 'status', NEW.status, 'type', NEW.type, 'name', NEW.name,
                'description', NEW.description, 'url', NEW.url,
                'contact_name', NEW.contact_name, 'contact_email', NEW.contact_email)));
END;
CREATE TRIGGER audit_dev_partners_del AFTER DELETE ON development_partners BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('development_partners.deleted', 'development_partners', CAST(OLD.id AS TEXT), 'delete',
        audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'status', OLD.status, 'type', OLD.type, 'name', OLD.name,
            'description', OLD.description, 'url', OLD.url,
            'contact_name', OLD.contact_name, 'contact_email', OLD.contact_email));
END;

-- courses_development_partners (junction)
CREATE TRIGGER audit_courses_dev_partners_ins AFTER INSERT ON courses_development_partners BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses_development_partners.inserted', 'courses_development_partners',
        CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'course_id', NEW.course_id,
            'development_partner_id', NEW.development_partner_id));
END;
CREATE TRIGGER audit_courses_dev_partners_del AFTER DELETE ON courses_development_partners BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses_development_partners.deleted', 'courses_development_partners',
        CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'course_id', OLD.course_id,
            'development_partner_id', OLD.development_partner_id));
END;

-- functions
CREATE TRIGGER audit_functions_ins AFTER INSERT ON functions BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('functions.inserted', 'functions', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'category', NEW.category, 'name', NEW.name,
            'description', NEW.description));
END;
CREATE TRIGGER audit_functions_upd AFTER UPDATE ON functions BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('functions.updated', 'functions', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'category', OLD.category, 'name', OLD.name,
                'description', OLD.description),
            json_object('id', NEW.id, 'category', NEW.category, 'name', NEW.name,
                'description', NEW.description)));
END;
CREATE TRIGGER audit_functions_del AFTER DELETE ON functions BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('functions.deleted', 'functions', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'category', OLD.category, 'name', OLD.name,
            'description', OLD.description));
END;

-- functions_people (composite PK)
CREATE TRIGGER audit_functions_people_ins AFTER INSERT ON functions_people BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('functions_people.inserted', 'functions_people',
        CAST(NEW.function_id AS TEXT) || ':' || CAST(NEW.person_id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('function_id', NEW.function_id, 'person_id', NEW.person_id));
END;
CREATE TRIGGER audit_functions_people_del AFTER DELETE ON functions_people BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('functions_people.deleted', 'functions_people',
        CAST(OLD.function_id AS TEXT) || ':' || CAST(OLD.person_id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('function_id', OLD.function_id, 'person_id', OLD.person_id));
END;

-- functions_teams
CREATE TRIGGER audit_functions_teams_ins AFTER INSERT ON functions_teams BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('functions_teams.inserted', 'functions_teams', NEW.function_id || ':' || NEW.team_id, 'insert',
        audit_actor(), audit_ip(),
        json_object('function_id', NEW.function_id, 'team_id', NEW.team_id));
END;
CREATE TRIGGER audit_functions_teams_del AFTER DELETE ON functions_teams BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('functions_teams.deleted', 'functions_teams', OLD.function_id || ':' || OLD.team_id, 'delete',
        audit_actor(), audit_ip(),
        json_object('function_id', OLD.function_id, 'team_id', OLD.team_id));
END;

CREATE TRIGGER audit_functions_documentation_ins AFTER INSERT ON functions_documentation BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('functions_documentation.inserted', 'functions_documentation',
        CAST(NEW.function_id AS TEXT) || ':' || NEW.doc_path, 'insert', audit_actor(), audit_ip(),
        json_object('function_id', NEW.function_id, 'doc_path', NEW.doc_path));
END;

CREATE TRIGGER audit_functions_documentation_del AFTER DELETE ON functions_documentation BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('functions_documentation.deleted', 'functions_documentation',
        CAST(OLD.function_id AS TEXT) || ':' || OLD.doc_path, 'delete', audit_actor(), audit_ip(),
        json_object('function_id', OLD.function_id, 'doc_path', OLD.doc_path));
END;

-- teams
CREATE TRIGGER audit_teams_ins AFTER INSERT ON teams BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('teams.inserted', 'teams', NEW.id, 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'name', NEW.name, 'description', NEW.description,
            'is_branch', NEW.is_branch, 'sort_order', NEW.sort_order,
            'level3_branch', NEW.level3_branch, 'parent_team_id', NEW.parent_team_id));
END;
CREATE TRIGGER audit_teams_upd AFTER UPDATE ON teams BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('teams.updated', 'teams', NEW.id, 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'name', OLD.name, 'description', OLD.description,
                'is_branch', OLD.is_branch, 'sort_order', OLD.sort_order,
                'level3_branch', OLD.level3_branch, 'parent_team_id', OLD.parent_team_id),
            json_object('id', NEW.id, 'name', NEW.name, 'description', NEW.description,
                'is_branch', NEW.is_branch, 'sort_order', NEW.sort_order,
                'level3_branch', NEW.level3_branch, 'parent_team_id', NEW.parent_team_id)));
END;
CREATE TRIGGER audit_teams_del AFTER DELETE ON teams BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('teams.deleted', 'teams', OLD.id, 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'name', OLD.name, 'description', OLD.description,
            'is_branch', OLD.is_branch, 'sort_order', OLD.sort_order,
            'level3_branch', OLD.level3_branch, 'parent_team_id', OLD.parent_team_id));
END;

-- courses_changes (change request system)
CREATE TRIGGER audit_courses_changes_ins AFTER INSERT ON courses_changes BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses_changes.inserted', 'courses_changes', NEW.changeid, 'insert',
        audit_actor(), audit_ip(),
        json_object('changeid', NEW.changeid, 'courseid', NEW.courseid, 'category', NEW.category,
            'description', NEW.description, 'scope', NEW.scope, 'urgent', NEW.urgent,
            'progress', NEW.progress, 'approval_status', NEW.approval_status,
            'assign_to_id', NEW.assign_to_id, 'crm_ticket_reference', NEW.crm_ticket_reference,
            'date_created', NEW.date_created, 'date_modified', NEW.date_modified,
            'created_by_id', NEW.created_by_id, 'modified_by_id', NEW.modified_by_id,
            'github_issue_number', NEW.github_issue_number, 'github_issue_url', NEW.github_issue_url));
END;
CREATE TRIGGER audit_courses_changes_upd AFTER UPDATE ON courses_changes BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('courses_changes.updated', 'courses_changes', NEW.changeid, 'update',
        audit_actor(), audit_ip(),
        audit_diff(
            json_object('changeid', OLD.changeid, 'courseid', OLD.courseid, 'category', OLD.category,
                'description', OLD.description, 'scope', OLD.scope, 'urgent', OLD.urgent,
                'progress', OLD.progress, 'approval_status', OLD.approval_status,
                'assign_to_id', OLD.assign_to_id, 'crm_ticket_reference', OLD.crm_ticket_reference,
                'date_created', OLD.date_created, 'date_modified', OLD.date_modified,
                'created_by_id', OLD.created_by_id, 'modified_by_id', OLD.modified_by_id,
                'github_issue_number', OLD.github_issue_number, 'github_issue_url', OLD.github_issue_url),
            json_object('changeid', NEW.changeid, 'courseid', NEW.courseid, 'category', NEW.category,
                'description', NEW.description, 'scope', NEW.scope, 'urgent', NEW.urgent,
                'progress', NEW.progress, 'approval_status', NEW.approval_status,
                'assign_to_id', NEW.assign_to_id, 'crm_ticket_reference', NEW.crm_ticket_reference,
                'date_created', NEW.date_created, 'date_modified', NEW.date_modified,
                'created_by_id', NEW.created_by_id, 'modified_by_id', NEW.modified_by_id,
                'github_issue_number', NEW.github_issue_number, 'github_issue_url', NEW.github_issue_url)));
END;
CREATE TRIGGER audit_courses_changes_del AFTER DELETE ON courses_changes BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses_changes.deleted', 'courses_changes', OLD.changeid, 'delete',
        audit_actor(), audit_ip(),
        json_object('changeid', OLD.changeid, 'courseid', OLD.courseid, 'category', OLD.category,
            'description', OLD.description, 'scope', OLD.scope, 'urgent', OLD.urgent,
            'progress', OLD.progress, 'approval_status', OLD.approval_status,
            'assign_to_id', OLD.assign_to_id, 'crm_ticket_reference', OLD.crm_ticket_reference,
            'date_created', OLD.date_created, 'date_modified', OLD.date_modified,
            'created_by_id', OLD.created_by_id, 'modified_by_id', OLD.modified_by_id,
            'github_issue_number', OLD.github_issue_number, 'github_issue_url', OLD.github_issue_url));
END;

-- courses_changes_comments
CREATE TRIGGER audit_changes_comments_ins AFTER INSERT ON courses_changes_comments BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses_changes_comments.inserted', 'courses_changes_comments',
        CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'changeid', NEW.changeid, 'comment', NEW.comment,
            'created_by_id', NEW.created_by_id, 'created_at', NEW.created_at));
END;
CREATE TRIGGER audit_changes_comments_del AFTER DELETE ON courses_changes_comments BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses_changes_comments.deleted', 'courses_changes_comments',
        CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'changeid', OLD.changeid, 'comment', OLD.comment,
            'created_by_id', OLD.created_by_id, 'created_at', OLD.created_at));
END;

-- courses_changes_links
CREATE TRIGGER audit_changes_links_ins AFTER INSERT ON courses_changes_links BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses_changes_links.inserted', 'courses_changes_links',
        CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'changeid', NEW.changeid, 'url', NEW.url,
            'description', NEW.description, 'created_at', NEW.created_at));
END;
CREATE TRIGGER audit_changes_links_del AFTER DELETE ON courses_changes_links BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses_changes_links.deleted', 'courses_changes_links',
        CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'changeid', OLD.changeid, 'url', OLD.url,
            'description', OLD.description, 'created_at', OLD.created_at));
END;

-- courses_changes_files
CREATE TRIGGER audit_changes_files_ins AFTER INSERT ON courses_changes_files BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses_changes_files.inserted', 'courses_changes_files',
        CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'changeid', NEW.changeid, 'filename', NEW.filename,
            'original_filename', NEW.original_filename, 'uploaded_at', NEW.uploaded_at,
            'uploaded_by_id', NEW.uploaded_by_id));
END;
CREATE TRIGGER audit_changes_files_del AFTER DELETE ON courses_changes_files BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses_changes_files.deleted', 'courses_changes_files',
        CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'changeid', OLD.changeid, 'filename', OLD.filename,
            'original_filename', OLD.original_filename, 'uploaded_at', OLD.uploaded_at,
            'uploaded_by_id', OLD.uploaded_by_id));
END;

-- courses_changes_categories triggers are defined earlier in the schema (near the table definition)

-- courses_changes_timeline (append-only via UI; cascade-deleted with parent)
CREATE TRIGGER audit_changes_timeline_ins AFTER INSERT ON courses_changes_timeline BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses_changes_timeline.inserted', 'courses_changes_timeline',
        CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'changeid', NEW.changeid, 'field', NEW.field,
            'previous_value', NEW.previous_value, 'new_value', NEW.new_value,
            'changed_by_id', NEW.changed_by_id, 'changed_at', NEW.changed_at));
END;
CREATE TRIGGER audit_changes_timeline_del AFTER DELETE ON courses_changes_timeline BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses_changes_timeline.deleted', 'courses_changes_timeline',
        CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'changeid', OLD.changeid, 'field', OLD.field,
            'previous_value', OLD.previous_value, 'new_value', OLD.new_value,
            'changed_by_id', OLD.changed_by_id, 'changed_at', OLD.changed_at));
END;

-- email_templates
CREATE TRIGGER audit_email_templates_ins AFTER INSERT ON email_templates BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('email_templates.inserted', 'email_templates', CAST(NEW.id AS TEXT), 'insert',
        audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'slug', NEW.slug, 'event_trigger', NEW.event_trigger,
            'name', NEW.name, 'description', NEW.description, 'subject', NEW.subject,
            'recipient_type', NEW.recipient_type, 'from_email', NEW.from_email,
            'is_active', NEW.is_active, 'allow_daily_digest', NEW.allow_daily_digest));
END;
CREATE TRIGGER audit_email_templates_upd AFTER UPDATE ON email_templates BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('email_templates.updated', 'email_templates', CAST(NEW.id AS TEXT), 'update',
        audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'slug', OLD.slug, 'event_trigger', OLD.event_trigger,
                'name', OLD.name, 'description', OLD.description, 'subject', OLD.subject,
                'body_html', OLD.body_html, 'body_text', OLD.body_text,
                'recipient_type', OLD.recipient_type, 'from_email', OLD.from_email,
                'is_active', OLD.is_active, 'allow_daily_digest', OLD.allow_daily_digest),
            json_object('id', NEW.id, 'slug', NEW.slug, 'event_trigger', NEW.event_trigger,
                'name', NEW.name, 'description', NEW.description, 'subject', NEW.subject,
                'body_html', NEW.body_html, 'body_text', NEW.body_text,
                'recipient_type', NEW.recipient_type, 'from_email', NEW.from_email,
                'is_active', NEW.is_active, 'allow_daily_digest', NEW.allow_daily_digest)));
END;
CREATE TRIGGER audit_email_templates_del AFTER DELETE ON email_templates BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('email_templates.deleted', 'email_templates', CAST(OLD.id AS TEXT), 'delete',
        audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'slug', OLD.slug, 'event_trigger', OLD.event_trigger,
            'name', OLD.name, 'description', OLD.description, 'subject', OLD.subject,
            'recipient_type', OLD.recipient_type, 'from_email', OLD.from_email,
            'is_active', OLD.is_active, 'allow_daily_digest', OLD.allow_daily_digest));
END;

-- app_settings
CREATE TRIGGER audit_app_settings_ins AFTER INSERT ON app_settings BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('app_settings.inserted', 'app_settings', NEW.key, 'insert', audit_actor(), audit_ip(),
        json_object('key', NEW.key, 'value', NEW.value));
END;
CREATE TRIGGER audit_app_settings_upd AFTER UPDATE ON app_settings BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('app_settings.updated', 'app_settings', NEW.key, 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('key', OLD.key, 'value', OLD.value),
            json_object('key', NEW.key, 'value', NEW.value)));
END;
CREATE TRIGGER audit_app_settings_del AFTER DELETE ON app_settings BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('app_settings.deleted', 'app_settings', OLD.key, 'delete', audit_actor(), audit_ip(),
        json_object('key', OLD.key, 'value', OLD.value));
END;

-- scheduled_tasks
CREATE TRIGGER audit_scheduled_tasks_ins AFTER INSERT ON scheduled_tasks BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('scheduled_tasks.inserted', 'scheduled_tasks', NEW.key, 'insert', audit_actor(), audit_ip(),
        json_object('key', NEW.key, 'label', NEW.label, 'command', NEW.command,
            'schedule', NEW.schedule, 'platform', NEW.platform, 'enabled', NEW.enabled,
            'sort_order', NEW.sort_order));
END;
CREATE TRIGGER audit_scheduled_tasks_upd AFTER UPDATE ON scheduled_tasks BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    SELECT 'scheduled_tasks.updated', 'scheduled_tasks', NEW.key, 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('key', OLD.key, 'label', OLD.label, 'command', OLD.command,
                'schedule', OLD.schedule, 'platform', OLD.platform, 'enabled', OLD.enabled,
                'sort_order', OLD.sort_order),
            json_object('key', NEW.key, 'label', NEW.label, 'command', NEW.command,
                'schedule', NEW.schedule, 'platform', NEW.platform, 'enabled', NEW.enabled,
                'sort_order', NEW.sort_order))
    WHERE audit_diff(
        json_object('key', OLD.key, 'label', OLD.label, 'command', OLD.command,
            'schedule', OLD.schedule, 'platform', OLD.platform, 'enabled', OLD.enabled,
            'sort_order', OLD.sort_order),
        json_object('key', NEW.key, 'label', NEW.label, 'command', NEW.command,
            'schedule', NEW.schedule, 'platform', NEW.platform, 'enabled', NEW.enabled,
            'sort_order', NEW.sort_order)) IS NOT NULL;
END;
CREATE TRIGGER audit_scheduled_tasks_del AFTER DELETE ON scheduled_tasks BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('scheduled_tasks.deleted', 'scheduled_tasks', OLD.key, 'delete', audit_actor(), audit_ip(),
        json_object('key', OLD.key, 'label', OLD.label, 'command', OLD.command,
            'schedule', OLD.schedule, 'platform', OLD.platform, 'enabled', OLD.enabled,
            'sort_order', OLD.sort_order));
END;

-- access_requests
CREATE TRIGGER audit_access_requests_ins AFTER INSERT ON access_requests BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('access_request.inserted', 'access_requests', NEW.id, 'insert', audit_actor(), audit_ip(),
        json_object('idir', NEW.idir, 'kind', NEW.kind, 'partner_id', NEW.partner_id,
            'name', NEW.name, 'email', NEW.email,
            'division', NEW.division, 'status', NEW.status));
END;
CREATE TRIGGER audit_access_requests_upd AFTER UPDATE ON access_requests BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('access_request.updated', 'access_requests', NEW.id, 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('idir', OLD.idir, 'kind', OLD.kind, 'partner_id', OLD.partner_id,
                'name', OLD.name, 'status', OLD.status,
                'reviewed_by', OLD.reviewed_by, 'reviewed_at', OLD.reviewed_at),
            json_object('idir', NEW.idir, 'kind', NEW.kind, 'partner_id', NEW.partner_id,
                'name', NEW.name, 'status', NEW.status,
                'reviewed_by', NEW.reviewed_by, 'reviewed_at', NEW.reviewed_at)));
END;
CREATE TRIGGER audit_access_requests_del AFTER DELETE ON access_requests BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('access_request.deleted', 'access_requests', OLD.id, 'delete', audit_actor(), audit_ip(),
        json_object('idir', OLD.idir, 'kind', OLD.kind, 'partner_id', OLD.partner_id,
            'name', OLD.name, 'status', OLD.status));
END;

-- page_feedback_threads
CREATE TRIGGER audit_page_feedback_threads_ins AFTER INSERT ON page_feedback_threads BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('page_feedback_threads.inserted', 'page_feedback_threads', CAST(NEW.id AS TEXT), 'insert',
        audit_actor(), audit_ip(),
        json_object(
            'id', NEW.id, 'site_key', NEW.site_key, 'page_url', NEW.page_url, 'page_path', NEW.page_path,
            'page_title', NEW.page_title, 'selector', NEW.selector, 'selector_text', NEW.selector_text,
            'x', NEW.x, 'y', NEW.y, 'note_title', NEW.note_title, 'priority', NEW.priority,
            'status', NEW.status, 'created_by', NEW.created_by,
            'original_text', NEW.original_text, 'proposed_text', NEW.proposed_text
        ));
END;
CREATE TRIGGER audit_page_feedback_threads_upd AFTER UPDATE ON page_feedback_threads BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    SELECT 'page_feedback_threads.updated', 'page_feedback_threads', CAST(NEW.id AS TEXT), 'update',
        audit_actor(), audit_ip(), changes
    FROM (
        SELECT audit_diff(
            json_object(
                'page_url', OLD.page_url, 'page_path', OLD.page_path, 'page_title', OLD.page_title,
                'selector', OLD.selector, 'selector_text', OLD.selector_text, 'selector_hash', OLD.selector_hash,
                'anchor_text_before', OLD.anchor_text_before, 'anchor_text_after', OLD.anchor_text_after,
                'anchor_strategies', OLD.anchor_strategies,
                'x', OLD.x, 'y', OLD.y, 'viewport_width', OLD.viewport_width, 'viewport_height', OLD.viewport_height,
                'scroll_x', OLD.scroll_x, 'scroll_y', OLD.scroll_y, 'note_title', OLD.note_title,
                'note_body', OLD.note_body, 'original_text', OLD.original_text, 'proposed_text', OLD.proposed_text,
                'priority', OLD.priority, 'status', OLD.status,
                'visibility', OLD.visibility, 'updated_at', OLD.updated_at, 'resolved_at', OLD.resolved_at,
                'resolved_by', OLD.resolved_by, 'sync_status', OLD.sync_status, 'sync_error', OLD.sync_error
            ),
            json_object(
                'page_url', NEW.page_url, 'page_path', NEW.page_path, 'page_title', NEW.page_title,
                'selector', NEW.selector, 'selector_text', NEW.selector_text, 'selector_hash', NEW.selector_hash,
                'anchor_text_before', NEW.anchor_text_before, 'anchor_text_after', NEW.anchor_text_after,
                'anchor_strategies', NEW.anchor_strategies,
                'x', NEW.x, 'y', NEW.y, 'viewport_width', NEW.viewport_width, 'viewport_height', NEW.viewport_height,
                'scroll_x', NEW.scroll_x, 'scroll_y', NEW.scroll_y, 'note_title', NEW.note_title,
                'note_body', NEW.note_body, 'original_text', NEW.original_text, 'proposed_text', NEW.proposed_text,
                'priority', NEW.priority, 'status', NEW.status,
                'visibility', NEW.visibility, 'updated_at', NEW.updated_at, 'resolved_at', NEW.resolved_at,
                'resolved_by', NEW.resolved_by, 'sync_status', NEW.sync_status, 'sync_error', NEW.sync_error
            )) AS changes
    )
    WHERE changes IS NOT NULL AND json_remove(changes, '$.updated_at') <> '{}';
END;
CREATE TRIGGER audit_page_feedback_threads_del AFTER DELETE ON page_feedback_threads BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('page_feedback_threads.deleted', 'page_feedback_threads', CAST(OLD.id AS TEXT), 'delete',
        audit_actor(), audit_ip(),
        json_object(
            'id', OLD.id, 'page_path', OLD.page_path, 'note_title', OLD.note_title,
            'priority', OLD.priority, 'status', OLD.status, 'created_by', OLD.created_by,
            'original_text', OLD.original_text, 'proposed_text', OLD.proposed_text
        ));
END;

-- page_feedback_comments
CREATE TRIGGER audit_page_feedback_comments_ins AFTER INSERT ON page_feedback_comments BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('page_feedback_comments.inserted', 'page_feedback_comments', CAST(NEW.id AS TEXT), 'insert',
        audit_actor(), audit_ip(),
        json_object(
            'id', NEW.id, 'thread_id', NEW.thread_id, 'body', NEW.body, 'created_by', NEW.created_by,
            'source', NEW.source
        ));
END;
CREATE TRIGGER audit_page_feedback_comments_upd AFTER UPDATE ON page_feedback_comments BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('page_feedback_comments.updated', 'page_feedback_comments', CAST(NEW.id AS TEXT), 'update',
        audit_actor(), audit_ip(),
        audit_diff(
            json_object(
                'thread_id', OLD.thread_id, 'body', OLD.body, 'created_by', OLD.created_by,
                'updated_at', OLD.updated_at, 'source', OLD.source,
                'sync_status', OLD.sync_status, 'sync_error', OLD.sync_error
            ),
            json_object(
                'thread_id', NEW.thread_id, 'body', NEW.body, 'created_by', NEW.created_by,
                'updated_at', NEW.updated_at, 'source', NEW.source,
                'sync_status', NEW.sync_status, 'sync_error', NEW.sync_error
            )));
END;
CREATE TRIGGER audit_page_feedback_comments_del AFTER DELETE ON page_feedback_comments BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('page_feedback_comments.deleted', 'page_feedback_comments', CAST(OLD.id AS TEXT), 'delete',
        audit_actor(), audit_ip(),
        json_object(
            'id', OLD.id, 'thread_id', OLD.thread_id, 'body', OLD.body, 'created_by', OLD.created_by,
            'source', OLD.source
        ));
END;

-- page_feedback_comment_mentions
CREATE TRIGGER audit_page_feedback_comment_mentions_ins AFTER INSERT ON page_feedback_comment_mentions BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('page_feedback_comment_mentions.inserted', 'page_feedback_comment_mentions', CAST(NEW.id AS TEXT), 'insert',
        audit_actor(), audit_ip(),
        json_object(
            'id', NEW.id, 'comment_id', NEW.comment_id, 'mentioned_idir', NEW.mentioned_idir,
            'notified_at', NEW.notified_at, 'skip_reason', NEW.skip_reason
        ));
END;
CREATE TRIGGER audit_page_feedback_comment_mentions_upd AFTER UPDATE ON page_feedback_comment_mentions BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('page_feedback_comment_mentions.updated', 'page_feedback_comment_mentions', CAST(NEW.id AS TEXT), 'update',
        audit_actor(), audit_ip(),
        audit_diff(
            json_object(
                'comment_id', OLD.comment_id, 'mentioned_idir', OLD.mentioned_idir,
                'notified_at', OLD.notified_at, 'skip_reason', OLD.skip_reason
            ),
            json_object(
                'comment_id', NEW.comment_id, 'mentioned_idir', NEW.mentioned_idir,
                'notified_at', NEW.notified_at, 'skip_reason', NEW.skip_reason
            )));
END;
CREATE TRIGGER audit_page_feedback_comment_mentions_del AFTER DELETE ON page_feedback_comment_mentions BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('page_feedback_comment_mentions.deleted', 'page_feedback_comment_mentions', CAST(OLD.id AS TEXT), 'delete',
        audit_actor(), audit_ip(),
        json_object(
            'id', OLD.id, 'comment_id', OLD.comment_id, 'mentioned_idir', OLD.mentioned_idir
        ));
END;

-- page_feedback_attachments
CREATE TRIGGER audit_page_feedback_attachments_ins AFTER INSERT ON page_feedback_attachments BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('page_feedback_attachments.inserted', 'page_feedback_attachments', CAST(NEW.id AS TEXT), 'insert',
        audit_actor(), audit_ip(),
        json_object(
            'id', NEW.id, 'thread_id', NEW.thread_id, 'comment_id', NEW.comment_id,
            'filename', NEW.filename, 'mime_type', NEW.mime_type, 'size_bytes', NEW.size_bytes,
            'sha256', NEW.sha256, 'created_by', NEW.created_by
        ));
END;
CREATE TRIGGER audit_page_feedback_attachments_del AFTER DELETE ON page_feedback_attachments BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('page_feedback_attachments.deleted', 'page_feedback_attachments', CAST(OLD.id AS TEXT), 'delete',
        audit_actor(), audit_ip(),
        json_object(
            'id', OLD.id, 'thread_id', OLD.thread_id, 'filename', OLD.filename,
            'sha256', OLD.sha256, 'created_by', OLD.created_by
        ));
END;

-- (#272) comment_id is ON DELETE SET NULL, so deleting a page_feedback_comments
-- row silently re-points its attachments to NULL. Without an UPDATE trigger that
-- rewrite left no audit trail; this closes the gap.
CREATE TRIGGER audit_page_feedback_attachments_upd AFTER UPDATE ON page_feedback_attachments BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('page_feedback_attachments.updated', 'page_feedback_attachments', CAST(NEW.id AS TEXT), 'update',
        audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'thread_id', OLD.thread_id, 'comment_id', OLD.comment_id,
                'filename', OLD.filename, 'sha256', OLD.sha256, 'created_by', OLD.created_by),
            json_object('id', NEW.id, 'thread_id', NEW.thread_id, 'comment_id', NEW.comment_id,
                'filename', NEW.filename, 'sha256', NEW.sha256, 'created_by', NEW.created_by)));
END;

-- page_feedback_relationships
CREATE TRIGGER audit_page_feedback_relationships_ins AFTER INSERT ON page_feedback_relationships BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('page_feedback_relationships.inserted', 'page_feedback_relationships', CAST(NEW.id AS TEXT), 'insert',
        audit_actor(), audit_ip(),
        json_object(
            'id', NEW.id, 'source_id', NEW.source_id, 'target_id', NEW.target_id,
            'type', NEW.type, 'created_by', NEW.created_by
        ));
END;
CREATE TRIGGER audit_page_feedback_relationships_del AFTER DELETE ON page_feedback_relationships BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('page_feedback_relationships.deleted', 'page_feedback_relationships', CAST(OLD.id AS TEXT), 'delete',
        audit_actor(), audit_ip(),
        json_object(
            'id', OLD.id, 'source_id', OLD.source_id, 'target_id', OLD.target_id,
            'type', OLD.type, 'created_by', OLD.created_by
        ));
END;

-- resource_reviews
CREATE TRIGGER audit_resource_reviews_ins AFTER INSERT ON resource_reviews BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('resource_reviews.inserted', 'resource_reviews', NEW.review_id, 'insert',
        audit_actor(), audit_ip(),
        json_object('review_id', NEW.review_id, 'status', NEW.status, 'resource_type', NEW.resource_type,
            'course_id', NEW.course_id, 'resource_name', NEW.resource_name, 'resource_owner', NEW.resource_owner,
            'created_by', NEW.created_by, 'principle_overall_percent', NEW.principle_overall_percent));
END;
CREATE TRIGGER audit_resource_reviews_upd AFTER UPDATE ON resource_reviews BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('resource_reviews.updated', 'resource_reviews', NEW.review_id, 'update',
        audit_actor(), audit_ip(),
        audit_diff(
            json_object('review_id', OLD.review_id, 'status', OLD.status, 'resource_type', OLD.resource_type,
                'course_id', OLD.course_id, 'resource_name', OLD.resource_name, 'resource_owner', OLD.resource_owner,
                'updated_by', OLD.updated_by, 'principle_overall_percent', OLD.principle_overall_percent),
            json_object('review_id', NEW.review_id, 'status', NEW.status, 'resource_type', NEW.resource_type,
                'course_id', NEW.course_id, 'resource_name', NEW.resource_name, 'resource_owner', NEW.resource_owner,
                'updated_by', NEW.updated_by, 'principle_overall_percent', NEW.principle_overall_percent)));
END;
CREATE TRIGGER audit_resource_reviews_del AFTER DELETE ON resource_reviews BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('resource_reviews.deleted', 'resource_reviews', OLD.review_id, 'delete',
        audit_actor(), audit_ip(),
        json_object('review_id', OLD.review_id, 'status', OLD.status, 'resource_type', OLD.resource_type,
            'course_id', OLD.course_id, 'resource_name', OLD.resource_name, 'created_by', OLD.created_by));
END;

-- Saved Queries
CREATE TABLE IF NOT EXISTS saved_queries (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL,
    description TEXT,
    sql_text TEXT NOT NULL,
    parameters_json TEXT,
    created_by TEXT NOT NULL,
    updated_by TEXT,
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    updated_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
);
CREATE INDEX IF NOT EXISTS idx_saved_queries_name ON saved_queries(name);

CREATE TRIGGER audit_saved_queries_ins AFTER INSERT ON saved_queries BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('saved_queries.inserted', 'saved_queries', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'name', NEW.name, 'description', NEW.description,
                     'sql_text', NEW.sql_text, 'parameters_json', NEW.parameters_json,
                     'created_by', NEW.created_by));
END;
CREATE TRIGGER audit_saved_queries_upd AFTER UPDATE ON saved_queries BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('saved_queries.updated', 'saved_queries', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('name', OLD.name, 'description', OLD.description,
                         'sql_text', OLD.sql_text, 'parameters_json', OLD.parameters_json,
                         'updated_by', OLD.updated_by),
            json_object('name', NEW.name, 'description', NEW.description,
                         'sql_text', NEW.sql_text, 'parameters_json', NEW.parameters_json,
                         'updated_by', NEW.updated_by)
        ));
END;
CREATE TRIGGER audit_saved_queries_del AFTER DELETE ON saved_queries BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('saved_queries.deleted', 'saved_queries', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'name', OLD.name, 'description', OLD.description,
                     'sql_text', OLD.sql_text, 'created_by', OLD.created_by));
END;

-- platforms
CREATE TRIGGER audit_platforms_ins AFTER INSERT ON platforms BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('platforms.inserted', 'platforms', NEW.id, 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'name', NEW.name, 'description', NEW.description,
            'link', NEW.link, 'slug', NEW.slug, 'display_order', NEW.display_order));
END;
CREATE TRIGGER audit_platforms_upd AFTER UPDATE ON platforms BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('platforms.updated', 'platforms', NEW.id, 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'name', OLD.name, 'description', OLD.description,
                'link', OLD.link, 'slug', OLD.slug, 'display_order', OLD.display_order),
            json_object('id', NEW.id, 'name', NEW.name, 'description', NEW.description,
                'link', NEW.link, 'slug', NEW.slug, 'display_order', NEW.display_order)));
END;
CREATE TRIGGER audit_platforms_del AFTER DELETE ON platforms BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('platforms.deleted', 'platforms', OLD.id, 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'name', OLD.name, 'description', OLD.description,
            'link', OLD.link, 'slug', OLD.slug, 'display_order', OLD.display_order));
END;

-- Course Team Roles
CREATE TABLE course_team_roles (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL UNIQUE,
    description TEXT,
    importance TEXT NOT NULL DEFAULT 'optional' CHECK(importance IN ('required', 'recommended', 'optional')),
    sort_order INTEGER DEFAULT 0
);
INSERT INTO course_team_roles (name, description, importance, sort_order) VALUES
('Course Steward', 'Primary point of accountability for a course. Responsible for ensuring the course remains current, relevant, and aligned with organizational goals.', 'required', 1),
('Developer', 'Designs, builds, and maintains course content. Responsible for instructional design, media development, and content updates.', 'required', 2),
('Facilitator', 'Delivers the course to learners in classroom or virtual settings. Leads discussions, activities, and group exercises.', 'recommended', 3),
('Instructor', 'Subject-matter teacher for instructor-led courses. Provides expertise and direct instruction on course topics.', 'recommended', 4),
('Subject Matter Expert', 'Provides specialized knowledge to inform course content. Reviews materials for accuracy and relevance.', 'optional', 5),
('Program Lead', 'Oversees a program of related courses. Coordinates across multiple courses and stakeholders.', 'optional', 6),
('Scheduler', 'Owns the scheduling process for a course. Responsible for term planning, session placement, and facilitator coordination.', 'recommended', 7);

CREATE TRIGGER audit_course_team_roles_ins AFTER INSERT ON course_team_roles BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('course_team_roles.inserted', 'course_team_roles', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'name', NEW.name, 'description', NEW.description, 'importance', NEW.importance, 'sort_order', NEW.sort_order));
END;
CREATE TRIGGER audit_course_team_roles_upd AFTER UPDATE ON course_team_roles BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('course_team_roles.updated', 'course_team_roles', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'name', OLD.name, 'description', OLD.description, 'importance', OLD.importance, 'sort_order', OLD.sort_order),
            json_object('id', NEW.id, 'name', NEW.name, 'description', NEW.description, 'importance', NEW.importance, 'sort_order', NEW.sort_order)));
END;
CREATE TRIGGER audit_course_team_roles_del AFTER DELETE ON course_team_roles BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('course_team_roles.deleted', 'course_team_roles', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'name', OLD.name, 'description', OLD.description, 'importance', OLD.importance, 'sort_order', OLD.sort_order));
END;

-- Link Manager
CREATE TABLE link_categories (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL,
    parent_id INTEGER,
    sort_order INTEGER DEFAULT 0,
    FOREIGN KEY (parent_id) REFERENCES link_categories(id) ON DELETE SET NULL
);
CREATE TABLE links (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    category_id INTEGER NOT NULL,
    title TEXT NOT NULL,
    url TEXT NOT NULL,
    description TEXT,
    sort_order INTEGER DEFAULT 0,
    FOREIGN KEY (category_id) REFERENCES link_categories(id) ON DELETE CASCADE
);
CREATE INDEX idx_links_category ON links(category_id);

-- link_categories
CREATE TRIGGER audit_link_categories_ins AFTER INSERT ON link_categories BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('link_categories.inserted', 'link_categories', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'name', NEW.name, 'parent_id', NEW.parent_id, 'sort_order', NEW.sort_order));
END;
CREATE TRIGGER audit_link_categories_upd AFTER UPDATE ON link_categories BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('link_categories.updated', 'link_categories', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'name', OLD.name, 'parent_id', OLD.parent_id, 'sort_order', OLD.sort_order),
            json_object('id', NEW.id, 'name', NEW.name, 'parent_id', NEW.parent_id, 'sort_order', NEW.sort_order)));
END;
CREATE TRIGGER audit_link_categories_del AFTER DELETE ON link_categories BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('link_categories.deleted', 'link_categories', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'name', OLD.name, 'parent_id', OLD.parent_id, 'sort_order', OLD.sort_order));
END;
-- links
CREATE TRIGGER audit_links_ins AFTER INSERT ON links BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('links.inserted', 'links', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'category_id', NEW.category_id, 'title', NEW.title, 'url', NEW.url, 'description', NEW.description, 'sort_order', NEW.sort_order));
END;
CREATE TRIGGER audit_links_upd AFTER UPDATE ON links BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('links.updated', 'links', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'category_id', OLD.category_id, 'title', OLD.title, 'url', OLD.url, 'description', OLD.description, 'sort_order', OLD.sort_order),
            json_object('id', NEW.id, 'category_id', NEW.category_id, 'title', NEW.title, 'url', NEW.url, 'description', NEW.description, 'sort_order', NEW.sort_order)));
END;
CREATE TRIGGER audit_links_del AFTER DELETE ON links BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('links.deleted', 'links', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'category_id', OLD.category_id, 'title', OLD.title, 'url', OLD.url, 'description', OLD.description, 'sort_order', OLD.sort_order));
END;

-- =====================================================
-- GITHUB DOCUMENTATION MIRROR
-- =====================================================

-- Local mirror of markdown docs from the GitHub repository.
-- Populated by tools/github-docs-sync.php on a cron schedule.
CREATE TABLE IF NOT EXISTS github_docs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    path TEXT NOT NULL UNIQUE,
    name TEXT NOT NULL,
    directory TEXT NOT NULL,
    title TEXT NOT NULL,
    content TEXT,
    sha TEXT,
    size INTEGER DEFAULT 0,
    synced_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
);

CREATE INDEX IF NOT EXISTS idx_github_docs_directory ON github_docs(directory);

-- FTS5 full-text search across doc titles and content.
-- Standalone table (not content-synced) — rebuilt by the sync tool after each run.
CREATE VIRTUAL TABLE IF NOT EXISTS github_docs_fts USING fts5(
    path UNINDEXED,
    title,
    content
);

-- Keep github_docs_fts in sync with github_docs in real time so in-app
-- writes (creates/edits/deletes from the documentation mini-CMS) are
-- searchable immediately, without waiting for the github-docs-sync cron.
-- Note: tools/github-docs-sync.php still does a full nuke-and-rebuild;
-- these triggers handle the inline-write path.
CREATE TRIGGER IF NOT EXISTS github_docs_fts_ins AFTER INSERT ON github_docs BEGIN
    INSERT INTO github_docs_fts(path, title, content)
    VALUES (NEW.path, NEW.title, NEW.content);
END;
CREATE TRIGGER IF NOT EXISTS github_docs_fts_upd AFTER UPDATE ON github_docs BEGIN
    DELETE FROM github_docs_fts WHERE path = OLD.path;
    INSERT INTO github_docs_fts(path, title, content)
    VALUES (NEW.path, NEW.title, NEW.content);
END;
CREATE TRIGGER IF NOT EXISTS github_docs_fts_del AFTER DELETE ON github_docs BEGIN
    DELETE FROM github_docs_fts WHERE path = OLD.path;
END;

-- Per-IDIR + UTC-hour bucket counters used by the documentation mini-CMS
-- write service to enforce a per-user write ceiling. No audit triggers —
-- this is bookkeeping, not user data.
CREATE TABLE IF NOT EXISTS documentation_write_limits (
    idir TEXT NOT NULL,
    bucket_hour TEXT NOT NULL,
    write_count INTEGER NOT NULL DEFAULT 0,
    PRIMARY KEY (idir, bucket_hour)
);

-- Per-user documentation bookmarks. Personal-preference data (like
-- people.dashboard_widgets), so no audit triggers. doc_path is a soft
-- reference to github_docs.path — resilient to re-syncs; a doc rename
-- cascades to these rows via renameDocumentationBookmarks().
CREATE TABLE IF NOT EXISTS documentation_bookmarks (
    person_id INTEGER NOT NULL REFERENCES people(id) ON DELETE CASCADE,
    doc_path TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    PRIMARY KEY (person_id, doc_path)
);
CREATE INDEX IF NOT EXISTS idx_documentation_bookmarks_person ON documentation_bookmarks(person_id, created_at);

-- Documentation page ownership (#330). One owner per page so readers know who
-- is responsible; the owner is emailed when the page is edited in-app. doc_path
-- is a soft reference to github_docs.path (a doc rename cascades). Audited
-- because claiming is an accountability action.
CREATE TABLE IF NOT EXISTS documentation_page_owners (
    doc_path TEXT PRIMARY KEY,
    person_id INTEGER NOT NULL REFERENCES people(id) ON DELETE CASCADE,
    claimed_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
);
CREATE INDEX IF NOT EXISTS idx_documentation_page_owners_person ON documentation_page_owners(person_id);

CREATE TRIGGER audit_documentation_page_owners_ins AFTER INSERT ON documentation_page_owners BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('documentation_page_owners.inserted', 'documentation_page_owners', NEW.doc_path, 'insert',
        audit_actor(), audit_ip(),
        json_object('doc_path', NEW.doc_path, 'person_id', NEW.person_id));
END;

CREATE TRIGGER audit_documentation_page_owners_del AFTER DELETE ON documentation_page_owners BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('documentation_page_owners.deleted', 'documentation_page_owners', OLD.doc_path, 'delete',
        audit_actor(), audit_ip(),
        json_object('doc_path', OLD.doc_path, 'person_id', OLD.person_id));
END;

-- Documentation sections (#344). Admin-curated, ordered groups of doc pages
-- surfaced on the landing and optionally scoped to teams. Scoping is *surfacing*,
-- not access control: pages stay viewable and searchable by any authenticated
-- user. A section with no team rows is global (shown to everyone); team match
-- rolls up teams.parent_team_id (a Coaching member also sees Leaders sections).
-- doc_path is a soft reference to github_docs.path.
CREATE TABLE IF NOT EXISTS doc_sections (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL,
    description TEXT,
    sort_order INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    updated_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
);

CREATE TABLE IF NOT EXISTS doc_section_pages (
    section_id INTEGER NOT NULL REFERENCES doc_sections(id) ON DELETE CASCADE,
    doc_path TEXT NOT NULL,
    sort_order INTEGER NOT NULL DEFAULT 0,
    PRIMARY KEY (section_id, doc_path)
);
CREATE INDEX IF NOT EXISTS idx_doc_section_pages_path ON doc_section_pages(doc_path);

CREATE TABLE IF NOT EXISTS doc_section_teams (
    section_id INTEGER NOT NULL REFERENCES doc_sections(id) ON DELETE CASCADE,
    team_id TEXT NOT NULL REFERENCES teams(id) ON DELETE CASCADE,
    PRIMARY KEY (section_id, team_id)
);
CREATE INDEX IF NOT EXISTS idx_doc_section_teams_team ON doc_section_teams(team_id);

-- doc_sections is admin-managed config → audited like the taxonomies.
CREATE TRIGGER audit_doc_sections_ins AFTER INSERT ON doc_sections BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('doc_sections.inserted', 'doc_sections', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'name', NEW.name, 'description', NEW.description, 'sort_order', NEW.sort_order));
END;

CREATE TRIGGER audit_doc_sections_upd AFTER UPDATE ON doc_sections BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('doc_sections.updated', 'doc_sections', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'name', NEW.name, 'description', NEW.description, 'sort_order', NEW.sort_order));
END;

CREATE TRIGGER audit_doc_sections_del AFTER DELETE ON doc_sections BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('doc_sections.deleted', 'doc_sections', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'name', OLD.name));
END;

-- =====================================================
-- GITHUB REPO INDEX (#307 Phase 3 — Git-plane content + link index)
-- Machine-written cache rebuilt from the GitHub API (like github_docs):
-- no audit triggers. See includes/repo_index_service.php.
-- =====================================================

-- Org repo inventory — the universe the index worker crawls. The reindex
-- cursor is EQUALITY of pushed_at against the copy stored at index time
-- (indexed_pushed_at), never a clock comparison across timezones/formats.
-- topics holds the repo's GitHub topics in token form (',a,b,') so an exact
-- topic can be matched with LIKE '%,name,%'. Content indexing is SCOPED:
-- only course-attached repos (courses.repository_url) and repos tagged with
-- the index topic are downloaded — the org holds many repos that have
-- nothing to do with course content.
CREATE TABLE IF NOT EXISTS github_repos (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    full_name TEXT NOT NULL UNIQUE,
    name TEXT NOT NULL,
    default_branch TEXT,
    visibility TEXT,
    archived INTEGER NOT NULL DEFAULT 0,
    size_kb INTEGER NOT NULL DEFAULT 0,
    pushed_at TEXT,
    topics TEXT NOT NULL DEFAULT '',
    enumerated_at TEXT NOT NULL,
    indexed_ref TEXT,
    indexed_pushed_at TEXT,
    indexed_at TEXT,
    index_error TEXT,
    exclude_from_index INTEGER NOT NULL DEFAULT 0
);

CREATE TABLE IF NOT EXISTS repo_files (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    repo_id INTEGER NOT NULL REFERENCES github_repos(id) ON DELETE CASCADE,
    path TEXT NOT NULL,
    name TEXT NOT NULL,
    extension TEXT,
    size_bytes INTEGER NOT NULL DEFAULT 0,
    content TEXT NOT NULL DEFAULT '',
    content_hash TEXT NOT NULL DEFAULT '',
    encoding TEXT,
    indexed_at TEXT NOT NULL,
    UNIQUE (repo_id, path)
);

CREATE VIRTUAL TABLE IF NOT EXISTS repo_files_fts USING fts5(
    repo_id UNINDEXED,
    name,
    content,
    content='repo_files',
    content_rowid='id',
    tokenize='porter unicode61'
);

-- External-content FTS sync triggers in the courses_fts 'delete'-command
-- form. UPDATE trigger fires only for name/content so bookkeeping updates
-- cause no FTS churn.
CREATE TRIGGER IF NOT EXISTS repo_files_fts_insert AFTER INSERT ON repo_files BEGIN
    INSERT INTO repo_files_fts(rowid, repo_id, name, content)
    VALUES (new.id, new.repo_id, new.name, new.content);
END;
CREATE TRIGGER IF NOT EXISTS repo_files_fts_update AFTER UPDATE OF name, content ON repo_files BEGIN
    INSERT INTO repo_files_fts(repo_files_fts, rowid, repo_id, name, content)
    VALUES ('delete', old.id, old.repo_id, old.name, old.content);
    INSERT INTO repo_files_fts(rowid, repo_id, name, content)
    VALUES (new.id, new.repo_id, new.name, new.content);
END;
CREATE TRIGGER IF NOT EXISTS repo_files_fts_delete AFTER DELETE ON repo_files BEGIN
    INSERT INTO repo_files_fts(repo_files_fts, rowid, repo_id, name, content)
    VALUES ('delete', old.id, old.repo_id, old.name, old.content);
END;

-- Per-occurrence link index: exact byte offsets into the file as stored in
-- the repo, normalized targets shared with the filesystem plane's
-- file_links.normalized_target (same normalization function).
CREATE TABLE IF NOT EXISTS repo_links (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    repo_id INTEGER NOT NULL REFERENCES github_repos(id) ON DELETE CASCADE,
    repo_file_id INTEGER NOT NULL REFERENCES repo_files(id) ON DELETE CASCADE,
    path TEXT NOT NULL,
    raw_target TEXT NOT NULL,
    normalized_target TEXT NOT NULL,
    link_type TEXT NOT NULL,
    context TEXT,
    is_external INTEGER NOT NULL DEFAULT 0,
    is_broken INTEGER,
    byte_offset INTEGER,
    line_number INTEGER,
    extracted_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_repo_links_repo ON repo_links(repo_id);
CREATE INDEX IF NOT EXISTS idx_repo_links_file ON repo_links(repo_file_id);
CREATE INDEX IF NOT EXISTS idx_repo_links_normalized ON repo_links(normalized_target);
CREATE INDEX IF NOT EXISTS idx_repo_links_broken ON repo_links(is_broken) WHERE is_broken = 1;
CREATE INDEX IF NOT EXISTS idx_repo_links_external ON repo_links(is_external) WHERE is_external = 1;

-- Index worker invocation history.
CREATE TABLE IF NOT EXISTS repo_index_runs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    run_type TEXT NOT NULL DEFAULT 'incremental',
    started_at TEXT NOT NULL,
    completed_at TEXT,
    repos_enumerated INTEGER NOT NULL DEFAULT 0,
    repos_indexed INTEGER NOT NULL DEFAULT 0,
    repos_failed INTEGER NOT NULL DEFAULT 0,
    files_indexed INTEGER NOT NULL DEFAULT 0,
    links_extracted INTEGER NOT NULL DEFAULT 0,
    worklist_remaining INTEGER NOT NULL DEFAULT 0,
    status TEXT NOT NULL DEFAULT 'running',
    error_message TEXT
);

-- =====================================================
-- ENROLLMENT / COHORT / SCORM TABLES
-- Adapted from KeplerLMS for learning delivery tracking.
-- Learners are separate from the people (staff) table —
-- people are the ~60 staff who administer courses;
-- learners are the thousands of BCPS employees taking them.
-- =====================================================

-- Learners: BCPS employees who enroll in courses (keyed by BC Gov GUID, created by enrollment sync from ELM)
CREATE TABLE IF NOT EXISTS learners (
    guid TEXT PRIMARY KEY,
    idir TEXT UNIQUE,
    email TEXT,
    first_name TEXT,
    last_name TEXT,
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    updated_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
);

CREATE INDEX IF NOT EXISTS idx_learners_idir ON learners(idir);
CREATE INDEX IF NOT EXISTS idx_learners_email ON learners(email);

-- Enrollments: user-course enrollment records
CREATE TABLE IF NOT EXISTS enrollments (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    learner_guid TEXT NOT NULL,
    course_id TEXT NOT NULL,
    elm_enrolment_id INTEGER,
    class_code TEXT,
    status TEXT NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'suspended', 'completed')),
    enrolled_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    updated_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    FOREIGN KEY (learner_guid) REFERENCES learners(guid),
    FOREIGN KEY (course_id) REFERENCES courses(course_id),
    UNIQUE(learner_guid, course_id)
);

CREATE INDEX IF NOT EXISTS idx_enrollments_learner ON enrollments(learner_guid);
CREATE INDEX IF NOT EXISTS idx_enrollments_course ON enrollments(course_id);
CREATE INDEX IF NOT EXISTS idx_enrollments_status ON enrollments(status);

-- Completions: course completion records (one per enrollment)
CREATE TABLE IF NOT EXISTS completions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    enrollment_id INTEGER NOT NULL,
    completed_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    posted_to_elm INTEGER DEFAULT 0 CHECK(posted_to_elm IN (0, 1)),
    posted_at TEXT,
    post_response TEXT,
    FOREIGN KEY (enrollment_id) REFERENCES enrollments(id),
    UNIQUE(enrollment_id)
);

-- Cohorts: groups of learners taking a course together
CREATE TABLE IF NOT EXISTS cohorts (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    course_id TEXT NOT NULL,
    name TEXT NOT NULL,
    elm_course_id TEXT,
    completion_mode TEXT DEFAULT 'attendance' CHECK (completion_mode IN ('content', 'attendance', 'hybrid')),
    sessions_required INTEGER,
    auto_complete INTEGER DEFAULT 1 CHECK(auto_complete IN (0, 1)),
    excused_counts INTEGER DEFAULT 1 CHECK(excused_counts IN (0, 1)),
    facilitator_name TEXT,
    facilitator_email TEXT,
    start_date TEXT,
    end_date TEXT,
    notes TEXT,
    active INTEGER DEFAULT 1 CHECK(active IN (0, 1)),
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    updated_at TEXT,
    FOREIGN KEY (course_id) REFERENCES courses(course_id)
);

CREATE INDEX IF NOT EXISTS idx_cohorts_course ON cohorts(course_id);
CREATE INDEX IF NOT EXISTS idx_cohorts_elm_course_id ON cohorts(elm_course_id);

-- Cohort sessions: individual meetings within a cohort
-- Named cohort_sessions to avoid collision with the PHP sessions table.
CREATE TABLE IF NOT EXISTS cohort_sessions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    cohort_id INTEGER NOT NULL,
    name TEXT NOT NULL,
    session_number INTEGER NOT NULL,
    session_date TEXT,
    duration_minutes INTEGER,
    location TEXT,
    meeting_link TEXT,
    materials TEXT,
    notes TEXT,
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    FOREIGN KEY (cohort_id) REFERENCES cohorts(id)
);

CREATE INDEX IF NOT EXISTS idx_cohort_sessions_cohort ON cohort_sessions(cohort_id);
CREATE INDEX IF NOT EXISTS idx_cohort_sessions_date ON cohort_sessions(session_date);

-- Cohort enrollments: users enrolled in a specific cohort
CREATE TABLE IF NOT EXISTS cohort_enrollments (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    cohort_id INTEGER NOT NULL,
    learner_guid TEXT NOT NULL,
    elm_enrolment_id TEXT,
    status TEXT DEFAULT 'active' CHECK (status IN ('active', 'completed', 'withdrawn')),
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    updated_at TEXT,
    FOREIGN KEY (cohort_id) REFERENCES cohorts(id),
    FOREIGN KEY (learner_guid) REFERENCES learners(guid),
    UNIQUE(cohort_id, learner_guid)
);

CREATE INDEX IF NOT EXISTS idx_cohort_enrollments_cohort ON cohort_enrollments(cohort_id);
CREATE INDEX IF NOT EXISTS idx_cohort_enrollments_learner ON cohort_enrollments(learner_guid);

-- Session attendance: per-session attendance tracking
CREATE TABLE IF NOT EXISTS session_attendance (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    session_id INTEGER NOT NULL,
    learner_guid TEXT NOT NULL,
    status TEXT DEFAULT 'unmarked' CHECK (status IN ('unmarked', 'present', 'absent', 'excused')),
    marked_by TEXT,
    marked_at TEXT,
    notes TEXT,
    FOREIGN KEY (session_id) REFERENCES cohort_sessions(id),
    FOREIGN KEY (learner_guid) REFERENCES learners(guid),
    UNIQUE(session_id, learner_guid)
);

CREATE INDEX IF NOT EXISTS idx_session_attendance_session ON session_attendance(session_id);
CREATE INDEX IF NOT EXISTS idx_session_attendance_learner ON session_attendance(learner_guid);

-- Cohort completions: completion records for cohort enrollments
CREATE TABLE IF NOT EXISTS cohort_completions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    cohort_enrollment_id INTEGER NOT NULL UNIQUE,
    completed_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    completion_type TEXT NOT NULL CHECK (completion_type IN ('content', 'attendance', 'hybrid', 'admin')),
    completed_by TEXT,
    sessions_total INTEGER,
    sessions_attended INTEGER,
    sessions_required INTEGER,
    content_completed_at TEXT,
    posted_to_elm INTEGER DEFAULT 0 CHECK(posted_to_elm IN (0, 1)),
    posted_at TEXT,
    post_response TEXT,
    notes TEXT,
    FOREIGN KEY (cohort_enrollment_id) REFERENCES cohort_enrollments(id)
);

-- SCORM data: SCORM 1.2 runtime data per enrollment
CREATE TABLE IF NOT EXISTS scorm_data (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    enrollment_id INTEGER NOT NULL,
    lesson_status TEXT,
    lesson_location TEXT,
    score_raw REAL,
    score_min REAL,
    score_max REAL,
    total_time TEXT,
    suspend_data TEXT,
    entry TEXT,
    exit_status TEXT,
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    updated_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    FOREIGN KEY (enrollment_id) REFERENCES enrollments(id),
    UNIQUE(enrollment_id)
);

CREATE INDEX IF NOT EXISTS idx_scorm_data_enrollment ON scorm_data(enrollment_id);

-- Facilitators: cohort facilitator assignments
CREATE TABLE IF NOT EXISTS facilitators (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    learner_guid TEXT NOT NULL,
    cohort_id INTEGER NOT NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    created_by TEXT,
    FOREIGN KEY (learner_guid) REFERENCES learners(guid),
    FOREIGN KEY (cohort_id) REFERENCES cohorts(id),
    UNIQUE(learner_guid, cohort_id)
);

CREATE INDEX IF NOT EXISTS idx_facilitators_learner ON facilitators(learner_guid);
CREATE INDEX IF NOT EXISTS idx_facilitators_cohort ON facilitators(cohort_id);

-- Audit triggers: learners
CREATE TRIGGER audit_learners_ins AFTER INSERT ON learners BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('learners.inserted', 'learners', NEW.guid, 'insert', audit_actor(), audit_ip(),
        json_object('guid', NEW.guid, 'idir', NEW.idir, 'email', NEW.email,
            'first_name', NEW.first_name, 'last_name', NEW.last_name));
END;
CREATE TRIGGER audit_learners_upd AFTER UPDATE ON learners BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('learners.updated', 'learners', NEW.guid, 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('guid', OLD.guid, 'idir', OLD.idir, 'email', OLD.email,
                'first_name', OLD.first_name, 'last_name', OLD.last_name, 'updated_at', OLD.updated_at),
            json_object('guid', NEW.guid, 'idir', NEW.idir, 'email', NEW.email,
                'first_name', NEW.first_name, 'last_name', NEW.last_name, 'updated_at', NEW.updated_at)));
END;
CREATE TRIGGER audit_learners_del AFTER DELETE ON learners BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('learners.deleted', 'learners', OLD.guid, 'delete', audit_actor(), audit_ip(),
        json_object('guid', OLD.guid, 'idir', OLD.idir, 'email', OLD.email,
            'first_name', OLD.first_name, 'last_name', OLD.last_name));
END;

-- Audit triggers: enrollments
CREATE TRIGGER audit_enrollments_ins AFTER INSERT ON enrollments BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('enrollments.inserted', 'enrollments', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'learner_guid', NEW.learner_guid, 'course_id', NEW.course_id,
            'elm_enrolment_id', NEW.elm_enrolment_id, 'class_code', NEW.class_code, 'status', NEW.status));
END;
CREATE TRIGGER audit_enrollments_upd AFTER UPDATE ON enrollments BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('enrollments.updated', 'enrollments', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'learner_guid', OLD.learner_guid, 'course_id', OLD.course_id,
                'elm_enrolment_id', OLD.elm_enrolment_id, 'class_code', OLD.class_code, 'status', OLD.status,
                'updated_at', OLD.updated_at),
            json_object('id', NEW.id, 'learner_guid', NEW.learner_guid, 'course_id', NEW.course_id,
                'elm_enrolment_id', NEW.elm_enrolment_id, 'class_code', NEW.class_code, 'status', NEW.status,
                'updated_at', NEW.updated_at)));
END;
CREATE TRIGGER audit_enrollments_del AFTER DELETE ON enrollments BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('enrollments.deleted', 'enrollments', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'learner_guid', OLD.learner_guid, 'course_id', OLD.course_id,
            'elm_enrolment_id', OLD.elm_enrolment_id, 'class_code', OLD.class_code, 'status', OLD.status));
END;

-- Audit triggers: completions
CREATE TRIGGER audit_completions_ins AFTER INSERT ON completions BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('completions.inserted', 'completions', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'enrollment_id', NEW.enrollment_id, 'completed_at', NEW.completed_at,
            'posted_to_elm', NEW.posted_to_elm));
END;
CREATE TRIGGER audit_completions_upd AFTER UPDATE ON completions BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('completions.updated', 'completions', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'enrollment_id', OLD.enrollment_id, 'completed_at', OLD.completed_at,
                'posted_to_elm', OLD.posted_to_elm, 'posted_at', OLD.posted_at, 'post_response', OLD.post_response),
            json_object('id', NEW.id, 'enrollment_id', NEW.enrollment_id, 'completed_at', NEW.completed_at,
                'posted_to_elm', NEW.posted_to_elm, 'posted_at', NEW.posted_at, 'post_response', NEW.post_response)));
END;
CREATE TRIGGER audit_completions_del AFTER DELETE ON completions BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('completions.deleted', 'completions', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'enrollment_id', OLD.enrollment_id, 'completed_at', OLD.completed_at,
            'posted_to_elm', OLD.posted_to_elm));
END;

-- Audit triggers: cohorts
CREATE TRIGGER audit_cohorts_ins AFTER INSERT ON cohorts BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('cohorts.inserted', 'cohorts', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'course_id', NEW.course_id, 'name', NEW.name,
            'elm_course_id', NEW.elm_course_id, 'completion_mode', NEW.completion_mode,
            'sessions_required', NEW.sessions_required, 'active', NEW.active));
END;
CREATE TRIGGER audit_cohorts_upd AFTER UPDATE ON cohorts BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('cohorts.updated', 'cohorts', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'course_id', OLD.course_id, 'name', OLD.name,
                'elm_course_id', OLD.elm_course_id, 'completion_mode', OLD.completion_mode,
                'sessions_required', OLD.sessions_required, 'auto_complete', OLD.auto_complete,
                'excused_counts', OLD.excused_counts, 'facilitator_name', OLD.facilitator_name,
                'facilitator_email', OLD.facilitator_email, 'start_date', OLD.start_date,
                'end_date', OLD.end_date, 'notes', OLD.notes, 'active', OLD.active,
                'updated_at', OLD.updated_at),
            json_object('id', NEW.id, 'course_id', NEW.course_id, 'name', NEW.name,
                'elm_course_id', NEW.elm_course_id, 'completion_mode', NEW.completion_mode,
                'sessions_required', NEW.sessions_required, 'auto_complete', NEW.auto_complete,
                'excused_counts', NEW.excused_counts, 'facilitator_name', NEW.facilitator_name,
                'facilitator_email', NEW.facilitator_email, 'start_date', NEW.start_date,
                'end_date', NEW.end_date, 'notes', NEW.notes, 'active', NEW.active,
                'updated_at', NEW.updated_at)));
END;
CREATE TRIGGER audit_cohorts_del AFTER DELETE ON cohorts BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('cohorts.deleted', 'cohorts', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'course_id', OLD.course_id, 'name', OLD.name,
            'elm_course_id', OLD.elm_course_id, 'active', OLD.active));
END;

-- Audit triggers: cohort_sessions
CREATE TRIGGER audit_cohort_sessions_ins AFTER INSERT ON cohort_sessions BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('cohort_sessions.inserted', 'cohort_sessions', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'cohort_id', NEW.cohort_id, 'name', NEW.name,
            'session_number', NEW.session_number, 'session_date', NEW.session_date,
            'duration_minutes', NEW.duration_minutes, 'location', NEW.location,
            'meeting_link', NEW.meeting_link));
END;
CREATE TRIGGER audit_cohort_sessions_upd AFTER UPDATE ON cohort_sessions BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('cohort_sessions.updated', 'cohort_sessions', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'cohort_id', OLD.cohort_id, 'name', OLD.name,
                'session_number', OLD.session_number, 'session_date', OLD.session_date,
                'duration_minutes', OLD.duration_minutes, 'location', OLD.location,
                'meeting_link', OLD.meeting_link, 'materials', OLD.materials, 'notes', OLD.notes),
            json_object('id', NEW.id, 'cohort_id', NEW.cohort_id, 'name', NEW.name,
                'session_number', NEW.session_number, 'session_date', NEW.session_date,
                'duration_minutes', NEW.duration_minutes, 'location', NEW.location,
                'meeting_link', NEW.meeting_link, 'materials', NEW.materials, 'notes', NEW.notes)));
END;
CREATE TRIGGER audit_cohort_sessions_del AFTER DELETE ON cohort_sessions BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('cohort_sessions.deleted', 'cohort_sessions', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'cohort_id', OLD.cohort_id, 'name', OLD.name,
            'session_number', OLD.session_number, 'session_date', OLD.session_date));
END;

-- Audit triggers: cohort_enrollments
CREATE TRIGGER audit_cohort_enrollments_ins AFTER INSERT ON cohort_enrollments BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('cohort_enrollments.inserted', 'cohort_enrollments', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'cohort_id', NEW.cohort_id, 'learner_guid', NEW.learner_guid,
            'elm_enrolment_id', NEW.elm_enrolment_id, 'status', NEW.status));
END;
CREATE TRIGGER audit_cohort_enrollments_upd AFTER UPDATE ON cohort_enrollments BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('cohort_enrollments.updated', 'cohort_enrollments', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'cohort_id', OLD.cohort_id, 'learner_guid', OLD.learner_guid,
                'elm_enrolment_id', OLD.elm_enrolment_id, 'status', OLD.status, 'updated_at', OLD.updated_at),
            json_object('id', NEW.id, 'cohort_id', NEW.cohort_id, 'learner_guid', NEW.learner_guid,
                'elm_enrolment_id', NEW.elm_enrolment_id, 'status', NEW.status, 'updated_at', NEW.updated_at)));
END;
CREATE TRIGGER audit_cohort_enrollments_del AFTER DELETE ON cohort_enrollments BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('cohort_enrollments.deleted', 'cohort_enrollments', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'cohort_id', OLD.cohort_id, 'learner_guid', OLD.learner_guid,
            'elm_enrolment_id', OLD.elm_enrolment_id, 'status', OLD.status));
END;

-- Audit triggers: session_attendance
CREATE TRIGGER audit_session_attendance_ins AFTER INSERT ON session_attendance BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('session_attendance.inserted', 'session_attendance', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'session_id', NEW.session_id, 'learner_guid', NEW.learner_guid,
            'status', NEW.status, 'marked_by', NEW.marked_by));
END;
CREATE TRIGGER audit_session_attendance_upd AFTER UPDATE ON session_attendance BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('session_attendance.updated', 'session_attendance', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'session_id', OLD.session_id, 'learner_guid', OLD.learner_guid,
                'status', OLD.status, 'marked_by', OLD.marked_by, 'marked_at', OLD.marked_at, 'notes', OLD.notes),
            json_object('id', NEW.id, 'session_id', NEW.session_id, 'learner_guid', NEW.learner_guid,
                'status', NEW.status, 'marked_by', NEW.marked_by, 'marked_at', NEW.marked_at, 'notes', NEW.notes)));
END;
CREATE TRIGGER audit_session_attendance_del AFTER DELETE ON session_attendance BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('session_attendance.deleted', 'session_attendance', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'session_id', OLD.session_id, 'learner_guid', OLD.learner_guid,
            'status', OLD.status, 'marked_by', OLD.marked_by));
END;

-- Audit triggers: cohort_completions
CREATE TRIGGER audit_cohort_completions_ins AFTER INSERT ON cohort_completions BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('cohort_completions.inserted', 'cohort_completions', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'cohort_enrollment_id', NEW.cohort_enrollment_id,
            'completed_at', NEW.completed_at, 'completion_type', NEW.completion_type,
            'completed_by', NEW.completed_by, 'posted_to_elm', NEW.posted_to_elm));
END;
CREATE TRIGGER audit_cohort_completions_upd AFTER UPDATE ON cohort_completions BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('cohort_completions.updated', 'cohort_completions', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'cohort_enrollment_id', OLD.cohort_enrollment_id,
                'completed_at', OLD.completed_at, 'completion_type', OLD.completion_type,
                'completed_by', OLD.completed_by, 'sessions_total', OLD.sessions_total,
                'sessions_attended', OLD.sessions_attended, 'sessions_required', OLD.sessions_required,
                'content_completed_at', OLD.content_completed_at, 'posted_to_elm', OLD.posted_to_elm,
                'posted_at', OLD.posted_at, 'notes', OLD.notes),
            json_object('id', NEW.id, 'cohort_enrollment_id', NEW.cohort_enrollment_id,
                'completed_at', NEW.completed_at, 'completion_type', NEW.completion_type,
                'completed_by', NEW.completed_by, 'sessions_total', NEW.sessions_total,
                'sessions_attended', NEW.sessions_attended, 'sessions_required', NEW.sessions_required,
                'content_completed_at', NEW.content_completed_at, 'posted_to_elm', NEW.posted_to_elm,
                'posted_at', NEW.posted_at, 'notes', NEW.notes)));
END;
CREATE TRIGGER audit_cohort_completions_del AFTER DELETE ON cohort_completions BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('cohort_completions.deleted', 'cohort_completions', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'cohort_enrollment_id', OLD.cohort_enrollment_id,
            'completed_at', OLD.completed_at, 'completion_type', OLD.completion_type,
            'posted_to_elm', OLD.posted_to_elm));
END;

-- Audit triggers: scorm_data
CREATE TRIGGER audit_scorm_data_ins AFTER INSERT ON scorm_data BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('scorm_data.inserted', 'scorm_data', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'enrollment_id', NEW.enrollment_id,
            'lesson_status', NEW.lesson_status, 'score_raw', NEW.score_raw));
END;
CREATE TRIGGER audit_scorm_data_upd AFTER UPDATE ON scorm_data BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('scorm_data.updated', 'scorm_data', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'enrollment_id', OLD.enrollment_id,
                'lesson_status', OLD.lesson_status, 'lesson_location', OLD.lesson_location,
                'score_raw', OLD.score_raw, 'score_min', OLD.score_min, 'score_max', OLD.score_max,
                'total_time', OLD.total_time, 'suspend_data', OLD.suspend_data,
                'entry', OLD.entry, 'exit_status', OLD.exit_status, 'updated_at', OLD.updated_at),
            json_object('id', NEW.id, 'enrollment_id', NEW.enrollment_id,
                'lesson_status', NEW.lesson_status, 'lesson_location', NEW.lesson_location,
                'score_raw', NEW.score_raw, 'score_min', NEW.score_min, 'score_max', NEW.score_max,
                'total_time', NEW.total_time, 'suspend_data', NEW.suspend_data,
                'entry', NEW.entry, 'exit_status', NEW.exit_status, 'updated_at', NEW.updated_at)));
END;
CREATE TRIGGER audit_scorm_data_del AFTER DELETE ON scorm_data BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('scorm_data.deleted', 'scorm_data', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'enrollment_id', OLD.enrollment_id,
            'lesson_status', OLD.lesson_status, 'score_raw', OLD.score_raw));
END;

-- Audit triggers: facilitators
CREATE TRIGGER audit_facilitators_ins AFTER INSERT ON facilitators BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('facilitators.inserted', 'facilitators', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'learner_guid', NEW.learner_guid, 'cohort_id', NEW.cohort_id,
            'created_by', NEW.created_by));
END;
CREATE TRIGGER audit_facilitators_del AFTER DELETE ON facilitators BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('facilitators.deleted', 'facilitators', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'learner_guid', OLD.learner_guid, 'cohort_id', OLD.cohort_id,
            'created_by', OLD.created_by));
END;

-- =====================================================
-- SESSIONS (database-backed PHP sessions for HA)
-- =====================================================

CREATE TABLE IF NOT EXISTS sessions (
    id TEXT PRIMARY KEY,
    data TEXT NOT NULL DEFAULT '',
    expires_at TEXT NOT NULL,
    updated_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
);

CREATE INDEX IF NOT EXISTS idx_sessions_expires ON sessions(expires_at);

-- =====================================================
-- COURSE SCHEDULING CONFIG
-- =====================================================

-- Normalized frequency lookup. recurrence_pattern must match a value
-- supported by generateRecurrenceDates() in includes/scheduling_service.php
-- so course-level auto-scheduling can expand classes using it.
CREATE TABLE IF NOT EXISTS scheduling_frequencies (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    slug TEXT NOT NULL UNIQUE,
    label TEXT NOT NULL,
    recurrence_pattern TEXT NOT NULL
        CHECK (recurrence_pattern IN ('daily','weekly','biweekly','monthly')),
    display_order INTEGER NOT NULL DEFAULT 0,
    is_active INTEGER NOT NULL DEFAULT 1,
    description TEXT,
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    updated_at TEXT
);

INSERT INTO scheduling_frequencies (slug, label, recurrence_pattern, display_order, description) VALUES
    ('weekly',   'Weekly',    'weekly',   10, 'Once per week on the same weekday'),
    ('biweekly', 'Bi-weekly', 'biweekly', 20, 'Every other week on the same weekday'),
    ('monthly',  'Monthly',   'monthly',  30, 'Same week-of-month and weekday each month');

-- Scheduling-specific metadata for courses (1:1 with courses).
-- Captures operational knowledge about how each course is scheduled:
-- frequency, webinar platform, tech support, signup.
-- The "who schedules" role is stored in courses_people with role='Scheduler'.
CREATE TABLE IF NOT EXISTS course_scheduling_config (
    course_id TEXT PRIMARY KEY,
    frequency_id INTEGER,
    webinar_platform TEXT,
    tech_support TEXT,
    facilitator_signup TEXT,
    updated_at TEXT,
    FOREIGN KEY (course_id) REFERENCES courses(course_id),
    FOREIGN KEY (frequency_id) REFERENCES scheduling_frequencies(id)
);

-- Historical scheduling notes for a course (parallel to courses_notes).
CREATE TABLE IF NOT EXISTS course_scheduling_notes (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    course_id TEXT NOT NULL,
    note TEXT NOT NULL,
    created_by_id INTEGER NOT NULL REFERENCES people(id),
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    updated_at TEXT,
    FOREIGN KEY (course_id) REFERENCES courses(course_id)
);
CREATE INDEX IF NOT EXISTS idx_course_scheduling_notes_course_id ON course_scheduling_notes(course_id);
CREATE INDEX IF NOT EXISTS idx_course_scheduling_notes_created_by_id ON course_scheduling_notes(created_by_id);

-- Audit triggers: scheduling_frequencies
CREATE TRIGGER audit_scheduling_frequencies_ins AFTER INSERT ON scheduling_frequencies BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('scheduling_frequencies.inserted', 'scheduling_frequencies', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'slug', NEW.slug, 'label', NEW.label,
            'recurrence_pattern', NEW.recurrence_pattern, 'display_order', NEW.display_order,
            'is_active', NEW.is_active, 'description', NEW.description));
END;
CREATE TRIGGER audit_scheduling_frequencies_upd AFTER UPDATE ON scheduling_frequencies BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('scheduling_frequencies.updated', 'scheduling_frequencies', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'slug', OLD.slug, 'label', OLD.label,
                'recurrence_pattern', OLD.recurrence_pattern, 'display_order', OLD.display_order,
                'is_active', OLD.is_active, 'description', OLD.description),
            json_object('id', NEW.id, 'slug', NEW.slug, 'label', NEW.label,
                'recurrence_pattern', NEW.recurrence_pattern, 'display_order', NEW.display_order,
                'is_active', NEW.is_active, 'description', NEW.description)));
END;
CREATE TRIGGER audit_scheduling_frequencies_del AFTER DELETE ON scheduling_frequencies BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('scheduling_frequencies.deleted', 'scheduling_frequencies', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'slug', OLD.slug, 'label', OLD.label,
            'recurrence_pattern', OLD.recurrence_pattern));
END;

-- Audit triggers: course_scheduling_config
CREATE TRIGGER audit_course_scheduling_config_ins AFTER INSERT ON course_scheduling_config BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('course_scheduling_config.inserted', 'course_scheduling_config', NEW.course_id, 'insert', audit_actor(), audit_ip(),
        json_object('course_id', NEW.course_id,
            'frequency_id', NEW.frequency_id, 'webinar_platform', NEW.webinar_platform,
            'tech_support', NEW.tech_support, 'facilitator_signup', NEW.facilitator_signup,
            'updated_at', NEW.updated_at));
END;
CREATE TRIGGER audit_course_scheduling_config_upd AFTER UPDATE ON course_scheduling_config BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('course_scheduling_config.updated', 'course_scheduling_config', NEW.course_id, 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('course_id', OLD.course_id,
                'frequency_id', OLD.frequency_id, 'webinar_platform', OLD.webinar_platform,
                'tech_support', OLD.tech_support, 'facilitator_signup', OLD.facilitator_signup,
                'updated_at', OLD.updated_at),
            json_object('course_id', NEW.course_id,
                'frequency_id', NEW.frequency_id, 'webinar_platform', NEW.webinar_platform,
                'tech_support', NEW.tech_support, 'facilitator_signup', NEW.facilitator_signup,
                'updated_at', NEW.updated_at)));
END;
CREATE TRIGGER audit_course_scheduling_config_del AFTER DELETE ON course_scheduling_config BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('course_scheduling_config.deleted', 'course_scheduling_config', OLD.course_id, 'delete', audit_actor(), audit_ip(),
        json_object('course_id', OLD.course_id,
            'frequency_id', OLD.frequency_id, 'webinar_platform', OLD.webinar_platform,
            'tech_support', OLD.tech_support, 'facilitator_signup', OLD.facilitator_signup,
            'updated_at', OLD.updated_at));
END;

-- Audit triggers: course_scheduling_notes
CREATE TRIGGER audit_course_scheduling_notes_ins AFTER INSERT ON course_scheduling_notes BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('course_scheduling_notes.inserted', 'course_scheduling_notes', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'course_id', NEW.course_id, 'note', NEW.note,
            'created_by_id', NEW.created_by_id, 'created_at', NEW.created_at, 'updated_at', NEW.updated_at));
END;
CREATE TRIGGER audit_course_scheduling_notes_upd AFTER UPDATE ON course_scheduling_notes BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('course_scheduling_notes.updated', 'course_scheduling_notes', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'course_id', OLD.course_id, 'note', OLD.note,
                'created_by_id', OLD.created_by_id, 'created_at', OLD.created_at, 'updated_at', OLD.updated_at),
            json_object('id', NEW.id, 'course_id', NEW.course_id, 'note', NEW.note,
                'created_by_id', NEW.created_by_id, 'created_at', NEW.created_at, 'updated_at', NEW.updated_at)));
END;
CREATE TRIGGER audit_course_scheduling_notes_del AFTER DELETE ON course_scheduling_notes BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('course_scheduling_notes.deleted', 'course_scheduling_notes', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'course_id', OLD.course_id, 'note', OLD.note,
            'created_by_id', OLD.created_by_id, 'created_at', OLD.created_at, 'updated_at', OLD.updated_at));
END;

-- =====================================================
-- TENTATIVE CLASS SCHEDULING
-- =====================================================

CREATE TABLE IF NOT EXISTS scheduling_terms (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL,
    start_date TEXT NOT NULL,
    end_date TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'draft' CHECK(status IN ('draft', 'open', 'finalized', 'submitted')),
    notes TEXT,
    created_by_id INTEGER NOT NULL REFERENCES people(id),
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    updated_at TEXT
);
CREATE INDEX IF NOT EXISTS idx_scheduling_terms_created_by_id ON scheduling_terms(created_by_id);

CREATE TABLE IF NOT EXISTS scheduling_classes (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    term_id INTEGER NOT NULL,
    course_id TEXT NOT NULL,
    start_date TEXT NOT NULL,
    start_time TEXT NOT NULL DEFAULT '09:00',
    end_time TEXT NOT NULL DEFAULT '12:00',
    time_slot INTEGER NOT NULL DEFAULT 1,
    delivery_method TEXT,
    dedicated TEXT DEFAULT 'ELM',
    venue_city TEXT,
    webinar_link TEXT,
    platform TEXT,
    min_enroll INTEGER,
    max_enroll INTEGER,
    notes TEXT,
    series_id TEXT,
    created_by TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    updated_at TEXT,
    FOREIGN KEY (term_id) REFERENCES scheduling_terms(id) ON DELETE CASCADE,
    FOREIGN KEY (course_id) REFERENCES courses(course_id)
);
CREATE INDEX IF NOT EXISTS idx_scheduling_classes_term ON scheduling_classes(term_id);
CREATE INDEX IF NOT EXISTS idx_scheduling_classes_series ON scheduling_classes(series_id);
CREATE INDEX IF NOT EXISTS idx_scheduling_classes_date ON scheduling_classes(start_date);

CREATE TABLE IF NOT EXISTS scheduling_assignments (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    scheduling_class_id INTEGER NOT NULL,
    person_id INTEGER NOT NULL REFERENCES people(id),
    role TEXT NOT NULL DEFAULT 'facilitator' CHECK(role IN ('facilitator', 'tech', 'onboard')),
    status TEXT NOT NULL DEFAULT 'pending' CHECK(status IN ('pending', 'confirmed', 'declined')),
    responded_at TEXT,
    response_note TEXT,
    tech_type TEXT CHECK(tech_type IS NULL OR tech_type IN ('full', 'start')),
    tech_hours REAL,
    assigned_by TEXT NOT NULL,
    assigned_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    UNIQUE(scheduling_class_id, person_id, role),
    FOREIGN KEY (scheduling_class_id) REFERENCES scheduling_classes(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_scheduling_assignments_person_id ON scheduling_assignments(person_id);
CREATE INDEX IF NOT EXISTS idx_scheduling_assignments_class ON scheduling_assignments(scheduling_class_id);

-- Audit triggers: scheduling_terms
CREATE TRIGGER audit_scheduling_terms_ins AFTER INSERT ON scheduling_terms BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('scheduling_terms.inserted', 'scheduling_terms', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'name', NEW.name, 'start_date', NEW.start_date,
            'end_date', NEW.end_date, 'status', NEW.status, 'created_by_id', NEW.created_by_id));
END;
CREATE TRIGGER audit_scheduling_terms_upd AFTER UPDATE ON scheduling_terms BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('scheduling_terms.updated', 'scheduling_terms', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'name', OLD.name, 'start_date', OLD.start_date,
                'end_date', OLD.end_date, 'status', OLD.status, 'notes', OLD.notes),
            json_object('id', NEW.id, 'name', NEW.name, 'start_date', NEW.start_date,
                'end_date', NEW.end_date, 'status', NEW.status, 'notes', NEW.notes)));
END;
CREATE TRIGGER audit_scheduling_terms_del AFTER DELETE ON scheduling_terms BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('scheduling_terms.deleted', 'scheduling_terms', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'name', OLD.name, 'status', OLD.status));
END;

-- Audit triggers: scheduling_classes
CREATE TRIGGER audit_scheduling_classes_ins AFTER INSERT ON scheduling_classes BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('scheduling_classes.inserted', 'scheduling_classes', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'term_id', NEW.term_id, 'course_id', NEW.course_id,
            'start_date', NEW.start_date, 'start_time', NEW.start_time, 'end_time', NEW.end_time,
            'time_slot', NEW.time_slot, 'delivery_method', NEW.delivery_method,
            'dedicated', NEW.dedicated, 'venue_city', NEW.venue_city,
            'webinar_link', NEW.webinar_link, 'platform', NEW.platform,
            'min_enroll', NEW.min_enroll, 'max_enroll', NEW.max_enroll,
            'notes', NEW.notes, 'series_id', NEW.series_id,
            'created_by', NEW.created_by, 'created_at', NEW.created_at, 'updated_at', NEW.updated_at));
END;
CREATE TRIGGER audit_scheduling_classes_upd AFTER UPDATE ON scheduling_classes BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('scheduling_classes.updated', 'scheduling_classes', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'term_id', OLD.term_id, 'course_id', OLD.course_id,
                'start_date', OLD.start_date, 'start_time', OLD.start_time, 'end_time', OLD.end_time,
                'time_slot', OLD.time_slot, 'delivery_method', OLD.delivery_method,
                'dedicated', OLD.dedicated, 'venue_city', OLD.venue_city,
                'webinar_link', OLD.webinar_link, 'platform', OLD.platform,
                'min_enroll', OLD.min_enroll, 'max_enroll', OLD.max_enroll,
                'notes', OLD.notes, 'series_id', OLD.series_id,
                'created_by', OLD.created_by, 'created_at', OLD.created_at, 'updated_at', OLD.updated_at),
            json_object('id', NEW.id, 'term_id', NEW.term_id, 'course_id', NEW.course_id,
                'start_date', NEW.start_date, 'start_time', NEW.start_time, 'end_time', NEW.end_time,
                'time_slot', NEW.time_slot, 'delivery_method', NEW.delivery_method,
                'dedicated', NEW.dedicated, 'venue_city', NEW.venue_city,
                'webinar_link', NEW.webinar_link, 'platform', NEW.platform,
                'min_enroll', NEW.min_enroll, 'max_enroll', NEW.max_enroll,
                'notes', NEW.notes, 'series_id', NEW.series_id,
                'created_by', NEW.created_by, 'created_at', NEW.created_at, 'updated_at', NEW.updated_at)));
END;
CREATE TRIGGER audit_scheduling_classes_del AFTER DELETE ON scheduling_classes BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('scheduling_classes.deleted', 'scheduling_classes', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'term_id', OLD.term_id, 'course_id', OLD.course_id,
            'start_date', OLD.start_date, 'start_time', OLD.start_time, 'end_time', OLD.end_time,
            'time_slot', OLD.time_slot, 'delivery_method', OLD.delivery_method,
            'dedicated', OLD.dedicated, 'venue_city', OLD.venue_city,
            'webinar_link', OLD.webinar_link, 'platform', OLD.platform,
            'min_enroll', OLD.min_enroll, 'max_enroll', OLD.max_enroll,
            'notes', OLD.notes, 'series_id', OLD.series_id,
            'created_by', OLD.created_by, 'created_at', OLD.created_at, 'updated_at', OLD.updated_at));
END;

-- Audit triggers: scheduling_assignments
CREATE TRIGGER audit_scheduling_assign_ins AFTER INSERT ON scheduling_assignments BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('scheduling_assignments.inserted', 'scheduling_assignments', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'scheduling_class_id', NEW.scheduling_class_id,
            'person_id', NEW.person_id, 'role', NEW.role, 'status', NEW.status,
            'tech_type', NEW.tech_type, 'tech_hours', NEW.tech_hours, 'assigned_by', NEW.assigned_by));
END;
CREATE TRIGGER audit_scheduling_assign_upd AFTER UPDATE ON scheduling_assignments BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('scheduling_assignments.updated', 'scheduling_assignments', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'scheduling_class_id', OLD.scheduling_class_id,
                'person_id', OLD.person_id, 'role', OLD.role, 'status', OLD.status, 'response_note', OLD.response_note,
                'tech_type', OLD.tech_type, 'tech_hours', OLD.tech_hours),
            json_object('id', NEW.id, 'scheduling_class_id', NEW.scheduling_class_id,
                'person_id', NEW.person_id, 'role', NEW.role, 'status', NEW.status, 'response_note', NEW.response_note,
                'tech_type', NEW.tech_type, 'tech_hours', NEW.tech_hours)));
END;
CREATE TRIGGER audit_scheduling_assign_del AFTER DELETE ON scheduling_assignments BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('scheduling_assignments.deleted', 'scheduling_assignments', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'scheduling_class_id', OLD.scheduling_class_id,
            'person_id', OLD.person_id, 'role', OLD.role, 'status', OLD.status,
            'tech_type', OLD.tech_type, 'tech_hours', OLD.tech_hours));
END;

-- =====================================================
-- VACATION / LEAVE CALENDAR
-- =====================================================

CREATE TABLE IF NOT EXISTS leave_types (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    code TEXT NOT NULL UNIQUE,
    name TEXT NOT NULL,
    color TEXT NOT NULL DEFAULT '#0d6efd',
    counts_against_vacation INTEGER NOT NULL DEFAULT 0,
    active INTEGER NOT NULL DEFAULT 1,
    display_order INTEGER NOT NULL DEFAULT 0
);

INSERT INTO leave_types (code, name, color, counts_against_vacation, display_order) VALUES
    ('VAC',    'Vacation',                    '#0d6efd', 1, 1),
    ('EDO',    'EDO / Flex Day',              '#6f42c1', 0, 2),
    ('OTH',    'Other Leave',                 '#6c757d', 0, 3),
    ('SUP',    'Supplemental Leave',          '#fd7e14', 0, 4),
    ('BILL66', 'Bill 66',                     '#e83e8c', 0, 5),
    ('PAR',    'Parental Leave',              '#c2185b', 0, 6),
    ('LWOP',   'Leave Without Pay',           '#495057', 0, 7);

CREATE TABLE IF NOT EXISTS leave_entries (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    person_id INTEGER NOT NULL REFERENCES people(id),
    leave_type_id INTEGER NOT NULL,
    start_date TEXT NOT NULL,
    end_date TEXT NOT NULL,
    start_portion TEXT NOT NULL DEFAULT 'full'
        CHECK(start_portion IN ('full', 'am', 'pm')),
    end_portion TEXT NOT NULL DEFAULT 'full'
        CHECK(end_portion IN ('full', 'am', 'pm')),
    notes TEXT,
    source TEXT NOT NULL DEFAULT 'manual'
        CHECK(source IN ('manual', 'import')),
    created_by_id INTEGER REFERENCES people(id),
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    updated_at TEXT,
    FOREIGN KEY (leave_type_id) REFERENCES leave_types(id)
);
CREATE INDEX IF NOT EXISTS idx_leave_entries_person_id ON leave_entries(person_id);
CREATE INDEX IF NOT EXISTS idx_leave_entries_created_by_id ON leave_entries(created_by_id);
CREATE INDEX IF NOT EXISTS idx_leave_entries_dates ON leave_entries(start_date, end_date);
CREATE INDEX IF NOT EXISTS idx_leave_entries_type ON leave_entries(leave_type_id);

CREATE TABLE IF NOT EXISTS holiday_calendar (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    date TEXT NOT NULL UNIQUE,
    name TEXT NOT NULL,
    active INTEGER NOT NULL DEFAULT 1
);
CREATE INDEX IF NOT EXISTS idx_holiday_calendar_date ON holiday_calendar(date);

-- BC stat holidays 2025-2027
INSERT INTO holiday_calendar (date, name) VALUES
    ('2025-01-01', 'New Year''s Day'),
    ('2025-02-17', 'Family Day'),
    ('2025-04-18', 'Good Friday'),
    ('2025-05-19', 'Victoria Day'),
    ('2025-07-01', 'Canada Day'),
    ('2025-08-04', 'BC Day'),
    ('2025-09-01', 'Labour Day'),
    ('2025-09-30', 'National Day for Truth and Reconciliation'),
    ('2025-10-13', 'Thanksgiving'),
    ('2025-11-11', 'Remembrance Day'),
    ('2025-12-25', 'Christmas Day'),
    ('2025-12-26', 'Boxing Day'),
    ('2026-01-01', 'New Year''s Day'),
    ('2026-02-16', 'Family Day'),
    ('2026-04-03', 'Good Friday'),
    ('2026-05-18', 'Victoria Day'),
    ('2026-07-01', 'Canada Day'),
    ('2026-08-03', 'BC Day'),
    ('2026-09-07', 'Labour Day'),
    ('2026-09-30', 'National Day for Truth and Reconciliation'),
    ('2026-10-12', 'Thanksgiving'),
    ('2026-11-11', 'Remembrance Day'),
    ('2026-12-25', 'Christmas Day'),
    ('2026-12-26', 'Boxing Day'),
    ('2027-01-01', 'New Year''s Day'),
    ('2027-02-15', 'Family Day'),
    ('2027-03-26', 'Good Friday'),
    ('2027-05-24', 'Victoria Day'),
    ('2027-07-01', 'Canada Day'),
    ('2027-08-02', 'BC Day'),
    ('2027-09-06', 'Labour Day'),
    ('2027-09-30', 'National Day for Truth and Reconciliation'),
    ('2027-10-11', 'Thanksgiving'),
    ('2027-11-11', 'Remembrance Day'),
    ('2027-12-25', 'Christmas Day'),
    ('2027-12-26', 'Boxing Day');

-- Audit triggers: leave_types
CREATE TRIGGER audit_leave_types_ins AFTER INSERT ON leave_types BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('leave_types.inserted', 'leave_types', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'code', NEW.code, 'name', NEW.name, 'color', NEW.color,
            'counts_against_vacation', NEW.counts_against_vacation, 'active', NEW.active));
END;
CREATE TRIGGER audit_leave_types_upd AFTER UPDATE ON leave_types BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('leave_types.updated', 'leave_types', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'code', OLD.code, 'name', OLD.name, 'color', OLD.color,
                'counts_against_vacation', OLD.counts_against_vacation, 'active', OLD.active, 'display_order', OLD.display_order),
            json_object('id', NEW.id, 'code', NEW.code, 'name', NEW.name, 'color', NEW.color,
                'counts_against_vacation', NEW.counts_against_vacation, 'active', NEW.active, 'display_order', NEW.display_order)));
END;
CREATE TRIGGER audit_leave_types_del AFTER DELETE ON leave_types BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('leave_types.deleted', 'leave_types', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'code', OLD.code, 'name', OLD.name));
END;

-- Audit triggers: leave_entries
CREATE TRIGGER audit_leave_entries_ins AFTER INSERT ON leave_entries BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('leave_entries.inserted', 'leave_entries', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'person_id', NEW.person_id, 'leave_type_id', NEW.leave_type_id,
            'start_date', NEW.start_date, 'end_date', NEW.end_date,
            'start_portion', NEW.start_portion, 'end_portion', NEW.end_portion,
            'source', NEW.source, 'created_by_id', NEW.created_by_id));
END;
CREATE TRIGGER audit_leave_entries_upd AFTER UPDATE ON leave_entries BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('leave_entries.updated', 'leave_entries', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'person_id', OLD.person_id, 'leave_type_id', OLD.leave_type_id,
                'start_date', OLD.start_date, 'end_date', OLD.end_date,
                'start_portion', OLD.start_portion, 'end_portion', OLD.end_portion,
                'notes', OLD.notes, 'source', OLD.source),
            json_object('id', NEW.id, 'person_id', NEW.person_id, 'leave_type_id', NEW.leave_type_id,
                'start_date', NEW.start_date, 'end_date', NEW.end_date,
                'start_portion', NEW.start_portion, 'end_portion', NEW.end_portion,
                'notes', NEW.notes, 'source', NEW.source)));
END;
CREATE TRIGGER audit_leave_entries_del AFTER DELETE ON leave_entries BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('leave_entries.deleted', 'leave_entries', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'person_id', OLD.person_id, 'leave_type_id', OLD.leave_type_id,
            'start_date', OLD.start_date, 'end_date', OLD.end_date));
END;

-- Audit triggers: holiday_calendar
CREATE TRIGGER audit_holiday_calendar_ins AFTER INSERT ON holiday_calendar BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('holiday_calendar.inserted', 'holiday_calendar', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'date', NEW.date, 'name', NEW.name, 'active', NEW.active));
END;
CREATE TRIGGER audit_holiday_calendar_upd AFTER UPDATE ON holiday_calendar BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('holiday_calendar.updated', 'holiday_calendar', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'date', OLD.date, 'name', OLD.name, 'active', OLD.active),
            json_object('id', NEW.id, 'date', NEW.date, 'name', NEW.name, 'active', NEW.active)));
END;
CREATE TRIGGER audit_holiday_calendar_del AFTER DELETE ON holiday_calendar BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('holiday_calendar.deleted', 'holiday_calendar', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'date', OLD.date, 'name', OLD.name));
END;

-- github_docs (documentation mini-CMS)
-- Content body deliberately excluded from JSON payloads — sha is the
-- canonical pointer to the body in GitHub commit history.
CREATE TRIGGER audit_github_docs_ins AFTER INSERT ON github_docs BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('github_docs.inserted', 'github_docs', NEW.path, 'insert', audit_actor(), audit_ip(),
        json_object('path', NEW.path, 'name', NEW.name, 'directory', NEW.directory,
            'title', NEW.title, 'sha', NEW.sha, 'size', NEW.size));
END;
CREATE TRIGGER audit_github_docs_upd AFTER UPDATE ON github_docs BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('github_docs.updated', 'github_docs', NEW.path, 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('path', OLD.path, 'name', OLD.name, 'directory', OLD.directory,
                'title', OLD.title, 'sha', OLD.sha, 'size', OLD.size),
            json_object('path', NEW.path, 'name', NEW.name, 'directory', NEW.directory,
                'title', NEW.title, 'sha', NEW.sha, 'size', NEW.size)));
END;
CREATE TRIGGER audit_github_docs_del AFTER DELETE ON github_docs BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('github_docs.deleted', 'github_docs', OLD.path, 'delete', audit_actor(), audit_ip(),
        json_object('path', OLD.path, 'name', OLD.name, 'directory', OLD.directory,
            'title', OLD.title, 'sha', OLD.sha, 'size', OLD.size));
END;

-- calendar_tokens — token_hash is a secret and is intentionally OMITTED from
-- every audit payload below.
CREATE TRIGGER audit_calendar_tokens_ins AFTER INSERT ON calendar_tokens BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('calendar_tokens.inserted', 'calendar_tokens', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'person_id', NEW.person_id, 'scope', NEW.scope, 'label', NEW.label, 'expires_at', NEW.expires_at));
END;
CREATE TRIGGER audit_calendar_tokens_upd AFTER UPDATE ON calendar_tokens BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('calendar_tokens.updated', 'calendar_tokens', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'person_id', OLD.person_id, 'scope', OLD.scope, 'label', OLD.label, 'revoked_at', OLD.revoked_at, 'expires_at', OLD.expires_at),
            json_object('id', NEW.id, 'person_id', NEW.person_id, 'scope', NEW.scope, 'label', NEW.label, 'revoked_at', NEW.revoked_at, 'expires_at', NEW.expires_at)));
END;
CREATE TRIGGER audit_calendar_tokens_del AFTER DELETE ON calendar_tokens BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('calendar_tokens.deleted', 'calendar_tokens', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'person_id', OLD.person_id, 'scope', OLD.scope));
END;

-- Delete-safety audit triggers (#272). These tables had INSERT/UPDATE audit
-- coverage or none, but no AFTER DELETE trigger, so a row removed by the
-- super-delete harness (or an FK cascade/teardown) vanished with no audit row.
CREATE TRIGGER audit_course_changes_del AFTER DELETE ON course_changes BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('course_changes.deleted', 'course_changes', CAST(OLD.change_id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('change_id', OLD.change_id, 'sync_id', OLD.sync_id, 'course_id', OLD.course_id,
            'elm_course_id', OLD.elm_course_id, 'course_name', OLD.course_name, 'change_type', OLD.change_type,
            'field_name', OLD.field_name, 'old_value', OLD.old_value, 'new_value', OLD.new_value,
            'change_reason', OLD.change_reason, 'created_at', OLD.created_at));
END;

CREATE TRIGGER audit_partner_aliases_del AFTER DELETE ON partner_aliases BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('partner_aliases.deleted', 'partner_aliases', CAST(OLD.alias AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('alias', OLD.alias, 'partner_id', OLD.partner_id, 'source', OLD.source,
            'notes', OLD.notes, 'created_at', OLD.created_at));
END;

CREATE TRIGGER audit_course_repo_conversion_jobs_del AFTER DELETE ON course_repo_conversion_jobs BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('course_repo_conversion_jobs.deleted', 'course_repo_conversion_jobs', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'course_id', OLD.course_id, 'repo_name', OLD.repo_name,
            'description', OLD.description, 'status', OLD.status, 'message', OLD.message,
            'repo_url', OLD.repo_url, 'requested_by', OLD.requested_by, 'job_type', OLD.job_type,
            'created_at', OLD.created_at, 'started_at', OLD.started_at, 'finished_at', OLD.finished_at));
END;

-- Fixed ten-minute windows for change-request notifications (#481).
CREATE TABLE IF NOT EXISTS change_notification_bundles (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    changeid TEXT NOT NULL,
    recipient_email TEXT NOT NULL COLLATE NOCASE,
    person_id INTEGER,
    window_start INTEGER NOT NULL,
    due_at INTEGER NOT NULL,
    payload_json TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'pending' CHECK(status IN ('pending', 'queued', 'digest', 'skipped')),
    email_queue_id INTEGER,
    digest_item_id INTEGER,
    last_error TEXT,
    UNIQUE(changeid, recipient_email, window_start)
);
CREATE INDEX IF NOT EXISTS idx_change_notification_due ON change_notification_bundles(status, due_at);
CREATE INDEX IF NOT EXISTS idx_change_notification_recipient ON change_notification_bundles(changeid, recipient_email, status, due_at);

INSERT OR IGNORE INTO email_templates
    (slug, event_trigger, name, description, subject, body_html, body_text, recipient_type, from_email)
VALUES ('course-change-updated', 'course.change.updated', 'Course Change Updated',
    'Includes edits in the next request summary.', 'Change request updated: {{course_name}}',
    '<p>The change request for {{course_name}} was updated.</p><p><a href="{{view_url}}">View request</a></p>',
    'The change request for {{course_name}} was updated. View: {{view_url}}',
    'dynamic', 'Corporate.Learning.NoReply@gov.bc.ca');

-- Ministry directory audit trail.
CREATE TRIGGER audit_ministries_ins AFTER INSERT ON ministries BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('ministries.inserted', 'ministries', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('acronym', NEW.acronym, 'name', NEW.name, 'sector', NEW.sector, 'is_active', NEW.is_active));
END;
CREATE TRIGGER audit_ministries_upd AFTER UPDATE ON ministries
WHEN OLD.acronym IS NOT NEW.acronym OR OLD.name IS NOT NEW.name
    OR OLD.sector IS NOT NEW.sector OR OLD.is_active IS NOT NEW.is_active
BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('ministries.updated', 'ministries', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('acronym', OLD.acronym, 'name', OLD.name, 'sector', OLD.sector, 'is_active', OLD.is_active),
            json_object('acronym', NEW.acronym, 'name', NEW.name, 'sector', NEW.sector, 'is_active', NEW.is_active)));
END;
CREATE TRIGGER audit_ministries_del AFTER DELETE ON ministries BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('ministries.deleted', 'ministries', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('acronym', OLD.acronym, 'name', OLD.name, 'sector', OLD.sector, 'is_active', OLD.is_active));
END;
