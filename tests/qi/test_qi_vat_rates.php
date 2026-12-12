<?php
/**
 * Adjustable VAT rates (Finance → Settings → VAT rates) and what a rate
 * change does to documents: new documents take the new rate, issued
 * invoices and their credit notes keep the rate they were issued with, a
 * draft left from before invoices were issued on save cannot be issued
 * until it is re-saved (saving issues it at the new rate), and quotes
 * convert / recurring invoices generate at the current
 * rate. An added rate (another country's VAT) is choosable per line and
 * posts VAT under its own code; switched off, it leaves new lines but stays
 * on the documents that use it. Purchases at the standard rate follow sales.
 *
 * gl_tax_codes is not reset between tests, so the rates are put back at the end.
 */
require __DIR__ . '/../lib/bootstrap.php';
require_once __DIR__ . '/../lib/fin_helpers.php';
require_once FLOWWORK_ROOT . '/qi/lib/QiSchema.php';
require_once FLOWWORK_ROOT . '/qi/lib/QiActions.php';
require_once FLOWWORK_ROOT . '/qi/lib/QiEditor.php';
require_once FLOWWORK_ROOT . '/qi/lib/QiRecurring.php';
require_once FLOWWORK_ROOT . '/finances/lib/FinSettings.php';

fin_setup($DB);
QiSchema::ensure($DB);
$C = TEST_COMPANY_ID;
$U = TEST_USER_ID;
$vatOut = (new AccountsMap($DB, $C))->code('finance_vat_output_account_id');

