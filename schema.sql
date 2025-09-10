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
    FOREIGN KEY (LearningHubPartner) REFERENCES partners(id)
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