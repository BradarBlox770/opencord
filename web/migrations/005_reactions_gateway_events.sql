USE opencord;

ALTER TABLE messages ADD COLUMN IF NOT EXISTS pinned_at TIMESTAMP NULL;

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
