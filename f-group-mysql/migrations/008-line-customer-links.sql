-- LINE 帳號 ↔ 客戶對應（lib/line-customer.php）。
-- webhook 收到加好友、工作台預留 LINE 訂單或使用「LINE 帳號綁定」時會自動建表；想先手動建立也可以跑這支（已存在會略過）。
-- sender_code 是 LINE userId 的 sha256 前 12 碼（與 line_inbox.sender_code 相同），不保存原始 userId。
CREATE TABLE IF NOT EXISTS line_customer_links (
    sender_code CHAR(12) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    customer_id VARCHAR(24) NOT NULL,
    source ENUM('follow','workbench','broadcast') NOT NULL,
    bind_message_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    confirmed_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_line_customer_links_customer (customer_id),
    CONSTRAINT fk_line_customer_links_customer FOREIGN KEY (customer_id)
        REFERENCES customers (customer_id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 加好友後等待客戶回覆店名（waiting），連續兩次對不到轉人工確認（manual）。
CREATE TABLE IF NOT EXISTS line_customer_pending (
    sender_code CHAR(12) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    status ENUM('waiting','manual') NOT NULL DEFAULT 'waiting',
    attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    last_message_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    last_text VARCHAR(200) NULL,
    started_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
