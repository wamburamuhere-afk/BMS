<?php
require_once __DIR__ . '/../../core/i18n_boot.php'; // t() safety net (see core/i18n_boot.php)
/**
 * app/superadmin/dashboard.php — the platform panel's real landing page.
 *
 * Before this file, index.php redirected straight to tenants.php — a list, not
 * an overview. This is the overview: fleet-wide counts, growth and module
 * adoption charts, an operational "requires attention" feed, quick actions, and
 * recent operator activity.
 *
 * Control database ONLY — like every other page in this panel, it never opens a
 * tenant's own database (tenantUsageSnapshotFor() stays a one-tenant, on-demand,
 * explicit-click operation per core/tenant_quotas.php; a dashboard that looped it
 * over every tenant on every load would be exactly the "constant" use its own
 * docblock rules out).
 */
require_once __DIR__ . '/../../core/tenant_admin.php';
require_once __DIR__ . '/../../core/superadmin_ui.php';
require_once __DIR__ . '/../../helpers.php';

requireSuperadmin();

$me = currentSuperadmin();

$stats = ['active' => 0, 'trial' => 0, 'suspended' => 0, 'deleted' => 0, 'total' => 0];
$error = null;
try {
    $stats = tenantStats();
} catch (Throwable $e) {
    error_log('superadmin dashboard (stats): ' . $e->getMessage());
    $error = t('The tenant registry could not be read.');
}

// ── Monthly time-series helper, last 12 months ──────────────────────────────
// Every growth/retention/health metric below has the same shape: "count of
// rows from some event log, bucketed by month, last 12 months, zero-filled
// for months with no rows". One helper, one query per metric, so a missing
// table or column costs only that one series (never the whole dashboard) —
// same discipline as the "requires attention" feed above it.
$growthLabels = [];
for ($i = 11; $i >= 0; $i--) { $growthLabels[] = date('M', strtotime("-{$i} months")); }

