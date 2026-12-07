USE opencord;

ALTER TABLE users
  ADD COLUMN IF NOT EXISTS bio TEXT NULL,
  ADD COLUMN IF NOT EXISTS banner VARCHAR(128) NULL,
  ADD COLUMN IF NOT EXISTS accent_color INT UNSIGNED NULL,
  ADD COLUMN IF NOT EXISTS pronouns VARCHAR(40) NULL;

ALTER TABLE guilds
  ADD COLUMN IF NOT EXISTS description TEXT NULL,
  ADD COLUMN IF NOT EXISTS banner VARCHAR(128) NULL,
  ADD COLUMN IF NOT EXISTS splash VARCHAR(128) NULL,
  ADD COLUMN IF NOT EXISTS preferred_locale VARCHAR(16) NOT NULL DEFAULT 'en-US',
  ADD COLUMN IF NOT EXISTS verification_level TINYINT UNSIGNED NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS default_message_notifications TINYINT UNSIGNED NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS explicit_content_filter TINYINT UNSIGNED NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS nsfw_level TINYINT UNSIGNED NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS system_channel_id BIGINT UNSIGNED NULL,
  ADD COLUMN IF NOT EXISTS rules_channel_id BIGINT UNSIGNED NULL,
  ADD COLUMN IF NOT EXISTS public_updates_channel_id BIGINT UNSIGNED NULL,
  ADD COLUMN IF NOT EXISTS features_json LONGTEXT NULL;

ALTER TABLE guild_members
  ADD COLUMN IF NOT EXISTS nick VARCHAR(32) NULL;

ALTER TABLE channels
  ADD COLUMN IF NOT EXISTS icon VARCHAR(128) NULL,
  ADD COLUMN IF NOT EXISTS owner_id BIGINT UNSIGNED NULL;

CREATE TABLE IF NOT EXISTS guild_roles (
  id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
  guild_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(100) NOT NULL,
  permissions BIGINT UNSIGNED NOT NULL DEFAULT 0,
  color INT UNSIGNED NOT NULL DEFAULT 0,
  hoist TINYINT(1) NOT NULL DEFAULT 0,
  position INT NOT NULL DEFAULT 0,
  managed TINYINT(1) NOT NULL DEFAULT 0,
  mentionable TINYINT(1) NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_guild_role_name (guild_id, name),
  KEY idx_guild_roles_guild_position (guild_id, position)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS guild_member_roles (
  guild_id BIGINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  role_id BIGINT UNSIGNED NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (guild_id, user_id, role_id),
  KEY idx_guild_member_roles_role (guild_id, role_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS guild_invites (
  code VARCHAR(16) NOT NULL PRIMARY KEY,
  guild_id BIGINT UNSIGNED NOT NULL,
  channel_id BIGINT UNSIGNED NOT NULL,
  inviter_id BIGINT UNSIGNED NOT NULL,
  max_age INT UNSIGNED NOT NULL DEFAULT 86400,
  max_uses INT UNSIGNED NOT NULL DEFAULT 0,
  uses INT UNSIGNED NOT NULL DEFAULT 0,
  temporary TINYINT(1) NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expires_at TIMESTAMP NULL,
  KEY idx_guild_invites_guild (guild_id),
  KEY idx_guild_invites_channel (channel_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS guild_bans (
  guild_id BIGINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  reason VARCHAR(512) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (guild_id, user_id),
  KEY idx_guild_bans_user (user_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS channel_permission_overwrites (
  channel_id BIGINT UNSIGNED NOT NULL,
  target_id BIGINT UNSIGNED NOT NULL,
  target_type TINYINT UNSIGNED NOT NULL,
  allow_permissions BIGINT UNSIGNED NOT NULL DEFAULT 0,
  deny_permissions BIGINT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (channel_id, target_id, target_type),
  KEY idx_channel_overwrites_target (target_type, target_id)
) ENGINE=InnoDB;

INSERT IGNORE INTO guild_roles (id, guild_id, name, permissions, color, hoist, position, managed, mentionable)
SELECT id, id, '@everyone', 3072, 0, 0, 0, 0, 0 FROM guilds;

INSERT IGNORE INTO guild_member_roles (guild_id, user_id, role_id)
SELECT guild_id, user_id, guild_id FROM guild_members;
