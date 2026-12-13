-- Apply after migration_worker_identity_prechecks.sql.
-- Adds retry-history columns to existing installations; safe to re-run.
SET @identity_schema = DATABASE();

SET @identity_attempt_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = @identity_schema AND TABLE_NAME = 'worker_identity_prechecks' AND COLUMN_NAME = 'attempt_count') = 0,
  'ALTER TABLE worker_identity_prechecks ADD COLUMN attempt_count INT UNSIGNED NOT NULL DEFAULT 0',
  'SELECT 1'
);
PREPARE identity_attempt_stmt FROM @identity_attempt_sql;
EXECUTE identity_attempt_stmt;
DEALLOCATE PREPARE identity_attempt_stmt;

SET @identity_escalated_at_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = @identity_schema AND TABLE_NAME = 'worker_identity_prechecks' AND COLUMN_NAME = 'escalated_at') = 0,
  'ALTER TABLE worker_identity_prechecks ADD COLUMN escalated_at DATETIME NULL',
  'SELECT 1'
);
PREPARE identity_escalated_at_stmt FROM @identity_escalated_at_sql;
EXECUTE identity_escalated_at_stmt;
DEALLOCATE PREPARE identity_escalated_at_stmt;

SET @identity_escalation_reason_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = @identity_schema AND TABLE_NAME = 'worker_identity_prechecks' AND COLUMN_NAME = 'escalation_reason') = 0,
  'ALTER TABLE worker_identity_prechecks ADD COLUMN escalation_reason VARCHAR(1000) NULL',
  'SELECT 1'
);
PREPARE identity_escalation_reason_stmt FROM @identity_escalation_reason_sql;
EXECUTE identity_escalation_reason_stmt;
DEALLOCATE PREPARE identity_escalation_reason_stmt;

SET @identity_attempt_logs_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = @identity_schema AND TABLE_NAME = 'worker_identity_prechecks' AND COLUMN_NAME = 'attempt_logs_json') = 0,
  'ALTER TABLE worker_identity_prechecks ADD COLUMN attempt_logs_json LONGTEXT NULL',
  'SELECT 1'
);
PREPARE identity_attempt_logs_stmt FROM @identity_attempt_logs_sql;
EXECUTE identity_attempt_logs_stmt;
DEALLOCATE PREPARE identity_attempt_logs_stmt;
