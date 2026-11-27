-- MariaDB: run before deploying the PHP changes. Safe to rerun.
ALTER TABLE `file`
  ADD COLUMN IF NOT EXISTS report_errors LONGTEXT NULL,
  ADD COLUMN IF NOT EXISTS report_errors_revision BIGINT UNSIGNED NOT NULL DEFAULT 0;

-- Existing long-running workers may still use the previous write statements.
-- Invalidate their cached report when its source changes, updated writers increment the revision.
CREATE TRIGGER IF NOT EXISTS trg_file_invalidate_report_errors BEFORE UPDATE ON `file`
FOR EACH ROW SET NEW.report_errors = CASE
  WHEN OLD.report_errors IS NOT NULL AND NEW.report_errors_revision = OLD.report_errors_revision
    AND (NOT (BINARY NEW.validation_result <=> BINARY OLD.validation_result)
      OR NOT (BINARY NEW.thongtin_bn <=> BINARY OLD.thongtin_bn)) THEN NULL
  ELSE NEW.report_errors END;

