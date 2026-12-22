<?php
require_once __DIR__ . '/../../core/i18n_boot.php'; // t() safety net (see core/i18n_boot.php)
/**
 * app/superadmin/tenants.php — the tenant lifecycle panel.
 *
 * Reads ONLY the control database. It never opens a tenant's database, so no
 * company's business data can appear here — the panel manages accounts, it does
 * not look inside them.
 */
require_once __DIR__ . '/../../core/tenant_admin.php';
require_once __DIR__ . '/../../core/superadmin_ui.php';
require_once __DIR__ . '/../../helpers.php';
require_once __DIR__ . '/../../core/platform_settings.php';
require_once __DIR__ . '/../../core/superadmin_tenants_report.php';

requireSuperadmin();

$me      = currentSuperadmin();
$stats   = ['active' => 0, 'trial' => 0, 'suspended' => 0, 'archived' => 0, 'deleted' => 0, 'total' => 0];
$tenants = [];
$dbError = null;

try {
    $stats   = tenantStats();
    $tenants = listTenants();
} catch (Throwable $e) {
    error_log('superadmin tenants: ' . $e->getMessage());
    $dbError = t('The tenant registry could not be read.');
}

// Build distinct filter option lists from the loaded data
$allIndustries = $allCountries = $allSizes = [];
foreach ($tenants as $t) {
    if (!empty($t['industry']))    $allIndustries[$t['industry']] = true;
    if (!empty($t['country']))     $allCountries[$t['country']]   = true;
    if (!empty($t['company_size'])) $allSizes[$t['company_size']] = true;
}
ksort($allIndustries); ksort($allCountries); ksort($allSizes);

/**
 * Unified "Expires" badge — shows what matters for every tenant state.
 *
 * trial          → trial end date with days-left urgency colouring
 * active (paid)  → subscription end date
 * suspended      → why it was suspended (trial / subscription / manual)
 * deleted        → —
 */
function expiresBadge(
    ?string $trialEndsAt,
    ?string $subscriptionEndsAt,
    string  $status,
    ?string $suspensionReason = null,
    ?string $graceUntil = null
): string {
    // Grace period: trial/subscription already expired but not yet suspended
    if ($graceUntil !== null && in_array($status, ['trial', 'active'], true)) {
        $graceDays = (int)floor((strtotime($graceUntil) - strtotime('today')) / 86400);
        $label = $status === 'trial' ? t('Trial') : 'Sub';
        if ($graceDays <= 0) return '<span class="badge bg-warning text-dark"><i class="bi bi-hourglass me-1"></i>' . $label . ' grace ends today</span>';
        if ($graceDays <= 3) return '<span class="badge bg-warning text-dark"><i class="bi bi-hourglass me-1"></i>' . $label . ' grace: ' . $graceDays . 'd left</span>';
        return '<span class="badge bg-warning text-dark"><i class="bi bi-hourglass me-1"></i>' . $label . ' grace: ' . $graceDays . 'd</span>';
    }

    if ($status === 'trial') {
        // Was a plain em-dash, which read as "nothing to see". A running
        // tenant with no end date is the opposite: it never expires, and on
        // the live platform that was EVERY active tenant.
        if ($trialEndsAt === null) return '<span class="badge bg-warning text-dark"><i class="bi bi-infinity me-1"></i>' . t('No expiry') . '</span>';
        $daysLeft = (int)floor((strtotime($trialEndsAt) - time()) / 86400);
        $date = date('d M Y', strtotime($trialEndsAt));
        if ($daysLeft < 0)   return '<span class="badge bg-danger">' . t('Trial expired') . '</span>';
        if ($daysLeft === 0) return '<span class="badge bg-danger">' . t('Trial ends today') . '</span>';
        // Within the standard 14-day window — show friendly "days remaining for testing"
        if ($daysLeft <= 3)  return '<span class="badge bg-danger">' . $daysLeft . 'd remaining for testing</span>';
        if ($daysLeft <= 7)  return '<span class="badge bg-warning text-dark">' . $daysLeft . 'd remaining for testing</span>';
        if ($daysLeft <= 14) return '<span class="badge bg-info text-dark">' . $daysLeft . ' days remaining for testing</span>';
        // Extended beyond 14 days
        return '<span class="badge bg-info text-dark">' . t('Trial') . ' · ' . $date . ' (' . $daysLeft . 'd)</span>';
    }
    if ($status === 'active') {
        // subscription_ends_at is set from the last recorded payment's ends_at
        if ($subscriptionEndsAt === null) return '<span class="badge bg-warning text-dark"><i class="bi bi-infinity me-1"></i>' . t('No expiry') . '</span>';
        $daysLeft = (int)floor((strtotime($subscriptionEndsAt) - time()) / 86400);
        $date = date('d M Y', strtotime($subscriptionEndsAt));
        if ($daysLeft < 0)   return '<span class="badge bg-danger">' . t('Expired') . ' ' . $date . '</span>';
        if ($daysLeft <= 7)  return '<span class="badge bg-warning text-dark">' . t('Expires') . ' ' . $date . ' (' . $daysLeft . 'd)</span>';
        if ($daysLeft <= 30) return '<span class="badge bg-success">' . t('Expires') . ' ' . $date . ' (' . $daysLeft . 'd)</span>';
        return '<span class="badge bg-success">' . t('Expires') . ' ' . $date . '</span>';
    }
    if ($status === 'suspended') {
        if ($suspensionReason === 'trial_expired') {
            $date = $trialEndsAt ? date('d M Y', strtotime($trialEndsAt)) : '?';
            return '<span class="badge bg-danger"><i class="bi bi-hourglass-split me-1"></i>' . t('Trial ended') . ' ' . $date . '</span>';
        }
        if ($suspensionReason === 'subscription_expired') {
            $date = $subscriptionEndsAt ? date('d M Y', strtotime($subscriptionEndsAt)) : '?';
            return '<span class="badge bg-danger"><i class="bi bi-credit-card me-1"></i>' . t('Sub ended') . ' ' . $date . '</span>';
        }
        return '<span class="badge bg-secondary">' . t('Manually suspended') . '</span>';
    }
    return '<span class="text-muted">—</span>';
}

