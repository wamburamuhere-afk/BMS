<?php
// scope-audit: skip — multi-project scope enforced below via sub_contractor_projects junction table
// Start the buffer
ob_start();

// Include the header
require_once 'header.php';

// Check user permissions dynamically (Mirroring Suppliers permission logic).
// Sub-Contractors is owned by the Projects feature, not by the Simple-POS
// Supplier Access toggle (core/feature_registry.php's 'projects' entry) —
// canView('suppliers') alone would let that toggle leak this page open.
$can_view_sc = canView('suppliers') && tenantFeatureEnabled('projects');
$can_create_sc = canCreate('suppliers');
$can_edit_sc = canEdit('suppliers');
$can_delete_sc = canDelete('suppliers');

if (!$can_view_sc) {
    header("Location: unauthorized");
    exit();
}

// Get company type for conditional features
$company_type = getSetting('company_type') ?: 'microfinance';

// Display name from global header
$display_company_name = $GLOBALS['DISPLAY_COMPANY_NAME'];

// Fetch company logo and name for printing
$company_logo = getSetting('company_logo');
$company_name = getSetting('company_name') ?: $display_company_name;

// Multi-project scope filter for sub-contractors
if (!empty($_SESSION['scope']['is_admin'])) {
    $sc_scope_sql = '';
} else {
    $sp_ids = array_filter(array_map('intval', $_SESSION['scope']['projects'] ?? []));
    if (empty($sp_ids)) {
        // No project assignments — still show company-wide/untagged sub-contractors
        // (those with no primary project and no sub_contractor_projects link), just
        // not anything tied to a specific project the user isn't assigned to.
        $sc_scope_sql = " AND (s.project_id IS NULL AND NOT EXISTS (SELECT 1 FROM sub_contractor_projects x WHERE x.supplier_id = s.supplier_id)) ";
    } else {
        $ids = implode(',', $sp_ids);
        $sc_scope_sql = " AND (
            (s.project_id IS NULL AND NOT EXISTS (SELECT 1 FROM sub_contractor_projects x WHERE x.supplier_id = s.supplier_id))
            OR s.project_id IN ($ids)
            OR EXISTS (SELECT 1 FROM sub_contractor_projects x WHERE x.supplier_id = s.supplier_id AND x.project_id IN ($ids))
        ) ";
    }
}

// Fetch sub-contractors with project count from junction table
$query = "
    SELECT
        s.*,
        sc.category_name,
        pp.project_name AS primary_project_name,
        u1.username as created_by_name,
        u2.username as updated_by_name,
        COUNT(scp.project_id) as project_count
    FROM sub_contractors s
    LEFT JOIN supplier_categories sc ON s.category_id = sc.category_id
    LEFT JOIN projects pp ON pp.project_id = s.project_id
    LEFT JOIN users u1 ON s.created_by = u1.user_id
    LEFT JOIN users u2 ON s.updated_by = u2.user_id
    LEFT JOIN sub_contractor_projects scp ON s.supplier_id = scp.supplier_id
    WHERE s.status != 'deleted' $sc_scope_sql
    GROUP BY s.supplier_id
    ORDER BY s.supplier_name ASC
";
$stmt = $pdo->query($query);
$sub_contractors = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Smart BMS: the row menus offer only View Payments, and only for a sub-contractor
// with at least one payment in sc_payments (the rows its details page lists).
// No View Orders (purchase orders belong to suppliers; the two tables number their
// ids independently) and no View Account. Smart POS keeps its previous menus.
require_once __DIR__ . '/../../../core/pos_nav.php';
$isSmartBms = !posSimpleModeEnabled();
$scPaymentCounts = [];
if ($isSmartBms) {
    $scPaymentCounts = $pdo->query("SELECT supplier_id, COUNT(*) FROM sc_payments WHERE status != 'deleted' GROUP BY supplier_id")->fetchAll(PDO::FETCH_KEY_PAIR);
}

// ── Project context (clean deep-link from Project Details) ───────────────────
// Arriving as ?project=<id>&back=<tab> pre-selects & locks the project, shows a
// "Back to Project" affordance, and returns there after save — mirroring the
// Purchase Order create/edit pattern. The return URL is rebuilt server-side from
// the project id + short tab key, so the link in the address bar stays clean
// (no full URL embedded in the query string, and no project name to pass).
$proj_ctx_id     = (projectsModuleActive() && isset($_GET['project'])) ? intval($_GET['project']) : 0;
$proj_ctx_back   = preg_replace('/[^a-z0-9\-]/', '', strtolower($_GET['back'] ?? ''));
$proj_ctx_name   = '';
$proj_ctx_return = '';
if ($proj_ctx_id > 0) {
    $pcs = $pdo->prepare("SELECT project_name FROM projects WHERE project_id = ?");
    $pcs->execute([$proj_ctx_id]);
    $proj_ctx_name   = $pcs->fetchColumn() ?: '';
    $proj_ctx_tab    = $proj_ctx_back !== '' ? $proj_ctx_back : 'sub-contractors';
    $proj_ctx_return = getUrl('project_view') . '?id=' . $proj_ctx_id . '&tab=' . $proj_ctx_tab;
}

// Calculate statistics
$total_sc = count($sub_contractors);
$active_sc = array_filter($sub_contractors, function($sc) {
    return $sc['status'] == 'active';
});
$suspended_sc = array_filter($sub_contractors, function($sc) {
    return $sc['status'] == 'suspended';
});
$blacklisted_sc = array_filter($sub_contractors, function($sc) {
    return $sc['status'] == 'blacklisted';
});

// Get categories
$categories = $pdo->query("SELECT * FROM supplier_categories WHERE status = 'active' ORDER BY category_name")->fetchAll(PDO::FETCH_ASSOC);

// Self-growing dropdown catalogues (Other → type new → saved). Type is its own
// list; payment_terms + currency are shared with suppliers.
require_once __DIR__ . '/../../../core/form_lookups.php';
$lk_sc_type       = formLookupOptions($pdo, 'sub_contractor_type');
$lk_payment_terms = formLookupOptions($pdo, 'payment_terms');
$lk_currency      = formLookupOptions($pdo, 'currency');
// Non-TZS company: documents use only the company's own currency (core/currency.php).
if (!bmsIsDefaultCurrency()) { $lk_currency = [['value' => bmsCompanyCurrency(), 'label' => bmsCompanyCurrency()]]; }
$lk_categories    = array_map(fn($c) => ['value' => (string)$c['category_id'], 'label' => $c['category_name']], $categories);
$lk_years = [];
for ($y = (int)date('Y') + 1; $y >= 1950; $y--) { $lk_years[] = ['value' => (string)$y, 'label' => (string)$y]; }
// Active WHT rates for the sub-contractor "Default WHT" picker (auto-fills on their invoice payments).
$sc_wht_rates = $pdo->query("SELECT rate_id, rate_name, rate_percentage FROM tax_rates WHERE tax_kind = 'wht' AND status = 'active' ORDER BY rate_percentage")->fetchAll(PDO::FETCH_ASSOC);

// Projects for linking — admins see all; non-admins see only their assigned projects
$projects = [];
if (projectsModuleActive()) {
    if (!empty($_SESSION['scope']['is_admin'])) {
        $projects = $pdo->query("SELECT project_id, project_name FROM projects WHERE status = 'active' ORDER BY project_name")->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $assigned = array_filter(array_map('intval', $_SESSION['scope']['projects'] ?? []));
        if (!empty($assigned)) {
            $ph = implode(',', array_fill(0, count($assigned), '?'));
            $pstmt = $pdo->prepare("SELECT project_id, project_name FROM projects WHERE status = 'active' AND project_id IN ($ph) ORDER BY project_name");
            $pstmt->execute($assigned);
            $projects = $pstmt->fetchAll(PDO::FETCH_ASSOC);
        }
    }
}
// Translated status label for badges (t() keys already exist from Customers/Suppliers).
function sc_status_label($status) {
    static $labels = null;
    if ($labels === null) {
        $labels = [
            'active'      => t('Active'),
            'inactive'    => t('Inactive'),
            'suspended'   => t('Suspended'),
            'blacklisted' => t('Blacklisted'),
            'deleted'     => t('Deleted'),
        ];
    }
    return $labels[$status] ?? ucfirst($status);
}
?>

