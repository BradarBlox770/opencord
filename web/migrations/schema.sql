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
  bot TINYINT(1) NOT NULL DEFAULT 0,
  bio TEXT NULL,
  banner VARCHAR(128) NULL,
  accent_color INT UNSIGNED NULL,
  pronouns VARCHAR(40) NULL,
  is_nitro TINYINT(1) NOT NULL DEFAULT 0,
  nitro VARCHAR(16) NULL,
  nitro_since TIMESTAMP NULL,
  status_text VARCHAR(128) NULL,
  status_emoji VARCHAR(64) NULL,
  theme_colors_json LONGTEXT NULL,
  profile_effect_json LONGTEXT NULL,
  profile_frame_json LONGTEXT NULL,
  avatar_decoration_json LONGTEXT NULL,
  display_name_styles_json LONGTEXT NULL,
  custom_typing_indicator_style_json LONGTEXT NULL,
  primary_guild_id BIGINT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_users_username (username),
  UNIQUE KEY uq_users_email (email)
 ) ENGINE=InnoDB;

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
  communication_disabled_until TIMESTAMP NULL,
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
  bitrate INT UNSIGNED NULL,
  user_limit SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  rtc_region VARCHAR(64) NULL,
  video_quality_mode TINYINT UNSIGNED NULL,
  icon VARCHAR(128) NULL,
  owner_id BIGINT UNSIGNED NULL,
  parent_id BIGINT UNSIGNED NULL,
  thread_owner_id BIGINT UNSIGNED NULL,
  archived TINYINT(1) NOT NULL DEFAULT 0,
  locked TINYINT(1) NOT NULL DEFAULT 0,
  invitable TINYINT(1) NOT NULL DEFAULT 1,
  auto_archive_duration SMALLINT UNSIGNED NOT NULL DEFAULT 1440,
  archived_at TIMESTAMP NULL,
  voice_status VARCHAR(500) NULL,
  voice_start_time DATETIME NULL,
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
  pinned_at TIMESTAMP NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  edited_at TIMESTAMP NULL,
  webhook_id BIGINT UNSIGNED NULL,
  webhook_username VARCHAR(80) NULL,
  webhook_avatar TEXT NULL,
  embeds_json LONGTEXT NULL,
  components_json LONGTEXT NULL,
  flags BIGINT UNSIGNED NOT NULL DEFAULT 0,
  message_type TINYINT UNSIGNED NOT NULL DEFAULT 0,
  message_reference_json LONGTEXT NULL,
  sticker_items_json LONGTEXT NULL,
  allowed_mentions_json LONGTEXT NULL,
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


