<?php
/**
 * A quote or invoice never says "Draft": not in the app, not on the PDF and
 * not on the copy a customer is sent. A draft left from before is still not
 * stored when emailed. Other stamps (Accepted, Paid) stay.
 */
require __DIR__ . '/../lib/bootstrap.php';
require_once FLOWWORK_ROOT . '/qi/lib/QiSchema.php';
require_once FLOWWORK_ROOT . '/qi/lib/QiActions.php';
require_once FLOWWORK_ROOT . '/qi/services/DocumentPdfService.php';

QiSchema::ensure($DB);
$C = TEST_COMPANY_ID;
$U = TEST_USER_ID;
$cust = make_customer($DB, 'QI Sent Copy');
$DB->prepare("INSERT INTO crm_addresses (company_id, account_id, type, line1, city, postal_code, country, created_at)
              VALUES (?, ?, 'billing', '5 Pier Street', 'Cape Town', '8001', 'ZA', NOW())")->execute([$C, $cust]);
$rows = [['kind' => 'item', 'description' => 'Work', 'qty' => 1, 'unit' => 'job', 'price' => 1000, 'discount' => 0, 'tax_code' => 'STD']];
$stampOf = function (string $type, int $id, bool $asSent) use ($DB, $C): ?string {
    $m = null;
    $bytes = DocumentPdfService::bytes($DB, $C, $type, $id, $m, $asSent);
    assert_true(is_string($bytes) && str_starts_with($bytes, '%PDF'), "$type #$id renders a PDF" . ($asSent ? ' (customer copy)' : ''));
    return $m['status']['stamp'] ?? null;
};
$stored = function (string $table, int $id) use ($DB): array {
    $path = (string)$DB->query("SELECT pdf_path FROM `$table` WHERE id = $id")->fetchColumn();
    $abs = FLOWWORK_ROOT . $path;
    return [$path, is_file($abs) ? md5_file($abs) : null];
};

// ---------------------------------------------------------------- a new quote has no draft
$q = QiWriter::save($DB, $C, $U, 'quote', ['customer_id' => $cust, 'issue_date' => date('Y-m-d'),
    'expiry_date' => date('Y-m-d', strtotime('+14 days')), 'rows' => $rows]);
$qid = (int)$q['id'];
assert_eq('sent', $DB->query("SELECT status FROM quotes WHERE id = $qid")->fetchColumn(), 'a new quote is open');
assert_eq(null, $stampOf('quote', $qid, false), 'a new quote has no Draft stamp, even in the app');

// ---------------------------------------------------------------- a draft quote left from before
// (the migration moves these to open; until it runs, they still exist)
$DB->exec("UPDATE quotes SET status = 'draft' WHERE id = $qid");
\DocumentPdfService::generateAndFile($DB, $C, 'quote', $qid);
assert_eq(null, $stampOf('quote', $qid, false), 'even a draft quote left from before has no Draft stamp in the app');
assert_eq(null, $stampOf('quote', $qid, true), 'the customer copy of a draft quote has no Draft stamp');

// the emailed copy (render as sent) is not stored while the quote is a draft
$before = $stored('quotes', $qid);
assert_true($before[1] !== null, 'saving the quote stored its PDF');
$r = DocumentPdfService::render($DB, $C, 'quote', $qid, true);
assert_true($r !== null && str_starts_with($r['bytes'], '%PDF'), 'customer copy of the draft quote rendered');
assert_eq(DocumentPdfService::safeCode($q['number']) . '.pdf', $r['filename'], 'attachment is named after the quote number');
assert_eq(null, $r['rel_path'], 'customer copy of a draft is not stored');
assert_eq($before, $stored('quotes', $qid), 'stored PDF of the draft quote is left as it was');

// once sent, the stored copy is regenerated without the stamp
QiActions::markQuoteSent($DB, $C, $U, $qid, 'Emailed in test');
assert_eq('sent', $DB->query("SELECT status FROM quotes WHERE id = $qid")->fetchColumn(), 'quote sent');
assert_eq(null, $stampOf('quote', $qid, false), 'a sent quote has no stamp');
$r = DocumentPdfService::render($DB, $C, 'quote', $qid, true);
assert_true(!empty($r['rel_path']), 'a sent quote\'s copy is stored as before');

// other stamps stay on the customer copy
QiActions::acceptQuote($DB, $C, $U, $qid, ['by' => 'user', 'name' => 'Test']);
assert_eq('Accepted', $stampOf('quote', $qid, true), 'an accepted quote keeps its Accepted stamp on the customer copy');

// ---------------------------------------------------------------- a new invoice has no draft
$inv = QiWriter::save($DB, $C, $U, 'invoice', ['customer_id' => $cust, 'issue_date' => date('Y-m-d'),
    'due_date' => date('Y-m-d', strtotime('+30 days')), 'rows' => $rows]);
assert_eq('sent', $DB->query("SELECT status FROM invoices WHERE id = " . (int)$inv['id'])->fetchColumn(), 'a new invoice is issued');
assert_eq(null, $stampOf('invoice', (int)$inv['id'], false), 'a new invoice has no Draft stamp, even in the app');

// ---------------------------------------------------------------- a draft invoice left from before
$iid = make_invoice($DB, $cust, [[1, 1000.00, 15, 'Work']]);
\DocumentPdfService::generateAndFile($DB, $C, 'invoice', $iid);
assert_eq(null, $stampOf('invoice', $iid, false), 'even a draft invoice left from before has no Draft stamp in the app');
foreach (['quote', 'invoice'] as $t) {
    $st = QiDocument::status($t, ['status' => 'draft']);
    assert_true($st['stamp'] === null && stripos($st['label'], 'draft') === false, "a draft $t is never shown as Draft");
}
assert_eq(null, $stampOf('invoice', $iid, true), 'the customer copy of a draft invoice has no Draft stamp');
$before = $stored('invoices', $iid);
$r = DocumentPdfService::render($DB, $C, 'invoice', $iid, true);
assert_eq(null, $r['rel_path'], 'customer copy of a draft invoice is not stored');
assert_eq($before, $stored('invoices', $iid), 'stored PDF of the draft invoice is left as it was');

// issuing (what sending does first) takes the stamp off the stored copy too
QiActions::issueInvoice($DB, $C, $U, $iid);
assert_eq(null, $stampOf('invoice', $iid, false), 'an issued invoice has no stamp');
$st = $DB->prepare("SELECT total FROM invoices WHERE id = ?");
$st->execute([$iid]);
QiActions::recordPayment($DB, $C, $U, $iid, ['amount' => (float)$st->fetchColumn(), 'method' => 'eft']);
assert_eq('Paid', $stampOf('invoice', $iid, true), 'a paid invoice keeps its Paid stamp on the customer copy');

test_done('qi sent copy has no draft stamp');
