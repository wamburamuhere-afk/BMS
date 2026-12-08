<?php
// app/constant/accounts/revenue.php
// Standalone Revenue / Other Income — record non-sales income (interest, grants,
// asset disposal, misc) through pending → reviewed → approved → posted. Money is
// received only at Posted (api/account/update_revenue_status.php → postInflow +
// bank-register deposit). Standards: .claude/ui-constants.md, .claude/security.md.
ob_start();
require_once __DIR__ . '/../../../roots.php';
require_once __DIR__ . '/../../../core/payment_source.php';   // cashBankAccounts()
require_once __DIR__ . '/../../../core/project_scope.php';
includeHeader();
global $pdo;

autoEnforcePermission('revenue');

logActivity($pdo, $_SESSION['user_id'], 'View revenue', 'User viewed the revenue management list');

$can_create  = canCreate('revenue');
$can_edit    = canEdit('revenue');
$can_review  = canReview('revenue');
$can_approve = canApprove('revenue');

$currency        = get_setting('currency', 'TZS');
// $enable_projects reflects BOTH the superadmin's platform grant AND the
// tenant's own "Enable Projects Module" setting; see projectsModuleActive()
// (core/project_scope.php).
$enable_projects = projectsModuleActive() ? 1 : 0;

$cash_accounts   = cashBankAccounts($pdo);
$income_accounts = incomeAccounts($pdo);   // canonical: active accounts where category = revenue