<div class="container-fluid mt-4">
    <!-- Standardized Print Header -->
    <div class="bms-print-header d-none d-print-block">
        <h2 class="bph-title"><?= t('Official Sub-Contractors Report') ?></h2>
        <p class="bph-sub"><?= t('Generated on:') ?> <?= date('d M Y, H:i') ?></p>
        <div class="bph-bar"></div>
    </div>

    <!-- Page Header -->
    <div class="row mb-4 d-print-none">
        <div class="col-12">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
                <div class="flex-grow-1">
                    <h2 class="mb-0 fs-4 fs-md-3 fw-bold text-nowrap"><i class="bi bi-person-workspace text-info"></i> <?= t('Sub-Contractor Management') ?></h2>
                    <p class="text-muted mb-0 d-none d-md-block small mt-1"><?= t('Manage your sub-contractors and field service providers') ?></p>
                </div>
                <div class="d-flex align-items-center gap-2">
                    <?php if ($can_create_sc): ?>
                    <button type="button" class="btn btn-primary btn-sm px-3 shadow-sm text-nowrap" style="border-radius: 6px;" data-bs-toggle="modal" data-bs-target="#addSubContractorModal">
                        <i class="bi bi-plus-circle me-1"></i> <?= t('Add Sub-Contractor') ?>
                    </button>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <!-- Statistics Cards -->
    <div class="row mb-4" id="print-stats-cards">
        <div class="col-6 col-lg-3 mb-3">
            <div class="card custom-stat-card shadow-sm border-0 h-100">
                <div class="card-body py-2 px-2 px-sm-3">
                    <div class="d-flex align-items-center h-100">
                        <div class="stat-icon-circle me-2 me-sm-3 d-none d-sm-flex">
                            <i class="bi bi-people"></i>
                        </div>
                        <div class="overflow-hidden flex-grow-1">
                            <p class="small mb-0 opacity-75 text-uppercase text-nowrap" style="font-size: 0.65rem;"><?= t('Total') ?></p>
                            <h4 class="mb-0 fw-bold"><?= $total_sc ?></h4>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-6 col-lg-3 mb-3">
            <div class="card custom-stat-card shadow-sm border-0 h-100">
                <div class="card-body py-2 px-2 px-sm-3">
                    <div class="d-flex align-items-center h-100">
                        <div class="stat-icon-circle me-2 me-sm-3 d-none d-sm-flex">
                            <i class="bi bi-check-circle"></i>
                        </div>
                        <div class="overflow-hidden flex-grow-1">
                            <p class="small mb-0 opacity-75 text-uppercase text-nowrap" style="font-size: 0.65rem;"><?= t('Active') ?></p>
                            <h4 class="mb-0 fw-bold"><?= count($active_sc) ?></h4>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-6 col-lg-3 mb-3">
            <div class="card custom-stat-card shadow-sm border-0 h-100">
                <div class="card-body py-2 px-2 px-sm-3">
                    <div class="d-flex align-items-center h-100">
                        <div class="stat-icon-circle me-2 me-sm-3 d-none d-sm-flex">
                            <i class="bi bi-exclamation-triangle"></i>
                        </div>
                        <div class="overflow-hidden flex-grow-1">
                            <p class="small mb-0 opacity-75 text-uppercase text-nowrap" style="font-size: 0.65rem;"><?= t('Suspended') ?></p>
                            <h4 class="mb-0 fw-bold"><?= count($suspended_sc) ?></h4>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-6 col-lg-3 mb-3">
            <div class="card custom-stat-card shadow-sm border-0 h-100">
                <div class="card-body py-2 px-2 px-sm-3">
                    <div class="d-flex align-items-center h-100">
                        <div class="stat-icon-circle me-2 me-sm-3 d-none d-sm-flex">
                            <i class="bi bi-x-circle"></i>
                        </div>
                        <div class="overflow-hidden flex-grow-1">
                            <p class="small mb-0 opacity-75 text-uppercase text-nowrap" style="font-size: 0.65rem;"><?= t('Blacklisted') ?></p>
                            <h4 class="mb-0 fw-bold"><?= count($blacklisted_sc) ?></h4>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Filters Section -->
    <div class="row mb-4 d-print-none">
        <div class="col-12">
            <div class="card shadow-sm border-0">
                <div class="card-header bg-light d-flex justify-content-between align-items-center">
                    <h6 class="mb-0 fw-bold text-dark"><i class="bi bi-funnel"></i> <?= t('Filters & Search') ?></h6>
                </div>
                <div class="card-body">
                    <div class="row g-3">
                        <div class="col-6 col-md-3">
                            <label for="statusFilter" class="form-label small fw-bold"><?= t('Status') ?></label>
                            <select class="form-select" id="statusFilter">
                                <option value=""><?= t('All Status') ?></option>
                                <option value="active"><?= t('Active') ?></option>
                                <option value="inactive"><?= t('Inactive') ?></option>
                                <option value="suspended"><?= t('Suspended') ?></option>
                                <option value="blacklisted"><?= t('Blacklisted') ?></option>
                            </select>
                        </div>
                        <div class="col-6 col-md-3">
                            <label for="categoryFilter" class="form-label small fw-bold"><?= t('Category') ?></label>
                            <select class="form-select select2-static" id="categoryFilter">
                                <option value=""><?= t('All Categories') ?></option>
                                <?php foreach ($categories as $category): ?>
                                    <option value="<?= safe_output($category['category_name']) ?>"><?= caseFormat($category['category_name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-6 col-md-3">
                            <label for="countryFilter" class="form-label small fw-bold"><?= t('Country') ?></label>
                            <input type="text" class="form-control" id="countryFilter" placeholder="<?= t('Filter by country') ?>">
                        </div>
                        <div class="col-6 col-md-3">
                            <label for="cityFilter" class="form-label small fw-bold"><?= t('City') ?></label>
                            <input type="text" class="form-control" id="cityFilter" placeholder="<?= t('Filter by city') ?>">
                        </div>
                        <div class="col-md-12 d-flex justify-content-end gap-2">
                            <button type="button" class="btn btn-outline-secondary btn-sm" onclick="clearFilters()"><?= t('Clear') ?></button>
                            <button type="button" class="btn btn-primary btn-sm" onclick="applyFilters()"><?= t('Apply') ?></button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Actions Section -->
    <div class="row mb-4 d-print-none">
        <div class="col-12">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
                <div class="d-flex flex-wrap align-items-center gap-2 flex-grow-1">
                    <!-- Action Buttons -->
                    <div class="d-flex flex-wrap shadow-sm bg-white" style="border: 1px solid #dee2e6; border-radius: 8px; overflow: hidden;">
                        <button type="button" class="btn btn-white btn-sm fw-medium px-3 border-0" onclick="copyTable()" style="background: #fff; height: 38px;">
                            <i class="bi bi-clipboard text-info me-1"></i> <?= t('Copy') ?>
                        </button>
                        <div class="bg-light d-none d-sm-block" style="width: 1px; height: 38px;"></div>
                        <button type="button" class="btn btn-white btn-sm fw-medium px-3 border-0" onclick="exportSC()" style="background: #fff; height: 38px;">
                            <i class="bi bi-file-earmark-spreadsheet text-success me-1"></i> CSV
                        </button>
                        <div class="bg-light d-none d-sm-block" style="width: 1px; height: 38px;"></div>
                        <button type="button" class="btn btn-white btn-sm fw-medium px-3 border-0" onclick="printTable()" style="background: #fff; height: 38px;">
                            <i class="bi bi-printer text-primary me-1"></i> <?= t('Print') ?>
                        </button>
                    </div>

                    <!-- Toolbar -->
                    <div class="d-flex align-items-center gap-2 flex-grow-1">
                        <div class="d-flex align-items-center bg-white shadow-sm px-2 py-1" style="border: 1px solid #dee2e6; border-radius: 8px; height: 38px;">
                            <span class="small text-muted me-2 text-nowrap"><?= t('Show:') ?></span>
                            <select class="form-select form-select-sm border-0 fw-bold p-0" style="width: 45px; background: transparent;" onchange="$('#scTable').DataTable().page.len(this.value).draw();">
                                <option value="10">10</option>
                                <option value="25" selected>25</option>
                                <option value="50">50</option>
                                <option value="100">100</option>
                                <option value="-1"><?= t('All') ?></option>
                            </select>
                        </div>
                        <div class="input-group input-group-sm shadow-sm flex-grow-1" style="border-radius: 8px; overflow: hidden; border: 1px solid #dee2e6; height: 38px; min-width: 150px; max-width: 350px;">
                            <span class="input-group-text bg-white border-0"><i class="bi bi-search text-muted"></i></span>
                            <input type="text" class="form-control border-0" id="searchSC" placeholder="<?= t('Search sub-contractors...') ?>" onkeyup="$('#scTable').DataTable().search(this.value).draw();">
                        </div>
                    </div>
                </div>
                <div class="d-none d-xl-block">
                    <span class="badge bg-success-soft text-success border border-success px-3 py-2 rounded-pill shadow-sm">
                        <i class="bi bi-check-circle-fill me-1"></i> <?= $total_sc ?> <?= t('records') ?>
                    </span>
                </div>
            </div>
        </div>
    </div>

    <!-- Record Section -->
    <div class="row">
        <div class="col-12">
            <div class="card border-0 shadow-sm">
                <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                    <h5 class="mb-0 fw-bold text-dark d-print-none"><?= t('Sub-Contractor Records') ?></h5>
                    <div class="btn-group shadow-sm d-none d-md-flex" role="group">
                        <button type="button" class="btn btn-primary btn-sm border" onclick="toggleSCView('table')" id="sc-btn-table" title="<?= t('Table View') ?>"><i class="bi bi-table"></i></button>
                        <button type="button" class="btn btn-light btn-sm border" onclick="toggleSCView('card')" id="sc-btn-card" title="<?= t('Card View') ?>"><i class="bi bi-grid"></i></button>
                    </div>
                </div>
                <div class="card-body p-0">
                    <div id="tableView" class="table-responsive">
                        <table data-print-band="always" id="scTable" data-bms-toggle="off" class="table table-striped table-hover mb-0">
                            <thead>
                                <tr>
                                    <th class="text-center"><?= t('S/NO') ?></th>
                                    <th><?= t('Code') ?></th>
                                    <th><?= t('Name') ?></th>
                                    <th><?= t('Contact Info') ?></th>
                                    <th><?= t('Address') ?></th>
                                    <th><?= t('Category') ?></th>
                                    <th><?= t('Projects') ?></th>
                                    <th><?= t('Status') ?></th>
                                    <th class="d-print-none text-center"><?= t('Actions') ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php $sn = 1; foreach ($sub_contractors as $sc): ?>
                                <tr>
                                    <td class="text-center"><?= $sn++ ?></td>
                                    <td><span class="custom-code"><?= caseFormat($sc['supplier_code']) ?></span></td>
                                    <td><strong><?= caseFormat($sc['supplier_name']) ?></strong></td>
                                    <td>
                                        <div class="small">
                                            <?= caseFormat($sc['contact_person'] ?? '') ?><br>
                                            <i class="bi bi-telephone"></i> <?= caseFormat($sc['phone'] ?? '') ?>
                                        </div>
                                    </td>
                                    <td>
                                        <div class="small">
                                            <?= caseFormat(substr($sc['address'] ?? '', 0, 30)) ?>...<br>
                                            <strong><?= caseFormat($sc['city'] ?? '') ?></strong>
                                        </div>
                                    </td>
                                    <td><span class="badge bg-secondary"><?= !empty($sc['category_name']) ? caseFormat($sc['category_name']) : t('General') ?></span></td>
                                    <td>
                                        <?php if (!empty($sc['primary_project_name'])): ?>
                                        <a href="<?= getUrl('sub_contractors/view') ?>?id=<?= $sc['supplier_id'] ?>" class="badge bg-primary text-white text-decoration-none">
                                            <i class="bi bi-briefcase me-1"></i><?= caseFormat($sc['primary_project_name']) ?><?php if ($sc['project_count'] > 0): ?> +<?= (int)$sc['project_count'] ?><?php endif; ?>
                                        </a>
                                        <?php elseif ($sc['project_count'] > 0): ?>
                                        <a href="<?= getUrl('sub_contractors/view') ?>?id=<?= $sc['supplier_id'] ?>" class="badge bg-primary text-white text-decoration-none">
                                            <?= (int)$sc['project_count'] ?> <?= $sc['project_count'] == 1 ? t('project') : t('projects') ?>
                                        </a>
                                        <?php else: ?>
                                        <span class="text-muted small">—</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><span class="badge bg-<?= get_status_badge($sc['status']) ?>"><?= sc_status_label($sc['status']) ?></span></td>
                                    <td class="d-print-none text-center">
                                        <div class="dropdown">
                                            <button class="btn btn-sm btn-outline-secondary dropdown-toggle shadow-sm px-2" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                                                <i class="bi bi-gear-fill"></i>
                                            </button>
                                            <ul class="dropdown-menu dropdown-menu-end shadow border-0 p-2">
                                                <!-- View Options -->
                                                <li><a class="dropdown-item py-2 rounded" href="<?= getUrl('sub_contractors/view') ?>?id=<?= $sc['supplier_id'] ?>"><i class="bi bi-eye text-info me-2"></i> <?= t('View Details') ?></a></li>
                                                <?php if ($can_edit_sc): ?>
                                                <li><a class="dropdown-item py-2 rounded" href="#" onclick="editSC(<?= $sc['supplier_id'] ?>)"><i class="bi bi-pencil text-primary me-2"></i> <?= t('Edit Sub-Contractor') ?></a></li>
                                                <?php endif; ?>
                                                <?php if ($isSmartBms): ?>
                                                <?php if (!empty($scPaymentCounts[$sc['supplier_id']])): ?>
                                                <li><a class="dropdown-item py-2 rounded" href="<?= getUrl('sub_contractors/view') ?>?id=<?= $sc['supplier_id'] ?>#payments"><i class="bi bi-cash-stack text-warning me-2"></i> <?= t('View Payments') ?></a></li>
                                                <?php endif; ?>
                                                <?php else: ?>
                                                <li><a class="dropdown-item py-2 rounded" href="<?= getUrl('purchase_orders') ?>?supplier=<?= $sc['supplier_id'] ?>"><i class="bi bi-cart text-success me-2"></i> <?= t('View Orders') ?></a></li>
                                                <li><a class="dropdown-item py-2 rounded" href="<?= getUrl('suppliers/payments') ?>?id=<?= $sc['supplier_id'] ?>"><i class="bi bi-cash-stack text-warning me-2"></i> <?= t('View Payments') ?></a></li>
                                                <li><a class="dropdown-item py-2 rounded" href="<?= getUrl('vendor_statement') ?>?vendor_id=<?= $sc['supplier_id'] ?>&vendor_type=sub_contractor"><i class="bi bi-file-earmark-text text-primary me-2"></i> <?= t('View Account') ?></a></li>
                                                <?php endif; ?>

                                                <li><hr class="dropdown-divider"></li>

                                                <!-- Status Management -->
                                                <?php if ($can_edit_sc): ?>
                                                <?php if ($sc['status'] === 'active'): ?>
                                                <li><a class="dropdown-item py-2 rounded" href="#" onclick="updateStatusSC(<?= $sc['supplier_id'] ?>, 'inactive')"><i class="bi bi-pause-circle text-warning me-2"></i> <?= t('Deactivate') ?></a></li>
                                                <?php elseif ($sc['status'] === 'inactive'): ?>
                                                <li><a class="dropdown-item py-2 rounded" href="#" onclick="updateStatusSC(<?= $sc['supplier_id'] ?>, 'active')"><i class="bi bi-play-circle text-success me-2"></i> <?= t('Activate') ?></a></li>
                                                <?php endif; ?>
                                                <?php if ($sc['status'] !== 'suspended'): ?>
                                                <li><a class="dropdown-item py-2 rounded" href="#" onclick="updateStatusSC(<?= $sc['supplier_id'] ?>, 'suspended')"><i class="bi bi-exclamation-triangle text-warning me-2"></i> <?= t('Suspend') ?></a></li>
                                                <?php endif; ?>
                                                <?php if ($sc['status'] !== 'blacklisted'): ?>
                                                <li><a class="dropdown-item py-2 rounded" href="#" onclick="updateStatusSC(<?= $sc['supplier_id'] ?>, 'blacklisted')"><i class="bi bi-slash-circle text-danger me-2"></i> <?= t('Blacklist') ?></a></li>
                                                <?php endif; ?>

                                                <li><hr class="dropdown-divider"></li>

                                                <!-- Delete -->
                                                <li><a class="dropdown-item py-2 rounded text-danger" href="#" onclick="confirmDeleteSC(<?= $sc['supplier_id'] ?>)"><i class="bi bi-trash me-2"></i> <?= t('Delete') ?></a></li>
                                                <?php endif; ?>
                                            </ul>
                                        </div>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <!-- Card Grid View -->
                    <div id="scCardGrid" class="row g-3 p-3 d-none">
                        <?php foreach ($sub_contractors as $sc): ?>
                        <div class="col-12">
                            <div class="card border-0 shadow-sm" style="border-radius:10px;">
                                <div class="card-body p-3">
                                    <div class="d-flex justify-content-between align-items-start mb-2">
                                        <div>
                                            <div class="fw-bold" style="font-size:0.9rem"><?= caseFormat($sc['supplier_name']) ?></div>
                                            <small class="text-muted"><?= caseFormat($sc['supplier_code']) ?> &bull; <?= !empty($sc['category_name']) ? caseFormat($sc['category_name']) : t('General') ?></small>
                                        </div>
                                        <span class="badge bg-<?= get_status_badge($sc['status']) ?>" style="font-size:0.65rem"><?= sc_status_label($sc['status']) ?></span>
                                    </div>
                                    <?php if (!empty($sc['contact_person']) || !empty($sc['phone'])): ?>
                                    <div class="small text-muted mb-1">
                                        <?php if (!empty($sc['contact_person'])): ?><i class="bi bi-person me-1"></i><?= caseFormat($sc['contact_person']) ?><?php endif; ?>
                                        <?php if (!empty($sc['phone'])): ?> &bull; <i class="bi bi-telephone me-1"></i><?= caseFormat($sc['phone']) ?><?php endif; ?>
                                    </div>
                                    <?php endif; ?>
                                    <?php if (!empty($sc['city'])): ?>
                                    <div class="small text-muted mb-1"><i class="bi bi-geo-alt me-1"></i><?= caseFormat($sc['city']) ?></div>
                                    <?php endif; ?>
                                    <div class="small text-muted">
                                        <i class="bi bi-briefcase me-1"></i>
                                        <?php if (!empty($sc['primary_project_name'])): ?>
                                        <?= caseFormat($sc['primary_project_name']) ?><?php if ($sc['project_count'] > 0): ?> +<?= (int)$sc['project_count'] ?><?php endif; ?>
                                        <?php elseif ($sc['project_count'] > 0): ?>
                                        <?= (int)$sc['project_count'] ?> <?= $sc['project_count'] != 1 ? t('projects') : t('project') ?>
                                        <?php else: ?><span><?= t('No projects') ?></span><?php endif; ?>
                                    </div>
                                </div>
                                <div class="card-footer bg-white border-top p-0" style="border-radius:0 0 10px 10px;">
                                    <div style="display:flex;flex-wrap:nowrap;gap:4px;padding:6px;">
                                        <a href="<?= getUrl('sub_contractors/view') ?>?id=<?= $sc['supplier_id'] ?>" class="btn btn-sm btn-outline-info" style="flex:1;min-width:0;padding:3px 4px;font-size:0.72rem" title="<?= t('View') ?>"><i class="bi bi-eye"></i></a>
                                        <?php if ($can_edit_sc): ?>
                                        <button class="btn btn-sm btn-outline-primary" style="flex:1;min-width:0;padding:3px 4px;font-size:0.72rem" onclick="editSC(<?= $sc['supplier_id'] ?>)" title="<?= t('Edit') ?>"><i class="bi bi-pencil"></i></button>
                                        <?php endif; ?>
                                        <?php if (!$isSmartBms): ?>
                                        <a href="<?= getUrl('purchase_orders') ?>?supplier=<?= $sc['supplier_id'] ?>" class="btn btn-sm btn-outline-success" style="flex:1;min-width:0;padding:3px 4px;font-size:0.72rem" title="<?= t('Orders') ?>"><i class="bi bi-cart"></i></a>
                                        <?php elseif (!empty($scPaymentCounts[$sc['supplier_id']])): ?>
                                        <a href="<?= getUrl('sub_contractors/view') ?>?id=<?= $sc['supplier_id'] ?>#payments" class="btn btn-sm btn-outline-warning" style="flex:1;min-width:0;padding:3px 4px;font-size:0.72rem" title="<?= t('View Payments') ?>" aria-label="<?= t('View Payments') ?>"><i class="bi bi-cash-stack"></i></a>
                                        <?php endif; ?>
                                        <?php if ($can_delete_sc): ?>
                                        <button class="btn btn-sm btn-outline-danger" style="flex:1;min-width:0;padding:3px 4px;font-size:0.72rem" onclick="confirmDeleteSC(<?= $sc['supplier_id'] ?>)" title="<?= t('Delete') ?>"><i class="bi bi-trash"></i></button>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Add Modal -->
<div class="modal fade" id="addSubContractorModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title" id="addSubContractorModalLabel">
                    <i class="bi bi-plus-circle"></i> <?= t('Add New Sub-Contractor') ?>
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= t('Close') ?>"></button>
            </div>
            <form id="addSubContractorForm" method="POST" enctype="multipart/form-data" novalidate>
                <div class="modal-body">
                    <div id="add-sc-message" class="mb-3"></div>
                    <?php if ($proj_ctx_id > 0): ?>
                    <div class="alert alert-info d-flex align-items-center justify-content-between flex-wrap gap-2 py-2 px-3 mb-3">
                        <span class="small mb-0"><i class="bi bi-diagram-3 me-1"></i><?= t('Adding to project:') ?> <strong><?= caseFormat($proj_ctx_name) ?></strong></span>
                        <a href="<?= htmlspecialchars($proj_ctx_return) ?>" class="btn btn-outline-primary btn-sm text-nowrap">
                            <i class="bi bi-arrow-left me-1"></i> <?= t('Back to Project') ?>
                        </a>
                    </div>
                    <?php endif; ?>

                    <!-- Tabs Navigation -->
                <ul class="nav nav-tabs mb-3" id="addSubContractorTabs" role="tablist">
                    <li class="nav-item">
                        <button class="nav-link active" id="add-sc-basic-tab" data-bs-toggle="tab" data-bs-target="#tab-add-basic" type="button" role="tab" aria-controls="tab-add-basic" aria-selected="true">
                            <i class="bi bi-info-circle me-1"></i><?= t('Basic Info') ?>
                        </button>
                    </li>
                    <li class="nav-item">
                        <button class="nav-link" id="add-sc-contact-tab" data-bs-toggle="tab" data-bs-target="#tab-add-contact" type="button" role="tab" aria-controls="tab-add-contact" aria-selected="false">
                            <i class="bi bi-person-lines-fill me-1"></i><?= t('Contact Details') ?>
                        </button>
                    </li>
                    <li class="nav-item">
                        <button class="nav-link" id="add-sc-address-tab" data-bs-toggle="tab" data-bs-target="#tab-add-address" type="button" role="tab" aria-controls="tab-add-address" aria-selected="false">
                            <i class="bi bi-geo-alt me-1"></i><?= t('Address') ?>
                        </button>
                    </li>
                    <li class="nav-item">
                        <button class="nav-link" id="add-sc-financial-tab" data-bs-toggle="tab" data-bs-target="#tab-add-financial" type="button" role="tab" aria-controls="tab-add-financial" aria-selected="false">
                            <i class="bi bi-wallet2 me-1"></i><?= t('Financial') ?>
                        </button>
                    </li>
                </ul>

                <div class="tab-content" id="addSubContractorTabsContent">
                    <!-- Tab 1: Basic Info -->
                    <div class="tab-pane fade show active" id="tab-add-basic" role="tabpanel" aria-labelledby="add-sc-basic-tab">
                            <div class="row">
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="sc_name" class="form-label"><?= t('Sub-Contractor Name') ?> <span class="text-danger">*</span></label>
                                    <input type="text" class="form-control" id="sc_name" name="supplier_name" required placeholder="<?= t('Enter sub-contractor name') ?>">
                                </div>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="company_name" class="form-label"><?= t('Company Name') ?></label>
                                    <input type="text" class="form-control" id="company_name" name="company_name" placeholder="<?= t('Company name (if different)') ?>">
                                </div>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="acronym" class="form-label"><?= t('Acronym') ?></label>
                                    <input type="text" class="form-control" id="acronym" name="acronym" placeholder="<?= htmlspecialchars(t('e.g. TANESCO, TRA')) ?>">
                                </div>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="logo" class="form-label"><?= t('Company Logo') ?></label>
                                    <input type="file" class="form-control" id="logo" name="logo" accept="image/*">
                                </div>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="sc_type" class="form-label"><?= t('Sub-Contractor Type') ?></label>
                                    <?= renderOtherSelect('sc_type', 'supplier_type', $lk_sc_type, '', 'supplier_type_other', t('Select Type')) ?>
                                </div>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="sc_year" class="form-label"><?= t('Year') ?> <span class="text-danger">*</span></label>
                                    <?= renderOtherSelect('sc_year', 'year', $lk_years, '', 'year_other', t('Select Year'), true) ?>
                                </div>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="category_id" class="form-label"><?= t('Category') ?></label>
                                    <?= renderOtherSelect('category_id', 'category_id', $lk_categories, '', 'category_other', t('Select Category')) ?>
                                </div>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="status" class="form-label"><?= t('Status') ?></label>
                                    <select class="form-select" id="status" name="status">
                                        <option value="active" selected><?= t('Active') ?></option>
                                        <option value="inactive"><?= t('Inactive') ?></option>
                                        <option value="suspended"><?= t('Suspended') ?></option>
                                        <option value="blacklisted"><?= t('Blacklisted') ?></option>
                                    </select>
                                </div>
                                <?php if (projectsModuleActive()): ?>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="project_id" class="form-label"><?= t('Linked Project') ?> (<?= t('Optional') ?>)</label>
                                    <select class="form-select select2-enable" id="project_id" name="project_id">
                                        <option value="">-- <?= t('General Sub-Contractor (No Project)') ?> --</option>
                                        <?php foreach ($projects as $project): ?>
                                        <option value="<?= $project['project_id'] ?>"><?= caseFormat($project['project_name']) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                    <div class="form-text"><?= t('Associate this sub-contractor with a specific project context.') ?></div>
                                </div>
                                <?php endif; ?>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="credit_limit" class="form-label"><?= t('Credit Limit') ?></label>
                                    <input type="number" class="form-control" id="credit_limit" name="credit_limit" placeholder="0.00" step="0.01">
                                </div>
                                <div class="col-12 mb-3">
                                    <label for="description" class="form-label"><?= t('Description') ?></label>
                                    <textarea class="form-control" id="description" name="description" rows="2" placeholder="<?= t('Sub-Contractor description or notes') ?>"></textarea>
                                </div>
                            </div>
                        </div>
                        <!-- Tab 2: Contact Details -->
                    <div class="tab-pane fade" id="tab-add-contact" role="tabpanel" aria-labelledby="add-sc-contact-tab">
                            <div class="row">
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="contact_person" class="form-label"><?= t('Contact Person') ?></label>
                                    <input type="text" class="form-control" id="contact_person" name="contact_person" placeholder="<?= t('Primary contact person') ?>">
                                </div>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="contact_title" class="form-label"><?= t('Contact Title') ?></label>
                                    <input type="text" class="form-control" id="contact_title" name="contact_title" placeholder="<?= t('e.g., Manager, Director') ?>">
                                </div>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="email" class="form-label"><?= t('Contact Email') ?></label>
                                    <input type="email" class="form-control" id="email" name="email" placeholder="contact@example.com">
                                </div>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="company_email" class="form-label"><?= t('Company Email') ?></label>
                                    <input type="email" class="form-control" id="company_email" name="company_email" placeholder="company@example.com">
                                </div>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="phone" class="form-label"><?= t('Phone Number') ?></label>
                                    <input type="text" class="form-control" id="phone" name="phone" placeholder="+255 123 456 789">
                                </div>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="mobile" class="form-label"><?= t('Mobile Number') ?></label>
                                    <input type="text" class="form-control" id="mobile" name="mobile" placeholder="+255 123 456 789">
                                </div>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="fax" class="form-label"><?= t('Fax Number') ?></label>
                                    <input type="text" class="form-control" id="fax" name="fax" placeholder="<?= t('Fax number') ?>">
                                </div>
                                <div class="col-md-12 mb-3">
                                    <label for="website" class="form-label"><?= t('Website') ?></label>
                                    <input type="url" class="form-control" id="website" name="website" placeholder="https://www.example.com">
                                </div>
                            </div>
                        </div>
                        <!-- Tab 3: Address -->
                    <div class="tab-pane fade" id="tab-add-address" role="tabpanel" aria-labelledby="add-sc-address-tab">
                            <div class="row">
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="country" class="form-label"><?= t('Country') ?></label>
                                    <input type="text" class="form-control" id="country" name="country" placeholder="<?= htmlspecialchars(t('e.g. Tanzania')) ?>">
                                </div>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="state" class="form-label"><?= t('Region') ?></label>
                                    <input type="text" class="form-control" id="state" name="state" placeholder="<?= htmlspecialchars(t('e.g. Dar es Salaam')) ?>">
                                </div>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="city" class="form-label"><?= t('District') ?></label>
                                    <input type="text" class="form-control" id="city" name="city" placeholder="<?= htmlspecialchars(t('e.g. Ilala')) ?>">
                                </div>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="ward" class="form-label"><?= t('Ward') ?></label>
                                    <input type="text" class="form-control" id="ward" name="ward" placeholder="<?= htmlspecialchars(t('e.g. Kariakoo')) ?>">
                                </div>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="village" class="form-label"><?= t('Street/Village') ?></label>
                                    <input type="text" class="form-control" id="village" name="village" placeholder="<?= htmlspecialchars(t('e.g. Mtaa wa Kariakoo')) ?>">
                                </div>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="postal_code" class="form-label"><?= t('Zip Code') ?></label>
                                    <input type="text" class="form-control" id="postal_code" name="postal_code" placeholder="<?= t('Zip code') ?>">
                                </div>
                                <div class="col-12 mb-3">
                                    <label for="address" class="form-label"><?= t('Physical Address') ?></label>
                                    <textarea class="form-control" id="address" name="address" rows="2" placeholder="<?= htmlspecialchars(t('e.g. Ilala - Dar-es-salaam')) ?>"></textarea>
                                </div>
                                <div class="col-12 mb-3">
                                    <label for="postal_address" class="form-label"><?= t('Postal Address') ?></label>
                                    <input type="text" class="form-control" id="postal_address" name="postal_address" placeholder="<?= htmlspecialchars(t('e.g. p.o. box 120, mbezi')) ?>">
                                </div>
                            </div>
                        </div>
                        <!-- Tab 4: Financial -->
                    <div class="tab-pane fade" id="tab-add-financial" role="tabpanel" aria-labelledby="add-sc-financial-tab">
                            <div class="row">
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="tax_id" class="form-label"><?= t('Tax ID (TIN)') ?></label>
                                    <input type="text" class="form-control" id="tax_id" name="tax_id" placeholder="<?= t('Tax Identification Number') ?>">
                                </div>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="vat_number" class="form-label"><?= t('VAT Number') ?></label>
                                    <input type="text" class="form-control" id="vat_number" name="vat_number" placeholder="<?= t('VAT registration number') ?>">
                                </div>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="default_wht_rate_id" class="form-label"><?= t('Default Withholding Tax') ?></label>
                                    <select class="form-select" id="default_wht_rate_id" name="default_wht_rate_id">
                                        <option value=""><?= t('None') ?></option>
                                        <?php foreach ($sc_wht_rates as $w): $pct = rtrim(rtrim(number_format((float)$w['rate_percentage'], 2), '0'), '.'); ?>
                                        <option value="<?= (int)$w['rate_id'] ?>"><?= caseFormat($w['rate_name']) ?> (<?= $pct ?>%)</option>
                                        <?php endforeach; ?>
                                    </select>
                                    <div class="form-text"><?= t("Auto-fills WHT when recording this sub-contractor's invoice payments.") ?></div>
                                </div>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="payment_terms" class="form-label"><?= t('Payment Terms') ?></label>
                                    <?= renderOtherSelect('payment_terms', 'payment_terms', $lk_payment_terms, '', 'payment_terms_other', t('Select Terms')) ?>
                                </div>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="currency" class="form-label"><?= t('Currency') ?></label>
                                    <?= renderOtherSelect('currency', 'currency', $lk_currency, bmsCompanyCurrency(), 'currency_other', t('Select Currency')) ?>
                                </div>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="bank_name" class="form-label"><?= t('Bank Name') ?></label>
                                    <input type="text" class="form-control" id="bank_name" name="bank_name" placeholder="<?= t('Bank name') ?>">
                                </div>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="bank_account" class="form-label"><?= t('Bank Account') ?></label>
                                    <input type="text" class="form-control" id="bank_account" name="bank_account" placeholder="<?= t('Bank account number') ?>">
                                </div>
                                <div class="col-12 mb-3">
                                    <label for="bank_address" class="form-label"><?= t('Bank Address') ?></label>
                                    <textarea class="form-control" id="bank_address" name="bank_address" rows="2" placeholder="<?= t('Bank address details') ?>"></textarea>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= t('Cancel') ?></button>
                    <button type="submit" class="btn btn-primary" id="saveSubContractorBtn"><i class="bi bi-check-circle me-1"></i> <?= t('Save Sub-Contractor') ?></button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Edit Sub-Contractor Modal -->
<div class="modal fade" id="editSCModal" tabindex="-1" aria-labelledby="editSCModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title" id="editSCModalLabel">
                    <i class="bi bi-pencil"></i> <?= t('Edit Sub-Contractor') ?>
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= t('Close') ?>"></button>
            </div>
            <form id="editSCForm" method="POST" enctype="multipart/form-data" novalidate>
                <input type="hidden" name="supplier_id" id="edit_sc_id">
                <div class="modal-body">
                    <div id="edit-sc-message" class="mb-3"></div>
                    <?php if ($proj_ctx_id > 0): ?>
                    <div class="alert alert-info d-flex align-items-center justify-content-between flex-wrap gap-2 py-2 px-3 mb-3">
                        <span class="small mb-0"><i class="bi bi-diagram-3 me-1"></i><?= t('Editing within project:') ?> <strong><?= caseFormat($proj_ctx_name) ?></strong></span>
                        <a href="<?= htmlspecialchars($proj_ctx_return) ?>" class="btn btn-outline-primary btn-sm text-nowrap">
                            <i class="bi bi-arrow-left me-1"></i> <?= t('Back to Project') ?>
                        </a>
                    </div>
                    <?php endif; ?>

                    <!-- Tabs Navigation -->
                <ul class="nav nav-tabs mb-3" id="editSubContractorTabs" role="tablist">
                    <li class="nav-item">
                        <button class="nav-link active" id="edit-sc-basic-tab" data-bs-toggle="tab" data-bs-target="#tab-edit-basic" type="button" role="tab" aria-controls="tab-edit-basic" aria-selected="true">
                            <i class="bi bi-info-circle me-1"></i><?= t('Basic Info') ?>
                        </button>
                    </li>
                    <li class="nav-item">
                        <button class="nav-link" id="edit-sc-contact-tab" data-bs-toggle="tab" data-bs-target="#tab-edit-contact" type="button" role="tab" aria-controls="tab-edit-contact" aria-selected="false">
                            <i class="bi bi-person-lines-fill me-1"></i><?= t('Contact Details') ?>
                        </button>
                    </li>
                    <li class="nav-item">
                        <button class="nav-link" id="edit-sc-address-tab" data-bs-toggle="tab" data-bs-target="#tab-edit-address" type="button" role="tab" aria-controls="tab-edit-address" aria-selected="false">
                            <i class="bi bi-geo-alt me-1"></i><?= t('Address') ?>
                        </button>
                    </li>
                    <li class="nav-item">
                        <button class="nav-link" id="edit-sc-financial-tab" data-bs-toggle="tab" data-bs-target="#tab-edit-financial" type="button" role="tab" aria-controls="tab-edit-financial" aria-selected="false">
                            <i class="bi bi-wallet2 me-1"></i><?= t('Financial') ?>
                        </button>
                    </li>
                </ul>

                <div class="tab-content" id="editSubContractorTabsContent">
                    <!-- Tab 1: Basic Info -->
                    <div class="tab-pane fade show active" id="tab-edit-basic" role="tabpanel" aria-labelledby="edit-sc-basic-tab">
                            <div class="row">
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="edit_sc_name" class="form-label"><?= t('Sub-Contractor Name') ?> <span class="text-danger">*</span></label>
                                    <input type="text" class="form-control" id="edit_sc_name" name="supplier_name" required placeholder="<?= t('Enter sub-contractor name') ?>">
                                </div>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="edit_company_name" class="form-label"><?= t('Company Name') ?></label>
                                    <input type="text" class="form-control" id="edit_company_name" name="company_name" placeholder="<?= t('Company name (if different)') ?>">
                                </div>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="edit_acronym" class="form-label"><?= t('Acronym') ?></label>
                                    <input type="text" class="form-control" id="edit_acronym" name="acronym" placeholder="<?= htmlspecialchars(t('e.g. TANESCO, TRA')) ?>">
                                </div>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="edit_logo" class="form-label"><?= t('Company Logo') ?></label>
                                    <input type="file" class="form-control" id="edit_logo" name="logo" accept="image/*">
                                    <div id="sc_logo_container" class="mt-2" style="display:none;">
                                        <img id="edit_sc_logo_preview" src="" alt="<?= htmlspecialchars(t('Logo')) ?>" class="img-thumbnail" style="height:50px;">
                                        <button type="button" class="btn btn-sm btn-danger ms-2" onclick="$('#edit_sc_logo_preview').attr('src',''); $('#sc_logo_container').hide(); $('#sc_remove_logo').val('1');"><i class="bi bi-trash"></i></button>
                                        <input type="hidden" id="sc_remove_logo" name="remove_logo" value="0">
                                    </div>
                                </div>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="edit_sc_type" class="form-label"><?= t('Sub-Contractor Type') ?></label>
                                    <?= renderOtherSelect('edit_sc_type', 'supplier_type', $lk_sc_type, '', 'supplier_type_other', t('Select Type')) ?>
                                </div>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="edit_sc_year" class="form-label"><?= t('Year') ?> <span class="text-danger">*</span></label>
                                    <?= renderOtherSelect('edit_sc_year', 'year', $lk_years, '', 'year_other', t('Select Year'), true) ?>
                                </div>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="edit_category_id" class="form-label"><?= t('Category') ?></label>
                                    <?= renderOtherSelect('edit_category_id', 'category_id', $lk_categories, '', 'category_other', t('Select Category')) ?>
                                </div>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="edit_status" class="form-label"><?= t('Status') ?></label>
                                    <select class="form-select" id="edit_status" name="status">
                                        <option value="active"><?= t('Active') ?></option>
                                        <option value="inactive"><?= t('Inactive') ?></option>
                                        <option value="suspended"><?= t('Suspended') ?></option>
                                        <option value="blacklisted"><?= t('Blacklisted') ?></option>
                                    </select>
                                </div>
                                <?php if (projectsModuleActive()): ?>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="edit_project_id" class="form-label"><?= t('Linked Project') ?> (<?= t('Optional') ?>)</label>
                                    <select class="form-select select2-enable" id="edit_project_id" name="project_id">
                                        <option value="">-- <?= t('General Sub-Contractor (No Project)') ?> --</option>
                                        <?php foreach ($projects as $project): ?>
                                        <option value="<?= $project['project_id'] ?>"><?= caseFormat($project['project_name']) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <?php endif; ?>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="edit_credit_limit" class="form-label"><?= t('Credit Limit') ?></label>
                                    <input type="number" class="form-control" id="edit_credit_limit" name="credit_limit" placeholder="0.00" step="0.01">
                                </div>
                                <div class="col-12 mb-3">
                                    <label for="edit_description" class="form-label"><?= t('Description') ?></label>
                                    <textarea class="form-control" id="edit_description" name="description" rows="2" placeholder="<?= t('Sub-Contractor description or notes') ?>"></textarea>
                                </div>
                            </div>
                        </div>

                        <!-- Tab 2: Contact Details -->
                    <div class="tab-pane fade" id="tab-edit-contact" role="tabpanel" aria-labelledby="edit-sc-contact-tab">
                            <div class="row">
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="edit_contact_person" class="form-label"><?= t('Contact Person') ?></label>
                                    <input type="text" class="form-control" id="edit_contact_person" name="contact_person" placeholder="<?= t('Primary contact person') ?>">
                                </div>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="edit_contact_title" class="form-label"><?= t('Contact Title') ?></label>
                                    <input type="text" class="form-control" id="edit_contact_title" name="contact_title" placeholder="<?= t('e.g., Manager, Director') ?>">
                                </div>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="edit_email" class="form-label"><?= t('Contact Email') ?></label>
                                    <input type="email" class="form-control" id="edit_email" name="email" placeholder="contact@example.com">
                                </div>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="edit_company_email" class="form-label"><?= t('Company Email') ?></label>
                                    <input type="email" class="form-control" id="edit_company_email" name="company_email" placeholder="company@example.com">
                                </div>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="edit_phone" class="form-label"><?= t('Phone Number') ?></label>
                                    <input type="text" class="form-control" id="edit_phone" name="phone" placeholder="+255 123 456 789">
                                </div>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="edit_mobile" class="form-label"><?= t('Mobile Number') ?></label>
                                    <input type="text" class="form-control" id="edit_mobile" name="mobile" placeholder="+255 123 456 789">
                                </div>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="edit_fax" class="form-label"><?= t('Fax Number') ?></label>
                                    <input type="text" class="form-control" id="edit_fax" name="fax" placeholder="<?= t('Fax number') ?>">
                                </div>
                                <div class="col-md-12 mb-3">
                                    <label for="edit_website" class="form-label"><?= t('Website') ?></label>
                                    <input type="url" class="form-control" id="edit_website" name="website" placeholder="https://www.example.com">
                                </div>
                            </div>
                        </div>

                        <!-- Tab 3: Address -->
                    <div class="tab-pane fade" id="tab-edit-address" role="tabpanel" aria-labelledby="edit-sc-address-tab">
                            <div class="row">
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="edit_country" class="form-label"><?= t('Country') ?></label>
                                    <input type="text" class="form-control" id="edit_country" name="country" placeholder="<?= htmlspecialchars(t('e.g. Tanzania')) ?>">
                                </div>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="edit_state" class="form-label"><?= t('Region') ?></label>
                                    <input type="text" class="form-control" id="edit_state" name="state" placeholder="<?= htmlspecialchars(t('e.g. Dar es Salaam')) ?>">
                                </div>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="edit_city" class="form-label"><?= t('District') ?></label>
                                    <input type="text" class="form-control" id="edit_city" name="city" placeholder="<?= htmlspecialchars(t('e.g. Ilala')) ?>">
                                </div>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="edit_ward" class="form-label"><?= t('Ward') ?></label>
                                    <input type="text" class="form-control" id="edit_ward" name="ward" placeholder="<?= htmlspecialchars(t('e.g. Kariakoo')) ?>">
                                </div>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="edit_village" class="form-label"><?= t('Street/Village') ?></label>
                                    <input type="text" class="form-control" id="edit_village" name="village" placeholder="<?= htmlspecialchars(t('e.g. Mtaa wa Kariakoo')) ?>">
                                </div>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="edit_postal_code" class="form-label"><?= t('Zip Code') ?></label>
                                    <input type="text" class="form-control" id="edit_postal_code" name="postal_code" placeholder="<?= t('Zip code') ?>">
                                </div>
                                <div class="col-12 mb-3">
                                    <label for="edit_address" class="form-label"><?= t('Physical Address') ?></label>
                                    <textarea class="form-control" id="edit_address" name="address" rows="2" placeholder="<?= htmlspecialchars(t('e.g. Ilala - Dar-es-salaam')) ?>"></textarea>
                                </div>
                                <div class="col-12 mb-3">
                                    <label for="edit_postal_address" class="form-label"><?= t('Postal Address') ?></label>
                                    <input type="text" class="form-control" id="edit_postal_address" name="postal_address" placeholder="<?= htmlspecialchars(t('e.g. p.o. box 120, mbezi')) ?>">
                                </div>
                            </div>
                        </div>

                        <!-- Tab 4: Financial -->
                    <div class="tab-pane fade" id="tab-edit-financial" role="tabpanel" aria-labelledby="edit-sc-financial-tab">
                            <div class="row">
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="edit_tax_id" class="form-label"><?= t('Tax ID (TIN)') ?></label>
                                    <input type="text" class="form-control" id="edit_tax_id" name="tax_id" placeholder="<?= t('Tax Identification Number') ?>">
                                </div>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="edit_vat_number" class="form-label"><?= t('VAT Number') ?></label>
                                    <input type="text" class="form-control" id="edit_vat_number" name="vat_number" placeholder="<?= t('VAT registration number') ?>">
                                </div>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="edit_default_wht_rate_id" class="form-label"><?= t('Default Withholding Tax') ?></label>
                                    <select class="form-select" id="edit_default_wht_rate_id" name="default_wht_rate_id">
                                        <option value=""><?= t('None') ?></option>
                                        <?php foreach ($sc_wht_rates as $w): $pct = rtrim(rtrim(number_format((float)$w['rate_percentage'], 2), '0'), '.'); ?>
                                        <option value="<?= (int)$w['rate_id'] ?>"><?= caseFormat($w['rate_name']) ?> (<?= $pct ?>%)</option>
                                        <?php endforeach; ?>
                                    </select>
                                    <div class="form-text"><?= t("Auto-fills WHT when recording this sub-contractor's invoice payments.") ?></div>
                                </div>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="edit_payment_terms" class="form-label"><?= t('Payment Terms') ?></label>
                                    <?= renderOtherSelect('edit_payment_terms', 'payment_terms', $lk_payment_terms, '', 'payment_terms_other', t('Select Terms')) ?>
                                </div>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="edit_currency" class="form-label"><?= t('Currency') ?></label>
                                    <?= renderOtherSelect('edit_currency', 'currency', $lk_currency, '', 'currency_other', t('Select Currency')) ?>
                                </div>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="edit_bank_name" class="form-label"><?= t('Bank Name') ?></label>
                                    <input type="text" class="form-control" id="edit_bank_name" name="bank_name" placeholder="<?= t('Bank name') ?>">
                                </div>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="edit_bank_account" class="form-label"><?= t('Bank Account') ?></label>
                                    <input type="text" class="form-control" id="edit_bank_account" name="bank_account" placeholder="<?= t('Bank account number') ?>">
                                </div>
                                <div class="col-12 mb-3">
                                    <label for="edit_bank_address" class="form-label"><?= t('Bank Address') ?></label>
                                    <textarea class="form-control" id="edit_bank_address" name="bank_address" rows="2" placeholder="<?= t('Bank address details') ?>"></textarea>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= t('Cancel') ?></button>
                    <button type="submit" class="btn btn-primary" id="updateSubContractorBtn"><i class="bi bi-check-circle me-1"></i> <?= t('Update Sub-Contractor') ?></button>
                </div>
            </form>
        </div>
    </div>
</div>

<script src="<?= getUrl('assets/js/location_cascade.js') ?>"></script>
<script>
// Location cascade engine — Tanzania gets defined dropdowns (Region→District→
// Ward→Street/Village), other countries fall back to free text automatically.
let addLocationCascade, editLocationCascade;
$(document).ready(function() {
    $('#scTable').DataTable({
        responsive: false,
        pageLength: 25,
        lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, 'All']],
        dom: 'rtip',
        language: { emptyTable: <?= json_encode(t('No records found.')) ?>, zeroRecords: <?= json_encode(t('No matching records.')) ?> }
    });

    // Location cascade (OOP location engine): defined dropdowns for Tanzania,
    // free-text automatically for countries without imported subdivisions.
    addLocationCascade = initLocationCascade({
        endpoint: '<?= buildUrl('api/location/options.php') ?>',
        fields: { country: '#country', region: '#state', district: '#city', ward: '#ward', village: '#village' },
        dropdownParent: '#addSubContractorModal'
    });
    editLocationCascade = initLocationCascade({
        endpoint: '<?= buildUrl('api/location/options.php') ?>',
        fields: { country: '#edit_country', region: '#edit_state', district: '#edit_city', ward: '#edit_ward', village: '#edit_village' },
        dropdownParent: '#editSCModal'
    });

    // Select2 for filter (outside modal)
    $('#categoryFilter').select2({
        theme: 'bootstrap-5',
        placeholder: <?= json_encode(t('All Categories')) ?>,
        allowClear: true,
        width: '100%'
    });

    // "Other" dropdowns (renderOtherSelect): searchable Select2; choosing "Other"
    // swaps the dropdown for a text input. Typed value is saved server-side and
    // appears next time. Generic — every .other-trigger in the given scope.
    function initOtherSelects(scopeSelector, $parent) {
        $(scopeSelector).find('.other-trigger').each(function() {
            const $el = $(this);
            if ($el.hasClass('select2-hidden-accessible')) return;
            $el.select2({
                theme: 'bootstrap-5',
                dropdownParent: $parent,
                width: '100%',
                allowClear: true,
                placeholder: $el.data('placeholder') || <?= json_encode(t('Select…')) ?>
            });
        });
    }
    $(document).off('change.otherSel').on('change.otherSel', 'select.other-trigger', function() {
        const $sel = $(this), $wrap = $sel.closest('.other-field-wrap'), $box = $wrap.find('.other-input-box');
        if ($sel.val() === 'other') {
            $sel.addClass('d-none').next('.select2-container').addClass('d-none');
            $box.removeClass('d-none').find('.other-input').val('').trigger('focus');
        } else { $box.addClass('d-none'); }
    });
    $(document).off('click.otherBack').on('click.otherBack', '.other-back', function() {
        const $wrap = $(this).closest('.other-field-wrap'), $sel = $wrap.find('select.other-trigger');
        $wrap.find('.other-input-box').addClass('d-none').find('.other-input').val('');
        $sel.removeClass('d-none').next('.select2-container').removeClass('d-none');
        $sel.val('').trigger('change.select2');
    });

    // Select2 for Add modal
    $('#addSubContractorModal').on('shown.bs.modal', function() {
        $(this).find('.select2-enable').each(function() {
            if (!$(this).hasClass('select2-hidden-accessible')) {
                $(this).select2({
                    theme: 'bootstrap-5',
                    dropdownParent: $('#addSubContractorModal'),
                    placeholder: <?= json_encode(t('Select...')) ?>,
                    allowClear: true,
                    width: '100%'
                });
            }
        });
        initOtherSelects('#addSubContractorModal', $('#addSubContractorModal'));
    });

    // Select2 for Edit modal
    $('#editSCModal').on('shown.bs.modal', function() {
        $(this).find('.select2-enable').each(function() {
            if (!$(this).hasClass('select2-hidden-accessible')) {
                $(this).select2({
                    theme: 'bootstrap-5',
                    dropdownParent: $('#editSCModal'),
                    placeholder: <?= json_encode(t('Select...')) ?>,
                    allowClear: true,
                    width: '100%'
                });
            }
        });
        initOtherSelects('#editSCModal', $('#editSCModal'));
    });

    // ── other-select-wrap: show free-text input when "Other..." is chosen ────
    $(document).on('change', 'select.other-select', function() {
        if ($(this).val() === 'other') {
            var $select    = $(this);
            var inputId    = $select.data('other-input');
            var $wrap      = $select.closest('.other-select-wrap');
            var $inputWrap = $wrap.find('.other-input-wrap');
            var $input     = $wrap.find('#' + inputId);
            $select.hide().prop('name', '');
            $inputWrap.show();
            $input.val('').focus();
        }
    });

    $(document).on('click', '.other-back-link', function() {
        var selectId   = $(this).data('target-select');
        var $select    = $('#' + selectId);
        var $wrap      = $select.closest('.other-select-wrap');
        var $inputWrap = $wrap.find('.other-input-wrap');
        var $input     = $wrap.find('.other-custom-input');
        $input.val('').prop('required', false);
        $select.prop('name', $select.data('orig-name')).show().val('').trigger('change.select2');
        $inputWrap.hide();
    });

    $('select.other-select').each(function() {
        $(this).data('orig-name', $(this).attr('name'));
    });

    function resetOtherFields(containerSelector) {
        if (!containerSelector) return;
        $(containerSelector).find('select.other-select').each(function() {
            var $select    = $(this);
            var $wrap      = $select.closest('.other-select-wrap');
            var $inputWrap = $wrap.find('.other-input-wrap');
            var $input     = $wrap.find('.other-custom-input');
            $input.val('').prop('required', false);
            $inputWrap.hide();
            $select.prop('name', $select.data('orig-name')).show().val('').trigger('change');
            if ($select.hasClass('select2-hidden-accessible')) $select.trigger('change.select2');
        });
        // New "Other → input" widgets: restore the dropdown, clear/hide the input.
        $(containerSelector).find('.other-field-wrap').each(function() {
            var $wrap = $(this);
            $wrap.find('.other-input-box').addClass('d-none').find('.other-input').val('');
            var $sel = $wrap.find('select.other-trigger');
            $sel.removeClass('d-none');
            $sel.next('.select2-container').removeClass('d-none');
        });
    }

    // Modal close — reset forms and other-fields
    $('#addSubContractorModal').on('hidden.bs.modal', function() {
        $('#addSubContractorForm')[0].reset();
        resetOtherFields('#addSubContractorModal');
        addLocationCascade.setValues({ country: <?= tj('Tanzania') ?> }); // back to defaults
    });

    $('#editSCModal').on('hidden.bs.modal', function() {
        $('#editSCForm')[0].reset();
        $('#sc_logo_container').hide();
        $('#edit_sc_logo_preview').attr('src', '');
        $('#sc_remove_logo').val('0');
        resetOtherFields('#editSCModal');
    });
    // ─────────────────────────────────────────────────────────────────────────

    checkSCResponsiveView();
    $(window).on('resize', function() { checkSCResponsiveView(); });

    // Add Form Submit
    $('#addSubContractorForm').on('submit', function(e) {
        e.preventDefault();
        const $invalid = $(this).find(':invalid').first();
        if ($invalid.length) {
            const paneId = $invalid.closest('.tab-pane').attr('id');
            $('#addSubContractorTabs button[data-bs-target="#' + paneId + '"]').tab('show');
            $invalid.trigger('focus');
            const fieldLabel = $('label[for="' + $invalid.attr('id') + '"]').text().replace('*', '').trim() || <?= json_encode(t('This field')) ?>;
            setTimeout(() => $invalid[0].reportValidity(), 150);
            Swal.fire(<?= json_encode(t('Missing or invalid information')) ?>, fieldLabel + <?= json_encode(t(' is required or not in the correct format.')) ?>, 'warning');
            return;
        }
        const formData = new FormData(this);
        $.ajax({
            url: 'api/add_sub_contractor.php',
            type: 'POST',
            data: formData,
            processData: false,
            contentType: false,
            dataType: 'json',
            success: function(res) {
                if(res.success) {
                    Swal.fire(<?= json_encode(t('Success')) ?>, res.message, 'success').then(() => { if (window.__projReturnUrl) window.location.href = window.__projReturnUrl; else location.reload(); });
                } else {
                    Swal.fire(<?= json_encode(t('Error')) ?>, res.message, 'error');
                }
            }
        });
    });

    // Edit Form Submit
    $('#editSCForm').on('submit', function(e) {
        e.preventDefault();
        const $invalid = $(this).find(':invalid').first();
        if ($invalid.length) {
            const paneId = $invalid.closest('.tab-pane').attr('id');
            $('#editSubContractorTabs button[data-bs-target="#' + paneId + '"]').tab('show');
            $invalid.trigger('focus');
            const fieldLabel = $('label[for="' + $invalid.attr('id') + '"]').text().replace('*', '').trim() || <?= json_encode(t('This field')) ?>;
            setTimeout(() => $invalid[0].reportValidity(), 150);
            Swal.fire(<?= json_encode(t('Missing or invalid information')) ?>, fieldLabel + <?= json_encode(t(' is required or not in the correct format.')) ?>, 'warning');
            return;
        }
        const formData = new FormData(this);
        $.ajax({
            url: 'api/update_sub_contractor.php',
            type: 'POST',
            data: formData,
            processData: false,
            contentType: false,
            dataType: 'json',
            success: function(res) {
                if(res.success) {
                    Swal.fire(<?= json_encode(t('Updated')) ?>, res.message, 'success').then(() => { if (window.__projReturnUrl) window.location.href = window.__projReturnUrl; else location.reload(); });
                } else {
                    Swal.fire(<?= json_encode(t('Error')) ?>, res.message, 'error');
                }
            }
        });
    });
});

