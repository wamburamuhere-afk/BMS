<?php
// Include roots configuration
require_once dirname(__DIR__, 3) . '/roots.php';

// Enforce permission BEFORE any output
autoEnforcePermission('payroll');

includeHeader();

// Activity log — viewing a sensitive statutory register.
logActivity($pdo, $_SESSION['user_id'] ?? 0, "Viewed PAYE Register report");

// ── Filters (default: current month) ─────────────────────────────────────────
$f_from = preg_match('/^\d{4}-\d{2}$/', $_GET['from'] ?? '') ? $_GET['from'] : date('Y-m');
$f_to   = preg_match('/^\d{4}-\d{2}$/', $_GET['to'] ?? '')   ? $_GET['to']   : date('Y-m');
$f_dept = (isset($_GET['dept']) && $_GET['dept'] !== '') ? (int)$_GET['dept'] : 0;
$f_status = in_array($_GET['st'] ?? '', ['paid','approved','pending'], true) ? $_GET['st'] : '';

$departments = $pdo->query("SELECT department_id, department_name FROM departments WHERE status='active' ORDER BY department_name")->fetchAll(PDO::FETCH_ASSOC);

$where = ["p.payroll_period >= ?", "p.payroll_period <= ?", "p.payment_status <> 'cancelled'"];
$params = [$f_from, $f_to];
// Project-scope (employees) so non-admins only see their scope.
if (function_exists('scopeFilterSqlNullable')) { $where[] = ltrim(scopeFilterSqlNullable('project', 'e'), ' AND') ?: '1'; }
if ($f_dept)   { $where[] = "e.department_id = ?"; $params[] = $f_dept; }
if ($f_status) { $where[] = "p.payment_status = ?"; $params[] = $f_status; }
$whereSql = implode(' AND ', array_filter($where));

