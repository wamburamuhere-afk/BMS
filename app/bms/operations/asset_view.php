<?php
/**
 * app/bms/operations/asset_view.php
 *
 * Asset detail page (Asset Register & PPE Schedule, Phase 5.4): the full master
 * record, both depreciation areas (book + tax) with live values and the posted
 * period schedule, maintenance history, the immutable audit log, photo, and a
 * QR code generated from the asset code.
 */
ob_start();
global $pdo;
require_once __DIR__ . '/../../../roots.php';
require_once __DIR__ . '/../../../core/asset_depreciation_service.php';
require_once __DIR__ . '/../../../core/asset_settings.php';

autoEnforcePermission('assets');

$asset_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

// ── Load the asset with category / custodian / supplier names ────────────────
// scope-audit: skip — assets have no project_id; suppliers is joined below
// only to show the supplier name, not to expose project-scoped data.
$stmt = $pdo->prepare("
    SELECT a.*,
           c.category_name, c.is_depreciable, c.gl_asset_account, c.gl_accum_account, c.gl_expense_account,
           TRIM(CONCAT(COALESCE(u.first_name,''),' ',COALESCE(u.last_name,''))) AS custodian_name,
           u.username AS custodian_username,
           s.supplier_name
      FROM assets a
      LEFT JOIN asset_categories c ON c.category_id = a.category_id
      LEFT JOIN users u            ON u.user_id     = a.custodian_id
      LEFT JOIN suppliers s        ON s.supplier_id = a.supplier_id
     WHERE a.asset_id = ? AND a.status != 'deleted'
");
$stmt->execute([$asset_id]);
$asset = $stmt->fetch(PDO::FETCH_ASSOC);

includeHeader();

if (!$asset) {
    echo '<div class="container-fluid py-5"><div class="alert alert-warning">' . t('Asset not found.') . ' <a href="' . getUrl('assets') . '">' . t('Back to register') . '</a></div></div>';
    includeFooter();
    ob_end_flush();
    return;
}

$cost    = (float)$asset['cost'];
$timing  = getAssetSettings($pdo)['depreciation_timing'];
$today   = date('Y-m-d');

// ── Depreciation areas + live values ─────────────────────────────────────────
$areaStmt = $pdo->prepare("SELECT * FROM asset_depreciation_areas WHERE asset_id = ?");
$areaStmt->execute([$asset_id]);
$areaRows = [];
foreach ($areaStmt->fetchAll(PDO::FETCH_ASSOC) as $r) { $areaRows[$r['area']] = $r; }

$liveCalc = [];
foreach (['book', 'tax'] as $area) {
    if (isset($areaRows[$area])) {
        $liveCalc[$area] = calcAreaDepreciation($areaRows[$area], $cost, $today, $timing);
    }
}

// Posted depreciation entries per area.
$entStmt = $pdo->prepare("SELECT * FROM depreciation_entries WHERE asset_id = ? ORDER BY area, period_end");
$entStmt->execute([$asset_id]);
$entries = ['book' => [], 'tax' => []];
foreach ($entStmt->fetchAll(PDO::FETCH_ASSOC) as $e) { $entries[$e['area']][] = $e; }

// Maintenance history (maintenance_logs — the one GL-posting maintenance
// system; the old zero-posting asset_maintenance table has been retired).
$mStmt = $pdo->prepare("SELECT * FROM maintenance_logs WHERE asset_id = ? AND status != 'deleted' ORDER BY maintenance_date DESC");
$mStmt->execute([$asset_id]);
$maintenance = $mStmt->fetchAll(PDO::FETCH_ASSOC);

// Audit log (with the user who made each change).
$aStmt = $pdo->prepare("
    SELECT l.*, TRIM(CONCAT(COALESCE(u.first_name,''),' ',COALESCE(u.last_name,''))) AS changed_name, u.username
      FROM asset_audit_log l
      LEFT JOIN users u ON u.user_id = l.changed_by
     WHERE l.asset_id = ?
  ORDER BY l.changed_at DESC, l.id DESC
");
$aStmt->execute([$asset_id]);
$auditLog = $aStmt->fetchAll(PDO::FETCH_ASSOC);

// Disposal snapshot (if any).
$dStmt = $pdo->prepare("SELECT * FROM asset_disposals WHERE asset_id = ?");
$dStmt->execute([$asset_id]);
$disposal = $dStmt->fetch(PDO::FETCH_ASSOC) ?: null;

$can_edit  = canEdit('assets');
$is_disposed = in_array($asset['status'], ['disposed','written_off'], true) || $disposal;

$statusColors = ['active'=>'success','maintenance'=>'warning','disposed'=>'danger','written_off'=>'danger'];
$condColors   = ['excellent'=>'success','good'=>'info','fair'=>'warning','poor'=>'danger','eol'=>'dark'];
function tzs($v) { return number_format((float)$v, 2) . ' ' . bmsCompanyCurrency(); }
?>

<div class="container-fluid py-4">
    <nav aria-label="breadcrumb" class="mb-3 d-print-none">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="<?= getUrl('dashboard') ?>"><?= t('Dashboard') ?></a></li>
            <li class="breadcrumb-item"><a href="<?= getUrl('assets') ?>"><?= t('Assets') ?></a></li>
            <li class="breadcrumb-item active"><?= caseFormat($asset['asset_code']) ?></li>
        </ol>
    </nav>

    <!-- Header -->
    <div class="card border-0 shadow-sm mb-4">
        <div class="card-body p-4">
            <div class="d-flex justify-content-between align-items-start flex-wrap gap-3">
                <div>
                    <h3 class="fw-bold mb-1"><?= caseFormat($asset['asset_name']) ?></h3>
                    <div class="text-muted">
                        <span class="badge bg-dark-subtle text-dark border me-2"><?= caseFormat($asset['asset_code']) ?></span>
                        <?= caseFormat($asset['category_name'] ?: $asset['category']) ?>
                        <span class="badge bg-<?= $statusColors[$asset['status']] ?? 'secondary' ?> ms-2"><?= ucfirst($asset['status']) ?></span>
                        <?php if ($asset['condition']): ?>
                        <span class="badge bg-<?= $condColors[$asset['condition']] ?? 'secondary' ?>-subtle text-<?= $condColors[$asset['condition']] ?? 'secondary' ?>-emphasis border ms-1"><?= ucfirst($asset['condition']) ?></span>
                        <?php endif; ?>
                        <span class="badge bg-light text-dark border ms-1"><?= $asset['acquisition_type'] === 'existing' ? t('Take-on') : t('New acquisition') ?></span>
                    </div>
                </div>
                <div class="text-end d-print-none">
                    <?php if ($can_edit): ?>
                        <?php if (!$is_disposed): ?>
                        <a href="<?= getUrl('assets') ?>?dep_asset=<?= $asset_id ?>" class="btn btn-outline-primary"><i class="bi bi-calculator me-1"></i> <?= t('Run Depreciation') ?></a>
                        <?php endif; ?>
                        <button class="btn btn-outline-warning" data-bs-toggle="modal" data-bs-target="#maintenanceModal"><i class="bi bi-tools me-1"></i> <?= t('Log Maintenance') ?></button>
                        <?php if (!$is_disposed): ?>
                        <button class="btn btn-outline-danger" data-bs-toggle="modal" data-bs-target="#disposeModal"><i class="bi bi-box-arrow-right me-1"></i> <?= t('Dispose') ?></button>
                        <?php endif; ?>
                    <?php endif; ?>
                    <a href="<?= getUrl('assets') ?>" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i> <?= t('Back') ?></a>
                </div>
            </div>
        </div>
    </div>

    <?php if ($disposal): ?>
    <div class="card border-0 shadow-sm mb-4 border-start border-danger border-4">
        <div class="card-body">
            <h6 class="fw-bold text-danger mb-3"><i class="bi bi-box-arrow-right me-1"></i> <?= t('Disposed') ?> (<?= ucfirst(str_replace('_',' ',$disposal['method'])) ?><?= t(') on') ?> <?= caseFormat($disposal['disposal_date']) ?></h6>
            <div class="row g-3 text-center">
                <div class="col-6 col-md-2"><div class="small text-muted"><?= t('Original Cost') ?></div><div class="fw-bold"><?= tzs($disposal['original_cost']) ?></div></div>
                <div class="col-6 col-md-2"><div class="small text-muted"><?= t('Accum Dep (Book)') ?></div><div class="fw-bold"><?= tzs($disposal['accum_dep_book_at_disposal']) ?></div></div>
                <div class="col-6 col-md-2"><div class="small text-muted"><?= t('NBV at Disposal') ?></div><div class="fw-bold"><?= tzs($disposal['nbv_at_disposal']) ?></div></div>
                <div class="col-6 col-md-2"><div class="small text-muted"><?= t('Proceeds') ?></div><div class="fw-bold"><?= tzs($disposal['proceeds']) ?></div></div>
                <div class="col-6 col-md-2"><div class="small text-muted"><?= t('Gain / (Loss)') ?></div><div class="fw-bold <?= $disposal['gain_loss'] >= 0 ? 'text-success' : 'text-danger' ?>"><?= tzs($disposal['gain_loss']) ?></div></div>
                <div class="col-6 col-md-2"><div class="small text-muted"><?= t('Accum Dep (Tax)') ?></div><div class="fw-bold"><?= tzs($disposal['accum_dep_tax_at_disposal']) ?></div></div>
            </div>
            <?php if ($disposal['notes']): ?><div class="small text-muted mt-2"><i class="bi bi-sticky me-1"></i><?= caseFormat($disposal['notes']) ?></div><?php endif; ?>
            <div class="small text-muted mt-2"><i class="bi bi-info-circle me-1"></i> <?= t('Gain/loss is recognised in the P&L and is') ?> <strong>not</strong> <?= t('part of the PPE movement schedule.') ?></div>
        </div>
    </div>
    <?php endif; ?>

    <div class="row g-4">
        <!-- Left: identification + assignment + photo/QR -->
        <div class="col-lg-4">
            <div class="card border-0 shadow-sm mb-4">
                <div class="card-header bg-white fw-bold"><i class="bi bi-info-circle me-1"></i> <?= t('Details') ?></div>
                <div class="card-body">
                    <table class="table table-sm mb-0">
                        <tr><th class="text-muted"><?= t('Serial No.') ?></th><td><?= caseFormat($asset['serial_number'], '—') ?></td></tr>
                        <tr><th class="text-muted"><?= t('Location') ?></th><td><?= caseFormat($asset['location'], '—') ?></td></tr>
                        <tr><th class="text-muted"><?= t('Custodian') ?></th><td><?= caseFormat(trim($asset['custodian_name']) ?: $asset['custodian_username'], '—') ?></td></tr>
                        <tr><th class="text-muted"><?= t('Supplier') ?></th><td><?= caseFormat($asset['supplier_name'], '—') ?></td></tr>
                        <tr><th class="text-muted"><?= t('Invoice Ref') ?></th><td><?= caseFormat($asset['invoice_ref'], '—') ?></td></tr>
                        <tr><th class="text-muted"><?= t('Purchase Date') ?></th><td><?= caseFormat($asset['purchase_date'], '—') ?></td></tr>
                        <tr><th class="text-muted"><?= t('Capitalization') ?></th><td><?= caseFormat($asset['capitalization_date'], '—') ?></td></tr>
                        <?php if ($asset['acquisition_type'] === 'existing'): ?>
                        <tr><th class="text-muted"><?= t('Take-on Date') ?></th><td><?= caseFormat($asset['take_on_date'], '—') ?></td></tr>
                        <?php endif; ?>
                        <tr><th class="text-muted"><?= t('Cost') ?></th><td class="fw-bold"><?= tzs($cost) ?></td></tr>
                    </table>
                    <?php if ($asset['description']): ?>
                    <hr><div class="small text-muted"><?= nl2br(caseFormat($asset['description'], '')) ?></div>
                    <?php endif; ?>
                </div>
            </div>

            <div class="card border-0 shadow-sm mb-4">
                <div class="card-header bg-white fw-bold"><i class="bi bi-qr-code me-1"></i> <?= t('Tag & Photo') ?></div>
                <div class="card-body text-center">
                    <div id="qrcode" class="d-inline-block mb-2"></div>
                    <div class="small text-muted mb-3"><?= caseFormat($asset['asset_code']) ?></div>
                    <?php if ($asset['photo_path']): ?>
                        <img src="<?= getUrl($asset['photo_path']) ?>" alt="<?= htmlspecialchars(t('Asset photo')) ?>" class="img-fluid rounded border">
                    <?php else: ?>
                        <div class="text-muted small"><i class="bi bi-image me-1"></i> <?= t('No photo uploaded') ?></div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- Right: depreciation areas + maintenance + audit -->
        <div class="col-lg-8">
            <div class="row g-4 mb-1">
                <?php foreach (['book' => t('Book Area (financial statements)'), 'tax' => t('Tax Area (capital allowances)')] as $area => $title):
                    $a = $areaRows[$area] ?? null; $lc = $liveCalc[$area] ?? null; ?>
                <div class="col-md-6">
                    <div class="card border-0 shadow-sm h-100">
                        <div class="card-header bg-white fw-bold">
                            <i class="bi bi-<?= $area === 'book' ? 'journal-text text-primary' : 'bank text-success' ?> me-1"></i> <?= $title ?>
                        </div>
                        <div class="card-body">
                            <?php if (!$a): ?>
                                <div class="text-muted small"><?= t('No') ?> <?= $area ?> <?= t('area configured') ?><?= $asset['is_depreciable'] === '0' ? ' (non-depreciable category).' : '.' ?></div>
                            <?php else: ?>
                                <table class="table table-sm mb-2">
                                    <tr><th class="text-muted"><?= t('Method') ?></th><td><?= $a['method'] === 'straight_line' ? t('Straight Line') : ($a['method'] === 'reducing_balance' ? t('Reducing Balance') : '—') ?></td></tr>
                                    <?php if ($a['method'] === 'straight_line'): ?>
                                    <tr><th class="text-muted"><?= t('Useful Life') ?></th><td><?= $a['useful_life'] ? (int)$a['useful_life'] . ' yrs' : '—' ?></td></tr>
                                    <?php else: ?>
                                    <tr><th class="text-muted"><?= t('Rate') ?></th><td><?= $a['rate'] !== null ? rtrim(rtrim((string)$a['rate'],'0'),'.') . '%' : '—' ?></td></tr>
                                    <?php endif; ?>
                                    <tr><th class="text-muted"><?= t('Salvage') ?></th><td><?= tzs($a['salvage_value']) ?></td></tr>
                                    <tr><th class="text-muted"><?= t('Start') ?></th><td><?= caseFormat($a['start_date'], '—') ?></td></tr>
                                    <?php if ((float)$a['opening_accum_bf'] > 0): ?>
                                    <tr><th class="text-muted"><?= t('Opening b/f') ?></th><td><?= tzs($a['opening_accum_bf']) ?></td></tr>
                                    <?php endif; ?>
                                </table>
                                <div class="bg-light rounded p-2">
                                    <div class="d-flex justify-content-between small"><span class="text-muted"><?= t('Accumulated (today):') ?></span> <span class="fw-semibold"><?= tzs($lc['accumulated']) ?></span></div>
                                    <div class="d-flex justify-content-between"><span class="text-muted"><?= $area === 'book' ? t('Net Book Value') : t('Written-Down Value') ?>:</span> <span class="fw-bold text-<?= $area === 'book' ? 'primary' : 'success' ?>"><?= tzs($lc['nbv']) ?></span></div>
                                </div>
                                <?php if ($entries[$area]): ?>
                                <details class="mt-2">
                                    <summary class="small text-muted" style="cursor:pointer"><?= t('Posted schedule (') ?><?= count($entries[$area]) ?> period<?= count($entries[$area]) > 1 ? 's' : '' ?>)</summary>
                                    <table class="table table-sm table-bordered mt-2 mb-0 small">
                                        <thead class="table-light"><tr><th><?= t('Period End') ?></th><th class="text-end"><?= t('Charge') ?></th><th class="text-end"><?= t('Accum.') ?></th><th class="text-end"><?= t('Closing NBV') ?></th></tr></thead>
                                        <tbody>
                                        <?php foreach ($entries[$area] as $e): ?>
                                            <tr><td><?= caseFormat($e['period_end']) ?></td><td class="text-end"><?= number_format($e['charge'],0) ?></td><td class="text-end"><?= number_format($e['accumulated'],0) ?></td><td class="text-end"><?= number_format($e['closing_nbv'],0) ?></td></tr>
                                        <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </details>
                                <?php endif; ?>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>

            <!-- Maintenance history -->
            <div class="card border-0 shadow-sm mb-4 mt-1">
                <div class="card-header bg-white fw-bold"><i class="bi bi-tools me-1"></i> <?= t('Maintenance History') ?></div>
                <div class="card-body p-0">
                    <?php if (!$maintenance): ?>
                        <div class="p-3 text-muted small"><?= t('No maintenance recorded.') ?></div>
                    <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-sm mb-0">
                            <thead class="table-light"><tr><th class="ps-3"><?= t('Date') ?></th><th><?= t('Description') ?></th><th class="text-end"><?= t('Cost') ?></th><th><?= t('By') ?></th><th><?= t('Status') ?></th><th><?= t('Next Due') ?></th></tr></thead>
                            <tbody>
                            <?php
                            $mStatusCls = ['completed' => 'success', 'paid' => 'dark', 'in_progress' => 'primary', 'pending' => 'warning text-dark', 'cancelled' => 'danger'];
                            foreach ($maintenance as $m):
                                $mCls = $mStatusCls[$m['status']] ?? 'secondary';
                            ?>
                                <tr>
                                    <td class="ps-3"><?= caseFormat($m['maintenance_date']) ?></td>
                                    <td><?= caseFormat($m['description'], '—') ?></td>
                                    <td class="text-end"><?= tzs($m['cost']) ?></td>
                                    <td><?= caseFormat($m['performed_by'], '—') ?></td>
                                    <td><span class="badge bg-<?= $mCls ?>"><?= caseFormat(str_replace('_', ' ', $m['status'])) ?></span></td>
                                    <td><?= caseFormat($m['next_due_date'], '—') ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Audit log -->
            <div class="card border-0 shadow-sm">
                <div class="card-header bg-white fw-bold"><i class="bi bi-clock-history me-1"></i> <?= t('Change History') ?></div>
                <div class="card-body p-0">
                    <?php if (!$auditLog): ?>
                        <div class="p-3 text-muted small"><?= t('No changes logged.') ?></div>
                    <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-sm mb-0">
                            <thead class="table-light"><tr><th class="ps-3"><?= t('When') ?></th><th><?= t('Action') ?></th><th><?= t('Field') ?></th><th><?= t('Old → New') ?></th><th><?= t('By') ?></th></tr></thead>
                            <tbody>
                            <?php foreach ($auditLog as $l): ?>
                                <tr>
                                    <td class="ps-3 small text-muted"><?= caseFormat($l['changed_at']) ?></td>
                                    <td><span class="badge bg-secondary-subtle text-secondary-emphasis border"><?= caseFormat($l['action']) ?></span></td>
                                    <td class="small"><?= caseFormat($l['field_changed'], '—') ?></td>
                                    <td class="small"><?= $l['field_changed'] ? caseFormat($l['old_value'], '—') . ' → ' . caseFormat($l['new_value'], '—') : caseFormat($l['new_value'], '') ?></td>
                                    <td class="small"><?= caseFormat(trim($l['changed_name']) ?: $l['username'], '—') ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>

<?php if ($can_edit): ?>
<!-- Log Maintenance Modal -->
<div class="modal fade" id="maintenanceModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header bg-warning"><h5 class="modal-title"><i class="bi bi-tools me-1"></i> <?= t('Log Maintenance') ?></h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
            <form id="maintenanceForm">
                <div class="modal-body">
                    <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                    <input type="hidden" name="asset_id" value="<?= (int)$asset_id ?>">
                    <!-- Quick log = already happened, already decided — same one-step
                         pattern as Budget's Quick Expense: posts the accrual immediately
                         (Dr Expense / Cr Accrued Expenses) rather than sitting as a
                         separate pending task. Use the full Maintenance page for the
                         pending/in-progress workflow, or to later mark this Paid. -->
                    <input type="hidden" name="status" value="completed">
                    <div class="row g-3">
                        <div class="col-md-6"><label class="form-label fw-semibold"><?= t('Date') ?> <span class="text-danger">*</span></label><input type="date" name="maintenance_date" class="form-control" value="<?= date('Y-m-d') ?>" required></div>
                        <div class="col-md-6"><label class="form-label fw-semibold"><?= t('Cost') ?> (<?= htmlspecialchars(bmsCompanyCurrency()) ?>)</label><input type="number" name="cost" id="qmCost" class="form-control" step="0.01" min="0" value="0"></div>
                        <div class="col-12"><label class="form-label fw-semibold"><?= t('Description') ?> <span class="text-danger">*</span></label><textarea name="description" class="form-control" rows="2" placeholder="<?= t('What was done') ?>" required></textarea></div>
                        <div class="col-md-6"><label class="form-label fw-semibold"><?= t('Performed By') ?></label><input type="text" name="performed_by" class="form-control" placeholder="<?= t('Vendor / technician') ?>"></div>
                        <div class="col-md-6"><label class="form-label fw-semibold"><?= t('Next Due Date') ?></label><input type="date" name="next_due_date" class="form-control"></div>
                        <div class="col-12" id="qmExpenseAccountBlock">
                            <label class="form-label fw-semibold"><?= t('Expense Account') ?> <span class="text-danger">*</span></label>
                            <select class="form-select select2-static" name="expense_account_id" id="qmExpenseAccountSelect">
                                <option value="">— <?= t('Select account (required when there\'s a cost)') ?> —</option>
                                <?php
                                require_once __DIR__ . '/../../../core/payment_source.php';
                                foreach (expenseAccounts($pdo) as $acc):
                                ?>
                                <option value="<?= $acc['account_id'] ?>"><?= caseFormat($acc['account_code']) ?> — <?= caseFormat($acc['account_name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <div class="form-text small text-muted"><?= t('Posts Dr Expense / Cr Accrued Expenses immediately. Mark it Paid later from the main Maintenance page.') ?></div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal"><?= t('Cancel') ?></button><button type="submit" class="btn btn-warning"><i class="bi bi-check-lg me-1"></i> <?= t('Save') ?></button></div>
            </form>
        </div>
    </div>
</div>

<?php if (!$is_disposed): ?>
<!-- Dispose Modal -->
<div class="modal fade" id="disposeModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header bg-danger text-white"><h5 class="modal-title"><i class="bi bi-box-arrow-right me-1"></i> <?= t('Dispose Asset') ?></h5><button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button></div>
            <form id="disposeForm">
                <div class="modal-body">
                    <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                    <input type="hidden" name="asset_id" value="<?= (int)$asset_id ?>">
                    <div class="alert alert-light small"><?= t('Accumulated depreciation is snapshotted as at the disposal date; gain/(loss) = proceeds − NBV at disposal.') ?></div>
                    <div class="row g-3">
                        <div class="col-md-6"><label class="form-label fw-semibold"><?= t('Disposal Date') ?> <span class="text-danger">*</span></label><input type="date" name="disposal_date" class="form-control" value="<?= date('Y-m-d') ?>" required></div>
                        <div class="col-md-6"><label class="form-label fw-semibold"><?= t('Method') ?> <span class="text-danger">*</span></label>
                            <select name="method" class="form-select" required>
                                <option value="sold"><?= t('Sold') ?></option>
                                <option value="scrapped"><?= t('Scrapped') ?></option>
                                <option value="donated"><?= t('Donated') ?></option>
                                <option value="written_off"><?= t('Written Off') ?></option>
                            </select>
                        </div>
                        <div class="col-md-6"><label class="form-label fw-semibold"><?= t('Proceeds') ?> (<?= htmlspecialchars(bmsCompanyCurrency()) ?>)</label><input type="number" name="proceeds" class="form-control" step="0.01" min="0" value="0"></div>
                        <div class="col-12"><label class="form-label fw-semibold"><?= t('Notes') ?></label><textarea name="notes" class="form-control" rows="2"></textarea></div>
                    </div>
                </div>
                <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal"><?= t('Cancel') ?></button><button type="submit" class="btn btn-danger"><i class="bi bi-box-arrow-right me-1"></i> <?= t('Dispose') ?></button></div>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>
<?php endif; ?>

<script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
<script>
$(document).ready(function() {
    try {
        new QRCode(document.getElementById('qrcode'), {
            text: <?= json_encode($asset['qr_code'] ?: $asset['asset_code']) ?>,
            width: 140, height: 140
        });
    } catch (e) { $('#qrcode').html('<span class="text-muted small">'+<?= tj('QR unavailable offline') ?>+'</span>'); }

    function submitAsset(formSel, url, btnText) {
        $(formSel).on('submit', function(e) {
            e.preventDefault();
            const btn = $(this).find('[type="submit"]');
            const orig = btn.html();
            btn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm me-1"></span> ' + btnText);
            $.ajax({
                url: url, type: 'POST', dataType: 'json', data: $(this).serialize(),
                success: function(res) {
                    if (res.success) {
                        Swal.fire({ icon:'success', title:<?= tj('Done') ?>, text:res.message, timer:1600, showConfirmButton:false })
                            .then(() => location.reload());
                    } else {
                        Swal.fire({ icon:'error', title:<?= tj('Error') ?>, text:res.message || <?= tj('Failed') ?> });
                        btn.prop('disabled', false).html(orig);
                    }
                },
                error: function() { Swal.fire({ icon:'error', title:<?= tj('Error') ?>, text:<?= tj('Server error.') ?> }); btn.prop('disabled', false).html(orig); }
            });
        });
    }
    submitAsset('#maintenanceForm', '<?= buildUrl('api/operations/save_maintenance_log.php') ?>', 'Saving…');
    submitAsset('#disposeForm', '<?= buildUrl('api/operations/dispose_asset.php') ?>', 'Disposing…');
});
</script>

<?php
includeFooter();
ob_end_flush();
?>
