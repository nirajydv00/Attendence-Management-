-- Destructive: permanently removes all student requests and faculty assignments.
-- Back up attendance_db and obtain explicit approval before running this rollback.
USE attendance_db;

DROP TABLE IF EXISTS student_requests;
DROP TABLE IF EXISTS faculty_course_assignments;
