<?php
require_once __DIR__ . '/../../core/i18n_boot.php'; // t() safety net (see core/i18n_boot.php)
/**
 * app/superadmin/tenant_view.php — one tenant's detail and lifecycle actions.
 *
 * Shows only what the control database holds about the account: identity,
 * routing, status and history. It never connects to the tenant's own database,
 * so none of that company's business data can be displayed here — and the
 * tenant's database password is never even selected (see getTenant()).
 */
require_once __DIR__ . '/../../core/tenant_admin.php';
require_once __DIR__ . '/../../core/tenant_lifecycle_policy.php';
require_once __DIR__ . '/../../core/superadmin_ui.php';
require_once __DIR__ . '/../../core/plans.php';
require_once __DIR__ . '/../../helpers.php';

requireSuperadmin();

$me = currentSuperadmin();
$id = (int)($_GET['id'] ?? 0);

// Navigation context — set by dashboard arrow links and notification bell links
$fromCtx    = $_GET['from']      ?? '';    // 'dashboard' | 'notif' | ''
$fromCat    = $_GET['from_cat']  ?? '';    // dashboard category key, e.g. 'in_grace'
$notifType  = $_GET['notif_type'] ?? '';   // notification type, e.g. 'trial_grace_started'

// Derive tab to auto-open and back-button destination from context
$openTab = 'overview';
$billingCategories = ['billing_overdue', 'billing_due_soon', 'subscription_grace_started', 'subscription_expired'];
if (in_array($fromCat, $billingCategories, true) || in_array($notifType, $billingCategories, true)) {
    $openTab = 'billing';
}
$hasContext = in_array($fromCtx, ['dashboard', 'notif'], true);
$backUrl   = $hasContext ? saUrl('dashboard') : saUrl('tenants');
$backLabel = $hasContext ? t('Back to Dashboard') : t('Back to tenants');

$tenant = null;
$log    = [];
$error  = null;

$features      = [];
$featuresSetup = false;   // true = tables not created on this host yet

$plans        = [];
$plansSetup   = false;
$currentPlan  = null;     // the plan matching this tenant's tenants.plan key, if any

$migrationHealth = ['total' => 0, 'failed' => 0, 'last_failure' => null];

$paymentHistory = [];

