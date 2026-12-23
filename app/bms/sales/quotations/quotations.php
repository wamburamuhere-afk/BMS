<?php
// File: app/bms/sales/quotations/quotations.php
require_once __DIR__ . '/../../../../roots.php';

// Enforce permission BEFORE any output
autoEnforcePermission('quotations');

includeHeader();

logActivity($pdo, $_SESSION['user_id'], 'View quotations', 'User viewed the quotations management list');

global $pdo;

// Get filter parameters
$status_filter = isset($_GET['status']) ? $_GET['status'] : '';
$customer_filter = isset($_GET['customer']) ? intval($_GET['customer']) : 0;
$date_from = isset($_GET['date_from']) ? $_GET['date_from'] : '';
$date_to = isset($_GET['date_to']) ? $_GET['date_to'] : '';
// Attention mode — dashboard "Expiring Quotations" deep-link (?attention=1).
$attention = (isset($_GET['attention']) && $_GET['attention'] === '1');

// Subscription requests from companies (platform root only) — "Requests from systems".
require_once ROOT_DIR . '/core/vendor_context.php';
require_once ROOT_DIR . '/core/subscription_requests.php';
$sr_enabled = isPlatformVendorContext() && srReady($pdo);
$sr_count   = $sr_enabled ? srPendingCount($pdo) : 0;
$sr_open    = $sr_enabled && (($_GET['requests'] ?? '') === '1');

// Build query for quotations
$query = "
    SELECT 
        q.*,
        c.customer_name,
        c.company_name,
        u.username as created_by_name,
        (SELECT COUNT(*) FROM quotation_items qi WHERE qi.order_id = q.sales_order_id) as total_items
    FROM quotations q
    LEFT JOIN customers c ON q.customer_id = c.customer_id
    LEFT JOIN users u ON q.created_by = u.user_id
    WHERE 1=1
";
$query .= scopeFilterSqlNullable('project', 'q');
$query .= scopeFilterSqlNullable('warehouse', 'q');

$params = [];

if (!empty($status_filter)) {
    $query .= " AND q.status = ?";
    $params[] = $status_filter;
}

if ($customer_filter > 0) {
    $query .= " AND q.customer_id = ?";
    $params[] = $customer_filter;
}

if (!empty($date_from)) {
    $query .= " AND q.order_date >= ?";
    $params[] = $date_from;
}

if (!empty($date_to)) {
    $query .= " AND q.order_date <= ?";
    $params[] = $date_to;
}

// Attention: only quotations expiring within 5 days, still open (mirrors dashboard).
if ($attention) {
    $query .= " AND q.quote_valid_until IS NOT NULL
                AND q.quote_valid_until BETWEEN CURDATE() AND CURDATE() + INTERVAL 5 DAY
                AND q.status IN ('pending','sent','draft')";
}

$query .= " ORDER BY q.order_date DESC, q.created_at DESC";

$stmt = $pdo->prepare($query);
$stmt->execute($params);
$quotations = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Get customers for filter
$customers = $pdo->query("SELECT customer_id, customer_name, company_name FROM customers WHERE status = 'active' ORDER BY customer_name")->fetchAll(PDO::FETCH_ASSOC);

// Calculate stats
$today_ts = strtotime(date('Y-m-d'));
$week_ts  = strtotime('+7 days', $today_ts);
$stats = [
    'total_quotes'  => count($quotations),
    'pending'       => count(array_filter($quotations, fn($q) => $q['status'] == 'pending')),
    'approved'      => count(array_filter($quotations, fn($q) => $q['status'] == 'approved')),
    'declined'      => count(array_filter($quotations, fn($q) => $q['status'] == 'cancelled')),
    'converted'     => count(array_filter($quotations, fn($q) => !empty($q['converted_to_so_id']))),
    'total_value'   => array_sum(array_column($quotations, 'grand_total')),
    'expired'       => count(array_filter($quotations, fn($q) => !empty($q['quote_valid_until']) && strtotime($q['quote_valid_until']) < $today_ts && !in_array($q['status'], ['approved','cancelled']))),
    'expiring_soon' => count(array_filter($quotations, fn($q) => !empty($q['quote_valid_until']) && strtotime($q['quote_valid_until']) >= $today_ts && strtotime($q['quote_valid_until']) <= $week_ts && !in_array($q['status'], ['approved','cancelled']))),
];
$win_denom = $stats['approved'] + $stats['declined'];
$stats['win_rate'] = $win_denom > 0 ? round($stats['approved'] / $win_denom * 100) : null;

// Workflow permissions (review / approve) — assigned per role in user_roles.php.
$can_review  = canReview('sales_orders');
$can_approve = canApprove('sales_orders');

