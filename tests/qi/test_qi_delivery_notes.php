<?php
/**
 * Delivery notes for issued invoices. "Delivery note" is an action on every
 * issued invoice (open, part-paid and paid), never on a void one. A note takes
 * the lines, quantities and delivery address, no prices; an order can go out in
 * parts and never more than was invoiced, also after the invoice is edited
 * (which gives its lines new ids). It is marked as delivered with a name, a
 * date and optionally a signature; cancelling frees its quantities. None of it
 * moves the invoice, its balance or the ledger.
 */
require __DIR__ . '/../lib/bootstrap.php';
require_once FLOWWORK_ROOT . '/qi/lib/QiSchema.php';
require_once FLOWWORK_ROOT . '/qi/lib/QiActions.php';
require_once FLOWWORK_ROOT . '/qi/lib/QiView.php';
require_once FLOWWORK_ROOT . '/qi/lib/QiEditor.php';
require_once FLOWWORK_ROOT . '/qi/lib/QiDelivery.php';

QiSchema::ensure($DB);
$C = TEST_COMPANY_ID;
$U = TEST_USER_ID;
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
$keys = fn(string $type, int $id, string $role = 'admin'): array => array_column(QiView::payload($DB, $C, $U, $role, $type, $id)['actions'], 'key');
$ledger = fn(): array => $DB->query("SELECT COUNT(*) n, COALESCE(SUM(debit), 0) d FROM journal_lines")->fetch(PDO::FETCH_ASSOC);
$item = fn(string $d, float $qty, float $price, string $unit = 'ea') => ['kind' => 'item', 'description' => $d, 'qty' => $qty, 'unit' => $unit, 'price' => $price, 'discount' => 0, 'tax_code' => 'STD'];
$qty = fn(array $form, array $by): array => array_values(array_filter(array_map(
    fn($l) => isset($by[$l['description']]) ? ['key' => $l['key'], 'quantity' => $by[$l['description']]] : null, $form['lines'])));
$byName = fn(array $form): array => array_column($form['lines'], null, 'description');

$cust = make_customer($DB, 'Delivery Customer');
$addr = $DB->prepare("INSERT INTO crm_addresses (company_id, account_id, type, line1, city, postal_code, country, created_at) VALUES (?, ?, ?, ?, 'Cape Town', '8001', 'ZA', NOW())");
$addr->execute([$C, $cust, 'billing', '9 Wharf Lane']);
$addr->execute([$C, $cust, 'site', '12 Dock Road, Gate 3']);
$DB->prepare("INSERT INTO crm_contacts (company_id, account_id, first_name, last_name, phone, mobile, is_primary, created_at) VALUES (?, ?, 'Sipho', 'Dlamini', '021 555 0100', '082 555 0177', 1, NOW())")->execute([$C, $cust]);

$inv = QiWriter::save($DB, $C, $U, 'invoice', ['customer_id' => $cust, 'issue_date' => date('Y-m-d'), 'due_date' => date('Y-m-d', strtotime('+30 days')), 'reference' => 'PO 4471', 'rows' => [
    ['kind' => 'heading', 'title' => 'Balustrade'],
    $item('Glass panel 1.2 m', 14, 100),
    $item('Spigot', 28, 10),
    ['kind' => 'heading', 'title' => 'Steel'],
    $item('Mesh Ref 193', 120.5, 5, 'm²'),
]]);
$id = (int)$inv['id'];

// ---------------------------------------------------------------- offered after invoicing
assert_true(in_array('delivery', $keys('invoice', $id), true), 'an issued invoice offers "Delivery note"');
assert_true(!in_array('delivery', $keys('invoice', $id, 'viewer'), true), 'a viewer cannot make one');
assert_eq('none', QiView::payload($DB, $C, $U, 'admin', 'invoice', $id)['delivery']['state'], 'nothing on a note yet');

$before = $ledger();
$form = QiDelivery::form($DB, $C, $id);
assert_eq(3, count($form['lines']), 'every line can be delivered');
assert_eq("12 Dock Road, Gate 3\nCape Town, 8001", $form['deliver_to'], 'the site address comes before the billing address');
assert_eq('Sipho Dlamini', $form['contact_name'], 'main contact suggested');
assert_eq('082 555 0177', $form['contact_phone'], 'with their mobile number');
assert_eq('PO 4471', $form['reference'], 'the invoice reference is carried over');
assert_eq(14.0, $byName($form)['Glass panel 1.2 m']['quantity'], 'all of it is suggested');
assert_eq('Steel', $byName($form)['Mesh Ref 193']['heading'], 'sections are kept');

