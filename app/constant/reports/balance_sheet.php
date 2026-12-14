<?php
/**
 * Professional Balance Sheet Report
 * Standard Accounting Principles: Assets = Liabilities + Equity
 */
ob_start();
require_once __DIR__ . '/../../../roots.php';
require_once __DIR__ . '/../../../helpers.php';
require_once __DIR__ . '/../../../core/project_scope.php';

includeHeader();

if (function_exists('autoEnforcePermission')) {
    autoEnforcePermission('financial_reports');
}

// 1. Settings & Filters
$as_of_date = $_GET['as_of_date'] ?? date('Y-m-d');
// Presentation format: 'european' = horizontal/two-sided |
// 'british' = vertical/report form (net current assets → capital employed) — now the default.
$format = (($_GET['format'] ?? 'british') === 'european') ? 'european' : 'british';
$company_name = get_setting('company_name') ?: t('Business Management System');
$company_logo = get_setting('company_logo');

// 2026-09-11: Project + Warehouse filtering (security.md §23) — this report used
// to read the WHOLE ledger with no project/warehouse boundary at all, unlike
// every other GL-derived report. A specific choice binds je.project_id/
// warehouse_id = N; otherwise non-admins default-scope to "assigned OR untagged".
$project_id   = isset($_GET['project_id'])   && $_GET['project_id']   !== '' ? (int)$_GET['project_id']   : null;
$warehouse_id = isset($_GET['warehouse_id']) && $_GET['warehouse_id'] !== '' ? (int)$_GET['warehouse_id'] : null;
// A switched-off Projects module must win over even a hand-crafted
// ?project_id= — neutralise it here so the data itself stops being
// filterable by project, not just the dropdown that offers it.
if (!projectsModuleActive()) $project_id = null;
if ($project_id !== null && !userCan('project', $project_id)) {
    http_response_code(403);
    die(t('Access denied: this project is not in your assigned scope.'));
}
if ($warehouse_id !== null && !userCan('warehouse', $warehouse_id)) {
    http_response_code(403);
    die(t('Access denied: this warehouse is not in your assigned scope.'));
}
$bs_je_scope = ($project_id !== null ? " AND je.project_id = " . (int)$project_id : scopeFilterSqlNullable('project', 'je'))
             . ($warehouse_id !== null ? " AND je.warehouse_id = " . (int)$warehouse_id : scopeFilterSqlNullable('warehouse', 'je'));

// Empty when Projects isn't active for this tenant — see
// projectsModuleActive() (core/project_scope.php).
$bs_projects = projectsForSelect($pdo);
$bs_warehouses = tenantFeatureEnabled('warehouses') ? $pdo->query(
    "SELECT warehouse_id, warehouse_name, project_id FROM warehouses
      WHERE status = 'active' " . scopeFilterSql('warehouse', 'warehouses') . "
      ORDER BY warehouse_name ASC"
)->fetchAll(PDO::FETCH_ASSOC) : [];

/**
 * Accounting formatting for numbers
 * Negative values shown in brackets: (1,000.00)
 */
function format_accounting($amount) {
    $val = (float)$amount;
    if (abs($val) < 0.001) return '-';
    $formatted = number_format(abs($val), 2);
    return ($val < 0) ? '(' . $formatted . ')' : $formatted;
}

// Load canonical classification helper (Phase 1).
require_once __DIR__ . '/../../../core/financial_classification.php';
require_once __DIR__ . '/../../../core/vat.php';
require_once __DIR__ . '/../../../core/wht.php';

// Defensive defaults — keep the render layer safe even if the SQL
// below throws (e.g. classification columns missing on a server where
// the Phase 1 migration hasn't run yet).
$sections = [
    'assets'      => ['current' => [], 'non_current' => [], 'total_current' => 0, 'total_non_current' => 0, 'total' => 0],
    'liabilities' => ['current' => [], 'non_current' => [], 'total_current' => 0, 'total_non_current' => 0, 'total' => 0],
    'equity'      => ['accounts' => [], 'total' => 0],
];
$net_income             = 0.0;
$bs_balanced            = true;
$bs_difference          = 0.0;
$missing_classification = [];
$error_message          = null;

// Guard: classification columns must exist on this server (see migration
// 2026_05_27). Show a clear banner instead of an SQL error if they're missing.
if (!fc_classification_ready($pdo)) {
    echo fc_classification_missing_banner('Balance Sheet');
    includeFooter();
    ob_end_flush();
    return;
}

