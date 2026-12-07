CREATE TABLE IF NOT EXISTS shipments (
    order_id VARCHAR(40) PRIMARY KEY,
    sku_id VARCHAR(24) NOT NULL,
    lot_reference VARCHAR(64) NOT NULL,
    quantity DECIMAL(12,3) NOT NULL,
    quantity_kg DECIMAL(12,3) NOT NULL,
    operator_name VARCHAR(80) NOT NULL,
    photo_mime VARCHAR(24) NOT NULL,
    photo MEDIUMBLOB NOT NULL,
    shipped_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (order_id) REFERENCES orders (order_id),
    FOREIGN KEY (sku_id) REFERENCES products (sku_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
