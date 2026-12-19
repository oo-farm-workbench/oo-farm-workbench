-- Accounting migration namespace. Apply after the team's core migrations.
CREATE TABLE acc_suppliers (
    supplier_id VARCHAR(24) PRIMARY KEY, display_name VARCHAR(80) NOT NULL,
    active BOOLEAN NOT NULL DEFAULT TRUE, is_simulated BOOLEAN NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE acc_product_prices (
    price_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    sku_id VARCHAR(24) NOT NULL, basis ENUM('kg','box','bag') NOT NULL,
    unit_price DECIMAL(14,4) NOT NULL CHECK (unit_price > 0),
    currency CHAR(3) NOT NULL DEFAULT 'TWD' CHECK (currency = 'TWD'),
    effective_from DATETIME(6) NOT NULL, recorded_at DATETIME(6) NOT NULL DEFAULT (UTC_TIMESTAMP(6)),
    operator_label VARCHAR(80) NOT NULL, actor_id VARCHAR(80) NULL,
    is_simulated BOOLEAN NOT NULL,
    UNIQUE KEY acc_price_version (sku_id,effective_from),
    FOREIGN KEY (sku_id) REFERENCES products(sku_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE acc_order_price_sets (
    price_set_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    order_id VARCHAR(40) NOT NULL, revision_no INT UNSIGNED NOT NULL,
    customer_id VARCHAR(24) NOT NULL, order_signature CHAR(64) NOT NULL,
    price_signature CHAR(64) NOT NULL, operator_label VARCHAR(80) NOT NULL, actor_id VARCHAR(80) NULL,
    change_reason VARCHAR(500) NULL, currency CHAR(3) NOT NULL DEFAULT 'TWD' CHECK (currency = 'TWD'),
    is_simulated BOOLEAN NOT NULL, locked_at DATETIME(6) NOT NULL DEFAULT (UTC_TIMESTAMP(6)),
    UNIQUE KEY acc_order_price_revision (order_id,revision_no),
    FOREIGN KEY (order_id) REFERENCES orders(order_id),
    FOREIGN KEY (customer_id) REFERENCES customers(customer_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE acc_order_price_lines (
    price_set_id BIGINT UNSIGNED NOT NULL, line_no SMALLINT UNSIGNED NOT NULL,
    sku_id VARCHAR(24) NOT NULL, specification VARCHAR(80) NOT NULL,
    default_price_id BIGINT UNSIGNED NOT NULL,
    basis ENUM('kg','box','bag') NOT NULL,
    unit_price DECIMAL(14,4) NOT NULL CHECK (unit_price > 0),
    billed_quantity DECIMAL(12,3) NOT NULL CHECK (billed_quantity > 0),
    estimated_amount DECIMAL(24,2) NOT NULL CHECK (estimated_amount >= 0),
    PRIMARY KEY (price_set_id,line_no),
    FOREIGN KEY (price_set_id) REFERENCES acc_order_price_sets(price_set_id),
    FOREIGN KEY (sku_id) REFERENCES products(sku_id),
    FOREIGN KEY (default_price_id) REFERENCES acc_product_prices(price_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE acc_documents (
    document_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    kind ENUM('receivable','payable') NOT NULL,
    receipt_id CHAR(36) NULL UNIQUE, shipment_order_id VARCHAR(40) NULL UNIQUE,
    customer_id VARCHAR(24) NULL, supplier_id VARCHAR(24) NULL, price_set_id BIGINT UNSIGNED NULL,
    request_digest CHAR(64) NOT NULL, transaction_date DATE NOT NULL,
    recorded_at DATETIME(6) NOT NULL DEFAULT (UTC_TIMESTAMP(6)),
    operator_label VARCHAR(80) NOT NULL, actor_id VARCHAR(80) NULL,
    entry_reason VARCHAR(500) NULL, is_simulated BOOLEAN NOT NULL,
    currency CHAR(3) NOT NULL DEFAULT 'TWD' CHECK (currency = 'TWD'),
    total_amount DECIMAL(24,2) NOT NULL CHECK (total_amount >= 0),
    INDEX acc_documents_kind_date (kind,transaction_date),
    CHECK ((kind='receivable' AND shipment_order_id IS NOT NULL AND price_set_id IS NOT NULL
        AND customer_id IS NOT NULL AND receipt_id IS NULL AND supplier_id IS NULL)
        OR (kind='payable' AND receipt_id IS NOT NULL AND supplier_id IS NOT NULL
        AND shipment_order_id IS NULL AND customer_id IS NULL AND price_set_id IS NULL)),
    FOREIGN KEY (receipt_id) REFERENCES receipts(receipt_id),
    FOREIGN KEY (shipment_order_id) REFERENCES shipments(order_id),
    FOREIGN KEY (customer_id) REFERENCES customers(customer_id),
    FOREIGN KEY (supplier_id) REFERENCES acc_suppliers(supplier_id),
    FOREIGN KEY (price_set_id) REFERENCES acc_order_price_sets(price_set_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE acc_document_lines (
    document_id BIGINT UNSIGNED NOT NULL, line_no SMALLINT UNSIGNED NOT NULL,
    sku_id VARCHAR(24) NOT NULL, specification VARCHAR(80) NOT NULL,
    basis ENUM('kg','box','bag') NOT NULL,
    unit_price DECIMAL(14,4) NOT NULL CHECK (unit_price > 0),
    billed_quantity DECIMAL(12,3) NOT NULL CHECK (billed_quantity > 0),
    amount DECIMAL(24,2) NOT NULL CHECK (amount >= 0),
    PRIMARY KEY (document_id,line_no),
    FOREIGN KEY (document_id) REFERENCES acc_documents(document_id),
    FOREIGN KEY (sku_id) REFERENCES products(sku_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
