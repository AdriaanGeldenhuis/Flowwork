<?php
// /qi/lib/InvoiceLifecycle.php
//
// Invoice issue lifecycle. Invoices post to the general ledger when they are
// ISSUED (leave draft), not while they are being drafted — a draft is not a
// tax invoice and must not appear in the GL or the VAT201. All GL work goes
// through finances/lib/PostingService (the canonical engine).

require_once __DIR__ . '/../../finances/lib/PostingService.php';
require_once __DIR__ . '/../../finances/lib/Audit.php';
require_once __DIR__ . '/../../finances/lib/TaxInvoiceValidator.php';

class InvoiceLifecycle
{
    /**
     * Issue an invoice: transition draft -> sent (unless the caller manages
     * status itself) and post it to the GL. Safe to call on an already-issued
     * invoice — posting is skipped when a journal already exists (edits are
     * only possible in draft, so an existing journal is current).
     *
     * When a validation callback is registered (s20 tax-invoice checks), it
     * runs before anything changes and blocks the issue on failure.
     *
     * @return bool true when a journal was posted by this call
     */
    public static function issueInvoice(PDO $db, int $companyId, int $userId, int $invoiceId, bool $updateStatus = true): bool
    {
        $stmt = $db->prepare("SELECT id, status, journal_id, project_id, invoice_number
                                FROM invoices WHERE id = ? AND company_id = ? LIMIT 1");
        $stmt->execute([$invoiceId, $companyId]);
        $invoice = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$invoice) {
            throw new Exception('Invoice not found');
        }

        // SARS s20 gate: a VAT-registered company may only issue documents
        // that qualify as tax invoices. This is the single choke point for
        // every issue path (send, record-payment auto-issue, recurring runs,
        // webhooks), so a non-compliant invoice can never leave draft.
        // Warnings do not block — only errors do.
        $stmt = $db->prepare("SELECT vat_number FROM companies WHERE id = ? LIMIT 1");
        $stmt->execute([$companyId]);
        $vatNumber = trim((string)$stmt->fetchColumn());
        if ($vatNumber !== '') {
            $validator = new TaxInvoiceValidator($db, $companyId);
            $errors = array_values(array_filter(
                $validator->validate($invoiceId),
                static fn(array $i) => ($i['severity'] ?? '') === 'error'
            ));
            if ($errors) {
                $msg = "Cannot issue: not a valid SARS tax invoice:";
                foreach ($errors as $e) {
                    $msg .= "\n- " . $e['message'];
                }
                throw new Exception($msg);
            }
        }

        if (self::$issueValidator) {
            (self::$issueValidator)($db, $companyId, $invoiceId);
        }

        // A draft saved before a VAT rate change still carries the old rate.
        // A tax invoice charges the rate in force when it is issued, so the
        // draft is re-saved first (the editor applies the new rate and keeps
        // the payment schedule adding up) rather than silently re-priced here.
        if ($invoice['status'] === 'draft' && empty($invoice['journal_id'])) {
            require_once __DIR__ . '/../../finances/lib/TaxCodes.php';
            $stmt = $db->prepare("SELECT tax_code_id, tax_rate FROM invoice_lines WHERE invoice_id = ? AND tax_code_id IS NOT NULL");
            $stmt->execute([$invoiceId]);
            $lines = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ((new TaxCodes($db, $companyId))->withCurrentRates($lines) as $i => $l) {
                if (abs((float)$l['tax_rate'] - (float)$lines[$i]['tax_rate']) > 0.004) {
                    throw new Exception('The VAT rate changed since invoice ' . $invoice['invoice_number'] . ' was saved ('
                        . rtrim(rtrim(number_format((float)$lines[$i]['tax_rate'], 2, '.', ''), '0'), '.') . '% is now '
                        . rtrim(rtrim(number_format((float)$l['tax_rate'], 2, '.', ''), '0'), '.') . '%). Open it, check the amounts and save it, then issue it.');
                }
            }
        }

        if ($updateStatus && $invoice['status'] === 'draft') {
            $db->prepare("UPDATE invoices SET status = 'sent', updated_at = NOW()
                           WHERE id = ? AND company_id = ?")
               ->execute([$invoiceId, $companyId]);
        }

        if (!empty($invoice['journal_id'])) {
            return false; // already in the GL
        }

        $posting = new PostingService($db, $companyId, $userId);
        $posting->postInvoice($invoiceId, $invoice['project_id'] ? (int)$invoice['project_id'] : null);

        Audit::log('invoice_issued', [
            'invoice_number' => $invoice['invoice_number'],
            'prior_status' => $invoice['status'],
        ], 'invoice', $invoiceId, $companyId, $userId);
        return true;
    }

    /** Optional s20 validation hook: fn(PDO $db, int $companyId, int $invoiceId): void (throws to block). */
    private static $issueValidator = null;

    public static function setIssueValidator(?callable $fn): void
    {
        self::$issueValidator = $fn;
    }
}
