<?php
require_once __DIR__ . '/../../../core/i18n_boot.php'; // t() safety net (see core/i18n_boot.php)
// scope-audit: skip — customer group details; groups have no project_id
// Start the buffer
ob_start();

// Phase 5a — enforce permission on customer group detail view (before any output)
autoEnforcePermission('customer_groups');
require_once ROOT_DIR . '/core/customer_groups.php';

// Check if group ID is provided
$group_id = (int)($_GET['id'] ?? 0);
if ($group_id <= 0) {
    header('Location: ' . getUrl('customers/groups'));
    exit;
}
$can_edit   = canEdit('customer_groups');
$can_delete = canDelete('customer_groups');

// Fetch group data with member count
$stmt = $pdo->prepare("
    SELECT 
        cg.*,
        COUNT(gc.customer_id) as customer_count,
        u.username as created_by_name,
        u2.username as updated_by_name
    FROM customer_groups cg
    LEFT JOIN customer_group_customers cgc ON cg.group_id = cgc.group_id
    LEFT JOIN customers gc ON gc.customer_id = cgc.customer_id AND gc.status != 'deleted'
    LEFT JOIN users u ON cg.created_by = u.user_id
    LEFT JOIN users u2 ON cg.updated_by = u2.user_id
    WHERE cg.group_id = ? AND cg.status != 'deleted'
    GROUP BY cg.group_id
");
$stmt->execute([$group_id]);
$group = $stmt->fetch(PDO::FETCH_ASSOC);

// Check if group exists
if (!$group) {
    header('Location: ' . getUrl('customers/groups'));
    exit;
}

// Include the header (after the redirects above)
require_once HEADER_FILE;

// Fetch group members with customer details
$stmt = $pdo->prepare("
    SELECT 
        c.customer_id,
        CASE WHEN LOWER(COALESCE(c.customer_type,'')) IN ('company','business','corporate','organization','organisation') THEN 'company' ELSE 'individual' END AS entity_type,
        c.customer_name AS first_name,
        '' AS middle_name,
        '' AS last_name,
        COALESCE(NULLIF(c.company_name, ''), c.customer_name) AS company_name,
        COALESCE(NULLIF(c.phone, ''), c.mobile) AS phone_number,
        c.email AS email_address,
        c.occupation_business,
        c.created_at,
        cgc.added_at,
        u.username as added_by_name
    FROM customer_group_customers cgc
    INNER JOIN customers c ON cgc.customer_id = c.customer_id AND c.status != 'deleted'
    LEFT JOIN users u ON cgc.added_by = u.user_id
    WHERE cgc.group_id = ?
    ORDER BY cgc.added_at DESC
    LIMIT 100
");
$stmt->execute([$group_id]);
$members = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Fetch group statistics
$total_customers = $pdo->query("SELECT COUNT(*) as total FROM customers WHERE status != 'deleted'")->fetchColumn();
$member_percentage = $total_customers > 0 ? round(($group['customer_count'] / $total_customers) * 100, 1) : 0;

// Decode rules if they exist
$rules = null;
if (!empty($group['rules'])) {
    $rules = json_decode($group['rules'], true);
}
$rule_field_key   = ($rules['field'] ?? '') === 'entity_type' ? 'customer_type' : (string)($rules['field'] ?? '');
$rule_field_label = customerGroupRuleFields()[$rule_field_key][0] ?? ucwords(str_replace('_', ' ', $rule_field_key));


// Format group type display
$group_type_display = [
    'static' => 'Static Group (Manual)',
    'dynamic' => 'Dynamic Group (Rule-based)'
];

// Format operator display
$operator_display = [
    'equals' => 'Equals',
    'contains' => 'Contains',
    'starts_with' => t('Starts With'),
    'ends_with' => t('Ends With')
];
?>

<div class="container mt-4">
    <div class="row mb-4">
        <div class="col-12">
            <div class="d-flex justify-content-between align-items-center">
                <div>
                    <h2><i class="bi bi-people-fill"></i> <?= htmlspecialchars(t('Group Details')) ?></h2>
                    <p class="text-muted mb-0"><?= htmlspecialchars(t('Detailed information about')) ?> <?= caseFormat($group['group_name']) ?> group</p>
                </div>
                <div>
                    <a href="<?= getUrl('customers/groups') ?>" class="btn btn-outline-secondary btn-sm">
                        <i class="bi bi-arrow-left"></i> <?= htmlspecialchars(t('Back to Groups')) ?>
                    </a>
                    <a href="<?= getUrl('customers/group_members') ?>?id=<?= $group_id ?>" class="btn btn-primary btn-sm">
                        <i class="bi bi-people"></i> <?= htmlspecialchars(t('Manage Members')) ?>
                    </a>
                    <?php if ($can_edit): ?>
                    <a href="<?= getUrl('customers/groups') ?>?edit=<?= $group_id ?>" class="btn btn-warning btn-sm">
                        <i class="bi bi-pencil"></i> <?= htmlspecialchars(t('Edit Group')) ?>
                    </a>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <div class="row">
        <!-- Left Column - Group Information -->
        <div class="col-md-4 mb-4">
            <!-- Group Summary Card -->
            <div class="card mb-4">
                <div class="card-header text-white" style="background-color: <?= caseFormat($group['color']) ?>">
                    <h6 class="mb-0"><i class="bi bi-info-circle"></i> <?= htmlspecialchars(t('Group Summary')) ?></h6>
                </div>
                <div class="card-body text-center">
                    <div class="group-color mb-3 mx-auto" 
                         style="width: 80px; height: 80px; background-color: <?= caseFormat($group['color']) ?>; border-radius: 50%; border: 3px solid #dee2e6;"></div>
                    <h4><?= caseFormat($group['group_name']) ?></h4>
                    <p class="text-muted"><?= caseFormat($group['description']) ?></p>
                    
                    <div class="row text-center mt-4">
                        <div class="col-6">
                            <h5 class="mb-0"><?= $group['customer_count'] ?></h5>
                            <small class="text-muted"><?= htmlspecialchars(t('Members')) ?></small>
                        </div>
                        <div class="col-6">
                            <h5 class="mb-0"><?= $member_percentage ?>%</h5>
                            <small class="text-muted"><?= htmlspecialchars(t('Coverage')) ?></small>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Quick Actions Card -->
            <div class="card">
                <div class="card-header bg-primary text-white">
                    <h6 class="mb-0"><i class="bi bi-lightning"></i> <?= htmlspecialchars(t('Quick Actions')) ?></h6>
                </div>
                <div class="card-body">
                    <div class="d-grid gap-2">
                        <a href="<?= getUrl('customers/group_members') ?>?id=<?= $group_id ?>" class="btn btn-outline-primary btn-sm">
                            <i class="bi bi-people"></i> <?= htmlspecialchars(t('Manage Members')) ?>
                        </a>
                        <?php if ($can_edit): ?>
                        <a href="<?= getUrl('customers/groups') ?>?edit=<?= $group_id ?>" class="btn btn-outline-warning btn-sm">
                            <i class="bi bi-pencil"></i> <?= htmlspecialchars(t('Edit Group')) ?>
                        </a>
                        <?php endif; ?>
                        <?php if ($group['group_type'] === 'dynamic' && $rules && $can_edit): ?>
                        <button type="button" class="btn btn-outline-info btn-sm" onclick="refreshDynamicGroup(<?= $group_id ?>)">
                            <i class="bi bi-arrow-clockwise"></i> <?= htmlspecialchars(t('Refresh Members')) ?>
                        </button>
                        <?php endif; ?>
                        <button type="button" class="btn btn-outline-success btn-sm" onclick="exportGroupMembers(<?= $group_id ?>)">
                            <i class="bi bi-download"></i> <?= htmlspecialchars(t('Export Members')) ?>
                        </button>
                        <?php if ($can_delete): ?>
                        <button type="button" class="btn btn-outline-danger btn-sm" onclick="confirmDelete(<?= $group_id ?>)">
                            <i class="bi bi-trash"></i> <?= htmlspecialchars(t('Delete Group')) ?>
                        </button>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>

        <!-- Right Column - Detailed Information -->
        <div class="col-md-8">
            <!-- Group Information -->
            <div class="card mb-4">
                <div class="card-header bg-primary text-white">
                    <h6 class="mb-0"><i class="bi bi-card-checklist"></i> <?= htmlspecialchars(t('Group Information')) ?></h6>
                </div>
                <div class="card-body">
                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label class="form-label text-muted small mb-1"><?= t('Group Name') ?></label>
                            <p class="mb-0 fw-semibold"><?= caseFormat($group['group_name']) ?></p>
                        </div>
                        <div class="col-md-6 mb-3">
                            <label class="form-label text-muted small mb-1"><?= t('Group Type') ?></label>
                            <p class="mb-0">
                                <span class="badge bg-<?= $group['group_type'] === 'static' ? 'info' : 'warning' ?>">
                                    <?= caseFormat($group_type_display[$group['group_type']] ?? $group['group_type']) ?>
                                </span>
                            </p>
                        </div>
                        <div class="col-md-6 mb-3">
                            <label class="form-label text-muted small mb-1"><?= t('Status') ?></label>
                            <p class="mb-0">
                                <span class="badge bg-<?= $group['status'] === 'active' ? 'success' : 'secondary' ?>">
                                    <?= ucfirst($group['status']) ?>
                                </span>
                            </p>
                        </div>
                        <div class="col-md-6 mb-3">
                            <label class="form-label text-muted small mb-1"><?= t('Group Color') ?></label>
                            <p class="mb-0">
                                <span class="badge" style="background-color: <?= caseFormat($group['color']) ?>; color: white;">
                                    <?= caseFormat($group['color']) ?>
                                </span>
                            </p>
                        </div>
                        <div class="col-12 mb-3">
                            <label class="form-label text-muted small mb-1"><?= t('Description') ?></label>
                            <p class="mb-0 fw-semibold"><?= caseFormat($group['description']) ?></p>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Dynamic Group Rules -->
            <?php if ($group['group_type'] === 'dynamic' && $rules): ?>
            <div class="card mb-4">
                <div class="card-header bg-info text-white">
                    <h6 class="mb-0"><i class="bi bi-diagram-3"></i> <?= htmlspecialchars(t('Dynamic Group Rules')) ?></h6>
                </div>
                <div class="card-body">
                    <div class="row">
                        <div class="col-md-4 mb-3">
                            <label class="form-label text-muted small mb-1"><?= t('Field') ?></label>
                            <p class="mb-0 fw-semibold"><?= htmlspecialchars($rule_field_label) ?></p>
                        </div>
                        <div class="col-md-4 mb-3">
                            <label class="form-label text-muted small mb-1"><?= t('Operator') ?></label>
                            <p class="mb-0 fw-semibold"><?= caseFormat($operator_display[$rules['operator']] ?? $rules['operator']) ?></p>
                        </div>
                        <div class="col-md-4 mb-3">
                            <label class="form-label text-muted small mb-1"><?= t('Value') ?></label>
                            <p class="mb-0 fw-semibold"><?= caseFormat($rules['value']) ?></p>
                        </div>
                    </div>
                    <div class="alert alert-info mb-0">
                        <i class="bi bi-info-circle"></i> <?= htmlspecialchars(t('This group automatically includes customers where')) ?> 
                        <strong><?= htmlspecialchars($rule_field_label) ?></strong>
                        <?= htmlspecialchars(strtolower($operator_display[$rules['operator'] ?? ''] ?? (string)($rules['operator'] ?? ''))) ?>
                        "<strong><?= htmlspecialchars((string)($rules['value'] ?? '')) ?></strong>"
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <!-- Member Statistics -->
            <div class="card mb-4">
                <div class="card-header bg-success text-white">
                    <h6 class="mb-0"><i class="bi bi-bar-chart"></i> <?= htmlspecialchars(t('Member Statistics')) ?></h6>
                </div>
                <div class="card-body">
                    <div class="row">
                        <div class="col-md-3 mb-3 text-center">
                            <div class="border rounded p-3">
                                <h3 class="text-primary mb-0"><?= $group['customer_count'] ?></h3>
                                <small class="text-muted"><?= htmlspecialchars(t('Total Members')) ?></small>
                            </div>
                        </div>
                        <div class="col-md-3 mb-3 text-center">
                            <div class="border rounded p-3">
                                <h3 class="text-success mb-0"><?= $member_percentage ?>%</h3>
                                <small class="text-muted"><?= htmlspecialchars(t('Customer Coverage')) ?></small>
                            </div>
                        </div>
                        <div class="col-md-6 mb-3">
                            <label class="form-label text-muted small mb-1"><?= t('Group Coverage') ?></label>
                            <div class="progress" style="height: 25px;">
                                <div class="progress-bar" 
                                     role="progressbar" 
                                     style="width: <?= $member_percentage ?>%; background-color: <?= caseFormat($group['color']) ?>"
                                     aria-valuenow="<?= $member_percentage ?>" 
                                     aria-valuemin="0" 
                                     aria-valuemax="100">
                                    <?= $member_percentage ?>%
                                </div>
                            </div>
                            <div class="text-muted small mt-1">
                                <?= htmlspecialchars(sprintf(t('%d out of %d total customers'), $group['customer_count'], $total_customers)) ?>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Recent Members -->
            <div class="card mb-4">
                <div class="card-header bg-secondary text-white">
                    <div class="d-flex justify-content-between align-items-center">
                        <h6 class="mb-0"><i class="bi bi-people"></i> <?= htmlspecialchars(t('Recent Members')) ?></h6>
                        <a href="<?= getUrl('customers/group_members') ?>?id=<?= $group_id ?>" class="btn btn-sm btn-light">
                            <?= htmlspecialchars(t('View All Members')) ?>
                        </a>
                    </div>
                </div>
                <div class="card-body">
                    <?php if (count($members) > 0): ?>
                        <div class="table-responsive">
                            <table class="table table-sm table-hover">
                                <thead class="table-light">
                                    <tr>
                                        <th><?= t('Customer') ?></th>
                                        <th><?= t('Contact') ?></th>
                                        <th><?= t('Occupation') ?></th>
                                        <th><?= t('Added On') ?></th>
                                        <th><?= t('Added By') ?></th>
                                        <th><?= t('Actions') ?></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($members as $member): 
                                        $customer_name = ($member['entity_type'] === 'company') ? 
                                            caseFormat($member['company_name']) : 
                                            caseFormat(trim($member['first_name'] . ' ' . $member['last_name']));
                                    ?>
                                    <tr>
                                        <td>
                                            <div class="d-flex align-items-center">
                                                <div class="me-2">
                                                    <i class="bi bi-<?= $member['entity_type'] === 'company' ? 'building' : 'person' ?> text-muted"></i>
                                                </div>
                                                <div>
                                                    <strong><?= $customer_name ?></strong>
                                                    <br>
                                                    <small class="text-muted">
                                                        <?= $member['entity_type'] === 'company' ? t('Company') : t('Individual') ?>
                                                    </small>
                                                </div>
                                            </div>
                                        </td>
                                        <td>
                                            <div>
                                                <small class="text-muted"><?= caseFormat($member['phone_number']) ?></small>
                                                <br>
                                                <small class="text-muted"><?= caseFormat($member['email_address']) ?></small>
                                            </div>
                                        </td>
                                        <td><?= caseFormat($member['occupation_business']) ?></td>
                                        <td>
                                            <small><?= date('M d, Y', strtotime($member['added_at'])) ?></small>
                                            <br>
                                            <small class="text-muted"><?= date('h:i A', strtotime($member['added_at'])) ?></small>
                                        </td>
                                        <td><?= caseFormat($member['added_by_name']) ?></td>
                                        <td>
                                            <div class="btn-group btn-group-sm">
                                                <a href="<?= getUrl('customers/details') ?>?id=<?= (int)$member['customer_id'] ?>" 
                                                   class="btn btn-outline-primary" 
                                                   title="<?= htmlspecialchars(t('View Customer')) ?>">
                                                    <i class="bi bi-eye"></i>
                                                </a>
                                                <?php if ($group['group_type'] === 'static' && $can_edit): ?>
                                                <button type="button" 
                                                        class="btn btn-outline-danger" 
                                                        title="<?= htmlspecialchars(t('Remove from Group')) ?>"
                                                        onclick="removeMember(<?= $group_id ?>, <?= (int)$member['customer_id'] ?>, <?= htmlspecialchars(json_encode(html_entity_decode($customer_name, ENT_QUOTES)), ENT_QUOTES) ?>)">
                                                    <i class="bi bi-person-dash"></i>
                                                </button>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <?php if ($group['customer_count'] > 10): ?>
                        <div class="text-center mt-3">
                            <a href="<?= getUrl('customers/group_members') ?>?id=<?= $group_id ?>" class="btn btn-sm btn-outline-primary">
                                <i class="bi bi-list-ul"></i> <?= htmlspecialchars(t('View All')) ?> <?= $group['customer_count'] ?> <?= t('Members') ?>
                            </a>
                        </div>
                        <?php endif; ?>
                    <?php else: ?>
                        <div class="text-center py-4">
                            <i class="bi bi-people" style="font-size: 3rem; color: #6c757d;"></i>
                            <h5 class="mt-3 text-muted"><?= t('No Members in Group') ?></h5>
                            <p class="text-muted">
                                <?php if ($group['group_type'] === 'dynamic'): ?>
                                    <?= t('No customers match the current group rules.') ?>
                                <?php else: ?>
                                    <?= t('This group doesn\'t have any members yet.') ?>
                                <?php endif; ?>
                            </p>
                            <a href="<?= getUrl('customers/group_members') ?>?id=<?= $group_id ?>" class="btn btn-primary">
                                <i class="bi bi-person-plus"></i> <?= htmlspecialchars(t('Add Members')) ?>
                            </a>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- System Information -->
            <div class="card">
                <div class="card-header bg-dark text-white">
                    <h6 class="mb-0"><i class="bi bi-clock-history"></i> <?= htmlspecialchars(t('System Information')) ?></h6>
                </div>
                <div class="card-body">
                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label class="form-label text-muted small mb-1"><?= t('Created By') ?></label>
                            <p class="mb-0 fw-semibold"><?= caseFormat($group['created_by_name']) ?></p>
                        </div>
                        <div class="col-md-6 mb-3">
                            <label class="form-label text-muted small mb-1"><?= t('Created Date') ?></label>
                            <p class="mb-0 fw-semibold"><?= date('M d, Y \a\t h:i A', strtotime($group['created_at'])) ?></p>
                        </div>
                        <?php if (!empty($group['updated_at'])): ?>
                        <div class="col-md-6 mb-3">
                            <label class="form-label text-muted small mb-1"><?= t('Last Updated By') ?></label>
                            <p class="mb-0 fw-semibold"><?= caseFormat($group['updated_by_name']) ?></p>
                        </div>
                        <div class="col-md-6 mb-3">
                            <label class="form-label text-muted small mb-1"><?= t('Last Updated') ?></label>
                            <p class="mb-0 fw-semibold"><?= date('M d, Y \a\t h:i A', strtotime($group['updated_at'])) ?></p>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
const GROUP_URLS = {
    refresh:   <?= json_encode(buildUrl('api/refresh_dynamic_group.php')) ?>,
    exportCsv: <?= json_encode(buildUrl('api/export_group_members.php')) ?>,
    remove:    <?= json_encode(buildUrl('api/remove_group_member.php')) ?>,
    del:       <?= json_encode(buildUrl('api/delete_customer_group.php')) ?>
};

function refreshDynamicGroup(groupId) {
    Swal.fire({
        title: <?= tj('Refresh Members?') ?>,
        text: <?= tj('This will refresh the group members based on current rules. Continue?') ?>,
        icon: 'question',
        showCancelButton: true,
        confirmButtonColor: '#0d6efd',
        cancelButtonColor: '#6c757d',
        confirmButtonText: <?= tj('Yes, refresh!') ?>,
        cancelButtonText: <?= tj('Cancel') ?>
    }).then((result) => {
        if (result.isConfirmed) {
            $.ajax({
                url: GROUP_URLS.refresh,
                type: 'POST',
                data: { group_id: groupId },
                dataType: 'json',
                success: function(response) {
                    if (response.success) {
                        Swal.fire({
                            icon: 'success',
                            title: response.message,
                            confirmButtonText: <?= tj('OK') ?>,
                            confirmButtonColor: '#0d6efd'
                        }).then(() => { location.reload(); });
                    } else {
                        Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: <?= tj('Error refreshing group:') ?> + ' ' + response.message });
                    }
                },
                error: function() {
                    Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: <?= tj('Error refreshing group. Please try again.') ?> });
                }
            });
        }
    });
}

