-- LINE 語音訊息的轉寫佇列。webhook 只負責排入佇列並立即回 200，
-- 由 cli/process-line-audio.php 下載音檔、轉寫，再把草稿寫入 phone_inbox。
CREATE TABLE IF NOT EXISTS line_audio_jobs (
    message_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    source_id VARCHAR(40) CHARACTER SET ascii NOT NULL UNIQUE,
    sender_code CHAR(12) CHARACTER SET ascii,
    duration_ms INT UNSIGNED,
    received_at DATETIME NOT NULL,
    status ENUM('queued','processing','retry','done','failed','unsent') NOT NULL DEFAULT 'queued',
    attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    next_attempt_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    locked_at DATETIME,
    last_error VARCHAR(300),
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_line_audio_pending (status, next_attempt_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
