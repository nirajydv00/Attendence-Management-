-- Back up attendance_db before applying. This migration adds tables only.
USE attendance_db;

CREATE TABLE faculty_course_assignments (
    faculty_user_id BIGINT UNSIGNED NOT NULL,
    course_id BIGINT UNSIGNED NOT NULL,
    assigned_by BIGINT UNSIGNED NOT NULL,
    assigned_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (faculty_user_id, course_id),
    KEY idx_faculty_course_assignments_course (course_id),
    CONSTRAINT fk_faculty_course_assignments_faculty
        FOREIGN KEY (faculty_user_id)
        REFERENCES users (id)
        ON UPDATE CASCADE
        ON DELETE CASCADE,
    CONSTRAINT fk_faculty_course_assignments_course
        FOREIGN KEY (course_id)
        REFERENCES courses (id)
        ON UPDATE CASCADE
        ON DELETE CASCADE,
    CONSTRAINT fk_faculty_course_assignments_assigner
        FOREIGN KEY (assigned_by)
        REFERENCES users (id)
        ON UPDATE CASCADE
        ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE student_requests (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    student_id BIGINT UNSIGNED NOT NULL,
    request_type ENUM('attendance_correction', 'leave', 'academic') NOT NULL,
    course_id BIGINT UNSIGNED NULL,
    attendance_date DATE NULL,
    requested_status ENUM('Present', 'Absent', 'Late', 'Excused') NULL,
    reason TEXT NOT NULL,
    status ENUM('Pending', 'Approved', 'Rejected') NOT NULL DEFAULT 'Pending',
    reviewed_by BIGINT UNSIGNED NULL,
    reviewed_at DATETIME NULL,
    review_notes TEXT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_student_requests_student_created (student_id, created_at),
    KEY idx_student_requests_status_course (status, course_id),
    KEY idx_student_requests_reviewer (reviewed_by),
    CONSTRAINT fk_student_requests_student
        FOREIGN KEY (student_id)
        REFERENCES students (id)
        ON UPDATE CASCADE
        ON DELETE RESTRICT,
    CONSTRAINT fk_student_requests_course
        FOREIGN KEY (course_id)
        REFERENCES courses (id)
        ON UPDATE CASCADE
        ON DELETE RESTRICT,
    CONSTRAINT fk_student_requests_reviewer
        FOREIGN KEY (reviewed_by)
        REFERENCES users (id)
        ON UPDATE CASCADE
        ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
