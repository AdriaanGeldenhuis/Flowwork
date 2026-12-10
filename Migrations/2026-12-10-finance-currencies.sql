-- 2026-12-10 Finance: supplier documents in any currency; exchange rates to 8 decimals
--
-- Same result as finances/lib/FinSchema.php (step addCurrencyColumns, schema
-- version 2026-12-10-1), which applies this automatically the first time a
-- Finance page or API runs after the update. Run it by hand only if you want
-- the schema in place before then. Safe to run more than once (MariaDB 10.5+).
-- Nothing is dropped and no amounts change.
--
-- 1. New columns (supplier bills, credits and payments can be in any currency;
--    the books stay in rand):
--      ap_bills.exchange_rate        rand for one unit of the bill's currency (NULL for rand)
--      vendor_credits.currency       ISO code, 'ZAR' for existing credits
--      vendor_credits.exchange_rate  rand for one unit (NULL for rand)
--      ap_payments.currency          ISO code, 'ZAR' for existing payments
--                                    (ap_payments.exchange_rate already exists)
-- 2. Widened: every exchange rate DECIMAL(12,6) → DECIMAL(18,8), so a rate such
--    as 0.00068412 (rand for one Vietnamese dong) keeps its digits. NULL and
--    NOT NULL are kept as they were. On a large table each MODIFY rewrites the
--    table; run it outside office hours.
--
-- VAT rates need no schema change: they live in gl_tax_codes (rate_percent),
-- one row per rate, and are edited under Finance → Settings → VAT rates.

-- 1. New columns -----------------------------------------------------------
ALTER TABLE `ap_bills`
  ADD COLUMN IF NOT EXISTS `exchange_rate` DECIMAL(18,8) NULL DEFAULT NULL AFTER `currency`;

ALTER TABLE `vendor_credits`
  ADD COLUMN IF NOT EXISTS `currency` CHAR(3) NOT NULL DEFAULT 'ZAR' AFTER `supplier_id`,
  ADD COLUMN IF NOT EXISTS `exchange_rate` DECIMAL(18,8) NULL DEFAULT NULL AFTER `currency`;

ALTER TABLE `ap_payments`
  ADD COLUMN IF NOT EXISTS `currency` CHAR(3) NOT NULL DEFAULT 'ZAR' AFTER `amount`;

-- 2. Rates to 8 decimals ---------------------------------------------------
ALTER TABLE `ap_bills`          MODIFY `exchange_rate` DECIMAL(18,8) NULL DEFAULT NULL;
ALTER TABLE `vendor_credits`    MODIFY `exchange_rate` DECIMAL(18,8) NULL DEFAULT NULL;
ALTER TABLE `ap_payments`       MODIFY `exchange_rate` DECIMAL(18,8) NULL DEFAULT NULL;
ALTER TABLE `payments`          MODIFY `exchange_rate` DECIMAL(18,8) NULL DEFAULT NULL;
ALTER TABLE `invoices`          MODIFY `exchange_rate` DECIMAL(18,8) NULL DEFAULT NULL;
ALTER TABLE `quotes`            MODIFY `exchange_rate` DECIMAL(18,8) NULL DEFAULT NULL;
ALTER TABLE `credit_notes`      MODIFY `exchange_rate` DECIMAL(18,8) NULL DEFAULT NULL;
ALTER TABLE `gl_exchange_rates` MODIFY `rate_to_zar`   DECIMAL(18,8) NOT NULL COMMENT 'Exchange rate: 1 unit of currency = X ZAR';