try {
    $tenant = $id > 0 ? getTenant($id) : null;
    if ($tenant) {
        $log = tenantAdminLog($id, 50);
        $migrationHealth = tenantMigrationHealth($id);
        // Open alerts from the BJP invoice bridge for this tenant (table may not exist yet).
        try {
            $baSt = getControlPdo()->prepare("SELECT id, invoice_ref, kind, message, created_at FROM vendor_bridge_alerts
                                               WHERE tenant_id = ? AND resolved_at IS NULL ORDER BY created_at DESC LIMIT 20");
            $baSt->execute([$id]);
            $bridgeAlerts = $baSt->fetchAll();
        } catch (Throwable $_e) { $bridgeAlerts = []; }
        // Payment history — best-effort; table may not exist on older installs
        try {
            $phStmt = getControlPdo()->prepare("
                SELECT tp.*, sa.email AS recorded_by_email
                  FROM tenant_payments tp
                  LEFT JOIN superadmins sa ON sa.id = tp.recorded_by
                 WHERE tp.tenant_id = ?
                 ORDER BY tp.recorded_at DESC
                 LIMIT 20
            ");
            $phStmt->execute([$id]);
            $paymentHistory = $phStmt->fetchAll();
        } catch (Throwable $_e) { /* table not yet created — show empty */ }
    }
} catch (Throwable $e) {
    error_log('superadmin tenant_view: ' . $e->getMessage());
    $error = t('The tenant registry could not be read.');
}

// Free-trial control: only for a company with no recorded payment (setTenantTrial()
// refuses the rest too). Its current start date pre-fills the form.
$__hasPayments = !empty($paymentHistory);
$__trialStart  = null;
if ($tenant) {
    try {
        if (controlColumnExists('tenants', 'trial_starts_at')) {
            $ts = getControlPdo()->prepare("SELECT trial_starts_at FROM tenants WHERE id = ?");
            $ts->execute([(int)$tenant['id']]);
            $tenant['trial_starts_at'] = $ts->fetchColumn() ?: null;
        }
    } catch (Throwable $_e) {}
    $__trialStart = tenantTrialStartsAt($tenant);
}

// Entitlements are read SEPARATELY and never inside the block above. They were,
// and it was wrong: on a host where scripts/setup_control_db.php had not been
// re-run since Phase 11, the missing `features` table threw, and this whole page
// — identity, lifecycle, Suspend/Activate/Delete, history — collapsed into
// "The tenant registry could not be read." A module panel that cannot load must
// cost the operator the module panel, nothing else.
if ($tenant && $tenant['status'] !== 'deleted') {
    try {
        if (featureTablesReady()) {
            $features = tenantFeatureMatrix($id);
        } else {
            $featuresSetup = true;
        }
    } catch (Throwable $e) {
        error_log('superadmin tenant_view (features): ' . $e->getMessage());
        $featuresSetup = true;
    }

    try {
        if (planTablesReady()) {
            // active only (a retired plan cannot be re-applied) and never the
            // reserved 'blank' plan — that one exists only for self-
            // registration's provisioning switch, never for an operator to
            // pick by hand (tenant_module_control_plan.md §5.1).
            $plans = array_values(array_filter(listPlans(true), fn($p) => $p['plan_key'] !== 'blank'));
            // A paid downgrade whose date has come applies before the page shows the plan.
            if (planApplyDueScheduled($id) > 0) $tenant = getTenant($id) ?? $tenant;
            if (controlColumnExists('tenants', 'scheduled_plan_key')) {
                $sch = getControlPdo()->prepare("SELECT scheduled_plan_key, scheduled_plan_at FROM tenants WHERE id = ?");
                $sch->execute([$id]);
                $sch = $sch->fetch(PDO::FETCH_ASSOC) ?: [];
                if (!empty($sch['scheduled_plan_key'])) {
                    $sp = getPlanByKey((string)$sch['scheduled_plan_key']);
                    $scheduledPlan = ['name' => $sp ? $sp['name'] : $sch['scheduled_plan_key'], 'at' => $sch['scheduled_plan_at']];
                }
            }
            $addonGrants = planAddonGrants($id);
            if (!empty($tenant['plan'])) {
                $currentPlan = getPlanByKey((string)$tenant['plan']);
            }
        } else {
            $plansSetup = true;
        }
    } catch (Throwable $e) {
        error_log('superadmin tenant_view (plans): ' . $e->getMessage());
        $plansSetup = true;
    }
}

function svBadge(string $status): string
{
    $map = [
        'active'    => ['#0d6efd', '#fff'],
        'trial'     => ['#cfe2ff', '#084298'],
        'suspended' => ['#6c757d', '#fff'],
        'deleted'   => ['#dc3545', '#fff'],
    ];
    [$bg, $fg] = $map[$status] ?? ['#e9ecef', '#495057'];
    return '<span class="badge" style="background:' . $bg . ';color:' . $fg . '">'
         . htmlspecialchars(ucfirst($status), ENT_QUOTES, 'UTF-8') . '</span>';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<link rel="icon" type="image/png" href="<?= saUrl('assets/images/favicon.png') ?>">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex,nofollow">
<title><?= $tenant ? safe_output($tenant['company_name'], '') : t('Tenant') ?> | <?= t('Platform Administration') ?></title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<style>
    body { background: #fff; font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; }
    .feature-row { background: #e7f0ff; border: 1px solid #b6ccfe; }
    .feature-row .form-check-input:disabled { opacity: .45; }
    .detail-card { border: 1px solid #b6ccfe; border-radius: 8px; }
    .detail-card .card-header { background: #e7f0ff; border-bottom: 1px solid #b6ccfe; font-weight: 600; }
    dt { font-weight: 500; color: #6c757d; font-size: .875rem; }
    dd { margin-bottom: .75rem; }
</style>
</head>
<body>

<?php renderSuperadminHeader('tenants', $me); ?>

<div class="container-fluid p-3">
    <div class="d-flex align-items-center gap-2 mb-3">
        <a href="<?= $backUrl ?>" class="btn btn-sm btn-outline-primary"><i class="bi bi-arrow-left me-1"></i><?= htmlspecialchars($backLabel) ?></a>
        <h5 class="mb-0 fw-bold text-muted"><?= t('Tenant details') ?></h5>
    </div>

<?php if ($error): ?>
    <div class="alert alert-danger"><i class="bi bi-exclamation-triangle me-1"></i><?= safe_output($error, '') ?></div>
<?php elseif (!$tenant): ?>
    <div class="text-center text-muted py-5">
        <i class="bi bi-question-circle fs-1 d-block mb-2"></i>
        <?= t('No such tenant.') ?>
        <div class="mt-3"><a href="<?= saUrl('tenants') ?>" class="btn btn-sm btn-primary"><?= t('Back to tenants') ?></a></div>
    </div>
<?php else: ?>

<?php
// Contextual "Action Required" banner — shown when arriving from dashboard or notification bell
if ($hasContext ?? false):
    $bannerIcon  = 'bi-bell-fill';
    $bannerClass = 'alert-warning';
    $bannerTitle = t('Action Required');
    $bannerBody  = '';
    $contextKey  = $fromCat ?: $notifType;
    switch ($contextKey) {
        case 'trial_grace_started':
        case 'in_grace':
            $bannerIcon  = 'bi-hourglass-split';
            $bannerClass = 'alert-warning';
            $bannerTitle = 'Trial grace period active';
            $bannerBody  = 'This tenant\'s free trial has ended. A ' . tenantGraceDaysFor($tenant) . t('-day grace period is in progress. Review the Billing tab to record a payment or take action.');
            break;
        case 'subscription_grace_started':
            $bannerIcon  = 'bi-hourglass';
            $bannerClass = 'alert-warning';
            $bannerTitle = 'Subscription grace period active';
            $bannerBody  = 'This tenant\'s subscription has expired. A ' . tenantGraceDaysFor($tenant) . t('-day grace period is in progress. Review the Billing tab to record a payment or contact the tenant.');
            break;
        case 'trial_expired':
            $bannerIcon  = 'bi-hourglass-bottom';
            $bannerClass = 'alert-danger';
            $bannerTitle = 'Trial expired — tenant suspended';
            $bannerBody  = 'This tenant\'s free trial expired and was automatically suspended after the grace period. Record a payment to reactivate.';
            break;
        case 'subscription_expired':
            $bannerIcon  = 'bi-credit-card-2-front';
            $bannerClass = 'alert-danger';
            $bannerTitle = 'Subscription expired — tenant suspended';
            $bannerBody  = 'This tenant\'s subscription expired and was automatically suspended after the grace period. Record a payment to reactivate.';
            break;
        case 'first_login':
        case 'first_product':
        case 'first_sale':
            $bannerIcon  = 'bi-stars';
            $bannerClass = 'alert-success';
            $bannerTitle = ['first_login' => t('First sign-in'), 'first_product' => 'First product added', 'first_sale' => 'First sale made'][$notifType];
            $bannerBody  = t('This company is getting started. The Users and Activity tabs show who is using it.');
            break;
        case 'inactive':
            $bannerIcon  = 'bi-moon';
            $bannerClass = 'alert-secondary';
            $bannerTitle = t('No recent activity');
            $bannerBody  = 'Nobody from this company has used the web or the app for a while. Consider reaching out.';
            break;
        case 'billing_overdue':
        case 'billing_due_soon':
            $bannerIcon  = 'bi-receipt';
            $bannerClass = 'alert-info';
            $bannerTitle = 'Billing attention needed';
            $bannerBody  = t('Review the Billing tab below for the outstanding subscription details.');
            break;
        default:
            $bannerIcon  = 'bi-bell-fill';
            $bannerClass = 'alert-warning';
            $bannerTitle = t('Attention required');
            $bannerBody  = t('You were directed here because this tenant requires your attention.');
    }
?>
    <div class="alert <?= $bannerClass ?> d-flex align-items-start gap-2 py-2 px-3 mb-3 rounded-3 border-0 shadow-sm" role="alert">
        <i class="bi <?= $bannerIcon ?> fs-5 mt-1 flex-shrink-0"></i>
        <div>
            <strong><?= $bannerTitle ?></strong>
            <?php if ($bannerBody): ?> — <?= $bannerBody ?><?php endif; ?>
        </div>
    </div>
<?php endif; ?>

    <ul class="nav nav-tabs mb-3" id="tenantTabs" role="tablist">
        <li class="nav-item" role="presentation">
            <button class="nav-link active" id="tab-btn-overview" data-bs-toggle="tab" data-bs-target="#tab-overview" type="button" role="tab">
                <i class="bi bi-building me-1"></i> <?= t('Overview') ?>
            </button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link" id="tab-btn-modules" data-bs-toggle="tab" data-bs-target="#tab-modules" type="button" role="tab">
                <i class="bi bi-grid me-1"></i> <?= t('Modules & Access') ?>
            </button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link" id="tab-btn-usage" data-bs-toggle="tab" data-bs-target="#tab-usage" type="button" role="tab">
                <i class="bi bi-graph-up me-1"></i> <?= t('Usage & Analytics') ?>
            </button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link" id="tab-btn-activity" data-bs-toggle="tab" data-bs-target="#tab-activity" type="button" role="tab">
                <i class="bi bi-clock-history me-1"></i> <?= t('Activity Log') ?>
            </button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link" id="tab-btn-billing" data-bs-toggle="tab" data-bs-target="#tab-billing" type="button" role="tab">
                <i class="bi bi-receipt me-1"></i> <?= t('Billing') ?>
            </button>
        </li>
    </ul>

    <div class="tab-content" id="tenantTabsContent">
    <div class="tab-pane fade show active" id="tab-overview" role="tabpanel">
    <div class="row g-3">
        <div class="col-lg-7">
            <div class="card detail-card">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <span><i class="bi bi-building text-primary me-1"></i><?= safe_output($tenant['company_name'], '') ?></span>
                    <?= svBadge((string)$tenant['status']) ?>
                </div>
                <div class="card-body">
                    <dl class="row mb-0">
                        <div class="col-sm-6">
                            <dt><?= t('Web address') ?></dt>
                            <dd><code><?= safe_output($tenant['subdomain'], '') ?></code></dd>
                            <dt><?= t('Owner') ?></dt>
                            <dd>
                                <?php
                                $ownerName = trim(($tenant['owner_first_name'] ?? '') . ' ' . ($tenant['owner_last_name'] ?? ''));
                                echo $ownerName !== '' ? htmlspecialchars($ownerName, ENT_QUOTES, 'UTF-8') . '<br>' : '';
                                ?>
                                <small><?= safe_output($tenant['owner_email'], '—') ?></small>
                                <?php if (!empty($tenant['owner_phone'])): ?>
                                <br><small class="text-muted"><i class="bi bi-telephone me-1"></i><?= safe_output($tenant['owner_phone'], '') ?></small>
                                <?php endif; ?>
                            </dd>
                            <dt><?= t('Plan') ?></dt>
                            <dd><?= safe_output($tenant['plan'] ?? '', '—') ?></dd>
                            <?php if (!empty($tenant['country']) || !empty($tenant['industry']) || !empty($tenant['company_size'])): ?>
                            <dt><?= t('Classification') ?></dt>
                            <dd>
                                <?= safe_output($tenant['country'] ?? '', '') ?>
                                <?php if (!empty($tenant['industry'])): ?> · <?= safe_output($tenant['industry'], '') ?><?php endif; ?>
                                <?php if (!empty($tenant['company_size'])): ?> · <?= safe_output($tenant['company_size'], '') ?> staff<?php endif; ?>
                            </dd>
                            <?php endif; ?>
                        </div>
                        <div class="col-sm-6">
                            <dt><?= t('Database') ?></dt>
                            <dd><code><?= safe_output($tenant['db_name'], '—') ?></code></dd>
                            <dt><?= t('Database user') ?></dt>
                            <dd><code><?= safe_output($tenant['db_username'], '—') ?></code></dd>
                            <dt><?= t('Host') ?></dt>
                            <dd><?= safe_output($tenant['db_host'], '—') ?></dd>
                            <dt><?= t('Last Active') ?></dt>
                            <dd>
                            <?php if (!empty($tenant['last_active_at'])):
                                $daysAgo = (int)floor((time() - strtotime($tenant['last_active_at'])) / 86400);
                                $color = $daysAgo <= 7 ? 'success' : ($daysAgo <= 30 ? 'warning' : 'danger');
                            ?>
                                <span class="badge bg-<?= $color ?>-subtle text-<?= $color ?>"><?= $daysAgo ?><?= t('d ago') ?></span>
                            <?php else: ?>
                                <span class="text-muted"><?= t('Never') ?></span>
                            <?php endif; ?>
                            </dd>
                        </div>
                        <div class="col-sm-4">
                            <dt><?= t('Registered') ?></dt>
                            <dd><?= safe_output($tenant['created_at'], '—') ?></dd>
                        </div>
                        <div class="col-sm-4">
                            <dt><?= t('Activated') ?></dt>
                            <dd><?= safe_output($tenant['activated_at'] ?? '', '—') ?></dd>
                        </div>
                        <div class="col-sm-4">
                            <dt><?= t('Suspended') ?></dt>
                            <dd><?= safe_output($tenant['suspended_at'] ?? '', '—') ?></dd>
                        </div>
                        <?php if ($tenant['status'] === 'trial' && !empty($tenant['trial_ends_at'])):
                            $daysLeft = (int)floor((strtotime($tenant['trial_ends_at']) - time()) / 86400);
                            if ($daysLeft < 0)       { $expiryColor = 'danger';  $expiryLabel = 'EXPIRED ' . abs($daysLeft) . 'd ago'; }
                            elseif ($daysLeft === 0)  { $expiryColor = 'danger';  $expiryLabel = 'Ends today'; }
                            elseif ($daysLeft <= 3)   { $expiryColor = 'danger';  $expiryLabel = $daysLeft . ' days remaining for testing'; }
                            elseif ($daysLeft <= 7)   { $expiryColor = 'warning'; $expiryLabel = $daysLeft . ' days remaining for testing'; }
                            elseif ($daysLeft <= 14)  { $expiryColor = 'info';    $expiryLabel = $daysLeft . ' days remaining for testing'; }
                            else                      { $expiryColor = 'success'; $expiryLabel = $daysLeft . ' days remaining'; }
                        ?>
                        <div class="col-sm-12">
                            <dt><?= t('Trial Period') ?></dt>
                            <dd>
                                <?= date('d M Y', strtotime($tenant['trial_ends_at'])) ?>
                                <span class="badge bg-<?= $expiryColor ?> ms-1"><?= $expiryLabel ?></span>
                            </dd>
                        </div>
                        <?php endif; ?>
                        <?php if (!empty($tenant['grace_until']) && in_array($tenant['status'], ['trial', 'active'], true)):
                            $graceDaysLeft = (int)floor((strtotime($tenant['grace_until']) - strtotime('today')) / 86400);
                            $graceColor = $graceDaysLeft <= 1 ? 'danger' : ($graceDaysLeft <= 3 ? 'warning' : 'warning');
                        ?>
                        <div class="col-sm-12">
                            <dt><i class="bi bi-hourglass-split text-warning me-1"></i><?= t('Grace Period') ?></dt>
                            <dd>
                                <span class="badge bg-warning text-dark">
                                    <?= $graceDaysLeft <= 0 ? t('Expires today') : $graceDaysLeft . ' day' . ($graceDaysLeft == 1 ? '' : 's') . ' remaining' ?>
                                </span>
                                <small class="text-muted ms-1"><?= t('Until') ?> <?= date('d M Y', strtotime($tenant['grace_until'])) ?></small>
                                <br><small class="text-muted">
                                    <?= $tenant['status'] === 'trial' ? t('Trial') : t('Subscription') ?> <?= t('expired — tenant still has access. Reactivate after receiving payment to avoid auto-suspension.') ?>
                                </small>
                            </dd>
                        </div>
                        <?php endif; ?>
                        <?php if ($tenant['status'] === 'active' && !empty($tenant['subscription_ends_at'])):
                            $subDaysLeft = (int)floor((strtotime($tenant['subscription_ends_at']) - time()) / 86400);
                            if ($subDaysLeft < 0)      { $subColor = 'danger';  $subLabel = 'EXPIRED ' . abs($subDaysLeft) . 'd ago'; }
                            elseif ($subDaysLeft <= 7)  { $subColor = 'warning'; $subLabel = $subDaysLeft . ' days left'; }
                            elseif ($subDaysLeft <= 30) { $subColor = 'success'; $subLabel = $subDaysLeft . ' days left'; }
                            else                        { $subColor = 'success'; $subLabel = $subDaysLeft . ' days left'; }
                        ?>
                        <div class="col-sm-12">
                            <dt><?= t('Subscription Expires') ?></dt>
                            <dd>
                                <?= date('d M Y', strtotime($tenant['subscription_ends_at'])) ?>
                                <span class="badge bg-<?= $subColor ?> ms-1"><?= $subLabel ?></span>
                                <small class="text-muted ms-1"><?= t('(from last recorded payment)') ?></small>
                            </dd>
                        </div>
                        <?php endif; ?>
                    </dl>
                </div>
            </div>
        </div>

        <div class="col-lg-5">
            <div class="card detail-card">
                <div class="card-header"><i class="bi bi-sliders text-primary me-1"></i> <?= t('Lifecycle') ?></div>
                <div class="card-body">
                <?php if ($tenant['status'] === 'deleted'): ?>
                    <p class="text-muted">
                        <i class="bi bi-slash-circle me-1"></i>
                        <?= t('This tenant has been deleted. Its database and database user were removed, so it cannot be reactivated. The record is kept so the subdomain stays claimed and the history below remains meaningful.') ?>
                    </p>
                    <?php if (strpos((string)$tenant['subdomain'], '~released~') === false): ?>
                    <hr>
                    <p class="small text-muted mb-2">
                        <i class="bi bi-link-45deg me-1"></i>
                        <strong><?= t('Release the address.') ?></strong> <code><?= safe_output($tenant['subdomain'], '') ?></code>
                        <?= t('stays claimed so old links and emails cannot hand this company\'s traffic to a different business. Release it only if you are sure nothing still points here. The history below is kept.') ?>
                    </p>
                    <button class="btn btn-outline-secondary w-100 mb-2" onclick="doReleaseSubdomain()">
                        <i class="bi bi-link-45deg me-1"></i> <?= t('Release this address') ?>
                    </button>
                    <?php endif; ?>
                    <hr>
                    <p class="small text-danger mb-2">
                        <i class="bi bi-eraser me-1"></i>
                        <strong><?= t('Remove from the registry.') ?></strong> <?= t('The database is already gone; this removes the row itself so the tenant list shows only real business. The audit log keeps what happened. The address becomes available again.') ?>
                    </p>
                    <button class="btn btn-outline-danger w-100" onclick="doPurge()">
                        <i class="bi bi-eraser me-1"></i> <?= t('Remove from registry') ?>
                    </button>
                <?php elseif ($tenant['status'] === 'archived'): ?>
                    <div class="alert alert-secondary py-2 mb-2 d-flex align-items-center gap-2">
                        <i class="bi bi-archive fs-5"></i>
                        <div><strong><?= t('Archived') ?></strong>
                            <?= !empty($tenant['suspended_at']) ? '<br><small class="text-muted">' . t('On') . ' ' . date('d M Y', strtotime($tenant['suspended_at'])) . '</small>' : '' ?>
                        </div>
                    </div>
                    <p class="small text-muted">
                        <?= t('Locked out and hidden from the tenant list, but') ?> <strong><?= t('nothing has been deleted') ?></strong> — <?= t('every byte of their data is still here. Reactivate brings them straight back.') ?>
                    </p>
                    <button class="btn btn-primary w-100 mb-2" onclick="doActivate()">
                        <i class="bi bi-play-circle me-1"></i> <?= t('Reactivate') ?>
                    </button>
                    <hr>
                    <p class="small text-danger mb-2">
                        <i class="bi bi-exclamation-triangle me-1"></i>
                        <?= t('Deleting destroys this company\'s entire database permanently. There is no undo.') ?>
                    </p>
                    <button class="btn btn-outline-danger w-100" onclick="doDelete()">
                        <i class="bi bi-trash me-1"></i> <?= t('Delete permanently') ?>
                    </button>
                <?php else: ?>
                    <?php if ($tenant['status'] === 'suspended' && ($tenant['suspension_reason'] ?? '') === 'awaiting_approval'): ?>
                        <div class="alert alert-primary py-2 mb-2 d-flex align-items-center gap-2">
                            <i class="bi bi-hourglass-split fs-5"></i>
                            <div><strong><?= t('Smart BMS — awaiting your approval') ?></strong>
                                <?= !empty($tenant['created_at']) ? '<br><small class="text-muted">' . t('Registered') . ' ' . date('d M Y H:i', strtotime($tenant['created_at'])) . '</small>' : '' ?>
                            </div>
                        </div>
                        <p class="small text-muted"><?= t('The company is fully set up but locked. Approve to open it — the free trial starts today. Decline to offer the owner Smart POS instead (they get an email link).') ?></p>
                        <button class="btn btn-primary w-100 mb-2" onclick="doApproveBms()">
                            <i class="bi bi-check-circle me-1"></i> <?= t('Approve Smart BMS') ?>
                        </button>
                        <button class="btn btn-outline-secondary w-100 mb-2" onclick="doDeclineBms()">
                            <i class="bi bi-x-circle me-1"></i> <?= t('Decline (offer Smart POS)') ?>
                        </button>
                    <?php elseif ($tenant['status'] === 'suspended' && ($tenant['suspension_reason'] ?? '') === 'approval_declined'): ?>
                        <div class="alert alert-secondary py-2 mb-2 d-flex align-items-center gap-2">
                            <i class="bi bi-x-circle fs-5"></i>
                            <div><strong><?= t('Smart BMS declined') ?></strong><br><small class="text-muted"><?= t('The owner was emailed a link to continue with Smart POS.') ?></small></div>
                        </div>
                        <button class="btn btn-outline-primary w-100 mb-2" onclick="doApproveBms()">
                            <i class="bi bi-check-circle me-1"></i> <?= t('Approve Smart BMS after all') ?>
                        </button>
                    <?php elseif ($tenant['status'] === 'suspended'): ?>
                        <p class="small text-muted"><?= t('Suspended tenants are locked out of their system, but no data has been deleted.') ?></p>
                        <?php
                        $suspReason = $tenant['suspension_reason'] ?? null;
                        if ($suspReason === 'trial_expired') {
                            $suspDate = !empty($tenant['trial_ends_at']) ? date('d M Y', strtotime($tenant['trial_ends_at'])) : null;
                            echo '<div class="alert alert-danger py-2 mb-2 d-flex align-items-center gap-2">'
                               . '<i class="bi bi-hourglass-split fs-5"></i>'
                               . '<div><strong>' . t('Trial expired') . '</strong>'
                               . ($suspDate ? '<br><small class="text-muted">' . t('Ended') . ' ' . $suspDate . '</small>' : '')
                               . '</div></div>';
                        } elseif ($suspReason === 'subscription_expired') {
                            $suspDate = !empty($tenant['subscription_ends_at']) ? date('d M Y', strtotime($tenant['subscription_ends_at'])) : null;
                            echo '<div class="alert alert-danger py-2 mb-2 d-flex align-items-center gap-2">'
                               . '<i class="bi bi-credit-card fs-5"></i>'
                               . '<div><strong>' . t('Subscription expired') . '</strong>'
                               . ($suspDate ? '<br><small class="text-muted">' . t('Ended') . ' ' . $suspDate . '</small>' : '')
                               . '</div></div>';
                        } else {
                            echo '<div class="alert alert-secondary py-2 mb-2 d-flex align-items-center gap-2">'
                               . '<i class="bi bi-hand-index fs-5"></i>'
                               . '<div><strong>' . t('Manually suspended') . '</strong>'
                               . (!empty($tenant['suspended_at']) ? '<br><small class="text-muted">' . t('On') . ' ' . date('d M Y', strtotime($tenant['suspended_at'])) . '</small>' : '')
                               . '</div></div>';
                        }
                        ?>
                        <button class="btn btn-primary w-100 mb-2" onclick="doActivate()">
                            <i class="bi bi-play-circle me-1"></i> <?= t('Reactivate') ?>
                        </button>
                    <?php else: ?>
                        <p class="small text-muted"><?= t('Suspending locks this company out immediately. No data is deleted, and no other tenant is affected.') ?></p>
                        <button class="btn btn-primary w-100 mb-2" onclick="doSuspend()">
                            <i class="bi bi-pause-circle me-1"></i> <?= t('Suspend') ?>
                        </button>
                    <?php endif; ?>
                    <?php
                    // Access clock. Shown for every running state, not just
                    // trials: on the live platform every ACTIVE tenant had no
                    // subscription_ends_at at all, so the list said "Expires —"
                    // for all of them and nothing ever asked about it.
                    if (in_array($tenant['status'], ['trial', 'active', 'suspended'], true)):
                        $exp   = tenantExpiryLabel($tenant);
                        $ends  = tenantAccessEndsAt($tenant);
                        $tone  = ['ok' => 'secondary', 'warn' => 'warning', 'danger' => 'danger', 'none' => 'warning'][$exp['tone']];
                    ?>
                    <div class="alert alert-<?= $tone ?> py-2 mb-2 d-flex align-items-center gap-2">
                        <i class="bi bi-<?= $ends === null ? 'infinity' : 'calendar-event' ?> fs-5"></i>
                        <div>
                            <?php if ($ends === null): ?>
                                <strong><?= t('No expiry date set') ?></strong>
                                <br><small><?= t('This company can use the system indefinitely, free. Set one with Extend access or on the Billing tab.') ?></small>
                            <?php else: ?>
                                <strong><?= $tenant['status'] === 'trial' ? t('Trial') : t('Subscription') ?>
                                    <?= ((int)($exp['tone'] === 'danger')) ? 'expired' : 'ends' ?></strong>
                                <?= safe_output($exp['text'], '') ?>
                                <br><small class="text-muted"><?= date('d M Y', strtotime($ends)) ?>
                                    · grace <?= (int)tenantGraceDaysFor($tenant) ?> day<?= tenantGraceDaysFor($tenant) === 1 ? '' : 's' ?>
                                    <?= ($tenant['grace_days'] ?? null) !== null ? t('(set for this tenant)') : '(platform default)' ?>
                                </small>
                            <?php endif; ?>
                        </div>
                    </div>
                    <button class="btn btn-outline-primary w-100 mb-2" onclick="doExtendAccess()">
                        <i class="bi bi-calendar-plus me-1"></i> <?= t('Extend access') ?>
                    </button>
                    <?php if (!$__hasPayments && ($tenant['status'] !== 'suspended' || in_array((string)$tenant['suspension_reason'], ['trial_expired', 'subscription_expired'], true))): ?>
                    <button class="btn btn-outline-primary w-100 mb-2" onclick="doSetTrial()" id="btnSetTrial">
                        <i class="bi bi-gift me-1"></i> <?= $tenant['status'] === 'trial' ? t('Change free trial dates') : t('Set free trial') ?>
                    </button>
                    <?php endif; ?>
                    <button class="btn btn-outline-secondary btn-sm w-100 mb-2" onclick="doSetGraceDays()">
                        <i class="bi bi-hourglass me-1"></i> <?= t('Grace period for this tenant') ?>
                    </button>
                    <?php endif; ?>
                    <hr>
                    <!-- The middle option that was missing: 'suspended' reads as
                         "we are chasing you" and stays in the working list;
                         'deleted' destroys everything. A customer who has simply
                         left needs neither. -->
                    <p class="small text-muted mb-2">
                        <i class="bi bi-archive me-1"></i>
                        <strong><?= t('Archiving') ?></strong> <?= t('closes the account and hides it from the tenant list, but keeps every byte of their data. Reversible at any time.') ?>
                    </p>
                    <button class="btn btn-outline-secondary w-100 mb-2" onclick="doArchive()">
                        <i class="bi bi-archive me-1"></i> <?= t('Archive') ?>
                    </button>
                    <hr>
                    <p class="small text-danger mb-2">
                        <i class="bi bi-exclamation-triangle me-1"></i>
                        <?= t('Deleting destroys this company\'s entire database permanently. There is no undo.') ?>
                    </p>
                    <button class="btn btn-outline-danger w-100" onclick="doDelete()">
                        <i class="bi bi-trash me-1"></i> <?= t('Delete permanently') ?>
                    </button>
                <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="col-12">
            <div class="card detail-card">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <span><i class="bi bi-person-lines-fill text-primary me-1"></i> <?= t('Company Profile') ?></span>
                    <div class="d-flex align-items-center gap-2" id="pf-relay-wrapper" style="display:none!important">
                        <small class="text-muted"><?= t('Platform Email Relay') ?></small>
                        <div class="form-check form-switch mb-0">
                            <input class="form-check-input" type="checkbox" id="pf-relay-toggle"
                                   style="width:2.5rem;height:1.4rem;cursor:pointer"
                                   title="<?= htmlspecialchars(t('When ON, this tenant\'s emails go through the platform relay (no SMTP setup needed). Turn OFF to let them configure their own SMTP.')) ?>">
                        </div>
                        <span id="pf-relay-badge" class="badge bg-secondary" style="font-size:.75rem">—</span>
                    </div>
                </div>
                <div class="card-body">
                    <div id="profileLoading" class="text-muted small">
                        <span class="spinner-border spinner-border-sm me-1"></span> <?= t('Loading') ?>&hellip;
                    </div>
                    <dl class="row mb-0 d-none" id="profileData">
                        <div class="col-sm-6 col-md-4">
                            <dt><?= t('Phone Number') ?></dt>
                            <dd id="pf-phone">—</dd>
                            <dt><?= t('Email Address') ?></dt>
                            <dd id="pf-email">—</dd>
                        </div>
                        <div class="col-sm-6 col-md-4">
                            <dt><?= t('Address') ?></dt>
                            <dd id="pf-address" style="white-space:pre-line">—</dd>
                            <dt><?= t('Website') ?></dt>
                            <dd id="pf-website">—</dd>
                        </div>
                        <div class="col-sm-6 col-md-4">
                            <dt>TIN</dt>
                            <dd id="pf-tin">—</dd>
                            <dt>VRN</dt>
                            <dd id="pf-vrn">—</dd>
                        </div>
                    </dl>
                </div>
            </div>
        </div>

        <?php if ($tenant['status'] !== 'deleted' && $plansSetup): ?>
        <div class="col-12">
            <div class="card detail-card">
                <div class="card-header"><i class="bi bi-box-seam text-primary me-1"></i> <?= t('Plan') ?></div>
                <div class="card-body">
                    <p class="mb-2"><?= t('Plan management is not set up on this server yet.') ?></p>
                    <p class="text-muted small mb-0"><?= t('Run this once on this host, then reload:') ?></p>
                    <pre class="mt-2 mb-0 p-2 rounded" style="background:#e7f0ff;border:1px solid #b6ccfe"><code><?= t('php scripts/setup_control_db.php') ?></code></pre>
                </div>
            </div>
        </div>
        <?php elseif ($tenant['status'] !== 'deleted'): ?>
        <div class="col-12">
            <div class="card detail-card">
                <div class="card-header"><i class="bi bi-box-seam text-primary me-1"></i> <?= t('Plan') ?></div>
                <div class="card-body">
                    <p class="small mb-3">
                        <?= t('Current:') ?> <strong><?= $currentPlan ? safe_output($currentPlan['name'], '') : safe_output($tenant['plan'] ?? '', t('No plan assigned')) ?></strong>
                        <?php if (!empty($tenant['plan']) && !$currentPlan): ?>
                            <span class="text-muted">(<?= safe_output($tenant['plan'], '') ?> — <?= t('no longer exists or was set outside a plan)') ?></span>
                        <?php endif; ?>
                    </p>
                    <?php if (!empty($scheduledPlan)): ?>
                    <p class="small mb-2"><i class="bi bi-calendar-event text-primary me-1"></i>
                        <?= t('Paid change to') ?> <strong><?= safe_output($scheduledPlan['name'], '') ?></strong> on
                        <strong><?= safe_output(date('d M Y', strtotime((string)$scheduledPlan['at'])), '') ?></strong>
                        <span class="text-muted"><?= t('(end of the period already paid). Applying a plan below cancels it.') ?></span></p>
                    <?php endif; ?>
                    <?php if (!empty($addonGrants)): ?>
                    <p class="small mb-1 fw-semibold"><?= t('Extras bought') ?></p>
                    <ul class="small mb-3 ps-3">
                        <?php foreach ($addonGrants as $g): ?>
                        <li>+<?= (int)$g['units'] ?> <?= $g['quota'] === 'max_shops' ? 'shop(s)' : 'user(s)' ?>,
                            <?= safe_output(date('d M Y', strtotime((string)$g['starts_at'])), '') ?> – <?= safe_output(date('d M Y', strtotime((string)$g['ends_at'])), '') ?>
                            <span class="text-muted">(<?= safe_output($g['source_ref'] ?? '', '—') ?>)</span></li>
                        <?php endforeach; ?>
                    </ul>
                    <?php endif; ?>
                    <?php if (!$plans): ?>
                        <p class="text-muted small mb-0"><?= t('No plans created yet') ?> — <a href="<?= saUrl('plans') ?>"><?= t('create one') ?></a> <?= t('to apply it here.') ?></p>
                    <?php else: ?>
                    <div class="d-flex gap-2 flex-wrap align-items-end">
                        <select class="form-select form-select-sm w-auto" id="f-apply-plan">
                            <?php foreach ($plans as $p): ?>
                            <option value="<?= (int)$p['id'] ?>" data-key="<?= htmlspecialchars((string)($p['plan_key'] ?? ''), ENT_QUOTES) ?>" <?= $currentPlan && (int)$currentPlan['id'] === (int)$p['id'] ? 'selected' : '' ?>>
                                <?= safe_output($p['name'], '') ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                        <button class="btn btn-sm btn-primary" onclick="applyPlan()" id="btnApplyPlan">
                            <i class="bi bi-check2-circle me-1"></i> <?= t('Apply now') ?>
                        </button>
                        <button class="btn btn-sm btn-outline-primary" onclick="schedulePlan()" id="btnSchedulePlan">
                            <i class="bi bi-calendar-event me-1"></i> <?= t('Schedule for end of period') ?>
                        </button>
                    </div>
                    <div class="form-text">
                        <b><?= t('Apply now') ?></b> <?= t('sets modules and quotas immediately.') ?>
                        <b><?= t('Schedule') ?></b> <?= t('queues the plan to apply automatically at the end of the current period.') ?>
                    </div>
                    <?php if (!empty($scheduledPlan)): ?>
                    <div class="mt-2 d-flex align-items-center gap-2">
                        <span class="badge bg-info text-dark"><i class="bi bi-calendar-event me-1"></i><?= t('Scheduled:') ?> <?= safe_output($scheduledPlan['name'], '') ?> on <?= safe_output(date('d M Y', strtotime((string)$scheduledPlan['at'])), '') ?></span>
                        <button class="btn btn-sm btn-outline-danger" onclick="clearScheduledPlan()" id="btnClearSchedule">
                            <i class="bi bi-x-circle me-1"></i> <?= t('Cancel scheduled change') ?>
                        </button>
                    </div>
                    <?php endif; ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <!-- P5 — Operator Notes ------------------------------------------------ -->
        <div class="col-12">
            <div class="card detail-card">
                <div class="card-header"><i class="bi bi-journal-text text-primary me-1"></i> <?= t('Operator Notes') ?></div>
                <div class="card-body">
                    <form id="notesForm">
                        <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                        <input type="hidden" name="tenant_id" value="<?= $id ?>">
                        <div class="mb-2">
                            <textarea class="form-control form-control-sm font-monospace"
                                      name="notes" id="f-notes" rows="4" maxlength="1000"
                                      placeholder="<?= htmlspecialchars(t('Internal notes visible to all operators…')) ?>"><?= htmlspecialchars($tenant['notes'] ?? '', ENT_QUOTES) ?></textarea>
                            <div class="form-text d-flex justify-content-between">
                                <span>
                                <?php if (!empty($tenant['notes_updated_at'])): ?>
                                    <?= t('Last updated') ?>
                                    <?php
                                    // Resolve updater email from the control DB (best-effort)
                                    $notesUpdaterEmail = '';
                                    if (!empty($tenant['notes_updated_by'])) {
                                        try {
                                            $ctrl = getControlPdo();
                                            $ns = $ctrl->prepare("SELECT email FROM superadmins WHERE id = ? LIMIT 1");
                                            $ns->execute([$tenant['notes_updated_by']]);
                                            $notesUpdaterEmail = (string)($ns->fetchColumn() ?: '');
                                        } catch (Throwable $__e) { /* non-fatal */ }
                                    }
                                    ?>
                                    <?= htmlspecialchars($notesUpdaterEmail ? 'by ' . $notesUpdaterEmail . ' on ' : 'on ', ENT_QUOTES) ?>
                                    <?= date('d M Y H:i', strtotime($tenant['notes_updated_at'])) ?>
                                <?php else: ?>
                                    <?= t('No notes yet.') ?>
                                <?php endif; ?>
                                </span>
                                <span id="notes-char-count" class="text-muted"></span>
                            </div>
                        </div>
                        <button type="submit" class="btn btn-sm btn-primary" id="btnSaveNotes">
                            <i class="bi bi-check2-circle me-1"></i> <?= t('Save Notes') ?>
                        </button>
                    </form>
                </div>
            </div>
        </div>
        <!-- /P5 -->
    </div>
    </div>

    <div class="tab-pane fade" id="tab-modules" role="tabpanel">
    <div class="row g-3">
        <?php if ($featuresSetup): ?>
        <div class="col-12">
            <div class="card detail-card">
                <div class="card-header"><i class="bi bi-grid text-primary me-1"></i> <?= t('Modules') ?></div>
                <div class="card-body">
                    <p class="mb-2"><?= t('Module control is not set up on this server yet.') ?></p>
                    <p class="text-muted small mb-0">
                        <?= t('The control database is created by an operator step, never by a deploy migration, so its new tables do not appear on their own. Run this once on this host and reload:') ?>
                    </p>
                    <pre class="mt-2 mb-0 p-2 rounded" style="background:#e7f0ff;border:1px solid #b6ccfe"><code><?= t('php scripts/setup_control_db.php') ?></code></pre>
                    <p class="text-muted small mt-2 mb-0">
                        <?= t('Nothing is broken in the meantime — until it is run, every tenant simply has access to every module, exactly as before.') ?>
                    </p>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <?php if ($features): ?>
        <div class="col-12">
            <div class="card detail-card">
                <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <span><i class="bi bi-grid text-primary me-1"></i> <?= t('Modules') ?></span>
                    <button class="btn btn-sm btn-primary" onclick="saveFeatures()" id="btnSaveFeatures">
                        <i class="bi bi-save me-1"></i> <?= t('Save modules') ?>
                    </button>
                </div>
                <div class="card-body">
                    <p class="text-muted small mb-3">
                        <?= t('What this company\'s subscription includes. Switching a module off hides it completely — from the menu, from direct links and from its API — for') ?>
                        <strong><?= t('every user in this company, including their own administrator') ?></strong><?= t('. Their data is never deleted; switching it back on restores access unchanged. No other tenant is affected.') ?>
                    </p>

                    <?php
                    // POS Advanced and Restaurant POS are both POS sub-features
                    // (depends_on: ['pos'] in core/feature_registry.php) — shown
                    // inside Point of Sale's own "More" dialog instead of as
                    // separate top-level rows, alongside Simple Mode. Pulled out
                    // of the main grid here so the loop below never renders them
                    // twice.
                    $posAdvancedFeature = null;
                    $restaurantPosFeature = null;
                    $mainFeatures = [];
                    foreach ($features as $f) {
                        if ($f['key'] === 'pos_advanced') { $posAdvancedFeature = $f; continue; }
                        if ($f['key'] === 'restaurant_pos') { $restaurantPosFeature = $f; continue; }
                        $mainFeatures[] = $f;
                    }
                    ?>

                    <div class="row g-2">
                    <?php foreach ($mainFeatures as $f): ?>
                        <div class="col-12 col-md-6">
                            <div class="feature-row d-flex align-items-start gap-2 p-2 rounded">
                                <div class="form-check form-switch mt-1">
                                    <input class="form-check-input feature-switch" type="checkbox"
                                           role="switch"
                                           id="f_<?= safe_output($f['key'], '') ?>"
                                           data-key="<?= safe_output($f['key'], '') ?>"
                                           <?= $f['effective'] ? 'checked' : '' ?>
                                           <?= $f['available'] ? '' : 'disabled' ?>>
                                </div>
                                <div class="flex-grow-1">
                                    <div class="d-flex align-items-start justify-content-between gap-2">
                                        <label class="form-check-label fw-semibold" for="f_<?= safe_output($f['key'], '') ?>">
                                            <?= safe_output($f['label'], '') ?>
                                        </label>
                                        <?php if ($f['key'] === 'pos'): ?>
                                        <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2" style="font-size:.72rem" onclick="openPosMoreModal()">
                                            <?= t('More') ?>
                                        </button>
                                        <?php endif; ?>
                                    </div>
                                    <div class="text-muted" style="font-size:.78rem">
                                        <?= safe_output($f['description'] ?? '', '') ?>
                                    </div>
                                    <div style="font-size:.72rem">
                                        <?php if (!$f['available']): ?>
                                            <span class="badge" style="background:#6c757d;color:#fff">
                                                <?= safe_output($f['reason'], '') ?>
                                            </span>
                                        <?php else: ?>
                                            <span class="text-muted"><?= safe_output($f['reason'], '') ?></span>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                    </div>

                    <div class="small text-muted mt-3">
                        <i class="bi bi-info-circle me-1"></i>
                        <?= t('A module marked') ?> <em><?= t('Removed platform-wide') ?></em> <?= t('cannot be switched on here — change that on the') ?> <a href="<?= saUrl('features') ?>"><?= t('Modules (platform)') ?></a> <?= t('page, which affects every tenant at once.') ?>
                    </div>
                </div>
            </div>
        </div>
        <?php endif; ?>
    </div>
    </div>

    <div class="tab-pane fade" id="tab-usage" role="tabpanel">
    <div class="row g-3">
        <?php if ($tenant['status'] !== 'deleted'): ?>
        <div class="col-12">
            <div class="card detail-card">
                <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <span><i class="bi bi-speedometer text-primary me-1"></i> <?= t('Usage & Limits') ?></span>
                    <button class="btn btn-sm btn-outline-primary" onclick="checkUsage()" id="btnCheckUsage">
                        <i class="bi bi-arrow-clockwise me-1"></i> <?= t('Check current usage') ?>
                    </button>
                </div>
                <div class="card-body">
                    <p class="text-muted small mb-3">
                        <?= t('Caps how many active staff accounts and how much uploaded storage this company may use. Leave a field blank for unlimited. "Current usage" is read on demand — it is not kept on this page automatically, and is refreshed the moment this tab is first opened.') ?>
                    </p>

                    <div class="row g-3">
                        <div class="col-sm-6">
                            <label class="form-label small fw-semibold"><?= t('Max active users') ?></label>
                            <input type="text" inputmode="numeric" class="form-control" id="f-max-users"
                                   placeholder="<?= htmlspecialchars(t('Unlimited')) ?>"
                                   value="<?= $tenant['max_users'] !== null ? (int)$tenant['max_users'] : '' ?>">
                            <div class="form-text" id="usage-users"><?= t('Current usage not checked yet.') ?></div>
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label small fw-semibold"><?= t('Max storage (MB)') ?></label>
                            <input type="text" inputmode="numeric" class="form-control" id="f-max-storage"
                                   placeholder="<?= htmlspecialchars(t('Unlimited')) ?>"
                                   value="<?= $tenant['max_storage_mb'] !== null ? (int)$tenant['max_storage_mb'] : '' ?>">
                            <div class="form-text" id="usage-storage"><?= t('Current usage not checked yet.') ?></div>
                        </div>
                    </div>

                    <button class="btn btn-primary mt-3" onclick="saveQuotas()" id="btnSaveQuotas">
                        <i class="bi bi-save me-1"></i> <?= t('Save limits') ?>
                    </button>
                </div>
            </div>
        </div>

        <div class="col-12">
            <div class="card detail-card">
                <div class="card-header"><i class="bi bi-heart-pulse text-primary me-1"></i> <?= t('Deploy / Migration Health') ?></div>
                <div class="card-body">
                    <?php if ($migrationHealth['total'] === 0): ?>
                        <p class="text-muted small mb-0"><?= t('No tenant-specific migrations recorded yet for this company.') ?></p>
                    <?php else: ?>
                        <p class="mb-2">
                            <?= (int)$migrationHealth['total'] ?> migration<?= $migrationHealth['total'] === 1 ? '' : 's' ?> <?= t('run for this tenant') ?> —
                            <?php if ($migrationHealth['failed'] > 0): ?>
                                <span class="badge" style="background:#dc3545;color:#fff"><?= (int)$migrationHealth['failed'] ?> failed</span>
                            <?php else: ?>
                                <span class="badge" style="background:#198754;color:#fff"><?= t('all succeeded') ?></span>
                            <?php endif; ?>
                        </p>
                        <?php if ($migrationHealth['last_failure']): ?>
                        <div class="alert alert-danger small mb-0">
                            <strong><?= t('Last failure:') ?></strong> <code><?= safe_output($migrationHealth['last_failure']['migration_name'], '') ?></code>
                            on <?= safe_output($migrationHealth['last_failure']['created_at'], '') ?><br>
                            <?= safe_output($migrationHealth['last_failure']['message'] ?? '', t('No detail recorded.')) ?>
                        </div>
                        <?php elseif (!empty($migrationHealth['last_resolved'])): ?>
                        <p class="text-muted small mb-0">
                            <i class="bi bi-info-circle me-1"></i>
                            <code><?= safe_output($migrationHealth['last_resolved']['migration_name'], '') ?></code>
                            <?= t('failed on') ?> <?= safe_output($migrationHealth['last_resolved']['created_at'], '') ?> <?= t('and succeeded on a later run — nothing to fix.') ?>
                        </p>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="col-12">
            <div class="card detail-card">
                <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <span><i class="bi bi-shop text-primary me-1"></i> <?= t('Shops & Records') ?></span>
                    <button class="btn btn-sm btn-outline-primary" onclick="loadOperationalSnapshot()" id="btnLoadOpSnapshot">
                        <i class="bi bi-arrow-clockwise me-1"></i> <?= t('Load') ?>
                    </button>
                </div>
                <div class="card-body">
                    <p class="text-muted small mb-3">
                        <?= t('A rough size/activity signal for this company — active shops, and total row counts in their core modules. Loaded on demand, refreshed the moment this tab is first opened; not a report, and nothing here is kept automatically.') ?>
                    </p>
                    <div id="opSnapshotEmpty" class="text-muted small"><?= t('Not loaded yet.') ?></div>
                    <div id="opSnapshotWrap" class="d-none">
                        <div class="row g-3 text-center">
                            <div class="col-6 col-md-3">
                                <div class="fs-4 fw-bold text-primary" id="opShops">0</div>
                                <div class="small text-muted"><?= t('Active shops') ?></div>
                            </div>
                            <div class="col-6 col-md-3">
                                <div class="fs-4 fw-bold" id="opProducts">0</div>
                                <div class="small text-muted"><?= t('Products') ?></div>
                            </div>
                            <div class="col-6 col-md-3">
                                <div class="fs-4 fw-bold" id="opCustomers">0</div>
                                <div class="small text-muted"><?= t('Customers') ?></div>
                            </div>
                            <div class="col-6 col-md-3">
                                <div class="fs-4 fw-bold" id="opInvoices">0</div>
                                <div class="small text-muted"><?= t('Receipts & Invoices') ?></div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="col-12">
            <div class="card detail-card">
                <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <span><i class="bi bi-people text-primary me-1"></i> <?= t('Users') ?></span>
                    <button class="btn btn-sm btn-outline-primary" onclick="loadUsers()" id="btnLoadUsers">
                        <i class="bi bi-arrow-clockwise me-1"></i> <?= t('Load users') ?>
                    </button>
                </div>
                <div class="card-body">
                    <p class="text-muted small mb-3">
                        <?= t('Read-only — who has an account in this company, their sign-in name and contact, whether they\'re active, and when they last signed in. Loaded on demand, same as Current usage above; nothing here is kept automatically. For support triage only — not a way to manage this tenant\'s staff.') ?>
                    </p>
                    <div id="usersSummary" class="d-none mb-3">
                        <div class="d-flex flex-wrap gap-2 mb-2" id="usersRoleBadges"></div>
                        <div class="small text-muted" id="usersLastActivity"></div>
                    </div>
                    <!-- Raised BEFORE a lockout, not during one: an active admin with no
                         address on file cannot use "Forgot password?" at all. -->
                    <div id="usersNoRecovery" class="alert alert-warning py-2 px-3 small d-none mb-3"></div>
                    <div id="usersEmpty" class="text-muted small"><?= t('Not loaded yet.') ?></div>
                    <div id="usersTableWrap" class="table-responsive d-none">
                        <table class="table table-sm align-middle mb-0">
                            <thead><tr><th><?= t('Name') ?></th><th><?= t('Username') ?></th><th><?= t('Email') ?></th><th><?= t('Phone') ?></th><th><?= t('Role') ?></th><th><?= t('Status') ?></th><th><?= t('Last login') ?></th><th class="text-end"><?= t('Actions') ?></th></tr></thead>
                            <tbody id="usersTableBody"></tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
        <?php endif; ?>
    </div>
    </div>

    <div class="tab-pane fade" id="tab-activity" role="tabpanel">
    <div class="row g-3">
        <div class="col-12">
            <div class="card detail-card">
                <div class="card-header"><i class="bi bi-clock-history text-primary me-1"></i> <?= t('History') ?></div>
                <div class="card-body p-0">
                    <?php if (!$log): ?>
                        <div class="p-3 text-muted small"><?= t('No lifecycle actions recorded.') ?></div>
                    <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-sm mb-0 align-middle">
                            <thead><tr><th><?= t('When') ?></th><th><?= t('Action') ?></th><th><?= t('By') ?></th><th><?= t('Detail') ?></th></tr></thead>
                            <tbody>
                            <?php foreach ($log as $l): ?>
                                <tr>
                                    <td class="text-nowrap"><?= safe_output($l['created_at'], '') ?></td>
                                    <td><code><?= safe_output($l['action'], '') ?></code></td>
                                    <td><?= safe_output($l['actor_email'] ?? '', 'system') ?></td>
                                    <td class="small"><?= safe_output($l['detail'] ?? '', '—') ?></td>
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
    </div>

    <!-- Billing tab --------------------------------------------------------- -->
    <div class="tab-pane fade" id="tab-billing" role="tabpanel">
    <?php
    $subEndsAt     = $tenant['subscription_ends_at'] ?? null;
    $subDaysLeft   = $subEndsAt ? (int)floor((strtotime($subEndsAt) - time()) / 86400) : null;
    $payStatus     = $tenant['payment_status'] ?? 'none';
    $billingCycleLabel = [
        'monthly'  => 'Monthly',
        'quarterly'=> '3 Months (Quarterly)',
        'biannual' => '6 Months (Bi-annual)',
        'annual'   => '12 Months (Annual)',
    ];
    $cycleLabel = $billingCycleLabel[$tenant['billing_cycle'] ?? ''] ?? '—';
    ?>
    <div class="row g-3">

        <!-- Subscription status card -->
        <div class="col-12">
        <div class="card detail-card">
            <div class="card-header"><i class="bi bi-shield-check text-primary me-1"></i> <?= t('Subscription Status') ?></div>
            <div class="card-body">
                <div class="row g-3 align-items-center">
                    <div class="col-sm-4">
                        <div class="small text-muted mb-1"><?= t('Subscription Ends') ?></div>
                        <?php if ($subEndsAt === null): ?>
                            <span class="badge bg-secondary"><?= t('Not set') ?></span>
                        <?php elseif ($subDaysLeft < 0): ?>
                            <span class="badge bg-danger"><?= t('EXPIRED') ?> <?= date('d M Y', strtotime($subEndsAt)) ?></span>
                        <?php elseif ($subDaysLeft <= 7): ?>
                            <span class="badge bg-warning text-dark"><?= date('d M Y', strtotime($subEndsAt)) ?> (<?= $subDaysLeft ?><?= t('d left)') ?></span>
                        <?php else: ?>
                            <span class="badge bg-success"><?= date('d M Y', strtotime($subEndsAt)) ?> (<?= $subDaysLeft ?><?= t('d left)') ?></span>
                        <?php endif; ?>
                    </div>
                    <div class="col-sm-4">
                        <div class="small text-muted mb-1"><?= t('Payment Status') ?></div>
                        <?php
                        $psMap = ['current' => 'bg-success', 'pending' => 'bg-warning text-dark', 'overdue' => 'bg-danger', 'none' => 'bg-secondary'];
                        echo '<span class="badge ' . ($psMap[$payStatus] ?? 'bg-secondary') . '">' . ucfirst($payStatus) . '</span>';
                        ?>
                    </div>
                    <div class="col-sm-4">
                        <div class="small text-muted mb-1"><?= t('Billing Cycle') ?></div>
                        <span class="fw-semibold"><?= htmlspecialchars($cycleLabel, ENT_QUOTES) ?></span>
                        <?php if ($tenant['billing_amount_tzs'] ?? 0): ?>
                        <br><small class="text-muted"><?= number_format((int)$tenant['billing_amount_tzs']) ?> TZS</small>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="mt-3">
                    <button class="btn btn-success" data-bs-toggle="modal" data-bs-target="#paymentModal">
                        <i class="bi bi-plus-circle me-1"></i> <?= t('Record Payment') ?>
                    </button>
                    <?php if (($payStatus === 'overdue' || $payStatus === 'pending') && $subEndsAt !== null): ?>
                    <span class="ms-3 text-warning small"><i class="bi bi-exclamation-triangle me-1"></i><?= t('Subscription overdue or pending — record a payment to mark as current.') ?></span>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        </div>

        <!-- Paid by (the BJP customer linked to this tenant) -->
        <div class="col-12">
        <div class="card detail-card">
            <div class="card-header"><i class="bi bi-person-badge text-primary me-1"></i> <?= t('Paid by (BJP customer)') ?></div>
            <div class="card-body small">
            <?php if (!array_key_exists('vendor_customer_id', $tenant)): ?>
                <span class="text-muted"><?= t('The control database has not been upgraded for this yet — run') ?> <code><?= t('php scripts/setup_control_db.php') ?></code>.</span>
            <?php elseif (empty($tenant['vendor_customer_id'])): ?>
                <span class="text-muted"><?= t('Not linked. Link it from BJP\'s system:') ?> <strong><?= t('Customer Visits') ?></strong> <?= t('(mark the visit joined with this company\'s web address, then') ?> <em><?= t('Make real customer') ?></em><?= t(') or the customer\'s page (') ?><em><?= t('Platform company → Link') ?></em><?= t('). Until then, paid BJP invoices cannot extend this tenant automatically.') ?></span>
            <?php else: ?>
                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <div><span class="fw-semibold"><?= safe_output($tenant['vendor_customer_label'] ?? '', 'Customer #' . (int)$tenant['vendor_customer_id']) ?></span>
                        <div class="text-muted"><?= t('A fully paid BJP invoice for this customer\'s subscription service extends this tenant automatically.') ?></div></div>
                    <button type="button" class="btn btn-sm btn-outline-danger" id="btnVendorUnlink"><i class="bi bi-x-lg me-1"></i><?= t('Remove link') ?></button>
                </div>
            <?php endif; ?>
            <?php foreach (($bridgeAlerts ?? []) as $ba): ?>
                <div class="alert alert-warning py-2 px-2 mt-2 mb-0 d-flex justify-content-between align-items-start gap-2">
                    <div><strong><?= t('Invoice') ?> <?= safe_output($ba['invoice_ref'], '') ?>:</strong> <?= safe_output($ba['message'], '') ?>
                        <div class="text-muted" style="font-size:.75rem"><?= safe_output($ba['created_at'], '') ?></div></div>
                    <button type="button" class="btn btn-sm btn-outline-primary" data-resolve-alert="<?= (int)$ba['id'] ?>"><?= t('Done') ?></button>
                </div>
            <?php endforeach; ?>
            </div>
        </div>
        </div>

        <!-- Payment history card -->
        <div class="col-12">
        <div class="card detail-card">
            <div class="card-header"><i class="bi bi-clock-history text-secondary me-1"></i> <?= t('Payment History') ?></div>
            <?php if (empty($paymentHistory)): ?>
            <div class="card-body text-muted small"><?= t('No payments recorded yet.') ?></div>
            <?php else: ?>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th><?= t('Recorded') ?></th>
                            <th><?= t('Amount') ?></th>
                            <th><?= t('Duration') ?></th>
                            <th><?= t('Starts') ?></th>
                            <th><?= t('Ends') ?></th>
                            <th><?= t('By') ?></th>
                            <th><?= t('Notes') ?></th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($paymentHistory as $p): ?>
                        <tr>
                            <td class="small text-nowrap"><?= date('d M Y', strtotime((string)$p['recorded_at'])) ?></td>
                            <td class="fw-semibold"><?= number_format((int)$p['amount_tzs']) ?> TZS</td>
                            <td><?= (int)$p['duration_months'] ?> month<?= $p['duration_months'] != 1 ? 's' : '' ?></td>
                            <td class="small"><?= date('d M Y', strtotime((string)$p['starts_at'])) ?></td>
                            <td class="small"><?= date('d M Y', strtotime((string)$p['ends_at'])) ?></td>
                            <td class="small text-muted"><?= ($p['source'] ?? 'manual') === 'vendor_invoice'
                                ? '<span class="badge" style="background:#cfe2ff;color:#084298">' . t('BJP invoice') . ' ' . htmlspecialchars((string)$p['source_ref'], ENT_QUOTES) . '</span>'
                                : htmlspecialchars($p['recorded_by_email'] ?? 'system', ENT_QUOTES) ?></td>
                            <td class="small text-muted"><?= htmlspecialchars($p['notes'] ?? '', ENT_QUOTES) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>
        </div>

        <!-- Manual override (collapsed, secondary) -->
        <div class="col-12">
        <div class="card detail-card border-secondary-subtle">
            <div class="card-header bg-light" style="cursor:pointer" data-bs-toggle="collapse" data-bs-target="#billingOverride">
                <i class="bi bi-sliders text-secondary me-1"></i>
                <span class="text-secondary small"><?= t('Manual Billing Override') ?></span>
                <i class="bi bi-chevron-down float-end text-secondary small mt-1"></i>
            </div>
            <div class="collapse" id="billingOverride">
            <div class="card-body">
                <p class="small text-muted"><?= t('Use this only to manually adjust billing fields without recording a payment.') ?></p>
                <form id="billingForm">
                    <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                    <input type="hidden" name="tenant_id" value="<?= $id ?>">
                    <div class="row g-3">
                        <div class="col-sm-6 col-md-3">
                            <label class="form-label fw-semibold small"><?= t('Billing Cycle') ?></label>
                            <select name="billing_cycle" class="form-select form-select-sm">
                                <option value="">— <?= t('not set') ?> —</option>
                                <option value="monthly"   <?= ($tenant['billing_cycle'] ?? '') === 'monthly'   ? 'selected' : '' ?>><?= t('Monthly') ?></option>
                                <option value="quarterly" <?= ($tenant['billing_cycle'] ?? '') === 'quarterly' ? 'selected' : '' ?>><?= t('Quarterly (3m)') ?></option>
                                <option value="biannual"  <?= ($tenant['billing_cycle'] ?? '') === 'biannual'  ? 'selected' : '' ?>><?= t('Bi-annual (6m)') ?></option>
                                <option value="annual"    <?= ($tenant['billing_cycle'] ?? '') === 'annual'    ? 'selected' : '' ?>><?= t('Annual (12m)') ?></option>
                            </select>
                        </div>
                        <div class="col-sm-6 col-md-3">
                            <label class="form-label fw-semibold small"><?= t('Amount (TZS)') ?></label>
                            <input type="number" name="billing_amount_tzs" class="form-control form-control-sm"
                                   min="0" step="1"
                                   value="<?= (int)($tenant['billing_amount_tzs'] ?? 0) ?: '' ?>">
                        </div>
                        <div class="col-sm-6 col-md-3">
                            <label class="form-label fw-semibold small"><?= t('Next Billing Date') ?></label>
                            <input type="date" name="next_billing_date" class="form-control form-control-sm"
                                   value="<?= htmlspecialchars($tenant['next_billing_date'] ?? '', ENT_QUOTES) ?>">
                        </div>
                        <div class="col-sm-6 col-md-3">
                            <label class="form-label fw-semibold small"><?= t('Payment Status') ?></label>
                            <select name="payment_status" class="form-select form-select-sm">
                                <option value="none"    <?= $payStatus === 'none'    ? 'selected' : '' ?>><?= t('Not set') ?></option>
                                <option value="current" <?= $payStatus === 'current' ? 'selected' : '' ?>><?= t('Current') ?></option>
                                <option value="pending" <?= $payStatus === 'pending' ? 'selected' : '' ?>><?= t('Pending') ?></option>
                                <option value="overdue" <?= $payStatus === 'overdue' ? 'selected' : '' ?>><?= t('Overdue') ?></option>
                            </select>
                        </div>
                    </div>
                    <div class="mt-3">
                        <button type="submit" class="btn btn-sm btn-outline-secondary" id="btnSaveBilling">
                            <i class="bi bi-check2-circle me-1"></i> <?= t('Save Override') ?>
                        </button>
                    </div>
                </form>
            </div>
            </div>
        </div>
        </div>

    </div>
    </div>
    <!-- /Billing tab -->

    <!-- Record Payment Modal ------------------------------------------------ -->
    <div class="modal fade" id="paymentModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header bg-success text-white">
                    <h5 class="modal-title"><i class="bi bi-plus-circle me-1"></i> <?= t('Record Payment') ?></h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <form id="paymentForm" autocomplete="off">
                    <div class="modal-body">
                        <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                        <input type="hidden" name="tenant_id" value="<?= $id ?>">
                        <div id="paymentMsg" class="mb-2"></div>

                        <div class="mb-3">
                            <label class="form-label fw-semibold"><?= t('Amount Paid (TZS)') ?> <span class="text-danger">*</span></label>
                            <input type="number" name="amount_tzs" class="form-control" min="1" step="1" required
                                   placeholder="e.g. 50000">
                        </div>

                        <div class="mb-3">
                            <label class="form-label fw-semibold"><?= t('Subscription Duration') ?> <span class="text-danger">*</span></label>
                            <div class="row g-2" id="durationBtns">
                                <div class="col-6"><button type="button" class="btn btn-outline-secondary w-100 duration-btn" data-months="1"><?= t('1 Month') ?></button></div>
                                <div class="col-6"><button type="button" class="btn btn-outline-secondary w-100 duration-btn" data-months="3"><?= t('3 Months') ?></button></div>
                                <div class="col-6"><button type="button" class="btn btn-outline-secondary w-100 duration-btn" data-months="6"><?= t('6 Months') ?></button></div>
                                <div class="col-6"><button type="button" class="btn btn-outline-success w-100 duration-btn" data-months="12"><?= t('12 Months (Annual)') ?></button></div>
                            </div>
                            <input type="hidden" name="duration_months" id="selectedDuration" required>
                        </div>

                        <div class="mb-3">
                            <label class="form-label fw-semibold"><?= t('Starts From') ?></label>
                            <input type="date" name="starts_at" id="paymentStartsAt" class="form-control"
                                   value="<?= date('Y-m-d') ?>">
                        </div>

                        <div class="form-text mb-2"><?= t('If the tenant is already paid up (or still on trial) past this date, the new period starts when the current one ends — no days are lost.') ?></div>

                        <div class="alert alert-info py-2 small" id="subPreview" style="display:none">
                            <i class="bi bi-info-circle me-1"></i>
                            <?= t('Subscription will run until') ?> <strong id="previewEndsAt">—</strong>
                        </div>

                        <?php if (($tenant['status'] ?? '') === 'suspended'): ?>
                        <div class="mb-3 form-check">
                            <input type="checkbox" class="form-check-input" name="activate" value="1" id="chkActivate" checked>
                            <label class="form-check-label" for="chkActivate">
                                <?= t('Also') ?> <strong>re-activate</strong> <?= t('this tenant (currently suspended)') ?>
                            </label>
                        </div>
                        <?php endif; ?>

                        <div class="mb-1">
                            <label class="form-label fw-semibold small"><?= t('Notes (optional)') ?></label>
                            <input type="text" name="notes" class="form-control form-control-sm"
                                   maxlength="500" placeholder="<?= htmlspecialchars(t('e.g. Cash payment received by Wambura')) ?>">
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= t('Cancel') ?></button>
                        <button type="submit" class="btn btn-success" id="btnRecordPayment">
                            <i class="bi bi-check2-circle me-1"></i> <?= t('Record Payment') ?>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

<?php endif; ?>
</div>

<script src="https://cdn.jsdelivr.net/npm/jquery@3.7.1/dist/jquery.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script>
// Named SA_CSRF_TOKEN, not CSRF_TOKEN: header.php is the canonical
// declarer of the latter, and tests/test_csrf_token_redeclaration_cli.php
// forbids any page under app/ from shadowing it. These pages never include
// header.php, but keeping the invariant absolute is safer than exempting them.
const SA_CSRF_TOKEN = '<?= csrf_token() ?>';
const TENANT_ID  = <?= (int)($tenant['id'] ?? 0) ?>;
const TENANT_NAME = <?= json_encode((string)($tenant['company_name'] ?? ''), JSON_UNESCAPED_UNICODE) ?>;
// Shown in the release-address and purge confirmations, where the operator
// needs to see exactly which address is about to become claimable again.
const TENANT_SUBDOMAIN = <?= json_encode((string)($tenant['subdomain'] ?? ''), JSON_UNESCAPED_UNICODE) ?>;
<?php
$__ends   = tenantAccessEndsAt($tenant);
$__left   = tenantDaysRemaining($tenant);
$__clock  = ($tenant['status'] ?? '') === 'trial' ? 'trial' : 'subscription';
$__hint   = $__ends === null
    ? t('This tenant has no expiry date set, so extending starts the clock from today.')
    : t('Their ') . $__clock . ' runs to ' . date('d M Y', strtotime($__ends))
      . ($__left !== null && $__left < 0
            ? ' (' . abs($__left) . ' day' . (abs($__left) === 1 ? '' : 's') . ' ago). Days are added from today.'
            : t('. Days are added to that date.'));
?>
const EXPIRY_HINT        = <?= json_encode($__hint, JSON_UNESCAPED_UNICODE) ?>;
const PLATFORM_GRACE_DAYS = <?= (int)tenantDefaultGraceDays() ?>;
const TENANT_GRACE_DAYS   = <?= isset($tenant['grace_days']) && $tenant['grace_days'] !== null
                                ? (int)$tenant['grace_days'] : 'null' ?>;
const TENANT_DELETED = <?= json_encode(($tenant['status'] ?? '') === 'deleted') ?>;
$.ajaxSetup({ headers: { 'X-CSRF-Token': SA_CSRF_TOKEN } });

// Auto-load company profile — Overview is the default tab so we fetch it
// on page load without waiting for an explicit click.
(function loadTenantProfile() {
    if (TENANT_DELETED) {
        $('#profileLoading').text(<?= tj('This tenant has been deleted — no profile to read.') ?>);
        return;
    }
    $.ajax({
        url: '/actions/superadmin_tenant_profile.php',
        method: 'POST', dataType: 'json',
        data: { _csrf: SA_CSRF_TOKEN, tenant_id: TENANT_ID }
    }).done(function (res) {
        if (res && res.success) {
            function pfBlank(v) {
                return (v && v.trim()) ? safeOutput(v.trim()) : '<span class="text-muted">—</span>';
            }
            $('#pf-phone').html(pfBlank(res.phone));
            $('#pf-address').html(pfBlank(res.address));
            $('#pf-tin').html(pfBlank(res.tin));
            $('#pf-vrn').html(pfBlank(res.vrn));
            $('#pf-email').html(res.email && res.email.trim()
                ? '<a href="mailto:' + safeOutput(res.email.trim()) + '">' + safeOutput(res.email.trim()) + '</a>'
                : '<span class="text-muted">—</span>');
            $('#pf-website').html(res.website && res.website.trim()
                ? '<a href="' + safeOutput(res.website.trim()) + '" target="_blank" rel="noopener noreferrer">' + safeOutput(res.website.trim()) + '</a>'
                : '<span class="text-muted">—</span>');
            $('#profileLoading').addClass('d-none');
            $('#profileData').removeClass('d-none');

            // Also load the platform-email-relay toggle
            $.ajax({
                url: '/actions/superadmin_tenant_email_relay.php',
                method: 'POST', dataType: 'json',
                data: { _csrf: SA_CSRF_TOKEN, tenant_id: TENANT_ID, action: 'get' }
            }).done(function (r) {
                if (!r.success) return;
                var isOn = r.value === '1';
                $('#pf-relay-toggle').prop('checked', isOn);
                $('#pf-relay-badge')
                    .text(isOn ? 'ON' : 'OFF')
                    .removeClass('bg-secondary bg-success bg-warning')
                    .addClass(isOn ? 'bg-success' : 'bg-warning');
                $('#pf-relay-wrapper').css('display', '');
            });
        } else {
            $('#profileLoading').html('<i class="bi bi-exclamation-triangle me-1"></i>'
                + ((res && res.message) || <?= tj('Could not read company profile.') ?>));
        }
    }).fail(function () {
        $('#profileLoading').html('<i class="bi bi-exclamation-triangle me-1"></i>'+<?= tj('Could not read company profile.') ?>+'');
    });
})();

// Platform email relay toggle — superadmin can flip on/off for any tenant
$('#pf-relay-toggle').on('change', function () {
    var newVal = $(this).prop('checked') ? '1' : '0';
    var badge  = $('#pf-relay-badge');
    badge.text('…').removeClass('bg-success bg-warning').addClass('bg-secondary');
    $.ajax({
        url: '/actions/superadmin_tenant_email_relay.php',
        method: 'POST', dataType: 'json',
        data: { _csrf: SA_CSRF_TOKEN, tenant_id: TENANT_ID, action: 'set', value: newVal }
    }).done(function (r) {
        var on = r.success ? (r.value === '1') : $('#pf-relay-toggle').prop('checked');
        badge.text(on ? 'ON' : 'OFF')
             .removeClass('bg-secondary bg-success bg-warning')
             .addClass(on ? 'bg-success' : 'bg-warning');
        if (!r.success) {
            $('#pf-relay-toggle').prop('checked', !on); // revert
            alert(r.message || <?= tj('Could not update setting.') ?>);
        }
    }).fail(function () {
        badge.text('ERR').removeClass('bg-secondary bg-success bg-warning').addClass('bg-danger');
        $('#pf-relay-toggle').prop('checked', !$('#pf-relay-toggle').prop('checked'));
    });
});

// POS Advanced / Restaurant POS — pulled from the same $features the main
// grid already renders from (control-DB only, always fresh on page load; no
// extra request needed), so the POS "More" dialog can show them immediately
// while it separately waits on Simple Mode's on-demand tenant-DB fetch.
const POS_ADVANCED = {
    available: <?= json_encode($posAdvancedFeature['available'] ?? true) ?>,
    enabled:   <?= json_encode($posAdvancedFeature['effective'] ?? false) ?>,
    reason:    <?= json_encode($posAdvancedFeature['reason'] ?? '') ?>
};
const RESTAURANT_POS = {
    available: <?= json_encode($restaurantPosFeature['available'] ?? true) ?>,
    enabled:   <?= json_encode($restaurantPosFeature['effective'] ?? false) ?>,
    reason:    <?= json_encode($restaurantPosFeature['reason'] ?? '') ?>
};

// This panel never includes footer.php (it is not a tenant page), so the
// usual shared safeOutput() is not on this page — a local, equally minimal
// equivalent for the one place here that renders server data into HTML
// (loadUsers()).
function safeOutput(v) {
    if (v === null || v === undefined || v === '') return '';
    return String(v).replace(/[&<>"']/g, function (c) {
        return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
}

function postAction(data, title, redirect) {
    $.ajax({
        url: '/actions/superadmin_tenant_action.php',
        method: 'POST', dataType: 'json',
        data: Object.assign({ _csrf: SA_CSRF_TOKEN, tenant_id: TENANT_ID }, data)
    }).done(function (res) {
        if (res && res.success) {
            Swal.fire({ icon: 'success', title: title, text: res.message, timer: 1800, showConfirmButton: false });
            setTimeout(function () { window.location.href = redirect || window.location.href; }, 1800);
        } else {
            Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: (res && res.message) || <?= tj('Action failed.') ?> });
        }
    }).fail(function (xhr) {
        let msg = 'Action failed.';
        try { const j = JSON.parse(xhr.responseText); if (j && j.message) msg = j.message; } catch (e) {}
        Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: msg });
    });
}

// Billing — manual override form
(function () {
    const form = document.getElementById('billingForm');
    if (!form) return;
    form.addEventListener('submit', function (e) {
        e.preventDefault();
        const btn  = document.getElementById('btnSaveBilling');
        const orig = btn.innerHTML;
        btn.disabled  = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> '+<?= tj('Saving…') ?>+'';
        const fd = new FormData(form);
        fetch('/actions/superadmin_tenant_billing.php', { method: 'POST', body: fd })
            .then(r => r.json())
            .then(r => {
                if (r.success) {
                    Swal.fire({ icon: 'success', title: <?= tj('Saved') ?>, text: r.message, timer: 1800, showConfirmButton: false });
                } else {
                    Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: r.message || <?= tj('Could not save billing.') ?> });
                }
            })
            .catch(() => Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: <?= tj('Server error.') ?> }))
            .finally(() => { btn.disabled = false; btn.innerHTML = orig; });
    });
})();

// Record Payment modal
(function () {
    let selectedMonths = 0;

    // Duration button selection
    document.querySelectorAll('.duration-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            document.querySelectorAll('.duration-btn').forEach(function (b) {
                b.classList.remove('btn-success', 'btn-primary', 'active');
                b.classList.add('btn-outline-secondary');
            });
            btn.classList.remove('btn-outline-secondary');
            btn.classList.add('btn-success', 'active');
            selectedMonths = parseInt(btn.dataset.months, 10);
            document.getElementById('selectedDuration').value = selectedMonths;
            updatePreview();
        });
    });

    function updatePreview() {
        const startsAtVal = document.getElementById('paymentStartsAt').value;
        if (!selectedMonths || !startsAtVal) {
            document.getElementById('subPreview').style.display = 'none';
            return;
        }
        // Same rule as applySubscriptionPayment(): never start before the date already paid through.
        const paidThrough = <?= json_encode((function () use ($tenant) {
            $d = [];
            if (!empty($tenant['subscription_ends_at'])) $d[] = substr((string)$tenant['subscription_ends_at'], 0, 10);
            if (($tenant['status'] ?? '') === 'trial' && !empty($tenant['trial_ends_at'])) $d[] = substr((string)$tenant['trial_ends_at'], 0, 10);
            return $d ? max($d) : null;
        })()) ?>;
        const base = (paidThrough && paidThrough > startsAtVal) ? paidThrough : startsAtVal;
        const starts = new Date(base);
        const ends = new Date(starts);
        ends.setMonth(ends.getMonth() + selectedMonths);
        const formatted = ends.toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric' });
        document.getElementById('previewEndsAt').textContent = formatted;
        document.getElementById('subPreview').style.display = '';
    }

    const startsInput = document.getElementById('paymentStartsAt');
    if (startsInput) startsInput.addEventListener('change', updatePreview);

    // Reset modal on open
    const modal = document.getElementById('paymentModal');
    if (modal) {
        modal.addEventListener('show.bs.modal', function () {
            document.getElementById('paymentForm').reset();
            document.getElementById('paymentMsg').innerHTML = '';
            document.getElementById('subPreview').style.display = 'none';
            document.getElementById('selectedDuration').value = '';
            selectedMonths = 0;
            document.querySelectorAll('.duration-btn').forEach(function (b) {
                b.classList.remove('btn-success', 'btn-primary', 'active');
                b.classList.add('btn-outline-secondary');
            });
            if (startsInput) startsInput.value = new Date().toISOString().slice(0, 10);
        });
    }

    // Submit
    const form = document.getElementById('paymentForm');
    if (!form) return;
    form.addEventListener('submit', function (e) {
        e.preventDefault();
        if (!selectedMonths) {
            document.getElementById('paymentMsg').innerHTML =
                '<div class="alert alert-warning py-1 small">'+<?= tj('Please select a duration.') ?>+'</div>';
            return;
        }
        const btn  = document.getElementById('btnRecordPayment');
        const orig = btn.innerHTML;
        btn.disabled  = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> '+<?= tj('Saving…') ?>+'';
        document.getElementById('paymentMsg').innerHTML = '';
        fetch('/actions/superadmin_record_payment.php', { method: 'POST', body: new FormData(form) })
            .then(r => r.json())
            .then(r => {
                if (r.success) {
                    Swal.fire({ icon: 'success', title: <?= tj('Payment Recorded!') ?>, text: r.message,
                        timer: 2500, showConfirmButton: false })
                        .then(function () { window.location.reload(); });
                } else {
                    document.getElementById('paymentMsg').innerHTML =
                        '<div class="alert alert-danger py-1 small">' + (r.message || <?= tj('Error saving payment.') ?>) + '</div>';
                }
            })
            .catch(function () {
                document.getElementById('paymentMsg').innerHTML =
                    '<div class="alert alert-danger py-1 small">'+<?= tj('Server error. Please try again.') ?>+'</div>';
            })
            .finally(function () { btn.disabled = false; btn.innerHTML = orig; });
    });
})();