/** Last-active badge — colour by dormancy. */
function lastActiveBadge(?string $lastActiveAt): string
{
    if ($lastActiveAt === null) return '<span class="text-muted small">' . t('Never') . '</span>';
    $days = (int)floor((time() - strtotime($lastActiveAt)) / 86400);
    if ($days <= 7)  return '<span class="badge bg-success-subtle text-success">' . $days . 'd ago</span>';
    if ($days <= 30) return '<span class="badge bg-warning-subtle text-warning">' . $days . 'd ago</span>';
    return '<span class="badge bg-danger-subtle text-danger">' . t('Dormant') . ' ' . $days . 'd</span>';
}

/** Status badge — blue scale only, per .claude/ui-constants.md §UI-1. */
function saBadge(string $status): string
{
    $map = [
        'active'    => ['#0d6efd', '#fff'],
        'trial'     => ['#cfe2ff', '#084298'],
        'suspended' => ['#6c757d', '#fff'],
        // Grey like suspended, not red like deleted: nothing was destroyed.
        'archived'  => ['#495057', '#fff'],
        'deleted'   => ['#dc3545', '#fff'],
    ];
    [$bg, $fg] = $map[$status] ?? ['#e9ecef', '#495057'];
    return '<span class="badge" style="background:' . $bg . ';color:' . $fg . '">'
         . htmlspecialchars(ucfirst($status), ENT_QUOTES, 'UTF-8') . '</span>';
}

