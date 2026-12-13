-- Apply only to oo_farm_integration after approval and backup.
-- Grant the application SELECT and INSERT on fax_order_links.
CREATE TABLE fax_order_links (
    fax_id CHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    order_id VARCHAR(40) NOT NULL,
    review_revision_no INT UNSIGNED NOT NULL,
    creator_label VARCHAR(80) NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT (UTC_TIMESTAMP(6)),
    PRIMARY KEY (fax_id),
    UNIQUE KEY fax_order_unique_order (order_id),
    CONSTRAINT fax_order_review_fk FOREIGN KEY (fax_id, review_revision_no)
        REFERENCES fax_review_revisions (fax_id, revision_no),
    CONSTRAINT fax_order_order_fk FOREIGN KEY (order_id) REFERENCES orders (order_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
