<?php
/**
 * Quotes and invoices have no draft. A quote is open the moment it is made
 * (its customer link works, nothing offers "Mark as sent"); when it is
 * accepted it is turned into an invoice that is issued as it is made. A new
 * invoice is issued when it is saved, so one that would not be a valid tax
 * invoice is not saved at all. There is no "back to draft". Drafts left from
 * before are moved by the migration (quotes) or issued when saved (invoices).
 */
require __DIR__ . '/../lib/bootstrap.php';
require_once FLOWWORK_ROOT . '/qi/lib/QiSchema.php';
require_once FLOWWORK_ROOT . '/qi/lib/QiActions.php';
require_once FLOWWORK_ROOT . '/qi/lib/QiView.php';
require_once FLOWWORK_ROOT . '/qi/lib/QiEditor.php';
require_once FLOWWORK_ROOT . '/qi/lib/QiDocument.php';

QiSchema::ensure($DB);
$C = TEST_COMPANY_ID;
$U = TEST_USER_ID;
$row = function (string $table, int $id) use ($DB): array {
    $st = $DB->prepare("SELECT * FROM `$table` WHERE id = ?");
    $st->execute([$id]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: [];
};
$rejects = function (callable $fn, string $message): ?QiInvalid {
    try {
        $fn();
    } catch (QiInvalid $e) {
        assert_true(true, $message);
        return $e;
    }
    fail("ASSERT FAILED: $message (no error raised)");
    return null;
};
$actions = function (string $type, int $id) use ($DB, $C, $U): array {
    $v = QiView::payload($DB, $C, $U, 'admin', $type, $id);
    $out = [];
    foreach ($v['actions'] as $a) $out[$a['key']] = $a;
    return $out;
};
$item = fn(string $d, $price) => ['kind' => 'item', 'description' => $d, 'qty' => 1, 'unit' => 'job', 'price' => $price, 'discount' => 0, 'tax_code' => 'STD'];
$addAddress = function (int $cust) use ($DB, $C): void {
    $DB->prepare("INSERT INTO crm_addresses (company_id, account_id, type, line1, city, postal_code, country, created_at)
                  VALUES (?, ?, 'billing', '9 Wharf Lane', 'Cape Town', '8001', 'ZA', NOW())")->execute([$C, $cust]);
};
$cust = make_customer($DB, 'No Drafts Customer');
$addAddress($cust);

// ------------------------------------------------------------------ quotes
$q = QiWriter::save($DB, $C, $U, 'quote', ['customer_id' => $cust, 'issue_date' => date('Y-m-d'),
    'expiry_date' => date('Y-m-d', strtotime('+14 days')), 'rows' => [$item('Survey', 1000)]]);
$qr = $row('quotes', $q['id']);
assert_eq('sent', $qr['status'], 'a new quote is open');
assert_true(empty($qr['sent_at']), 'it has not been emailed yet');
assert_eq('Open', QiDocument::status('quote', $qr)['label'], 'so it reads Open');
$a = $actions('quote', $q['id']);
assert_true(!isset($a['mark_sent']), 'no "Mark as sent"');
assert_eq('Send quote', $a['send']['label'] ?? null, 'the first send is "Send quote"');
assert_eq('primary', $a['send']['tone'] ?? null, 'and it is the main action');
assert_true(isset($a['link']), 'the customer link can be copied straight away');
QiActions::markQuoteSent($DB, $C, $U, $q['id'], 'Emailed in test');
$a = $actions('quote', $q['id']);
assert_eq('Send again', $a['send']['label'] ?? null, 'after emailing it is "Send again"');
assert_eq('primary', $a['convert']['tone'] ?? null, 'and "Turn into invoice" leads');

// a declined quote that is revised is open again, not a draft
QiActions::declineQuote($DB, $C, $U, $q['id'], ['reason' => 'Too dear']);
$ed = QiEditor::payload($DB, $C, 'admin', 'quote', $q['id']);
QiWriter::save($DB, $C, $U, 'quote', ['id' => $q['id'], 'version' => $ed['version']] + $ed['doc']);
assert_eq('sent', $row('quotes', $q['id'])['status'], 'a revised declined quote is open again');

// the live preview of a new quote or invoice carries no Draft stamp
foreach (['quote', 'invoice'] as $t) {
    $d = QiWriter::normalize($DB, $C, $t, ['customer_id' => $cust, 'issue_date' => date('Y-m-d'), 'rows' => [$item('Preview', 10)]], null, false);
    $m = QiDocument::fromDraft($DB, $C, $d, null, 'X-1');
    assert_eq(null, $m['status']['stamp'], "the editor preview of a new $t has no Draft stamp");
}

// accepted → invoice, issued as it is made
$q2 = QiWriter::save($DB, $C, $U, 'quote', ['customer_id' => $cust, 'issue_date' => date('Y-m-d'),
    'expiry_date' => date('Y-m-d', strtotime('+14 days')), 'rows' => [$item('Install', 2000)]]);
$acc = QiActions::acceptQuote($DB, $C, null, $q2['id'], ['by' => 'customer', 'name' => 'Lerato Dube', 'ip' => '127.0.0.1']);
assert_eq('converted', $acc['status'], 'the customer accepts the open quote online and it is invoiced');
$ir = $row('invoices', (int)$acc['invoice_id']);
assert_eq('sent', $ir['status'], 'the invoice is issued, not a draft');
assert_true((int)$ir['journal_id'] > 0, 'and it is in the ledger');
assert_balanced_journal($DB, (int)$ir['journal_id'], '(converted)');

// an accepted quote whose invoice would not be a valid tax invoice: accepted, no invoice, the reason kept
$bare = make_customer($DB, 'No Address Customer');   // a tax invoice over R5 000 needs the customer's address
$q3 = QiWriter::save($DB, $C, $U, 'quote', ['customer_id' => $bare, 'issue_date' => date('Y-m-d'),
    'expiry_date' => date('Y-m-d', strtotime('+14 days')), 'rows' => [$item('Roof', 9000)]]);
$invBefore = (int)$DB->query("SELECT COUNT(*) FROM invoices")->fetchColumn();
$acc = QiActions::acceptQuote($DB, $C, null, $q3['id'], ['by' => 'customer', 'name' => 'Sipho Nkosi', 'ip' => '127.0.0.1']);
assert_eq('accepted', $acc['status'], 'the acceptance stands');
assert_true(!empty($acc['convert_error']), 'the reason the invoice could not be made is kept (' . str_replace("\n", ' ', (string)$acc['convert_error']) . ')');
assert_eq($invBefore, (int)$DB->query("SELECT COUNT(*) FROM invoices")->fetchColumn(), 'no invoice, not even a draft');
assert_eq('accepted', $row('quotes', $q3['id'])['status'], 'the quote waits as accepted');
$rejects(fn() => QiActions::convertQuote($DB, $C, $U, $q3['id']), 'converting by hand gives the same reason');
$addAddress($bare);
$conv = QiActions::convertQuote($DB, $C, $U, $q3['id']);
assert_eq('sent', $row('invoices', (int)$conv['invoice_id'])['status'], 'once fixed it converts to an issued invoice');

// ------------------------------------------------------------------ invoices
$n = QiWriter::save($DB, $C, $U, 'invoice', ['customer_id' => $cust, 'issue_date' => date('Y-m-d'), 'rows' => [$item('Labour', 1500)]]);
$nr = $row('invoices', $n['id']);
assert_true(!empty($n['issued']), 'saving a new invoice issues it');
assert_eq('sent', $nr['status'], 'it is open');
assert_true((int)$nr['journal_id'] > 0, 'and posted');
$a = $actions('invoice', $n['id']);
assert_eq('Send invoice', $a['send']['label'] ?? null, 'the first send is "Send invoice"');
assert_eq('primary', $a['send']['tone'] ?? null, 'and it leads');
assert_true(!isset($a['issue']), 'nothing to issue');
assert_true(!isset($a['reopen']), 'no "Back to draft"');

// editing an open invoice re-posts it (that is what "back to draft" used to be for)
$ed = QiEditor::payload($DB, $C, 'admin', 'invoice', $n['id']);
$ed['doc']['rows'][0]['price'] = 1600;
$r = QiWriter::save($DB, $C, $U, 'invoice', ['id' => $n['id'], 'version' => $ed['version']] + $ed['doc']);
assert_true(!empty($r['reposted']), 'an edit updates the ledger entry');
assert_cents(1840, $row('invoices', $n['id'])['total'], 'at the new amount');

// an invoice that would not be a valid tax invoice is not saved at all
$before = (int)$DB->query("SELECT COUNT(*) FROM invoices")->fetchColumn();
$e = $rejects(fn() => QiWriter::save($DB, $C, $U, 'invoice', ['customer_id' => $bare = make_customer($DB, 'Bare Two'), 'issue_date' => date('Y-m-d'), 'rows' => [$item('Big job', 9000)]]),
    'an invalid tax invoice is refused');
assert_true(!empty($e->extra['issues']), 'the problems are listed for the editor');
assert_eq($before, (int)$DB->query("SELECT COUNT(*) FROM invoices")->fetchColumn(), 'and nothing was saved');

// a draft left from before is issued the first time it is saved
$old = make_invoice($DB, $cust, [[1, 400.00, 15, 'Old work']]);
$ed = QiEditor::payload($DB, $C, 'admin', 'invoice', $old);
$r = QiWriter::save($DB, $C, $U, 'invoice', ['id' => $old, 'version' => $ed['version']] + $ed['doc']);
assert_true(!empty($r['issued']), 'saving an old draft issues it');
assert_eq('sent', $row('invoices', $old)['status'], 'it is open now');
assert_true((int)$row('invoices', $old)['journal_id'] > 0, 'and posted');

// ------------------------------------------------------------------ the migration
$DB->prepare("INSERT INTO quotes (company_id, quote_number, customer_id, issue_date, expiry_date, status, subtotal, discount, tax, total, created_by, created_at, updated_at)
              VALUES (?, 'OLD-Q-1', ?, CURDATE(), CURDATE() + INTERVAL 7 DAY, 'draft', 100, 0, 15, 115, ?, NOW(), NOW())")->execute([$C, $cust, $U]);
$oldQ = (int)$DB->lastInsertId();
$sql = preg_replace('/^\s*--.*$/m', '', (string)file_get_contents(FLOWWORK_ROOT . '/Migrations/2026-12-12-qi-no-draft-quotes.sql'));
foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) $DB->exec($stmt);
assert_eq('sent', $row('quotes', $oldQ)['status'], 'the migration opens a draft quote');
assert_eq(0, (int)$DB->query("SELECT COUNT(*) FROM quotes WHERE status = 'draft'")->fetchColumn(), 'no draft quotes are left');
foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) $DB->exec($stmt);
assert_true(true, 'running it again is harmless');

test_done('qi no drafts');
