<?php
// File: app/bms/purchase/debit_notes/debit_note_view.php
// scope-audit: skip — viewed by own PK; the linked return was scope-checked at
// creation, and debit notes carry no direct project_id.
require_once __DIR__ . '/../../../../roots.php';
require_once __DIR__ . '/../../../../core/payment_source.php';

autoEnforcePermission('debit_notes');
includeHeader();
global $pdo;

$id = isset($_GET['id']) ? intval($_GET['id']) : 0;
if ($id <= 0) { echo '<div class="container-fluid mt-4"><div class="alert alert-danger">' . t('Invalid ID') . '</div></div>'; includeFooter(); exit; }

$stmt = $pdo->prepare("
    SELECT dn.*,
           s.supplier_name, s.company_name, s.email AS s_email, s.phone AS s_phone,
           pr.return_number, pr.project_id AS origin_project_id, pr.warehouse_id,
           w.warehouse_name,
           uc.username AS created_by_name,
           TRIM(CONCAT(COALESCE(ur.first_name,''),' ',COALESCE(ur.last_name,''))) AS reviewer_name,
           TRIM(CONCAT(COALESCE(ua.first_name,''),' ',COALESCE(ua.last_name,''))) AS approver_name,
           ra.account_name AS received_into_name
      FROM debit_notes dn
      LEFT JOIN suppliers s          ON dn.supplier_id              = s.supplier_id
      LEFT JOIN purchase_returns pr  ON dn.purchase_return_id       = pr.purchase_return_id
      LEFT JOIN warehouses w         ON pr.warehouse_id             = w.warehouse_id
      LEFT JOIN users uc             ON dn.created_by               = uc.user_id
      LEFT JOIN users ur             ON dn.reviewed_by              = ur.user_id
      LEFT JOIN users ua             ON dn.approved_by              = ua.user_id
      LEFT JOIN accounts ra          ON dn.received_into_account_id = ra.account_id
     WHERE dn.debit_note_id = ? AND dn.status != 'deleted'
");
$stmt->execute([$id]);
$dn = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$dn) { echo '<div class="container-fluid mt-4"><div class="alert alert-danger">' . t('Debit note not found') . '</div></div>'; includeFooter(); exit; }

$stmtI = $pdo->prepare("SELECT * FROM debit_note_items WHERE debit_note_id = ?");
$stmtI->execute([$id]);
$items = $stmtI->fetchAll(PDO::FETCH_ASSOC);

// Attachments (modelled on grn_view.php) — degrade to [] if the table is absent.
$attachments = [];
try {
    $stmtA = $pdo->prepare("SELECT * FROM debit_note_attachments WHERE debit_note_id = ? ORDER BY uploaded_at DESC");
    $stmtA->execute([$id]);
    $attachments = $stmtA->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) { $attachments = []; }

require_once __DIR__ . '/../../../../helpers.php';
logActivity($pdo, $_SESSION['user_id'], 'View Debit Note', ($_SESSION['username'] ?? 'User') . " viewed Debit Note #{$dn['debit_note_number']}");

$can_review  = canReview('debit_notes');
$can_approve = canApprove('debit_notes');
$can_edit    = canEdit('debit_notes');
$status      = $dn['status'];

// Project anchoring — effective project from the explicit ?project_id= context,
// else the note's own project_id, else its origin purchase return's project.
// When set, the page shows a one-click "Back to Project" and threads the project
// through Edit so the in-project journey never strands the user.
require_once __DIR__ . '/../../../../core/project_scope.php';
$ctx_pid   = isset($_GET['project_id']) ? intval($_GET['project_id']) : 0;
$proj_id   = $ctx_pid ?: (int)($dn['project_id'] ?: $dn['origin_project_id'] ?: 0);
$proj_name = '';
if ($proj_id > 0 && userCan('project', $proj_id)) {
    $pn = $pdo->prepare("SELECT project_name FROM projects WHERE project_id = ?");
    $pn->execute([$proj_id]);
    $proj_name = $pn->fetchColumn() ?: '';
} else {
    $proj_id = 0; // not resolvable / not in scope → behave as standalone
}
$proj_qs = $proj_id ? ('&project_id=' . $proj_id) : '';