CREATE TABLE IF NOT EXISTS message_reactions (
  message_id BIGINT UNSIGNED NOT NULL,
  channel_id BIGINT UNSIGNED NOT NULL,
  guild_id BIGINT UNSIGNED NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  emoji_key VARCHAR(128) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (message_id, user_id, emoji_key),
  KEY idx_message_reactions_emoji (message_id, emoji_key, user_id),
  KEY idx_message_reactions_channel (channel_id, message_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS gateway_events (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  recipients_json LONGTEXT NOT NULL,
  event_name VARCHAR(64) NOT NULL,
  event_json LONGTEXT NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_gateway_events_created (created_at)
) ENGINE=InnoDB;


-- Extended client resources (keep in sync with migration 006).
ALTER TABLE users ADD COLUMN IF NOT EXISTS is_nitro TINYINT(1) NOT NULL DEFAULT 0, ADD COLUMN IF NOT EXISTS nitro VARCHAR(16) NULL, ADD COLUMN IF NOT EXISTS nitro_since TIMESTAMP NULL, ADD COLUMN IF NOT EXISTS status_text VARCHAR(128) NULL, ADD COLUMN IF NOT EXISTS status_emoji VARCHAR(64) NULL;
ALTER TABLE users ADD COLUMN IF NOT EXISTS theme_colors_json LONGTEXT NULL, ADD COLUMN IF NOT EXISTS profile_effect_json LONGTEXT NULL, ADD COLUMN IF NOT EXISTS profile_frame_json LONGTEXT NULL, ADD COLUMN IF NOT EXISTS avatar_decoration_json LONGTEXT NULL, ADD COLUMN IF NOT EXISTS display_name_styles_json LONGTEXT NULL, ADD COLUMN IF NOT EXISTS custom_typing_indicator_style_json LONGTEXT NULL, ADD COLUMN IF NOT EXISTS primary_guild_id BIGINT UNSIGNED NULL;
ALTER TABLE channels ADD COLUMN IF NOT EXISTS parent_id BIGINT UNSIGNED NULL, ADD COLUMN IF NOT EXISTS thread_owner_id BIGINT UNSIGNED NULL, ADD COLUMN IF NOT EXISTS archived TINYINT(1) NOT NULL DEFAULT 0, ADD COLUMN IF NOT EXISTS locked TINYINT(1) NOT NULL DEFAULT 0, ADD COLUMN IF NOT EXISTS invitable TINYINT(1) NOT NULL DEFAULT 1, ADD COLUMN IF NOT EXISTS auto_archive_duration SMALLINT UNSIGNED NOT NULL DEFAULT 1440, ADD COLUMN IF NOT EXISTS archived_at TIMESTAMP NULL;
ALTER TABLE guild_members ADD COLUMN IF NOT EXISTS communication_disabled_until TIMESTAMP NULL;
ALTER TABLE messages ADD COLUMN IF NOT EXISTS webhook_id BIGINT UNSIGNED NULL, ADD COLUMN IF NOT EXISTS webhook_username VARCHAR(80) NULL, ADD COLUMN IF NOT EXISTS webhook_avatar TEXT NULL, ADD COLUMN IF NOT EXISTS embeds_json LONGTEXT NULL, ADD COLUMN IF NOT EXISTS components_json LONGTEXT NULL, ADD COLUMN IF NOT EXISTS flags BIGINT UNSIGNED NOT NULL DEFAULT 0, ADD COLUMN IF NOT EXISTS message_type TINYINT UNSIGNED NOT NULL DEFAULT 0, ADD COLUMN IF NOT EXISTS message_reference_json LONGTEXT NULL, ADD COLUMN IF NOT EXISTS sticker_items_json LONGTEXT NULL, ADD COLUMN IF NOT EXISTS allowed_mentions_json LONGTEXT NULL;
CREATE TABLE IF NOT EXISTS user_notes (
  user_id BIGINT UNSIGNED NOT NULL,
  target_id BIGINT UNSIGNED NOT NULL,
  note VARCHAR(256) NOT NULL DEFAULT '',
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, target_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS channel_read_states (
  user_id BIGINT UNSIGNED NOT NULL,
  channel_id BIGINT UNSIGNED NOT NULL,
  last_message_id BIGINT UNSIGNED NULL,
  mention_count INT UNSIGNED NOT NULL DEFAULT 0,
  last_pin_timestamp TIMESTAMP NULL,
  PRIMARY KEY (user_id, channel_id),
  KEY idx_read_states_user (user_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS message_attachments (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  message_id BIGINT UNSIGNED NOT NULL,
  filename VARCHAR(255) NOT NULL,
  description VARCHAR(1024) NULL,
  content_type VARCHAR(128) NULL,
  size BIGINT UNSIGNED NOT NULL DEFAULT 0,
  url TEXT NOT NULL,
  proxy_url TEXT NOT NULL,
  width INT UNSIGNED NULL,
  height INT UNSIGNED NULL,
  object_key VARCHAR(768) NULL,
  KEY idx_attachments_message (message_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS pending_uploads (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  channel_id BIGINT UNSIGNED NOT NULL,
  client_id VARCHAR(16) NOT NULL,
  object_key VARCHAR(768) NOT NULL,
  filename VARCHAR(255) NOT NULL,
  content_type VARCHAR(128) NOT NULL,
  file_size BIGINT UNSIGNED NOT NULL,
  public_url TEXT NOT NULL,
  expires_at DATETIME NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_pending_upload_key (object_key(191)),
  KEY idx_pending_upload_owner (user_id, channel_id, expires_at)
) ENGINE=InnoDB;


CREATE TABLE IF NOT EXISTS scheduled_events (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  guild_id BIGINT UNSIGNED NOT NULL,
  channel_id BIGINT UNSIGNED NULL,
  creator_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(100) NOT NULL,
  description VARCHAR(1000) NULL,
  image VARCHAR(128) NULL,
  scheduled_start_time DATETIME NOT NULL,
  scheduled_end_time DATETIME NULL,
  privacy_level TINYINT UNSIGNED NOT NULL DEFAULT 2,
  status TINYINT UNSIGNED NOT NULL DEFAULT 1,
  entity_type TINYINT UNSIGNED NOT NULL DEFAULT 3,
  entity_id BIGINT UNSIGNED NULL,
  entity_metadata_json LONGTEXT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_events_guild_time (guild_id, scheduled_start_time)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS scheduled_event_users (
  event_id BIGINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (event_id, user_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS guild_emojis (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  guild_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(32) NOT NULL,
  image_hash VARCHAR(128) NULL,
  animated TINYINT(1) NOT NULL DEFAULT 0,
  creator_id BIGINT UNSIGNED NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_emojis_guild (guild_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS guild_stickers (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  guild_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(30) NOT NULL,
  description VARCHAR(100) NULL,
  tags VARCHAR(200) NOT NULL DEFAULT '',
  asset_hash VARCHAR(128) NULL,
  asset_ext VARCHAR(8) NULL,
  format_type TINYINT UNSIGNED NOT NULL DEFAULT 1,
  creator_id BIGINT UNSIGNED NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_stickers_guild (guild_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS guild_webhooks (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  guild_id BIGINT UNSIGNED NULL,
  channel_id BIGINT UNSIGNED NOT NULL,
  creator_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(80) NOT NULL,
  avatar VARCHAR(128) NULL,
  token_hash CHAR(64) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_webhooks_channel (channel_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS guild_audit_logs (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  guild_id BIGINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NULL,
  target_id BIGINT UNSIGNED NULL,
  action_type INT UNSIGNED NOT NULL,
  reason VARCHAR(512) NULL,
  changes_json LONGTEXT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_audit_guild_id (guild_id, id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS guild_auto_moderation_rules (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  guild_id BIGINT UNSIGNED NOT NULL,
  creator_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(100) NOT NULL,
  event_type TINYINT UNSIGNED NOT NULL DEFAULT 1,
  trigger_type TINYINT UNSIGNED NOT NULL DEFAULT 1,
  trigger_metadata_json LONGTEXT NOT NULL,
  actions_json LONGTEXT NOT NULL,
  enabled TINYINT(1) NOT NULL DEFAULT 1,
  exempt_roles_json LONGTEXT NULL,
  exempt_channels_json LONGTEXT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_automod_guild (guild_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS guild_soundboard_sounds (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  guild_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(32) NOT NULL,
  sound_url TEXT NOT NULL,
  sound_hash VARCHAR(128) NULL,
  sound_ext VARCHAR(8) NULL,
  volume DECIMAL(4,3) NOT NULL DEFAULT 1.000,
  emoji_id BIGINT UNSIGNED NULL,
  emoji_name VARCHAR(32) NULL,
  creator_id BIGINT UNSIGNED NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_soundboard_guild (guild_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS thread_members (
  channel_id BIGINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  joined_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  flags INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (channel_id, user_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS message_polls (
  message_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
  question_text VARCHAR(300) NOT NULL,
  answers_json LONGTEXT NOT NULL,
  duration_hours SMALLINT UNSIGNED NOT NULL DEFAULT 24,
  allow_multiselect TINYINT(1) NOT NULL DEFAULT 0,
  layout_type TINYINT UNSIGNED NOT NULL DEFAULT 1,
  expires_at DATETIME NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS message_poll_votes (
  message_id BIGINT UNSIGNED NOT NULL,
  answer_id INT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (message_id, answer_id, user_id),
  KEY idx_poll_votes_answer (message_id, answer_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS guild_onboarding (
  guild_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
  enabled TINYINT(1) NOT NULL DEFAULT 0,
  mode TINYINT UNSIGNED NOT NULL DEFAULT 0,
  default_channel_ids_json LONGTEXT NOT NULL,
  prompts_json LONGTEXT NOT NULL,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS guild_application_commands (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  guild_id BIGINT UNSIGNED NOT NULL,
  application_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(32) NOT NULL,
  description VARCHAR(100) NOT NULL DEFAULT '',
  type TINYINT UNSIGNED NOT NULL DEFAULT 1,
  options_json LONGTEXT NULL,
  default_member_permissions VARCHAR(32) NULL,
  dm_permission TINYINT(1) NOT NULL DEFAULT 1,
  nsfw TINYINT(1) NOT NULL DEFAULT 0,
  version BIGINT UNSIGNED NOT NULL DEFAULT 1,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_guild_command (guild_id, application_id, name, type)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS user_saved_messages (
  user_id BIGINT UNSIGNED NOT NULL,
  message_id BIGINT UNSIGNED NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, message_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS user_scheduled_messages (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  channel_id BIGINT UNSIGNED NOT NULL,
  content TEXT NOT NULL,
  scheduled_at DATETIME NOT NULL,
  status TINYINT UNSIGNED NOT NULL DEFAULT 0,
  create_args_json LONGTEXT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_scheduled_messages_user (user_id, scheduled_at)
) ENGINE=InnoDB;


CREATE TABLE IF NOT EXISTS stage_instances (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  guild_id BIGINT UNSIGNED NOT NULL,
  channel_id BIGINT UNSIGNED NOT NULL UNIQUE,
  topic VARCHAR(120) NOT NULL,
  privacy_level TINYINT UNSIGNED NOT NULL DEFAULT 2,
  discoverable_disabled TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS message_mentions (
  message_id BIGINT UNSIGNED NOT NULL,
  mentioned_user_id BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (message_id, mentioned_user_id),
  KEY idx_mentions_user (mentioned_user_id, message_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS user_mention_dismissals (
  user_id BIGINT UNSIGNED NOT NULL,
  message_id BIGINT UNSIGNED NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, message_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS user_guild_settings (
  user_id BIGINT UNSIGNED NOT NULL,
  guild_id BIGINT UNSIGNED NOT NULL,
  settings_json LONGTEXT NOT NULL,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, guild_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS gateway_voice_states (
  guild_id BIGINT UNSIGNED NOT NULL,
  channel_id BIGINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  session_id VARCHAR(64) NOT NULL,
  self_deaf TINYINT(1) NOT NULL DEFAULT 0,
  self_mute TINYINT(1) NOT NULL DEFAULT 0,
  self_video TINYINT(1) NOT NULL DEFAULT 0,
  self_stream TINYINT(1) NOT NULL DEFAULT 0,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (guild_id, user_id),
  KEY idx_voice_channel (guild_id, channel_id)
) ENGINE=InnoDB;


-- Forum / media channel tag metadata; kept in sync with migration 009.
ALTER TABLE channels
  ADD COLUMN IF NOT EXISTS applied_tags_json LONGTEXT NULL,
  ADD COLUMN IF NOT EXISTS default_auto_archive_duration SMALLINT UNSIGNED NULL,
  ADD COLUMN IF NOT EXISTS default_reaction_emoji_json LONGTEXT NULL,
  ADD COLUMN IF NOT EXISTS default_forum_layout TINYINT UNSIGNED NULL,
  ADD COLUMN IF NOT EXISTS default_sort_order TINYINT UNSIGNED NULL,
  ADD COLUMN IF NOT EXISTS default_tag_setting VARCHAR(16) NOT NULL DEFAULT 'match_some',
  ADD COLUMN IF NOT EXISTS template TEXT NULL,
  ADD COLUMN IF NOT EXISTS flags BIGINT UNSIGNED NOT NULL DEFAULT 0;

CREATE TABLE IF NOT EXISTS channel_forum_tags (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  channel_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(50) NOT NULL,
  moderated TINYINT(1) NOT NULL DEFAULT 0,
  emoji_id BIGINT UNSIGNED NULL,
  emoji_name VARCHAR(64) NULL,
  position SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_channel_forum_tag_name (channel_id, name),
  KEY idx_channel_forum_tags_channel_position (channel_id, position, id)
) ENGINE=InnoDB;
