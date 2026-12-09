USE opencord;

-- First-party application and bot identities. Bot credentials are stored only as
-- SHA-256 digests in auth_tokens; the plaintext is returned once at creation/reset.
ALTER TABLE users
  ADD COLUMN IF NOT EXISTS bot TINYINT(1) NOT NULL DEFAULT 0;

CREATE TABLE IF NOT EXISTS applications (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  owner_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(100) NOT NULL,
  description VARCHAR(400) NOT NULL DEFAULT '',
  icon VARCHAR(128) NULL,
  bot_user_id BIGINT UNSIGNED NULL,
  flags BIGINT UNSIGNED NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_applications_bot_user (bot_user_id),
  KEY idx_applications_owner (owner_id, id)
) ENGINE=InnoDB;