$badge = [
    'pending'   => ['#e9ecef', '#495057'],
    'reviewed'  => ['#bfdbfe', '#1e3a8a'],
    'approved'  => ['#0d6efd', '#fff'],
    'paid'      => ['#052c65', '#fff'],
    'rejected'  => ['#dc3545', '#fff'],
    'cancelled' => ['#6c757d', '#fff'],
][$status] ?? ['#e9ecef', '#495057'];
?>

<div class="container-fluid mt-4" style="background:#fff;">
    <nav aria-label="breadcrumb" class="mb-3">
        <ol class="breadcrumb mb-0">
            <li class="breadcrumb-item"><a href="<?= getUrl('debit_notes') ?>" class="text-decoration-none"><?= t('Debit Notes') ?></a></li>
            <li class="breadcrumb-item active"><?= htmlspecialchars($dn['debit_note_number']) ?></li>
        </ol>
    </nav>

    <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
        <div>
            <h4 class="mb-1 fw-bold"><i class="bi bi-receipt-cutoff text-primary me-2"></i><?= htmlspecialchars($dn['debit_note_number']) ?></h4>
            <span class="badge" style="background:<?= $badge[0] ?>;color:<?= $badge[1] ?>;padding:.45em .8em;border-radius:50rem;"><?= strtoupper($status) ?></span>
            <span class="text-muted ms-2"><i class="bi bi-calendar-event"></i> <?= date('d M Y', strtotime($dn['debit_date'])) ?></span>
        </div>
        <div class="d-flex gap-2 flex-wrap">
            <?php if ($status === 'pending' && $can_review): ?>
                <button class="btn btn-primary" onclick="dnReview()"><i class="bi bi-send-check me-1"></i> <?= t('Send for Review') ?></button>
            <?php endif; ?>
            <?php if ($status === 'reviewed' && $can_approve): ?>
                <button class="btn btn-primary" onclick="dnApprove()"><i class="bi bi-check2-all me-1"></i> <?= t('Approve') ?></button>
            <?php endif; ?>
            <?php if ($status === 'approved' && $can_approve): ?>
                <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#payModal"><i class="bi bi-cash-coin me-1"></i> <?= t('Record Refund') ?></button>
            <?php endif; ?>
            <?php if ($status === 'paid' && $can_approve): ?>
                <button class="btn btn-outline-danger" onclick="dnReversePayment()"><i class="bi bi-arrow-counterclockwise me-1"></i> <?= t('Reverse Payment') ?></button>
            <?php endif; ?>
            <?php if ($status === 'pending' && $can_edit): ?>
                <a class="btn btn-outline-primary" href="<?= getUrl('debit_note_edit') ?>?id=<?= $id ?><?= $proj_qs ?>"><i class="bi bi-pencil me-1"></i> <?= t('Edit') ?></a>
            <?php endif; ?>
            <div class="btn-group">
                <a class="btn btn-outline-primary" href="<?= getUrl('print_debit_note') ?>?id=<?= $id ?>" target="_blank"><i class="bi bi-printer me-1"></i> <?= t('Print') ?></a>
                <button type="button" class="btn btn-outline-primary dropdown-toggle dropdown-toggle-split" data-bs-toggle="dropdown" aria-expanded="false">
                    <span class="visually-hidden"><?= t('Choose print template') ?></span>
                </button>
                <ul class="dropdown-menu dropdown-menu-end">
                    <li><h6 class="dropdown-header"><?= t('Print Template') ?></h6></li>
                    <li><a class="dropdown-item" href="<?= getUrl('print_debit_note') ?>?id=<?= $id ?>" target="_blank"><i class="bi bi-check2 me-2"></i><?= t('Standard (default)') ?></a></li>
                    <li><a class="dropdown-item" href="<?= getUrl('print_debit_note_navy') ?>?id=<?= $id ?>" target="_blank"><?= t('Navy') ?></a></li>
                    <li><a class="dropdown-item" href="<?= getUrl('print_debit_note_corporate') ?>?id=<?= $id ?>" target="_blank"><?= t('Corporate') ?></a></li>
                    <li><a class="dropdown-item" href="<?= getUrl('print_debit_note_banded') ?>?id=<?= $id ?>" target="_blank"><?= t('Banded') ?></a></li>
                </ul>
            </div>
            <?php if ($proj_id): ?>
                <a class="btn btn-outline-primary" href="<?= getUrl('project_view') ?>?id=<?= $proj_id ?>&tab=proc-debit-notes"><i class="bi bi-kanban me-1"></i> <?= t('Back to Project') ?></a>
            <?php endif; ?>
            <a class="btn btn-outline-secondary" href="<?= getUrl('debit_notes') ?>"><i class="bi bi-arrow-left me-1"></i> <?= t('Back to List') ?></a>
        </div>
    </div>

    <div class="row g-3">
        <div class="col-lg-8">
            <div class="card border-0 shadow-sm mb-3">
                <div class="card-header bg-white py-2 fw-bold"><i class="bi bi-list-ul text-primary me-1"></i> <?= t('Debited Items') ?></div>
                <div class="table-responsive">
                    <table class="table align-middle mb-0 bms-cards-mobile">
                        <thead class="table-light">
                            <tr><th><?= t('Description') ?></th><th class="text-center"><?= t('Qty') ?></th><th class="text-end"><?= t('Unit Price') ?></th><th class="text-center">VAT</th><th class="text-end"><?= t('Total') ?></th></tr>
                        </thead>
                        <tbody>
                            <?php foreach ($items as $it): ?>
                            <tr>
                                <td><?= caseFormat($it['description']) ?></td>
                                <td class="text-center"><?= rtrim(rtrim(number_format($it['quantity'], 2), '0'), '.') ?></td>
                                <td class="text-end"><?= number_format($it['unit_price'], 2) ?></td>
                                <td class="text-center"><?= ((float)$it['tax_rate'] == 18) ? '18%' : '—' ?></td>
                                <td class="text-end fw-semibold"><?= number_format($it['total_amount'], 2) ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                        <tfoot class="table-light">
                            <tr><td colspan="4" class="text-end text-muted"><?= t('Subtotal') ?></td><td class="text-end"><?= number_format($dn['subtotal_amount'], 2) ?></td></tr>
                            <tr><td colspan="4" class="text-end text-muted"><?= t('VAT (18%)') ?></td><td class="text-end"><?= number_format($dn['total_tax'], 2) ?></td></tr>
                            <tr><td colspan="4" class="text-end fw-bold"><?= t('Total Debit') ?></td><td class="text-end fw-bold text-primary"><?= number_format($dn['grand_total'], 2) ?></td></tr>
                        </tfoot>
                    </table>
                </div>
            </div>

            <?php if (!empty($dn['reason']) || !empty($dn['notes'])): ?>
            <div class="card border-0 shadow-sm mb-3">
                <div class="card-body">
                    <?php if (!empty($dn['reason'])): ?><p class="mb-1"><strong><?= t('Reason:') ?></strong> <?= caseFormat($dn['reason']) ?></p><?php endif; ?>
                    <?php if (!empty($dn['notes'])): ?><p class="mb-0 text-muted"><strong><?= t('Notes:') ?></strong> <?= nl2br(caseFormat($dn['notes'])) ?></p><?php endif; ?>
                </div>
            </div>
            <?php endif; ?>
        </div>

        <div class="col-lg-4">
            <div class="card border-0 shadow-sm mb-3">
                <div class="card-header bg-primary text-white py-2"><i class="bi bi-building me-1"></i> <?= t('Supplier') ?></div>
                <div class="card-body">
                    <h6 class="fw-bold mb-1"><?= caseFormat($dn['supplier_name']) ?></h6>
                    <?php if (!empty($dn['company_name'])): ?><p class="text-muted small mb-2"><?= caseFormat($dn['company_name']) ?></p><?php endif; ?>
                    <?php if (!empty($dn['s_email'])): ?><div class="small"><i class="bi bi-envelope text-muted me-1"></i><?= caseFormat($dn['s_email']) ?></div><?php endif; ?>
                    <?php if (!empty($dn['s_phone'])): ?><div class="small"><i class="bi bi-telephone text-muted me-1"></i><?= caseFormat($dn['s_phone']) ?></div><?php endif; ?>
                    <hr>
                    <div class="small"><strong><?= t('Origin:') ?></strong>
                        <?php if (!empty($dn['purchase_return_id'])): ?>
                            <a href="<?= getUrl('purchase_return_view') ?>?id=<?= (int)$dn['purchase_return_id'] ?>" class="text-decoration-none"><?= caseFormat($dn['return_number'] ?: ('Return #' . $dn['purchase_return_id'])) ?></a>
                        <?php elseif (!empty($dn['purchase_order_id'])): ?>
                            <?= t('PO #') ?><?= (int)$dn['purchase_order_id'] ?>
                        <?php else: ?>
                            <span class="text-muted"><?= t('Standalone') ?></span>
                        <?php endif; ?>
                    </div>
                    <?php if (!empty($dn['warehouse_name'])): ?>
                    <div class="small mt-1"><strong><?= t('Returned From:') ?></strong> <i class="bi bi-house-gear text-muted me-1"></i><?= caseFormat($dn['warehouse_name']) ?></div>
                    <?php endif; ?>
                </div>
            </div>

            <?php if (!empty($attachments)): ?>
            <div class="card border-0 shadow-sm mb-3 d-print-none">
                <div class="card-header bg-white py-2 fw-bold"><i class="bi bi-paperclip text-primary me-1"></i> <?= t('Attachments & Documents') ?></div>
                <div class="card-body p-0">
                    <div class="list-group list-group-flush">
                        <?php foreach ($attachments as $att):
                            $ext = strtolower(pathinfo($att['file_path'], PATHINFO_EXTENSION));
                            $icon = 'bi-file-earmark-text'; $icol = 'text-primary';
                            if (in_array($ext, ['jpg','jpeg','png','gif'])) { $icon = 'bi-file-earmark-image'; $icol = 'text-success'; }
                            if ($ext === 'pdf') { $icon = 'bi-file-earmark-pdf'; $icol = 'text-danger'; }
                            $file_url = '../../../../' . $att['file_path'];
                        ?>
                        <div class="list-group-item d-flex align-items-center justify-content-between py-2">
                            <div class="d-flex align-items-center text-truncate me-2">
                                <i class="bi <?= $icon ?> fs-5 <?= $icol ?> me-2"></i>
                                <span class="fw-semibold text-truncate"><?= caseFormat($att['file_name']) ?></span>
                                <span class="text-muted small ms-2">(<?= strtoupper($ext) ?>)</span>
                            </div>
                            <a href="<?= htmlspecialchars($file_url) ?>" target="_blank" class="btn btn-sm btn-outline-primary"><i class="bi bi-file-earmark-arrow-down"></i></a>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <div class="card border-0 shadow-sm mb-3">
                <div class="card-header bg-white py-2 fw-bold"><i class="bi bi-shield-check text-primary me-1"></i> <?= t('Approval Trail') ?></div>
                <div class="card-body small">
                    <div class="d-flex justify-content-between mb-2"><span class="text-muted"><?= t('Created') ?></span><span><?= caseFormat($dn['created_by_name'] ?: '—') ?><?= $dn['created_at'] ? ' · ' . date('d M', strtotime($dn['created_at'])) : '' ?></span></div>
                    <div class="d-flex justify-content-between mb-2"><span class="text-muted"><?= t('Reviewed') ?></span><span><?= $dn['reviewed_by'] ? caseFormat($dn['reviewer_name']) . ($dn['reviewed_at'] ? ' · ' . date('d M', strtotime($dn['reviewed_at'])) : '') : '<span class="text-muted">' . t('Pending') . '</span>' ?></span></div>
                    <div class="d-flex justify-content-between mb-2"><span class="text-muted"><?= t('Approved') ?></span><span><?= $dn['approved_by'] ? caseFormat($dn['approver_name']) . ($dn['approved_at'] ? ' · ' . date('d M', strtotime($dn['approved_at'])) : '') : '<span class="text-muted">' . t('Pending') . '</span>' ?></span></div>
                    <div class="d-flex justify-content-between"><span class="text-muted"><?= t('Refund In') ?></span><span><?php if ($status === 'paid'): ?><?= caseFormat($dn['received_into_name'] ?: t('Received')) ?><?= $dn['paid_at'] ? ' · ' . date('d M', strtotime($dn['paid_at'])) : '' ?><?php else: ?><span class="text-muted">—</span><?php endif; ?></span></div>
                </div>
            </div>

            <?php if ($status === 'paid'): ?>
            <div class="alert" style="background:#052c65;color:#fff;border:0;">
                <i class="bi bi-check-circle me-1"></i> <?= t('Refund of') ?> <strong><?= htmlspecialchars(bmsCompanyCurrency()) ?> <?= number_format($dn['grand_total'], 2) ?></strong> <?= t('received into') ?> <strong><?= caseFormat($dn['received_into_name'] ?: 'account') ?></strong>.
                <?php if (!empty($dn['payment_reference'])): ?><div class="small mt-1"><?= t('Ref:') ?> <?= caseFormat($dn['payment_reference']) ?></div><?php endif; ?>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php if ($status === 'approved' && $can_approve): ?>
