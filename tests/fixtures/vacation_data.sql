-- Vacation/leave test fixtures (loaded after basic_data.sql)

-- Seed teams so the branch-team join works
INSERT OR IGNORE INTO teams (id, name, is_branch, sort_order) VALUES
('Operations', 'Operations & Technology', 1, 10),
('Employees', 'Corp Learning All Employees', 1, 20);

-- Put test users on branch teams and ensure emails
UPDATE people SET Role = 'Operations', Email = 'test1@example.com' WHERE IDIR = 'TEST001';
UPDATE people SET Role = 'Employees', Email = 'test2@example.com' WHERE IDIR = 'TEST002';
UPDATE people SET Role = 'Operations', Email = 'test3@example.com' WHERE IDIR = 'TEST003';

-- Set a flex schedule for TEST002
UPDATE people SET flex_schedule = 'mon-even' WHERE IDIR = 'TEST002';

INSERT INTO holiday_calendar (id, date, name) VALUES
(100, '2026-04-03', 'Good Friday'),
(101, '2026-05-18', 'Victoria Day'),
(102, '2026-07-01', 'Canada Day');

INSERT INTO leave_entries (id, person_idir, person_id, leave_type_id, start_date, end_date, start_portion, end_portion, source, created_by, created_by_id) VALUES
(1, 'TEST001', 1, 1, '2026-04-13', '2026-04-17', 'full', 'full', 'manual', 'TEST001', 1),
(2, 'TEST001', 1, 2, '2026-04-20', '2026-04-20', 'am', 'am', 'manual', 'TEST001', 1),
(3, 'TEST003', 3, 1, '2026-04-15', '2026-04-16', 'full', 'pm', 'manual', 'TEST003', 3);
