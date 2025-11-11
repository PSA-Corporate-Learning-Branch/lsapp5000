-- Basic test data fixture

INSERT INTO people (IDIR, Role, Name, Email, Status) VALUES
('TEST001', 'Instructor', 'Test User 1', 'test1@example.com', 'Active'),
('TEST002', 'Admin', 'Test User 2', 'test2@example.com', 'Active');

INSERT INTO venues (VenueID, VenueName, City, Active) VALUES
(1, 'Test Venue 1', 'Victoria', 'Active'),
(2, 'Test Venue 2', 'Vancouver', 'Active');

INSERT INTO courses (CourseID, CourseName, Status, CourseDescription) VALUES
('COURSE001', 'Test Course 1', 'Active', 'Test course 1 description'),
('COURSE002', 'Test Course 2', 'Active', 'Test course 2 description');

INSERT INTO classes (ClassID, CourseID, StartDate, EndDate, VenueID) VALUES
(1, 'COURSE001', '2025-10-01', '2025-10-02', 1),
(2, 'COURSE002', '2025-11-15', '2025-11-15', 2);