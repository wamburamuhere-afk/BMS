<?php
require_once __DIR__ . '/i18n_boot.php'; // t() safety net (see core/i18n_boot.php)
/**
 * core/superadmin_ui.php
 * -----------------------
 * Shared chrome for the platform panel — one header, reused by every page under
 * app/superadmin/ instead of each page repeating its own toolbar markup (which is
 * how tenants.php, features.php, profile.php, tenant_new.php and tenant_view.php
 * all looked before this file existed: five copies of the same plain bar, already
 * drifting from each other).
 *
 * Visually modelled on the tenant-side header.php — same two-bar structure, same
 * blue family, same avatar-dropdown-on-the-right shape — so the panel reads as
 * the same product a tenant sees, not a bolted-on afterthought. Kept as its own
 * file rather than reusing header.php directly: header.php is gated on a signed-in
 * TENANT session and renders that tenant's own permission-driven nav, neither of
 * which exists for a superadmin request (superadmin sessions and tenant sessions
 * are deliberately separate — core/superadmin_auth.php).
 *
 * Public API:
 *   renderSuperadminHeader(string $active, ?array $me = null): void
 */

require_once __DIR__ . '/superadmin_auth.php';
require_once __DIR__ . '/module_requests.php';

if (!function_exists('renderSuperadminHeader')) {
    /**
     * @param string $active  'dashboard' | 'tenants' | 'features' | 'profile' | 'backups' | …
     *                        (tenant_new.php / tenant_view.php pass 'tenants' —
     *                        they are reached FROM the tenant list and have no
     *                        nav slot of their own; each shows its own contextual
     *                        title/back-link below this header instead).
     * @param ?array $me      currentSuperadmin() row; fetched here if omitted.
     */
    function renderSuperadminHeader(string $active, ?array $me = null): void
    {
        require_once __DIR__ . '/superadmin_notifications.php';
        $me   = $me ?? currentSuperadmin();
        $name = trim((string)($me['name'] ?? ''));
        $initial = strtoupper(substr($name !== '' ? $name : 'A', 0, 1));
        $unreadCount   = countUnreadSaNotifications();
        $notifications = getRecentSaNotifications(15);

        $navItem = function (string $key, string $url, string $icon, string $label) use ($active) {
            $cls = 'nav-link' . ($active === $key ? ' active' : '');
            echo '<li class="nav-item"><a class="' . $cls . '" href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">'
               . '<i class="bi ' . $icon . ' me-1"></i>' . $label . '</a></li>';
        };
        ?>
        <!-- Phone-only table layouts (mobile_view_plan.md); desktop is unchanged. -->
        <link rel="stylesheet" href="<?= htmlspecialchars(saUrl('assets/css/bms-mobile.css'), ENT_QUOTES, 'UTF-8') ?>?v=<?= @filemtime(__DIR__ . '/../assets/css/bms-mobile.css') ?>">
        <script src="<?= htmlspecialchars(saUrl('assets/js/bms-mobile-tables.js'), ENT_QUOTES, 'UTF-8') ?>?v=<?= @filemtime(__DIR__ . '/../assets/js/bms-mobile-tables.js') ?>"></script>
        <style>
            .sa-header-wrapper { position: sticky; top: 0; z-index: 1030; box-shadow: 0 4px 15px rgba(0,0,0,.15); font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; }
            .sa-top-bar { background: linear-gradient(135deg, #0a3d8f 0%, #0b5ed7 100%); padding: 7px 0; }
            .sa-bottom-bar.navbar { background: #0d6efd; padding: 0; box-shadow: none; }
            .sa-bottom-bar .container-fluid { padding-top: .15rem; padding-bottom: .15rem; }
            .sa-bottom-bar .nav-link { color: rgba(255,255,255,.85) !important; font-size: .88rem; font-weight: 500; padding: .5rem .9rem !important; border-radius: 6px; transition: background .15s ease, color .15s ease; }
            .sa-bottom-bar .nav-link:hover { color: #fff !important; background: rgba(255,255,255,.12); }
            .sa-bottom-bar .nav-link.active { color: #fff !important; background: rgba(255,255,255,.18); font-weight: 700; }
            .sa-brand-badge { width: 34px; height: 34px; border-radius: 9px; background: rgba(255,255,255,.16); display: inline-flex; align-items: center; justify-content: center; flex-shrink: 0; }
            .sa-avatar { width: 30px; height: 30px; border-radius: 50%; background: rgba(255,255,255,.22); display: inline-flex; align-items: center; justify-content: center; font-weight: 700; color: #fff; font-size: .8rem; flex-shrink: 0; }
            .sa-user-toggle { cursor: pointer; border-radius: 8px; padding: 3px 8px 3px 3px; transition: background .15s ease; }
            .sa-user-toggle:hover { background: rgba(255,255,255,.12); }
            .sa-user-toggle::after { display: none; }
            .sa-bottom-bar .dropdown-menu { border-top: 3px solid #0d6efd; }
            .sa-bell-btn { position:relative; background:none; border:none; color:rgba(255,255,255,.85); padding:6px 10px; border-radius:8px; transition:background .15s; cursor:pointer; }
            .sa-bell-btn:hover { background:rgba(255,255,255,.12); color:#fff; }
            .sa-bell-badge { position:absolute; top:2px; right:2px; background:#dc3545; color:#fff; font-size:.55rem; font-weight:700; min-width:16px; height:16px; border-radius:8px; display:flex; align-items:center; justify-content:center; padding:0 3px; pointer-events:none; }
            .sa-notif-dropdown { width:340px; max-height:420px; overflow-y:auto; border-top:3px solid #dc3545 !important; }
            .sa-notif-item { padding:10px 14px; border-bottom:1px solid #f0f0f0; transition:background .1s; }
            .sa-notif-item:hover { background:#f8f9fa; }
            .sa-notif-item.unread { background:#fff8f8; }
            .sa-notif-item .notif-icon { width:32px; height:32px; border-radius:50%; display:flex; align-items:center; justify-content:center; flex-shrink:0; }
            .sa-notif-item .notif-icon.trial   { background:#fff3cd; color:#856404; }
            .sa-notif-item .notif-icon.sub     { background:#f8d7da; color:#842029; }
            @media (max-width: 991px) {
                .sa-bottom-bar .navbar-nav { padding: .4rem 0; }
                .sa-user-toggle .d-xl-block { display: none !important; }
            }
        </style>

        <div class="sa-header-wrapper">
            <div class="sa-top-bar">
                <div class="container-fluid px-3 px-md-4 d-flex align-items-center">
                    <a href="<?= saUrl('dashboard') ?>" class="d-flex align-items-center text-white text-decoration-none">
                        <span class="sa-brand-badge me-2"><i class="bi bi-shield-lock-fill text-white"></i></span>
                        <span class="fw-bold d-flex align-items-center" style="font-size:1.02rem;letter-spacing:-.2px;">
                            <span class="d-none d-sm-inline"><?= t('Platform Administration') ?></span>
                            <span class="d-inline d-sm-none"><?= t('Platform Admin') ?></span>
                            <span class="badge bg-light text-primary ms-2" style="font-size:.55rem;vertical-align:middle;"><?= t('SUPERADMIN') ?></span>
                        </span>
                    </a>
                    <div class="ms-auto d-flex align-items-center gap-2 text-white-50">
                        <i class="bi bi-calendar3 opacity-75"></i>
                        <span class="d-none d-md-inline small"><?= date('l, d M Y') ?></span>
                        <span class="d-inline d-md-none small"><?= date('d M Y') ?></span>
                    </div>
                </div>
            </div>
            <nav class="sa-bottom-bar navbar navbar-expand-lg navbar-dark">
                <div class="container-fluid px-3 px-md-4">
                    <button class="navbar-toggler ms-auto" type="button" data-bs-toggle="collapse" data-bs-target="#saNav" aria-controls="saNav" aria-expanded="false" aria-label="<?= htmlspecialchars(t('Toggle navigation')) ?>">
                        <span class="navbar-toggler-icon"></span>
                    </button>
                    <div class="collapse navbar-collapse" id="saNav">
                        <ul class="navbar-nav me-auto align-items-lg-center">
                            <?php
                            $navItem('dashboard', saUrl('dashboard'), 'bi-speedometer2', 'Dashboard');
                            $navItem('tenants',   saUrl('tenants'),   'bi-building',     'Tenants');
                            $navItem('features',  saUrl('features'), 'bi-grid',         'Modules');
                            $navItem('plans',     saUrl('plans'),    'bi-box-seam',     'Plans');
                            $navItem('broadcast', saUrl('broadcast'), 'bi-megaphone',   'Broadcast');

                            $pendingRequests = 0;
                            if (moduleRequestsTableReady()) {
                                try {
                                    $pendingRequests = (int) getControlPdo()
                                        ->query("SELECT COUNT(*) FROM feature_upgrade_requests WHERE status = 'pending'")
                                        ->fetchColumn();
                                } catch (Throwable $e) { /* stays 0 — never breaks the header */ }
                            }
                            ?>
                            <li class="nav-item">
                                <a class="nav-link<?= $active === 'module-requests' ? ' active' : '' ?>" href="<?= saUrl('module-requests') ?>">
                                    <i class="bi bi-inbox me-1"></i><?= t('Requests') ?>
                                    <?php if ($pendingRequests > 0): ?>
                                        <span class="badge rounded-pill bg-danger ms-1"><?= $pendingRequests ?></span>
                                    <?php endif; ?>
                                </a>
                            </li>
                            <?php
                            $supportNeeds = 0;
                            if (is_file(__DIR__ . '/support_inbox.php')) {
                                require_once __DIR__ . '/support_inbox.php';
                                $supportNeeds = supportInboxNeedsReplyCount();   // never throws; 0 on any error
                            }
                            ?>
                            <li class="nav-item">
                                <a class="nav-link<?= $active === 'support' ? ' active' : '' ?>" href="<?= saUrl('support') ?>">
                                    <i class="bi bi-headset me-1"></i><?= t('Support') ?>
                                    <?php if ($supportNeeds > 0): ?><span class="badge rounded-pill bg-danger ms-1"><?= $supportNeeds ?></span><?php endif; ?>
                                </a>
                            </li>
                            <?php
                            require_once __DIR__ . '/website_enquiries.php';
                            $openEnquiries = websiteEnquiryOpenCount();   // never throws; 0 on any error
                            ?>
                            <li class="nav-item">
                                <a class="nav-link<?= $active === 'enquiries' ? ' active' : '' ?>" href="<?= saUrl('enquiries') ?>">
                                    <i class="bi bi-envelope-paper me-1"></i><?= t('Enquiries') ?>
                                    <?php if ($openEnquiries > 0): ?><span class="badge rounded-pill bg-danger ms-1"><?= $openEnquiries ?></span><?php endif; ?>
                                </a>
                            </li>
                            <?php
                            $navItem('ai',        saUrl('ai'),       'bi-stars',        'AI');
                            $navItem('sms',       saUrl('sms'),      'bi-chat-dots',    'SMS');
                            $navItem('backups',   saUrl('backup-health'), 'bi-hdd-stack', 'Backups');
                            $navItem('settings',  saUrl('settings'), 'bi-gear-wide-connected', 'Settings');
                            ?>
                            <li class="nav-item ms-lg-2 my-1">
                                <a href="<?= saUrl('tenants/new') ?>" class="btn btn-sm btn-light text-primary fw-bold px-3">
                                    <i class="bi bi-plus-circle me-1"></i> <?= t('New Company') ?>
                                </a>
                            </li>
                        </ul>
                        <ul class="navbar-nav align-items-lg-center">

                            <!-- Notification bell -->
                            <li class="nav-item dropdown me-1">
                                <button class="sa-bell-btn" id="saBellBtn" data-bs-toggle="dropdown" aria-expanded="false" title="<?= htmlspecialchars(t('Notifications')) ?>">
                                    <i class="bi bi-bell-fill" style="font-size:1.05rem"></i>
                                    <?php if ($unreadCount > 0): ?>
                                    <span class="sa-bell-badge"><?= $unreadCount > 99 ? '99+' : $unreadCount ?></span>
                                    <?php endif; ?>
                                </button>
                                <div class="dropdown-menu dropdown-menu-end shadow border-0 p-0 sa-notif-dropdown" aria-labelledby="saBellBtn">
                                    <div class="d-flex align-items-center justify-content-between px-3 py-2 border-bottom bg-white sticky-top">
                                        <span class="fw-bold small"><?= t('Notifications') ?></span>
                                        <?php if ($unreadCount > 0): ?>
                                        <button class="btn btn-link btn-sm p-0 text-danger text-decoration-none" id="btnMarkAllRead" style="font-size:.75rem"><?= t('Mark all read') ?></button>
                                        <?php endif; ?>
                                    </div>
                                    <?php if (empty($notifications)): ?>
                                    <div class="text-center text-muted py-4 small">
                                        <i class="bi bi-bell-slash d-block mb-1" style="font-size:1.4rem;opacity:.4"></i>
                                        <?= t('No notifications yet') ?>
                                    </div>
                                    <?php else: ?>
                                    <?php foreach ($notifications as $n):
                                        $isUnread  = !(bool)$n['is_read'];
                                        $nType     = (string)$n['type'];
                                        $isTrial   = in_array($nType, ['trial_expired', 'trial_grace_started'], true);
                                        $isGrace   = in_array($nType, ['trial_grace_started', 'subscription_grace_started'], true);
                                        $iconClass = $isTrial ? 'trial' : 'sub';
                                        $iconBi    = $isGrace ? 'bi-hourglass' : ($isTrial ? 'bi-hourglass-split' : 'bi-credit-card');
                                        $activityIcons = ['first_login' => 'bi-box-arrow-in-right', 'first_product' => 'bi-box-seam',
                                                          'first_sale' => 'bi-cart-check', 'inactive' => 'bi-moon'];
                                        if (isset($activityIcons[$nType])) $iconBi = $activityIcons[$nType];
                                        $timeAgo   = (int)floor((time() - strtotime((string)$n['created_at'])) / 60);
                                        $timeLabel = $timeAgo < 60 ? $timeAgo . 'm ago'
                                                   : ($timeAgo < 1440 ? floor($timeAgo/60) . 'h ago'
                                                   : date('d M', strtotime((string)$n['created_at'])));
                                        $tenantUrl = saUrl('tenants/view') . '?id=' . (int)($n['tenant_id'] ?? 0)
                                                   . '&from=notif&notif_type=' . urlencode($nType);
                                        // Platform-wide, not one company's: goes to the Backups page.
                                        if ($nType === 'backup_problem') { $tenantUrl = saUrl('backup-health'); $iconBi = 'bi-hdd-stack'; }
                                        if ($nType === 'website_enquiry') { $tenantUrl = saUrl('enquiries'); $iconBi = 'bi-envelope-paper'; }
                                        // Platform SMS (core/sms_platform.php alerts, core/sms_admin.php requests).
                                        if ($nType === 'sms_alert')   { $tenantUrl = saUrl('sms'); $iconBi = 'bi-chat-dots'; }
                                        if ($nType === 'sms_request') { $tenantUrl = saUrl('sms?tab=requests'); $iconBi = 'bi-chat-dots'; }
                                        // Help & Support (core/support_notify.php): straight to the reply box.
                                        if ($nType === 'support_request') { $tenantUrl = saUrl('support/request?id=' . (int)($n['ref_id'] ?? 0)) . '#reply'; $iconBi = 'bi-headset'; }
                                    ?>
                                    <a href="<?= htmlspecialchars($tenantUrl, ENT_QUOTES) ?>"
                                       class="d-flex align-items-start gap-2 text-decoration-none text-dark sa-notif-item<?= $isUnread ? ' unread' : '' ?>">
                                        <span class="notif-icon <?= $iconClass ?> mt-1">
                                            <i class="bi <?= $iconBi ?>" style="font-size:.85rem"></i>
                                        </span>
                                        <span class="flex-grow-1 overflow-hidden">
                                            <span class="d-block fw-semibold small text-truncate"><?= htmlspecialchars((string)$n['title'], ENT_QUOTES) ?></span>
                                            <span class="d-block text-muted" style="font-size:.72rem"><?= htmlspecialchars((string)$n['body'], ENT_QUOTES) ?></span>
                                            <span class="d-block text-muted" style="font-size:.67rem;margin-top:2px"><?= htmlspecialchars($timeLabel, ENT_QUOTES) ?></span>
                                        </span>
                                        <?php if ($isUnread): ?>
                                        <span class="mt-2 flex-shrink-0" style="width:7px;height:7px;border-radius:50%;background:#dc3545;display:inline-block"></span>
                                        <?php endif; ?>
                                    </a>
                                    <?php endforeach; ?>
                                    <?php endif; ?>
                                </div>
                            </li>

                            <li class="nav-item dropdown">
                                <a class="nav-link dropdown-toggle sa-user-toggle d-flex align-items-center" href="#" id="saUserDrop" data-bs-toggle="dropdown" aria-expanded="false">
                                    <span class="sa-avatar me-2"><?= htmlspecialchars($initial, ENT_QUOTES, 'UTF-8') ?></span>
                                    <span class="d-none d-xl-block text-start">
                                        <span class="d-block" style="font-size:.85rem;line-height:1.1;"><?= htmlspecialchars($name, ENT_QUOTES, 'UTF-8') ?></span>
                                        <span class="text-white-50" style="font-size:10px;text-transform:uppercase;letter-spacing:.03em;"><?= t('Operator') ?></span>
                                    </span>
                                </a>
                                <ul class="dropdown-menu dropdown-menu-end shadow border-0 mt-2" aria-labelledby="saUserDrop">
                                    <li class="px-3 py-2 border-bottom">
                                        <div class="fw-bold" style="font-size:.85rem;"><?= htmlspecialchars($name, ENT_QUOTES, 'UTF-8') ?></div>
                                        <div class="text-muted text-truncate" style="font-size:.72rem;max-width:220px;"><?= htmlspecialchars((string)($me['email'] ?? ''), ENT_QUOTES, 'UTF-8') ?></div>
                                    </li>
                                    <li><a class="dropdown-item py-2<?= $active === 'profile' ? ' active' : '' ?>" href="<?= saUrl('profile') ?>"><i class="bi bi-person-gear me-2"></i> <?= t('My Account') ?></a></li>
                                    <li><hr class="dropdown-divider"></li>
                                    <li><a class="dropdown-item py-2 text-danger fw-bold" href="<?= saUrl('logout') ?>"><i class="bi bi-box-arrow-right me-2"></i> <?= t('Sign out') ?></a></li>
                                </ul>
                            </li>
                        </ul>
                    </div>
                </div>
            </nav>
        </div>
        <?php if ($unreadCount > 0 || !empty($notifications)): ?>
        <script>
        (function () {
            const CSRF = <?= json_encode(csrf_token()) ?>;
            const bellBtn = document.getElementById('saBellBtn');
            const markAllBtn = document.getElementById('btnMarkAllRead');
            let marked = false;

            function doMark() {
                if (marked) return;
                marked = true;
                fetch('/actions/superadmin_mark_notifications_read.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: '_csrf=' + encodeURIComponent(CSRF)
                }).then(function () {
                    // Remove red badge
                    const badge = bellBtn ? bellBtn.querySelector('.sa-bell-badge') : null;
                    if (badge) badge.remove();
                    // Dim unread dots
                    document.querySelectorAll('.sa-notif-item.unread').forEach(function (el) {
                        el.classList.remove('unread');
                        const dot = el.querySelector('[style*="dc3545"]');
                        if (dot) dot.remove();
                    });
                    if (markAllBtn) markAllBtn.remove();
                }).catch(function () {});
            }

            // Mark read when bell dropdown opens
            if (bellBtn) {
                bellBtn.addEventListener('shown.bs.dropdown', doMark);
            }
            // Or via the "Mark all read" button
            if (markAllBtn) {
                markAllBtn.addEventListener('click', function (e) {
                    e.preventDefault();
                    e.stopPropagation();
                    doMark();
                });
            }
        })();
        </script>
        <?php endif; ?>
        <script>
        // Company activity alerts (first sign-in / product / sale, inactive) —
        // the server runs the scan at most every 10 minutes; this page never waits.
        (function () {
            const fd = new FormData();
            fd.append('_csrf', <?= json_encode(csrf_token()) ?>);
            if (navigator.sendBeacon) navigator.sendBeacon('/actions/superadmin_activity_scan.php', fd);
        })();
        </script>
        <?php
    }
}