// P5 — Operator Notes
(function () {
    const ta     = document.getElementById('f-notes');
    const cc     = document.getElementById('notes-char-count');
    const max    = 1000;
    function updateCount() {
        if (ta && cc) {
            const left = max - ta.value.length;
            cc.textContent = left + ' chars left';
            cc.className   = left < 100 ? 'text-warning' : 'text-muted';
        }
    }
    if (ta) { ta.addEventListener('input', updateCount); updateCount(); }

    const form = document.getElementById('notesForm');
    if (form) {
        form.addEventListener('submit', function (e) {
            e.preventDefault();
            const btn  = document.getElementById('btnSaveNotes');
            const orig = btn.innerHTML;
            btn.disabled  = true;
            btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> '+<?= tj('Saving…') ?>+'';
            const fd = new FormData(form);
            fetch('/actions/superadmin_tenant_notes.php', { method: 'POST', body: fd })
                .then(r => r.json())
                .then(r => {
                    if (r.success) {
                        Swal.fire({ icon: 'success', title: <?= tj('Saved') ?>, text: r.message, timer: 1800, showConfirmButton: false });
                    } else {
                        Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: r.message || <?= tj('Could not save notes.') ?> });
                    }
                })
                .catch(() => Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: <?= tj('Server error.') ?> }))
                .finally(() => { btn.disabled = false; btn.innerHTML = orig; });
        });
    }
})();

