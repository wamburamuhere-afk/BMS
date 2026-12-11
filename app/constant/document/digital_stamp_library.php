<?php
// Digital Stamp — the company's Stamp Library (digital_stamp_plan.md §7.2).
// Seeing it needs digital_stamp_manage (view); changing it needs edit.
// The browser only ever receives stamp PREVIEWS (api/stamp/library.php).
ob_start();
$page_title = 'Stamp Library';
require_once __DIR__ . '/../../../roots.php';
require_once ROOT_DIR . '/core/digital_stamp.php';
autoEnforcePermission('digital_stamp_manage');
includeHeader();

$canManage = dstCanManage();   // fresh, after header.php
$api = buildUrl('api/stamp/library.php');
?>
<style>
    #dstStatusTabs .nav-link:not(.active):hover { color: var(--bs-primary) !important; }   /* global .nav-link:hover is white (top menu) */
    #dstLibrary .dst-checker { background-color: #fff; background-image:
        linear-gradient(45deg, #eef1f6 25%, transparent 25%), linear-gradient(-45deg, #eef1f6 25%, transparent 25%),
        linear-gradient(45deg, transparent 75%, #eef1f6 75%), linear-gradient(-45deg, transparent 75%, #eef1f6 75%);
        background-size: 16px 16px; background-position: 0 0, 0 8px, 8px -8px, -8px 0; }
    #dstLibrary .dst-card-img { height: 170px; display: flex; align-items: center; justify-content: center; border-bottom: 1px solid #e9ecef; }
    #dstLibrary .dst-card-img img { max-width: 88%; max-height: 150px; }
    #dstLibrary .dst-card.archived .dst-card-img img { opacity: .45; filter: grayscale(.6); }
    #dstLibrary .dst-badge { font-size: .72rem; font-weight: 600; border-radius: 1rem; padding: .2rem .6rem; }
    #dstLibrary .dst-badge.active { background: #0d6efd; color: #fff; }
    #dstLibrary .dst-badge.archived { background: #6c757d; color: #fff; }
    #dstStampModal .dst-pane-img { min-height: 220px; display: flex; align-items: center; justify-content: center; border: 1px solid #dee2e6; border-radius: .5rem; overflow: hidden; }
    #dstStampModal .dst-pane-img img { max-width: 100%; max-height: 260px; }
    #dstDateWrap { position: relative; display: inline-block; max-width: 100%; touch-action: none; }
    #dstDateWrap img { display: block; max-width: 100%; max-height: 300px; user-select: none; -webkit-user-drag: none; }
    #dstDateBox { position: absolute; border: 2px dashed #0d6efd; background: rgba(13,110,253,.12); touch-action: none; }
    #dstDateBox .dst-handle { position: absolute; right: -9px; bottom: -9px; width: 18px; height: 18px; background: #0d6efd; border-radius: 50%; }
    #dstLifeSize { overflow-x: auto; }
    #dstLifeSize img { display: block; }
    #dstLibrary .dst-gear { min-width: 0 !important; width: 34px; height: 34px; padding: 0; }
    #dstSteps .step { font-size: .8rem; color: #6c757d; }
    #dstSteps .step.on { color: #0d6efd; font-weight: 700; }
    @media (max-width: 767px) {
        #dstLibrary .dst-head { position: sticky; top: 0; z-index: 1020; background: #fff; padding: .5rem 0; }
        #dstLibrary .dst-head .btn { flex: 1; }
        #dstStampModal .modal-footer .btn { flex: 1; }
    }
</style>

<div class="container-fluid mt-3" id="dstLibrary">
    <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2 dst-head">
        <div>
            <h4 class="mb-0"><i class="bi bi-collection text-primary me-2"></i><?= t('Stamp Library') ?></h4>
            <small class="text-muted"><?= t('Your company stamps, ready to use on documents') ?></small>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <?php if ($canManage): ?>
            <button class="btn btn-primary fw-bold" id="dstBtnAdd"><i class="bi bi-plus-circle me-1"></i><?= t('Add stamp') ?></button>
            <?php endif; ?>
            <a class="btn btn-outline-secondary" href="<?= getUrl('digital_stamp') ?>"><i class="bi bi-arrow-left me-1"></i><?= t('Digital Stamp') ?></a>
        </div>
    </div>

    <ul class="nav nav-pills mb-3" id="dstStatusTabs">
        <li class="nav-item"><button class="nav-link active" data-status="active"><?= t('In use') ?></button></li>
        <li class="nav-item"><button class="nav-link" data-status="archived"><?= t('Archived') ?></button></li>
    </ul>

    <div id="dstStampGrid" class="row g-3"></div>
</div>

<?php if ($canManage): ?>
<!-- Add / edit a stamp. data-no-autoclose: several AJAX posts happen inside it. -->
<div class="modal fade" id="dstStampModal" tabindex="-1" aria-hidden="true" data-no-autoclose="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-lg modal-dialog-scrollable modal-fullscreen-sm-down">
        <div class="modal-content">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title" id="dstModalTitle"><i class="bi bi-patch-plus me-1"></i><?= t('Add stamp') ?></h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= t('Close') ?>"></button>
            </div>
            <div class="modal-body">
                <div id="dstSteps" class="d-flex gap-3 mb-3 flex-wrap">
                    <span class="step" data-step="1">1. <?= t('Photo') ?></span>
                    <span class="step" data-step="2">2. <?= t('Background removed') ?></span>
                    <span class="step" data-step="3">3. <?= t('Details') ?></span>
                </div>

                <!-- Step 1: photo -->
                <div class="dst-step" data-step="1">
                    <div class="alert alert-light border small mb-3">
                        <i class="bi bi-lightbulb text-primary me-1"></i>
                        <?= t('Stamp firmly on plain white paper. Take the photo straight on, in good light, with the stamp filling most of the picture.') ?>
                    </div>
                    <label class="form-label fw-semibold" for="dstPhoto"><?= t('Photo or scan of the stamp') ?></label>
                    <input type="file" class="form-control" id="dstPhoto" accept="image/jpeg,image/png,image/webp">
                    <div class="form-text"><?= t('JPG, PNG or WebP, up to 10 MB.') ?></div>
                    <div class="mt-3 text-center d-none" id="dstPhotoThumbWrap"><img id="dstPhotoThumb" class="img-fluid rounded border" style="max-height:240px" alt=""></div>
                </div>

                <!-- Step 2: before / after -->
                <div class="dst-step d-none" data-step="2">
                    <div class="row g-3">
                        <div class="col-12 col-md-6">
                            <div class="small text-muted mb-1"><?= t('Your photo') ?></div>
                            <div class="dst-pane-img"><img id="dstBefore" alt=""></div>
                        </div>
                        <div class="col-12 col-md-6">
                            <div class="small text-muted mb-1"><?= t('Stamp only (background removed)') ?></div>
                            <div class="dst-pane-img dst-checker"><img id="dstAfter" alt=""></div>
                        </div>
                    </div>
                    <div class="mt-3">
                        <div class="small fw-semibold mb-1"><?= t('Ink') ?></div>
                        <div class="btn-group flex-wrap" role="group" id="dstInkMode">
                            <input type="radio" class="btn-check" name="dstInk" id="dstInkAuto" value="auto" checked>
                            <label class="btn btn-outline-primary btn-sm" for="dstInkAuto"><?= t('Automatic') ?></label>
                            <input type="radio" class="btn-check" name="dstInk" id="dstInkColour" value="1">
                            <label class="btn btn-outline-primary btn-sm" for="dstInkColour"><?= t('Coloured ink only') ?></label>
                            <input type="radio" class="btn-check" name="dstInk" id="dstInkAll" value="0">
                            <label class="btn btn-outline-primary btn-sm" for="dstInkAll"><?= t('All dark ink (black stamp)') ?></label>
                        </div>
                        <div class="form-text"><?= t('"Coloured ink only" removes black printed text under a blue, red or purple stamp.') ?></div>
                    </div>
                </div>

                <!-- Step 3: details -->
                <div class="dst-step d-none" data-step="3">
                    <div class="alert alert-light border small d-none" id="dstEditNote">
                        <i class="bi bi-info-circle text-primary me-1"></i>
                        <?= t('The stamp image cannot be changed, so past stamped documents keep the stamp they used. To use a new image, add a new stamp and archive this one.') ?>
                    </div>
                    <div class="row g-3">
                        <div class="col-12 col-md-7">
                            <label class="form-label fw-semibold" for="dstName"><?= t('Name') ?> <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" id="dstName" maxlength="120" placeholder="<?= t('e.g. Company seal') ?>">
                        </div>
                        <div class="col-12 col-md-5">
                            <label class="form-label fw-semibold" for="dstKind"><?= t('Kind') ?></label>
                            <select class="form-select" id="dstKind">
                                <?php foreach (dstKinds() as $k => $label): ?>
                                <option value="<?= $k ?>"><?= t($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-6 col-md-4">
                            <label class="form-label fw-semibold" for="dstWidth"><?= t('Real width (mm)') ?> <span class="text-danger">*</span></label>
                            <input type="number" class="form-control" id="dstWidth" min="10" max="200" step="0.5" value="" placeholder="<?= t('e.g. 60') ?>" required>
                        </div>
                        <div class="col-6 col-md-4">
                            <label class="form-label fw-semibold"><?= t('Height (mm)') ?></label>
                            <input type="text" class="form-control" id="dstHeight" readonly tabindex="-1">
                        </div>
                        <div class="col-12 col-md-4">
                            <label class="form-label fw-semibold" for="dstInkColor"><?= t('Ink colour for the date') ?></label>
                            <input type="color" class="form-control form-control-color w-100" id="dstInkColor" value="#1c3aa0">
                        </div>
                        <div class="col-12">
                            <div class="form-text mb-1"><?= t('Measure the rubber stamp with a ruler. Every stamped page will show it at exactly this size.') ?></div>
                            <div id="dstLifeSize" class="dst-checker border rounded p-2"><img id="dstLifeImg" alt=""></div>
                            <div class="form-text"><?= t('Shown here at about real size (screens differ slightly).') ?></div>
                            <div id="dstSharpHint" class="small mt-1"></div>
                            <button type="button" class="btn btn-sm btn-outline-secondary mt-2" id="dstPrintTest"><i class="bi bi-printer me-1"></i><?= t('Print size test') ?></button>
                        </div>
                        <div class="col-12 col-md-6">
                            <label class="form-label fw-semibold" for="dstOpacity"><?= t('Normal ink strength') ?>: <span id="dstOpacityVal">100</span>%</label>
                            <input type="range" class="form-range" id="dstOpacity" min="60" max="100" step="5" value="100">
                        </div>
                        <div class="col-12">
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" id="dstHasDate">
                                <label class="form-check-label fw-semibold" for="dstHasDate"><?= t('This stamp has a space for the date') ?></label>
                            </div>
                            <div id="dstDatePanel" class="d-none mt-2">
                                <div class="form-text mb-2"><?= t('Drag the blue box over the date space, and resize it with the round handle.') ?></div>
                                <div class="dst-checker border rounded p-2 text-center">
                                    <div id="dstDateWrap"><img id="dstDateImg" alt=""><div id="dstDateBox"><span class="dst-handle"></span></div></div>
                                </div>
                                <div class="row g-2 mt-1">
                                    <div class="col-12 col-md-6">
                                        <label class="form-label small" for="dstDateFormat"><?= t('Date format') ?></label>
                                        <select class="form-select form-select-sm" id="dstDateFormat">
                                            <?php foreach (dstDateFormats() as $f => $ex): ?>
                                            <option value="<?= htmlspecialchars($f) ?>"><?= htmlspecialchars($ex) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <div class="col-12">
                            <div class="fw-semibold mb-1"><?= t('Who may use this stamp') ?></div>
                            <div class="form-check">
                                <input class="form-check-input" type="radio" name="dstScope" id="dstScopeAll" value="all" checked>
                                <label class="form-check-label" for="dstScopeAll"><?= t('Everyone with the Digital Stamp right') ?></label>
                            </div>
                            <div class="form-check">
                                <input class="form-check-input" type="radio" name="dstScope" id="dstScopeChosen" value="chosen">
                                <label class="form-check-label" for="dstScopeChosen"><?= t('Only the people I choose') ?></label>
                            </div>
                            <div class="mt-2 d-none" id="dstUsersWrap">
                                <select id="dstUsers" class="form-select" multiple style="width:100%"></select>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="modal-footer d-flex flex-nowrap">
                <button type="button" class="btn btn-secondary" id="dstBack"><?= t('Back') ?></button>
                <button type="button" class="btn btn-primary" id="dstNext"><?= t('Next') ?></button>
                <button type="button" class="btn btn-primary d-none" id="dstSave"><i class="bi bi-check2-circle me-1"></i><?= t('Save stamp') ?></button>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<script src="<?= getUrl('assets/js/interact.min.js') ?>"></script>
<script>
// Bootstrap's JS is loaded by the footer, after this script: wait for it.
document.addEventListener('DOMContentLoaded', function () {
    const API = <?= json_encode($api) ?>;
    const CAN_MANAGE = <?= $canManage ? 'true' : 'false' ?>;
    const T = {
        none: <?= tj('No stamps here yet.') ?>,
        noneHint: <?= tj('Add your company stamp: take a photo of it on white paper.') ?>,
        noneArchived: <?= tj('No archived stamps.') ?>,
        everyone: <?= tj('Everyone with the Digital Stamp right') ?>,
        chosen: <?= tj('Chosen people') ?>,
        edit: <?= tj('Edit') ?>, archive: <?= tj('Archive') ?>, restore: <?= tj('Restore') ?>,
        active: <?= tj('In use') ?>, archived: <?= tj('Archived') ?>,
        addTitle: <?= tj('Add stamp') ?>, editTitle: <?= tj('Edit stamp') ?>,
        working: <?= tj('Removing the background…') ?>, saving: <?= tj('Saving…') ?>,
        pickPhoto: <?= tj('Choose a photo of the stamp first.') ?>,
        archiveQ: <?= tj('Archive this stamp?') ?>,
        archiveTxt: <?= tj('It can no longer be used. Documents already stamped keep it.') ?>,
        yesArchive: <?= tj('Yes, archive') ?>, cancel: <?= tj('Cancel') ?>,
        error: <?= tj('Something went wrong. Please try again.') ?>,
        searchPeople: <?= tj('Search people…') ?>, mm: <?= tj('mm') ?>,
        sharpUpTo: <?= tj('This photo stays sharp up to %s mm wide.') ?>,
        tooBig: <?= tj('Too wide for this photo: it will print blurred above %s mm.') ?>,
        needWidth: <?= tj('Enter the real width of the stamp in mm.') ?>,
        printTitle: <?= tj('Print size test') ?>,
        printHint: <?= tj('Print at 100% (actual size, not "fit to page"). Measure the line: it must be exactly 50 mm.') ?>,
        ruler: <?= tj('50 mm') ?>
    };
    const esc = s => $('<div>').text(s == null ? '' : String(s)).html();
    let status = 'active', state = {};

    function load() {
        $.getJSON(API, { action: 'list', status: status }).done(function (res) {
            const $g = $('#dstStampGrid').empty();
            if (!res.success) { $g.html('<div class="col-12 text-danger">' + esc(res.message) + '</div>'); return; }
            if (!res.stamps.length) {
                $g.html('<div class="col-12 text-center py-5 text-muted"><i class="bi bi-patch-question fs-1 d-block mb-2"></i>'
                    + esc(status === 'active' ? T.none : T.noneArchived)
                    + (status === 'active' && CAN_MANAGE ? '<div class="small mt-1">' + esc(T.noneHint) + '</div>' : '') + '</div>');
                return;
            }
            res.stamps.forEach(function (s) {
                const who = s.use_scope === 'all' ? T.everyone : T.chosen + ' (' + (s.users || []).length + ')';
                let menu = '';
                if (CAN_MANAGE) {
                    menu = '<div class="dropdown"><button class="btn btn-sm btn-light border dst-gear" data-bs-toggle="dropdown" aria-label="⚙"><i class="bi bi-gear"></i></button>'
                        + '<ul class="dropdown-menu dropdown-menu-end">'
                        + (s.status === 'active'
                            ? '<li><button class="dropdown-item" data-act="edit" data-id="' + s.stamp_id + '"><i class="bi bi-pencil text-primary me-2"></i>' + esc(T.edit) + '</button></li>'
                              + '<li><button class="dropdown-item text-danger" data-act="archive" data-id="' + s.stamp_id + '"><i class="bi bi-archive me-2"></i>' + esc(T.archive) + '</button></li>'
                            : '<li><button class="dropdown-item" data-act="restore" data-id="' + s.stamp_id + '"><i class="bi bi-arrow-counterclockwise text-primary me-2"></i>' + esc(T.restore) + '</button></li>')
                        + '</ul></div>';
                }
                $g.append('<div class="col-12 col-sm-6 col-lg-4 col-xl-3"><div class="card shadow-sm border-0 h-100 dst-card ' + esc(s.status) + '">'
                    + '<div class="dst-card-img dst-checker"><img src="' + esc(s.preview_url) + '" alt="' + esc(s.name) + '" loading="lazy"></div>'
                    + '<div class="card-body p-3"><div class="d-flex justify-content-between align-items-start gap-2">'
                    + '<div class="min-w-0"><div class="fw-bold text-truncate">' + esc(s.name) + '</div>'
                    + '<div class="small text-muted">' + esc(s.kind_label) + ' · ' + s.width_mm + ' × ' + s.height_mm + ' ' + esc(T.mm) + '</div></div>' + menu + '</div>'
                    + '<div class="small mt-2"><i class="bi bi-people text-primary me-1"></i>' + esc(who) + '</div>'
                    + '<div class="mt-2"><span class="dst-badge ' + esc(s.status) + '">' + esc(s.status === 'active' ? T.active : T.archived) + '</span></div>'
                    + '</div></div></div>');
                state['s' + s.stamp_id] = s;
            });
        }).fail(function () { $('#dstStampGrid').html('<div class="col-12 text-danger">' + esc(T.error) + '</div>'); });
    }

    $('#dstStatusTabs').on('click', 'button', function () {
        $('#dstStatusTabs button').removeClass('active'); $(this).addClass('active');
        status = $(this).data('status'); load();
    });

    if (!CAN_MANAGE) { load(); return; }

    // ── Add / edit modal ────────────────────────────────────────────────────
    const modal = new bootstrap.Modal(document.getElementById('dstStampModal'));
    let step = 1, editing = null, tok = null, img = { w: 0, h: 0 }, previewUrl = null, photoUrl = null;

    function showStep(n) {
        step = n;
        $('.dst-step').addClass('d-none'); $('.dst-step[data-step="' + n + '"]').removeClass('d-none');
        $('#dstSteps .step').removeClass('on'); $('#dstSteps .step[data-step="' + n + '"]').addClass('on');
        $('#dstSteps').toggleClass('d-none', !!editing);
        $('#dstBack').toggleClass('d-none', n === 1 || !!editing);
        $('#dstNext').toggleClass('d-none', n === 3);
        $('#dstSave').toggleClass('d-none', n !== 3);
        if (n === 3) { updateSize(); placeDateBox(); }
    }
    function busy($b, on, label) {
        if (on) { $b.data('html', $b.html()).prop('disabled', true).html('<span class="spinner-border spinner-border-sm me-1"></span>' + esc(label)); }
        else { $b.prop('disabled', false).html($b.data('html')); }
    }
    function fail(xhr) {
        const msg = (xhr && xhr.responseJSON && xhr.responseJSON.message) || T.error;
        Swal.fire({ icon: 'error', text: msg, confirmButtonColor: '#0d6efd' });
    }
    function setImages(url) {
        previewUrl = url;
        $('#dstAfter, #dstLifeImg, #dstDateImg').attr('src', url);
    }
    function reset() {
        editing = null; tok = null; img = { w: 0, h: 0 };
        $('#dstPhoto').val(''); $('#dstPhotoThumbWrap').addClass('d-none');
        $('#dstName').val(''); $('#dstKind').val('seal'); $('#dstWidth').val('');
        $('#dstInkColor').val('#1c3aa0'); $('#dstOpacity').val(100); $('#dstOpacityVal').text(100);
        $('#dstHasDate').prop('checked', false); $('#dstDatePanel').addClass('d-none');
        $('#dstDateFormat').val('d/m/Y'); $('#dstScopeAll').prop('checked', true); $('#dstUsersWrap').addClass('d-none');
        $('#dstUsers').empty().trigger('change'); $('#dstInkAuto').prop('checked', true);
        $('#dstEditNote').addClass('d-none'); dateBox = { x: .3, y: .4, w: .4, h: .15 };
        if (photoUrl) { URL.revokeObjectURL(photoUrl); photoUrl = null; }
    }

    $('#dstUsers').select2({
        theme: 'bootstrap-5', dropdownParent: $('#dstStampModal'), placeholder: T.searchPeople, width: '100%',
        ajax: { url: API, dataType: 'json', delay: 250, data: p => ({ action: 'users', q: p.term || '' }), processResults: d => ({ results: d.results || [] }) }
    });

    $('#dstBtnAdd').on('click', function () {
        reset(); $('#dstModalTitle').html('<i class="bi bi-patch-plus me-1"></i>' + esc(T.addTitle));
        showStep(1); modal.show();
    });

    $('#dstPhoto').on('change', function () {
        const f = this.files && this.files[0];
        if (photoUrl) URL.revokeObjectURL(photoUrl);
        photoUrl = f ? URL.createObjectURL(f) : null;
        $('#dstPhotoThumb, #dstBefore').attr('src', photoUrl || '');
        $('#dstPhotoThumbWrap').toggleClass('d-none', !f);
        tok = null;
    });

    function process(reuseToken) {
        const fd = new FormData();
        fd.append('action', 'process');
        fd.append('colour_only', $('input[name="dstInk"]:checked').val());
        if (reuseToken && tok) fd.append('token', tok);
        else {
            const f = $('#dstPhoto')[0].files[0];
            if (!f) { Swal.fire({ icon: 'info', text: T.pickPhoto, confirmButtonColor: '#0d6efd' }); return $.Deferred().reject(); }
            fd.append('photo', f);
        }
        const $b = $('#dstNext'); busy($b, true, T.working);
        return $.ajax({ url: API, type: 'POST', data: fd, processData: false, contentType: false, dataType: 'json' })
            .done(function (res) {
                tok = res.token; img = { w: res.image_w, h: res.image_h };
                setImages(res.preview_url);
                $('#dstInkColor').val(res.ink_color);
                if ($('input[name="dstInk"]:checked').val() === 'auto') {
                    // Show which mode "Automatic" chose, so a second click is meaningful.
                    $(res.colour_only ? '#dstInkColour' : '#dstInkAll').prop('checked', true);
                }
            })
            .fail(function (xhr) { if (xhr.responseJSON && xhr.responseJSON.token) tok = xhr.responseJSON.token; fail(xhr); })
            .always(function () { busy($b, false); });
    }

    $('#dstNext').on('click', function () {
        if (step === 1) process(false).done(() => showStep(2));
        else if (step === 2) showStep(3);
    });
    $('#dstBack').on('click', function () { if (step > 1) showStep(step - 1); });
    $('#dstInkMode').on('change', 'input', function () { if (tok) process(true); });

    // Real size: height follows the stamp's shape; life-size preview in CSS mm.
    // Sharp limit: the photo must give at least 200 dots per inch (same rule as the server).
    function maxSharp() { return img.w ? Math.floor(img.w * 25.4 / 200 * 2) / 2 : 0; }
    function updateSize() {
        const w = parseFloat($('#dstWidth').val()) || 0;
        const h = img.w ? Math.round(w * img.h / img.w * 100) / 100 : 0;
        $('#dstHeight').val(h ? h + ' ' + T.mm : '');
        $('#dstLifeImg').css({ width: (w > 0 ? w : 40) + 'mm', height: 'auto' });
        const lim = maxSharp(), $hint = $('#dstSharpHint');
        if (!lim) { $hint.text('').removeClass('text-danger fw-semibold text-muted'); return; }
        const over = w > lim;
        $hint.toggleClass('text-danger fw-semibold', over).toggleClass('text-muted', !over)
            .text((over ? T.tooBig : T.sharpUpTo).replace('%s', lim));
        $('#dstWidth').toggleClass('is-invalid', over);
    }
    // Print the stamp at the entered width next to a 50 mm line, to check the printer.
    $('#dstPrintTest').on('click', function () {
        const w = parseFloat($('#dstWidth').val()) || 0;
        if (w <= 0) { Swal.fire({ icon: 'info', text: T.needWidth, confirmButtonColor: '#0d6efd' }); return; }
        const src = new URL($('#dstLifeImg').attr('src') || '', location.href).href;
        const win = window.open('', '_blank');
        if (!win) return;
        win.document.write('<!DOCTYPE html><html><head><meta charset="utf-8"><title>' + esc(T.printTitle) + '</title>'
            + '<style>@page{size:A4;margin:15mm}body{font-family:sans-serif;font-size:11pt;color:#000}'
            + '.ruler{width:50mm;border-top:0.4mm solid #000;position:relative;margin:12mm 0 3mm}'
            + '.ruler:before,.ruler:after{content:"";position:absolute;top:-2.5mm;height:5mm;border-left:0.4mm solid #000}'
            + '.ruler:before{left:0}.ruler:after{right:0}</style></head><body>'
            + '<p>' + esc(T.printHint) + '</p>'
            + '<img src="' + esc(src) + '" style="width:' + w + 'mm;height:auto;display:block;margin-top:8mm" alt="">'
            + '<p>' + w + ' ' + esc(T.mm) + '</p>'
            + '<div class="ruler"></div><div>' + esc(T.ruler) + '</div>'
            + '<script>window.onload=function(){window.print();}<\/script></body></html>');
        win.document.close();
    });
    $('#dstWidth').on('input', updateSize);
    $('#dstOpacity').on('input', function () { $('#dstOpacityVal').text(this.value); });

    // Date area: a box over the preview, kept as fractions of the stamp.
    let dateBox = { x: .3, y: .4, w: .4, h: .15 };
    function placeDateBox() {
        const $img = $('#dstDateImg'), W = $img.width(), H = $img.height();
        if (!W || !H) return;
        $('#dstDateBox').css({ left: dateBox.x * W, top: dateBox.y * H, width: dateBox.w * W, height: dateBox.h * H });
    }
    function readDateBox() {
        const $img = $('#dstDateImg'), W = $img.width(), H = $img.height(), b = document.getElementById('dstDateBox');
        if (!W || !H) return;
        const clamp = v => Math.max(0, Math.min(1, v));
        dateBox.w = clamp(b.offsetWidth / W); dateBox.h = clamp(b.offsetHeight / H);
        dateBox.x = clamp(Math.min(b.offsetLeft / W, 1 - dateBox.w)); dateBox.y = clamp(Math.min(b.offsetTop / H, 1 - dateBox.h));
    }
    $('#dstDateImg').on('load', placeDateBox);
    $(window).on('resize', placeDateBox);
    $('#dstHasDate').on('change', function () { $('#dstDatePanel').toggleClass('d-none', !this.checked); setTimeout(placeDateBox, 30); });
    interact('#dstDateBox')
        .draggable({ modifiers: [interact.modifiers.restrictRect({ restriction: 'parent' })],
            listeners: { move(e) { const b = e.target; b.style.left = (b.offsetLeft + e.dx) + 'px'; b.style.top = (b.offsetTop + e.dy) + 'px'; }, end: readDateBox } })
        .resizable({ edges: { right: '.dst-handle', bottom: '.dst-handle' },
            modifiers: [interact.modifiers.restrictEdges({ outer: 'parent' }), interact.modifiers.restrictSize({ min: { width: 24, height: 12 } })],
            listeners: { move(e) { e.target.style.width = e.rect.width + 'px'; e.target.style.height = e.rect.height + 'px'; }, end: readDateBox } });

    $('input[name="dstScope"]').on('change', function () { $('#dstUsersWrap').toggleClass('d-none', this.value !== 'chosen'); });

    $('#dstSave').on('click', function () {
        const wv = parseFloat($('#dstWidth').val()) || 0, lim = maxSharp();
        if (wv <= 0) { $('#dstWidth').addClass('is-invalid').trigger('focus'); Swal.fire({ icon: 'info', text: T.needWidth, confirmButtonColor: '#0d6efd' }); return; }
        if (lim && wv > lim) { $('#dstWidth').trigger('focus'); Swal.fire({ icon: 'warning', text: T.tooBig.replace('%s', lim), confirmButtonColor: '#0d6efd' }); return; }
        if ($('#dstHasDate').is(':checked')) readDateBox();
        const data = {
            action: 'save', id: editing || '', token: editing ? '' : tok,
            name: $('#dstName').val(), kind: $('#dstKind').val(), width_mm: $('#dstWidth').val(),
            default_opacity: $('#dstOpacity').val(), ink_color: $('#dstInkColor').val(),
            date_format: $('#dstDateFormat').val(), use_scope: $('input[name="dstScope"]:checked').val(),
            user_ids: $('#dstUsers').val() || []
        };
        if ($('#dstHasDate').is(':checked')) Object.assign(data, { date_box_x: dateBox.x, date_box_y: dateBox.y, date_box_w: dateBox.w, date_box_h: dateBox.h });
        const $b = $(this); busy($b, true, T.saving);
        $.post(API, data, null, 'json').done(function (res) {
            modal.hide();
            Swal.fire({ icon: 'success', text: res.message, timer: 1800, showConfirmButton: false });
            status = 'active'; $('#dstStatusTabs button').removeClass('active').filter('[data-status="active"]').addClass('active');
            load();
        }).fail(fail).always(function () { busy($b, false); });
    });

    $('#dstStampGrid').on('click', '[data-act]', function () {
        const id = $(this).data('id'), act = $(this).data('act'), s = state['s' + id];
        if (act === 'edit' && s) {
            reset(); editing = id; img = { w: s.image_w, h: s.image_h };
            $('#dstModalTitle').html('<i class="bi bi-pencil me-1"></i>' + esc(T.editTitle));
            $('#dstEditNote').removeClass('d-none');
            setImages(s.preview_url);
            $('#dstName').val(s.name); $('#dstKind').val(s.kind); $('#dstWidth').val(s.width_mm);
            $('#dstInkColor').val(s.ink_color); $('#dstOpacity').val(s.default_opacity); $('#dstOpacityVal').text(s.default_opacity);
            $('#dstDateFormat').val(s.date_format);
            if (s.date_box) { dateBox = Object.assign({}, s.date_box); $('#dstHasDate').prop('checked', true); $('#dstDatePanel').removeClass('d-none'); }
            $(s.use_scope === 'chosen' ? '#dstScopeChosen' : '#dstScopeAll').prop('checked', true);
            $('#dstUsersWrap').toggleClass('d-none', s.use_scope !== 'chosen');
            (s.users || []).forEach(u => $('#dstUsers').append(new Option(u.text, u.id, true, true)));
            $('#dstUsers').trigger('change');
            showStep(3); modal.show();
        } else if (act === 'archive') {
            Swal.fire({ icon: 'warning', title: T.archiveQ, text: T.archiveTxt, showCancelButton: true,
                confirmButtonText: T.yesArchive, cancelButtonText: T.cancel, confirmButtonColor: '#dc3545', cancelButtonColor: '#6c757d' })
                .then(r => { if (r.isConfirmed) $.post(API, { action: 'archive', id: id }, null, 'json').done(res => { Swal.fire({ icon: 'success', text: res.message, timer: 2200, showConfirmButton: false }); load(); }).fail(fail); });
        } else if (act === 'restore') {
            $.post(API, { action: 'restore', id: id }, null, 'json').done(res => { Swal.fire({ icon: 'success', text: res.message, timer: 1800, showConfirmButton: false }); load(); }).fail(fail);
        }
    });
    document.getElementById('dstStampModal').addEventListener('shown.bs.modal', placeDateBox);

    load();
});
</script>
<?php includeFooter(); ?>