<div class="modal fade" id="payModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title"><i class="bi bi-cash-coin me-1"></i> <?= t('Record Refund Received') ?></h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <form id="payForm">
                <div class="modal-body">
                    <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                    <input type="hidden" name="debit_note_id" value="<?= $id ?>">
                    <p class="mb-3"><?= t('Record') ?> <strong class="text-primary"><?= htmlspecialchars(bmsCompanyCurrency()) ?> <?= number_format($dn['grand_total'], 2) ?></strong> <?= t('received from') ?> <strong><?= caseFormat($dn['supplier_name']) ?></strong>.</p>
                    <div class="mb-3">
                        <label class="form-label"><?= t('Received Into') ?> <span class="text-danger">*</span></label>
                        <select class="form-select" name="received_into_account_id" id="pay_account" required style="width:100%">
                            <option value="">-- <?= t('Select cash/bank account') ?> --</option>
                            <?= paidFromSelectOptions($pdo) ?>
                        </select>
                    </div>
                    <div class="mb-2">
                        <label class="form-label"><?= t('Payment Reference') ?> <small class="text-muted"><?= t('(optional)') ?></small></label>
                        <input type="text" class="form-control" name="payment_reference" placeholder="<?= htmlspecialchars(t('Cheque / transfer ref...')) ?>">
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= t('Cancel') ?></button>
                    <button type="submit" class="btn btn-primary"><i class="bi bi-check-circle me-1"></i> <?= t('Record & Mark Paid') ?></button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>

