-- Run only before student accounts are created; otherwise account data is lost.
USE attendance_db;

ALTER TABLE users
    DROP FOREIGN KEY fk_users_student,
    DROP INDEX uq_users_student_id,
    DROP COLUMN student_id,
    DROP COLUMN is_active,
    MODIFY COLUMN role ENUM('admin', 'faculty') NOT NULL DEFAULT 'faculty';
