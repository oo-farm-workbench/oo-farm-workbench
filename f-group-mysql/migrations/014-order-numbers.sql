-- 對外訂單編號：客戶代碼-接單日YYMMDD-流水號（例 C03-261217-01）。內部 order_id 不變。
-- 也可以不跑這支 SQL：工作台預留／LINE webhook 會自動建立，cli/renumber-orders.php 會建立並補齊所有舊單。
-- 補編號（含舊單）請跑：php /tools/renumber-orders.php --dry-run，確認後去掉 --dry-run（先備份資料庫）。
ALTER TABLE orders ADD COLUMN IF NOT EXISTS order_no VARCHAR(32) NULL DEFAULT NULL AFTER order_id;
CREATE UNIQUE INDEX IF NOT EXISTS uq_orders_order_no ON orders (order_no);
CREATE TABLE IF NOT EXISTS order_number_aliases (
    old_no VARCHAR(64) NOT NULL PRIMARY KEY,
    order_id VARCHAR(40) NOT NULL,
    new_no VARCHAR(32) NOT NULL,
    kind VARCHAR(16) NOT NULL,
    notified TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_order_number_aliases_order (order_id),
    KEY idx_order_number_aliases_new (new_no)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS customer_order_number_sequences (
    customer_id VARCHAR(24) NOT NULL, number_date CHAR(8) NOT NULL, last_number INT NOT NULL,
    PRIMARY KEY (customer_id, number_date)
) ENGINE=InnoDB;
