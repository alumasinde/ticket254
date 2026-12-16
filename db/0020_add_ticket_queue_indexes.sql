-- 0020_add_ticket_queue_indexes.sql
-- Indexes for the queue sorts staff actually use. Measured on 300,000
-- tickets in one workspace (see docs/AUDIT-2026-12-16.md, pass 4):
--   * "Recently updated" (sort=-updated_at) had no index and sorted every
--     ticket in the workspace on each page load.
--   * Status filters combined with sort=-updated_at or sort=due_at (the
--     SLA view) merged two indexes and sorted tens of thousands of rows.
--
-- InnoDB builds secondary indexes online (LOCK=NONE): reads and writes on
-- tickets continue while this runs. Idempotent: safe to run again.
--
-- Rollback (pure performance change, no data):
--   ALTER TABLE tickets
--     DROP INDEX IF EXISTS idx_tickets_updated,
--     DROP INDEX IF EXISTS idx_tickets_status_updated,
--     DROP INDEX IF EXISTS idx_tickets_status_due;

ALTER TABLE tickets
  ADD KEY IF NOT EXISTS idx_tickets_updated (tenant_id, updated_at),
  ADD KEY IF NOT EXISTS idx_tickets_status_updated (tenant_id, status_id, updated_at),
  ADD KEY IF NOT EXISTS idx_tickets_status_due (tenant_id, status_id, due_at);