// Open Add/Edit modal + lock the project when arriving from a project view,
// and return to that project after a successful save.
$(document).ready(function() {
    const urlParams = new URLSearchParams(window.location.search);
    const action   = urlParams.get('action');
    const editId   = urlParams.get('edit');
    // Project context resolved server-side (clean URL: ?project=<id>&back=<tab>).
    const projLock  = <?= $proj_ctx_id ?: 'null' ?>;
    const projName  = <?= json_encode($proj_ctx_name) ?>;
    window.__projReturnUrl = <?= $proj_ctx_return !== '' ? json_encode($proj_ctx_return) : 'null' ?>;

    function lockProjectField(selId) {
        if (!projLock) return;
        const $sel = $(selId);
        if (!$sel.length) return;
        if ($sel.find('option[value="' + projLock + '"]').length === 0) {
            const label = projName || ('Project #' + projLock);
            $sel.append(new Option(label, projLock, true, true));
        }
        $sel.val(projLock).trigger('change');
        $sel.prop('disabled', true).trigger('change.select2');
        const $form = $sel.closest('form');
        if ($form.find('input[type=hidden][name="project_id"]').length === 0) {
            $('<input type="hidden" name="project_id">').val(projLock).appendTo($form);
        }
    }
    $('#addSubContractorModal').on('shown.bs.modal', function(){ lockProjectField('#project_id'); });
    $('#editSCModal').on('shown.bs.modal', function(){ lockProjectField('#edit_project_id'); });

    if (action === 'add') {
        setTimeout(function(){ new bootstrap.Modal(document.getElementById('addSubContractorModal')).show(); }, 300);
    }
    if (editId) {
        setTimeout(function(){ editSC(editId); }, 300);
    }
});

