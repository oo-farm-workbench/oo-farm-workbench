-- 模擬進價（yy 2026-12-20 17:18）：每個商品一筆模擬採購單價＝價目表售價 × 0.6，四捨五入到整數元；進貨入庫的「實際採購單價」自動帶入（可改）。
-- 計價單位同售價：固定包裝按箱／袋，實秤與散裝按公斤（白蘿蔔、紅蘿蔔每公斤）。
-- 不放 migrations/accounting（帳務那套是固定清單，新增檔案要先關帳務）；表名不用 acc_ 開頭，避免帳務升級把它當成未登記的帳務物件。
-- 售價來源 products.unit_price（migrations/011；正式站與 acc_product_prices 生效價 48 項一致）。INSERT IGNORE：已有的不覆蓋（之後改過的模擬進價保留），整份可重跑。
CREATE TABLE IF NOT EXISTS product_purchase_prices (
    sku_id VARCHAR(24) NOT NULL PRIMARY KEY,
    basis ENUM('kg','box','bag') NOT NULL COMMENT '計價單位：box 每箱、bag 每袋、kg 每公斤',
    unit_price DECIMAL(14,4) NOT NULL COMMENT '模擬採購單價（新台幣）',
    source_note VARCHAR(80) NOT NULL DEFAULT '售價×0.6 四捨五入',
    is_simulated BOOLEAN NOT NULL DEFAULT TRUE,
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    CONSTRAINT fk_product_purchase_prices_sku FOREIGN KEY (sku_id) REFERENCES products (sku_id),
    CONSTRAINT chk_product_purchase_prices_price CHECK (unit_price > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
INSERT IGNORE INTO product_purchase_prices (sku_id, basis, unit_price, source_note, is_simulated) SELECT sku_id, CASE WHEN conversion_mode = 'fixed' AND source_unit = '箱' THEN 'box' WHEN conversion_mode = 'fixed' AND source_unit = '袋' THEN 'bag' ELSE 'kg' END, GREATEST(1, ROUND(unit_price * 0.6, 0)), '售價×0.6 四捨五入', TRUE FROM products WHERE unit_price IS NOT NULL AND unit_price > 0;
