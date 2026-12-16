-- Back up attendance_db before applying; MySQL DDL implicitly commits.
USE attendance_db;

ALTER TABLE users
    MODIFY COLUMN role ENUM('admin', 'faculty', 'student')
        NOT NULL DEFAULT 'faculty',
    ADD COLUMN student_id BIGINT UNSIGNED NULL AFTER id,
    ADD COLUMN is_active TINYINT(1) NOT NULL DEFAULT 1 AFTER role,
    ADD UNIQUE KEY uq_users_student_id (student_id),
    ADD CONSTRAINT fk_users_student
        FOREIGN KEY (student_id)
        REFERENCES students (id)
        ON UPDATE CASCADE
        ON DELETE RESTRICT;