// Flatten the revenue category tree (parent › child) for the picker.
$catRows = $pdo->query("SELECT id, parent_id, name FROM revenue_categories WHERE status='active' ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
$catFlat = [];
$flatten = function ($parentId, $depth) use (&$flatten, $catRows, &$catFlat) {
    foreach ($catRows as $c) {
        $p = ($c['parent_id'] === null || $c['parent_id'] === '') ? null : (int)$c['parent_id'];
        if ($p === $parentId) {
            $catFlat[] = ['id' => (int)$c['id'], 'label' => str_repeat('— ', $depth) . $c['name']];
            $flatten((int)$c['id'], $depth + 1);
        }
    }
};
$flatten(null, 0);

$projects = [];
if ($enable_projects == '1') {
    $projects = $pdo->query("SELECT project_id, project_name FROM projects
                              WHERE (status != 'archived' OR status IS NULL) " . scopeFilterSql('project', 'projects') . "
                              ORDER BY project_name ASC")->fetchAll(PDO::FETCH_ASSOC);
}

// Revenue list — project-scoped (§23).
$scope = scopeFilterSqlNullable('project', 'r');
$revenues = $pdo->query("
    SELECT r.*, rc.name AS category_name, ia.account_name AS income_name, ba.account_name AS bank_name
      FROM revenues r
      LEFT JOIN revenue_categories rc ON r.category_id       = rc.id
      LEFT JOIN accounts ia           ON r.income_account_id = ia.account_id
      LEFT JOIN accounts ba           ON r.bank_account_id   = ba.account_id
     WHERE 1=1 $scope
     ORDER BY r.revenue_date DESC, r.revenue_id DESC
")->fetchAll(PDO::FETCH_ASSOC);

$stat_total = count($revenues);
$stat_pending = 0; $stat_approved = 0; $stat_amount = 0.0;
foreach ($revenues as $r) {
    if (in_array($r['status'], ['pending','reviewed'], true)) $stat_pending++;
    if (in_array($r['status'], ['approved','posted'], true)) { $stat_approved++; $stat_amount += (float)$r['amount']; }
}

function rev_badge(string $s): string {
    // 'posted' is treated identically to 'approved' (legacy records).
    if ($s === 'posted') $s = 'approved';
    $map = ['pending'=>['#e9ecef','#495057'],'reviewed'=>['#bfdbfe','#1e3a8a'],'approved'=>['#0d6efd','#fff'],'rejected'=>['#dc3545','#fff']];
    [$bg,$fg] = $map[$s] ?? ['#e9ecef','#495057'];
    return '<span class="badge-status" style="background:'.$bg.';color:'.$fg.';">'.strtoupper($s).'</span>';
}
?>

<div class="container-fluid mt-4" style="background:#fff;">
    <nav aria-label="breadcrumb" class="mb-3">
        <ol class="breadcrumb mb-0">
            <li class="breadcrumb-item"><a href="<?= getUrl('dashboard') ?>" class="text-decoration-none"><?= t('Dashboard') ?></a></li>
            <li class="breadcrumb-item active"><?= t('Revenue') ?></li>
        </ol>
    </nav>

    <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2" style="position:sticky;top:0;z-index:1020;background:#fff;padding:8px 0;">
        <div>
            <h4 class="mb-0 fw-bold"><i class="bi bi-cash-coin text-primary me-2"></i><?= t('Revenue & Other Income') ?></h4>
            <p class="text-muted small mb-0"><?= t('Record non-sales income. GL, bank statement and P&L update automatically on approval.') ?></p>
        </div>
        <div class="d-flex gap-2 align-items-center">
            <a href="<?= getUrl('revenue_categories') ?>" class="btn btn-primary"><i class="bi bi-diagram-3-fill me-1"></i> <?= t('Categories') ?></a>
            <?php if ($can_create): ?>
            <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#addRevenueModal"><i class="bi bi-plus-circle me-1"></i> <?= t('New Revenue') ?></button>
            <?php endif; ?>
        </div>
    </div>

    <div class="row g-3 mb-4">
        <div class="col-6 col-md-3"><div class="card border-0 shadow-sm text-center p-3" style="background:#e7f0ff;border:1px solid #b6ccfe;"><div class="fs-4 fw-bold text-primary"><?= $stat_total ?></div><div class="small text-muted"><?= t('Total Records') ?></div></div></div>
        <div class="col-6 col-md-3"><div class="card border-0 shadow-sm text-center p-3" style="background:#e7f0ff;border:1px solid #b6ccfe;"><div class="fs-4 fw-bold text-warning"><?= $stat_pending ?></div><div class="small text-muted"><?= t('In Workflow') ?></div></div></div>
        <div class="col-6 col-md-3"><div class="card border-0 shadow-sm text-center p-3" style="background:#e7f0ff;border:1px solid #b6ccfe;"><div class="fs-4 fw-bold" style="color:#0d6efd"><?= $stat_approved ?></div><div class="small text-muted"><?= t('Approved') ?></div></div></div>
        <div class="col-6 col-md-3"><div class="card border-0 shadow-sm text-center p-3" style="background:#e7f0ff;border:1px solid #b6ccfe;"><div class="fs-5 fw-bold text-primary"><?= htmlspecialchars($currency) ?> <?= number_format($stat_amount, 2) ?></div><div class="small text-muted"><?= t('Approved Income') ?></div></div></div>
    </div>

    <div class="d-none d-md-flex justify-content-end mb-2" id="viewToggle">
        <div class="btn-group">
            <button class="btn btn-sm active" id="btnTableView" title="<?= htmlspecialchars(t('Table view')) ?>" style="background:#0d6efd;color:#fff;border:1px solid #0d6efd;"><i class="bi bi-table"></i></button>
            <button class="btn btn-sm" id="btnCardView" title="<?= htmlspecialchars(t('Card view')) ?>" style="background:#fff;color:#0d6efd;border:1px solid #0d6efd;"><i class="bi bi-grid-3x3-gap"></i></button>
        </div>
    </div>

    <div id="tableView">
        <div class="card border-0 shadow-sm">
            <div class="table-responsive">
                <table id="revenueTable" class="table table-hover align-middle w-100 mb-0">
                    <thead class="table-light">
                        <tr>
                            <th class="ps-3"><?= t('S/NO') ?></th>
                            <th><?= t('Revenue #') ?></th>
                            <th><?= t('Date') ?></th>
                            <th><?= t('Category') ?></th>
                            <th><?= t('Income Account') ?></th>
                            <th><?= t('Received Into') ?></th>
                            <th class="text-end"><?= t('Amount') ?></th>
                            <th class="text-center"><?= t('Status') ?></th>
                            <th class="text-end pe-3"><?= t('Actions') ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($revenues as $i => $r): $s = $r['status']; ?>
                        <tr data-id="<?= (int)$r['revenue_id'] ?>" data-status="<?= htmlspecialchars($s) ?>" data-rev="<?= htmlspecialchars(json_encode($r), ENT_QUOTES) ?>">
                            <td class="ps-3"><?= $i + 1 ?></td>
                            <td class="fw-semibold"><?= safe_output($r['revenue_number']) ?></td>
                            <td><?= htmlspecialchars(date('d M Y', strtotime($r['revenue_date']))) ?></td>
                            <td><?= safe_output($r['category_name'] ?? '—', '—') ?></td>
                            <td><?= safe_output($r['income_name'] ?? '—', '—') ?></td>
                            <td><?= safe_output($r['bank_name'] ?? '—', '—') ?></td>
                            <td class="text-end"><?= number_format((float)$r['amount'], 2) ?></td>
                            <td class="text-center"><?= rev_badge($s) ?></td>
                            <td class="text-end pe-3">
                                <div class="dropdown d-flex justify-content-end">
                                    <button class="btn btn-sm btn-outline-primary dropdown-toggle shadow-sm px-2" type="button" data-bs-toggle="dropdown" aria-expanded="false"><i class="bi bi-gear-fill me-1"></i></button>
                                    <ul class="dropdown-menu dropdown-menu-end shadow border-0 p-2">
                                        <li><button class="dropdown-item py-2 rounded" onclick='viewRevenue(<?= htmlspecialchars(json_encode($r), ENT_QUOTES) ?>)'><i class="bi bi-eye text-primary me-2"></i> <?= t('View') ?></button></li>
                                        <?php if ($s === 'pending' && $can_review): ?>
                                        <li><button class="dropdown-item py-2 rounded" onclick="changeStatus(<?= (int)$r['revenue_id'] ?>,'reviewed')"><i class="bi bi-check2 text-primary me-2"></i> <?= t('Mark Reviewed') ?></button></li>
                                        <?php endif; ?>
                                        <?php if ($s === 'reviewed' && $can_approve): ?>
                                        <li><button class="dropdown-item py-2 rounded" onclick="changeStatus(<?= (int)$r['revenue_id'] ?>,'approved')"><i class="bi bi-check2-all text-primary me-2"></i> <?= t('Approve') ?></button></li>
                                        <?php endif; ?>
                                        <?php if (in_array($s, ['pending','reviewed'], true) && $can_edit): ?>
                                        <li><hr class="dropdown-divider"></li>
                                        <li><button class="dropdown-item py-2 rounded text-danger" onclick="changeStatus(<?= (int)$r['revenue_id'] ?>,'rejected')"><i class="bi bi-slash-circle text-danger me-2"></i> <?= t('Reject') ?></button></li>
                                        <?php elseif (in_array($s, ['approved','posted'], true) && $can_edit): ?>
                                        <li><hr class="dropdown-divider"></li>
                                        <li><button class="dropdown-item py-2 rounded text-danger" onclick="changeStatus(<?= (int)$r['revenue_id'] ?>,'rejected')"><i class="bi bi-x-octagon text-danger me-2"></i> <?= t('Void') ?></button></li>
                                        <?php endif; ?>
                                    </ul>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    <div id="cardView" class="row g-2 d-none"></div>
</div>

<?php if ($can_create): ?>
<div class="modal fade" id="addRevenueModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <div class="modal-content border-0 shadow">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title"><i class="bi bi-cash-coin me-1"></i> <?= t('New Revenue / Other Income') ?></h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <form id="addRevenueForm" autocomplete="off">
                <div class="modal-body">
                    <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label small fw-bold"><?= t('Revenue Date') ?> <span class="text-danger">*</span></label>
                            <input type="date" class="form-control" name="revenue_date" value="<?= date('Y-m-d') ?>" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-bold"><?= t('Category') ?></label>
                            <select class="form-select select2-static" name="category_id">
                                <option value="">— <?= t('Select category (optional)') ?> —</option>
                                <?php foreach ($catFlat as $c): ?>
                                    <option value="<?= $c['id'] ?>"><?= safe_output($c['label']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-bold"><?= t('Income Account') ?> <span class="text-danger">*</span></label>
                            <select class="form-select select2-static" name="income_account_id" required>
                                <option value=""><?= t('Select income account…') ?></option>
                                <?php foreach ($income_accounts as $a): ?>
                                    <option value="<?= (int)$a['account_id'] ?>"><?= htmlspecialchars(($a['account_code'] ? $a['account_code'] . ' — ' : '') . $a['account_name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <div class="form-text text-muted"><?= t('The income (revenue) account credited when posted.') ?></div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-bold"><?= t('Received Into') ?> <span class="text-danger">*</span></label>
                            <select class="form-select select2-static" name="bank_account_id" required>
                                <option value=""><?= t('Select cash/bank account…') ?></option>
                                <?php foreach ($cash_accounts as $a): ?>
                                    <option value="<?= (int)$a['account_id'] ?>"><?= htmlspecialchars((!empty($a['account_code']) ? $a['account_code'] . ' — ' : '') . $a['account_name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-bold"><?= t('Amount') ?> <span class="text-danger">*</span></label>
                            <input type="number" class="form-control" name="amount" step="0.01" min="0" required placeholder="0.00">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-bold"><?= t('Payer / Source') ?></label>
                            <input type="text" class="form-control" name="payer_name" placeholder="<?= htmlspecialchars(t('Who paid (optional)')) ?>">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-bold"><?= t('Reference') ?></label>
                            <input type="text" class="form-control" name="reference_number" placeholder="<?= htmlspecialchars(t('Optional bank/receipt ref')) ?>">
                        </div>
                        <?php if ($enable_projects == '1'): ?>
                        <div class="col-md-6">
                            <label class="form-label small fw-bold"><?= t('Project') ?></label>
                            <select class="form-select select2-static" name="project_id">
                                <option value=""><?= t('Company-wide (no project)') ?></option>
                                <?php foreach ($projects as $p): ?>
                                    <option value="<?= (int)$p['project_id'] ?>"><?= safe_output($p['project_name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <?php endif; ?>
                        <div class="col-12">
                            <label class="form-label small fw-bold"><?= t('Description') ?></label>
                            <textarea class="form-control" name="description" rows="2" placeholder="<?= htmlspecialchars(t('What is this income for…')) ?>"></textarea>
                        </div>
                    </div>
                </div>
                <div class="modal-footer bg-light border-0">
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal"><?= t('Cancel') ?></button>
                    <button type="submit" class="btn btn-primary btn-sm px-4"><i class="bi bi-check-circle me-1"></i> <?= t('Create Revenue') ?></button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>

<link rel="stylesheet" href="/assets/css/dataTables.bootstrap5.min.css">
<script src="/assets/js/jquery.dataTables.min.js"></script>
<script src="/assets/js/dataTables.bootstrap5.min.js"></script>

<style>
    .badge-status { font-size: .68rem; padding: .35em .6em; border-radius: 6px; }
    #revenueTable thead th { font-size: .72rem; text-transform: uppercase; color: #6c757d; letter-spacing: .3px; }
</style>

<script>
// Permission flags — script level, because renderCards() (outside the ready handler) uses them too.
const CAN_REVIEW  = <?= json_encode($can_review) ?>;
const CAN_APPROVE = <?= json_encode($can_approve) ?>;
const CAN_EDIT    = <?= json_encode($can_edit) ?>;

$(function () {
    const POST_URL   = '<?= buildUrl('api/account/add_revenue.php') ?>';
    const STATUS_URL = '<?= buildUrl('api/account/update_revenue_status.php') ?>';
    const CSRF       = '<?= csrf_token() ?>';
    const CURRENCY   = '<?= htmlspecialchars($currency, ENT_QUOTES) ?>';
    const fmt = n => CURRENCY + ' ' + Number(n || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const esc = s => $('<div>').text(s == null ? '' : s).html();

    if (!$.fn.DataTable.isDataTable('#revenueTable')) {
        $('#revenueTable').DataTable({
            responsive: false, scrollX: true, pageLength: 25, order: [[2, 'desc']], dom: 'rtipB',
            buttons: [{ extend: 'excelHtml5', className: 'd-none', exportOptions: { columns: ':not(:last-child)' } }],
            columnDefs: [{ targets: [6], className: 'text-end' }, { targets: [7, 8], orderable: false }],
            drawCallback: function () { renderCards(); },
            language: { emptyTable: <?= tj('No revenue records yet.') ?>, zeroRecords: <?= tj('No matching records.') ?> }
        });
    }

    $('#addRevenueModal').on('shown.bs.modal', function () {
        $(this).find('.select2-static').each(function () {
            if (!$(this).hasClass('select2-hidden-accessible')) {
                $(this).select2({ theme: 'bootstrap-5', dropdownParent: $('#addRevenueModal'), placeholder: <?= tj('Select...') ?>, allowClear: true, width: '100%' });
            }
        });
    });

    let viewMode = 'table';

    function applyView() {
        if (window.innerWidth < 768) {
            $('#tableView').addClass('d-none'); $('#cardView').removeClass('d-none');
            $('#viewToggle').addClass('d-none');
        } else {
            $('#viewToggle').removeClass('d-none');
            if (viewMode === 'card') {
                $('#tableView').addClass('d-none'); $('#cardView').removeClass('d-none');
                $('#btnTableView').removeClass('active'); $('#btnCardView').addClass('active');
            } else {
                $('#tableView').removeClass('d-none'); $('#cardView').addClass('d-none');
                $('#btnTableView').addClass('active'); $('#btnCardView').removeClass('active');
            }
        }
    }

    function setToggleColors(mode) {
        if (mode === 'table') {
            $('#btnTableView').css({ background: '#0d6efd', color: '#fff', 'border-color': '#0d6efd' });
            $('#btnCardView').css({ background: '#fff', color: '#0d6efd', 'border-color': '#0d6efd' });
        } else {
            $('#btnTableView').css({ background: '#fff', color: '#0d6efd', 'border-color': '#0d6efd' });
            $('#btnCardView').css({ background: '#0d6efd', color: '#fff', 'border-color': '#0d6efd' });
        }
    }

    $('#btnTableView').on('click', function () { viewMode = 'table'; setToggleColors('table'); applyView(); });
    $('#btnCardView').on('click', function () { viewMode = 'card'; setToggleColors('card'); applyView(); });

    applyView(); $(window).on('resize', applyView);

    $('#addRevenueForm').on('submit', function (e) {
        e.preventDefault();
        const btn = $(this).find('[type="submit"]'); const orig = btn.html();
        btn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm me-1"></span> '+<?= tj('Saving...') ?>+'');
        $.ajax({
            url: POST_URL, type: 'POST', data: new FormData(this), contentType: false, processData: false, dataType: 'json',
            success: function (res) {
                if (res.success) {
                    bootstrap.Modal.getInstance(document.getElementById('addRevenueModal')).hide();
                    Swal.fire({ icon: 'success', title: <?= tj('Created!') ?>, text: res.message, timer: 1800, showConfirmButton: false }).then(() => location.reload());
                } else { Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: res.message || <?= tj('Could not create the revenue.') ?> }); }
            },
            error: function () { Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: <?= tj('Server error.') ?> }); },
            complete: function () { btn.prop('disabled', false).html(orig); }
        });
    });

    window.changeStatus = function (id, status) {
        const verbs = { reviewed: 'mark this revenue reviewed', approved: 'approve this revenue (GL will be posted automatically)', rejected: 'reject / void this revenue' };
        Swal.fire({
            title: <?= tj('Are you sure?') ?>, text: <?= tj('You are about to ') ?> + (verbs[status] || status) + '.',
            icon: status === 'rejected' ? 'warning' : 'question', showCancelButton: true,
            confirmButtonColor: status === 'rejected' ? '#dc3545' : '#0d6efd', confirmButtonText: <?= tj('Yes, proceed') ?>
        }).then(r => {
            if (!r.isConfirmed) return;
            Swal.fire({ title: <?= tj('Processing...') ?>, allowOutsideClick: false, didOpen: () => Swal.showLoading() });
            $.ajax({
                url: STATUS_URL, type: 'POST', dataType: 'json', data: { id: id, status: status, _csrf: CSRF },
                success: function (res) {
                    if (res.success) {
                        Swal.fire({ icon: 'success', title: <?= tj('Done!') ?>, text: res.message + (res.sig_warning ? '\n\n' + res.sig_warning : ''), timer: 2200, showConfirmButton: false }).then(() => location.reload());
                    } else { Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: res.message }); }
                },
                error: function () { Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: <?= tj('Server error.') ?> }); }
            });
        });
    };

    window.viewRevenue = function (r) {
        const rows = [
            ['Revenue #', r.revenue_number], ['Date', r.revenue_date],
            ['Category', r.category_name || '—'], ['Income Account', r.income_name || '—'],
            ['Received Into', r.bank_name || '—'], ['Amount', fmt(r.amount)],
            ['Payer', r.payer_name || '—'], ['Reference', r.reference_number || '—'],
            ['Status', (r.status || '').toUpperCase()], ['Description', r.description || '—'],
        ];
        let html = '<table class="table table-sm mb-0 text-start">';
        rows.forEach(x => html += `<tr><th class="text-muted small" style="width:35%">${x[0]}</th><td>${esc(x[1])}</td></tr>`);
        html += '</table>';
        Swal.fire({ title: <?= tj('Revenue ') ?> + esc(r.revenue_number), html: html, confirmButtonColor: '#0d6efd', width: 560 });
    };

    renderCards();
    if (typeof logReportAction === 'function') logReportAction('Viewed Revenue', 'Opened revenue page');
});

function renderCards() {
    const $cv = $('#cardView');
    const trs = $('#revenueTable tbody tr');
    if (!trs.length || (trs.length === 1 && $(trs[0]).find('td').length === 1)) {
        $cv.html('<div class="col-12 text-center py-5 text-muted">'+<?= tj('No revenue records') ?>+'</div>'); return;
    }
    let html = '';
    trs.each(function () {
        const td  = $(this).find('td');
        if (td.length < 9) return;
        const id     = parseInt($(this).data('id'));
        const status = $(this).data('status');
        const rev    = $(this).data('rev');

        const btnStyle = 'flex:1;padding:3px 4px;font-size:0.75rem;';
        let btns = '';
        btns += `<button class="btn btn-sm btn-outline-primary" style="${btnStyle}" title="${<?= tj('View') ?>.replace(/"/g,'&quot;')}" onclick='viewRevenue(${JSON.stringify(rev)})'><i class="bi bi-eye"></i></button>`;
        if (status === 'pending'  && CAN_REVIEW)  btns += `<button class="btn btn-sm btn-outline-primary" style="${btnStyle}" title="${<?= tj('Mark Reviewed') ?>.replace(/"/g,'&quot;')}" onclick="changeStatus(${id},'reviewed')"><i class="bi bi-check2"></i></button>`;
        if (status === 'reviewed' && CAN_APPROVE) btns += `<button class="btn btn-sm btn-outline-primary" style="${btnStyle}" title="${<?= tj('Approve') ?>.replace(/"/g,'&quot;')}" onclick="changeStatus(${id},'approved')"><i class="bi bi-check2-all"></i></button>`;
        if (['pending','reviewed'].includes(status) && CAN_EDIT) btns += `<button class="btn btn-sm btn-outline-danger" style="${btnStyle}" title="${<?= tj('Reject') ?>.replace(/"/g,'&quot;')}" onclick="changeStatus(${id},'rejected')"><i class="bi bi-slash-circle"></i></button>`;
        if (['approved','posted'].includes(status) && CAN_EDIT) btns += `<button class="btn btn-sm btn-outline-danger" style="${btnStyle}" title="${<?= tj('Void') ?>.replace(/"/g,'&quot;')}" onclick="changeStatus(${id},'rejected')"><i class="bi bi-x-octagon"></i></button>`;

        html += `<div class="col-12">
            <div class="card border-0 shadow-sm">
                <div class="card-body p-3">
                    <div class="d-flex justify-content-between align-items-start mb-1">
                        <span class="fw-bold">${td.eq(1).text()}</span>
                        ${td.eq(7).html()}
                    </div>
                    <div class="small text-muted">${td.eq(2).text()} &middot; ${td.eq(3).text()}</div>
                    <div class="small text-muted mt-1">${<?= tj('Into:') ?>} ${td.eq(5).text()}</div>
                    <div class="small fw-semibold text-primary mt-1">${<?= tj('Amount:') ?>} ${td.eq(6).text()}</div>
                </div>
                <div class="card-footer bg-white border-top p-0">
                    <div style="display:flex;flex-wrap:nowrap;gap:4px;padding:6px;">${btns}</div>
                </div>
            </div>
        </div>`;
    });
    $cv.html(html);
}
</script>

<?php includeFooter(); ob_end_flush(); ?>
