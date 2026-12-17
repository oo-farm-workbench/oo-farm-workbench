-- 既有資料庫只加欄位，不填入示範價。支援 MySQL 8 及 MariaDB 11。
SET @add_unit_price = IF(
    EXISTS (
        SELECT 1 FROM information_schema.columns
        WHERE table_schema = DATABASE() AND table_name = 'products' AND column_name = 'unit_price'
    ),
    'SELECT 1',
    'ALTER TABLE products ADD COLUMN unit_price DECIMAL(12,2) NULL DEFAULT NULL
        COMMENT ''新台幣售價：固定包裝按訂購單位，實秤按公斤；NULL 表示未定價''
        CHECK (unit_price >= 0)'
);
PREPARE add_unit_price FROM @add_unit_price;
EXECUTE add_unit_price;
DEALLOCATE PREPARE add_unit_price;
