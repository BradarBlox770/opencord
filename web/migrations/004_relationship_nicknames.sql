USE opencord;

ALTER TABLE relationships
  ADD COLUMN IF NOT EXISTS nickname VARCHAR(32) NULL;