<script>
const DN_ID = <?= $id ?>;
function dnPost(url, okTitle){
    Swal.fire({ title:<?= tj('Processing...') ?>, allowOutsideClick:false, didOpen:()=>Swal.showLoading() });
    $.post(url, { debit_note_id: DN_ID, _csrf:(typeof CSRF_TOKEN!=='undefined'?CSRF_TOKEN:'') }, function(res){
        if(res.success){ Swal.fire({icon:'success',title:okTitle,text:(res.sig_warning||res.message),showConfirmButton:true}).then(()=>location.reload()); }
        else { Swal.fire({icon:'error',title:<?= tj('Error') ?>,text:res.message}); }
    }, 'json').fail(function(xhr){ let msg='Server error.'; try{ const r=JSON.parse(xhr.responseText); if(r&&r.message) msg=r.message; }catch(e){} Swal.fire({icon:'error',title:<?= tj('Error') ?>,text:msg}); });
}
function dnReview(){ Swal.fire({title:<?= tj('Send for Review?') ?>,text:<?= tj('Marks the note reviewed and captures your e-signature.') ?>,icon:'question',showCancelButton:true,confirmButtonColor:'#0d6efd',confirmButtonText:<?= tj('Yes, send') ?>}).then(r=>{ if(r.isConfirmed) dnPost('<?= buildUrl('api/purchase/review_debit_note.php') ?>','Reviewed'); }); }
function dnApprove(){ Swal.fire({title:<?= tj('Approve Debit Note?') ?>,text:<?= tj('Captures your e-signature as approver.') ?>,icon:'question',showCancelButton:true,confirmButtonColor:'#0d6efd',confirmButtonText:<?= tj('Yes, approve') ?>}).then(r=>{ if(r.isConfirmed) dnPost('<?= buildUrl('api/purchase/approve_debit_note.php') ?>','Approved'); }); }
function dnReversePayment(){
    Swal.fire({title:<?= tj('Reverse this settlement?') ?>,text:<?= tj('Posts a reversing ledger entry and returns the note to Approved so it can be re-settled.') ?>,icon:'warning',showCancelButton:true,confirmButtonColor:'#dc3545',confirmButtonText:<?= tj('Yes, reverse') ?>})
        .then(r=>{
            if(!r.isConfirmed) return;
            $.post('<?= buildUrl('api/purchase/reverse_debit_note_payment.php') ?>', { debit_note_id: <?= (int)$id ?>, _csrf: CSRF_TOKEN }, function(res){
                if(res.success){ Swal.fire({icon:'success',title:<?= tj('Reversed!') ?>,text:res.message}).then(()=>location.reload()); }
                else { Swal.fire({icon:'error',title:<?= tj('Error') ?>,text:res.message}); }
            }, 'json').fail(function(){ Swal.fire({icon:'error',title:<?= tj('Error') ?>,text:<?= tj('Server error.') ?>}); });
        });
}

