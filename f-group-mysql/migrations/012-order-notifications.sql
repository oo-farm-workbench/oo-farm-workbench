CREATE TABLE IF NOT EXISTS line_delivery_targets (
 sender_code VARCHAR(12) PRIMARY KEY, encrypted_user TEXT NOT NULL
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS order_notifications (
 source_id VARCHAR(64) PRIMARY KEY, public_number VARCHAR(32) UNIQUE,
 retry_key CHAR(36) NOT NULL, status VARCHAR(24) NOT NULL DEFAULT 'pending',
 first_attempt DATETIME NULL, error_text VARCHAR(200) NULL, sent_at DATETIME NULL
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS order_number_sequences (
 number_date CHAR(8) PRIMARY KEY, last_number INT NOT NULL
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS line_order_acknowledgements (
 source_id VARCHAR(64) PRIMARY KEY
) ENGINE=InnoDB;