function editSC(id) {
    $.getJSON('api/get_sub_contractor.php', { id: id }, function(res) {
        if(res.success) {
            const d = res.data;
            $('#edit_sc_id').val(d.supplier_id);
            $('#edit_sc_name').val(d.supplier_name);
            $('#edit_company_name').val(d.company_name);
            $('#edit_acronym').val(d.acronym);
            // Set value, injecting an option first if the stored value isn't listed
            // (e.g. a previously-typed "Other" value), so it shows as selected.
            function setOrInject(sel, val) {
                val = (val == null) ? '' : String(val);
                if (val !== '' && $(sel + ' option').filter(function(){ return this.value === val; }).length === 0) {
                    $(sel).append(new Option(val, val, true, true));
                }
                $(sel).val(val).trigger('change');
            }
            setOrInject('#edit_sc_type', d.supplier_type);
            setOrInject('#edit_sc_year', d.year);
            setOrInject('#edit_category_id', d.category_id);
            $('#edit_status').val(d.status);
            $('#edit_project_id').val(d.project_id);
            $('#edit_credit_limit').val(d.credit_limit);
            $('#edit_description').val(d.description);
            
            // Contact
            $('#edit_contact_person').val(d.contact_person);
            $('#edit_contact_title').val(d.contact_title);
            $('#edit_email').val(d.email);
            $('#edit_company_email').val(d.company_email);
            $('#edit_phone').val(d.phone);
            $('#edit_mobile').val(d.mobile);
            $('#edit_fax').val(d.fax);
            $('#edit_website').val(d.website);
            
            // Address — location cascade prefill (unmatched legacy values are
            // kept as extra options instead of being wiped).
            editLocationCascade.setValues({
                country:  d.country || <?= tj('Tanzania') ?>,
                region:   d.state || '',
                district: d.city || '',
                ward:     d.ward || '',
                village:  d.village || ''
            });
            $('#edit_postal_code').val(d.postal_code);
            $('#edit_address').val(d.address);
            $('#edit_postal_address').val(d.postal_address);
            
            // Financial
            $('#edit_tax_id').val(d.tax_id);
            $('#edit_vat_number').val(d.vat_number);
            $('#edit_default_wht_rate_id').val(d.default_wht_rate_id || '');
            setOrInject('#edit_payment_terms', d.payment_terms);
            setOrInject('#edit_currency', d.currency);
            $('#edit_bank_name').val(d.bank_name);
            $('#edit_bank_account').val(d.bank_account);
            $('#edit_bank_address').val(d.bank_address);

            // Handle current logo display
            if (d.logo_path) {
                $('#edit_sc_logo_preview').attr('src', '<?= buildUrl('') ?>' + d.logo_path);
                $('#sc_logo_container').show();
            } else {
                $('#edit_sc_logo_preview').attr('src', '');
                $('#sc_logo_container').hide();
            }
            $('#sc_remove_logo').val('0');
            
            $('#editSCModal').modal('show');
        } else {
            Swal.fire(<?= json_encode(t('Error')) ?>, res.message, 'error');
        }
    });
}

