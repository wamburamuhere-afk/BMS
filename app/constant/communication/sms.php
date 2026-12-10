<?php
/**
 * app/constant/communication/sms.php — the company's SMS page (sms_plan.md phase 5).
 * Smart BMS: Comms → SMS. Smart POS: Settings → SMS (same page; Swahili customer texts by default).
 * Tabs: Overview (balance, request more SMS / own sender name) · Send · Messages (own log) · Settings (events,
 * texts EN/SW, reminder days, staff alerts, customers who do not want SMS). The balance is never changed here.
 */
ob_start();
require_once __DIR__ . '/../../../roots.php';
autoEnforcePermission('sms_alerts');
require_once ROOT_DIR . '/core/sms_company.php';
global $pdo;

$canSend = canCreate('sms_alerts');
$canEdit = canEdit('sms_alerts');
$tabs = ['overview' => ['bi-speedometer2', t('Overview')]];
if ($canSend) $tabs['send'] = ['bi-send', t('Send SMS')];
$tabs['messages'] = ['bi-chat-left-text', t('Messages')];
if ($canEdit) $tabs['settings'] = ['bi-sliders', t('Settings')];
$tab = array_key_exists($_GET['tab'] ?? '', $tabs) ? (string)$_GET['tab'] : 'overview';

$st = smsCompanyStatus();
$e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$num = fn($v) => number_format((int)$v);
$fLog = [
    'status' => (string)($_GET['status'] ?? ''), 'q' => mb_substr(trim((string)($_GET['q'] ?? '')), 0, 60),
    'from' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['from'] ?? '')) ? (string)$_GET['from'] : date('Y-m-d', strtotime('-30 days')),
    'to'   => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['to'] ?? '')) ? (string)$_GET['to'] : date('Y-m-d'),
];
$log = $tab === 'messages' ? smsCompanyLog($pdo, $fLog) : [];
$events = smsEventsForCompany();
$lang = smsCompanyLang($pdo);
$optedOut = [];
if ($tab === 'settings') {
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
$contextLabels = ['manual' => t('Sent by staff'), 'sale_receipt' => t('Sale receipt'), 'bulk_sms' => t('Bulk'), 'test' => t('Test')];
foreach (smsEventCatalogue() as $k => $c) $contextLabels[$k] = t($c['label']);

includeHeader();
?>
<style>
    .sms-stat { background: #e7f0ff; border: 1px solid #b6ccfe; border-radius: 8px; padding: 12px; text-align: center; height: 100%; }
    .sms-stat b { display: block; font-size: 1.35rem; color: #0d6efd; }
    .sms-card { border: 1px solid #b6ccfe; border-radius: 8px; }
    .sms-card .card-header { background: #e7f0ff; border-bottom: 1px solid #b6ccfe; font-weight: 600; }
    .sms-body-cell { max-width: 380px; white-space: pre-wrap; word-break: break-word; }
</style>

<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
    <div>
        <h4 class="mb-0 fw-bold text-primary"><i class="bi bi-chat-dots me-1"></i> <?= t('SMS') ?></h4>
        <div class="text-muted small"><?= t('Send SMS to your customers. Each SMS is paid from your SMS balance.') ?></div>
    </div>
</div>

<ul class="nav nav-tabs mb-3">
    <?php foreach ($tabs as $k => [$ic, $lbl]): ?>
    <li class="nav-item"><a class="nav-link<?= $tab === $k ? ' active' : '' ?>" href="<?= $e(getUrl('sms') . '?tab=' . $k) ?>"><i class="bi <?= $ic ?> me-1"></i><?= $e($lbl) ?></a></li>
    <?php endforeach; ?>
</ul>

<?php if (!$st['available'] || !$st['enabled']): ?>
<div class="alert alert-info small"><i class="bi bi-info-circle me-1"></i> <?= $e($st['reason']) ?></div>
<?php elseif ($st['balance'] <= 0): ?>
<div class="alert alert-danger small"><i class="bi bi-exclamation-octagon me-1"></i> <?= t('You have no SMS left. Messages will not go out until you get more.') ?></div>
<?php elseif ($st['low']): ?>
<div class="alert alert-warning small"><i class="bi bi-exclamation-triangle me-1"></i> <?= t('Your SMS are running low.') ?> <?= $num($st['balance']) ?> <?= t('left.') ?></div>
<?php endif; ?>
<?php if ($st['available'] && $st['enabled'] && $st['test_mode']): ?>
<div class="alert alert-secondary small"><i class="bi bi-cone-striped me-1"></i> <?= t('Test mode: messages are accepted but not delivered to phones.') ?></div>
<?php endif; ?>

<?php if ($tab === 'overview'): ?>
<div class="row g-2 mb-3">
    <div class="col-6 col-md-3"><div class="sms-stat"><b id="smsBalance"><?= $num($st['balance']) ?></b><span class="small text-muted"><?= t('SMS left') ?></span></div></div>
    <div class="col-6 col-md-3"><div class="sms-stat"><b><?= $num($st['month_parts']) ?></b><span class="small text-muted"><?= t('Sent this month') ?></span></div></div>
    <div class="col-6 col-md-3"><div class="sms-stat"><b>TSh <?= number_format($st['price'], 2) ?></b><span class="small text-muted"><?= t('Price per SMS') ?></span></div></div>
    <div class="col-6 col-md-3"><div class="sms-stat"><b class="text-truncate"><?= $e($st['sender']) ?></b><span class="small text-muted"><?= t('Messages come from') ?></span></div></div>
</div>
<?php if (!$st['own_sender'] && $st['prefix'] !== ''): ?>
<p class="small text-muted"><i class="bi bi-info-circle me-1"></i><?= t('Until your own sender name is approved, every message starts with') ?> <strong><?= $e($st['prefix']) ?></strong> <?= t('so customers know it is from you. Those letters are counted in the SMS.') ?></p>
<?php endif; ?>
<div class="row g-3">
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
                <table class="table table-sm align-middle mb-0" data-bms-cards="off">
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

<?php elseif ($tab === 'messages'): ?>
<form class="row g-2 mb-3" method="get" action="<?= $e(getUrl('sms')) ?>">
    <input type="hidden" name="tab" value="messages">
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

<?php elseif ($tab === 'settings'): ?>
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

    // Messages
    window.addEventListener('load', function () {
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
<?php includeFooter(); ?>
