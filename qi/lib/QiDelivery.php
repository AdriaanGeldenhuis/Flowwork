<?php
/**
 * QiDelivery — delivery notes for issued invoices.
 *
 * An issued invoice can have any number of delivery notes, so an order can go
 * out in parts. Each note carries its own copy of the lines (description,
 * unit, quantities; never a price) and of the address, so it keeps saying what
 * it said when the invoice or the customer is edited later.
 *
 * What is still to go out per invoice line = invoiced quantity − what is on
 * the invoice's other notes that are not cancelled. A note can never take more
 * than that; the invoice row is locked while a note is written, so two people
 * cannot put the same goods on two notes.
 *
 * Status: open (to deliver) → delivered (who received it, when, optionally
 * their signature) or cancelled (its quantities are free again). Delivery
 * notes never touch the invoice's totals, stock or the ledger.
 */

require_once __DIR__ . '/QiDocument.php';
require_once __DIR__ . '/QiWriter.php';
require_once __DIR__ . '/QiActions.php';
require_once __DIR__ . '/QiActivity.php';
require_once __DIR__ . '/LineHeadings.php';
require_once __DIR__ . '/InvoiceDeleteHelper.php';
require_once __DIR__ . '/SequenceAllocator.php';

final class QiDelivery
{
    /** Invoices that goods can be delivered against: issued, and not void. */
    public const INVOICE_STATUSES = ['sent', 'viewed', 'overdue', 'part-paid', 'paid', 'uncollectible', 'written_off', 'refunded'];

    private const MAX_SIGNATURE_BYTES = 400000;

    public static function deliverable(array $invoice): bool
    {
        return empty($invoice['deleted_at']) && in_array((string)$invoice['status'], self::INVOICE_STATUSES, true);
    }

    // =============================================================== reading