try {
    // Single query — pulls every BS account along with its canonical
    // classification (category + normal_side). We sub-classify into
    // current vs non-current using the type_name as a hint (substring
    // match on "current" / "non" / "fixed" / "long term"), since we
    // don't yet have a dedicated `is_current` column.
    // Current vs non-current now comes from account_types.liquidity (migration
    // 2026_06_03). Select it only when the column exists so the report still
    // runs on a server where that migration hasn't applied yet (staged rollout).
    $hasLiquidity = fc_has_liquidity($pdo);
    $liqSelect    = $hasLiquidity ? "at.liquidity AS liquidity," : "NULL AS liquidity,";
    $liqGroup     = $hasLiquidity ? ", at.liquidity" : "";

    $sql = "
        SELECT
            a.account_id,
            a.account_name,
            a.account_code,
            a.opening_balance,
            at.type_name        AS type_name,
            at.category         AS category,
            at.normal_side      AS normal_side,
            $liqSelect
            COALESCE(SUM(CASE WHEN je.entry_id IS NOT NULL AND jei.type = 'debit'  THEN jei.amount ELSE 0 END), 0) AS total_debit,
            COALESCE(SUM(CASE WHEN je.entry_id IS NOT NULL AND jei.type = 'credit' THEN jei.amount ELSE 0 END), 0) AS total_credit
        FROM accounts a
        JOIN account_types at ON a.account_type_id = at.type_id
        LEFT JOIN journal_entry_items jei ON a.account_id = jei.account_id
        LEFT JOIN journal_entries je
               ON jei.entry_id = je.entry_id
              AND je.entry_date <= ?
              AND je.status = 'posted'
              $bs_je_scope
        WHERE at.category IN ('asset','liability','equity')
          -- Same inclusion rule as core/financial_reports.php::_gl_account_activity():
          -- an account must count here whenever it carries a real balance, not only
          -- when it's currently 'active'. Deactivating an account must never make its
          -- posted history vanish from the Balance Sheet (see money.md F1/F3).
          AND (
              a.status = 'active'
              OR COALESCE(a.opening_balance, 0) <> 0
              OR EXISTS (
                     SELECT 1
                       FROM journal_entry_items jx
                       JOIN journal_entries     jy ON jy.entry_id = jx.entry_id
                      WHERE jx.account_id = a.account_id
                        AND jy.status = 'posted'
                 )
          )
        GROUP BY a.account_id, a.account_name, a.account_code, a.opening_balance, at.type_name, at.category, at.normal_side$liqGroup
        ORDER BY a.account_code ASC
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute([$as_of_date]);
    $accounts = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $sections = [
        'assets' => [
            'current' => [], 'non_current' => [],
            'total_current' => 0, 'total_non_current' => 0, 'total' => 0
        ],
        'liabilities' => [
            'current' => [], 'non_current' => [],
            'total_current' => 0, 'total_non_current' => 0, 'total' => 0
        ],
        'equity' => ['accounts' => [], 'total' => 0]
    ];

    foreach ($accounts as $acc) {
        $category = $acc['category'];
        $debit    = (float) $acc['total_debit'];
        $credit   = (float) $acc['total_credit'];

        // ONE LEDGER (account_financial.md / balance_sheet_one_ledger_plan.md):
        // the balance is the account's posted journal_entries movement ONLY, on its
        // natural side. The denormalised accounts.opening_balance column is NOT added
        // (it is not a journal source and is unbalanced on some hosts — an opening
        // position must be posted as a real opening journal entry). This makes the
        // page read the exact same source as glBalanceSheet / Trial Balance / Chart.
        $balance = fc_balance($category, $debit, $credit);
        if (abs($balance) < 0.001) continue;

        // Current vs non-current (IAS 1 split). Now DATA-DRIVEN from
        // account_types.liquidity (migration 2026_06_03) via fc_resolve_liquidity(),
        // which falls back to the legacy account-name heuristic for any type not
        // yet classified — so there is no regression on un-seeded rows.
        $isFixed = fc_resolve_liquidity(
            $acc['liquidity'] ?? null,
            $acc['type_name'] ?? '',
            $acc['account_name'] ?? ''
        ) === 'non_current';
        $isLong  = $isFixed;

        $row = $acc + ['balance' => $balance];

        if ($category === 'asset') {
            if ($isFixed) {
                $sections['assets']['non_current'][] = $row;
                $sections['assets']['total_non_current'] += $balance;
            } else {
                $sections['assets']['current'][] = $row;
                $sections['assets']['total_current'] += $balance;
            }
            $sections['assets']['total'] += $balance;
        } elseif ($category === 'liability') {
            if ($isFixed || $isLong) {
                $sections['liabilities']['non_current'][] = $row;
                $sections['liabilities']['total_non_current'] += $balance;
            } else {
                $sections['liabilities']['current'][] = $row;
                $sections['liabilities']['total_current'] += $balance;
            }
            $sections['liabilities']['total'] += $balance;
        } elseif ($category === 'equity') {
            $sections['equity']['accounts'][] = $row;
            $sections['equity']['total'] += $balance;
        }
    }

    // ── ONE LEDGER — sub-ledger injections REMOVED (balance_sheet_one_ledger_plan.md) ──
    // The control accounts (Output/Input VAT, WHT Payable/Receivable, Accounts
    // Receivable, Accounts Payable, Accrued Expenses, Salaries Payable, Refunds
    // Payable) used to be injected here from the operational sub-ledgers (vatNetPosition,
    // whtPosition, arInvoicesPosition, salariesPayablePosition, …). That DOUBLE-COUNTED
    // every account that also posts to journal_entries, and showed PHANTOM balances on
    // systems whose sub-ledger tables held un-posted/leftover rows (e.g. Salaries Payable
    // summing pending/approved payroll never posted to the GL). Those accounts now come
    // from the SAME posted journal_entries the main query above already reads — one source
    // of truth. Recognition reaches the GL via the accrual/posting flow (invoice approval,
    // GRN/bill, payroll accrual, expense accrual, WHT legs); anything not posted is, by
    // definition, not yet a recognised balance and must not appear here.

    // Retained Earnings = NET PROFIT to-date. Pulls every P&L account
    // (revenue + expense + cogs) up to and including the as-of date,
    // using natural-side aggregation via fc_balance() per account.
    $is_type_ids = fc_type_ids_for_categories($pdo, ['revenue', 'other_income', 'expense', 'finance_cost', 'cogs']);
    $net_income = 0.0;
    if (!empty($is_type_ids)) {
        $ph = implode(',', array_fill(0, count($is_type_ids), '?'));
        $is_sql = "
            SELECT at.category AS category,
                   COALESCE(SUM(CASE WHEN je.entry_id IS NOT NULL AND jei.type = 'debit'  THEN jei.amount ELSE 0 END), 0) AS dr,
                   COALESCE(SUM(CASE WHEN je.entry_id IS NOT NULL AND jei.type = 'credit' THEN jei.amount ELSE 0 END), 0) AS cr
              FROM accounts a
              JOIN account_types at ON a.account_type_id = at.type_id
         LEFT JOIN journal_entry_items jei ON jei.account_id = a.account_id
         LEFT JOIN journal_entries je
                ON je.entry_id = jei.entry_id
               AND je.entry_date <= ?
               AND je.status = 'posted'
               $bs_je_scope
             WHERE a.account_type_id IN ($ph)
               -- Same inclusion rule as the assets/liabilities/equity query above and
               -- core/financial_reports.php::_gl_account_activity() — a deactivated
               -- P&L account with posted history must still count toward Retained
               -- Earnings, or this figure silently drifts from glBalanceSheet()'s.
               AND (
                   a.status = 'active'
                   OR COALESCE(a.opening_balance, 0) <> 0
                   OR EXISTS (
                          SELECT 1
                            FROM journal_entry_items jx
                            JOIN journal_entries     jy ON jy.entry_id = jx.entry_id
                           WHERE jx.account_id = a.account_id
                             AND jy.status = 'posted'
                      )
               )
          GROUP BY at.category
        ";
        $stmt = $pdo->prepare($is_sql);
        $stmt->execute(array_merge([$as_of_date], $is_type_ids));
        $cat_totals = ['revenue' => 0.0, 'other_income' => 0.0, 'expense' => 0.0, 'finance_cost' => 0.0, 'cogs' => 0.0];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (array_key_exists($r['category'], $cat_totals)) {
                $cat_totals[$r['category']] = fc_balance($r['category'], (float)$r['dr'], (float)$r['cr']);
            }
        }
        // ONE LEDGER: Retained Earnings is posted journal_entries P&L activity ONLY.
        // Must mirror glBalanceSheet(): revenue + other_income − cogs − expense − finance_cost.
        $net_income = ($cat_totals['revenue'] + $cat_totals['other_income'])
                    - $cat_totals['cogs']
                    - $cat_totals['expense']
                    - $cat_totals['finance_cost'];
    }

    // Retained Earnings goes into Equity. Total Equity = sum of explicit
    // equity accounts + cumulative net profit.
    $equity_explicit = $sections['equity']['total'];
    $sections['equity']['total'] = $equity_explicit + $net_income;

    // Balance check — the cornerstone identity: Assets = Liabilities + Equity.
    $total_le      = $sections['liabilities']['total'] + $sections['equity']['total'];
    $bs_difference = $sections['assets']['total'] - $total_le;
    $bs_balanced   = abs($bs_difference) < 0.01;

    // Surface unclassified types as a banner.
    $missing_classification = fc_unclassified_types($pdo);

} catch (Exception $e) {
    $error_message = $e->getMessage();
}
?>

