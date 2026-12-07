CREATE TABLE IF NOT EXISTS receipts (
    receipt_id CHAR(36) PRIMARY KEY,
    sku_id VARCHAR(24) NOT NULL,
    lot_reference VARCHAR(64) NOT NULL,
    quantity DECIMAL(12,3) NOT NULL,
    quantity_kg DECIMAL(12,3) NOT NULL,
    operator_name VARCHAR(80) NOT NULL,
    photo_mime VARCHAR(24) NOT NULL,
    photo MEDIUMBLOB NOT NULL,
    request_digest CHAR(64) NOT NULL,
    received_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (sku_id) REFERENCES products (sku_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
