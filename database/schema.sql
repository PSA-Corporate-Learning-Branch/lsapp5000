-- SQLite Database Schema
-- Generated from CSV and JSON files

-- Enable foreign keys
PRAGMA foreign_keys = ON;

-- People table
CREATE TABLE people (
    IDIR TEXT PRIMARY KEY,
    Role TEXT,
    Name TEXT,
    Email TEXT,
    Status TEXT,
    Phone TEXT,
    Title TEXT,
    Super TEXT,
    Director TEXT,
    Pronouns TEXT,
    Colors TEXT,
    iStore TEXT,
    kepler TEXT
);

-- Venues table
CREATE TABLE venues (
    VenueID INTEGER PRIMARY KEY,
    VenueName TEXT,
    ContactName TEXT,
    BusinessPhone TEXT,
    Address TEXT,
    City TEXT,
    StateProvince TEXT,
    ZIPPostal TEXT,
    email TEXT,
    CancellationPolicy TEXT,
    Active TEXT,
    UnionStatus TEXT,
    Region TEXT,
    Votes INTEGER
);

-- Topics lookup table
CREATE TABLE topics (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL UNIQUE,
    slug TEXT,
    display_order INTEGER DEFAULT 0,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
);

-- Populate topics
INSERT INTO topics (id, name, slug, display_order) VALUES
(1, 'Being a Public Service Employee', 'being-a-public-service-employee', 0),
(2, 'Communication and Facilitation', 'communication-and-facilitation', 10),
(3, 'Equity, Diversity and Inclusion', 'equity-diversity-and-inclusion', 20),
(4, 'Ethics and Integrity', 'ethics-and-integrity', 30),
(5, 'Finance and Accounting', 'finance-and-accounting', 40),
(6, 'Health, Safety and Well-Being', 'health-safety-and-well-being', 50),
(8, 'Human Resources Management', 'human-resources-management', 60),
(9, 'IT and Digital', 'it-and-digital', 70),
(10, 'Indigenous Learning', 'indigenous-learning', 80),
(11, 'Information Management', 'information-management', 90),
(12, 'Innovation', 'innovation', 100),
(13, 'Leadership', 'leadership', 110),
(14, 'Policy and Regulation', 'policy-and-regulation', 120),
(15, 'Procurement and Contract Management', 'procurement-and-contract-management', 130),
(16, 'Project Management', 'project-management', 140),
(17, 'Respectful Workplaces', 'respectful-workplaces', 150);

-- Audiences lookup table
CREATE TABLE audiences (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL UNIQUE,
    slug TEXT,
    display_order INTEGER DEFAULT 0,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
);

-- Populate audiences
INSERT INTO audiences (id, name, slug, display_order) VALUES
(1, 'All Employees', 'all-employees', 0),
(2, 'Executive', 'executive', 10),
(4, 'People Leaders', 'people-leaders', 20),
(6, 'Senior Leaders', 'senior-leaders', 30);

-- Delivery Methods lookup table
CREATE TABLE delivery_methods (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL UNIQUE,
    slug TEXT,
    display_order INTEGER DEFAULT 0,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
);

-- Populate delivery methods
INSERT INTO delivery_methods (id, name, slug, display_order) VALUES
(1, 'Blended', 'blended', 0),
(3, 'Classroom', 'classroom', 10),
(4, 'Curated Pathway', 'curated-pathway', 20),
(5, 'Webinar', 'webinar', 30),
(6, 'eLearning', 'elearning', 40);