// ── Download PDF (2026-12-22): every tenant as plain text, keyed by id. The browser
// picks the ones the filters and search are showing (assets/js/superadmin_tenants_pdf.js).
$planNames  = $tenants ? saTenantPlanNames() : [];
$pdfRows    = [];
foreach ($tenants as $t) {
    $expires = expiresBadge($t['trial_ends_at'] ?? null, $t['subscription_ends_at'] ?? null, (string)$t['status'],
                            $t['suspension_reason'] ?? null, $t['grace_until'] ?? null);
    $pdfRows[(int)$t['id']] = saTenantReportRow($t, $planNames, $expires);
}
$logoSetting = getPlatformSetting('platform_logo_url', '');
$pdfReport = [
    'platform' => [
        'name'    => getPlatformSetting('platform_name', 'BMS Platform'),
        'tagline' => getPlatformSetting('platform_tagline', ''),
        'website' => getPlatformSetting('platform_public_url', ''),
        'email'   => getPlatformSetting('support_email', getPlatformSetting('from_email', '')),
        // Same origin (relative) or a full https address; anything else is left out.
        'logo'    => preg_match('#^https://#i', $logoSetting) ? $logoSetting
                   : ($logoSetting !== '' && !preg_match('#^[a-z]+:#i', $logoSetting) ? '/' . ltrim($logoSetting, '/') : ''),
    ],
    'printed_by'   => trim((string)($me['name'] ?? '')) ?: (string)($me['email'] ?? t('System')),
    'printed_role' => t('Superadmin'),
    'brand'        => t('Powered By BJP Technologies') . ' © ' . date('Y') . t(', All Rights Reserved'),
    'today'        => date('d M Y'),
    'this_month'   => date('Y-m'),
    'filename'     => 'Tenants_Report_' . date('Y-m-d') . '.pdf',
    'labels'       => [
        'title' => t('Tenants Report'), 'showing' => t('Showing'), 'all' => t('All statuses'),
        'date' => t('Date'), 'website' => t('Website'), 'email' => t('Email'),
        'printed_by' => t('This document was Printed by'), 'on' => 'on',
        'page' => t('Page'), 'of' => t('of'), 'empty' => t('No matching records.'), 'no_data' => t('No data'),
        'other_plans' => t('Other plans'),
        'chart_plan' => t('Tenants by plan'), 'chart_activity' => t('Last used BMS'),
        'cards' => [
            'total' => t('Tenants in this report'), 'active' => t('Active (paying)'), 'trial' => t('On trial'),
            'suspended' => t('Suspended'), 'closed' => t('Closed & archived'), 'new_month' => t('New this month'),
        ],
        'activity' => [
            'week' => t('In the last 7 days'), 'month' => t('8 to 30 days ago'),
            'dormant' => t('Over 30 days ago'), 'never' => t('Never used'),
        ],
        'cols' => [
            'sno' => t('No.'), 'company' => t('Company'), 'subdomain' => t('Subdomain'), 'plan' => t('Plan'),
            'status' => t('Status'), 'owner' => t('Owner'), 'phone' => t('Phone'), 'country' => t('Country'),
            'expires' => t('Expires'), 'last_active' => t('Last Active'), 'created' => t('Created'),
        ],
        'industry' => t('Industry'), 'country' => t('Country'), 'size' => t('Size'), 'search' => t('Search'),
        'preparing' => t('Preparing the PDF...'), 'failed' => t('The PDF could not be prepared. Check your internet and try again.'),
    ],
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<link rel="icon" type="image/png" href="<?= saUrl('assets/images/favicon.png') ?>">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex,nofollow">
<title><?= t('Tenants | Platform Administration') ?></title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<link href="https://cdn.datatables.net/1.13.7/css/dataTables.bootstrap5.min.css" rel="stylesheet">
<style>
    body { background: #fff; font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; }
    .stat-card { background: #e7f0ff; border: 1px solid #b6ccfe; border-radius: 8px; }
    .stat-card .value { font-size: 1.75rem; font-weight: 600; }
    @media (max-width: 767px) { #tableWrap { display: none; } }
    @media (min-width: 768px) { #cardView { display: none; } }
</style>
</head>
<body>

<?php renderSuperadminHeader('tenants', $me); ?>

<div class="container-fluid p-3">

    <?php if ($dbError): ?>
        <div class="alert alert-danger"><i class="bi bi-exclamation-triangle me-1"></i><?= safe_output($dbError, '') ?></div>
    <?php endif; ?>

    <div class="row g-2 mb-3">
        <?php foreach ([
            'active'    => ['Active', 'bi-check-circle'],
            'trial'     => ['Trial', 'bi-hourglass-split'],
            'suspended' => ['Suspended', 'bi-pause-circle'],
            'archived'  => ['Archived', 'bi-archive'],
            'deleted'   => ['Closed', 'bi-x-circle'],
        ] as $key => [$label, $icon]): ?>
        <div class="col-6 col-md-2 col-lg">
            <div class="stat-card p-3">
                <div class="text-muted small"><i class="bi <?= $icon ?> text-primary me-1"></i><?= $label ?></div>
                <div class="value"><?= (int)($stats[$key] ?? 0) ?></div>
            </div>
        </div>
        <?php endforeach; ?>
    </div>

    <div class="d-flex align-items-center justify-content-between mb-2 flex-wrap gap-2">
        <h6 class="mb-0"><i class="bi bi-building text-primary me-1"></i> <?= t('Tenants (') ?><span id="visibleCount"><?= count($tenants) ?></span>)</h6>
        <div class="d-flex gap-2 flex-wrap align-items-center">
            <!-- Defaults to "Open accounts". The live panel reached 8 closed
                 rows out of 11, so "All statuses" made the list a graveyard
                 rather than a picture of the business. Closed rows are one
                 click away, never hidden for good. -->
            <select id="filterStatus" class="form-select form-select-sm w-auto">
                <option value="live" selected><?= t('Open accounts') ?></option>
                <option value=""><?= t('All statuses') ?></option>
                <option value="active"><?= t('Active') ?></option>
                <option value="trial"><?= t('Trial') ?></option>
                <option value="suspended"><?= t('Suspended') ?></option>
                <option value="archived"><?= t('Archived') ?></option>
                <option value="deleted"><?= t('Closed') ?></option>
            </select>
            <?php if ($allIndustries): ?>
            <select id="filterIndustry" class="form-select form-select-sm w-auto">
                <option value=""><?= t('All industries') ?></option>
                <?php foreach (array_keys($allIndustries) as $v): ?>
                <option value="<?= htmlspecialchars($v, ENT_QUOTES) ?>"><?= htmlspecialchars(ucfirst($v), ENT_QUOTES) ?></option>
                <?php endforeach; ?>
            </select>
            <?php endif; ?>
            <?php if ($allCountries): ?>
            <select id="filterCountry" class="form-select form-select-sm w-auto">
                <option value=""><?= t('All countries') ?></option>
                <?php foreach (array_keys($allCountries) as $v): ?>
                <option value="<?= htmlspecialchars($v, ENT_QUOTES) ?>"><?= htmlspecialchars($v, ENT_QUOTES) ?></option>
                <?php endforeach; ?>
            </select>
            <?php endif; ?>
            <?php if ($allSizes): ?>
            <select id="filterSize" class="form-select form-select-sm w-auto">
                <option value=""><?= t('All sizes') ?></option>
                <?php foreach (array_keys($allSizes) as $v): ?>
                <option value="<?= htmlspecialchars($v, ENT_QUOTES) ?>"><?= htmlspecialchars($v, ENT_QUOTES) ?></option>
                <?php endforeach; ?>
            </select>
            <?php endif; ?>
            <input type="search" id="tblSearch" class="form-control form-control-sm w-auto" placeholder="<?= htmlspecialchars(t('Search…')) ?>">
            <button class="btn btn-sm btn-outline-secondary" id="btnExportCsv" title="<?= htmlspecialchars(t('Export filtered view to CSV')) ?>">
                <i class="bi bi-download me-1"></i> CSV
            </button>
            <?php if ($tenants): ?>
            <button class="btn btn-sm btn-outline-primary text-nowrap" id="btnDownloadPdf" title="<?= htmlspecialchars(t('Download the tenants shown as a PDF')) ?>">
                <i class="bi bi-file-earmark-pdf me-1"></i> <?= t('Download PDF') ?>
            </button>
            <?php endif; ?>
            <a href="<?= saUrl('tenants/new') ?>" class="btn btn-sm btn-primary text-nowrap">
                <i class="bi bi-plus-circle me-1"></i> <?= t('New company') ?>
            </a>
        </div>
    </div>
    <div id="filterChips" class="d-flex flex-wrap gap-1 mb-2" style="min-height:0"></div>

    <?php if (!$tenants && !$dbError): ?>
        <div class="text-center text-muted py-5">
            <i class="bi bi-inbox fs-1 d-block mb-2"></i>
            <?= t('No tenants registered yet.') ?>
            <div class="mt-3">
                <a href="<?= saUrl('tenants/new') ?>" class="btn btn-primary btn-sm">
                    <i class="bi bi-plus-circle me-1"></i> <?= t('Register the first company') ?>
                </a>
            </div>
        </div>
    <?php else: ?>

    <div id="tableWrap" class="table-responsive">
        <table id="tenantTable" class="table table-sm align-middle" style="width:100%">
            <thead>
                <tr>
                    <th style="width:2rem"><input type="checkbox" id="chkAll" class="form-check-input" title="<?= htmlspecialchars(t('Select all visible')) ?>"></th>
                    <th>#</th><th><?= t('Company') ?></th><th><?= t('Subdomain') ?></th><th><?= t('Status') ?></th>
                    <th><?= t('Owner') ?></th><th><?= t('Expires') ?></th><th><?= t('Last Active') ?></th>
                    <th><?= t('Created') ?></th><th class="text-end"><?= t('Actions') ?></th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($tenants as $t): ?>
                <?php
                $ownerName = trim(($t['owner_first_name'] ?? '') . ' ' . ($t['owner_last_name'] ?? ''));
                $ownerDisplay = $ownerName !== '' ? $ownerName : safe_output($t['owner_email'], '');
                ?>
                <tr data-status="<?= htmlspecialchars($t['status'], ENT_QUOTES) ?>"
                    data-industry="<?= htmlspecialchars(strtolower($t['industry'] ?? ''), ENT_QUOTES) ?>"
                    data-country="<?= htmlspecialchars($t['country'] ?? '', ENT_QUOTES) ?>"
                    data-size="<?= htmlspecialchars($t['company_size'] ?? '', ENT_QUOTES) ?>"
                    data-id="<?= (int)$t['id'] ?>">
                    <td><input type="checkbox" class="form-check-input row-chk" value="<?= (int)$t['id'] ?>"></td>
                    <td><?= (int)$t['id'] ?></td>
                    <td>
                        <a href="<?= saUrl('tenants/view') ?>?id=<?= (int)$t['id'] ?>" class="fw-semibold text-decoration-none">
                            <?= safe_output($t['company_name'], '') ?>
                        </a>
                        <?php if (!empty($t['industry'])): ?><br><small class="text-muted"><?= safe_output($t['industry'], '') ?></small><?php endif; ?>
                    </td>
                    <td><code><?= safe_output($t['subdomain'], '') ?></code></td>
                    <td data-order="<?= safe_output($t['status'], '') ?>"><?= saBadge((string)$t['status']) ?></td>
                    <td>
                        <?= htmlspecialchars($ownerDisplay, ENT_QUOTES, 'UTF-8') ?>
                        <?php if (!empty($t['owner_phone'])): ?><br><small class="text-muted"><?= safe_output($t['owner_phone'], '') ?></small><?php endif; ?>
                    </td>
                    <td data-order="<?= htmlspecialchars($t['trial_ends_at'] ?? ($t['subscription_ends_at'] ?? ''), ENT_QUOTES) ?>">
                        <?= expiresBadge($t['trial_ends_at'] ?? null, $t['subscription_ends_at'] ?? null, (string)$t['status'], $t['suspension_reason'] ?? null, $t['grace_until'] ?? null) ?>
                    </td>
                    <td data-order="<?= htmlspecialchars($t['last_active_at'] ?? '', ENT_QUOTES) ?>">
                        <?= lastActiveBadge($t['last_active_at'] ?? null) ?>
                    </td>
                    <td><?= date('d M Y', strtotime((string)$t['created_at'])) ?></td>
                    <td class="text-end"><?= tenantActionMenu($t) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <!-- P8 — Bulk action bar -->
    <div id="bulkBar" class="d-none position-sticky bottom-0 bg-white border-top py-2 px-2 shadow d-flex align-items-center gap-2 flex-wrap" style="z-index:100">
        <span class="text-muted small me-1"><span id="bulkCount">0</span> selected</span>
        <button class="btn btn-sm btn-outline-primary" id="btnBulkActivate">
            <i class="bi bi-play-circle me-1"></i> <?= t('Activate') ?>
        </button>
        <button class="btn btn-sm btn-outline-warning" id="btnBulkSuspend">
            <i class="bi bi-pause-circle me-1"></i> <?= t('Suspend') ?>
        </button>
        <button class="btn btn-sm btn-outline-secondary" id="btnBulkExport">
            <i class="bi bi-download me-1"></i> <?= t('Export CSV') ?>
        </button>
        <button class="btn btn-sm btn-link text-muted ms-auto" id="btnBulkClear">
            <i class="bi bi-x-circle me-1"></i> <?= t('Clear') ?>
        </button>
    </div>
    <!-- /P8 -->

    <div id="cardView" class="row g-2">
        <?php foreach ($tenants as $t): ?>
        <div class="col-12">
            <div class="card border-0 shadow-sm">
                <div class="card-body p-3">
                    <div class="d-flex justify-content-between align-items-start">
                        <div class="fw-bold"><?= safe_output($t['company_name'], '') ?></div>
                        <?= saBadge((string)$t['status']) ?>
                    </div>
                    <div><code><?= safe_output($t['subdomain'], '') ?></code></div>
                    <small class="text-muted"><?= safe_output($t['owner_email'], '') ?></small>
                </div>
                <div class="card-footer bg-white border-top p-0">
                    <div style="display:flex;flex-wrap:nowrap;gap:4px;padding:6px;">
                        <a class="btn btn-sm btn-outline-primary" style="flex:1;padding:3px 4px;font-size:.72rem"
                           href="<?= saUrl('tenants/view') ?>?id=<?= (int)$t['id'] ?>"><i class="bi bi-eye"></i></a>
                        <?php if ($t['status'] === 'suspended'): ?>
                        <button class="btn btn-sm btn-outline-primary" style="flex:1;padding:3px 4px;font-size:.72rem"
                                onclick="doActivate(<?= (int)$t['id'] ?>)"><i class="bi bi-play-circle"></i></button>
                        <?php elseif ($t['status'] !== 'deleted'): ?>
                        <button class="btn btn-sm btn-outline-primary" style="flex:1;padding:3px 4px;font-size:.72rem"
                                onclick="doSuspend(<?= (int)$t['id'] ?>)"><i class="bi bi-pause-circle"></i></button>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
    </div>

    <?php endif; ?>
</div>

<?php
/** Gear dropdown, per .claude/ui-constants.md §UI-5. */
function tenantActionMenu(array $t): string
{
    $id   = (int)$t['id'];
    $name = htmlspecialchars((string)$t['company_name'], ENT_QUOTES, 'UTF-8');
    $items  = '<li><a class="dropdown-item py-2 rounded" href="' . saUrl('tenants/view') . '?id=' . $id . '">'
            . '<i class="bi bi-eye text-primary me-2"></i> ' . t('View') . '</a></li>';

    if ($t['status'] === 'deleted') {
        // Nothing can be done to a deleted tenant: its database is gone.
        $items .= '<li><span class="dropdown-item py-2 text-muted disabled">'
                . '<i class="bi bi-slash-circle me-2"></i> ' . t('Closed') . '</span></li>';
    } else {
        // Archived behaves like suspended here: nothing was destroyed, so the
        // one useful action is bringing them back.
        if ($t['status'] === 'suspended' || $t['status'] === 'archived') {
            $items .= '<li><button class="dropdown-item py-2 rounded" onclick="doActivate(' . $id . ')">'
                    . '<i class="bi bi-play-circle text-primary me-2"></i> ' . t('Activate') . '</button></li>';
        } else {
            $items .= '<li><button class="dropdown-item py-2 rounded" onclick="doSuspend(' . $id . ')">'
                    . '<i class="bi bi-pause-circle text-primary me-2"></i> ' . t('Suspend') . '</button></li>';
        }
        $items .= '<li><hr class="dropdown-divider"></li>'
                . '<li><button class="dropdown-item py-2 rounded text-danger" '
                . 'onclick="doDelete(' . $id . ', \'' . str_replace("'", "\\'", $name) . '\')">'
                . '<i class="bi bi-trash text-danger me-2"></i> ' . t('Delete') . '</button></li>';
    }

    return '<div class="dropdown d-flex justify-content-end">'
         . '<button class="btn btn-sm btn-outline-primary dropdown-toggle shadow-sm px-2" type="button" '
         . 'data-bs-toggle="dropdown" aria-expanded="false"><i class="bi bi-gear-fill me-1"></i></button>'
         . '<ul class="dropdown-menu dropdown-menu-end shadow border-0 p-2">' . $items . '</ul></div>';
}
?>

<script src="https://cdn.jsdelivr.net/npm/jquery@3.7.1/dist/jquery.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.datatables.net/1.13.7/js/jquery.dataTables.min.js"></script>
<script src="https://cdn.datatables.net/1.13.7/js/dataTables.bootstrap5.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script src="<?= htmlspecialchars(saUrl('assets/js/superadmin_tenants_pdf.js'), ENT_QUOTES, 'UTF-8') ?>?v=<?= @filemtime(__DIR__ . '/../../assets/js/superadmin_tenants_pdf.js') ?>"></script>
<script>
// Named SA_CSRF_TOKEN, not CSRF_TOKEN: header.php is the canonical
// declarer of the latter, and tests/test_csrf_token_redeclaration_cli.php
// forbids any page under app/ from shadowing it. These pages never include
// header.php, but keeping the invariant absolute is safer than exempting them.
const SA_CSRF_TOKEN = '<?= csrf_token() ?>';
$.ajaxSetup({ headers: { 'X-CSRF-Token': SA_CSRF_TOKEN } });

let table = null;
if (document.getElementById('tenantTable')) {
    table = $('#tenantTable').DataTable({
        responsive: false,
        scrollX: true,
        pageLength: 25,
        order: [[0, 'desc']],
        dom: 'rtip',
        columnDefs: [{ orderable: false, targets: -1 }],
        language: { emptyTable: <?= tj('No records found.') ?>, zeroRecords: <?= tj('No matching records.') ?> }
    });
    $('#tblSearch').on('keyup', function () { table.search(this.value).draw(); });

    // Multi-filter: status, industry, country, size
    function applyFilters() {
        const fStatus   = $('#filterStatus').val()   || '';
        const fIndustry = ($('#filterIndustry').val() || '').toLowerCase();
        const fCountry  = $('#filterCountry').val()  || '';
        const fSize     = $('#filterSize').val()     || '';
        let visible = 0;
        table.rows().every(function () {
            const node    = $(this.node());
            const status  = node.data('status')   || '';
            const industry= (node.data('industry') || '').toLowerCase();
            const country = node.data('country')  || '';
            const size    = node.data('size')      || '';
            // 'live' is the default view: everything that is not closed or
            // archived. Any other value is an exact status match as before.
            const statusOk = fStatus === ''      ? true
                           : fStatus === 'live'  ? (status !== 'deleted' && status !== 'archived')
                           : status === fStatus;
            const show = statusOk
                      && (!fIndustry || industry === fIndustry)
                      && (!fCountry  || country  === fCountry)
                      && (!fSize     || size      === fSize);
            node.toggle(show);
            if (show) visible++;
        });
        $('#visibleCount').text(visible);
        renderChips(fStatus, fIndustry, fCountry, fSize);
    }

    function renderChips(fStatus, fIndustry, fCountry, fSize) {
        const chips = [];
        if (fStatus)   chips.push({ label: <?= tj('Status: ') ?> + fStatus,   clear: function () { $('#filterStatus').val('').trigger('change'); } });
        if (fIndustry) chips.push({ label: <?= tj('Industry: ') ?> + fIndustry, clear: function () { $('#filterIndustry').val('').trigger('change'); } });
        if (fCountry)  chips.push({ label: <?= tj('Country: ') ?> + fCountry,  clear: function () { $('#filterCountry').val('').trigger('change'); } });
        if (fSize)     chips.push({ label: <?= tj('Size: ') ?> + fSize,        clear: function () { $('#filterSize').val('').trigger('change'); } });
        const $c = $('#filterChips').empty();
        chips.forEach(function (chip, i) {
            $('<span class="badge bg-primary-subtle text-primary border border-primary-subtle" style="cursor:pointer;font-size:.8rem">'
                + chip.label + ' &times;</span>')
                .on('click', chip.clear).appendTo($c);
        });
    }

    $('#filterStatus, #filterIndustry, #filterCountry, #filterSize').on('change', applyFilters);
    // Apply the selected default ("Open accounts") when the page opens, so the list,
    // its count, the CSV and the PDF all match what the filter says (2026-12-22).
    applyFilters();

    // CSV Export — only visible (non-hidden) rows
    $('#btnExportCsv').on('click', function () {
        const rows  = [];
        const heads = [];
        $('#tenantTable thead th').each(function (i, th) {
            const t = $(th).text().trim();
            if (i < $(th).closest('table').find('thead th').length - 1) heads.push(t);
        });
        rows.push(heads.map(function (h) { return '"' + h.replace(/"/g, '""') + '"'; }).join(','));
        table.rows().every(function () {
            const node = $(this.node());
            if (!node.is(':visible')) return;
            const cols = [];
            node.find('td').each(function (i, td) {
                if (i < node.find('td').length - 1) {
                    cols.push('"' + $(td).text().trim().replace(/\s+/g, ' ').replace(/"/g, '""') + '"');
                }
            });
            rows.push(cols.join(','));
        });
        const csv  = rows.join('\n');
        const blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' });
        const url  = URL.createObjectURL(blob);
        const a    = document.createElement('a');
        a.href     = url;
        a.download = 'tenants_' + new Date().toISOString().slice(0,10) + '.csv';
        document.body.appendChild(a);
        a.click();
        document.body.removeChild(a);
        URL.revokeObjectURL(url);
    });

    // Download PDF (2026-12-22) — every tenant the filters and search are showing,
    // on every page of the table, in the table's current order.
    const SA_TENANT_PDF = <?= json_encode(['report' => $pdfReport, 'rows' => (object)$pdfRows], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;
    $('#btnDownloadPdf').on('click', function () {
        const R = SA_TENANT_PDF.report, L = R.labels;
        const rows = [];
        table.rows({ search: 'applied', order: 'applied' }).nodes().each(function (node) {
            if (node.style.display === 'none') return;           // hidden by the filters above
            const r = SA_TENANT_PDF.rows[$(node).data('id')];
            if (r) rows.push(r);
        });
        const pick = function (sel) {
            const $s = $(sel);
            return $s.length && $s.val() ? $s.find('option:selected').text().trim() : '';
        };
        const filters = [L.showing + ': ' + (pick('#filterStatus') || L.all)];
        const extra = [];
        if (pick('#filterIndustry')) extra.push(L.industry + ': ' + pick('#filterIndustry'));
        if (pick('#filterCountry'))  extra.push(L.country + ': ' + pick('#filterCountry'));
        if (pick('#filterSize'))     extra.push(L.size + ': ' + pick('#filterSize'));
        const q = ($('#tblSearch').val() || '').trim();
        if (q) extra.push(L.search + ': "' + q + '"');
        if (extra.length) filters.push(extra.join(' · '));

        // Same wording as the printed footer: "22 Dec, 2026 at 14:51:32"
        const d = new Date(), p2 = function (n) { return String(n).padStart(2, '0'); };
        const mon = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'][d.getMonth()];
        R.printed_at = p2(d.getDate()) + ' ' + mon + ', ' + d.getFullYear() + ' at '
                     + p2(d.getHours()) + ':' + p2(d.getMinutes()) + ':' + p2(d.getSeconds());

        const $btn = $(this).prop('disabled', true);
        Swal.fire({ title: L.preparing, allowOutsideClick: false, didOpen: function () { Swal.showLoading(); } });
        window.SaTenantsPdf.download(R, rows, filters).then(function () {
            Swal.close();
        }).catch(function (e) {
            console.error(e);
            Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: L.failed });
        }).finally(function () { $btn.prop('disabled', false); });
    });
}

// P8 — Bulk actions
(function () {
    function selectedIds() {
        const ids = [];
        document.querySelectorAll('.row-chk:checked').forEach(function (cb) {
            if (cb.closest('tr') && !cb.closest('tr').classList.contains('d-none')
                && cb.closest('tr').style.display !== 'none') {
                ids.push(parseInt(cb.value, 10));
            }
        });
        return ids;
    }

    function updateBulkBar() {
        const ids = selectedIds();
        const bar = document.getElementById('bulkBar');
        if (ids.length > 0) {
            bar.classList.remove('d-none');
        } else {
            bar.classList.add('d-none');
        }
        document.getElementById('bulkCount').textContent = ids.length;
    }

    // Select-all checkbox
    document.getElementById('chkAll').addEventListener('change', function () {
        const checked = this.checked;
        document.querySelectorAll('.row-chk').forEach(function (cb) {
            const row = cb.closest('tr');
            if (!row) return;
            if (row.style.display === 'none') return;
            cb.checked = checked;
        });
        updateBulkBar();
    });

    // Individual row checkboxes
    document.addEventListener('change', function (e) {
        if (e.target && e.target.classList.contains('row-chk')) {
            if (!e.target.checked) document.getElementById('chkAll').checked = false;
            updateBulkBar();
        }
    });

    function doBulk(action) {
        const ids = selectedIds();
        if (!ids.length) return;
        const label = action === 'suspend' ? 'suspend' : 'activate';
        Swal.fire({
            title: <?= tj('Bulk ') ?> + label + '?',
            text: ids.length + ' tenant' + (ids.length > 1 ? 's' : '') + ' will be ' + label + 'd.',
            icon: 'warning',
            showCancelButton: true,
            confirmButtonColor: '#0d6efd',
            confirmButtonText: <?= tj('Yes, ') ?> + label + ' all'
        }).then(function (r) {
            if (!r.isConfirmed) return;
            $.ajax({
                url: '/actions/superadmin_bulk_action.php',
                method: 'POST',
                dataType: 'json',
                data: { _csrf: SA_CSRF_TOKEN, action: action, tenant_ids: ids }
            }).done(function (res) {
                if (res && res.success) {
                    Swal.fire({ icon: 'success', title: <?= tj('Done') ?>,
                        text: <?= tj('OK: ') ?> + res.ok_count + ' · Failed: ' + res.fail_count,
                        timer: 2500, showConfirmButton: false });
                    setTimeout(function () { window.location.reload(); }, 2500);
                } else {
                    Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: (res && res.message) || <?= tj('Bulk action failed.') ?> });
                }
            }).fail(function () { Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: <?= tj('Server error.') ?> }); });
        });
    }

    document.getElementById('btnBulkActivate').addEventListener('click', function () { doBulk('activate'); });
    document.getElementById('btnBulkSuspend').addEventListener('click', function () { doBulk('suspend'); });
    document.getElementById('btnBulkClear').addEventListener('click', function () {
        document.querySelectorAll('.row-chk, #chkAll').forEach(function (cb) { cb.checked = false; });
        updateBulkBar();
    });

    // Bulk CSV export — same rows as the filtered table
    document.getElementById('btnBulkExport').addEventListener('click', function () {
        const ids = selectedIds();
        if (!ids.length) return;
        document.getElementById('btnExportCsv').click(); // reuse existing export logic (visibleCount already only shows filtered)
    });
})();

function postAction(data, successTitle) {
    return $.ajax({
        url: '/actions/superadmin_tenant_action.php',
        method: 'POST',
        dataType: 'json',
        data: Object.assign({ _csrf: SA_CSRF_TOKEN }, data)
    }).done(function (res) {
        if (res && res.success) {
            Swal.fire({ icon: 'success', title: successTitle, text: res.message,
                        timer: 1800, showConfirmButton: false });
            setTimeout(function () { window.location.reload(); }, 1800);
        } else {
            Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: (res && res.message) || <?= tj('Action failed.') ?> });
        }
    }).fail(function (xhr) {
        let msg = 'Action failed.';
        try { const j = JSON.parse(xhr.responseText); if (j && j.message) msg = j.message; } catch (e) {}
        Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: msg });
    });
}

function doSuspend(id) {
    Swal.fire({
        title: <?= tj('Suspend this tenant?') ?>,
        text: <?= tj('They will be locked out of their system immediately. No data is deleted, and no other tenant is affected.') ?>,
        icon: 'warning',
        input: 'text',
        inputPlaceholder: <?= tj('Reason (optional)') ?>,
        showCancelButton: true,
        confirmButtonColor: '#0d6efd',
        confirmButtonText: <?= tj('Suspend') ?>
    }).then(r => {
        if (r.isConfirmed) postAction({ action: 'suspend', tenant_id: id, reason: r.value || '' }, 'Suspended');
    });
}

function doActivate(id) {
    Swal.fire({
        title: <?= tj('Reactivate this tenant?') ?>,
        text: <?= tj('Their system becomes available again immediately.') ?>,
        icon: 'question',
        showCancelButton: true,
        confirmButtonColor: '#0d6efd',
        confirmButtonText: <?= tj('Activate') ?>
    }).then(r => {
        if (r.isConfirmed) postAction({ action: 'activate', tenant_id: id }, 'Reactivated');
    });
}

function doDelete(id, name) {
    // Typed confirmation. The server re-checks this against the stored company
    // name, so the dialog is a courtesy, not the actual guard.
    Swal.fire({
        title: <?= tj('Delete this tenant permanently?') ?>,
        html: ''+<?= tj('This') ?>+' <strong>'+<?= tj('destroys their entire database') ?>+'</strong> — '+<?= tj('every invoice, ledger entry,') ?>+' '
            + ''+<?= tj('employee record and document.') ?>+' <strong>'+<?= tj('It cannot be undone.') ?>+'</strong><br><br>'
            + ''+<?= tj('Type') ?>+' <code>' + $('<div>').text(name).html() + '</code> '+<?= tj('to confirm:') ?>+'',
        icon: 'warning',
        input: 'text',
        inputPlaceholder: <?= tj('Company name') ?>,
        showCancelButton: true,
        confirmButtonColor: '#dc3545',
        confirmButtonText: <?= tj('Yes, delete permanently') ?>,
        preConfirm: function (value) {
            if ((value || '').trim() !== name.trim()) {
                Swal.showValidationMessage(<?= tj('The name does not match.') ?>);
                return false;
            }
            return value;
        }
    }).then(r => {
        if (r.isConfirmed) postAction({ action: 'delete', tenant_id: id, confirm_name: r.value }, 'Deleted');
    });
}
</script>
</body>
</html>
