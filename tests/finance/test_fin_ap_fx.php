<?php
/**
 * Supplier bills, credits and payments in another currency
 * (finances/lib/FinPayables.php, PostingService, ApFx). The books stay in
 * rand: a bill posts at its own rate (to the cent of total × rate, with
 * input VAT at that rate), a payment relieves payables at the bill's rate
 * and leaves the bank at the payment-date rate with the difference to
 * realised FX gain/loss, and a supplier credit applied to a bill at another
 * rate books the difference too. A settled bill leaves nothing in payables
 * and the payables tie-out holds throughout. Rates have 8 decimals.
 */
require __DIR__ . '/../lib/bootstrap.php';
require __DIR__ . '/../lib/fin_helpers.php';
require_once FLOWWORK_ROOT . '/finances/lib/FinPayables.php';
require_once FLOWWORK_ROOT . '/finances/lib/FinSettings.php';
require_once FLOWWORK_ROOT . '/finances/lib/Tieout.php';
require_once FLOWWORK_ROOT . '/finances/lib/VatCalculator.php';

fin_setup($DB);
ApFx::forget();
$C = TEST_COMPANY_ID; $U = TEST_USER_ID;
assert_true(ApFx::ready($DB), 'the currency columns are in place');
$DB->exec("DELETE FROM gl_exchange_rates WHERE company_id = $C");
$ap = fin_code($DB, 'finance_ap_account_id');
$vatIn = fin_code($DB, 'finance_vat_input_account_id');
$gain = fin_code($DB, 'finance_fx_gain_account_id');
$loss = fin_code($DB, 'finance_fx_loss_account_id');
$exp = fin_pick_account($DB, 'expense');
$bank = fin_bank($DB);
$bankCode = (string)$DB->query("SELECT ga.account_code FROM gl_bank_accounts ba JOIN gl_accounts ga ON ga.account_id = ba.gl_account_id WHERE ba.id = $bank")->fetchColumn();
$today = date('Y-m-d');
$issued = date('Y-m-d', strtotime('-20 days'));
$tie = fn() => round((new Tieout($DB, $C))->glBalance('AP', $today) - (new Tieout($DB, $C))->apSubledger($today), 2);
$journal = function (int $jid, string $code) use ($DB): int {
    $st = $DB->prepare("SELECT ROUND(SUM(debit - credit) * 100) FROM journal_lines WHERE journal_id = ? AND account_code = ?");
    $st->execute([$jid, $code]);
    return (int)$st->fetchColumn();
};
$line = fn(string $d, $price, $rate = 15) => ['description' => $d, 'qty' => 1, 'unit_price' => $price, 'tax_rate' => $rate, 'account_id' => $exp['id']];
$billRow = fn(int $id) => $DB->query("SELECT * FROM ap_bills WHERE id = $id")->fetch(PDO::FETCH_ASSOC);
$sup = make_supplier($DB, 'Shenzhen Parts');

// ------------------------------------------------------------- capture
$base = ['supplier_id' => $sup, 'issued' => $issued, 'due' => $today];
expect_error(fn() => FinPayables::saveBill($DB, $C, $U, 'bookkeeper', $base + ['number' => 'X-1', 'currency' => 'QQQ', 'lines' => [$line('a', '10')]]), 'an unknown currency is refused', 'currency');
expect_error(fn() => FinPayables::saveBill($DB, $C, $U, 'bookkeeper', $base + ['number' => 'X-1', 'currency' => 'EUR', 'lines' => [$line('a', '10')]]), 'without a rate (typed or saved) a foreign bill is refused', 'exchange rate');
expect_error(fn() => FinPayables::saveBill($DB, $C, $U, 'bookkeeper', $base + ['number' => 'X-1', 'currency' => 'EUR', 'exchange_rate' => '-2', 'lines' => [$line('a', '10')]]), 'a negative rate is refused', 'exchange rate');
FinSettings::saveRate($DB, $C, $U, 'admin', ['currency' => 'EUR', 'date' => date('Y-m-d', strtotime('-30 days')), 'rate' => '19.87654321']);
$eur = FinPayables::saveBill($DB, $C, $U, 'bookkeeper', $base + ['number' => 'EU-1', 'currency' => 'EUR', 'lines' => [$line('Tooling', '200')]]);
$r = $billRow($eur);
assert_eq('EUR', $r['currency'], 'bill kept in euro');
assert_eq('19.87654321', $r['exchange_rate'], 'the saved rate (on or before the bill date) is used, with 8 decimals');
assert_cents(230, $r['total'], 'bill totals in euro');
FinPayables::deleteBill($DB, $C, $U, 'bookkeeper', $eur);
// a draft may wait for its rate (the screens save drafts so); posting it may not
$gbp = FinPayables::saveBill($DB, $C, $U, 'bookkeeper', $base + ['number' => 'GB-1', 'currency' => 'GBP', 'rate_later' => true, 'lines' => [$line('Spares', '50')]]);
assert_true($billRow($gbp)['exchange_rate'] === null, 'a draft is kept without a rate when asked to');
assert_eq(null, FinPayables::bill($DB, $C, $gbp)['bill']['exchange_rate'], 'the screen sees no rate yet');
expect_error(fn() => FinPayables::postBill($DB, $C, $U, 'bookkeeper', $gbp), 'it cannot be posted without one', 'exchange rate');
FinPayables::deleteBill($DB, $C, $U, 'bookkeeper', $gbp);

