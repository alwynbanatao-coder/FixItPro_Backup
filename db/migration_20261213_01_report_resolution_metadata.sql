-- Add durable resolution metadata to complaint and review-report records.
-- Every operation is guarded so the migration can be safely re-run.

SET @report_resolution_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'complaints' AND COLUMN_NAME = 'resolved_by') = 0,
  'ALTER TABLE complaints ADD COLUMN resolved_by INT(11) NULL',
  'DO 0'
);
PREPARE report_resolution_stmt FROM @report_resolution_sql;
EXECUTE report_resolution_stmt;
DEALLOCATE PREPARE report_resolution_stmt;

SET @report_resolution_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'complaints' AND COLUMN_NAME = 'resolved_at') = 0,
  'ALTER TABLE complaints ADD COLUMN resolved_at DATETIME NULL',
  'DO 0'
);
PREPARE report_resolution_stmt FROM @report_resolution_sql;
EXECUTE report_resolution_stmt;
DEALLOCATE PREPARE report_resolution_stmt;

SET @report_resolution_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'complaints' AND COLUMN_NAME = 'resolution_notes') = 0,
  'ALTER TABLE complaints ADD COLUMN resolution_notes TEXT NULL',
  'DO 0'
);
PREPARE report_resolution_stmt FROM @report_resolution_sql;
EXECUTE report_resolution_stmt;
DEALLOCATE PREPARE report_resolution_stmt;

SET @report_resolution_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'review_reports' AND COLUMN_NAME = 'resolved_by') = 0,
  'ALTER TABLE review_reports ADD COLUMN resolved_by INT(11) NULL',
  'DO 0'
);
PREPARE report_resolution_stmt FROM @report_resolution_sql;
EXECUTE report_resolution_stmt;
DEALLOCATE PREPARE report_resolution_stmt;

SET @report_resolution_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'review_reports' AND COLUMN_NAME = 'resolved_at') = 0,
  'ALTER TABLE review_reports ADD COLUMN resolved_at DATETIME NULL',
  'DO 0'
);
PREPARE report_resolution_stmt FROM @report_resolution_sql;
EXECUTE report_resolution_stmt;
DEALLOCATE PREPARE report_resolution_stmt;

SET @report_resolution_sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'review_reports' AND COLUMN_NAME = 'resolution_notes') = 0,
  'ALTER TABLE review_reports ADD COLUMN resolution_notes TEXT NULL',
  'DO 0'
);
PREPARE report_resolution_stmt FROM @report_resolution_sql;
EXECUTE report_resolution_stmt;
DEALLOCATE PREPARE report_resolution_stmt;

SET @report_resolution_sql = IF(
  (SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS
   WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'complaints_ibfk_4') = 0,
  'ALTER TABLE complaints ADD CONSTRAINT complaints_ibfk_4 FOREIGN KEY (resolved_by) REFERENCES users (id) ON DELETE SET NULL',
  'DO 0'
);
PREPARE report_resolution_stmt FROM @report_resolution_sql;
EXECUTE report_resolution_stmt;
DEALLOCATE PREPARE report_resolution_stmt;

SET @report_resolution_sql = IF(
  (SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS
   WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'review_reports_ibfk_3') = 0,
  'ALTER TABLE review_reports ADD CONSTRAINT review_reports_ibfk_3 FOREIGN KEY (resolved_by) REFERENCES users (id) ON DELETE SET NULL',
  'DO 0'
);
PREPARE report_resolution_stmt FROM @report_resolution_sql;
EXECUTE report_resolution_stmt;
DEALLOCATE PREPARE report_resolution_stmt;
