-- Basic test data fixture

INSERT INTO people (id, IDIR, Role, Name, Email, Status, Super, role_level, Title) VALUES
(1, 'TEST001', 'Instructor', 'Test User 1', 'test1@example.com', 'Active', '0', 0, 'Facilitator'),
(2, 'TEST002', 'Admin', 'Test User 2', 'test2@example.com', 'Active', '1', 2, 'Administrator'),
(3, 'TEST003', 'Operations', 'Test User 3', 'test3@example.com', 'Active', '0', 0, 'Operations Lead');

INSERT INTO venues (VenueID, VenueName, City, Active) VALUES
(1, 'Test Venue 1', 'Victoria', 'Active'),
(2, 'Test Venue 2', 'Vancouver', 'Active');

INSERT INTO courses (CourseID, CourseName, Status, CourseDescription, Keywords, topic_id, audience_id) VALUES
('COURSE001', 'Test Course 1', 'Active', 'Test course 1 description about leadership', 'leadership,management', 13, 1),
('COURSE002', 'Test Course 2', 'Active', 'Test course 2 description about safety', 'safety,wellbeing', 6, 4),
('COURSE003', 'Test Course 3', 'Draft', 'Draft course for testing filters', 'draft,testing', NULL, NULL);

INSERT INTO classes (ClassID, CourseID, StartDate, EndDate, VenueID, Status, Enrolled, MaxEnroll) VALUES
('CLASS001', 'COURSE001', '2025-10-01', '2025-10-02', 1, 'Active', 15, 30),
('CLASS002', 'COURSE002', '2025-11-15', '2025-11-15', 2, 'Active', 20, 25),
('CLASS003', 'COURSE001', '2025-10-01', '2025-10-03', 1, 'Active', 10, 20);

INSERT INTO courses_people (CourseID, Role, IDIR, person_id, Date) VALUES
('COURSE001', 'Instructor', 'TEST001', 1, '2025-01-01'),
('COURSE001', 'Developer', 'TEST002', 2, '2025-01-01'),
('COURSE002', 'Instructor', 'TEST001', 1, '2025-02-01');

INSERT INTO development_partners (id, status, type, name, description, url, contact_name, contact_email) VALUES
(1, 'active', 'development', 'Test Dev Partner', 'A test development partner.', 'https://example.com', 'Jane Contact', 'jane@example.com'),
(2, 'inactive', 'consulting', 'Inactive Partner', 'An inactive partner.', NULL, NULL, NULL);

INSERT INTO courses_development_partners (course_id, development_partner_id) VALUES
('COURSE001', 1);

INSERT INTO functions (id, category, name, description) VALUES
(1, 'Facilitation', 'Course Delivery', 'Deliver training sessions'),
(2, 'Facilitation', 'Course Design', 'Design course materials'),
(3, 'Technology', 'LMS Administration', 'Manage learning management systems');

INSERT INTO functions_people (function_id, person_idir, person_id) VALUES
(1, 'TEST001', 1),
(2, 'TEST001', 1),
(3, 'TEST002', 2);