<div class="container py-4">
    <!-- Action Bar -->
    <div class="row mb-5 d-print-none">
        <div class="col-12">
            <div class="glass-action-bar p-3 shadow-sm rounded-4 d-flex flex-wrap justify-content-between align-items-center bg-white border">
                <div class="filter-section d-flex align-items-center gap-3">
                    <div class="d-flex align-items-center gap-2">
                        <div class="icon-circle bg-primary-subtle text-primary">
                            <i class="bi bi-calendar-event"></i>
                        </div>
                        <h6 class="mb-0 fw-bold text-dark d-none d-lg-block"><?= t('Report Period') ?></h6>
                    </div>
                    <form method="GET" class="d-flex align-items-center gap-2 flex-wrap">
                        <input type="hidden" name="format" value="<?= $format ?>">
                        <div class="input-group input-group-sm report-date-picker">
                            <span class="input-group-text bg-white border-end-0 text-muted"><?= t('As Of') ?></span>
                            <input type="date" name="as_of_date" class="form-control border-start-0 ps-0" value="<?= $as_of_date ?>" style="width: 150px;">
                        </div>
                        <?php if (!empty($bs_projects)): ?>
                        <select name="project_id" id="bs-project" class="form-select form-select-sm" style="width: 170px;" onchange="bsFilterWarehouses()">
                            <option value=""><?= t('All Projects') ?></option>
                            <?php foreach ($bs_projects as $p): ?>
                            <option value="<?= (int)$p['project_id'] ?>" <?= $project_id === (int)$p['project_id'] ? 'selected' : '' ?>><?= caseFormat($p['project_name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <?php endif; ?>
                        <?php if (!empty($bs_warehouses)): ?>
                        <select name="warehouse_id" id="bs-warehouse" class="form-select form-select-sm" style="width: 170px;">
                            <option value=""><?= wLabel('All Warehouses', 'All Shops') ?></option>
                            <?php foreach ($bs_warehouses as $w): ?>
                            <option value="<?= (int)$w['warehouse_id'] ?>" data-project="<?= (int)($w['project_id'] ?? 0) ?>" <?= $warehouse_id === (int)$w['warehouse_id'] ? 'selected' : '' ?>><?= caseFormat($w['warehouse_name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <?php endif; ?>
                        <button type="submit" class="btn btn-primary px-3 fw-bold">
                            <i class="bi bi-arrow-clockwise me-1"></i> <?= t('Update') ?>
                        </button>
                    </form>
                    <!-- Format toggle: European (horizontal) | British (vertical) -->
                    <div class="btn-group btn-group-sm shadow-sm" role="group" aria-label="<?= htmlspecialchars(t('Balance sheet format')) ?>">
                        <a href="?as_of_date=<?= urlencode($as_of_date) ?>&format=european"
                           class="btn <?= $format === 'european' ? 'btn-primary' : 'btn-outline-primary' ?> fw-bold"
                           title="<?= htmlspecialchars(t('Horizontal / two-sided (Assets | Liabilities & Equity)')) ?>">
                            <i class="bi bi-layout-split me-1"></i> <?= t('European') ?>
                        </a>
                        <a href="?as_of_date=<?= urlencode($as_of_date) ?>&format=british"
                           class="btn <?= $format === 'british' ? 'btn-primary' : 'btn-outline-primary' ?> fw-bold"
                           title="<?= htmlspecialchars(t('Vertical / report form (Net current assets → Capital employed)')) ?>">
                            <i class="bi bi-list-columns-reverse me-1"></i> <?= t('British') ?>
                        </a>
                    </div>
                </div>
                <div class="action-buttons d-flex gap-2">
                    <button class="btn btn-sm btn-light border text-dark fw-bold px-3 d-flex align-items-center gap-2" onclick="window.print()">
                        <i class="bi bi-printer fs-6 text-primary"></i> <span><?= t('Print Report') ?></span>
                    </button>
                    <button class="btn btn-sm btn-dark fw-bold px-3 d-flex align-items-center gap-2" onclick="exportToPDF()">
                        <i class="bi bi-file-earmark-pdf fs-6 text-warning"></i> <span><?= t('Save PDF') ?></span>
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- Balance-check banner — accountant's first sanity check -->
    <?php if (!isset($error_message)): ?>
        <?php if ($bs_balanced): ?>
        
        <?php else: ?>
        <div class="alert alert-danger border-0 py-2 px-3 mb-3 d-flex align-items-center d-print-none" style="font-size: 0.9rem;">
            <i class="bi bi-exclamation-triangle-fill me-2 fs-5"></i>
            <div>
                <strong><?= t('BALANCE SHEET DOES NOT BALANCE.') ?></strong>
                <?= t('Difference =') ?> <span class="font-monospace fw-bold"><?= number_format(abs($bs_difference), 2) ?></span>
                (<?= $bs_difference > 0 ? t('Assets exceed Liab.+Equity') : t('Liab.+Equity exceed Assets') ?><?= t('). Check the Trial Balance for posting errors before relying on this report.') ?>
            </div>
        </div>
        <?php endif; ?>
    <?php endif; ?>

    <?php if (!empty($missing_classification ?? [])): ?>
    <div class="alert alert-warning border-0 py-2 px-3 mb-3 d-print-none" style="font-size: 0.85rem;">
        <i class="bi bi-info-circle-fill me-2"></i>
        <strong><?= count($missing_classification) ?> <?= t('account type(s) are unclassified.') ?></strong>
        <?= t('Their accounts may be missing from this Balance Sheet — classify them via Settings → Account Types.') ?>
    </div>
    <?php endif; ?>

    <!-- REPORT BODY -->
    <div class="report-paper shadow mb-5" id="reportContent">
    <!-- Professional Print Header -->
    <div class="print-header d-none d-print-block text-center mb-4">
        <div class="mt-3 text-center">
            <h2 style="color: #495057; font-weight: 600; text-transform: uppercase; margin: 5px 0; font-size: 16pt; letter-spacing: 2px;"><?= t('BALANCE SHEET REPORT') ?></h2>
            <p style="color: #6c757d; margin: 0; font-size: 10pt;"><?= t('Snaphot of the financial position including assets, liabilities, and equity at a specific point in time.') ?></p>
            <p style="color: #444; margin: 5px 0 0; font-size: 9pt; font-weight: 600; text-transform: uppercase;"><?= t('As of:') ?> <?= date('d M Y', strtotime($as_of_date)) ?></p>
            <p style="color: #444; margin: 5px 0 0; font-size: 9pt; font-weight: 600; text-transform: uppercase;"><?= t('Generated At:') ?> <?= date('d M Y, h:i A') ?></p>
        </div>
        <div style="border-bottom: 3px solid #0d6efd; margin-top: 15px; margin-bottom: 25px;"></div>
    </div>

        <!-- Screen Header -->
        <div class="text-center mb-5 pb-3 border-bottom-double d-print-none">
            <?php if ($company_logo): ?>
                <img src="/<?= ltrim($company_logo, '/') ?>" alt="<?= htmlspecialchars(t('Logo')) ?>" class="mb-3" style="max-height: 80px;">
            <?php endif; ?>
            <h2 class="company-title mb-0"><?= htmlspecialchars((string)($company_name ?? '')) ?></h2>
            <h1 class="report-type mb-1"><?= t('BALANCE SHEET') ?></h1>
            <p class="report-date mb-0"><?= t('As of') ?> <?= date('F d, Y', strtotime($as_of_date)) ?></p>
        </div>

        <?php if (isset($error_message)): ?>
            <div class="alert alert-danger mx-4"><?= htmlspecialchars($error_message) ?></div>
        <?php endif; ?>

        <?php if ($format === 'european'): ?>
        <!-- ══════════ EUROPEAN (horizontal / two-sided) ══════════ -->
        <div class="row px-4">
            <!-- ASSETS -->
            <div class="col-md-6 border-end">
                <h4 class="section-title"><?= t('ASSETS') ?></h4>
                <div class="subsection">
                    <h5 class="subsection-header"><?= t('Current Assets') ?></h5>
                    <table data-print-band="always" class="table table-borderless table-sm account-table">
                        <?php foreach ($sections['assets']['current'] as $acc): ?>
                        <tr>
                            <td><?= htmlspecialchars((string)($acc['account_name'] ?? '')) ?></td>
                            <td class="text-end"><?= format_accounting($acc['balance']) ?></td>
                        </tr>
                        <?php endforeach; ?>
                        <tr class="subtotal-row">
                            <td><?= t('Total Current Assets') ?></td>
                            <td class="text-end"><?= format_accounting($sections['assets']['total_current']) ?></td>
                        </tr>
                    </table>
                </div>
                <div class="subsection mt-4">
                    <h5 class="subsection-header"><?= t('Non-Current Assets') ?></h5>
                    <table data-print-band="always" class="table table-borderless table-sm account-table">
                        <?php foreach ($sections['assets']['non_current'] as $acc): ?>
                        <tr>
                            <td><?= htmlspecialchars($acc['account_name']) ?></td>
                            <td class="text-end"><?= format_accounting($acc['balance']) ?></td>
                        </tr>
                        <?php endforeach; ?>
                        <tr class="subtotal-row">
                            <td><?= t('Total Non-Current Assets') ?></td>
                            <td class="text-end"><?= format_accounting($sections['assets']['total_non_current']) ?></td>
                        </tr>
                    </table>
                </div>
                <div class="total-box mt-auto">
                    <div class="d-flex justify-content-between align-items-center">
                        <span class="fw-bold h5 mb-0"><?= t('TOTAL ASSETS') ?></span>
                        <span class="fw-bold h5 mb-0 total-amount double-underline"><?= format_accounting($sections['assets']['total']) ?></span>
                    </div>
                </div>
            </div>

            <!-- LIABILITIES & EQUITY -->
            <div class="col-md-6">
                <h4 class="section-title"><?= t('LIABILITIES & EQUITY') ?></h4>
                <div class="subsection">
                    <h5 class="subsection-header"><?= t('Current Liabilities') ?></h5>
                    <table data-print-band="always" class="table table-borderless table-sm account-table">
                        <?php foreach ($sections['liabilities']['current'] as $acc): ?>
                        <tr>
                            <td><?= htmlspecialchars($acc['account_name']) ?></td>
                            <td class="text-end"><?= format_accounting($acc['balance']) ?></td>
                        </tr>
                        <?php endforeach; ?>
                        <tr class="subtotal-row">
                            <td><?= t('Total Current Liabilities') ?></td>
                            <td class="text-end"><?= format_accounting($sections['liabilities']['total_current']) ?></td>
                        </tr>
                    </table>
                </div>
                <?php if (!empty($sections['liabilities']['non_current'])): ?>
                <div class="subsection mt-4">
                    <h5 class="subsection-header"><?= t('Non-Current Liabilities') ?></h5>
                    <table data-print-band="always" class="table table-borderless table-sm account-table">
                        <?php foreach ($sections['liabilities']['non_current'] as $acc): ?>
                        <tr>
                            <td><?= htmlspecialchars($acc['account_name']) ?></td>
                            <td class="text-end"><?= format_accounting($acc['balance']) ?></td>
                        </tr>
                        <?php endforeach; ?>
                        <tr class="subtotal-row">
                            <td><?= t('Total Non-Current Liabilities') ?></td>
                            <td class="text-end"><?= format_accounting($sections['liabilities']['total_non_current']) ?></td>
                        </tr>
                    </table>
                </div>
                <?php endif; ?>
                <div class="subsection mt-4">
                    <h5 class="subsection-header"><?= t('Equity') ?></h5>
                    <table data-print-band="always" class="table table-borderless table-sm account-table">
                        <?php foreach ($sections['equity']['accounts'] as $acc): ?>
                        <tr>
                            <td><?= htmlspecialchars($acc['account_name']) ?></td>
                            <td class="text-end"><?= format_accounting($acc['balance']) ?></td>
                        </tr>
                        <?php endforeach; ?>
                        <tr class="retained-earnings-row">
                            <td>
                                <strong><?= t('Retained Earnings (Net Profit to Date)') ?></strong>
                                <br><small class="text-muted"><?= t('computed from Revenue − COGS − Expenses up to') ?> <?= date('d M Y', strtotime($as_of_date)) ?></small>
                            </td>
                            <td class="text-end fw-bold"><?= format_accounting($net_income) ?></td>
                        </tr>
                        <tr class="subtotal-row">
                            <td><?= t('Total Equity') ?></td>
                            <td class="text-end"><?= format_accounting($sections['equity']['total']) ?></td>
                        </tr>
                    </table>
                </div>
                <div class="total-box mt-auto">
                    <div class="d-flex justify-content-between align-items-center">
                        <span class="fw-bold h5 mb-0"><?= t('TOTAL LIABILITIES & EQUITY') ?></span>
                        <span class="fw-bold h5 mb-0 total-amount double-underline"><?= format_accounting($sections['liabilities']['total'] + $sections['equity']['total']) ?></span>
                    </div>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <?php if ($format === 'british'):
            // British vertical (report) form — reuses the SAME $sections data.
            $b_nonCurrentAssets = $sections['assets']['total_non_current'];
            $b_currentAssets    = $sections['assets']['total_current'];
            $b_currentLiab      = $sections['liabilities']['total_current'];
            $b_nonCurrentLiab   = $sections['liabilities']['total_non_current'];
            $b_netCurrentAssets = $b_currentAssets - $b_currentLiab;          // working capital
            $b_totalAssetsLessCL= $b_nonCurrentAssets + $b_netCurrentAssets;
            $b_netAssets        = $b_totalAssetsLessCL - $b_nonCurrentLiab;
            $b_capitalEmployed  = $sections['equity']['total'];               // incl. retained earnings
        ?>
        <!-- ══════════ BRITISH (vertical / report form) ══════════ -->
        <div class="px-4 british-format" style="max-width: 780px; margin: 0 auto;">
            <table data-print-band="always" class="table table-borderless account-table mb-0">
                <colgroup><col><col style="width:140px;"><col style="width:160px;"></colgroup>

                <!-- Fixed (Non-current) Assets -->
                <tr><td colspan="3" class="brit-head"><?= t('FIXED (NON-CURRENT) ASSETS') ?></td></tr>
                <?php foreach ($sections['assets']['non_current'] as $acc): ?>
                <tr>
                    <td class="ps-3"><?= htmlspecialchars((string)($acc['account_name'] ?? '')) ?></td>
                    <td class="text-end"><?= format_accounting($acc['balance']) ?></td>
                    <td></td>
                </tr>
                <?php endforeach; ?>
                <tr class="brit-carry"><td class="fw-bold"><?= t('Total Fixed Assets') ?></td><td></td><td class="text-end fw-bold"><?= format_accounting($b_nonCurrentAssets) ?></td></tr>

                <!-- Current Assets -->
                <tr><td colspan="3" class="brit-head pt-3"><?= t('CURRENT ASSETS') ?></td></tr>
                <?php foreach ($sections['assets']['current'] as $acc): ?>
                <tr>
                    <td class="ps-3"><?= htmlspecialchars((string)($acc['account_name'] ?? '')) ?></td>
                    <td class="text-end"><?= format_accounting($acc['balance']) ?></td>
                    <td></td>
                </tr>
                <?php endforeach; ?>
                <tr><td class="ps-3 fst-italic"><?= t('Total Current Assets') ?></td><td class="text-end" style="border-top:1px solid #999;"><?= format_accounting($b_currentAssets) ?></td><td></td></tr>

                <!-- Less: Current Liabilities -->
                <tr><td colspan="3" class="brit-head pt-2"><?= t('LESS: CURRENT LIABILITIES') ?></td></tr>
                <?php foreach ($sections['liabilities']['current'] as $acc): ?>
                <tr>
                    <td class="ps-3"><?= htmlspecialchars((string)($acc['account_name'] ?? '')) ?></td>
                    <td class="text-end">(<?= format_accounting($acc['balance']) ?>)</td>
                    <td></td>
                </tr>
                <?php endforeach; ?>
                <tr><td class="ps-3 fst-italic"><?= t('Total Current Liabilities') ?></td><td class="text-end" style="border-top:1px solid #999;">(<?= format_accounting($b_currentLiab) ?>)</td><td></td></tr>

                <!-- Net Current Assets (working capital) -->
                <tr class="brit-carry"><td class="fw-bold"><?= t('NET CURRENT ASSETS (Working Capital)') ?></td><td></td><td class="text-end fw-bold"><?= format_accounting($b_netCurrentAssets) ?></td></tr>

                <!-- Total assets less current liabilities -->
                <tr class="brit-subtotal"><td class="fw-bold"><?= t('TOTAL ASSETS LESS CURRENT LIABILITIES') ?></td><td></td><td class="text-end fw-bold"><?= format_accounting($b_totalAssetsLessCL) ?></td></tr>

                <!-- Less: Non-current liabilities -->
                <?php if (!empty($sections['liabilities']['non_current'])): ?>
                <tr><td colspan="3" class="brit-head pt-2"><?= t('LESS: NON-CURRENT LIABILITIES') ?></td></tr>
                <?php foreach ($sections['liabilities']['non_current'] as $acc): ?>
                <tr>
                    <td class="ps-3"><?= htmlspecialchars((string)($acc['account_name'] ?? '')) ?></td>
                    <td class="text-end">(<?= format_accounting($acc['balance']) ?>)</td>
                    <td></td>
                </tr>
                <?php endforeach; ?>
                <tr><td class="ps-3 fst-italic"><?= t('Total Non-Current Liabilities') ?></td><td></td><td class="text-end">(<?= format_accounting($b_nonCurrentLiab) ?>)</td></tr>
                <?php endif; ?>

                <!-- Net Assets -->
                <tr class="brit-total"><td class="fw-bold h6 mb-0"><?= t('NET ASSETS') ?></td><td></td><td class="text-end fw-bold h6 mb-0 double-underline"><?= format_accounting($b_netAssets) ?></td></tr>

                <!-- Financed by -->
                <tr><td colspan="3" class="brit-head pt-4"><?= t('FINANCED BY — CAPITAL & RESERVES') ?></td></tr>
                <?php foreach ($sections['equity']['accounts'] as $acc): ?>
                <tr>
                    <td class="ps-3"><?= htmlspecialchars((string)($acc['account_name'] ?? '')) ?></td>
                    <td class="text-end"><?= format_accounting($acc['balance']) ?></td>
                    <td></td>
                </tr>
                <?php endforeach; ?>
                <tr>
                    <td class="ps-3"><?= t('Retained Earnings (Net Profit to Date)') ?></td>
                    <td class="text-end"><?= format_accounting($net_income) ?></td>
                    <td></td>
                </tr>
                <tr class="brit-total"><td class="fw-bold h6 mb-0"><?= t('CAPITAL EMPLOYED') ?></td><td></td><td class="text-end fw-bold h6 mb-0 double-underline"><?= format_accounting($b_capitalEmployed) ?></td></tr>
            </table>

            <p class="text-center text-muted mt-3 d-print-none" style="font-size:0.8rem;">
                <i class="bi bi-info-circle me-1"></i><?= t('Net Assets must equal Capital Employed') ?>
                <?= abs($b_netAssets - $b_capitalEmployed) < 0.01 ? '<span class="text-success fw-bold">✓ balanced</span>' : '<span class="text-danger fw-bold">— ' . t('check Trial Balance') . '</span>' ?>
            </p>
        </div>
        <?php endif; ?>

        <!-- Signature Lines — screen only; keeps the print report clean/smart (matches print-customers.php) -->
        <div class="signature-section mt-5 px-4 pt-5 d-print-none">
            <div class="row">
                <div class="col-4 text-center"><div class="sig-line"></div><p class="small text-uppercase mt-2"><?= t('Prepared By') ?></p></div>
                <div class="col-4 text-center"><div class="sig-line"></div><p class="small text-uppercase mt-2"><?= t('Verified By') ?></p></div>
                <div class="col-4 text-center"><div class="sig-line"></div><p class="small text-uppercase mt-2"><?= t('Approved By') ?></p></div>
            </div>
        </div>

        <!-- Screen-only note — the shared print_footer_html.php below already shows
             "Printed by X on Y" on every printed page; this duplicated that. -->
        <div class="footer-note mt-5 text-center text-muted x-small d-print-none">
            <?= t('Printed on') ?> <?= date('d M Y, H:i') ?> | <?= t('System ID:') ?> <?= session_id() ?>
        </div>
    </div>
</div>

<style>
:root { --accounting-gray: #fcfcfc; --border-color: #333; }
.report-paper { background: #fff; min-height: 1000px; padding: 60px 40px; font-family: 'Inter', 'Segoe UI', serif; color: #333; border: 1px solid #ddd; }
.company-title { font-size: 1.4rem; font-weight: 800; color: #111; letter-spacing: 0.5px; }
.report-type { font-size: 2.2rem; font-weight: 300; color: #555; }
.report-date { font-size: 1.1rem; font-style: italic; color: #777; }
.border-bottom-double { border-bottom: 3px double #000; }
.section-title { background: #444; color: #fff; padding: 8px 15px; font-size: 1.1rem; font-weight: 700; margin-bottom: 20px; text-align: center; }
.subsection-header { border-bottom: 2px solid #555; font-size: 0.95rem; font-weight: 800; margin-bottom: 10px; color: #000; text-transform: uppercase; }
.account-table td { padding: 4px 8px; font-size: 0.9rem; }
.subtotal-row { border-top: 1px solid #000; font-weight: 700; border-bottom: 1px solid #000; }
.subtotal-row td { padding-top: 8px !important; }
.total-box { margin-top: 40px; padding: 15px 0; }
.double-underline { border-bottom: 4px double #000; padding-bottom: 2px; }
.sig-line { border-top: 1px solid #000; width: 80%; margin: 40px auto 0; }
.balance-warning { background: #fff5f5; border: 1px solid #feb2b2; }
.x-small { font-size: 0.75rem; }
.brit-head { font-weight: 800; text-transform: uppercase; font-size: 0.9rem; color: #000; border-bottom: 2px solid #555; padding-top: 6px; }
.brit-carry td { border-top: 1px solid #000; padding-top: 6px; }
.brit-subtotal td { border-top: 1px solid #000; border-bottom: 1px solid #000; background: #f6f8fb; }
.brit-total td { border-top: 2px solid #000; padding-top: 8px; }
.british-format .account-table td { padding: 4px 8px; font-size: 0.9rem; }
.retained-earnings-row td { background: #fafdf5; border-top: 1px dashed #b9c5ad; }
.retained-earnings-row td:first-child { font-size: 0.92rem; color: #1c4532; }
.retained-earnings-row small { font-size: 0.72rem; }
.glass-action-bar { background: rgba(255,255,255,0.9) !important; backdrop-filter: blur(10px); border-radius: 1.25rem !important; border: 1px solid rgba(0,0,0,0.05) !important; }
.icon-circle { width: 40px; height: 40px; display: flex; align-items: center; justify-content: center; border-radius: 50%; font-size: 1.2rem; }
.btn-dark { background-color: #111 !important; border: none; transition: all 0.3s ease; }
.btn-dark:hover { background-color: #333 !important; transform: translateY(-2px); box-shadow: 0 5px 15px rgba(0,0,0,0.2); }
.btn-light:hover { background-color: #f8f9fa !important; transform: translateY(-2px); }
@media print {
    .glass-action-bar, .d-print-none { display: none !important; }
    body { background: #fff !important; }
    /* Zero only TOP spacing — never touch padding-bottom; print_footer_css.php
       reserves it so the fixed footer can't sit on the last content row. */
    body { padding-top: 0 !important; margin-top: 0 !important; }
    .container { width: 100% !important; max-width: 100% !important; padding: 0 !important; margin: 0 !important; }
    /* Keep a bottom clearance on the report so its final rows never render
       under the fixed print footer (i_e_print.md §2/§3). */
    .report-paper { box-shadow: none !important; border: none !important; margin: 0 !important; padding: 0 0 18mm 0 !important; }
    .shadow { box-shadow: none !important; }
    /* Canonical I/E Print margin — see i_e_print.md §1 */
    @page { margin: 10mm 8mm 16mm 8mm; }
    .col-md-6 { width: 48%; float: left; }
    .row { display: block; }

    /* Digits were wrapping across more than one line inside a cell — a
       number should never break, so force every amount cell (European's
       .text-end tds, British's same, and the double-underlined totals) onto
       one line regardless of column width. */
    .report-paper td.text-end,
    .report-paper .total-amount {
        white-space: nowrap !important;
    }
}
</style>

<?php require_once ROOT_DIR . '/includes/print_footer_css.php'; ?>
<div class="d-none d-print-block">
    <?php require_once ROOT_DIR . '/includes/print_footer_html.php'; ?>
</div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/html2pdf.js/0.10.1/html2pdf.bundle.min.js"></script>
<script>
// Narrows the Warehouse dropdown to the chosen project's own linked warehouses
// + any warehouse not tied to a project — client-side only (no AJAX needed,
// the full option list was already rendered server-side).
function bsFilterWarehouses() {
    const projectSel = document.getElementById('bs-project');
    const whSel = document.getElementById('bs-warehouse');
    if (!projectSel || !whSel) return;
    const chosen = projectSel.value;
    let sawSelected = false;
    Array.from(whSel.options).forEach(opt => {
        if (!opt.value) { opt.hidden = false; return; }
        const optProject = opt.getAttribute('data-project') || '0';
        const visible = !chosen || optProject === '0' || optProject === chosen;
        opt.hidden = !visible;
        if (visible && opt.selected) sawSelected = true;
    });
    if (!sawSelected) whSel.value = '';
}
document.addEventListener('DOMContentLoaded', bsFilterWarehouses);

function exportToPDF() {
    const element = document.getElementById('reportContent');
    const opt = {
        margin: [0.5, 0.5],
        filename: 'Balance_Sheet_<?= date('Y-m-d') ?>.pdf',
        image: { type: 'jpeg', quality: 0.98 },
        html2canvas: { scale: 2 },
        jsPDF: { unit: 'in', format: 'a4', orientation: 'portrait' }
    };
    html2pdf().set(opt).from(element).save();
}

$(document).ready(function() {
    logReportAction('Viewed Balance Sheet (Pro)', 'User viewed the professional balance sheet report as of date <?= $as_of_date ?>');
});

const originalExportToPDF = exportToPDF;
exportToPDF = function() {
    logReportAction('Exported Balance Sheet (Pro)', 'User saved the professional balance sheet to PDF');
    originalExportToPDF();
}
</script>

<?php
includeFooter();
ob_end_flush();
?>
