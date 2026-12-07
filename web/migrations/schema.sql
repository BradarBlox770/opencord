CREATE DATABASE IF NOT EXISTS opencord CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE opencord;

CREATE TABLE IF NOT EXISTS users (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  username VARCHAR(32) NOT NULL,
  global_name VARCHAR(32) NULL,
  email VARCHAR(254) NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  avatar VARCHAR(128) NULL,
  verified TINYINT(1) NOT NULL DEFAULT 0,
  mfa_enabled TINYINT(1) NOT NULL DEFAULT 0,
  flags BIGINT UNSIGNED NOT NULL DEFAULT 0,
  public_flags BIGINT UNSIGNED NOT NULL DEFAULT 0,
  disabled TINYINT(1) NOT NULL DEFAULT 0,
  bio TEXT NULL,
  banner VARCHAR(128) NULL,
  accent_color INT UNSIGNED NULL,
  pronouns VARCHAR(40) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_users_username (username),
  UNIQUE KEY uq_users_email (email)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS ip_bans (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  ip_address VARCHAR(45) NOT NULL UNIQUE,
  reason VARCHAR(255) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS guilds (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(100) NOT NULL,
  icon VARCHAR(128) NULL,
  member_count INT UNSIGNED NOT NULL DEFAULT 1,
  owner_id BIGINT UNSIGNED NOT NULL,
  description TEXT NULL,
  banner VARCHAR(128) NULL,
  splash VARCHAR(128) NULL,
  preferred_locale VARCHAR(16) NOT NULL DEFAULT 'en-US',
  verification_level TINYINT UNSIGNED NOT NULL DEFAULT 0,
  default_message_notifications TINYINT UNSIGNED NOT NULL DEFAULT 0,
  explicit_content_filter TINYINT UNSIGNED NOT NULL DEFAULT 0,
  nsfw_level TINYINT UNSIGNED NOT NULL DEFAULT 0,
  system_channel_id BIGINT UNSIGNED NULL,
  rules_channel_id BIGINT UNSIGNED NULL,
  public_updates_channel_id BIGINT UNSIGNED NULL,
  features_json LONGTEXT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_guild_owner (owner_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS guild_members (
  guild_id BIGINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  is_owner TINYINT(1) NOT NULL DEFAULT 0,
  permissions BIGINT UNSIGNED NOT NULL DEFAULT 0,
  nick VARCHAR(32) NULL,
  joined_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (guild_id, user_id),
  KEY idx_guild_members_user (user_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS channels (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  guild_id BIGINT UNSIGNED NULL,
  type SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  position INT NOT NULL DEFAULT 0,
  name VARCHAR(100) NOT NULL,
  topic VARCHAR(1024) NULL,
  nsfw TINYINT(1) NOT NULL DEFAULT 0,
  last_message_id BIGINT UNSIGNED NULL,
  rate_limit_per_user INT UNSIGNED NOT NULL DEFAULT 0,
  icon VARCHAR(128) NULL,
  owner_id BIGINT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_channels_guild_position (guild_id, position)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS messages (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  channel_id BIGINT UNSIGNED NOT NULL,
  guild_id BIGINT UNSIGNED NULL,
  author_id BIGINT UNSIGNED NOT NULL,
  content TEXT NOT NULL,
  pinned TINYINT(1) NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  edited_at TIMESTAMP NULL,
  KEY idx_messages_channel_id (channel_id, id),
  KEY idx_messages_author (author_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS auth_tokens (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  token_hash CHAR(64) NOT NULL UNIQUE,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expires_at TIMESTAMP NULL,
  KEY idx_auth_tokens_user (user_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS channel_recipients (
  channel_id BIGINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  hidden TINYINT(1) NOT NULL DEFAULT 0,
  joined_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (channel_id, user_id),
  KEY idx_channel_recipients_user (user_id, channel_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS user_settings (
  user_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
  settings_json LONGTEXT NOT NULL,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS relationships (
  user_id BIGINT UNSIGNED NOT NULL,
  target_id BIGINT UNSIGNED NOT NULL,
  type TINYINT UNSIGNED NOT NULL DEFAULT 1,
  nickname VARCHAR(32) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, target_id),
  KEY idx_relationship_target (target_id, user_id)
) ENGINE=InnoDB;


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
