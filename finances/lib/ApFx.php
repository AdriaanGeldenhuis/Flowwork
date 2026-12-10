<?php
// finances/lib/ApFx.php
//
// Supplier documents in another currency (the books stay in rand, s25D).
// A bill or supplier credit is posted at its own rate: the payables control
// account moves by ROUND(total × rate, 2). Each payment or credit applied to
// it relieves amount × the bill's rate, and the one that settles the bill
// relieves whatever is left of what the bill posted, so a settled bill
// leaves nothing behind in the control account, not even a cent. The same
// sum is used by the posting engine and by the payables tie-out, so the
// ledger and the open documents agree to the cent. A rand document has rate
// 1, where all of this gives the plain amounts.

final class ApFx
{
    private static ?bool $ready = null;

    /** The currency columns are in place (FinSchema adds them); without them supplier documents stay in rand. */
    public static function ready(PDO $db): bool
    {
        if (self::$ready === null) {
            require_once __DIR__ . '/FinSchema.php';
            $b = FinSchema::columns($db, 'ap_bills');
            $c = FinSchema::columns($db, 'vendor_credits');
            $p = FinSchema::columns($db, 'ap_payments');
            self::$ready = isset($b['exchange_rate'], $c['currency'], $c['exchange_rate'], $p['currency']);
        }
        return self::$ready;
    }

    /** For tests: look at the columns again. */
    public static function forget(): void
    {
        self::$ready = null;
    }

    /** [currency, rate] of a stored bill, credit or payment row: rand at 1 when there is no foreign rate. */
    public static function of(array $row): array
    {
        $cur = strtoupper(trim((string)($row['currency'] ?? 'ZAR'))) ?: 'ZAR';
        $rate = (float)($row['exchange_rate'] ?? 0);
        if ($cur === 'ZAR' || $rate <= 0) return ['ZAR', 1.0];
        return [$cur, $rate];
    }

    /** What a document of $total (its own currency) put into the control account, in rand. */
    public static function docZar(float $total, float $rate): float
    {
        return round($total * $rate, 2);
    }

    /**
     * Every payment and credit applied to a bill, oldest first:
     * [key ('p<allocation id>' or 'c<allocation id>'), amount, date].
     * A payment counts on its payment date, a credit on the day it was applied.
     * Only posted payments count, and the one being posted ($postingPaymentId).
     */
    public static function billAllocations(PDO $db, int $billId, int $postingPaymentId = 0): array
    {
        $st = $db->prepare("SELECT CONCAT('p', apa.id) k, apa.amount a, p.payment_date d, apa.created_at t, 0 o, apa.id i
                              FROM ap_payment_allocations apa JOIN ap_payments p ON p.id = apa.ap_payment_id
                             WHERE apa.bill_id = ? AND (p.journal_id IS NOT NULL OR p.id = ?)
                            UNION ALL
                            SELECT CONCAT('c', vca.id), vca.amount, DATE(vca.created_at), vca.created_at, 1, vca.id
                              FROM vendor_credit_allocations vca JOIN vendor_credits vc ON vc.id = vca.credit_id
                             WHERE vca.bill_id = ? AND vc.journal_id IS NOT NULL AND vc.status <> 'cancelled'
                             ORDER BY t, o, i");
        $st->execute([$billId, $postingPaymentId, $billId]);
        return array_map(fn($r) => [(string)$r['k'], (float)$r['a'], (string)$r['d']], $st->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Every application of a supplier credit to bills, oldest first: [key 'c<allocation id>', amount, date]. */
    public static function creditAllocations(PDO $db, int $creditId): array
    {
        $st = $db->prepare("SELECT id, amount, DATE(created_at) d FROM vendor_credit_allocations WHERE credit_id = ? ORDER BY created_at, id");
        $st->execute([$creditId]);
        return array_map(fn($r) => ['c' . $r['id'], (float)$r['amount'], (string)$r['d']], $st->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * The rand share of one allocation ($key) of a document of $total at
     * $rate: amount × rate, and on the allocation that settles the document
     * (the last one, once the allocations add up to the total) the rest of
     * what the document posted.
     */
    public static function share(float $total, float $rate, array $allocs, string $key): float
    {
        $sumC = 0;
        $others = 0.0;
        $mine = null;
        $last = null;
        foreach ($allocs as [$k, $amount]) {
            $sumC += (int)round($amount * 100);
            $last = $k;
            if ($k === $key) $mine = $amount;
            else $others += round($amount * $rate, 2);
        }
        if ($mine === null) return 0.0;
        if ($last === $key && $sumC >= (int)round($total * 100)) return round(self::docZar($total, $rate) - $others, 2);
        return round($mine * $rate, 2);
    }

    /** Rand still open on a document as at $asOf: what it posted less the shares of allocations dated on or before then. */
    public static function openZar(float $total, float $rate, array $allocs, string $asOf): float
    {
        $open = self::docZar($total, $rate);
        foreach ($allocs as [$k, , $date]) {
            if ($date <= $asOf) $open -= self::share($total, $rate, $allocs, $k);
        }
        return round($open, 2);
    }
}