// ---------------------------------------------------------------- a part delivery
$base = ['delivery_date' => date('Y-m-d'), 'deliver_to' => $form['deliver_to'], 'contact_name' => 'Sipho Dlamini', 'driver' => 'Johan', 'vehicle' => 'CA 482-119', 'notes' => 'Service entrance'];
$e = $rejects(fn() => QiDelivery::save($DB, $C, $U, $id, 0, $base + ['lines' => $qty($form, ['Glass panel 1.2 m' => 15])]), 'more than was invoiced is refused');
assert_true($e && str_contains($e->getMessage(), 'Only 14'), 'and it says how many are left');
$rejects(fn() => QiDelivery::save($DB, $C, $U, $id, 0, $base + ['lines' => []]), 'a note needs a line');
$rejects(fn() => QiDelivery::save($DB, $C, $U, $id, 0, $base + ['lines' => $qty($form, ['Spigot' => -2])]), 'a negative quantity is refused');
$rejects(fn() => QiDelivery::save($DB, $C, $U, $id, 0, ['delivery_date' => 'soon'] + $base + ['lines' => $qty($form, ['Spigot' => 1])]), 'a real date is needed');
$rejects(fn() => QiDelivery::save($DB, $C, $U, $id, 0, $base + ['lines' => [['key' => 'l999999', 'quantity' => 1]]]), 'a line of another invoice is refused');
assert_eq(0, (int)$DB->query('SELECT COUNT(*) FROM delivery_notes')->fetchColumn(), 'nothing was saved by the refusals');

$a = QiDelivery::save($DB, $C, $U, $id, 0, $base + ['lines' => $qty($form, ['Glass panel 1.2 m' => 6, 'Mesh Ref 193' => '80,5'])]);
assert_eq('DN' . date('Y') . '-0001', $a['number'], 'numbered DN');
$m = QiDocument::load($DB, $C, 'delivery_note', $a['id']);
$items = array_values(array_filter($m['rows'], fn($r) => $r['kind'] === 'item'));
assert_eq(2, count($items), 'only what goes out is on the note');
assert_eq([14.0, 0.0, 6.0, 8.0], [$items[0]['ordered'], $items[0]['before'], $items[0]['qty'], $items[0]['outstanding']], 'ordered, earlier, delivered, to follow');
assert_eq(80.5, $items[1]['qty'], 'a decimal comma works');
$html = DocHtml::render($m, QiTheme::defaults());
assert_true(str_contains($html, 'Delivery Note') && str_contains($html, '12 Dock Road, Gate 3') && str_contains($html, $inv['number']), 'the paper has its title, address and invoice number');
assert_true(!str_contains($html, '9 Wharf Lane') && !str_contains($html, 'R 1') && !str_contains($html, 'R1') && !str_contains($html, 'qd-totals'), 'no billing address and no amounts');
$v = QiView::payload($DB, $C, $U, 'admin', 'invoice', $id)['delivery'];
assert_eq(['part', 3, 1], [$v['state'], $v['left'], $v['open']], 'the invoice shows a part delivery');
$pdf = DocumentPdfService::render($DB, $C, 'delivery_note', $a['id']);
assert_true($pdf !== null && str_starts_with($pdf['bytes'], '%PDF') && $pdf['filename'] === $a['number'] . '.pdf', 'it has a PDF');

// ---------------------------------------------------------------- the invoice is edited: its lines get new ids
assert_eq($before, $ledger(), 'the ledger did not move');
$ed = QiEditor::payload($DB, $C, 'admin', 'invoice', $id);
QiWriter::save($DB, $C, $U, 'invoice', ['id' => $id, 'version' => $ed['version']] + $ed['doc']);
$before = $ledger(); // the edit re-posts the invoice
$form = $byName(QiDelivery::form($DB, $C, $id));
assert_eq([6.0, 8.0], [$form['Glass panel 1.2 m']['before'], $form['Glass panel 1.2 m']['left']], 'what went out is still counted');
assert_eq(28.0, $form['Spigot']['left'], 'and the other lines are untouched');

// ---------------------------------------------------------------- change the open note
$f = QiDelivery::form($DB, $C, 0, $a['id']);
assert_eq(6.0, $byName($f)['Glass panel 1.2 m']['quantity'], 'the note opens with its own quantities');
assert_eq(14.0, $byName($f)['Glass panel 1.2 m']['left'], 'and can take up to what the other notes leave');
QiDelivery::save($DB, $C, $U, 0, $a['id'], ['driver' => 'Pieter'] + $base + ['lines' => $qty($f, ['Glass panel 1.2 m' => 10, 'Mesh Ref 193' => 80.5])]);
assert_eq(4.0, $byName(QiDelivery::form($DB, $C, $id))['Glass panel 1.2 m']['left'], 'the change counts');
assert_eq($a['number'], QiDelivery::note($DB, $C, $a['id'])['delivery_number'], 'same number');