-- Courses table
CREATE TABLE courses (
    CourseID TEXT PRIMARY KEY,
    Status TEXT,
    CourseName TEXT,
    CourseShort TEXT,
    ItemCode TEXT,
    ClassTimes TEXT,
    ClassDays TEXT,
    ELM TEXT,
    PreWork TEXT,
    PostWork TEXT,
    CourseOwner TEXT,
    MinMax TEXT,
    CourseNotes TEXT,
    Requested TEXT,
    RequestedBy TEXT,
    EffectiveDate TEXT,
    CourseDescription TEXT,
    CourseAbstract TEXT,
    Prerequisites TEXT,
    Keywords TEXT,
    Category TEXT,
    Method TEXT,
    elearning TEXT,
    WeShip TEXT,
    ProjectNumber TEXT,
    Responsibility TEXT,
    ServiceLine TEXT,
    STOB TEXT,
    MinEnroll INTEGER,
    MaxEnroll INTEGER,
    StartTime TEXT,
    EndTime TEXT,
    Color TEXT,
    Featured TEXT,
    Developer TEXT,
    EvaluationsLink TEXT,
    LearningHubPartner INTEGER,
    Alchemer TEXT,
    Topics TEXT,
    Audience TEXT,
    topic_id INTEGER,
    audience_id INTEGER,
    delivery_method_id INTEGER,
    Levels TEXT,
    Reporting TEXT,
    PathLAN TEXT,
    PathStaging TEXT,
    PathLive TEXT,
    PathNIK TEXT,
    PathTeams TEXT,
    isMoodle TEXT,
    TaxProcessed TEXT,
    TaxProcessedBy TEXT,
    ELMCourseID TEXT,
    Modified TEXT,
    Platform TEXT,
    HUBInclude TEXT,
    RegistrationLink TEXT,
    CourseNameSlug TEXT,
    HubExpirationDate TEXT,
    OpenAccessOptin TEXT,
    HubIncludeSync TEXT,
    HubIncludePersist TEXT,
    HubPersistMessage TEXT,
    HubIncludePersistState TEXT,
    FOREIGN KEY (LearningHubPartner) REFERENCES partners(id),
    FOREIGN KEY (topic_id) REFERENCES topics(id),
    FOREIGN KEY (audience_id) REFERENCES audiences(id),
    FOREIGN KEY (delivery_method_id) REFERENCES delivery_methods(id)
);

-- Classes table
CREATE TABLE classes (
    ClassID TEXT PRIMARY KEY,
    Status TEXT,
    Requested TEXT,
    RequestedBy TEXT,
    Dedicated TEXT,
    CourseID TEXT,
    CourseName TEXT,
    ItemCode TEXT,
    StartDate TEXT,
    EndDate TEXT,
    Times TEXT,
    MinEnroll INTEGER,
    MaxEnroll INTEGER,
    ShipDate TEXT,
    Facilitating TEXT,
    WebinarLink TEXT,
    WebinarDate TEXT,
    CourseDays TEXT,
    Enrolled INTEGER,
    ReservedSeats INTEGER,
    PendingApproval INTEGER,
    Waitlisted INTEGER,
    Dropped INTEGER,
    VenueID INTEGER,
    VenueName TEXT,
    VenueCity TEXT,
    VenueAddress TEXT,
    VenuePostalCode TEXT,
    VenueContactName TEXT,
    VenuePhone TEXT,
    VenueEmail TEXT,
    VenueAttention TEXT,
    RequestNotes TEXT,
    Shipper TEXT,
    Boxes INTEGER,
    Weight REAL,
    Courier TEXT,
    TrackingOut TEXT,
    TrackingIn TEXT,
    AttendanceReturned TEXT,
    EvaluationsReturned TEXT,
    VenueNotified TEXT,
    Modified TEXT,
    ModifiedBy TEXT,
    Assigned TEXT,
    DeliveryMethod TEXT,
    CourseCategory TEXT,
    Region TEXT,
    CheckedBy TEXT,
    ShippingStatus TEXT,
    PickupIn TEXT,
    avAssigned TEXT,
    venueCost TEXT,
    venueBEO TEXT,
    StartTime TEXT,
    EndTime TEXT,
    CourseColor TEXT,
    FOREIGN KEY (CourseID) REFERENCES courses(CourseID),
    FOREIGN KEY (VenueID) REFERENCES venues(VenueID)
);

-- Classes Changes table
CREATE TABLE classes_changes (
    creqID TEXT PRIMARY KEY,
    ClassID TEXT,
    CourseName TEXT,
    StartDate TEXT,
    City TEXT,
    DateRequested TEXT,
    RequestedBy TEXT,
    Status TEXT,
    CompletedBy TEXT,
    CompletedDate TEXT,
    Request TEXT,
    RequestType TEXT,
    Response TEXT,
    Scheduled TEXT,
    FOREIGN KEY (ClassID) REFERENCES classes(ClassID)
);