// One button for both clocks. It used to be "Extend Trial" and moved
// trial_ends_at only, so for an active paying customer asking for a few more
// days it did nothing they would notice. The server decides which date
// governs — see extendTenantAccess().
function doExtendAccess() {
    Swal.fire({
        title: <?= tj('Extend access') ?>,
        html: '<p class="small text-muted mb-2">' + EXPIRY_HINT + '</p>'
            + '<select id="swalExtendDays" class="form-select">'
            + '<option value="7">+ '+<?= tj('7 days') ?>+'</option>'
            + '<option value="14" selected>+ '+<?= tj('14 days') ?>+'</option>'
            + '<option value="30">+ '+<?= tj('30 days') ?>+'</option>'
            + '<option value="60">+ '+<?= tj('60 days') ?>+'</option>'
            + '<option value="90">+ '+<?= tj('90 days') ?>+'</option>'
            + '<option value="custom">'+<?= tj('Custom…') ?>+'</option>'
            + '</select>'
            + '<input id="swalExtendCustom" type="number" min="1" max="365" class="form-control mt-2 d-none" placeholder="'+<?= tj('Number of days (1–365)') ?>.replace(/"/g,'&quot;')+'">',
        icon: 'question',
        showCancelButton: true,
        confirmButtonText: <?= tj('Extend') ?>,
        didOpen: function () {
            const sel = document.getElementById('swalExtendDays');
            const box = document.getElementById('swalExtendCustom');
            sel.addEventListener('change', function () {
                box.classList.toggle('d-none', sel.value !== 'custom');
                if (sel.value === 'custom') box.focus();
            });
        },
        preConfirm: function () {
            const sel = document.getElementById('swalExtendDays').value;
            const days = sel === 'custom'
                ? parseInt(document.getElementById('swalExtendCustom').value, 10)
                : parseInt(sel, 10);
            if (!days || days < 1 || days > 365) {
                Swal.showValidationMessage(<?= tj('Enter a number of days between 1 and 365.') ?>);
                return false;
            }
            return days;
        }
    }).then(function (result) {
        if (!result.isConfirmed) return;
        $.ajax({
            url: '/actions/superadmin_tenant_access.php',
            method: 'POST', dataType: 'json',
            data: { _csrf: SA_CSRF_TOKEN, action: 'extend', tenant_id: TENANT_ID, days: result.value }
        }).done(function (res) {
            if (res && res.success) {
                Swal.fire({ icon: 'success', title: <?= tj('Access extended') ?>, text: res.message, timer: 2400, showConfirmButton: false });
                setTimeout(function () { window.location.reload(); }, 2400);
            } else {
                Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: (res && res.message) || <?= tj('Could not extend access.') ?> });
            }
        }).fail(function () {
            Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: <?= tj('Request failed.') ?> });
        });
    });
}

