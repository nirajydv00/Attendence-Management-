-- Back up attendance_db before applying.
-- Requires 002_student_portal.up.sql and 003_attendance_audit.up.sql.
-- This migration does not alter or backfill existing attendance records.
USE attendance_db;

ALTER TABLE users
    MODIFY COLUMN role ENUM('admin', 'faculty', 'student', 'coordinator')
        NOT NULL DEFAULT 'faculty',
    ADD COLUMN full_name VARCHAR(160) NULL AFTER username,
    ADD COLUMN email VARCHAR(254) NULL AFTER full_name,
    ADD COLUMN phone VARCHAR(30) NULL AFTER email,
    ADD COLUMN department_id INT NULL AFTER phone,
    ADD KEY idx_users_department (department_id),
    ADD CONSTRAINT fk_users_department
        FOREIGN KEY (department_id)
        REFERENCES departments (department_id)
        ON UPDATE CASCADE
        ON DELETE RESTRICT;

ALTER TABLE attendance_audit
    MODIFY COLUMN actor_role ENUM('admin', 'faculty', 'coordinator') NOT NULL,
    ADD COLUMN change_reason TEXT NULL AFTER action_type;

CREATE TABLE faculty_timetable (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    faculty_user_id BIGINT UNSIGNED NOT NULL,
    course_id BIGINT UNSIGNED NOT NULL,
    day_of_week TINYINT UNSIGNED NOT NULL,
    start_time TIME NOT NULL,
    end_time TIME NOT NULL,
    classroom VARCHAR(100) NOT NULL,
    PRIMARY KEY (id),
    KEY idx_faculty_timetable_faculty_day_time
        (faculty_user_id, day_of_week, start_time),
    KEY idx_faculty_timetable_course (course_id),
    CONSTRAINT fk_faculty_timetable_assignment
        FOREIGN KEY (faculty_user_id, course_id)
        REFERENCES faculty_course_assignments (faculty_user_id, course_id)
        ON UPDATE CASCADE
        ON DELETE RESTRICT,
    CONSTRAINT chk_faculty_timetable_day
        CHECK (day_of_week BETWEEN 1 AND 7),
    CONSTRAINT chk_faculty_timetable_time
        CHECK (start_time < end_time)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
