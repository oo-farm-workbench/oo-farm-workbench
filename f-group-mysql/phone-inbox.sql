CREATE TABLE IF NOT EXISTS phone_inbox (
    source_id VARCHAR(40) PRIMARY KEY,
    raw_text MEDIUMTEXT NOT NULL,
    call_date DATE NOT NULL,
    received_at DATETIME NOT NULL,
    customer_id VARCHAR(24),
    sku_id VARCHAR(24),
    quantity DECIMAL(12,3),
    source_unit VARCHAR(16),
    weight_kg DECIMAL(12,3),
    delivery_date DATE,
    review_note VARCHAR(500) NOT NULL,
    audio_key VARCHAR(200) CHARACTER SET ascii NULL,
    INDEX idx_phone_received (received_at, source_id),
    FOREIGN KEY (customer_id) REFERENCES customers (customer_id),
    FOREIGN KEY (sku_id) REFERENCES products (sku_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
