-- 群發邀請既有好友綁定客戶（lib/line-broadcast.php，工作台「LINE 帳號綁定」→「群發邀請綁定」）。
-- 第一次群發時會自動建表與升級；想先手動套用也可以跑這支（可重複執行）。需先套用 008-line-customer-links.sql。

-- 每次群發一筆：sending → sent／failed。retry_key 是送給 LINE 的 X-Line-Retry-Key（防重送），
-- request_id 是 LINE 回的 x-line-request-id，error 是翻成中文的失敗原因。
CREATE TABLE IF NOT EXISTS line_broadcasts (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    message TEXT NOT NULL,
    status ENUM('sending','sent','failed') NOT NULL DEFAULT 'sending',
    sent_at DATETIME NOT NULL,
    finished_at DATETIME NULL,
    retry_key CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    request_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    http_status SMALLINT UNSIGNED NULL,
    error VARCHAR(500) NULL,
    INDEX idx_line_broadcasts_status (status, sent_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 群發後回覆店名綁定的帳號記為 source = 'broadcast'（既有 follow／workbench 資料不受影響）。
ALTER TABLE IF EXISTS line_customer_links
    MODIFY source ENUM('follow','workbench','broadcast') NOT NULL;