// two lines whose rand amounts, translated one by one, are a cent off the whole bill
$usd = FinPayables::saveBill($DB, $C, $U, 'bookkeeper', $base + ['number' => 'US-1', 'currency' => 'usd', 'exchange_rate' => '18,5',
    'lines' => [$line('Motor', '333.33'), $line('Gearbox', '333.33')]]);
$r = $billRow($usd);
assert_eq('USD', $r['currency'], 'currency upper-cased');
assert_cents(18.5, $r['exchange_rate'], 'decimal comma accepted in the rate');
assert_cents(766.66, $r['total'], 'USD 666.66 + VAT 100.00');
$detail = FinPayables::bill($DB, $C, $usd);
assert_eq('USD', $detail['bill']['currency'], 'detail shows the currency');
assert_cents(round(766.66 * 18.5, 2), $detail['bill']['total_zar'], 'detail shows the rand value');

FinPayables::postBill($DB, $C, $U, 'bookkeeper', $usd);
$jid = (int)$billRow($usd)['journal_id'];
assert_balanced_journal($DB, $jid, 'foreign bill');
$apZar = (int)round(round(766.66 * 18.5, 2) * 100);
assert_eq(-$apZar, $journal($jid, $ap), 'payables credited with ROUND(total × rate)');
assert_eq(185000, $journal($jid, $vatIn), 'input VAT is the bill VAT at the rate (USD 100 → R1 850)');
assert_eq($apZar - 185000, $journal($jid, $exp['code']), 'expense takes the rest, the rounding cent included');
assert_cents(0, $tie(), 'payables tie out after the foreign bill');
$list = FinPayables::bills($DB, $C, ['status' => 'open', 'supplier' => $sup]);
assert_eq('USD', $list['rows'][0]['currency'], 'list shows the currency');
assert_cents(766.66, $list['rows'][0]['balance'], 'list balance in dollars');
assert_cents($apZar / 100, $list['sum'], 'list total in rand');
$sups = array_column(FinPayables::suppliers($DB, $C), null, 'id');
assert_cents($apZar / 100, $sups[$sup]['balance'], 'supplier balance in rand');

// ------------------------------------------------------------- pay at a weaker rand: FX loss
expect_error(fn() => FinPayables::pay($DB, $C, $U, 'bookkeeper', ['supplier_id' => $sup, 'date' => $today, 'bank_account_id' => $bank, 'allocations' => [['bill_id' => $usd, 'amount' => '766.66']]]),
    'a foreign payment needs the rate on the payment date', 'exchange rate');
$p = FinPayables::pay($DB, $C, $U, 'bookkeeper', ['supplier_id' => $sup, 'date' => $today, 'bank_account_id' => $bank, 'exchange_rate' => '19', 'allocations' => [['bill_id' => $usd, 'amount' => '766.66']], 'key' => 'fx-pay-1']);
$pay = $DB->query("SELECT * FROM ap_payments WHERE id = {$p['payment_id']}")->fetch(PDO::FETCH_ASSOC);
assert_eq('USD', $pay['currency'], 'payment kept in dollars');
assert_cents(766.66, $pay['amount'], 'payment amount in dollars');
$pj = (int)$pay['journal_id'];
assert_balanced_journal($DB, $pj, 'foreign payment');
assert_eq($apZar, $journal($pj, $ap), 'payables relieved at the bill rate, exactly what the bill posted');
$bankZar = (int)round(round(766.66 * 19, 2) * 100);
assert_eq(-$bankZar, $journal($pj, $bankCode), 'bank pays out at the payment-date rate');
assert_eq($bankZar - $apZar, $journal($pj, $loss), 'the difference is a realised FX loss');
assert_eq('paid', $billRow($usd)['status'], 'bill paid');
assert_cents(0, $tie(), 'payables tie out after the foreign payment');