function confirmDeleteSC(id) {
    Swal.fire({
        title: <?= json_encode(t('Delete Sub-Contractor?')) ?>,
        text: <?= json_encode(t('This action cannot be undone!')) ?>,
        icon: 'warning',
        showCancelButton: true,
        confirmButtonColor: '#d33',
        confirmButtonText: <?= json_encode(t('Yes, delete it!')) ?>
    }).then((result) => {
        if (result.isConfirmed) {
            $.post('api/delete_sub_contractor.php', { supplier_id: id }, function(res) {
                if(res.success) {
                    Swal.fire(<?= json_encode(t('Deleted!')) ?>, res.message, 'success').then(() => location.reload());
                } else {
                    Swal.fire(<?= json_encode(t('Error')) ?>, res.message, 'error');
                }
            }, 'json');
        }
    });
}

function applyFilters() {
    const table = $('#scTable').DataTable();
    const status = $('#statusFilter').val();
    const category = $('#categoryFilter').val().toLowerCase();
    const country = $('#countryFilter').val().toLowerCase();
    const city = $('#cityFilter').val().toLowerCase();

    // Status filter — column 7
    table.column(7).search(status).draw();

    // Category filter — column 5
    table.column(5).search(category).draw();

    // Country/city filter — column 4 (Address)
    $.fn.dataTable.ext.search.push(function(settings, data, dataIndex) {
        const address = data[4].toLowerCase();
        return address.includes(country) && address.includes(city);
    });
    table.draw();
    $.fn.dataTable.ext.search.pop();
}

