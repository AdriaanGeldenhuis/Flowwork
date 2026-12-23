<?php
// /qi/cron/issue_draft_invoices.php — one-off clean-up after invoices stopped
// having drafts: issues the draft invoices left from before, through the same
// path as the "Issue without emailing" button (SARS s20 checks, VAT rate
// check, posted to the ledger on the invoice's own date, timeline entry).
// An invoice that cannot be issued (an invalid tax invoice, a closed period,
// a VAT rate that changed since it was saved) is listed with the reason and
// left as it is: fix it and run again, or open it and issue or delete it.
//
// Command line only. Lists what it would do unless --apply is given:
//   php qi/cron/issue_draft_invoices.php                  (dry run, all companies)
//   php qi/cron/issue_draft_invoices.php --company=3      (dry run, one company)
//   php qi/cron/issue_draft_invoices.php --company=3 --apply
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Run this from the command line.');
}
require_once __DIR__ . '/../../init.php';
require_once __DIR__ . '/../lib/QiSchema.php';
require_once __DIR__ . '/../lib/QiActions.php';

$apply = in_array('--apply', $argv, true);
$companyId = 0;
foreach ($argv as $a) {
    if (preg_match('/^--company=(\d+)$/', $a, $m)) $companyId = (int)$m[1];
}

QiSchema::ensure($DB);
$sql = "SELECT id, company_id, invoice_number, issue_date, total, currency, created_by FROM invoices
         WHERE status = 'draft' AND deleted_at IS NULL" . ($companyId > 0 ? " AND company_id = ?" : '') . "
         ORDER BY company_id, issue_date, id";
$st = $DB->prepare($sql);
$st->execute($companyId > 0 ? [$companyId] : []);
$rows = $st->fetchAll(PDO::FETCH_ASSOC);

echo ($apply ? 'Issuing' : 'Dry run — would issue') . ' ' . count($rows) . ' unissued ' . (count($rows) === 1 ? 'invoice' : 'invoices')
   . ($companyId > 0 ? " of company $companyId" : '') . ".\n";
$issued = 0;
$failed = 0;
foreach ($rows as $r) {
    $label = sprintf('  company %d  %-18s %s  %s %s', $r['company_id'], $r['invoice_number'], $r['issue_date'], $r['currency'] ?: 'ZAR', number_format((float)$r['total'], 2, '.', ' '));
    if (!$apply) {
        echo $label . "\n";
        continue;
    }
    try {
        QiActions::issueInvoice($DB, (int)$r['company_id'], (int)($r['created_by'] ?: 0), (int)$r['id'], null);
        $issued++;
        echo $label . "  issued\n";
    } catch (Throwable $e) {
        $failed++;
        echo $label . '  NOT issued: ' . str_replace("\n", ' ', $e->getMessage()) . "\n";
    }
}
if ($apply) {
    echo "Done: $issued issued, $failed left unissued.\n";
} elseif ($rows) {
    echo "Nothing was changed. Run again with --apply to issue them.\n";
}
