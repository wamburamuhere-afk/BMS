<?php
// File: reports.php
require_once __DIR__ . '/../../../roots.php';

// Enforce permission BEFORE any output
autoEnforcePermission('reports');

// The ledger reports this hub embeds keep their own page_key's entitlement, so
// a page refused on its own route (e.g. POS Simple Mode — see
// simpleModeHiddenPageKeys()) is not reachable as ?report= here either.
$__hub_report_keys = [
    'balance_sheet'    => 'balance_sheet',
    'cash_flow'        => 'cash_flow',
    'trial_balance'    => 'trial_balance',
    'general_ledger'   => 'ledger_report',
    'journal_mappings' => 'chart_of_accounts',
];
$__hub_allows = static fn(string $key): bool => !function_exists('tenantModuleAllowsPage') || tenantModuleAllowsPage($key);
$__hub_report = $_GET['report'] ?? '';
if (isset($__hub_report_keys[$__hub_report]) && !$__hub_allows($__hub_report_keys[$__hub_report])) {
    bmsFeatureHalt($__hub_report_keys[$__hub_report]);
}
$__hub_show_financial = $__hub_allows('balance_sheet');

includeHeader();
?>

<div class="container-fluid mt-4">
    <!-- Breadcrumbs — also provide back navigation, so no separate header bar
         is needed (matches the breadcrumb pattern used across the system). -->
    <?php $current_report = $_GET['report'] ?? ''; ?>
    <nav aria-label="breadcrumb" class="mb-3 d-print-none">
        <ol class="breadcrumb mb-0">
            <li class="breadcrumb-item"><a href="<?= getUrl('dashboard') ?>"><?= htmlspecialchars(t('Dashboard')) ?></a></li>
            <?php if ($current_report !== ''): ?>
                <li class="breadcrumb-item"><a href="<?= getUrl('reports') ?>"><?= htmlspecialchars(t('Reports')) ?></a></li>
                <li class="breadcrumb-item active"><?= htmlspecialchars(ucwords(str_replace('_', ' ', $current_report))) ?></li>
            <?php else: ?>
                <li class="breadcrumb-item active"><?= htmlspecialchars(t('Reports')) ?></li>
            <?php endif; ?>
        </ol>
    </nav>

    <?php 
    $report = $_GET['report'] ?? '';
    
    if ($report === 'daily_sales') {
        include 'reps/daily_sales.php';
    } elseif ($report === 'sales_customer') {
        include 'reps/sales_customer.php';
    } elseif ($report === 'balance_sheet') {
        include 'reps/balance_sheet.php';
    } elseif ($report === 'cash_flow') {
        include 'reps/cash_flow.php';
    } elseif ($report === 'trial_balance') {
        include 'reps/trial_balance.php';
    } elseif ($report === 'general_ledger') {
        include 'reps/general_ledger.php';
    } elseif ($report === 'journal_mappings') {
        include 'reps/journal_mappings.php';
    } elseif ($report === 'stock_value') {
        include 'reps/stock_value.php';
    } elseif ($report === 'low_stock') {
        include 'reps/low_stock.php';
    } else {
    ?>
    <div class="row g-4 text-dark">
        <!-- Sales Reports -->
        <div class="col-md-4">
            <div class="card h-100 shadow-sm border-0 custom-stat-card-blue">
                <div class="card-body d-flex flex-column">
                    <h5 class="card-title fw-bold text-primary mb-4"><i class="bi bi-receipt me-2"></i> <?= htmlspecialchars(t('Sales Reports')) ?></h5>
                    <ul class="list-group list-group-flush bg-transparent flex-grow-1">
                        <li class="list-group-item bg-transparent d-flex justify-content-between align-items-center border-0 px-0">
                            <span><?= htmlspecialchars(t('Sales')) ?></span>
                            <a href="<?= getUrl('reports') ?>?report=daily_sales" class="btn btn-sm btn-primary rounded-pill px-3 shadow-sm"><?= htmlspecialchars(t('View Report')) ?></a>
                        </li>
                        <li class="list-group-item bg-transparent d-flex justify-content-between align-items-center border-0 px-0">
                            <span><?= htmlspecialchars(t('Sales by Customer')) ?></span>
                            <a href="<?= getUrl('reports') ?>?report=sales_customer" class="btn btn-sm btn-primary rounded-pill px-3 shadow-sm"><?= htmlspecialchars(t('View Report')) ?></a>
                        </li>
                        <li class="list-group-item bg-transparent d-flex justify-content-between align-items-center border-0 px-0">
                            <span class="text-muted"><?= htmlspecialchars(t('Sales by Product')) ?></span>
                            <span class="badge bg-light text-dark border-0 small"><?= htmlspecialchars(t('Coming Soon')) ?></span>
                        </li>
                    </ul>
                </div>
            </div>
        </div>

        <!-- Financial Reports -->
        <?php if ($__hub_show_financial): ?>
        <div class="col-md-4">
            <div class="card h-100 shadow-sm border-0 custom-stat-card-green">
                <div class="card-body d-flex flex-column">
                    <h5 class="card-title fw-bold text-success mb-4"><i class="bi bi-calculator me-2"></i> <?= htmlspecialchars(t('Financial Reports')) ?></h5>
                    <ul class="list-group list-group-flush bg-transparent flex-grow-1">
                        <li class="list-group-item bg-transparent d-flex justify-content-between align-items-center border-0 px-0">
                            <span><?= htmlspecialchars(t('Income Statement')) ?></span>
                            <a href="<?= getUrl('income_statement') ?>" class="btn btn-sm btn-success text-white rounded-pill px-3 shadow-sm"><?= htmlspecialchars(t('Open Report')) ?></a>
                        </li>
                        <li class="list-group-item bg-transparent d-flex justify-content-between align-items-center border-0 px-0">
                            <span><?= htmlspecialchars(t('Balance Sheet')) ?></span>
                            <a href="<?= getUrl('reports') ?>?report=balance_sheet" class="btn btn-sm btn-success text-white rounded-pill px-3 shadow-sm"><?= htmlspecialchars(t('View Report')) ?></a>
                        </li>
                        <li class="list-group-item bg-transparent d-flex justify-content-between align-items-center border-0 px-0">
                            <span><?= htmlspecialchars(t('Cash Flow Statement')) ?></span>
                            <a href="<?= getUrl('reports') ?>?report=cash_flow" class="btn btn-sm btn-success text-white rounded-pill px-3 shadow-sm"><?= htmlspecialchars(t('View Report')) ?></a>
                        </li>
                        <li class="list-group-item bg-transparent d-flex justify-content-between align-items-center border-0 px-0">
                            <span><?= htmlspecialchars(t('Trial Balance')) ?> <small class="text-muted fst-italic"><?= htmlspecialchars(t('(working doc)')) ?></small></span>
                            <a href="<?= getUrl('reports') ?>?report=trial_balance" class="btn btn-sm btn-success text-white rounded-pill px-3 shadow-sm"><?= htmlspecialchars(t('View Report')) ?></a>
                        </li>
                        <li class="list-group-item bg-transparent d-flex justify-content-between align-items-center border-0 px-0">
                            <span><?= htmlspecialchars(t('General Ledger')) ?> <small class="text-muted fst-italic"><?= htmlspecialchars(t('(audit trail)')) ?></small></span>
                            <a href="<?= getUrl('reports') ?>?report=general_ledger" class="btn btn-sm btn-success text-white rounded-pill px-3 shadow-sm"><?= htmlspecialchars(t('View Report')) ?></a>
                        </li>
                        <?php if (canEdit('chart_of_accounts')): ?>
                        <li class="list-group-item bg-transparent d-flex justify-content-between align-items-center border-0 px-0">
                            <span><?= htmlspecialchars(t('Journal Mappings')) ?> <small class="text-muted fst-italic"><?= htmlspecialchars(t('(admin · auto-posting)')) ?></small></span>
                            <a href="<?= getUrl('reports') ?>?report=journal_mappings" class="btn btn-sm btn-dark rounded-pill px-3 shadow-sm"><?= htmlspecialchars(t('Configure')) ?></a>
                        </li>
                        <?php endif; ?>
                    </ul>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <!-- Inventory Reports -->
        <div class="col-md-4">
            <div class="card h-100 shadow-sm border-0 custom-stat-card-orange">
                <div class="card-body d-flex flex-column">
                    <h5 class="card-title fw-bold text-warning-dark mb-4"><i class="bi bi-box me-2"></i> <?= htmlspecialchars(t('Inventory Reports')) ?></h5>
                    <ul class="list-group list-group-flush bg-transparent flex-grow-1">
                        <li class="list-group-item bg-transparent d-flex justify-content-between align-items-center border-0 px-0">
                            <span><?= htmlspecialchars(t('Stock Valuation')) ?></span>
                            <a href="<?= getUrl('reports') ?>?report=stock_value" class="btn btn-sm btn-warning rounded-pill px-3 shadow-sm"><?= htmlspecialchars(t('View Report')) ?></a>
                        </li>
                        <li class="list-group-item bg-transparent d-flex justify-content-between align-items-center border-0 px-0">
                            <span><?= htmlspecialchars(t('Low Stock Alert')) ?></span>
                            <a href="<?= getUrl('reports') ?>?report=low_stock" class="btn btn-sm btn-warning rounded-pill px-3 shadow-sm"><?= htmlspecialchars(t('View Report')) ?></a>
                        </li>
                    </ul>
                </div>
            </div>
        </div>
    </div>
    <?php } ?>
