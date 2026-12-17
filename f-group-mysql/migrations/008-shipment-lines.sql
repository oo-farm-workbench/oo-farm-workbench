-- 多品項整單出貨：shipments 維持一單一列（整單共用照片、確認人；品項欄位記第 1 項，舊版畫面相容），
-- 每個品項的批號、實出數量記在 shipment_lines。舊出貨紀錄不用搬：沒有明細列時畫面沿用 shipments 本身的品項。
-- api.php 第一次出貨時會自動建立這張表；想先手動建立也可以跑這支（已存在不會重建）。
-- 若正式站 shipments.order_id／sku_id 的字元集不是 utf8mb4_unicode_ci，請改成一樣的再跑（外鍵要求一致）。
CREATE TABLE IF NOT EXISTS shipment_lines (
    order_id VARCHAR(40) NOT NULL,
    line_no SMALLINT UNSIGNED NOT NULL,
    sku_id VARCHAR(24) NOT NULL,
    lot_reference VARCHAR(64) NOT NULL,
    quantity DECIMAL(12,3) NOT NULL,
    quantity_kg DECIMAL(12,3) NOT NULL,
    PRIMARY KEY (order_id, line_no),
    INDEX idx_shipment_lines_sku (sku_id),
    FOREIGN KEY (order_id) REFERENCES shipments (order_id),
    FOREIGN KEY (sku_id) REFERENCES products (sku_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
