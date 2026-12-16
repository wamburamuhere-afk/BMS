<?php
// Start the buffer
ob_start();

// Include the header
require_once 'header.php';

// Check user permissions dynamically
$can_view_customers = canView('customers');
$can_create_customers = canCreate('customers');
$can_edit_customers = canEdit('customers');
$can_delete_customers = canDelete('customers');

if (!$can_view_customers) {
    header("Location: unauthorized");
    exit();
}

logActivity($pdo, $_SESSION['user_id'], 'View customers', 'User viewed the customers management list');

// Attention mode — dashboard "Customers Over Credit Limit" deep-link (?attention=1):
// show ONLY active customers whose unpaid invoice balance exceeds their credit limit.
$attention = (isset($_GET['attention']) && $_GET['attention'] === '1');

// Get company type for conditional features
$settings_stmt = $pdo->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'company_type'");
$settings_stmt->execute();
$company_type = $settings_stmt->fetchColumn() ?: 'microfinance';

// Display name from global header
$display_company_name = $GLOBALS['DISPLAY_COMPANY_NAME'];

// Fetch company logo and name for printing
$company_logo = getSetting('company_logo');
$company_name = getSetting('company_name') ?: $display_company_name;

// Fetch customers with additional data
$query = "
    SELECT 
        c.*,
        cc.category_name,
        COUNT(DISTINCT so.sales_order_id) as total_orders,
        COUNT(DISTINCT si.invoice_id) as total_invoices,
        -- COUNT(DISTINCT sr.sales_return_id) as total_returns, -- Table missing
        SUM(CASE WHEN so.status = 'pending' THEN 1 ELSE 0 END) as pending_orders,
        SUM(CASE WHEN so.status = 'completed' THEN 1 ELSE 0 END) as completed_orders,
        SUM(CASE WHEN si.status = 'unpaid' THEN si.grand_total ELSE 0 END) as total_unpaid,
        SUM(CASE WHEN si.status = 'paid' THEN si.grand_total ELSE 0 END) as total_paid,
        u1.username as created_by_name,
        u2.username as updated_by_name
    FROM customers c
    LEFT JOIN customer_categories cc ON c.category_id = cc.category_id
    LEFT JOIN sales_orders so ON c.customer_id = so.customer_id
    LEFT JOIN invoices si ON c.customer_id = si.customer_id
    -- LEFT JOIN sales_returns sr ON c.customer_id = sr.customer_id -- Table missing
    LEFT JOIN users u1 ON c.created_by = u1.user_id
    LEFT JOIN users u2 ON c.updated_by = u2.user_id
    WHERE c.status != 'deleted'" . scopeFilterSqlNullable('project', 'c') . "
    GROUP BY c.customer_id
    ORDER BY c.customer_name ASC
";
$stmt = $pdo->query($query);
$customers = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Calculate statistics
$total_customers = count($customers);
$active_customers = array_filter($customers, function($customer) {
    return $customer['status'] == 'active';
});
$inactive_customers = array_filter($customers, function($customer) {
    return $customer['status'] == 'inactive';
});
$suspended_customers = array_filter($customers, function($customer) {
    return $customer['status'] == 'suspended';
});
$blacklisted_customers = array_filter($customers, function($customer) {
    return $customer['status'] == 'blacklisted';
});

// Get customer categories
$categories = $pdo->query("SELECT * FROM customer_categories WHERE status = 'active' ORDER BY category_name")->fetchAll(PDO::FETCH_ASSOC);

// Self-growing dropdown catalogues (Other → type new → saved). customer_type is
// its own list; payment_terms + currency are shared with suppliers/sub-contractors.
require_once __DIR__ . '/../../../core/form_lookups.php';
$lk_customer_type = formLookupOptions($pdo, 'customer_type');
$lk_payment_terms = formLookupOptions($pdo, 'payment_terms');
$lk_currency      = formLookupOptions($pdo, 'currency');
// Non-TZS company: documents use only the company's own currency (core/currency.php).
if (!bmsIsDefaultCurrency()) { $lk_currency = [['value' => bmsCompanyCurrency(), 'label' => bmsCompanyCurrency()]]; }
$lk_categories    = array_map(fn($c) => ['value' => (string)$c['category_id'], 'label' => $c['category_name']], $categories);
$lk_years = [];
for ($y = (int)date('Y') + 1; $y >= 1950; $y--) { $lk_years[] = ['value' => (string)$y, 'label' => (string)$y]; }

// Active WHT rates for the customer "Default WHT" picker (auto-fills on their payments).
$cust_wht_rates = $pdo->query("SELECT rate_id, rate_name, rate_percentage FROM tax_rates WHERE tax_kind = 'wht' AND status = 'active' ORDER BY rate_percentage")->fetchAll(PDO::FETCH_ASSOC);

// Phase 14 (pos_upgrade_plan.md §8) — selling price tiers. The picker only
// shows when the tenant is entitled to pos_advanced AND more than the seeded
// default group exists (nothing to choose between otherwise).
$cust_price_groups_enabled = canView('pos_advanced');
$cust_price_groups = $cust_price_groups_enabled
    ? $pdo->query("SELECT price_group_id, name, is_default FROM price_groups WHERE status = 'active' ORDER BY is_default DESC, name ASC")->fetchAll(PDO::FETCH_ASSOC)
    : [];

