<?php
require_once __DIR__ . '/../../core/i18n_boot.php'; // t() safety net (see core/i18n_boot.php)
/**
 * app/superadmin/support.php — BJP's Help & Support area (support_center_plan.md).
 * Tabs: Inbox · Articles · Categories · Settings. Control database only; tenants never read
 * or edit anything here directly — they only see published articles, in their own words.
 */
require_once __DIR__ . '/../../core/tenant_admin.php';
require_once __DIR__ . '/../../core/superadmin_ui.php';
require_once __DIR__ . '/../../core/support_articles.php';
require_once __DIR__ . '/../../core/support_inbox.php';
require_once __DIR__ . '/../../core/support_notices.php';
require_once __DIR__ . '/../../helpers.php';

requireSuperadmin();
$me  = currentSuperadmin();
$tab = in_array($_GET['tab'] ?? '', ['inbox', 'articles', 'categories', 'replies', 'notices', 'settings'], true) ? $_GET['tab'] : 'inbox';
$notices = $tab === 'notices' ? supportNoticeList() : [];
$noticeTargets = $tab === 'notices' ? [
    'product' => getControlPdo()->query('SELECT product_key, name FROM platform_products ORDER BY sort_order')->fetchAll(PDO::FETCH_KEY_PAIR),
    'plan' => getControlPdo()->query('SELECT plan_key, name FROM plans ORDER BY name')->fetchAll(PDO::FETCH_KEY_PAIR),
    'tenant' => getControlPdo()->query("SELECT id, company_name FROM tenants WHERE status <> 'deleted' ORDER BY company_name")->fetchAll(PDO::FETCH_KEY_PAIR),
] : [];
$h   = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

$s = supportSettings();
$e = fn(string $k) => $h($s[$k] ?? '');

$categories = supportCategories();
$catalog = helpNavCatalog();
$fStatus = in_array($_GET['status'] ?? '', ['draft', 'published', 'archived', 'all'], true) ? $_GET['status'] : '';
$fCat = ctype_digit((string)($_GET['category'] ?? '')) ? (string)$_GET['category'] : '';
$fQ = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 100);
$articles = $tab === 'articles' ? supportArticleList(['status' => $fStatus, 'category_id' => $fCat, 'q' => $fQ]) : [];
$counts = getControlPdo()->query("SELECT status, COUNT(*) n FROM support_articles GROUP BY status")->fetchAll(PDO::FETCH_KEY_PAIR);
$helpRow = getControlPdo()->query("SELECT COALESCE(SUM(helpful_yes),0) y, COALESCE(SUM(helpful_no),0) n FROM support_articles WHERE status='published'")->fetch(PDO::FETCH_ASSOC);
$helpPct = ($helpRow['y'] + $helpRow['n']) > 0 ? round(100 * $helpRow['y'] / ($helpRow['y'] + $helpRow['n'])) . '%' : '—';
// Inbox (Phase 5)
$iView = in_array($_GET['view'] ?? '', ['needs_reply', 'open', 'waiting', 'resolved', 'closed', 'all'], true) ? $_GET['view'] : 'needs_reply';
$iTenant = ctype_digit((string)($_GET['tenant'] ?? '')) ? (string)$_GET['tenant'] : '';
$iPrio = isset(SUPPORT_PRIORITIES[$_GET['priority'] ?? '']) ? (string)$_GET['priority'] : '';
$iAssigned = in_array($_GET['assigned'] ?? '', ['me', 'none'], true) ? (string)$_GET['assigned'] : '';
$iProduct = preg_match('/^[a-z0-9_]{1,40}$/', (string)($_GET['product'] ?? '')) ? (string)$_GET['product'] : '';
$iQ = mb_substr(trim((string)($_GET['iq'] ?? '')), 0, 100);
$inbox = $tab === 'inbox' ? supportInboxList(['view' => $iView, 'tenant_id' => $iTenant, 'priority' => $iPrio, 'assigned' => $iAssigned, 'product' => $iProduct, 'q' => $iQ], (int)$me['id']) : [];
$stats = $tab === 'inbox' ? supportInboxStats() : [];
$tenantsForFilter = $tab === 'inbox' ? getControlPdo()->query("SELECT DISTINCT tn.id, tn.company_name FROM support_tickets t JOIN tenants tn ON tn.id = t.tenant_id WHERE t.audience = 'bjp' ORDER BY tn.company_name")->fetchAll(PDO::FETCH_ASSOC) : [];
$hasMain = $tab === 'inbox' && (bool)getControlPdo()->query("SELECT 1 FROM support_tickets WHERE audience = 'bjp' AND tenant_id = 0 LIMIT 1")->fetchColumn();
$mailState = $inbox ? supportMailStates(array_column($inbox, 'id')) : [];
$agents = $tab === 'settings' ? supportAgents() : [];
$products = $tab === 'inbox' ? getControlPdo()->query('SELECT product_key, name FROM platform_products ORDER BY sort_order')->fetchAll(PDO::FETCH_KEY_PAIR) : [];
$canned = $tab === 'replies' ? supportCannedList(false) : [];
$reqStatus = function (string $st) use ($h): string {
    $map = ['open' => ['#cfe2ff', '#084298', 'Open'], 'in_progress' => ['#bfdbfe', '#1e3a8a', 'In progress'], 'waiting_on_customer' => ['#e9ecef', '#495057', t('Waiting on company')],
            'resolved' => ['#052c65', '#fff', 'Resolved'], 'closed' => ['#6c757d', '#fff', 'Closed']];
    [$bg, $fg, $lbl] = $map[$st] ?? ['#e9ecef', '#495057', $st];
    return '<span class="badge rounded-pill" style="background:' . $bg . ';color:' . $fg . '">' . $h($lbl) . '</span>';
};
$prioBadge = fn(string $p) => '<span class="small' . ($p === 'urgent' || $p === 'high' ? ' text-danger fw-semibold' : ' text-muted') . '">' . $h(SUPPORT_PRIORITIES[$p] ?? $p) . '</span>';