-- Classes Notes table
CREATE TABLE classes_notes (
    creqID TEXT PRIMARY KEY,
    ClassID TEXT,
    Date TEXT,
    NotedBy TEXT,
    Note TEXT,
    FOREIGN KEY (ClassID) REFERENCES classes(ClassID)
);

-- Courses People table (junction table)
CREATE TABLE courses_people (
    CourseID TEXT,
    Role TEXT,
    IDIR TEXT,
    Date TEXT,
    PRIMARY KEY (CourseID, IDIR, Role, Date),
    FOREIGN KEY (CourseID) REFERENCES courses(CourseID),
    FOREIGN KEY (IDIR) REFERENCES people(IDIR)
);

-- Partners table (from JSON)
CREATE TABLE partners (
    id INTEGER PRIMARY KEY,
    name TEXT,
    slug TEXT,
    description TEXT,
    link TEXT,
    employee_facing_contact TEXT,
    status TEXT DEFAULT 'active'
);

-- Partner Contacts table (normalized from JSON)
CREATE TABLE partner_contacts (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    partner_id INTEGER,
    idir TEXT,
    email TEXT,
    name TEXT,
    title TEXT,
    role TEXT,
    added_at TEXT,
    FOREIGN KEY (partner_id) REFERENCES partners(id)
);

-- Development Partners table (from CSV)
CREATE TABLE development_partners (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    status TEXT DEFAULT 'active',
    type TEXT DEFAULT 'development',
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
    FOREIGN KEY (course_id) REFERENCES courses(CourseID),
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
    person_id TEXT NOT NULL,
    PRIMARY KEY (function_id, person_id),
    FOREIGN KEY (function_id) REFERENCES functions(id) ON DELETE CASCADE,
    FOREIGN KEY (person_id) REFERENCES people(IDIR)
);

-- Platforms table (from JSON)
CREATE TABLE platforms (
    id TEXT PRIMARY KEY,
    name TEXT,
    description TEXT,
    link TEXT
);


-- Teams table
CREATE TABLE teams (
    id TEXT PRIMARY KEY,
    name TEXT NOT NULL,
    is_branch INTEGER DEFAULT 1,
    sort_order INTEGER DEFAULT 0
);

-- Populate teams
INSERT INTO teams (id, name, is_branch, sort_order) VALUES
('ExecutiveDirector', 'Executive Director', 1, 0),
('Operations', 'Operations & Technology', 1, 10),
('Employees', 'Corp Learning All Employees', 1, 20),
('Leaders', 'Corp Learning People Leaders', 1, 30),
('Governance', 'Planning, Evaluation & Governance', 1, 40),
('Coaching', 'Coaching Services', 1, 50),
('LeadershipDev', 'Leadership Development', 1, 60),
('Internal', 'Internal', 0, 70),
('External', 'External', 0, 80);

-- Create indexes for better performance
CREATE INDEX idx_classes_courseid ON classes(CourseID);
CREATE INDEX idx_classes_venueid ON classes(VenueID);
CREATE INDEX idx_classes_changes_classid ON classes_changes(ClassID);
CREATE INDEX idx_classes_notes_classid ON classes_notes(ClassID);
CREATE INDEX idx_courses_people_courseid ON courses_people(CourseID);
CREATE INDEX idx_courses_people_idir ON courses_people(IDIR);
CREATE INDEX idx_partner_contacts_partner_id ON partner_contacts(partner_id);
CREATE INDEX idx_topics_name ON topics(name);
CREATE INDEX idx_audiences_name ON audiences(name);
CREATE INDEX idx_delivery_methods_name ON delivery_methods(name);
CREATE INDEX idx_people_role ON people(Role);
CREATE INDEX idx_courses_devpartners_course ON courses_development_partners(course_id);
CREATE INDEX idx_courses_devpartners_partner ON courses_development_partners(development_partner_id);
CREATE INDEX idx_functions_people_function ON functions_people(function_id);
CREATE INDEX idx_functions_people_person ON functions_people(person_id);
CREATE INDEX idx_courses_topic_id ON courses(topic_id);
CREATE INDEX idx_courses_audience_id ON courses(audience_id);
CREATE INDEX idx_courses_delivery_method_id ON courses(delivery_method_id);

