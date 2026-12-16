<?php
/**
 * app/constant/settings/login_history.php
 * User Login History — who logged in, from where, on what device.
 * Strictly admin-only by design (privacy-sensitive audit trail of every
 * user's login IPs/devices/locations) — not delegable via Roles &
 * Permissions no matter what is granted (the 'login_history' permission row
 * is hidden from that UI entirely). Reached only via the "Login History"
 * button on Activity Logs (app/activity_log.php), itself only rendered for
 * admins — not a standalone Settings > Admin menu item.
 * Data fed by user_sessions table enriched with GeoIP + UA parsing.
 */
require_once __DIR__ . '/../../../roots.php';
require_once __DIR__ . '/../../../helpers.php';
require_once __DIR__ . '/../../../core/session_tracker.php';

autoEnforcePermission('login_history');

if (!isAdmin()) {
    header('Location: ' . getUrl('unauthorized'));
    exit;
}

$page_title = 'Login History';
includeHeader();

$users = $pdo->query("SELECT user_id, username FROM users ORDER BY username ASC")->fetchAll(PDO::FETCH_ASSOC);

$countries = $pdo->query("
    SELECT DISTINCT country FROM user_sessions
    WHERE country IS NOT NULL AND country != '' AND country != 'Local'
    ORDER BY country ASC
")->fetchAll(PDO::FETCH_COLUMN);
// Plus the countries of device positions (core/geo_area.php), once migrated.
try {
    $countries = array_values(array_unique(array_merge($countries, $pdo->query(
        "SELECT DISTINCT precise_country FROM user_sessions WHERE precise_country IS NOT NULL AND precise_country != ''"
    )->fetchAll(PDO::FETCH_COLUMN))));
    sort($countries);
} catch (PDOException $e) { /* area columns not migrated yet */ }

// Summary stats — always "today", unaffected by the table's own filters (same
// as the reference implementation this page matches: these are a snapshot of
// right-now, not a recap of whatever the admin happens to be filtering for).
$stats = $pdo->query("
    SELECT
        SUM(CASE WHEN logout_at IS NULL THEN 1 ELSE 0 END)                                      AS signed_in_now,
        SUM(CASE WHEN DATE(login_at) = CURDATE() THEN 1 ELSE 0 END)                              AS signins_today,
        COUNT(DISTINCT CASE WHEN DATE(login_at) = CURDATE() THEN user_id END)                    AS people_today,
        SUM(CASE WHEN logout_type = 'timeout' AND DATE(logout_at) = CURDATE() THEN 1 ELSE 0 END) AS expired_today,
        SUM(CASE WHEN precise_captured_at IS NOT NULL AND DATE(login_at) = CURDATE() THEN 1 ELSE 0 END) AS precise_today
    FROM user_sessions
")->fetch(PDO::FETCH_ASSOC);

// So the page's own "End Session" action can warn an admin they are about to
// sign themselves out, rather than let it happen as a surprise.
$current_session_row_id = (int) ($_SESSION['session_row_id'] ?? 0);
?>

<div class="container-fluid py-4">

    <!-- Page header -->
    <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
        <div>
            <h4 class="mb-0 fw-bold text-primary"><i class="bi bi-clock-history me-2"></i><?= t('User Login History') ?> <span class="badge bg-dark"><?= t('Admin only') ?></span></h4>
            <p class="text-muted mb-0 small"><?= t('Every sign-in by staff: when, from where, on what device, for how long, and how it ended.') ?></p>
        </div>
        <a href="<?= getUrl('activity_log') ?>" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-arrow-left me-1"></i><?= t('Back to Activity Logs') ?>
        </a>
    </div>

    <!-- Stats cards — always "today", independent of the table's own filters -->
    <div class="row g-3 mb-4">
        <div class="col-6 col-md-4 col-lg">
            <div class="card border-0 shadow-sm text-center p-3">
                <div class="fs-4 fw-bold text-success" id="stat-signed-in-now"><?= intval($stats['signed_in_now']) ?></div>
                <div class="small text-muted"><?= t('Signed In Now') ?></div>
            </div>
        </div>
        <div class="col-6 col-md-4 col-lg">
            <div class="card border-0 shadow-sm text-center p-3">
                <div class="fs-4 fw-bold text-primary" id="stat-signins-today"><?= intval($stats['signins_today']) ?></div>
                <div class="small text-muted"><?= t('Sign-ins Today') ?></div>
            </div>
        </div>
        <div class="col-6 col-md-4 col-lg">
            <div class="card border-0 shadow-sm text-center p-3">
                <div class="fs-4 fw-bold text-info" id="stat-people-today"><?= intval($stats['people_today']) ?></div>
                <div class="small text-muted"><?= t('People Today') ?></div>
            </div>
        </div>
        <div class="col-6 col-md-6 col-lg">
            <div class="card border-0 shadow-sm text-center p-3">
                <div class="fs-4 fw-bold text-warning" id="stat-expired-today"><?= intval($stats['expired_today']) ?></div>
                <div class="small text-muted"><?= t('Expired Today') ?></div>
            </div>
        </div>
        <div class="col-6 col-md-6 col-lg">
            <div class="card border-0 shadow-sm text-center p-3">
                <div class="fs-4 fw-bold text-secondary" id="stat-precise-today"><?= intval($stats['precise_today']) ?></div>
                <div class="small text-muted"><?= t('Precise Today') ?></div>
            </div>
        </div>
    </div>

    <!-- Methodology — how "Ended"/duration/location are actually computed, so an
         admin never misreads what these numbers mean. -->
    <div class="mb-3 d-print-none">
        <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="collapse" data-bs-target="#loginHistoryDetails" aria-expanded="false" aria-controls="loginHistoryDetails">
            <i class="bi bi-info-circle me-1"></i><?= t('View details') ?>
        </button>
    </div>
    <div class="collapse" id="loginHistoryDetails">
    <div class="alert alert-light border small mb-4" style="border-radius:10px;">
        <div class="mb-1"><i class="bi bi-info-circle me-1"></i><?= t('A session ends when the person signs out, or after') ?> <strong><?= t('30 minutes') ?></strong> <?= t('without activity (matching the POS terminal timeout). Nothing runs at the exact moment a session goes idle, so an') ?> <strong><?= t('Expired') ?></strong> <?= t('row shows when the person was') ?> <strong><?= t('last seen') ?></strong> — <?= t('not a logout time, which was never observed. Duration is measured to that same last-seen moment, and ticks live for anyone signed in right now.') ?></div>
        <div class="mb-1"><i class="bi bi-geo-alt me-1"></i><strong><?= t('Approximate') ?></strong> <?= t('location is inferred from the IP address — city-level at best, and on mobile networks it can report the carrier\'s city rather than the person\'s.') ?> <strong><?= t('Precise') ?></strong> <?= t('means the browser reported its actual position and the person\'s device permission prompt was accepted — the only source accurate to street level, shown with its accuracy radius.') ?> <?= t('Its district and region are named from the official boundaries kept in the system (nothing is sent out), with a map link; the IP location then follows as "Network".') ?></div>
        <div class="mb-0"><i class="bi bi-exclamation-triangle me-1"></i><strong><?= t('Unfamiliar') ?></strong> <?= t('flags a login the first time a user has ever signed in from that country + device combination — a prompt to look closer, nothing more. It never blocks or restricts anything by itself.') ?> <strong><?= t('Block Account') ?></strong> <?= t("is always a deliberate, manual admin action from the row's own menu: it signs the account out immediately and refuses its next login until an admin activates it") ?> <?= t('again from here or Settings > Users.') ?></div>
        <div class="mb-0 mt-1"><i class="bi bi-people me-1"></i><?= t('Signing in again while an earlier session for the same account is still open no longer force-ends that earlier one — an admin is emailed, and both rows stay') ?> <strong><?= t('Active') ?></strong> <?= t('here side by side until an admin reviews them and uses') ?> <strong><?= t('End Session') ?></strong> <?= t('on whichever shouldn\'t be there.') ?></div>
    </div>
    </div>

    <!-- Filters -->
    <div class="card border shadow-sm mb-4" style="border-color:#b6ccfe!important;border-radius:12px;">
        <div class="card-body p-3">
            <div class="row g-2 mb-3">
                <div class="col-12">
                    <label class="form-label small fw-bold text-muted text-uppercase mb-1"><?= t('Period') ?></label>
                    <div class="btn-group flex-wrap" role="group" id="periodChips">
                        <button type="button" class="btn btn-sm btn-outline-primary period-chip active" data-period="all"><?= t('All Time') ?></button>
                        <button type="button" class="btn btn-sm btn-outline-primary period-chip" data-period="today"><?= t('Today') ?></button>
                        <button type="button" class="btn btn-sm btn-outline-primary period-chip" data-period="week"><?= t('This Week') ?></button>
                        <button type="button" class="btn btn-sm btn-outline-primary period-chip" data-period="month"><?= t('This Month') ?></button>
                        <button type="button" class="btn btn-sm btn-outline-primary period-chip" data-period="year"><?= t('This Year') ?></button>
                        <button type="button" class="btn btn-sm btn-outline-primary period-chip" data-period="custom"><?= t('Custom Range') ?></button>
                    </div>
                </div>
            </div>
            <div class="row g-3 align-items-end" id="customRangeRow" style="display:none;">
                <div class="col-md-3">
                    <label class="form-label small fw-bold text-muted text-uppercase mb-1"><?= t('From') ?></label>
                    <input type="date" id="f-from" class="form-control" value="<?= date('Y-m-d', strtotime('-30 days')) ?>">
                </div>
                <div class="col-md-3">
                    <label class="form-label small fw-bold text-muted text-uppercase mb-1"><?= t('To') ?></label>
                    <input type="date" id="f-to" class="form-control" value="<?= date('Y-m-d') ?>">
                </div>
            </div>
            <div class="row g-3 align-items-end">
                <div class="col-md-2">
                    <label class="form-label small fw-bold text-muted text-uppercase mb-1"><?= t('User') ?></label>
                    <select id="f-user" class="form-select" style="width:100%">
                        <option value=""><?= t('All Users') ?></option>
                        <?php foreach ($users as $u): ?>
                            <option value="<?= (int)$u['user_id'] ?>"><?= safe_output($u['username']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label small fw-bold text-muted text-uppercase mb-1"><?= t('Ended') ?></label>
                    <select id="f-ended" class="form-select" style="width:100%">
                        <option value=""><?= t('Any') ?></option>
                        <option value="active"><?= t('Still signed in') ?></option>
                        <option value="manual"><?= t('Signed out') ?></option>
                        <option value="timeout"><?= t('Expired') ?></option>
                        <option value="revoked"><?= t('Revoked') ?></option>
                        <option value="admin_ended"><?= t('Ended by admin') ?></option>
                        <option value="blocked"><?= t('Account blocked') ?></option>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label small fw-bold text-muted text-uppercase mb-1"><?= t('Flag') ?></label>
                    <select id="f-unfamiliar" class="form-select" style="width:100%">
                        <option value=""><?= t('Any') ?></option>
                        <option value="1"><?= t('Unfamiliar only') ?></option>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label small fw-bold text-muted text-uppercase mb-1"><?= t('Device') ?></label>
                    <select id="f-device" class="form-select" style="width:100%">
                        <option value=""><?= t('Any device') ?></option>
                        <option value="Desktop"><?= t('Desktop') ?></option>
                        <option value="Mobile"><?= t('Mobile') ?></option>
                        <option value="Tablet"><?= t('Tablet') ?></option>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label small fw-bold text-muted text-uppercase mb-1"><?= t('Country') ?></label>
                    <select id="f-country" class="form-select" style="width:100%">
                        <option value=""><?= t('Anywhere') ?></option>
                        <?php foreach ($countries as $c): ?>
                            <option value="<?= safe_output($c) ?>"><?= safe_output($c) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label small fw-bold text-muted text-uppercase mb-1"><?= t('Location') ?></label>
                    <select id="f-location-source" class="form-select" style="width:100%">
                        <option value=""><?= t('Any source') ?></option>
                        <option value="precise"><?= t('Precise (device)') ?></option>
                        <option value="approximate"><?= t('Approximate (IP)') ?></option>
                        <option value="none"><?= t('No location') ?></option>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label small fw-bold text-muted text-uppercase mb-1"><?= t('Search') ?></label>
                    <input type="text" id="f-search" class="form-control" placeholder="<?= htmlspecialchars(t('IP, city, browser…')) ?>">
                </div>
            </div>
            <div class="row mt-2">
                <div class="col-12 d-flex gap-2">
                    <button id="btn-filter" class="btn btn-primary fw-bold"><i class="bi bi-filter me-1"></i><?= t('Apply Filters') ?></button>
                    <button id="btn-reset" class="btn btn-outline-secondary"><i class="bi bi-arrow-counterclockwise me-1"></i><?= t('Reset') ?></button>
                </div>
            </div>
        </div>
    </div>

    <!-- Table / Card -->
    <div class="card border shadow-sm" style="border-color:#b6ccfe!important;border-radius:12px;overflow:hidden;">
        <div class="card-header bg-white border-0 d-flex align-items-center justify-content-between py-3">
            <h6 class="mb-0 fw-bold text-primary"><i class="bi bi-list-columns-reverse me-2"></i><?= t('Login Records') ?></h6>
            <div class="d-flex align-items-center gap-2">
                <span class="badge bg-primary" id="total-badge">—</span>
                <!-- View toggle — desktop only -->
                <div class="btn-group d-none d-md-flex" id="viewToggle" role="group" aria-label="<?= htmlspecialchars(t('View mode')) ?>">
                    <button class="btn btn-sm btn-outline-secondary active" id="btnTableView" title="<?= htmlspecialchars(t('Table view')) ?>">
                        <i class="bi bi-table"></i>
                    </button>
                    <button class="btn btn-sm btn-outline-secondary" id="btnCardView" title="<?= htmlspecialchars(t('Card view')) ?>">
                        <i class="bi bi-grid-3x2-gap"></i>
                    </button>
                </div>
            </div>
        </div>
        <div class="card-body p-0">
            <!-- Table view -->
            <div id="loginTableWrap">
                <div class="table-responsive">
                    <table id="loginTable" data-bms-toggle="off" class="table table-hover align-middle mb-0 w-100">
                        <thead class="table-light">
                            <tr>
                                <th class="ps-3">#</th>
                                <th><?= t('User') ?></th>
                                <th><?= t('IP Address') ?></th>
                                <th><?= t('Location & Device') ?></th>
                                <th><?= t('ISP / Org') ?></th>
                                <th><?= t('Role') ?></th>
                                <th><?= t('Login Time') ?></th>
                                <th><?= t('Ended') ?></th>
                                <th><?= t('Duration') ?></th>
                                <th class="pe-3 text-end"><?= t('Actions') ?></th>
                            </tr>
                        </thead>
                        <tbody></tbody>
                    </table>
                </div>
            </div>
            <!-- Card view (mobile default, optional on desktop) -->
            <div id="loginCards" class="row g-2 p-3 d-none"></div>
        </div>
    </div>

</div>

<script>
const CURRENT_SESSION_ROW_ID = <?= (int) $current_session_row_id ?>;
// So the dropdown can hide Block Account on the admin's own row client-side —
// ajax/toggle_user.php already refuses it server-side too (defense in depth,
// not the only guard).
const CURRENT_ADMIN_USER_ID = <?= (int) ($_SESSION['user_id'] ?? 0) ?>;

function safeOutput(s) {
    if (s == null) return '';
    return String(s).replace(/[&<>"]/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]));
}

function deviceIcon(type) {
    if (!type) return '';
    const icons = { Mobile: 'bi-phone', Tablet: 'bi-tablet', Desktop: 'bi-display' };
    return `<i class="bi ${icons[type] || 'bi-laptop'} me-1"></i>`;
}

function roleColor(role) {
    if (!role) return 'secondary';
    const r = role.toLowerCase();
    if (r.includes('admin'))      return 'danger';
    if (r.includes('manager'))    return 'warning';
    if (r.includes('accountant')) return 'info';
    if (r.includes('hr'))         return 'success';
    return 'primary';
}

function formatDur(secs) {
    // A real 0-second session is a valid, common answer (e.g. "Signed in
    // again" a moment after logging in) and must show "0s", not a dash —
    // only genuinely missing data (null/undefined) is "—". `!secs` used to
    // treat 0 as missing, which is what produced the dash BMS's own
    // idle-timeout rows showed instead of LMS's "0s".
    if (secs === null || secs === undefined || secs === '') return '—';
    secs = parseInt(secs);
    if (isNaN(secs)) return '—';
    const h = Math.floor(secs / 3600);
    const m = Math.floor((secs % 3600) / 60);
    const s = secs % 60;
    if (h > 0) return `${h}h ${String(m).padStart(2,'0')}m`;
    if (m > 0) return `${m}m ${String(s).padStart(2,'0')}s`;
    return `${s}s`;
}

// Elapsed seconds for a still-open (Active) row, computed from its own
// login_at. Shared by the initial render AND the once-a-second ticker below,
// so an Active row shows its real elapsed time from the very first paint
// instead of a placeholder that only becomes correct a second later.
function liveElapsedSeconds(loginAt) {
    if (!loginAt) return null;
    const loginMs = new Date(String(loginAt).replace(' ', 'T')).getTime();
    if (isNaN(loginMs)) return null;
    return Math.max(0, Math.floor((Date.now() - loginMs) / 1000));
}

function tzFormat(tz) {
    if (!tz || tz === 'Local') return '';
    const parts = tz.split('/');
    const city = (parts[1] || parts[0]).replace(/_/g, ' ');
    const area = parts.length > 1 ? parts[0] : '';
    return city + (area ? ` (${area})` : '');
}

// A device position named to its district/region (core/geo_area.php) is shown
// first; the IP lookup's city — often the network operator's, not the
// person's — then follows as "Network". Without a named area, the IP location.
function hasArea(r) { return r.location_source === 'precise' && !!r.precise_region; }
function locLine1(r) { return hasArea(r) ? (r.precise_district || r.precise_region) : (r.city || '—'); }
function locLine2(r) {
    if (hasArea(r)) return [r.precise_district ? r.precise_region : '', r.precise_country].filter(Boolean).join(', ');
    return [r.region, r.country].filter(Boolean).join(', ');
}
function networkLine(r) {
    if (!hasArea(r) || !r.city || r.city === 'Local') return '';
    return [r.city, r.region, r.country].filter(Boolean).join(', ');
}
function mapLink(r) {
    if (r.location_source !== 'precise' || r.precise_lat === null || r.precise_lng === null) return '';
    const lat = Number(r.precise_lat).toFixed(5), lng = Number(r.precise_lng).toFixed(5);
    return `<a class="small text-decoration-none" target="_blank" rel="noopener noreferrer" href="https://www.openstreetmap.org/?mlat=${lat}&mlon=${lng}#map=16/${lat}/${lng}"><i class="bi bi-map me-1"></i>${<?= tj('View on map') ?>}</a>`;
}
function ispLine(r)  { return [r.isp, r.org].filter(Boolean).join(' / ') || '—'; }

// The 5 "today" stat cards are rendered server-side once, at page load — a
// direct PHP-page-load-only value would then stay frozen (e.g. "Signed In
// Now" not moving after an End Session action, or after the 30-min idle
// sweep quietly expires a row while the admin is still on the page). Called
// from the table's own drawCallback so the cards stay in step with whatever
// just made the table redraw.
function refreshStatCards() {
    $.getJSON('<?= buildUrl('api/get_login_history_stats.php') ?>', function (res) {
        if (!res || !res.success) return;
        $('#stat-signed-in-now').text(res.signed_in_now);
        $('#stat-signins-today').text(res.signins_today);
        $('#stat-people-today').text(res.people_today);
        $('#stat-expired-today').text(res.expired_today);
        $('#stat-precise-today').text(res.precise_today);
    });
}

// Location-source badge: Precise (device, consent-based) vs Approximate (IP)
// vs no location captured at all — see the methodology note above the table.
function locationBadge(r) {
    if (r.location_source === 'precise') {
        const acc = r.precise_accuracy_m ? ` (±${Math.round(r.precise_accuracy_m)}m)` : '';
        return `<span class="badge bg-success-subtle text-success border border-success-subtle" title="${<?= tj('Device-reported position, consented') ?>.replace(/"/g,'&quot;')}"><i class="bi bi-geo-alt-fill me-1"></i>${<?= tj('Precise') ?>}${acc}</span>`;
    }
    if (r.location_source === 'approximate') {
        return `<span class="badge bg-light text-muted border" title="${<?= tj('Inferred from IP address') ?>.replace(/"/g,'&quot;')}"><i class="bi bi-geo-alt me-1"></i>${<?= tj('Approx (IP)') ?>}</span>`;
    }
    return `<span class="badge bg-light text-muted border">${<?= tj('No location') ?>}</span>`;
}

// "Ended" cell: real lifecycle state + a human detail line, matching what the
// methodology note above the table promises. See logout_type in
// core/session_tracker.php for what produces each value.
function endedBadge(r) {
    const at = (iso) => iso ? new Date(iso.replace(' ', 'T')).toLocaleTimeString([], {hour:'2-digit', minute:'2-digit'}) : '';
    if (!r.logout_at) {
        return { badge: '<span class="badge bg-success">'+<?= tj('Active') ?>+'</span>', detail: 'so far', isActive: true };
    }
    const by = r.revoked_by_name ? ` by ${safeOutput(r.revoked_by_name)}` : '';
    switch (r.logout_type) {
        case 'timeout':     return { badge: '<span class="badge bg-warning text-dark">'+<?= tj('Expired') ?>+'</span>',        detail: 'last seen ' + at(r.logout_at) };
        case 'revoked':     return { badge: '<span class="badge bg-danger">'+<?= tj('Revoked') ?>+'</span>',                   detail: 'at ' + at(r.logout_at) + by };
        case 'admin_ended': return { badge: '<span class="badge bg-dark">'+<?= tj('Ended by admin') ?>+'</span>',              detail: 'at ' + at(r.logout_at) + by };
        case 'blocked':     return { badge: '<span class="badge bg-danger"><i class="bi bi-slash-circle me-1"></i>'+<?= tj('Account Blocked') ?>+'</span>', detail: 'at ' + at(r.logout_at) + by };
        // core/account_recovery.php ends every open session when a password is
        // reset — otherwise whoever already had the old password stays signed
        // in and the reset achieves nothing.
        case 'password_reset': return { badge: '<span class="badge bg-dark"><i class="bi bi-key me-1"></i>'+<?= tj('Password Reset') ?>+'</span>', detail: 'at ' + at(r.logout_at) };
        default:            return { badge: '<span class="badge bg-secondary-subtle text-secondary border">'+<?= tj('Signed out') ?>+'</span>', detail: 'at ' + at(r.logout_at) };
    }
}

// "Unfamiliar" flag — informational only, computed server-side
// (api/get_login_history.php: first time this user signed in from this
// country+device combination). Never triggers anything by itself; it exists
// purely so an admin reviewing the table can SEE a row worth a second look
// before deciding, themselves, whether to act on it.
function unfamiliarBadge(r) {
    if (!r.is_unfamiliar) return '';
    return `<span class="badge bg-warning text-dark ms-1" title="${<?= tj('First time this user has signed in from this country + device combination') ?>.replace(/"/g,'&quot;')}"><i class="bi bi-exclamation-triangle-fill me-1"></i>${<?= tj('Unfamiliar') ?>}</span>`;
}

// Render the Location & Device cell HTML (shared by table column renderer and card)
function renderLocDevice(r) {
    const l1  = safeOutput(locLine1(r));
    const l2  = safeOutput(locLine2(r));
    const net = safeOutput(networkLine(r));
    const map = mapLink(r);
    const dev = safeOutput(r.device || '—');
    const tz  = tzFormat(r.timezone);
    return `
        <div class="fw-semibold small">${l1}</div>
        ${l2 ? `<div class="text-muted small">${l2}</div>` : ''}
        ${map ? `<div>${map}</div>` : ''}
        ${net ? `<div class="text-muted" style="font-size:.75rem" title="${<?= tj('From the IP address — often the network operator\'s city, not the person\'s') ?>.replace(/"/g,'&quot;')}"><i class="bi bi-wifi me-1"></i>${<?= tj('Network') ?>}: ${net}</div>` : ''}
        <div class="text-muted small">${deviceIcon(r.device_type)}${dev}</div>
        ${tz ? `<div class="text-muted" style="font-size:.75rem"><i class="bi bi-clock me-1"></i>${safeOutput(tz)}</div>` : ''}
        <div class="mt-1">${locationBadge(r)}</div>`;
}

// End Session — admin force-ends a live row belonging to ANOTHER account.
// Shared by the table and card action buttons. Never offered against the
// admin's own current session — see renderActionsMenu()'s isSelf check.
function endSession(id) {
    const doIt = () => {
        $.post('<?= buildUrl('api/revoke_session.php') ?>', { id: id, reason: 'revoked' }, function (res) {
            if (res.success) {
                Swal.fire({ icon: 'success', title: <?= tj('Session ended') ?>, text: res.message, timer: 1800, showConfirmButton: false })
                    .then(() => $('#loginTable').DataTable().ajax.reload(null, false));
            } else {
                Swal.fire({ icon: 'error', title: <?= tj('Could not end session') ?>, text: res.message });
            }
        }, 'json').fail(function () {
            Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: <?= tj('Server error. Please try again.') ?> });
        });
    };
    Swal.fire({
        title: <?= tj('End this session?') ?>,
        text: <?= tj('The user will be signed out the next time they take any action.') ?>,
        icon: 'warning', showCancelButton: true, confirmButtonColor: '#dc3545', confirmButtonText: <?= tj('Yes, end it') ?>
    }).then(r => { if (r.isConfirmed) doIt(); });
}

// Block / Activate Account — reuses the same admin-only, audit-logged
// endpoint Settings > Users already calls (ajax/toggle_user.php); Login
// History just gives admins a second, more useful entry point to it, right
// where a suspicious row is being reviewed. Deactivating there already ends
// the account's live session immediately (see ajax/toggle_user.php) and
// actions/login.php refuses the account's next login attempt outright — so
// "block" here is real, not cosmetic.
//
// This is ONLY ever reached by an admin clicking the menu item and then
// confirming the dialog below — there is no automated path anywhere that
// calls this. The "Unfamiliar" flag is informational only; it never blocks
// anything by itself.
function toggleAccount(userId, username, action) {
    const isBlock = action === 'deactivate';
    Swal.fire({
        title: isBlock ? `Block ${safeOutput(username)}'s account?` : `Activate ${safeOutput(username)}'s account?`,
        html: isBlock
            ? `They will be signed out immediately and cannot sign back in until an admin activates the account again from here or Settings &gt; Users.`
            : `They will be able to sign in again immediately.`,
        icon: 'warning', showCancelButton: true,
        confirmButtonColor: isBlock ? '#dc3545' : '#198754',
        confirmButtonText: isBlock ? <?= tj('Yes, block account') ?> : <?= tj('Yes, activate account') ?>
    }).then(r => {
        if (!r.isConfirmed) return;
        $.post('<?= buildUrl('ajax/toggle_user.php') ?>', { user_id: userId, action: action }, function (res) {
            if (res.success) {
                Swal.fire({ icon: 'success', title: isBlock ? <?= tj('Account blocked') ?> : <?= tj('Account activated') ?>, text: res.message, timer: 1800, showConfirmButton: false })
                    .then(() => $('#loginTable').DataTable().ajax.reload(null, false));
            } else {
                Swal.fire({ icon: 'error', title: <?= tj('Could not update account') ?>, text: res.message });
            }
        }, 'json').fail(function () {
            Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: <?= tj('Server error. Please try again.') ?> });
        });
    });
}

// Shared gear-menu Actions cell — same visual pattern as the Suppliers list's
// row Actions dropdown (gear icon + Bootstrap's built-in caret), used by both
// the table and card views so there is exactly one place defining what an
// admin can do from a Login History row.
function renderActionsMenu(r) {
    const isActive = !r.logout_at;
    // End Session can only ever be used against OTHER accounts' sessions —
    // never the admin's own current one, the same restriction Block Account
    // already has (canToggleAccount below). An admin who wants to end their
    // own session just clicks Logout.
    const isSelf   = CURRENT_SESSION_ROW_ID > 0 && Number(r.id) === CURRENT_SESSION_ROW_ID;
    const uname    = r.username || ('user #' + r.user_id);

    let items = '';
    if (isActive && !isSelf) {
        items += `<li><a class="dropdown-item py-2 rounded" href="#" onclick="endSession(${r.id})"><i class="bi bi-x-octagon text-warning me-2"></i>${<?= tj('End Session') ?>}</a></li>`;
    }
    const canToggleAccount = r.user_is_active !== null && Number(r.user_id) !== CURRENT_ADMIN_USER_ID;
    if (canToggleAccount) {
        if (items) items += `<li><hr class="dropdown-divider"></li>`;
        items += r.user_is_active
            ? `<li><a class="dropdown-item py-2 rounded text-danger" href="#" onclick="toggleAccount(${r.user_id}, '${uname.replace(/'/g, "\\'")}', 'deactivate')"><i class="bi bi-slash-circle me-2"></i>${<?= tj('Block Account') ?>}</a></li>`
            : `<li><a class="dropdown-item py-2 rounded text-success" href="#" onclick="toggleAccount(${r.user_id}, '${uname.replace(/'/g, "\\'")}', 'activate')"><i class="bi bi-check-circle me-2"></i>${<?= tj('Activate Account') ?>}</a></li>`;
    }

    if (!items) return '';
    return `
        <div class="dropdown">
            <button class="btn btn-sm btn-outline-secondary dropdown-toggle shadow-sm px-2" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                <i class="bi bi-gear-fill"></i>
            </button>
            <ul class="dropdown-menu dropdown-menu-end shadow border-0 p-2">${items}</ul>
        </div>`;
}

// Render cards grid from a DataTables rows data array
function renderCards(rows) {
    if (!rows.length) {
        $('#loginCards').html('<div class="col-12 text-center py-5 text-muted"><i class="bi bi-inbox fs-3 d-block mb-2"></i>'+<?= tj('No login records found') ?>+'</div>');
        return;
    }
    let html = '';
    rows.forEach(r => {
        const ended      = endedBadge(r);
        const isActive   = ended.isActive;
        const roleBadge  = r.role_name
            ? `<span class="badge bg-${roleColor(r.role_name)}">${safeOutput(r.role_name)}</span>`
            : '';
        const loginTime  = r.login_at ? new Date(r.login_at).toLocaleString() : '—';
        const actionsMenu = renderActionsMenu(r);

        html += `
        <div class="col-12 col-sm-6 col-lg-4">
            <div class="card border-0 shadow-sm h-100" style="border-radius:10px;overflow:hidden;">
                <div class="card-header py-2 px-3 d-flex align-items-center justify-content-between"
                     style="background:linear-gradient(135deg,#eef2ff,#e0e7ff);">
                    <div>
                        <div class="fw-bold text-dark small">${safeOutput(r.username)}${unfamiliarBadge(r)}</div>
                        <div class="text-muted" style="font-size:.72rem">${safeOutput(r.email)}</div>
                    </div>
                    ${roleBadge}
                </div>
                <div class="card-body p-3" style="font-size:.82rem;">
                    <div class="mb-2">
                        <span class="text-muted me-1"><i class="bi bi-calendar-event me-1"></i></span>
                        <strong>${loginTime}</strong> ${ended.badge}
                    </div>
                    <div class="mb-1 text-muted"><i class="bi bi-hdd-network me-1"></i><code style="font-size:.78rem">${safeOutput(r.ip_address) || '—'}</code></div>
                    <div class="mb-1">${renderLocDevice(r)}</div>
                    <div class="text-muted small mb-1"><i class="bi bi-wifi me-1"></i>${safeOutput(ispLine(r))}</div>
                </div>
                <div class="card-footer bg-white border-top py-2 px-3">
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <span class="text-muted small"><i class="bi bi-stopwatch me-1"></i>${safeOutput(ended.detail)}</span>
                        <span class="fw-semibold small durvalue ${isActive ? 'text-success' : 'text-secondary'}" data-login-at="${safeOutput(r.login_at)}" data-active="${isActive}">${isActive ? formatDur(liveElapsedSeconds(r.login_at)) : formatDur(r.duration_seconds)}</span>
                    </div>
                    ${actionsMenu ? `<div class="d-flex justify-content-end">${actionsMenu}</div>` : ''}
                </div>
            </div>
        </div>`;
    });
    $('#loginCards').html(html);
}

// ── View mode ──────────────────────────────────────────────────────────────
let viewMode = 'table';

function applyView() {
    if (window.innerWidth < 768) {
        // Mobile: always cards, no toggle shown
        $('#loginTableWrap').addClass('d-none');
        $('#loginCards').removeClass('d-none');
        $('#viewToggle').addClass('d-none');
    } else {
        $('#viewToggle').removeClass('d-none');
        if (viewMode === 'card') {
            $('#loginTableWrap').addClass('d-none');
            $('#loginCards').removeClass('d-none');
            $('#btnCardView').addClass('active');
            $('#btnTableView').removeClass('active');
        } else {
            $('#loginTableWrap').removeClass('d-none');
            $('#loginCards').addClass('d-none');
            $('#btnTableView').addClass('active');
            $('#btnCardView').removeClass('active');
        }
    }
}

let currentPeriod = 'all';

$(document).ready(function () {

    // Select2 on user/country filters
    if ($.fn.select2) {
        $('#f-user').select2({ theme: 'bootstrap-5', placeholder: <?= tj('All Users') ?>, allowClear: true, width: '100%' });
        $('#f-country').select2({ theme: 'bootstrap-5', placeholder: <?= tj('Anywhere') ?>, allowClear: true, width: '100%' });
    }

    // ── DataTables — server-side ─────────────────────────────────────────
    const lhTable = $('#loginTable').DataTable({
        serverSide:  true,
        processing:  true,
        ordering:    true,
        autoWidth:   false,
        order:       [[6, 'desc']],   // Login Time, newest first
        pageLength:  25,
        lengthChange: false,
        dom: 'rt<"d-flex justify-content-between align-items-center flex-wrap gap-2 mt-2 px-3 pb-3"ip>',
        ajax: {
            url:  '<?= buildUrl('api/get_login_history.php') ?>',
            type: 'GET',
            data: function (d) {
                d.user_id          = $('#f-user').val()   || '';
                d.period           = currentPeriod;
                d.date_from        = currentPeriod === 'custom' ? ($('#f-from').val() || '') : '';
                d.date_to          = currentPeriod === 'custom' ? ($('#f-to').val()   || '') : '';
                d.ended            = $('#f-ended').val()   || '';
                d.device           = $('#f-device').val()  || '';
                d.country          = $('#f-country').val() || '';
                d.location_source  = $('#f-location-source').val() || '';
                d.unfamiliar       = $('#f-unfamiliar').val() || '';
            },
            error: function (xhr) {
                console.error('Login History DataTables error:', xhr.status, xhr.statusText);
            }
        },
        columns: [
            BMSSerial.column({ className: 'ps-3 text-muted small' }),   // # — row counter
            {   // User
                data: null, orderable: true,
                render: function (data, type, row) {
                    return `<div class="fw-semibold">${safeOutput(row.username)}${unfamiliarBadge(row)}</div>`
                         + `<div class="text-muted small">${safeOutput(row.email)}</div>`;
                }
            },
            {   // IP Address
                data: 'ip_address', orderable: false,
                render: function (data) {
                    return `<code class="small">${safeOutput(data) || '—'}</code>`;
                }
            },
            {   // Location & Device
                data: null, orderable: false,
                render: function (data, type, row) { return renderLocDevice(row); }
            },
            {   // ISP / Org
                data: null, orderable: false,
                render: function (data, type, row) {
                    return `<div class="small">${safeOutput(ispLine(row))}</div>`;
                }
            },
            {   // Role
                data: 'role_name', orderable: false,
                render: function (data) {
                    return data
                        ? `<span class="badge bg-${roleColor(data)}">${safeOutput(data)}</span>`
                        : '—';
                }
            },
            {   // Login Time
                data: 'login_at', orderable: true,
                render: function (data) {
                    const dt = data ? new Date(data).toLocaleString() : '—';
                    return `<div class="small fw-semibold">${dt}</div>`;
                }
            },
            {   // Ended
                data: null, orderable: true,
                render: function (data, type, row) {
                    const e = endedBadge(row);
                    return `<div>${e.badge}</div><div class="text-muted" style="font-size:.72rem">${safeOutput(e.detail)}</div>`;
                }
            },
            {   // Duration — ticks live for active rows (see the setInterval below)
                data: 'duration_seconds', orderable: true, className: 'pe-3 small',
                render: function (data, type, row) {
                    if (type !== 'display') return data || 0;
                    const isActive = !row.logout_at;
                    return `<span class="durvalue ${isActive ? 'text-success fw-semibold' : 'text-muted'}" data-login-at="${safeOutput(row.login_at)}" data-active="${isActive}">${isActive ? formatDur(liveElapsedSeconds(row.login_at)) : formatDur(data)}</span>`;
                }
            },
            {   // Actions — same gear+dropdown pattern as the Suppliers list.
                // Not just End Session (which only applies to an open row): Block/
                // Activate Account apply regardless of whether THIS particular row
                // is still open, since an admin may be reviewing a past login.
                data: null, orderable: false, className: 'pe-3 text-end',
                render: function (data, type, row) {
                    return renderActionsMenu(row);
                }
            }
        ],
        language: {
            processing:  <?= tj('Loading…') ?>,
            emptyTable:  <?= tj('No login records found.') ?>,
            zeroRecords: <?= tj('No matching records.') ?>,
            info:        <?= tj('Showing _START_–_END_ of _TOTAL_') ?>,
            infoEmpty:   <?= tj('Showing 0 records') ?>,
            infoFiltered: <?= tj('(filtered from _MAX_ total)') ?>
        },
        drawCallback: function () {
            const api = this.api();
            $('#total-badge').text(api.page.info().recordsTotal.toLocaleString());
            const rows = api.rows({ page: 'current' }).data().toArray();
            renderCards(rows);
            applyView();
            refreshStatCards();
        }
    });

    // ── Filters ─────────────────────────────────────────────────────────
    function applyFilters() {
        lhTable.search($('#f-search').val().trim()).draw();
    }

    $('#btn-filter').on('click', applyFilters);
    $('#f-search').on('keydown', function (e) { if (e.key === 'Enter') applyFilters(); });

    $('#btn-reset').on('click', function () {
        $('#f-user').val('').trigger('change');
        $('#f-country').val('').trigger('change');
        $('#f-ended, #f-device, #f-location-source, #f-unfamiliar').val('');
        $('#f-search').val('');
        $('#f-from').val('<?= date('Y-m-d', strtotime('-30 days')) ?>');
        $('#f-to').val('<?= date('Y-m-d') ?>');
        setPeriod('all');
        applyFilters();
    });

    // ── Period chips ────────────────────────────────────────────────────
    function setPeriod(p) {
        currentPeriod = p;
        $('.period-chip').removeClass('active');
        $(`.period-chip[data-period="${p}"]`).addClass('active');
        $('#customRangeRow').toggle(p === 'custom');
    }
    $('.period-chip').on('click', function () {
        setPeriod($(this).data('period'));
        applyFilters();
    });
    $('#f-from, #f-to').on('change', function () { if (currentPeriod === 'custom') applyFilters(); });

    // ── Live-ticking duration for Active rows — recomputed from the row's own
    //    login_at, not incremented locally, so it self-corrects after any pause
    //    (tab backgrounded, laptop sleep) instead of drifting.
    setInterval(function () {
        $('.durvalue[data-active="true"]').each(function () {
            const secs = liveElapsedSeconds($(this).data('login-at'));
            if (secs === null) return;
            $(this).text(formatDur(secs));
        });
    }, 1000);

    // ── Stat cards can also go stale purely from the passage of time (e.g. the
    //    30-min idle sweep expires a row server-side with no admin action on
    //    this page at all) — poll independently of table redraws, same idea
    //    as the duration ticker above but far less often since it's a query.
    setInterval(refreshStatCards, 30000);

    // ── View toggle ──────────────────────────────────────────────────────
    $('#btnTableView').on('click', function () { viewMode = 'table'; applyView(); });
    $('#btnCardView').on('click',  function () { viewMode = 'card';  applyView(); });

    $(window).on('resize', applyView);

    // Initial view based on screen width
    if (window.innerWidth < 768) viewMode = 'card';
    applyView();
});
</script>

<?php require_once __DIR__ . '/../../../footer.php'; ?>
