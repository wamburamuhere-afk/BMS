<?php
require_once __DIR__ . '/../../core/i18n_boot.php'; // t() safety net (see core/i18n_boot.php)
/**
 * app/superadmin/sms.php — Platform SMS (sms_plan.md phase 3).
 * Tabs: Overview · Companies · Requests · Messages · Settings. Control database only.
 * The NextSMS token is never shown (only its fingerprint); message texts are never stored here; numbers are masked.
 * Every change posts to actions/superadmin_sms.php with the CSRF token.
 */
require_once __DIR__ . '/../../core/tenant_admin.php';
require_once __DIR__ . '/../../core/superadmin_ui.php';
require_once __DIR__ . '/../../core/sms_admin.php';
require_once __DIR__ . '/../../helpers.php';

requireSuperadmin();
$me  = currentSuperadmin();
$tabs = ['overview' => ['bi-speedometer2', t('Overview')], 'companies' => ['bi-building', t('Companies')],
         'requests' => ['bi-inbox', t('Requests')], 'messages' => ['bi-chat-left-text', t('Messages')],
         'notices' => ['bi-megaphone', t('Owner notices')], 'settings' => ['bi-sliders', t('Settings')]];
$tab = array_key_exists($_GET['tab'] ?? '', $tabs) ? (string)$_GET['tab'] : 'overview';
$h   = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$tzs = fn($v) => 'TSh ' . number_format((float)$v, 2);
$num = fn($v) => number_format((int)$v);

$ov = smsAdminOverview();
$fQ   = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 100);
$fSms = in_array($_GET['sms'] ?? '', ['on', 'off'], true) ? (string)$_GET['sms'] : '';
$fReqStatus = in_array($_GET['status'] ?? '', ['pending', 'approved', 'declined', 'cancelled', 'all'], true) ? (string)$_GET['status'] : 'pending';
$fMsg = [
    'tenant_id' => ctype_digit((string)($_GET['tenant_id'] ?? '')) ? (string)$_GET['tenant_id'] : '',
    'status'    => (string)($_GET['mstatus'] ?? ''),
    'kind'      => (string)($_GET['kind'] ?? ''),
    'from'      => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['from'] ?? '')) ? (string)$_GET['from'] : date('Y-m-01'),
    'to'        => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['to'] ?? '')) ? (string)$_GET['to'] : date('Y-m-d'),
];
$companies = in_array($tab, ['companies', 'messages'], true) ? smsAdminCompanies($tab === 'companies' ? ['q' => $fQ, 'sms' => $fSms] : []) : [];
$requests  = $tab === 'requests' ? smsRequestList($fReqStatus === 'all' ? [] : ['status' => $fReqStatus]) : [];
$messages  = $tab === 'messages' ? smsAdminMessages($fMsg) : [];
$settings  = [];
foreach (array_keys(smsWalletSettingDefaults()) as $k) $settings[$k] = smsWalletSetting($k);
$minPrice = (float)$settings['sms_cost_per_part'] + (float)$settings['sms_min_margin'];