function exportGroupMembers(groupId) {
    // Trigger export
    window.location.href = GROUP_URLS.exportCsv + '?group_id=' + encodeURIComponent(groupId);
}

function removeMember(groupId, customerId, customerName) {
    Swal.fire({
        title: <?= tj('Remove Member?') ?>,
        text: <?= tj('Remove {0} from this group?') ?>.replace('{0}', customerName),
        icon: 'warning',
        showCancelButton: true,
        confirmButtonColor: '#dc3545',
        cancelButtonColor: '#6c757d',
        confirmButtonText: <?= tj('Yes, remove!') ?>,
        cancelButtonText: <?= tj('Cancel') ?>
    }).then((result) => {
        if (result.isConfirmed) {
            $.ajax({
                url: GROUP_URLS.remove,
                type: 'POST',
                data: { 
                    group_id: groupId,
                    customer_id: customerId
                },
                dataType: 'json',
                success: function(response) {
                    if (response.success) {
                        Swal.fire({
                            icon: 'success',
                            title: response.message,
                            confirmButtonText: <?= tj('OK') ?>,
                            confirmButtonColor: '#0d6efd'
                        }).then(() => { location.reload(); });
                    } else {
                        Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: <?= tj('Error removing member:') ?> + ' ' + response.message });
                    }
                },
                error: function() {
                    Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: <?= tj('Error removing member. Please try again.') ?> });
                }
            });
        }
    });
}

