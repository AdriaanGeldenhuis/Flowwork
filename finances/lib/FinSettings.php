<?php
// finances/lib/FinSettings.php
//
// "Make it yours" for the company (administrators): wording, which parts of
// Finance are on, the overview layout, thresholds and rules — kept in
// fin_prefs (user 0) — plus the settings the posting engine reads from
// company_settings (financial year start, VAT basis, segregation of duties,
// account mappings) and exchange rates. Each person's own look is saved
// through /finances/api/prefs.php.
//
// Account mappings keep the old screen's checks (the account exists, is the
// right kind, and the roles that must differ do), now also against the
// mappings already saved, not only the ones in the same request.

require_once __DIR__ . '/Fin.php';
require_once __DIR__ . '/AccountsMap.php';

final class FinSettings
{
    /** key => [label, group, allowed account types] */
    public const MAPPINGS = [
        'bank_account_id'              => ['Default bank account', 'Money', ['asset']],
        'ar_account_id'                => ['Receivables (debtors control)', 'Money', ['asset']],
        'ap_account_id'                => ['Payables (creditors control)', 'Money', ['liability']],
        'sales_account_id'             => ['Sales', 'Trading', ['revenue']],
        'cogs_account_id'              => ['Cost of sales', 'Trading', ['expense']],
        'inventory_account_id'         => ['Inventory', 'Trading', ['asset']],
        'expense_account_id'           => ['Default expense (bills without an account)', 'Trading', ['expense']],
        'vat_output_account_id'        => ['VAT output', 'VAT', ['liability']],
        'vat_input_account_id'         => ['VAT input', 'VAT', ['liability', 'asset']],
        'vat_control_account_id'       => ['VAT control (owed to / by SARS)', 'VAT', ['liability', 'asset']],
        'bad_debt_account_id'          => ['Bad debts', 'VAT', ['expense']],
        'wage_expense_account_id'      => ['Salaries and wages', 'Payroll', ['expense']],
        'paye_account_id'              => ['PAYE owed', 'Payroll', ['liability']],
        'uif_account_id'               => ['UIF owed', 'Payroll', ['liability']],
        'sdl_account_id'               => ['SDL owed', 'Payroll', ['liability']],
        'uif_expense_account_id'       => ['UIF (employer cost)', 'Payroll', ['expense']],
        'sdl_expense_account_id'       => ['SDL (employer cost)', 'Payroll', ['expense']],
        'gain_on_disposal_account_id'  => ['Gain on disposal of assets', 'Assets and year end', ['revenue']],
        'loss_on_disposal_account_id'  => ['Loss on disposal of assets', 'Assets and year end', ['expense']],
        'fx_gain_account_id'           => ['Exchange gains', 'Assets and year end', ['revenue']],
        'fx_loss_account_id'           => ['Exchange losses', 'Assets and year end', ['expense']],
        'retained_earnings_account_id' => ['Retained earnings', 'Assets and year end', ['equity']],
    ];
    private const DISTINCT = ['ar_account_id', 'ap_account_id', 'bank_account_id', 'vat_output_account_id', 'vat_input_account_id', 'vat_control_account_id', 'sales_account_id', 'cogs_account_id', 'inventory_account_id'];
    public const MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];

    public static function load(PDO $db, int $companyId, bool $admin): array
    {
        $cfg = Fin::config($db, $companyId);
        $out = ['company' => $cfg, 'defaults' => Fin::COMPANY_DEFAULTS, 'panels' => Fin::OVERVIEW_PANELS, 'engine' => Fin::engineSettings($db, $companyId), 'months' => self::MONTHS];
        $out['currencies'] = self::currencies();
        if (!$admin) return $out;
        $st = $db->prepare("SELECT setting_key, setting_value FROM company_settings WHERE company_id = ? AND setting_key LIKE 'finance\\_%'");
        $st->execute([$companyId]);
        $saved = $st->fetchAll(PDO::FETCH_KEY_PAIR);
        $map = new AccountsMap($db, $companyId);
        $maps = [];
        foreach (self::MAPPINGS as $k => [$label, $group, $types]) {
            $code = '';
            try { $code = $map->code('finance_' . $k); } catch (Throwable $e) { $code = ''; }
            $st = $db->prepare("SELECT account_id, account_name FROM gl_accounts WHERE company_id = ? AND account_code = ? LIMIT 1");
            $st->execute([$companyId, $code]);
            $a = $st->fetch(PDO::FETCH_ASSOC) ?: null;
            $maps[] = ['key' => $k, 'label' => $label, 'group' => $group, 'types' => $types, 'pinned' => ($saved['finance_' . $k] ?? '') !== '',
                       'account_id' => $a ? (int)$a['account_id'] : null, 'code' => $code, 'name' => $a['account_name'] ?? ''];
        }
        $out['mappings'] = $maps;
        $out['rates'] = self::rates($db, $companyId);
        $out['tax_rates'] = self::taxRates($db, $companyId);
        $out['vat_in_flight'] = (int)self::scalar($db, "SELECT COUNT(*) FROM gl_vat_periods WHERE company_id = ? AND status IN ('prepared','adjusted')", [$companyId]);
        return $out;
    }

    private static function scalar(PDO $db, string $sql, array $args)
    {
        try { $st = $db->prepare($sql); $st->execute($args); return $st->fetchColumn(); } catch (Throwable $e) { return 0; }
    }

    /** Company look, wording, parts, layout, thresholds and rules (any subset). */
    public static function saveCompany(PDO $db, int $companyId, int $userId, string $role, array $in): array
    {
        if (!Fin::isAdmin($role)) throw new FinForbidden('Only an administrator can change company settings.');
        $D = Fin::COMPANY_DEFAULTS;
        $ch = [];
        if (isset($in['labels']) && is_array($in['labels'])) {
            $l = [];
            foreach ($D['labels'] as $k => $def) {
                if (!array_key_exists($k, $in['labels'])) continue;
                $v = trim(preg_replace('/[\x00-\x1F<>]/u', '', (string)$in['labels'][$k]));
                if (mb_strlen($v) > 40) throw new FinUserError('Keep each word under 40 characters.');
                if ($v !== '' && $v !== $def) $l[$k] = $v;
            }
            $ch['labels'] = $l;
        }
        if (isset($in['modules']) && is_array($in['modules'])) {
            $m = [];
            foreach ($D['modules'] as $k => $def) if (array_key_exists($k, $in['modules'])) $m[$k] = (bool)$in['modules'][$k];
            $ch['modules'] = $m;
        }
        if (isset($in['rules']) && is_array($in['rules'])) {
            $r = [];
            foreach ($D['rules'] as $k => $def) if (array_key_exists($k, $in['rules'])) $r[$k] = (bool)$in['rules'][$k];
            $ch['rules'] = $r;
        }
        if (isset($in['thresholds']) && is_array($in['thresholds'])) {
            $t = $in['thresholds'];
            foreach (['low_cash', 'large_journal'] as $k) if (isset($t[$k]) && (!is_numeric($t[$k]) || (float)$t[$k] < 0)) throw new FinUserError('Amounts are nil or more.');
            $ch['thresholds'] = array_intersect_key($t, $D['thresholds']);
        }
        if (array_key_exists('accent', $in)) {
            $c = Fin::color((string)$in['accent']);
            if ((string)$in['accent'] !== '' && $c === '') throw new FinUserError('Choose a colour.');
            $ch['accent'] = $c;
        }
        if (isset($in['overview']) && is_array($in['overview'])) $ch['overview'] = array_values(array_intersect($in['overview'], array_keys(Fin::OVERVIEW_PANELS)));
        if (isset($in['overview_off']) && is_array($in['overview_off'])) $ch['overview_off'] = array_values(array_intersect($in['overview_off'], array_keys(Fin::OVERVIEW_PANELS)));
        if (!$ch) throw new FinUserError('Nothing to save.');
        Fin::writePrefs($db, $companyId, 0, $ch);
        Fin::audit($db, $companyId, $userId, 'finance_company_settings_saved', 'settings', null, ['parts' => array_keys($ch)]);
        return Fin::config($db, $companyId);
    }

    public static function resetCompany(PDO $db, int $companyId, int $userId, string $role, string $part): array
    {
        if (!Fin::isAdmin($role)) throw new FinForbidden('Only an administrator can change company settings.');
        $parts = $part === 'all' ? ['labels', 'modules', 'rules', 'thresholds', 'accent', 'overview', 'overview_off'] : array_intersect([$part], ['labels', 'modules', 'rules', 'thresholds', 'accent', 'overview', 'overview_off']);
        if (!$parts) throw new FinUserError('Nothing to reset.');
        Fin::writePrefs($db, $companyId, 0, array_fill_keys($parts, null));
        Fin::audit($db, $companyId, $userId, 'finance_company_settings_reset', 'settings', null, ['parts' => array_values($parts)]);
        return Fin::config($db, $companyId);
    }

    private static function upsert(PDO $db, int $companyId, string $key, ?string $value): void
    {
        $db->prepare("INSERT INTO company_settings (company_id, setting_key, setting_value, updated_at) VALUES (?, ?, ?, NOW())
                      ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW()")->execute([$companyId, $key, $value ?? '']);
    }

    /** Financial year start, VAT basis, segregation of duties (the old settings page's rules). */
    public static function saveEngine(PDO $db, int $companyId, int $userId, string $role, array $in): void
    {
        if (!Fin::isAdmin($role)) throw new FinForbidden('Only an administrator can change these settings.');
        $set = [];
        if (array_key_exists('fiscal_year_start', $in)) {
            if (!in_array($in['fiscal_year_start'], self::MONTHS, true)) throw new FinUserError('Choose the month the financial year starts.');
            $cur = Fin::engineSettings($db, $companyId)['fiscal_year_start'];
            if ($in['fiscal_year_start'] !== $cur) {
                $closed = (int)self::scalar($db, "SELECT COUNT(*) FROM journal_entries WHERE company_id = ? AND module = 'year_end' AND status = 'posted' AND reversed_by_journal_id IS NULL AND reverses_journal_id IS NULL", [$companyId]);
                if ($closed) throw new FinUserError('A year has been closed on the current year start. Changing it would put the next close on a different boundary; ask your accountant first and reopen the closed years if needed.');
            }
            $set['finance_fiscal_year_start'] = $in['fiscal_year_start'];
        }
        if (array_key_exists('vat_basis', $in)) {
            if (!in_array($in['vat_basis'], ['invoice', 'payments'], true)) throw new FinUserError('The VAT basis is invoice or payments.');
            $cur = Fin::engineSettings($db, $companyId)['vat_basis'];
            if ($in['vat_basis'] !== $cur && (int)self::scalar($db, "SELECT COUNT(*) FROM gl_vat_periods WHERE company_id = ? AND status IN ('prepared','adjusted')", [$companyId])) {
                throw new FinUserError('A VAT return is prepared but not filed. File it (or take it back to open) before changing the basis.');
            }
            $set['finance_vat_basis'] = $in['vat_basis'];
        }
        if (array_key_exists('require_sod', $in)) $set['finance_require_sod'] = !empty($in['require_sod']) && $in['require_sod'] !== '0' ? '1' : '0';
        if (!$set) throw new FinUserError('Nothing to save.');
        Fin::atomic($db, function () use ($db, $companyId, $userId, $set) {
            foreach ($set as $k => $v) self::upsert($db, $companyId, $k, $v);
            Fin::audit($db, $companyId, $userId, 'finance_settings_saved', 'settings', null, ['updated' => array_keys($set)] + $set);
        });
        Fin::flush();
    }

    /** $in: {mapping_key: account_id|null} */
    public static function saveMappings(PDO $db, int $companyId, int $userId, string $role, array $in): void
    {
        if (!Fin::isAdmin($role)) throw new FinForbidden('Only an administrator can change account mappings.');
        $upd = [];
        $chk = $db->prepare("SELECT account_type, is_active FROM gl_accounts WHERE company_id = ? AND account_id = ? LIMIT 1");
        foreach ($in as $k => $v) {
            if (!isset(self::MAPPINGS[$k])) continue;
            if ($v === '' || $v === null || $v === 0 || $v === '0') { $upd[$k] = null; continue; }
            $id = is_int($v) || (is_string($v) && ctype_digit($v)) ? (int)$v : 0;
            if ($id <= 0) throw new FinUserError('Choose an account for ' . self::MAPPINGS[$k][0] . '.');
            $chk->execute([$companyId, $id]);
            $a = $chk->fetch(PDO::FETCH_ASSOC);
            if (!$a) throw new FinUserError('That account for ' . self::MAPPINGS[$k][0] . ' is not on your chart.');
            if (!in_array($a['account_type'], self::MAPPINGS[$k][2], true)) throw new FinUserError(self::MAPPINGS[$k][0] . ' must be ' . implode(' or ', self::MAPPINGS[$k][2]) . ' account.');
            $upd[$k] = $id;
        }
        if (!$upd) throw new FinUserError('Nothing to save.');
        // the roles that must differ, checked against what is saved too
        $map = new AccountsMap($db, $companyId);
        $now = [];
        foreach (self::DISTINCT as $k) {
            if (array_key_exists($k, $upd)) { if ($upd[$k]) $now[$k] = $upd[$k]; continue; }
            // what the engine actually uses for the role (a pinned setting or the chart's standard account)
            try { $code = $map->code('finance_' . $k); } catch (Throwable $e) { $code = ''; }
            $st = $db->prepare("SELECT account_id FROM gl_accounts WHERE company_id = ? AND account_code = ? LIMIT 1");
            $st->execute([$companyId, $code]);
            if ($id = (int)$st->fetchColumn()) $now[$k] = $id;
        }
        $seen = [];
        foreach ($now as $k => $id) {
            if (isset($seen[$id])) throw new FinUserError(self::MAPPINGS[$seen[$id]][0] . ' and ' . self::MAPPINGS[$k][0] . ' need different accounts.');
            $seen[$id] = $k;
        }
        Fin::atomic($db, function () use ($db, $companyId, $userId, $upd) {
            foreach ($upd as $k => $id) self::upsert($db, $companyId, 'finance_' . $k, $id === null ? '' : (string)$id);
            Fin::audit($db, $companyId, $userId, 'finance_settings_saved', 'settings', null, ['updated' => array_keys($upd)]);
        });
    }

    public static function rates(PDO $db, int $companyId): array
    {
        try {
            $st = $db->prepare("SELECT currency_code, rate_date, rate_to_zar, source FROM gl_exchange_rates WHERE company_id = ? ORDER BY rate_date DESC, currency_code LIMIT 60");
            $st->execute([$companyId]);
            return array_map(fn($r) => ['currency' => (string)$r['currency_code'], 'date' => $r['rate_date'], 'rate' => (float)$r['rate_to_zar'], 'source' => (string)$r['source']], $st->fetchAll(PDO::FETCH_ASSOC));
        } catch (Throwable $e) {
            return [];
        }
    }

    /**
     * Save a rate. $in: currency, date, and either rate (rand for one unit) or
     * per_rand (units for one rand — easier to read for currencies such as
     * the yen, the naira or the dong, where one unit is worth a few cents).
     */
    public static function saveRate(PDO $db, int $companyId, int $userId, string $role, array $in): void
    {
        if (!Fin::canWrite($role)) throw new FinForbidden('You have read-only access to Finance.');
        $cur = strtoupper(trim((string)($in['currency'] ?? '')));
        $lib = dirname(__DIR__, 2) . '/qi/lib/Currencies.php';
        if (is_file($lib)) require_once $lib;
        $valid = class_exists('Currencies') ? (Currencies::isValid($cur) && $cur !== Currencies::BASE) : (bool)preg_match('/^[A-Z]{3}$/', $cur) && $cur !== 'ZAR';
        if (!$valid) throw new FinUserError('Choose a currency (not rand).');
        $date = Fin::ymd($in['date'] ?? '');
        if (!$date) throw new FinUserError('Choose the date of the rate.');
        $rate = is_numeric($in['rate'] ?? null) ? (float)$in['rate'] : 0;
        if ($rate <= 0 && is_numeric($in['per_rand'] ?? null) && (float)$in['per_rand'] > 0) {
            $rate = 1 / (float)$in['per_rand'];
        }
        $rate = round($rate, Fin::FX_DP);
        if ($rate <= 0 || $rate > 100000) throw new FinUserError('Enter how many rand one unit is worth (or how many units one rand buys).');
        $db->prepare("INSERT INTO gl_exchange_rates (company_id, currency_code, rate_date, rate_to_zar, source) VALUES (?, ?, ?, ?, 'manual')
                      ON DUPLICATE KEY UPDATE rate_to_zar = VALUES(rate_to_zar), source = 'manual'")->execute([$companyId, $cur, $date, $rate]);
        Fin::audit($db, $companyId, $userId, 'exchange_rate_saved', 'settings', null, ['currency' => $cur, 'date' => $date, 'rate' => $rate]);
    }

    /** [{code, name, symbol}] — every currency a document can be in, the common ones first. */
    public static function currencies(): array
    {
        $lib = dirname(__DIR__, 2) . '/qi/lib/Currencies.php';
        if (!is_file($lib)) return [];
        require_once $lib;
        $all = Currencies::all();
        $pinned = ['USD', 'EUR', 'GBP', 'BWP', 'NAD', 'MZN', 'ZMW', 'ZWG', 'CDF', 'CNY'];
        $rest = array_diff(array_keys($all), $pinned, [Currencies::BASE]);
        sort($rest);
        $out = [];
        foreach (array_merge($pinned, $rest) as $c) {
            if (isset($all[$c])) $out[] = ['code' => $c, 'name' => $all[$c]['name'], 'symbol' => $all[$c]['symbol'], 'pinned' => in_array($c, $pinned, true)];
        }
        return $out;
    }

    // ------------------------------------------------------------- VAT rates

    /** The core codes every company has: their code can never change and they cannot be switched off. */
    public const CORE_TAX = ['STD', 'ZERO', 'EXEMPT', 'INPUT'];

    /**
     * Every VAT rate of the company (switched-off ones too), with how many
     * document lines and ledger lines carry it. Core codes first.
     */
    public static function taxRates(PDO $db, int $companyId): array
    {
        require_once __DIR__ . '/TaxCodes.php';
        (new TaxCodes($db, $companyId))->all(); // provisions any missing core code
        $st = $db->prepare("SELECT tax_code_id, code, description, rate_percent, type, is_active, updated_at FROM gl_tax_codes
                             WHERE company_id = ? ORDER BY is_active DESC, FIELD(code, 'EXEMPT', 'ZERO', 'INPUT', 'STD') DESC, rate_percent DESC, code");
        $st->execute([$companyId]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $used = [];
        $count = function (string $sql) use ($db, $companyId, &$used): void {
            try {
                $q = $db->prepare($sql);
                $q->execute([$companyId]);
                foreach ($q->fetchAll(PDO::FETCH_NUM) as [$id, $n]) $used[(int)$id] = ($used[(int)$id] ?? 0) + (int)$n;
            } catch (Throwable $e) {
                // table missing on this install
            }
        };
        $count("SELECT jl.tax_code_id, COUNT(*) FROM journal_lines jl JOIN journal_entries je ON je.id = jl.journal_id WHERE je.company_id = ? AND jl.tax_code_id IS NOT NULL GROUP BY jl.tax_code_id");
        $count("SELECT l.tax_code_id, COUNT(*) FROM invoice_lines l JOIN invoices d ON d.id = l.invoice_id WHERE d.company_id = ? AND l.tax_code_id IS NOT NULL GROUP BY l.tax_code_id");
        $count("SELECT l.tax_code_id, COUNT(*) FROM quote_lines l JOIN quotes d ON d.id = l.quote_id WHERE d.company_id = ? AND l.tax_code_id IS NOT NULL GROUP BY l.tax_code_id");
        $count("SELECT l.tax_code_id, COUNT(*) FROM credit_note_lines l JOIN credit_notes d ON d.id = l.credit_note_id WHERE d.company_id = ? AND l.tax_code_id IS NOT NULL GROUP BY l.tax_code_id");
        return array_map(function ($r) use ($used) {
            $code = strtoupper((string)$r['code']);
            $core = in_array($code, self::CORE_TAX, true);
            return [
                'id' => (int)$r['tax_code_id'], 'code' => (string)$r['code'], 'name' => (string)($r['description'] ?? ''),
                'rate' => (float)$r['rate_percent'], 'type' => (string)$r['type'], 'active' => (bool)$r['is_active'],
                'core' => $core,
                // ZERO and EXEMPT are nil by definition; INPUT follows STD
                'rate_fixed' => in_array($code, ['ZERO', 'EXEMPT', 'INPUT'], true) || in_array($r['type'], ['zero', 'exempt'], true),
                'used' => $used[(int)$r['tax_code_id']] ?? 0, 'updated' => (string)$r['updated_at'],
            ];
        }, $rows);
    }

    /** "Standard rate (15%)" -> "Standard rate (16%)"; untouched when the name holds no percentage. */
    private static function renameRate(string $name, float $rate): string
    {
        $label = rtrim(rtrim(number_format($rate, 2, '.', ''), '0'), '.');
        return preg_replace('/\d+(?:[.,]\d+)?\s*%/', $label . '%', $name, 1) ?? $name;
    }

    /**
     * Add a rate or change one. $in: id? (0 = new), name, rate, code? (new only).
     * Changing a rate changes it for new documents and drafts from now on;
     * issued invoices and credit notes keep the rate they were issued at
     * (their lines store it), and what is already in the ledger never moves.
     * The standard purchase rate (INPUT) follows the standard sales rate.
     * @return array{id:int, changed_from:?float}
     */
    public static function saveTaxRate(PDO $db, int $companyId, int $userId, string $role, array $in): array
    {
        if (!Fin::isAdmin($role)) throw new FinForbidden('Only an administrator can change VAT rates.');
        require_once __DIR__ . '/TaxCodes.php';
        (new TaxCodes($db, $companyId))->all();
        $id = (int)($in['id'] ?? 0);
        $name = trim(preg_replace('/[\x00-\x1F<>]/u', '', (string)($in['name'] ?? '')));
        if (mb_strlen($name) > 120) throw new FinUserError('Keep the name under 120 characters.');
        $raw = str_replace([',', '%', ' '], ['.', '', ''], (string)($in['rate'] ?? ''));
        if (!is_numeric($raw)) throw new FinUserError('Enter the VAT rate as a percentage, e.g. 15.');
        $rate = round((float)$raw, 2);
        if ($rate < 0 || $rate > 100) throw new FinUserError('A VAT rate is between 0% and 100%.');

        return Fin::atomic($db, function () use ($db, $companyId, $userId, $id, $name, $rate, $in) {
            if ($id > 0) {
                $st = $db->prepare("SELECT * FROM gl_tax_codes WHERE tax_code_id = ? AND company_id = ? FOR UPDATE");
                $st->execute([$id, $companyId]);
                $row = $st->fetch(PDO::FETCH_ASSOC);
                if (!$row) throw new FinUserError('That VAT rate was not found.');
                $code = strtoupper((string)$row['code']);
                $old = (float)$row['rate_percent'];
                $fixed = in_array($code, ['ZERO', 'EXEMPT', 'INPUT'], true) || in_array($row['type'], ['zero', 'exempt'], true);
                $rateChanges = abs($old - $rate) > 0.004;
                if ($rateChanges && $fixed) {
                    throw new FinUserError($code === 'INPUT' ? 'The standard purchase rate follows the standard sales rate — change that one.' : 'A zero-rated or exempt rate is always 0%.');
                }
                if ($rateChanges && in_array($code, ['STD', 'STANDARD'], true) && $rate <= 0) {
                    throw new FinUserError('The standard rate must be more than 0%. Use the zero rate for zero-rated supplies.');
                }
                if ($rateChanges && $row['type'] === 'output' && $rate <= 0) {
                    throw new FinUserError('A rate of 0% is the zero rate — choose that on the line instead.');
                }
                if ($rateChanges && (int)self::scalar($db, "SELECT COUNT(*) FROM gl_vat_periods WHERE company_id = ? AND status IN ('prepared','adjusted')", [$companyId])) {
                    throw new FinUserError('A VAT return is prepared but not filed. File it (or take it back to open) before changing a rate.');
                }
                $newName = $name !== '' ? $name : (string)$row['description'];
                if ($rateChanges && ($name === '' || $name === (string)$row['description'])) $newName = self::renameRate($newName, $rate);
                $db->prepare("UPDATE gl_tax_codes SET description = ?, rate_percent = ?, updated_at = NOW() WHERE tax_code_id = ? AND company_id = ?")
                   ->execute([$newName, $rate, $id, $companyId]);
                if ($rateChanges && in_array($code, ['STD', 'STANDARD'], true)) {
                    // purchases at the standard rate follow sales
                    $st = $db->prepare("SELECT tax_code_id, description, rate_percent FROM gl_tax_codes WHERE company_id = ? AND code = 'INPUT' FOR UPDATE");
                    $st->execute([$companyId]);
                    if ($inp = $st->fetch(PDO::FETCH_ASSOC)) {
                        $db->prepare("UPDATE gl_tax_codes SET rate_percent = ?, description = ?, updated_at = NOW() WHERE tax_code_id = ?")
                           ->execute([$rate, self::renameRate((string)$inp['description'], $rate), (int)$inp['tax_code_id']]);
                    }
                }
                Fin::audit($db, $companyId, $userId, $rateChanges ? 'vat_rate_changed' : 'vat_rate_renamed', 'tax_code', $id,
                    ['code' => $code, 'from_rate' => $old, 'to_rate' => $rate, 'name' => $newName]);
                return ['id' => $id, 'changed_from' => $rateChanges ? $old : null];
            }

            // a new rate (sales and purchases)
            if ($name === '') throw new FinUserError('Name the rate, e.g. "Zambia standard rate".');
            if ($rate <= 0) throw new FinUserError('0% is already there as the zero rate (and exempt).');
            $code = strtoupper(trim((string)($in['code'] ?? '')));
            if ($code === '') {
                $base = 'VAT' . str_replace('.', '_', rtrim(rtrim(number_format($rate, 2, '.', ''), '0'), '.'));
                $code = $base;
                for ($n = 2; (int)self::scalar($db, "SELECT COUNT(*) FROM gl_tax_codes WHERE company_id = ? AND code = ? AND is_active = 1", [$companyId, $code]); $n++) $code = $base . '-' . $n;
            }
            if (!preg_match('/^[A-Z0-9][A-Z0-9_-]{1,19}$/', $code)) throw new FinUserError('A short code is 2 to 20 letters, digits, "-" or "_".');
            if (in_array($code, array_merge(self::CORE_TAX, ['STANDARD', 'UNTAGGED']), true)) throw new FinUserError("$code is one of the standard codes — choose another short code.");
            $st = $db->prepare("SELECT tax_code_id, is_active FROM gl_tax_codes WHERE company_id = ? AND code = ? FOR UPDATE");
            $st->execute([$companyId, $code]);
            $have = $st->fetch(PDO::FETCH_ASSOC);
            if ($have && (int)$have['is_active']) throw new FinUserError("The short code $code is already used.");
            if ($have) {
                // a switched-off rate with this code comes back with the new figures
                $db->prepare("UPDATE gl_tax_codes SET description = ?, rate_percent = ?, type = 'output', is_active = 1, updated_at = NOW() WHERE tax_code_id = ?")
                   ->execute([$name, $rate, (int)$have['tax_code_id']]);
                $newId = (int)$have['tax_code_id'];
            } else {
                $db->prepare("INSERT INTO gl_tax_codes (company_id, code, description, rate_percent, type, is_active) VALUES (?, ?, ?, ?, 'output', 1)")
                   ->execute([$companyId, $code, $name, $rate]);
                $newId = (int)$db->lastInsertId();
            }
            Fin::audit($db, $companyId, $userId, 'vat_rate_added', 'tax_code', $newId, ['code' => $code, 'rate' => $rate, 'name' => $name]);
            return ['id' => $newId, 'changed_from' => null];
        });
    }

    /** Switch an added rate off (it disappears from new lines; documents and the ledger keep it) or back on. */
    public static function setTaxRateActive(PDO $db, int $companyId, int $userId, string $role, int $id, bool $active): void
    {
        if (!Fin::isAdmin($role)) throw new FinForbidden('Only an administrator can change VAT rates.');
        Fin::atomic($db, function () use ($db, $companyId, $userId, $id, $active) {
            $st = $db->prepare("SELECT code, is_active FROM gl_tax_codes WHERE tax_code_id = ? AND company_id = ? FOR UPDATE");
            $st->execute([$id, $companyId]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (!$row) throw new FinUserError('That VAT rate was not found.');
            $code = strtoupper((string)$row['code']);
            if (in_array($code, self::CORE_TAX, true)) throw new FinUserError('The standard, zero, exempt and purchase rates are always on.');
            if ($active && !(int)$row['is_active']) {
                $st = $db->prepare("SELECT COUNT(*) FROM gl_tax_codes WHERE company_id = ? AND code = ? AND is_active = 1 AND tax_code_id <> ?");
                $st->execute([$companyId, $row['code'], $id]);
                if ((int)$st->fetchColumn()) throw new FinUserError("Another rate already uses the code {$row['code']}.");
            }
            $db->prepare("UPDATE gl_tax_codes SET is_active = ?, updated_at = NOW() WHERE tax_code_id = ? AND company_id = ?")->execute([$active ? 1 : 0, $id, $companyId]);
            Fin::audit($db, $companyId, $userId, $active ? 'vat_rate_switched_on' : 'vat_rate_switched_off', 'tax_code', $id, ['code' => $code]);
        });
    }
}
