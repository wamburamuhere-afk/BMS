<?php
// scope-audit: skip — expense list + stats loaded via AJAX from api/account/get_expenses.php scoped with scopeFilterSqlNullable; project dropdown filtered below
// Start the buffer
ob_start();

// Ensure database connection is available
global $pdo, $pdo_accounts;

// Include roots configuration
require_once __DIR__ . '/../../../roots.php';
require_once __DIR__ . '/../../../core/payment_source.php';

// Include the header
// Phase 5b — supply explicit page-key; argless call was ineffective.
autoEnforcePermission('expenses');

includeHeader();

logActivity($pdo, $_SESSION['user_id'], 'View expenses', 'User viewed the expenses management list');

// Fetch Expense Accounts (canonical: active expense + finance_cost)
$expense_accounts = expenseAccounts($pdo);

// Bank/Cash (Paid-From) accounts — use the one canonical, consistent filter
// shared by every payment form (active cash/bank asset accounts).
$bank_accounts = cashBankAccounts($pdo);

// Fetch Projects if enabled — filtered to user's assigned projects for non-admins.
// $enable_projects reflects BOTH the superadmin's platform grant AND the
// tenant's own "Enable Projects Module" setting; see projectsModuleActive()
// (core/project_scope.php).
$enable_projects = projectsModuleActive() ? 1 : 0;
$projects = [];
if ($enable_projects == '1') {
    if (isAdmin()) {
        $projects = $pdo->query("SELECT project_id, project_name FROM projects WHERE status = 'active' ORDER BY project_name ASC")->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $assigned = array_filter(array_map('intval', $_SESSION['scope']['projects'] ?? []));
        if (!empty($assigned)) {
            $ph = implode(',', array_fill(0, count($assigned), '?'));
            $pstmt = $pdo->prepare("SELECT project_id, project_name FROM projects WHERE status = 'active' AND project_id IN ($ph) ORDER BY project_name ASC");
            $pstmt->execute($assigned);
            $projects = $pstmt->fetchAll(PDO::FETCH_ASSOC);
        }
    }
}

// Fetch Suppliers, Staff and Sub-Contractors for "Paid To"
$suppliers       = $pdo->query("SELECT supplier_id, supplier_name FROM suppliers WHERE status = 'active' ORDER BY supplier_name ASC")->fetchAll(PDO::FETCH_ASSOC);
// Staff (Employee) as a payee is an HR-module concept — a tenant with HR off
// has no employees table worth offering here, and should never see the
// option at all (not just an empty list behind it).
$enable_hr       = tenantFeatureEnabled('hr');
$employees       = $enable_hr ? $pdo->query("SELECT employee_id, first_name, last_name FROM employees WHERE status = 'active' ORDER BY first_name ASC")->fetchAll(PDO::FETCH_ASSOC) : [];
$sub_contractors = $pdo->query("SELECT supplier_id, supplier_name FROM sub_contractors WHERE status = 'active' ORDER BY supplier_name ASC")->fetchAll(PDO::FETCH_ASSOC);

// Simple POS mode (expenses_simple_pos_plan.md): a simplified Add/Edit Expense
// form for a shop with no accountant — Expense Type, Account, and "Paid From"
// are hidden and auto-resolved server-side (api/account/add_expense.php,
// core/gl_accounts.php); Paid To drops Sub Contractor (project-linked, and
// Simple POS has no projects) and gains a "More" manual-payee option. Never
// touches ledger posting — see .claude/reporting-source.md.
$posSimple             = posSimpleModeEnabled();
$simpleHasActivePayees = !empty($suppliers) || !empty($employees);

// Shop (warehouse) this expense belongs to — Simple POS only. Feeds the
// Simple Mode dashboard chart's per-shop expense line (core/pos_dashboard_metrics.php).
// Same "auto-pick if only one, ask if more" pattern already used for Products.
require_once ROOT_DIR . '/core/warehouse_scope.php';
$warehouses      = warehousesForSelect($pdo);
$showShopPicker  = count($warehouses) > 1;
$onlyWarehouseId = (count($warehouses) === 1) ? (int)$warehouses[0]['warehouse_id'] : 0;

// ?paid_to_type=&paid_to_id=[&add=1] — arriving from a payee's Expenses tab
// (supplier / sub-contractor / staff). Locks the list to that payee and, with
// add=1, opens the Add modal with the payee pre-selected.
$exp_payee_type = in_array($_GET['paid_to_type'] ?? '', ['supplier', 'sub_contractor', 'staff'], true)
    ? $_GET['paid_to_type'] : '';
$exp_payee_id   = intval($_GET['paid_to_id'] ?? 0);
$exp_open_add   = !empty($_GET['add']);

// Fetch company logo and settings for print
$c_logo = getSetting('company_logo', '');
$c_name = getSetting('company_name', 'BMS');

// Build absolute logo HTML for use in JS print windows
$_proto    = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$_host     = $_SERVER['HTTP_HOST'] ?? 'localhost';
$_logo_url = !empty($c_logo) ? $_proto . '://' . $_host . '/' . ltrim($c_logo, '/') : '';
$_pv_logo_html = !empty($_logo_url)
    ? '<img src="' . htmlspecialchars($_logo_url) . '" alt="' . htmlspecialchars($c_name) . '" style="max-height:70px; width:auto; display:block; margin-bottom:4px;">'
    : '';
$_pv_logo_js = addslashes($_pv_logo_html); // JS-safe version