// ---------------------------------------------------------------- the rest; a cancelled note frees its goods
$f = QiDelivery::form($DB, $C, $id);
$all = fn(array $f): array => array_map(fn($l) => ['key' => $l['key'], 'quantity' => $l['quantity']], $f['lines']);
$b = QiDelivery::save($DB, $C, $U, $id, 0, $base + ['lines' => $all($f)]);
assert_eq('ready', QiDelivery::forInvoice($DB, $C, $id)['state'], 'everything is on a note');
$rejects(fn() => QiDelivery::save($DB, $C, $U, $id, 0, $base + ['lines' => $qty($f, ['Spigot' => 1])]), 'nothing is left for a third note');
QiDelivery::cancel($DB, $C, $U, $b['id'], 'Truck broke down');
assert_eq(4.0, $byName(QiDelivery::form($DB, $C, $id))['Glass panel 1.2 m']['left'], 'cancelling frees its quantities');
$rejects(fn() => QiDelivery::deliver($DB, $C, $U, $b['id'], ['received_by' => 'X', 'received_on' => date('Y-m-d')]), 'a cancelled note cannot be delivered');
$c = QiDelivery::save($DB, $C, $U, $id, 0, $base + ['lines' => $all(QiDelivery::form($DB, $C, $id))]);
assert_eq('DN' . date('Y') . '-0003', $c['number'], 'a cancelled number is not used again');

// ---------------------------------------------------------------- delivered and signed
$im = imagecreatetruecolor(120, 40);
ob_start(); imagepng($im); $png = 'data:image/png;base64,' . base64_encode(ob_get_clean());
$rejects(fn() => QiDelivery::deliver($DB, $C, $U, $a['id'], ['received_by' => '', 'received_on' => date('Y-m-d')]), 'who received it is needed');
$rejects(fn() => QiDelivery::deliver($DB, $C, $U, $a['id'], ['received_by' => 'Thandi', 'received_on' => date('Y-m-d', strtotime('+2 days'))]), 'not in the future');
$rejects(fn() => QiDelivery::deliver($DB, $C, $U, $a['id'], ['received_by' => 'Thandi', 'received_on' => date('Y-m-d'), 'signature' => 'data:image/png;base64,' . base64_encode('<svg onload=alert(1)>')]), 'a signature must be a picture');
QiDelivery::deliver($DB, $C, $U, $a['id'], ['received_by' => 'Thandi Mokoena', 'received_on' => date('Y-m-d'), 'received_notes' => 'One corner chipped', 'signature' => $png]);
$m = QiDocument::load($DB, $C, 'delivery_note', $a['id']);
$html = DocHtml::render($m, QiTheme::defaults());
assert_true($m['status']['key'] === 'delivered' && str_contains($html, 'Thandi Mokoena') && str_contains($html, 'data:image/png;base64,') && str_contains($html, 'One corner chipped'), 'name, signature and remarks are on the paper');
assert_eq([], array_values(array_intersect(['deliver', 'edit', 'cancel'], $keys('delivery_note', $a['id']))), 'a delivered note is closed');
$rejects(fn() => QiDelivery::save($DB, $C, $U, 0, $a['id'], $base + ['lines' => []]), 'and cannot be changed');
QiDelivery::deliver($DB, $C, $U, $c['id'], ['received_by' => 'Thandi', 'received_on' => date('Y-m-d')]);
assert_eq('done', QiDelivery::forInvoice($DB, $C, $id)['state'], 'the invoice is delivered in full');
QiDelivery::undo($DB, $C, $U, $c['id']);
$n = QiDelivery::note($DB, $C, $c['id']);
assert_eq(['open', null], [$n['status'], $n['received_by']], 'a mistake can be undone');

