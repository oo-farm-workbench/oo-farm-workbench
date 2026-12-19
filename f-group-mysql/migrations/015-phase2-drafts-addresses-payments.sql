-- 第二階段：LINE 訂單草稿合併／客戶確認、客戶送貨地址、付款條件、我方收款帳戶、小設定。
-- 也可以不跑：工作台第一次預留、LINE webhook、設定頁儲存時會自動建立（lib/order-drafts.php、lib/customer-master.php）。
CREATE TABLE IF NOT EXISTS customer_addresses (
    address_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    customer_id VARCHAR(24) NOT NULL,
    label VARCHAR(40) NOT NULL DEFAULT '',
    address VARCHAR(255) NOT NULL,
    is_default TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_customer_addresses_customer (customer_id, is_default)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS customer_payment_terms (
    customer_id VARCHAR(24) NOT NULL PRIMARY KEY,
    payment_method VARCHAR(16) NOT NULL DEFAULT 'transfer',
    credit_days SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    closing_day TINYINT UNSIGNED NULL,
    note VARCHAR(200) NOT NULL DEFAULT '',
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS company_bank_accounts (
    account_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    bank_name VARCHAR(60) NOT NULL,
    bank_code VARCHAR(10) NOT NULL DEFAULT '',
    branch VARCHAR(60) NOT NULL DEFAULT '',
    account_name VARCHAR(80) NOT NULL,
    account_no VARCHAR(40) NOT NULL,
    note VARCHAR(200) NOT NULL DEFAULT '',
    is_default TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS app_settings (
    name VARCHAR(40) NOT NULL PRIMARY KEY,
    value VARCHAR(255) NOT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
ALTER TABLE orders ADD COLUMN IF NOT EXISTS delivery_address_id INT UNSIGNED NULL DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS delivery_address VARCHAR(255) NULL DEFAULT NULL;
CREATE TABLE IF NOT EXISTS line_draft_members (
    member_source VARCHAR(40) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    primary_source VARCHAR(40) CHARACTER SET ascii NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_line_draft_members_primary (primary_source)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS line_draft_splits (
    source_id VARCHAR(40) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS line_order_confirmations (
    source_id VARCHAR(40) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    sender_code CHAR(12) CHARACTER SET ascii NULL,
    confirm_message VARCHAR(40) CHARACTER SET ascii NULL,
    confirmed_at DATETIME NOT NULL
) ENGINE=InnoDB;
