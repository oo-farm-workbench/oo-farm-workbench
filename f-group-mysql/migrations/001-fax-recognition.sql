-- Apply to oo_farm_integration after backing it up. This migration creates two tables.
CREATE TABLE IF NOT EXISTS fax_documents (
    fax_id CHAR(24) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    source_id VARCHAR(40) NOT NULL UNIQUE,
    sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
    storage_key VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
    original_name VARCHAR(255) NOT NULL,
    mime_type VARCHAR(32) CHARACTER SET ascii NOT NULL,
    byte_size INT UNSIGNED NOT NULL,
    received_at DATETIME NOT NULL,
    order_id VARCHAR(40) NULL UNIQUE,
    CONSTRAINT fax_documents_order_fk FOREIGN KEY (order_id) REFERENCES orders(order_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fax_extraction_runs (
    run_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    fax_id CHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    attempt_no INT UNSIGNED NOT NULL,
    provider VARCHAR(24) CHARACTER SET ascii NOT NULL,
    model VARCHAR(80) CHARACTER SET ascii NOT NULL,
    prompt_version VARCHAR(24) CHARACTER SET ascii NOT NULL,
    schema_version VARCHAR(24) CHARACTER SET ascii NOT NULL,
    status ENUM('processing','completed','failed') NOT NULL,
    error_code VARCHAR(48) CHARACTER SET ascii NULL,
    provider_request_id VARCHAR(255) CHARACTER SET ascii NULL,
    provider_http_status SMALLINT UNSIGNED NULL,
    input_tokens INT UNSIGNED NULL,
    output_tokens INT UNSIGNED NULL,
    thought_tokens INT UNSIGNED NULL,
    total_tokens INT UNSIGNED NULL,
    elapsed_ms INT UNSIGNED NULL,
    result_json JSON NULL,
    started_at DATETIME NOT NULL,
    finished_at DATETIME NULL,
    UNIQUE KEY fax_run_attempt (fax_id, attempt_no),
    CONSTRAINT fax_runs_document_fk FOREIGN KEY (fax_id) REFERENCES fax_documents(fax_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
