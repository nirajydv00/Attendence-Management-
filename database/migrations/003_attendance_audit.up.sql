-- Back up attendance_db before applying. This migration adds an audit table only.
-- It is independent of 002_student_portal and does not backfill historical changes.
USE attendance_db;

CREATE TABLE attendance_audit (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    -- Preserve the historical ID after deletion; intentionally has no attendance FK.
    attendance_id BIGINT UNSIGNED NULL,
    student_id BIGINT UNSIGNED NOT NULL,
    course_id BIGINT UNSIGNED NOT NULL,
    attendance_date DATE NOT NULL,
    previous_status ENUM('Present', 'Absent', 'Late', 'Excused') NULL,
    new_status ENUM('Present', 'Absent', 'Late', 'Excused') NULL,
    action_type ENUM('created', 'status_changed', 'updated', 'correction', 'deleted') NOT NULL,
    actor_user_id BIGINT UNSIGNED NOT NULL,
    actor_role ENUM('admin', 'faculty') NOT NULL,
    changed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_attendance_audit_attendance (attendance_id),
    KEY idx_attendance_audit_student_changed (student_id, changed_at),
    KEY idx_attendance_audit_course_changed (course_id, changed_at),
    KEY idx_attendance_audit_action_changed (action_type, changed_at),
    KEY idx_attendance_audit_date (attendance_date),
    KEY idx_attendance_audit_actor_changed (actor_user_id, changed_at),
    CONSTRAINT fk_attendance_audit_student
        FOREIGN KEY (student_id)
        REFERENCES students (id)
        ON UPDATE CASCADE
        ON DELETE RESTRICT,
    CONSTRAINT fk_attendance_audit_course
        FOREIGN KEY (course_id)
        REFERENCES courses (id)
        ON UPDATE CASCADE
        ON DELETE RESTRICT,
    CONSTRAINT fk_attendance_audit_actor
        FOREIGN KEY (actor_user_id)
        REFERENCES users (id)
        ON UPDATE CASCADE
        ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
