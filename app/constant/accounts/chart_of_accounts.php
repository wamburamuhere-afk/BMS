<?php
// Start the buffer
ob_start();

// Ensure database connection is available
global $pdo, $pdo_accounts;

// Include roots configuration
require_once __DIR__ . '/../../../roots.php';

// Include the header and authentication
autoEnforcePermission('chart_of_accounts');

// Fetch company settings for print
$c_logo = getSetting('company_logo', '');
$c_name = getSetting('company_name', 'BMS');

includeHeader();

logActivity($pdo, $_SESSION['user_id'], 'View chart of accounts', 'User viewed the chart of accounts');

// Fetch necessary data for dropdowns (categories and types)
try {
    // Fetch categories with type and account counts for the sidebar
    $categoriesQuery = "
        SELECT 
            ac.category_id,
            ac.category_name,
            at.type_name as category_type,
            ac.parent_category_id,
            ac.description,
            (SELECT COUNT(*) FROM accounts WHERE category_id = ac.category_id) as account_count
        FROM account_categories ac
        LEFT JOIN account_types at ON ac.account_type_id = at.type_id
        ORDER BY at.type_name, ac.category_name
    ";
    
    $categoriesStmt = $pdo->query($categoriesQuery);
    $categories = $categoriesStmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Fetch account types
    $typesStmt = $pdo->query("SELECT * FROM account_types ORDER BY type_id");
    $accountTypes = $typesStmt->fetchAll(PDO::FETCH_ASSOC);

    // Fetch account sub-types (Bank, Cash, AR, Fixed Asset …) for the Sub Type
    // cascade. Grouped client-side by type_name so picking a class filters them.
    $accountSubTypes = [];
    try {
        $subStmt = $pdo->query("SELECT st.sub_type_id, st.type_id, st.name, st.code, st.is_bank,
                                       st.cash_flow_category, at.type_name
                                  FROM account_sub_types st
                                  JOIN account_types at ON st.type_id = at.type_id
                                 WHERE st.status = 'active'
                                 ORDER BY st.type_id, st.display_order, st.name");
        $accountSubTypes = $subStmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        $accountSubTypes = []; // table not migrated yet — Sub Type UI degrades gracefully
    }

    // Initial stats (can be updated via AJAX if needed, but keeping simple for now)
    $stats = $pdo->query("SELECT 
        COUNT(*) as total_accounts,
        SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END) as active_accounts,
        SUM(current_balance) as total_balance
    FROM accounts")->fetch(PDO::FETCH_ASSOC);
    
    // Fetch all accounts for parent account dropdowns
    $accountsStmt = $pdo->query("SELECT a.account_id, a.account_code, a.account_name, a.level, a.parent_account_id, at.category
                                   FROM accounts a
                                   LEFT JOIN account_types at ON a.account_type_id = at.type_id
                                  WHERE a.status != 'deleted'
                                    AND a.is_subledger = 0
                                  ORDER BY a.account_code");
    $accounts = $accountsStmt->fetchAll(PDO::FETCH_ASSOC);
    
    $totalCategories = $pdo->query("SELECT COUNT(*) FROM account_categories")->fetchColumn();

} catch (Exception $e) {
    error_log($e->getMessage());
    $categories = [];
    $accountTypes = [];
    $stats = ['total_accounts' => 0, 'active_accounts' => 0, 'total_balance' => 0];
    $totalCategories = 0;
}

?>

<div class="container-fluid py-4 px-4">
    <!-- Print Header -->
    <div class="d-none d-print-block text-center mb-4" id="printHeader">
       
        <h2 style="color: #495057; font-weight: 600; text-transform: uppercase; margin: 5px 0; font-size: 16pt; letter-spacing: 2px;"><?= t('Chart of Accounts Report') ?></h2>
        <p style="color: #6c757d; margin: 0; font-size: 10pt;"><?= t('Generated on:') ?> <?= date('F j, Y, g:i a') ?></p>
        <div style="border-bottom: 3px solid #0d6efd; margin-top: 10px; margin-bottom: 20px;"></div>
    </div>

    <!-- Page Header -->
    <div class="row mb-4 d-print-none">
        <div class="col-12">
            <div class="d-flex justify-content-between align-items-center">
                <div>
                    <h2><i class="bi bi-diagram-3"></i> <?= t('Chart of Accounts') ?></h2>
                    <p class="text-muted"><?= t('Manage your accounting categories and accounts') ?></p>
                </div>
                
            </div>
            </div>
        </div>
    </div>

    <?php if (isset($error)): ?>
        <div class="alert alert-danger"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>

    <!-- Toast Container -->
    <div class="toast-container position-fixed top-0 end-0 p-3" style="z-index: 9999">
        <!-- Toast notifications will be inserted here -->
    </div>

    <div class="row">
        <div class="col-md-4">
            <!-- Categories Panel -->
            <div class="card">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <h5 class="mb-0"><?= t('Account Categories') ?></h5>
                    <?php if (canCreate('chart_of_accounts')): ?>
                    <button class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#categoryModal" onclick="resetCategoryForm()">
                        <i class="bi bi-folder-plus"></i> <?= t('Add Category') ?>
                    </button>
                    <?php endif; ?>
                </div>
                <div class="card-body">
                    <div class="mb-3">
                        <input type="text" id="categorySearch" class="form-control" placeholder="<?= t('Search categories...') ?>" onkeyup="filterCategories()">
                    </div>
                    <div id="categoriesTree" class="categories-tree">
                        <?php if (count($categories) > 0): ?>
                            <div class="list-group">
                                <?php foreach ($categories as $category): ?>
                                    <div class="list-group-item category-item type-<?= strtolower($category['category_type'] ?? '') ?>" data-category-id="<?= $category['category_id'] ?>">
                                        <div class="d-flex justify-content-between align-items-center">
                                            <div class="d-flex align-items-center">
                                                <i class="bi bi-folder me-2"></i>
                                                <span class="category-name"><?= htmlspecialchars($category['category_name']) ?></span>
                                                <span class="badge bg-secondary ms-2 category-badge"><?= $category['account_count'] ?></span>
                                            </div>
                                            <?php if (canEdit('chart_of_accounts') || isAdmin()): ?>
                                            <div class="dropdown action-dropdown">
                                                <button class="btn btn-sm btn-outline-primary dropdown-toggle shadow-sm" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                                                    <i class="bi bi-gear-fill"></i>
                                                </button>
                                                <ul class="dropdown-menu">
                                                    <?php if (canEdit('chart_of_accounts')): ?>
                                                    <li>
                                                        <a class="dropdown-item" href="#" onclick="editCategory(<?= $category['category_id'] ?>)">
                                                            <i class="bi bi-pencil"></i> <?= t('Edit Category') ?>
                                                        </a>
                                                    </li>
                                                    <?php endif; ?>
                                                    <?php if (isAdmin()): /* delete is admin-only */ ?>
                                                    <li><hr class="dropdown-divider"></li>
                                                    <li>
                                                        <a class="dropdown-item text-danger" href="#" onclick="deleteCategory(<?= $category['category_id'] ?>, '<?= htmlspecialchars($category['category_name']) ?>')">
                                                            <i class="bi bi-trash"></i> <?= t('Delete') ?>
                                                        </a>
                                                    </li>
                                                    <?php endif; ?>
                                                </ul>
                                            </div>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php else: ?>
                            <div class="text-center text-muted py-3"><?= t('No categories found') ?></div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- Quick Stats -->
            <div class="card mt-3">
                <div class="card-header">
                    <h6 class="mb-0"><?= t('Quick Stats') ?></h6>
                </div>
                <div class="card-body">
                    <div class="row text-center">
                        <div class="col-6 mb-3">
                            <div class="border rounded p-2">
                                <div class="h5 mb-1 text-primary" id="stat-total-accounts"><?= number_format($stats['total_accounts']) ?></div>
                                <small class="text-muted"><?= t('Total Accounts') ?></small>
                            </div>
                        </div>
                        <div class="col-6 mb-3">
                            <div class="border rounded p-2">
                                <div class="h5 mb-1 text-success" id="stat-active-accounts"><?= number_format($stats['active_accounts']) ?></div>
                                <small class="text-muted"><?= t('Active Accounts') ?></small>
                            </div>
                        </div>
                        <div class="col-6">
                            <div class="border rounded p-2">
                                <div class="h5 mb-1 text-info"><?= number_format($totalCategories) ?></div>
                                <small class="text-muted"><?= t('Categories') ?></small>
                            </div>
                        </div>
                        <div class="col-6">
                            <div class="border rounded p-2">
                                <div class="h5 mb-1 text-warning" id="stat-total-balance"><?= number_format($stats['total_balance'], 2) ?></div>
                                <small class="text-muted"><?= t('Total Balance') ?></small>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        
        <div class="col-md-8">
            <!-- Accounts Panel -->
            <div class="card print-flow-card">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <h5 class="mb-0"><?= t('Accounts') ?></h5>
                    <div>
                        <?php if (canCreate('chart_of_accounts')): ?>
                        <button class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#accountModal" onclick="resetAccountForm()">
                            <i class="bi bi-plus-circle"></i> <?= t('Add Account') ?>
                        </button>
                        <?php endif; ?>
                    </div>
                </div>
                
                <div class="card-body">
                    <!-- Actions Bar -->
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <div class="btn-group dropdown shadow-sm" style="border: 1px solid #dee2e6; border-radius: 8px; overflow: hidden;">
                            <button type="button" class="btn btn-white fw-medium px-3 border-0" onclick="copyAccountsTable()" style="background: #fff; color: #444;">
                                <i class="bi bi-clipboard text-info me-1"></i> <?= t('Copy') ?>
                            </button>
                            <div style="width: 1px; background: #eee; height: 24px; margin-top: 6px;"></div>
                            <button type="button" class="btn btn-white fw-medium px-3 border-0" onclick="exportAccountsExcel()" style="background: #fff; color: #444;">
                                <i class="bi bi-file-earmark-excel text-success me-1"></i> <?= t('Excel') ?>
                            </button>
                            <div style="width: 1px; background: #eee; height: 24px; margin-top: 6px;"></div>
                            <button type="button" class="btn btn-white fw-medium px-3 border-0" onclick="printAccountsTable()" style="background: #fff; color: #444;">
                                <i class="bi bi-printer text-primary me-1"></i> <?= t('Print') ?>
                            </button>
                        </div>
                    </div>

                    <!-- Type tabs — filter by canonical account_types.category -->
                    <ul class="nav nav-tabs coa-tabs mb-3 flex-nowrap d-print-none" style="overflow-x:auto; overflow-y:hidden; white-space:nowrap;">
                        <li class="nav-item"><a class="nav-link active" href="#" data-category=""><?= t('All Accounts') ?></a></li>
                        <li class="nav-item"><a class="nav-link" href="#" data-category="asset"><?= t('Asset') ?></a></li>
                        <li class="nav-item"><a class="nav-link" href="#" data-category="liability"><?= t('Liability') ?></a></li>
                        <li class="nav-item"><a class="nav-link" href="#" data-category="equity"><?= t('Equity') ?></a></li>
                        <li class="nav-item"><a class="nav-link" href="#" data-category="revenue"><?= t('Income') ?></a></li>
                        <li class="nav-item"><a class="nav-link" href="#" data-category="cogs"><?= t('Cost of Sales') ?></a></li>
                        <li class="nav-item"><a class="nav-link" href="#" data-category="expense"><?= t('Expense') ?></a></li>
                        <li class="nav-item"><a class="nav-link" href="#" data-category="finance_cost"><?= t('Finance Cost') ?></a></li>
                    </ul>

                    <!-- Search and Filters (type now handled by the tabs above) -->
                    <div class="row mb-3 g-2">
                        <div class="col-md-6">
                            <select id="statusFilter" class="form-select form-select-sm">
                                <option value=""><?= t('All Status') ?></option>
                                <option value="active"><?= t('Active') ?></option>
                                <option value="inactive"><?= t('Inactive') ?></option>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <div class="input-group input-group-sm">
                                <input type="text" id="customSearch" class="form-control" placeholder="<?= t('Search accounts...') ?>">
                            </div>
                        </div>
                    </div>

                    <!-- Accounts Table -->
                    <div class="table-responsive">
                        <table id="accountsTable" class="table table-striped table-hover align-middle" style="width:100%">
                            <thead>
                                <tr>
                                    <th style="width:20px;"></th> <!-- Control Column -->
                                    <th style="width:50px;"><?= t('S/NO') ?></th>
                                    <th><?= t('Code') ?></th>
                                    <th><?= t('Account Name') ?></th>
                                    <th><?= t('Type') ?></th>
                                    <th><?= t('Balance') ?></th>
                                    <th><?= t('Status') ?></th>
                                    <th class="text-end"><?= t('Actions') ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <!-- Loaded via DataTables -->
                            </tbody>
                            <tfoot>
                                <!-- Spacer to prevent data hidden behind fixed footer in print -->
                                <tr class="d-none d-print-table-row" style="height: 100px; border: none !important;">
                                    <td colspan="8" style="border: none !important;"></td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Fixed Branded Print Footer (Employees Style) -->
    <div class="fixed-print-footer d-none d-print-block">
        <div class="mx-auto" style="width: 90%; border-top: 1px solid #eee; padding-top: 10px;">
            <p class="mb-0 text-muted" style="font-size: 10pt; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;">
                 <?= t('This document was Printed by') ?> <span class="fw-bold text-dark"><?= ucwords(($_SESSION['first_name'] ?? '') . ' ' . ($_SESSION['last_name'] ?? '')) ?> - <?= ucwords($_SESSION['user_role'] ?? t('Staff')) ?></span> on <span class="fw-bold text-dark"><?= date('d M, Y \a\t h:i A') ?></span>
            </p>
            <p class="mb-0 fw-bold text-primary" style="font-size: 10pt; letter-spacing: 0.5px; white-space: nowrap;">
                <?= t('Powered By BJP Technologies ©') ?> <?= date('Y') ?><?= t(', All Rights Reserved') ?>
            </p>
        </div>
    </div>
</div>

<!-- DataTables CSS/JS -->
<link rel="stylesheet" href="/assets/css/dataTables.bootstrap5.min.css">
<script src="/assets/js/jquery.dataTables.min.js"></script>
<script src="/assets/js/dataTables.bootstrap5.min.js"></script>

<!-- Add/Edit Account Modal -->
<div class="modal fade" id="accountModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title" id="accountModalTitle"><?= t('Add New Account') ?></h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= htmlspecialchars(t('Close')) ?>"></button>
            </div>
            <form id="accountForm" action="/api/account/save_account.php" method="POST">
                <div class="modal-body">
                    <input type="hidden" id="account_id" name="account_id">

                    <div id="systemLockBanner" class="alert alert-warning py-2 px-3 d-none" role="alert">
                        <i class="bi bi-lock-fill me-1"></i> <?= t('System account — its code, name and type are protected and cannot be changed. You can still edit its description, status and opening balance.') ?>
                    </div>
                    <div id="systemAdminBanner" class="alert alert-info py-2 px-3 d-none" role="alert">
                        <i class="bi bi-shield-lock me-1"></i> <?= t('System account — you are editing as') ?> <strong>admin</strong><?= t('. Code, name and type can be changed.') ?>
                    </div>

                    <div class="row">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="account_code" class="form-label"><?= t('Account Code *') ?></label>
                                <div class="input-group">
                                    <input type="text" class="form-control bg-light" id="account_code" name="account_code" placeholder="<?= t('Auto-generating…') ?>" readonly required>
                                    <button type="button" class="btn btn-outline-secondary" id="btnGenCode" onclick="generateAccountCode()" title="<?= htmlspecialchars(t('Regenerate code')) ?>"><i class="bi bi-arrow-clockwise"></i></button>
                                </div>
                                <div class="form-text"><i class="bi bi-lock-fill"></i> <?= t('Auto-generated from the class & parent — not editable, to keep the numbering consistent.') ?></div>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="account_type" class="form-label"><?= t('Account Type *') ?></label>
                                <select class="form-select select2-static" id="account_type" name="account_type" required>
                                    <option value=""><?= t('Select Type') ?></option>
                                    <?php foreach ($accountTypes as $type): ?>
                                        <option value="<?= htmlspecialchars($type['type_name']) ?>"><?= htmlspecialchars($type['display_name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                    </div>

                    <?php if (!empty($accountSubTypes)): ?>
                    <div class="row">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="sub_type_id" class="form-label"><?= t('Sub Type') ?> <span class="text-muted fw-normal"><?= t('(optional)') ?></span></label>
                                <select class="form-select select2-static" id="sub_type_id" name="sub_type_id">
                                    <option value="">— <?= t('None') ?> —</option>
                                </select>
                                <div class="form-text"><?= t('What kind of account this is (e.g.') ?> <strong><?= t('Bank') ?></strong>, <strong><?= t('Cash') ?></strong><?= t(', Accounts Receivable). Pick the Account Type first.') ?></div>
                            </div>
                        </div>
                    </div>
                    <?php endif; ?>

                    <div class="mb-3">
                        <label for="account_name" class="form-label"><?= t('Account Name *') ?></label>
                        <input type="text" class="form-control" id="account_name" name="account_name" required>
                    </div>
                    
                    <div class="mb-3">
                        <label for="description" class="form-label"><?= t('Description') ?></label>
                        <textarea class="form-control" id="description" name="description" rows="3"></textarea>
                    </div>
                    
                    <div class="row">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="opening_balance" class="form-label"><?= t('Opening Balance') ?></label>
                                <div class="input-group">
                                    <!-- removed TSh prefix -->
                                    <input type="number" step="0.01" class="form-control" id="opening_balance" name="opening_balance" value="0.00">
                                </div>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="status" class="form-label"><?= t('Status') ?></label>
                                <select class="form-select select2-static" id="status" name="status">
                                    <option value="active"><?= t('Active') ?></option>
                                    <option value="inactive"><?= t('Inactive') ?></option>
                                </select>
                            </div>
                        </div>
                    </div>
                    
                    <div class="row">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label class="form-label"><?= t('Parent Account') ?></label>
                                <!-- Cascading selector: pick a top-level group, then drill into
                                     sub-accounts (▸), then sub-of-sub. The deepest choice is the
                                     parent; the chosen id is mirrored into the hidden field below. -->
                                <div id="parentCascade"></div>
                                <input type="hidden" id="parent_account_id" name="parent_account_id" value="">
                                <div class="form-text"><?= t('Leave the first as “None” to create a') ?> <strong>top-level</strong> <?= t('account; pick a group and keep drilling (▸) to nest it as a') ?> <strong>sub-account</strong>. <span id="levelBadge" class="badge bg-secondary d-none"></span></div>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label class="form-label d-block"><?= t('Normal Balance *') ?></label>
                                <div class="btn-group" role="group" aria-label="<?= htmlspecialchars(t('Normal balance')) ?>">
                                    <input type="radio" class="btn-check" name="normal_balance" id="nb_debit" value="debit" autocomplete="off">
                                    <label class="btn btn-outline-primary btn-sm" for="nb_debit"><?= t('Debit') ?></label>
                                    <input type="radio" class="btn-check" name="normal_balance" id="nb_credit" value="credit" autocomplete="off">
                                    <label class="btn btn-outline-success btn-sm" for="nb_credit"><?= t('Credit') ?></label>
                                </div>
                                <div class="form-text"><?= t('Auto-set from the account type; override if needed.') ?></div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= t('Cancel') ?></button>
                    <button type="submit" class="btn btn-primary">
                        <span class="spinner-border spinner-border-sm d-none" role="status"></span>
                        <?= t('Save Account') ?>
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Add/Edit Category Modal -->
<div class="modal fade" id="categoryModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title" id="categoryModalTitle"><?= t('Add New Category') ?></h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= htmlspecialchars(t('Close')) ?>"></button>
            </div>
            <form id="categoryForm" action="/api/account/save_category.php" method="POST">
                <div class="modal-body">
                    <input type="hidden" id="category_id" name="category_id">
                    
                    <div class="mb-3">
                        <label for="category_name" class="form-label"><?= t('Category Name *') ?></label>
                        <input type="text" class="form-control" id="category_name" name="category_name" required>
                    </div>
                    
                    <div class="mb-3">
                        <label for="category_type" class="form-label"><?= t('Category Type *') ?></label>
                        <select class="form-control" id="category_type" name="category_type" required>
                            <option value=""><?= t('Select Type') ?></option>
                            <?php foreach ($accountTypes as $type): ?>
                                <option value="<?= htmlspecialchars($type['type_name']) ?>"><?= htmlspecialchars($type['display_name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <div class="mb-3">
                        <label for="category_description" class="form-label"><?= t('Description') ?></label>
                        <textarea class="form-control" id="category_description" name="category_description" rows="3"></textarea>
                    </div>
                    
                    <div class="mb-3">
                        <label for="parent_category_id" class="form-label"><?= t('Parent Category') ?></label>
                        <select class="form-control" id="parent_category_id" name="parent_category_id">
                            <option value=""><?= t('No Parent (Top Level)') ?></option>
                            <?php foreach ($categories as $cat): ?>
                                <option value="<?= $cat['category_id'] ?>"><?= htmlspecialchars($cat['category_name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= t('Cancel') ?></button>
                    <button type="submit" class="btn btn-primary">
                        <span class="spinner-border spinner-border-sm d-none" role="status"></span>
                        <?= t('Save Category') ?>
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Delete Confirmation Modal -->
<div class="modal fade" id="deleteModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="deleteModalTitle"><?= t('Confirm Delete') ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= htmlspecialchars(t('Close')) ?>"></button>
            </div>
            <div class="modal-body">
                <p id="deleteMessage"><?= t('Are you sure you want to delete this item? This action cannot be undone.') ?></p>
                <div id="deleteDetails" class="alert alert-warning d-none"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= t('Cancel') ?></button>
                <form id="deleteForm" method="POST" style="display: inline;">
                    <input type="hidden" id="delete_id" name="delete_id">
                    <button type="submit" class="btn btn-danger">
                        <span class="spinner-border spinner-border-sm d-none" role="status"></span>
                        <?= t('Delete') ?>
                    </button>
                </form>
            </div>
        </div>
    </div>
</div>

<!-- Account View Offcanvas (slide-in quick view) -->
<div class="offcanvas offcanvas-end" tabindex="-1" id="accountViewOffcanvas" aria-labelledby="avTitle" style="width: 480px; max-width: 92vw;">
    <div class="offcanvas-header bg-light border-bottom">
        <div class="text-truncate">
            <h5 class="offcanvas-title mb-0 text-truncate" id="avTitle"><?= t('Account') ?></h5>
            <small class="text-muted" id="avSubtitle"></small>
        </div>
        <button type="button" class="btn-close" data-bs-dismiss="offcanvas" aria-label="<?= htmlspecialchars(t('Close')) ?>"></button>
    </div>
    <div class="offcanvas-body">
        <ul class="nav nav-tabs nav-fill mb-3" role="tablist">
            <li class="nav-item"><button class="nav-link active" data-bs-toggle="tab" data-bs-target="#avDetails" type="button"><?= t('Details') ?></button></li>
            <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#avChildren" type="button"><?= t('Sub-Accounts') ?></button></li>
            <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#avTxns" type="button"><?= t('Transactions') ?></button></li>
            <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#avBalance" type="button"><?= t('Balance') ?></button></li>
        </ul>
        <div class="tab-content">
            <div class="tab-pane fade show active" id="avDetails"></div>
            <div class="tab-pane fade" id="avChildren"></div>
            <div class="tab-pane fade" id="avTxns"></div>
            <div class="tab-pane fade" id="avBalance"></div>
        </div>
    </div>
</div>

<?php includeFooter(); ?>

<style>
.categories-tree {
    max-height: 500px;
    overflow-y: auto;
}

.categories-tree .list-group-item {
    border: none;
    padding: 0.5rem 1rem;
    border-radius: 0.375rem;
    margin-bottom: 2px;
}

.categories-tree .list-group-item:hover {
    background-color: #f8f9fa;
}

.categories-tree .category-item {
    cursor: pointer;
    border-left: 3px solid transparent;
    transition: all 0.2s ease;
}

.categories-tree .category-item.active {
    border-left-color: #0d6efd;
    background-color: #e7f1ff;
}

.categories-tree .sub-category {
    margin-left: 1.5rem;
    font-size: 0.9rem;
}

.categories-tree .category-badge {
    font-size: 0.7rem;
}

.account-type-badge {
    font-size: 0.75rem;
}

.balance-positive {
    color: #198754;
    font-weight: bold;
}

.balance-negative {
    color: #dc3545;
    font-weight: bold;
}

.action-column {
    width: 100px;
    text-align: center;
}

.btn-group-sm > .btn {
    padding: 0.25rem 0.5rem;
    font-size: 0.75rem;
}

/* Loading states */
.loading {
    opacity: 0.6;
    pointer-events: none;
}

/* Type colors */
.type-asset { border-left-color: #0d6efd; }
.type-liability { border-left-color: #ffc107; }
.type-equity { border-left-color: #0dcaf0; }
.type-income { border-left-color: #198754; }
.type-expense { border-left-color: #dc3545; }

/* Responsive adjustments */
@media (max-width: 768px) {
    .categories-tree {
        max-height: 300px;
    }
    
    .card-header .btn {
        margin-top: 0.5rem;
    }
}

@media print {
    /* Hide unwanted elements */
    .d-print-none,
    .col-md-4,
    .btn,
    .card-header,
    .form-control,
    .form-select,
    .input-group,
    .pagination,
    .dataTables_info,
    .dataTables_length,
    .dataTables_paginate,
    .dataTables_processing,
    footer,
    nav,
    .toast-container,
    .modal,
    .dropdown-menu,
    .action-dropdown button,
    .card-header {
        display: none !important;
    }

    /* Show print header */
    .d-print-block {
        display: block !important;
    }

    /* Reset body and container */
    body {
        margin: 0 !important;
        padding: 0 !important;
        padding-top: 0 !important;
        background: white !important;
    }

    .container-fluid {
        width: 100% !important;
        max-width: 100% !important;
        padding: 0 !important;
        margin: 0 !important;
    }

    /* Full width for table column */
    .col-md-8 {
        width: 100% !important;
        flex: 0 0 100% !important;
        max-width: 100% !important;
    }
    
    .row {
        margin: 0 !important;
    }
    
    /* Card styling */
    .card {
        border: none !important;
        box-shadow: none !important;
        margin: 0 !important;
    }

    .card-body {
        padding: 0 !important;
    }

    /* First page was showing no data — same root cause as products.php: the
       shared responsive.css rule `.card { page-break-inside: avoid }` applies
       to every .card on every printed page (deliberately left untouched
       globally). This page's Accounts card can hold up to 50 rows and is
       routinely taller than one printable page, so "never break inside it"
       pushed the entire card to page 2, leaving page 1 with just the print
       header. Scoped override via .print-flow-card so only this card is
       affected — the shared rule and every other page stay untouched. */
    .print-flow-card {
        page-break-inside: auto !important;
        break-inside: auto !important;
    }

    /* Table Styling for Print */
    #accountsTable {
        width: 100% !important;
        border-collapse: collapse !important;
        margin-top: 10px;
    }
    
    #accountsTable thead {
        display: table-header-group;
    }
    
    #accountsTable tbody {
        display: table-row-group;
    }

    tfoot {
        display: table-footer-group !important;
    }
    
    table {
        font-size: 9pt !important;
        width: 100% !important;
        border: 1px solid #333 !important;
    }
    
    th, td {
        border: 1px solid #333 !important;
        padding: 6px 8px !important;
        text-align: left;
    }
    
    th {
        background-color: #f8f9fa !important;
        color: #000 !important;
        font-weight: bold !important;
    }

    /* Fixed Branded Footer logic */
    .fixed-print-footer { 
        position: fixed; 
        bottom: 0; 
        left: 0; 
        right: 0; 
        width: 100%;
        text-align: center;
        background: white !important;
        padding-bottom: 10px;
        z-index: 9999;
        border-top: 1px solid #eee;
        display: block !important;
    }

    @page {
        margin: 10mm 10mm 20mm 10mm;
    }
}
</style>

<script>
const userPermissions = {
    canView: <?= canView('chart_of_accounts') ? 'true' : 'false' ?>,
    canEdit: <?= canEdit('chart_of_accounts') ? 'true' : 'false' ?>,
    canDelete: <?= canDelete('chart_of_accounts') ? 'true' : 'false' ?>,
    isAdmin: <?= isAdmin() ? 'true' : 'false' ?>   // delete is admin-only (incl. system accounts)
};

// Form helpers: account type_name → natural side / category, account_id → level,
// and the account list (with category) for the same-class parent picker.
const ACCOUNT_TYPE_SIDES = <?= json_encode(array_column($accountTypes, 'normal_side', 'type_name')) ?>;
const ACCOUNT_TYPE_CATEGORIES = <?= json_encode(array_column($accountTypes, 'category', 'type_name')) ?>;
// Sub-types keyed by their parent account type_name → [{id,name,code,is_bank}], for the Sub Type cascade.
const ACCOUNT_SUB_TYPES = <?= json_encode($accountSubTypes ?: []) ?>;

// (Re)populate the Sub Type dropdown for the chosen Account Type. Keeps the
// current value if it still belongs to that type, else resets to None.
function populateSubTypes(typeName, selectedId) {
    const $sel = $('#sub_type_id');
    if (!$sel.length) return;
    const keep = (selectedId !== undefined && selectedId !== null && selectedId !== '')
        ? String(selectedId) : String($sel.val() || '');
    let html = '<option value="">— '+<?= tj('None') ?>+' —</option>';
    let keepValid = false;
    ACCOUNT_SUB_TYPES.forEach(st => {
        if (st.type_name !== typeName) return;
        const sel = (String(st.sub_type_id) === keep) ? ' selected' : '';
        if (sel) keepValid = true;
        html += '<option value="' + st.sub_type_id + '"' + sel + '>' + escapeHtml(st.name) + '</option>';
    });
    $sel.html(html);
    if (!keepValid) $sel.val('');
    $sel.trigger('change.select2');
}
const ACCOUNT_LEVELS = <?= json_encode(array_column($accounts, 'level', 'account_id')) ?>;
const ACCOUNTS_LIST = <?= json_encode(array_map(fn($a) => ['id' => (int)$a['account_id'], 'code' => $a['account_code'], 'name' => $a['account_name'], 'category' => $a['category'], 'parent' => ($a['parent_account_id'] !== null ? (int)$a['parent_account_id'] : null), 'level' => (int)$a['level']], $accounts)) ?>;

// Phase 3 (account_code.md): suppress the "renumber?" prompt while the Edit form is
// being populated programmatically (editAccount sets the parent via .trigger('change')).
let suppressReparentPrompt = false;

$(document).ready(function() {
    // Log page view
    logReportAction('Viewed Chart of Accounts', 'User viewed the chart of accounts list');

    // Active type tab → canonical category sent to the API ('' = All Accounts).
    // Declared before the table so the very first AJAX load can read it.
    let currentCategory = '';

    const table = $('#accountsTable').DataTable({
        serverSide: true,
        processing: true,
        ajax: {
            url: '/api/account/get_chart_of_accounts.php',
            data: function(d) {
                d.category = currentCategory;
                d.status = $('#statusFilter').val();
                d.search.value = $('#customSearch').val();
            }
        },
        responsive: {
            details: {
                type: 'column',
                target: 0
            }
        },
        columns: [
            {
                data: null,
                orderable: false,
                className: 'dtr-control',
                defaultContent: ''
            },
            {
                data: null,
                orderable: false,
                searchable: false,
                width: '50px',
                className: 'text-center text-muted small fw-bold',
                render: (data, type, row, meta) => meta.row + meta.settings._iDisplayStart + 1,
                responsivePriority: 1
            },
            { 
                data: 'account_code', 
                render: data => `<strong>${escapeHtml(data)}</strong>`,
                responsivePriority: 3
            },
            {
                data: 'account_name',
                render: (data, t, row) => {
                    const lvl  = parseInt(row.level || 1, 10);
                    const pad  = (lvl - 1) * 22;                       // indent by tree depth
                    const wt   = lvl === 1 ? 'fw-semibold' : (lvl === 2 ? 'fw-normal' : 'fw-light');
                    const lock = (parseInt(row.is_system, 10) === 1)
                        ? ' <i class="bi bi-lock-fill text-warning ms-1" title="'+<?= tj('System account — protected') ?>.replace(/"/g,'&quot;')+'"></i>' : '';
                    const desc = row.description ? `<br><small class="text-muted">${escapeHtml(row.description)}</small>` : '';
                    return `<div style="padding-left:${pad}px;"><a href="#" class="text-reset text-decoration-none coa-view-link" onclick="openAccountView(${row.account_id}); return false;"><span class="${wt}">${escapeHtml(data)}</span></a>${lock}${desc}</div>`;
                },
                responsivePriority: 2
            },
            {
                data: 'account_type',
                render: (data, t, row) => {
                    const side = (row.normal_balance || '').toLowerCase();
                    const pill = side === 'credit'
                        ? ' <span class="badge bg-success-subtle text-success border border-success-subtle" style="font-size:.62rem;">'+<?= tj('Cr') ?>+'</span>'
                        : (side === 'debit'
                            ? ' <span class="badge bg-primary-subtle text-primary border border-primary-subtle" style="font-size:.62rem;">'+<?= tj('Dr') ?>+'</span>'
                            : '');
                    // Sub Type badge (Bank, Cash, AR …) when classified
                    const sub = row.sub_type_name
                        ? `<br><span class="badge bg-info-subtle text-info border border-info-subtle" style="font-size:.62rem;">${escapeHtml(row.sub_type_name)}</span>`
                        : '';
                    return `<span>${escapeHtml(data || '')}</span>${pill}${sub}`;
                },
                responsivePriority: 10
            },
            {
                data: 'current_balance',
                render: (data, t, row) => {
                    const own  = parseFloat(data);
                    const incl = parseFloat(row.balance_incl != null ? row.balance_incl : data);
                    const cls  = incl >= 0 ? 'balance-positive' : 'balance-negative';
                    if (parseInt(row.has_children, 10) === 1) {
                        // Parent row → rolled-up total (incl. sub-accounts), own balance beneath
                        return `<span class="${cls}" title="${<?= tj('Includes sub-accounts') ?>.replace(/"/g,'&quot;')}">${formatCurrency(incl)}</span>`
                             + `<br><small class="text-muted" title="${<?= tj('This account\'s own balance') ?>.replace(/"/g,'&quot;')}">own: ${formatCurrency(own)}</small>`;
                    }
                    return `<span class="${cls}">${formatCurrency(own)}</span>`;
                },
                responsivePriority: 12
            },
            { 
                data: 'status',
                render: data => `<span>${data.charAt(0).toUpperCase() + data.slice(1)}</span>`,
                responsivePriority: 13
            },
            {
                data: null,
                orderable: false,
                className: 'text-end d-print-none',
                responsivePriority: 100, // Move to the bottom/inside expansion on mobile
                render: (data, t, row) => {
                    const locked = parseInt(row.is_system, 10) === 1;   // system account → no edit/delete
                    let html = `<div class="dropdown action-dropdown">
                        <button class="btn btn-sm btn-outline-primary dropdown-toggle shadow-sm" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                            <i class="bi bi-gear-fill"></i>
                        </button>
                        <ul class="dropdown-menu dropdown-menu-end">`;

                    if (userPermissions.canView) {
                        html += `<li><a class="dropdown-item" href="<?= getUrl('accounts/account_details') ?>?account_id=${row.account_id}"><i class="bi bi-eye"></i> ${<?= tj('View Details') ?>}</a></li>`;
                    }

                    if (userPermissions.canEdit) {
                        // Edit stays available for system accounts (to change description/
                        // status); the form + server lock the code/name/type fields.
                        html += `<li><a class="dropdown-item" href="#" onclick="editAccount(${row.account_id})"><i class="bi bi-pencil"></i> ${<?= tj('Edit Account') ?>}</a></li>`;
                    }

                    // Delete is ADMIN-ONLY. Admins may delete any account, including
                    // locked/system ones. Non-admins never see Delete.
                    if (userPermissions.isAdmin) {
                        html += `<li><hr class="dropdown-divider"></li>
                            <li><a class="dropdown-item text-danger" href="#" onclick="deleteAccount(${row.account_id}, '${escapeHtml(row.account_name)}', ${locked ? 1 : 0})"><i class="bi bi-trash"></i> ${<?= tj('Delete') ?>}${locked ? ' (system)' : ''}</a></li>`;
                    } else if (locked) {
                        html += `<li><span class="dropdown-item-text text-muted small"><i class="bi bi-lock-fill"></i> ${<?= tj('System account — protected') ?>}</span></li>`;
                    }

                    html += `</ul></div>`;
                    return html;
                }
            }
        ],
        dom: 'rtip',
        pageLength: 50,
        ordering: false,   // fixed tree order (each account beneath its parent); set server-side
        drawCallback: function() {
            this.api().responsive.recalc();
        }
    });

    // Forced adjustment for responsiveness
    setTimeout(() => { if (table) table.columns.adjust().responsive.recalc(); }, 300);



    // Type tabs → set the active category, then reload the table
    $('.coa-tabs .nav-link').on('click', function (e) {
        e.preventDefault();
        $('.coa-tabs .nav-link').removeClass('active');
        $(this).addClass('active');
        currentCategory = $(this).data('category') || '';
        table.draw();
    });

    // Custom Filters
    $('#statusFilter').on('change', () => table.draw());
    $('#customSearch').on('keyup', () => table.draw());

    // Add/Edit form: auto-set Normal Balance from the chosen Account Type; show level on parent change
    $('#account_type').on('change', function () {
        const tn = $(this).val();
        const side = ACCOUNT_TYPE_SIDES[tn] || '';
        $('#nb_debit').prop('checked', side === 'debit');
        $('#nb_credit').prop('checked', side === 'credit');
        rebuildParentOptions(ACCOUNT_TYPE_CATEGORIES[tn] || '');   // only same-class parents
        populateSubTypes(tn);                                      // refresh Sub Type options for this class
        if (isAddMode()) generateAccountCode();                    // re-suggest code for the new class
    });
    $('#parent_account_id').on('change', function () {
        updateLevelBadge();
        if (suppressReparentPrompt) return;                        // programmatic population (editAccount) — no prompt
        if (isAddMode()) { generateAccountCode(); return; }        // Add: always re-suggest under the chosen parent
        // Edit, non-system account: moving it to a new parent makes the old code
        // inconsistent with the tree. Offer to renumber to the new parent's branch.
        if (document.getElementById('account_code').disabled) return;   // system account — code is locked
        Swal.fire({
            icon: 'question',
            title: <?= tj('Renumber to match new parent?') ?>,
            text: <?= tj('This account now sits under a different parent. Regenerate its code so the number matches its new place in the tree? (Postings are unaffected — they reference the account, not the code.)') ?>,
            showCancelButton: true,
            confirmButtonText: <?= tj('Yes, renumber') ?>,
            cancelButtonText: <?= tj('Keep current code') ?>
        }).then(r => { if (r.isConfirmed) generateAccountCode(); });
    });

    // §UI-3: Select2 on every DB-backed select in the modal (degrades gracefully).
    $('#accountModal').on('shown.bs.modal', function () {
        if (!$.fn.select2) return;
        const modal = $(this);
        modal.find('.select2-static').each(function () {
            if (!$(this).hasClass('select2-hidden-accessible')) {
                $(this).select2({ theme: 'bootstrap-5', dropdownParent: modal, placeholder: <?= tj('Select...') ?>, allowClear: true, width: '100%' });
            }
        });
        // Parent Account is now a cascading selector (#parentCascade), not a single
        // Select2 — its small per-level lists don't need search.
        // §UI-6: refresh button on Add, or Edit when admin (code is unlocked)
        const adding = isAddMode();
        const codeUnlocked = !document.getElementById('account_code').disabled;
        $('#btnGenCode').toggleClass('d-none', !codeUnlocked);
        if (adding && !$('#account_code').val()) generateAccountCode();
    });

    // Auto-edit if ID is in URL
    const urlParams = new URLSearchParams(window.location.search);
    if (urlParams.has('edit')) {
        const editId = urlParams.get('edit');
        setTimeout(() => editAccount(editId), 500);
    }
    // Add a sub-account under a given parent (from the account detail page)
    if (urlParams.has('add_child')) {
        const parentId = urlParams.get('add_child');
        setTimeout(() => addSubAccountFor(parentId), 400);
    }
});

function copyAccountsTable() {
    logReportAction('Copied Chart of Accounts', 'User copied chart of accounts table to clipboard');
    // Since it's server-side processing, we can only copy visible rows easily or fetch all.
    // Basic implementation for visible rows:
    const table = document.getElementById('accountsTable');
    if (!table) return;
    
    // Create a range to select the table
    const range = document.createRange();
    range.selectNode(table);
    
    // Select the content
    window.getSelection().removeAllRanges();
    window.getSelection().addRange(range);
    
    try {
        // Execute copy command
        document.execCommand('copy');
        
        logReportAction('Copied Chart of Accounts Table', 'User copied chart of accounts list to clipboard');
        
        Swal.fire({ 
            icon: 'success', 
            title: <?= tj('Copied!') ?>, 
            text: <?= tj('Table copied to clipboard') ?>, 
            timer: 1500, 
            showConfirmButton: false 
        });
    } catch (err) {
        console.error('Copy failed', err);
        Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: <?= tj('Failed to copy table') ?> });
    }
    
    // Clear selection
    window.getSelection().removeAllRanges();
}

function exportAccountsExcel() {
    logReportAction('Exported Chart of Accounts', 'User exported chart of accounts list to CSV/Excel');
    // Simple CSV export for visible rows + headers
    let csv = [];
    const table = document.getElementById('accountsTable');
    const rows = table.querySelectorAll('tr');
    
    for (let i = 0; i < rows.length; i++) {
        let row = [], cols = rows[i].querySelectorAll("td, th");
        
        // Skip specific columns if needed (e.g., Action column is last)
        for (let j = 0; j < cols.length - 1; j++) {
            // Clean content: remove HTML tags, etc.
            let data = cols[j].innerText.replace(/(\r\n|\n|\r)/gm, "").replace(/"/g, '""');
            row.push('"' + data + '"');
        }
        
        csv.push(row.join(","));
    }

    const csvFile = new Blob([csv.join("\n")], {type: "text/csv"});
    const downloadLink = document.createElement("a");
    downloadLink.download = "Chart_of_Accounts.csv";
    downloadLink.href = window.URL.createObjectURL(csvFile);
    downloadLink.style.display = "none";
    document.body.appendChild(downloadLink);
    downloadLink.click();
}

function printAccountsTable() {
    logReportAction('Printed Chart of Accounts', 'User generated a printed chart of accounts report');
    // Basic window print trigger
    window.print();
}

function getBadgeClass(type) {
    type = type.toLowerCase();
    if (type.includes('asset')) return 'primary';
    if (type.includes('liability')) return 'warning';
    if (type.includes('equity')) return 'info';
    if (type.includes('income') || type.includes('revenue')) return 'success';
    if (type.includes('expense')) return 'danger';
    return 'secondary';
}

function formatCurrency(v) {
    return parseFloat(v).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

function escapeHtml(text) {
    return $('<div>').text(text).html();
}

// ── Account View offcanvas (Phase 9) ────────────────────────────────────────
function openAccountView(accountId) {
    logReportAction('Viewed Account Detail', 'User opened the quick-view panel for account #' + accountId);
    const el = document.getElementById('accountViewOffcanvas');
    const oc = bootstrap.Offcanvas.getOrCreateInstance(el);
    ['avDetails', 'avChildren', 'avTxns', 'avBalance'].forEach(id => {
        document.getElementById(id).innerHTML = '<div class="text-center text-muted py-4"><span class="spinner-border spinner-border-sm"></span> '+<?= tj('Loading…') ?>+'</div>';
    });
    document.getElementById('avTitle').textContent = <?= tj('Account') ?>;
    document.getElementById('avSubtitle').textContent = '';
    oc.show();

    fetch('/api/account/get_account_detail.php?account_id=' + accountId)
        .then(r => r.json())
        .then(data => {
            if (!data.success) {
                document.getElementById('avDetails').innerHTML = `<div class="alert alert-danger">${escapeHtml(data.message || <?= tj('Failed to load account') ?>)}</div>`;
                return;
            }
            renderAccountView(data);
        })
        .catch(() => {
            document.getElementById('avDetails').innerHTML = '<div class="alert alert-danger">'+<?= tj('Network error loading account.') ?>+'</div>';
        });
}

function renderAccountView(data) {
    const a = data.account, b = data.balances || {};

    document.getElementById('avTitle').textContent = a.account_name;
    document.getElementById('avSubtitle').textContent = a.account_code + ' · ' + (a.type_display || a.account_type || '');

    // Details
    const sidePill = (a.normal_balance === 'credit')
        ? '<span class="badge bg-success-subtle text-success">'+<?= tj('Credit') ?>+'</span>'
        : (a.normal_balance === 'debit' ? '<span class="badge bg-primary-subtle text-primary">'+<?= tj('Debit') ?>+'</span>' : '<span class="text-muted">—</span>');
    const sysPill = (parseInt(a.is_system, 10) === 1) ? ' <span class="badge bg-warning text-dark"><i class="bi bi-lock-fill"></i> '+<?= tj('System') ?>+'</span>' : '';
    const parent = a.parent_account_id
        ? `<a href="#" onclick="openAccountView(${a.parent_account_id}); return false;">${escapeHtml((a.parent_code || '') + ' ' + (a.parent_name || ''))}</a>`
        : '<span class="text-muted">'+<?= tj('None (top-level)') ?>+'</span>';
    document.getElementById('avDetails').innerHTML = `
        <table class="table table-sm mb-0">
            <tr><th class="text-muted" style="width:42%"><?= t('Code') ?></th><td>${escapeHtml(a.account_code)}</td></tr>
            <tr><th class="text-muted"><?= t('Name') ?></th><td>${escapeHtml(a.account_name)}${sysPill}</td></tr>
            <tr><th class="text-muted"><?= t('Type') ?></th><td>${escapeHtml(a.type_display || a.account_type || '—')}</td></tr>
            <tr><th class="text-muted"><?= t('Category') ?></th><td>${escapeHtml(a.category || '—')}</td></tr>
            <tr><th class="text-muted"><?= t('Level') ?></th><td>${parseInt(a.level || 1, 10)}</td></tr>
            <tr><th class="text-muted"><?= t('Parent') ?></th><td>${parent}</td></tr>
            <tr><th class="text-muted"><?= t('Normal balance') ?></th><td>${sidePill}</td></tr>
            <tr><th class="text-muted"><?= t('Status') ?></th><td>${escapeHtml(a.status)}</td></tr>
            <tr><th class="text-muted"><?= t('Description') ?></th><td>${a.description ? escapeHtml(a.description) : '<span class="text-muted">—</span>'}</td></tr>
        </table>`;

    // Sub-accounts
    let childHtml;
    if (data.children && data.children.length) {
        childHtml = '<div class="list-group list-group-flush">' + data.children.map(c =>
            `<a href="#" class="list-group-item list-group-item-action d-flex justify-content-between align-items-center" onclick="openAccountView(${c.account_id}); return false;">
                <span>${escapeHtml(c.account_code)} — ${escapeHtml(c.account_name)}</span>
                <span class="fw-semibold">${formatCurrency(parseFloat(c.current_balance || 0))}</span>
             </a>`).join('') + '</div>';
    } else {
        childHtml = '<div class="text-muted py-3 text-center">'+<?= tj('No sub-accounts.') ?>+'</div>';
    }
    if (userPermissions.canEdit && parseInt(a.is_system, 10) !== 1) {
        childHtml += `<button class="btn btn-sm btn-outline-primary mt-3" onclick="addSubAccountFor(${a.account_id})"><i class="bi bi-plus-circle"></i> ${<?= tj('Add sub-account') ?>}</button>`;
    }
    document.getElementById('avChildren').innerHTML = childHtml;

    // Transactions
    let txHtml;
    if (data.transactions && data.transactions.length) {
        txHtml = '<div class="table-responsive"><table class="table table-sm table-striped mb-0"><thead><tr><th><?= t('Date') ?></th><th><?= t('Ref / Description') ?></th><th class="text-end"><?= t('Debit') ?></th><th class="text-end"><?= t('Credit') ?></th></tr></thead><tbody>' +
            data.transactions.map(t => `<tr>
                <td class="text-nowrap">${escapeHtml(t.entry_date || '')}</td>
                <td>${escapeHtml(t.reference_number || '')}<br><small class="text-muted">${escapeHtml(t.item_desc || t.entry_desc || '')}</small></td>
                <td class="text-end">${t.type === 'debit' ? formatCurrency(parseFloat(t.amount)) : ''}</td>
                <td class="text-end">${t.type === 'credit' ? formatCurrency(parseFloat(t.amount)) : ''}</td>
             </tr>`).join('') + '</tbody></table></div><small class="text-muted">'+<?= tj('Most recent 50 posted lines.') ?>+'</small>';
    } else {
        txHtml = '<div class="text-muted py-3 text-center">'+<?= tj('No posted transactions.') ?>+'</div>';
    }
    document.getElementById('avTxns').innerHTML = txHtml;

    // Balance check
    const warn = b.in_sync ? '' : '<div class="alert alert-warning py-2"><i class="bi bi-exclamation-triangle"></i> '+<?= tj('Stored balance differs from the ledger-calculated balance.') ?>+'</div>';
    document.getElementById('avBalance').innerHTML = `
        ${warn}
        <table class="table table-sm mb-0">
            <tr><th class="text-muted"><?= t('Opening balance') ?></th><td class="text-end">${formatCurrency(b.opening_balance || 0)}</td></tr>
            <tr><th class="text-muted"><?= t('Total debits (posted)') ?></th><td class="text-end">${formatCurrency(b.total_debit || 0)}</td></tr>
            <tr><th class="text-muted"><?= t('Total credits (posted)') ?></th><td class="text-end">${formatCurrency(b.total_credit || 0)}</td></tr>
            <tr class="table-light"><th><?= t('Calculated balance') ?></th><td class="text-end fw-bold">${formatCurrency(b.calculated_balance || 0)}</td></tr>
            <tr><th class="text-muted"><?= t('Stored balance') ?></th><td class="text-end">${formatCurrency(b.current_balance || 0)}</td></tr>
        </table>
        <small class="text-muted">Natural side: ${escapeHtml(b.normal_side || '—')}.</small>`;
}

// Open the Add modal pre-filled with this account as the parent (cascade drilled to it)
function addSubAccountFor(parentId) {
    bootstrap.Offcanvas.getInstance(document.getElementById('accountViewOffcanvas'))?.hide();
    resetAccountForm();
    const pa = ACCOUNTS_LIST.find(a => String(a.id) === String(parentId));
    renderParentCascade(pa ? pa.category : '', parentId);      // cascade drilled to the chosen parent
    if (isAddMode()) generateAccountCode();                    // suggest a code under that parent
    new bootstrap.Modal(document.getElementById('accountModal')).show();
}

function filterCategories() {
    const searchTerm = document.getElementById('categorySearch').value.toLowerCase();
    const items = document.querySelectorAll('.category-item');
    
    items.forEach(item => {
        const categoryName = item.querySelector('.category-name').textContent.toLowerCase();
        if (categoryName.includes(searchTerm)) {
            item.style.display = '';
        } else {
            item.style.display = 'none';
        }
    });
}

function updateLevelBadge() {
    const pid = document.getElementById('parent_account_id').value;
    const badge = document.getElementById('levelBadge');
    const lvl = (pid && ACCOUNT_LEVELS[pid]) ? (parseInt(ACCOUNT_LEVELS[pid], 10) + 1) : 1;
    badge.textContent = <?= tj('Level ') ?> + lvl;
    badge.classList.remove('d-none');
}

// Add mode = no account_id loaded into the form (Edit loads one).
function isAddMode() {
    return !document.getElementById('account_id').value;
}

// §UI-6: suggest the next Account Code (hierarchical) from the chosen class + parent.
function generateAccountCode() {
    const type   = document.getElementById('account_type').value;
    const parent = document.getElementById('parent_account_id').value;
    if (!type && !parent) return;                       // nothing to base it on yet
    $.getJSON('<?= buildUrl('api/account/get_next_account_code.php') ?>',
        { account_type: type, parent_account_id: parent || 0 })
        .done(res => { if (res.success && res.code) document.getElementById('account_code').value = res.code; });
}

// ── Cascading parent selector ────────────────────────────────────────────────
// Pick a top-level group, then drill into its sub-accounts (▸), then sub-of-sub.
// The deepest concrete choice becomes the parent; leaving the first level as
// “None” creates a top-level account. The chosen id is written to the hidden
// #parent_account_id, whose change event still drives the level badge, the code
// generator, and the renumber prompt — so the rest of the form is untouched.
// Same-class rule: only accounts of the chosen type's category are offered.

// Direct children of parentId ('' = roots), filtered by class + exclusions.
function coaChildrenOf(parentId, category, excluded) {
    const pid = (parentId === undefined || parentId === null) ? '' : String(parentId);
    return ACCOUNTS_LIST.filter(a => {
        let p = (a.parent === null || a.parent === undefined) ? '' : String(a.parent);
        if (p === String(a.id)) p = '';                       // self-loop → treat as root
        if (pid === '') {
            // First cascade level: show ONLY level-1 accounts (the true top of the
            // tree). Strictly by level — not by "has no parent" — so a deeper
            // account with a missing/broken parent pointer can't leak into the
            // first dropdown. Same-class accounts at level 2+ surface only when
            // you drill into a parent (their level emerges from the match below).
            if (parseInt(a.level, 10) !== 1) return false;
        } else {
            if (p !== pid) return false;
        }
        if (category && a.category !== category) return false;
        if (excluded.has(String(a.id))) return false;
        return true;
    });
}

// When editing, an account may not become its own parent or a child of its own
// descendant — exclude self + the whole subtree below it.
function coaExcludedIds() {
    const excl = new Set();
    const selfId = document.getElementById('account_id').value;
    if (!selfId) return excl;
    excl.add(String(selfId));
    let changed = true;
    while (changed) {
        changed = false;
        ACCOUNTS_LIST.forEach(a => {
            const p = (a.parent == null) ? '' : String(a.parent);
            if (p && excl.has(p) && !excl.has(String(a.id))) { excl.add(String(a.id)); changed = true; }
        });
    }
    return excl;
}

function coaBuildLevel(depth, pool, chosenId, isRoot) {
    const wrap = document.createElement('div');
    wrap.className = 'mb-2 coa-cascade-level';
    const sel = document.createElement('select');
    sel.className = 'form-select form-select-sm';
    sel.setAttribute('data-depth', depth);
    const firstLabel = isRoot ? '— None (top-level account) —' : '— Use the account above as the parent —';
    let html = '<option value="">' + firstLabel + '</option>';
    pool.forEach(a => {
        const hasKids = ACCOUNTS_LIST.some(c => { const p = (c.parent == null) ? '' : String(c.parent); return p === String(a.id) && p !== String(c.id); });
        html += '<option value="' + a.id + '"' + (String(a.id) === String(chosenId) ? ' selected' : '') + '>'
              + escapeHtml(a.code + ' — ' + a.name) + (hasKids ? '  ▸' : '') + '</option>';
    });
    sel.innerHTML = html;
    sel.addEventListener('change', function () { coaOnLevelChange(depth); });
    wrap.appendChild(sel);
    return wrap;
}

// Render the whole cascade for a class, optionally pre-selecting the chain down to
// selectedParentId (used when editing or adding a sub-account under a known parent).
function renderParentCascade(category, selectedParentId) {
    const container = document.getElementById('parentCascade');
    if (!container) return;
    container.innerHTML = '';
    const excluded = coaExcludedIds();

    // Build ancestor chain root→selectedParentId, but only if it fits the class filter.
    let chain = [];
    if (selectedParentId) {
        let cur = ACCOUNTS_LIST.find(a => String(a.id) === String(selectedParentId));
        if (cur && (!category || cur.category === category) && !excluded.has(String(cur.id))) {
            while (cur) {
                chain.unshift(String(cur.id));
                const p = (cur.parent == null) ? '' : String(cur.parent);
                cur = (p && p !== String(cur.id)) ? ACCOUNTS_LIST.find(a => String(a.id) === p) : null;
            }
        }
    }

    let parentForLevel = '';
    let depth = 0;
    while (true) {
        const pool = coaChildrenOf(parentForLevel, category, excluded);
        if (pool.length === 0) break;                 // nothing more to offer
        const chosen = chain[depth] || '';
        container.appendChild(coaBuildLevel(depth, pool, chosen, depth === 0));
        if (!chosen) break;                           // user hasn't drilled further here
        parentForLevel = chosen;
        depth++;
    }
    coaSyncHiddenParent();
}

function coaOnLevelChange(depth) {
    const container = document.getElementById('parentCascade');
    const levels = Array.from(container.querySelectorAll('.coa-cascade-level'));
    levels.slice(depth + 1).forEach(el => el.remove());          // drop deeper levels
    const sel = levels[depth].querySelector('select');
    if (sel.value) {
        const category = ACCOUNT_TYPE_CATEGORIES[document.getElementById('account_type').value] || '';
        const kids = coaChildrenOf(sel.value, category, coaExcludedIds());
        if (kids.length) container.appendChild(coaBuildLevel(depth + 1, kids, '', false));
    }
    coaSyncHiddenParent();
}

// Mirror the deepest concrete choice into the hidden field and fire its change
// event so the level badge / code generator / renumber prompt react as before.
function coaSyncHiddenParent() {
    const container = document.getElementById('parentCascade');
    let parent = '';
    container.querySelectorAll('.coa-cascade-level select').forEach(s => { if (s.value) parent = s.value; });
    const hidden = document.getElementById('parent_account_id');
    const changed = (hidden.value !== parent);
    hidden.value = parent;
    if (changed) hidden.dispatchEvent(new Event('change'));
    else updateLevelBadge();
}

// Back-compat shim: existing callers invoke rebuildParentOptions(category); keep the
// current selection if it is still valid for the new class.
function rebuildParentOptions(category) {
    const keep = document.getElementById('parent_account_id').value;
    renderParentCascade(category, keep);
}

function setAccountFieldsLocked(isSystem) {
    const locked = isSystem && !userPermissions.isAdmin;
    ['account_code', 'account_name', 'account_type'].forEach(id => {
        document.getElementById(id).disabled = locked;
    });
    document.getElementById('systemLockBanner').classList.toggle('d-none', !isSystem || userPermissions.isAdmin);
    document.getElementById('systemAdminBanner').classList.toggle('d-none', !isSystem || !userPermissions.isAdmin);
    document.getElementById('btnGenCode').classList.toggle('d-none', !isAddMode() && locked);
}

function resetAccountForm() {
    document.getElementById('accountForm').reset();
    document.getElementById('account_id').value = '';
    document.getElementById('accountModalTitle').textContent = <?= tj('Add New Account') ?>;
    document.getElementById('nb_debit').checked = false;
    document.getElementById('nb_credit').checked = false;
    rebuildParentOptions('');                            // all classes until a type is chosen
    if (document.getElementById('sub_type_id')) populateSubTypes('');   // no class chosen yet → None only
    document.getElementById('levelBadge').classList.add('d-none');
    setAccountFieldsLocked(false);
}

function resetCategoryForm() {
    document.getElementById('categoryForm').reset();
    document.getElementById('category_id').value = '';
    document.getElementById('categoryModalTitle').textContent = <?= tj('Add New Category') ?>;
}

function editAccount(accountId) {
    logReportAction('Initiated Account Edit', 'User clicked edit for account ID #' + accountId);
    fetch('/api/account/get_account.php?account_id=' + accountId)
        .then(response => response.json())
        .then(data => {
            if (data.success) {
                const account = data.account;
                resetAccountForm();                       // clean slate: unlock fields, clear radios
                document.getElementById('account_id').value = account.account_id;
                document.getElementById('account_code').value = account.account_code;
                document.getElementById('account_name').value = account.account_name;
                document.getElementById('account_type').value = account.account_type;
                if (document.getElementById('sub_type_id')) populateSubTypes(account.account_type, account.sub_type_id || '');
                document.getElementById('description').value = account.description || '';
                document.getElementById('opening_balance').value = account.opening_balance;
                document.getElementById('status').value = account.status;
                suppressReparentPrompt = true;                                                    // don't prompt on programmatic set
                renderParentCascade(account.category || '', account.parent_account_id || '');      // cascade pre-selected to its parent chain
                suppressReparentPrompt = false;

                // Normal balance radio
                if (account.normal_balance === 'credit') document.getElementById('nb_credit').checked = true;
                else if (account.normal_balance === 'debit') document.getElementById('nb_debit').checked = true;

                updateLevelBadge();

                // System accounts: lock code/name/type (description/status stay editable)
                setAccountFieldsLocked(parseInt(account.is_system, 10) === 1);

                document.getElementById('accountModalTitle').textContent = <?= tj('Edit Account') ?>;
                new bootstrap.Modal(document.getElementById('accountModal')).show();
            }
        });
}

function editCategory(categoryId) {
    logReportAction('Initiated Category Edit', 'User clicked edit for account category ID #' + categoryId);
    fetch('/api/account/get_account_category.php?category_id=' + categoryId)
        .then(response => response.json())
        .then(data => {
            if (data.success) {
                const category = data.category;
                document.getElementById('category_id').value = category.category_id;
                document.getElementById('category_name').value = category.category_name;
                document.getElementById('category_type').value = category.category_type;
                document.getElementById('category_description').value = category.description || '';
                document.getElementById('parent_category_id').value = category.parent_category_id || '';
                
                document.getElementById('categoryModalTitle').textContent = <?= tj('Edit Category') ?>;
                new bootstrap.Modal(document.getElementById('categoryModal')).show();
            }
        });
}

function deleteAccount(accountId, accountName, isLocked) {
    logReportAction('Initiated Account Deletion', 'User clicked delete for account ' + accountName);
    document.getElementById('deleteModalTitle').textContent = <?= tj('Delete Account') ?>;
    document.getElementById('deleteMessage').textContent = `${<?= tj('Are you sure you want to delete the account "{0}"?') ?>.replace('{0}', () => (accountName))}`;
    const details = document.getElementById('deleteDetails');
    details.className = 'alert alert-danger';
    let html = '<i class="bi bi-exclamation-triangle-fill"></i> <strong>'+<?= tj('This action is permanent and cannot be undone.') ?>+'</strong> '
        + 'The account will be permanently removed from the Chart of Accounts and cannot be recovered.';
    if (parseInt(isLocked, 10) === 1) {
        html += '<hr class="my-2"><i class="bi bi-lock-fill"></i> '+<?= tj('This is also a') ?>+' <strong>'+<?= tj('system account') ?>+'</strong> '+<?= tj('wired to core functions') ?>+' '
            + '(payments, payroll, tax). Deleting it may break those features. Proceed only if you are certain.';
    }
    details.innerHTML = html;
    document.getElementById('delete_id').value = accountId;
    document.getElementById('deleteForm').action = '/api/account/delete_account.php';
    new bootstrap.Modal(document.getElementById('deleteModal')).show();
}

function deleteCategory(categoryId, categoryName) {
    logReportAction('Initiated Category Deletion', 'User clicked delete for account category ' + categoryName);
    document.getElementById('deleteModalTitle').textContent = <?= tj('Delete Category') ?>;
    document.getElementById('deleteMessage').textContent = `${<?= tj('Are you sure you want to delete the category "{0}"?') ?>.replace('{0}', () => (categoryName))}`;
    const details = document.getElementById('deleteDetails');
    details.className = 'alert alert-warning d-none';
    details.innerHTML = '';
    document.getElementById('delete_id').value = categoryId;
    document.getElementById('deleteForm').action = '/api/account/delete_account_category.php';
    new bootstrap.Modal(document.getElementById('deleteModal')).show();
}

// Handle form submissions via AJAX
document.getElementById('accountForm').addEventListener('submit', function(e) {
    e.preventDefault();
    // Re-enable any locked (disabled) fields so their unchanged values are submitted
    ['account_code', 'account_name', 'account_type'].forEach(id => { document.getElementById(id).disabled = false; });
    const formData = new FormData(this);
    const saveBtn = this.querySelector('button[type="submit"]');
    const spinner = saveBtn.querySelector('.spinner-border');
    
    saveBtn.disabled = true;
    spinner.classList.remove('d-none');
    
    fetch(this.action, {
        method: 'POST',
        body: formData
    })
    .then(response => response.json())
    .then(data => {
        if (data.success) {
            // §UI-2/4: hide modal + redraw the AJAX table (no full page reload), then SweetAlert
            bootstrap.Modal.getInstance(document.getElementById('accountModal'))?.hide();
            $('#accountsTable').DataTable().ajax.reload(null, false);
            Swal.fire({ icon: 'success', title: <?= tj('Saved!') ?>, text: data.message || <?= tj('Account saved') ?>, timer: 2000, showConfirmButton: false });
        } else {
            Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: data.message || <?= tj('Error saving account') ?> });
        }
    })
    .catch(() => Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: <?= tj('Server error. Please try again.') ?> }))
    .finally(() => { saveBtn.disabled = false; spinner.classList.add('d-none'); });
});

document.getElementById('categoryForm').addEventListener('submit', function(e) {
    e.preventDefault();
    const formData = new FormData(this);
    const saveBtn = this.querySelector('button[type="submit"]');
    const spinner = saveBtn.querySelector('.spinner-border');

    saveBtn.disabled = true;
    spinner.classList.remove('d-none');

    fetch(this.action, {
        method: 'POST',
        body: formData
    })
    .then(response => response.json())
    .then(data => {
        if (data.success) {
            bootstrap.Modal.getInstance(document.getElementById('categoryModal'))?.hide();
            // Category sidebar is server-rendered → refresh after the toast.
            Swal.fire({ icon: 'success', title: <?= tj('Saved!') ?>, text: data.message || <?= tj('Category saved') ?>, timer: 1500, showConfirmButton: false })
                .then(() => location.reload());
        } else {
            Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: data.message || <?= tj('Error saving category') ?> });
            saveBtn.disabled = false;
            spinner.classList.add('d-none');
        }
    })
    .catch(() => { Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: <?= tj('Server error.') ?> }); saveBtn.disabled = false; spinner.classList.add('d-none'); });
});

document.getElementById('deleteForm').addEventListener('submit', function(e) {
    e.preventDefault();
    const formData = new FormData(this);
    const deleteBtn = this.querySelector('button[type="submit"]');
    const spinner = deleteBtn.querySelector('.spinner-border');

    deleteBtn.disabled = true;
    spinner.classList.remove('d-none');

    fetch(this.action, {
        method: 'POST',
        body: formData
    })
    .then(response => response.json())
    .then(data => {
        if (data.success) {
            bootstrap.Modal.getInstance(document.getElementById('deleteModal'))?.hide();
            Swal.fire({ icon: 'success', title: <?= tj('Deleted!') ?>, text: data.message || <?= tj('Deleted') ?>, timer: 1500, showConfirmButton: false })
                .then(() => location.reload());
        } else {
            Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: data.message || <?= tj('Error deleting item') ?> });
            deleteBtn.disabled = false;
            spinner.classList.add('d-none');
        }
    })
    .catch(() => { Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: <?= tj('Server error.') ?> }); deleteBtn.disabled = false; spinner.classList.add('d-none'); });
});
</script>
