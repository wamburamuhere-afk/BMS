<?php
// scope-audit: skip — reads pos_sales/cash_register_shifts for one shift_id the
// caller is authorised for (own shift, or any shift with canEdit('pos')). A
// cashier's own shift is already guaranteed to be within their warehouse grant
// (enforced at Open Shift, api/pos/open_shift.php) so no separate warehouse
// filter is needed here; canEdit('pos') supervisors/admins can view any shift
// regardless of shop, matching shift_history.php's own reasoning.
/**
 * Z-Report — End-of-shift reconciliation (Phase 9, pos_upgrade_plan.md §7)
 * Printable summary of one closed (or still-active) cash-register shift:
 * cash reconciliation, sales by tender, refunds, voids, and GL posting health.
 */
require_once __DIR__ . '/../../../roots.php';
// Respect the caller's saved language preference (set by header.php on their
// last page load) so t()-wrapped strings below come back in the right
// language, not always English — same pattern used across api/pos/*.php.
if (isset($_SESSION['user_lang'])) {
    loadLanguage($_SESSION['user_lang']);
}
require_once __DIR__ . '/../../../core/pos_shift_reporting.php';
require_once __DIR__ . '/../../../core/pos_denominations.php';

if (!isAuthenticated()) { die(t('Unauthorized')); }
if (!canView('pos'))    { die(t('Permission denied')); }

global $pdo;

$shift_id = isset($_GET['shift_id']) ? (int)$_GET['shift_id'] : 0;
if ($shift_id <= 0) { die(t('Invalid shift ID')); }

$stmt = $pdo->prepare("
    SELECT sh.*, u.username AS cashier_name, r.register_name, r.register_code,
           w.warehouse_name
      FROM cash_register_shifts sh
      LEFT JOIN users u ON sh.user_id = u.user_id
      LEFT JOIN pos_registers r ON sh.register_id = r.register_id
      LEFT JOIN warehouses w ON w.warehouse_id = sh.warehouse_id
     WHERE sh.shift_id = ?
");
$stmt->execute([$shift_id]);
$shift = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$shift) { die(t('Shift not found')); }

// A cashier may only view their own shift's Z-report; anyone with edit rights
// on POS (supervisor/admin) may view any shift — cash reconciliation is
// sensitive, not something every POS user should be able to browse for others.
if ((int)$shift['user_id'] !== (int)$_SESSION['user_id'] && !canEdit('pos')) {
    die(t('Access denied: you may only view your own shift reports.'));
}

// Phase 20 (pos_upgrade_plan.md §8) — cash denomination breakdown, if the
// cashier used the optional grid at open/close. Empty arrays render nothing.
$open_denoms = getDenominationBreakdown($pdo, $shift_id, 'open');
$close_denoms = getDenominationBreakdown($pdo, $shift_id, 'close');

logActivity($pdo, $_SESSION['user_id'], 'Viewed Z-Report', "Viewed Z-Report for shift #{$shift['shift_code']}");

// Live totals — recomputed on demand for an ACTIVE shift (so a supervisor can
// check an in-progress till), and simply reflect the persisted values once the
// shift is closed (close_shift.php already wrote them via the same function).
$totals = $shift['status'] === 'active'
    ? posShiftTenderTotals($pdo, $shift_id)
    : [
        'total_sales' => (float)$shift['total_sales'], 'total_cash_sales' => (float)$shift['total_cash_sales'],
        'total_card_sales' => (float)$shift['total_card_sales'], 'total_mobile_sales' => (float)$shift['total_mobile_sales'],
        'total_credit_sales' => (float)$shift['total_credit_sales'], 'total_refunds' => (float)$shift['total_refunds'],
    ];
$other_tender = max(0.0, round($totals['total_sales'] - $totals['total_cash_sales'] - $totals['total_card_sales'] - $totals['total_mobile_sales'] - $totals['total_credit_sales'], 2));

$extras        = posShiftReportExtras($pdo, $shift_id);
$voids         = ['cnt' => $extras['void_count'], 'amt' => $extras['void_amount']];
$returnCount   = $extras['return_count'];
$unpostedCount = $extras['unposted_count'];

