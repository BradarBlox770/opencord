USE opencord;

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
