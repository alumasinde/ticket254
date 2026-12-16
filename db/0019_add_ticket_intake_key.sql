-- 0019_add_ticket_intake_key.sql
-- Lets a public request form or API client retry a submission safely.
-- The client sends a random key; we store its SHA-256 here, and a second
-- submit with the same key and email returns the first ticket instead of
-- creating a duplicate. NULL for staff-created tickets and old clients;
-- a UNIQUE key allows many NULLs.
--
-- Idempotent: safe to run again.
-- Rollback (only if no code depends on it any more):
--   ALTER TABLE tickets DROP INDEX IF EXISTS uq_tickets_intake_key,
--                       DROP COLUMN IF EXISTS intake_key;

ALTER TABLE tickets
  ADD COLUMN IF NOT EXISTS intake_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL AFTER source;

ALTER TABLE tickets
  ADD UNIQUE KEY IF NOT EXISTS uq_tickets_intake_key (tenant_id, intake_key);
