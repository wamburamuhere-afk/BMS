<?php
/**
 * app/constant/communication/sms.php — the company's SMS page (sms_plan.md phase 5).
 * Smart BMS and Smart POS both split it in two (Smart POS 2026-12-11, Smart BMS 2026-12-12; core/sms_nav.php), laid out
 * like the LMS SMS pages (one daily page with action buttons, one settings page with no tabs):
 *   - daily SMS (this file): SMS left, sender and counts, then the messages sent (own log, filters). Buttons on top:
 *     "Send to one customer" (?tab=send) and "Send bulk SMS" (?tab=bulk, core/sms_bulk.php) for roles allowed to send, and
 *     "SMS Settings" for admins only. Smart BMS reaches it from Comms → SMS, Smart POS from its own "SMS" menu item.
 *   - Settings → Admin → SMS Settings (app/constant/settings/sms_settings.php defines BMS_SMS_SETUP_PAGE and includes this
 *     file), inside the Settings → Admin layout: one page, set up once — sender name & getting more SMS (requests), then
 *     automatic messages (events, texts EN/SW, reminder days, staff alerts, customers who do not want SMS). Admin only,
 *     never granted. A "Send SMS" button goes back to the daily page.
 * Old links: sms?tab=messages opens the daily page; sms?tab=settings opens SMS Settings for an admin, the daily page for
 * anyone else; sms_settings?tab=… opens the one settings page.
 * The balance is never changed here.
 */
ob_start();
require_once __DIR__ . '/../../../roots.php';
require_once ROOT_DIR . '/core/pos_nav.php';
$setupPage = defined('BMS_SMS_SETUP_PAGE');
if ($setupPage) {
    if (!isAdmin()) { header('Location: ' . getUrl('unauthorized')); exit; }
} else {
    autoEnforcePermission('sms_alerts');
    // The setup used to be the Settings tab here; old links and bookmarks now open SMS Settings (admin only).
    if (($_GET['tab'] ?? '') === 'settings' && isAdmin()) { header('Location: ' . getUrl('sms_settings') . '#sms-automatic'); exit; }
}
require_once ROOT_DIR . '/core/sms_company.php';
global $pdo;

$canSend = !$setupPage && canCreate('sms_alerts');
$canEdit = $setupPage;   // setup is only on the admin page (SMS Settings), in Smart BMS and Smart POS alike
if ($setupPage) {
    $tab = 'setup';   // one page, no tabs: sender name & SMS, then automatic messages
} else {
    // The daily page: 'overview' (SMS left + messages sent), and for roles allowed to send, 'send' and 'bulk'.
    $views = $canSend ? ['overview', 'send', 'bulk'] : ['overview'];
    $tab = (string)($_GET['tab'] ?? '');
    if (!in_array($tab, $views, true)) $tab = 'overview';   // 'messages' (old tab), unknown or not allowed
}

