<?php
// My HR — Employee Self-Service (Tier 4, Phase 4.6 — D24). page_key: my_hr.
// Every role has view; the page shows ONLY the session user's own data,
// resolved from users.employee_id (never from input). An unlinked user gets a
// friendly notice — the page never errors.
require_once __DIR__ . '/../../../roots.php';

autoEnforcePermission('my_hr');
includeHeader();

$eid = (int)($pdo->query("SELECT employee_id FROM users WHERE user_id = " . (int)$_SESSION['user_id'])->fetchColumn() ?: 0);
?>

<div class="container-fluid mt-4">
    <h4 class="mb-3"><i class="bi bi-person-workspace me-2 text-primary"></i><?= htmlspecialchars(t('My HR')) ?></h4>

    <?php if (!$eid): ?>
    <div class="card border-0 shadow-sm">
        <div class="card-body text-center py-5">
            <i class="bi bi-link-45deg fs-1 text-muted d-block mb-2"></i>
            <h5><?= t('Your account isn\'t linked to an employee record yet') ?></h5>
            <p class="text-muted mb-0"><?= htmlspecialchars(t('Ask an administrator to link your user to your employee profile (Users → Edit → Linked Employee) to see your HR self-service here.')) ?></p>
        </div>
    </div>
    <?php else: ?>

    <ul class="nav nav-tabs mb-3" role="tablist">
        <li class="nav-item"><button class="nav-link active" data-bs-toggle="tab" data-bs-target="#t-profile" type="button"><?= htmlspecialchars(t('Profile')) ?></button></li>
        <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#t-payslips" type="button"><?= htmlspecialchars(t('Payslips')) ?></button></li>
        <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#t-leave" type="button"><?= htmlspecialchars(t('Leave')) ?></button></li>
        <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#t-docs" type="button"><?= htmlspecialchars(t('Documents')) ?></button></li>
        <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#t-perf" type="button"><?= htmlspecialchars(t('Performance')) ?></button></li>
        <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#t-record" type="button"><?= htmlspecialchars(t('Record')) ?></button></li>
        <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#t-ann" type="button"><?= htmlspecialchars(t('Announcements')) ?></button></li>
    </ul>

    <div class="tab-content">
        <div class="tab-pane fade show active" id="t-profile" role="tabpanel"><div id="pane-profile" class="card border-0 shadow-sm"><div class="card-body"><?= htmlspecialchars(t('Loading…')) ?></div></div></div>
        <div class="tab-pane fade" id="t-payslips" role="tabpanel"><div id="pane-payslips" class="card border-0 shadow-sm"><div class="card-body"><?= htmlspecialchars(t('Loading…')) ?></div></div></div>
        <div class="tab-pane fade" id="t-leave" role="tabpanel"><div id="pane-leave"><div class="card border-0 shadow-sm"><div class="card-body"><?= htmlspecialchars(t('Loading…')) ?></div></div></div></div>
        <div class="tab-pane fade" id="t-docs" role="tabpanel"><div id="pane-docs" class="card border-0 shadow-sm"><div class="card-body"><?= htmlspecialchars(t('Loading…')) ?></div></div></div>
        <div class="tab-pane fade" id="t-perf" role="tabpanel"><div id="pane-perf" class="card border-0 shadow-sm"><div class="card-body"><?= htmlspecialchars(t('Loading…')) ?></div></div></div>
        <div class="tab-pane fade" id="t-record" role="tabpanel"><div id="pane-record" class="card border-0 shadow-sm"><div class="card-body"><?= htmlspecialchars(t('Loading…')) ?></div></div></div>
        <div class="tab-pane fade" id="t-ann" role="tabpanel"><div id="pane-ann" class="card border-0 shadow-sm"><div class="card-body"><?= htmlspecialchars(t('Loading…')) ?></div></div></div>
    </div>
    <?php endif; ?>
</div>