$(document).ready(function(){
    $('#payModal').on('shown.bs.modal', function(){
        if(!$('#pay_account').hasClass('select2-hidden-accessible')){
            $('#pay_account').select2({ theme:'bootstrap-5', dropdownParent:$('#payModal'), placeholder:<?= tj('Select cash/bank account') ?>, allowClear:true, width:'100%' });
        }
    });
    $('#payForm').on('submit', function(e){
        e.preventDefault();
        if(!$('#pay_account').val()){ Swal.fire({icon:'error',title:<?= tj('Account required') ?>,text:<?= tj('Choose the Received Into account.') ?>}); return; }
        const btn=$(this).find('[type="submit"]'); const orig=btn.html();
        btn.prop('disabled',true).html('<span class="spinner-border spinner-border-sm me-1"></span> '+<?= tj('Recording...') ?>+'');
        $.ajax({ url:'<?= buildUrl('api/purchase/pay_debit_note.php') ?>', type:'POST', dataType:'json', data:$(this).serialize(),
            success:function(res){
                if(res.success){ bootstrap.Modal.getInstance(document.getElementById('payModal')).hide();
                    Swal.fire({icon:'success',title:<?= tj('Refund recorded!') ?>,text:res.message,showConfirmButton:true}).then(()=>location.reload()); }
                else { Swal.fire({icon:'error',title:<?= tj('Error') ?>,text:res.message}); }
            },
            error:function(){ Swal.fire({icon:'error',title:<?= tj('Error') ?>,text:<?= tj('Server error.') ?>}); },
            complete:function(){ btn.prop('disabled',false).html(orig); }
        });
    });
});
</script>

<?php includeFooter(); ?>
