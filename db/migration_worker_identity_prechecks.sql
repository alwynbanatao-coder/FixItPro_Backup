-- Apply after migration_worker_identity_evidence.sql. No existing rows are changed.
-- Preliminary findings are advisory; worker_verifications and users.is_verified
-- remain the sole administrator decision and account approval records.
CREATE TABLE IF NOT EXISTS worker_identity_prechecks (
  id INT(11) NOT NULL AUTO_INCREMENT,
  worker_id INT(11) NOT NULL,
  submission_group CHAR(32) NOT NULL,
  status ENUM('pending','processing','ready_for_review','needs_resubmission') NOT NULL DEFAULT 'pending',
  image_quality_results LONGTEXT NULL,
  ocr_results LONGTEXT NULL,
  name_comparison ENUM('not_checked','match','mismatch','inconclusive') NOT NULL DEFAULT 'not_checked',
  possible_duplicate TINYINT(1) NULL,
  authenticity_status ENUM('not_checked','unverified','requires_manual_review') NOT NULL DEFAULT 'not_checked',
  recommendation ENUM('none','review','resubmit') NOT NULL DEFAULT 'none',
  attempt_count INT UNSIGNED NOT NULL DEFAULT 0,
  escalated_at DATETIME NULL,
  escalation_reason VARCHAR(1000) NULL,
  attempt_logs_json LONGTEXT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_worker_identity_precheck_group (worker_id,submission_group),
  CONSTRAINT fk_identity_precheck_worker FOREIGN KEY (worker_id) REFERENCES worker_profiles(id) ON DELETE CASCADE,
  CONSTRAINT chk_identity_quality_json CHECK (image_quality_results IS NULL OR JSON_VALID(image_quality_results)),
  CONSTRAINT chk_identity_ocr_json CHECK (ocr_results IS NULL OR JSON_VALID(ocr_results)),
  CONSTRAINT chk_identity_attempt_logs_json CHECK (attempt_logs_json IS NULL OR JSON_VALID(attempt_logs_json))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS worker_identity_precheck_events (
  id INT(11) NOT NULL AUTO_INCREMENT,
  precheck_id INT(11) NOT NULL,
  old_status VARCHAR(32) NOT NULL,
  new_status VARCHAR(32) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_identity_precheck_events (precheck_id,id),
  CONSTRAINT fk_identity_precheck_event FOREIGN KEY (precheck_id) REFERENCES worker_identity_prechecks(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