function confirmDelete(groupId) {
    Swal.fire({
        title: <?= tj('Delete Group?') ?>,
        text: <?= tj('Are you sure you want to delete this customer group?') ?>,
        icon: 'warning',
        showCancelButton: true,
        confirmButtonColor: '#dc3545',
        cancelButtonColor: '#6c757d',
        confirmButtonText: <?= tj('Yes, delete it!') ?>,
        cancelButtonText: <?= tj('No, keep it') ?>
    }).then((result) => {
        if (result.isConfirmed) {
            $.ajax({
                url: GROUP_URLS.del,
                method: 'POST',
                data: { group_id: groupId },
                dataType: 'json',
                success: function(response) {
                    if (response.success) {
                        Swal.fire({
                            icon: 'success',
                            title: <?= tj('Group Deleted!') ?>,
                            confirmButtonText: <?= tj('OK') ?>,
                            confirmButtonColor: '#0d6efd'
                        }).then(() => { window.location.href = '<?= getUrl('customers/groups') ?>'; });
                    } else {
                        Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: <?= tj('Error deleting group:') ?> + ' ' + response.message });
                    }
                },
                error: function() {
                    Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: <?= tj('Error deleting group. Please try again.') ?> });
                }
            });
        }
    });
}
</script>

<style>
.card {
    box-shadow: 0 0.125rem 0.25rem rgba(0, 0, 0, 0.075);
    border: 1px solid rgba(0, 0, 0, 0.125);
}

