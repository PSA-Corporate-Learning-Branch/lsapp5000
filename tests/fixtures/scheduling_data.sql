-- Scheduling test fixtures (loaded after basic_data.sql)

INSERT INTO scheduling_terms (id, name, start_date, end_date, status, created_by, created_by_id) VALUES
(1, 'Test Term Q3 2026', '2026-05-01', '2026-08-31', 'draft', 'TEST002', 2),
(2, 'Open Term Q4 2026', '2026-09-01', '2026-12-31', 'open', 'TEST002', 2);

INSERT INTO scheduling_classes (id, term_id, CourseID, start_date, start_time, end_time, time_slot, platform, created_by) VALUES
(1, 1, 'COURSE001', '2026-05-04', '09:00', '12:00', 1, 'Teams', 'TEST002'),
(2, 1, 'COURSE002', '2026-05-04', '13:00', '16:30', 2, 'Zoom', 'TEST002'),
(3, 2, 'COURSE001', '2026-09-07', '09:00', '12:00', 1, 'Teams', 'TEST002');

INSERT INTO scheduling_assignments (id, scheduling_class_id, IDIR, person_id, role, status, assigned_by) VALUES
(1, 1, 'TEST001', 1, 'facilitator', 'pending', 'TEST002'),
(2, 1, 'TEST003', 3, 'facilitator', 'pending', 'TEST002'),
(3, 3, 'TEST001', 1, 'facilitator', 'pending', 'TEST002');