    /**
     * The invoice's delivery notes and how far it is (document page).
     * state: none | part | ready (everything is on a note, not all delivered) | done
     * @return array{state:string, left:int, open:int, notes:array}
     */
    public static function forInvoice(PDO $db, int $companyId, int $invoiceId): array
    {
        $st = $db->prepare("SELECT n.*, (SELECT COUNT(*) FROM delivery_note_lines l WHERE l.delivery_note_id = n.id) AS line_count
                              FROM delivery_notes n WHERE n.invoice_id = ? AND n.company_id = ? ORDER BY n.id");
        $st->execute([$invoiceId, $companyId]);
        $notes = array_map(fn($n) => [
            'id' => (int)$n['id'], 'number' => $n['delivery_number'], 'date' => $n['delivery_date'], 'lines' => (int)$n['line_count'],
            'received_by' => (string)($n['received_by'] ?? ''), 'received_on' => $n['received_on'], 'status' => QiDocument::status('delivery_note', $n),
        ], $st->fetchAll(PDO::FETCH_ASSOC));
        $open = count(array_filter($notes, fn($n) => $n['status']['key'] === 'open'));
        $active = $open + count(array_filter($notes, fn($n) => $n['status']['key'] === 'delivered'));
        $left = count(array_filter(self::position($db, $companyId, $invoiceId)['lines'], fn($l) => $l['left'] > 0));
        return ['state' => $active === 0 ? 'none' : ($left > 0 ? 'part' : ($open > 0 ? 'ready' : 'done')), 'left' => $left, 'open' => $open, 'notes' => $notes];
    }

    /** Everything the delivery note dialog needs: a new note for an invoice, or an open note to change. */
    public static function form(PDO $db, int $companyId, int $invoiceId, int $noteId = 0): array
    {
        $note = $noteId > 0 ? self::note($db, $companyId, $noteId) : null;
        if ($note) {
            self::assertOpen($note, 'changed');
            $invoiceId = (int)$note['invoice_id'];
        }
        $inv = self::invoice($db, $companyId, $invoiceId);
        $p = self::position($db, $companyId, $invoiceId, $noteId);
        $lines = array_map(fn($l) => ['quantity' => $note ? $l['here'] : $l['left']] + $l, $p['lines']);

        // Where it goes: what this invoice's last note said, else the customer's delivery address
        $addresses = self::addresses($db, $companyId, (int)$inv['customer_id']);
        $contacts = self::contacts($db, $companyId, (int)$inv['customer_id'], (int)($inv['contact_id'] ?? 0));
        $last = $note;
        if (!$last) {
            $st = $db->prepare("SELECT * FROM delivery_notes WHERE invoice_id = ? AND company_id = ? AND status <> 'cancelled' ORDER BY id DESC LIMIT 1");
            $st->execute([$invoiceId, $companyId]);
            $last = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        }
        $recent = function (string $col) use ($db, $companyId): array {
            $st = $db->prepare("SELECT `$col` FROM delivery_notes WHERE company_id = ? AND `$col` IS NOT NULL AND `$col` <> '' GROUP BY `$col` ORDER BY MAX(id) DESC LIMIT 12");
            $st->execute([$companyId]);
            return $st->fetchAll(PDO::FETCH_COLUMN);
        };
        return [
            'invoice' => ['id' => $invoiceId, 'number' => $inv['invoice_number'], 'date' => $inv['issue_date']],
            'note' => $note ? ['id' => (int)$note['id'], 'number' => $note['delivery_number']] : null,
            'lines' => $lines,
            'gone' => $p['gone'],
            'addresses' => $addresses,
            'contacts' => $contacts,
            'deliver_to' => $last ? (string)$last['deliver_to'] : ($addresses[0]['text'] ?? ''),
            'contact_name' => $last ? (string)$last['contact_name'] : ($contacts[0]['name'] ?? ''),
            'contact_phone' => $last ? (string)$last['contact_phone'] : ($contacts[0]['phone'] ?? ''),
            'delivery_date' => $note ? $note['delivery_date'] : date('Y-m-d'),
            'reference' => $note ? (string)$note['reference'] : trim((string)($inv['reference'] ?? '')),
            'driver' => $note ? (string)$note['driver'] : '',
            'vehicle' => $note ? (string)$note['vehicle'] : '',
            'notes' => $note ? (string)$note['notes'] : '',
            'recent' => ['drivers' => $recent('driver'), 'vehicles' => $recent('vehicle')],
        ];
    }

    // =============================================================== writing

    /**
     * Create a note for an invoice ($noteId = 0), or change an open one.
     * $in: delivery_date, deliver_to, contact_name, contact_phone, reference,
     * driver, vehicle, notes, lines [{key, quantity}] (keys from form()).
     * @return array{id:int, number:string}
     */
    public static function save(PDO $db, int $companyId, int $userId, int $invoiceId, int $noteId, array $in): array
    {
        $date = QiWriter::dateOf($in['delivery_date'] ?? null);
        if ($date === null) throw new QiInvalid('Choose the delivery date.', 'delivery_date');
        $f = [
            'delivery_date' => $date,
            'deliver_to' => QiWriter::text($in['deliver_to'] ?? '', 1000, true),
            'contact_name' => QiWriter::text($in['contact_name'] ?? '', 120),
            'contact_phone' => QiWriter::text($in['contact_phone'] ?? '', 64),
            'reference' => QiWriter::text($in['reference'] ?? '', 120),
            'driver' => QiWriter::text($in['driver'] ?? '', 120),
            'vehicle' => QiWriter::text($in['vehicle'] ?? '', 60),
            'notes' => QiWriter::text($in['notes'] ?? '', 4000, true),
        ];
        $wanted = [];
        foreach (is_array($in['lines'] ?? null) ? array_slice($in['lines'], 0, QiWriter::MAX_ROWS) : [] as $l) {
            if (!is_array($l) || !is_string($l['key'] ?? null)) continue;
            $qty = QiWriter::numOf($l['quantity'] ?? null, 3);
            if ($qty === null || $qty < 0) throw new QiInvalid('A quantity to deliver is not a number.', 'qty_' . $l['key']);
            if ($qty > 0) $wanted[$l['key']] = $qty;
        }
        if (!$wanted) throw new QiInvalid('Enter how many of at least one line you are delivering.', 'lines');

        if ($noteId > 0) $invoiceId = (int)self::note($db, $companyId, $noteId)['invoice_id'];
        $db->beginTransaction();
        try {
            // always the invoice first, then the note: one order of locks for everyone
            $inv = self::invoice($db, $companyId, $invoiceId);
            $note = null;
            if ($noteId > 0) {
                $note = self::note($db, $companyId, $noteId);
                self::assertOpen($note, 'changed');
            }
            $rows = [];
            foreach (self::position($db, $companyId, $invoiceId, $noteId)['lines'] as $l) {
                $qty = $wanted[$l['key']] ?? 0.0;
                unset($wanted[$l['key']]);
                if ($qty <= 0) continue;
                if ($qty > $l['left'] + 0.0004) {
                    $name = mb_strimwidth(strtok($l['description'], "\n") ?: 'This line', 0, 60, '…');
                    throw new QiInvalid($l['left'] > 0 ? 'Only ' . QiMoney::qty($l['left']) . ' of "' . $name . '" is still to be delivered.'
                                                       : '"' . $name . '" is already on a delivery note in full.', 'qty_' . $l['key']);
                }
                $rows[] = ['quantity' => $qty] + $l;
            }
            // a line that is not there any more: the invoice was edited while the dialog was open
            if ($wanted) throw new QiInvalid('The invoice changed while you were busy. Open the delivery note again to see its current lines.', 'lines', 409);

            if ($note) {
                $number = (string)$note['delivery_number'];
                $set = implode(', ', array_map(fn($k) => "`$k` = ?", array_keys($f)));
                $db->prepare("UPDATE delivery_notes SET $set, updated_at = NOW() WHERE id = ? AND company_id = ?")
                   ->execute([...array_map(fn($v) => self::orNull($v), array_values($f)), $noteId, $companyId]);
                $db->prepare("DELETE FROM delivery_note_lines WHERE delivery_note_id = ?")->execute([$noteId]);
            } else {
                [$number] = (new SequenceAllocator($db))->allocate($companyId, 'delivery_note', $date, true);
                $cols = implode(', ', array_map(fn($k) => "`$k`", array_keys($f)));
                $db->prepare("INSERT INTO delivery_notes (company_id, invoice_id, customer_id, delivery_number, created_by, $cols) VALUES (?, ?, ?, ?, ?" . str_repeat(', ?', count($f)) . ")")
                   ->execute([$companyId, $invoiceId, (int)$inv['customer_id'], $number, $userId ?: null, ...array_map(fn($v) => self::orNull($v), array_values($f))]);
                $noteId = (int)$db->lastInsertId();
            }
            $ins = $db->prepare("INSERT INTO delivery_note_lines (delivery_note_id, invoice_line_id, heading, item_description, unit, qty_ordered, qty_before, quantity, sort_order) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
            foreach ($rows as $i => $r) {
                $ins->execute([$noteId, $r['line_id'], self::orNull($r['heading']), $r['description'], self::orNull($r['unit']), $r['ordered'], $r['before'], $r['quantity'], $i + 1]);
            }
            $what = count($rows) === 1 ? '1 line' : count($rows) . ' lines';
            QiActivity::log($db, $companyId, 'delivery_note', $noteId, $note ? 'edited' : 'created', $what . ' of invoice ' . $inv['invoice_number'], $userId);
            if (!$note) QiActivity::log($db, $companyId, 'invoice', $invoiceId, 'delivery_note', $number . ' · ' . $what, $userId);
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
        QiActions::after($db, $companyId, $userId, 'delivery_note', $noteId);
        return ['id' => $noteId, 'number' => $number];
    }

    /** The goods arrived. $in: received_by, received_on, received_notes, signature (PNG data URL, optional). */
    public static function deliver(PDO $db, int $companyId, int $userId, int $noteId, array $in): array
    {
        $by = QiWriter::text($in['received_by'] ?? '', 120);
        if ($by === '') throw new QiInvalid('Enter who received the goods.', 'received_by');
        $on = QiWriter::dateOf($in['received_on'] ?? null);
        if ($on === null) throw new QiInvalid('Choose the date the goods were received.', 'received_on');
        if ($on > date('Y-m-d')) throw new QiInvalid('The goods cannot have been received in the future.', 'received_on');
        $remarks = QiWriter::text($in['received_notes'] ?? '', 500);
        $png = self::signature($in['signature'] ?? '');
        return self::change($db, $companyId, $userId, $noteId, function (array $n) use ($db, $companyId, $userId, $noteId, $by, $on, $remarks, $png) {
            self::assertOpen($n, 'marked as delivered');
            $db->prepare("UPDATE delivery_notes SET status = 'delivered', received_by = ?, received_on = ?, received_notes = ?, signature_png = ?, updated_at = NOW() WHERE id = ? AND company_id = ?")
               ->execute([$by, $on, self::orNull($remarks), $png, $noteId, $companyId]);
            $detail = 'Received by ' . $by . ' on ' . date('j M Y', strtotime($on)) . ($png !== null ? ', signed' : '');
            QiActivity::log($db, $companyId, 'delivery_note', $noteId, 'delivered', $detail . ($remarks !== '' ? '. ' . $remarks : ''), $userId);
            QiActivity::log($db, $companyId, 'invoice', (int)$n['invoice_id'], 'delivered', $n['delivery_number'] . ' · ' . $detail, $userId);
        });
    }

    /** Marked as delivered by mistake: to deliver again. The receipt (name, date, signature) is removed. */
    public static function undo(PDO $db, int $companyId, int $userId, int $noteId): array
    {
        return self::change($db, $companyId, $userId, $noteId, function (array $n) use ($db, $companyId, $userId, $noteId) {
            if ($n['status'] !== 'delivered') throw new QiInvalid('This delivery note is not marked as delivered.');
            $db->prepare("UPDATE delivery_notes SET status = 'open', received_by = NULL, received_on = NULL, received_notes = NULL, signature_png = NULL, updated_at = NOW() WHERE id = ? AND company_id = ?")
               ->execute([$noteId, $companyId]);
            $was = 'Was received by ' . $n['received_by'] . ' on ' . date('j M Y', strtotime((string)$n['received_on']));
            InvoiceDeleteHelper::log($db, $companyId, $userId, 'delivery_note_reopened', ['delivery_note_id' => $noteId, 'number' => $n['delivery_number'], 'received_by' => $n['received_by'], 'received_on' => $n['received_on']]);
            QiActivity::log($db, $companyId, 'delivery_note', $noteId, 'undelivered', $was, $userId);
            QiActivity::log($db, $companyId, 'invoice', (int)$n['invoice_id'], 'undelivered', $n['delivery_number'], $userId);
        });
    }

    /** Not going out after all; its quantities can go on another note. The number stays used. */
    public static function cancel(PDO $db, int $companyId, int $userId, int $noteId, string $reason): array
    {
        $reason = QiWriter::text($reason, 255);
        return self::change($db, $companyId, $userId, $noteId, function (array $n) use ($db, $companyId, $userId, $noteId, $reason) {
            self::assertOpen($n, 'cancelled');
            $db->prepare("UPDATE delivery_notes SET status = 'cancelled', updated_at = NOW() WHERE id = ? AND company_id = ?")->execute([$noteId, $companyId]);
            InvoiceDeleteHelper::log($db, $companyId, $userId, 'delivery_note_cancelled', ['delivery_note_id' => $noteId, 'number' => $n['delivery_number'], 'reason' => $reason]);
            QiActivity::log($db, $companyId, 'delivery_note', $noteId, 'cancelled', $reason ?: null, $userId);
            QiActivity::log($db, $companyId, 'invoice', (int)$n['invoice_id'], 'delivery_note', $n['delivery_number'] . ' cancelled' . ($reason !== '' ? ': ' . $reason : ''), $userId);
        });
    }

    /** After it was emailed (the signed copy too, so any status but cancelled). */
    public static function markSent(PDO $db, int $companyId, int $userId, int $noteId, string $detail): void
    {
        $db->prepare("UPDATE delivery_notes SET sent_at = NOW(), updated_at = updated_at WHERE id = ? AND company_id = ?")->execute([$noteId, $companyId]);
        QiActivity::log($db, $companyId, 'delivery_note', $noteId, 'sent', $detail, $userId);
    }

    /** One note of this company; locked when inside a transaction. */
    public static function note(PDO $db, int $companyId, int $noteId): array
    {
        $n = QiWriter::lockRow($db, $companyId, 'delivery_note', $noteId);
        if (!$n) throw new QiInvalid('Delivery note not found', '', 404);
        return $n;
    }

    // =============================================================== helpers

    private static function change(PDO $db, int $companyId, int $userId, int $noteId, callable $write): array
    {
        $invoiceId = (int)self::note($db, $companyId, $noteId)['invoice_id'];
        $db->beginTransaction();
        try {
            QiWriter::lockRow($db, $companyId, 'invoice', $invoiceId);
            $write(self::note($db, $companyId, $noteId));
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
        QiActions::after($db, $companyId, $userId, 'delivery_note', $noteId);
        return ['status' => self::note($db, $companyId, $noteId)['status']];
    }

    private static function invoice(PDO $db, int $companyId, int $invoiceId): array
    {
        $inv = QiWriter::lockRow($db, $companyId, 'invoice', $invoiceId);
        if (!$inv) throw new QiInvalid('Invoice not found', '', 404);
        if (!self::deliverable($inv)) {
            throw new QiInvalid($inv['status'] === 'draft' ? 'Issue the invoice first; then you can make a delivery note for it.' : 'This invoice was voided or deleted, so nothing can be delivered against it.');
        }
        return $inv;
    }

    private static function assertOpen(array $note, string $what): void
    {
        if ($note['status'] !== 'open') throw new QiInvalid('This delivery note is already ' . ($note['status'] === 'cancelled' ? 'cancelled' : 'delivered') . ', so it cannot be ' . $what . '.');
    }

    /**
     * The invoice's lines with what is on notes already. $noteId: the note being
     * changed; its own quantities are 'here' instead of 'before'.
     *
     * Editing an invoice replaces its lines (they get new ids), so an earlier
     * note's line is found again by its description and unit. What cannot be
     * found (renamed or removed since) is reported in 'gone', and stays on the
     * note being changed as a line of its own.
     */
    private static function position(PDO $db, int $companyId, int $invoiceId, int $noteId = 0): array
    {
        $st = $db->prepare("SELECT id, item_description, quantity, unit, unit_price, sort_order FROM invoice_lines WHERE invoice_id = ? ORDER BY sort_order, id");
        $st->execute([$invoiceId]);
        $lines = [];
        $heading = '';
        foreach (LineHeadings::merge($st->fetchAll(PDO::FETCH_ASSOC), LineHeadings::fetch($db, 'invoice', $invoiceId)) as $r) {
            if ($r['_kind'] === 'heading') { $heading = trim((string)$r['title']); continue; }
            // a discount or a returned item on its own line is money, not goods to deliver
            if ((float)$r['quantity'] <= 0 || (float)$r['unit_price'] < 0) continue;
            $lines[(int)$r['id']] = [
                'key' => 'l' . (int)$r['id'], 'line_id' => (int)$r['id'], 'heading' => $heading, 'description' => trim((string)$r['item_description']),
                'unit' => trim((string)$r['unit']), 'ordered' => (float)$r['quantity'], 'before' => 0.0, 'here' => 0.0,
            ];
        }

        $st = $db->prepare("SELECT l.*, n.delivery_number FROM delivery_note_lines l JOIN delivery_notes n ON n.id = l.delivery_note_id
                             WHERE n.invoice_id = ? AND n.company_id = ? AND n.status <> 'cancelled' ORDER BY n.id, l.sort_order, l.id");
        $st->execute([$invoiceId, $companyId]);
        $noted = $st->fetchAll(PDO::FETCH_ASSOC);
        $norm = fn(string $d, ?string $u): string => mb_strtolower(preg_replace('/\s+/u', ' ', trim($d))) . "\0" . mb_strtolower(trim((string)$u));
        $byText = [];
        foreach ($lines as $id => $l) $byText[$norm($l['description'], $l['unit'])][] = $id;
        // lines that still have their id first, so a guess by text never takes their room
        usort($noted, fn($a, $b) => (int)!isset($lines[(int)$a['invoice_line_id']]) <=> (int)!isset($lines[(int)$b['invoice_line_id']]));

        $gone = [];
        $own = [];
        foreach ($noted as $n) {
            $here = (int)$n['delivery_note_id'] === $noteId;
            $qty = (float)$n['quantity'];
            $target = isset($lines[(int)$n['invoice_line_id']]) ? (int)$n['invoice_line_id'] : null;
            if ($target === null) {
                $same = $byText[$norm((string)$n['item_description'], $n['unit'])] ?? [];
                $room = fn(int $id): float => $lines[$id]['ordered'] - $lines[$id]['before'] - $lines[$id]['here'];
                foreach ($same as $id) if ($room($id) >= $qty - 0.0004) { $target = $id; break; }
                $target ??= $same[0] ?? null;
            }
            if ($target !== null) {
                $lines[$target][$here ? 'here' : 'before'] += $qty;
            } elseif ($here) {
                $own[] = [
                    'key' => 'n' . (int)$n['id'], 'line_id' => null, 'heading' => trim((string)$n['heading']), 'description' => (string)$n['item_description'],
                    'unit' => trim((string)$n['unit']), 'ordered' => (float)$n['qty_ordered'], 'before' => (float)$n['qty_before'], 'here' => $qty, 'left' => $qty,
                ];
            } else {
                $gone[] = ['number' => $n['delivery_number'], 'description' => strtok((string)$n['item_description'], "\n") ?: '', 'quantity' => $qty, 'unit' => trim((string)$n['unit'])];
            }
        }
        foreach ($lines as &$l) $l['left'] = max(0.0, round($l['ordered'] - $l['before'], 3));
        unset($l);
        return ['lines' => [...array_values($lines), ...$own], 'gone' => $gone];
    }

    /** The customer's addresses, best place to deliver first. */
    private static function addresses(PDO $db, int $companyId, int $customerId): array
    {
        $st = $db->prepare("SELECT * FROM crm_addresses WHERE account_id = ? AND company_id = ? ORDER BY FIELD(type, 'shipping', 'site', 'head_office', 'billing'), id LIMIT 30");
        $st->execute([$customerId, $companyId]);
        $labels = ['shipping' => 'Delivery', 'site' => 'Site', 'head_office' => 'Head office', 'billing' => 'Billing'];
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $a) {
            $text = implode("\n", QiDocument::addressLines($a));
            if ($text !== '') $out[] = ['label' => ($labels[$a['type']] ?? 'Address') . ': ' . str_replace("\n", ', ', $text), 'text' => $text];
        }
        return $out;
    }

    /** People to ask for on site: the invoice's contact first, then the customer's main contact. */
    private static function contacts(PDO $db, int $companyId, int $customerId, int $contactId): array
    {
        $st = $db->prepare("SELECT first_name, last_name, phone, mobile FROM crm_contacts WHERE account_id = ? AND company_id = ? ORDER BY (id = ?) DESC, is_primary DESC, id LIMIT 30");
        $st->execute([$customerId, $companyId, $contactId]);
        return array_values(array_filter(array_map(fn($c) => [
            'name' => trim($c['first_name'] . ' ' . $c['last_name']),
            'phone' => trim((string)$c['mobile']) ?: trim((string)$c['phone']),
        ], $st->fetchAll(PDO::FETCH_ASSOC)), fn($c) => $c['name'] !== ''));
    }

    /** A drawn signature: a small PNG, redrawn here so nothing but its pixels is stored. Null when there is none. */
    private static function signature($data): ?string
    {
        if (!is_string($data) || $data === '') return null;
        $bad = new QiInvalid('The signature could not be read. Clear it and sign again.', 'signature');
        if (!str_starts_with($data, 'data:image/png;base64,') || strlen($data) > self::MAX_SIGNATURE_BYTES * 4 / 3 + 100) throw $bad;
        $bytes = base64_decode(substr($data, 22), true);
        $info = $bytes ? @getimagesizefromstring($bytes) : false;
        if (!$info || $info[2] !== IMAGETYPE_PNG || $info[0] > 3000 || $info[1] > 2000) throw $bad;
        $im = @imagecreatefromstring($bytes);
        if (!$im) throw $bad;
        imagealphablending($im, false);
        imagesavealpha($im, true);
        ob_start();
        imagepng($im, null, 9);
        $png = (string)ob_get_clean();
        imagedestroy($im);
        return $png !== '' ? $png : throw $bad;
    }

    private static function orNull(string $v): ?string
    {
        return $v === '' ? null : $v;
    }
}