// Free trial: start date → end = start + default length, end editable.
const TRIAL_DEFAULT_DAYS = <?= (int)tenantDefaultTrialDays() ?>;
const TRIAL_IS_RUNNING   = <?= ($tenant['status'] ?? '') === 'trial' ? 'true' : 'false' ?>;
const TRIAL_START        = <?= json_encode(($tenant['status'] ?? '') === 'trial' && $__trialStart ? $__trialStart : date('Y-m-d')) ?>;
const TRIAL_END          = <?= json_encode(($tenant['status'] ?? '') === 'trial' && !empty($tenant['trial_ends_at']) ? substr((string)$tenant['trial_ends_at'], 0, 10) : null) ?>;
const TODAY_YMD          = <?= json_encode(date('Y-m-d')) ?>;
// Local-date maths (toISOString would shift a day in UTC+3).
function ymdAdd(ymd, days) {
    const d = new Date(ymd + 'T00:00:00'); d.setDate(d.getDate() + days);
    return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
}
function ymdDiff(a, b) { return Math.round((new Date(b + 'T00:00:00') - new Date(a + 'T00:00:00')) / 86400000); }
function doSetTrial() {
    const end0 = TRIAL_END || ymdAdd(TRIAL_START, TRIAL_DEFAULT_DAYS);
    Swal.fire({
        title: TRIAL_IS_RUNNING ? <?= tj('Change free trial dates') ?> : <?= tj('Set free trial') ?>,
        html: '<p class="small text-muted text-start mb-3">'+<?= tj('The company sees') ?>+' <strong>'+<?= tj('Free trial · days left') ?>+'</strong> '+<?= tj('on its Subscription page,') ?>+' '
            + ''+<?= tj('counted from the start date. Its status becomes Trial; a paid-until date or expiry suspension is cleared.') ?>+'</p>'
            + '<div class="text-start">'
            + '<label class="form-label small fw-semibold mb-1" for="swalTrialStart">'+<?= tj('Trial starts') ?>+'</label>'
            + '<input id="swalTrialStart" type="date" class="form-control mb-3" max="' + TODAY_YMD + '" min="' + ymdAdd(TODAY_YMD, -365) + '" value="' + TRIAL_START + '">'
            + '<label class="form-label small fw-semibold mb-1" for="swalTrialDays">'+<?= tj('Length (days)') ?>+'</label>'
            + '<input id="swalTrialDays" type="number" class="form-control mb-3" min="1" max="365" value="' + ymdDiff(TRIAL_START, end0) + '">'
            + '<label class="form-label small fw-semibold mb-1" for="swalTrialEnd">'+<?= tj('Trial ends') ?>+'</label>'
            + '<input id="swalTrialEnd" type="date" class="form-control" value="' + end0 + '">'
            + '<div class="form-text">'+<?= tj('Default length is') ?>+' ' + TRIAL_DEFAULT_DAYS + ' '+<?= tj('days. Change the length or pick an end date — they stay in step.') ?>+'</div>'
            + '</div>',
        showCancelButton: true,
        confirmButtonText: <?= tj('Save trial') ?>,
        didOpen: function () {
            const s = document.getElementById('swalTrialStart'), n = document.getElementById('swalTrialDays'), e = document.getElementById('swalTrialEnd');
            const fromDays = function () { const d = parseInt(n.value, 10); if (s.value && d >= 1) e.value = ymdAdd(s.value, d); };
            s.addEventListener('change', fromDays);
            n.addEventListener('input', fromDays);
            e.addEventListener('change', function () { if (s.value && e.value) n.value = ymdDiff(s.value, e.value); });
        },
        preConfirm: function () {
            const s = document.getElementById('swalTrialStart').value, e = document.getElementById('swalTrialEnd').value;
            if (!s) { Swal.showValidationMessage(<?= tj('Choose the date the trial starts.') ?>); return false; }
            if (s > TODAY_YMD) { Swal.showValidationMessage(<?= tj('The start date cannot be in the future.') ?>); return false; }
            if (!e || e <= s) { Swal.showValidationMessage(<?= tj('The trial must end after it starts.') ?>); return false; }
            if (ymdDiff(s, e) > 365) { Swal.showValidationMessage(<?= tj('A trial can be at most 365 days long.') ?>); return false; }
            if (e < TODAY_YMD) { Swal.showValidationMessage(<?= tj('That trial would already have ended. Choose a later end date.') ?>); return false; }
            return { starts: s, ends: e };
        }
    }).then(function (result) {
        if (!result.isConfirmed) return;
        $.ajax({
            url: '/actions/superadmin_tenant_access.php',
            method: 'POST', dataType: 'json',
            data: { _csrf: SA_CSRF_TOKEN, action: 'set_trial', tenant_id: TENANT_ID, starts: result.value.starts, ends: result.value.ends }
        }).done(function (res) {
            if (res && res.success) {
                Swal.fire({ icon: 'success', title: <?= tj('Free trial saved') ?>, text: res.message, timer: 2600, showConfirmButton: false });
                setTimeout(function () { window.location.reload(); }, 2600);
            } else {
                Swal.fire({ icon: 'error', title: <?= tj('Not saved') ?>, text: (res && res.message) || <?= tj('Could not set the free trial.') ?> });
            }
        }).fail(function (xhr) {
            let msg = 'Request failed.';
            try { const j = JSON.parse(xhr.responseText); if (j && j.message) msg = j.message; } catch (x) {}
            Swal.fire({ icon: 'error', title: <?= tj('Not saved') ?>, text: msg });
        });
    });
}

