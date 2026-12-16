-- 0022_add_email_verification.sql
-- A workspace made through the public sign-up starts "awaiting verification"
-- until its owner clicks the link we email them. While it waits, its outgoing
-- emails are held (status 'held' in notification_outbox) and it cannot invite
-- teammates. Workspaces made any other way (seeders, platform tools, existing
-- rows) keep the default 0 and are not affected.
--
-- email_verifications holds only the SHA-256 of each link token. A token is
-- single use (used_at) and expires (expires_at). Sending a new link marks the
-- older unused ones used.
--
-- Idempotent: safe to run again.
-- Rollback (only once no code depends on it any more; release held mail first
-- with UPDATE notification_outbox SET status = 'pending' WHERE status = 'held'):
--   DROP TABLE IF EXISTS email_verifications;
--   ALTER TABLE tenants DROP COLUMN IF EXISTS awaiting_verification;

ALTER TABLE tenants
  ADD COLUMN IF NOT EXISTS awaiting_verification TINYINT(1) NOT NULL DEFAULT 0 AFTER status;

CREATE TABLE IF NOT EXISTS email_verifications (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id     BIGINT UNSIGNED NOT NULL,
  tenant_id   BIGINT UNSIGNED NOT NULL,
  email       VARCHAR(254)    NOT NULL,
  token_hash  CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  expires_at  DATETIME        NOT NULL,
  used_at     DATETIME        NULL,
  created_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_email_verifications_token (token_hash),
  KEY idx_email_verifications_user (user_id, tenant_id),
  CONSTRAINT fk_email_verifications_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT fk_email_verifications_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