$stmt = $pdo->prepare("
    SELECT p.payroll_id, p.payroll_period, p.gross_salary, p.nssf_employee, p.tax_amount,
           p.net_salary, p.payment_status, p.payment_date,
           e.employee_number, e.first_name, e.last_name, d.department_name
      FROM payroll p
      JOIN employees e   ON e.employee_id = p.employee_id
      LEFT JOIN departments d ON d.department_id = e.department_id
     WHERE $whereSql
  ORDER BY p.payroll_period DESC, e.first_name, e.last_name
");
$stmt->execute($params);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

$t_gross = $t_nssf = $t_taxable = $t_paye = $t_net = 0.0;
foreach ($rows as $r) {
    $t_gross   += (float)$r['gross_salary'];
    $t_nssf    += (float)$r['nssf_employee'];
    $taxable    = max(0, (float)$r['gross_salary'] - (float)$r['nssf_employee']);
    $t_taxable += $taxable;
    $t_paye    += (float)$r['tax_amount'];
    $t_net     += (float)$r['net_salary'];
}
$rangeLabel = date('M Y', strtotime($f_from.'-01')) . ' – ' . date('M Y', strtotime($f_to.'-01'));
$statusBadge = function ($s) {
    $map = ['paid'=>'background:#052c65;color:#fff;','approved'=>'background:#0d6efd;color:#fff;','rejected'=>'background:#dc3545;color:#fff;'];
    $st = $map[$s] ?? 'background:#e9ecef;color:#495057;';
    return '<span class="badge" style="'.$st.'padding:5px 10px;border-radius:20px;">'.ucfirst($s ?: 'pending').'</span>';
};
?>

<div class="container-fluid mt-4">
    <!-- Print header -->
    <div class="d-none d-print-block text-center mb-2">
        <h4 style="margin:0;text-transform:uppercase;"><?= t('PAYE Register') ?></h4>
        <div class="small text-muted"><?= htmlspecialchars(t('Period:')) ?> <?= caseFormat($rangeLabel) ?> · <?= t('Generated') ?> <?= date('d M Y') ?></div>
    </div>

    <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-2 mb-4 d-print-none">
        <div>
            <h2 class="fw-bold text-dark mb-1"><i class="bi bi-person-vcard text-primary"></i> <?= htmlspecialchars(t('PAYE Register')) ?></h2>
            <p class="text-muted mb-0"><?= htmlspecialchars(t('Per-employee PAYE (on gross − NSSF) — supporting schedule for the TRA PAYE return')) ?></p>
        </div>
        <div class="d-flex gap-2">
            <button onclick="window.print()" class="btn btn-outline-primary"><i class="bi bi-printer me-1"></i> <?= htmlspecialchars(t('Print')) ?></button>
            <a href="<?= getUrl('statutory_remittances') ?>" class="btn btn-outline-primary"><i class="bi bi-receipt me-1"></i> <?= htmlspecialchars(t('Remittances')) ?></a>
            <a href="<?= getUrl('payroll') ?>" class="btn btn-outline-primary"><i class="bi bi-arrow-left me-1"></i> <?= htmlspecialchars(t('Payroll')) ?></a>
        </div>
    </div>

    <!-- Filters -->
    <form class="card border-0 shadow-sm mb-4 d-print-none" method="get">
        <div class="card-body">
            <div class="row g-2 align-items-end">
                <div class="col-6 col-md-3">
                    <label class="form-label small fw-bold text-muted"><?= t('From (month)') ?></label>
                    <input type="month" name="from" value="<?= safe_output($f_from) ?>" class="form-control">
                </div>
                <div class="col-6 col-md-3">
                    <label class="form-label small fw-bold text-muted"><?= t('To (month)') ?></label>
                    <input type="month" name="to" value="<?= safe_output($f_to) ?>" class="form-control">
                </div>
                <div class="col-6 col-md-2">
                    <label class="form-label small fw-bold text-muted"><?= t('Department') ?></label>
                    <select name="dept" class="form-select">
                        <option value=""><?= htmlspecialchars(t('All')) ?></option>
                        <?php foreach ($departments as $d): ?>
                            <option value="<?= (int)$d['department_id'] ?>" <?= $f_dept===(int)$d['department_id']?'selected':'' ?>><?= caseFormat($d['department_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-6 col-md-2">
                    <label class="form-label small fw-bold text-muted"><?= t('Status') ?></label>
                    <select name="st" class="form-select">
                        <option value=""><?= htmlspecialchars(t('All')) ?></option>
                        <option value="pending"  <?= $f_status==='pending' ?'selected':'' ?>><?= htmlspecialchars(t('Pending')) ?></option>
                        <option value="approved" <?= $f_status==='approved'?'selected':'' ?>><?= htmlspecialchars(t('Approved')) ?></option>
                        <option value="paid"     <?= $f_status==='paid'    ?'selected':'' ?>><?= htmlspecialchars(t('Paid')) ?></option>
                    </select>
                </div>
                <div class="col-12 col-md-2">
                    <button class="btn btn-primary w-100"><i class="bi bi-funnel me-1"></i> <?= htmlspecialchars(t('Filter')) ?></button>
                </div>
            </div>
        </div>
    </form>

    <!-- Summary cards -->
    <div class="row g-3 mb-4 d-print-none">
        <div class="col-6 col-md-3">
            <div class="card border-0 shadow-sm text-center p-3" style="background:#e7f0ff;border:1px solid #b6ccfe !important;">
                <div class="fs-5 fw-bold text-primary"><?= count($rows) ?></div><div class="small text-muted"><?= htmlspecialchars(t('Records')) ?></div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="card border-0 shadow-sm text-center p-3">
                <div class="fs-5 fw-bold text-dark"><?= htmlspecialchars(bmsCurrencySymbol()) ?><?= number_format($t_taxable,0) ?></div><div class="small text-muted"><?= htmlspecialchars(t('Total taxable')) ?></div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="card border-0 shadow-sm text-center p-3">
                <div class="fs-5 fw-bold" style="color:#052c65;"><?= htmlspecialchars(bmsCurrencySymbol()) ?><?= number_format($t_paye,0) ?></div><div class="small text-muted"><?= htmlspecialchars(t('Total PAYE')) ?></div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="card border-0 shadow-sm text-center p-3">
                <div class="fs-5 fw-bold text-dark"><?= htmlspecialchars(bmsCurrencySymbol()) ?><?= number_format($t_nssf,0) ?></div><div class="small text-muted"><?= htmlspecialchars(t('Total NSSF')) ?></div>
            </div>
        </div>
    </div>

    <div class="card border-0 shadow-sm">
        <div class="card-header bg-white py-3 border-bottom d-print-none"><h5 class="mb-0 fw-bold"><?= t('PAYE by Employee') ?> — <?= caseFormat($rangeLabel) ?></h5></div>
        <div class="card-body">
            <div class="table-responsive">
                <table data-print-band="always" id="payeTable" class="table table-hover align-middle" style="width:100%">
                    <thead class="table-light">
                        <tr>
                            <th class="ps-3" style="width:60px;"><?= t('S/NO') ?></th>
                            <th><?= t('Employee') ?></th>
                            <th><?= t('Dept') ?></th>
                            <th><?= t('Period') ?></th>
                            <th class="text-end"><?= t('Gross') ?></th>
                            <th class="text-end"><?= t('NSSF') ?></th>
                            <th class="text-end"><?= t('Taxable') ?></th>
                            <th class="text-end"><?= t('PAYE') ?></th>
                            <th class="text-end"><?= t('Net') ?></th>
                            <th class="text-center"><?= t('Status') ?></th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if ($rows): $i=1; foreach ($rows as $r):
                        $taxable = max(0, (float)$r['gross_salary'] - (float)$r['nssf_employee']); ?>
                        <tr>
                            <td class="ps-3"><?= $i++ ?></td>
                            <td><div class="fw-semibold"><?= caseFormat($r['first_name'].' '.$r['last_name']) ?></div><div class="small text-muted">#<?= caseFormat($r['employee_number'] ?: '—') ?></div></td>
                            <td><?= caseFormat($r['department_name'] ?: '—') ?></td>
                            <td data-order="<?= htmlspecialchars($r['payroll_period']) ?>"><?= caseFormat(date('M Y', strtotime($r['payroll_period'].'-01'))) ?></td>
                            <td class="text-end" data-order="<?= (float)$r['gross_salary'] ?>"><?= number_format((float)$r['gross_salary'],0) ?></td>
                            <td class="text-end text-muted" data-order="<?= (float)$r['nssf_employee'] ?>"><?= number_format((float)$r['nssf_employee'],0) ?></td>
                            <td class="text-end" data-order="<?= $taxable ?>"><?= number_format($taxable,0) ?></td>
                            <td class="text-end fw-bold" style="color:#052c65;" data-order="<?= (float)$r['tax_amount'] ?>"><?= number_format((float)$r['tax_amount'],0) ?></td>
                            <td class="text-end" data-order="<?= (float)$r['net_salary'] ?>"><?= number_format((float)$r['net_salary'],0) ?></td>
                            <td class="text-center"><?= $statusBadge($r['payment_status'] ?? 'pending') ?></td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                    <?php if ($rows): ?>
                    <tfoot>
                        <tr class="fw-bold table-light">
                            <td colspan="4" class="text-end"><?= htmlspecialchars(t('Totals')) ?></td>
                            <td class="text-end"><?= number_format($t_gross,0) ?></td>
                            <td class="text-end"><?= number_format($t_nssf,0) ?></td>
                            <td class="text-end"><?= number_format($t_taxable,0) ?></td>
                            <td class="text-end" style="color:#052c65;"><?= number_format($t_paye,0) ?></td>
                            <td class="text-end"><?= number_format($t_net,0) ?></td>
                            <td></td>
                        </tr>
                    </tfoot>
                    <?php endif; ?>
                </table>
            </div>
        </div>
    </div>
</div>

<script>
// A register: every row stays on one page so Print and the Totals footer cover it all.
$(function () {
    $('#payeTable').DataTable({
        responsive: false, autoWidth: false, paging: false, info: false, order: [],
        dom: '<"d-print-none"f>rt',
        columnDefs: [{ type: 'num', targets: [0, 4, 5, 6, 7, 8] }],
        language: { emptyTable: <?= tj('No payroll records for this range.') ?> }
    });
});
</script>

<?php require_once dirname(__DIR__, 3) . '/footer.php'; ?>