.card-header {
    border-bottom: 1px solid rgba(0, 0, 0, 0.125);
}

.table-sm td, .table-sm th {
    padding: 0.75rem;
    vertical-align: middle;
}

.badge {
    font-size: 0.75em;
}

.group-color {
    border: 2px solid #dee2e6;
}

.progress {
    background-color: #e9ecef;
}

.btn-group-sm .btn {
    padding: 0.25rem 0.5rem;
}

/* Responsive adjustments */
@media (max-width: 768px) {
    .d-flex.justify-content-between.align-items-center {
        flex-direction: column;
        gap: 1rem;
    }
    
    .d-flex.justify-content-between.align-items-center > div:last-child {
        align-self: stretch;
    }
}

<style>
.custom-stat-card {
    background-color: #d1e7dd !important;
    border-color: #badbcc !important;
}

.custom-stat-card h4, 
.custom-stat-card p, 
.custom-stat-card i {
    color: black !important;
    text-shadow: 1px 1px 3px rgba(255, 255, 255, 0.8);
}

.custom-code {
    color: #0f5132 !important;
    background-color: #d1e7dd !important;
    padding: 2px 4px;
    border-radius: 4px;
}

.table thead th {
    background-color: #f8f9fa !important;
}
</style>
</style>

<?php
// Include the footer
require_once FOOTER_FILE;

// Flush the buffer
ob_end_flush();
?>