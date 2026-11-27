-- MariaDB: run before deploying the updated PHP code. Safe to rerun.
ALTER TABLE `file`
  ADD COLUMN IF NOT EXISTS correction_status TINYINT UNSIGNED NULL DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS error_count INT UNSIGNED NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS warning_count INT UNSIGNED NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS correction_count INT UNSIGNED NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS corrected_at DATETIME NULL,
  ADD COLUMN IF NOT EXISTS previous_error_detail LONGTEXT NULL,
  ADD COLUMN IF NOT EXISTS report_summary LONGTEXT NULL,
  ADD INDEX IF NOT EXISTS idx_file_report_date (update_at, correction_status),
  ADD INDEX IF NOT EXISTS idx_file_report_khoa (id_khoa, update_at, correction_status);

ALTER TABLE file_audit_logs
  ADD COLUMN IF NOT EXISTS old_status TINYINT UNSIGNED NULL,
  ADD COLUMN IF NOT EXISTS new_status TINYINT UNSIGNED NULL,
  ADD COLUMN IF NOT EXISTS old_error_count INT UNSIGNED NULL,
  ADD COLUMN IF NOT EXISTS new_error_count INT UNSIGNED NULL,
  ADD COLUMN IF NOT EXISTS old_warning_count INT UNSIGNED NULL,
  ADD COLUMN IF NOT EXISTS new_warning_count INT UNSIGNED NULL,
  ADD COLUMN IF NOT EXISTS duration_ms INT UNSIGNED NULL,
  ADD INDEX IF NOT EXISTS idx_audit_file_time (file_id, created_at, id);

ALTER TABLE file_history
  ADD INDEX IF NOT EXISTS idx_history_file_time (file_id, replaced_at, id);
