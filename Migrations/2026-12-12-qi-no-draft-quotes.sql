-- Quotes & Invoices: quotes have no draft any more. A quote is open from the
-- moment it is made (the customer link works straight away); if the customer
-- accepts it, it is turned into an invoice, which is issued as it is made.
--
-- This moves the quotes still in draft to open. sent_at stays empty, so they
-- show as "Open" (not "Sent") until they are emailed. updated_at is touched
-- so the daily Drive sweep re-files their PDFs without the "Draft" stamp.
-- Safe to run more than once.
--
-- Draft INVOICES are not changed here: issuing one posts it to the ledger.
-- Use the dry-run tool first:  php qi/cron/issue_draft_invoices.php
-- then:                        php qi/cron/issue_draft_invoices.php --apply

UPDATE quotes
   SET status = 'sent', updated_at = NOW()
 WHERE status = 'draft';