function doSetGraceDays() {
    Swal.fire({
        title: <?= tj('Grace period for this tenant') ?>,
        html: <?= tj('Days they keep working after their date passes, before they are cut off.') ?>
            + '<br><br><span class="small text-muted">'+<?= tj('Leave blank to follow the platform default (') ?>+''
            + PLATFORM_GRACE_DAYS + ' '+<?= tj('days).') ?>+' <strong>0</strong> '+<?= tj('means cut off the moment it expires.') ?>+'</span>',
        input: 'number',
        inputValue: TENANT_GRACE_DAYS === null ? '' : TENANT_GRACE_DAYS,
        inputAttributes: { min: 0, max: 90, placeholder: <?= tj('Blank = default') ?> },
        showCancelButton: true,
        confirmButtonText: <?= tj('Save') ?>,
        inputValidator: function (v) {
            if (v === '' || v === null) return undefined;          // blank is valid
            const n = parseInt(v, 10);
            if (isNaN(n) || n < 0 || n > 90) return <?= tj('Enter 0–90, or leave blank for the default.') ?>;
            return undefined;
        }
    }).then(function (r) {
        if (!r.isConfirmed) return;
        $.ajax({
            url: '/actions/superadmin_tenant_access.php',
            method: 'POST', dataType: 'json',
            data: { _csrf: SA_CSRF_TOKEN, action: 'set_grace_days', tenant_id: TENANT_ID,
                    grace_days: (r.value === null ? '' : String(r.value)) }
        }).done(function (res) {
            if (res && res.success) {
                Swal.fire({ icon: 'success', title: <?= tj('Saved') ?>, text: res.message, timer: 2200, showConfirmButton: false });
                setTimeout(function () { window.location.reload(); }, 2200);
            } else {
                Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: (res && res.message) || <?= tj('Could not save.') ?> });
            }
        }).fail(function () {
            Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: <?= tj('Request failed.') ?> });
        });
    });
}

function saveFeatures() {
    // Every switch is posted, not just the changed ones, so an unchecked box
    // arrives as an explicit 0 rather than simply being absent. Disabled
    // switches (removed platform-wide) are posted as-is; the server ignores a
    // request to enable something the platform has withdrawn.
    const features = {};
    document.querySelectorAll('.feature-switch').forEach(function (el) {
        features[el.dataset.key] = el.checked ? 1 : 0;
    });

    const off = Array.from(document.querySelectorAll('.feature-switch'))
        .filter(function (el) { return !el.checked && !el.disabled; })
        .map(function (el) { return el.closest('.feature-row').querySelector('label').textContent.trim(); });

    Swal.fire({
        title: <?= tj('Save module access?') ?>,
        html: off.length
            ? ''+<?= tj('These will be hidden from') ?>+' <strong>'+<?= tj('every user') ?>+'</strong> '+<?= tj('in this company, its own') ?>+' '
              + ''+<?= tj('administrator included:') ?>+'<br><br><strong>' + off.map(function (t) {
                  return $('<div>').text(t).html();
                }).join('<br>') + '</strong><br><br>'+<?= tj('No data is deleted.') ?>+''
            : <?= tj('This company will have access to every module.') ?>,
        icon: 'question',
        showCancelButton: true,
        confirmButtonColor: '#0d6efd',
        confirmButtonText: <?= tj('Save') ?>
    }).then(function (r) {
        if (!r.isConfirmed) return;

        const btn  = $('#btnSaveFeatures');
        const orig = btn.html();
        btn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm me-1"></span> '+<?= tj('Saving...') ?>+'');

        $.ajax({
            url: '/actions/superadmin_tenant_features.php',
            method: 'POST', dataType: 'json',
            data: { _csrf: SA_CSRF_TOKEN, tenant_id: TENANT_ID, features: features }
        }).done(function (res) {
            if (res && res.success) {
                Swal.fire({ icon: 'success', title: <?= tj('Saved') ?>, text: res.message, timer: 2400, showConfirmButton: false });
                setTimeout(function () { window.location.reload(); }, 2400);
            } else {
                Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: (res && res.message) || <?= tj('Could not save.') ?> });
            }
        }).fail(function (xhr) {
            let msg = 'Could not save.';
            try { const j = JSON.parse(xhr.responseText); if (j && j.message) msg = j.message; } catch (e) {}
            Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: msg });
        }).always(function () {
            btn.prop('disabled', false).html(orig);
        });
    });
}

function saveQuotas() {
    const maxUsers   = $('#f-max-users').val().trim();
    const maxStorage = $('#f-max-storage').val().trim();

    const btn  = $('#btnSaveQuotas');
    const orig = btn.html();
    btn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm me-1"></span> '+<?= tj('Saving...') ?>+'');

    $.ajax({
        url: '/actions/superadmin_tenant_quotas.php',
        method: 'POST', dataType: 'json',
        data: { _csrf: SA_CSRF_TOKEN, tenant_id: TENANT_ID, max_users: maxUsers, max_storage_mb: maxStorage }
    }).done(function (res) {
        if (res && res.success) {
            Swal.fire({ icon: 'success', title: <?= tj('Saved') ?>, text: res.message, timer: 2200, showConfirmButton: false });
        } else {
            Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: (res && res.message) || <?= tj('Could not save.') ?> });
        }
    }).fail(function (xhr) {
        let msg = 'Could not save.';
        try { const j = JSON.parse(xhr.responseText); if (j && j.message) msg = j.message; } catch (e) {}
        Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: msg });
    }).always(function () {
        btn.prop('disabled', false).html(orig);
    });
}

function checkUsage() {
    // On demand, deliberately — see tenantUsageSnapshotFor()'s docblock for why
    // this is the one thing on this page that briefly opens the tenant's own
    // database, and why it only ever happens on this explicit click.
    const btn  = $('#btnCheckUsage');
    const orig = btn.html();
    btn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm me-1"></span> '+<?= tj('Checking...') ?>+'');

    $.ajax({
        url: '/actions/superadmin_tenant_usage.php',
        method: 'POST', dataType: 'json',
        data: { _csrf: SA_CSRF_TOKEN, tenant_id: TENANT_ID }
    }).done(function (res) {
        if (res && res.success) {
            $('#usage-users').text(res.active_users + ' active user' + (res.active_users === 1 ? '' : 's') + ' right now.');
            $('#usage-storage').text(res.storage_used_mb + ' MB used right now.');
        } else {
            Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: (res && res.message) || <?= tj('Could not read current usage.') ?> });
        }
    }).fail(function (xhr) {
        let msg = 'Could not read current usage.';
        try { const j = JSON.parse(xhr.responseText); if (j && j.message) msg = j.message; } catch (e) {}
        Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: msg });
    }).always(function () {
        btn.prop('disabled', false).html(orig);
    });
}

function applyPlan() {
    const planId = $('#f-apply-plan').val();
    const planName = $('#f-apply-plan option:selected').text().trim();
    Swal.fire({
        title: <?= tj('Apply "') ?> + planName + '" to ' + TENANT_NAME + '?',
        text: <?= tj('This sets their modules and quotas to match the plan right now. They stay independently editable afterward.') ?>,
        icon: 'question', showCancelButton: true, confirmButtonColor: '#0d6efd', confirmButtonText: <?= tj('Apply') ?>
    }).then(function (r) {
        if (!r.isConfirmed) return;
        const btn = $('#btnApplyPlan');
        const orig = btn.html();
        btn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm me-1"></span> '+<?= tj('Applying...') ?>+'');

        $.ajax({
            url: '/actions/superadmin_apply_plan.php', method: 'POST', dataType: 'json',
            data: { _csrf: SA_CSRF_TOKEN, tenant_id: TENANT_ID, plan_id: planId }
        }).done(function (res) {
            if (res && res.success) {
                Swal.fire({ icon: 'success', title: <?= tj('Applied') ?>, text: res.message, timer: 2200, showConfirmButton: false })
                    .then(() => location.reload());
            } else {
                Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: (res && res.message) || <?= tj('Could not apply the plan.') ?> });
            }
        }).fail(function (xhr) {
            let msg = 'Could not apply the plan.';
            try { const j = JSON.parse(xhr.responseText); if (j && j.message) msg = j.message; } catch (e) {}
            Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: msg });
        }).always(function () { btn.prop('disabled', false).html(orig); });
    });
}

function schedulePlan() {
    const planId   = $('#f-apply-plan').val();
    const planName = $('#f-apply-plan option:selected').text().trim();
    const defaultDate = <?= json_encode($subEndsAt ? substr((string)$subEndsAt, 0, 10) : date('Y-m-d')) ?>;
    Swal.fire({
        title: <?= tj('Schedule plan change') ?>,
        html: `<p class="text-muted small mb-3">${<?= tj('The plan') ?>} <strong>${safeOutput(planName)}</strong> ${<?= tj('will be applied to') ?>} <strong>${safeOutput(TENANT_NAME)}</strong> ${<?= tj('automatically on the chosen date.') ?>}</p>
               <input type="date" id="sched-date" class="form-control form-control-sm" value="${safeOutput(defaultDate)}">`,
        icon: 'info', showCancelButton: true, confirmButtonText: <?= tj('Schedule') ?>, cancelButtonText: <?= tj('Cancel') ?>, confirmButtonColor: '#0d6efd',
        preConfirm: () => {
            const d = document.getElementById('sched-date').value;
            if (!d) { Swal.showValidationMessage(<?= tj('Please choose a date.') ?>); return false; }
            return d;
        }
    }).then(function (r) {
        if (!r.isConfirmed) return;
        const btn  = $('#btnSchedulePlan'), orig = btn.html();
        btn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm me-1"></span> '+<?= tj('Scheduling...') ?>+'');
        $.ajax({
            url: '/actions/superadmin_schedule_plan.php', method: 'POST', dataType: 'json',
            data: { _csrf: SA_CSRF_TOKEN, tenant_id: TENANT_ID, plan_id: planId, date: r.value, action: 'schedule' }
        }).done(function (res) {
            if (res && res.success) {
                Swal.fire({ icon: 'success', title: <?= tj('Scheduled') ?>, text: res.message, timer: 2200, showConfirmButton: false })
                    .then(() => location.reload());
            } else {
                Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: (res && res.message) || <?= tj('Could not schedule the plan.') ?> });
            }
        }).fail(function (xhr) {
            let msg = 'Could not schedule the plan.';
            try { const j = JSON.parse(xhr.responseText); if (j && j.message) msg = j.message; } catch (e) {}
            Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: msg });
        }).always(function () { btn.prop('disabled', false).html(orig); });
    });
}

function clearScheduledPlan() {
    Swal.fire({
        title: <?= tj('Cancel scheduled plan change?') ?>,
        text: <?= tj('The scheduled change will be removed and the tenant keeps their current plan.') ?>,
        icon: 'warning', showCancelButton: true, confirmButtonColor: '#dc3545', confirmButtonText: <?= tj('Yes, cancel it') ?>, cancelButtonText: <?= tj('Keep it') ?>
    }).then(function (r) {
        if (!r.isConfirmed) return;
        const btn  = $('#btnClearSchedule'), orig = btn.html();
        btn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm me-1"></span>');
        $.ajax({
            url: '/actions/superadmin_schedule_plan.php', method: 'POST', dataType: 'json',
            data: { _csrf: SA_CSRF_TOKEN, tenant_id: TENANT_ID, action: 'clear' }
        }).done(function (res) {
            if (res && res.success) {
                Swal.fire({ icon: 'success', title: <?= tj('Cleared') ?>, text: res.message, timer: 2000, showConfirmButton: false })
                    .then(() => location.reload());
            } else {
                Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: (res && res.message) || <?= tj('Could not clear the schedule.') ?> });
            }
        }).fail(function (xhr) {
            let msg = 'Could not clear the schedule.';
            try { const j = JSON.parse(xhr.responseText); if (j && j.message) msg = j.message; } catch (e) {}
            Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: msg });
        }).always(function () { btn.prop('disabled', false).html(orig); });
    });
}

// Last sign-in with where it happened (Web / App), plus the app's last use and device.
function lastLoginCell(u) {
    let html = u.last_login ? safeOutput(u.last_login) : '<span class="text-muted">never</span>';
    if (u.last_login_via) {
        html += u.last_login_via === 'app'
            ? ' <span class="badge" style="background:#e8f5e9;color:#1b5e20;border:1px solid #a5d6a7">'+<?= tj('App') ?>+'</span>'
            : ' <span class="badge" style="background:#eef2f7;color:#334155;border:1px solid #cbd5e1">'+<?= tj('Web') ?>+'</span>';
    }
    if (u.app_last_used) {
        html += '<div class="text-muted" style="font-size:.75rem"><i class="bi bi-phone me-1"></i>'+<?= tj('App used') ?>+' '
            + safeOutput(u.app_last_used) + (u.app_device ? ' · ' + safeOutput(u.app_device) : '') + '</div>';
    }
    return html;
}

function loadUsers() {
    // On demand, deliberately — same discipline as checkUsage(): this is the
    // one other thing on this page that briefly opens the tenant's own
    // database, and only ever on this explicit click. See
    // tenantUserDirectory()'s docblock.
    const btn  = $('#btnLoadUsers');
    const orig = btn.html();
    btn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm me-1"></span> '+<?= tj('Loading...') ?>+'');

    $.ajax({
        url: '/actions/superadmin_tenant_users.php',
        method: 'POST', dataType: 'json',
        data: { _csrf: SA_CSRF_TOKEN, tenant_id: TENANT_ID }
    }).done(function (res) {
        if (res && res.success) {
            if (!res.users.length) {
                $('#usersEmpty').removeClass('d-none').text(<?= tj('No user accounts found.') ?>);
                $('#usersTableWrap').addClass('d-none');
                $('#usersSummary').addClass('d-none');
                return;
            }

            // Role breakdown + last company-wide activity — both derived from
            // this same on-demand directory fetch, no extra request needed.
            const roleCounts = {};
            let lastActivity = null;
            res.users.forEach(function (u) {
                const role = (u.role && u.role.trim()) ? u.role.trim() : <?= tj('No role set') ?>;
                roleCounts[role] = (roleCounts[role] || 0) + 1;
                if (u.last_login && (!lastActivity || u.last_login > lastActivity)) lastActivity = u.last_login;
                if (u.app_last_used && (!lastActivity || u.app_last_used > lastActivity)) lastActivity = u.app_last_used;
            });
            const roleBadges = Object.keys(roleCounts).sort().map(function (role) {
                return '<span class="badge" style="background:#e7f0ff;color:#084298;border:1px solid #b6ccfe;font-weight:600">'
                    + safeOutput(role) + ': ' + roleCounts[role] + '</span>';
            }).join('');
            $('#usersRoleBadges').html(roleBadges);
            $('#usersLastActivity').html('<i class="bi bi-clock me-1"></i>'+<?= tj('Most recent activity across the company (web sign-in or app use):') ?>+' '
                + (lastActivity ? '<strong>' + safeOutput(lastActivity) + '</strong>' : '<span class="text-muted">'+<?= tj('no one has signed in yet') ?>+'</span>'));
            $('#usersSummary').removeClass('d-none');

            // Admins who cannot be sent a reset link, because there is no
            // address to send it to. Named explicitly — "2 admins" would leave
            // the operator hunting down the table for which ones.
            const stranded = res.users.filter(function (u) {
                return u.is_admin && u.is_active && !u.has_recovery_email;
            });
            if (stranded.length) {
                $('#usersNoRecovery').html(
                    '<i class="bi bi-exclamation-triangle-fill me-1"></i>'
                    + '<strong>' + stranded.length + ' admin account'
                    + (stranded.length === 1 ? ' has' : 's have') + ' '+<?= tj('no email address.') ?>+'</strong> '
                    + (stranded.length === 1 ? 'It' : <?= tj('They') ?>) + ' cannot use "Forgot password?" — if '
                    + (stranded.length === 1 ? 'that password is' : 'those passwords are')
                    + ' forgotten there is no self-service way back in. Set an address now: '
                    + stranded.map(function (u) {
                        return '<code>' + safeOutput(u.username || ('#' + u.user_id)) + '</code>';
                    }).join(', ')
                ).removeClass('d-none');
            } else {
                $('#usersNoRecovery').addClass('d-none').html('');
            }

            let rows = '';
            res.users.forEach(function (u) {
                const statusBadge = u.is_active
                    ? '<span class="badge" style="background:#0d6efd;color:#fff">'+<?= tj('Active') ?>+'</span>'
                    : '<span class="badge" style="background:#6c757d;color:#fff">'+<?= tj('Inactive') ?>+'</span>';
                const adminTag = u.is_admin ? ' <span class="text-muted" style="font-size:.72rem;">'+<?= tj('(admin)') ?>+'</span>' : '';
                // The one field the support call actually turns on.
                const uname = u.username
                    ? '<code style="font-size:.8rem;">' + safeOutput(u.username) + '</code>'
                    : '<span class="text-muted">—</span>';
                const mail = u.email
                    ? safeOutput(u.email)
                    : (u.is_admin && u.is_active
                        ? '<span class="text-danger" title="'+<?= tj('Cannot receive a password reset') ?>.replace(/"/g,'&quot;')+'">'
                          + '<i class="bi bi-exclamation-triangle-fill me-1"></i>none</span>'
                        : '<span class="text-muted">—</span>');
                rows += '<tr>'
                    + '<td>' + safeOutput(u.name) + adminTag + '</td>'
                    + '<td>' + uname + '</td>'
                    + '<td>' + mail + '</td>'
                    + '<td>' + (u.phone ? safeOutput(u.phone) : '<span class="text-muted">—</span>') + '</td>'
                    + '<td>' + safeOutput(u.role) + '</td>'
                    + '<td>' + statusBadge + '</td>'
                    + '<td>' + lastLoginCell(u) + '</td>'
                    + '<td class="text-end">' + userActions(u) + '</td>'
                    + '</tr>';
            });
            $('#usersTableBody').html(rows);
            $('#usersTableWrap').removeClass('d-none');
            $('#usersEmpty').addClass('d-none');
        } else {
            Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: (res && res.message) || <?= tj('Could not read the user directory.') ?> });
        }
    }).fail(function (xhr) {
        let msg = 'Could not read the user directory.';
        try { const j = JSON.parse(xhr.responseText); if (j && j.message) msg = j.message; } catch (e) {}
        Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: msg });
    }).always(function () {
        btn.prop('disabled', false).html(orig);
    });
}

