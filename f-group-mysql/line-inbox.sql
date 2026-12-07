CREATE TABLE IF NOT EXISTS line_inbox (
    message_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    source_id VARCHAR(40) NOT NULL UNIQUE,
    sender_code CHAR(12) CHARACTER SET ascii,
    raw_text TEXT,
    received_at DATETIME NOT NULL,
    unsent_at DATETIME,
    INDEX idx_line_inbox_received (received_at, source_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
