-- 0021_create_uptime_checks.sql
-- One row per scheduled health check (`php hd status:check`, run from cron
-- every 5 minutes). /status reads the last 90 days from here; the command
-- deletes rows older than 120 days, so the table stays around 35,000 rows.
--
-- status: up, degraded (works, but something needs attention) or down.
-- Nothing secret is stored: timings, a free-disk percentage and a count.
--
-- Idempotent: safe to run again.
-- Rollback (removes the uptime history only; nothing else reads it):
--   DROP TABLE IF EXISTS uptime_checks;

CREATE TABLE IF NOT EXISTS uptime_checks (
  id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  checked_at     DATETIME        NOT NULL COMMENT 'UTC',
  status         VARCHAR(10)     NOT NULL COMMENT 'up, degraded or down',
  web_ok         TINYINT(1)      NULL COMMENT 'NULL when the web check was skipped',
  web_ms         INT UNSIGNED    NULL,
  db_ok          TINYINT(1)      NOT NULL,
  db_ms          INT UNSIGNED    NULL,
  disk_free_pct  DECIMAL(5,2)    NULL,
  email_backlog  INT UNSIGNED    NULL COMMENT 'Emails waiting more than 15 minutes, plus failures in the last 24 hours',
  created_at     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_uptime_checked (checked_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