// ── Account recovery for one tenant user (§UI-5 gear dropdown) ──────────────
// There is deliberately no "set password" and no "sign in as" here. The owner
// always chooses their own password through their own forgot-password page;
// the operator's part is to get a one-time code to the right inbox. See
// core/tenant_account_recovery.php.
function userActions(u) {
    let items = '';

    if (u.is_admin && u.is_active) {
        items += u.has_recovery_email
            ? `<li><button class="dropdown-item py-2 rounded" onclick="userIssueOtp(${u.user_id}, '${jsAttr(u.username)}', '${jsAttr(u.email)}')"><i class="bi bi-key text-primary me-2"></i> ${<?= tj('Send one-time code') ?>}</button></li>`
            : `<li><button class="dropdown-item py-2 rounded text-muted" disabled title="${<?= tj('No email on file to send it to') ?>.replace(/"/g,'&quot;')}"><i class="bi bi-key me-2"></i> ${<?= tj('Send one-time code') ?>}</button></li>`;
    }
    items += `<li><button class="dropdown-item py-2 rounded" onclick="userSetEmail(${u.user_id}, '${jsAttr(u.username)}', '${jsAttr(u.email)}')"><i class="bi bi-envelope text-primary me-2"></i> ${u.email ? <?= tj('Change') ?> : 'Set'} ${<?= tj('recovery email') ?>}</button></li>`;
    items += `<li><button class="dropdown-item py-2 rounded" onclick="userSetUsername(${u.user_id}, '${jsAttr(u.username)}')"><i class="bi bi-person-badge text-primary me-2"></i> ${<?= tj('Change username') ?>}</button></li>`;
    if (!u.is_active) {
        items += `<li><hr class="dropdown-divider"></li>`;
        items += `<li><button class="dropdown-item py-2 rounded" onclick="userReactivate(${u.user_id}, '${jsAttr(u.username)}')"><i class="bi bi-check-circle text-primary me-2"></i> ${<?= tj('Re-enable account') ?>}</button></li>`;
    }

    return `<div class="dropdown d-flex justify-content-end">
        <button class="btn btn-sm btn-outline-primary dropdown-toggle shadow-sm px-2" type="button" data-bs-toggle="dropdown" aria-expanded="false">
            <i class="bi bi-gear-fill me-1"></i>
        </button>
        <ul class="dropdown-menu dropdown-menu-end shadow border-0 p-2">${items}</ul>
    </div>`;
}

// Escape for a value going inside a single-quoted JS string in an onclick
// attribute — safeOutput() escapes for HTML text, which is not the same job.
function jsAttr(v) {
    return String(v == null ? '' : v)
        .replace(/\\/g, '\\\\').replace(/'/g, "\\'")
        .replace(/"/g, '&quot;').replace(/</g, '\\x3C');
}

function userAction(payload, successTitle, successText) {
    Swal.fire({ title: <?= tj('Working...') ?>, allowOutsideClick: false, didOpen: () => Swal.showLoading() });
    $.ajax({
        url: '/actions/superadmin_tenant_user_action.php',
        method: 'POST', dataType: 'json',
        data: Object.assign({ _csrf: SA_CSRF_TOKEN, tenant_id: TENANT_ID }, payload)
    }).done(function (res) {
        if (res && res.success) {
            loadUsers();   // reflect the change before the dialog, per §UI-4
            Swal.fire({ icon: 'success', title: successTitle, text: successText || res.message });
        } else {
            Swal.fire({ icon: 'error', title: <?= tj('Not done') ?>, text: (res && res.message) || <?= tj('Something went wrong.') ?> });
        }
    }).fail(function (xhr) {
        let msg = 'Something went wrong.';
        try { const j = JSON.parse(xhr.responseText); if (j && j.message) msg = j.message; } catch (e) {}
        Swal.fire({ icon: 'error', title: <?= tj('Not done') ?>, text: msg });
    });
}

function userIssueOtp(userId, username, email) {
    Swal.fire({
        title: <?= tj('Send a one-time code?') ?>,
        html: ''+<?= tj('A code will be emailed to') ?>+' <strong>' + safeOutput(email) + '</strong> for <strong>'
            + safeOutput(username) + '</strong>.<br><br>'
            + '<span style="font-size:.85rem;color:#6c757d;">'+<?= tj('They choose their own new password') ?>+' — '
            + ''+<?= tj('you will never see the code or the password. Verify who you are speaking to before sending.') ?>+'</span>',
        icon: 'question',
        showCancelButton: true,
        confirmButtonText: <?= tj('Send code') ?>
    }).then(r => {
        if (r.isConfirmed) userAction({ action: 'issue_otp', user_id: userId }, 'Code sent');
    });
}

function userSetEmail(userId, username, current) {
    Swal.fire({
        title: <?= tj('Recovery email') ?>,
        html: ''+<?= tj('Password resets for') ?>+' <strong>' + safeOutput(username) + '</strong> '+<?= tj('will go to this address.') ?>+''
            + '<br><br><span style="font-size:.85rem;color:#b02a37;">'+<?= tj('Whoever controls it can take over the') ?>+' '
            + <?= tj('account. Verify the caller\'s identity first — the old address is told that it changed.') ?>+'</span>',
        input: 'email',
        inputValue: current || '',
        inputPlaceholder: 'name@example.com',
        showCancelButton: true,
        confirmButtonText: <?= tj('Save address') ?>,
        inputValidator: v => (!v || !/^\S+@\S+\.\S+$/.test(v)) ? <?= tj('Enter a valid email address') ?> : undefined
    }).then(r => {
        if (r.isConfirmed) userAction({ action: 'set_email', user_id: userId, email: r.value }, 'Address updated');
    });
}

function userSetUsername(userId, current) {
    Swal.fire({
        title: <?= tj('Change username') ?>,
        html: <?= tj('This is the name they type to sign in.') ?>,
        input: 'text',
        inputValue: current || '',
        showCancelButton: true,
        confirmButtonText: <?= tj('Save username') ?>,
        inputValidator: v => (!v || v.trim().length < 3) ? <?= tj('At least 3 characters') ?> : undefined
    }).then(r => {
        if (r.isConfirmed) userAction({ action: 'set_username', user_id: userId, username: r.value.trim() }, 'Username updated');
    });
}

function userReactivate(userId, username) {
    Swal.fire({
        title: <?= tj('Re-enable this account?') ?>,
        html: '<strong>' + safeOutput(username) + '</strong> '+<?= tj('will be able to sign in again.') ?>+'',
        icon: 'question',
        showCancelButton: true,
        confirmButtonText: <?= tj('Re-enable') ?>
    }).then(r => {
        if (r.isConfirmed) userAction({ action: 'reactivate', user_id: userId }, 'Account re-enabled');
    });
}

function loadOperationalSnapshot() {
    // On demand, deliberately — same discipline as loadUsers()/checkUsage():
    // this is the fourth thing on this page that briefly opens the tenant's
    // own database, and only ever on this explicit click (or the Usage &
    // Analytics tab's own first-open below). See
    // tenantOperationalSnapshot()'s docblock.
    const btn  = $('#btnLoadOpSnapshot');
    const orig = btn.html();
    btn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm me-1"></span> '+<?= tj('Loading...') ?>+'');

    $.ajax({
        url: '/actions/superadmin_tenant_operational_snapshot.php',
        method: 'POST', dataType: 'json',
        data: { _csrf: SA_CSRF_TOKEN, tenant_id: TENANT_ID }
    }).done(function (res) {
        if (res && res.success) {
            $('#opShops').text(res.shops);
            $('#opProducts').text(res.records.products);
            $('#opCustomers').text(res.records.customers);
            $('#opInvoices').text(res.records.invoices);
            $('#opSnapshotWrap').removeClass('d-none');
            $('#opSnapshotEmpty').addClass('d-none');
        } else {
            Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: (res && res.message) || <?= tj('Could not read shop/record counts.') ?> });
        }
    }).fail(function (xhr) {
        let msg = 'Could not read shop/record counts.';
        try { const j = JSON.parse(xhr.responseText); if (j && j.message) msg = j.message; } catch (e) {}
        Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: msg });
    }).always(function () {
        btn.prop('disabled', false).html(orig);
    });
}

// Usage & Analytics tab opens with everything still unloaded (same "on
// demand, not kept automatically" discipline the buttons themselves
// document) — but making a superadmin click three separate buttons just to
// see the tab's own content the first time is friction with no safety
// benefit, so the first tab-open fires all three for them. Guarded so
// switching back to this tab later never silently re-fetches — the buttons
// remain there for that.
let usageTabLoaded = false;
const usageTabBtn = document.getElementById('tab-btn-usage');
// Deleted tenants render an empty Usage & Analytics tab (no database left to
// read — same reason Usage & Limits/Users/Shops & Records don't render their
// cards at all for one) so there is nothing to auto-load and no buttons to
// find; TENANT_DELETED short-circuits before touching any of them.
if (usageTabBtn && !TENANT_DELETED) {
    usageTabBtn.addEventListener('shown.bs.tab', function () {
        if (usageTabLoaded) return;
        usageTabLoaded = true;
        checkUsage();
        loadUsers();
        loadOperationalSnapshot();
    });
}

function openPosMoreModal() {
    // POS Advanced / Restaurant POS render from POS_ADVANCED/RESTAURANT_POS
    // (already known — plain control-DB reads, same data the main grid
    // itself renders from) the instant the dialog opens. Simple Mode and
    // Shop Mode each wait on an on-demand fetch — same discipline as
    // loadUsers(): these are the third and fifth things on this page that
    // briefly open the tenant's own database, and only ever on this
    // explicit click. See tenantPosSimpleModeStatus()'s and
    // tenantShopModeStatus()'s docblocks.
    Swal.fire({ title: <?= tj('Point of Sale — More') ?>, html: <?= tj('Loading current status…') ?>, showConfirmButton: false, didOpen: () => Swal.showLoading() });

    $.when(
        $.ajax({
            url: '/actions/superadmin_tenant_pos_simple_mode.php',
            method: 'POST', dataType: 'json',
            data: { _csrf: SA_CSRF_TOKEN, tenant_id: TENANT_ID, action: 'status' }
        }),
        $.ajax({
            url: '/actions/superadmin_tenant_shop_mode.php',
            method: 'POST', dataType: 'json',
            data: { _csrf: SA_CSRF_TOKEN, tenant_id: TENANT_ID, action: 'status' }
        }),
        $.ajax({
            url: '/actions/superadmin_tenant_advanced_product.php',
            method: 'POST', dataType: 'json',
            data: { _csrf: SA_CSRF_TOKEN, tenant_id: TENANT_ID, action: 'status' }
        }),
        $.ajax({
            url: '/actions/superadmin_tenant_advanced_customer.php',
            method: 'POST', dataType: 'json',
            data: { _csrf: SA_CSRF_TOKEN, tenant_id: TENANT_ID, action: 'status' }
        }),
        $.ajax({
            url: '/actions/superadmin_tenant_advanced_supplier.php',
            method: 'POST', dataType: 'json',
            data: { _csrf: SA_CSRF_TOKEN, tenant_id: TENANT_ID, action: 'status' }
        }),
        $.ajax({
            url: '/actions/superadmin_tenant_supplier_access.php',
            method: 'POST', dataType: 'json',
            data: { _csrf: SA_CSRF_TOKEN, tenant_id: TENANT_ID, action: 'status' }
        })
    ).done(function (r1, r2, r3, r4, r5, r6) {
        const res = r1[0], shopRes = r2[0], advProdRes = r3[0], advCustRes = r4[0], advSuppRes = r5[0], supAccessRes = r6[0];
        if (!res || !res.success) {
            Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: (res && res.message) || <?= tj('Could not read Simple Mode status for this tenant.') ?> });
            return;
        }
        if (!shopRes || !shopRes.success) {
            Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: (shopRes && shopRes.message) || <?= tj('Could not read Shop Mode status for this tenant.') ?> });
            return;
        }
        if (!advProdRes || !advProdRes.success) {
            Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: (advProdRes && advProdRes.message) || <?= tj('Could not read Advanced Product status for this tenant.') ?> });
            return;
        }
        if (!advCustRes || !advCustRes.success) {
            Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: (advCustRes && advCustRes.message) || <?= tj('Could not read Advanced Customer status for this tenant.') ?> });
            return;
        }
        if (!advSuppRes || !advSuppRes.success) {
            Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: (advSuppRes && advSuppRes.message) || <?= tj('Could not read Advanced Supplier status for this tenant.') ?> });
            return;
        }
        if (!supAccessRes || !supAccessRes.success) {
            Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: (supAccessRes && supAccessRes.message) || <?= tj('Could not read Supplier Access status for this tenant.') ?> });
            return;
        }
        function subFeatureBlock(id, label, description, state) {
            var badge = state.available ? '' : '<span class="badge mt-1" style="background:#6c757d;color:#fff">' + state.reason + '</span>';
            var disabled = state.available ? '' : ' disabled';
            return '<div class="form-check mb-3 pb-3 border-bottom text-start">'
                + '<input class="form-check-input" type="checkbox" id="' + id + '"' + (state.enabled ? ' checked' : '') + disabled + '>'
                + '<label class="form-check-label fw-semibold" for="' + id + '">' + label + '</label>'
                + '<div class="text-muted small">' + description + '</div>'
                + badge
                + '</div>';
        }
        Swal.fire({
            title: <?= tj('Point of Sale — More') ?>,
            html: '<div class="text-start">'
                + subFeatureBlock('saPosAdvancedEnabled', 'POS Advanced',
                    'Multi-register/till management, selling price tiers, and the customer loyalty points program.', POS_ADVANCED)
                + subFeatureBlock('saRestaurantPosEnabled', 'Restaurant POS',
                    'Floors/Tables, Kitchen Display, Modifier Groups and table Reservations for a restaurant/hybrid warehouse.', RESTAURANT_POS)
                + '<div class="form-check mb-3 pb-3 border-bottom">'
                + '<input class="form-check-input" type="checkbox" id="saPosSimpleEnabled"' + (res.enabled ? ' checked' : '') + '>'
                + '<label class="form-check-label fw-semibold" for="saPosSimpleEnabled">'+<?= tj('Simple Mode') ?>+'</label>'
                + '<div class="text-muted small">'+<?= tj('Display-only preference for a small shop with no accountant — hides the accounting-style menus/reports and swaps the dashboard chart to a plain Bought vs Sold view. The ledger keeps posting normally either way. Superadmin-only — the tenant\'s own admin cannot change this themselves.') ?>+'</div>'
                + '</div>'
                + '<div class="form-check mb-3 pb-3 border-bottom">'
                + '<input class="form-check-input" type="checkbox" id="saShopModeEnabled"' + (shopRes.enabled ? ' checked' : '') + '>'
                + '<label class="form-check-label fw-semibold" for="saShopModeEnabled">'+<?= tj('Shop Mode') ?>+'</label>'
                + '<div class="text-muted small">'+<?= tj('Forces every screen to say "Shop"/"Duka" instead of "Warehouse"/"Ghala", even if this tenant also has Projects on (which would otherwise keep Warehouse wording outside the POS terminal itself). Leave unchecked to use the automatic default: Shop wording everywhere once Projects is off for this tenant, Warehouse wording otherwise. Superadmin-only — the tenant\'s own admin cannot change this themselves.') ?>+'</div>'
                + '</div>'
                + '<div class="form-check mb-3 pb-3 border-bottom">'
                + '<input class="form-check-input" type="checkbox" id="saAdvancedProductEnabled"' + (advProdRes.enabled ? ' checked' : '') + '>'
                + '<label class="form-check-label fw-semibold" for="saAdvancedProductEnabled">'+<?= tj('Advanced Product') ?>+'</label>'
                + '<div class="text-muted small">'+<?= tj('Shows the full Add/Edit Product form (SKU, Barcode, Tax, Wholesale Price, Brand/Manufacturer/Warranty, per-warehouse stock grid, etc.) even while this tenant is on Simple Mode, which normally trims the form down to the essentials for a small shop. Has no effect unless Simple Mode is also on. Superadmin-only — the tenant\'s own admin cannot change this themselves.') ?>+'</div>'
                + '</div>'
                + '<div class="form-check mb-3 pb-3 border-bottom">'
                + '<input class="form-check-input" type="checkbox" id="saAdvancedCustomerEnabled"' + (advCustRes.enabled ? ' checked' : '') + '>'
                + '<label class="form-check-label fw-semibold" for="saAdvancedCustomerEnabled">'+<?= tj('Advanced Customer') ?>+'</label>'
                + '<div class="text-muted small">'+<?= tj('Shows the full Add/Edit Customer form (Company details, Category, full structured Address, Tax ID/VAT/WHT, Bank details, etc.) even while this tenant is on Simple Mode, which normally trims customer registration down to Name/Phone/Credit Limit/Notes. Has no effect unless Simple Mode is also on. Superadmin-only.') ?>+'</div>'
                + '</div>'
                + '<div class="form-check mb-3 pb-3 border-bottom">'
                + '<input class="form-check-input" type="checkbox" id="saAdvancedSupplierEnabled"' + (advSuppRes.enabled ? ' checked' : '') + '>'
                + '<label class="form-check-label fw-semibold" for="saAdvancedSupplierEnabled">'+<?= tj('Advanced Supplier') ?>+'</label>'
                + '<div class="text-muted small">'+<?= tj('Shows the full Add/Edit Supplier form (Company details, Category, full structured Address, Tax ID/VAT/WHT) even while this tenant is on Simple Mode. Bank Name/Account stay visible either way — a shop still needs to pay its suppliers. Has no effect unless Simple Mode is also on. Superadmin-only.') ?>+'</div>'
                + '</div>'
                + '<div class="form-check">'
                + '<input class="form-check-input" type="checkbox" id="saSupplierAccessEnabled"' + (supAccessRes.enabled ? ' checked' : '') + '>'
                + '<label class="form-check-label fw-semibold" for="saSupplierAccessEnabled">'+<?= tj('Supplier Access') ?>+'</label>'
                + '<div class="text-muted small">'+<?= tj('Makes Suppliers visible (dashboard button, nav, the simplified supplier list/profile — same simplified shape as Customer) AND lets the tenant record Supplier Payments against them, even without the full Procurement module. Other Procurement-only screens (Bills, Purchase Orders, RFQ, GRN, etc.) stay off until Procurement itself is enabled. Has no effect if Procurement is already on. Superadmin-only.') ?>+'</div>'
                + '</div>'
                + '</div>',
            showCancelButton: true,
            confirmButtonText: <?= tj('Save') ?>,
            preConfirm: function () {
                return {
                    posAdvanced: document.getElementById('saPosAdvancedEnabled').checked,
                    restaurantPos: document.getElementById('saRestaurantPosEnabled').checked,
                    simple: document.getElementById('saPosSimpleEnabled').checked,
                    shopMode: document.getElementById('saShopModeEnabled').checked,
                    advancedProduct: document.getElementById('saAdvancedProductEnabled').checked,
                    advancedCustomer: document.getElementById('saAdvancedCustomerEnabled').checked,
                    advancedSupplier: document.getElementById('saAdvancedSupplierEnabled').checked,
                    supplierAccess: document.getElementById('saSupplierAccessEnabled').checked
                };
            }
        }).then(function (result) {
            if (!result.isConfirmed) return;
            // Switching Restaurant POS on: show shops already set to Restaurant/Hybrid first.
            confirmRestaurantShops(result.value.restaurantPos && !RESTAURANT_POS.enabled, function () {
            $.when(
                $.ajax({
                    url: '/actions/superadmin_tenant_features.php',
                    method: 'POST', dataType: 'json',
                    data: {
                        _csrf: SA_CSRF_TOKEN, tenant_id: TENANT_ID,
                        features: {
                            pos_advanced: result.value.posAdvanced ? 1 : 0,
                            restaurant_pos: result.value.restaurantPos ? 1 : 0
                        }
                    }
                }),
                $.ajax({
                    url: '/actions/superadmin_tenant_pos_simple_mode.php',
                    method: 'POST', dataType: 'json',
                    data: {
                        _csrf: SA_CSRF_TOKEN, tenant_id: TENANT_ID, action: 'set',
                        enabled: result.value.simple ? 1 : 0,
                        // Always locked — the tenant's own admin never manages
                        // this themselves, superadmin-only by design.
                        locked: 1
                    }
                }),
                $.ajax({
                    url: '/actions/superadmin_tenant_shop_mode.php',
                    method: 'POST', dataType: 'json',
                    data: {
                        _csrf: SA_CSRF_TOKEN, tenant_id: TENANT_ID, action: 'set',
                        enabled: result.value.shopMode ? 1 : 0
                    }
                }),
                $.ajax({
                    url: '/actions/superadmin_tenant_advanced_product.php',
                    method: 'POST', dataType: 'json',
                    data: {
                        _csrf: SA_CSRF_TOKEN, tenant_id: TENANT_ID, action: 'set',
                        enabled: result.value.advancedProduct ? 1 : 0,
                        // Always locked — same superadmin-only discipline as Simple Mode.
                        locked: 1
                    }
                }),
                $.ajax({
                    url: '/actions/superadmin_tenant_advanced_customer.php',
                    method: 'POST', dataType: 'json',
                    data: {
                        _csrf: SA_CSRF_TOKEN, tenant_id: TENANT_ID, action: 'set',
                        enabled: result.value.advancedCustomer ? 1 : 0,
                        locked: 1
                    }
                }),
                $.ajax({
                    url: '/actions/superadmin_tenant_advanced_supplier.php',
                    method: 'POST', dataType: 'json',
                    data: {
                        _csrf: SA_CSRF_TOKEN, tenant_id: TENANT_ID, action: 'set',
                        enabled: result.value.advancedSupplier ? 1 : 0,
                        locked: 1
                    }
                }),
                $.ajax({
                    url: '/actions/superadmin_tenant_supplier_access.php',
                    method: 'POST', dataType: 'json',
                    data: {
                        _csrf: SA_CSRF_TOKEN, tenant_id: TENANT_ID, action: 'set',
                        enabled: result.value.supplierAccess ? 1 : 0,
                        locked: 1
                    }
                })
            ).done(function (r1, r2, r3, r4, r5, r6, r7) {
                var res1 = r1[0], res2 = r2[0], res3 = r3[0], res4 = r4[0], res5 = r5[0], res6 = r6[0], res7 = r7[0];
                if (res1 && res1.success && res2 && res2.success && res3 && res3.success && res4 && res4.success && res5 && res5.success && res6 && res6.success && res7 && res7.success) {
                    Swal.fire({ icon: 'success', title: <?= tj('Saved') ?>, text: <?= tj('Point of Sale settings updated.') ?>, timer: 1800, showConfirmButton: false })
                        .then(function () { window.location.reload(); });
                } else {
                    var msg = [
                        !res1 || !res1.success ? (res1 && res1.message) : null,
                        !res2 || !res2.success ? (res2 && res2.message) : null,
                        !res3 || !res3.success ? (res3 && res3.message) : null,
                        !res4 || !res4.success ? (res4 && res4.message) : null,
                        !res5 || !res5.success ? (res5 && res5.message) : null,
                        !res6 || !res6.success ? (res6 && res6.message) : null,
                        !res7 || !res7.success ? (res7 && res7.message) : null
                    ].filter(Boolean).join(' ') || <?= tj('Could not save.') ?>;
                    Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: msg });
                }
            }).fail(function () {
                Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: <?= tj('Could not save.') ?> });
            });
            });
        });
    }).fail(function (xhr) {
        let msg = 'Could not read Simple Mode status for this tenant.';
        try { const j = JSON.parse(xhr.responseText); if (j && j.message) msg = j.message; } catch (e) {}
        Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: msg });
    });
}

