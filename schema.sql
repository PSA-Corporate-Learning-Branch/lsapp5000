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
    employee_facing_contact TEXT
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

-- Platforms table (from JSON)
CREATE TABLE platforms (
    id TEXT PRIMARY KEY,
    name TEXT,
    description TEXT,
    link TEXT
);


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