$badge = function (string $status) use ($h): string {
    $map = ['pending' => ['#e9ecef', '#495057'], 'holding' => ['#e9ecef', '#495057'], 'unknown' => ['#cfe2ff', '#084298'],
            'sent' => ['#0d6efd', '#fff'], 'delivered' => ['#052c65', '#fff'], 'approved' => ['#0d6efd', '#fff'],
            'rejected' => ['#dc3545', '#fff'], 'failed' => ['#dc3545', '#fff'], 'undelivered' => ['#dc3545', '#fff'],
            'declined' => ['#dc3545', '#fff'], 'cancelled' => ['#6c757d', '#fff'], 'on' => ['#0d6efd', '#fff'], 'off' => ['#6c757d', '#fff']];
    [$bg, $fg] = $map[$status] ?? ['#e9ecef', '#495057'];
    return '<span class="badge rounded-pill" style="background:' . $bg . ';color:' . $fg . '">' . $h(t(ucfirst($status))) . '</span>';
};
$kindLabels = ['essential' => t('Login code'), 'test' => t('Test'), 'manual' => t('Sent by staff'), 'notice' => t('Platform notice'), 'automatic' => t('Automatic')];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<link rel="icon" type="image/png" href="<?= saUrl('assets/images/favicon.png') ?>">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex,nofollow">
<title><?= t('SMS | Platform Administration') ?></title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<link href="https://cdn.datatables.net/1.13.7/css/dataTables.bootstrap5.min.css" rel="stylesheet">
<style>
    body { background: #fff; font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; }
    .panel-card { border: 1px solid #b6ccfe; border-radius: 8px; }
    .panel-card .card-header { background: #e7f0ff; border-bottom: 1px solid #b6ccfe; font-weight: 600; }
    .stat { background: #e7f0ff; border: 1px solid #b6ccfe; border-radius: 8px; padding: 10px; text-align: center; height: 100%; }
    .stat b { display: block; font-size: 1.3rem; color: #0d6efd; }
    .kv td:first-child { color: #6c757d; width: 45%; }
</style>
</head>
<body>

<?php renderSuperadminHeader('sms', $me); ?>

<div class="container-fluid p-3">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
        <div>
            <h5 class="mb-0 fw-bold"><i class="bi bi-chat-dots text-primary me-1"></i> <?= t('SMS') ?></h5>
            <div class="text-muted small"><?= t('One NextSMS account for every company. Companies buy SMS from BJP; each message is paid from their balance.') ?></div>
        </div>
        <div class="d-flex gap-2 flex-wrap">
            <button type="button" class="btn btn-sm btn-outline-primary" id="btnRefresh"<?= $ov['configured'] ? '' : ' disabled' ?>><i class="bi bi-arrow-clockwise me-1"></i> <?= t('Refresh NextSMS balance') ?></button>
        </div>
    </div>

    <ul class="nav nav-tabs mb-3">
        <?php foreach ($tabs as $k => [$ic, $lbl]): ?>
        <li class="nav-item"><a class="nav-link<?= $tab === $k ? ' active' : '' ?>" href="<?= $h(saUrl('sms?tab=' . $k)) ?>"><i class="bi <?= $ic ?> me-1"></i><?= $h($lbl) ?><?php if ($k === 'requests' && $ov['pending'] > 0): ?> <span class="badge rounded-pill bg-danger"><?= (int)$ov['pending'] ?></span><?php endif; ?></a></li>
        <?php endforeach; ?>
    </ul>

    <?php if (!$ov['configured']): ?>
    <div class="alert alert-danger small"><i class="bi bi-shield-exclamation me-1"></i> <?= t('NextSMS is not set up on this server. Create the server file') ?> <code><?= $h($ov['config_file']) ?></code> <?= t('(see includes/sms.example.php). Until then nothing is sent and no SMS can be given.') ?></div>
    <?php elseif ($ov['token_blocked']): ?>
    <div class="alert alert-danger small"><i class="bi bi-x-octagon me-1"></i> <?= t('NextSMS refused the token. All sending is stopped until the token in the server file is replaced.') ?></div>
    <?php elseif ($ov['mode'] !== 'live'): ?>
    <div class="alert alert-info small"><i class="bi bi-info-circle me-1"></i> <?= t('Test mode: NextSMS accepts messages but delivers nothing and charges nothing. Set mode to "live" in the server file to send for real.') ?></div>
    <?php endif; ?>

<?php if ($tab === 'overview'): $st = $ov['stock']; ?>
    <?php if ($st['short'] > 0): ?>
    <div class="alert alert-danger small"><i class="bi bi-exclamation-octagon me-1"></i> <?= $h(sprintf(t('NextSMS holds %s SMS fewer than BMS still has from its allocation (other systems on the account used them). No more SMS can be given until NextSMS is topped up.'), $num($st['short']))) ?></div>
    <?php elseif ($ov['configured'] && $st['allocated'] <= 0): ?>
    <div class="alert alert-warning small"><i class="bi bi-box-arrow-in-down me-1"></i> <?= t('No SMS are allocated to BMS yet. Allocate SMS from NextSMS to BMS before giving any to companies.') ?></div>
    <?php endif; ?>
    <div class="row g-2 mb-3">
        <div class="col-6 col-md-3"><div class="stat"><b><?= $st['provider_parts'] === null ? '—' : $num($st['provider_parts']) ?></b><span class="small text-muted"><?= t('NextSMS holds (SMS)') ?><?= $ov['provider_tzs'] === null ? '' : ' · ' . $h($tzs($ov['provider_tzs'])) ?></span></div></div>
        <div class="col-6 col-md-3"><div class="stat"><b><?= $num(max(0, $st['bms_remaining'])) ?></b><span class="small text-muted"><?= t('BMS has left (allocated, not yet sent)') ?></span></div></div>
        <div class="col-6 col-md-3"><div class="stat"><b><?= $num($st['free']) ?></b><span class="small text-muted"><?= t('Free to give in BMS') ?></span></div></div>
        <div class="col-6 col-md-3"><div class="stat"><b<?= $st['short'] > 0 ? ' class="text-danger"' : '' ?>><?= $st['outside'] === null ? '—' : ($st['short'] > 0 ? '−' . $num($st['short']) : $num($st['outside'])) ?></b><span class="small text-muted"><?= $st['short'] > 0 ? t('NextSMS short of the BMS allocation') : t('NextSMS not allocated to BMS') ?></span></div></div>
        <div class="col-6 col-md-3"><div class="stat"><b><?= $num($st['companies']) ?></b><span class="small text-muted"><?= t('SMS held by companies') ?></span></div></div>
        <div class="col-6 col-md-3"><div class="stat"><b><?= (int)$ov['companies_on'] ?></b><span class="small text-muted"><?= t('Companies with SMS on') ?></span></div></div>
        <div class="col-6 col-md-3"><div class="stat"><b><?= $num($ov['month_parts']) ?></b><span class="small text-muted"><?= t('SMS sent this month') ?></span></div></div>
        <div class="col-6 col-md-3"><div class="stat"><b><?= $h($tzs($ov['month_sales'])) ?></b><span class="small text-muted"><?= t('Charged to companies this month') ?></span></div></div>
        <div class="col-6 col-md-3"><div class="stat"><b><?= $h($tzs($ov['month_cost'])) ?></b><span class="small text-muted"><?= t('NextSMS cost this month') ?></span></div></div>
        <div class="col-6 col-md-3"><div class="stat"><b><?= (int)$ov['month_failed'] ?> / <?= (int)$ov['month_waiting'] ?></b><span class="small text-muted"><?= t('Refused / waiting for an answer') ?></span></div></div>
    </div>
    <div class="row g-3">
        <div class="col-12 col-lg-6">
            <div class="card panel-card h-100">
                <div class="card-header"><i class="bi bi-hdd-network text-primary me-1"></i> <?= t('NextSMS connection') ?></div>
                <div class="card-body">
                    <table class="table table-sm kv mb-0">
                        <tr><td><?= t('Server file') ?></td><td><code><?= $h($ov['config_file']) ?></code> <?= $ov['configured'] ? $badge('on') : $badge('off') ?></td></tr>
                        <tr><td><?= t('Mode') ?></td><td><?= $ov['mode'] === 'live' ? '<span class="badge rounded-pill bg-primary">' . t('Live') . '</span>' : '<span class="badge rounded-pill bg-secondary">' . t('Test') . '</span>' ?></td></tr>
                        <tr><td><?= t('Token') ?></td><td><?= $ov['fingerprint'] !== '' ? '<code>' . $h($ov['fingerprint']) . '</code>' : '—' ?><?= $ov['token_blocked'] ? ' ' . $badge('rejected') : '' ?></td></tr>
                        <tr><td><?= t('Sender for companies without their own name') ?></td><td><code><?= $h(BMS_SMS_DEFAULT_SENDER) ?></code></td></tr>
                    </table>
                    <p class="small text-muted mt-2 mb-0"><?= t('The token lives only in the server file. It is never stored in the database, shown here or written to a log.') ?></p>
                </div>
            </div>
        </div>
        <div class="col-12 col-lg-6">
            <div class="card panel-card h-100">
                <div class="card-header"><i class="bi bi-box-seam text-primary me-1"></i> <?= t('BMS allocation') ?></div>
                <div class="card-body">
                    <table class="table table-sm kv mb-2">
                        <tr><td><?= t('NextSMS holds (whole account, SMS at cost)') ?></td><td><?= $st['provider_parts'] === null ? '—' : $num($st['provider_parts']) ?></td></tr>
                        <tr><td><?= t('Allocated to BMS, not yet sent') ?></td><td class="fw-semibold"><?= $num(max(0, $st['bms_remaining'])) ?></td></tr>
                        <tr><td class="ps-3">— <?= t('given to companies, not yet used') ?></td><td><?= $num($st['companies']) ?></td></tr>
                        <tr><td class="ps-3">— <?= t('platform reserve (owner notices)') ?></td><td><?= $num($ov['reserve']) ?> · <?= t('used this month') ?> <?= $num($ov['reserve_used']) ?> / <?= $ov['reserve_cap'] > 0 ? $num($ov['reserve_cap']) : t('none allowed') ?></td></tr>
                        <?php if ($st['holding'] > 0): ?><tr><td class="ps-3">— <?= t('held for messages waiting for NextSMS') ?></td><td><?= $num($st['holding']) ?></td></tr><?php endif; ?>
                        <tr><td class="ps-3 fw-semibold">— <?= t('free to give') ?></td><td class="fw-semibold"><?= $num($st['free']) ?></td></tr>
                        <tr><td><?= $st['short'] > 0 ? t('NextSMS short of the BMS allocation') : t('NextSMS not allocated to BMS (other systems, resale)') ?></td><td class="<?= $st['short'] > 0 ? 'text-danger fw-semibold' : '' ?>"><?= $st['outside'] === null ? '—' : ($st['short'] > 0 ? '−' . $num($st['short']) : $num($st['outside'])) ?></td></tr>
                        <tr><td><?= t('Allocated in total / sent by BMS') ?></td><td><?= $num($st['allocated']) ?> / <?= $num($st['used']) ?></td></tr>
                        <tr><td><?= t('Given this month') ?></td><td><?= $num($ov['month_given']) ?> SMS · <?= $h($tzs($ov['month_given_tzs'])) ?></td></tr>
                    </table>
                    <div class="d-flex gap-2 flex-wrap">
                        <button type="button" class="btn btn-sm btn-primary js-alloc" data-type="allocate"<?= $ov['configured'] ? '' : ' disabled' ?>><i class="bi bi-box-arrow-in-down me-1"></i> <?= t('Allocate to BMS') ?></button>
                        <button type="button" class="btn btn-sm btn-outline-primary js-alloc" data-type="return"<?= $st['free'] > 0 ? '' : ' disabled' ?>><i class="bi bi-box-arrow-up me-1"></i> <?= t('Return to NextSMS') ?></button>
                        <button type="button" class="btn btn-sm btn-outline-primary js-give" data-id="0" data-name="<?= $h(t('Platform reserve')) ?>" data-price="<?= $h($settings['sms_cost_per_part']) ?>"><i class="bi bi-plus-circle me-1"></i> <?= t('Fund the reserve') ?></button>
                        <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#topupModal"><i class="bi bi-receipt me-1"></i> <?= t('Record a NextSMS top-up') ?></button>
                        <button type="button" class="btn btn-sm btn-outline-primary js-history" data-id="0" data-name="<?= $h(t('Platform reserve')) ?>"><i class="bi bi-clock-history me-1"></i> <?= t('Reserve history') ?></button>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <div class="card panel-card mt-3">
        <div class="card-header"><i class="bi bi-journal-arrow-down text-primary me-1"></i> <?= t('Allocation history') ?></div>
        <div class="card-body">
            <p class="small text-muted"><?= t('Every allocation from NextSMS to BMS and every return, with the NextSMS balance at that moment. Nothing here is ever edited: a mistake is corrected with a return.') ?></p>
            <?php if (!$ov['allocations']): ?>
            <p class="text-muted mb-0"><?= t('Nothing allocated yet.') ?></p>
            <?php else: ?>
            <div class="table-responsive"><table class="table table-sm align-middle mb-0" id="allocTable">
                <thead class="table-dark"><tr><th><?= t('Date') ?></th><th><?= t('Type') ?></th><th class="text-end"><?= t('SMS') ?></th><th class="text-end"><?= t('NextSMS held then') ?></th><th><?= t('Reference') ?></th><th><?= t('Note') ?></th><th><?= t('By') ?></th></tr></thead>
                <tbody>
                <?php foreach ($ov['allocations'] as $al): ?>
                    <tr>
                        <td class="small"><?= $h(date('d/m/Y H:i', strtotime((string)$al['created_at']))) ?></td>
                        <td><?= $al['type'] === 'allocate' ? '<span class="badge rounded-pill bg-primary">' . t('Allocated') . '</span>' : '<span class="badge rounded-pill bg-secondary">' . t('Returned') . '</span>' ?></td>
                        <td class="text-end fw-semibold"><?= ((int)$al['parts'] > 0 ? '+' : '−') . $num(abs((int)$al['parts'])) ?></td>
                        <td class="text-end"><?= $al['provider_parts'] === null ? '—' : $num((int)$al['provider_parts']) ?></td>
                        <td class="small"><?= $h($al['reference'] ?? '') ?></td>
                        <td class="small"><?= $h($al['note'] ?? '') ?></td>
                        <td class="small"><?= $h(preg_replace('/^superadmin:/', '', (string)($al['created_by'] ?? ''))) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <?php endif; ?>
        </div>
    </div>
    <?php require_once __DIR__ . '/../../core/sms_delivery.php'; $recs = smsReconciliations(14); ?>
    <div class="card panel-card mt-3">
        <div class="card-header"><i class="bi bi-clipboard-check text-primary me-1"></i> <?= t('Daily reconciliation with NextSMS') ?></div>
        <div class="card-body">
            <p class="small text-muted"><?= t('Each day the fall of the NextSMS balance (plus recorded top-ups) is compared with the live SMS BMS recorded. The account is shared, so what other systems use shows as "Used outside BMS" — that is normal. You are alerted only when NextSMS charged less than BMS recorded (beyond the tolerance).') ?></p>
            <?php if (!$recs): ?>
            <p class="text-muted mb-0"><?= t('No reconciliation yet. It runs once a day from the SMS status job.') ?></p>
            <?php else: ?>
            <div class="table-responsive"><table class="table table-sm align-middle mb-0" id="reconTable">
                <thead class="table-dark"><tr><th><?= t('Day') ?></th><th class="text-end"><?= t('Opening') ?></th><th class="text-end"><?= t('Top-ups') ?></th><th class="text-end"><?= t('Closing') ?></th><th class="text-end"><?= t('NextSMS fall') ?></th><th class="text-end"><?= t('BMS recorded') ?></th><th class="text-end"><?= t('Used outside BMS (TSh)') ?></th></tr></thead>
                <tbody>
                <?php foreach ($recs as $rc): ?>
                    <tr>
                        <td><?= $h(date('d/m/Y', strtotime((string)$rc['day']))) ?></td>
                        <td class="text-end"><?= $h(number_format((float)$rc['opening_balance'], 2)) ?></td>
                        <td class="text-end"><?= $h(number_format((float)$rc['topups'], 2)) ?></td>
                        <td class="text-end"><?= $h(number_format((float)$rc['closing_balance'], 2)) ?></td>
                        <td class="text-end"><?= $h(number_format((float)$rc['provider_fall'], 2)) ?></td>
                        <td class="text-end"><?= $h(number_format((float)$rc['recorded_cost'], 2)) ?></td>
                        <td class="text-end fw-semibold<?= (int)$rc['alerted'] === 1 ? ' text-danger' : '' ?>"><?= $h(number_format((float)$rc['gap'], 2)) ?><?= (int)$rc['alerted'] === 1 ? ' <i class="bi bi-exclamation-triangle" title="' . $h(t('Alerted')) . '"></i>' : '' ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <?php endif; ?>
        </div>
    </div>

<?php elseif ($tab === 'companies'): ?>
    <form class="row g-2 mb-3" method="get" action="<?= $h(saUrl('sms')) ?>">
        <input type="hidden" name="tab" value="companies">
        <div class="col-12 col-md-5"><input type="search" class="form-control" name="q" value="<?= $h($fQ) ?>" placeholder="<?= $h(t('Search company or subdomain')) ?>" aria-label="<?= $h(t('Search')) ?>"></div>
        <div class="col-8 col-md-4">
            <select class="form-select" name="sms" aria-label="<?= $h(t('SMS on or off')) ?>">
                <option value=""><?= t('SMS on or off') ?></option>
                <option value="on"<?= $fSms === 'on' ? ' selected' : '' ?>><?= t('SMS on') ?></option>
                <option value="off"<?= $fSms === 'off' ? ' selected' : '' ?>><?= t('SMS off') ?></option>
            </select>
        </div>
        <div class="col-4 col-md-3 d-grid"><button class="btn btn-outline-primary" type="submit"><i class="bi bi-funnel me-1"></i> <?= t('Filter') ?></button></div>
    </form>
    <table class="table table-hover align-middle w-100" id="companiesTable">
        <thead class="table-dark"><tr><th><?= t('Company') ?></th><th><?= t('SMS') ?></th><th><?= t('Sender') ?></th><th class="text-end"><?= t('Price') ?></th><th class="text-end"><?= t('Balance') ?></th><th class="text-end"><?= t('Sent this month') ?></th><th class="text-end"><?= t('Actions') ?></th></tr></thead>
        <tbody>
        <?php foreach ($companies as $co): ?>
            <tr>
                <td><div class="fw-semibold"><?= $h($co['company_name']) ?></div><div class="small text-muted"><?= $h($co['subdomain']) ?> · <?= $h($co['status']) ?><?php if ($co['pending']): ?> · <a href="<?= $h(saUrl('sms?tab=requests')) ?>" class="text-danger"><?= (int)$co['pending'] ?> <?= t('request(s)') ?></a><?php endif; ?></div></td>
                <td data-order="<?= (int)$co['enabled'] ?>"><?= $badge($co['enabled'] ? 'on' : 'off') ?></td>
                <td><?= $co['sender_name'] ? '<code>' . $h($co['sender_name']) . '</code>' : '<span class="text-muted small">' . $h(BMS_SMS_DEFAULT_SENDER) . ' + ' . t('name') . '</span>' ?></td>
                <td class="text-end" data-order="<?= $h($co['price']) ?>"><?= $h(number_format($co['price'], 2)) ?><?php if ($co['below_min']): ?> <i class="bi bi-exclamation-triangle text-danger" title="<?= $h(t('Below the minimum price: gives are refused')) ?>"></i><?php endif; ?></td>
                <td class="text-end<?= $co['enabled'] && $co['balance'] <= $co['low_threshold'] ? ' text-danger fw-semibold' : '' ?>" data-order="<?= (int)$co['balance'] ?>"><?= $num($co['balance']) ?></td>
                <td class="text-end" data-order="<?= (int)$co['month_parts'] ?>"><?= $num($co['month_parts']) ?></td>
                <td class="text-end">
                    <div class="dropdown d-flex justify-content-end">
                        <button class="btn btn-sm btn-outline-primary dropdown-toggle shadow-sm px-2" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="<?= $h(t('Actions')) ?>"><i class="bi bi-gear-fill me-1"></i></button>
                        <ul class="dropdown-menu dropdown-menu-end shadow border-0 p-2">
                            <li><button class="dropdown-item py-2 rounded js-toggle" data-id="<?= $co['id'] ?>" data-on="<?= $co['enabled'] ? 0 : 1 ?>" data-name="<?= $h($co['company_name']) ?>"><i class="bi <?= $co['enabled'] ? 'bi-toggle-off' : 'bi-toggle-on' ?> text-primary me-2"></i> <?= $co['enabled'] ? t('Switch SMS off') : t('Switch SMS on') ?></button></li>
                            <li><button class="dropdown-item py-2 rounded js-give" data-id="<?= $co['id'] ?>" data-name="<?= $h($co['company_name']) ?>" data-price="<?= $h($co['price']) ?>"><i class="bi bi-plus-circle text-primary me-2"></i> <?= t('Give SMS') ?></button></li>
                            <li><button class="dropdown-item py-2 rounded js-account" data-id="<?= $co['id'] ?>" data-name="<?= $h($co['company_name']) ?>" data-sender="<?= $h($co['sender_name'] ?? '') ?>" data-price="<?= $h($co['price']) ?>" data-low="<?= (int)$co['low_threshold'] ?>" data-fallback="<?= (int)$co['essential_fallback'] ?>"><i class="bi bi-pencil text-primary me-2"></i> <?= t('SMS settings') ?></button></li>
                            <li><button class="dropdown-item py-2 rounded js-history" data-id="<?= $co['id'] ?>" data-name="<?= $h($co['company_name']) ?>"><i class="bi bi-clock-history text-primary me-2"></i> <?= t('History') ?></button></li>
                            <li><a class="dropdown-item py-2 rounded" href="<?= $h(saUrl('sms?tab=messages&tenant_id=' . $co['id'])) ?>"><i class="bi bi-chat-left-text text-primary me-2"></i> <?= t('Messages') ?></a></li>
                        </ul>
                    </div>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <p class="text-muted small"><?= t('SMS are off for every company until switched on here. The price is per SMS part; the minimum is') ?> <?= $h($tzs($minPrice)) ?> <?= t('(NextSMS cost plus the minimum margin).') ?></p>

<?php elseif ($tab === 'requests'): ?>
    <div class="d-flex gap-2 mb-3 flex-wrap">
        <?php foreach (['pending' => t('Waiting'), 'approved' => t('Approved'), 'declined' => t('Declined'), 'cancelled' => t('Withdrawn'), 'all' => t('All')] as $k => $lbl): ?>
        <a class="btn btn-sm <?= $fReqStatus === $k ? 'btn-primary' : 'btn-outline-primary' ?>" href="<?= $h(saUrl('sms?tab=requests&status=' . $k)) ?>"><?= $h($lbl) ?></a>
        <?php endforeach; ?>
    </div>
    <table class="table table-hover align-middle w-100" id="requestsTable">
        <thead class="table-dark"><tr><th>#</th><th><?= t('Date') ?></th><th><?= t('Company') ?></th><th><?= t('Request') ?></th><th class="text-end"><?= t('Balance now') ?></th><th><?= t('Status') ?></th><th class="text-end"><?= t('Actions') ?></th></tr></thead>
        <tbody>
        <?php foreach ($requests as $r): ?>
            <tr>
                <td><?= (int)$r['id'] ?></td>
                <td data-order="<?= $h($r['created_at']) ?>"><?= $h(date('d M Y H:i', strtotime((string)$r['created_at']))) ?></td>
                <td><div class="fw-semibold"><?= $h($r['company_name'] ?? ('#' . $r['tenant_id'])) ?></div><div class="small text-muted"><?= $h($r['subdomain'] ?? '') ?><?= $r['requested_by_name'] ? ' · ' . $h($r['requested_by_name']) : '' ?></div></td>
                <td><?= $r['request_type'] === 'topup' ? '<i class="bi bi-plus-circle text-primary me-1"></i>' . $num($r['quantity']) . ' SMS' : '<i class="bi bi-person-badge text-primary me-1"></i>' . t('Sender name') . ' <code>' . $h($r['requested_value']) . '</code>' ?>
                    <?php if ($r['note']): ?><div class="small text-muted"><?= $h($r['note']) ?></div><?php endif; ?>
                    <?php if ($r['decision_note']): ?><div class="small"><i class="bi bi-reply text-primary"></i> <?= $h($r['decision_note']) ?></div><?php endif; ?></td>
                <td class="text-end"><?= $num($r['balance']) ?></td>
                <td><?= $badge((string)$r['status']) ?><?php if ($r['decided_at'] && $r['status'] !== 'cancelled'): ?><div class="small text-muted"><?= $h($r['decided_by_name'] ?? '') ?> · <?= $h(date('d M H:i', strtotime((string)$r['decided_at']))) ?></div><?php endif; ?></td>
                <td class="text-end">
                    <?php if ($r['status'] === 'pending'): ?>
                    <div class="dropdown d-flex justify-content-end">
                        <button class="btn btn-sm btn-outline-primary dropdown-toggle shadow-sm px-2" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="<?= $h(t('Actions')) ?>"><i class="bi bi-gear-fill me-1"></i></button>
                        <ul class="dropdown-menu dropdown-menu-end shadow border-0 p-2">
                            <li><button class="dropdown-item py-2 rounded js-approve" data-id="<?= (int)$r['id'] ?>" data-type="<?= $h($r['request_type']) ?>" data-qty="<?= (int)$r['quantity'] ?>" data-value="<?= $h($r['requested_value'] ?? '') ?>" data-name="<?= $h($r['company_name'] ?? '') ?>"><i class="bi bi-check-circle text-primary me-2"></i> <?= t('Approve') ?></button></li>
                            <li><hr class="dropdown-divider"></li>
                            <li><button class="dropdown-item py-2 rounded text-danger js-decline" data-id="<?= (int)$r['id'] ?>"><i class="bi bi-x-circle text-danger me-2"></i> <?= t('Decline') ?></button></li>
                        </ul>
                    </div>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>

<?php elseif ($tab === 'messages'): ?>
    <form class="row g-2 mb-3" method="get" action="<?= $h(saUrl('sms')) ?>">
        <input type="hidden" name="tab" value="messages">
        <div class="col-12 col-md-3">
            <select class="form-select select2-static" name="tenant_id" aria-label="<?= $h(t('Company')) ?>">
                <option value=""><?= t('All companies') ?></option>
                <?php foreach ($companies as $co): ?><option value="<?= $co['id'] ?>"<?= $fMsg['tenant_id'] === (string)$co['id'] ? ' selected' : '' ?>><?= $h($co['company_name']) ?> (<?= $h($co['subdomain']) ?>)</option><?php endforeach; ?>
            </select>
        </div>
        <div class="col-6 col-md-2">
            <select class="form-select" name="mstatus" aria-label="<?= $h(t('Status')) ?>">
                <option value=""><?= t('Any status') ?></option>
                <?php foreach (['sent', 'delivered', 'undelivered', 'rejected', 'failed', 'unknown', 'holding'] as $s): ?><option value="<?= $s ?>"<?= $fMsg['status'] === $s ? ' selected' : '' ?>><?= $h(t(ucfirst($s))) ?></option><?php endforeach; ?>
            </select>
        </div>
        <div class="col-6 col-md-2">
            <select class="form-select" name="kind" aria-label="<?= $h(t('Kind')) ?>">
                <option value=""><?= t('Any kind') ?></option>
                <?php foreach ($kindLabels as $k => $lbl): ?><option value="<?= $k ?>"<?= $fMsg['kind'] === $k ? ' selected' : '' ?>><?= $h($lbl) ?></option><?php endforeach; ?>
            </select>
        </div>
        <div class="col-6 col-md-2"><input type="date" class="form-control" name="from" value="<?= $h($fMsg['from']) ?>" aria-label="<?= $h(t('From')) ?>"></div>
        <div class="col-6 col-md-2"><input type="date" class="form-control" name="to" value="<?= $h($fMsg['to']) ?>" aria-label="<?= $h(t('To')) ?>"></div>
        <div class="col-12 col-md-1 d-grid"><button class="btn btn-outline-primary" type="submit" aria-label="<?= $h(t('Filter')) ?>"><i class="bi bi-funnel"></i></button></div>
    </form>
    <table class="table table-hover align-middle w-100" id="messagesTable">
        <thead class="table-dark"><tr><th><?= t('Date') ?></th><th><?= t('Company') ?></th><th><?= t('To') ?></th><th><?= t('Sender') ?></th><th><?= t('Kind') ?></th><th class="text-end"><?= t('SMS') ?></th><th class="text-end"><?= t('Price') ?></th><th><?= t('Status') ?></th></tr></thead>
        <tbody>
        <?php foreach ($messages as $m): $parts = $m['parts'] !== null ? (int)$m['parts'] : (int)$m['parts_held']; ?>
            <tr>
                <td data-order="<?= $h($m['created_at']) ?>"><?= $h(date('d M Y H:i', strtotime((string)$m['created_at']))) ?></td>
                <td><?= $h($m['company_name'] ?? ('#' . $m['tenant_id'])) ?><?= (int)$m['paid_by'] === 0 && (int)$m['tenant_id'] !== 0 ? ' <span class="small text-muted">(' . t('reserve paid') . ')</span>' : '' ?></td>
                <td><code><?= $h($m['recipient_masked']) ?></code></td>
                <td><code><?= $h($m['sender']) ?></code><?= $m['mode'] !== 'live' ? ' <span class="small text-muted">' . t('test') . '</span>' : '' ?></td>
                <td><?= $h($kindLabels[$m['kind']] ?? $m['kind']) ?><?php if ($m['event'] && $m['kind'] === 'automatic'): ?><div class="small text-muted"><?= $h($m['event']) ?></div><?php endif; ?></td>
                <td class="text-end"><?= $parts ?></td>
                <td class="text-end"><?= $h(number_format($parts * (float)$m['price'], 2)) ?></td>
                <td><?= $badge((string)$m['status']) ?><?php if ($m['reason']): ?><div class="small text-muted"><?= $h($m['reason']) ?></div><?php endif; ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <p class="text-muted small"><?= t('Numbers are masked and message texts are never kept here. The company sees its own full log on its SMS page.') ?></p>

<?php elseif ($tab === 'notices'):
    require_once __DIR__ . '/../../core/sms_notices.php';
    $nCat = smsNoticeCatalogue(); $nDays = smsNoticeSubscriptionDays(); $nLang = smsNoticeSetting('sms_notice_lang');
    $nList = smsNoticeList(200); $nCap = (int)smsWalletSetting('sms_reserve_monthly_cap'); ?>
    <?php if ($nCap <= 0): ?>
    <div class="alert alert-warning py-2"><i class="bi bi-exclamation-triangle me-1"></i><?= t('The reserve monthly limit is 0, so no owner notice can go out. Raise it under Settings.') ?></div>
    <?php endif; ?>
    <form id="noticesForm" autocomplete="off">
        <input type="hidden" name="action" value="save_notices">
        <div class="card panel-card mb-3">
            <div class="card-header"><i class="bi bi-megaphone text-primary me-1"></i> <?= t('SMS to company owners, paid from the reserve') ?></div>
            <div class="card-body">
                <p class="small text-muted"><?= t('Each notice goes once per step to the owner\'s phone, never from the company\'s own SMS. All are off until you switch them on. Password resets and invites are never sent by SMS.') ?></p>
                <div class="row g-2">
                    <?php foreach ($nCat as $ev => [$lbl, $en, $sw]): ?>
                    <div class="col-12 col-lg-6">
                        <div class="form-check form-switch border rounded p-2 ps-5 h-100">
                            <input class="form-check-input" type="checkbox" role="switch" name="notices[]" value="<?= $h($ev) ?>" id="n_<?= $h($ev) ?>"<?= smsNoticeOn($ev) ? ' checked' : '' ?>>
                            <label class="form-check-label fw-semibold" for="n_<?= $h($ev) ?>"><?= $h(t($lbl)) ?></label>
                            <div class="small text-muted"><?= $h($nLang === 'en' ? $en : $sw) ?></div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
                <div class="row g-3 mt-1">
                    <div class="col-12 col-md-6">
                        <label class="form-label d-block"><?= t('Subscription ending: days before the end') ?></label>
                        <?php foreach ([7, 3, 1, 0] as $d): ?>
                        <div class="form-check form-check-inline">
                            <input class="form-check-input" type="checkbox" name="sms_notice_subscription_days[]" value="<?= $d ?>" id="nd_<?= $d ?>"<?= in_array($d, $nDays, true) ? ' checked' : '' ?>>
                            <label class="form-check-label" for="nd_<?= $d ?>"><?= $d === 0 ? t('On the day') : $d ?></label>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <div class="col-12 col-md-6">
                        <label class="form-label" for="n_lang"><?= t('Language of the notices') ?></label>
                        <select class="form-select" id="n_lang" name="sms_notice_lang">
                            <option value="sw"<?= $nLang !== 'en' ? ' selected' : '' ?>><?= t('Swahili') ?></option>
                            <option value="en"<?= $nLang === 'en' ? ' selected' : '' ?>><?= t('English') ?></option>
                        </select>
                    </div>
                </div>
            </div>
        </div>
        <button type="submit" class="btn btn-primary mb-4"><i class="bi bi-check-circle me-1"></i> <?= t('Save notice settings') ?></button>
    </form>
    <h6 class="fw-semibold"><?= t('Recent notices') ?></h6>
    <table class="table table-hover align-middle w-100" id="noticesTable">
        <thead class="table-dark"><tr><th><?= t('Date') ?></th><th><?= t('Company') ?></th><th><?= t('Notice') ?></th><th><?= t('To') ?></th><th class="text-end"><?= t('SMS') ?></th><th><?= t('Status') ?></th></tr></thead>
        <tbody>
        <?php foreach ($nList as $n): ?>
            <tr>
                <td data-order="<?= $h($n['created_at']) ?>"><?= $h(date('d/m/Y H:i', strtotime((string)$n['created_at']))) ?></td>
                <td><?= $h($n['company_name'] ?? ('#' . $n['tenant_id'])) ?></td>
                <td><?= $h(t($nCat[$n['event']][0] ?? $n['event'])) ?></td>
                <td><?= $h($n['recipient_masked']) ?></td>
                <td class="text-end"><?= $n['parts'] !== null ? (int)$n['parts'] : '—' ?></td>
                <td><span class="badge <?= $n['status'] === 'sent' ? 'bg-primary' : ($n['status'] === 'sending' || $n['status'] === 'unknown' ? 'bg-info text-dark' : 'bg-secondary') ?>"><?= $h(t(ucfirst((string)$n['status']))) ?></span>
                    <?php if (!empty($n['reason'])): ?><div class="small text-muted"><?= $h($n['reason']) ?></div><?php endif; ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
<?php elseif ($tab === 'settings'): ?>
    <form id="settingsForm" autocomplete="off">
        <input type="hidden" name="action" value="save_settings">
        <div class="row g-3">
            <div class="col-12 col-lg-6">
                <div class="card panel-card h-100">
                    <div class="card-header"><i class="bi bi-cash-coin text-primary me-1"></i> <?= t('Prices') ?></div>
                    <div class="card-body">
                        <div class="mb-3"><label class="form-label" for="s_cost"><?= t('NextSMS cost per SMS (TSh)') ?></label>
                            <input type="number" class="form-control" id="s_cost" name="sms_cost_per_part" min="0.01" max="1000" step="0.01" value="<?= $h($settings['sms_cost_per_part']) ?>" required></div>
                        <div class="mb-3"><label class="form-label" for="s_margin"><?= t('Minimum margin per SMS (TSh)') ?></label>
                            <input type="number" class="form-control" id="s_margin" name="sms_min_margin" min="0" max="1000" step="0.01" value="<?= $h($settings['sms_min_margin']) ?>" required>
                            <div class="form-text"><?= t('No company can be given SMS below cost plus this margin.') ?></div></div>
                        <div class="mb-0"><label class="form-label" for="s_price"><?= t('Default price for a new company (TSh)') ?></label>
                            <input type="number" class="form-control" id="s_price" name="sms_default_price" min="0.01" max="1000" step="0.01" value="<?= $h($settings['sms_default_price']) ?>" required></div>
                    </div>
                </div>
            </div>
            <div class="col-12 col-lg-6">
                <div class="card panel-card h-100">
                    <div class="card-header"><i class="bi bi-speedometer text-primary me-1"></i> <?= t('Limits') ?></div>
                    <div class="card-body">
                        <div class="mb-3"><label class="form-label" for="s_ceiling"><?= t('Daily limit per company (SMS)') ?></label>
                            <input type="number" class="form-control" id="s_ceiling" name="sms_company_daily_ceiling" min="1" max="1000000" step="1" value="<?= $h($settings['sms_company_daily_ceiling']) ?>" required>
                            <div class="form-text"><?= t('Above it the company pauses for the day and you are alerted (protects against a runaway loop).') ?></div></div>
                        <div class="mb-3"><label class="form-label" for="s_reserve"><?= t('Reserve: SMS it may pay per month') ?></label>
                            <input type="number" class="form-control" id="s_reserve" name="sms_reserve_monthly_cap" min="0" max="10000000" step="1" value="<?= $h($settings['sms_reserve_monthly_cap']) ?>" required>
                            <div class="form-text"><?= t('Owner notices and login codes paid by BJP. 0 = the reserve pays for nothing.') ?></div></div>
                        <div class="mb-3"><label class="form-label" for="s_fallback"><?= t('Reserve-paid login codes per company per day') ?></label>
                            <input type="number" class="form-control" id="s_fallback" name="sms_essential_fallback_cap" min="0" max="10000" step="1" value="<?= $h($settings['sms_essential_fallback_cap']) ?>" required></div>
                            <div class="form-text"><?= t('The same NextSMS account serves them; these are never given to BMS companies.') ?></div></div>
                        <div class="mb-0"><label class="form-label" for="s_tol"><?= t('Daily reconciliation tolerance (TSh)') ?></label>
                            <input type="number" class="form-control" id="s_tol" name="sms_reconcile_tolerance" min="0" max="1000000" step="0.01" value="<?= $h($settings['sms_reconcile_tolerance']) ?>" required>
                            <div class="form-text"><?= t('Alert when NextSMS charged less than BMS recorded in a day by more than this. What other systems use on the shared account never alerts.') ?></div></div>
                    </div>
                </div>
            </div>
        </div>
        <div class="mt-3"><button type="submit" class="btn btn-primary"><i class="bi bi-check-circle me-1"></i> <?= t('Save SMS settings') ?></button></div>
    </form>
<?php endif; ?>
</div>

<!-- Give SMS -->
<div class="modal fade" id="giveModal" tabindex="-1" aria-labelledby="giveTitle" aria-hidden="true" data-no-autoclose="true">
    <div class="modal-dialog"><div class="modal-content">
        <form id="giveForm" autocomplete="off">
            <div class="modal-header bg-primary text-white"><h6 class="modal-title fw-bold" id="giveTitle"><?= t('Give SMS to') ?> <span class="js-name"></span></h6><button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= $h(t('Close')) ?>"></button></div>
            <div class="modal-body">
                <input type="hidden" name="action" value="give"><input type="hidden" name="tenant_id" id="give_tenant">
                <div class="mb-3"><label class="form-label" for="give_parts"><?= t('SMS to give') ?></label>
                    <input type="number" class="form-control" id="give_parts" name="parts" min="1" max="1000000" step="1" required>
                    <div class="form-text"><?= t('Free to give now:') ?> <?= $ov['stock']['free'] === null ? '—' : $num($ov['stock']['free']) ?></div></div>
                <div class="mb-3"><label class="form-label" for="give_price"><?= t('Price per SMS (TSh)') ?></label>
                    <input type="number" class="form-control" id="give_price" name="price" min="0" max="1000" step="0.01">
                    <div class="form-text" id="give_total"></div></div>
                <div class="form-check mb-2"><input class="form-check-input" type="checkbox" id="give_free" name="free" value="1"><label class="form-check-label" for="give_free"><?= t('Free (no payment) — a note is required') ?></label></div>
                <div class="mb-3" id="give_ref_wrap"><label class="form-label" for="give_ref"><?= t('Payment reference') ?></label>
                    <input type="text" class="form-control" id="give_ref" name="reference" maxlength="100" placeholder="<?= $h(t('Invoice or receipt number')) ?>">
                    <div class="form-text"><?= t('One reference gives only once.') ?></div></div>
                <div class="mb-0"><label class="form-label" for="give_note"><?= t('Note') ?></label>
                    <input type="text" class="form-control" id="give_note" name="note" maxlength="300"></div>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= t('Cancel') ?></button><button type="submit" class="btn btn-primary"><i class="bi bi-check-circle me-1"></i> <?= t('Give') ?></button></div>
        </form>
    </div></div>
</div>

<!-- Company SMS settings -->
<div class="modal fade" id="accountModal" tabindex="-1" aria-labelledby="accountTitle" aria-hidden="true" data-no-autoclose="true">
    <div class="modal-dialog"><div class="modal-content">
        <form id="accountForm" autocomplete="off">
            <div class="modal-header bg-primary text-white"><h6 class="modal-title fw-bold" id="accountTitle"><?= t('SMS settings for') ?> <span class="js-name"></span></h6><button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= $h(t('Close')) ?>"></button></div>
            <div class="modal-body">
                <input type="hidden" name="action" value="update_account"><input type="hidden" name="tenant_id" id="acct_tenant">
                <div class="mb-3"><label class="form-label" for="acct_sender"><?= t('Sender name') ?></label>
                    <input type="text" class="form-control" id="acct_sender" name="sender_name" maxlength="11" placeholder="<?= $h(BMS_SMS_DEFAULT_SENDER) ?>">
                    <div class="form-text"><?= t('Only a name NextSMS has approved. Empty = BJP TECH with the company name in front of each message.') ?></div></div>
                <div class="mb-3"><label class="form-label" for="acct_price"><?= t('Price per SMS (TSh)') ?></label>
                    <input type="number" class="form-control" id="acct_price" name="price" min="<?= $h($minPrice) ?>" max="1000" step="0.01" required>
                    <div class="form-text"><?= t('At least') ?> <?= $h($tzs($minPrice)) ?></div></div>
                <div class="mb-3"><label class="form-label" for="acct_low"><?= t('Low balance level (SMS)') ?></label>
                    <input type="number" class="form-control" id="acct_low" name="low_threshold" min="0" max="1000000" step="1" required></div>
                <div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="acct_fallback" name="essential_fallback" value="1"><label class="form-check-label" for="acct_fallback"><?= t('Login codes may use the platform reserve when this company has no SMS left') ?></label></div>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= t('Cancel') ?></button><button type="submit" class="btn btn-primary"><i class="bi bi-check-circle me-1"></i> <?= t('Save') ?></button></div>
        </form>
    </div></div>
</div>

<!-- History -->
<div class="modal fade" id="historyModal" tabindex="-1" aria-labelledby="historyTitle" aria-hidden="true" data-no-autoclose="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable"><div class="modal-content">
        <div class="modal-header bg-primary text-white"><h6 class="modal-title fw-bold" id="historyTitle"><?= t('SMS history —') ?> <span class="js-name"></span> · <?= t('balance') ?> <span id="historyBalance"></span></h6><button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= $h(t('Close')) ?>"></button></div>
        <div class="modal-body">
            <div class="table-responsive"><table class="table table-sm align-middle mb-0">
                <thead><tr><th><?= t('Date') ?></th><th><?= t('Type') ?></th><th class="text-end"><?= t('SMS') ?></th><th class="text-end"><?= t('TSh') ?></th><th><?= t('Reference') ?></th><th><?= t('Note') ?></th><th><?= t('By') ?></th><th></th></tr></thead>
                <tbody id="historyBody"></tbody>
            </table></div>
        </div>
    </div></div>
</div>

<!-- Approve a top-up request -->
<div class="modal fade" id="approveModal" tabindex="-1" aria-labelledby="approveTitle" aria-hidden="true" data-no-autoclose="true">
    <div class="modal-dialog"><div class="modal-content">
        <form id="approveForm" autocomplete="off">
            <div class="modal-header bg-primary text-white"><h6 class="modal-title fw-bold" id="approveTitle"><?= t('Approve SMS for') ?> <span class="js-name"></span></h6><button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= $h(t('Close')) ?>"></button></div>
            <div class="modal-body">
                <input type="hidden" name="action" value="decide_request"><input type="hidden" name="decision" value="approve"><input type="hidden" name="request_id" id="appr_id">
                <div class="mb-3"><label class="form-label" for="appr_parts"><?= t('SMS to give') ?></label>
                    <input type="number" class="form-control" id="appr_parts" name="parts" min="1" max="1000000" step="1" required></div>
                <div class="form-check mb-2"><input class="form-check-input" type="checkbox" id="appr_free" name="free" value="1"><label class="form-check-label" for="appr_free"><?= t('Free (no payment) — a note is required') ?></label></div>
                <div class="mb-3" id="appr_ref_wrap"><label class="form-label" for="appr_ref"><?= t('Payment reference') ?></label>
                    <input type="text" class="form-control" id="appr_ref" name="reference" maxlength="100" placeholder="<?= $h(t('Invoice or receipt number')) ?>"></div>
                <div class="mb-0"><label class="form-label" for="appr_note"><?= t('Note to the company') ?></label>
                    <input type="text" class="form-control" id="appr_note" name="note" maxlength="500"></div>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= t('Cancel') ?></button><button type="submit" class="btn btn-primary"><i class="bi bi-check-circle me-1"></i> <?= t('Approve and give') ?></button></div>
        </form>
    </div></div>
</div>

<!-- Allocate SMS to BMS / return them to NextSMS -->
<?php $stA = $ov['stock']; $roomA = $stA['provider_parts'] === null ? null : max(0, (int)$stA['provider_parts'] - max(0, $stA['bms_remaining'])); ?>
<div class="modal fade" id="allocModal" tabindex="-1" aria-labelledby="allocTitle" aria-hidden="true" data-no-autoclose="true">
    <div class="modal-dialog"><div class="modal-content">
        <form id="allocForm" autocomplete="off">
            <div class="modal-header bg-primary text-white"><h6 class="modal-title fw-bold" id="allocTitle"><span class="js-alloc-title"></span></h6><button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= $h(t('Close')) ?>"></button></div>
            <div class="modal-body">
                <input type="hidden" name="action" value="allocate">
                <input type="hidden" name="type" id="alloc_type" value="allocate">
                <div class="mb-3"><label class="form-label" for="alloc_parts"><?= t('How many SMS') ?></label>
                    <input type="number" class="form-control" id="alloc_parts" name="parts" min="1" max="10000000" step="1" required>
                    <div class="form-text js-alloc-allocate"><?= t('At most, now:') ?> <b><?= $roomA === null ? '—' : $num($roomA) ?></b> — <?= t('what NextSMS holds minus what BMS already has.') ?></div>
                    <div class="form-text js-alloc-return"><?= t('At most, now:') ?> <b><?= $num(max(0, $stA['free'])) ?></b> — <?= t('only SMS not yet given to a company or the reserve.') ?></div></div>
                <div class="mb-3"><label class="form-label" for="alloc_ref"><?= t('Reference') ?> <span class="text-muted small">(<?= t('optional') ?>)</span></label>
                    <input type="text" class="form-control" id="alloc_ref" name="reference" maxlength="100" placeholder="<?= $h(t('e.g. NextSMS receipt number')) ?>"></div>
                <div class="mb-0"><label class="form-label" for="alloc_note"><?= t('Note') ?> <span class="text-danger js-alloc-return">*</span></label>
                    <input type="text" class="form-control" id="alloc_note" name="note" maxlength="300"></div>
                <p class="small text-muted mt-2 mb-0 js-alloc-allocate"><?= t('These SMS are set aside for BMS companies. They stay in the NextSMS account; other systems should not use them.') ?></p>
                <p class="small text-muted mt-2 mb-0 js-alloc-return"><?= t('These SMS go back to the NextSMS account for other systems or resale.') ?></p>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= t('Cancel') ?></button><button type="submit" class="btn btn-primary"><i class="bi bi-check-circle me-1"></i> <?= t('Save') ?></button></div>
        </form>
    </div></div>
</div>

<!-- NextSMS top-up -->
<div class="modal fade" id="topupModal" tabindex="-1" aria-labelledby="topupTitle" aria-hidden="true" data-no-autoclose="true">
    <div class="modal-dialog"><div class="modal-content">
        <form id="topupForm" autocomplete="off">
            <div class="modal-header bg-primary text-white"><h6 class="modal-title fw-bold" id="topupTitle"><?= t('Record a NextSMS top-up') ?></h6><button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= $h(t('Close')) ?>"></button></div>
            <div class="modal-body">
                <input type="hidden" name="action" value="provider_topup">
                <div class="mb-3"><label class="form-label" for="top_amount"><?= t('Amount paid to NextSMS (TSh)') ?></label>
                    <input type="number" class="form-control" id="top_amount" name="amount" min="1" step="0.01" required></div>
                <div class="mb-3"><label class="form-label" for="top_ref"><?= t('NextSMS receipt / reference') ?></label>
                    <input type="text" class="form-control" id="top_ref" name="reference" maxlength="100" required></div>
                <div class="mb-0"><label class="form-label" for="top_note"><?= t('Note') ?></label>
                    <input type="text" class="form-control" id="top_note" name="note" maxlength="300"></div>
                <p class="small text-muted mt-2 mb-0"><?= t('For the profit figures only. It does not give SMS to anyone; the balance comes from NextSMS itself.') ?></p>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= t('Cancel') ?></button><button type="submit" class="btn btn-primary"><i class="bi bi-check-circle me-1"></i> <?= t('Save') ?></button></div>
        </form>
    </div></div>
</div>

<script src="https://cdn.jsdelivr.net/npm/jquery@3.7.1/dist/jquery.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.datatables.net/1.13.7/js/jquery.dataTables.min.js"></script>
<script src="https://cdn.datatables.net/1.13.7/js/dataTables.bootstrap5.min.js"></script>
<link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" rel="stylesheet">
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script>
const SA_CSRF_TOKEN = <?= json_encode(csrf_token()) ?>;
const SMS_URL = '/actions/superadmin_sms.php';
const T = <?= json_encode([
    'saving' => t('Saving...'), 'error' => t('Error'), 'saved' => t('Saved'), 'failed' => t('The change could not be saved.'),
    'reverse' => t('Reverse'), 'reverseQ' => t('Reverse this credit?'), 'reason' => t('Reason (required)'),
    'decline' => t('Decline this request?'), 'declineReason' => t('Why? (the company will see it)'), 'yes' => t('Yes'),
    'cancel' => t('Cancel'), 'reversed' => t('reversed'), 'none' => t('No history yet.'), 'approveSender' => t('Approve this sender name?'),
    'approveSenderText' => t('Only approve a name NextSMS has already approved for BJP, or its messages will be refused.'),
    'senderAsRegistered' => t('Sender name exactly as NextSMS registered it'), 'senderRule' => t('3 to 11 letters, digits or spaces, starting with a letter.'),
    'switchOn' => t('Switch SMS on for'), 'switchOff' => t('Switch SMS off for'), 'total' => t('Total'),
    'allocTitle' => t('Allocate SMS to BMS'), 'returnTitle' => t('Return SMS to NextSMS'), 'balance' => t('SMS balance'), 'ok' => t('OK'),
    'types' => ['credit' => t('Given'), 'hold' => t('Held'), 'charge' => t('Charged'), 'release' => t('Released'), 'reversal' => t('Reversal'), 'adjustment' => t('Adjustment'), 'provider_topup' => t('NextSMS top-up')],
]) ?>;
const esc = s => $('<div>').text(s == null ? '' : String(s)).html();

function saPost(data, btn) {
    const orig = btn ? btn.html() : null;
    if (btn) btn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm me-1"></span> ' + T.saving);
    data.push({ name: '_csrf', value: SA_CSRF_TOKEN });
    return $.ajax({ url: SMS_URL, method: 'POST', dataType: 'json', data: $.param(data) })
        .fail(function (xhr) {
            let msg = T.failed;
            try { const j = JSON.parse(xhr.responseText); if (j && j.message) msg = j.message; } catch (err) {}
            Swal.fire({ icon: 'error', title: T.error, text: msg });
        })
        .always(function () { if (btn) btn.prop('disabled', false).html(orig); });
}
function done(res, modal) {
    if (res && res.success) {
        if (modal) modal.hide();
        Swal.fire({ icon: 'success', title: T.saved, text: res.message, timer: 1800, showConfirmButton: false });
        setTimeout(function () { location.reload(); }, 1000);
    } else {
        Swal.fire({ icon: 'error', title: T.error, text: (res && res.message) || T.failed });
    }
}
const modalOf = id => { const el = document.getElementById(id); return el ? bootstrap.Modal.getOrCreateInstance(el) : null; };
const dtOpts = order => ({ responsive: false, scrollX: true, pageLength: 25, order: order, dom: 'frtip',
    language: { emptyTable: <?= tj('No records found.') ?>, zeroRecords: <?= tj('No matching records.') ?> } });
if ($('#companiesTable').length) $('#companiesTable').DataTable(Object.assign(dtOpts([[1, 'desc'], [0, 'asc']]), { columnDefs: [{ orderable: false, targets: -1 }] }));
if ($('#requestsTable').length)  $('#requestsTable').DataTable(Object.assign(dtOpts([[0, 'desc']]), { columnDefs: [{ orderable: false, targets: -1 }] }));
if ($('#messagesTable').length)  $('#messagesTable').DataTable(dtOpts([[0, 'desc']]));
if ($('#noticesTable').length)   $('#noticesTable').DataTable(dtOpts([[0, 'desc']]));
$('.select2-static').select2({ theme: 'bootstrap-5', width: '100%', placeholder: <?= tj('All companies') ?>, allowClear: true });

// Refresh: show what NextSMS and BMS each have left, then reload so every figure is current.
$('#btnRefresh').on('click', function () {
    saPost([{ name: 'action', value: 'refresh_balance' }], $(this)).done(function (r) {
        if (!r || !r.success) return done(r);
        Swal.fire({ icon: 'info', title: T.balance, text: r.message, confirmButtonText: T.ok, confirmButtonColor: '#0d6efd' })
            .then(function () { location.reload(); });
    });
});

// Allocate to BMS / return to NextSMS
$(document).on('click', '.js-alloc', function () {
    const type = $(this).data('type');
    $('#allocForm')[0].reset();
    $('#alloc_type').val(type);
    $('#allocModal .js-alloc-title').text(type === 'allocate' ? T.allocTitle : T.returnTitle);
    $('#allocModal .js-alloc-allocate').toggle(type === 'allocate');
    $('#allocModal .js-alloc-return').toggle(type === 'return');
    $('#alloc_note').prop('required', type === 'return');
    modalOf('allocModal').show();
});
$('#allocForm').on('submit', function (e) {
    e.preventDefault();
    saPost($(this).serializeArray(), $(this).find('[type="submit"]')).done(function (r) { done(r, modalOf('allocModal')); });
});

// Switch on / off
$(document).on('click', '.js-toggle', function () {
    const d = $(this).data();
    Swal.fire({ icon: 'question', title: (d.on ? T.switchOn : T.switchOff) + ' ' + d.name + '?', showCancelButton: true,
                confirmButtonText: T.yes, cancelButtonText: T.cancel, confirmButtonColor: '#0d6efd' })
        .then(function (c) { if (c.isConfirmed) saPost([{ name: 'action', value: 'set_enabled' }, { name: 'tenant_id', value: d.id }, { name: 'enabled', value: d.on }]).done(function (r) { done(r); }); });
});

// Give
function giveTotal() {
    const p = parseFloat($('#give_price').val()) || 0, n = parseInt($('#give_parts').val(), 10) || 0;
    $('#give_total').text($('#give_free').is(':checked') ? '' : T.total + ': TSh ' + (p * n).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 }));
}
$(document).on('click', '.js-give', function () {
    const d = $(this).data();
    $('#giveForm')[0].reset();
    $('#give_tenant').val(d.id); $('#giveModal .js-name').text(d.name); $('#give_price').val(d.price);
    $('#give_price').prop('readonly', String(d.id) === '0');
    $('#give_ref_wrap').show(); giveTotal();
    modalOf('giveModal').show();
});
$('#give_parts, #give_price').on('input', giveTotal);
$('#give_free').on('change', function () { $('#give_ref_wrap').toggle(!this.checked); giveTotal(); });
$('#giveForm').on('submit', function (e) {
    e.preventDefault();
    saPost($(this).serializeArray(), $(this).find('[type="submit"]')).done(function (r) { done(r, modalOf('giveModal')); });
});

// Company settings
$(document).on('click', '.js-account', function () {
    const d = $(this).data();
    $('#acct_tenant').val(d.id); $('#accountModal .js-name').text(d.name);
    $('#acct_sender').val(d.sender); $('#acct_price').val(d.price); $('#acct_low').val(d.low);
    $('#acct_fallback').prop('checked', String(d.fallback) === '1');
    modalOf('accountModal').show();
});
$('#accountForm').on('submit', function (e) {
    e.preventDefault();
    saPost($(this).serializeArray(), $(this).find('[type="submit"]')).done(function (r) { done(r, modalOf('accountModal')); });
});

// History + reverse
let historyTenant = null, historyName = '';
function loadHistory() {
    $('#historyBody').html('<tr><td colspan="8" class="text-center py-3"><span class="spinner-border spinner-border-sm"></span></td></tr>');
    saPost([{ name: 'action', value: 'ledger' }, { name: 'tenant_id', value: historyTenant }]).done(function (r) {
        if (!r || !r.success) return done(r);
        $('#historyBalance').text(Number(r.balance).toLocaleString());
        if (!r.lines.length) { $('#historyBody').html('<tr><td colspan="8" class="text-center text-muted py-3">' + esc(T.none) + '</td></tr>'); return; }
        $('#historyBody').html(r.lines.map(function (l) {
            const act = l.can_reverse ? '<button type="button" class="btn btn-sm btn-outline-danger js-reverse" data-id="' + l.id + '"><i class="bi bi-arrow-counterclockwise"></i> ' + esc(T.reverse) + '</button>'
                      : (l.reversed ? '<span class="small text-muted">' + esc(T.reversed) + '</span>' : '');
            return '<tr><td class="small">' + esc(l.created_at) + '</td><td>' + esc(T.types[l.type] || l.type) + '</td><td class="text-end">' + (l.parts > 0 ? '+' : '') + l.parts
                 + '</td><td class="text-end">' + Number(l.amount).toFixed(2) + '</td><td class="small">' + esc(l.reference) + '</td><td class="small">' + esc(l.note)
                 + '</td><td class="small">' + esc((l.created_by || '').replace(/^superadmin:/, '')) + '</td><td class="text-end">' + act + '</td></tr>';
        }).join(''));
    });
}
$(document).on('click', '.js-history', function () {
    historyTenant = $(this).data('id'); historyName = $(this).data('name');
    $('#historyModal .js-name').text(historyName);
    modalOf('historyModal').show(); loadHistory();
});
$(document).on('click', '.js-reverse', function () {
    const id = $(this).data('id');
    Swal.fire({ icon: 'warning', title: T.reverseQ, input: 'text', inputLabel: T.reason, showCancelButton: true,
                confirmButtonText: T.reverse, cancelButtonText: T.cancel, confirmButtonColor: '#dc3545',
                inputValidator: v => !v || !v.trim() ? T.reason : undefined })
        .then(function (c) {
            if (!c.isConfirmed) return;
            saPost([{ name: 'action', value: 'reverse' }, { name: 'ledger_id', value: id }, { name: 'reason', value: c.value }]).done(function (r) {
                if (r && r.success) { Swal.fire({ icon: 'success', title: T.saved, text: r.message, timer: 1500, showConfirmButton: false }); loadHistory(); }
                else done(r);
            });
        });
});
$('#historyModal').on('hidden.bs.modal', function () { location.reload(); });

// Requests
$(document).on('click', '.js-approve', function () {
    const d = $(this).data();
    if (d.type === 'sender') {
        // The name is pre-filled with what the company asked for; correct it to exactly what NextSMS registered.
        Swal.fire({ icon: 'question', title: T.approveSender, input: 'text', inputValue: String(d.value || ''), inputLabel: T.senderAsRegistered,
                    inputAttributes: { maxlength: 11, autocapitalize: 'characters', 'aria-label': T.senderAsRegistered },
                    html: '<p class="small mb-0">' + esc(T.approveSenderText) + '</p>',
                    showCancelButton: true, confirmButtonText: T.yes, cancelButtonText: T.cancel, confirmButtonColor: '#0d6efd',
                    inputValidator: v => /^[A-Za-z][A-Za-z0-9 ]{2,10}$/.test((v || '').trim()) ? undefined : T.senderRule })
            .then(function (c) { if (c.isConfirmed) saPost([{ name: 'action', value: 'decide_request' }, { name: 'decision', value: 'approve' }, { name: 'request_id', value: d.id }, { name: 'sender_name', value: c.value.trim() }]).done(function (r) { done(r); }); });
        return;
    }
    $('#approveForm')[0].reset();
    $('#appr_id').val(d.id); $('#appr_parts').val(d.qty); $('#approveModal .js-name').text(d.name); $('#appr_ref_wrap').show();
    modalOf('approveModal').show();
});
$('#appr_free').on('change', function () { $('#appr_ref_wrap').toggle(!this.checked); });
$('#approveForm').on('submit', function (e) {
    e.preventDefault();
    saPost($(this).serializeArray(), $(this).find('[type="submit"]')).done(function (r) { done(r, modalOf('approveModal')); });
});
$(document).on('click', '.js-decline', function () {
    const id = $(this).data('id');
    Swal.fire({ icon: 'warning', title: T.decline, input: 'text', inputLabel: T.declineReason, showCancelButton: true,
                confirmButtonText: T.yes, cancelButtonText: T.cancel, confirmButtonColor: '#dc3545',
                inputValidator: v => !v || !v.trim() ? T.declineReason : undefined })
        .then(function (c) { if (c.isConfirmed) saPost([{ name: 'action', value: 'decide_request' }, { name: 'decision', value: 'decline' }, { name: 'request_id', value: id }, { name: 'note', value: c.value }]).done(function (r) { done(r); }); });
});

// Settings + NextSMS top-up
$('#settingsForm').on('submit', function (e) {
    e.preventDefault();
    saPost($(this).serializeArray(), $(this).find('[type="submit"]')).done(function (r) { done(r); });
});
$('#noticesForm').on('submit', function (e) {
    e.preventDefault();
    saPost($(this).serializeArray(), $(this).find('[type="submit"]')).done(function (r) { done(r); });
});
$('#topupForm').on('submit', function (e) {
    e.preventDefault();
    saPost($(this).serializeArray(), $(this).find('[type="submit"]')).done(function (r) { done(r, modalOf('topupModal')); });
});
</script>
</body>
</html>