function clearFilters() {
    $('#statusFilter, #countryFilter, #cityFilter').val('');
    $('#categoryFilter').val('').trigger('change');
    $('#scTable').DataTable().search('').columns().search('').draw();
}

function toggleSCView(mode) {
    const isMobile = window.innerWidth <= 767;
    if (isMobile) mode = 'card';
    if (mode === 'card') {
        $('#tableView').addClass('d-none');
        $('#scCardGrid').removeClass('d-none');
        $('#sc-btn-table').removeClass('btn-primary').addClass('btn-light');
        $('#sc-btn-card').removeClass('btn-light').addClass('btn-primary');
    } else {
        $('#tableView').removeClass('d-none');
        $('#scCardGrid').addClass('d-none');
        $('#sc-btn-table').removeClass('btn-light').addClass('btn-primary');
        $('#sc-btn-card').removeClass('btn-primary').addClass('btn-light');
    }
    if (!isMobile) localStorage.setItem('scView', mode);
}

function checkSCResponsiveView() {
    if (window.innerWidth <= 767) {
        toggleSCView('card');
    } else {
        toggleSCView(localStorage.getItem('scView') || 'table');
    }
}

function updateStatusSC(id, status) {
    const STATUS_LABELS = <?= json_encode([
        'active' => t('Active'), 'inactive' => t('Inactive'),
        'suspended' => t('Suspended'), 'blacklisted' => t('Blacklisted'),
    ]) ?>;
    const statusText = STATUS_LABELS[status] || (status.charAt(0).toUpperCase() + status.slice(1));
    Swal.fire({
        title: `${statusText} ` + <?= json_encode(t('Sub-Contractor?')) ?>,
        text: <?= json_encode(t('Are you sure you want to change status to')) ?> + ` ${statusText}?`,
        icon: 'question',
        showCancelButton: true,
        confirmButtonColor: status === 'active' ? '#198754' : (status === 'blacklisted' ? '#dc3545' : '#ffc107'),
        confirmButtonText: <?= json_encode(t('Yes,')) ?> + ` ${statusText}!`
    }).then((result) => {
        if (result.isConfirmed) {
            $.post('api/update_sub_contractor_status.php', { supplier_id: id, status: status }, function(res) {
                if(res.success) {
                    Swal.fire(<?= json_encode(t('Success')) ?>, res.message, 'success').then(() => location.reload());
                } else {
                    Swal.fire(<?= json_encode(t('Error')) ?>, res.message, 'error');
                }
            }, 'json');
        }
    });
}