</div>

<style>
.custom-stat-card-blue, .custom-stat-card-green, .custom-stat-card-orange {
    border-radius: 1rem;
    transition: all 0.3s ease;
    border: 1px solid rgba(0,0,0,0.05);
}
.custom-stat-card-blue:hover, .custom-stat-card-green:hover, .custom-stat-card-orange:hover { 
    transform: translateY(-5px); 
    box-shadow: 0 10px 20px rgba(0,0,0,0.1) !important;
}

.custom-stat-card-blue { border-left: 5px solid #0d6efd !important; background-color: #f0f7ff !important; }
.custom-stat-card-green { border-left: 5px solid #198754 !important; background-color: #f0fff4 !important; }
.custom-stat-card-orange { border-left: 5px solid #ffc107 !important; background-color: #fffbef !important; }

.list-group-item {
    border-bottom: 1px solid rgba(0,0,0,0.05) !important;
    padding: 0.75rem 0 !important;
}
.list-group-item:last-child { border-bottom: none !important; }
.text-warning-dark { color: #856404 !important; }
</style>

<script>
$(document).ready(function() {
    <?php if (empty($report)): ?>
        logReportAction('Viewed Reports Dashboard', 'User opened the main reports dashboard');
    <?php endif; ?>
});
</script>

<?php includeFooter(); ?>