// Get projects for linking — admins see all; non-admins see only their assigned projects
$projects = [];
if (projectsModuleActive()) {
    if (isAdmin()) {
        $projects = $pdo->query("SELECT project_id, project_name FROM projects WHERE status = 'active' ORDER BY project_name")->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $assigned = array_filter(array_map('intval', $_SESSION['scope']['projects'] ?? []));
        if (!empty($assigned)) {
            $ph = implode(',', array_fill(0, count($assigned), '?'));
            $stmt = $pdo->prepare("SELECT project_id, project_name FROM projects WHERE status = 'active' AND project_id IN ($ph) ORDER BY project_name");
            $stmt->execute($assigned);
            $projects = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
    }
}

// Simple POS (2026-09-17 request, mirrors products_simple_pos_plan.md's
// $simpleProductForm exactly): a much shorter, single-area Add/Edit Customer
// form for a small shop with no accountant — Name/Phone/Credit Limit/Notes
// only. A superadmin can re-enable the full 4-tab form per tenant via
// "Advanced Customer" (advancedCustomerEnabled(), core/pos_nav.php) even
// while Simple Mode is on.
require_once __DIR__ . '/../../../core/pos_nav.php';
$simpleCustomerForm = posSimpleModeEnabled() && !advancedCustomerEnabled();
// Actions-menu rules for View Orders / View Invoices are Smart BMS only. Not the
// same as !$simpleCustomerForm: Smart POS with "Advanced Customer" on has that too.
$isSmartBms = !posSimpleModeEnabled();

?>

<div class="container-fluid mt-4">
    <!-- Print Header (Visible only when printing) -->
    <div class="d-none d-print-block">
        <div style="text-align:center; padding: 20px 0; border-bottom: 3px solid #0d6efd; margin-bottom: 20px;">
            
            <h2 style="color: #495057; font-weight: 600; text-transform: uppercase; margin: 5px 0; font-size: 16pt; letter-spacing: 2px;"><?= htmlspecialchars(t('Official Customers Report')) ?></h2>
            <p style="color: #6c757d; margin: 0; font-size: 10pt;"><?= htmlspecialchars(t('Generated on:')) ?> <?= date('d/m/Y H:i') ?></p>
        </div>
    </div>

    <!-- Page Header -->
    <div class="row mb-3 mb-md-4">
        <div class="col-12">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
                <div class="flex-grow-1">
                    <h2 class="mb-0 fs-4 fs-md-3 fw-bold text-nowrap"><i class="bi bi-people"></i> <?= t('Customer Management') ?></h2>
                    <p class="text-muted mb-0 d-none d-md-block small mt-1"><?= t('Manage your customers and client relationships') ?></p>
                </div>
                <div class="d-flex align-items-center gap-2">
                    <?php if ($can_create_customers): ?>
                    <button type="button" class="btn btn-primary btn-sm px-3 shadow-sm text-nowrap" style="border-radius: 6px;" data-bs-toggle="modal" data-bs-target="#addCustomerModal">
                        <i class="bi bi-plus-circle me-1"></i> <?= t('Add New Customer') ?>
                    </button>
                    <?php endif; ?>
                </div>
            </div>
            <hr class="d-md-none mt-2 mb-0 opacity-25">
        </div>
    </div>

    <?php
    // Platform root only: new companies that look like an existing customer (service_plans_plan.md Phase 4, D4).
    require_once __DIR__ . '/../../../core/vendor_context.php';
    if (isPlatformVendorContext()):
    ?>
    <div class="card shadow-sm mb-4 d-none d-print-none" id="platformMatchCard" style="border:1px solid #b6ccfe;">
        <div class="card-header border-bottom" style="background:#e7f0ff;">
            <h6 class="mb-0 fw-bold text-primary"><i class="bi bi-globe"></i> <?= t('Platform company') ?> — <?= t('is this an existing customer?') ?></h6>
            <small class="text-muted"><?= t('These companies registered with the same phone or email as a customer you already have. Choose the right customer, or create a new one.') ?></small>
        </div>
        <div class="card-body" id="platformMatchBody"></div>
    </div>
    <script>
    $(function () {
        const URL_ = '<?= buildUrl('api/platform/platform_match_review.php') ?>', CSRF_ = <?= json_encode(csrf_token()) ?>;
        const T = <?= json_encode([
            'link' => t('Link'), 'create' => t('Create new customer'), 'registered' => t('Registered'),
            'noMatch' => t('The look-alike customers are gone. Create a new customer for this company.'),
            'linkQ' => t('Link this company to %s?'), 'createQ' => t('Create a new customer for this company?'),
            'createTxt' => t('Only do this if it is a different client from the customers listed.'),
            'yes' => t('Yes'), 'cancel' => t('Cancel'), 'error' => t('Error'),
        ]) ?>;
        const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
        function render(r) {
            const items = r.items || [];
            $('#platformMatchCard').toggleClass('d-none', !items.length);
            $('#platformMatchBody').html(items.map(it => {
                const t = it.tenant;
                const matches = (it.matches || []).map(m => `<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 border rounded p-2 mb-1">
                    <div><span class="fw-bold">${esc(m.customer_name)}</span> <small class="text-muted">${esc(m.customer_code || '')}${m.phone ? ' · ' + esc(m.phone) : ''}${m.email ? ' · ' + esc(m.email) : ''}</small></div>
                    ${r.can_edit ? `<button type="button" class="btn btn-sm btn-outline-primary" data-pm-link="${it.alert_id}" data-cid="${m.customer_id}" data-code="${esc(m.customer_code || '')}"><i class="bi bi-link-45deg"></i> ${T.link}</button>` : ''}
                </div>`).join('') || `<div class="small text-muted mb-1">${T.noMatch}</div>`;
                return `<div class="border rounded p-2 p-md-3 mb-2">
                    <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-2">
                        <div><div class="fw-bold">${esc(t.company_name)} <span class="text-primary">· ${esc(t.subdomain)}</span></div>
                        <small class="text-muted">${esc(t.owner)}${t.phone ? ' · ' + esc(t.phone) : ''}${t.email ? ' · ' + esc(t.email) : ''} · ${T.registered} ${esc(String(it.created_at || '').slice(0, 10))}</small></div>
                        ${r.can_create ? `<button type="button" class="btn btn-sm btn-primary" data-pm-create="${it.alert_id}"><i class="bi bi-plus-circle"></i> ${T.create}</button>` : ''}
                    </div>${matches}</div>`;
            }).join(''));
        }
        const load = () => $.getJSON(URL_).done(r => { if (r.success) render(r); });
        const post = data => $.ajax({ url: URL_, type: 'POST', dataType: 'json', data: Object.assign({ _csrf: CSRF_ }, data) })
            .done(r => { load(); if (r.success) Swal.fire({ icon: 'success', title: r.message, timer: 2000, showConfirmButton: false });
                         else Swal.fire({ icon: 'error', title: T.error, text: r.message }); })
            .fail(x => { load(); Swal.fire({ icon: 'error', title: T.error, text: (x.responseJSON || {}).message || '' }); });
        $(document).on('click', '[data-pm-link]', function () {
            const d = $(this).data();
            Swal.fire({ title: T.linkQ.replace('%s', d.code), icon: 'question', showCancelButton: true, confirmButtonColor: '#0d6efd',
                confirmButtonText: T.yes, cancelButtonText: T.cancel })
                .then(x => { if (x.isConfirmed) post({ action: 'link', alert_id: d.pmLink, customer_id: d.cid }); });
        });
        $(document).on('click', '[data-pm-create]', function () {
            const id = $(this).data('pmCreate');
            Swal.fire({ title: T.createQ, text: T.createTxt, icon: 'question', showCancelButton: true, confirmButtonColor: '#0d6efd',
                confirmButtonText: T.yes, cancelButtonText: T.cancel })
                .then(x => { if (x.isConfirmed) post({ action: 'create', alert_id: id }); });
        });
        load();
    });
    </script>
    <?php endif; ?>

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

    <style>
        .custom-stat-card { background-color: #d1e7dd !important; }   /* cards without .stat-edge keep the old green */
    </style>

    <?php if ($attention): ?>
    <div class="alert border-0 shadow-sm d-flex flex-wrap align-items-center gap-2 mb-4 d-print-none" style="background:#fff9e6; border-left:5px solid #ffc107 !important; border-radius:10px;">
        <i class="bi bi-funnel-fill fs-5 text-warning"></i>
        <div class="flex-grow-1">
            <strong><?= t('Showing only customers that need attention') ?></strong>
            <span class="text-muted small d-block"><?= t("Over credit limit — unpaid invoice balance exceeds the customer's credit limit.") ?></span>
        </div>
        <a href="<?= getUrl('customers') ?>" class="btn btn-sm btn-outline-secondary"><i class="bi bi-x-circle me-1"></i> <?= t('Show all customers') ?></a>
    </div>
    <?php endif; ?>

    <!-- Statistics Cards -->
    <div class="row mb-4" id="print-stats-cards">
        <div class="col-6 col-lg-3 mb-3">
            <div class="card custom-stat-card stat-edge shadow-sm border-0 h-100">
                <div class="card-body py-2 px-2 px-sm-3">
                    <div class="d-flex align-items-center h-100">
                        <div class="stat-icon-circle me-2 me-sm-3 d-none d-sm-flex">
                            <i class="bi bi-people"></i>
                        </div>
                        <div class="overflow-hidden flex-grow-1">
                            <p class="small mb-0 opacity-75 text-uppercase text-nowrap overflow-hidden" style="text-overflow: ellipsis; font-size: 0.65rem;"><?= t('Customers') ?></p>
                            <h4 class="mb-0 fw-bold auto-resize text-nowrap" id="stat-total-customers" style="font-size: 1.1rem;"><?= $total_customers ?></h4>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-6 col-lg-3 mb-3">
            <div class="card custom-stat-card stat-edge stat-edge-green shadow-sm border-0 h-100">
                <div class="card-body py-2 px-2 px-sm-3">
                    <div class="d-flex align-items-center h-100">
                        <div class="stat-icon-circle me-2 me-sm-3 d-none d-sm-flex">
                            <i class="bi bi-check-circle"></i>
                        </div>
                        <div class="overflow-hidden flex-grow-1">
                            <p class="small mb-0 opacity-75 text-uppercase text-nowrap overflow-hidden" style="text-overflow: ellipsis; font-size: 0.65rem;"><?= t('Active') ?></p>
                            <h4 class="mb-0 fw-bold auto-resize text-nowrap" id="stat-active-customers" style="font-size: 1.1rem;"><?= count($active_customers) ?></h4>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-6 col-lg-3 mb-3">
            <div class="card custom-stat-card stat-edge stat-edge-gray shadow-sm border-0 h-100">
                <div class="card-body py-2 px-2 px-sm-3">
                    <div class="d-flex align-items-center h-100">
                        <div class="stat-icon-circle me-2 me-sm-3 d-none d-sm-flex">
                            <i class="bi bi-pause-circle"></i>
                        </div>
                        <div class="overflow-hidden flex-grow-1">
                            <p class="small mb-0 opacity-75 text-uppercase text-nowrap overflow-hidden" style="text-overflow: ellipsis; font-size: 0.65rem;"><?= t('Inactive') ?></p>
                            <h4 class="mb-0 fw-bold auto-resize text-nowrap" id="stat-inactive-customers" style="font-size: 1.1rem;"><?= count($inactive_customers) ?></h4>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-6 col-lg-3 mb-3">
            <div class="card custom-stat-card stat-edge stat-edge-slate shadow-sm border-0 h-100">
                <div class="card-body py-2 px-2 px-sm-3">
                    <div class="d-flex align-items-center h-100">
                        <div class="stat-icon-circle me-2 me-sm-3 d-none d-sm-flex">
                            <i class="bi bi-x-circle"></i>
                        </div>
                        <div class="overflow-hidden flex-grow-1">
                            <p class="small mb-0 opacity-75 text-uppercase text-nowrap overflow-hidden" style="text-overflow: ellipsis; font-size: 0.65rem;"><?= t('Blacklisted') ?></p>
                            <h4 class="mb-0 fw-bold auto-resize text-nowrap" id="stat-blacklisted-customers" style="font-size: 1.1rem;"><?= count($blacklisted_customers) ?></h4>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Filters Section -->
    <div class="row mb-4">
        <div class="col-12">
            <div class="card shadow-sm border-0">
                <div class="card-header bg-light d-flex justify-content-between align-items-center">
                    <h6 class="mb-0 fw-bold text-dark"><i class="bi bi-funnel"></i> <?= t('Filters & Search') ?></h6>
                    <button class="btn btn-sm btn-outline-secondary border-0" type="button" data-bs-toggle="collapse" data-bs-target="#filterCollapse">
                        <i class="bi bi-chevron-down"></i>
                    </button>
                </div>
                <div class="collapse show" id="filterCollapse">
                    <div class="card-body">
                        <div class="row g-3">
                            <div class="<?= $simpleCustomerForm ? 'col-12 col-md-4' : 'col-6 col-md-3' ?>">
                                <label for="statusFilter" class="form-label small fw-bold"><?= t('Status') ?></label>
                                <select class="form-select" id="statusFilter" name="statusFilter">
                                    <option value=""><?= t('All Status') ?></option>
                                    <option value="active"><?= t('Active') ?></option>
                                    <option value="inactive"><?= t('Inactive') ?></option>
                                    <option value="suspended"><?= t('Suspended') ?></option>
                                    <option value="blacklisted"><?= t('Blacklisted') ?></option>
                                </select>
                            </div>
                            <?php if (!$simpleCustomerForm): ?>
                            <div class="col-6 col-md-3">
                                <label for="categoryFilter" class="form-label small fw-bold"><?= t('Category') ?></label>
                                <select class="form-select select2-static" id="categoryFilter" name="categoryFilter">
                                    <option value=""><?= t('All Categories') ?></option>
                                    <?php foreach ($categories as $category): ?>
                                        <option value="<?= $category['category_id'] ?>"><?= caseFormat($category['category_name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-6 col-md-3">
                                <label for="countryFilter" class="form-label small fw-bold"><?= t('Country') ?></label>
                                <input type="text" class="form-control" id="countryFilter" name="countryFilter" placeholder="<?= t('Filter by country') ?>" autocomplete="off">
                            </div>
                            <div class="col-6 col-md-3">
                                <label for="cityFilter" class="form-label small fw-bold"><?= t('City') ?></label>
                                <input type="text" class="form-control" id="cityFilter" name="cityFilter" placeholder="<?= t('Filter by city') ?>" autocomplete="off">
                            </div>
                            <?php endif; ?>
                            <div class="col-md-12 d-flex flex-column flex-sm-row justify-content-end pt-2 gap-2">
                                <button type="button" class="btn btn-outline-secondary btn-sm px-3" onclick="clearFilters()">
                                    <i class="bi bi-arrow-clockwise"></i> <?= t('Clear') ?>
                                </button>
                                <button type="button" class="btn btn-primary btn-sm px-4" onclick="applyFilters()">
                                    <i class="bi bi-filter"></i> <?= t('Apply Filters') ?>
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Actions Section -->
    <div class="row mb-4">
        <div class="col-12">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
                <div class="d-flex flex-wrap align-items-center gap-2 flex-grow-1">
                    
                    <!-- Action Buttons -->
                    <div class="d-flex flex-wrap shadow-sm bg-white" style="border: 1px solid #dee2e6; border-radius: 8px; overflow: hidden;">
                        <button type="button" class="btn btn-white btn-sm fw-medium px-3 border-0" onclick="copyTable()" style="background: #fff; height: 38px;">
                            <i class="bi bi-clipboard text-info me-1"></i> <?= t('Copy') ?>
                        </button>
                        <div class="bg-light d-none d-sm-block" style="width: 1px; height: 38px;"></div>
                        <button type="button" class="btn btn-white btn-sm fw-medium px-3 border-0" onclick="exportCustomers()" style="background: #fff; height: 38px;">
                            <i class="bi bi-file-earmark-spreadsheet text-success me-1"></i> CSV
                        </button>
                        <div class="bg-light d-none d-sm-block" style="width: 1px; height: 38px;"></div>
                        <button type="button" class="btn btn-white btn-sm fw-medium px-3 border-0" onclick="printTable()" style="background: #fff; height: 38px;">
                            <i class="bi bi-printer text-primary me-1"></i> <?= t('Print') ?>
                        </button>
                        <?php if ($can_create_customers): ?>
                        <div class="bg-light d-none d-sm-block" style="width: 1px; height: 38px;"></div>
                        <button type="button" class="btn btn-white btn-sm fw-medium px-3 border-0" data-bs-toggle="modal" data-bs-target="#importCustomersModal" style="background: #fff; height: 38px;">
                            <i class="bi bi-upload text-info me-1"></i> <?= t('Import') ?>
                        </button>
                        <?php endif; ?>
                    </div>
                    
                    <!-- Toolbar -->
                    <div class="d-flex align-items-center gap-2 flex-grow-1">
                        <div class="d-flex align-items-center bg-white shadow-sm px-2 py-1" style="border: 1px solid #dee2e6; border-radius: 8px; height: 38px;">
                            <span class="small text-muted me-2 text-nowrap"><?= t('Show:') ?></span>
                            <select class="form-select form-select-sm border-0 fw-bold p-0" style="width: 45px; background: transparent;" onchange="$('#customersTable').DataTable().page.len(this.value).draw();">
                                <option value="10">10</option>
                                <option value="25" selected>25</option>
                                <option value="50">50</option>
                                <option value="100">100</option>
                                <option value="-1"><?= t('All') ?></option>
                            </select>
                        </div>
                        <div class="input-group input-group-sm shadow-sm flex-grow-1" style="border-radius: 8px; overflow: hidden; border: 1px solid #dee2e6; height: 38px; min-width: 150px; max-width: 350px;">
                            <span class="input-group-text bg-white border-0"><i class="bi bi-search text-muted"></i></span>
                            <input type="text" class="form-control border-0" id="searchCustomers" placeholder="<?= t('Search customers...') ?>" onkeyup="quickSearch()">
                        </div>
                    </div>
                </div>
                <div class="d-none d-xl-block">
                    <span class="badge bg-success-soft text-success border border-success px-3 py-2 rounded-pill shadow-sm">
                        <i class="bi bi-check-circle-fill me-1"></i> <?= $total_customers ?> <?= t('records') ?>
                    </span>
                </div>
            </div>
        </div>
    </div>

    <!-- Record Section -->
    <div class="row">
        <div class="col-12">
            <div class="card border-0 shadow-sm" style="width: 100% !important;">
                <div class="card-header bg-white py-3 border-bottom d-flex justify-content-between align-items-center">
                    <h5 class="mb-0 fw-bold text-dark"><?= t('Customers Records') ?></h5>
                    <div class="btn-group shadow-sm d-none d-md-flex" role="group">
                        <button type="button" class="btn btn-light btn-sm border" onclick="toggleView('table')" id="btn-table-view" title="<?= t('Table View') ?>">
                            <i class="bi bi-table"></i>
                        </button>
                        <button type="button" class="btn btn-light btn-sm border" onclick="toggleView('card')" id="btn-card-view" title="<?= t('Card View') ?>">
                            <i class="bi bi-grid"></i>
                        </button>
                    </div>
                </div>
                <div class="card-body p-0">
                    <div id="form-message" class="mx-3 mt-3"></div>

                    <?php if (count($customers) > 0): ?>
                        <!-- Table View -->
                        <div id="tableView" class="table-responsive">
                            <table id="customersTable" class="table table-hover align-middle mb-0" style="width: 100% !important;">
                                <thead>
                                    <?php $__rs = $simpleCustomerForm ? '1' : '2'; ?>
                                    <tr class="bg-light">
                                        <th rowspan="<?= $__rs ?>" class="align-middle ps-3" style="width:55px;"><?= htmlspecialchars(t('S/NO')) ?></th>
                                        <th rowspan="<?= $__rs ?>" class="align-middle ps-3"><?= t('Code') ?></th>
                                        <th rowspan="<?= $__rs ?>" class="align-middle"><?= t('Customer Name') ?></th>
                                        <th rowspan="<?= $__rs ?>" class="align-middle"><?= t('Contact Info') ?></th>
                                        <?php if (!$simpleCustomerForm): ?>
                                        <th rowspan="2" class="align-middle"><?= t('Address') ?></th>
                                        <th rowspan="2" class="align-middle"><?= t('Category') ?></th>
                                        <th colspan="3" class="text-center border-bottom"><?= t('Activity Summary') ?></th>
                                        <th rowspan="2" class="align-middle"><?= t('Financial Balance') ?></th>
                                        <?php endif; ?>
                                        <th rowspan="<?= $__rs ?>" class="align-middle text-center"><?= t('Status') ?></th>
                                        <th rowspan="<?= $__rs ?>" class="align-middle text-end pe-3"><?= t('Actions') ?></th>
                                    </tr>
                                    <?php if (!$simpleCustomerForm): ?>
                                    <tr class="bg-light border-top">
                                        <th class="text-center small fw-bold text-uppercase py-1" style="font-size: 0.65rem; color: #666;"><?= t('Orders') ?></th>
                                        <th class="text-center small fw-bold text-uppercase py-1" style="font-size: 0.65rem; color: #666;"><?= t('Invoices') ?></th>
                                        <th class="text-center small fw-bold text-uppercase py-1" style="font-size: 0.65rem; color: #666;"><?= t('Pending') ?></th>
                                    </tr>
                                    <?php endif; ?>
                                </thead>
                                <tbody>
                                    <!-- Loaded via AJAX -->
                                </tbody>
                            </table>
                        </div>
                        
                        <!-- Card View (Hidden by default) -->
                        <div id="cardView" class="row g-3 p-3 d-none">
                            <!-- Populated via DataTables drawCallback -->
                        </div>
                    <?php else: ?>
                        <div class="text-center py-5">
                            <i class="bi bi-people" style="font-size: 4rem; color: #6c757d;"></i>
                            <h4 class="mt-3 text-muted"><?= t('No Customers Found') ?></h4>
                            <p class="text-muted"><?= t('Get started by adding your first customer.') ?></p>
                            <?php if ($can_create_customers): ?>
                            <button type="button" class="btn btn-primary mt-2" data-bs-toggle="modal" data-bs-target="#addCustomerModal">
                                <i class="bi bi-plus-circle"></i> <?= t('Add Your First Customer') ?>
                            </button>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Add Customer Modal -->
<?php if ($can_create_customers): ?>
<div class="modal fade" id="addCustomerModal" tabindex="-1" aria-labelledby="addCustomerModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title" id="addCustomerModalLabel">
                    <i class="bi bi-plus-circle"></i> <?= t('Add New Customer') ?>
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= t('Close') ?>"></button>
            </div>
            <form id="addCustomerForm" autocomplete="off" novalidate>
                <div class="modal-body">
                    <div id="add-customer-message" class="mb-3"></div>

                    <?php if ($simpleCustomerForm): ?>
                    <!-- Simple POS — single-area Add Customer form (2026-09-17 request) -->
                    <div class="row">
                        <div class="col-md-7 mb-3">
                            <label for="customer_name" class="form-label fw-bold"><?= t('Customer Name') ?> <span class="text-danger">*</span></label>
                            <input type="text" class="form-control form-control-lg" id="customer_name" name="customer_name" required placeholder="<?= t('Enter customer name') ?>">
                        </div>
                        <div class="col-md-5 mb-3">
                            <label for="phone" class="form-label fw-bold"><?= t('Phone Number') ?></label>
                            <input type="text" class="form-control form-control-lg" id="phone" name="phone" placeholder="+255 123 456 789">
                        </div>
                        <div class="col-md-5 mb-3">
                            <label for="credit_limit" class="form-label"><?= t('Credit Limit') ?> <span class="text-muted small">(<?= t('optional') ?>)</span></label>
                            <input type="number" class="form-control" id="credit_limit" name="credit_limit" placeholder="0.00" step="0.01">
                        </div>
                        <div class="col-md-12 mb-3">
                            <label for="description" class="form-label"><?= t('Notes') ?> <span class="text-muted small">(<?= t('optional') ?>)</span></label>
                            <textarea class="form-control" id="description" name="description" rows="2" placeholder="<?= t('Anything worth remembering — where they live, how to reach them, etc.') ?>"></textarea>
                        </div>
                    </div>
                    <input type="hidden" name="customer_type" value="individual">
                    <?php else: ?>
                    <ul class="nav nav-tabs mb-3" id="customerTabs" role="tablist">
                        <li class="nav-item" role="presentation">
                            <button class="nav-link active" id="basic-tab" data-bs-toggle="tab" data-bs-target="#tab-basic" type="button" role="tab"><?= t('Basic Info') ?></button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link" id="contact-tab" data-bs-toggle="tab" data-bs-target="#tab-contact" type="button" role="tab"><?= t('Contact Details') ?></button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link" id="address-tab" data-bs-toggle="tab" data-bs-target="#tab-address" type="button" role="tab"><?= t('Address') ?></button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link" id="financial-tab" data-bs-toggle="tab" data-bs-target="#tab-financial" type="button" role="tab"><?= t('Financial') ?></button>
                        </li>
                    </ul>

                    <div class="tab-content" id="customerTabContent">
                        <!-- Basic Information Tab -->
                        <div class="tab-pane fade show active" id="tab-basic" role="tabpanel">
                            <div class="row">
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="customer_name" class="form-label"><?= t('Customer Name') ?> <span class="text-danger">*</span></label>
                                    <input type="text" class="form-control" id="customer_name" name="customer_name" required placeholder="<?= t('Enter customer name') ?>">
                                </div>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="company_name" class="form-label"><?= t('Company Name') ?></label>
                                    <input type="text" class="form-control" id="company_name" name="company_name" placeholder="<?= t('Company name (if different)') ?>">
                                </div>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="acronym" class="form-label"><?= t('Acronym') ?></label>
                                    <input type="text" class="form-control" id="acronym" name="acronym" placeholder="<?= t('Enter acronym (e.g. BMS)') ?>">
                                </div>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="logo" class="form-label"><?= t('Company Logo') ?></label>
                                    <input type="file" class="form-control" id="logo" name="logo" accept="image/*">
                                </div>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="category_id" class="form-label"><?= t('Category') ?></label>
                                    <?= renderOtherSelect('category_id', 'category_id', $lk_categories, '', 'category_other', t('Select Category')) ?>
                                </div>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="customer_type" class="form-label"><?= t('Customer Type') ?></label>
                                    <?= renderOtherSelect('customer_type', 'customer_type', $lk_customer_type, 'business', 'customer_type_other', t('Select Type')) ?>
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
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="year" class="form-label"><?= t('Year') ?> <span class="text-danger">*</span></label>
                                    <?= renderOtherSelect('year', 'year', $lk_years, '', 'year_other', t('Select Year'), true) ?>
                                </div>
                                <?php if (projectsModuleActive()): ?>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="project_id" class="form-label"><?= t('Linked Project (Optional)') ?></label>
                                    <select class="form-select select2-static" id="project_id" name="project_id">
                                        <option value="">-- <?= t('No Project') ?> --</option>
                                        <?php foreach ($projects as $project): ?>
                                        <option value="<?= $project['project_id'] ?>"><?= caseFormat($project['project_name']) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <?php endif; ?>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="credit_limit" class="form-label"><?= t('Credit Limit') ?></label>
                                    <input type="number" class="form-control" id="credit_limit" name="credit_limit" placeholder="0.00" step="0.01">
                                </div>
                                <?php if ($cust_price_groups_enabled && count($cust_price_groups) > 1): ?>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="default_price_group_id" class="form-label"><?= t('Price Group') ?></label>
                                    <select class="form-select select2-static" id="default_price_group_id" name="default_price_group_id">
                                        <option value=""><?= t('None') ?></option>
                                        <?php foreach ($cust_price_groups as $pg): ?>
                                        <option value="<?= (int)$pg['price_group_id'] ?>"><?= caseFormat($pg['name']) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <?php endif; ?>
                                <div class="col-12 mb-3">
                                    <label for="add_description" class="form-label"><?= t('Description') ?></label>
                                    <textarea class="form-control" id="add_description" name="description" rows="2" placeholder="<?= t('Customer description or notes') ?>"></textarea>
                                </div>
                            </div>
                        </div>

                        <!-- Contact Details Tab -->
                        <div class="tab-pane fade" id="tab-contact" role="tabpanel">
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

                        <!-- Address Tab -->
                        <div class="tab-pane fade" id="tab-address" role="tabpanel">
                            <div class="row">
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="country" class="form-label"><?= t('Country') ?></label>
                                    <input type="text" class="form-control" id="country" name="country" placeholder="<?= t('Country') ?>" value="Tanzania">
                                </div>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="state" class="form-label"><?= t('Region') ?></label>
                                    <input type="text" class="form-control" id="state" name="state" placeholder="<?= t('Region') ?>">
                                </div>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="city" class="form-label"><?= t('District') ?></label>
                                    <input type="text" class="form-control" id="city" name="city" placeholder="<?= t('District') ?>">
                                </div>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="ward" class="form-label"><?= t('Ward') ?></label>
                                    <input type="text" class="form-control" id="ward" name="ward" placeholder="<?= t('Ward') ?>">
                                </div>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="village" class="form-label"><?= t('Street/Village') ?></label>
                                    <input type="text" class="form-control" id="village" name="village" placeholder="<?= t('Street/Village') ?>">
                                </div>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="postal_code" class="form-label"><?= t('Postal Code') ?></label>
                                    <input type="text" class="form-control" id="postal_code" name="postal_code" placeholder="<?= t('Postal code') ?>">
                                </div>
                                <div class="col-12 mb-3">
                                    <label for="add_address" class="form-label"><?= t('Physical Address') ?></label>
                                    <textarea class="form-control" id="add_address" name="address" rows="2" placeholder="<?= t('Physical / street address') ?>"></textarea>
                                </div>
                                <div class="col-12 mb-3">
                                    <label for="add_postal_address" class="form-label"><?= t('Postal Address') ?></label>
                                    <input type="text" class="form-control" id="add_postal_address" name="postal_address" placeholder="<?= t('P.O. Box or postal address') ?>">
                                </div>
                            </div>
                        </div>

                        <!-- Financial Tab -->
                        <div class="tab-pane fade" id="tab-financial" role="tabpanel">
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
                                        <?php foreach ($cust_wht_rates as $w): $pct = rtrim(rtrim(number_format((float)$w['rate_percentage'], 2), '0'), '.'); ?>
                                        <option value="<?= (int)$w['rate_id'] ?>"><?= caseFormat($w['rate_name']) ?> (<?= $pct ?>%)</option>
                                        <?php endforeach; ?>
                                    </select>
                                    <div class="form-text"><?= t("Auto-fills WHT when recording this customer's payments.") ?></div>
                                </div>
                                <div class="col-6 col-md-6 mb-3">
                                    <label for="payment_terms" class="form-label"><?= t('Payment Terms') ?></label>
                                    <?= renderOtherSelect('payment_terms', 'payment_terms', $lk_payment_terms, '30_days', 'payment_terms_other', t('Select Terms')) ?>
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
                                <div class="col-md-12 mb-3">
                                    <label for="add_bank_address" class="form-label"><?= t('Bank Address') ?></label>
                                    <textarea class="form-control" id="add_bank_address" name="bank_address" rows="2" placeholder="<?= t('Bank address details') ?>"></textarea>
                                </div>
                            </div>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= t('Cancel') ?></button>
                    <button type="submit" class="btn btn-primary">
                        <i class="bi bi-check-circle"></i> <?= t('Save Customer') ?>
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Import Customers Modal -->
<div class="modal fade" id="importCustomersModal" tabindex="-1" aria-labelledby="importCustomersModalLabel" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header bg-info text-white">
                <h5 class="modal-title" id="importCustomersModalLabel">
                    <i class="bi bi-upload"></i> <?= t('Import Customers') ?>
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= t('Close') ?>"></button>
            </div>
            <form id="importCustomersForm" enctype="multipart/form-data" autocomplete="off">
                <div class="modal-body">
                    <div id="import-message" class="mb-3"></div>

                    <div class="alert alert-info">
                        <h6><i class="bi bi-info-circle"></i> <?= t('Import Instructions:') ?></h6>
                        <ul class="mb-0">
                            <li><?= t('Download the template file first') ?></li>
                            <li><?= t('Fill in the customer data') ?></li>
                            <li><?= t('Upload the completed file') ?></li>
                            <li><?= t('File must be in CSV format') ?></li>
                            <li><?= t('Maximum file size: 5MB') ?></li>
                        </ul>
                    </div>

                    <div class="mb-3">
                        <label for="import_file" class="form-label"><?= t('Select CSV File') ?> <span class="text-danger">*</span></label>
                        <input type="file" class="form-control" id="import_file" name="import_file" accept=".csv" required>
                    </div>

                    <div class="mb-3">
                        <label for="import_action" class="form-label"><?= t('Import Action') ?></label>
                        <select class="form-select" id="import_action" name="import_action">
                            <option value="add_new"><?= t('Add New Customers Only') ?></option>
                            <option value="update_existing"><?= t('Update Existing Customers') ?></option>
                            <option value="add_update"><?= t('Add New & Update Existing') ?></option>
                        </select>
                    </div>

                    <div class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" id="skip_errors" name="skip_errors">
                        <label class="form-check-label" for="skip_errors">
                            <?= t('Skip rows with errors and continue') ?>
                        </label>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" onclick="downloadTemplate()">
                        <i class="bi bi-download"></i> <?= t('Download Template') ?>
                    </button>
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= t('Cancel') ?></button>
                    <button type="submit" class="btn btn-info">
                        <i class="bi bi-upload"></i> <?= t('Import Customers') ?>
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Quick Edit Customer Modal -->
    <div class="modal fade" id="editCustomerModal" tabindex="-1" aria-labelledby="editCustomerModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header bg-primary text-white">
                    <h5 class="modal-title" id="editCustomerModalLabel">
                        <i class="bi bi-pencil-square"></i> <?= t('Edit Customer Details') ?>
                    </h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= t('Close') ?>"></button>
                </div>
                <form id="editCustomerForm" autocomplete="off" novalidate>
                    <div class="modal-body">
                        <div id="edit-customer-message" class="mb-3"></div>
                        <input type="hidden" id="edit_customer_id" name="customer_id">

                        <?php if ($simpleCustomerForm): ?>
                        <!-- Simple POS — single-area Edit Customer form (2026-09-17 request).
                             Every field NOT shown here still rides along as a hidden input,
                             pre-filled by editCustomer()'s own population code with whatever
                             is already stored — editing a customer in Simple mode must never
                             silently wipe data entered while Advanced Customer was on (or
                             before Simple Mode existed). Only Name/Phone/Credit Limit/Notes
                             are ever actually changed here. -->
                        <div class="row">
                            <div class="col-md-7 mb-3">
                                <label for="edit_customer_name" class="form-label fw-bold"><?= t('Customer Name') ?> <span class="text-danger">*</span></label>
                                <input type="text" class="form-control form-control-lg" id="edit_customer_name" name="customer_name" required placeholder="<?= t('Enter customer name') ?>">
                            </div>
                            <div class="col-md-5 mb-3">
                                <label for="edit_phone" class="form-label fw-bold"><?= t('Phone Number') ?></label>
                                <input type="text" class="form-control form-control-lg" id="edit_phone" name="phone" placeholder="+255 123 456 789">
                            </div>
                            <div class="col-md-5 mb-3">
                                <label for="edit_credit_limit" class="form-label"><?= t('Credit Limit') ?> <span class="text-muted small">(<?= t('optional') ?>)</span></label>
                                <input type="number" class="form-control" id="edit_credit_limit" name="credit_limit" step="0.01" placeholder="0.00">
                            </div>
                            <div class="col-md-12 mb-3">
                                <label for="edit_description" class="form-label"><?= t('Notes') ?> <span class="text-muted small">(<?= t('optional') ?>)</span></label>
                                <textarea class="form-control" id="edit_description" name="description" rows="2" placeholder="<?= t('Anything worth remembering — where they live, how to reach them, etc.') ?>"></textarea>
                            </div>
                        </div>
                        <!-- Preserved, not shown: whatever this customer already has for every
                             advanced field stays exactly as-is on save (see comment above). -->
                        <input type="hidden" id="edit_company_name" name="company_name">
                        <input type="hidden" id="edit_acronym" name="acronym">
                        <input type="hidden" id="edit_category_id" name="category_id">
                        <input type="hidden" id="edit_customer_type" name="customer_type">
                        <input type="hidden" id="edit_status" name="status">
                        <input type="hidden" id="edit_year" name="year">
                        <input type="hidden" id="edit_project_id" name="project_id">
                        <input type="hidden" id="edit_default_price_group_id" name="default_price_group_id">
                        <input type="hidden" id="edit_contact_person" name="contact_person">
                        <input type="hidden" id="edit_contact_title" name="contact_title">
                        <input type="hidden" id="edit_email" name="email">
                        <input type="hidden" id="edit_company_email" name="company_email">
                        <input type="hidden" id="edit_mobile" name="mobile">
                        <input type="hidden" id="edit_fax" name="fax">
                        <input type="hidden" id="edit_website" name="website">
                        <input type="hidden" id="edit_country" name="country">
                        <input type="hidden" id="edit_state" name="state">
                        <input type="hidden" id="edit_city" name="city">
                        <input type="hidden" id="edit_ward" name="ward">
                        <input type="hidden" id="edit_village" name="village">
                        <input type="hidden" id="edit_postal_code" name="postal_code">
                        <input type="hidden" id="edit_address" name="address">
                        <input type="hidden" id="edit_postal_address" name="postal_address">
                        <input type="hidden" id="edit_tax_id" name="tax_id">
                        <input type="hidden" id="edit_vat_number" name="vat_number">
                        <input type="hidden" id="edit_default_wht_rate_id" name="default_wht_rate_id">
                        <input type="hidden" id="edit_payment_terms" name="payment_terms">
                        <input type="hidden" id="edit_currency" name="currency">
                        <input type="hidden" id="edit_bank_name" name="bank_name">
                        <input type="hidden" id="edit_bank_account" name="bank_account">
                        <input type="hidden" id="edit_bank_address" name="bank_address">
                        <?php else: ?>
                        <!-- Nav tabs for Edit -->
                        <ul class="nav nav-tabs mb-3" id="editCustomerTabs" role="tablist">
                            <li class="nav-item" role="presentation">
                                <button class="nav-link active" id="edit-basic-tab" data-bs-toggle="tab" data-bs-target="#edit-basic" type="button" role="tab"><?= t('Basic Info') ?></button>
                            </li>
                            <li class="nav-item" role="presentation">
                                <button class="nav-link" id="edit-contact-tab" data-bs-toggle="tab" data-bs-target="#edit-contact" type="button" role="tab"><?= t('Contact Details') ?></button>
                            </li>
                            <li class="nav-item" role="presentation">
                                <button class="nav-link" id="edit-address-tab" data-bs-toggle="tab" data-bs-target="#edit-address" type="button" role="tab"><?= t('Address') ?></button>
                            </li>
                            <li class="nav-item" role="presentation">
                                <button class="nav-link" id="edit-financial-tab" data-bs-toggle="tab" data-bs-target="#edit-financial" type="button" role="tab"><?= t('Financial') ?></button>
                            </li>
                        </ul>

                        <div class="tab-content" id="editCustomerTabsContent">
                            <!-- Basic Information Tab -->
                            <div class="tab-pane fade show active" id="edit-basic" role="tabpanel">
                                <div class="row">
                                    <div class="col-6 col-md-6 mb-3">
                                        <label for="edit_customer_name" class="form-label"><?= t('Customer Name') ?> <span class="text-danger">*</span></label>
                                        <input type="text" class="form-control" id="edit_customer_name" name="customer_name" required placeholder="<?= t('Enter customer name') ?>">
                                    </div>
                                    <div class="col-6 col-md-6 mb-3">
                                        <label for="edit_company_name" class="form-label"><?= t('Company Name') ?></label>
                                        <input type="text" class="form-control" id="edit_company_name" name="company_name" placeholder="<?= t('Company name (if different)') ?>">
                                    </div>
                                    <div class="col-6 col-md-6 mb-3">
                                        <label for="edit_acronym" class="form-label"><?= t('Acronym') ?></label>
                                        <input type="text" class="form-control" id="edit_acronym" name="acronym" placeholder="<?= t('Enter acronym (e.g. BMS)') ?>">
                                    </div>
                                    <div class="col-6 col-md-6 mb-3">
                                        <label for="edit_logo" class="form-label"><?= t('Company Logo') ?></label>
                                        <input type="file" class="form-control" id="edit_logo" name="logo" accept="image/*">
                                        <div id="logo_container" class="mt-2" style="display:none;">
                                            <img id="edit_logo_preview" src="" alt="<?= htmlspecialchars(t('Logo')) ?>" class="img-thumbnail" style="height: 50px;">
                                            <button type="button" class="btn btn-sm btn-danger remove-logo-btn" onclick="$('#edit_logo_preview').attr('src', ''); $('#logo_container').hide(); $('#remove_logo').val('1');"><i class="bi bi-trash"></i></button>
                                            <input type="hidden" id="remove_logo" name="remove_logo" value="0">
                                        </div>
                                    </div>
                                    <div class="col-6 col-md-6 mb-3">
                                        <label for="edit_category_id" class="form-label"><?= t('Category') ?></label>
                                        <?= renderOtherSelect('edit_category_id', 'category_id', $lk_categories, '', 'category_other', t('Select Category')) ?>
                                    </div>
                                    <div class="col-6 col-md-6 mb-3">
                                        <label for="edit_customer_type" class="form-label"><?= t('Customer Type') ?></label>
                                        <?= renderOtherSelect('edit_customer_type', 'customer_type', $lk_customer_type, '', 'customer_type_other', t('Select Type')) ?>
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
                                    <div class="col-6 col-md-6 mb-3">
                                        <label for="edit_year" class="form-label"><?= t('Year') ?> <span class="text-danger">*</span></label>
                                        <?= renderOtherSelect('edit_year', 'year', $lk_years, '', 'year_other', t('Select Year'), true) ?>
                                    </div>
                                    <?php if (projectsModuleActive()): ?>
                                    <div class="col-6 col-md-6 mb-3">
                                        <label for="edit_project_id" class="form-label"><?= t('Linked Project (Optional)') ?></label>
                                        <select class="form-select select2-static" id="edit_project_id" name="project_id">
                                            <option value="">-- <?= t('No Project') ?> --</option>
                                            <?php foreach ($projects as $project): ?>
                                            <option value="<?= $project['project_id'] ?>"><?= caseFormat($project['project_name']) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <?php endif; ?>
                                    <div class="col-6 col-md-6 mb-3">
                                        <label for="edit_credit_limit" class="form-label"><?= t('Credit Limit') ?></label>
                                        <input type="number" class="form-control" id="edit_credit_limit" name="credit_limit" step="0.01" placeholder="0.00">
                                    </div>
                                    <?php if ($cust_price_groups_enabled && count($cust_price_groups) > 1): ?>
                                    <div class="col-6 col-md-6 mb-3">
                                        <label for="edit_default_price_group_id" class="form-label"><?= t('Price Group') ?></label>
                                        <select class="form-select select2-static" id="edit_default_price_group_id" name="default_price_group_id">
                                            <option value=""><?= t('None') ?></option>
                                            <?php foreach ($cust_price_groups as $pg): ?>
                                            <option value="<?= (int)$pg['price_group_id'] ?>"><?= caseFormat($pg['name']) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <?php endif; ?>
                                    <div class="col-12 mb-3">
                                        <label for="edit_description" class="form-label"><?= t('Description') ?></label>
                                        <textarea class="form-control" id="edit_description" name="description" rows="2" placeholder="<?= t('Customer description or notes') ?>"></textarea>
                                    </div>
                                </div>
                            </div>

                            <!-- Contact Details Tab -->
                            <div class="tab-pane fade" id="edit-contact" role="tabpanel">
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

                            <!-- Address Tab -->
                            <div class="tab-pane fade" id="edit-address" role="tabpanel">
                                <div class="row">
                                    <div class="col-6 col-md-6 mb-3">
                                        <label for="edit_country" class="form-label"><?= t('Country') ?></label>
                                        <input type="text" class="form-control" id="edit_country" name="country" placeholder="<?= t('Country') ?>">
                                    </div>
                                    <div class="col-6 col-md-6 mb-3">
                                        <label for="edit_state" class="form-label"><?= t('Region') ?></label>
                                        <input type="text" class="form-control" id="edit_state" name="state" placeholder="<?= t('Region') ?>">
                                    </div>
                                    <div class="col-6 col-md-6 mb-3">
                                        <label for="edit_city" class="form-label"><?= t('District') ?></label>
                                        <input type="text" class="form-control" id="edit_city" name="city" placeholder="<?= t('District') ?>">
                                    </div>
                                    <div class="col-6 col-md-6 mb-3">
                                        <label for="edit_ward" class="form-label"><?= t('Ward') ?></label>
                                        <input type="text" class="form-control" id="edit_ward" name="ward" placeholder="<?= t('Ward') ?>">
                                    </div>
                                    <div class="col-6 col-md-6 mb-3">
                                        <label for="edit_village" class="form-label"><?= t('Street/Village') ?></label>
                                        <input type="text" class="form-control" id="edit_village" name="village" placeholder="<?= t('Street/Village') ?>">
                                    </div>
                                    <div class="col-6 col-md-6 mb-3">
                                        <label for="edit_postal_code" class="form-label"><?= t('Postal Code') ?></label>
                                        <input type="text" class="form-control" id="edit_postal_code" name="postal_code" placeholder="<?= t('Postal code') ?>">
                                    </div>
                                    <div class="col-12 mb-3">
                                        <label for="edit_address" class="form-label"><?= t('Physical Address') ?></label>
                                        <textarea class="form-control" id="edit_address" name="address" rows="2" placeholder="<?= t('Physical / street address') ?>"></textarea>
                                    </div>
                                    <div class="col-12 mb-3">
                                        <label for="edit_postal_address" class="form-label"><?= t('Postal Address') ?></label>
                                        <input type="text" class="form-control" id="edit_postal_address" name="postal_address" placeholder="<?= t('P.O. Box or postal address') ?>">
                                    </div>
                                </div>
                            </div>

                            <!-- Financial Tab -->
                            <div class="tab-pane fade" id="edit-financial" role="tabpanel">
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
                                            <?php foreach ($cust_wht_rates as $w): $pct = rtrim(rtrim(number_format((float)$w['rate_percentage'], 2), '0'), '.'); ?>
                                            <option value="<?= (int)$w['rate_id'] ?>"><?= caseFormat($w['rate_name']) ?> (<?= $pct ?>%)</option>
                                            <?php endforeach; ?>
                                        </select>
                                        <div class="form-text"><?= t("Auto-fills WHT when recording this customer's payments.") ?></div>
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
                                    <div class="col-md-12 mb-3">
                                        <label for="edit_bank_address" class="form-label"><?= t('Bank Address') ?></label>
                                        <textarea class="form-control" id="edit_bank_address" name="bank_address" rows="2" placeholder="<?= t('Bank address details') ?>"></textarea>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <?php endif; ?>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= t('Cancel') ?></button>
                        <button type="submit" class="btn btn-primary">
                            <i class="bi bi-check-circle"></i> <?= t('Update Customer') ?>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
<?php endif; ?>

<!-- Include DataTables and other scripts -->
<!-- Custom scripts for this page -->
<script src="https://cdnjs.cloudflare.com/ajax/libs/jszip/3.10.1/jszip.min.js"></script>
<script src="<?= getUrl('assets/js/location_cascade.js') ?>"></script>

<script>
// Location cascade engine — Tanzania gets defined dropdowns (Region→District→
// Ward→Street/Village), other countries fall back to free text automatically.
let addLocationCascade, editLocationCascade;
$(document).ready(function() {
    // Initialize DataTable Safely
    if (!$.fn.DataTable.isDataTable('#customersTable')) {
        // Handle quick action: Add Customer
        const urlParams = new URLSearchParams(window.location.search);
        if (urlParams.get('action') === 'add') {
            const addModal = new bootstrap.Modal(document.getElementById('addCustomerModal'));
            addModal.show();
            bmsCleanQuery(['action']);   // the form is open; a refresh must not reopen it
        }

        let table = $('#customersTable').DataTable({
            processing: true,
            serverSide: true,
            ajax: {
                url: '<?= buildUrl('api/get_customers_paged.php') ?>',
                data: function(d) {
                    d.status = $('#statusFilter').val();
                    <?php if (!$simpleCustomerForm): ?>
                    d.category = $('#categoryFilter').val();
                    d.country = $('#countryFilter').val();
                    d.city = $('#cityFilter').val();
                    <?php endif; ?>
                    d.attention = <?= $attention ? 1 : 0 ?>;
                },
                dataSrc: function(json) {
                    if (json.stats) {
                        $('#stat-total-customers').text(json.stats.total);
                        $('#stat-active-customers').text(json.stats.active);
                        $('#stat-inactive-customers').text(json.stats.inactive);
                        $('#stat-blacklisted-customers').text(json.stats.blacklisted);
                        $('#stat-total-records-badge').html('<i class="bi bi-check-circle-fill me-1"></i> ' + json.stats.total + ' records');
                    }
                    return json.data;
                }
            },
            columns: [
                BMSSerial.column({
                    className: 'text-center text-muted small fw-bold ps-3',
                    createdCell: (td) => $(td).attr('data-label', 'S/NO')
                }),
                { 
                    data: 'customer_code',
                    render: (data) => `<code>${safeOutput(data)}</code>`,
                    createdCell: (td) => $(td).attr('data-label', 'Code')
                },
                {
                    data: 'customer_name',
                    render: (data) => `<strong>${caseFormatJs(data)}</strong>`,
                    createdCell: (td) => $(td).attr('data-label', 'Customer Name')
                },
                {
                    data: null,
                    name: 'contact_person',
                    render: (data, t, row) => `
                        <div class="small text-muted" style="line-height: 1.1;">
                            ${row.contact_person ? '<span class="text-dark fw-bold">' + caseFormatJs(row.contact_person) + '</span><br>' : ''}
                            ${row.email ? '<i class="bi bi-envelope small"></i> ' + safeOutput(row.email.substring(0, 20)) + (row.email.length > 20 ? '...' : '') + '<br>' : ''}
                            ${row.phone || row.mobile ? '<i class="bi bi-telephone small"></i> ' + safeOutput(row.phone || row.mobile) : ''}
                        </div>
                    `,
                    createdCell: (td) => $(td).attr('data-label', 'Contact Info')
                },
                <?php if (!$simpleCustomerForm): ?>
                {
                    data: 'address',
                    render: (data, t, row) => `
                        <div class="small text-muted" style="max-width: 150px; line-height: 1.2;">
                            ${data ? caseFormatJs(data.substring(0, 40)) + '<br>' : ''}
                            <span class="fw-bold text-dark">${caseFormatJs(row.city || '')}${row.country ? ', ' + caseFormatJs(row.country) : ''}</span>
                        </div>
                    `,
                    createdCell: (td) => $(td).attr('data-label', 'Address')
                },
                {
                    data: 'category_name',
                    render: (data) => data ? `<span class="badge bg-secondary-subtle text-secondary border border-secondary border-opacity-25 px-2">${caseFormatJs(data)}</span>` : `<span class="text-muted small">${<?= json_encode(t('N/A')) ?>}</span>`,
                    createdCell: (td) => $(td).attr('data-label', 'Category')
                },
                {
                    data: 'total_orders',
                    className: 'text-center',
                    render: (data) => `<span class="badge bg-primary shadow-sm" style="min-width: 30px; border-radius: 6px;">${data}</span>`,
                    createdCell: (td) => $(td).attr('data-label', 'Orders')
                },
                {
                    data: 'total_invoices',
                    className: 'text-center',
                    render: (data) => `<span class="badge bg-info text-white shadow-sm" style="min-width: 30px; border-radius: 6px;">${data}</span>`,
                    createdCell: (td) => $(td).attr('data-label', 'Invoices')
                },
                {
                    data: 'pending_orders',
                    className: 'text-center',
                    render: (data) => `<span class="badge bg-warning text-dark shadow-sm" style="min-width: 30px; border-radius: 6px;">${data}</span>`,
                    createdCell: (td) => $(td).attr('data-label', 'Pending')
                },
                {
                    data: null,
                    name: 'total_unpaid',
                    render: (data, t, row) => `
                        <div class="p-1 px-2 rounded bg-light border border-opacity-10">
                            <div class="d-flex justify-content-between align-items-center gap-3">
                                <small class="text-muted fw-bold" style="font-size: 0.6rem;"><?= t('PAID') ?></small>
                                <span class="text-success fw-bold" style="font-size: 0.85rem;">${formatCurrency(row.total_paid).replace('<?= htmlspecialchars(bmsCompanyCurrency()) ?> ', '')}</span>
                            </div>
                            <div class="d-flex justify-content-between align-items-center gap-3 mt-1 border-top pt-1">
                                <small class="text-muted fw-bold" style="font-size: 0.6rem;"><?= t('DUE') ?></small>
                                <span class="text-danger fw-bold" style="font-size: 0.85rem;">${formatCurrency(row.total_unpaid).replace('<?= htmlspecialchars(bmsCompanyCurrency()) ?> ', '')}</span>
                            </div>
                        </div>
                    `,
                    createdCell: (td) => $(td).attr('data-label', 'Financial Balance')
                },
                <?php endif; ?>
                {
                    data: 'status',
                    className: 'text-center',
                    render: (data) => `<span class="badge bg-${getStatusBadge(data)} px-3" style="border-radius: 20px;">${getStatusLabel(data)}</span>`,
                    createdCell: (td) => $(td).attr('data-label', 'Status')
                },
                {
                    data: null,
                    orderable: false,
                    className: 'text-end',
                    createdCell: (td) => $(td).attr('data-label', 'Actions'),
                    render: (data, t, row) => {
                        let actions = `
                            <div class="dropdown">
                                <button class="btn btn-sm btn-outline-secondary dropdown-toggle" type="button" data-bs-toggle="dropdown">
                                    <i class="bi bi-gear"></i>
                                </button>
                                <ul class="dropdown-menu shadow border-0">
                                    <li><a class="dropdown-item" href="<?= getUrl('customers/view') ?>?id=${row.customer_id}"><i class="bi bi-eye text-info"></i> <?= t('View Details') ?></a></li>
                        `;
                        if (<?= json_encode($can_edit_customers) ?>) {
                           actions += `<li><a class="dropdown-item" href="#" onclick="editCustomer(${row.customer_id})"><i class="bi bi-pencil text-primary"></i> <?= t('Edit Customer') ?></a></li>`;
                        }
                        <?php if (!$simpleCustomerForm): ?>
                        actions += `
                                    <li><hr class="dropdown-divider"></li>
                        `;
                        <?php if ($isSmartBms): ?>
                        if (row.viewable_orders > 0 && <?= json_encode(canView('sales_orders')) ?>) {
                            actions += `<li><a class="dropdown-item" href="<?= getUrl('sales_orders') ?>?customer=${row.customer_id}"><i class="bi bi-cart text-success"></i> <?= t('View Orders') ?></a></li>`;
                        }
                        if (row.viewable_invoices > 0 && <?= json_encode(canView('invoices')) ?>) {
                            actions += `<li><a class="dropdown-item" href="<?= getUrl('invoices') ?>?customer=${row.customer_id}"><i class="bi bi-receipt text-warning"></i> <?= t('View Invoices') ?></a></li>`;
                        }
                        <?php else: ?>
                        actions += `
                                    <li><a class="dropdown-item" href="<?= getUrl('sales_orders') ?>?customer=${row.customer_id}"><i class="bi bi-cart text-success"></i> <?= t('View Orders') ?></a></li>
                                    <li><a class="dropdown-item" href="<?= getUrl('invoices') ?>?customer=${row.customer_id}"><i class="bi bi-receipt text-warning"></i> <?= t('View Invoices') ?></a></li>
                        `;
                        <?php endif; ?>
                        if (row.total_invoices > 0 && <?= json_encode(canView('financial_reports')) ?>) {
                            actions += `<li><a class="dropdown-item" href="<?= getUrl('customer_statement') ?>?customer_id=${row.customer_id}"><i class="bi bi-file-earmark-text text-primary"></i> <?= t('View Account') ?></a></li>`;
                        }
                        if (<?= json_encode($company_type != 'microfinance' && $can_edit_customers) ?>) {
                            actions += `<li><a class="dropdown-item" href="<?= getUrl('sales_order_create') ?>?customer=${row.customer_id}"><i class="bi bi-file-plus text-primary"></i> <?= t('New Order') ?></a></li>`;
                        }
                        <?php endif; ?>
                        if (<?= json_encode($can_delete_customers) ?>) {
                           actions += `<li><a class="dropdown-item text-danger" href="#" onclick="confirmDelete(${row.customer_id})"><i class="bi bi-trash"></i> <?= t('Delete Customer') ?></a></li>`;
                        }
                        return actions + `</ul></div>`;
                    }
                }
            ],
            language: {
                search: <?= json_encode(t('Search customers:')) ?>,
                lengthMenu: <?= json_encode(t('Show _MENU_ customers per page')) ?>,
                info: <?= json_encode(t('Showing _START_ to _END_ of _TOTAL_ customers')) ?>,
                paginate: {
                    first: <?= json_encode(t('First')) ?>,
                    last: <?= json_encode(t('Last')) ?>,
                    next: <?= json_encode(t('Next')) ?>,
                    previous: <?= json_encode(t('Previous')) ?>
                }
            },
            responsive: false,
            scrollX: true,
            autoWidth: false,
            dom: 'rtipB',
            buttons: [
                { extend: 'copyHtml5', className: 'd-none', exportOptions: { columns: ':not(:last-child)' } },
                { extend: 'excelHtml5', className: 'd-none', exportOptions: { columns: ':not(:last-child)' } }
            ],
            pageLength: 25,
            lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, "All"]],
            order: [[0, 'asc']],   // S/No = the normal A→Z order
            drawCallback: function(settings) {
                // Update Card View
                const data = this.api().rows({ page: 'current' }).data();
                let cardHtml = '';
                data.each(function(customer) {
                    cardHtml += `
                        <div class="col-12">
                            <div class="card border-0 shadow-sm" style="border-radius:10px;">
                                <div class="card-body p-3">
                                    <div class="d-flex justify-content-between align-items-start mb-2">
                                        <div>
                                            <div class="fw-bold" style="font-size:0.9rem">${caseFormatJs(customer.customer_name)}</div>
                                            <small class="text-muted">${safeOutput(customer.customer_code)}</small>
                                        </div>
                                        <span class="badge bg-${getStatusBadge(customer.status)}" style="font-size:0.65rem">${getStatusLabel(customer.status)}</span>
                                    </div>
                                    ${customer.email ? '<div class="small text-muted mb-1"><i class="bi bi-envelope me-1"></i>' + safeOutput(customer.email) + '</div>' : ''}
                                    <?php if ($simpleCustomerForm): ?>
                                    ${customer.phone || customer.mobile ? '<div class="small text-muted mb-0"><i class="bi bi-telephone me-1"></i>' + safeOutput(customer.phone || customer.mobile) + '</div>' : ''}
                                    <?php else: ?>
                                    <div class="d-flex justify-content-between small mb-0">
                                        <span class="text-muted"><?= t('Orders') ?>: <strong>${customer.total_orders}</strong></span>
                                        <span class="text-muted"><?= t('Unpaid') ?>: <strong class="text-danger">${formatCurrency(customer.total_unpaid)}</strong></span>
                                    </div>
                                    <?php endif; ?>
                                </div>
                                <div class="card-footer bg-white border-top px-3 py-2 d-flex justify-content-end" style="border-radius:0 0 10px 10px;">
                                    <div class="dropdown">
                                        <button class="btn btn-sm btn-outline-secondary dropdown-toggle px-2" type="button" data-bs-toggle="dropdown" data-bs-popper-config='{"strategy":"fixed"}' aria-expanded="false" aria-label="<?= t('Actions') ?>"><i class="bi bi-gear"></i></button>
                                        <ul class="dropdown-menu dropdown-menu-end shadow border-0 p-2" style="min-width:200px;border-radius:12px;">
                                            <li><a class="dropdown-item py-2 px-3 rounded d-flex align-items-center" href="<?= getUrl('customers/details') ?>?id=${customer.customer_id}"><i class="bi bi-eye text-info me-3" style="width:1.1rem;"></i><?= t('View Details') ?></a></li>
                                            <?php if ($can_edit_customers): ?>
                                            <li><button type="button" class="dropdown-item py-2 px-3 rounded d-flex align-items-center" onclick="editCustomer(${customer.customer_id})"><i class="bi bi-pencil text-warning me-3" style="width:1.1rem;"></i><?= t('Edit') ?></button></li>
                                            <?php endif; ?>
                                            <?php if (!$simpleCustomerForm): ?>
                                            <?php if ($isSmartBms): ?>
                                            ${customer.viewable_orders > 0 && <?= json_encode(canView('sales_orders')) ?> ? `<li><a class="dropdown-item py-2 px-3 rounded d-flex align-items-center" href="<?= getUrl('sales_orders') ?>?customer=${customer.customer_id}"><i class="bi bi-cart text-success me-3" style="width:1.1rem;"></i><?= t('View Orders') ?></a></li>` : ''}
                                            ${customer.viewable_invoices > 0 && <?= json_encode(canView('invoices')) ?> ? `<li><a class="dropdown-item py-2 px-3 rounded d-flex align-items-center" href="<?= getUrl('invoices') ?>?customer=${customer.customer_id}"><i class="bi bi-receipt text-warning me-3" style="width:1.1rem;"></i><?= t('View Invoices') ?></a></li>` : ''}
                                            <?php endif; ?>
                                            ${customer.total_invoices > 0 && <?= json_encode(canView('financial_reports')) ?> ? `<li><a class="dropdown-item py-2 px-3 rounded d-flex align-items-center" href="<?= getUrl('customer_statement') ?>?customer_id=${customer.customer_id}"><i class="bi bi-file-earmark-text text-primary me-3" style="width:1.1rem;"></i><?= t('View Account') ?></a></li>` : ''}
                                            <?php if ($isSmartBms && $company_type != 'microfinance' && $can_edit_customers): ?>
                                            <li><a class="dropdown-item py-2 px-3 rounded d-flex align-items-center" href="<?= getUrl('sales_order_create') ?>?customer=${customer.customer_id}"><i class="bi bi-file-plus text-primary me-3" style="width:1.1rem;"></i><?= t('New Order') ?></a></li>
                                            <?php endif; ?>
                                            <?php endif; ?>
                                            <?php if ($can_delete_customers): ?>
                                            <li><hr class="dropdown-divider opacity-50 my-1"></li>
                                            <li><button type="button" class="dropdown-item py-2 px-3 rounded d-flex align-items-center text-danger" onclick="confirmDelete(${customer.customer_id})"><i class="bi bi-trash me-3" style="width:1.1rem;"></i><?= t('Delete') ?></button></li>
                                            <?php endif; ?>
                                        </ul>
                                    </div>
                                </div>
                            </div>
                        </div>
                    `;
                });
                $('#cardView').html(cardHtml || `<div class="col-12 text-center py-5"><p class="text-muted">${<?= json_encode(t('No customers found')) ?>}</p></div>`);
            }
        });
    }

    // Toggle View preference
    const isMobileInit = window.innerWidth <= 767;
    const savedView = isMobileInit ? 'card' : (localStorage.getItem('customersView') || 'table');
    toggleView(savedView);
    $(window).on('resize', function() { toggleView(window.innerWidth <= 767 ? 'card' : (localStorage.getItem('customersView') || 'table')); });

    // Select2 for categoryFilter (outside modal)
    $('#categoryFilter').select2({
        theme: 'bootstrap-5',
        placeholder: <?= json_encode(t('All Categories')) ?>,
        allowClear: true,
        width: '100%'
    });

    // Select2 for Add modal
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
    // Reset the Other-widgets when a modal closes.
    function resetOtherFields(scope) {
        $(scope).find('.other-field-wrap').each(function() {
            const $wrap = $(this);
            $wrap.find('.other-input-box').addClass('d-none').find('.other-input').val('');
            const $sel = $wrap.find('select.other-trigger');
            $sel.removeClass('d-none');
            $sel.next('.select2-container').removeClass('d-none');
        });
    }

    $('#addCustomerModal').on('shown.bs.modal', function() {
        $('#project_id').each(function() {
            if (!$(this).hasClass('select2-hidden-accessible')) {
                $(this).select2({
                    theme: 'bootstrap-5',
                    dropdownParent: $('#addCustomerModal'),
                    placeholder: <?= json_encode(t('Select...')) ?>,
                    allowClear: true,
                    width: '100%'
                });
            }
        });
        initOtherSelects('#addCustomerModal', $('#addCustomerModal'));
    });

    // Select2 for Edit modal
    $('#editCustomerModal').on('shown.bs.modal', function() {
        <?php if (!$simpleCustomerForm): ?>
        // Simple POS: skipped — #edit_project_id is a plain hidden <input>
        // there (preserving the record's real project untouched), not a
        // <select>; Select2 expects a real <select> element.
        $('#edit_project_id').each(function() {
            if (!$(this).hasClass('select2-hidden-accessible')) {
                $(this).select2({
                    theme: 'bootstrap-5',
                    dropdownParent: $('#editCustomerModal'),
                    placeholder: <?= json_encode(t('Select...')) ?>,
                    allowClear: true,
                    width: '100%'
                });
            }
        });
        <?php endif; ?>
        initOtherSelects('#editCustomerModal', $('#editCustomerModal'));
    });
    $('#addCustomerModal, #editCustomerModal').on('hidden.bs.modal', function() {
        resetOtherFields('#' + this.id);
        if (this.id === 'addCustomerModal') {
            addLocationCascade.setValues({ country: <?= tj('Tanzania') ?> }); // back to defaults
        }
    });

    // Location cascade (OOP location engine): defined dropdowns for Tanzania,
    // free-text automatically for countries without imported subdivisions.
    addLocationCascade = initLocationCascade({
        endpoint: '<?= buildUrl('api/location/options.php') ?>',
        fields: { country: '#country', region: '#state', district: '#city', ward: '#ward', village: '#village' },
        dropdownParent: '#addCustomerModal'
    });
    editLocationCascade = initLocationCascade({
        endpoint: '<?= buildUrl('api/location/options.php') ?>',
        fields: { country: '#edit_country', region: '#edit_state', district: '#edit_city', ward: '#edit_ward', village: '#edit_village' },
        dropdownParent: '#editCustomerModal'
    });

    // Form Submissions
    $('#addCustomerForm').on('submit', function(e) {
        e.preventDefault();
        const $invalid = $(this).find(':invalid').first();
        if ($invalid.length) {
            const paneId = $invalid.closest('.tab-pane').attr('id');
            $('#customerTabs button[data-bs-target="#' + paneId + '"]').tab('show');
            $invalid.trigger('focus');
            const fieldLabel = $('label[for="' + $invalid.attr('id') + '"]').text().replace('*', '').trim() || <?= json_encode(t('This field')) ?>;
            setTimeout(() => $invalid[0].reportValidity(), 150);
            Swal.fire(<?= json_encode(t('Missing or invalid information')) ?>, fieldLabel + <?= json_encode(t(' is required or not in the correct format.')) ?>, 'warning');
            return;
        }
        const btn = $(this).find('[type="submit"]');
        const originalHtml = btn.html();
        btn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm"></span> ' + <?= json_encode(t('Saving...')) ?>);
        const formData = new FormData(this);
        $.ajax({
            url: '<?= buildUrl('api/add_customer.php') ?>',
            type: 'POST',
            data: formData,
            contentType: false,
            processData: false,
            dataType: 'json',
            success: function(res) {
                if (res.success) {
                    Swal.fire({
                        icon: 'success',
                        title: <?= json_encode(t('Success!')) ?>,
                        text: res.message || <?= json_encode(t('Customer added successfully.')) ?>,
                        timer: 2000,
                        showConfirmButton: false
                    }).then(() => {
                        location.reload();
                    });
                } else {
                    Swal.fire(<?= json_encode(t('Error')) ?>, res.message || <?= json_encode(t('Failed to add customer.')) ?>, 'error');
                }
            },
            error: function(xhr) {
                console.error('AJAX Error:', xhr);
                Swal.fire(<?= json_encode(t('Error')) ?>, <?= json_encode(t('A server error occurred while adding the customer.')) ?>, 'error');
            },
            complete: function() {
                btn.prop('disabled', false).html(originalHtml);
            }
        });
    });

    $('#importCustomersForm').on('submit', function(e) {
        e.preventDefault();
        const btn = $(this).find('[type="submit"]');
        const originalHtml = btn.html();
        btn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm"></span> ' + <?= json_encode(t('Importing...')) ?>);
        $.ajax({
            url: '<?= buildUrl('api/import_customers.php') ?>',
            type: 'POST',
            data: new FormData(this),
            processData: false, contentType: false,
            dataType: 'json',
            success: function(res) {
                if (res.success) {
                    Swal.fire({
                        icon: 'success',
                        title: <?= json_encode(t('Imported!')) ?>,
                        text: res.message || <?= json_encode(t('Customers imported successfully.')) ?>,
                        timer: 2000,
                        showConfirmButton: false
                    }).then(() => {
                        location.reload();
                    });
                } else {
                    Swal.fire(<?= json_encode(t('Error')) ?>, res.message || <?= json_encode(t('Import failed.')) ?>, 'error');
                }
            },
            error: function(xhr) {
                console.error('AJAX Error:', xhr);
                Swal.fire(<?= json_encode(t('Error')) ?>, <?= json_encode(t('A server error occurred during import.')) ?>, 'error');
            },
            complete: function() {
                btn.prop('disabled', false).html(originalHtml);
            }
        });
    });

    $('#editCustomerForm').on('submit', function(e) {
        e.preventDefault();
        const $invalid = $(this).find(':invalid').first();
        if ($invalid.length) {
            const paneId = $invalid.closest('.tab-pane').attr('id');
            $('#editCustomerTabs button[data-bs-target="#' + paneId + '"]').tab('show');
            $invalid.trigger('focus');
            const fieldLabel = $('label[for="' + $invalid.attr('id') + '"]').text().replace('*', '').trim() || <?= json_encode(t('This field')) ?>;
            setTimeout(() => $invalid[0].reportValidity(), 150);
            Swal.fire(<?= json_encode(t('Missing or invalid information')) ?>, fieldLabel + <?= json_encode(t(' is required or not in the correct format.')) ?>, 'warning');
            return;
        }
        const btn = $(this).find('[type="submit"]');
        const originalHtml = btn.html();
        btn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm"></span> ' + <?= json_encode(t('Updating...')) ?>);
        const formData = new FormData(this);
        $.ajax({
            url: '<?= buildUrl('api/process_edit_customer.php') ?>',
            type: 'POST',
            data: formData,
            contentType: false,
            processData: false,
            dataType: 'json',
            success: function(res) {
                if (res.success) {
                    Swal.fire({
                        icon: 'success',
                        title: <?= json_encode(t('Updated!')) ?>,
                        text: res.message || <?= json_encode(t('Customer updated successfully.')) ?>,
                        timer: 2000,
                        showConfirmButton: false
                    }).then(() => {
                        location.reload();
                    });
                } else {
                    Swal.fire(<?= json_encode(t('Error')) ?>, res.message || <?= json_encode(t('Update failed.')) ?>, 'error');
                }
            },
            error: function(xhr) {
                console.error('AJAX Error:', xhr);
                Swal.fire(<?= json_encode(t('Error')) ?>, <?= json_encode(t('A server error occurred while updating the customer.')) ?>, 'error');
            },
            complete: function() {
                btn.prop('disabled', false).html(originalHtml);
            }
        });
    });

    // Modal Resets
    $('.modal').on('hidden.bs.modal', function() {
        $(this).find('form').each(function() { this.reset(); });
        $('#add-customer-message, #edit-customer-message, #import-message').html('');
    });
});

// Global Helper Functions
function applyFilters() {
    $('#customersTable').DataTable().ajax.reload();
}

function clearFilters() {
    $('#statusFilter, #categoryFilter, #countryFilter, #cityFilter, #searchCustomers').val('');
    $('#customersTable').DataTable().ajax.reload();
}

function getStatusBadge(status) {
    const badges = {
        'active': 'success',
        'inactive': 'secondary',
        'suspended': 'warning',
        'blacklisted': 'danger',
        'deleted': 'dark'
    };
    return badges[status] || 'secondary';
}

function getStatusLabel(status) {
    const labels = {
        'active': <?= json_encode(t('Active')) ?>,
        'inactive': <?= json_encode(t('Inactive')) ?>,
        'suspended': <?= json_encode(t('Suspended')) ?>,
        'blacklisted': <?= json_encode(t('Blacklisted')) ?>,
        'deleted': <?= json_encode(t('Deleted')) ?>
    };
    return labels[status] || (status.charAt(0).toUpperCase() + status.slice(1));
}

function safeOutput(str) {
    if (!str) return '';
    return String(str).replace(/[&<>"']/g, function(m) {
        return {
            '&': '&amp;',
            '<': '&lt;',
            '>': '&gt;',
            '"': '&quot;',
            "'": '&#39;'
        }[m];
    });
}

function formatCurrency(amount) {
    return new Intl.NumberFormat('en-TZ', { style: 'currency', currency: '<?= htmlspecialchars(bmsCompanyCurrency()) ?>' }).format(amount);
}

function editCustomer(customerId) {
    if (!customerId) return;
    console.log('Loading customer ID:', customerId);

    $.ajax({
        url: '<?= buildUrl('api/account/get_customer.php') ?>',
        type: 'GET',
        data: { id: customerId },
        dataType: 'json',
        success: function(response) {
            console.log('API Response:', response);
            if (response.success && response.data) {
                const c = response.data;
                const mapping = {
                    'customer_id': '#edit_customer_id',
                    'customer_name': '#edit_customer_name',
                    'company_name': '#edit_company_name',
                    'acronym': '#edit_acronym',
                    'category_id': '#edit_category_id',
                    'customer_type': '#edit_customer_type',
                    'status': '#edit_status',
                    'credit_limit': '#edit_credit_limit',
                    'default_price_group_id': '#edit_default_price_group_id',
                    'notes': '#edit_description',
                    'contact_person': '#edit_contact_person',
                    'contact_title': '#edit_contact_title',
                    'email': '#edit_email',
                    'company_email': '#edit_company_email',
                    'phone': '#edit_phone',
                    'mobile': '#edit_mobile',
                    'fax': '#edit_fax',
                    'website': '#edit_website',
                    'address': '#edit_address',
                    'postal_code': '#edit_postal_code',
                    'postal_address': '#edit_postal_address',
                    'tax_id': '#edit_tax_id',
                    'vat_number': '#edit_vat_number',
                    'default_wht_rate_id': '#edit_default_wht_rate_id',
                    'payment_terms': '#edit_payment_terms',
                    'currency': '#edit_currency',
                    'bank_name': '#edit_bank_name',
                    'bank_account': '#edit_bank_account',
                    'bank_address': '#edit_bank_address',
                    'year': '#edit_year',
                    'project_id': '#edit_project_id'
                    <?php if ($simpleCustomerForm): ?>
                    // Simple POS: the location cascade below is skipped (its
                    // live <select> elements don't exist in this mode), so
                    // these 5 fields are preserved directly here instead,
                    // straight onto the hidden inputs — same generic
                    // "keep whatever's already there" plumbing as every
                    // other hidden field above.
                    ,'country': '#edit_country'
                    ,'state': '#edit_state'
                    ,'city': '#edit_city'
                    ,'ward': '#edit_ward'
                    ,'village': '#edit_village'
                    <?php endif; ?>
                };

                // Handle Logo Preview
                if (c.logo_path) {
                   $('#edit_logo_preview').attr('src', '<?= buildUrl('') ?>' + c.logo_path);
                   $('#logo_container').show();
                   $('#remove_logo').val('0');
                } else {
                   $('#edit_logo_preview').attr('src', '');
                   $('#logo_container').hide();
                   $('#remove_logo').val('0');
                }

                for (const [key, selector] of Object.entries(mapping)) {
                    const value = (c[key] !== null && c[key] !== undefined) ? String(c[key]) : '';
                    const $el = $(selector);
                    // For "Other" dropdowns, inject the stored value as an option first
                    // (e.g. a previously-typed value) so it shows as selected.
                    if ($el.hasClass('other-trigger') && value !== ''
                        && $el.find('option').filter(function(){ return this.value === value; }).length === 0) {
                        $el.append(new Option(value, value, true, true));
                    }
                    $el.val(value).trigger('change');
                }

                // Location cascade prefill — matches stored names against the
                // defined lists; unmatched legacy values are kept as extra
                // options instead of being wiped. Skipped in Simple POS: the
                // live <select> elements it manages don't exist in that mode
                // (the mapping loop above already preserved the raw values
                // onto plain hidden inputs instead).
                <?php if (!$simpleCustomerForm): ?>
                editLocationCascade.setValues({
                    country:  c.country || <?= tj('Tanzania') ?>,
                    region:   c.state || '',
                    district: c.city || '',
                    ward:     c.ward || '',
                    village:  c.village || ''
                });
                <?php endif; ?>

                const modalEl = document.getElementById('editCustomerModal');
                bootstrap.Modal.getOrCreateInstance(modalEl).show();

                setTimeout(() => {
                    const firstTabTriggerEl = document.querySelector('#edit-basic-tab');
                    if (firstTabTriggerEl) {
                        bootstrap.Tab.getOrCreateInstance(firstTabTriggerEl).show();
                    }
                }, 200);
            } else {
                Swal.fire(<?= json_encode(t('Error')) ?>, <?= json_encode(t('Error loading customer:')) ?> + ' ' + (response.message || <?= json_encode(t('Unknown error')) ?>), 'error');
            }
        },
        error: function(xhr) {
            console.error('Fetch Error:', xhr);
            Swal.fire(<?= json_encode(t('Error')) ?>, <?= json_encode(t('Server error loading customer data.')) ?>, 'error');
        }
    });
}

function updateStatus(customerId, status) {
    Swal.fire({
        title: <?= json_encode(t('Update Status?')) ?>,
        text: <?= json_encode(t("Are you sure you want to update this customer's status to")) ?> + ` ${status}?`,
        icon: 'question',
        showCancelButton: true,
        confirmButtonText: <?= json_encode(t('Yes, Update')) ?>,
        cancelButtonText: <?= json_encode(t('Cancel')) ?>
    }).then((result) => {
        if (result.isConfirmed) {
            $.ajax({
                url: '<?= buildUrl('api/update_customer_status.php') ?>',
                type: 'POST',
                data: { customer_id: customerId, status: status },
                dataType: 'json',
                success: function(res) {
                    if (res.success) {
                        Swal.fire({
                            icon: 'success',
                            title: <?= json_encode(t('Updated!')) ?>,
                            text: <?= json_encode(t('Status updated successfully.')) ?>,
                            timer: 1500,
                            showConfirmButton: false
                        }).then(() => {
                            $('#customersTable').DataTable().ajax.reload();
                        });
                    } else {
                        Swal.fire(<?= json_encode(t('Error')) ?>, res.message, 'error');
                    }
                },
                error: function() {
                    Swal.fire(<?= json_encode(t('Error')) ?>, <?= json_encode(t('A server error occurred.')) ?>, 'error');
                }
            });
        }
    });
}

function confirmDelete(customerId) {
    Swal.fire({
        title: <?= json_encode(t('Delete Customer?')) ?>,
        text: <?= json_encode(t('This action cannot be undone!')) ?>,
        icon: 'warning',
        showCancelButton: true,
        confirmButtonColor: '#d33',
        cancelButtonColor: '#3085d6',
        confirmButtonText: <?= json_encode(t('Yes, delete it!')) ?>
    }).then((result) => {
        if (result.isConfirmed) {
            $.ajax({
                url: '<?= buildUrl('api/delete_customer.php') ?>',
                method: 'POST',
                data: { customer_id: customerId },
                dataType: 'json',
                success: function(res) {
                    if (res.success) {
                        Swal.fire({
                            icon: 'success',
                            title: <?= json_encode(t('Deleted!')) ?>,
                            text: <?= json_encode(t('Customer has been deleted.')) ?>,
                            timer: 1500,
                            showConfirmButton: false
                        }).then(() => {
                            $('#customersTable').DataTable().ajax.reload();
                        });
                    } else {
                        Swal.fire(<?= json_encode(t('Error')) ?>, res.message, 'error');
                    }
                },
                error: function() {
                    Swal.fire(<?= json_encode(t('Error')) ?>, <?= json_encode(t('A server error occurred.')) ?>, 'error');
                }
            });
        }
    });
}

function toggleView(viewType) {
    const isMobile = window.innerWidth <= 767;
    if (isMobile) viewType = 'card';
    if (viewType === 'table') {
        $('#tableView').removeClass('d-none');
        $('#cardView').addClass('d-none');
        $('#btn-table-view').addClass('btn-primary text-white').removeClass('btn-light');
        $('#btn-card-view').removeClass('btn-primary text-white').addClass('btn-light');
    } else {
        $('#tableView').addClass('d-none');
        $('#cardView').removeClass('d-none');
        $('#btn-card-view').addClass('btn-primary text-white').removeClass('btn-light');
        $('#btn-table-view').removeClass('btn-primary text-white').addClass('btn-light');
    }
    if (!isMobile) localStorage.setItem('customersView', viewType);
}


function exportCustomers() {
    logReportAction('Exported Customers list', 'Exported customer records to Excel/CSV file');
    $('#customersTable').DataTable().button('.buttons-excel').trigger();
}

function downloadTemplate() {
    logReportAction('Downloaded Customer Template', 'Downloaded the CSV template for customer imports');
    const headers = [
        'customer_name', 'company_name', 'acronym', 'customer_type', 'contact_person', 'contact_title',
        'email', 'phone', 'mobile', 'fax', 'website', 'address', 'city',
        'state', 'country', 'postal_code', 'tax_id', 'vat_number',
        'payment_terms', 'credit_limit', 'currency', 'bank_name', 'bank_account',
        'bank_address', 'description', 'status'
    ];
    const csvContent = "data:text/csv;charset=utf-8," + headers.join(',') + "\nJohn Doe,ABC Company,JD,business,John Doe,Manager,john@abc.com,+255123456789,+255987654321,,http://abc.com,123 Street,Dar es Salaam,Dar es Salaam,Tanzania,12345,TIN123,VAT123,30_days,1000000,<?= htmlspecialchars(bmsCompanyCurrency()) ?>,Example Bank,123456789,123 Bank Street,Good customer,active";
    const encodedUri = encodeURI(csvContent);
    const link = document.createElement("a");
    link.setAttribute("href", encodedUri);
    link.setAttribute("download", "customers_import_template.csv");
    document.body.appendChild(link);
    link.click();
    document.body.removeChild(link);
}

function quickSearch() {
    $('#customersTable').DataTable().search($('#searchCustomers').val()).draw();
}

function copyTable() {
    logReportAction('Copied Customers list', 'Copied customer records to clipboard');
    $('#customersTable').DataTable().button('.buttons-copy').trigger();
    Swal.fire({
        icon: 'success',
        title: <?= json_encode(t('Copied!')) ?>,
        text: <?= json_encode(t('Table data copied to clipboard')) ?>,
        timer: 1500,
        showConfirmButton: false,
        position: 'center'
    });
}

function printTable() {
    logReportAction('Printed Customers list', 'Generated a printed report of the customers list');
    const status = $('#statusFilter').val();
    const category = $('#categoryFilter').val();
    const search = $('#searchCustomers').val();
    
    const url = '<?= getUrl("print-customers") ?>?s=' + status + '&c=' + category + '&q=' + encodeURIComponent(search) + '&a=1';
    window.open(url, '_blank');
}



$(document).on('keyup', '#searchCustomers', function(e) {
    if (e.keyCode === 13) quickSearch();
});
</script>

<style>
    /* 📱 MOBILE RESPONSIVE REFINEMENTS */
    @media (max-width: 767px) {
        .navbar, .page-top-navbar { position: sticky; top: 0; z-index: 1020; }
        .container-fluid { padding-top: 0 !important; margin-top: 0 !important; }
        .btn { padding: 0.25rem 0.5rem !important; font-size: 0.75rem !important; }
        
        /* Sticky Page Heading */
        .row.mb-3.mb-md-4:first-child {
            position: sticky;
            top: 55px;
            z-index: 1050;
            background: #fff;
            margin-bottom: 10px !important;
            padding: 10px 0;
            border-bottom: 1px solid #eee;
            box-shadow: 0 2px 5px rgba(0,0,0,0.05);
        }
        .row.mb-3.mb-md-4:first-child h2 { font-size: 1.1rem !important; margin-bottom: 0 !important; }
        .row.mb-3.mb-md-4:first-child p { display: none; }

        /* Card-based Mobile Table */
        #customersTable, #customersTable thead, #customersTable tbody, #customersTable th, #customersTable td, #customersTable tr { 
            display: block; 
        }
        #customersTable thead { display: none; }
        #customersTable tr {
            margin-bottom: 15px;
            border: 1px solid #dee2e6;
            border-radius: 12px;
            background: #fff;
            box-shadow: 0 2px 8px rgba(0,0,0,0.05);
            padding: 10px;
        }
        #customersTable td {
            border: none;
            position: relative;
            padding-left: 50% !important;
            text-align: right !important;
            min-height: 35px;
            display: flex;
            align-items: center;
            justify-content: flex-end;
            border-bottom: 1px solid #f8f9fa;
        }
        #customersTable td:last-child { border-bottom: none; }
        #customersTable td:before {
            content: attr(data-label);
            position: absolute;
            left: 15px;
            width: 45%;
            padding-right: 10px;
            white-space: nowrap;
            text-align: left;
            font-weight: 700;
            color: #6c757d;
            font-size: 0.75rem;
            text-transform: uppercase;
        }
        #customersTable td[data-label="Customer Name"] {
            padding-left: 15px !important;
            text-align: left !important;
            display: block;
            background: #f8f9fa;
            border-radius: 8px;
            margin-bottom: 10px;
        }
        #customersTable td[data-label="Customer Name"]:before { display: none; }
        #customersTable td[data-label="Actions"] { justify-content: center; padding-left: 15px !important; }
        #customersTable td[data-label="Actions"]:before { display: none; }
    }
</style>



<?php
// Include the footer
include("footer.php");

// Flush the buffer
ob_end_flush();
?>