function printTable() {
    logReportAction('Printed Sub-Contractors List', 'User printed the sub-contractors list');
    const table = $('#scTable').DataTable();
    const originalLength = table.page.len();
    // Show every row before printing — DataTables only keeps the current page's
    // rows in the DOM, so printing without this would silently cut off the rest.
    table.page.len(-1).draw(false);
    setTimeout(function() {
        window.print();
        table.page.len(originalLength).draw(false);
    }, 100);
}

function copyTable() {
    const table = document.getElementById('scTable');
    const range = document.createRange();
    range.selectNode(table);
    window.getSelection().removeAllRanges();
    window.getSelection().addRange(range);
    document.execCommand('copy');
    window.getSelection().removeAllRanges();
    logReportAction('Copied Sub-Contractors List', 'User copied sub-contractors list to clipboard');
    Swal.fire({ icon: 'success', title: <?= json_encode(t('Copied!')) ?>, text: <?= json_encode(t('Table data copied to clipboard')) ?>, timer: 1500, showConfirmButton: false });
}

function exportSC() {
    const table = document.getElementById('scTable');
    const rows = Array.from(table.querySelectorAll('tr'));
    const csvContent = rows.map(row => {
        const cols = Array.from(row.querySelectorAll('th, td')).slice(0, -1); // Exclude Actions
        return cols.map(col => `"${col.innerText.replace(/"/g, '""')}"`).join(',');
    }).join('\n');

    const blob = new Blob([csvContent], { type: 'text/csv;charset=utf-8;' });
    const link = document.createElement('a');
    link.href = URL.createObjectURL(blob);
    link.setAttribute('download', 'SubContractors.csv');
    document.body.appendChild(link);
    logReportAction('Exported Sub-Contractors', 'User exported sub-contractors list to CSV');
    link.click();
    document.body.removeChild(link);
}
</script>