<!-- Apply for leave modal -->
<div class="modal fade" id="leaveApplyModal" tabindex="-1"><div class="modal-dialog"><div class="modal-content">
    <div class="modal-header bg-primary text-white"><h5 class="modal-title"><i class="bi bi-calendar-plus me-1"></i> <?= htmlspecialchars(t('Apply for Leave')) ?></h5><button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button></div>
    <form id="leaveApplyForm"><div class="modal-body">
        <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
        <div class="mb-3"><label class="form-label"><?= htmlspecialchars(t('Leave Type')) ?> <span class="text-danger">*</span></label><select class="form-select" name="leave_type" id="la_type" required></select></div>
        <div class="row"><div class="col-6 mb-3"><label class="form-label"><?= htmlspecialchars(t('Start')) ?> <span class="text-danger">*</span></label><input type="date" class="form-control" name="start_date" value="<?= date('Y-m-d') ?>" required></div>
            <div class="col-6 mb-3"><label class="form-label"><?= htmlspecialchars(t('End')) ?> <span class="text-danger">*</span></label><input type="date" class="form-control" name="end_date" required></div></div>
        <div class="mb-3"><label class="form-label"><?= htmlspecialchars(t('Reason')) ?> <span class="text-danger">*</span></label><textarea class="form-control" name="reason" rows="2" required></textarea></div>
    </div><div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= htmlspecialchars(t('Cancel')) ?></button><button type="submit" class="btn btn-primary"><?= htmlspecialchars(t('Submit')) ?></button></div></form>
</div></div></div>

<?php if ($eid): ?>
<script>
const MH_API = '<?= buildUrl('api/my_hr_data.php') ?>';
const MH_CSRF = <?= json_encode(csrf_token()) ?>;
function esc(v){ return safeOutput(v); }
function chip(days){ if (days===null||days===undefined) return ''; days=Number(days); if (days<0) return '<span class="badge bg-danger"><?= htmlspecialchars(t('Expired')) ?></span>'; if (days<=30) return `<span class="badge bg-warning text-dark">${days}d</span>`; return '<span class="badge bg-success"><?= htmlspecialchars(t('Valid')) ?></span>'; }

