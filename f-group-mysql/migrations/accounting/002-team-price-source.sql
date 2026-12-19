-- Accounting extension only: import provenance and one version per upstream price blob/SKU.
ALTER TABLE acc_product_prices
    ADD COLUMN IF NOT EXISTS source_ref VARCHAR(64) CHARACTER SET ascii NULL,
    ADD UNIQUE INDEX IF NOT EXISTS acc_price_import_source (sku_id,source_ref);