<style>
.custom-stat-card {
    background-color: #d1e7dd;
    border-radius: 12px;
    transition: transform 0.2s;
}
.custom-stat-card:hover { transform: translateY(-3px); }
.stat-icon-circle {
    width: 40px;
    height: 40px;
    background: rgba(13, 110, 253, 0.1);
    border-radius: 10px;
    display: flex;
    align-items: center;
    justify-content: center;
    color: #0d6efd;
}
.custom-code {
    background: #e9ecef;
    padding: 2px 6px;
    border-radius: 4px;
    font-family: monospace;
    font-weight: bold;
}
.bg-primary-soft { background-color: rgba(13, 110, 253, 0.1); }
@media (max-width: 767px) {
    .navbar, .page-top-navbar { position: sticky; top: 0; z-index: 1020; }
}

@media print {
    /* size:auto keeps the user's Portrait/Landscape choice; the widths below
       adapt via percentages so neither orientation clips or squeezes. */
    @page { size: auto; }

    /* Whichever view the user left on screen, print always shows the table —
       the un-print-friendly stacked cards were a likely cause of odd print
       layouts when Card View was left active. */
    #scCardGrid { display: none !important; }
    #tableView { display: block !important; }

    /* .table-responsive scrolls horizontally on screen; on paper it must not
       clip the table. */
    #tableView, .table-responsive {
        overflow: visible !important;
        width: 100% !important;
        max-width: 100% !important;
    }

    /* Sorting arrows are meaningless on paper */
    #scTable thead th::before, #scTable thead th::after { display: none !important; }

    /* ─── Statistic cards always one row, Portrait or Landscape ───
       col-6 col-lg-3 drops to 2-per-row below the lg breakpoint, which both
       Portrait and Landscape print widths are narrower than. */
    #print-stats-cards { flex-wrap: nowrap !important; }
    #print-stats-cards > div {
        flex: 0 0 25% !important;
        max-width: 25% !important;
        width: 25% !important;
        padding-left: 4px !important;
        padding-right: 4px !important;
    }
    #print-stats-cards .card-body { padding: 6px !important; }
    #print-stats-cards h4 { font-size: 9pt !important; }
    #print-stats-cards p { font-size: 6.5pt !important; }

    /* ─── Portrait-safe table: fixed layout + percentage widths ───
       table-layout:auto let long values (address, contact info) push columns
       past the paper edge in Portrait. Fixed layout + widths summing to 100%
       adapt to both orientations. */
    #scTable {
        width: 100% !important;
        table-layout: fixed !important;
        border-collapse: collapse !important;
        font-size: 8pt !important;
    }
    #scTable th, #scTable td {
        border: 1px solid #dee2e6 !important;
        padding: 4px 5px !important;
        white-space: normal !important;
        word-wrap: break-word !important;
        overflow-wrap: break-word !important;
        vertical-align: middle !important;
        /* Hard boundary — a cell's content (e.g. a long project-name badge)
           must never visually spill into the next column. */
        overflow: hidden !important;
    }
    #scTable th { background-color: #f8f9fa !important; -webkit-print-color-adjust: exact; }
    /* Bootstrap's .badge sets its own white-space:nowrap directly on the
       element, which a parent td's white-space:normal does NOT override
       (only inherited values cascade, and nowrap here isn't inherited — it's
       an explicit rule on the badge itself). That's what let the Projects
       badge ("Upgrade of Transmission Line +1") run into the Status column.
       Force it to wrap and shrink to the cell like any other print text. */
    #scTable td .badge {
        font-size: 6.5pt !important;
        white-space: normal !important;
        word-break: break-word !important;
        display: inline-block !important;
        max-width: 100% !important;
    }

    /* Printed columns: S/NO, Code, Name, Contact Info, Address, Category,
       Projects, Status (Actions is excluded from print via d-print-none). */
    #scTable th:nth-child(1), #scTable td:nth-child(1) { width: 5%  !important; }
    #scTable th:nth-child(2), #scTable td:nth-child(2) { width: 10% !important; }
    #scTable th:nth-child(3), #scTable td:nth-child(3) { width: 14% !important; }
    #scTable th:nth-child(4), #scTable td:nth-child(4) { width: 16% !important; }
    #scTable th:nth-child(5), #scTable td:nth-child(5) { width: 15% !important; }
    #scTable th:nth-child(6), #scTable td:nth-child(6) { width: 10% !important; }
    #scTable th:nth-child(7), #scTable td:nth-child(7) { width: 15% !important; }
    #scTable th:nth-child(8), #scTable td:nth-child(8) { width: 15% !important; }
}
</style>

<?php
// Include the footer
require_once 'footer.php';
ob_end_flush();
?>
