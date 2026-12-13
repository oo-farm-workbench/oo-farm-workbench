-- Requires 001-003. Independent of the deferred 004.
ALTER TABLE fax_review_revisions
    MODIFY source_attempt_no INT UNSIGNED NULL,
    ADD COLUMN source_type ENUM('AI','MANUAL') NOT NULL DEFAULT 'AI',
    ADD CONSTRAINT fax_review_document_fk FOREIGN KEY (fax_id) REFERENCES fax_documents(fax_id),
    ADD CONSTRAINT fax_review_source_required CHECK (
        (source_type = 'AI' AND source_attempt_no IS NOT NULL)
        OR (source_type = 'MANUAL' AND source_attempt_no IS NULL
            AND CHAR_LENGTH(TRIM(editor_label)) > 0
            AND change_reason IS NOT NULL AND CHAR_LENGTH(TRIM(change_reason)) > 0)
    );