// Transaction listing for the shift (receipt-level detail).
// is_past_entry = an old sale typed in later (Record Old Sale); guarded for a
// tenant that has not run migration 2026_10_27_pos_record_old_sale yet.
$has_past_col = (bool)$pdo->query("SHOW COLUMNS FROM pos_sales LIKE 'is_past_entry'")->fetch();
$txStmt = $pdo->prepare("SELECT sale_id, receipt_number, sale_date, payment_method, grand_total, sale_status, is_return_sale, created_at"
                        . ($has_past_col ? ", is_past_entry" : ", 0 AS is_past_entry") . "
                            FROM pos_sales WHERE shift_id = ? ORDER BY sale_date");
$txStmt->execute([$shift_id]);
$transactions = $txStmt->fetchAll(PDO::FETCH_ASSOC);
$recorded_later = array_values(array_filter($transactions, function ($t) { return !empty($t['is_past_entry']); }));
$is_backdated_shift = !empty($shift['is_past_entry']);

$company_name = getSetting('company_name', 'BUSINESS MANAGEMENT SYSTEM');
$currency     = getSetting('currency', 'TZS');
?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= t('Z-Report') ?> — <?= htmlspecialchars($shift['shift_code']) ?></title>
    <style>
        * { box-sizing: border-box; }
        body { font-family: Arial, Helvetica, sans-serif; max-width: 780px; margin: 0 auto; padding: 20px; font-size: 13px; color: #222; }
        h1 { font-size: 18px; margin: 0 0 2px; }
        .sub { color: #666; margin-bottom: 16px; }
        .section { border: 1px solid #ddd; border-radius: 6px; padding: 12px 16px; margin-bottom: 14px; }
        .section h2 { font-size: 13px; text-transform: uppercase; letter-spacing: .04em; color: #555; margin: 0 0 10px; }
        .row { display: flex; justify-content: space-between; padding: 3px 0; }
        .row.total { font-weight: bold; border-top: 1px solid #ccc; margin-top: 6px; padding-top: 6px; }
        .diff-ok { color: #1a7f37; }
        .diff-bad { color: #c0392b; font-weight: bold; }
        table { width: 100%; border-collapse: collapse; font-size: 12px; }
        th, td { text-align: left; padding: 5px 6px; border-bottom: 1px solid #eee; }
        th { background: #f6f6f6; }
        .text-end { text-align: right; }
        .badge { display: inline-block; padding: 1px 8px; border-radius: 10px; font-size: 11px; }
        .badge-voided { background: #fde2e2; color: #a02020; }
        .badge-return { background: #fff3cd; color: #856404; }
        .badge-completed { background: #e6f4ea; color: #1a7f37; }
        .badge-past { background: #0d6efd; color: #fff; }
        .info-box { background: #e7f1ff; border: 1px solid #b6d4fe; color: #0b3a82; padding: 8px 12px; border-radius: 6px; margin-bottom: 14px; }
        .muted { color: #777; font-size: 11px; }
        .warn-box { background: #fff3cd; border: 1px solid #ffe08a; color: #6b4e00; padding: 8px 12px; border-radius: 6px; margin-bottom: 14px; }
        @media print { .no-print { display: none; } }
        /* Phone only (mobile_view_plan.md §S1). "screen": the printed Z-report keeps its tables.
           Each transaction becomes a small block; labels come from data-label (the column header). */
        @media screen and (max-width: 767.98px) {
            body { padding: 12px; font-size: 14px; }
            .section { padding: 10px 12px; }
            table.zr-stack, table.zr-stack tbody { display: block; width: 100%; }
            table.zr-stack thead { display: none; }
            table.zr-stack tr { display: block; border: 1px solid #ddd; border-radius: 8px; margin: 0 0 8px; padding: 4px 10px; }
            table.zr-stack td { display: flex; justify-content: space-between; align-items: center; gap: 10px; border: 0; padding: 4px 0; text-align: right; font-size: 13px; overflow-wrap: anywhere; }
            table.zr-stack td::before { content: attr(data-label); color: #777; font-weight: 600; text-align: left; flex: 0 0 auto; }
            table.zr-stack td.zr-empty { display: block; text-align: center; }
            table.zr-stack td.zr-empty::before { content: none; }
        }
    </style>
</head>
<body>
    <div class="no-print" style="text-align:right; margin-bottom: 10px;">
        <button onclick="window.print()"><?= t('Print') ?></button>
        <button onclick="window.close()"><?= t('Close') ?></button>
    </div>

    <h1><?= htmlspecialchars($company_name) ?> — <?= t('Z-Report') ?></h1>
    <div class="sub">
        <?= t('Shift') ?> <?= htmlspecialchars($shift['shift_code']) ?> ·
        <?= t('Register:') ?> <?= $shift['register_name'] ? caseFormat($shift['register_name']) : t('N/A') ?> (<?= htmlspecialchars($shift['register_code'] ?: '—') ?>)
        <?php if ($shift['warehouse_name']): ?> · <?= wLabel('Warehouse:', 'Shop:') ?> <?= caseFormat($shift['warehouse_name']) ?><?php endif; ?> ·
        <?= t('Cashier:') ?> <?= $shift['cashier_name'] ? caseFormat($shift['cashier_name']) : t('N/A') ?><br>
        <?= t('Opened:') ?> <?= date('d/m/Y H:i', strtotime($shift['start_time'])) ?>
        <?php if ($shift['end_time']): ?> · <?= t('Closed:') ?> <?= date('d/m/Y H:i', strtotime($shift['end_time'])) ?><?php endif; ?>
        · <?= t('Status:') ?> <strong><?= htmlspecialchars(ucfirst($shift['status'])) ?></strong>
    </div>

    <?php if ($is_backdated_shift): ?>
    <div class="info-box">
        <strong><?= t('Back-dated shift.') ?></strong> <?= t('Created for sales recorded later for this day. No cash was counted, so the counted cash follows the expected cash.') ?>
    </div>
    <?php endif; ?>

    <?php if ($unpostedCount > 0): ?>
    <div class="warn-box">
        <strong>⚠ <?= t('Accounting warning:') ?></strong> <?= sprintf(t('%d sale(s) in this shift did not post to the General Ledger (best-effort posting — check the chart-of-accounts configuration). These sales are still valid and included in the totals below; they are simply not yet reflected on the Trial Balance/Balance Sheet.'), $unpostedCount) ?>
    </div>
    <?php endif; ?>

    <div class="section">
        <h2><?= t('Cash Reconciliation') ?></h2>
        <div class="row"><span><?= t('Starting Cash') ?></span><span><?= $currency ?> <?= number_format((float)$shift['starting_cash'], 2) ?></span></div>
        <div class="row"><span><?= t('Cash In (manual)') ?></span><span><?= $currency ?> <?= number_format((float)$shift['cash_in'], 2) ?></span></div>
        <div class="row"><span><?= t('Cash Out (manual)') ?></span><span><?= $currency ?> <?= number_format((float)$shift['cash_out'], 2) ?></span></div>
        <div class="row"><span><?= t('Cash Sales') ?></span><span><?= $currency ?> <?= number_format($totals['total_cash_sales'], 2) ?></span></div>
        <div class="row"><span><?= t('Cash Refunds') ?></span><span>-<?= $currency ?> <?= number_format($totals['total_refunds'], 2) ?></span></div>
        <div class="row total"><span><?= t('Expected Cash') ?></span><span><?= $currency ?> <?= number_format((float)$shift['expected_cash'], 2) ?></span></div>
        <?php if ($shift['status'] !== 'active'): ?>
        <div class="row"><span><?= t('Actual Counted Cash') ?></span><span><?= $currency ?> <?= number_format((float)$shift['ending_cash'], 2) ?></span></div>
        <?php $diff = (float)$shift['cash_difference']; ?>
        <div class="row total"><span><?= t('Difference') ?></span><span class="<?= abs($diff) < 0.01 ? 'diff-ok' : 'diff-bad' ?>"><?= $currency ?> <?= number_format($diff, 2) ?></span></div>
        <?php endif; ?>
    </div>

    <?php if (!empty($open_denoms) || !empty($close_denoms)): ?>
    <div class="section">
        <h2><?= t('Cash Denomination Count') ?></h2>
        <div style="display:flex; gap:24px; flex-wrap:wrap;">
            <?php foreach (['open' => [t('At Shift Open'), $open_denoms], 'close' => [t('At Shift Close'), $close_denoms]] as $ctx => [$label, $rows]): ?>
                <?php if (!empty($rows)): ?>
                <table style="min-width:220px;">
                    <thead><tr><th colspan="3"><?= $label ?></th></tr>
                        <tr><th><?= t('Denomination') ?></th><th class="text-end"><?= t('Count') ?></th><th class="text-end"><?= t('Subtotal') ?></th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($rows as $r): ?>
                        <tr>
                            <td><?= $currency ?> <?= number_format($r['denomination_value'], 0) ?></td>
                            <td class="text-end"><?= (int)$r['count'] ?></td>
                            <td class="text-end"><?= $currency ?> <?= number_format($r['subtotal'], 2) ?></td>
                        </tr>
                        <?php endforeach; ?>
                        <tr class="total"><td colspan="2"><?= t('Total:') ?></td><td class="text-end"><?= $currency ?> <?= number_format(array_sum(array_column($rows, 'subtotal')), 2) ?></td></tr>
                    </tbody>
                </table>
                <?php endif; ?>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>

    <div class="section">
        <h2><?= t('Sales by Tender') ?></h2>
        <div class="row"><span><?= t('Cash') ?></span><span><?= $currency ?> <?= number_format($totals['total_cash_sales'], 2) ?></span></div>
        <div class="row"><span><?= t('Card') ?></span><span><?= $currency ?> <?= number_format($totals['total_card_sales'], 2) ?></span></div>
        <div class="row"><span><?= t('Mobile Money') ?></span><span><?= $currency ?> <?= number_format($totals['total_mobile_sales'], 2) ?></span></div>
        <div class="row"><span><?= t('Credit (on account)') ?></span><span><?= $currency ?> <?= number_format($totals['total_credit_sales'], 2) ?></span></div>
        <?php if ($other_tender > 0.009): ?>
        <div class="row"><span><?= t('Other (bank transfer / voucher / loyalty)') ?></span><span><?= $currency ?> <?= number_format($other_tender, 2) ?></span></div>
        <?php endif; ?>
        <div class="row total"><span><?= t('Gross Sales') ?></span><span><?= $currency ?> <?= number_format($totals['total_sales'], 2) ?></span></div>
        <div class="row"><span><?= sprintf(t('Refunds (%d)'), $returnCount) ?></span><span>-<?= $currency ?> <?= number_format($totals['total_refunds'], 2) ?></span></div>
        <div class="row"><span><?= sprintf(t('Voided Sales (%d, excluded above)'), (int)$voids['cnt']) ?></span><span><?= $currency ?> <?= number_format((float)$voids['amt'], 2) ?></span></div>
        <div class="row total"><span><?= t('Net Sales') ?></span><span><?= $currency ?> <?= number_format($totals['total_sales'] - $totals['total_refunds'], 2) ?></span></div>
    </div>

    <div class="section">
        <h2><?= sprintf(t('Transactions (%d)'), count($transactions)) ?></h2>
        <table class="zr-stack">
            <thead><tr><th><?= t('Receipt #') ?></th><th><?= t('Time') ?></th><th><?= t('Type') ?></th><th><?= t('Method') ?></th><th class="text-end"><?= t('Amount') ?></th><th><?= t('Status') ?></th></tr></thead>
            <tbody>
                <?php foreach ($transactions as $t): ?>
                <tr>
                    <td data-label="<?= htmlspecialchars(t('Receipt #')) ?>"><?= htmlspecialchars($t['receipt_number']) ?><?php if (!empty($t['is_past_entry'])): ?> <span class="badge badge-past"><?= t('Old sale') ?></span><?php endif; ?></td>
                    <td data-label="<?= htmlspecialchars(t('Time')) ?>"><?= date('H:i', strtotime($t['sale_date'])) ?></td>
                    <td data-label="<?= htmlspecialchars(t('Type')) ?>"><?= $t['is_return_sale'] ? t('Return') : t('Sale') ?></td>
                    <td data-label="<?= htmlspecialchars(t('Method')) ?>"><?= htmlspecialchars(ucfirst(str_replace('_', ' ', $t['payment_method']))) ?></td>
                    <td class="text-end" data-label="<?= htmlspecialchars(t('Amount')) ?>"><?= number_format((float)$t['grand_total'], 2) ?></td>
                    <td data-label="<?= htmlspecialchars(t('Status')) ?>"><span class="badge badge-<?= $t['sale_status'] === 'voided' ? 'voided' : ($t['is_return_sale'] ? 'return' : 'completed') ?>"><?= htmlspecialchars(ucfirst($t['sale_status'])) ?></span></td>
                </tr>
                <?php endforeach; ?>
                <?php if (!$transactions): ?>
                <tr><td colspan="6" class="zr-empty" style="text-align:center; color:#888;"><?= t('No transactions in this shift') ?></td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <?php if ($recorded_later): ?>
    <div class="section">
        <h2><?= sprintf(t('Recorded later (%d)'), count($recorded_later)) ?></h2>
        <table class="zr-stack">
            <thead><tr><th><?= t('Receipt #') ?></th><th><?= t('Sale time') ?></th><th><?= t('Entered') ?></th><th class="text-end"><?= t('Amount') ?></th><th><?= t('Status') ?></th></tr></thead>
            <tbody>
                <?php foreach ($recorded_later as $t): ?>
                <tr>
                    <td data-label="<?= htmlspecialchars(t('Receipt #')) ?>"><?= htmlspecialchars($t['receipt_number']) ?></td>
                    <td data-label="<?= htmlspecialchars(t('Sale time')) ?>"><?= date('d/m/Y H:i', strtotime($t['sale_date'])) ?></td>
                    <td class="muted" data-label="<?= htmlspecialchars(t('Entered')) ?>"><?= date('d/m/Y H:i', strtotime($t['created_at'])) ?></td>
                    <td class="text-end" data-label="<?= htmlspecialchars(t('Amount')) ?>"><?= number_format((float)$t['grand_total'], 2) ?></td>
                    <td data-label="<?= htmlspecialchars(t('Status')) ?>"><?= htmlspecialchars(ucfirst($t['sale_status'])) ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>

    <?php if (!empty($shift['notes'])): ?>
    <div class="section"><h2><?= t('Notes') ?></h2><div><?= nl2br(htmlspecialchars($shift['notes'])) ?></div></div>
    <?php endif; ?>
</body>
</html>
