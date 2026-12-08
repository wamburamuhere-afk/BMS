<?php
require_once __DIR__ . '/../../core/i18n_boot.php'; // t() safety net (see core/i18n_boot.php)
/**
 * app/superadmin/enquiries.php — messages sent from the public website's Contact page
 * (core/website_enquiries.php). Open ones first, newest first; an operator marks each one
 * answered once replied to (and can move it back if that was a mistake).
 *
 * Control database only, same discipline as module_requests.php.
 */
require_once __DIR__ . '/../../core/tenant_admin.php';
require_once __DIR__ . '/../../core/superadmin_ui.php';
require_once __DIR__ . '/../../core/website_enquiries.php';
require_once __DIR__ . '/../../helpers.php';

requireSuperadmin();

$me      = currentSuperadmin();
$filter  = in_array($_GET['show'] ?? '', ['open', 'answered', 'all'], true) ? $_GET['show'] : 'open';
$rows    = websiteEnquiryList($filter);
$setup   = $rows === null;
$rows    = $rows ?? [];
$open    = websiteEnquiryOpenCount();
$types   = websiteEnquiryBusinessTypes();
$h       = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
/** A phone as typed → digits for tel: and wa.me (Tanzanian 07… → 2557…). */
$waNumber = static function (string $p): string {
    $d = preg_replace('/\D/', '', $p);
    if (strlen($d) === 10 && $d[0] === '0') $d = '255' . substr($d, 1);
    return $d;
};
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<link rel="icon" type="image/png" href="<?= saUrl('assets/images/favicon.png') ?>">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex,nofollow">
<title><?= t('Enquiries | Platform Administration') ?></title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<style>
    body { background: #fff; font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; }
    .detail-card { border: 1px solid #b6ccfe; border-radius: 8px; }
    .detail-card .card-header { background: #e7f0ff; border-bottom: 1px solid #b6ccfe; font-weight: 600; }
    .enq-row.done { opacity: .62; }
    .enq-msg { white-space: pre-line; max-width: 34rem; min-width: 14rem; }
    .enq-contact a { text-decoration: none; }
</style>
</head>
<body>

<?php renderSuperadminHeader('enquiries', $me); ?>

<div class="container-fluid p-3">
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
        <h6 class="mb-0"><i class="bi bi-envelope-paper text-primary me-1"></i> <?= t('Website enquiries') ?>
            <span class="text-muted fw-normal small ms-1">— <?= t('messages from the Contact page of the website') ?></span></h6>
        <div class="btn-group btn-group-sm" role="group" aria-label="<?= htmlspecialchars(t('Show')) ?>">
            <a class="btn btn-outline-primary<?= $filter === 'open' ? ' active' : '' ?>" href="<?= saUrl('enquiries') ?>"><?= t('To answer') ?><?= $open ? ' (' . $open . ')' : '' ?></a>
            <a class="btn btn-outline-primary<?= $filter === 'answered' ? ' active' : '' ?>" href="<?= saUrl('enquiries?show=answered') ?>"><?= t('Answered') ?></a>
            <a class="btn btn-outline-primary<?= $filter === 'all' ? ' active' : '' ?>" href="<?= saUrl('enquiries?show=all') ?>"><?= t('All') ?></a>
        </div>
    </div>

    <?php if ($setup): ?>
        <div class="card detail-card">
            <div class="card-body">
                <p class="mb-2"><?= t('Website enquiries are not set up on this server yet.') ?></p>
                <p class="text-muted small mb-0"><?= t('Run this once on this host, then reload:') ?></p>
                <pre class="mt-2 mb-0 p-2 rounded" style="background:#e7f0ff;border:1px solid #b6ccfe"><code><?= t('php scripts/setup_control_db.php') ?></code></pre>
            </div>
        </div>
    <?php else: ?>
    <div class="card detail-card">
        <div class="card-header"><?= t('Messages') ?> <span class="badge <?= $open ? 'bg-danger' : 'bg-secondary' ?> ms-1"><?= $open ?> <?= t('to answer') ?></span></div>
        <div class="card-body p-0">
            <?php if (!$rows): ?>
                <div class="text-center text-muted py-5"><i class="bi bi-inbox fs-3 d-block mb-2"></i>
                    <?= $filter === 'open' ? t('Nothing to answer.') : t('No messages here yet.') ?></div>
            <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr><th><?= t('When') ?></th><th><?= t('From') ?></th><th><?= t('Business') ?></th><th><?= t('Message') ?></th><th class="text-end"><?= t('Status') ?></th></tr>
                    </thead>
                    <tbody>
                    <?php foreach ($rows as $r):
                        $done = $r['handled_at'] !== null;
                        $ph   = (string)($r['phone'] ?? '');
                        $wa   = $ph !== '' ? $waNumber($ph) : '';
                    ?>
                        <tr class="enq-row<?= $done ? ' done' : '' ?>" data-enquiry="<?= (int)$r['id'] ?>">
                            <td class="text-muted small text-nowrap"><?= $h(date('d M Y H:i', strtotime((string)$r['created_at']))) ?></td>
                            <td class="enq-contact">
                                <div class="fw-semibold"><?= $h($r['name']) ?></div>
                                <?php if ($ph !== ''): ?>
                                <div class="small"><a href="tel:+<?= $h($wa) ?>"><i class="bi bi-telephone me-1"></i><?= $h($ph) ?></a>
                                    <a class="ms-2 text-success" href="https://wa.me/<?= $h($wa) ?>" target="_blank" rel="noopener" title="<?= htmlspecialchars(t('Reply on WhatsApp')) ?>"><i class="bi bi-whatsapp"></i></a></div>
                                <?php endif; ?>
                                <?php if (!empty($r['email'])): ?>
                                <div class="small"><a href="mailto:<?= $h($r['email']) ?>?subject=<?= rawurlencode('Re: your message to ' . 'Smart BMS') ?>"><i class="bi bi-envelope me-1"></i><?= $h($r['email']) ?></a></div>
                                <?php endif; ?>
                                <div class="text-muted small"><?= $r['lang'] === 'sw' ? t('Kiswahili') : t('English') ?></div>
                            </td>
                            <td><?= $h($types[$r['business_type'] ?? ''] ?? '—') ?></td>
                            <td class="enq-msg small"><?= $h($r['message']) ?></td>
                            <td class="text-end text-nowrap">
                                <?php if (!$done): ?>
                                    <button type="button" class="btn btn-sm btn-primary btn-enq" data-id="<?= (int)$r['id'] ?>" data-do="answered">
                                        <i class="bi bi-check2-circle me-1"></i><?= t('Mark answered') ?></button>
                                <?php else: ?>
                                    <div class="small text-muted"><?= t('Answered') ?> <?= $h(date('d M Y', strtotime((string)$r['handled_at']))) ?><?= $r['handled_by'] ? '<br>by ' . $h($r['handled_by']) : '' ?></div>
                                    <button type="button" class="btn btn-sm btn-link p-0 btn-enq" data-id="<?= (int)$r['id'] ?>" data-do="open"><?= t('Move back to open') ?></button>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>
    </div>
    <p class="text-muted small mt-2 mb-0"><?= t('Each new message also rings the bell and is e-mailed to the support address (Support settings) and to every superadmin.') ?></p>
    <?php endif; ?>
</div>

<script src="https://cdn.jsdelivr.net/npm/jquery@3.7.1/dist/jquery.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script>
const SA_CSRF_TOKEN = '<?= csrf_token() ?>';
$('.btn-enq').on('click', function () {
    const btn = $(this);
    btn.prop('disabled', true);
    $.ajax({
        url: '/actions/superadmin_enquiries.php', method: 'POST', dataType: 'json',
        headers: { 'X-CSRF-Token': SA_CSRF_TOKEN },
        data: { action: btn.data('do'), id: btn.data('id'), _csrf: SA_CSRF_TOKEN }
    }).done(function (res) {
        if (res && res.success) {
            Swal.fire({ icon: 'success', title: res.message, timer: 1400, showConfirmButton: false }).then(() => window.location.reload());
        } else {
            btn.prop('disabled', false);
            Swal.fire({ icon: 'error', title: <?= tj('Not changed') ?>, text: (res && res.message) || <?= tj('Something went wrong.') ?> });
        }
    }).fail(function (xhr) {
        btn.prop('disabled', false);
        let msg = 'Something went wrong.';
        try { const j = JSON.parse(xhr.responseText); if (j && j.message) msg = j.message; } catch (e) {}
        Swal.fire({ icon: 'error', title: <?= tj('Not changed') ?>, text: msg });
    });
});
</script>
</body>
</html>
