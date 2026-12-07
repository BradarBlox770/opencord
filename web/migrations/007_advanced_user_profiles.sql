USE opencord;

ALTER TABLE users
  ADD COLUMN IF NOT EXISTS theme_colors_json LONGTEXT NULL,
  ADD COLUMN IF NOT EXISTS profile_effect_json LONGTEXT NULL,
  ADD COLUMN IF NOT EXISTS profile_frame_json LONGTEXT NULL,
  ADD COLUMN IF NOT EXISTS avatar_decoration_json LONGTEXT NULL,
  ADD COLUMN IF NOT EXISTS display_name_styles_json LONGTEXT NULL,
  ADD COLUMN IF NOT EXISTS custom_typing_indicator_style_json LONGTEXT NULL,
  ADD COLUMN IF NOT EXISTS primary_guild_id BIGINT UNSIGNED NULL;