function saMonthlySeries(string $dateCol, string $table, string $where = '1=1'): array
{
    $data = array_fill(0, 12, 0);
    try {
        $st = getControlPdo()->query("
            SELECT DATE_FORMAT($dateCol, '%Y-%m') AS ym, COUNT(*) AS n
            FROM $table
            WHERE ($where) AND $dateCol >= DATE_SUB(DATE_FORMAT(CURDATE(), '%Y-%m-01'), INTERVAL 11 MONTH)
            GROUP BY ym
        ");
        $raw = [];
        foreach ($st as $r) { $raw[$r['ym']] = (int)$r['n']; }
        for ($i = 11; $i >= 0; $i--) {
            $data[11 - $i] = $raw[date('Y-m', strtotime("-{$i} months"))] ?? 0;
        }
    } catch (Throwable $e) {
        error_log("superadmin dashboard (monthly series $table): " . $e->getMessage());
    }
    return $data;
}

// New signups per month.
$growthData = saMonthlySeries('created_at', 'tenants');

// Churned (deleted) per month — tenants carries no deleted_at, so this reads
// the audit trail instead, which is also the more historically accurate
// source: a tenant deleted and its slot reused would still show correctly
// here, whereas a status column only ever holds the current state.
$churnedData = saMonthlySeries('created_at', 'tenant_admin_log', "action = 'delete'");

// Suspended per month — same reasoning: tenants.suspended_at only holds the
// LATEST suspension, so a tenant suspended twice would undercount here if we
// read the table directly instead of the log.
$suspendedData = saMonthlySeries('created_at', 'tenant_admin_log', "action = 'suspend'");

// Net cumulative tenants retained — running total of signups minus churn, up
// to and including each month. Deliberately NOT "active tenants": a
// suspended-but-not-deleted tenant still counts as retained here, since we
// have no historical record of when a tenant was in which status (only the
// CURRENT status and a created_at/suspended_at pair) — reconstructing a true
// "active at time X" series would need status-change history this schema
// does not keep. Labelled honestly on the chart for exactly that reason.
$cumulativeData = [];
$running = 0;
for ($i = 0; $i < 12; $i++) {
    $running += $growthData[$i] - $churnedData[$i];
    $cumulativeData[] = $running;
}
// Anchor the running total to the tenants that already existed before this
// 12-month window opened, so month 1 reads as "total so far", not "signups
// this month" relabelled.
try {
    $before = (int)getControlPdo()->query("
        SELECT COUNT(*) FROM tenants
        WHERE created_at < DATE_SUB(DATE_FORMAT(CURDATE(), '%Y-%m-01'), INTERVAL 11 MONTH)
    ")->fetchColumn();
    $before -= (int)getControlPdo()->query("
        SELECT COUNT(*) FROM tenant_admin_log
        WHERE action = 'delete'
          AND created_at < DATE_SUB(DATE_FORMAT(CURDATE(), '%Y-%m-01'), INTERVAL 11 MONTH)
    ")->fetchColumn();
    foreach ($cumulativeData as &$v) { $v += $before; }
    unset($v);
} catch (Throwable $e) {
    error_log('superadmin dashboard (cumulative baseline): ' . $e->getMessage());
}

// Failed/rolled-back provisioning attempts per month — an onboarding-
// reliability trend, distinct from the point-in-time list already shown in
// the "requires attention" feed above.
$failedProvisioningData = saMonthlySeries('created_at', 'tenant_provisioning_log', "status IN ('failed','rolled_back')");

// Blocked signup attempts per month — same outcome filter already used by
// the "requires attention" signup-abuse category, just trended monthly
// instead of listed for the last 24 hours.
$blockedSignupsData = saMonthlySeries('created_at', 'registration_attempts', "outcome IN ('rejected','throttled')");

$newLast30 = 0;
try {
    $newLast30 = (int)getControlPdo()
        ->query("SELECT COUNT(*) FROM tenants WHERE created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)")
        ->fetchColumn();
} catch (Throwable $e) {
    error_log('superadmin dashboard (new30): ' . $e->getMessage());
}

// ── Module adoption across live tenants ─────────────────────────────────────
$featureLabels = [];
$featureData   = [];
$featuresSetup = false;
try {
    if (featureTablesReady()) {
        $pf = platformFeatures();
        usort($pf, fn($a, $b) => $b['tenants_using'] <=> $a['tenants_using']);
        foreach ($pf as $f) {
            $featureLabels[] = $f['label'];
            $featureData[]   = (int)$f['tenants_using'];
        }
    } else {
        $featuresSetup = true;
    }
} catch (Throwable $e) {
    error_log('superadmin dashboard (features): ' . $e->getMessage());
}

// ── System requires attention ───────────────────────────────────────────────
// Each category is its own try/catch so one missing/broken table costs the
// dashboard that one category, never the whole page — same discipline
// tenant_view.php already uses for entitlements vs. identity.
$attention = [];

try {
    $rows = getControlPdo()->query("
        SELECT ml.tenant_id, ml.subdomain, t.company_name, ml.migration_name, ml.created_at
        FROM tenant_migration_log ml
        JOIN (
            SELECT tenant_id, migration_name, MAX(id) AS max_id
            FROM tenant_migration_log
            GROUP BY tenant_id, migration_name
        ) latest ON latest.max_id = ml.id
        JOIN tenants t ON t.id = ml.tenant_id AND t.status != 'deleted'
        WHERE ml.status = 'failed'
        ORDER BY ml.created_at DESC
    ")->fetchAll();

    // Only a migration file that STILL EXISTS on disk is something an operator
    // can act on — a since-removed file (a cleaned-up throwaway, a renamed
    // migration) has nothing left to fix and would just be permanent noise.
    $migDir = dirname(__DIR__, 2) . '/migrations/tenant/';
    $items = [];
    foreach ($rows as $r) {
        if (is_file($migDir . basename((string)$r['migration_name']))) {
            $items[] = $r;
        }
    }
    if ($items) {
        $attention['migrations'] = [
            'title' => t('Tenants with a failing migration'),
            'icon'  => 'bi-exclamation-octagon',
            'color' => 'danger',
            'items' => $items,
        ];
    }
} catch (Throwable $e) {
    error_log('superadmin dashboard (migrations): ' . $e->getMessage());
}

try {
    $rows = getControlPdo()->query("
        SELECT tenant_id, subdomain, step, status, created_at
        FROM tenant_provisioning_log
        WHERE status IN ('failed','rolled_back')
          AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
        ORDER BY created_at DESC
        LIMIT 30
    ")->fetchAll();
    if ($rows) {
        $attention['provisioning'] = [
            'title' => t('Provisioning attempts that failed (30d)'),
            'icon'  => 'bi-x-octagon',
            'color' => 'danger',
            'items' => $rows,
        ];
    }
} catch (Throwable $e) {
    error_log('superadmin dashboard (provisioning): ' . $e->getMessage());
}

// In grace period — trial or subscription expired but within the 7-day grace window
try {
    $rows = getControlPdo()->query("
        SELECT id AS tenant_id, company_name, subdomain, owner_email,
               status, trial_ends_at, subscription_ends_at, grace_until,
               DATEDIFF(grace_until, CURDATE()) AS grace_days_left
        FROM tenants
        WHERE status IN ('trial','active')
          AND grace_until IS NOT NULL
          AND grace_until >= CURDATE()
        ORDER BY grace_until ASC
        LIMIT 30
    ")->fetchAll();
    if ($rows) {
        $attention['in_grace'] = [
            'title' => t('Tenants in grace period — awaiting payment or extension'),
            'icon'  => 'bi-hourglass-split',
            'color' => 'warning',
            'items' => $rows,
        ];
    }
} catch (Throwable $e) {
    error_log('superadmin dashboard (in grace): ' . $e->getMessage());
}

// Trial EXPIRED with grace window now CLOSED — should already be suspended by cron,
// but show here as a safety net in case the cron hasn't run yet today.
try {
    $rows = getControlPdo()->query("
        SELECT id, company_name, subdomain, owner_email, trial_ends_at, grace_until,
               DATEDIFF(NOW(), trial_ends_at) AS days_overdue
        FROM tenants
        WHERE status = 'trial' AND trial_ends_at < NOW()
          AND (grace_until IS NULL OR grace_until < CURDATE())
        ORDER BY trial_ends_at ASC
        LIMIT 30
    ")->fetchAll();
    if ($rows) {
        $attention['trial_expired'] = [
            'title' => 'Trials EXPIRED & grace ended — pending suspension',
            'icon'  => 'bi-hourglass-bottom',
            'color' => 'danger',
            'items' => $rows,
        ];
    }
} catch (Throwable $e) {
    error_log('superadmin dashboard (trial expired): ' . $e->getMessage());
}

// Trial expiring ≤ 3 days
try {
    $rows = getControlPdo()->query("
        SELECT id, company_name, subdomain, owner_email, trial_ends_at,
               DATEDIFF(trial_ends_at, NOW()) AS days_left
        FROM tenants
        WHERE status = 'trial' AND trial_ends_at >= NOW()
          AND trial_ends_at <= DATE_ADD(NOW(), INTERVAL 3 DAY)
        ORDER BY trial_ends_at ASC
        LIMIT 30
    ")->fetchAll();
    if ($rows) {
        $attention['trial_urgent'] = [
            'title' => t('Trials expiring in ≤ 3 days'),
            'icon'  => 'bi-clock-history',
            'color' => 'danger',
            'items' => $rows,
        ];
    }
} catch (Throwable $e) {
    error_log('superadmin dashboard (trial urgent): ' . $e->getMessage());
}

// Trial expiring 4–7 days
try {
    $rows = getControlPdo()->query("
        SELECT id, company_name, subdomain, owner_email, trial_ends_at,
               DATEDIFF(trial_ends_at, NOW()) AS days_left
        FROM tenants
        WHERE status = 'trial' AND trial_ends_at > DATE_ADD(NOW(), INTERVAL 3 DAY)
          AND trial_ends_at <= DATE_ADD(NOW(), INTERVAL 7 DAY)
        ORDER BY trial_ends_at ASC
        LIMIT 30
    ")->fetchAll();
    if ($rows) {
        $attention['trial_warning'] = [
            'title' => t('Trials expiring in 4–7 days'),
            'icon'  => 'bi-hourglass-split',
            'color' => 'warning',
            'items' => $rows,
        ];
    }
} catch (Throwable $e) {
    error_log('superadmin dashboard (trial warning): ' . $e->getMessage());
}

try {
    $rows = getControlPdo()->query("
        SELECT id, company_name, subdomain, owner_email,
               DATEDIFF(NOW(), suspended_at) AS days_suspended
        FROM tenants
        WHERE status = 'suspended' AND suspended_at <= DATE_SUB(NOW(), INTERVAL 14 DAY)
        ORDER BY suspended_at ASC
        LIMIT 30
    ")->fetchAll();
    if ($rows) {
        $attention['long_suspended'] = [
            'title' => t('Suspended 14+ days — reactivate or close out'),
            'icon'  => 'bi-pause-circle',
            'color' => 'secondary',
            'items' => $rows,
        ];
    }
} catch (Throwable $e) {
    error_log('superadmin dashboard (suspended): ' . $e->getMessage());
}

try {
    $rows = getControlPdo()->query("
        SELECT tenant_id, subdomain, detail, created_at
        FROM tenant_admin_log
        WHERE action = 'delete_partial'
          AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
        ORDER BY created_at DESC
        LIMIT 20
    ")->fetchAll();
    if ($rows) {
        $attention['delete_debris'] = [
            'title' => t('Deletions that left manual cleanup behind'),
            'icon'  => 'bi-exclamation-triangle',
            'color' => 'danger',
            'items' => $rows,
        ];
    }
} catch (Throwable $e) {
    error_log('superadmin dashboard (delete debris): ' . $e->getMessage());
}

try {
    $rows = getControlPdo()->query("
        SELECT ip_address, COUNT(*) AS attempts, MAX(created_at) AS last_attempt
        FROM registration_attempts
        WHERE outcome IN ('throttled','rejected')
          AND created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)
        GROUP BY ip_address
        HAVING attempts >= 3
        ORDER BY attempts DESC
        LIMIT 20
    ")->fetchAll();
    if ($rows) {
        $attention['signup_abuse'] = [
            'title' => 'Repeated blocked signup attempts (24h)',
            'icon'  => 'bi-shield-exclamation',
            'color' => 'dark',
            'items' => $rows,
        ];
    }
} catch (Throwable $e) {
    error_log('superadmin dashboard (signup abuse): ' . $e->getMessage());
}

// P7 — Overdue billing attention
try {
    $rows = getControlPdo()->query("
        SELECT id AS tenant_id, subdomain, company_name, payment_status, next_billing_date
          FROM tenants
         WHERE status = 'active' AND payment_status = 'overdue'
         ORDER BY next_billing_date ASC
         LIMIT 50
    ")->fetchAll();
    if ($rows) {
        $attention['billing_overdue'] = [
            'title' => t('Tenants with overdue payment'),
            'icon'  => 'bi-exclamation-circle',
            'color' => 'danger',
            'items' => $rows,
        ];
    }
} catch (Throwable $e) {
    error_log('superadmin dashboard (billing overdue): ' . $e->getMessage());
}

// P7 — Due in ≤7 days attention
try {
    $rows = getControlPdo()->query("
        SELECT id AS tenant_id, subdomain, company_name, payment_status, next_billing_date
          FROM tenants
         WHERE status = 'active'
           AND payment_status IN ('pending','current')
           AND next_billing_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 7 DAY)
         ORDER BY next_billing_date ASC
         LIMIT 50
    ")->fetchAll();
    if ($rows) {
        $attention['billing_due_soon'] = [
            'title' => t('Billing due in ≤7 days'),
            'icon'  => 'bi-calendar2-event',
            'color' => 'warning',
            'items' => $rows,
        ];
    }
} catch (Throwable $e) {
    error_log('superadmin dashboard (billing due soon): ' . $e->getMessage());
}

// Paid BJP subscription invoices the bridge could not apply by itself (core/vendor_bridge.php).
try {
    $rows = getControlPdo()->query("
        SELECT a.id AS alert_id, a.tenant_id, a.customer_id, a.invoice_ref, a.kind, a.message, a.created_at,
               t.company_name, t.subdomain
          FROM vendor_bridge_alerts a
          LEFT JOIN tenants t ON t.id = a.tenant_id
         WHERE a.resolved_at IS NULL
           AND a.kind <> 'possible_match'   -- decided by BJP staff on the Customers page, not here
         ORDER BY a.created_at DESC
         LIMIT 50
    ")->fetchAll();
    if ($rows) {
        $attention['bridge_alerts'] = [
            'title' => t('Paid BJP invoices waiting for a decision'),
            'icon'  => 'bi-receipt-cutoff',
            'color' => 'warning',
            'items' => $rows,
        ];
    }
} catch (Throwable $e) {
    // table not created yet (scripts/setup_control_db.php) — nothing to show
}

$attentionTotal = array_sum(array_map(fn($g) => count($g['items']), $attention));

// ── MRR calculation (P7) ────────────────────────────────────────────────────
$mrr = 0;
try {
    $r = getControlPdo()->query("
        SELECT SUM(
            CASE billing_cycle
                WHEN 'monthly' THEN billing_amount_tzs
                WHEN 'annual'  THEN billing_amount_tzs / 12
                ELSE 0
            END
        ) AS mrr
          FROM tenants
         WHERE status = 'active' AND billing_amount_tzs > 0
    ")->fetch();
    $mrr = (int)round((float)($r['mrr'] ?? 0));
} catch (Throwable $e) {
    error_log('superadmin dashboard (MRR): ' . $e->getMessage());
}

// ── Recent platform activity ────────────────────────────────────────────────
$recentLog = [];
try {
    $recentLog = tenantAdminLog(null, 12);
} catch (Throwable $e) {
    error_log('superadmin dashboard (recent log): ' . $e->getMessage());
}

// saTimeAgo() and saActionMeta() now live in core/tenant_admin.php, shared
// with app/superadmin/activity.php's full log view — required at the top of
// this file already.

/** One attention-list item's detail line, per category shape. */
function saAttentionItemHtml(string $key, array $it): string
{
    $tenantLink = isset($it['tenant_id']) && $it['tenant_id']
        ? saUrl('tenants/view') . '?id=' . (int)$it['tenant_id'] . '&from=dashboard&from_cat=' . urlencode($key)
        : null;

    switch ($key) {
        case 'migrations':
            $who  = safe_output($it['company_name'] ?? $it['subdomain'], 'Unknown tenant');
            $body = '<div class="fw-semibold small">' . $who . ' <span class="text-muted fw-normal">(' . safe_output($it['subdomain'], '') . ')</span></div>'
                  . '<div class="text-muted" style="font-size:.75rem;"><code>' . safe_output($it['migration_name'], '') . '</code> · failed ' . saTimeAgo((string)$it['created_at']) . '</div>';
            break;
        case 'provisioning':
            $body = '<div class="fw-semibold small">' . safe_output($it['subdomain'], 'Unknown') . '</div>'
                  . '<div class="text-muted" style="font-size:.75rem;">' . t('step "') . '' . safe_output($it['step'], '') . '" — ' . safe_output($it['status'], '') . ' · ' . saTimeAgo((string)$it['created_at']) . '</div>';
            break;
        case 'stale_trials':
            $body = '<div class="fw-semibold small">' . safe_output($it['company_name'], '') . ' <span class="text-muted fw-normal">(' . safe_output($it['subdomain'], '') . ')</span></div>'
                  . '<div class="text-muted" style="font-size:.75rem;">' . safe_output($it['owner_email'], '') . ' · on trial ' . (int)$it['days_old'] . 'd</div>';
            break;
        case 'long_suspended':
            $body = '<div class="fw-semibold small">' . safe_output($it['company_name'], '') . ' <span class="text-muted fw-normal">(' . safe_output($it['subdomain'], '') . ')</span></div>'
                  . '<div class="text-muted" style="font-size:.75rem;">' . safe_output($it['owner_email'], '') . ' · suspended ' . (int)$it['days_suspended'] . 'd</div>';
            break;
        case 'delete_debris':
            $body = '<div class="fw-semibold small">' . safe_output($it['subdomain'], 'Unknown') . '</div>'
                  . '<div class="text-muted" style="font-size:.75rem;">' . safe_output($it['detail'], '') . ' · ' . saTimeAgo((string)$it['created_at']) . '</div>';
            break;
        case 'signup_abuse':
            $body = '<div class="fw-semibold small">IP ' . safe_output($it['ip_address'], '') . '</div>'
                  . '<div class="text-muted" style="font-size:.75rem;">' . (int)$it['attempts'] . ' blocked attempts · last ' . saTimeAgo((string)$it['last_attempt']) . '</div>';
            $tenantLink = null; // no single tenant to jump to
            break;
        case 'in_grace':
            $gLabel = ($it['status'] ?? '') === 'trial' ? t('Trial') : t('Subscription');
            $gDays  = (int)($it['grace_days_left'] ?? 0);
            $body = '<div class="fw-semibold small">' . safe_output($it['company_name'] ?? $it['subdomain'], 'Unknown') . ' <span class="text-muted fw-normal">(' . safe_output($it['subdomain'], '') . ')</span></div>'
                  . '<div class="text-muted" style="font-size:.75rem;">' . $gLabel . ' expired · <strong>' . $gDays . ' day' . ($gDays === 1 ? '' : 's') . '</strong> left in grace · auto-suspends ' . safe_output($it['grace_until'] ?? '?', '?') . '</div>';
            break;
        case 'billing_overdue':
        case 'billing_due_soon':
            $body = '<div class="fw-semibold small">' . safe_output($it['company_name'] ?? $it['subdomain'], 'Unknown') . ' <span class="text-muted fw-normal">(' . safe_output($it['subdomain'], '') . ')</span></div>'
                  . '<div class="text-muted" style="font-size:.75rem;">' . t('Next billing:') . ' ' . safe_output($it['next_billing_date'] ?? '—', '—') . ' · Status: ' . safe_output($it['payment_status'], 'unknown') . '</div>';
            break;
        case 'bridge_alerts':
            $body = '<div class="fw-semibold small">' . t('Invoice') . ' ' . safe_output($it['invoice_ref'], '') . ($it['subdomain'] ? ' <span class="text-muted fw-normal">(' . safe_output($it['subdomain'], '') . ')</span>' : '') . '</div>'
                  . '<div class="text-muted" style="font-size:.75rem;">' . safe_output($it['message'], '') . ' · ' . saTimeAgo((string)$it['created_at']) . '</div>'
                  . '<button type="button" class="btn btn-xs btn-outline-primary mt-1" data-resolve-alert="' . (int)$it['alert_id'] . '">Done</button>';
            break;
        default:
            $body = '<div class="small text-muted">' . safe_output(json_encode($it), '') . '</div>';
    }

    $link = $tenantLink
        ? '<a href="' . htmlspecialchars($tenantLink, ENT_QUOTES, 'UTF-8') . '" class="btn btn-xs btn-light border p-1 py-0 shadow-sm ms-2" title="' . htmlspecialchars(t('View tenant'), ENT_QUOTES, 'UTF-8') . '"><i class="bi bi-arrow-right-short fs-5 text-primary"></i></a>'
        : '';

    return '<div class="d-flex justify-content-between align-items-center gap-2"><div style="min-width:0;flex:1;">' . $body . '</div>' . $link . '</div>';
}

$firstName = trim((string)($me['name'] ?? ''));
$firstName = $firstName !== '' ? explode(' ', $firstName)[0] : t('Operator');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<link rel="icon" type="image/png" href="<?= saUrl('assets/images/favicon.png') ?>">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex,nofollow">
<title><?= t('Dashboard | Platform Administration') ?></title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<style>
    body { background: #f8f9fb; font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; }
    .value { font-size: 1.75rem; font-weight: 600; }
    .btn-xs { padding: .1rem .3rem; font-size: .75rem; }
    .pulse-icon { animation: saPulse 2s infinite; }
    @keyframes saPulse { 0%,100% { opacity:1; } 50% { opacity:.55; } }
    .card { border-radius: 10px; }
</style>
</head>
<body>

<?php renderSuperadminHeader('dashboard', $me); ?>

<div class="container-fluid p-3">

    <?php if ($error): ?>
        <div class="alert alert-danger"><i class="bi bi-exclamation-triangle me-1"></i><?= safe_output($error, '') ?></div>
    <?php endif; ?>

    <div class="d-flex justify-content-between align-items-end flex-wrap gap-2 mb-3">
        <div>
            <h4 class="mb-0 fw-bold"><?= t('Welcome back,') ?> <?= safe_output($firstName, 'Operator') ?></h4>
            <div class="text-muted small"><?= t('Platform overview across') ?> <?= (int)($stats['total'] ?? 0) ?> <?= t('registered compan') ?><?= ((int)($stats['total'] ?? 0)) === 1 ? 'y' : 'ies' ?>.</div>
        </div>
    </div>

    <!-- System requires attention -->
    <?php if ($attentionTotal > 0): ?>
    <div class="card border-0 shadow-sm overflow-hidden mb-4" style="background:linear-gradient(135deg,#fff9e6 0%,#fff 100%);border-left:5px solid #ffc107 !important;">
        <div class="card-body p-3">
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
                <div class="d-flex align-items-center">
                    <div class="bg-warning-subtle text-warning p-2 rounded-circle me-3 shadow-sm">
                        <i class="bi bi-bell-fill fs-4 pulse-icon"></i>
                    </div>
                    <div>
                        <h6 class="mb-0 fw-bold text-dark"><?= t('System requires your attention') ?></h6>
                        <p class="mb-0 text-muted small"><strong><?= (int)$attentionTotal ?></strong> item<?= $attentionTotal === 1 ? '' : 's' ?> across <?= count($attention) ?> categor<?= count($attention) === 1 ? 'y' : 'ies' ?>.</p>
                    </div>
                </div>
                <button class="btn btn-warning btn-sm fw-bold px-3 shadow-sm" type="button" data-bs-toggle="collapse" data-bs-target="#saAttentionDetail">
                    <i class="bi bi-eye me-1"></i> <?= t('View Details') ?>
                </button>
            </div>

            <div class="collapse mt-3" id="saAttentionDetail">
                <hr class="my-3 opacity-10">
                <div class="accordion" id="saAttentionAccordion">
                    <?php foreach ($attention as $key => $group): ?>
                    <div class="accordion-item border border-light-subtle mb-2 rounded-3 shadow-sm overflow-hidden">
                        <div class="d-flex align-items-center gap-2 bg-white p-2 ps-3 flex-wrap">
                            <div class="bg-<?= $group['color'] ?>-subtle text-<?= $group['color'] ?> p-2 rounded-3" style="width:38px;height:38px;display:flex;align-items:center;justify-content:center;flex-shrink:0;">
                                <i class="bi <?= $group['icon'] ?> fs-5"></i>
                            </div>
                            <h6 class="mb-0 fw-bold small text-uppercase" style="letter-spacing:.5px;"><?= safe_output($group['title'], '') ?></h6>
                            <span class="badge bg-<?= $group['color'] ?> rounded-pill"><?= count($group['items']) ?></span>
                            <div class="ms-auto">
                                <button class="btn btn-sm btn-outline-<?= $group['color'] ?> collapsed d-flex align-items-center gap-1" type="button" data-bs-toggle="collapse" data-bs-target="#saGrp-<?= htmlspecialchars($key, ENT_QUOTES, 'UTF-8') ?>">
                                    <i class="bi bi-list-ul"></i><span class="d-none d-sm-inline"><?= t('View here') ?></span>
                                </button>
                            </div>
                        </div>
                        <div id="saGrp-<?= htmlspecialchars($key, ENT_QUOTES, 'UTF-8') ?>" class="accordion-collapse collapse" data-bs-parent="#saAttentionAccordion">
                            <div class="p-2" style="max-height:280px;overflow-y:auto;">
                                <?php foreach ($group['items'] as $it): ?>
                                <div class="p-2 mb-2 rounded-2 border-bottom border-light-subtle">
                                    <?= saAttentionItemHtml($key, $it) ?>
                                </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    </div>
    <?php else: ?>
    <div class="card border-0 shadow-sm mb-4" style="background:linear-gradient(135deg,#eafaf0 0%,#fff 100%);border-left:5px solid #198754 !important;">
        <div class="card-body p-3 d-flex align-items-center">
            <div class="bg-success-subtle text-success p-2 rounded-circle me-3 shadow-sm"><i class="bi bi-check-circle-fill fs-4"></i></div>
            <div>
                <h6 class="mb-0 fw-bold text-dark"><?= t('All clear') ?></h6>
                <p class="mb-0 text-muted small"><?= t('No failing migrations, stuck trials, provisioning issues, or cleanup debris right now.') ?></p>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- Quick actions -->
    <div class="card border-0 shadow-sm mb-4">
        <div class="card-header bg-light"><h6 class="mb-0"><i class="bi bi-lightning-charge text-primary me-1"></i> <?= t('Quick Actions') ?></h6></div>
        <div class="card-body">
            <div class="row row-cols-2 row-cols-lg-3 row-cols-xl-6 g-3">
                <div class="col">
                    <a href="<?= saUrl('tenants/new') ?>" class="btn btn-outline-primary w-100 h-100 py-3">
                        <i class="bi bi-plus-circle display-6"></i>
                        <div class="mt-2 fw-semibold"><?= t('New Company') ?></div>
                    </a>
                </div>
                <div class="col">
                    <a href="<?= saUrl('tenants') ?>" class="btn btn-outline-info w-100 h-100 py-3">
                        <i class="bi bi-building display-6"></i>
                        <div class="mt-2 fw-semibold"><?= t('All Tenants') ?></div>
                    </a>
                </div>
                <div class="col">
                    <a href="<?= saUrl('features') ?>" class="btn btn-outline-secondary w-100 h-100 py-3">
                        <i class="bi bi-grid display-6"></i>
                        <div class="mt-2 fw-semibold"><?= t('Modules') ?></div>
                    </a>
                </div>
                <div class="col">
                    <a href="<?= saUrl('plans') ?>" class="btn btn-outline-warning w-100 h-100 py-3">
                        <i class="bi bi-box-seam display-6"></i>
                        <div class="mt-2 fw-semibold"><?= t('Plans') ?></div>
                    </a>
                </div>
                <div class="col">
                    <a href="<?= saUrl('settings') ?>" class="btn btn-outline-success w-100 h-100 py-3">
                        <i class="bi bi-gear-wide-connected display-6"></i>
                        <div class="mt-2 fw-semibold"><?= t('Platform Settings') ?></div>
                    </a>
                </div>
                <div class="col">
                    <a href="<?= saUrl('profile') ?>" class="btn btn-outline-dark w-100 h-100 py-3">
                        <i class="bi bi-person-gear display-6"></i>
                        <div class="mt-2 fw-semibold"><?= t('My Account') ?></div>
                    </a>
                </div>
            </div>
        </div>
    </div>

    <!-- Stat cards — same 4-color convention as the tenant dashboard's own
         stat row (bg-primary/bg-success/bg-warning/bg-info in that order),
         so each card reads as its own thing at a glance instead of four
         identical blue boxes. -->
    <div class="row g-2 mb-4">
        <?php foreach ([
            'active'    => ['Active',    'bi-check-circle',      'primary', 'text-white'],
            'trial'     => ['Trial',     'bi-hourglass-split',   'success', 'text-white'],
            'suspended' => ['Suspended', 'bi-pause-circle',      'warning', 'text-dark'],
            'deleted'   => ['Closed',    'bi-x-circle',          'info',    'text-white'],
        ] as $key => [$label, $icon, $variant, $textClass]): ?>
        <div class="col-6 col-md-3">
            <div class="card bg-<?= $variant ?> <?= $textClass ?> border-0 shadow-sm p-3">
                <div class="small opacity-75"><i class="bi <?= $icon ?> me-1"></i><?= $label ?></div>
                <div class="value"><?= (int)($stats[$key] ?? 0) ?></div>
            </div>
        </div>
        <?php endforeach; ?>
        <?php if (($stats['expiring_soon'] ?? 0) > 0): ?>
        <div class="col-6 col-md-3">
            <div class="card bg-danger text-white border-0 shadow-sm p-3">
                <div class="small opacity-75"><i class="bi bi-clock-history me-1"></i><?= t('Expiring ≤7d') ?></div>
                <div class="value"><?= (int)$stats['expiring_soon'] ?></div>
            </div>
        </div>
        <?php endif; ?>
        <?php if ($mrr > 0): ?>
        <div class="col-6 col-md-3">
            <div class="card bg-success text-white border-0 shadow-sm p-3">
                <div class="small opacity-75"><i class="bi bi-graph-up me-1"></i><?= t('MRR (TZS)') ?></div>
                <div class="value" style="font-size:1.3rem"><?= number_format($mrr) ?></div>
            </div>
        </div>
        <?php endif; ?>
    </div>

    <!-- Charts -->
    <div class="row g-3 mb-4">
        <div class="col-lg-7">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-header bg-white d-flex justify-content-between align-items-center py-3">
                    <h6 class="mb-0 fw-bold"><i class="bi bi-graph-up-arrow text-primary me-2"></i><?= t('Tenant Growth & Health') ?></h6>
                    <span class="badge bg-primary-subtle text-primary"><?= (int)$newLast30 ?> <?= t('new in last 30 days') ?></span>
                </div>
                <div class="card-body">
                    <div class="text-muted mb-2" style="font-size:.72rem;"><?= t('"Cumulative (Net)" is signups minus churn, running total — not the same as "currently active" (a suspended tenant still counts as retained), and its scale grows over time, so it will visually dominate the other five once the tenant base is large.') ?></div>
                    <div style="position:relative;height:320px;">
                        <canvas id="saGrowthChart"></canvas>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-lg-5">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-header bg-light d-flex justify-content-between align-items-center">
                    <h6 class="mb-0 text-uppercase" style="font-size:.75rem;letter-spacing:.05em;font-weight:700;"><i class="bi bi-clock-history"></i> <?= t('Recent Platform Activity') ?></h6>
                    <a href="<?= saUrl('activity') ?>" class="btn btn-sm btn-primary"><?= t('View All') ?></a>
                </div>
                <div class="card-body p-0">
                    <div class="list-group list-group-flush" style="max-height:420px;overflow-y:auto;">
                        <?php if ($recentLog): foreach ($recentLog as $l): [$icon, $color, $label] = saActionMeta((string)$l['action']); ?>
                        <div class="list-group-item">
                            <div class="d-flex justify-content-between gap-2">
                                <div class="d-flex align-items-start gap-2" style="min-width:0;">
                                    <i class="bi <?= $icon ?> text-<?= $color ?> mt-1"></i>
                                    <div style="min-width:0;">
                                        <div class="small fw-semibold">
                                            <?= safe_output($label, '') ?>
                                            <?php if (!empty($l['subdomain'])): ?><span class="text-muted fw-normal">— <?= safe_output($l['subdomain'], '') ?></span><?php endif; ?>
                                        </div>
                                        <?php if (!empty($l['detail'])): ?>
                                        <div class="text-muted text-truncate" style="font-size:.72rem;max-width:240px;"><?= safe_output($l['detail'], '') ?></div>
                                        <?php endif; ?>
                                        <div class="text-muted" style="font-size:.68rem;"><i class="bi bi-person-circle me-1"></i><?= safe_output($l['actor_email'] ?? '', 'system') ?></div>
                                    </div>
                                </div>
                                <small class="text-muted text-nowrap"><?= saTimeAgo((string)$l['created_at']) ?></small>
                            </div>
                        </div>
                        <?php endforeach; else: ?>
                        <div class="text-center text-muted py-4"><i class="bi bi-activity fs-2 d-block mb-2"></i><?= t('No activity yet.') ?></div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Module adoption -->
    <div class="card border-0 shadow-sm">
        <div class="card-header bg-white py-3">
            <h6 class="mb-0 fw-bold"><i class="bi bi-grid text-primary me-2"></i><?= t('Module Adoption') ?></h6>
        </div>
        <div class="card-body">
            <?php if ($featuresSetup): ?>
                <div class="text-center text-muted py-5"><i class="bi bi-tools fs-2 d-block mb-2"></i><?= t('Module control is not set up on this server yet.') ?></div>
            <?php elseif (!$featureLabels): ?>
                <div class="text-center text-muted py-5"><i class="bi bi-inbox fs-2 d-block mb-2"></i><?= t('No modules registered.') ?></div>
            <?php else: ?>
                <div style="position:relative;height:<?= max(220, count($featureLabels) * 30) ?>px;">
                    <canvas id="saFeatureChart"></canvas>
                </div>
            <?php endif; ?>
        </div>
    </div>

</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<script>
Chart.defaults.font.family = "'Segoe UI', Tahoma, Geneva, Verdana, sans-serif";
Chart.defaults.color = '#898781';

// Tenant Growth & Health — all 6 metrics as lines on one shared axis, per
// request. Categorical slots 1-6 in fixed order (blue/orange/aqua/yellow/
// magenta/green), validated with validate_palette.js — all hard gates pass;
// the three slots that sit under 3:1 contrast on the light surface (aqua,
// yellow, magenta) rely on the always-visible legend text as their required
// relief, never on hue alone. Known, accepted tradeoff: Cumulative (Net) is
// a running total that grows over time and will visually dominate the other
// five once the tenant base is large — flagged in the card's own subtitle
// rather than hidden.
new Chart(document.getElementById('saGrowthChart'), {
    type: 'line',
    data: {
        labels: <?= json_encode($growthLabels) ?>,
        datasets: [
            { label: <?= tj('New') ?>, data: <?= json_encode($growthData) ?>, borderColor: '#2a78d6' },
            { label: <?= tj('Churned') ?>, data: <?= json_encode($churnedData) ?>, borderColor: '#eb6834' },
            { label: <?= tj('Suspended') ?>, data: <?= json_encode($suspendedData) ?>, borderColor: '#1baf7a' },
            { label: <?= tj('Cumulative (Net)') ?>, data: <?= json_encode($cumulativeData) ?>, borderColor: '#eda100' },
            { label: <?= tj('Failed provisioning') ?>, data: <?= json_encode($failedProvisioningData) ?>, borderColor: '#e87ba4' },
            { label: <?= tj('Blocked signups') ?>, data: <?= json_encode($blockedSignupsData) ?>, borderColor: '#008300' }
        ].map((ds) => Object.assign(ds, {
            backgroundColor: ds.borderColor,
            borderWidth: 2,
            pointRadius: 0,
            pointHoverRadius: 5,
            pointHoverBackgroundColor: ds.borderColor,
            pointHoverBorderColor: '#fcfcfb',
            pointHoverBorderWidth: 2,
            tension: 0.2,
            fill: false
        }))
    },
    options: {
        responsive: true,
        maintainAspectRatio: false,
        interaction: { mode: 'index', intersect: false },
        plugins: {
            legend: { display: true, position: 'top', align: 'start', labels: { boxWidth: 10, boxHeight: 10, usePointStyle: true, color: '#52514e' } },
            tooltip: { backgroundColor: '#0b0b0b', padding: 10, cornerRadius: 6 }
        },
        scales: {
            x: { grid: { display: false }, ticks: { color: '#52514e' } },
            y: { beginAtZero: true, ticks: { precision: 0, color: '#898781' }, grid: { color: '#e1e0d9' } }
        }
    }
});

<?php if ($featureLabels): ?>
new Chart(document.getElementById('saFeatureChart'), {
    type: 'bar',
    data: {
        labels: <?= json_encode($featureLabels) ?>,
        datasets: [{
            label: <?= tj('Tenants using') ?>,
            data: <?= json_encode($featureData) ?>,
            backgroundColor: '#2a78d6',
            borderRadius: 4,
            maxBarThickness: 18
        }]
    },
    options: {
        indexAxis: 'y',
        responsive: true,
        maintainAspectRatio: false,
        plugins: {
            legend: { display: false },
            tooltip: { backgroundColor: '#0b0b0b', padding: 10, cornerRadius: 6, displayColors: false }
        },
        scales: {
            x: { beginAtZero: true, ticks: { precision: 0, color: '#898781' }, grid: { color: '#e1e0d9' } },
            y: { grid: { display: false }, ticks: { color: '#52514e' } }
        }
    }
});
<?php endif; ?>
</script>
<script>
// Bridge alert "Done" (actions/superadmin_tenant_vendor_customer.php, action=resolve_alert).
document.addEventListener('click', function (e) {
    const b = e.target.closest('[data-resolve-alert]');
    if (!b) return;
    b.disabled = true;
    const fd = new FormData();
    fd.append('_csrf', <?= json_encode(csrf_token()) ?>); fd.append('action', 'resolve_alert'); fd.append('alert_id', b.dataset.resolveAlert);
    fetch('/actions/superadmin_tenant_vendor_customer.php', { method: 'POST', body: fd })
        .then(r => r.json()).then(j => { if (j.success) location.reload(); else { b.disabled = false; b.textContent = j.message || <?= tj('Error') ?>; } })
        .catch(() => { b.disabled = false; });
});
</script>
</body>
</html>