-- FTS5 Virtual Table for Full-Text Search
CREATE VIRTUAL TABLE courses_fts USING fts5(
    CourseID UNINDEXED,
    CourseName,
    CourseShort,
    CourseDescription,
    CourseAbstract,
    Topics,
    Audience,
    Keywords,
    Prerequisites,
    content='courses',
    content_rowid='rowid'
);

-- FTS Triggers to keep the FTS table in sync
CREATE TRIGGER courses_fts_insert AFTER INSERT ON courses BEGIN
    INSERT INTO courses_fts(CourseID, CourseName, CourseShort, CourseDescription, CourseAbstract, Topics, Audience, Keywords, Prerequisites)
    VALUES (new.CourseID, new.CourseName, new.CourseShort, new.CourseDescription, new.CourseAbstract, new.Topics, new.Audience, new.Keywords, new.Prerequisites);
END;

CREATE TRIGGER courses_fts_update AFTER UPDATE ON courses BEGIN
    UPDATE courses_fts SET
        CourseID = new.CourseID,
        CourseName = new.CourseName,
        CourseShort = new.CourseShort,
        CourseDescription = new.CourseDescription,
        CourseAbstract = new.CourseAbstract,
        Topics = new.Topics,
        Audience = new.Audience,
        Keywords = new.Keywords,
        Prerequisites = new.Prerequisites
    WHERE CourseID = old.CourseID;
END;

CREATE TRIGGER courses_fts_delete AFTER DELETE ON courses BEGIN
    DELETE FROM courses_fts WHERE CourseID = old.CourseID;
END;

-- =====================================================
-- COURSE CHANGE REQUEST SYSTEM TABLES
-- =====================================================

-- Main change requests table
CREATE TABLE IF NOT EXISTS courses_changes (
    changeid TEXT PRIMARY KEY,
    courseid TEXT NOT NULL,
    category TEXT NOT NULL,
    description TEXT,
    scope TEXT CHECK(scope IN ('Minor', 'Moderate', 'Major')),
    urgent INTEGER DEFAULT 0,
    progress TEXT DEFAULT 'Not Started',
    approval_status TEXT,
    assign_to TEXT,
    crm_ticket_reference TEXT,
    date_created INTEGER DEFAULT (strftime('%s', 'now')),
    date_modified INTEGER DEFAULT (strftime('%s', 'now')),
    created_by TEXT,
    modified_by TEXT,
    FOREIGN KEY (courseid) REFERENCES courses(CourseID)
);

-- Categories for change requests
CREATE TABLE IF NOT EXISTS courses_changes_categories (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    category TEXT NOT NULL UNIQUE,
    guidance TEXT,
    active INTEGER DEFAULT 1,
    sort_order INTEGER DEFAULT 0
);

-- Categories are imported from legacy-data/course-change-guidance.json during setup

-- Comments/notes for change requests
CREATE TABLE IF NOT EXISTS courses_changes_comments (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    changeid TEXT NOT NULL,
    comment TEXT NOT NULL,
    created_by TEXT,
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
    changed_by TEXT,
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
    uploaded_by TEXT,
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

-- Sync logging tables -----------------------------------------------------

CREATE TABLE IF NOT EXISTS sync_runs (
    sync_id INTEGER PRIMARY KEY AUTOINCREMENT,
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
    error_message TEXT,
    log_file_path TEXT,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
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
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (sync_id) REFERENCES sync_runs(sync_id),
    FOREIGN KEY (course_id) REFERENCES courses(CourseID)
);

CREATE INDEX IF NOT EXISTS idx_course_changes_course_id ON course_changes(course_id);
CREATE INDEX IF NOT EXISTS idx_course_changes_sync_id ON course_changes(sync_id);
CREATE INDEX IF NOT EXISTS idx_course_changes_created_at ON course_changes(created_at);
CREATE INDEX IF NOT EXISTS idx_sync_runs_started_at ON sync_runs(started_at);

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
    recipient_type TEXT NOT NULL CHECK(recipient_type IN ('function', 'submitter', 'dynamic')),
    recipient_function_id INTEGER,
    from_email TEXT DEFAULT 'LearningHUB.Notification@gov.bc.ca',
    is_active INTEGER DEFAULT 1,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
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
    status TEXT NOT NULL CHECK(status IN ('sent', 'failed', 'skipped')),
    ches_tx_id TEXT,
    error_message TEXT,
    context_json TEXT,
    sent_by TEXT,
    sent_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (template_id) REFERENCES email_templates(id)
);