// ------------------------------------------------------------- part payments, the last one settles to the cent
$b2 = FinPayables::saveBill($DB, $C, $U, 'bookkeeper', $base + ['number' => 'US-2', 'currency' => 'USD', 'exchange_rate' => '18.12345678', 'lines' => [$line('Pump', '1000')]]);
FinPayables::postBill($DB, $C, $U, 'bookkeeper', $b2);
$b2Zar = (int)round(round(1150 * 18.12345678, 2) * 100);
assert_eq(-$b2Zar, $journal((int)$billRow($b2)['journal_id'], $ap), 'second bill at an 8-decimal rate');
FinSettings::saveRate($DB, $C, $U, 'admin', ['currency' => 'USD', 'date' => $today, 'rate' => '17.5']);
$p1 = FinPayables::pay($DB, $C, $U, 'bookkeeper', ['supplier_id' => $sup, 'date' => $today, 'bank_account_id' => $bank, 'allocations' => [['bill_id' => $b2, 'amount' => '400.01']]]);
$pj1 = (int)$DB->query("SELECT journal_id FROM ap_payments WHERE id = {$p1['payment_id']}")->fetchColumn();
assert_cents(17.5, $DB->query("SELECT exchange_rate FROM ap_payments WHERE id = {$p1['payment_id']}")->fetchColumn(), "the saved rate for the payment date is used");
$rel1 = (int)round(round(400.01 * 18.12345678, 2) * 100);
assert_eq($rel1, $journal($pj1, $ap), 'part payment relieves amount × bill rate');
assert_eq(-($rel1 - (int)round(400.01 * 17.5 * 100)), $journal($pj1, $gain), 'a stronger rand gives an FX gain');
assert_cents(0, $tie(), 'ties out after a part payment');
$p2 = FinPayables::pay($DB, $C, $U, 'bookkeeper', ['supplier_id' => $sup, 'date' => $today, 'bank_account_id' => $bank, 'exchange_rate' => '18.5', 'allocations' => [['bill_id' => $b2, 'amount' => '749.99']]]);
$pj2 = (int)$DB->query("SELECT journal_id FROM ap_payments WHERE id = {$p2['payment_id']}")->fetchColumn();
assert_eq($b2Zar - $rel1, $journal($pj2, $ap), 'the settling payment relieves exactly what is left');
assert_balanced_journal($DB, $pj2, 'settling payment');
assert_eq('paid', $billRow($b2)['status'], 'second bill paid');
assert_eq(0, gl_balance_cents($DB, $ap), 'nothing left in payables, not even a cent');
assert_cents(0, $tie(), 'ties out with both bills settled');

// ------------------------------------------------------------- one currency per payment
$zarBill = FinPayables::saveBill($DB, $C, $U, 'bookkeeper', $base + ['number' => 'ZA-1', 'lines' => [$line('Local', '100')]]);
FinPayables::postBill($DB, $C, $U, 'bookkeeper', $zarBill);
assert_eq('ZAR', $billRow($zarBill)['currency'], 'a bill without a currency is in rand');
$b3 = FinPayables::saveBill($DB, $C, $U, 'bookkeeper', $base + ['number' => 'US-3', 'currency' => 'USD', 'exchange_rate' => '18.12345678', 'lines' => [$line('Valve', '100')]]);
FinPayables::postBill($DB, $C, $U, 'bookkeeper', $b3);
expect_error(fn() => FinPayables::pay($DB, $C, $U, 'bookkeeper', ['supplier_id' => $sup, 'date' => $today, 'exchange_rate' => '18', 'allocations' => [['bill_id' => $zarBill, 'amount' => '10'], ['bill_id' => $b3, 'amount' => '10']]]),
    'bills in two currencies are paid separately', 'different currencies');
$open = FinPayables::openBills($DB, $C, $sup);
assert_eq(['ZAR', 'USD'], array_column($open, 'currency'), 'open bills carry their currency');