$st = smsCompanyStatus();
$e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$num = fn($v) => number_format((int)$v);
// Smart BMS only (not Smart POS): the two small SMS tables become cards on a phone.
$smsSmartBms = !(function_exists('posSimpleModeEnabled') && posSimpleModeEnabled());
$fLog = [
    'status' => (string)($_GET['status'] ?? ''), 'q' => mb_substr(trim((string)($_GET['q'] ?? '')), 0, 60),
    'from' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['from'] ?? '')) ? (string)$_GET['from'] : date('Y-m-d', strtotime('-30 days')),
    'to'   => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['to'] ?? '')) ? (string)$_GET['to'] : date('Y-m-d'),
];
$log = $tab === 'overview' ? smsCompanyLog($pdo, $fLog) : [];
$logCount = ['sent' => 0, 'waiting' => 0, 'failed' => 0];
foreach ($log as $m) {
    if ($m['status'] === 'sent') $logCount['sent']++;
    elseif (in_array($m['status'], ['queued', 'sending'], true)) $logCount['waiting']++;
    elseif ($m['status'] === 'failed') $logCount['failed']++;
}
$events = smsEventsForCompany();
$lang = smsCompanyLang($pdo);
$optedOut = [];
$bulk = null;
if ($tab === 'bulk') {
    require_once ROOT_DIR . '/core/sms_bulk.php';
    $bulk = ['shops' => smsBulkShops($pdo), 'groups' => smsBulkGroups($pdo), 'campaigns' => smsBulkCampaigns($pdo),
             'batches' => smsBulkBatches($pdo), 'invoices' => smsBulkHasInvoices()];
}
if ($setupPage) {
    try {
        $optedOut = $pdo->query("SELECT c.customer_id, c.customer_name, COALESCE(NULLIF(c.mobile, ''), c.phone) AS phone FROM customers c
                                  WHERE c.sms_opt_out = 1 AND c.status <> 'deleted'" . scopeFilterSqlNullable('project', 'c') . " ORDER BY c.customer_name LIMIT 500")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $ex) { $optedOut = []; }
}
$statusBadge = function (string $s) use ($e): string {
    $map = ['queued' => ['#e9ecef', '#495057', t('Waiting')], 'sending' => ['#cfe2ff', '#084298', t('Sending')], 'sent' => ['#0d6efd', '#fff', t('Sent')],
            'failed' => ['#dc3545', '#fff', t('Failed')], 'cancelled' => ['#6c757d', '#fff', t('Cancelled')],
            'pending' => ['#e9ecef', '#495057', t('Waiting')], 'approved' => ['#0d6efd', '#fff', t('Approved')],
            'declined' => ['#dc3545', '#fff', t('Declined')]];
    [$bg, $fg, $lbl] = $map[$s] ?? ['#e9ecef', '#495057', ucfirst($s)];
    return '<span class="badge rounded-pill" style="background:' . $bg . ';color:' . $fg . '">' . $e($lbl) . '</span>';
};
// A sent message shows its delivery report once NextSMS has one (core/sms_delivery.php).
$msgBadge = function (array $m) use ($statusBadge, $e): string {
    $d = (string)($m['delivery_status'] ?? '');
    if (($m['status'] ?? '') === 'sent' && $d === 'delivered') return '<span class="badge rounded-pill" style="background:#052c65;color:#fff">' . $e(t('Delivered')) . '</span>';
    if (($m['status'] ?? '') === 'sent' && $d === 'undelivered') return '<span class="badge rounded-pill" style="background:#dc3545;color:#fff">' . $e(t('Not delivered')) . '</span>';
    return $statusBadge((string)$m['status']);
};
$contextLabels = ['manual' => t('Sent by staff'), 'sale_receipt' => t('Sale receipt'), 'bulk_sms' => t('Bulk'), 'reminder' => t('Reminder sent by staff'), 'test' => t('Test')];
foreach (smsEventCatalogue() as $k => $c) $contextLabels[$k] = t($c['label']);

includeHeader();
if ($setupPage) { require_once ROOT_DIR . '/includes/settings_admin_nav.php'; settingsAdminShellOpen('sms_settings'); }
$pctLeft = $st['given'] > 0 ? max(0, min(100, (int)round($st['balance'] * 100 / max($st['given'], $st['balance'])))) : 0;
$barTone = $st['balance'] <= 0 ? 'bg-danger' : ($st['low'] ? 'bg-warning' : 'bg-success');
?>
<style>
    .sms-stat { background: #e7f0ff; border: 1px solid #b6ccfe; border-radius: 8px; padding: 12px; text-align: center; height: 100%; }
    .sms-stat b { display: block; font-size: 1.35rem; color: #0d6efd; }
    .sms-card { border: 1px solid #b6ccfe; border-radius: 8px; }
    .sms-card .card-header { background: #e7f0ff; border-bottom: 1px solid #b6ccfe; font-weight: 600; }
    .sms-body-cell { max-width: 380px; white-space: pre-wrap; word-break: break-word; }
</style>

<?php if ($setupPage): ?>
<div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-3">
    <div>
        <h4 class="mb-0 fw-bold text-primary"><i class="bi bi-chat-dots me-1"></i> <?= t('SMS Settings') ?></h4>
        <div class="text-muted small"><?= posSimpleModeEnabled() ? t('Set SMS up once here. Staff send messages from the SMS menu.') : t('Set SMS up once here. Staff send messages from Comms › SMS.') ?></div>
    </div>
    <a class="btn btn-outline-primary" id="smsGoSend" href="<?= $e(getUrl('sms')) ?>"><i class="bi bi-send me-1"></i> <?= t('Send SMS') ?></a>
</div>
<?php else: ?>
<div class="mb-3">
    <h4 class="mb-0 fw-bold text-primary"><i class="bi bi-send me-1"></i> <?= t('Send SMS') ?></h4>
    <div class="text-muted small mb-2"><?= t('Send a message to one customer or to many, and follow every message sent.') ?></div>
    <div class="d-flex flex-wrap gap-2">
        <?php if ($tab !== 'overview'): ?>
        <a class="btn btn-outline-secondary" href="<?= $e(getUrl('sms')) ?>"><i class="bi bi-arrow-left me-1"></i> <?= t('Messages sent') ?></a>
        <?php endif; ?>
        <?php if ($canSend): ?>
        <a class="btn <?= in_array($tab, ['overview', 'send'], true) ? 'btn-primary' : 'btn-outline-primary' ?>" id="smsGoOne" href="<?= $e(getUrl('sms') . '?tab=send') ?>"><i class="bi bi-person me-1"></i> <?= t('Send to one customer') ?></a>
        <a class="btn <?= $tab === 'bulk' ? 'btn-primary' : 'btn-outline-primary' ?>" id="smsGoBulk" href="<?= $e(getUrl('sms') . '?tab=bulk') ?>"><i class="bi bi-people me-1"></i> <?= t('Send bulk SMS') ?></a>
        <?php endif; ?>
        <?php if (isAdmin()): ?>
        <a class="btn btn-outline-secondary" id="smsGoSettings" href="<?= $e(getUrl('sms_settings')) ?>"><i class="bi bi-gear me-1"></i> <?= t('SMS Settings') ?></a>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>

<?php if (!$st['available'] || !$st['enabled']): ?>
<div class="alert alert-info small"><i class="bi bi-info-circle me-1"></i> <?php if (!$setupPage && $st['available']): ?><?= t('SMS are not switched on for your company yet.') ?><?php if (isAdmin()): ?> <a href="<?= $e(getUrl('sms_settings')) ?>"><?= t('Ask for SMS in SMS Settings') ?></a><?php endif; ?><?php else: ?><?= $e($st['reason']) ?><?php endif; ?></div>
<?php elseif ($st['balance'] <= 0): ?>
<div class="alert alert-danger small"><i class="bi bi-exclamation-octagon me-1"></i> <?= t('You have no SMS left. Messages will not go out until you get more.') ?></div>
<?php elseif ($st['low']): ?>
<div class="alert alert-warning small"><i class="bi bi-exclamation-triangle me-1"></i> <?= t('Your SMS are running low.') ?> <?= $num($st['balance']) ?> <?= t('left.') ?></div>
<?php endif; ?>
<?php if ($st['available'] && $st['enabled'] && $st['test_mode']): ?>
<div class="alert alert-secondary small"><i class="bi bi-cone-striped me-1"></i> <?= t('Test mode: messages are accepted but not delivered to phones.') ?></div>
<?php endif; ?>

<?php if ($tab === 'overview' || $tab === 'setup'): ?>
<?php if ($tab === 'overview'): ?>
<div class="row g-2 mb-3">
    <div class="col-12 col-md-6 col-xl-3"><div class="sms-stat text-start">
        <span class="small text-muted text-uppercase fw-semibold"><?= t('SMS left') ?></span>
        <b id="smsBalance" class="fs-2 <?= $st['balance'] <= 0 ? 'text-danger' : ($st['low'] ? 'text-warning' : '') ?>"><?= $num($st['balance']) ?></b>
        <div class="progress mt-1" style="height:8px" role="progressbar" aria-label="<?= $e(t('SMS left')) ?>" aria-valuenow="<?= $pctLeft ?>" aria-valuemin="0" aria-valuemax="100"><div class="progress-bar <?= $barTone ?>" style="width: <?= $pctLeft ?>%"></div></div>
        <span class="small text-muted"><?= $num($st['month_parts']) ?> <?= t('sent this month') ?> · TSh <?= number_format($st['price'], 2) ?> <?= t('per SMS') ?></span>
    </div></div>
    <div class="col-12 col-md-6 col-xl-3"><div class="sms-stat text-start">
        <span class="small text-muted text-uppercase fw-semibold"><?= t('Messages come from') ?></span>
        <b class="text-truncate"><?= $e($st['sender']) ?></b>
        <span class="small text-muted"><?= $st['own_sender'] ? t('Your own sender name') : t('Shared sender name until your own is approved') ?></span>
    </div></div>
    <div class="col-6 col-xl-3"><div class="sms-stat text-start">
        <span class="small text-muted text-uppercase fw-semibold"><?= t('Sent') ?></span>
        <b class="text-success"><?= $num($logCount['sent']) ?></b>
        <span class="small text-muted"><?= $num($logCount['waiting']) ?> <?= t('waiting to go out') ?></span>
    </div></div>
    <div class="col-6 col-xl-3"><div class="sms-stat text-start">
        <span class="small text-muted text-uppercase fw-semibold"><?= t('Failed') ?></span>
        <b class="text-danger"><?= $num($logCount['failed']) ?></b>
        <span class="small text-muted"><?= t('In the messages below') ?></span>
    </div></div>
</div>
<?php elseif ($tab === 'setup'): ?>
<h6 class="fw-bold text-uppercase text-muted small mb-2" id="sms-account"><i class="bi bi-person-badge me-1"></i> <?= t('Sender name & SMS') ?></h6>
<div class="row g-2 mb-3">
    <div class="col-6 col-md-4"><div class="sms-stat"><b><?= $num($st['balance']) ?></b><span class="small text-muted"><?= t('SMS left') ?></span></div></div>
    <div class="col-6 col-md-4"><div class="sms-stat"><b>TSh <?= number_format($st['price'], 2) ?></b><span class="small text-muted"><?= t('Price per SMS') ?></span></div></div>
    <div class="col-12 col-md-4"><div class="sms-stat"><b class="text-truncate"><?= $e($st['sender']) ?></b><span class="small text-muted"><?= t('Messages come from') ?></span></div></div>
</div>
<?php endif; ?>
<?php if (!$st['own_sender'] && $st['prefix'] !== ''): ?>
<p class="small text-muted"><i class="bi bi-info-circle me-1"></i><?= t('Until your own sender name is approved, every message starts with') ?> <strong><?= $e($st['prefix']) ?></strong> <?= t('so customers know it is from you. Those letters are counted in the SMS.') ?></p>
<?php endif; ?>
<?php if ($tab === 'setup'): ?>
<div class="row g-3 mb-4">
    <?php if ($canEdit && $st['available']): ?>
    <div class="col-12 col-lg-6">
        <div class="card sms-card h-100">
            <div class="card-header"><i class="bi bi-plus-circle text-primary me-1"></i> <?= t('Get more SMS') ?></div>
            <div class="card-body">
                <form id="topupForm" autocomplete="off">
                    <input type="hidden" name="action" value="request_topup">
                    <div class="mb-2"><label class="form-label" for="tp_qty"><?= t('How many SMS') ?></label>
                        <input type="number" class="form-control" id="tp_qty" name="quantity" min="1" max="1000000" step="1" required>
                        <div class="form-text" id="tp_cost"></div></div>
                    <div class="mb-3"><label class="form-label" for="tp_note"><?= t('Note (optional)') ?></label>
                        <input type="text" class="form-control" id="tp_note" name="note" maxlength="500" placeholder="<?= $e(t('For example: I paid by M-Pesa, reference ...')) ?>"></div>
                    <button type="submit" class="btn btn-primary"><i class="bi bi-send me-1"></i> <?= t('Send request') ?></button>
                </form>
            </div>
        </div>
    </div>
    <div class="col-12 col-lg-6">
        <div class="card sms-card h-100">
            <div class="card-header"><i class="bi bi-person-badge text-primary me-1"></i> <?= t('Your own sender name') ?></div>
            <div class="card-body">
                <p class="small text-muted"><?= t('Customers see this name instead of the number. It must be registered with the network first; your provider does that for you.') ?></p>
                <form id="senderForm" autocomplete="off">
                    <input type="hidden" name="action" value="request_sender">
                    <div class="mb-2"><label class="form-label" for="sd_name"><?= t('Name (3 to 11 letters or digits)') ?></label>
                        <input type="text" class="form-control text-uppercase" id="sd_name" name="sender_name" maxlength="11" pattern="[A-Za-z][A-Za-z0-9 ]{2,10}" required></div>
                    <div class="mb-3"><label class="form-label" for="sd_note"><?= t('Note (optional)') ?></label>
                        <input type="text" class="form-control" id="sd_note" name="note" maxlength="500"></div>
                    <button type="submit" class="btn btn-primary"><i class="bi bi-send me-1"></i> <?= t('Send request') ?></button>
                </form>
            </div>
        </div>
    </div>
    <?php endif; ?>
    <?php if ($st['pending']): ?>
    <div class="col-12">
        <div class="card sms-card">
            <div class="card-header"><i class="bi bi-inbox text-primary me-1"></i> <?= t('Your requests') ?></div>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0<?= $smsSmartBms ? ' bms-cards-mobile' : '' ?>" data-bms-cards="off">
                    <thead><tr><th><?= t('Date') ?></th><th><?= t('Request') ?></th><th><?= t('Status') ?></th><th><?= t('Answer') ?></th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($st['pending'] as $r): ?>
                        <tr>
                            <td class="small"><?= $e(date('d M Y H:i', strtotime((string)$r['created_at']))) ?></td>
                            <td><?= $r['request_type'] === 'topup' ? $num($r['quantity']) . ' SMS' : t('Sender name') . ' <code>' . $e($r['requested_value']) . '</code>' ?></td>
                            <td><?= $statusBadge((string)$r['status']) ?></td>
                            <td class="small"><?= $e($r['decision_note'] ?? '') ?></td>
                            <td class="text-end"><?php if ($r['status'] === 'pending' && $canEdit): ?><button type="button" class="btn btn-sm btn-outline-danger js-cancel" data-id="<?= (int)$r['id'] ?>"><i class="bi bi-x-circle"></i> <?= t('Withdraw') ?></button><?php endif; ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    <?php endif; ?>
</div>
<?php endif; ?>

<?php elseif ($tab === 'send'): ?>
<div class="row g-3">
    <div class="col-12 col-lg-7">
        <div class="card sms-card">
            <div class="card-header"><i class="bi bi-send text-primary me-1"></i> <?= t('Send one SMS') ?></div>
            <div class="card-body">
                <form id="sendForm" autocomplete="off">
                    <input type="hidden" name="action" value="send">
                    <div class="mb-3"><label class="form-label" for="sn_customer"><?= t('Customer (optional)') ?></label>
                        <select class="form-select" id="sn_customer" name="customer_id"><option value=""></option></select>
                        <div class="form-text text-danger d-none" id="sn_optout"><?= t('This customer asked not to receive SMS.') ?></div></div>
                    <div class="mb-3"><label class="form-label" for="sn_to"><?= t('Phone number') ?></label>
                        <input type="tel" class="form-control" id="sn_to" name="to" maxlength="20" placeholder="0712 345 678" required></div>
                    <div class="mb-2"><label class="form-label" for="sn_body"><?= t('Message') ?></label>
                        <textarea class="form-control" id="sn_body" name="body" rows="5" maxlength="1500" required></textarea></div>
                    <div class="small text-muted mb-3" id="sn_meter">0 <?= t('characters') ?> · 0 SMS</div>
                    <button type="submit" class="btn btn-primary"<?= $st['enabled'] ? '' : ' disabled' ?>><i class="bi bi-send me-1"></i> <?= t('Send now') ?></button>
                </form>
            </div>
        </div>
    </div>
    <div class="col-12 col-lg-5">
        <div class="card sms-card">
            <div class="card-header"><i class="bi bi-phone text-primary me-1"></i> <?= t('The customer will see') ?></div>
            <div class="card-body">
                <div class="small text-muted mb-1"><?= t('From:') ?> <strong><?= $e($st['sender']) ?></strong></div>
                <div class="p-3 rounded-3 bg-light sms-body-cell" id="sn_preview" style="min-height:80px"></div>
                <div class="small mt-2" id="sn_cost"></div>
            </div>
        </div>
    </div>
</div>

<?php elseif ($tab === 'bulk'): ?>
<div class="row g-3">
    <div class="col-12 col-lg-7">
        <div class="card sms-card">
            <div class="card-header"><i class="bi bi-people text-primary me-1"></i> <?= t('Send one message to many customers') ?></div>
            <div class="card-body">
                <form id="bulkForm" autocomplete="off">
                    <div class="row g-3">
                        <div class="col-12 col-md-6"><label class="form-label" for="bk_who"><?= t('Who gets it') ?></label>
                            <select class="form-select" id="bk_who" name="who">
                                <option value="all"><?= t('All customers') ?></option>
                                <option value="owes"><?= $bulk['invoices'] ? t('Customers who owe (credit sales, overdue invoices)') : t('Customers who owe (credit sales)') ?></option>
                                <option value="bought"><?= t('Customers who bought recently') ?></option>
                                <?php if ($bulk['groups']): ?><option value="group"><?= t('A customer group') ?></option><?php endif; ?>
                                <option value="picked"><?= t('Customers I choose') ?></option>
                            </select></div>
                        <?php if (count($bulk['shops']) > 1): ?>
                        <div class="col-12 col-md-6"><label class="form-label" for="bk_shop"><?= t('Shop') ?></label>
                            <select class="form-select js-s2" id="bk_shop" name="warehouse_id">
                                <option value=""><?= t('All my shops') ?></option>
                                <?php foreach ($bulk['shops'] as $w): ?><option value="<?= (int)$w['warehouse_id'] ?>"><?= $e($w['warehouse_name']) ?></option><?php endforeach; ?>
                            </select>
                            <div class="form-text"><?= t('Only customers who bought in this shop.') ?></div></div>
                        <?php endif; ?>
                        <div class="col-12 col-md-6 bk-for bk-owes d-none"><label class="form-label"><?= t('Days owed') ?></label>
                            <div class="input-group"><input type="number" class="form-control" name="min_days" min="0" max="3650" placeholder="<?= $e(t('From')) ?>">
                                <input type="number" class="form-control" name="max_days" min="0" max="3650" placeholder="<?= $e(t('To')) ?>"><span class="input-group-text"><?= t('days') ?></span></div>
                            <div class="form-text"><?= t('Credit sales: days since the sale. Invoices: days past the due date. Leave empty for everyone who owes.') ?></div></div>
                        <div class="col-12 col-md-6 bk-for bk-bought d-none"><label class="form-label" for="bk_days"><?= t('Bought in the last') ?></label>
                            <div class="input-group"><input type="number" class="form-control" id="bk_days" name="bought_days" min="1" max="3650" value="30"><span class="input-group-text"><?= t('days') ?></span></div></div>
                        <div class="col-12 col-md-6 bk-for bk-group d-none"><label class="form-label" for="bk_group"><?= t('Customer group') ?></label>
                            <select class="form-select js-s2" id="bk_group" name="group_id"><option value=""></option>
                                <?php foreach ($bulk['groups'] as $g): ?><option value="<?= (int)$g['group_id'] ?>"><?= $e($g['group_name']) ?> (<?= (int)$g['members'] ?>)</option><?php endforeach; ?>
                            </select></div>
                        <div class="col-12 bk-for bk-picked d-none"><label class="form-label" for="bk_customers"><?= t('Customers') ?></label>
                            <select class="form-select" id="bk_customers" name="customer_ids[]" multiple></select></div>
                        <?php if ($bulk['campaigns']): ?>
                        <div class="col-12 col-md-6"><label class="form-label" for="bk_campaign"><?= t('Campaign (optional)') ?></label>
                            <select class="form-select js-s2" id="bk_campaign" name="campaign_id"><option value=""></option>
                                <?php foreach ($bulk['campaigns'] as $c): ?><option value="<?= (int)$c['campaign_id'] ?>"><?= $e($c['campaign_name']) ?></option><?php endforeach; ?>
                            </select></div>
                        <?php endif; ?>
                        <div class="col-12"><label class="form-label" for="bk_body"><?= t('Message') ?></label>
                            <textarea class="form-control" id="bk_body" name="body" rows="5" maxlength="1500" required></textarea>
                            <div class="mt-1 d-flex flex-wrap gap-1">
                                <?php foreach (['customer_name', 'company_name', 'balance', 'days'] as $ph): ?>
                                <button type="button" class="btn btn-sm btn-outline-primary js-ph<?= in_array($ph, ['balance', 'days'], true) ? ' bk-for bk-owes d-none' : '' ?>" data-ph="{<?= $ph ?>}">{<?= $ph ?>}</button>
                                <?php endforeach; ?>
                            </div></div>
                        <div class="col-12">
                            <div class="form-check form-check-inline"><input class="form-check-input" type="radio" name="when" id="bk_now" value="now" checked><label class="form-check-label" for="bk_now"><?= t('Send now') ?></label></div>
                            <div class="form-check form-check-inline"><input class="form-check-input" type="radio" name="when" id="bk_later" value="later"><label class="form-check-label" for="bk_later"><?= t('At a time') ?></label></div>
                            <input type="datetime-local" class="form-control mt-2 d-none" id="bk_at" name="send_at" style="max-width:260px">
                            <div class="form-text"><?= t('Bulk SMS go only between 08:00 and 20:00.') ?></div></div>
                    </div>
                    <div class="d-flex gap-2 mt-3">
                        <button type="button" class="btn btn-outline-primary" id="bk_preview"><i class="bi bi-eye me-1"></i> <?= t('Preview') ?></button>
                        <button type="submit" class="btn btn-primary" id="bk_send" disabled><i class="bi bi-send me-1"></i> <?= t('Send') ?></button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    <div class="col-12 col-lg-5">
        <div class="card sms-card">
            <div class="card-header"><i class="bi bi-clipboard-data text-primary me-1"></i> <?= t('Preview') ?></div>
            <div class="card-body" id="bk_result"><p class="text-muted mb-0"><?= t('Choose who gets it, write the message and press Preview. What you see is what is sent and charged.') ?></p></div>
        </div>
    </div>
    <div class="col-12">
        <div class="card sms-card">
            <div class="card-header"><i class="bi bi-clock-history text-primary me-1"></i> <?= t('Recent bulk messages') ?></div>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0" id="bulkTable" <?= $smsSmartBms ? 'data-bms-toggle="off"' : 'data-bms-cards="off"' ?>>
                    <thead><tr><th><?= t('Date') ?></th><th><?= t('Send time') ?></th><th class="text-end"><?= t('Customers') ?></th><th class="text-end"><?= t('SMS') ?></th><th><?= t('Status') ?></th><th><?= t('Campaign') ?></th><th><?= t('Sent by') ?></th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($bulk['batches'] as $b): ?>
                        <tr>
                            <td data-order="<?= $e($b['created_at']) ?>"><?= $e(date('d/m/Y H:i', strtotime((string)$b['created_at']))) ?></td>
                            <td><?= $b['send_at'] ? $e(date('d/m/Y H:i', strtotime((string)$b['send_at']))) : '—' ?></td>
                            <td class="text-end"><?= $num($b['total']) ?></td>
                            <td class="text-end"><?= $num($b['parts']) ?></td>
                            <td class="small"><?= $num($b['sent']) ?> <?= t('sent') ?><?php if ((int)$b['waiting']): ?> · <?= $num($b['waiting']) ?> <?= t('waiting') ?><?php endif; ?><?php if ((int)$b['failed']): ?> · <span class="text-danger"><?= $num($b['failed']) ?> <?= t('failed') ?></span><?php endif; ?><?php if ((int)$b['cancelled']): ?> · <?= $num($b['cancelled']) ?> <?= t('cancelled') ?><?php endif; ?></td>
                            <td><?= $e($b['campaign'] ?? '—') ?></td>
                            <td><?= $e($b['sent_by'] ?: '—') ?></td>
                            <td class="text-end"><?php if ((int)$b['waiting']): ?><button type="button" class="btn btn-sm btn-outline-danger js-bulk-cancel" data-batch="<?= $e($b['batch']) ?>"><i class="bi bi-x-circle me-1"></i><?= t('Cancel waiting') ?></button><?php endif; ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<?php endif; ?>

<?php if ($tab === 'overview'): ?>
<div class="card sms-card">
<div class="card-header"><i class="bi bi-chat-left-text text-primary me-1"></i> <?= t('Messages sent') ?></div>
<div class="card-body">
<form class="row g-2 mb-3" method="get" action="<?= $e(getUrl('sms')) ?>">
    <div class="col-12 col-md-4"><input type="search" class="form-control" name="q" value="<?= $e($fLog['q']) ?>" placeholder="<?= $e(t('Search number, customer or text')) ?>" aria-label="<?= $e(t('Search')) ?>"></div>
    <div class="col-6 col-md-2">
        <select class="form-select" name="status" aria-label="<?= $e(t('Status')) ?>">
            <option value=""><?= t('Any status') ?></option>
            <?php foreach (['sent' => t('Sent'), 'queued' => t('Waiting'), 'sending' => t('Sending'), 'failed' => t('Failed'), 'cancelled' => t('Cancelled')] as $k => $lbl): ?>
            <option value="<?= $k ?>"<?= $fLog['status'] === $k ? ' selected' : '' ?>><?= $e($lbl) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="col-6 col-md-2"><input type="date" class="form-control" name="from" value="<?= $e($fLog['from']) ?>" aria-label="<?= $e(t('From')) ?>"></div>
    <div class="col-6 col-md-2"><input type="date" class="form-control" name="to" value="<?= $e($fLog['to']) ?>" aria-label="<?= $e(t('To')) ?>"></div>
    <div class="col-6 col-md-2 d-grid"><button class="btn btn-outline-primary" type="submit"><i class="bi bi-funnel me-1"></i> <?= t('Filter') ?></button></div>
</form>
<div class="table-responsive">
<table class="table table-hover align-middle w-100" id="smsLogTable">
    <thead class="table-light"><tr><th><?= t('Date') ?></th><th><?= t('To') ?></th><th><?= t('Message') ?></th><th><?= t('Type') ?></th><th class="text-end"><?= t('SMS') ?></th><th class="text-end">TSh</th><th><?= t('Status') ?></th><th><?= t('Sent by') ?></th></tr></thead>
    <tbody>
    <?php foreach ($log as $m): ?>
        <tr>
            <td data-order="<?= $e($m['created_at']) ?>" class="small"><?= $e(date('d M Y H:i', strtotime((string)$m['created_at']))) ?></td>
            <td><?= $e($m['recipient']) ?><?php if ($m['customer_name']): ?><div class="small text-muted"><?= $e($m['customer_name']) ?></div><?php endif; ?></td>
            <td class="sms-body-cell small"><?= $e($m['body']) ?></td>
            <td class="small"><?= $e($contextLabels[$m['context_type']] ?? (strpos((string)$m['context_type'], 'notif:') === 0 ? t('Staff alert') : $m['context_type'])) ?></td>
            <td class="text-end"><?= (int)$m['segments'] ?></td>
            <td class="text-end"><?= $m['cost'] !== null ? number_format((float)$m['cost'], 2) : '—' ?></td>
            <td><?= $msgBadge($m) ?><?php if ($m['last_error'] && ($m['status'] !== 'sent' || ($m['delivery_status'] ?? '') === 'undelivered')): ?><div class="small text-muted"><?= $e($m['last_error']) ?></div><?php endif; ?></td>
            <td class="small"><?= $e(trim((string)$m['sent_by']) ?: '—') ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>
</div>
</div>
<?php endif; ?>

<?php if ($tab === 'setup'): ?>
<h6 class="fw-bold text-uppercase text-muted small mb-2" id="sms-automatic"><i class="bi bi-sliders me-1"></i> <?= t('Automatic messages') ?></h6>
<form id="settingsForm" autocomplete="off">
    <input type="hidden" name="action" value="save_settings">
    <div class="row g-3">
        <div class="col-12 col-lg-7">
            <div class="card sms-card h-100">
                <div class="card-header"><i class="bi bi-toggles text-primary me-1"></i> <?= t('Automatic messages to customers') ?></div>
                <div class="card-body">
                    <p class="small text-muted"><?= t('All are off until you switch them on. Each message sent is paid from your SMS balance.') ?></p>
                    <?php foreach ($events as $key => $ev): if (!empty($ev['manual'])) continue; $on = smsSettingFresh($pdo, "sms_event_$key") === '1'; ?>
                    <div class="form-check form-switch mb-2">
                        <input class="form-check-input" type="checkbox" role="switch" name="events[]" value="<?= $e($key) ?>" id="ev_<?= $e($key) ?>"<?= $on ? ' checked' : '' ?>>
                        <label class="form-check-label" for="ev_<?= $e($key) ?>"><strong><?= $e(t($ev['label'])) ?></strong> <span class="small text-muted">— <?= $e(t($ev['description'])) ?></span></label>
                    </div>
                    <?php endforeach; ?>
                    <hr>
                    <div class="form-check form-switch">
                        <input class="form-check-input" type="checkbox" role="switch" name="staff_alerts" value="1" id="ev_staff"<?= smsSettingFresh($pdo, 'sms_event_staff_alerts') === '1' ? ' checked' : '' ?>>
                        <label class="form-check-label" for="ev_staff"><strong><?= t('Staff alerts by SMS') ?></strong> <span class="small text-muted">— <?= t('Notification rules with SMS ticked are also sent by SMS to staff with a phone number.') ?></span></label>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-12 col-lg-5">
            <div class="card sms-card h-100">
                <div class="card-header"><i class="bi bi-translate text-primary me-1"></i> <?= t('Language and reminders') ?></div>
                <div class="card-body">
                    <div class="mb-3"><label class="form-label" for="st_lang"><?= t('Language of customer messages') ?></label>
                        <select class="form-select" id="st_lang" name="lang">
                            <option value="sw"<?= $lang === 'sw' ? ' selected' : '' ?>>Kiswahili</option>
                            <option value="en"<?= $lang === 'en' ? ' selected' : '' ?>>English</option>
                        </select></div>
                    <div class="mb-0"><label class="form-label" for="st_days"><?= t('Reminder steps (days)') ?></label>
                        <input type="text" class="form-control" id="st_days" name="reminder_days" maxlength="30" value="<?= $e(implode(', ', smsReminderDays($pdo))) ?>">
                        <div class="form-text"><?= t('One reminder at each step, for example 7, 14, 30: credit sales count from the sale date, invoices from the due date. Sent between 08:00 and 20:00 and stops when the debt is paid.') ?></div></div>
                </div>
            </div>
        </div>
    </div>
    <div class="mt-3"><button type="submit" class="btn btn-primary"><i class="bi bi-check-circle me-1"></i> <?= t('Save settings') ?></button></div>
</form>

<div class="card sms-card mt-4">
    <div class="card-header"><i class="bi bi-chat-square-text text-primary me-1"></i> <?= t('Message texts') ?></div>
    <div class="card-body">
        <p class="small text-muted"><?= t('Words in {braces} are filled in for each customer. Leave them as they are.') ?></p>
        <?php foreach ($events as $key => $ev): ?>
        <div class="border rounded-3 p-3 mb-3">
            <div class="fw-semibold mb-1"><?= $e(t($ev['label'])) ?></div>
            <div class="small text-muted mb-2"><?= t('Can use:') ?> <?= $e('{' . implode('} {', $ev['placeholders']) . '}') ?></div>
            <div class="row g-2">
                <?php foreach (['sw' => 'Kiswahili', 'en' => 'English'] as $lg => $lgName): ?>
                <div class="col-12 col-md-6">
                    <label class="form-label small" for="tpl_<?= $e($key . '_' . $lg) ?>"><?= $lgName ?></label>
                    <textarea class="form-control form-control-sm js-tpl" rows="3" maxlength="459" id="tpl_<?= $e($key . '_' . $lg) ?>" data-event="<?= $e($key) ?>" data-lang="<?= $lg ?>"><?= $e(smsEventTemplate($pdo, $key, $lg)) ?></textarea>
                    <div class="d-flex gap-2 mt-1">
                        <button type="button" class="btn btn-sm btn-primary js-tpl-save" data-target="tpl_<?= $e($key . '_' . $lg) ?>"><i class="bi bi-check-circle"></i> <?= t('Save') ?></button>
                        <button type="button" class="btn btn-sm btn-outline-secondary js-tpl-reset" data-target="tpl_<?= $e($key . '_' . $lg) ?>"><i class="bi bi-arrow-counterclockwise"></i> <?= t('Standard text') ?></button>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
</div>

<div class="card sms-card mt-4">
    <div class="card-header"><i class="bi bi-slash-circle text-primary me-1"></i> <?= t('Customers who do not want SMS') ?></div>
    <div class="card-body">
        <div class="row g-2 mb-3">
            <div class="col-12 col-md-8"><select class="form-select" id="oo_customer" aria-label="<?= $e(t('Customer')) ?>"><option value=""></option></select></div>
            <div class="col-12 col-md-4 d-grid"><button type="button" class="btn btn-outline-primary" id="oo_add"><i class="bi bi-plus-circle me-1"></i> <?= t('Add to the list') ?></button></div>
        </div>
        <?php if (!$optedOut): ?>
        <div class="text-muted small"><?= t('Nobody yet.') ?></div>
        <?php else: ?>
        <ul class="list-group">
            <?php foreach ($optedOut as $c): ?>
            <li class="list-group-item d-flex justify-content-between align-items-center"><span><?= $e($c['customer_name']) ?> <span class="small text-muted"><?= $e($c['phone']) ?></span></span>
                <button type="button" class="btn btn-sm btn-outline-danger js-optin" data-id="<?= (int)$c['customer_id'] ?>"><i class="bi bi-x"></i> <?= t('Remove') ?></button></li>
            <?php endforeach; ?>
        </ul>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>

<script>
(function () {
    const API = <?= json_encode(buildUrl('api/sms/company.php')) ?>;
    const PRICE = <?= json_encode((float)$st['price']) ?>;
    const T = <?= json_encode([
        'saving' => t('Saving...'), 'error' => t('Error'), 'done' => t('Done'), 'failed' => t('Something went wrong. Try again.'),
        'chars' => t('characters'), 'unicode' => t('Special letters or emoji: fewer letters fit in one SMS.'), 'cost' => t('Cost'),
        'tooLong' => t('Too long: more than 10 SMS.'), 'withdraw' => t('Withdraw this request?'), 'yes' => t('Yes'), 'cancel' => t('Cancel'),
        'sendQ' => t('Send this SMS?'), 'search' => t('Type a name or phone'), 'pick' => t('Choose a customer first.'),
        'remove' => t('This customer will get SMS again. Continue?'), 'total' => t('Estimated cost'),
        'matched' => t('Customers found'), 'recipients' => t('Will get the SMS'), 'noPhone' => t('No phone'), 'invalid' => t('Invalid number'),
        'optedOut' => t('Asked for no SMS'), 'totalSms' => t('Total SMS'), 'balAfter' => t('Balance after'), 'cannot' => t('Cannot send'),
        'samples' => t('How it will look'), 'bulkQ' => t('Send to %s customers?'), 'cancelQ' => t('Cancel the SMS still waiting in this batch?'),
        'skipped' => t('Skipped'), 'previewFirst' => t('Press Preview first.'),
    ]) ?>;
    const fmt = n => Number(n).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    function post(data, btn) {
        const orig = btn ? btn.html() : null;
        if (btn) btn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm me-1"></span> ' + T.saving);
        data.push({ name: '_csrf', value: CSRF_TOKEN });
        return $.ajax({ url: API, method: 'POST', dataType: 'json', data: $.param(data) })
            .fail(function (xhr) {
                let msg = T.failed;
                try { const j = JSON.parse(xhr.responseText); if (j && j.message) msg = j.message; } catch (err) {}
                Swal.fire({ icon: 'error', title: T.error, text: msg });
            })
            .always(function () { if (btn) btn.prop('disabled', false).html(orig); });
    }
    function done(r, reload) {
        if (r && r.success) {
            Swal.fire({ icon: 'success', title: T.done, text: r.message, timer: 1800, showConfirmButton: false });
            if (reload) setTimeout(function () { location.reload(); }, 1000);
        } else {
            Swal.fire({ icon: 'error', title: T.error, text: (r && r.message) || T.failed });
        }
    }
    function customerSelect(el) {
        return $(el).select2({ theme: 'bootstrap-5', width: '100%', placeholder: T.search, allowClear: true, minimumInputLength: 1,
            ajax: { url: API, dataType: 'json', delay: 300, data: p => ({ action: 'search_customers', q: p.term }), processResults: d => ({ results: d.results || [] }), cache: true } });
    }

    // Overview
    $('#tp_qty').on('input', function () { const n = parseInt(this.value, 10) || 0; $('#tp_cost').text(n ? T.total + ': TSh ' + fmt(n * PRICE) : ''); });
    $('#topupForm, #senderForm').on('submit', function (ev) {
        ev.preventDefault();
        post($(this).serializeArray(), $(this).find('[type="submit"]')).done(r => done(r, true));
    });
    $(document).on('click', '.js-cancel', function () {
        const id = $(this).data('id');
        Swal.fire({ icon: 'question', title: T.withdraw, showCancelButton: true, confirmButtonText: T.yes, cancelButtonText: T.cancel, confirmButtonColor: '#dc3545' })
            .then(c => { if (c.isConfirmed) post([{ name: 'action', value: 'cancel_request' }, { name: 'request_id', value: id }]).done(r => done(r, true)); });
    });

    // Send
    if ($('#sendForm').length) {
        customerSelect('#sn_customer').on('select2:select', function (ev) {
            const d = ev.params.data;
            if (d.phone) $('#sn_to').val(d.phone);
            $('#sn_optout').toggleClass('d-none', !d.opt_out);
        }).on('select2:clear', function () { $('#sn_optout').addClass('d-none'); });
        let timer = null;
        const meter = function () {
            clearTimeout(timer);
            timer = setTimeout(function () {
                const body = $('#sn_body').val();
                if (!body.trim()) { $('#sn_preview').text(''); $('#sn_meter').text('0 ' + T.chars + ' · 0 SMS'); $('#sn_cost').text(''); return; }
                post([{ name: 'action', value: 'preview' }, { name: 'body', value: body }]).done(function (r) {
                    if (!r || !r.success) return;
                    $('#sn_preview').text(r.text);
                    $('#sn_meter').html(r.chars + ' ' + T.chars + ' · <strong>' + r.parts + ' SMS</strong>' + (r.unicode ? ' · <span class="text-warning">' + T.unicode + '</span>' : ''));
                    $('#sn_cost').html(r.too_long ? '<span class="text-danger">' + T.tooLong + '</span>' : T.cost + ': <strong>TSh ' + fmt(r.cost) + '</strong>');
                });
            }, 350);
        };
        $('#sn_body').on('input', meter);
        $('#sendForm').on('submit', function (ev) {
            ev.preventDefault();
            const form = $(this);
            if (!$('#sn_optout').hasClass('d-none')) { Swal.fire({ icon: 'error', title: T.error, text: $('#sn_optout').text() }); return; }
            Swal.fire({ icon: 'question', title: T.sendQ, html: $('#sn_cost').html(), showCancelButton: true, confirmButtonText: T.yes, cancelButtonText: T.cancel, confirmButtonColor: '#0d6efd' })
                .then(c => {
                    if (!c.isConfirmed) return;
                    post(form.serializeArray(), form.find('[type="submit"]')).done(function (r) {
                        if (r && r.success) { $('#sn_body').val(''); meter(); }
                        done(r, false);
                    });
                });
        });
    }

    // Bulk
    if ($('#bulkForm').length) {
        $('#bulkForm .js-s2').each(function () { $(this).select2({ theme: 'bootstrap-5', width: '100%', allowClear: true, placeholder: '' }); });
        $('#bk_customers').select2({ theme: 'bootstrap-5', width: '100%', placeholder: T.search, minimumInputLength: 1,
            ajax: { url: API, dataType: 'json', delay: 300, data: p => ({ action: 'search_customers', q: p.term }), processResults: d => ({ results: d.results || [] }), cache: true } });
        let lastParts = null;
        const stale = function () { lastParts = null; $('#bk_send').prop('disabled', true); };
        const showFor = function () {
            const who = $('#bk_who').val();
            $('.bk-for').addClass('d-none');
            $('.bk-' + who).removeClass('d-none');
            stale();
        };
        $('#bk_who').on('change', showFor); showFor();
        $('#bulkForm').on('input change', 'input, textarea, select', function (ev) { if (ev.target.id !== 'bk_who') stale(); });
        $('input[name="when"]').on('change', function () { $('#bk_at').toggleClass('d-none', $('#bk_later:checked').length === 0); });
        $(document).on('click', '.js-ph', function () {
            const ta = document.getElementById('bk_body'), ph = $(this).data('ph');
            const a = ta.selectionStart || ta.value.length, b = ta.selectionEnd || ta.value.length;
            ta.value = ta.value.slice(0, a) + ph + ta.value.slice(b);
            ta.focus(); ta.selectionStart = ta.selectionEnd = a + ph.length; stale();
        });
        const esc = s => $('<div>').text(s == null ? '' : String(s)).html();
        const fields = () => $('#bulkForm').serializeArray().filter(f => !$('[name="' + f.name + '"]').closest('.bk-for').hasClass('d-none'));
        $('#bk_preview').on('click', function () {
            post([{ name: 'action', value: 'bulk_preview' }].concat(fields()), $(this)).done(function (r) {
                if (!r || !r.success) { done(r, false); return; }
                const p = r.preview, sk = p.skipped;
                let h = '<table class="table table-sm mb-2"><tr><td>' + T.matched + '</td><td class="text-end">' + p.matched + '</td></tr>'
                      + '<tr><td class="fw-semibold">' + T.recipients + '</td><td class="text-end fw-semibold">' + p.recipients + '</td></tr>';
                if (sk.no_phone + sk.invalid + sk.opted_out > 0) h += '<tr><td>' + T.skipped + '</td><td class="text-end small">' + T.noPhone + ' ' + sk.no_phone + ' · ' + T.invalid + ' ' + sk.invalid + ' · ' + T.optedOut + ' ' + sk.opted_out + '</td></tr>';
                h += '<tr><td>' + T.totalSms + '</td><td class="text-end">' + p.parts + '</td></tr>';
                if (p.cost !== null) h += '<tr><td>' + T.cost + '</td><td class="text-end">TSh ' + fmt(p.cost) + '</td></tr>';
                if (p.balance_after !== null) h += '<tr><td>' + T.balAfter + '</td><td class="text-end' + (p.balance_after < 0 ? ' text-danger' : '') + '">' + p.balance_after + ' SMS</td></tr>';
                h += '</table>';
                if (p.refusal) h += '<div class="alert alert-danger py-2 small mb-2"><strong>' + T.cannot + ':</strong> ' + esc(p.refusal) + '</div>';
                if (p.samples.length) {
                    h += '<div class="small text-muted mb-1">' + T.samples + '</div>';
                    p.samples.forEach(function (sm) { h += '<div class="p-2 rounded-3 bg-light sms-body-cell small mb-2"><div class="text-muted">' + esc(sm.name) + ' · ' + esc(sm.to) + ' · ' + sm.parts + ' SMS</div>' + esc(sm.text) + '</div>'; });
                }
                $('#bk_result').html(h);
                lastParts = p.refusal ? null : p.parts;
                $('#bk_send').prop('disabled', lastParts === null).data('recipients', p.recipients).data('cost', p.cost);
            });
        });
        $('#bulkForm').on('submit', function (ev) {
            ev.preventDefault();
            if (lastParts === null) { Swal.fire({ icon: 'error', title: T.error, text: T.previewFirst }); return; }
            const btn = $('#bk_send');
            Swal.fire({ icon: 'question', title: T.bulkQ.replace('%s', btn.data('recipients')), html: lastParts + ' SMS' + (btn.data('cost') !== null ? ' · TSh ' + fmt(btn.data('cost')) : ''),
                        showCancelButton: true, confirmButtonText: T.yes, cancelButtonText: T.cancel, confirmButtonColor: '#0d6efd' })
                .then(c => {
                    if (!c.isConfirmed) return;
                    post([{ name: 'action', value: 'bulk_send' }, { name: 'expect_parts', value: lastParts }].concat(fields()), btn).done(function (r) {
                        done(r, !!(r && r.success));
                        if (!(r && r.success)) stale();
                    });
                });
        });
        $(document).on('click', '.js-bulk-cancel', function () {
            const b = $(this).data('batch');
            Swal.fire({ icon: 'question', title: T.cancelQ, showCancelButton: true, confirmButtonText: T.yes, cancelButtonText: T.cancel, confirmButtonColor: '#dc3545' })
                .then(c => { if (c.isConfirmed) post([{ name: 'action', value: 'bulk_cancel' }, { name: 'batch', value: b }]).done(r => done(r, true)); });
        });
    }

    // Messages
    window.addEventListener('load', function () {
        if ($('#bulkTable').length && $.fn.DataTable && $('#bulkTable tbody tr').length) {
            $('#bulkTable').DataTable({ responsive: false, scrollX: true, pageLength: 10, order: [[0, 'desc']], dom: 'rtip', columnDefs: [{ orderable: false, targets: -1 }] });
        }
        if ($('#smsLogTable').length && $.fn.DataTable) {
            $('#smsLogTable').DataTable({ responsive: false, scrollX: true, pageLength: 25, order: [[0, 'desc']], dom: 'rtip',
                language: { emptyTable: <?= tj('No messages yet.') ?>, zeroRecords: <?= tj('No matching records.') ?> } });
        }
    });

    // Settings
    $('#settingsForm').on('submit', function (ev) {
        ev.preventDefault();
        post($(this).serializeArray(), $(this).find('[type="submit"]')).done(r => done(r, false));
    });
    $(document).on('click', '.js-tpl-save, .js-tpl-reset', function () {
        const btn = $(this), ta = $('#' + btn.data('target')), reset = btn.hasClass('js-tpl-reset');
        post([{ name: 'action', value: reset ? 'reset_template' : 'save_template' }, { name: 'event', value: ta.data('event') },
              { name: 'lang', value: ta.data('lang') }, { name: 'text', value: ta.val() }], btn).done(function (r) {
            if (r && r.success && reset && r.text) ta.val(r.text);
            done(r, false);
        });
    });
    if ($('#oo_customer').length) customerSelect('#oo_customer');
    $('#oo_add').on('click', function () {
        const id = $('#oo_customer').val();
        if (!id) { Swal.fire({ icon: 'error', title: T.error, text: T.pick }); return; }
        post([{ name: 'action', value: 'set_opt_out' }, { name: 'customer_id', value: id }, { name: 'opt_out', value: '1' }], $(this)).done(r => done(r, true));
    });
    $(document).on('click', '.js-optin', function () {
        const id = $(this).data('id');
        Swal.fire({ icon: 'question', title: T.remove, showCancelButton: true, confirmButtonText: T.yes, cancelButtonText: T.cancel, confirmButtonColor: '#0d6efd' })
            .then(c => { if (c.isConfirmed) post([{ name: 'action', value: 'set_opt_out' }, { name: 'customer_id', value: id }, { name: 'opt_out', value: '0' }]).done(r => done(r, true)); });
    });
})();
</script>
<?php if ($setupPage) settingsAdminShellClose(); ?>
<?php includeFooter(); ?>