CREATE INDEX IF NOT EXISTS idx_email_templates_event ON email_templates(event_trigger);
CREATE INDEX IF NOT EXISTS idx_email_templates_slug ON email_templates(slug);
CREATE INDEX IF NOT EXISTS idx_email_log_event ON email_log(event_trigger);
CREATE INDEX IF NOT EXISTS idx_email_log_status ON email_log(status);
CREATE INDEX IF NOT EXISTS idx_email_log_sent_at ON email_log(sent_at);
CREATE INDEX IF NOT EXISTS idx_email_log_template ON email_log(template_id);

-- Seed default email templates
INSERT OR IGNORE INTO email_templates (slug, event_trigger, name, description, subject, body_html, body_text, recipient_type, from_email) VALUES
('partner-request-team-notify', 'partner.requested', 'Partner Request — Team Notification',
 'Notifies the partnership management team when a new partner request is submitted.',
 'New Learning Partner Request: {{partner_name}}',
 '<h2>New Learning Partner Request</h2><p>A new learning partner request has been submitted.</p><p><strong>Partner:</strong> {{partner_name}}</p><p><strong>Contact:</strong> {{contact_name}} ({{contact_email}})</p><p><a href="{{admin_url}}">Review this request</a></p>',
 'New Learning Partner Request\n\nPartner: {{partner_name}}\nContact: {{contact_name}} ({{contact_email}})\n\nReview: {{admin_url}}',
 'function', 'LearningHUB.Notification@gov.bc.ca'),

('partner-request-confirmation', 'partner.requested', 'Partner Request — Submitter Confirmation',
 'Confirms receipt of a partner request to the person who submitted it.',
 'Your Learning Partner Request Has Been Received',
 '<h2>Thank You for Your Request</h2><p>We have received your request to become a Learning Partner for <strong>{{partner_name}}</strong>.</p><p>Our team will review your request and follow up with next steps.</p>',
 'Thank you for your request to become a Learning Partner for {{partner_name}}.\n\nOur team will review your request and follow up with next steps.',
 'submitter', 'LearningHUB.Notification@gov.bc.ca'),

('partner-approved-team-notify', 'partner.approved', 'Partner Approved — Team Notification',
 'Notifies the partnership management team when a partner is approved.',
 'Learning Partner Approved: {{partner_name}}',
 '<h2>Partner Approved</h2><p><strong>{{partner_name}}</strong> has been approved as a Learning Partner by {{approved_by}}.</p><p><a href="{{dashboard_url}}">View partner details</a></p>',
 'Partner Approved: {{partner_name}}\nApproved by: {{approved_by}}\n\nView: {{dashboard_url}}',
 'function', 'LearningHUB.Notification@gov.bc.ca'),

('partner-approved-welcome', 'partner.approved', 'Partner Approved — Welcome Email',
 'Sends a welcome email to the partner contacts after approval.',
 'Welcome to BC Public Service Learning Partners — {{partner_name}}',
 '<h2>Welcome to Learning Partners</h2><p>Congratulations! <strong>{{partner_name}}</strong> has been approved as a BC Public Service Learning Partner.</p><p>You can manage your courses and partnership details through the <a href="{{dashboard_url}}">Partner Dashboard</a>.</p>',
 'Welcome to Learning Partners!\n\n{{partner_name}} has been approved as a BC Public Service Learning Partner.\n\nPartner Dashboard: {{dashboard_url}}',
 'dynamic', 'LearningHUB.Notification@gov.bc.ca');