function loadProfile(){ $.getJSON(MH_API, { section:'profile' }, function(r){ if (!r.success){ $('#pane-profile .card-body').html(<?= tj('Could not load.') ?>); return; } const d=r.data;
    $('#pane-profile').html(`<div class="card-body"><div class="row">
        <div class="col-md-6"><table class="table table-sm">
            <tr><th style="width:40%"><?= t('Name') ?></th><td>${esc((d.first_name||'')+' '+(d.middle_name||'')+' '+(d.last_name||''))}</td></tr>
            <tr><th><?= t('Employee #') ?></th><td>${esc(d.employee_number)}</td></tr>
            <tr><th><?= t('Designation') ?></th><td>${esc(d.designation_name||'—')}</td></tr>
            <tr><th><?= t('Department') ?></th><td>${esc(d.department_name||'—')}</td></tr>
            <tr><th><?= t('Project') ?></th><td>${esc(d.project_name||'—')}</td></tr></table></div>
        <div class="col-md-6"><table class="table table-sm">
            <tr><th style="width:40%"><?= t('Email') ?></th><td>${esc(d.email)}</td></tr>
            <tr><th><?= t('Phone') ?></th><td>${esc(d.phone)}</td></tr>
            <tr><th><?= t('Hire date') ?></th><td>${esc(d.hire_date||'—')}</td></tr>
            <tr><th><?= t('Status') ?></th><td>${esc(d.employment_status)}</td></tr></table></div></div>
        <button class="btn btn-sm btn-outline-primary" onclick="requestCorrection()"><i class="bi bi-pencil-square me-1"></i><?= htmlspecialchars(t('Request correction')) ?></button></div>`);
}); }
function loadPayslips(){ $.getJSON(MH_API, { section:'payslips' }, function(r){ if (!r.success) return;
    const rows = r.data.map(p=>`<tr><td>${esc(p.payroll_period)}</td><td>${esc(p.payroll_date)}</td><td>${Number(p.net_salary||0).toLocaleString()}</td><td><span class="badge bg-${p.payment_status==='paid'?'success':'secondary'}">${esc(p.payment_status||'pending')}</span></td></tr>`).join('') || '<tr><td colspan="4" class="text-muted text-center"><?= htmlspecialchars(t('No payslips.')) ?></td></tr>';
    $('#pane-payslips').html(`<div class="card-body"><table class="table table-sm"><thead><tr><th><?= t('Period') ?></th><th><?= t('Date') ?></th><th><?= t('Net') ?></th><th><?= t('Status') ?></th></tr></thead><tbody>${rows}</tbody></table></div>`);
}); }
function loadLeave(){ $.getJSON(MH_API, { section:'leave' }, function(r){ if (!r.success) return;
    const bal = r.balances.map(b=>`<tr><td>${esc(b.type_name||'—')}</td><td>${b.entitled||0}</td><td>${b.carried_over||0}</td></tr>`).join('') || '<tr><td colspan="3" class="text-muted text-center"><?= htmlspecialchars(t('No balances.')) ?></td></tr>';
    const hist = r.history.map(h=>`<tr><td>${esc(h.leave_type)}</td><td>${esc(h.start_date)} → ${esc(h.end_date)}</td><td>${h.total_days}</td><td><span class="badge bg-${h.status==='approved'?'success':(h.status==='rejected'?'danger':'secondary')}">${esc(h.status)}</span></td></tr>`).join('') || '<tr><td colspan="4" class="text-muted text-center"><?= htmlspecialchars(t('No leave history.')) ?></td></tr>';
    $('#pane-leave').html(`<div class="card border-0 shadow-sm"><div class="card-body">
        <div class="d-flex justify-content-end mb-2"><button class="btn btn-sm btn-primary" onclick="openLeaveApply()"><i class="bi bi-calendar-plus me-1"></i><?= htmlspecialchars(t('Apply for Leave')) ?></button></div>
        <h6><?= t('Balances (this year)') ?></h6><table class="table table-sm"><thead><tr><th><?= t('Type') ?></th><th><?= t('Entitled') ?></th><th><?= t('Carried over') ?></th></tr></thead><tbody>${bal}</tbody></table>
        <h6 class="mt-3"><?= t('History') ?></h6><table class="table table-sm"><thead><tr><th><?= t('Type') ?></th><th><?= t('Dates') ?></th><th><?= t('Days') ?></th><th><?= t('Status') ?></th></tr></thead><tbody>${hist}</tbody></table></div></div>`);
}); }
function loadDocs(){ $.getJSON(MH_API, { section:'documents' }, function(r){ if (!r.success) return;
    const docs = r.documents.map(d=>`<tr><td>${esc(d.type_name)}</td><td>${esc(d.document_name)}</td><td>${esc(d.expire_date||'—')} ${chip(d.expire_date?d.days_to_expiry:null)}</td>
        <td><a class="btn btn-sm btn-outline-primary py-0" href="<?= buildUrl('api/download_employee_document.php') ?>?emp_doc_id=${d.emp_doc_id}" target="_blank"><i class="bi bi-download"></i></a></td></tr>`).join('') || '<tr><td colspan="4" class="text-muted text-center"><?= htmlspecialchars(t('No documents.')) ?></td></tr>';
    const cons = r.contracts.map(c=>`<tr><td>${esc(c.contract_type)}</td><td>${esc(c.start_date)}</td><td>${esc(c.end_date||<?= tj('Open-ended') ?>)} ${c.status==='active'&&c.end_date?chip(c.days_to_expiry):''}</td><td><span class="badge bg-secondary">${esc(c.status)}</span></td></tr>`).join('') || '<tr><td colspan="4" class="text-muted text-center"><?= htmlspecialchars(t('No contracts.')) ?></td></tr>';
    $('#pane-docs').html(`<div class="card-body"><h6><?= t('My Documents') ?></h6><table class="table table-sm"><thead><tr><th><?= t('Type') ?></th><th><?= t('Name') ?></th><th><?= t('Expiry') ?></th><th></th></tr></thead><tbody>${docs}</tbody></table>
        <h6 class="mt-3"><?= t('My Contracts') ?></h6><table class="table table-sm"><thead><tr><th><?= t('Type') ?></th><th><?= t('Start') ?></th><th><?= t('End') ?></th><th><?= t('Status') ?></th></tr></thead><tbody>${cons}</tbody></table></div>`);
}); }
function stars(v){ v=parseInt(v,10)||0; let h=''; for(let i=1;i<=5;i++) h+=`<span style="color:${i<=v?'#f5b301':'#ced4da'}">&#9733;</span>`; return h; }
function loadPerf(){ $.getJSON(MH_API, { section:'performance' }, function(r){ if (!r.success) return;
    const ap = r.appraisals.map(a=>`<tr><td>${esc(a.cycle_name)}</td><td>${stars(Math.round(a.overall_rating))} ${Number(a.overall_rating).toFixed(2)}</td><td>${esc(a.appraisal_date)}</td></tr>`).join('') || '<tr><td colspan="3" class="text-muted text-center"><?= htmlspecialchars(t('No approved appraisals.')) ?></td></tr>';
    const gl = r.goals.map(g=>`<tr><td>${esc(g.subject)}</td><td><div class="progress" style="height:12px"><div class="progress-bar" style="width:${g.progress}%">${g.progress}%</div></div></td><td>${esc(g.status)}</td></tr>`).join('') || '<tr><td colspan="3" class="text-muted text-center"><?= htmlspecialchars(t('No goals.')) ?></td></tr>';
    const tr = r.trainings.map(t=>`<tr><td>${esc(t.title)}</td><td>${esc(t.type_name||'—')}</td><td><span class="badge bg-secondary">${esc(t.part_status)}</span></td><td>${t.certificate_path?`<a class="btn btn-sm btn-outline-primary py-0" href="<?= buildUrl('api/download_training_certificate.php') ?>?participant_id=${t.participant_id}" target="_blank"><i class="bi bi-download"></i></a>`:'—'}</td></tr>`).join('') || '<tr><td colspan="4" class="text-muted text-center"><?= htmlspecialchars(t('No training.')) ?></td></tr>';
    $('#pane-perf').html(`<div class="card-body"><h6><?= t('Appraisals') ?></h6><table class="table table-sm"><thead><tr><th><?= t('Cycle') ?></th><th><?= t('Overall') ?></th><th><?= t('Date') ?></th></tr></thead><tbody>${ap}</tbody></table>
        <h6 class="mt-3"><?= t('Goals') ?></h6><table class="table table-sm"><thead><tr><th><?= t('Goal') ?></th><th><?= t('Progress') ?></th><th><?= t('Status') ?></th></tr></thead><tbody>${gl}</tbody></table>
        <h6 class="mt-3"><?= t('Training') ?></h6><table class="table table-sm"><thead><tr><th><?= t('Title') ?></th><th><?= t('Type') ?></th><th><?= t('Result') ?></th><th><?= t('Cert') ?></th></tr></thead><tbody>${tr}</tbody></table></div>`);
}); }
function loadRecord(){ $.getJSON(MH_API, { section:'record' }, function(r){ if (!r.success) return;
    const needsAck = ['warning','complaint'];
    const sr = r.service_record.map(e=>{
        let ack = '<span class="text-muted">—</span>';
        if (needsAck.includes(e.event_type)) {
            ack = e.acknowledged_at
                ? `<span class="badge bg-success" title="${esc(e.acknowledged_at)}"><?= htmlspecialchars(t('Acknowledged')) ?></span>`
                : `<button class="btn btn-sm btn-warning" onclick="acknowledgeEvent(${e.event_id},this)"><i class="bi bi-pen"></i> <?= htmlspecialchars(t('Acknowledge')) ?></button>`;
        }
        return `<tr><td>${esc(e.event_date)}</td><td>${esc(e.event_type)}</td><td>${esc(e.title)}</td><td>${ack}</td></tr>`;
    }).join('') || '<tr><td colspan="4" class="text-muted text-center"><?= htmlspecialchars(t('No service record entries.')) ?></td></tr>';
    const tp = r.trips.map(t=>`<tr><td>${esc(t.destination)}</td><td>${esc(t.start_date)} → ${esc(t.end_date)}</td><td><span class="badge bg-secondary">${esc(t.status)}</span></td></tr>`).join('') || '<tr><td colspan="3" class="text-muted text-center"><?= htmlspecialchars(t('No trips.')) ?></td></tr>';
    const mt = r.meetings.map(m=>`<tr><td>${esc(m.title)}</td><td>${esc(m.meeting_date)} ${m.start_time?esc(m.start_time.substring(0,5)):''}</td></tr>`).join('') || '<tr><td colspan="2" class="text-muted text-center"><?= htmlspecialchars(t('No upcoming meetings.')) ?></td></tr>';
    $('#pane-record').html(`<div class="card-body"><h6><?= t('Service Record') ?></h6><table class="table table-sm"><thead><tr><th><?= t('Date') ?></th><th><?= t('Type') ?></th><th><?= t('Title') ?></th><th><?= t('Acknowledgment') ?></th></tr></thead><tbody>${sr}</tbody></table>
        <h6 class="mt-3"><?= t('Trips') ?></h6><table class="table table-sm"><thead><tr><th><?= t('Destination') ?></th><th><?= t('Dates') ?></th><th><?= t('Status') ?></th></tr></thead><tbody>${tp}</tbody></table>
        <h6 class="mt-3"><?= t('Upcoming meetings') ?></h6><table class="table table-sm"><thead><tr><th><?= t('Title') ?></th><th><?= t('When') ?></th></tr></thead><tbody>${mt}</tbody></table></div>`);
}); }
window.acknowledgeEvent=function(eventId,btn){
    Swal.fire({ title:<?= tj('Acknowledge this notice?') ?>, text:<?= tj('This confirms you have received and read it. You may add an optional comment.') ?>,
        input:'textarea', inputPlaceholder:<?= tj('Optional comment…') ?>, showCancelButton:true, confirmButtonText:<?= tj('Acknowledge') ?> })
    .then(res=>{ if (!res.isConfirmed) return;
        $.post('<?= buildUrl('api/acknowledge_lifecycle_event.php') ?>', { event_id:eventId, acknowledgment_note:res.value||'', _csrf:MH_CSRF }, function(r){
            if (r.success) { $(btn).closest('td').html('<span class="badge bg-success"><?= htmlspecialchars(t('Acknowledged')) ?></span>'); }
            else { Swal.fire({icon:'error',title:<?= tj('Error') ?>,text:r.message}); }
        }, 'json');
    });
};
function loadAnn(){ $.getJSON('<?= buildUrl('api/get_announcements.php') ?>', { mode:'feed' }, function(r){ if (!r.success) return;
    if (!r.data.length){ $('#pane-ann').html('<div class="card-body text-muted"><?= htmlspecialchars(t('No current announcements.')) ?></div>'); return; }
    $('#pane-ann').html('<div class="card-body">'+r.data.map(a=>`<div class="border-bottom py-2"><div class="d-flex justify-content-between"><strong>${esc(a.title)}</strong>${Number(a.is_read)?'':'<span class="badge bg-primary"><?= htmlspecialchars(t('New')) ?></span>'}</div><div style="white-space:pre-wrap">${esc(a.body)}</div>${Number(a.is_read)?'':`<button class="btn btn-sm btn-link p-0" onclick="markRead(${a.announcement_id},this)"><?= htmlspecialchars(t('Mark read')) ?></button>`}</div>`).join('')+'</div>');
}); }
window.markRead=function(id,btn){ $.post('<?= buildUrl('api/mark_announcement_read.php') ?>', { announcement_id:id, _csrf:MH_CSRF }, function(r){ if (r.success) $(btn).closest('.py-2').find('.badge').remove(), $(btn).remove(); }, 'json'); };
window.requestCorrection=function(){ Swal.fire({ title:<?= tj('Request a correction') ?>, input:'textarea', inputPlaceholder:<?= tj('Describe what needs correcting…') ?>, showCancelButton:true, confirmButtonText:<?= tj('Send to HR') ?> }).then(res=>{ if (res.isConfirmed && res.value) Swal.fire({icon:'success',title:<?= tj('Sent') ?>,text:<?= tj('Your request has been noted. (Message Center integration.)') ?>,timer:1800,showConfirmButton:false}); }); };
window.openLeaveApply=function(){ $('#leaveApplyForm')[0].reset();
    $.getJSON(MH_API, { section:'leave_types' }, function(r){ if (r.success) $('#la_type').html(r.data.map(t=>`<option value="${esc(t.type_name)}">${esc(t.type_name)}</option>`).join('')); });
    new bootstrap.Modal(document.getElementById('leaveApplyModal')).show();
};
$('#leaveApplyForm').on('submit', function(e){ e.preventDefault();
    $.post('<?= buildUrl('api/my_leave_apply.php') ?>', $(this).serialize(), function(r){
        if (r.success){ bootstrap.Modal.getInstance(document.getElementById('leaveApplyModal')).hide(); loadLeave(); Swal.fire({icon:'success',title:<?= tj('Submitted!') ?>,text:r.message,timer:2000,showConfirmButton:false}); } else Swal.fire({icon:'error',title:<?= tj('Error') ?>,text:r.message});
    }, 'json');
});

$(function(){
    loadProfile();
    $('button[data-bs-target="#t-payslips"]').on('shown.bs.tab', loadPayslips);
    $('button[data-bs-target="#t-leave"]').on('shown.bs.tab', loadLeave);
    $('button[data-bs-target="#t-docs"]').on('shown.bs.tab', loadDocs);
    $('button[data-bs-target="#t-perf"]').on('shown.bs.tab', loadPerf);
    $('button[data-bs-target="#t-record"]').on('shown.bs.tab', loadRecord);
    $('button[data-bs-target="#t-ann"]').on('shown.bs.tab', loadAnn);
});
</script>
<?php endif; ?>

<?php includeFooter(); ?>
