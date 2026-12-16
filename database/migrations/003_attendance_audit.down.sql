-- Destructive: permanently removes all attendance audit history.
-- Back up attendance_db and obtain explicit approval before running this rollback.
USE attendance_db;

DROP TABLE IF EXISTS attendance_audit;
