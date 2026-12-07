USE opencord;

-- Forum / media channel tag metadata and thread-applied tags.
ALTER TABLE message_attachments
  ADD COLUMN IF NOT EXISTS object_key VARCHAR(768) NULL;

ALTER TABLE channels
  ADD COLUMN IF NOT EXISTS bitrate INT UNSIGNED NULL,
  ADD COLUMN IF NOT EXISTS user_limit SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS rtc_region VARCHAR(64) NULL,
  ADD COLUMN IF NOT EXISTS video_quality_mode TINYINT UNSIGNED NULL,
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


-- Voice-channel metadata is persisted so REQUEST_CHANNEL_INFO can answer
-- from the same source of truth used by the REST API.
ALTER TABLE channels
  ADD COLUMN IF NOT EXISTS voice_status VARCHAR(500) NULL,
  ADD COLUMN IF NOT EXISTS voice_start_time DATETIME NULL;
