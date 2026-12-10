<?php
// /finances/ajax/dashboard_stats.php
require_once __DIR__ . '/../../init.php';
require_once __DIR__ . '/../../auth_gate.php';
require_once __DIR__ . '/../permissions.php';
requireRoles(['admin', 'bookkeeper', 'viewer']);
// Include AccountsMap to resolve dynamic GL codes
require_once __DIR__ . '/../lib/AccountsMap.php';

header('Content-Type: application/json');

// Ensure a company context exists
$companyId = $_SESSION['company_id'] ?? null;

if (!$companyId) {
    echo json_encode(['ok' => false, 'error' => 'Not authenticated']);
    exit;
}

try {
    // Resolve account codes from company settings (with sensible defaults)
    $accountsMap = new AccountsMap($DB, (int)$companyId);
    $arCode       = $accountsMap->get('finance_ar_account_id', '1100');
    $apCode       = $accountsMap->get('finance_ap_account_id', '2010');
    $vatOutCode   = $accountsMap->get('finance_vat_output_account_id', '2110');
    $vatInCode    = $accountsMap->get('finance_vat_input_account_id', '2120');

    // 1. Cash & Bank: Sum current balances from active bank accounts
    $stmt = $DB->prepare("SELECT COALESCE(SUM(current_balance_cents),0) AS cash_cents FROM gl_bank_accounts WHERE company_id = ? AND is_active = 1");
    $stmt->execute([$companyId]);
    $cash_cents = (int)$stmt->fetchColumn();

    // 2. Accounts Receivable: outstanding on OPEN invoices only (mirrors
    // finances/index.php): not soft-deleted, status outside the draft/closed
    // family, balance_due > 0, and converted to ZAR at the invoice's rate.
    $stmt = $DB->prepare("
        SELECT COALESCE(SUM(balance_due * COALESCE(NULLIF(exchange_rate,0),1)), 0)
        FROM invoices
        WHERE company_id = ? AND deleted_at IS NULL
          AND status NOT IN ('draft','paid','cancelled','written_off','uncollectible','refunded')
          AND balance_due > 0
    ");
    $stmt->execute([$companyId]);
    $ar_open = (float)$stmt->fetchColumn();
    $ar_cents = (int)round($ar_open * 100);

    // 3. Accounts Payable: Sum outstanding balances on supplier bills (in rand: a foreign bill at its rate)
    require_once __DIR__ . '/../lib/ApFx.php';
    $apFx = ApFx::ready($DB) ? "(CASE WHEN COALESCE(b.currency, 'ZAR') = 'ZAR' THEN 1 ELSE COALESCE(NULLIF(b.exchange_rate, 0), 1) END)" : '1';
    $stmt = $DB->prepare("
        SELECT COALESCE(SUM(GREATEST(0, b.total - IFNULL(paid.total_paid,0) - IFNULL(vc.total_credit,0)) * $apFx), 0) AS ap_open
        FROM ap_bills b
        LEFT JOIN (
            SELECT pa.bill_id, SUM(pa.amount) AS total_paid
            FROM ap_payment_allocations pa
            JOIN ap_payments p ON p.id = pa.ap_payment_id AND p.company_id = ?
            GROUP BY pa.bill_id
        ) paid ON paid.bill_id = b.id
        LEFT JOIN (
            SELECT vca.bill_id, SUM(vca.amount) AS total_credit
            FROM vendor_credit_allocations vca
            JOIN vendor_credits vc ON vc.id = vca.credit_id AND vc.company_id = ?
            GROUP BY vca.bill_id
        ) vc ON vc.bill_id = b.id
        WHERE b.company_id = ? AND b.status NOT IN ('paid','draft','review','cancelled','void','blocked')
    ");
    $stmt->execute([$companyId, $companyId, $companyId]);
    $ap_open = (float)$stmt->fetchColumn();
    $ap_cents = (int)round($ap_open * 100);

    // 4. Net Profit (This Month) – profit & loss for the current month (MTD)
    date_default_timezone_set('Africa/Johannesburg');
    $today = new DateTimeImmutable('today');
    $monthStart = $today->modify('first day of this month')->format('Y-m-d');
    $monthEnd   = $today->format('Y-m-d');
    // Sum revenue and expense accounts using journal_lines
    $stmt = $DB->prepare("
        SELECT
            COALESCE(SUM(CASE WHEN ga.account_type = 'revenue' THEN (jl.credit - jl.debit) ELSE 0 END),0)
            + COALESCE(SUM(CASE WHEN ga.account_type = 'expense' THEN (jl.debit - jl.credit) ELSE 0 END),0)
            AS net_income
        FROM journal_lines jl
        JOIN journal_entries je ON je.id = jl.journal_id
        JOIN gl_accounts ga ON ga.company_id = je.company_id AND ga.account_code = jl.account_code
        WHERE je.company_id = ? AND je.status = 'posted' AND je.entry_date BETWEEN ? AND ?
          -- Exclude year-end close journals (they roll P&L to retained earnings).
          AND (je.module IS NULL OR je.module <> 'year_end')
    ");
    $stmt->execute([$companyId, $monthStart, $monthEnd]);
    $net_income = (float)$stmt->fetchColumn();
    $pl_month_cents = (int)round($net_income * 100);

    // 5. VAT Due – live net VAT position from the VAT-control subtype accounts
    // (output + input + control all carry account_subtype='vat_control'). Summing
    // by subtype is invariant across filing: the settlement journal just moves the
    // balance from the output/input accounts into the control account, all within
    // the subtype. The old output_code-minus-input_code query read ~0 after filing
    // because it did not include the control account the settlement moved into.
    $stmt = $DB->prepare("
        SELECT COALESCE(SUM(jl.credit - jl.debit), 0) AS net_vat
        FROM journal_lines jl
        JOIN journal_entries je ON je.id = jl.journal_id
        JOIN gl_accounts ga ON ga.company_id = je.company_id AND ga.account_code = jl.account_code
        WHERE je.company_id = ? AND je.status = 'posted'
          AND ga.account_subtype = 'vat_control'
    ");
    $stmt->execute([$companyId]);
    $vatDue = (float)$stmt->fetchColumn();
    $vat_due_cents = (int)round($vatDue * 100);

    // 6. Bank transactions to reconcile – count unmatched bank transactions
    $stmt = $DB->prepare("SELECT COUNT(*) FROM gl_bank_transactions WHERE company_id = ? AND matched = 0");
    $stmt->execute([$companyId]);
    $bank_unrec_count = (int)$stmt->fetchColumn();

    echo json_encode([
        'ok' => true,
        'data' => [
            'cash_cents'        => $cash_cents,
            'ar_cents'          => $ar_cents,
            'ap_cents'          => $ap_cents,
            'pl_month_cents'    => $pl_month_cents,
            'vat_due_cents'     => $vat_due_cents,
            'bank_unrec_count'  => $bank_unrec_count
        ]
    ]);

} catch (Exception $e) {
    error_log('Dashboard stats error: ' . $e->getMessage());
    echo json_encode([
        'ok' => false,
        'error' => 'Failed to load dashboard statistics'
    ]);
}