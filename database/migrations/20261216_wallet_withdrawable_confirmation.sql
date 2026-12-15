-- Wallet withdrawability is a per-app operator assertion and is disabled by default.

ALTER TABLE hekta_app_credentials
    ADD COLUMN wallet_withdrawable_confirmed BOOLEAN NOT NULL DEFAULT FALSE AFTER rate_limit_per_minute;

-- ROLLBACK:
-- ALTER TABLE hekta_app_credentials DROP COLUMN wallet_withdrawable_confirmed;