// ------------------------------------------------------------- a supplier credit at another rate
$cr = FinPayables::saveCredit($DB, $C, $U, 'bookkeeper', ['supplier_id' => $sup, 'number' => 'CN-US-1', 'date' => $today, 'currency' => 'USD', 'exchange_rate' => '18', 'lines' => [$line('Returned valve', '100')]]);
FinPayables::postCredit($DB, $C, $U, 'bookkeeper', $cr);
$crow = $DB->query("SELECT * FROM vendor_credits WHERE id = $cr")->fetch(PDO::FETCH_ASSOC);
assert_eq('USD', $crow['currency'], 'credit kept in dollars');
assert_eq(207000, $journal((int)$crow['journal_id'], $ap), 'credit takes USD 115 × 18 off payables');
assert_eq(-27000, $journal((int)$crow['journal_id'], $vatIn), 'and reverses USD 15 × 18 input VAT');
assert_cents(0, $tie(), 'ties out with the credit open');
$cd = FinPayables::credit($DB, $C, $cr);
assert_eq([$b3], array_column($cd['open_bills'], 'id'), 'a dollar credit is offered dollar bills only');
expect_error(fn() => FinPayables::allocateCredit($DB, $C, $U, 'bookkeeper', $cr, [['bill_id' => $zarBill, 'amount' => '10']]), 'a dollar credit cannot go against a rand bill', 'own currency');
FinPayables::allocateCredit($DB, $C, $U, 'bookkeeper', $cr, [['bill_id' => $b3, 'amount' => '115']]);
$billShare = (int)round(round(115 * 18.12345678, 2) * 100);
$fxj = (int)$DB->query("SELECT id FROM journal_entries WHERE ref_type = 'vendor_credit_fx' ORDER BY id DESC LIMIT 1")->fetchColumn();
assert_true($fxj > 0, 'applying it at another rate posts the difference');
assert_balanced_journal($DB, $fxj, 'credit FX');
assert_eq($billShare - 207000, $journal($fxj, $ap), 'payables brought to the bill rate');
assert_eq(-($billShare - 207000), $journal($fxj, $gain), 'the credit settled more than it cost in rand: a gain');
assert_eq('paid', $billRow($b3)['status'], 'the credit settled the bill');
assert_cents(0, $tie(), 'ties out after the credit is applied');
assert_eq(10000 + 1500, -gl_balance_cents($DB, $ap), 'only the rand bill is left in payables');

// ------------------------------------------------------------- statement and VAT
$stmt = FinPayables::statement($DB, $C, $sup, date('Y-m-01', strtotime('-2 months')), $today);
assert_eq('ZAR', $stmt['currency'], 'a supplier with rand and dollar documents gets a rand statement');
assert_cents(115, $stmt['closing'], 'closing balance is what payables hold for them');
$vatInvoice = VatCalculator::vat201Boxes($DB, $C, date('Y-m-01', strtotime($issued)), date('Y-m-t'), fin_code($DB, 'finance_vat_output_account_id'), $vatIn, 'invoice');
$vatPay = VatCalculator::vat201Boxes($DB, $C, date('Y-m-01', strtotime($issued)), date('Y-m-t'), fin_code($DB, 'finance_vat_output_account_id'), $vatIn, 'payments');
// accrual: every bill's VAT at its rate (US-1 R1 850, US-2, ZA-1 R15, US-3) less the credit (R270)
$us2Vat = (int)round(150 * 18.12345678 * 100);
$us3Vat = (int)round(15 * 18.12345678 * 100);
assert_eq(185000 + $us2Vat + 1500 + $us3Vat - 27000, $vatInvoice['total_input_vat_cents'], 'invoice-basis input VAT in rand at each bill rate');
// payments basis: only bills paid in cash (US-1, US-2), in rand at the bill rate; the credit reverses at issue
assert_eq(185000 + $us2Vat - 27000, $vatPay['total_input_vat_cents'], 'payments-basis input VAT counts paid foreign bills in rand');

// ------------------------------------------------------------- the screens' rate lookup
$fx = FinPayables::fx($DB, $C, 'usd', $today, true);
assert_eq('USD', $fx['currency'], 'lookup upper-cases the currency');
assert_true(abs($fx['rate'] - 17.5) < 1e-9, 'lookup gives the rate saved for the date');
assert_true(count($fx['currencies']) > 100, 'and every currency for the picker');
assert_true(!in_array('ZAR', array_column($fx['currencies'], 'code'), true), 'rand is not offered as a foreign currency');
assert_true(abs(FinPayables::fx($DB, $C, 'EUR', $today, false)['rate'] - 19.87654321) < 1e-9, 'with no rate on the date, the latest before it');
assert_eq(null, FinPayables::fx($DB, $C, 'EUR', date('Y-m-d', strtotime('-31 days')), false)['rate'], 'none before the first saved rate');
assert_eq(null, FinPayables::fx($DB, $C, 'QQQ', $today, false)['rate'], 'none for an unknown currency');
assert_true(!isset(FinPayables::fx($DB, $C, 'USD', $today, false)['currencies']), 'the list only when asked');

test_done('fin ap fx');