// ── Left-panel "Expense Types & Categories" tree ──────────────────────────
// Per-node count + total that MATCH the table when the node is clicked:
//   category = expenses mapped into its subtree;
//   type     = expenses with that type_id OR mapped into its categories;
//   uncategorised = no map row and no type. Project-scoped like the list.
$expenseTree = [];
$uncatNode   = ['count' => 0, 'amount' => 0.0];
try {
    $scopeWhereE = scopeFilterSqlNullable('project', 'e');
    $expRows = $pdo->query("SELECT e.expense_id, e.amount, COALESCE(e.type_id,0) AS type_id FROM expenses e WHERE 1=1 $scopeWhereE")->fetchAll(PDO::FETCH_ASSOC);
    $amtOf = []; $typeOf = []; $inScope = [];
    foreach ($expRows as $r) { $eid = (int)$r['expense_id']; $amtOf[$eid] = (float)$r['amount']; $typeOf[$eid] = (int)$r['type_id']; $inScope[$eid] = true; }

    $ownMap = [];   // category_id => [expense_id,...] (in-scope only)
    if ($inScope) {
        foreach ($pdo->query("SELECT expense_id, category_id FROM expense_category_map")->fetchAll(PDO::FETCH_ASSOC) as $m) {
            $eid = (int)$m['expense_id']; if (isset($inScope[$eid])) $ownMap[(int)$m['category_id']][] = $eid;
        }
    }

    $cats = $pdo->query("SELECT id, parent_id, type_id, name FROM expense_categories ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
    $catById = []; $childrenOf = [];
    foreach ($cats as $c) { $catById[(int)$c['id']] = $c; if ($c['parent_id']) $childrenOf[(int)$c['parent_id']][] = (int)$c['id']; }

    $rollSet = [];
    $computeSet = function ($cid) use (&$computeSet, &$rollSet, $ownMap, $childrenOf) {
        if (isset($rollSet[$cid])) return $rollSet[$cid];
        $set = [];
        foreach ($ownMap[$cid] ?? [] as $e) $set[$e] = true;
        foreach ($childrenOf[$cid] ?? [] as $ch) foreach ($computeSet($ch) as $e => $_) $set[$e] = true;
        return $rollSet[$cid] = $set;
    };
    $buildCat = function ($cid) use (&$buildCat, $catById, $childrenOf, $computeSet, $amtOf) {
        $set = $computeSet($cid); $amount = 0.0; foreach ($set as $e => $_) $amount += $amtOf[$e] ?? 0;
        $kids = []; foreach ($childrenOf[$cid] ?? [] as $ch) $kids[] = $buildCat($ch);
        return ['id' => $cid, 'name' => $catById[$cid]['name'], 'count' => count($set), 'amount' => round($amount, 2), 'children' => $kids];
    };

    foreach ($pdo->query("SELECT id, name FROM expense_types ORDER BY name")->fetchAll(PDO::FETCH_ASSOC) as $t) {
        $tid = (int)$t['id'];
        $roots = [];
        foreach ($cats as $c) { if ((int)$c['type_id'] === $tid && !$c['parent_id']) $roots[] = $buildCat((int)$c['id']); }
        $tset = [];
        foreach ($amtOf as $e => $a) { if (($typeOf[$e] ?? 0) === $tid) $tset[$e] = true; }
        foreach ($cats as $c) { if ((int)$c['type_id'] === $tid) foreach ($computeSet((int)$c['id']) as $e => $_) $tset[$e] = true; }
        $tamount = 0.0; foreach ($tset as $e => $_) $tamount += $amtOf[$e] ?? 0;
        $expenseTree[] = ['type_id' => $tid, 'name' => $t['name'], 'count' => count($tset), 'amount' => round($tamount, 2), 'categories' => $roots];
    }

    $mappedAny = [];
    foreach ($ownMap as $eids) foreach ($eids as $e) $mappedAny[$e] = true;
    foreach ($amtOf as $e => $a) { if (empty($mappedAny[$e]) && ($typeOf[$e] ?? 0) === 0) { $uncatNode['count']++; $uncatNode['amount'] += $a; } }
    $uncatNode['amount'] = round($uncatNode['amount'], 2);
} catch (Throwable $e) { $expenseTree = []; }

// Recursive renderer for category rows (Planning-style caret tree).
if (!function_exists('renderExpenseCatRows')) {
    function renderExpenseCatRows(array $nodes, int $typeId, int $depth, string $parentKey): string {
        $html = '';
        foreach ($nodes as $c) {
            $key = $parentKey . '-c' . $c['id'];
            $hasKids = !empty($c['children']);
            $pad = 12 + $depth * 16;
            $caret = $hasKids
                ? '<i class="bi bi-caret-right-fill exp-caret" onclick="toggleExpNode(event,\'' . $key . '\')" style="cursor:pointer;width:14px;"></i>'
                : '<span style="display:inline-block;width:14px;"></span>';
            $html .= '<div class="exp-tree-row d-flex align-items-center py-1 px-2 rounded" '
                   . 'data-key="' . $key . '" data-parent="' . $parentKey . '" data-cat="' . $c['id'] . '" data-type="' . $typeId . '" '
                   . 'role="button" onclick="pickExpNode(this, 0, ' . $c['id'] . ', ' . htmlspecialchars(json_encode($c['name']), ENT_QUOTES) . ')" '
                   . 'style="padding-left:' . $pad . 'px;">'
                   .   $caret
                   .   '<i class="bi ' . ($hasKids ? 'bi-folder' : 'bi-dot') . ' text-muted mx-1"></i>'
                   .   '<span class="flex-grow-1 small text-truncate">' . htmlspecialchars($c['name']) . '</span>'
                   .   '<span class="badge bg-light text-muted border ms-1" style="font-size:.6rem;">' . (int)$c['count'] . '</span>'
                   . '</div>';
            if ($hasKids) {
                $html .= '<div class="exp-children" data-childof="' . $key . '" style="display:none;">'
                       . renderExpenseCatRows($c['children'], $typeId, $depth + 1, $key)
                       . '</div>';
            }
        }
        return $html;
    }
}
?>

<div class="container-fluid py-4 px-4">
    <!-- Print Header -->
    <div class="d-none d-print-block text-center mb-4" id="printHeader">
        <?php if(!empty($c_logo)): ?>
            <div class="mb-3">
                <img src="<?= htmlspecialchars('../../../' . $c_logo) ?>" alt="<?= htmlspecialchars(t('Logo')) ?>" style="max-height: 80px; width: auto;">
            </div>
        <?php endif; ?>
        <h1 style="color: #0d6efd; font-weight: 800; text-transform: uppercase; margin: 0; font-size: 24pt;"><?= htmlspecialchars($c_name) ?></h1>
        <h2 style="color: #000; font-weight: 600; text-transform: uppercase; margin: 5px 0; font-size: 16pt; letter-spacing: 2px;"><?= t('Expense Management Report') ?></h2>
        <p style="color: #6c757d; margin: 0; font-size: 10pt;"><?= t('Generated on:') ?> <?= date('F j, Y, g:i a') ?></p>
        <div style="border-bottom: 3px solid #0d6efd; margin-top: 10px; margin-bottom: 20px;"></div>
    </div>

    <!-- Page Header -->
    <div class="row mb-4 d-print-none">
        <div class="col-12">
            <div class="card shadow-sm border-0 bg-white">
                <div class="card-body p-4 exp-head-body">
                    <div class="d-flex justify-content-between align-items-center gap-2">
                        <div class="min-w-0">
                            <h2 class="mb-1 fw-bold text-primary exp-page-title"><i class="bi bi-cash-coin"></i> <?= t('Expenses Management') ?></h2>
                            <p class="mb-0 text-muted exp-page-sub"><?= t('Track and manage all expenses') ?></p>
                        </div>
                        <div class="d-flex gap-2 flex-wrap justify-content-end exp-head-actions">
                            <?php if (!$posSimple): ?>
                            <a href="<?= getUrl('expense_types') ?>" class="btn btn-primary">
                                <i class="bi bi-diagram-3-fill"></i> <?= t('Expense Types & Categories') ?>
                            </a>
                            <?php endif; ?>
                            <?php if (canCreate('expenses')): ?>
                            <?php
                            // restaurant_plan.md Phase 5 — restaurant shops record ingredient purchases
                            // (Cost of Sales) here too. Never shown when the restaurant module is off.
                            require_once ROOT_DIR . '/core/restaurant_scope.php';
                            if (restaurantModuleOn($pdo)): ?>
                            <button type="button" class="btn btn-outline-primary" onclick="rbiOpen()">
                                <i class="bi bi-basket"></i> <?= t('Buy Ingredients') ?>
                            </button>
                            <?php endif; ?>
                            <button type="button" class="btn btn-primary text-nowrap" data-bs-toggle="modal" data-bs-target="#addExpenseModal">
                                <i class="bi bi-plus-circle"></i> <?= t('Add New Expense') ?>
                            </button>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>


    <script>
        function resizeTextToFit() {
            const elements = document.querySelectorAll('.custom-stat-card h4.auto-resize');
            elements.forEach(el => {
                let size = 1.3; // Starting size
                el.style.fontSize = size + 'rem';
                const container = el.closest('.overflow-hidden');
                if (container) {
                    const containerWidth = container.clientWidth;
                    while (el.scrollWidth > containerWidth && size > 0.7) {
                        size -= 0.05;
                        el.style.fontSize = size + 'rem';
                    }
                }
            });
        }
        window.addEventListener('load', resizeTextToFit);
        window.addEventListener('resize', resizeTextToFit);
    </script>

    <!-- Summary Cards -->
    <div class="row mb-4" id="print-stats-cards">
        <div class="col-6 col-md-3 mb-3">
            <div class="card custom-stat-card h-100 shadow-sm border-0">
                <div class="card-body py-2 px-3">
                    <div class="d-flex align-items-center h-100 overflow-hidden">
                        <div class="stat-icon-circle me-3 d-none d-sm-flex">
                            <i class="bi bi-cash-stack"></i>
                        </div>
                        <div class="overflow-hidden flex-grow-1">
                            <p class="small mb-0 opacity-75 text-uppercase text-nowrap overflow-hidden" style="text-overflow: ellipsis; font-size: 0.65rem;"><?= t('TOTAL EXPENSES') ?></p>
                            <h4 class="mb-0 fw-bold auto-resize text-nowrap" id="stat-total-expenses" style="font-size: 1.1rem;">0.00</h4>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-6 col-md-3 mb-3">
            <div class="card custom-stat-card h-100 shadow-sm border-0">
                <div class="card-body py-2 px-3">
                    <div class="d-flex align-items-center h-100 overflow-hidden">
                        <div class="stat-icon-circle me-3 d-none d-sm-flex">
                            <i class="bi bi-calendar-month"></i>
                        </div>
                        <div class="overflow-hidden flex-grow-1">
                            <p class="small mb-0 opacity-75 text-uppercase text-nowrap overflow-hidden" style="text-overflow: ellipsis; font-size: 0.65rem;"><?= t('THIS MONTH') ?></p>
                            <h4 class="mb-0 fw-bold auto-resize text-nowrap" id="stat-month-total" style="font-size: 1.1rem;">0.00</h4>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-6 col-md-3 mb-3">
            <div class="card custom-stat-card h-100 shadow-sm border-0">
                <div class="card-body py-2 px-3">
                    <div class="d-flex align-items-center h-100 overflow-hidden">
                        <div class="stat-icon-circle me-3 d-none d-sm-flex">
                            <i class="bi bi-calendar-event"></i>
                        </div>
                        <div class="overflow-hidden flex-grow-1">
                            <p class="small mb-0 opacity-75 text-uppercase text-nowrap overflow-hidden" style="text-overflow: ellipsis; font-size: 0.65rem;"><?= t('THIS YEAR') ?></p>
                            <h4 class="mb-0 fw-bold auto-resize text-nowrap" id="stat-year-total" style="font-size: 1.1rem;">0.00</h4>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-6 col-md-3 mb-3">
            <div class="card custom-stat-card h-100 shadow-sm border-0">
                <div class="card-body py-2 px-3">
                    <div class="d-flex align-items-center h-100 overflow-hidden">
                        <div class="stat-icon-circle me-3 d-none d-sm-flex">
                            <i class="bi bi-receipt"></i>
                        </div>
                        <div class="overflow-hidden flex-grow-1">
                            <p class="small mb-0 opacity-75 text-uppercase text-nowrap overflow-hidden" style="text-overflow: ellipsis; font-size: 0.65rem;"><?= t('RECORDS') ?></p>
                            <h4 class="mb-0 fw-bold auto-resize text-nowrap" id="stat-total-records" style="font-size: 1.1rem;">0</h4>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="row g-3">
    <?php if (!$posSimple): ?>
    <!-- LEFT: Expense Types & Categories tree (click a Type → its expenses; a Category → only that one) -->
    <div class="col-lg-3">
        <div class="card border-0 shadow-sm" style="position:sticky; top:12px;">
            <div class="card-header bg-light d-flex justify-content-between align-items-center py-2">
                <span class="fw-bold small text-uppercase text-muted"><i class="bi bi-diagram-3-fill me-1"></i><?= t('Types & Categories') ?></span>
                <div class="btn-group btn-group-sm">
                    <button type="button" class="btn btn-outline-secondary border-0 px-1" title="<?= t('Expand all') ?>" onclick="expAllNodes(true)"><i class="bi bi-arrows-expand"></i></button>
                    <button type="button" class="btn btn-outline-secondary border-0 px-1" title="<?= t('Collapse all') ?>" onclick="expAllNodes(false)"><i class="bi bi-arrows-collapse"></i></button>
                </div>
            </div>
            <div class="card-body p-2" id="expTreePanel" style="max-height:72vh; overflow-y:auto;">
                <div class="exp-tree-row exp-active d-flex align-items-center py-1 px-2 rounded" data-key="all" role="button" onclick="pickExpNode(this,0,0,<?= htmlspecialchars(json_encode(t('All Expenses')), ENT_QUOTES) ?>)">
                    <span style="display:inline-block;width:14px;"></span>
                    <i class="bi bi-list-ul text-primary mx-1"></i>
                    <span class="flex-grow-1 small fw-bold"><?= t('All Expenses') ?></span>
                </div>
                <?php foreach ($expenseTree as $t): $tkey = 't' . $t['type_id']; $hasCats = !empty($t['categories']); ?>
                <div class="exp-tree-row d-flex align-items-center py-1 px-2 rounded mt-1" data-key="<?= $tkey ?>" data-type="<?= $t['type_id'] ?>" role="button"
                     onclick="pickExpNode(this, <?= $t['type_id'] ?>, 0, <?= htmlspecialchars(json_encode($t['name']), ENT_QUOTES) ?>)" style="padding-left:6px;">
                    <?php if ($hasCats): ?><i class="bi bi-caret-right-fill exp-caret text-secondary" onclick="toggleExpNode(event,'<?= $tkey ?>')" style="cursor:pointer;width:14px;"></i><?php else: ?><span style="display:inline-block;width:14px;"></span><?php endif; ?>
                    <i class="bi bi-folder2-open text-warning mx-1"></i>
                    <span class="flex-grow-1 small fw-bold text-truncate"><?= htmlspecialchars($t['name']) ?></span>
                    <span class="badge bg-primary-subtle text-primary border border-primary-subtle ms-1" style="font-size:.6rem;"><?= (int)$t['count'] ?></span>
                </div>
                <?php if ($hasCats): ?>
                <div class="exp-children" data-childof="<?= $tkey ?>" style="display:none;">
                    <?= renderExpenseCatRows($t['categories'], (int)$t['type_id'], 1, $tkey) ?>
                </div>
                <?php endif; ?>
                <?php endforeach; ?>
                <?php if ($uncatNode['count'] > 0): ?>
                <div class="exp-tree-row d-flex align-items-center py-1 px-2 rounded mt-1" data-key="uncat" data-uncat="1" role="button" onclick="pickExpNode(this,0,0,<?= htmlspecialchars(json_encode(t('Uncategorised')), ENT_QUOTES) ?>,true)" style="padding-left:6px;">
                    <span style="display:inline-block;width:14px;"></span>
                    <i class="bi bi-question-circle text-secondary mx-1"></i>
                    <span class="flex-grow-1 small text-truncate text-muted"><?= t('Uncategorised') ?></span>
                    <span class="badge bg-light text-muted border ms-1" style="font-size:.6rem;"><?= (int)$uncatNode['count'] ?></span>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- RIGHT: filters + table -->
    <div class="<?= $posSimple ? 'col-lg-12' : 'col-lg-9' ?>">
    <!-- Filters Card -->
    <div class="card mb-4 exp-filter-card">
        <div class="card-header bg-light">
            <h6 class="mb-0"><i class="bi bi-funnel"></i> <?= t('Filters & Search') ?></h6>
        </div>
        <div class="card-body">
            <div class="row g-3">
                <?php if (!$posSimple): ?>
                <div class="col-md-3">
                    <label class="form-label"><?= t('Expense Account') ?></label>
                    <select class="form-select select2-static" id="categoryFilter" style="width: 100%;">
                        <option value=""><?= t('All Accounts') ?></option>
                        <?php foreach ($expense_accounts as $acc): ?>
                            <option value="<?= $acc['account_id'] ?>"><?= htmlspecialchars(($acc['account_code'] ? $acc['account_code'] . ' — ' : '') . $acc['account_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php endif; ?>
                <div class="col-12 <?= $posSimple ? 'col-md-4' : 'col-md-3' ?>">
                    <label class="form-label"><?= t('Status') ?></label>
                    <?php
                    // Deep-link support (e.g. dashboard.php's pending-expenses
                    // notice links here with ?status=pending) — pre-select the
                    // dropdown so the first AJAX call (filters_js reads this
                    // field's .val() at init) already arrives pre-filtered.
                    $exp_status_qs = $_GET['status'] ?? '';
                    $exp_valid_statuses = ['pending', 'reviewed', 'approved', 'rejected', 'paid'];
                    if (!in_array($exp_status_qs, $exp_valid_statuses, true)) $exp_status_qs = '';
                    ?>
                    <select class="form-select" id="statusFilter">
                        <option value="" <?= $exp_status_qs === '' ? 'selected' : '' ?>><?= t('All Status') ?></option>
                        <option value="pending" <?= $exp_status_qs === 'pending' ? 'selected' : '' ?>><?= t('Pending') ?></option>
                        <option value="reviewed" <?= $exp_status_qs === 'reviewed' ? 'selected' : '' ?>><?= t('Reviewed') ?></option>
                        <option value="approved" <?= $exp_status_qs === 'approved' ? 'selected' : '' ?>><?= t('Approved') ?></option>
                        <option value="rejected" <?= $exp_status_qs === 'rejected' ? 'selected' : '' ?>><?= t('Rejected') ?></option>
                        <option value="paid" <?= $exp_status_qs === 'paid' ? 'selected' : '' ?>><?= t('Paid') ?></option>
                    </select>
                </div>
                <?php
                // Deep-link support (dashboard.php's "Monthly Expenses" card
                // links here with ?date_from=&date_to=) — strictly validated
                // as real Y-m-d dates (not just escaped) before ever reaching
                // an HTML attribute, same discipline as $exp_status_qs above.
                $exp_valid_ymd = function ($v) {
                    if (!is_string($v) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) return '';
                    [$y, $m, $d] = array_map('intval', explode('-', $v));
                    return checkdate($m, $d, $y) ? $v : '';
                };
                $exp_date_from_qs = $exp_valid_ymd($_GET['date_from'] ?? '');
                $exp_date_to_qs   = $exp_valid_ymd($_GET['date_to'] ?? '');
                ?>
                <div class="col-6 <?= $posSimple ? 'col-md-4' : 'col-md-3' ?>">
                    <label class="form-label"><?= t('Date From') ?></label>
                    <input type="date" class="form-control" id="dateFromFilter" value="<?= htmlspecialchars($exp_date_from_qs) ?>">
                </div>
                <div class="col-6 <?= $posSimple ? 'col-md-4' : 'col-md-3' ?>">
                    <label class="form-label"><?= t('Date To') ?></label>
                    <input type="date" class="form-control" id="dateToFilter" value="<?= htmlspecialchars($exp_date_to_qs) ?>">
                </div>
                <div class="col-md-12 d-flex justify-content-end gap-2 exp-filter-actions">
                    <button type="button" class="btn btn-primary" onclick="applyFilters()">
                        <i class="bi bi-filter"></i> <?= t('Apply Filters') ?>
                    </button>
                    <button type="button" class="btn btn-outline-secondary" onclick="clearFilters()">
                        <i class="bi bi-arrow-clockwise"></i> <?= t('Clear') ?>
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- Actions Bar -->
    <div class="d-flex align-items-center gap-2 mb-4 flex-nowrap overflow-x-auto pb-2 pb-md-0" style="scrollbar-width: none; -ms-overflow-style: none;">
        <style>
            .compact-action-bar::-webkit-scrollbar { display: none; }
            .btn-action-compact {
                background: #fff !important;
                color: #444 !important;
                border: 1px solid #dee2e6 !important;
                padding: 0.4rem 0.6rem !important;
                font-size: 0.75rem !important;
                height: 32px !important;
                display: flex !important;
                align-items: center !important;
                white-space: nowrap !important;
                box-shadow: 0 0.125rem 0.25rem rgba(0, 0, 0, 0.075) !important;
                min-width: 60px;
                justify-content: center;
            }
            .btn-action-compact:hover { background: #f8f9fa !important; }
            .action-label-compact {
                font-size: 0.7rem !important;
                color: #6c757d !important;
                white-space: nowrap !important;
            }
            .search-input-compact {
                height: 32px !important;
                font-size: 0.8rem !important;
                min-width: 150px !important;
            }
        </style>
        
        <div class="d-flex align-items-center gap-1 flex-nowrap">
            <button type="button" class="btn btn-action-compact" onclick="copyTable()">
                <i class="bi bi-clipboard text-info me-1"></i> <?= t('Copy') ?>
            </button>
            <button type="button" class="btn btn-action-compact" onclick="exportExpenses()">
                <i class="bi bi-file-earmark-spreadsheet text-success me-1"></i> CSV
            </button>
            <button type="button" class="btn btn-action-compact" onclick="printTable()">
                <i class="bi bi-printer text-primary me-1"></i> <?= t('Print') ?>
            </button>
        </div>

        <div class="d-flex align-items-center bg-white px-2 rounded border shadow-sm" style="height: 32px;">
            <span class="action-label-compact me-2"><?= t('Show:') ?></span>
            <select class="form-select form-select-sm border-0 fw-bold p-0" style="width: 45px; font-size: 0.8rem; background: transparent; box-shadow: none;" onchange="$('#expensesTable').DataTable().page.len(this.value).draw();">
                <option value="10">10</option>
                <option value="25" selected>25</option>
                <option value="50">50</option>
                <option value="100">100</option>
                <option value="-1"><?= t('All') ?></option>
            </select>
        </div>

        <div class="input-group input-group-sm shadow-sm" style="max-width: 250px;">
            <span class="input-group-text bg-white border-end-0"><i class="bi bi-search text-muted" style="font-size: 0.8rem;"></i></span>
            <input type="text" class="form-control border-start-0 search-input-compact" placeholder="<?= t('Search...') ?>" onkeyup="$('#expensesTable').DataTable().search(this.value).draw();">
        </div>

        <div class="ms-auto d-none d-lg-block">
            <span class="badge bg-success-soft text-success border border-success px-2 py-1 rounded-pill" id="stat-total-records-badge" style="font-size: 0.7rem;">
                <i class="bi bi-check-circle-fill me-1"></i> 0 <?= t('records') ?>
            </span>
        </div>
    </div>

    <!-- Expenses Table Card -->
    <div class="card border-0 shadow-sm">
        <div class="card-header bg-white py-3 border-bottom">
            <h5 class="mb-0 fw-bold"><?= t('Expense Records') ?></h5>
        </div>
        <div class="card-body">
            <div id="form-message" class="mb-3"></div>
            
            <?php
            // Shared Expenses table — same code path as the Expenses tab in
            // supplier_details. This page's filters (category tree, status,
            // dates) feed it through filters_js; the stat cards through on_stats.
            $tbl = [
                'id'           => 'expensesTable',
                // No page-owned card list: the global mobile cards (bms-mobile-cards.js)
                // render the phone view, so it is not listed twice.
                'card'         => null,
                'actions_dropdown' => true,
                'page_length'  => 25,
                // Simple POS doesn't use Expense Categories at all.
                'hide'         => $posSimple ? ['categories'] : [],
                // Set only when arriving from a payee's Expenses tab
                'paid_to_type' => $exp_payee_type,
                'paid_to_id'   => $exp_payee_id,
                'on_stats'    => 'function (json) {
                    const recCount = (json.filteredCount != null) ? json.filteredCount : json.recordsTotal;
                    $("#stat-total-expenses").text(formatCurrency(json.totalExpenses));
                    $("#stat-month-total").text(formatCurrency(json.monthTotal));
                    $("#stat-year-total").text(formatCurrency(json.yearTotal));
                    $("#stat-total-records").text(recCount);
                    $("#stat-total-records-badge").text(recCount + " records");
                    setTimeout(resizeTextToFit, 10);
                }',
                'filters_js'  => 'function () {
                    return {
                        expense_account_id:   $("#categoryFilter").val(),
                        status:               $("#statusFilter").val(),
                        date_from:            $("#dateFromFilter").val(),
                        date_to:              $("#dateToFilter").val(),
                        filter_type_id:       window.expFilterType || 0,
                        filter_category_id:   window.expFilterCat || 0,
                        filter_uncategorised: window.expFilterUncat ? 1 : 0
                    };
                }',
            ];
            include ROOT_DIR . '/includes/tables/expenses_table.php';
            ?>
        </div>
    </div>
    </div><!-- /col-lg-9 -->
    </div><!-- /row -->
</div>

<!-- Add/Edit Expense Modal -->
<div class="modal fade" id="addExpenseModal" tabindex="-1" aria-hidden="true" data-bs-backdrop="static" data-bs-keyboard="false" data-bs-focus="false">
    <div class="modal-dialog modal-lg">
        <div class="modal-content border-0 shadow">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title" id="addExpenseModalLabel">
                    <i class="bi bi-plus-circle"></i> <?= t('Add New Expense') ?>
                </h5>
                <button type="button" class="btn-close btn-close-white" aria-label="<?= t('Close') ?>" onclick="closeAddExpenseModal()"></button>
            </div>
            <form id="addExpenseForm">
                <div class="modal-body p-4">
                    <div id="add-expense-message" class="mb-3"></div>

                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label small fw-bold"><?= t('Expense Date') ?> <span class="text-danger">*</span></label>
                            <input type="date" class="form-control" name="expense_date" value="<?= date('Y-m-d') ?>" required>
                        </div>

                        <?php if ($posSimple): ?>
                        <div class="col-md-6">
                            <label class="form-label small fw-bold"><?= wLabel('Warehouse', 'Shop') ?></label>
                            <?php if ($showShopPicker): ?>
                            <select class="form-select select2-static" name="warehouse_id">
                                <option value=""><?= wLabel('Select Warehouse', 'Select Shop') ?></option>
                                <?php foreach ($warehouses as $warehouse): ?>
                                    <option value="<?= (int)$warehouse['warehouse_id'] ?>"><?= caseFormat($warehouse['warehouse_name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <?php else: ?>
                            <input type="hidden" name="warehouse_id" value="<?= $onlyWarehouseId ?>">
                            <div class="form-control-plaintext text-muted small">
                                <?= !empty($warehouses[0]['warehouse_name']) ? caseFormat($warehouses[0]['warehouse_name']) : t('—') ?>
                            </div>
                            <?php endif; ?>
                        </div>
                        <?php endif; ?>

                        <?php if (!$posSimple): ?>
                        <div class="col-md-6">
                            <div class="d-flex justify-content-between align-items-center">
                                <label class="form-label small fw-bold mb-0"><?= t('Expense Type') ?> <span class="text-danger">*</span></label>
                                <a href="<?= getUrl('expense_types') ?>" target="_blank" class="small text-decoration-none" title="<?= t('Open the Expense Types & Categories page in a new tab') ?>">
                                    <i class="bi bi-gear-wide-connected me-1"></i><?= t('Manage types & categories') ?>
                                </a>
                            </div>
                            <select class="form-select expense-type-sel mt-1" name="expense_type" id="ex_type_id" required>
                                <option value=""><?= t('Select Type') ?></option>
                            </select>
                        </div>

                        <div class="col-md-12 add-expense-category-block" style="display:none;">
                            <label class="form-label small fw-bold text-primary">
                                <i class="bi bi-tags-fill me-1"></i> <?= t('Expense Category') ?> <span class="text-danger">*</span>
                            </label>
                            <div id="category_cascade_container">
                                <!-- Cascade dropdowns injected here -->
                            </div>
                            <input type="hidden" name="category_id" id="selected_category_id" value="">
                        </div>
                        <?php endif; ?>

                        <div class="col-md-6">
                            <label class="form-label small fw-bold"><?= t('Paid to') ?></label>
                            <?php if ($posSimple && !$simpleHasActivePayees): ?>
                                <input type="hidden" name="paid_to_type" id="paid_to_type" value="other">
                                <div class="form-text text-muted mb-1"><?= t('No active Supplier or Staff yet — enter who this was paid to below.') ?></div>
                            <?php elseif ($posSimple): ?>
                                <select class="form-select select2-static" name="paid_to_type" id="paid_to_type">
                                    <option value="supplier" selected><?= t('Supplier') ?></option>
                                    <?php if ($enable_hr): ?><option value="staff"><?= t('Staff (Employee)') ?></option><?php endif; ?>
                                    <option value="other"><?= t('More…') ?></option>
                                </select>
                            <?php else: ?>
                                <select class="form-select select2-static" name="paid_to_type" id="paid_to_type">
                                    <option value=""><?= t('Select Type') ?></option>
                                    <option value="supplier"><?= t('Supplier') ?></option>
                                    <?php if ($enable_hr): ?><option value="staff"><?= t('Staff (Employee)') ?></option><?php endif; ?>
                                    <option value="sub_contractor"><?= t('Sub Contractor') ?></option>
                                </select>
                            <?php endif; ?>
                        </div>
                        <div class="col-md-6 d-none" id="paid_to_id_block">
                            <label class="form-label small fw-bold" id="paid_to_id_label"><?= t('Payee') ?></label>
                            <select class="form-select" name="paid_to_id" id="paid_to_id_select">
                                <option value=""><?= t('Select...') ?></option>
                            </select>
                        </div>
                        <?php if ($posSimple): ?>
                        <div class="col-md-6<?= !$simpleHasActivePayees ? '' : ' d-none' ?>" id="paid_to_manual_block">
                            <label class="form-label small fw-bold"><?= t('Pay to whom (e.g. Bodaboda)') ?> <span class="text-danger">*</span></label>
                            <input type="text" class="form-control mb-2" name="payee_manual_role" id="payee_manual_role" placeholder="<?= t('e.g. Bodaboda, Mjengo, Fundi') ?>">
                            <label class="form-label small fw-bold"><?= t('Name') ?> <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" name="payee_manual_name" id="payee_manual_name" placeholder="<?= t('Full name') ?>">
                        </div>
                        <?php endif; ?>
                        <div class="col-md-6">
                            <label class="form-label small fw-bold"><?= t('Amount') ?> <span class="text-danger">*</span></label>
                            <input type="number" class="form-control" name="amount" id="expense_amount" step="0.01" min="0" required placeholder="0.00">
                        </div>
                        <?php if (!$posSimple): ?>
                        <div class="col-md-6">
                            <label class="form-label small fw-bold"><?= t('Paid From') ?> <span class="text-danger">*</span></label>
                            <select class="form-select select2-static" name="bank_account_id" id="expense_bank_account_id" required>
                                <option value=""><?= t('Select account…') ?></option>
                                <?php foreach ($bank_accounts as $acc): ?>
                                    <option value="<?= $acc['account_id'] ?>"><?= htmlspecialchars((!empty($acc['account_code']) ? $acc['account_code'] . ' — ' : '') . $acc['account_name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <div class="form-text text-muted"><?= t('The cash/bank account the money is paid from.') ?></div>
                        </div>
                        <?php endif; ?>
                        <?php if ($enable_projects == '1'): ?>
                        <div class="col-md-6" id="project_field_block">
                            <label class="form-label small fw-bold"><?= t('Project') ?></label>
                            <select class="form-select select2-static" name="project_id">
                                <option value=""><?= t('Select Project') ?></option>
                                <?php foreach ($projects as $proj): ?>
                                    <option value="<?= $proj['project_id'] ?>"><?= htmlspecialchars($proj['project_name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <?php endif; ?>
                        <!-- Description / Context -->
                        <div class="col-12">
                            <div class="d-flex justify-content-between align-items-center">
                                <label class="form-label small fw-bold mb-0"><?= t('Description') ?> <span class="text-danger">*</span></label>
                                <?php require_once __DIR__ . '/../../../app/includes/ai_generate.php'; echo aiButton('expense_description_ai', 'expense_description'); ?>
                            </div>
                            <textarea class="form-control" id="expense_description_ai" name="description" rows="3" required placeholder="<?= t('Explain why this expense happened (e.g. Fuel for Truck T102-ABC)') ?>"></textarea>
                        </div>
                        <?php if (!$posSimple): ?>
                        <div class="col-12">
                            <label class="form-label small fw-bold"><?= t('Notes') ?></label>
                            <textarea class="form-control" name="notes" rows="2" placeholder="<?= t('Additional details...') ?>"></textarea>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="modal-footer bg-light border-0">
                    <button type="button" class="btn btn-secondary btn-sm" onclick="closeAddExpenseModal()"><?= t('Cancel') ?></button>
                    <button type="submit" class="btn btn-primary btn-sm px-4">
                        <i class="bi bi-check-circle"></i> <span id="btnText"><?= t('Save Expense') ?></span>
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Scripts Section -->
<!-- DataTables CSS/JS -->
<link rel="stylesheet" href="/assets/css/dataTables.bootstrap5.min.css">
<link rel="stylesheet" href="/assets/css/responsive.bootstrap5.min.css">
<link rel="stylesheet" href="/assets/css/buttons.bootstrap5.min.css">

<script src="/assets/js/jquery.dataTables.min.js"></script>
<script src="/assets/js/dataTables.bootstrap5.min.js"></script>
<script src="/assets/js/dataTables.responsive.min.js"></script>
<script src="/assets/js/responsive.bootstrap5.min.js"></script>

<!-- DataTables Buttons -->
<script src="/assets/js/dataTables.buttons.min.js"></script>
<script src="/assets/js/buttons.bootstrap5.min.js"></script>
<script src="/assets/js/jszip.min.js"></script>
<script src="/assets/js/buttons.html5.min.js"></script>
<script src="/assets/js/buttons.print.min.js"></script>

<!-- Select2 -->
<link href="/assets/css/select2.min.css" rel="stylesheet" />
<link href="/assets/css/select2-bootstrap-5-theme.min.css" rel="stylesheet" />
<script src="/assets/js/select2.min.js"></script>

<script>
// Simple POS mode (expenses_simple_pos_plan.md) — top-level so every
// $(document).ready() block and function in this file can see it.
const EXP_SIMPLE_POS = <?= json_encode($posSimple) ?>;

// JS-side translated strings — t() only runs in PHP, so anything this page's
// JS renders (Swal dialogs, dynamic labels, reset states) needs its own copy
// resolved server-side once, up front. Keys map 1:1 to lang/*.php entries.
const EXP_I18N = {
    addNewExpense:     <?= json_encode(t('Add New Expense')) ?>,
    editExpense:       <?= json_encode(t('Edit Expense')) ?>,
    saveExpense:       <?= json_encode(t('Save Expense')) ?>,
    updateExpense:     <?= json_encode(t('Update Expense')) ?>,
    success:           <?= json_encode(t('Success!')) ?>,
    ok:                <?= json_encode(t('OK')) ?>,
    error:             <?= json_encode(t('Error')) ?>,
    serverErrorOccurred: <?= json_encode(t('Server error occurred')) ?>,
    copied:            <?= json_encode(t('Copied!')) ?>,
    tableCopied:       <?= json_encode(t('Table copied to clipboard')) ?>,
    failedToCopyTable: <?= json_encode(t('Failed to copy table')) ?>,
    selectEllipsis:    <?= json_encode(t('Select...')) ?>,
    selectType:        <?= json_encode(t('Select Type')) ?>,
    otherAddNew:       <?= json_encode(t('Other (add new…)')) ?>,
    payee:             <?= json_encode(t('Payee')) ?>,
    staffMember:       <?= json_encode(t('Staff Member')) ?>,
    newExpenseType:    <?= json_encode(t('New Expense Type')) ?>,
    typeName:          <?= json_encode(t('Type name')) ?>,
    add:               <?= json_encode(t('Add')) ?>,
    couldNotAddType:   <?= json_encode(t('Could not add type.')) ?>,
    couldNotAddCategory: <?= json_encode(t('Could not add category.')) ?>,
    couldNotLoadData:  <?= json_encode(t('Could not load data.')) ?>,
    deleteConfirmTitle:<?= json_encode(t('Delete?')) ?>,
    deleteConfirmText: <?= json_encode(t('This action cannot be undone.')) ?>,
    yesDelete:         <?= json_encode(t('Yes, Delete')) ?>,
    deleted:           <?= json_encode(t('Deleted!')) ?>,
    selectCategory:    <?= json_encode(t('Select Category')) ?>,
    selectSubCategory: <?= json_encode(t('Select Sub-category')) ?>,
    typeNamePlaceholder: <?= json_encode(t('e.g. Utilities')) ?>,
    pleaseEnterName:   <?= json_encode(t('Please enter a name.')) ?>,
    expenseTypeAdded:  <?= json_encode(t('Expense type added.')) ?>,
    newSubCategory:    <?= json_encode(t('New Sub-category')) ?>,
    newCategory:       <?= json_encode(t('New Category')) ?>,
    subCategoryName:   <?= json_encode(t('Sub-category name')) ?>,
    categoryName:      <?= json_encode(t('Category name')) ?>,
    subCategoryAdded:  <?= json_encode(t('Sub-category added.')) ?>,
    categoryAdded:     <?= json_encode(t('Category added.')) ?>,
    itemDescription:   <?= json_encode(t('Item description')) ?>,
    egLitres:          <?= json_encode(t('e.g. Litres')) ?>,
};

$(document).ready(function() {
    // Log page view
    logReportAction('Viewed Expenses List', 'User viewed the expenses management list');

    const userPermissions = {
        canEdit: <?= canEdit('expenses') ? 'true' : 'false' ?>,
        canDelete: <?= canDelete('expenses') ? 'true' : 'false' ?>
    };

    const suppliersData      = <?= json_encode(array_map(fn($s) => ['id' => $s['supplier_id'], 'name' => applyCaseMode($s['supplier_name'])], $suppliers)) ?>;
    const staffData          = <?= json_encode(array_map(fn($e) => ['id' => $e['employee_id'], 'name' => applyCaseMode(trim($e['first_name'] . ' ' . $e['last_name']))], $employees)) ?>;
    const subContractorsData = <?= json_encode(array_map(fn($s) => ['id' => $s['supplier_id'], 'name' => applyCaseMode($s['supplier_name'])], $sub_contractors)) ?>;

    // Initialize Select2 Static
    function initSelect2() {
        $('.select2-static').each(function() {
            const $this = $(this);
            const isFilter = $this.attr('id') === 'categoryFilter';
            
            $this.select2({
                theme: 'bootstrap-5',
                dropdownParent: isFilter ? null : $('#addExpenseModal'),
                placeholder: EXP_I18N.selectEllipsis,
                allowClear: true,
                width: '100%'
            });
        });
    }
    initSelect2();

    // Simple POS — Supplier is the default Paid To, so populate its payee list
    // up front. A later deep link or editExpense() call (both below) overrides
    // this synchronously before the modal is ever shown.
    if (EXP_SIMPLE_POS && $('#paid_to_type').is('select')) {
        $('#paid_to_type').trigger('change');
    }

    // Deep links from a payee's Expenses tab (supplier / sub-contractor / staff).
    <?php $exp_edit_id = intval($_GET['edit'] ?? 0); ?>
    const EXP_PAYEE_TYPE = <?= json_encode($exp_payee_type) ?>;
    const EXP_PAYEE_ID   = <?= (int) $exp_payee_id ?>;
    bmsCleanQuery(['edit', 'add']);   // already read above; a refresh must not reopen the form

    if (<?= $exp_edit_id ?> > 0) {
        // The tab has no edit modal of its own, so it hands the record back here.
        editExpense(<?= $exp_edit_id ?>);
    } else if (<?= $exp_open_add ? 'true' : 'false' ?>) {
        // Open the Add modal with the payee already chosen. paid_to_type drives
        // which payee list loads, so set it first and let its change handler run.
        $('#addExpenseModal').one('shown.bs.modal', function () {
            if (EXP_PAYEE_TYPE) {
                $('#paid_to_type').val(EXP_PAYEE_TYPE).trigger('change');
                if (EXP_PAYEE_ID > 0) {
                    $('#paid_to_id_select').val(String(EXP_PAYEE_ID)).trigger('change');
                }
            }
        });
        new bootstrap.Modal(document.getElementById('addExpenseModal')).show();
    }


    // Export / print buttons stay on this page — they carry its company header
    // and the printed-by line. Attached to the shared table after init.
    new $.fn.dataTable.Buttons(BMSExpensesTable.dt('expensesTable'), {
        buttons: [
            {
                extend: 'copy',
                className: 'd-none',
                exportOptions: { 
                    columns: ':not(:last-child)',
                    format: {
                        body: function (data, row, column, node) {
                            // Strip HTML and keep clean text for Export
                            return node.innerText || node.textContent;
                        }
                    }
                }
            },
            {
                extend: 'print',
                className: 'd-none',
                title: '',
                messageTop: `<div class="text-center mb-4">
                        <?php if(!empty($c_logo)): ?>
                            <div class="mb-3">
                                <img src="<?= htmlspecialchars('../../../' . $c_logo) ?>" alt="Logo" style="max-height: 80px; width: auto;">
                            </div>
                        <?php endif; ?>
                        <h1 style="color: #0d6efd; font-weight: 800; text-transform: uppercase; margin: 0; font-size: 24pt;"><?= htmlspecialchars($c_name) ?></h1>
                        <h2 style="color: #495057; font-weight: 600; text-transform: uppercase; margin: 5px 0; font-size: 16pt; letter-spacing: 2px;"><?= t('Expense Management Report') ?></h2>
                        <p style="color: #6c757d; margin: 0; font-size: 10pt;"><?= t('Generated on:') ?> ${new Date().toLocaleString()}</p>
                        <div style="border-bottom: 3px solid #0d6efd; margin-top: 10px; margin-bottom: 20px;"></div>
                    </div>`,
                exportOptions: { 
                    columns: ':not(:last-child)',
                    format: {
                        body: function (data, row, column, node) {
                            return node.innerText || node.textContent;
                        }
                    }
                },
                customize: function (win) {
                    $(win.document.body).css('font-size', '10pt').css('padding', '20px');
                    $(win.document.body).find('table')
                        .addClass('compact')
                        .css('font-size', 'inherit')
                        .css('border', '1px solid #dee2e6');
                    
                    // Style Header
                    $(win.document.body).find('thead th').css({
                        'background-color': '#fff',
                        'color': '#000',
                        'font-weight': 'bold',
                        'padding': '12px',
                        'border': '1px solid #333'
                    });

                    // Style Body Cells (extend lines down)
                    $(win.document.body).find('tbody td').css({
                        'border': '1px solid #333',
                        'padding': '8px'
                    });

                    // Add alternating row colors
                    $(win.document.body).find('tbody tr:odd').css('background-color', '#f8f9fa');

                    // Rebuild stats cards for print: label on top, value below — no overflow/clipping
                    var labels = [<?= json_encode(t('TOTAL EXPENSES')) ?>, <?= json_encode(t('THIS MONTH')) ?>, <?= json_encode(t('THIS YEAR')) ?>, <?= json_encode(t('RECORDS')) ?>];
                    var ids    = ['stat-total-expenses', 'stat-month-total', 'stat-year-total', 'stat-total-records'];
                    var printCardsHtml = '<div style="display:flex; flex-direction:row; flex-wrap:nowrap; width:100%; gap:10px; margin-bottom:16px;">';
                    labels.forEach(function(label, i) {
                        var val = $('#' + ids[i]).text() || '0';
                        printCardsHtml += '<div style="flex:1 1 25%; max-width:25%;">'
                            + '<div style="border:1px solid #badbcc; background-color:#d1e7dd; border-radius:6px; padding:8px 10px; text-align:center; -webkit-print-color-adjust:exact; print-color-adjust:exact;">'
                            + '<p style="margin:0 0 4px 0; font-size:7pt; font-weight:700; text-transform:uppercase; color:#555; white-space:nowrap; letter-spacing:0.05em;">' + label + '</p>'
                            + '<p style="margin:0; font-size:11pt; font-weight:800; color:#0f5132; word-break:break-word; white-space:normal; line-height:1.2;">' + val + '</p>'
                            + '</div></div>';
                    });
                    printCardsHtml += '</div>';
                    $(win.document.body).find('table').before(printCardsHtml);

                    // Inject Robust Print Styles to ensure footer is NOT movable
                    $(win.document.body).append(`
                        <style>
                            @media print {
                                html, body { height: 100%; margin: 0 !important; padding: 0 !important; }
                                .bms-print-footer {
                                    display: flex !important;
                                    position: fixed !important;
                                    bottom: 0 !important;
                                    left: 0 !important;
                                    right: 0 !important;
                                    width: 100% !important;
                                    padding: 1mm 10mm !important;
                                    border-top: 1px solid #ccc !important;
                                    background: #fff !important;
                                    flex-direction: row !important;
                                        flex-wrap: nowrap !important;
                                        justify-content: center !important;
                                        white-space: nowrap !important;
                                    align-items: center !important;
                                    text-align: center !important;
                                    z-index: 9999 !important;
                                    -webkit-print-color-adjust: exact !important;
                                    print-color-adjust: exact !important;
                                }
                                .bms-print-footer {
                                    display: flex !important;
                                    position: fixed !important;
                                    bottom: 0 !important;
                                    left: 0 !important;
                                    right: 0 !important;
                                    width: 100% !important;
                                    padding: 0.5mm 10mm !important;
                                    border-top: 1px solid #ddd !important;
                                    background: #fff !important;
                                    flex-direction: row !important;
                                        flex-wrap: nowrap !important;
                                        justify-content: center !important;
                                        white-space: nowrap !important;
                                    align-items: center !important;
                                    text-align: center !important;
                                    z-index: 9999 !important;
                                    -webkit-print-color-adjust: exact !important;
                                    print-color-adjust: exact !important;
                                }
                                .bpf-text { font-size: 7px !important; color: #444 !important; margin: 0 !important; line-height: 1.3 !important; display: inline !important; white-space: nowrap !important; }
                                .bpf-blue { color: #0d6efd !important; font-weight: 700 !important; }
                                    .bpf-blue::before { content: "|"; color: #adb5bd; font-weight: 400; margin: 0 6px; }
                                body::after { content: ""; display: block; height: 10mm; } /* Buffer for footer */
                            }
                        </style>
                        <div class="bms-print-footer">
                            <span class="bpf-text">
                                This document was <strong>Printed</strong> by <strong><?= htmlspecialchars(($_SESSION['first_name'] ?? '') . ' ' . ($_SESSION['last_name'] ?? '')) ?> - <?= htmlspecialchars($_SESSION['user_role'] ?? t('User')) ?></strong> on ${(function(){ const n=new Date(); const d=n.getDate().toString().padStart(2,'0'); const m=['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'][n.getMonth()]; const y=n.getFullYear(); const h=n.getHours().toString().padStart(2,'0'); const mi=n.getMinutes().toString().padStart(2,'0'); const s=n.getSeconds().toString().padStart(2,'0'); return d+' '+m+' '+y+' at '+h+':'+mi+':'+s; })()}
                            </span>
                            <span class="bpf-text bpf-blue">
                                Powered by BJP Technologies &copy; ${new Date().getFullYear()}, All Rights Reserved.
                            </span>
                        </div>
                    `);

                    // Add Table Footer Buffer to reserve space on every page
                    $(win.document.body).find('table').append(`
                        <tfoot style="display: table-footer-group !important;">
                            <tr><td colspan="100%" style="height: 10mm; border: none !important; background: transparent !important;"></td></tr>
                        </tfoot>
                    `);

                    // Ensure digits are responsive in print stats
                    $(win.document.body).find('.auto-resize').css({
                        'display': 'inline-block',
                        'width': '100%',
                        'overflow': 'hidden',
                        'text-overflow': 'ellipsis',
                        'white-space': 'nowrap',
                        'font-size': '12pt' // Base size for print
                    });
                }
            }
        ],
    });

    $('#addExpenseForm').on('submit', function(e) {
        e.preventDefault();
        const $form = $(this);
        const expenseId = $form.find('input[name="expense_id"]').val();
        const url = expenseId ? '/api/update_expense.php' : '/api/add_expense.php';
        const $btn = $form.find('button[type="submit"]');
        
        // Collect breakdown items into hidden JSON field before serialize
        const bdItems = [];
        $('#breakdown-body tr').each(function() {
            const desc = $(this).find('.item-desc').val().trim();
            if (desc) {
                bdItems.push({
                    description: desc,
                    units:   $(this).find('.item-units').val(),
                    qty:     $(this).find('.item-qty').val(),
                    price:   $(this).find('.item-price').val(),
                    tax_pct: $(this).find('.item-tax').val()
                });
            }
        });
        $('#expense_items_json').val(JSON.stringify(bdItems));

        $btn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm"></span>');

        $.ajax({
            url: url,
            type: 'POST',
            data: $form.serialize(),
            success: response => {
                $btn.prop('disabled', false).html(expenseId ? '<i class="bi bi-check-circle"></i> ' + EXP_I18N.updateExpense : '<i class="bi bi-check-circle"></i> ' + EXP_I18N.saveExpense);
                if (response.success) {
                    const actionType = expenseId ? 'Updated Expense' : 'Created Expense';
                    const actionDesc = expenseId ? 'User updated expense #' + expenseId : 'User created a new expense record';
                    logReportAction(actionType, actionDesc);

                    Swal.fire({
                        icon: 'success',
                        title: EXP_I18N.success,
                        text: response.message,
                        confirmButtonColor: '#28a745',
                        confirmButtonText: EXP_I18N.ok,
                        timer: 3000
                    }).then(() => {
                        closeAddExpenseModal();
                        BMSExpensesTable.reload('expensesTable');
                    });
                } else {
                    Swal.fire(EXP_I18N.error, response.message, 'error');
                }
            },
            error: () => {
                Swal.fire(EXP_I18N.error, EXP_I18N.serverErrorOccurred, 'error');
                $btn.prop('disabled', false).html(expenseId ? '<i class="bi bi-check-circle"></i> ' + EXP_I18N.updateExpense : '<i class="bi bi-check-circle"></i> ' + EXP_I18N.saveExpense);
            }
        });
    });

    $('#addExpenseModal').on('hidden.bs.modal', function() {
        const $form = $('#addExpenseForm');
        $form[0].reset();
        $form.find('input[name="expense_id"]').remove();
        $form.find('.select2-static').val(null).trigger('change');
        $('#addExpenseModalLabel').html('<i class="bi bi-plus-circle"></i> ' + EXP_I18N.addNewExpense);
        $('#btnText').text(EXP_I18N.saveExpense);
        $form.find('button[type="submit"]').prop('disabled', false).html('<i class="bi bi-check-circle"></i> <span id="btnText">' + EXP_I18N.saveExpense + '</span>');
        $('#add-expense-message').html('');
        // Reset breakdown
        $('#breakdown-body').empty();
        $('#breakdown-grand-total').text('0.00');
        $('#expense_items_json').val('');
        // Reset paid-to unified dropdown — Simple POS defaults back to Supplier
        // (per expenses_simple_pos_plan.md); the normal form clears to blank.
        if (EXP_SIMPLE_POS && $('#paid_to_type').is('select')) {
            $('#paid_to_type').val('supplier').trigger('change');
        } else if (!EXP_SIMPLE_POS) {
            $('#paid_to_type').val(null).trigger('change');
        }
        $('#paid_to_id_block').addClass('d-none');
        const $payeeSelect = $('#paid_to_id_select');
        if ($payeeSelect.data('select2')) $payeeSelect.select2('destroy');
        $payeeSelect.empty().append('<option value="">' + EXP_I18N.selectEllipsis + '</option>');

        // Reset categorization fields — also restore project block visibility
        $('#project_field_block').removeClass('d-none');
        if ($('#ex_type_id').data('select2')) { $('#ex_type_id').val(null).trigger('change'); }
        else { $('#ex_type_id').val('').trigger('change'); }
        $('#quick_add_type_cont').hide();
        $('#new_type_name').val('');
        $('#category_cascade_container').empty();
        $('#selected_category_id').val('');
        $('.add-expense-category-block').hide();
    });

    // Handle auto-add from budget details
    const urlParams = new URLSearchParams(window.location.search);
    const autoAdd = urlParams.get('auto_add');
    const categoryName = urlParams.get('categoryName');
    
    if (autoAdd === 'true') {
        $('#addExpenseModal').modal('show');
        if (categoryName) {
            // Find matched account by name
            $('[name="expense_account_id"] option').each(function() {
                const optText = $(this).text().toLowerCase();
                if (optText.includes(categoryName.toLowerCase())) {
                    $('[name="expense_account_id"]').val($(this).val()).trigger('change');
                    return false;
                }
            });
        }
    }

    // Handle project parameter for auto-selection
    const projectIdFromUrl = urlParams.get('project');
    if (projectIdFromUrl) {
        $('#addExpenseModal').modal('show');
        const projectSelect = $('select[name="project_id"]');
        if (projectSelect.length) {
            projectSelect.val(projectIdFromUrl).trigger('change');
        }
    }


    // ── Expense Breakdown event listeners (functions defined globally below) ──
    $(document).on('input', '#breakdown-body .item-qty, #breakdown-body .item-price, #breakdown-body .item-tax', function() {
        calcBreakdownRow($(this).closest('tr'));
    });

    $(document).on('click', '.remove-bd-row', function() {
        $(this).closest('tr').remove();
        renumberBreakdown();
        updateBreakdownTotal();
    });

    // Handle Paid To Toggle
    $('#paid_to_type').on('change', function() {
        const type     = $(this).val();
        const $block   = $('#paid_to_id_block');
        const $manual  = $('#paid_to_manual_block');
        const $select  = $('#paid_to_id_select');
        const labelMap = { supplier: <?= json_encode(t('Supplier')) ?>, staff: EXP_I18N.staffMember, sub_contractor: <?= json_encode(t('Sub Contractor')) ?> };
        const dataMap  = { supplier: suppliersData, staff: staffData, sub_contractor: subContractorsData };

        // Simple POS "More" — a manually-typed payee, no id to pick from.
        if (type === 'other') {
            if ($select.data('select2')) $select.select2('destroy');
            $select.empty().append('<option value="">' + EXP_I18N.selectEllipsis + '</option>');
            $block.addClass('d-none');
            $manual.removeClass('d-none');
            return;
        }
        $manual.addClass('d-none');

        if ($select.data('select2')) $select.select2('destroy');
        $select.empty().append('<option value="">' + EXP_I18N.selectEllipsis + '</option>');

        if (type && dataMap[type]) {
            dataMap[type].forEach(d => $select.append(`<option value="${d.id}">${d.name}</option>`));
            $('#paid_to_id_label').text(labelMap[type] || EXP_I18N.payee);
            $block.removeClass('d-none');
            $select.select2({
                theme: 'bootstrap-5',
                dropdownParent: $('#addExpenseModal'),
                placeholder: EXP_I18N.selectEllipsis,
                allowClear: true,
                width: '100%'
            });
        } else {
            $block.addClass('d-none');
        }
    });

    // Prevent accidental closes — only allow via the explicit close functions.
    // Guard only THIS modal's own hide event; nested modals (e.g. AI generate)
    // bubble hide.bs.modal up the DOM and must not be blocked here.
    $('#addExpenseModal').on('hide.bs.modal', function(e) {
        if (e.target !== this) return;
        if (!_addExpenseCloseFlag) e.preventDefault();
        _addExpenseCloseFlag = false;
    });
});

// ── Expense Categorization Logic (Dynamic) ──────────────────────────────
let expenseSchema = [];

// Inline "Other (add new…)" — define a new type / category / sub-category right
// from the dropdown. Reuses the existing schema-management API (no DB change).
// Same absolute path style as loadExpenseSchema's get_expense_schema call below,
// so both resolve identically regardless of how the app's base path is computed.
const MANAGE_SCHEMA_URL = '/api/finance/manage_expense_schema.php';
const EXPENSE_CAN_MANAGE_SCHEMA = <?= (canEdit('expenses') || canEdit('categories')) ? 'true' : 'false' ?>;
const OTHER_VALUE = '__other__';
function otherOption() {
    return EXPENSE_CAN_MANAGE_SCHEMA
        ? `<option value="${OTHER_VALUE}">➕ ${EXP_I18N.otherAddNew}</option>`
        : '';
}

function loadExpenseSchema(callback) {
    $.getJSON('/api/finance/get_expense_schema.php', function(res) {
        if (res.success) {
            expenseSchema = res.data;
            populateExpenseTypeDropdowns();
            if (callback) callback();
        }
    });
}

function populateExpenseTypeDropdowns() {
    const $types = $('.expense-type-sel');
    let options = '<option value="">' + EXP_I18N.selectType + '</option>';

    expenseSchema.forEach(type => {
        options += `<option value="${type.id}">${type.name}</option>`;
    });
    options += otherOption();

    $types.html(options);

    $types.each(function() {
        const $t = $(this);
        if ($t.data('select2')) $t.select2('destroy');
        $t.select2({
            theme: 'bootstrap-5',
            dropdownParent: $t.closest('.modal').length ? $t.closest('.modal') : null,
            placeholder: EXP_I18N.selectType,
            allowClear: true,
            width: '100%'
        });
    });
}

$(document).on('change', '.expense-type-sel', function() {
    const typeId = $(this).val();

    // "Other (add new…)" — define a new expense type inline, then re-select it.
    if (typeId === OTHER_VALUE) {
        defineNewType($(this));
        return;
    }
    $(this).data('prevValue', typeId);   // remembered so a cancelled "Other" can revert

    const $catBlock = $('.add-expense-category-block');

    $('#category_cascade_container .cascade-cat-select').each(function() {
        if ($(this).data('select2')) $(this).select2('destroy');
    });
    $('#category_cascade_container').empty();
    $('#selected_category_id').val('');

    // Show/hide project field based on show_project flag from DB
    const $projBlock = $('#project_field_block');
    if ($projBlock.length) {
        const typeData = expenseSchema.find(t => t.id == typeId);
        if (typeId && typeData && typeData.show_project == 0) {
            $projBlock.addClass('d-none');
            const $projSel = $projBlock.find('select');
            if ($projSel.data('select2')) $projSel.val(null).trigger('change');
            else $projSel.val('');
        } else {
            $projBlock.removeClass('d-none');
        }
    }

    if (!typeId) {
        $catBlock.hide();
        return;
    }

    const typeData = expenseSchema.find(t => t.id == typeId);
    if (!typeData || !typeData.categories || typeData.categories.length === 0) {
        $catBlock.hide();
        return;
    }

    $catBlock.show();
    renderCascadeDropdown(typeData.categories, 0);
});

function renderCascadeDropdown(categories, level) {
    $('#category_cascade_container .cascade-level').filter(function() {
        return parseInt($(this).data('level')) >= level;
    }).each(function() {
        $(this).find('.cascade-cat-select').each(function() {
            if ($(this).data('select2')) $(this).select2('destroy');
        });
        $(this).remove();
    });

    const isRoot = level === 0;
    const label = isRoot ? EXP_I18N.selectCategory : EXP_I18N.selectSubCategory;

    let opts = `<option value="">— ${label} —</option>`;
    categories.forEach(cat => {
        const hasKids = (cat.children && cat.children.length > 0) ? '1' : '0';
        opts += `<option value="${cat.id}" data-has-children="${hasKids}">${cat.name}</option>`;
    });
    opts += otherOption();

    const $wrapper = $('<div class="cascade-level" data-level="' + level + '">');

    if (!isRoot) {
        $wrapper.css({ 'padding-left': (level * 14) + 'px', 'border-left': '2px solid #0d6efd', 'margin-left': '6px' });
        $wrapper.append(
            $('<div class="d-flex align-items-center mt-2 mb-1">').html(
                `<i class="bi bi-arrow-return-right text-primary me-1" style="font-size:0.8rem;"></i>
                 <span class="text-primary small fw-semibold">${label}</span>`
            )
        );
    }

    const $sel = $(`<select class="form-select form-select-sm cascade-cat-select" data-level="${level}">`).html(opts);
    $wrapper.append($sel);

    $wrapper.hide();
    $('#category_cascade_container').append($wrapper);

    $sel.select2({
        theme: 'bootstrap-5',
        dropdownParent: $('#addExpenseModal'),
        placeholder: label,
        allowClear: true,
        width: '100%'
    });

    $wrapper.slideDown(180);
}

$(document).on('change', '.cascade-cat-select', function() {
    const level = parseInt($(this).data('level'));
    const catId = $(this).val();

    // "Other (add new…)" — define a new category / sub-category at this level inline.
    if (catId === OTHER_VALUE) {
        defineNewCategory($(this), level);
        return;
    }

    const hasChildren = $(this).find(':selected').data('has-children') == '1';

    $('#category_cascade_container .cascade-level').filter(function() {
        return parseInt($(this).data('level')) > level;
    }).slideUp(150, function() {
        $(this).find('.cascade-cat-select').each(function() {
            if ($(this).data('select2')) $(this).select2('destroy');
        });
        $(this).remove();
    });

    $('#selected_category_id').val(catId || '');

    if (catId && hasChildren) {
        const typeId = $('#ex_type_id').val();
        const typeData = expenseSchema.find(t => t.id == typeId);
        if (typeData) {
            const cat = findCatInTree(typeData.categories, parseInt(catId));
            if (cat && cat.children && cat.children.length > 0) {
                renderCascadeDropdown(cat.children, level + 1);
                $('#selected_category_id').val('');
            }
        }
    }
});

// ── Inline "Other (add new…)" — define a new type / category / sub-category ──
// Saves via the existing manage_expense_schema API (no DB change), reloads the
// schema, re-selects the new value, and preserves every other field on the form.
function defineNewType($sel) {
    const prevType = $sel.data('prevValue') || '';
    const prevCat  = $('#selected_category_id').val() || '';
    Swal.fire({
        title: EXP_I18N.newExpenseType, input: 'text', inputLabel: EXP_I18N.typeName,
        inputPlaceholder: EXP_I18N.typeNamePlaceholder, inputAttributes: { autocomplete: 'off' },
        showCancelButton: true, confirmButtonText: EXP_I18N.add, confirmButtonColor: '#0d6efd',
        // Render inside the expense modal so its focus trap does not block typing.
        target: document.getElementById('addExpenseModal') || undefined, heightAuto: false,
        didOpen: () => { const i = Swal.getInput(); if (i) i.focus(); },
        inputValidator: v => { if (!v || !v.trim()) return EXP_I18N.pleaseEnterName; }
    }).then(r => {
        if (!r.isConfirmed) {
            // Revert: restore the previous type (and its category path) — nothing else touched.
            if (prevType) { $sel.val(prevType).trigger('change'); if (prevCat) setTimeout(() => populateCascadeForCategory(parseInt(prevCat)), 150); }
            else { $sel.val('').trigger('change'); }
            return;
        }
        const name = r.value.trim();
        $.post(MANAGE_SCHEMA_URL, { action: 'add_type', name: name, show_project: 1 }, function (res) {
            if (res && res.success) {
                loadExpenseSchema(() => { $('#ex_type_id').val(res.id).trigger('change'); showToast('success', EXP_I18N.expenseTypeAdded); });
            } else { Swal.fire(EXP_I18N.error, (res && res.message) || EXP_I18N.couldNotAddType, 'error'); $sel.val(prevType || '').trigger('change'); }
        }, 'json').fail(() => { Swal.fire(EXP_I18N.error, EXP_I18N.couldNotAddType, 'error'); $sel.val(prevType || '').trigger('change'); });
    });
}

function defineNewCategory($sel, level) {
    const typeId = $('#ex_type_id').val();
    if (!typeId || typeId === OTHER_VALUE) { $sel.val('').trigger('change.select2'); return; }
    // Parent = the category selected one level up (null at the root level).
    let parentId = null;
    if (level > 0) {
        parentId = $('#category_cascade_container .cascade-level[data-level="' + (level - 1) + '"] .cascade-cat-select').val() || null;
    }
    const isSub = level > 0;
    Swal.fire({
        title: isSub ? EXP_I18N.newSubCategory : EXP_I18N.newCategory, input: 'text',
        inputLabel: isSub ? EXP_I18N.subCategoryName : EXP_I18N.categoryName, inputAttributes: { autocomplete: 'off' },
        showCancelButton: true, confirmButtonText: EXP_I18N.add, confirmButtonColor: '#0d6efd',
        target: document.getElementById('addExpenseModal') || undefined, heightAuto: false,
        didOpen: () => { const i = Swal.getInput(); if (i) i.focus(); },
        inputValidator: v => { if (!v || !v.trim()) return EXP_I18N.pleaseEnterName; }
    }).then(r => {
        if (!r.isConfirmed) { $sel.val('').trigger('change.select2'); return; }
        const name = r.value.trim();
        $.post(MANAGE_SCHEMA_URL, { action: 'add_category', type_id: typeId, parent_id: parentId, name: name }, function (res) {
            if (res && res.success) {
                loadExpenseSchema(() => {
                    // Reload reset the type dropdown — restore it (display only), show the
                    // category block, then rebuild the cascade selecting the new item.
                    $('#ex_type_id').val(typeId).trigger('change.select2');
                    $('.add-expense-category-block').show();
                    populateCascadeForCategory(parseInt(res.id));
                    showToast('success', isSub ? EXP_I18N.subCategoryAdded : EXP_I18N.categoryAdded);
                });
            } else { Swal.fire(EXP_I18N.error, (res && res.message) || EXP_I18N.couldNotAddCategory, 'error'); $sel.val('').trigger('change.select2'); }
        }, 'json').fail(() => { Swal.fire(EXP_I18N.error, EXP_I18N.couldNotAddCategory, 'error'); $sel.val('').trigger('change.select2'); });
    });
}

function populateCascadeForCategory(catId) {
    const typeId = $('#ex_type_id').val();
    const typeData = expenseSchema.find(t => t.id == typeId);
    if (!typeData) return;

    function buildPath(cats, targetId, path) {
        for (var i = 0; i < cats.length; i++) {
            if (cats[i].id == targetId) return path.concat([cats[i]]);
            if (cats[i].children && cats[i].children.length) {
                var found = buildPath(cats[i].children, targetId, path.concat([cats[i]]));
                if (found) return found;
            }
        }
        return null;
    }

    var path = buildPath(typeData.categories, catId, []);
    if (!path) return;

    $('#category_cascade_container .cascade-cat-select').each(function() {
        if ($(this).data('select2')) $(this).select2('destroy');
    });
    $('#category_cascade_container').empty();
    var currentCats = typeData.categories;
    path.forEach(function(node, idx) {
        var isRoot = idx === 0;
        var label = isRoot ? EXP_I18N.selectCategory : EXP_I18N.selectSubCategory;
        var opts = '<option value="">— ' + label + ' —</option>';
        currentCats.forEach(function(cat) {
            var hasKids = (cat.children && cat.children.length > 0) ? '1' : '0';
            var sel = cat.id == node.id ? ' selected' : '';
            opts += '<option value="' + cat.id + '" data-has-children="' + hasKids + '"' + sel + '>' + cat.name + '</option>';
        });
        opts += otherOption();

        var $wrapper = $('<div class="cascade-level" data-level="' + idx + '">');
        if (!isRoot) {
            $wrapper.css({ 'padding-left': (idx * 14) + 'px', 'border-left': '2px solid #0d6efd', 'margin-left': '6px' });
            $wrapper.append(
                $('<div class="d-flex align-items-center mt-2 mb-1">').html(
                    '<i class="bi bi-arrow-return-right text-primary me-1" style="font-size:0.8rem;"></i>' +
                    '<span class="text-primary small fw-semibold">' + label + '</span>'
                )
            );
        }
        var $sel = $('<select class="form-select form-select-sm cascade-cat-select" data-level="' + idx + '">').html(opts);
        $wrapper.append($sel);
        $('#category_cascade_container').append($wrapper);
        $sel.select2({
            theme: 'bootstrap-5',
            dropdownParent: $('#addExpenseModal'),
            placeholder: label,
            allowClear: true,
            width: '100%'
        });
        currentCats = node.children || [];
    });

    $('#selected_category_id').val(catId);
}

let _addExpenseCloseFlag = false;
function closeAddExpenseModal() {
    _addExpenseCloseFlag = true;
    $('#addExpenseModal').modal('hide');
}

function findCatInTree(cats, id) {
    for (var i = 0; i < cats.length; i++) {
        if (cats[i].id == id) return cats[i];
        if (cats[i].children && cats[i].children.length > 0) {
            var found = findCatInTree(cats[i].children, id);
            if (found) return found;
        }
    }
    return null;
}

// Initial Load — Simple POS has no Expense Type field, so skip the fetch.
$(document).ready(function() {
    if (!EXP_SIMPLE_POS) loadExpenseSchema();
});

// ── Expense Breakdown (global — called from onclick and editExpense) ──────────
function addBreakdownRow() {
    const idx = $('#breakdown-body tr').length + 1;
    const row = `<tr>
        <td class="text-center align-middle small fw-bold">${idx}</td>
        <td><input type="text" class="form-control form-control-sm item-desc" placeholder="${EXP_I18N.itemDescription}"></td>
        <td><input type="text" class="form-control form-control-sm item-units" placeholder="${EXP_I18N.egLitres}"></td>
        <td><input type="number" class="form-control form-control-sm item-qty" step="0.01" min="0" value="1" placeholder="1"></td>
        <td><input type="number" class="form-control form-control-sm item-price" step="0.01" min="0" placeholder="0.00"></td>
        <td><input type="number" class="form-control form-control-sm item-tax" step="0.01" min="0" max="100" value="0" placeholder="0"></td>
        <td class="item-total text-end align-middle small fw-bold">0.00</td>
        <td class="text-center align-middle"><button type="button" class="btn btn-outline-danger btn-sm remove-bd-row py-0 px-1"><i class="bi bi-trash"></i></button></td>
    </tr>`;
    $('#breakdown-body').append(row);
}

function renumberBreakdown() {
    $('#breakdown-body tr').each(function(i) { $(this).find('td:first').text(i + 1); });
}

function calcBreakdownRow($tr) {
    const qty   = parseFloat($tr.find('.item-qty').val()) || 0;
    const price = parseFloat($tr.find('.item-price').val()) || 0;
    const tax   = parseFloat($tr.find('.item-tax').val()) || 0;
    const total = qty * price * (1 + tax / 100);
    $tr.find('.item-total').text(total.toFixed(2));
    updateBreakdownTotal();
}

function updateBreakdownTotal() {
    let grand = 0;
    $('#breakdown-body tr').each(function() { grand += parseFloat($(this).find('.item-total').text()) || 0; });
    $('#breakdown-grand-total').text(grand.toFixed(2));
    if (grand > 0) $('#expense_amount').val(grand.toFixed(2));
}

function applyFilters() { $('#expensesTable').DataTable().ajax.reload(); }
function clearFilters() {
    $('#categoryFilter').val(null).trigger('change');
    $('#statusFilter').val('');
    $('#dateFromFilter, #dateToFilter').val('');
    $('#expensesTable').DataTable().ajax.reload();
}

// ── Left-panel Expense Types & Categories tree ────────────────────────────
window.expFilterType = 0; window.expFilterCat = 0; window.expFilterUncat = false;

// Filter the expenses table by the picked Type / Category / Uncategorised node.
function pickExpNode(el, typeId, catId, label, isUncat) {
    window.expFilterType  = isUncat ? 0 : (catId ? 0 : (typeId || 0));
    window.expFilterCat   = isUncat ? 0 : (catId || 0);
    window.expFilterUncat = !!isUncat;
    $('.exp-tree-row').removeClass('exp-active');
    $(el).addClass('exp-active');
    if (typeof $.fn.DataTable !== 'undefined' && $.fn.DataTable.isDataTable('#expensesTable')) {
        $('#expensesTable').DataTable().ajax.reload();
    }
}

// Expand/collapse one node's children (Planning-style caret).
function toggleExpNode(e, key) {
    e.stopPropagation();
    const $kids  = $('.exp-children[data-childof="' + key + '"]');
    const $caret = $('.exp-tree-row[data-key="' + key + '"] .exp-caret');
    const collapsed = $caret.hasClass('bi-caret-right-fill');
    if (collapsed) { $caret.removeClass('bi-caret-right-fill').addClass('bi-caret-down-fill'); $kids.slideDown(120); }
    else           { $caret.removeClass('bi-caret-down-fill').addClass('bi-caret-right-fill'); $kids.slideUp(120); }
}

// Expand or collapse every node at once.
function expAllNodes(expand) {
    if (expand) {
        $('.exp-caret').removeClass('bi-caret-right-fill').addClass('bi-caret-down-fill');
        $('.exp-children').show();
    } else {
        $('.exp-caret').removeClass('bi-caret-down-fill').addClass('bi-caret-right-fill');
        $('.exp-children').hide();
    }
}

function editExpense(id) {
    logReportAction('Initiated Expense Edit', 'User clicked edit for expense record #' + id);
    $.get('/api/get_expense.php', { id: id }, response => {
        if (response.success) {
            const data = response.data;
            const $form = $('#addExpenseForm');
            $form.append(`<input type="hidden" name="expense_id" value="${id}">`);
            
            $form.find('input[name="expense_date"]').val(data.expense_date);
            $form.find('input[name="amount"]').val(data.amount);
            $form.find('textarea[name="description"]').val(data.description);
            $form.find('textarea[name="notes"]').val(data.notes);

            if (data.type_id) {
                $form.find('select[name="expense_type"]').val(data.type_id).trigger('change');
                setTimeout(() => {
                    const catId = data.category_ids && data.category_ids.length > 0 ? parseInt(data.category_ids[0]) : null;
                    if (catId) populateCascadeForCategory(catId);
                }, 150);
            }

            // Populate Paid To (unified dropdown, or the hidden 'other'-only
            // input when this tenant has no active Staff/Supplier at all).
            const $paidToType = $form.find('[name="paid_to_type"]');
            if (data.paid_to_type === 'other') {
                if ($paidToType.is('select')) $paidToType.val('other').trigger('change');
                $form.find('[name="payee_manual_role"]').val(data.payee_manual_role || '');
                $form.find('[name="payee_manual_name"]').val(data.payee_manual_name || '');
            } else if (data.paid_to_type) {
                if ($paidToType.is('select')) {
                    $paidToType.val(data.paid_to_type).trigger('change');
                    setTimeout(() => {
                        $('#paid_to_id_select').val(data.paid_to_id).trigger('change');
                    }, 150);
                }
            } else if ($paidToType.is('select')) {
                $paidToType.val(null).trigger('change');
            }

            if (data.expense_account_id) {
                $form.find('select[name="expense_account_id"]').val(data.expense_account_id).trigger('change');
            }
            // Populate Paid From (source bank/cash account)
            if (data.bank_account_id) {
                $form.find('select[name="bank_account_id"]').val(data.bank_account_id).trigger('change');
            }
            // Populate Project if enabled
            if (data.project_id) {
                $form.find('select[name="project_id"]').val(data.project_id).trigger('change');
            } else {
                $form.find('select[name="project_id"]').val('').trigger('change');
            }
            // Populate Shop (Simple POS only; a single-shop tenant's hidden
            // input already carries the right value and needs no change).
            const $warehouseField = $form.find('[name="warehouse_id"]');
            if ($warehouseField.is('select')) {
                $warehouseField.val(data.warehouse_id || '').trigger('change');
            }

            // Populate breakdown items if available
            $('#breakdown-body').empty();
            $('#breakdown-grand-total').text('0.00');
            if (data.expense_items && Array.isArray(data.expense_items) && data.expense_items.length > 0) {
                data.expense_items.forEach(() => addBreakdownRow());
                $('#breakdown-body tr').each(function(i) {
                    const item = data.expense_items[i];
                    if (!item) return;
                    $(this).find('.item-desc').val(item.description || '');
                    $(this).find('.item-units').val(item.units || '');
                    $(this).find('.item-qty').val(item.qty || 1);
                    $(this).find('.item-price').val(item.price || 0);
                    $(this).find('.item-tax').val(item.tax_pct || 0);
                    calcBreakdownRow($(this));
                });
            }
            
            $('#addExpenseModalLabel').html('<i class="bi bi-pencil"></i> ' + EXP_I18N.editExpense);
            $('#btnText').text(EXP_I18N.updateExpense);
            $('#addExpenseModal').modal('show');
        } else {
            Swal.fire(EXP_I18N.error, response.message, 'error');
        }
    });
}




function formatCurrency(v) { return parseFloat(v).toLocaleString('en-US', {minimumFractionDigits: 2}); }
function getStatusBadgeClass(s) {
    return s === 'approved' ? 'success' : s === 'reviewed' ? 'primary' : s === 'pending' ? 'warning' : s === 'rejected' ? 'danger' : s === 'paid' ? 'info' : 'secondary';
}
function escapeHtml(t) { return $('<div>').text(t).html(); }
function exportExpenses() {
    const params = {
        expense_account_id: $('#categoryFilter').val(),
        status: $('#statusFilter').val(),
        date_from: $('#dateFromFilter').val(),
        date_to: $('#dateToFilter').val()
    };
    const queryString = $.param(params);
    logReportAction('Exported Expenses', 'User exported expenses list to CSV/Excel');
    window.location.href = '<?= getUrl('expenses/export') ?>?' + queryString;
}

function copyTable() {
    const table = document.getElementById('expensesTable');
    if (!table) return;
    const range = document.createRange();
    range.selectNode(table);
    window.getSelection().removeAllRanges();
    window.getSelection().addRange(range);
    
    try {
        document.execCommand('copy');
        logReportAction('Copied Expenses Table', 'User copied expenses table to clipboard');
        Swal.fire({
            icon: 'success',
            title: EXP_I18N.copied,
            text: EXP_I18N.tableCopied,
            confirmButtonColor: '#28a745',
            confirmButtonText: EXP_I18N.ok,
            timer: 3000
        });
    } catch(err) {
        Swal.fire({ icon: 'error', title: EXP_I18N.error, text: EXP_I18N.failedToCopyTable });
    }
    window.getSelection().removeAllRanges();
}

function printTable() {
    logReportAction('Printed Expenses Table', 'User generated a printed report of the expenses table');
    $('#expensesTable').DataTable().button('.buttons-print').trigger();
}

function showToast(type, msg) {
    if (!$('.toast-container').length) $('body').append('<div class="toast-container position-fixed top-0 end-0 p-3" style="z-index: 9999"></div>');
    const $t = $(`<div class="toast align-items-center text-white bg-${type==='error'?'danger':type} border-0" role="alert"><div class="d-flex"><div class="toast-body">${msg}</div><button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast"></button></div></div>`);
    $('.toast-container').append($t);
    new bootstrap.Toast($t[0]).show();
    $t.on('hidden.bs.toast', () => $t.remove());
}
</script>

<style>
/* Left-panel Expense Types & Categories tree */
.exp-tree-row { cursor: pointer; transition: background .12s; }
.exp-tree-row:hover { background: #f1f5fb; }
.exp-tree-row.exp-active { background: #cfe2ff; }
.exp-tree-row.exp-active span { color: #084298 !important; }
.exp-caret { transition: transform .12s; }

.bg-success-soft {
    background-color: rgba(25, 135, 84, 0.1) !important;
}

.custom-stat-card {
    background-color: #d1e7dd !important;
    border-color: #badbcc !important;
    transition: transform 0.2s;
    border-radius: 12px;
}
.custom-stat-card:hover { transform: translateY(-3px); }
.custom-stat-card h4, 
.custom-stat-card p, 
.custom-stat-card i {
    color: #0f5132 !important;
    font-weight: 600;
}
.stat-icon-circle {
    width: 48px;
    height: 48px;
    background: rgba(15, 81, 50, 0.1);
    border-radius: 12px;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 1.5rem;
    flex-shrink: 0;
}
.custom-code {
    color: #0f5132 !important;
    background-color: #d1e7dd !important;
    padding: 2px 4px;
    border-radius: 4px;
}

@media print {
    #print-stats-cards {
        display: flex !important;
        flex-direction: row !important;
        flex-wrap: nowrap !important;
        width: 100% !important;
        gap: 10px !important;
        margin-bottom: 20px !important;
    }
    #print-stats-cards > div {
        flex: 1 1 25% !important;
        max-width: 25% !important;
        width: 25% !important;
    }
    .custom-stat-card {
        border: 1px solid #badbcc !important;
        background-color: #d1e7dd !important;
        -webkit-print-color-adjust: exact;
    }
    .auto-resize {
        font-size: 10pt !important;
        overflow-wrap: anywhere !important;
        white-space: normal !important;
        word-break: break-all !important;
    }
}
.table thead th {
    background-color: #f8f9fa;
    border-bottom: 2px solid #dee2e6;
    color: #333;
    font-weight: 600;
}
.btn-outline-secondary:hover i {
    color: white !important;
}
.action-dropdown .dropdown-item { padding: 0.5rem 1rem; }
.action-dropdown .dropdown-item i { margin-right: 0.5rem; }
.select2-container--bootstrap-5 .select2-selection { border-radius: 0.375rem; }
/* Custom Mobile Layout for DataTables Footer */
@media (max-width: 768px) {
    #expensesTable_wrapper .row:last-child {
        display: flex !important;
        flex-direction: row !important;
        justify-content: space-between !important;
        align-items: center !important;
        flex-wrap: nowrap !important;
        margin-top: 10px;
    }
    #expensesTable_wrapper .row:last-child > div {
        width: auto !important;
        flex: 1 !important;
        padding: 0 5px !important;
        display: flex !important;
        align-items: center !important;
    }
    .dataTables_info {
        font-size: 0.65rem !important;
        padding-top: 0 !important;
        white-space: nowrap !important;
        text-align: left !important;
        color: #666;
    }
    .dataTables_paginate {
        display: flex !important;
        justify-content: flex-end !important;
        text-align: right !important;
    }
    .pagination {
        font-size: 0.65rem !important;
        margin-bottom: 0 !important;
    }
    }
    .page-link {
        padding: 0.2rem 0.4rem !important;
    }
}

/* ── Mobile custom card view ── */
@media (max-width: 768px) {
    .expense-mobile-card {
        background: #fff;
        border: 1px solid #e9ecef;
        border-radius: 8px;
        padding: 8px 10px;
        box-shadow: 0 1px 3px rgba(0,0,0,0.06);
    }
}

/* ── Phone polish (<768px only; desktop untouched): compact header, stat cards, filters ── */
.min-w-0 { min-width: 0; }
@media (max-width: 767.98px) {
    /* Header: one tidy row — short title left, small button right, no subtitle */
    .exp-head-body { padding: .75rem 1rem !important; }
    .exp-page-title { font-size: 1.05rem; margin-bottom: 0 !important; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .exp-page-sub { display: none; }
    .exp-head-actions .btn { font-size: .8rem; padding: .4rem .7rem; }

    /* Stat cards: compact 2x2, white with a green accent bar */
    #print-stats-cards { --bs-gutter-x: .6rem; margin-bottom: .5rem !important; }
    #print-stats-cards > div { margin-bottom: .6rem !important; }
    #print-stats-cards .custom-stat-card {
        background-color: #fff !important;
        border: 1px solid #e6eee9 !important;
        border-left: 4px solid #198754 !important;
        border-radius: 10px;
    }
    #print-stats-cards .custom-stat-card .card-body { padding: .5rem .75rem !important; }
    #print-stats-cards .custom-stat-card p { color: #6c7a73 !important; font-weight: 600; font-size: .62rem !important; letter-spacing: .03em; }
    #print-stats-cards .custom-stat-card h4 { color: #0f5132 !important; font-weight: 700; }

    /* Filters: Status full width, dates side by side, buttons share one row */
    .exp-filter-card { border-radius: 12px; overflow: hidden; }
    .exp-filter-card .card-header { padding: .5rem .85rem; }
    .exp-filter-card .card-body { padding: .75rem .85rem; }
    .exp-filter-card .row { --bs-gutter-y: .6rem; --bs-gutter-x: .6rem; }
    .exp-filter-card .form-label { font-size: .75rem; margin-bottom: .2rem; color: #6c757d; font-weight: 600; }
    .exp-filter-card .form-control, .exp-filter-card .form-select { font-size: .9rem; padding: .4rem .6rem; }
    .exp-filter-actions .btn { flex: 1 1 0; font-size: .85rem; padding: .45rem .5rem; }
}
</style>

<?php
// restaurant_plan.md Phase 5 — Buy Ingredients window (renders nothing unless the restaurant module is on).
require_once ROOT_DIR . '/core/restaurant_scope.php';
require ROOT_DIR . '/includes/restaurant/buy_ingredients_modal.php';
if (restaurantModuleOn($pdo)): ?>
<script>window.rbiSaved = function () { if ($.fn.DataTable.isDataTable('#expensesTable')) $('#expensesTable').DataTable().ajax.reload(); };</script>
<?php endif; ?>
<?php includeFooter(); 
ob_end_flush();
?>