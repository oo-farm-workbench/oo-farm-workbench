-- 電話錄音／LINE 語音的原始檔存在 MinIO，這裡記物件名稱（voice/line/<message_id>、voice/phone/<source_id>）。
ALTER TABLE phone_inbox ADD COLUMN IF NOT EXISTS audio_key VARCHAR(200) CHARACTER SET ascii NULL;