// restaurant_plan.md Phase 0.1 — when Restaurant POS is being switched ON, list
// the tenant's shops whose stored POS Mode is already Restaurant/Hybrid (they
// change behaviour the moment the module is on) and ask before saving.
// Read-only lookup; no shop is changed. Any other save goes straight through.
function confirmRestaurantShops(turningOn, proceed) {
    if (!turningOn) { proceed(); return; }
    $.ajax({
        url: '/actions/superadmin_tenant_restaurant_shops.php',
        method: 'POST', dataType: 'json',
        data: { _csrf: SA_CSRF_TOKEN, tenant_id: TENANT_ID }
    }).done(function (res) {
        const shops = (res && res.success && res.shops) ? res.shops : [];
        if (!shops.length) { proceed(); return; }
        const list = shops.map(function (s) {
            return $('<div>').text(s.warehouse_name).html() + ' — <strong>' + (s.pos_mode === 'hybrid' ? <?= tj('Hybrid') ?> : <?= tj('Restaurant') ?>) + '</strong>';
        }).join('<br>');
        Swal.fire({
            icon: 'warning',
            title: <?= tj('These shops are already set to Restaurant/Hybrid') ?>,
            html: '<div class="text-start">'+<?= tj('Once Restaurant POS is on, they will show restaurant features straight away:') ?>+'<br><br>'
                + list + '<br><br>'+<?= tj('Other shops stay Retail. You can change a shop\'s POS Mode later on its Shops page.') ?>+'</div>',
            showCancelButton: true,
            confirmButtonColor: '#0d6efd',
            confirmButtonText: <?= tj('Continue and save') ?>
        }).then(function (r) { if (r.isConfirmed) proceed(); });
    }).fail(function () {
        // Lookup failed — never block the save over a warning.
        proceed();
    });
}


function doSuspend() {
    Swal.fire({
        title: <?= tj('Suspend this tenant?') ?>,
        text: <?= tj('They will be locked out immediately. No data is deleted, and no other tenant is affected.') ?>,
        icon: 'warning', input: 'text', inputPlaceholder: <?= tj('Reason (optional)') ?>,
        showCancelButton: true, confirmButtonColor: '#0d6efd', confirmButtonText: <?= tj('Suspend') ?>
    }).then(r => { if (r.isConfirmed) postAction({ action: 'suspend', reason: r.value || '' }, 'Suspended'); });
}

function doApproveBms() {
    Swal.fire({
        title: <?= tj('Approve Smart BMS?') ?>, text: <?= tj('The company opens now, its free trial starts today, and the owner is emailed.') ?>,
        icon: 'question', showCancelButton: true, confirmButtonColor: '#0d6efd', confirmButtonText: <?= tj('Approve') ?>
    }).then(r => { if (r.isConfirmed) postAction({ action: 'approve_bms' }, 'Approved'); });
}

function doDeclineBms() {
    Swal.fire({
        title: <?= tj('Decline Smart BMS?') ?>,
        text: <?= tj('The company stays locked. The owner is emailed a link to continue with Smart POS instead.') ?>,
        icon: 'warning', input: 'text', inputPlaceholder: <?= tj('Reason shown to the owner (optional)') ?>,
        showCancelButton: true, confirmButtonColor: '#0d6efd', confirmButtonText: <?= tj('Decline') ?>
    }).then(r => { if (r.isConfirmed) postAction({ action: 'decline_bms', reason: r.value || '' }, 'Declined'); });
}

function doActivate() {
    Swal.fire({
        title: <?= tj('Reactivate this tenant?') ?>, text: <?= tj('Their system becomes available again immediately.') ?>,
        icon: 'question', showCancelButton: true, confirmButtonColor: '#0d6efd', confirmButtonText: <?= tj('Activate') ?>
    }).then(r => { if (r.isConfirmed) postAction({ action: 'activate' }, 'Reactivated'); });
}

function doDelete() {
    Swal.fire({
        title: <?= tj('Delete this tenant permanently?') ?>,
        html: ''+<?= tj('This') ?>+' <strong>'+<?= tj('destroys their entire database') ?>+'</strong> — '+<?= tj('every invoice, ledger entry,') ?>+' '
            + ''+<?= tj('employee record and document.') ?>+' <strong>'+<?= tj('It cannot be undone.') ?>+'</strong><br><br>'
            + ''+<?= tj('Type') ?>+' <code>' + $('<div>').text(TENANT_NAME).html() + '</code> '+<?= tj('to confirm:') ?>+'',
        icon: 'warning', input: 'text', inputPlaceholder: <?= tj('Company name') ?>,
        showCancelButton: true, confirmButtonColor: '#dc3545', confirmButtonText: <?= tj('Yes, delete permanently') ?>,
        preConfirm: function (v) {
            if ((v || '').trim() !== TENANT_NAME.trim()) {
                Swal.showValidationMessage(<?= tj('The name does not match.') ?>);
                return false;
            }
            return v;
        }
    }).then(r => { if (r.isConfirmed) postAction({ action: 'delete', confirm_name: r.value }, 'Deleted', 'tenants.php'); });
}

// Typed confirmation on all three below as well. Archiving destroys nothing,
// but it does cut a real company off today — and purging and releasing an
// address are both one-way.
function confirmByName(opts, payload, okTitle, go) {
    Swal.fire(Object.assign({
        input: 'text', inputPlaceholder: <?= tj('Company name') ?>, showCancelButton: true,
        preConfirm: function (v) {
            if ((v || '').trim() !== TENANT_NAME.trim()) {
                Swal.showValidationMessage(<?= tj('The name does not match.') ?>);
                return false;
            }
            return v;
        }
    }, opts)).then(r => {
        if (r.isConfirmed) postAction(Object.assign({ confirm_name: r.value }, payload), okTitle, go);
    });
}

function doArchive() {
    confirmByName({
        title: <?= tj('Archive this tenant?') ?>,
        html: ''+<?= tj('They are locked out immediately and disappear from the tenant list.') ?>+'<br><br>'
            + '<strong>'+<?= tj('No data is deleted') ?>+'</strong> — '+<?= tj('their database stays exactly as it is, and') ?>+' '
            + ''+<?= tj('Reactivate brings them back at any time.') ?>+'<br><br>'
            + ''+<?= tj('Type') ?>+' <code>' + $('<div>').text(TENANT_NAME).html() + '</code> '+<?= tj('to confirm:') ?>+'',
        icon: 'question', confirmButtonText: <?= tj('Archive') ?>
    }, { action: 'archive' }, 'Archived', 'tenants.php');
}

function doReleaseSubdomain() {
    confirmByName({
        title: <?= tj('Release this address?') ?>,
        html: '<code>' + $('<div>').text(TENANT_SUBDOMAIN).html() + '</code> '+<?= tj('becomes available for a') ?>+' '
            + ''+<?= tj('new company to claim.') ?>+'<br><br>'
            + '<span style="color:#b02a37;">'+<?= tj('Old emails, bookmarks and printed documents that still') ?>+' '
            + ''+<?= tj('point at this address would then reach') ?>+' <strong>'+<?= tj('a different business') ?>+'</strong>.</span><br><br>'
            + <?= tj('This company\'s record and history are kept.') ?>+'<br><br>'
            + ''+<?= tj('Type') ?>+' <code>' + $('<div>').text(TENANT_NAME).html() + '</code> '+<?= tj('to confirm:') ?>+'',
        icon: 'warning', confirmButtonColor: '#dc3545', confirmButtonText: <?= tj('Release the address') ?>
    }, { action: 'release_subdomain' }, 'Address released');
}

function doPurge() {
    confirmByName({
        title: <?= tj('Remove from the registry?') ?>,
        html: <?= tj('The database is already gone. This removes the row itself, so this company no longer ') ?>
            + ''+<?= tj('appears anywhere in the panel.') ?>+'<br><br>'
            + ''+<?= tj('The') ?>+' <strong>'+<?= tj('audit log keeps the record') ?>+'</strong> '+<?= tj('of what was done.') ?>+'<br>'
            + ''+<?= tj('The address') ?>+' <code>' + $('<div>').text(TENANT_SUBDOMAIN).html() + '</code> becomes '
            + ''+<?= tj('available again.') ?>+'<br><br>'
            + '<strong>'+<?= tj('This cannot be undone.') ?>+'</strong><br><br>'
            + ''+<?= tj('Type') ?>+' <code>' + $('<div>').text(TENANT_NAME).html() + '</code> '+<?= tj('to confirm:') ?>+'',
        icon: 'warning', confirmButtonColor: '#dc3545', confirmButtonText: <?= tj('Remove permanently') ?>
    }, { action: 'purge' }, 'Removed', 'tenants.php');
}

// Remove the tenant ↔ BJP customer link (customer_subscription_plan.md Phase 3).
document.getElementById('btnVendorUnlink')?.addEventListener('click', function () {
    Swal.fire({ title: <?= tj('Remove this link?') ?>, text: <?= tj('Paid BJP invoices will no longer extend this tenant until it is linked again.') ?>,
        icon: 'warning', showCancelButton: true, confirmButtonColor: '#dc3545', confirmButtonText: <?= tj('Remove link') ?> })
    .then(r => {
        if (!r.isConfirmed) return;
        const fd = new FormData();
        fd.append('_csrf', <?= json_encode(csrf_token()) ?>); fd.append('tenant_id', '<?= (int)$id ?>'); fd.append('action', 'unlink');
        fetch('/actions/superadmin_tenant_vendor_customer.php', { method: 'POST', body: fd })
            .then(x => x.json())
            .then(j => j.success ? Swal.fire({ icon: 'success', title: j.message, timer: 1800, showConfirmButton: false }).then(() => location.reload())
                                 : Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: j.message }))
            .catch(() => Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: <?= tj('Server error. Please try again.') ?> }));
    });
});

document.addEventListener('click', function (e) {
    const b = e.target.closest('[data-resolve-alert]');
    if (!b) return;
    b.disabled = true;
    const fd = new FormData();
    fd.append('_csrf', <?= json_encode(csrf_token()) ?>); fd.append('action', 'resolve_alert'); fd.append('alert_id', b.dataset.resolveAlert);
    fetch('/actions/superadmin_tenant_vendor_customer.php', { method: 'POST', body: fd })
        .then(r => r.json()).then(j => { if (j.success) location.reload(); else { b.disabled = false; Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: j.message }); } })
        .catch(() => { b.disabled = false; });
});

// Context-aware tab auto-open — open Billing tab for payment/subscription events
(function () {
    const openTab = <?= json_encode($openTab ?? 'overview') ?>;
    if (openTab && openTab !== 'overview') {
        const btnId = 'tab-btn-' + openTab;
        const el = document.getElementById(btnId);
        if (el) {
            // Defer slightly so Bootstrap has time to initialise
            setTimeout(function () {
                const tab = new bootstrap.Tab(el);
                tab.show();
                el.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
            }, 120);
        }
    }
})();
</script>
</body>
</html>