// ---------------------------------------------------------------- renamed line: its earlier delivery is reported, and stays on its own note
assert_eq($before, $ledger(), 'the ledger did not move');
$ed = QiEditor::payload($DB, $C, 'admin', 'invoice', $id);
foreach ($ed['doc']['rows'] as &$r) if (($r['description'] ?? '') === 'Spigot') $r['description'] = 'Spigot, square';
unset($r);
QiWriter::save($DB, $C, $U, 'invoice', ['id' => $id, 'version' => $ed['version']] + $ed['doc']);
$before = $ledger(); // the edit re-posts the invoice
$f = QiDelivery::form($DB, $C, $id);
assert_eq([['number' => $c['number'], 'description' => 'Spigot', 'quantity' => 28.0, 'unit' => 'ea']], $f['gone'], 'a delivery of a line that was renamed is reported');
$f = QiDelivery::form($DB, $C, 0, $c['id']);
QiDelivery::save($DB, $C, $U, 0, $c['id'], ['driver' => 'Anna'] + $base + ['lines' => $all($f)]);
$names = array_column(array_filter(QiDocument::load($DB, $C, 'delivery_note', $c['id'])['rows'], fn($r) => $r['kind'] === 'item'), 'qty', 'description');
assert_eq(28.0, $names['Spigot'] ?? null, 'changing the driver does not lose a line the invoice no longer has');

// ---------------------------------------------------------------- email wording, no effect on money, tenants, void
$mail = QiMail::compose($DB, $C, $U, 'delivery_note', $a['id']);
assert_true(str_contains($mail['subject'], $a['number']) && str_contains($mail['subject'], $inv['number']), 'the email names the note and the invoice');
assert_true(!str_contains($mail['subject'] . $mail['body'], '{'), 'and every placeholder is filled in');
QiMail::sendDocument($DB, $C, $U, 'delivery_note', $a['id'], ['to' => 'site@example.com']); // no mailbox here: refused, and logged
$log = QiMail::history($DB, $C, 'delivery_note', $a['id']);
assert_true(count($log) === 1 && $log[0]['status'] === 'failed' && $log[0]['to'] === 'site@example.com', 'the email log takes delivery notes');
$DB->prepare("INSERT INTO email_links (email_id, linked_type, linked_id, created_by, created_at, company_id) VALUES (1, 'delivery_note', ?, ?, NOW(), ?)")->execute([$a['id'], $U, $C]);
assert_eq('delivery_note', $DB->query('SELECT linked_type FROM email_links ORDER BY link_id DESC LIMIT 1')->fetchColumn(), 'and so do email links');
$DB->exec("DELETE FROM email_links WHERE linked_type = 'delivery_note'");
assert_eq($before, $ledger(), 'the ledger did not move');
QiActions::recordPayment($DB, $C, $U, $id, ['amount' => 100, 'date' => date('Y-m-d'), 'method' => 'eft']);
assert_true(in_array('delivery', $keys('invoice', $id), true), 'offered on a part-paid invoice');
$left = (float)$DB->query("SELECT balance_due FROM invoices WHERE id = $id")->fetchColumn();
QiActions::recordPayment($DB, $C, $U, $id, ['amount' => $left, 'date' => date('Y-m-d'), 'method' => 'eft']);
assert_eq('paid', $DB->query("SELECT status FROM invoices WHERE id = $id")->fetchColumn(), 'the invoice is paid');
assert_true(in_array('delivery', $keys('invoice', $id), true), 'offered on a paid invoice');
$rejects(fn() => QiDelivery::form($DB, $C + 9999, $id), 'another company cannot see the invoice');
$rejects(fn() => QiDelivery::note($DB, $C + 9999, $a['id']), 'or the note');
assert_true(QiDocument::load($DB, $C + 9999, 'delivery_note', $a['id']) === null, 'or its paper');

$inv2 = (int)QiWriter::save($DB, $C, $U, 'invoice', ['customer_id' => $cust, 'issue_date' => date('Y-m-d'), 'due_date' => date('Y-m-d', strtotime('+30 days')),
    'rows' => [$item('Panel', 2, 50), $item('Panel', 3, 50)]])['id'];
$f = QiDelivery::form($DB, $C, $inv2);
$d = QiDelivery::save($DB, $C, $U, $inv2, 0, $base + ['lines' => [['key' => $f['lines'][1]['key'], 'quantity' => 3]]]);
$ed = QiEditor::payload($DB, $C, 'admin', 'invoice', $inv2);
QiWriter::save($DB, $C, $U, 'invoice', ['id' => $inv2, 'version' => $ed['version']] + $ed['doc']);
$left = array_column(QiDelivery::form($DB, $C, $inv2)['lines'], 'left');
assert_eq([2.0, 0.0], $left, 'two lines with the same words: the delivery lands on the one it fits');
QiActions::voidInvoice($DB, $C, $U, $inv2, 'Test');
assert_true(!in_array('delivery', $keys('invoice', $inv2), true), 'not offered on a void invoice');
$rejects(fn() => QiDelivery::form($DB, $C, $inv2), 'nor accepted');
assert_true(QiView::payload($DB, $C, $U, 'admin', 'delivery_note', $d['id'])['invoice']['void'], 'its notes say the invoice is void');

test_done('qi delivery notes');
