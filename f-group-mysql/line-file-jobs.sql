-- LINE 圖片／檔案（傳真原件）的保存佇列。webhook 只負責排入佇列並立即回 200，
-- 由 worker（cli/process-line-audio.php，見 cli/line-file-lib.php）向 LINE 下載，存成傳真文件（fax_documents + MinIO）。
-- 需要先套用 migrations/001 的 fax_documents。AI 辨識不會自動執行，要在工作台按「開始 AI 辨識」。
CREATE TABLE IF NOT EXISTS line_file_jobs (
    message_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    kind ENUM('image','file') NOT NULL,
    file_name VARCHAR(255),
    sender_code CHAR(12) CHARACTER SET ascii,
    received_at DATETIME NOT NULL,
    status ENUM('queued','processing','retry','done','failed','unsent') NOT NULL DEFAULT 'queued',
    attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    next_attempt_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    locked_at DATETIME,
    last_error VARCHAR(300),
    fax_id CHAR(24) CHARACTER SET ascii COLLATE ascii_bin,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_line_file_pending (status, next_attempt_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