$statusBadge = function (string $st) use ($h): string {
    $map = ['published' => ['#0d6efd', '#fff', 'Published'], 'draft' => ['#e9ecef', '#495057', 'Draft'], 'archived' => ['#6c757d', '#fff', 'Archived']];
    [$bg, $fg, $lbl] = $map[$st] ?? ['#e9ecef', '#495057', $st];
    return '<span class="badge rounded-pill" style="background:' . $bg . ';color:' . $fg . '">' . $h($lbl) . '</span>';
};
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<link rel="icon" type="image/png" href="<?= saUrl('assets/images/favicon.png') ?>">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex,nofollow">
<title><?= t('Support | Platform Administration') ?></title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" rel="stylesheet">
<style>
    body { background: #fff; font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; }
    .panel-card { border: 1px solid #b6ccfe; border-radius: 8px; }
    .panel-card .card-header { background: #e7f0ff; border-bottom: 1px solid #b6ccfe; font-weight: 600; }
    .stat { background: #e7f0ff; border: 1px solid #b6ccfe; border-radius: 8px; padding: 10px; text-align: center; }
    .stat b { display: block; font-size: 1.3rem; color: #0d6efd; }
    .page-chip { display: inline-block; background: #e7f0ff; color: #084298; border-radius: 4px; padding: 0 6px; font-size: .75rem; margin: 1px; }
    .tok { font-family: ui-monospace, Consolas, monospace; font-size: .85em; color: #6c757d; }
</style>
</head>
<body>

<?php renderSuperadminHeader('support', $me); ?>

<div class="container-fluid p-3">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
        <div>
            <h5 class="mb-0 fw-bold"><i class="bi bi-headset text-primary me-1"></i> <?= t('Support') ?></h5>
            <div class="text-muted small"><?= t('Help articles every company sees in its own words, and how companies reach BJP.') ?></div>
        </div>
        <?php if ($tab === 'articles'): ?>
        <a href="<?= $h(saUrl('support/article')) ?>" class="btn btn-primary"><i class="bi bi-plus-circle me-1"></i> <?= t('New article') ?></a>
        <?php elseif ($tab === 'categories'): ?>
        <button type="button" class="btn btn-primary" id="btnAddCat"><i class="bi bi-plus-circle me-1"></i> <?= t('Add category') ?></button>
        <?php elseif ($tab === 'replies'): ?>
        <button type="button" class="btn btn-primary" id="btnAddCanned"><i class="bi bi-plus-circle me-1"></i> <?= t('Add saved reply') ?></button>
        <?php elseif ($tab === 'notices'): ?>
        <button type="button" class="btn btn-primary" id="btnAddNotice"><i class="bi bi-plus-circle me-1"></i> <?= t('New notice') ?></button>
        <?php endif; ?>
    </div>

    <ul class="nav nav-tabs mb-3">
        <?php $needs = supportInboxNeedsReplyCount();
        foreach (['inbox' => ['bi-inbox', 'Inbox'], 'articles' => ['bi-journal-text', 'Articles'], 'categories' => ['bi-tags', 'Categories'], 'replies' => ['bi-chat-square-text', t('Saved replies')], 'notices' => ['bi-megaphone', 'Notices'], 'settings' => ['bi-sliders', 'Settings']] as $k => [$ic, $lbl]): ?>
        <li class="nav-item"><a class="nav-link<?= $tab === $k ? ' active' : '' ?>" href="<?= $h(saUrl('support?tab=' . $k)) ?>"><i class="bi <?= $ic ?> me-1"></i><?= $lbl ?><?php if ($k === 'inbox' && $needs > 0): ?> <span class="badge rounded-pill bg-danger"><?= $needs ?></span><?php endif; ?></a></li>
        <?php endforeach; ?>
    </ul>

<?php if (in_array($tab, ['inbox', 'settings'], true) && !supportMailConfigured()): ?>
    <div class="alert alert-danger d-flex flex-wrap align-items-center gap-2" role="alert">
        <i class="bi bi-envelope-exclamation"></i>
        <span class="flex-grow-1"><?= t('Email is not set up, so nobody is emailed about new requests and companies do not get your replies by email.') ?></span>
        <a class="btn btn-sm btn-danger" href="<?= $h(saUrl('settings')) ?>"><i class="bi bi-gear me-1"></i><?= t('Set up email') ?></a>
    </div>
<?php endif; ?>
<?php if ($tab === 'inbox'): ?>
    <div class="row g-2 mb-3">
        <div class="col-6 col-md-3"><div class="stat"><b><?= (int)$stats['needs_reply'] ?></b><span class="small text-muted"><?= t('Need a reply') ?></span></div></div>
        <div class="col-6 col-md-3"><div class="stat"><b class="<?= $stats['overdue'] ? 'text-danger' : '' ?>"><?= (int)$stats['overdue'] ?></b><span class="small text-muted"><?= t('First reply overdue') ?></span></div></div>
        <div class="col-6 col-md-3"><div class="stat"><b><?= $stats['avg_first_hours'] === null ? '—' : $h($stats['avg_first_hours'] . 'h') ?></b><span class="small text-muted"><?= t('Avg first reply (30 days)') ?></span></div></div>
        <div class="col-6 col-md-3"><div class="stat"><b><?= $stats['rating'] === null ? '—' : $h($stats['rating'] . ' / 5') ?></b><span class="small text-muted"><?= t('Rating (') ?><?= (int)$stats['ratings'] ?> <?= t('in 30 days)') ?></span></div></div>
    </div>

    <form class="row g-2 mb-3" method="get" action="<?= $h(saUrl('support')) ?>">
        <input type="hidden" name="tab" value="inbox">
        <div class="col-12 col-md-3"><input type="search" class="form-control" name="iq" value="<?= $h($iQ) ?>" placeholder="<?= htmlspecialchars(t('Ref, subject or company')) ?>" aria-label="<?= htmlspecialchars(t('Search requests')) ?>"></div>
        <div class="col-6 col-md-2"><select class="form-select" name="view" aria-label="<?= htmlspecialchars(t('Show')) ?>">
            <?php foreach (['needs_reply' => 'Needs a reply', 'open' => 'Open / in progress', 'waiting' => t('Waiting on company'), 'resolved' => 'Resolved', 'closed' => 'Closed', 'all' => 'All'] as $k => $l): ?>
            <option value="<?= $k ?>"<?= $iView === $k ? ' selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></div>
        <div class="col-6 col-md-2"><select class="form-select select2-static" name="tenant" aria-label="<?= htmlspecialchars(t('Company')) ?>"><option value=""><?= t('All companies') ?></option>
            <?php if ($hasMain): ?><option value="0"<?= $iTenant === '0' ? ' selected' : '' ?>><?= $h(supportCompanyLabel(['tenant_id' => 0])) ?></option><?php endif; ?>
            <?php foreach ($tenantsForFilter as $tn): ?><option value="<?= (int)$tn['id'] ?>"<?= $iTenant === (string)$tn['id'] ? ' selected' : '' ?>><?= $h($tn['company_name']) ?></option><?php endforeach; ?></select></div>
        <div class="col-4 col-md-1"><select class="form-select" name="product" aria-label="<?= htmlspecialchars(t('Product')) ?>"><option value=""><?= t('Product') ?></option>
            <?php foreach ($products as $pk => $pn): ?><option value="<?= $h($pk) ?>"<?= $iProduct === $pk ? ' selected' : '' ?>><?= $h($pn) ?></option><?php endforeach; ?></select></div>
        <div class="col-4 col-md-1"><select class="form-select" name="priority" aria-label="<?= htmlspecialchars(t('Priority')) ?>"><option value=""><?= t('Priority') ?></option>
            <?php foreach (SUPPORT_PRIORITIES as $k => $l): ?><option value="<?= $k ?>"<?= $iPrio === $k ? ' selected' : '' ?>><?= $h(ucfirst($k)) ?></option><?php endforeach; ?></select></div>
        <div class="col-4 col-md-1"><select class="form-select" name="assigned" aria-label="<?= htmlspecialchars(t('Assigned')) ?>"><option value=""><?= t('Anyone') ?></option>
            <option value="me"<?= $iAssigned === 'me' ? ' selected' : '' ?>><?= t('Me') ?></option><option value="none"<?= $iAssigned === 'none' ? ' selected' : '' ?>><?= t('Unassigned') ?></option></select></div>
        <div class="col-12 col-md-2 d-grid"><button class="btn btn-outline-primary"><i class="bi bi-funnel me-1"></i><?= t('Filter') ?></button></div>
    </form>

    <div class="table-responsive">
    <table class="table table-hover align-middle bms-cards-mobile">
        <thead class="table-dark"><tr><th><?= t('Ref') ?></th><th><?= t('Company') ?></th><th><?= t('Subject') ?></th><th><?= t('From') ?></th><th><?= t('Priority') ?></th><th><?= t('Status') ?></th><th><?= t('First reply') ?></th><th><?= t('Assigned') ?></th><th><?= t('Last activity') ?></th><th class="text-end"><?= t('Action') ?></th></tr></thead>
        <tbody>
        <?php if (!$inbox): ?><tr><td colspan="10" class="text-center text-muted py-4"><?= t('Nothing here.') ?></td></tr><?php endif; ?>
        <?php foreach ($inbox as $r): $sla = $r['sla']; $url = saUrl('support/request?id=' . (int)$r['id']); $ms = $mailState[(int)$r['id']] ?? null; ?>
            <tr>
                <td class="font-monospace small"><a class="text-decoration-none" href="<?= $h(saUrl('support/request?id=' . (int)$r['id'])) ?>"><?= $h($r['ref_no']) ?></a>
                    <?php if ($r['forwarded_from']): ?><div class="text-muted" style="font-size:.7rem">from <?= $h($r['forwarded_from']) ?></div><?php endif; ?></td>
                <td><?= $h(supportCompanyLabel($r)) ?><div class="small text-muted"><?= $h($products[$r['product_key']] ?? '') ?></div></td>
                <td><a class="text-decoration-none fw-semibold" href="<?= $h(saUrl('support/request?id=' . (int)$r['id'])) ?>"><?= $h($r['subject']) ?></a></td>
                <td class="small"><?= $h($r['user_name']) ?><div class="text-muted"><?= $h($r['user_role'] ?? '') ?></div></td>
                <td><?= $prioBadge($r['priority']) ?></td>
                <td><?= $reqStatus($r['status']) ?>
                    <?php if ($ms && $ms['status'] === 'failed'): ?><div class="small text-danger" title="<?= $h($ms['error']) ?>"><i class="bi bi-envelope-x me-1"></i><?= t('Email failed') ?></div>
                    <?php elseif ($ms): ?><div class="small text-muted"><i class="bi bi-envelope-check me-1"></i><?= t('Emailed') ?></div><?php endif; ?></td>
                <td class="small <?= $sla['overdue'] ? 'text-danger fw-semibold' : ($sla['answered'] && !$sla['met'] ? 'text-warning' : 'text-muted') ?>"><?= $h($r['sla_label']) ?></td>
                <td class="small"><?php if ($r['assignee_name'] !== null): ?><?= $h($r['assignee_name']) ?><?php else: ?><span class="text-muted"><?= t('Unassigned') ?></span><?php if ($r['status'] !== 'closed'): ?>
                    <div><button type="button" class="btn btn-link btn-sm p-0 js-take" data-id="<?= (int)$r['id'] ?>"><?= t('Take it') ?></button></div><?php endif; ?><?php endif; ?></td>
                <td class="small text-muted"><?= $h(date('d M H:i', strtotime((string)$r['last_activity_at']))) ?></td>
                <td class="text-end text-nowrap"><?php if ($r['status'] === 'closed'): ?><a class="btn btn-sm btn-outline-secondary" href="<?= $h($url) ?>"><i class="bi bi-eye me-1"></i><?= t('View') ?></a>
                    <?php else: ?><a class="btn btn-sm <?= $r['needs_reply'] ? 'btn-primary' : 'btn-outline-primary' ?>" href="<?= $h($url . '#reply') ?>"><i class="bi bi-reply-fill me-1"></i><?= t('Reply') ?></a><?php endif; ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <p class="small text-muted"><?= t('Only requests sent by company admins, or forwarded to BJP by them, appear here. Reply targets count business hours (Mon–Fri 08:00–17:00 EAT); urgent requests count day and night.') ?></p>

<?php elseif ($tab === 'replies'): ?>
    <div class="table-responsive">
    <table class="table table-hover align-middle bms-cards-mobile">
        <thead class="table-dark"><tr><th><?= t('Name') ?></th><th><?= t('Text') ?></th><th><?= t('Status') ?></th><th class="text-end"><?= t('Actions') ?></th></tr></thead>
        <tbody>
        <?php if (!$canned): ?><tr><td colspan="4" class="text-center text-muted py-4"><?= t('No saved replies yet.') ?></td></tr><?php endif; ?>
        <?php foreach ($canned as $cr): ?>
            <tr>
                <td class="fw-semibold"><?= $h($cr['title']) ?></td>
                <td class="small text-muted" style="max-width:520px;white-space:pre-wrap"><?= $h(mb_strimwidth((string)$cr['body'], 0, 220, '…')) ?></td>
                <td><?= $cr['is_active'] ? '<span class="badge rounded-pill" style="background:#0d6efd">' . t('In use') . '</span>' : '<span class="badge rounded-pill" style="background:#6c757d">' . t('Retired') . '</span>' ?></td>
                <td class="text-end">
                    <div class="dropdown d-flex justify-content-end">
                        <button class="btn btn-sm btn-outline-primary dropdown-toggle shadow-sm px-2" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="<?= htmlspecialchars(t('Actions')) ?>"><i class="bi bi-gear-fill me-1"></i></button>
                        <ul class="dropdown-menu dropdown-menu-end shadow border-0 p-2">
                            <li><button class="dropdown-item py-2 rounded js-edit-canned" data-id="<?= (int)$cr['id'] ?>" data-title="<?= $h($cr['title']) ?>" data-body="<?= $h($cr['body']) ?>"><i class="bi bi-pencil text-primary me-2"></i> <?= t('Edit') ?></button></li>
                            <li><button class="dropdown-item py-2 rounded js-canned-active" data-id="<?= (int)$cr['id'] ?>" data-active="<?= $cr['is_active'] ? '0' : '1' ?>"><i class="bi <?= $cr['is_active'] ? 'bi-archive' : 'bi-arrow-counterclockwise' ?> text-primary me-2"></i> <?= $cr['is_active'] ? t('Retire') : t('Use again') ?></button></li>
                        </ul>
                    </div>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <div class="modal fade" id="cannedModal" tabindex="-1" aria-labelledby="cannedTitle" aria-hidden="true">
        <div class="modal-dialog modal-lg"><div class="modal-content">
            <div class="modal-header bg-primary text-white"><h5 class="modal-title" id="cannedTitle"><i class="bi bi-chat-square-text me-1"></i> <?= t('Saved reply') ?></h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= htmlspecialchars(t('Close')) ?>"></button></div>
            <form id="cannedForm" autocomplete="off">
                <div class="modal-body">
                    <input type="hidden" name="action" value="save_canned"><input type="hidden" name="id" id="canned_id">
                    <div class="mb-3"><label class="form-label" for="canned_title"><?= t('Name') ?> <span class="text-danger">*</span></label><input class="form-control" id="canned_title" name="title" maxlength="191" required></div>
                    <div class="mb-0"><label class="form-label" for="canned_body"><?= t('Reply text') ?> <span class="text-danger">*</span></label><textarea class="form-control" id="canned_body" name="body" rows="7" maxlength="5000" required></textarea></div>
                </div>
                <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= t('Cancel') ?></button><button type="submit" class="btn btn-primary"><i class="bi bi-check-circle me-1"></i> <?= t('Save') ?></button></div>
            </form>
        </div></div>
    </div>

<?php elseif ($tab === 'notices'): ?>
    <p class="small text-muted"><?= t('A banner at the top of every page for the companies you choose, between the start and end time. Each person can close it for themselves.') ?></p>
    <div class="table-responsive">
    <table class="table table-hover align-middle bms-cards-mobile">
        <thead class="table-dark"><tr><th><?= t('Notice') ?></th><th><?= t('Level') ?></th><th><?= t('Who sees it') ?></th><th><?= t('From') ?></th><th><?= t('Until') ?></th><th><?= t('State') ?></th><th class="text-end"><?= t('Actions') ?></th></tr></thead>
        <tbody>
        <?php if (!$notices): ?><tr><td colspan="7" class="text-center text-muted py-4"><?= t('No notices yet.') ?></td></tr><?php endif; ?>
        <?php foreach ($notices as $n):
            $who = $n['target'] === 'all' ? t('All companies') : (SUPPORT_NOTICE_TARGETS[$n['target']] . ': ' . ($noticeTargets[$n['target']][$n['target_value']] ?? $n['target_value']));
            $stateBadge = ['live' => '<span class="badge rounded-pill" style="background:#0d6efd">' . t('Live') . '</span>', 'scheduled' => '<span class="badge rounded-pill" style="background:#cfe2ff;color:#084298">' . t('Scheduled') . '</span>', 'ended' => '<span class="badge rounded-pill" style="background:#6c757d">' . t('Ended') . '</span>'][$n['state']]; ?>
            <tr>
                <td><div class="fw-semibold"><?= $h($n['title']) ?></div><div class="small text-muted"><?= $h(mb_strimwidth((string)$n['body'], 0, 120, '…')) ?></div></td>
                <td class="small"><?= $h(SUPPORT_NOTICE_LEVELS[$n['level']] ?? $n['level']) ?></td>
                <td class="small"><?= $h($who) ?></td>
                <td class="small"><?= $h(date('d M Y H:i', strtotime((string)$n['starts_at']))) ?></td>
                <td class="small"><?= $n['ends_at'] ? $h(date('d M Y H:i', strtotime((string)$n['ends_at']))) : '—' ?></td>
                <td><?= $stateBadge ?></td>
                <td class="text-end">
                    <div class="dropdown d-flex justify-content-end">
                        <button class="btn btn-sm btn-outline-primary dropdown-toggle shadow-sm px-2" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="<?= htmlspecialchars(t('Actions')) ?>"><i class="bi bi-gear-fill me-1"></i></button>
                        <ul class="dropdown-menu dropdown-menu-end shadow border-0 p-2">
                            <li><button class="dropdown-item py-2 rounded js-edit-notice" data-n="<?= $h(json_encode(['id' => (int)$n['id'], 'title' => $n['title'], 'body' => $n['body'], 'level' => $n['level'], 'target' => $n['target'], 'target_value' => $n['target_value'], 'starts_at' => substr(str_replace(' ', 'T', (string)$n['starts_at']), 0, 16), 'ends_at' => $n['ends_at'] ? substr(str_replace(' ', 'T', (string)$n['ends_at']), 0, 16) : ''])) ?>"><i class="bi bi-pencil text-primary me-2"></i> <?= t('Edit') ?></button></li>
                            <?php if ($n['state'] !== 'ended'): ?>
                            <li><hr class="dropdown-divider"></li>
                            <li><button class="dropdown-item py-2 rounded text-danger js-end-notice" data-id="<?= (int)$n['id'] ?>"><i class="bi bi-stop-circle text-danger me-2"></i> <?= t('End now') ?></button></li>
                            <?php endif; ?>
                        </ul>
                    </div>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <div class="modal fade" id="noticeModal" tabindex="-1" aria-labelledby="noticeTitle" aria-hidden="true">
        <div class="modal-dialog modal-lg"><div class="modal-content">
            <div class="modal-header bg-primary text-white"><h5 class="modal-title" id="noticeTitle"><i class="bi bi-megaphone me-1"></i> <?= t('Notice') ?></h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= htmlspecialchars(t('Close')) ?>"></button></div>
            <form id="noticeForm" autocomplete="off">
                <div class="modal-body">
                    <input type="hidden" name="action" value="save_notice"><input type="hidden" name="id" id="n_id">
                    <div class="mb-3"><label class="form-label" for="n_title"><?= t('Title') ?> <span class="text-danger">*</span></label><input class="form-control" id="n_title" name="title" maxlength="191" required></div>
                    <div class="mb-3"><label class="form-label" for="n_body"><?= t('Message') ?> <span class="text-danger">*</span></label><textarea class="form-control" id="n_body" name="body" rows="3" maxlength="1000" required></textarea></div>
                    <div class="row g-2 mb-3">
                        <div class="col-md-4"><label class="form-label" for="n_level"><?= t('Level') ?></label><select class="form-select" id="n_level" name="level"><?php foreach (SUPPORT_NOTICE_LEVELS as $k => $l): ?><option value="<?= $k ?>"><?= $l ?></option><?php endforeach; ?></select></div>
                        <div class="col-md-4"><label class="form-label" for="n_target"><?= t('Who sees it') ?></label><select class="form-select" id="n_target" name="target"><?php foreach (SUPPORT_NOTICE_TARGETS as $k => $l): ?><option value="<?= $k ?>"><?= $l ?></option><?php endforeach; ?></select></div>
                        <div class="col-md-4"><label class="form-label" for="n_value"><?= t('Which one') ?></label>
                            <select class="form-select" id="n_value" name="target_value"><option value="">—</option>
                                <?php foreach (['product' => 'Products', 'plan' => 'Plans', 'tenant' => 'Companies'] as $tk => $tl): ?>
                                <optgroup label="<?= $tl ?>" data-target="<?= $tk ?>"><?php foreach ($noticeTargets[$tk] ?? [] as $vk => $vn): ?><option value="<?= $h($vk) ?>" data-target="<?= $tk ?>"><?= $h($vn) ?></option><?php endforeach; ?></optgroup>
                                <?php endforeach; ?>
                            </select></div>
                    </div>
                    <div class="row g-2">
                        <div class="col-md-6"><label class="form-label" for="n_start"><?= t('Starts (EAT)') ?> <span class="text-danger">*</span></label><input type="datetime-local" class="form-control" id="n_start" name="starts_at" required></div>
                        <div class="col-md-6"><label class="form-label" for="n_end"><?= t('Ends (EAT, optional)') ?></label><input type="datetime-local" class="form-control" id="n_end" name="ends_at"></div>
                    </div>
                </div>
                <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= t('Cancel') ?></button><button type="submit" class="btn btn-primary"><i class="bi bi-check-circle me-1"></i> <?= t('Save') ?></button></div>
            </form>
        </div></div>
    </div>

<?php elseif ($tab === 'articles'): ?>
    <div class="row g-2 mb-3">
        <div class="col-6 col-md-3"><div class="stat"><b><?= (int)($counts['published'] ?? 0) ?></b><span class="small text-muted"><?= t('Published') ?></span></div></div>
        <div class="col-6 col-md-3"><div class="stat"><b><?= (int)($counts['draft'] ?? 0) ?></b><span class="small text-muted"><?= t('Drafts to review') ?></span></div></div>
        <div class="col-6 col-md-3"><div class="stat"><b><?= (int)($counts['archived'] ?? 0) ?></b><span class="small text-muted"><?= t('Archived') ?></span></div></div>
        <div class="col-6 col-md-3"><div class="stat"><b><?= $h($helpPct) ?></b><span class="small text-muted"><?= t('Found helpful') ?></span></div></div>
    </div>

    <form class="row g-2 mb-3" method="get" action="<?= $h(saUrl('support')) ?>">
        <input type="hidden" name="tab" value="articles">
        <div class="col-12 col-md-4"><input type="search" class="form-control" name="q" value="<?= $h($fQ) ?>" placeholder="<?= htmlspecialchars(t('Search titles')) ?>" aria-label="<?= htmlspecialchars(t('Search titles')) ?>"></div>
        <div class="col-6 col-md-3">
            <select class="form-select" name="status" aria-label="<?= htmlspecialchars(t('Status')) ?>">
                <option value=""><?= t('Published + drafts') ?></option>
                <?php foreach (['published' => 'Published', 'draft' => 'Drafts', 'archived' => 'Archived', 'all' => 'All'] as $k => $l): ?>
                <option value="<?= $k ?>"<?= $fStatus === $k ? ' selected' : '' ?>><?= $l ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-6 col-md-3">
            <select class="form-select select2-static" name="category" aria-label="<?= htmlspecialchars(t('Category')) ?>">
                <option value=""><?= t('All categories') ?></option>
                <?php foreach ($categories as $c): ?>
                <option value="<?= (int)$c['id'] ?>"<?= $fCat === (string)$c['id'] ? ' selected' : '' ?>><?= $h($c['name_en']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-12 col-md-2 d-grid"><button class="btn btn-outline-primary"><i class="bi bi-funnel me-1"></i><?= t('Filter') ?></button></div>
    </form>

    <div class="table-responsive">
    <table class="table table-hover align-middle bms-cards-mobile">
        <thead class="table-dark"><tr><th><?= t('Title') ?></th><th><?= t('Category') ?></th><th><?= t('Pages') ?></th><th><?= t('Status') ?></th><th class="text-end"><?= t('Views') ?></th><th class="text-end"><?= t('Helpful') ?></th><th><?= t('Updated') ?></th><th class="text-end"><?= t('Actions') ?></th></tr></thead>
        <tbody>
        <?php if (!$articles): ?>
            <tr><td colspan="8" class="text-center text-muted py-4"><?= t('No articles found.') ?></td></tr>
        <?php endif; ?>
        <?php foreach ($articles as $a):
            $votes = (int)$a['helpful_yes'] + (int)$a['helpful_no'];
            $pct = $votes ? round(100 * $a['helpful_yes'] / $votes) . '% of ' . $votes : '—'; ?>
            <tr>
                <td>
                    <a href="<?= $h(saUrl('support/article?id=' . (int)$a['id'])) ?>" class="fw-semibold text-decoration-none"><?= $h($a['title_en']) ?></a>
                    <?php if ($a['is_faq']): ?><span class="badge text-bg-light border ms-1">FAQ</span><?php endif; ?>
                    <?php if ($a['video_url']): ?><i class="bi bi-play-circle text-primary ms-1" title="<?= htmlspecialchars(t('Has a video')) ?>"></i><?php endif; ?>
                    <?php if (trim((string)$a['title_sw']) === ''): ?><div class="small text-muted"><?= t('No Swahili yet — English is shown') ?></div><?php endif; ?>
                </td>
                <td><?= $h($a['category'] ?? '—') ?></td>
                <td><?php if (!$a['page_keys']): ?><span class="small text-muted"><?= t('General (everyone)') ?></span><?php endif;
                    foreach ($a['page_keys'] as $pk): ?><span class="page-chip"><?= $h($catalog[$pk]['label'] ?? $pk) ?></span><?php endforeach; ?></td>
                <td><?= $statusBadge($a['status']) ?></td>
                <td class="text-end"><?= (int)$a['views'] ?></td>
                <td class="text-end small"><?= $h($pct) ?></td>
                <td class="small text-muted"><?= $h(date('d M Y', strtotime((string)($a['updated_at'] ?? $a['created_at'])))) ?></td>
                <td class="text-end">
                    <div class="dropdown d-flex justify-content-end">
                        <button class="btn btn-sm btn-outline-primary dropdown-toggle shadow-sm px-2" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="<?= htmlspecialchars(t('Actions')) ?>"><i class="bi bi-gear-fill me-1"></i></button>
                        <ul class="dropdown-menu dropdown-menu-end shadow border-0 p-2">
                            <li><a class="dropdown-item py-2 rounded" href="<?= $h(saUrl('support/article?id=' . (int)$a['id'])) ?>"><i class="bi bi-pencil text-primary me-2"></i> <?= t('Edit') ?></a></li>
                            <?php if ($a['status'] !== 'published'): ?>
                            <li><button class="dropdown-item py-2 rounded js-status" data-id="<?= (int)$a['id'] ?>" data-status="published"><i class="bi bi-send text-primary me-2"></i> <?= t('Publish') ?></button></li>
                            <?php endif; ?>
                            <?php if ($a['status'] === 'published'): ?>
                            <li><button class="dropdown-item py-2 rounded js-status" data-id="<?= (int)$a['id'] ?>" data-status="draft"><i class="bi bi-eye-slash text-primary me-2"></i> <?= t('Move to drafts') ?></button></li>
                            <?php endif; ?>
                            <?php if ($a['status'] !== 'archived'): ?>
                            <li><hr class="dropdown-divider"></li>
                            <li><button class="dropdown-item py-2 rounded text-danger js-status" data-id="<?= (int)$a['id'] ?>" data-status="archived"><i class="bi bi-archive text-danger me-2"></i> <?= t('Archive') ?></button></li>
                            <?php else: ?>
                            <li><button class="dropdown-item py-2 rounded js-status" data-id="<?= (int)$a['id'] ?>" data-status="draft"><i class="bi bi-arrow-counterclockwise text-primary me-2"></i> <?= t('Restore to drafts') ?></button></li>
                            <?php endif; ?>
                        </ul>
                    </div>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>

<?php elseif ($tab === 'categories'): ?>
    <div class="table-responsive">
    <table class="table table-hover align-middle bms-cards-mobile">
        <thead class="table-dark"><tr><th><?= t('Name') ?></th><th><?= t('Swahili') ?></th><th><?= t('Icon') ?></th><th class="text-end"><?= t('Order') ?></th><th class="text-end"><?= t('Articles') ?></th><th><?= t('Status') ?></th><th class="text-end"><?= t('Actions') ?></th></tr></thead>
        <tbody>
        <?php if (!$categories): ?><tr><td colspan="7" class="text-center text-muted py-4"><?= t('No categories yet.') ?></td></tr><?php endif; ?>
        <?php foreach ($categories as $c): ?>
            <tr>
                <td class="fw-semibold"><?= $h($c['name_en']) ?></td>
                <td><?= $h($c['name_sw'] ?? '') ?></td>
                <td><i class="bi bi-<?= $h($c['icon']) ?> text-primary"></i></td>
                <td class="text-end"><?= (int)$c['sort_order'] ?></td>
                <td class="text-end"><?= (int)$c['article_count'] ?></td>
                <td><?= $c['is_active'] ? '<span class="badge rounded-pill" style="background:#0d6efd">' . t('Shown') . '</span>' : '<span class="badge rounded-pill" style="background:#6c757d">' . t('Hidden') . '</span>' ?></td>
                <td class="text-end">
                    <div class="dropdown d-flex justify-content-end">
                        <button class="btn btn-sm btn-outline-primary dropdown-toggle shadow-sm px-2" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="<?= htmlspecialchars(t('Actions')) ?>"><i class="bi bi-gear-fill me-1"></i></button>
                        <ul class="dropdown-menu dropdown-menu-end shadow border-0 p-2">
                            <li><button class="dropdown-item py-2 rounded js-edit-cat"
                                data-id="<?= (int)$c['id'] ?>" data-name_en="<?= $h($c['name_en']) ?>" data-name_sw="<?= $h($c['name_sw'] ?? '') ?>"
                                data-icon="<?= $h($c['icon']) ?>" data-sort_order="<?= (int)$c['sort_order'] ?>"><i class="bi bi-pencil text-primary me-2"></i> <?= t('Edit') ?></button></li>
                            <li><button class="dropdown-item py-2 rounded js-cat-active" data-id="<?= (int)$c['id'] ?>" data-active="<?= $c['is_active'] ? '0' : '1' ?>">
                                <i class="bi <?= $c['is_active'] ? 'bi-eye-slash' : 'bi-eye' ?> text-primary me-2"></i> <?= $c['is_active'] ? t('Hide') : t('Show') ?></button></li>
                        </ul>
                    </div>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <p class="small text-muted"><?= t('Names may use') ?> <span class="tok"><?= t('{Shops}') ?></span> / <span class="tok"><?= t('{shops}') ?></span><?= t(': Smart POS companies see "Shops", others "Warehouses".') ?></p>

    <div class="modal fade" id="catModal" tabindex="-1" aria-labelledby="catModalTitle" aria-hidden="true">
        <div class="modal-dialog"><div class="modal-content">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title" id="catModalTitle"><i class="bi bi-tags me-1"></i> <?= t('Category') ?></h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= htmlspecialchars(t('Close')) ?>"></button>
            </div>
            <form id="catForm" autocomplete="off">
                <div class="modal-body">
                    <input type="hidden" name="action" value="save_category">
                    <input type="hidden" name="id" id="cat_id">
                    <div class="mb-3"><label class="form-label" for="cat_name_en"><?= t('Name (English)') ?> <span class="text-danger">*</span></label><input class="form-control" id="cat_name_en" name="name_en" maxlength="120" required></div>
                    <div class="mb-3"><label class="form-label" for="cat_name_sw"><?= t('Name (Swahili)') ?></label><input class="form-control" id="cat_name_sw" name="name_sw" maxlength="120"></div>
                    <div class="row g-2">
                        <div class="col-8"><label class="form-label" for="cat_icon"><?= t('Icon') ?></label>
                            <select class="form-select" id="cat_icon" name="icon"><?php foreach (SUPPORT_CATEGORY_ICONS as $ic): ?><option value="<?= $h($ic) ?>"><?= $h($ic) ?></option><?php endforeach; ?></select></div>
                        <div class="col-4"><label class="form-label" for="cat_sort"><?= t('Order') ?></label><input type="number" class="form-control" id="cat_sort" name="sort_order" value="0"></div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= t('Cancel') ?></button>
                    <button type="submit" class="btn btn-primary"><i class="bi bi-check-circle me-1"></i> <?= t('Save') ?></button>
                </div>
            </form>
        </div></div>
    </div>

<?php else: ?>
    <form id="supportForm" autocomplete="off">
        <input type="hidden" name="action" value="save_support">
        <div class="row g-3">
            <div class="col-12 col-lg-6">
                <div class="card panel-card h-100">
                    <div class="card-header"><i class="bi bi-telephone text-primary me-1"></i> <?= t('Contact details') ?></div>
                    <div class="card-body">
                        <p class="text-muted small"><?= t('Shown to company admins only.') ?></p>
                        <div class="mb-3">
                            <label class="form-label" for="support_email"><?= t('Support email') ?></label>
                            <input type="email" class="form-control" id="support_email" name="support_email" maxlength="191" value="<?= $e('support_email') ?>">
                        </div>
                        <div class="row g-2 mb-3">
                            <div class="col-sm-6">
                                <label class="form-label" for="support_phone"><?= t('Phone') ?></label>
                                <input type="text" class="form-control" id="support_phone" name="support_phone" maxlength="30" placeholder="+255 …" value="<?= $e('support_phone') ?>">
                            </div>
                            <div class="col-sm-6">
                                <label class="form-label" for="support_whatsapp"><?= t('WhatsApp') ?></label>
                                <input type="text" class="form-control" id="support_whatsapp" name="support_whatsapp" maxlength="30" placeholder="+255 …" value="<?= $e('support_whatsapp') ?>">
                            </div>
                        </div>
                        <div class="mb-3">
                            <label class="form-label" for="support_hours"><?= t('Office hours') ?></label>
                            <input type="text" class="form-control" id="support_hours" name="support_hours" maxlength="191" placeholder="<?= htmlspecialchars(t('Mon–Fri 08:00–17:00 EAT')) ?>" value="<?= $e('support_hours') ?>">
                        </div>
                        <div class="mb-0">
                            <label class="form-label" for="support_login_help"><?= t('Login page help text') ?></label>
                            <textarea class="form-control" id="support_login_help" name="support_login_help" rows="2" maxlength="500"><?= $e('support_login_help') ?></textarea>
                            <div class="form-text"><?= t('Shown in the Help Center box on every company\'s login page.') ?></div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-12 col-lg-6">
                <div class="card panel-card h-100">
                    <div class="card-header"><i class="bi bi-inbox text-primary me-1"></i> <?= t('Requests') ?></div>
                    <div class="card-body">
                        <div class="mb-3">
                            <label class="form-label" for="support_recipients"><?= t('Who receives new requests') ?></label>
                            <input type="text" class="form-control" id="support_recipients" name="support_recipients" placeholder="<?= htmlspecialchars(t('agent1@…, agent2@…')) ?>" value="<?= $e('support_recipients') ?>">
                            <div class="form-text"><?= t('Email addresses, separated by commas. Empty = every superadmin. The support email and the assigned agent are always included.') ?></div>
                        </div>
                        <div class="mb-3">
                            <label class="form-label" for="support_default_agent"><?= t('Assign new requests to') ?></label>
                            <select class="form-select select2-static" id="support_default_agent" name="support_default_agent">
                                <option value=""><?= t('Nobody (someone takes it)') ?></option>
                                <?php foreach ($agents as $ag): ?><option value="<?= (int)$ag['id'] ?>"<?= $e('support_default_agent') === (string)$ag['id'] ? ' selected' : '' ?>><?= $h($ag['name']) ?></option><?php endforeach; ?>
                            </select>
                        </div>
                        <div class="mb-3">
                            <label class="form-label" for="support_autoreply"><?= t('Auto-reply text') ?></label>
                            <textarea class="form-control" id="support_autoreply" name="support_autoreply" rows="2" maxlength="1000"><?= $e('support_autoreply') ?></textarea>
                        </div>
                        <label class="form-label mb-0"><?= t('First-reply targets (business hours)') ?></label>
                        <div class="form-text mt-0 mb-1"><?= t('Urgent counts day and night, weekends too.') ?></div>
                        <div class="row g-2 mb-3">
                            <?php foreach (['urgent' => 'Urgent', 'high' => 'High', 'normal' => 'Normal', 'low' => 'Low'] as $k => $lbl): ?>
                            <div class="col-6 col-md-3">
                                <div class="input-group input-group-sm">
                                    <span class="input-group-text"><?= $lbl ?></span>
                                    <input type="number" min="1" class="form-control" name="support_sla_<?= $k ?>" aria-label="<?= $lbl ?> target in hours" value="<?= $e('support_sla_' . $k) ?>">
                                </div>
                            </div>
                            <?php endforeach; ?>
                        </div>
                        <div class="row g-2">
                            <div class="col-sm-6">
                                <label class="form-label" for="support_autoclose_days"><?= t('Close resolved requests after (days)') ?></label>
                                <input type="number" min="1" max="60" class="form-control" id="support_autoclose_days" name="support_autoclose_days" value="<?= $e('support_autoclose_days') ?>">
                            </div>
                            <div class="col-sm-6">
                                <label class="form-label" for="support_attach_max_mb"><?= t('Attachment limit (MB)') ?></label>
                                <input type="number" min="1" max="20" class="form-control" id="support_attach_max_mb" name="support_attach_max_mb" value="<?= $e('support_attach_max_mb') ?>">
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div class="mt-3">
            <button type="submit" class="btn btn-primary"><i class="bi bi-check-circle me-1"></i> <?= t('Save support settings') ?></button>
        </div>
    </form>
<?php endif; ?>
</div>

<script src="https://cdn.jsdelivr.net/npm/jquery@3.7.1/dist/jquery.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
<script>
const SA_CSRF_TOKEN = <?= json_encode(csrf_token()) ?>;
const ART_URL = '/actions/superadmin_support_articles.php';

function saPost(url, data, btn) {
    const orig = btn ? btn.html() : null;
    if (btn) btn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm me-1"></span> '+<?= tj('Saving...') ?>+'');
    data.push({ name: '_csrf', value: SA_CSRF_TOKEN });
    return $.ajax({ url: url, method: 'POST', dataType: 'json', data: $.param(data) })
        .fail(function (xhr) {
            let msg = 'The change could not be saved.';
            try { const j = JSON.parse(xhr.responseText); if (j && j.message) msg = j.message; } catch (err) {}
            Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: msg });
        })
        .always(function () { if (btn) btn.prop('disabled', false).html(orig); });
}
function done(res, reload) {
    if (res && res.success) {
        Swal.fire({ icon: 'success', title: <?= tj('Saved') ?>, text: res.message, timer: 1600, showConfirmButton: false });
        if (reload) setTimeout(function () { location.reload(); }, 900);
    } else {
        Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: (res && res.message) || <?= tj('The change could not be saved.') ?> });
    }
}

$('.select2-static').each(function () { $(this).select2({ theme: 'bootstrap-5', width: '100%' }); });

$('#supportForm').on('submit', function (e) {
    e.preventDefault();
    saPost('/actions/superadmin_support_settings.php', $(this).serializeArray(), $(this).find('[type="submit"]')).done(function (r) { done(r, false); });
});

$('.js-status').on('click', function () {
    const id = $(this).data('id'), status = $(this).data('status');
    const ask = status === 'archived'
        ? { title: <?= tj('Archive this article?') ?>, text: <?= tj('Companies stop seeing it. You can restore it later.') ?>, icon: 'warning', confirmButtonColor: '#dc3545', confirmButtonText: <?= tj('Archive') ?> }
        : status === 'published'
        ? { title: <?= tj('Publish this article?') ?>, text: <?= tj('Every company that can open its pages will see it.') ?>, icon: 'question', confirmButtonText: <?= tj('Publish') ?> }
        : { title: <?= tj('Move to drafts?') ?>, text: <?= tj('Companies stop seeing it until it is published again.') ?>, icon: 'question', confirmButtonText: <?= tj('Move to drafts') ?> };
    Swal.fire(Object.assign({ showCancelButton: true }, ask)).then(function (r) {
        if (!r.isConfirmed) return;
        saPost(ART_URL, [{ name: 'action', value: 'set_status' }, { name: 'id', value: id }, { name: 'status', value: status }]).done(function (res) { done(res, true); });
    });
});

const catModal = document.getElementById('catModal') ? new bootstrap.Modal(document.getElementById('catModal')) : null;
$('#btnAddCat').on('click', function () { $('#catForm')[0].reset(); $('#cat_id').val(''); catModal.show(); });
$('.js-edit-cat').on('click', function () {
    const d = $(this).data();
    $('#cat_id').val(d.id); $('#cat_name_en').val(d.name_en); $('#cat_name_sw').val(d.name_sw);
    $('#cat_icon').val(d.icon); $('#cat_sort').val(d.sort_order); catModal.show();
});
$('#catForm').on('submit', function (e) {
    e.preventDefault();
    saPost(ART_URL, $(this).serializeArray(), $(this).find('[type="submit"]')).done(function (res) {
        if (res && res.success) catModal.hide();
        done(res, true);
    });
});
const INBOX_URL = '/actions/superadmin_support_inbox.php';
$('.js-take').on('click', function () {
    saPost(INBOX_URL, [{ name: 'action', value: 'take' }, { name: 'id', value: $(this).data('id') }], $(this)).done(function (res) { done(res, true); });
});
const cannedModal = document.getElementById('cannedModal') ? new bootstrap.Modal(document.getElementById('cannedModal')) : null;
$('#btnAddCanned').on('click', function () { $('#cannedForm')[0].reset(); $('#canned_id').val(''); cannedModal.show(); });
$('.js-edit-canned').on('click', function () {
    const d = $(this).data();
    $('#canned_id').val(d.id); $('#canned_title').val(d.title); $('#canned_body').val(d.body); cannedModal.show();
});
$('#cannedForm').on('submit', function (e) {
    e.preventDefault();
    saPost(INBOX_URL, $(this).serializeArray(), $(this).find('[type="submit"]')).done(function (res) { if (res && res.success) cannedModal.hide(); done(res, true); });
});
$('.js-canned-active').on('click', function () {
    saPost(INBOX_URL, [{ name: 'action', value: 'set_canned_active' }, { name: 'id', value: $(this).data('id') }, { name: 'active', value: $(this).data('active') }]).done(function (res) { done(res, true); });
});
const noticeModal = document.getElementById('noticeModal') ? new bootstrap.Modal(document.getElementById('noticeModal')) : null;
function noticeTargetSync() {
    const t = $('#n_target').val();
    $('#n_value').prop('disabled', t === 'all');
    $('#n_value optgroup').each(function () { $(this).toggle($(this).data('target') === t); });
    const cur = $('#n_value option:selected');
    if (t === 'all' || (cur.length && cur.data('target') && cur.data('target') !== t)) $('#n_value').val('');
}
$('#n_target').on('change', noticeTargetSync);
function nowLocal() { const d = new Date(); d.setMinutes(d.getMinutes() - d.getTimezoneOffset()); return d.toISOString().slice(0, 16); }
$('#btnAddNotice').on('click', function () { $('#noticeForm')[0].reset(); $('#n_id').val(''); $('#n_start').val(nowLocal()); noticeTargetSync(); noticeModal.show(); });
$('.js-edit-notice').on('click', function () {
    const n = $(this).data('n');
    $('#n_id').val(n.id); $('#n_title').val(n.title); $('#n_body').val(n.body); $('#n_level').val(n.level); $('#n_target').val(n.target);
    noticeTargetSync(); $('#n_value').val(n.target_value || ''); $('#n_start').val(n.starts_at); $('#n_end').val(n.ends_at); noticeModal.show();
});
$('#noticeForm').on('submit', function (e) {
    e.preventDefault();
    saPost(INBOX_URL, $(this).serializeArray(), $(this).find('[type="submit"]')).done(function (res) { if (res && res.success) noticeModal.hide(); done(res, true); });
});
$('.js-end-notice').on('click', function () {
    const id = $(this).data('id');
    Swal.fire({ title: <?= tj('End this notice now?') ?>, text: <?= tj('Companies stop seeing it immediately.') ?>, icon: 'warning', showCancelButton: true, confirmButtonColor: '#dc3545', confirmButtonText: <?= tj('End now') ?> })
        .then(function (r) { if (r.isConfirmed) saPost(INBOX_URL, [{ name: 'action', value: 'end_notice' }, { name: 'id', value: id }]).done(function (res) { done(res, true); }); });
});
$('.js-cat-active').on('click', function () {
    saPost(ART_URL, [{ name: 'action', value: 'set_category_active' }, { name: 'id', value: $(this).data('id') }, { name: 'active', value: $(this).data('active') }]).done(function (res) { done(res, true); });
});
</script>
</body>
</html>