$codeRow = function (string $code) use ($DB, $C): array {
    $st = $DB->prepare("SELECT * FROM gl_tax_codes WHERE company_id = ? AND code = ?");
    $st->execute([$C, $code]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: [];
};
$original = ['STD' => $codeRow('STD'), 'INPUT' => $codeRow('INPUT')];
$restore = function () use ($DB, $C, $original) {
    foreach ($original as $r) {
        $DB->prepare("UPDATE gl_tax_codes SET rate_percent = ?, description = ? WHERE tax_code_id = ?")
           ->execute([$r['rate_percent'], $r['description'], $r['tax_code_id']]);
    }
    // rates this test adds are switched off again (journal lines may still point at them)
    $DB->prepare("UPDATE gl_tax_codes SET is_active = 0 WHERE company_id = ? AND code NOT IN ('STD','ZERO','EXEMPT','INPUT','STANDARD')")->execute([$C]);
    $DB->prepare("DELETE FROM gl_vat_periods WHERE company_id = ?")->execute([$C]);
};
$restore();
assert_cents(15, $codeRow('STD')['rate_percent'], 'starts at the 15% standard rate');

$row = function (string $table, int $id) use ($DB): array {
    $st = $DB->prepare("SELECT * FROM `$table` WHERE id = ?");
    $st->execute([$id]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: [];
};
$lines = function (string $table, string $fk, int $id) use ($DB): array {
    $st = $DB->prepare("SELECT * FROM `$table` WHERE `$fk` = ? ORDER BY sort_order, id");
    $st->execute([$id]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
};
$vatPosted = function (int $journalId) use ($DB, $vatOut): array {
    $st = $DB->prepare("SELECT ROUND(SUM(credit - debit) * 100) c, MAX(tax_code_id) t FROM journal_lines WHERE journal_id = ? AND account_code = ?");
    $st->execute([$journalId, $vatOut]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return ['cents' => (int)$r['c'], 'tax_code_id' => (int)$r['t']];
};
$item = fn(string $d, $price, string $tax = 'STD') => ['kind' => 'item', 'description' => $d, 'qty' => 1, 'unit' => 'ea', 'price' => $price, 'discount' => 0, 'tax_code' => $tax];
$editorRows = function (string $type, int $id) use ($DB, $C): array {
    $p = QiEditor::payload($DB, $C, 'admin', $type, $id);
    return ['rows' => $p['doc']['rows'], 'version' => $p['version'], 'options' => $p['options']['tax']];
};
$stdId = (int)$codeRow('STD')['tax_code_id'];
$cust = make_customer($DB, 'VAT Rate Customer');

try {
    // ------------------------------------------------------ before the change
    $a = QiWriter::save($DB, $C, $U, 'invoice', ['customer_id' => $cust, 'issue_date' => date('Y-m-d'), 'rows' => [$item('Consulting', 1000)]]);
    QiActions::issueInvoice($DB, $C, $U, $a['id']);
    $aRow = $row('invoices', $a['id']);
    assert_cents(1150, $aRow['total'], 'invoice A issued at 15%');

    $n0 = QiWriter::save($DB, $C, $U, 'invoice', ['customer_id' => $cust, 'issue_date' => date('Y-m-d'), 'rows' => [$item('Setup', 100)]]);
    assert_eq('sent', $row('invoices', $n0['id'])['status'], 'saving a new invoice issues it (no draft)');
    assert_true(!empty($row('invoices', $n0['id'])['journal_id']), 'and posts it');
    // a draft left from before invoices were issued on save
    $b = ['id' => make_invoice($DB, $cust, [[1, 2000.00, 15, 'Design']])];
    assert_cents(2300, $row('invoices', $b['id'])['total'], 'draft B saved at 15%');

    $q = QiWriter::save($DB, $C, $U, 'quote', ['customer_id' => $cust, 'issue_date' => date('Y-m-d'), 'expiry_date' => date('Y-m-d', strtotime('+14 days')), 'rows' => [$item('Install', 3000)]]);
    assert_cents(3450, $row('quotes', $q['id'])['total'], 'quote at 15%');

    $rec = QiWriter::save($DB, $C, $U, 'recurring', ['customer_id' => $cust, 'template_name' => 'Hosting', 'frequency' => 'monthly', 'interval_count' => 1,
        'next_run_date' => date('Y-m-d'), 'payment_terms_days' => 7, 'rows' => [$item('Hosting', 500)]]);

    // ------------------------------------------------------ who may change it
    expect_error(fn() => FinSettings::saveTaxRate($DB, $C, $U, 'bookkeeper', ['id' => $stdId, 'rate' => '16']), 'only an administrator changes VAT rates', 'administrator');
    expect_error(fn() => FinSettings::saveTaxRate($DB, $C, $U, 'admin', ['id' => (int)$codeRow('ZERO')['tax_code_id'], 'rate' => '5']), 'the zero rate stays 0%', '0%');
    expect_error(fn() => FinSettings::saveTaxRate($DB, $C, $U, 'admin', ['id' => (int)$codeRow('INPUT')['tax_code_id'], 'rate' => '16']), 'the purchase rate follows the sales rate', 'follows');
    expect_error(fn() => FinSettings::saveTaxRate($DB, $C, $U, 'admin', ['id' => $stdId, 'rate' => '0']), 'the standard rate cannot be 0%', 'more than 0%');
    expect_error(fn() => FinSettings::saveTaxRate($DB, $C, $U, 'admin', ['id' => $stdId, 'rate' => 'abc']), 'the rate must be a number', 'percentage');
    $DB->prepare("INSERT INTO gl_vat_periods (company_id, period_start, period_end, status) VALUES (?, ?, ?, 'prepared')")
       ->execute([$C, date('Y-m-01', strtotime('-2 months')), date('Y-m-t', strtotime('-1 month'))]);
    expect_error(fn() => FinSettings::saveTaxRate($DB, $C, $U, 'admin', ['id' => $stdId, 'rate' => '16']), 'a prepared VAT return blocks a rate change', 'prepared');
    $DB->prepare("DELETE FROM gl_vat_periods WHERE company_id = ?")->execute([$C]);
    assert_cents(15, $codeRow('STD')['rate_percent'], 'nothing changed yet');

    // ------------------------------------------------------ the change: 15% → 16%
    $r = FinSettings::saveTaxRate($DB, $C, $U, 'admin', ['id' => $stdId, 'rate' => '16%']);
    assert_cents(15, $r['changed_from'], 'reports the old rate');
    assert_cents(16, $codeRow('STD')['rate_percent'], 'standard rate is 16%');
    assert_true(str_contains($codeRow('STD')['description'], '16%'), 'its name follows the rate (' . $codeRow('STD')['description'] . ')');
    assert_cents(16, $codeRow('INPUT')['rate_percent'], 'purchases at the standard rate follow');
    assert_true(str_contains($codeRow('INPUT')['description'], '16%'), 'the purchase rate name follows too');
    assert_eq(1, (int)$DB->query("SELECT COUNT(*) FROM audit_log WHERE action = 'vat_rate_changed'")->fetchColumn(), 'the change is audited');
    $list = array_column(FinSettings::taxRates($DB, $C), null, 'code');
    assert_cents(16, $list['STD']['rate'], 'settings list shows 16%');
    assert_true($list['STD']['used'] > 0, 'settings list counts where the rate is used');
    assert_true(!empty($list['ZERO']['rate_fixed']), 'the zero rate is shown as fixed');

    // an issued invoice keeps the rate it was issued with, also when edited
    $ed = $editorRows('invoice', $a['id']);
    assert_eq(['code' => 'STD', 'rate' => 15.0], $ed['rows'][0]['kept'] ?? null, 'editor shows invoice A kept 15%');
    QiWriter::save($DB, $C, $U, 'invoice', ['id' => $a['id'], 'version' => $ed['version'], 'customer_id' => $cust, 'issue_date' => $aRow['issue_date'], 'reference' => 'PO 55', 'rows' => $ed['rows']]);
    $aRow = $row('invoices', $a['id']);
    assert_eq('PO 55', $aRow['reference'], 'invoice A edited');
    assert_cents(1150, $aRow['total'], 'invoice A still at 15% after the edit');
    assert_cents(15, $lines('invoice_lines', 'invoice_id', $a['id'])[0]['tax_rate'], 'its line still says 15%');
    $v = $vatPosted((int)$aRow['journal_id']);
    assert_eq(15000, $v['cents'], 'ledger VAT for A stays R150');
    assert_eq($stdId, $v['tax_code_id'], 'and is tagged standard rate');

    // a credit note for A credits the VAT A charged
    $cn = QiActions::creditInFull($DB, $C, $U, $a['id'], 'Cancelled order');
    $cnRow = $row('credit_notes', $cn['credit_note_id']);
    assert_cents(1150, $cnRow['total'], 'credit note credits R1 150 (15%)');
    assert_cents(15, $lines('credit_note_lines', 'credit_note_id', $cn['credit_note_id'])[0]['tax_rate'], 'credit note line at 15%');
    assert_eq(-15000, $vatPosted((int)$cnRow['journal_id'])['cents'], 'credit note reverses R150 VAT');

    // a draft saved before the change has to be re-saved before it is issued
    $err = expect_error(fn() => QiActions::issueInvoice($DB, $C, $U, $b['id']), 'stale draft cannot be issued', 'VAT rate changed');
    assert_true(str_contains($err, '15% is now 16%'), 'says which rate changed');
    assert_eq('draft', $row('invoices', $b['id'])['status'], 'draft B stays a draft');
    $ed = $editorRows('invoice', $b['id']);
    assert_true(!isset($ed['rows'][0]['kept']), 'a draft keeps no old rate');
    $saved = QiWriter::save($DB, $C, $U, 'invoice', ['id' => $b['id'], 'version' => $ed['version'], 'customer_id' => $cust, 'issue_date' => date('Y-m-d'), 'rows' => $ed['rows']]);
    assert_cents(2320, $row('invoices', $b['id'])['total'], 'draft B re-saved at 16%');
    assert_true(!empty($saved['issued']), 'saving the old draft issues it');
    $bRow = $row('invoices', $b['id']);
    assert_eq('sent', $bRow['status'], 'it is no longer a draft');
    assert_eq(32000, $vatPosted((int)$bRow['journal_id'])['cents'], 'ledger VAT for B is R320');

    // a new invoice, a converted quote and a generated recurring invoice charge 16%
    $n = QiWriter::save($DB, $C, $U, 'invoice', ['customer_id' => $cust, 'issue_date' => date('Y-m-d'), 'rows' => [$item('Support', 1000)]]);
    assert_cents(1160, $row('invoices', $n['id'])['total'], 'new invoice at 16%');
    $conv = QiActions::convertQuote($DB, $C, $U, $q['id']);
    $qi = $row('invoices', (int)$conv['invoice_id']);
    assert_cents(3480, $qi['total'], 'quote converts at 16%');
    assert_cents(16, $lines('invoice_lines', 'invoice_id', (int)$conv['invoice_id'])[0]['tax_rate'], 'converted line at 16%');
    $run = QiRecurring::runDue($DB, 50);
    assert_eq(1, $run['generated'], 'recurring template generated');
    $ri = $DB->query("SELECT * FROM invoices WHERE recurring_invoice_id = " . (int)$rec['id'])->fetch(PDO::FETCH_ASSOC);
    assert_cents(580, $ri['total'], 'recurring invoice at 16%');
    assert_eq(8000, $vatPosted((int)$ri['journal_id'])['cents'], 'its ledger VAT is R80');

    // ------------------------------------------------------ an added rate
    expect_error(fn() => FinSettings::saveTaxRate($DB, $C, $U, 'admin', ['name' => '', 'rate' => '16.5']), 'a new rate needs a name', 'Name');
    expect_error(fn() => FinSettings::saveTaxRate($DB, $C, $U, 'admin', ['name' => 'Nil', 'rate' => '0']), 'a new rate is more than 0%', 'zero rate');
    expect_error(fn() => FinSettings::saveTaxRate($DB, $C, $U, 'admin', ['name' => 'Clash', 'rate' => '10', 'code' => 'STD']), 'a core code cannot be reused', 'standard codes');
    expect_error(fn() => FinSettings::saveTaxRate($DB, $C, $U, 'admin', ['name' => 'Bad', 'rate' => '10', 'code' => 'x y']), 'a short code has no spaces', 'short code');
    $added = FinSettings::saveTaxRate($DB, $C, $U, 'admin', ['name' => 'Export levy rate (16.5%)', 'rate' => '16,5']);
    $custom = $DB->query("SELECT * FROM gl_tax_codes WHERE tax_code_id = " . (int)$added['id'])->fetch(PDO::FETCH_ASSOC);
    assert_eq('VAT16_5', $custom['code'], 'short code made from the rate');
    assert_cents(16.5, $custom['rate_percent'], 'decimal comma accepted');
    assert_eq('output', $custom['type'], 'an added rate is a sales rate');
    expect_error(fn() => FinSettings::saveTaxRate($DB, $C, $U, 'admin', ['name' => 'Again', 'rate' => '12', 'code' => 'VAT16_5']), 'an active code is not used twice', 'already used');
    $opts = array_column(QiWriter::taxOptions($DB, $C), null, 'code');
    assert_true(isset($opts['VAT16_5']), 'the added rate is choosable on a line');
    assert_eq('16.5%', $opts['VAT16_5']['label'], 'labelled with its rate');

    $x = QiWriter::save($DB, $C, $U, 'invoice', ['customer_id' => $cust, 'issue_date' => date('Y-m-d'),
        'rows' => [$item('Freight', 1000, 'VAT16_5'), $item('Handling', 1000)]]);
    $xRow = $row('invoices', $x['id']);
    assert_cents(2325, $xRow['total'], 'R1 000 at 16.5% + R1 000 at 16%');
    QiActions::issueInvoice($DB, $C, $U, $x['id']);
    $xRow = $row('invoices', $x['id']);
    $st = $DB->prepare("SELECT tax_code_id, ROUND(SUM(credit - debit) * 100) c FROM journal_lines WHERE journal_id = ? AND account_code = ? GROUP BY tax_code_id");
    $st->execute([(int)$xRow['journal_id'], $vatOut]);
    $byCode = array_map('intval', $st->fetchAll(PDO::FETCH_KEY_PAIR));
    assert_eq(16500, $byCode[(int)$added['id']] ?? null, 'R165 VAT posted under the added rate');
    assert_eq(16000, $byCode[$stdId] ?? null, 'R160 VAT posted under the standard rate');

    // switched off: gone from new lines, still on the invoice that uses it
    expect_error(fn() => FinSettings::setTaxRateActive($DB, $C, $U, 'admin', $stdId, false), 'the standard rate cannot be switched off', 'always on');
    FinSettings::setTaxRateActive($DB, $C, $U, 'admin', (int)$added['id'], false);
    $opts = array_column(QiWriter::taxOptions($DB, $C), null, 'code');
    assert_true(!isset($opts['VAT16_5']), 'switched-off rate is not offered for new lines');
    expect_error(fn() => QiWriter::save($DB, $C, $U, 'invoice', ['customer_id' => $cust, 'issue_date' => date('Y-m-d'), 'rows' => [$item('Freight', 100, 'VAT16_5')]]),
        'a new invoice cannot use a switched-off rate');
    $ed = $editorRows('invoice', $x['id']);
    $edOpts = array_column($ed['options'], null, 'code');
    assert_true(!empty($edOpts['VAT16_5']['retired']), 'the invoice that uses it still offers it, marked switched off');
    QiWriter::save($DB, $C, $U, 'invoice', ['id' => $x['id'], 'version' => $ed['version'], 'customer_id' => $cust, 'issue_date' => $xRow['issue_date'], 'reference' => 'Edited', 'rows' => $ed['rows']]);
    assert_cents(2325, $row('invoices', $x['id'])['total'], 'and saves with it unchanged');
    FinSettings::setTaxRateActive($DB, $C, $U, 'admin', (int)$added['id'], true);
    $opts = array_column(QiWriter::taxOptions($DB, $C), null, 'code');
    assert_true(isset($opts['VAT16_5']), 'switched back on');

    // renaming leaves the rate alone
    FinSettings::saveTaxRate($DB, $C, $U, 'admin', ['id' => (int)$added['id'], 'name' => 'Export rate', 'rate' => '16.5']);
    $custom = $DB->query("SELECT * FROM gl_tax_codes WHERE tax_code_id = " . (int)$added['id'])->fetch(PDO::FETCH_ASSOC);
    assert_eq('Export rate', $custom['description'], 'renamed');
    assert_eq(1, (int)$DB->query("SELECT COUNT(*) FROM audit_log WHERE action = 'vat_rate_renamed'")->fetchColumn(), 'a rename is audited as a rename');
} finally {
    $restore();
}
assert_cents(15, $codeRow('STD')['rate_percent'], 'standard rate put back');
assert_cents(15, $codeRow('INPUT')['rate_percent'], 'purchase rate put back');

test_done('qi vat rates');
