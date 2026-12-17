-- Existing public numbers remain unchanged. New numbers count per customer and date.
CREATE TABLE IF NOT EXISTS customer_order_number_sequences (
 customer_id VARCHAR(24) NOT NULL, number_date CHAR(8) NOT NULL, last_number INT NOT NULL,
 PRIMARY KEY (customer_id, number_date)
) ENGINE=InnoDB;
