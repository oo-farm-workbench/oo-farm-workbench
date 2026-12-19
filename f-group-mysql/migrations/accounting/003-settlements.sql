CREATE TABLE acc_payments (
 payment_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 request_key CHAR(36) CHARACTER SET ascii NOT NULL UNIQUE, digest CHAR(64) NOT NULL,
 kind ENUM('receivable','payable') NOT NULL, party_id VARCHAR(24) NOT NULL,
 payment_date DATE NOT NULL, amount DECIMAL(24,2) NOT NULL CHECK(amount>0),
 method ENUM('cash','transfer','other') NOT NULL, operator_label VARCHAR(80) NOT NULL,
 note VARCHAR(500) NOT NULL, entry_reason VARCHAR(500) NOT NULL,
 recorded_at DATETIME(6) NOT NULL DEFAULT (UTC_TIMESTAMP(6)), is_simulated BOOLEAN NOT NULL DEFAULT TRUE,
 INDEX acc_pay_party(kind,party_id,payment_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE acc_payment_allocations (
 payment_id BIGINT UNSIGNED NOT NULL, document_id BIGINT UNSIGNED NOT NULL,
 amount DECIMAL(24,2) NOT NULL CHECK(amount>0), PRIMARY KEY(payment_id,document_id),
 FOREIGN KEY(payment_id) REFERENCES acc_payments(payment_id),
 FOREIGN KEY(document_id) REFERENCES acc_documents(document_id)
) ENGINE=InnoDB;
CREATE TABLE acc_payment_reversals (
 reversal_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 payment_id BIGINT UNSIGNED NOT NULL UNIQUE, reversal_date DATE NOT NULL,
 operator_label VARCHAR(80) NOT NULL, approver_label VARCHAR(80) NOT NULL,
 reason VARCHAR(500) NOT NULL, recorded_at DATETIME(6) NOT NULL DEFAULT (UTC_TIMESTAMP(6)),
 FOREIGN KEY(payment_id) REFERENCES acc_payments(payment_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE SQL SECURITY INVOKER VIEW acc_cash_events AS
 SELECT a.document_id,p.payment_id,p.payment_date AS effective_date,'payment' AS event_type,a.amount AS applied
 FROM acc_payment_allocations a JOIN acc_payments p USING(payment_id)
 UNION ALL
 SELECT a.document_id,r.payment_id,r.reversal_date,'reversal',-a.amount
 FROM acc_payment_allocations a JOIN acc_payment_reversals r USING(payment_id);
CREATE SQL SECURITY INVOKER VIEW acc_balances AS
 SELECT d.*,COALESCE(t.paid,0.00) AS paid,d.total_amount-COALESCE(t.paid,0.00) AS outstanding,
 CASE WHEN d.total_amount=COALESCE(t.paid,0) THEN 'settled' WHEN COALESCE(t.paid,0)=0 THEN 'unpaid' ELSE 'partial' END AS status,
 COALESCE(d.customer_id,d.supplier_id) AS party_id,COALESCE(c.display_name,s.display_name) AS party_name
 FROM acc_documents d LEFT JOIN (SELECT document_id,SUM(applied) AS paid FROM acc_cash_events GROUP BY document_id) t USING(document_id)
 LEFT JOIN customers c USING(customer_id) LEFT JOIN acc_suppliers s USING(supplier_id);
