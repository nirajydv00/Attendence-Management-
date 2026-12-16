-- Back up attendance_db before applying.
-- Requires 002_student_portal.up.sql. Missing-attendance approvals also require
-- 003_attendance_audit.up.sql to have been separately authorized and applied.
-- Resolve any duplicate pending tuples before applying:
-- SELECT student_id, request_type, course_id, attendance_date, COUNT(*)
-- FROM student_requests
-- WHERE status = 'Pending'
-- GROUP BY student_id, request_type, course_id, attendance_date
-- HAVING COUNT(*) > 1;
USE attendance_db;

ALTER TABLE student_requests
    MODIFY COLUMN request_type
        ENUM('attendance_correction', 'missing_attendance', 'leave', 'academic')
        NOT NULL,
    ADD COLUMN pending_course_is_null TINYINT UNSIGNED
        GENERATED ALWAYS AS (course_id IS NULL) STORED,
    ADD COLUMN pending_course_key BIGINT UNSIGNED
        GENERATED ALWAYS AS (COALESCE(course_id, 0)) STORED,
    ADD COLUMN pending_date_is_null TINYINT UNSIGNED
        GENERATED ALWAYS AS (attendance_date IS NULL) STORED,
    ADD COLUMN pending_date_key DATE
        GENERATED ALWAYS AS (
            COALESCE(attendance_date, CAST('1000-01-01' AS DATE))
        ) STORED,
    ADD COLUMN pending_request_guard TINYINT UNSIGNED
        GENERATED ALWAYS AS (IF(status = 'Pending', 1, NULL)) STORED,
    ADD UNIQUE KEY uq_student_requests_pending_duplicate (
        student_id,
        request_type,
        pending_course_is_null,
        pending_course_key,
        pending_date_is_null,
        pending_date_key,
        pending_request_guard
    );