?>
<style>
.quotations-dashboard { background: #ffffff; min-height: 100vh; }
.custom-stat-card { background-color: #d1e7dd !important; border-color: #badbcc !important; transition: transform 0.2s; border-radius: 12px; }
.custom-stat-card:hover { transform: translateY(-3px); }
.custom-stat-card h4, .custom-stat-card small { color: #0f5132 !important; font-weight: 600; }
.stats-icon { width: 45px; height: 45px; border-radius: 10px; display: flex; align-items: center; justify-content: center; font-size: 1.5rem; margin-right: 1.25rem; background: rgba(15, 81, 50, 0.1); color: #0f5132 !important; }
.bg-success-soft { background-color: rgba(25, 135, 84, 0.1) !important; }

/* Status Badge Styles */
.status-completed { color: #157347 !important; background-color: #d1e7dd !important; }
.status-warning { color: #997404 !important; background-color: #fff3cd !important; }
.status-danger { color: #bb2d3b !important; background-color: #f8d7da !important; }
.status-secondary { color: #41464b !important; background-color: #e2e3e5 !important; }
.status-info { color: #055160 !important; background-color: #cff4fc !important; }

    @media print {
        /* Extra bottom clearance (16mm vs the global 15mm) so the last table
           row never sits under the shared fixed-position print footer --
           same margin already proven correct on Customer/Supplier/
           Sub-Contractor/Delivery-Notes print. */
        @page { margin: 10mm 8mm 16mm 8mm; size: auto; }

        body { background: white !important; }
        .quotations-dashboard { background: white !important; padding: 0 !important; }
        .d-print-none { display: none !important; }
        .table-responsive { overflow: visible !important; }
        table { width: 100% !important; border-collapse: collapse !important; }
        th, td { border: 1px solid #dee2e6 !important; padding: 8px !important; }
        th { background-color: #f8f9fa !important; -webkit-print-color-adjust: exact; }

        .flex-nowrap-print { display: flex !important; flex-wrap: nowrap !important; }
        .col-3-print { width: 25% !important; flex: 0 0 25% !important; max-width: 25% !important; }
        .custom-stat-card { border: 1px solid #badbcc !important; -webkit-print-color-adjust: exact; print-color-adjust: exact; }

        /* Root cause of "columns not fully seen at the right hand side":
           DataTables sets explicit inline pixel widths on th/td, sized for the
           wide on-screen container -- those don't shrink for a narrower
           printed page, so the rightmost column(s) overflow off the page.
           Stripping them lets table-layout:fixed distribute the actually-
           visible columns evenly across the real print width, in both
           orientations. */
        table.dataTable { table-layout: fixed !important; }
        #quotationsTable th, #quotationsTable td { width: auto !important; font-size: 8pt !important; padding: 5px !important; }

        /* Root cause of "print not starting on the first page": the global
           responsive.css rule `p, .card, section { page-break-inside: avoid }`
           applies to the Quotations Table Card, which is many times taller
           than one printed page. An unbreakable "avoid" block that can never
           fit anywhere gets pushed entirely onto a later page, leaving page 1
           blank. A more specific id-selector override beats the class rule
           and lets the table flow and break normally across pages. */
        #quotationsTableCard {
            page-break-inside: auto !important;
            break-inside: auto !important;
            overflow: visible !important;
        }
        #quotationsTable tr { page-break-inside: avoid !important; break-inside: avoid !important; }
        #quotationsTable thead { display: table-header-group; }

        /* Root cause of "heading appeared different from its column, other
           heading not appeared": this table uses DataTables' scrollX:true,
           which clones the header row into a separate, id-less table inside
           .dataTables_scrollHead (for horizontal-scroll syncing) while the
           REAL #quotationsTable thead lives inside .dataTables_scrollBody.
           My th/td print overrides above only ever matched the real thead
           (by id) -- the unstyled clone stayed visible too, so print showed
           two overlapping header rows: one restyled to the compact print
           font, one still at the original on-screen size. Hiding the clone
           and letting the scroll body flow at full width leaves exactly one,
           correctly-styled header row. */
        .dataTables_scrollHead { display: none !important; }
        .dataTables_scrollBody {
            overflow: visible !important;
            height: auto !important;
            width: 100% !important;
        }
        .dataTables_scrollBody table { width: 100% !important; }
    }
</style>

<div class="quotations-dashboard p-4 p-md-5" style="background: #ffffff; min-height: 100vh;">
    <!-- Print Header -->
    <div class="d-none d-print-block text-center mb-4" id="printHeader">
      
        
        <p class="text-dark mb-1 small text-uppercase">
            <?php 
            $web_email = [];
            if (!empty($c_web)) $web_email[] = "Web: " . caseFormat($c_web);
            if (!empty($c_email)) $web_email[] = "Email: " . caseFormat($c_email);
            if (!empty($web_email)) echo implode(" | ", $web_email);
            ?>
        </p>

        <p class="text-dark mb-1 small text-uppercase">
            <?php 
            $tin_vrn = [];
            if (!empty($c_tin)) $tin_vrn[] = "TIN: " . caseFormat($c_tin);
            if (!empty($c_vrn)) $tin_vrn[] = "VRN: " . caseFormat($c_vrn);
            if (!empty($tin_vrn)) echo implode(" | ", $tin_vrn);
            ?>
        </p>

        <div class="mt-3">
            <h3 class="text-uppercase text-dark fw-bold mb-1"><?= htmlspecialchars(t('QUOTATIONS REPORT')) ?></h3>
            <p class="text-dark"><?= htmlspecialchars(t('Printed on')) ?> <?= date('F j, Y h:i A') ?></p>
        </div>
        <hr>
    </div>

    <!-- Breadcrumbs -->
    <nav aria-label="breadcrumb" class="mb-3 d-print-none">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="<?= getUrl('dashboard') ?>"><?= htmlspecialchars(t('Dashboard')) ?></a></li>
            <li class="breadcrumb-item active"><?= htmlspecialchars(t('Quotations')) ?></li>
        </ol>
    </nav>

    <!-- Page Header -->
    <div class="row mb-5 d-print-none">
        <div class="col-12">
            <div class="d-flex justify-content-between align-items-center">
                <div>
                    <h2 class="fw-bold mb-1">
                        <i class="bi bi-file-earmark-text text-primary me-2"></i><?= htmlspecialchars(t('Quotations')) ?>
                    </h2>
                    <p class="text-muted mb-0"><?= htmlspecialchars(t('Manage customer quotations and estimates')) ?></p>
                </div>
                <div class="d-flex gap-2">
                    <?php if ($sr_enabled): ?>
                    <button type="button" class="btn btn-sm shadow-sm <?= $sr_count > 0 ? 'btn-outline-primary' : 'btn-outline-secondary' ?>" id="srToggle"
                            data-bs-toggle="collapse" data-bs-target="#srPanel" aria-expanded="<?= $sr_open ? 'true' : 'false' ?>">
                        <i class="bi bi-inbox me-1"></i> <?= t('Requests from systems') ?>
                        <span class="badge rounded-pill <?= $sr_count > 0 ? 'bg-primary' : 'bg-secondary' ?> ms-1" id="srCount"><?= $sr_count ?></span>
                    </button>
                    <?php endif; ?>
                    <a href="<?= getUrl('quotation_create') ?>" class="btn btn-primary btn-sm shadow-sm">
                        <i class="bi bi-plus-circle me-1"></i> <?= htmlspecialchars(t('New Quotation')) ?>
                    </a>
                </div>
            </div>
        </div>
    </div>

    <!-- Scrollable Content Wrapper -->
    <div>
    <?php if ($sr_enabled): ?>
    <!-- Subscription requests sent by companies from their Subscription page (platform root only). -->
    <div class="collapse <?= $sr_open ? 'show' : '' ?> mb-4 d-print-none" id="srPanel">
        <div class="card border-0 shadow-sm" style="border:1px solid #b6ccfe !important;">
            <div class="card-header bg-white py-2 d-flex justify-content-between align-items-center">
                <h6 class="mb-0 fw-bold text-primary"><i class="bi bi-inbox me-2"></i><?= t('Requests from systems') ?></h6>
                <small class="text-muted"><?= t('A company chose a plan on its Subscription page. Create the quotation — it fills in from the request.') ?></small>
            </div>
            <div class="card-body p-2">
                <div class="d-none d-md-block"><table data-print-band="always" id="srTable" class="table table-hover align-middle w-100" data-bms-cards="off">
                    <thead class="table-light"><tr><th><?= htmlspecialchars(t('S/NO')) ?></th><th><?= t('Request') ?></th><th><?= t('Company') ?></th><th><?= t('Phone') ?></th><th><?= t('Asked for') ?></th><th class="text-end"><?= t('Total') ?></th><th><?= t('Date') ?></th><th class="text-end"><?= t('Actions') ?></th></tr></thead>
                    <tbody></tbody></table></div>
                <div class="d-md-none row g-2" id="srCards"></div>
            </div>
        </div>
    </div>
    <?php endif; ?>
    <?php if ($attention): ?>
    <div class="alert border-0 shadow-sm d-flex flex-wrap align-items-center gap-2 mb-4 d-print-none" style="background:#fff9e6; border-left:5px solid #ffc107 !important; border-radius:10px;">
        <i class="bi bi-funnel-fill fs-5 text-warning"></i>
        <div class="flex-grow-1">
            <strong><?= htmlspecialchars(t('Showing only quotations that need attention')) ?></strong>
            <span class="text-muted small d-block"><?= htmlspecialchars(t('Expiring within 5 days — still open (pending / sent / draft).')) ?></span>
        </div>
        <a href="<?= getUrl('quotations') ?>" class="btn btn-sm btn-outline-secondary"><i class="bi bi-x-circle me-1"></i> <?= htmlspecialchars(t('Show all quotations')) ?></a>
    </div>
    <?php endif; ?>
    <!-- Print Summary Cards — lean, fixed-font stand-in for the Statistics
         Cards below so large values (e.g. Total Quote Value) can never
         overflow their card on the printed page; matches the pattern already
         proven on Delivery Notes print. -->
    <div class="d-none d-print-block mb-4">
        <div class="row g-2" style="display: flex !important; flex-direction: row !important; flex-wrap: nowrap !important;">
            <div class="col-3" style="flex: 1 1 0px !important;">
                <div style="border: 1px solid #badbcc; padding: 8px; text-align: center; height: 100%;">
                    <p style="color: #0f5132; font-size: 7pt; text-transform: uppercase; margin-bottom: 4px; font-weight: 700;"><?= htmlspecialchars(t('Total Quotes')) ?></p>
                    <h3 style="color: #0f5132; font-weight: 800; margin: 0; font-size: 13pt;"><?= $stats['total_quotes'] ?></h3>
                </div>
            </div>
            <div class="col-3" style="flex: 1 1 0px !important;">
                <div style="border: 1px solid #badbcc; padding: 8px; text-align: center; height: 100%;">
                    <p style="color: #0f5132; font-size: 7pt; text-transform: uppercase; margin-bottom: 4px; font-weight: 700;"><?= htmlspecialchars(t('Pending')) ?></p>
                    <h3 style="color: #0f5132; font-weight: 800; margin: 0; font-size: 13pt;"><?= $stats['pending'] ?></h3>
                </div>
            </div>
            <div class="col-3" style="flex: 1 1 0px !important;">
                <div style="border: 1px solid #badbcc; padding: 8px; text-align: center; height: 100%;">
                    <p style="color: #0f5132; font-size: 7pt; text-transform: uppercase; margin-bottom: 4px; font-weight: 700;"><?= htmlspecialchars(t('Win Rate')) ?></p>
                    <h3 style="color: #0f5132; font-weight: 800; margin: 0; font-size: 13pt;"><?= $stats['win_rate'] !== null ? $stats['win_rate'] . '%' : 'N/A' ?></h3>
                </div>
            </div>
            <div class="col-3" style="flex: 1 1 0px !important;">
                <div style="border: 1px solid #badbcc; padding: 8px; text-align: center; height: 100%;">
                    <p style="color: #0f5132; font-size: 7pt; text-transform: uppercase; margin-bottom: 4px; font-weight: 700;"><?= htmlspecialchars(t('Total Quote Value')) ?></p>
                    <h3 style="color: #0f5132; font-weight: 800; margin: 0; font-size: 11pt; word-break: break-word;"><?= number_format($stats['total_value'], 2) ?></h3>
                </div>
            </div>
        </div>
    </div>

    <!-- Statistics Cards -->
    <div class="row g-4 mb-5 flex-nowrap-print d-print-none">
        <div class="col-md-3 col-3-print">
            <div class="card custom-stat-card h-100 shadow-sm p-3">
                <div class="card-body p-0 d-flex align-items-center">
                    <div class="stats-icon d-print-none"><i class="bi bi-file-earmark-text"></i></div>
                    <div>
                        <h4 class="mb-0 fw-bold"><?= $stats['total_quotes'] ?></h4>
                        <small class="text-uppercase small fw-bold"><?= htmlspecialchars(t('Total Quotes')) ?></small>
                        <?php if ($stats['converted'] > 0): ?>
                        <div style="font-size:0.7rem;margin-top:2px;color:#198754;"><i class="bi bi-check2-circle me-1"></i><?= $stats['converted'] ?> converted</div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-md-3 col-3-print">
            <div class="card custom-stat-card h-100 shadow-sm p-3">
                <div class="card-body p-0 d-flex align-items-center">
                    <div class="stats-icon d-print-none"><i class="bi bi-clock-history"></i></div>
                    <div>
                        <h4 class="mb-0 fw-bold"><?= $stats['pending'] ?></h4>
                        <small class="text-uppercase small fw-bold"><?= htmlspecialchars(t('Pending')) ?></small>
                        <?php if ($stats['expiring_soon'] > 0): ?>
                        <div style="font-size:0.7rem;margin-top:2px;color:#856404;"><i class="bi bi-exclamation-triangle-fill me-1"></i><?= htmlspecialchars(sprintf(t('%d expiring soon'), $stats['expiring_soon'])) ?></div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-md-3 col-3-print">
            <div class="card custom-stat-card h-100 shadow-sm p-3">
                <div class="card-body p-0 d-flex align-items-center">
                    <div class="stats-icon d-print-none"><i class="bi bi-trophy"></i></div>
                    <div>
                        <h4 class="mb-0 fw-bold"><?= $stats['win_rate'] !== null ? $stats['win_rate'] . '%' : 'N/A' ?></h4>
                        <small class="text-uppercase small fw-bold"><?= htmlspecialchars(t('Win Rate')) ?></small>
                        <div style="font-size:0.7rem;margin-top:2px;color:#0f5132;"><?= $stats['approved'] ?> approved · <?= $stats['declined'] ?> declined</div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-md-3 col-3-print">
            <div class="card custom-stat-card h-100 shadow-sm p-3">
                <div class="card-body p-0 d-flex align-items-center">
                    <div class="stats-icon d-print-none"><i class="bi bi-cash-stack"></i></div>
                    <div>
                        <h4 class="mb-0 fw-bold"><?= number_format($stats['total_value'], 2) ?></h4>
                        <small class="text-uppercase small fw-bold"><?= htmlspecialchars(t('Total Quote Value')) ?></small>
                        <?php if ($stats['expired'] > 0): ?>
                        <div style="font-size:0.7rem;margin-top:2px;color:#dc3545;"><i class="bi bi-x-circle me-1"></i><?= $stats['expired'] ?> expired</div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Filters & Search Card -->
    <div class="card mb-5 border-0 shadow-sm d-print-none">
        <div class="card-header bg-light py-3">
            <h6 class="mb-0 fw-bold"><i class="bi bi-funnel me-2"></i><?= htmlspecialchars(t('Filters & Search')) ?></h6>
        </div>
        <div class="card-body">
            <form action="" method="GET" class="row g-3">
                <div class="col-md-3">
                    <label class="form-label small fw-bold text-muted text-uppercase"><?= htmlspecialchars(t('Customer')) ?></label>
                    <select name="customer" id="quoteCustomerFilter" class="form-select border-0 bg-light select2-static">
                        <option value=""><?= htmlspecialchars(t('All Customers')) ?></option>
                        <?php foreach ($customers as $c): ?>
                            <option value="<?= $c['customer_id'] ?>" <?= $customer_filter == $c['customer_id'] ? 'selected' : '' ?>>
                                <?= caseFormat($c['customer_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label small fw-bold text-muted text-uppercase"><?= htmlspecialchars(t('Status')) ?></label>
                    <select name="status" class="form-select border-0 bg-light">
                        <option value=""><?= htmlspecialchars(t('All Statuses')) ?></option>
                        <option value="draft" <?= $status_filter == 'draft' ? 'selected' : '' ?>><?= htmlspecialchars(t('Draft')) ?></option>
                        <option value="pending" <?= $status_filter == 'pending' ? 'selected' : '' ?>><?= htmlspecialchars(t('Pending')) ?></option>
                        <option value="reviewed" <?= $status_filter == 'reviewed' ? 'selected' : '' ?>><?= htmlspecialchars(t('Reviewed')) ?></option>
                        <option value="approved" <?= $status_filter == 'approved' ? 'selected' : '' ?>><?= htmlspecialchars(t('Approved')) ?></option>
                        <option value="cancelled" <?= $status_filter == 'cancelled' ? 'selected' : '' ?>><?= htmlspecialchars(t('Declined')) ?></option>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label small fw-bold text-muted text-uppercase"><?= htmlspecialchars(t('Date From')) ?></label>
                    <input type="date" name="date_from" class="form-control border-0 bg-light" value="<?= $date_from ?>">
                </div>
                <div class="col-md-2">
                    <label class="form-label small fw-bold text-muted text-uppercase"><?= htmlspecialchars(t('Date To')) ?></label>
                    <input type="date" name="date_to" class="form-control border-0 bg-light" value="<?= $date_to ?>">
                </div>
                <div class="col-md-3 d-flex align-items-end">
                    <button type="submit" class="btn btn-primary btn-sm shadow-sm px-4 fw-bold me-2">
                        <i class="bi bi-filter me-1"></i> <?= htmlspecialchars(t('Apply')) ?>
                    </button>
                    <a href="quotations.php" class="btn btn-outline-secondary btn-sm px-4">
                        <i class="bi bi-arrow-clockwise"></i> <?= htmlspecialchars(t('Reset')) ?>
                    </a>
                </div>
            </form>
        </div>
    </div>

    <!-- Actions Bar -->
    <div class="mb-3 d-print-none text-start">
        <span class="badge bg-white text-dark border border-light-subtle px-3 py-2 fs-6 rounded-2 shadow-sm">
            <i class="bi bi-check-circle-fill text-success me-1"></i> <?= htmlspecialchars(t('Quotation Records')) ?>
        </span>
    </div>

    <div class="d-flex justify-content-between align-items-center mb-4 d-print-none">
        <div class="d-flex align-items-center gap-3">
            <div class="btn-group shadow-sm" style="border: 1px solid #dee2e6; border-radius: 8px; overflow: hidden;">
                <button type="button" class="btn btn-white fw-medium px-3 border-0" onclick="copyTable()" style="background: #fff; color: #444;">
                    <i class="bi bi-clipboard text-info me-1"></i> <?= htmlspecialchars(t('Copy')) ?>
                </button>
                <div style="width: 1px; background: #eee; height: 24px; margin-top: 6px;"></div>
                <button type="button" class="btn btn-white fw-medium px-3 border-0" onclick="exportExcel()" style="background: #fff; color: #444;">
                    <i class="bi bi-file-earmark-spreadsheet text-success me-1"></i> <?= t('Excel') ?>
                </button>
                <div style="width: 1px; background: #eee; height: 24px; margin-top: 6px;"></div>
                <button type="button" class="btn btn-white fw-medium px-3 border-0" onclick="window.print()" style="background: #fff; color: #444;">
                    <i class="bi bi-printer text-primary me-1"></i> <?= htmlspecialchars(t('Print')) ?>
                </button>
            </div>
        </div>
    </div>

    <!-- Quotations Table Card -->
    <div class="card shadow-sm border-0" id="quotationsTableCard">
        <div class="table-responsive">
            <table data-print-band="always" class="table table-hover align-middle mb-0" id="quotationsTable" style="width:100%">
                <thead class="bg-light text-uppercase small fw-bold">
                    <tr>
                        <th style="width:50px;" class="ps-4"><?= htmlspecialchars(t('S/NO')) ?></th>
                        <th class="ps-4"><?= htmlspecialchars(t('Quotation #')) ?></th>
                        <th><?= htmlspecialchars(t('Date')) ?></th>
                        <th><?= htmlspecialchars(t('Customer')) ?></th>
                        <th class="text-center"><?= htmlspecialchars(t('Items')) ?></th>
                        <th class="text-end"><?= htmlspecialchars(t('Total Amount')) ?></th>
                        <th class="text-center"><?= htmlspecialchars(t('Expires')) ?></th>
                        <th class="text-center"><?= htmlspecialchars(t('Status')) ?></th>
                        <th class="text-center pe-4 d-print-none"><?= htmlspecialchars(t('Actions')) ?></th>
                    </tr>
                </thead>
                        <tbody>
                                <?php
                                $total_rows = count($quotations);
                                $sn = 1;
                                foreach ($quotations as $index => $q):
                                    $dropup   = ($total_rows > 3 && $index > $total_rows - 3) ? 'dropup' : '';
                                    $q_status = $q['status'] ?: 'pending';
                                    // Age badge — open quotes only
                                    $age_html = '';
                                    if (in_array($q_status, ['draft','pending','reviewed'])) {
                                        $q_age = (int)floor((time() - strtotime($q['order_date'])) / 86400);
                                        if ($q_age > 0) {
                                            if ($q_age < 7)       $al = $q_age . 'd ago';
                                            elseif ($q_age < 30)  $al = ceil($q_age / 7) . 'w ago';
                                            else                  $al = floor($q_age / 30) . 'mo ago';
                                            $ac = $q_age >= 14 ? 'danger' : ($q_age >= 7 ? 'warning' : 'secondary');
                                            $age_html = '<br><span class="badge bg-' . $ac . ' bg-opacity-10 text-' . $ac . '" style="font-size:0.65rem;">' . $al . '</span>';
                                        }
                                    }
                                    // Expiry cell HTML
                                    $vld = $q['quote_valid_until'] ?? '';
                                    if (!empty($vld)) {
                                        $dleft = (int)floor((strtotime($vld) - time()) / 86400);
                                        if (in_array($q_status, ['approved','cancelled'])) {
                                            $exp_html = '<small class="text-muted">' . date('d M Y', strtotime($vld)) . '</small>';
                                        } elseif ($dleft < 0) {
                                            $exp_html = '<span class="badge bg-danger" style="font-size:0.7rem;">' . t('Expired') . '</span>';
                                        } elseif ($dleft === 0) {
                                            $exp_html = '<span class="badge bg-danger" style="font-size:0.7rem;">' . t('Today') . '</span>';
                                        } elseif ($dleft <= 3) {
                                            $exp_html = '<span class="badge bg-danger" style="font-size:0.7rem;">' . t('In') . ' ' . $dleft . 'd</span>';
                                        } elseif ($dleft <= 7) {
                                            $exp_html = '<span class="badge bg-warning text-dark" style="font-size:0.7rem;">' . t('In') . ' ' . $dleft . 'd</span>';
                                        } else {
                                            $exp_html = '<small>' . date('d M Y', strtotime($vld)) . '</small>';
                                        }
                                    } else {
                                        $exp_html = '<span class="text-muted small">—</span>';
                                    }
                                ?>
                                    <tr>
                                        <td class="ps-4 text-muted small fw-bold"><?= $sn++ ?></td>
                                        <td class="ps-4 fw-bold text-primary"><?= caseFormat($q['order_number']) ?></td>
                                        <td><?= date('d M, Y', strtotime($q['order_date'])) ?><?= $age_html ?></td>
                                        <td>
                                            <div class="fw-bold"><?= caseFormat($q['customer_name']) ?></div>
                                            <?php if ($q['company_name']): ?>
                                                <small class="text-muted"><?= caseFormat($q['company_name']) ?></small>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-center">
                                            <?= $q['total_items'] ?>
                                        </td>
                                        <td class="text-end fw-bold">
                                            <?= $q['currency'] ?> <?= number_format($q['grand_total'], 2) ?>
                                        </td>
                                        <td class="text-center"><?= $exp_html ?></td>
                                        <td class="text-center">
                                            <?php
                                            $status = $q_status;
                                            $status_classes = [
                                                'draft' => 'status-secondary',
                                                'pending' => 'status-warning',
                                                'reviewed' => 'status-info',
                                                'approved' => 'status-completed',
                                                'cancelled' => 'status-danger'
                                            ];
                                            $status_labels = [
                                                'draft' => 'Draft',
                                                'pending' => 'Pending',
                                                'reviewed' => 'Reviewed',
                                                'approved' => 'Approved',
                                                'cancelled' => 'Declined'
                                            ];
                                            $badgeClass = $status_classes[$status] ?? 'status-secondary';
                                            $label = $status_labels[$status] ?? ucfirst($status);
                                            ?>
                                            <span class="badge rounded-pill <?= $badgeClass ?> bg-opacity-10 py-2 px-3" style="min-width: 100px; color: currentcolor !important;"><?= strtoupper($label) ?></span>
                                            <?php if (!empty($q['converted_to_so_id'])): ?>
                                            <br><span class="badge bg-success bg-opacity-10 text-success mt-1" style="font-size:0.65rem;"><i class="bi bi-check2-circle me-1"></i><?= htmlspecialchars(t('Converted')) ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-center pe-4 d-print-none">
                                            <div class="btn-group <?= $dropup ?>">
                                                <button type="button" class="btn btn-sm btn-outline-primary dropdown-toggle" data-bs-toggle="dropdown">
                                                    <i class="bi bi-gear"></i>
                                                </button>
                                                <ul class="dropdown-menu dropdown-menu-end shadow">
                                                    <li>
                                                        <a class="dropdown-item" href="<?= getUrl('quotation_view') ?>?id=<?= $q['sales_order_id'] ?>">
                                                            <i class="bi bi-eye text-primary me-2"></i> <?= htmlspecialchars(t('View Details')) ?>
                                                        </a>
                                                    </li>
                                                    <?php if ($status !== 'approved'): ?>
                                                    <li>
                                                        <a class="dropdown-item" href="<?= getUrl('quotation_edit') ?>?id=<?= $q['sales_order_id'] ?>">
                                                            <i class="bi bi-pencil text-info me-2"></i> <?= htmlspecialchars(t('Edit Quote')) ?>
                                                        </a>
                                                    </li>
                                                    <?php endif; ?>
                                                    <?php if ($status === 'pending' && $can_review): ?>
                                                    <li>
                                                        <a class="dropdown-item text-primary" href="javascript:void(0)" onclick="reviewQuotation(<?= $q['sales_order_id'] ?>)">
                                                            <i class="bi bi-clipboard-check me-2"></i> <?= htmlspecialchars(t('Mark as Reviewed')) ?>
                                                        </a>
                                                    </li>
                                                    <?php endif; ?>
                                                    <?php if ($status === 'reviewed' && $can_approve): ?>
                                                    <li>
                                                        <a class="dropdown-item text-success" href="javascript:void(0)" onclick="approveQuotation(<?= $q['sales_order_id'] ?>)">
                                                            <i class="bi bi-check2-circle me-2"></i> <?= htmlspecialchars(t('Approve')) ?>
                                                        </a>
                                                    </li>
                                                    <?php endif; ?>
                                                    <?php if ($status === 'approved' && empty($q['converted_to_so_id'])): ?>
                                                    <li>
                                                        <a class="dropdown-item text-success" href="javascript:void(0)" onclick="convertToOrder(<?= $q['sales_order_id'] ?>)">
                                                            <i class="bi bi-check-circle me-2"></i> <?= htmlspecialchars(t('Convert to Order')) ?>
                                                        </a>
                                                    </li>
                                                    <?php endif; ?>
                                                    <li>
                                                        <div class="d-flex align-items-center dropdown-item py-0 pe-1">
                                                            <a class="flex-grow-1 py-2 text-decoration-none text-dark" href="javascript:void(0)" onclick="printQuote(<?= $q['sales_order_id'] ?>)">
                                                                <i class="bi bi-printer text-secondary me-2"></i> <?= htmlspecialchars(t('Print PDF')) ?>
                                                            </a>
                                                            <button type="button" class="btn btn-sm border-0 p-1 text-muted" title="<?= htmlspecialchars(t('Choose a different template')) ?>" onclick="event.stopPropagation(); $('#qtTplSub<?= $q['sales_order_id'] ?>').toggleClass('d-none'); $(this).find('i').toggleClass('bi-chevron-down bi-chevron-up');">
                                                                <i class="bi bi-chevron-down"></i>
                                                            </button>
                                                        </div>
                                                        <ul class="list-unstyled ms-4 mb-1 d-none" id="qtTplSub<?= $q['sales_order_id'] ?>">
                                                            <li><a class="dropdown-item py-1 small text-muted" href="javascript:void(0)" onclick="printQuote(<?= $q['sales_order_id'] ?>, 'noir')"><?= htmlspecialchars(t('Noir Template')) ?></a></li>
                                                            <li><a class="dropdown-item py-1 small text-muted" href="javascript:void(0)" onclick="printQuote(<?= $q['sales_order_id'] ?>, 'meadow')"><?= htmlspecialchars(t('Meadow Template')) ?></a></li>
                                                            <li><a class="dropdown-item py-1 small text-muted" href="javascript:void(0)" onclick="printQuote(<?= $q['sales_order_id'] ?>, 'terra')"><?= htmlspecialchars(t('Terra Template')) ?></a></li>
                                                        </ul>
                                                    </li>
                                                    <?php if ($status !== 'approved' && $status !== 'cancelled'): ?>
                                                    <li><hr class="dropdown-divider"></li>
                                                    <li>
                                                        <a class="dropdown-item text-warning" href="javascript:void(0)" onclick="declineQuotation(<?= $q['sales_order_id'] ?>)">
                                                            <i class="bi bi-x-octagon me-2"></i> <?= htmlspecialchars(t('Decline')) ?>
                                                        </a>
                                                    </li>
                                                    <?php endif; ?>
                                                    <?php if ($status !== 'approved'): ?>
                                                    <li>
                                                        <a class="dropdown-item text-danger" href="javascript:void(0)" onclick="deleteQuote(<?= $q['sales_order_id'] ?>)">
                                                            <i class="bi bi-trash me-2"></i> <?= htmlspecialchars(t('Delete Quote')) ?>
                                                        </a>
                                                    </li>
                                                    <?php endif; ?>
                                                </ul>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script>
$(document).ready(function() {
    logReportAction('Viewed Quotations List', 'User viewed the list of customer quotations');

    // §UI-2 — DataTable for search + sort. On desktop paging stays off so ALL rows
    // are in the DOM for copyTable()/exportExcel() (which read the table DOM).
    // On a phone the list is cards, 25 a page with next / previous under them;
    // copy/export show every row for a moment first (qtAllRows below).
    if (!$.fn.DataTable.isDataTable('#quotationsTable')) {
        const qtPhone = window.matchMedia('(max-width: 767.98px)').matches && !window.BMS_SMART_POS;
        $('#quotationsTable').DataTable({
            paging: qtPhone,
            pageLength: 25,
            responsive: false,
            scrollX: true,
            order: [],
            columnDefs: [{ orderable: false, targets: -1 }],
            language: { emptyTable: <?= tj('No quotations found.') ?>, zeroRecords: <?= tj('No matching quotations.') ?> }
        });
    }

    // §UI-3 — DB-backed Customer filter as a searchable Select2.
    if ($('#quoteCustomerFilter').length && !$('#quoteCustomerFilter').hasClass('select2-hidden-accessible')) {
        $('#quoteCustomerFilter').select2({
            theme: 'bootstrap-5',
            placeholder: <?= tj('All Customers') ?>,
            allowClear: true,
            width: '100%'
        });
    }
});

function reviewQuotation(id) {
    Swal.fire({
        title: <?= tj('Mark as Reviewed?') ?>,
        text: <?= tj('Confirm that you have reviewed this quotation.') ?>,
        icon: 'question',
        showCancelButton: true,
        confirmButtonText: <?= tj('Yes, Reviewed') ?>
    }).then((result) => {
        if (result.isConfirmed) {
            postWorkflow('<?= buildUrl('api/account/review_quotation.php') ?>', id, 'Submitting review...');
        }
    });
}

function approveQuotation(id) {
    Swal.fire({
        title: <?= tj('Approve Quotation?') ?>,
        text: <?= tj('Approving makes the quotation ready to convert into a sales order.') ?>,
        icon: 'question',
        showCancelButton: true,
        confirmButtonText: <?= tj('Yes, Approve') ?>,
        confirmButtonColor: '#10b981'
    }).then((result) => {
        if (result.isConfirmed) {
            postWorkflow('<?= buildUrl('api/account/approve_quotation.php') ?>', id, 'Approving...');
        }
    });
}

function declineQuotation(id) {
    Swal.fire({
        title: <?= tj('Decline Quotation?') ?>,
        text: <?= tj('This will mark the quotation as declined.') ?>,
        icon: 'warning',
        showCancelButton: true,
        confirmButtonText: <?= tj('Yes, Decline') ?>,
        confirmButtonColor: '#d33'
    }).then((result) => {
        if (result.isConfirmed) {
            $.post('<?= buildUrl('api/account/update_quotation_status.php') ?>',
                { quotation_id: id, status: 'cancelled' },
                function(res) {
                    if (res.success) {
                        Swal.fire({ icon: 'success', title: <?= tj('Declined') ?>, timer: 1500, showConfirmButton: false })
                            .then(() => location.reload());
                    } else {
                        Swal.fire(<?= tj('Error') ?>, res.message, 'error');
                    }
                }, 'json').fail(function() {
                    Swal.fire(<?= tj('Error') ?>, <?= tj('Communication with server failed') ?>, 'error');
                });
        }
    });
}

function postWorkflow(url, id, loadingTitle) {
    Swal.fire({ title: loadingTitle, didOpen: () => { Swal.showLoading(); } });
    $.post(url, { quotation_id: id }, function(res) {
        if (res.success) {
            Swal.fire({ icon: 'success', title: <?= tj('Done') ?>, text: res.message, timer: 1500, showConfirmButton: false })
                .then(() => location.reload());
        } else {
            Swal.fire(<?= tj('Error') ?>, res.message, 'error');
        }
    }, 'json').fail(function() {
        Swal.fire(<?= tj('Error') ?>, <?= tj('Communication with server failed') ?>, 'error');
    });
}

function convertToOrder(id) {
    Swal.fire({
        title: <?= tj('Convert to Sales Order?') ?>,
        text: <?= tj('This will turn this quotation into an active sales order and remove it from the quotations list.') ?>,
        icon: 'question',
        showCancelButton: true,
        confirmButtonText: <?= tj('Yes, Convert') ?>,
        confirmButtonColor: '#10b981'
    }).then((result) => {
        if (result.isConfirmed) {
            Swal.fire({ title: <?= tj('Converting...') ?>, didOpen: () => { Swal.showLoading(); } });
            
            $.post('<?= buildUrl('api/account/convert_quote_to_order.php') ?>', { id: id }, function(res) {
                if (res.success) {
                    Swal.fire({
                        icon: 'success',
                        title: <?= tj('Converted!') ?>,
                        text: <?= tj('Quotation has been successfully converted to a Sales Order.') ?>,
                        timer: 2000,
                        showConfirmButton: false
                    }).then(() => {
                        window.location.href = '<?= getUrl('sales_orders') ?>';
                    });
                } else {
                    Swal.fire(<?= tj('Error') ?>, res.message, 'error');
                }
            }, 'json');
        }
    });
}

function deleteQuote(id) {
    Swal.fire({
        title: <?= tj('Delete Quotation?') ?>,
        text: <?= tj('This action cannot be undone!') ?>,
        icon: 'warning',
        showCancelButton: true,
        confirmButtonText: <?= tj('Yes, Delete') ?>,
        confirmButtonColor: '#d33'
    }).then((result) => {
        if (result.isConfirmed) {
            $.ajax({
                url: '<?= buildUrl('api/account/delete_quotation.php') ?>',
                type: 'POST',
                data: { quotation_id: id },
                dataType: 'json',
                success: function(response) {
                    if (response.success) {
                        Swal.fire(<?= tj('Deleted') ?>, <?= tj('Quotation removed successfully') ?>, 'success').then(() => {
                            location.reload();
                        });
                    } else {
                        Swal.fire(<?= tj('Error') ?>, response.message, 'error');
                    }
                }
            });
        }
    });
}

const QT_PRINT_TEMPLATES_LIST = {
    standard: '<?= getUrl('print_quotation') ?>',
    noir:     '<?= getUrl('print_quotation_noir') ?>',
    meadow:   '<?= getUrl('print_quotation_meadow') ?>',
    terra:    '<?= getUrl('print_quotation_terra') ?>'
};
function printQuote(id, template) {
    const base = QT_PRINT_TEMPLATES_LIST[template] || QT_PRINT_TEMPLATES_LIST.standard;
    window.open(base + '?id=' + id, '_blank');
}

// Phone only (paging is on there): show every row while copy/export read the table, then go back.
function qtAllRows(fn) {
    const dt = $.fn.DataTable.isDataTable('#quotationsTable') ? $('#quotationsTable').DataTable() : null;
    const paged = dt && dt.settings()[0].oFeatures.bPaginate;
    const len = paged ? dt.page.len() : null, pg = paged ? dt.page() : null;
    if (paged) dt.page.len(-1).draw(false);
    try { fn(); } finally { if (paged) dt.page.len(len).page(pg).draw(false); }
}

function copyTable() { qtAllRows(copyTableNow); }
function exportExcel() { qtAllRows(exportExcelNow); }

function copyTableNow() {
    let table = document.getElementById('quotationsTable');
    let range = document.createRange();
    range.selectNode(table);
    window.getSelection().removeAllRanges();
    window.getSelection().addRange(range);
    document.execCommand('copy');
    window.getSelection().removeAllRanges();
    logReportAction('Copied Quotations Table', 'User copied quotations table to clipboard');
    Swal.fire({ icon: 'success', title: <?= tj('Copied!') ?>, text: <?= tj('Table data copied to clipboard') ?>, timer: 1500, showConfirmButton: false });
}

function exportExcelNow() {
    let table = document.getElementById('quotationsTable');
    let rows = table.querySelectorAll('tr');
    let csv = [];
    for (let i = 0; i < rows.length; i++) {
        let row = [], cols = rows[i].querySelectorAll('td, th');
        for (let j = 0; j < cols.length - 1; j++) { // Skip actions column
            row.push('"' + cols[j].innerText.replace(/"/g, '""') + '"');
        }
        csv.push(row.join(','));
    }
    let csvContent = csv.join("\n");
    let blob = new Blob([csvContent], { type: 'text/csv;charset=utf-8;' });
    let url = URL.createObjectURL(blob);
    let link = document.createElement("a");
    link.setAttribute("href", url);
    link.setAttribute("download", "quotations_report.csv");
    document.body.appendChild(link);
    link.click();
    logReportAction('Exported Quotations', 'User exported quotations list to CSV');
}
</script>

<?php if ($sr_enabled): ?>
<script>
$(function () {
    const SR_API = <?= json_encode(buildUrl('api/platform/subscription_requests.php')) ?>, SR_CSRF = <?= json_encode(csrf_token()) ?>;
    const SR_CREATE = <?= json_encode(getUrl('quotation_create')) ?>;
    const SL = <?= json_encode([
        'none' => t('No requests waiting.'), 'create' => t('Create quotation'), 'decline' => t('Decline'),
        'linked' => t('Customer'), 'notLinked' => t('Not linked to a customer yet'),
        'declineQ' => t('Decline this request?'), 'reason' => t('Reason (the company sees it)'), 'reasonReq' => t('Give the company a reason.'),
        'yesDecline' => t('Yes, decline'), 'cancel' => t('Cancel'), 'done' => t('Done'), 'error' => t('Error'),
    ]) ?>;
    const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const money = n => Number(n || 0).toLocaleString(undefined, { minimumFractionDigits: 0, maximumFractionDigits: 2 });
    const dmy = s => s ? String(s).slice(0, 10).split('-').reverse().join('/') : '—';
    const asked = r => (r.lines || []).map(l => esc(l.name) + (Number(l.qty) !== 1 ? ` × ${Number(l.qty)}` : '') + (l.term ? ` <span class="text-primary">(${esc(l.term)})</span>` : '')).join('<br>');
    const who = r => `<div class="fw-semibold">${esc(r.company)}</div><div class="small text-muted">${esc(r.subdomain)}</div>
        <div class="small">${r.customer ? `<i class="bi bi-person-check text-primary me-1"></i>${esc(r.customer)}` : `<span class="text-muted">${SL.notLinked}</span>`}</div>`;
    let canCreate = false;
    const gear = r => {
        if (!canCreate) return '';
        return `<div class="dropdown d-flex justify-content-end"><button class="btn btn-sm btn-outline-primary dropdown-toggle shadow-sm px-2" type="button" data-bs-toggle="dropdown" aria-expanded="false"><i class="bi bi-gear-fill me-1"></i></button>
            <ul class="dropdown-menu dropdown-menu-end shadow border-0 p-2">
                <li><a class="dropdown-item py-2 rounded" href="${SR_CREATE}?request=${r.id}"><i class="bi bi-file-earmark-plus text-primary me-2"></i>${SL.create}</a></li>
                <li><hr class="dropdown-divider"></li>
                <li><button type="button" class="dropdown-item py-2 rounded text-danger sr-decline" data-id="${r.id}"><i class="bi bi-x-circle text-danger me-2"></i>${SL.decline}</button></li>
            </ul></div>`;
    };
    const srTable = $('#srTable').DataTable({ responsive: false, scrollX: true, pageLength: 25, order: [], dom: 'rtip',
        language: { emptyTable: SL.none, zeroRecords: SL.none }, columnDefs: [{ targets: [0, 7], orderable: false }] });

    function loadRequests() {
        $.getJSON(SR_API).done(r => {
            if (!r.success) return;
            canCreate = !!r.can_create;
            const list = r.requests || [];
            $('#srCount').text(list.length).toggleClass('bg-primary', list.length > 0).toggleClass('bg-secondary', !list.length);
            srTable.clear().rows.add(list.map((x, i) => [i + 1, `<span class="fw-bold">${esc(x.number)}</span>`, who(x),
                x.phone ? `<a href="tel:${esc(x.phone)}">${esc(x.phone)}</a>` : '—', `<div class="small">${asked(x)}</div>`,
                money(x.total), dmy(x.date), gear(x)])).draw();
            $('#srCards').html(list.length ? list.map(x => `<div class="col-12"><div class="card border-0 shadow-sm"><div class="card-body p-3">
                <div class="d-flex justify-content-between"><span class="fw-bold">${esc(x.number)}</span><small class="text-muted">${dmy(x.date)}</small></div>
                ${who(x)}${x.phone ? `<div class="small"><i class="bi bi-telephone text-primary me-1"></i><a href="tel:${esc(x.phone)}">${esc(x.phone)}</a></div>` : ''}
                <div class="small mt-1">${asked(x)}</div><div class="fw-bold text-primary mt-1">${money(x.total)} <?= htmlspecialchars(bmsCompanyCurrency()) ?></div></div>
                ${canCreate ? `<div class="card-footer bg-white border-top p-0"><div style="display:flex;flex-wrap:nowrap;gap:4px;padding:6px;">
                    <a class="btn btn-sm btn-outline-primary" style="flex:1;padding:3px 4px;font-size:0.72rem" href="${SR_CREATE}?request=${x.id}" title="${esc(SL.create)}"><i class="bi bi-file-earmark-plus"></i></a>
                    <button type="button" class="btn btn-sm btn-outline-danger sr-decline" style="flex:1;padding:3px 4px;font-size:0.72rem" data-id="${x.id}" title="${esc(SL.decline)}"><i class="bi bi-x-circle"></i></button>
                </div></div>` : ''}</div></div>`).join('') : `<div class="col-12 text-center py-4 text-muted">${SL.none}</div>`);
        });
    }
    $('#srPanel').on('shown.bs.collapse', () => srTable.columns.adjust());
    $(document).on('click', '.sr-decline', function () {
        const id = $(this).data('id');
        Swal.fire({ title: SL.declineQ, input: 'textarea', inputLabel: SL.reason, icon: 'warning', showCancelButton: true,
            confirmButtonText: SL.yesDecline, cancelButtonText: SL.cancel, confirmButtonColor: '#dc3545',
            inputValidator: v => (!v || !v.trim()) ? SL.reasonReq : undefined })
        .then(x => {
            if (!x.isConfirmed) return;
            $.ajax({ url: SR_API, type: 'POST', dataType: 'json', data: { action: 'decline', id: id, reason: x.value, _csrf: SR_CSRF } })
                .done(r => {
                    loadRequests();
                    if (r.success) Swal.fire({ icon: 'success', title: SL.done, text: r.message, timer: 2500, showConfirmButton: false });
                    else Swal.fire({ icon: 'error', title: SL.error, text: r.message });
                })
                .fail(x => Swal.fire({ icon: 'error', title: SL.error, text: (x.responseJSON || {}).message || <?= tj('Something went wrong.') ?> }));
        });
    });
    loadRequests();
});
</script>
<?php endif; ?>

<?php includeFooter(); ?>
