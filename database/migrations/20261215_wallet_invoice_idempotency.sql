-- Adds opt-in invoice idempotency for server-to-server PesaPal integrations.
-- Requests without Idempotency-Key retain their existing behavior.

ALTER TABLE hekta_invoices
    ADD COLUMN idempotency_key_hash CHAR(64) NULL AFTER metadata,
    ADD COLUMN request_fingerprint CHAR(64) NULL AFTER idempotency_key_hash,
    ADD COLUMN gateway_submission_status ENUM('submitting','submitted','unknown') NULL AFTER gateway_order_id,
    ADD UNIQUE KEY uk_invoice_app_idempotency (app_id, idempotency_key_hash);

-- ROLLBACK:
-- ALTER TABLE hekta_invoices
--     DROP INDEX uk_invoice_app_idempotency,
--     DROP COLUMN gateway_submission_status,
--     DROP COLUMN request_fingerprint,
--     DROP COLUMN idempotency_key_hash;
