-- Apply only to oo_farm_integration after approval and backup.
-- One immutable row per review revision. A writer must lock fax_documents first,
-- compare the expected current revision, and append the next revision in one transaction.
CREATE TABLE fax_review_revisions (
    fax_id CHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    revision_no INT UNSIGNED NOT NULL,
    source_attempt_no INT UNSIGNED NOT NULL,
    request_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    request_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    editor_label VARCHAR(80) NOT NULL,
    change_reason VARCHAR(1000) NULL,
    review_status ENUM('draft','ready') NOT NULL,
    draft_json JSON NOT NULL,
    reviewed_at DATETIME(6) NOT NULL DEFAULT (UTC_TIMESTAMP(6)),
    PRIMARY KEY (fax_id, revision_no),
    UNIQUE KEY fax_review_unique_request (fax_id, request_id),
    CONSTRAINT fax_review_source_run_fk FOREIGN KEY (fax_id, source_attempt_no)
        REFERENCES fax_extraction_runs (fax_id, attempt_no),
    CONSTRAINT fax_review_revision_positive CHECK (revision_no > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
