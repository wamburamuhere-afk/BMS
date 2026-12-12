<?php
/**
 * Company Profile page — the "Printed company profile" card and the Print
 * options box (core/company_profile_print.php has the rules).
 *
 *   cppRenderDetailsCard($pdo)  — only when projectsModuleActive()
 *   cppRenderPrintModal()       — only when cppPrintAvailable()
 */

if (!function_exists('cppRenderDetailsCard')) {
    function cppRenderDetailsCard(PDO $pdo): void
    {
        $S   = cppSettings($pdo);
        $e   = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        $hr  = tenantFeatureEnabled('hr') && cppKeyStaffReady($pdo);
        $ks  = $hr ? cppKeyStaffRows($pdo) : [];
        $lists = [
            'company_core_values'   => ['title' => t('Core values'), 'icon' => 'bi-stars', 'add' => t('Add value'),
                'cols' => [['title', t('Value'), 'col-md-4', 'text'], ['text', t('What it means'), 'col-md-7', 'text']]],
            'company_services'      => ['title' => t('Our services'), 'icon' => 'bi-tools', 'add' => t('Add service'),
                'cols' => [['name', t('Service'), 'col-md-4', 'text'], ['description', t('Short description'), 'col-md-7', 'text']]],
            'company_licences'      => ['title' => t('Licences & registrations'), 'icon' => 'bi-patch-check', 'add' => t('Add licence'),
                'cols' => [['body', t('Body (e.g. CRB)'), 'col-md-3', 'text'], ['category', t('Category / class'), 'col-md-3', 'text'],
                           ['number', t('Number'), 'col-md-2', 'text'], ['valid_until', t('Valid until'), 'col-md-3', 'date']]],
            'company_bank_accounts' => ['title' => t('Bank details'), 'icon' => 'bi-bank', 'add' => t('Add bank account'),
                'cols' => [['bank', t('Bank'), 'col-md-3', 'text'], ['account_no', t('Account no.'), 'col-md-2', 'text'],
                           ['account_name', t('Account name'), 'col-md-2', 'text'], ['branch', t('Branch'), 'col-md-2', 'text'], ['swift', t('SWIFT'), 'col-md-2', 'text']]],
        ];
        $field = function (string $list, array $c, string $val = '') use ($e) {
            [$f, $label, $col, $type] = $c;
            return '<div class="' . $col . ' col-12"><label class="form-label small text-muted mb-1 d-md-none">' . $e($label) . '</label>'
                . '<input type="' . $type . '" class="form-control form-control-sm" name="' . $list . '[' . $f . '][]" value="' . $e($val) . '" aria-label="' . $e($label) . '"></div>';
        };
        $removeBtn = '<div class="col-md-1 col-12 text-md-end"><button type="button" class="btn btn-sm btn-outline-danger cpp-remove" title="' . $e(t('Remove')) . '" aria-label="' . $e(t('Remove')) . '"><i class="bi bi-trash"></i></button></div>';
        ?>
        <div class="card border-0 shadow-sm rounded-4 mt-4" id="print-details">
            <div class="card-header bg-white p-4 border-0 pb-0">
                <h5 class="mb-1 fw-bold"><i class="bi bi-file-earmark-richtext me-2 text-primary"></i><?= $e(t('Printed company profile')) ?></h5>
                <p class="text-muted small mb-0"><?= $e(t('Extra details for the printed company profile. None of them are required: anything left empty is simply left out of the printout.')) ?></p>
            </div>
            <div class="card-body p-4">
                <form method="POST" id="cppForm" autocomplete="off">
                    <input type="hidden" name="print_details" value="1">
                    <input type="hidden" name="_csrf" value="<?= $e(csrf_token()) ?>">
                    <div class="row g-3">
                        <div class="col-md-12">
                            <label for="company_tagline" class="form-label"><?= $e(t('Tagline')) ?></label>
                            <input type="text" class="form-control" id="company_tagline" name="company_tagline" maxlength="200" value="<?= $e($S['company_tagline']) ?>" placeholder="<?= $e(t('e.g. Engineering and ICT services across Tanzania since 2014.')) ?>">
                        </div>
                        <div class="col-md-6">
                            <label for="company_registration_no" class="form-label"><?= $e(t('Registration no. (BRELA)')) ?></label>
                            <input type="text" class="form-control" id="company_registration_no" name="company_registration_no" maxlength="100" value="<?= $e($S['company_registration_no']) ?>">
                        </div>
                        <div class="col-md-6">
                            <label for="company_year_founded" class="form-label"><?= $e(t('Year founded')) ?></label>
                            <input type="number" class="form-control" id="company_year_founded" name="company_year_founded" min="1900" max="<?= date('Y') ?>" value="<?= $e($S['company_year_founded']) ?>">
                        </div>
                        <div class="col-12">
                            <label for="company_about" class="form-label"><?= $e(t('About us')) ?></label>
                            <textarea class="form-control" id="company_about" name="company_about" rows="4" maxlength="4000"><?= $e($S['company_about']) ?></textarea>
                        </div>
                        <div class="col-md-6">
                            <label for="company_mission" class="form-label"><?= $e(t('Mission')) ?></label>
                            <textarea class="form-control" id="company_mission" name="company_mission" rows="2" maxlength="1000"><?= $e($S['company_mission']) ?></textarea>
                        </div>
                        <div class="col-md-6">
                            <label for="company_vision" class="form-label"><?= $e(t('Vision')) ?></label>
                            <textarea class="form-control" id="company_vision" name="company_vision" rows="2" maxlength="1000"><?= $e($S['company_vision']) ?></textarea>
                        </div>

                        <?php foreach ($lists as $key => $L): $rows = $S[$key] ?: []; ?>
                        <div class="col-12 mt-4">
                            <h6 class="text-muted text-uppercase small fw-bold mb-2"><i class="bi <?= $L['icon'] ?> me-1 text-primary"></i> <?= $e($L['title']) ?></h6>
                            <div class="row g-2 d-none d-md-flex small text-muted mb-1">
                                <?php foreach ($L['cols'] as $c): ?><div class="<?= $c[2] ?>"><?= $e($c[1]) ?></div><?php endforeach; ?>
                            </div>
                            <div class="cpp-list" data-list="<?= $key ?>">
                                <?php foreach ($rows as $r): ?>
                                <div class="row g-2 align-items-end mb-2 cpp-row"><?php foreach ($L['cols'] as $c) echo $field($key, $c, $r[$c[0]] ?? ''); echo $removeBtn; ?></div>
                                <?php endforeach; ?>
                            </div>
                            <template id="cppTpl_<?= $key ?>"><div class="row g-2 align-items-end mb-2 cpp-row"><?php foreach ($L['cols'] as $c) echo $field($key, $c); echo $removeBtn; ?></div></template>
                            <button type="button" class="btn btn-sm btn-outline-primary cpp-add" data-list="<?= $key ?>"><i class="bi bi-plus-circle me-1"></i><?= $e($L['add']) ?></button>
                        </div>
                        <?php endforeach; ?>

                        <?php if ($hr): ?>
                        <div class="col-12 mt-4">
                            <h6 class="text-muted text-uppercase small fw-bold mb-1"><i class="bi bi-people me-1 text-primary"></i> <?= $e(t('Management & key staff')) ?></h6>
                            <p class="small text-muted mb-2"><?= $e(t('Pick the employees to show. Their position and who they report to come from HR; the organisation chart is drawn from that.')) ?></p>
                            <div class="row g-2 d-none d-md-flex small text-muted mb-1">
                                <div class="col-md-4"><?= $e(t('Employee')) ?></div><div class="col-md-3"><?= $e(t('Qualification')) ?></div>
                                <div class="col-md-1"><?= $e(t('Years')) ?></div><div class="col-md-3"><?= $e(t('Professional reg.')) ?></div>
                            </div>
                            <div class="cpp-list" data-list="key_staff">
                                <?php foreach ($ks as $k): ?>
                                <div class="row g-2 align-items-end mb-2 cpp-row">
                                    <div class="col-md-4 col-12"><label class="form-label small text-muted mb-1 d-md-none"><?= $e(t('Employee')) ?></label>
                                        <select class="form-select form-select-sm cpp-emp" name="key_staff[employee_id][]" aria-label="<?= $e(t('Employee')) ?>"><option value=""></option><option value="<?= (int)$k['employee_id'] ?>" selected><?= $e(caseFormat($k['name'], '') . ($k['employee_status'] !== 'active' ? ' — ' . t('inactive, not printed') : '')) ?></option></select></div>
                                    <div class="col-md-3 col-12"><label class="form-label small text-muted mb-1 d-md-none"><?= $e(t('Qualification')) ?></label><input type="text" class="form-control form-control-sm" name="key_staff[qualification][]" value="<?= $e($k['qualification']) ?>" maxlength="190" aria-label="<?= $e(t('Qualification')) ?>"></div>
                                    <div class="col-md-1 col-12"><label class="form-label small text-muted mb-1 d-md-none"><?= $e(t('Years')) ?></label><input type="number" min="0" max="80" class="form-control form-control-sm" name="key_staff[years_experience][]" value="<?= $e($k['years_experience']) ?>" aria-label="<?= $e(t('Years of experience')) ?>"></div>
                                    <div class="col-md-3 col-12"><label class="form-label small text-muted mb-1 d-md-none"><?= $e(t('Professional reg.')) ?></label><input type="text" class="form-control form-control-sm" name="key_staff[professional_reg][]" value="<?= $e($k['professional_reg']) ?>" maxlength="120" aria-label="<?= $e(t('Professional reg.')) ?>"></div>
                                    <?= $removeBtn ?>
                                </div>
                                <?php endforeach; ?>
                            </div>
                            <template id="cppTpl_key_staff"><div class="row g-2 align-items-end mb-2 cpp-row">
                                <div class="col-md-4 col-12"><label class="form-label small text-muted mb-1 d-md-none"><?= $e(t('Employee')) ?></label><select class="form-select form-select-sm cpp-emp" name="key_staff[employee_id][]" aria-label="<?= $e(t('Employee')) ?>"><option value=""></option></select></div>
                                <div class="col-md-3 col-12"><label class="form-label small text-muted mb-1 d-md-none"><?= $e(t('Qualification')) ?></label><input type="text" class="form-control form-control-sm" name="key_staff[qualification][]" maxlength="190" aria-label="<?= $e(t('Qualification')) ?>"></div>
                                <div class="col-md-1 col-12"><label class="form-label small text-muted mb-1 d-md-none"><?= $e(t('Years')) ?></label><input type="number" min="0" max="80" class="form-control form-control-sm" name="key_staff[years_experience][]" aria-label="<?= $e(t('Years of experience')) ?>"></div>
                                <div class="col-md-3 col-12"><label class="form-label small text-muted mb-1 d-md-none"><?= $e(t('Professional reg.')) ?></label><input type="text" class="form-control form-control-sm" name="key_staff[professional_reg][]" maxlength="120" aria-label="<?= $e(t('Professional reg.')) ?>"></div>
                                <?= $removeBtn ?>
                            </div></template>
                            <button type="button" class="btn btn-sm btn-outline-primary cpp-add" data-list="key_staff"><i class="bi bi-plus-circle me-1"></i><?= $e(t('Add employee')) ?></button>
                        </div>
                        <?php endif; ?>

                        <div class="col-12 mt-4">
                            <button type="submit" class="btn btn-primary px-4 py-2"><i class="bi bi-save me-2"></i><?= $e(t('Save print details')) ?></button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
        <script>
        (function () {
            var form = document.getElementById('cppForm');
            if (!form) return;
            function initEmp(sel) {
                if (!window.jQuery || !jQuery.fn.select2 || jQuery(sel).hasClass('select2-hidden-accessible')) return;
                jQuery(sel).select2({
                    theme: 'bootstrap-5', width: '100%', allowClear: true, minimumInputLength: 1,
                    placeholder: <?= json_encode(t('Type to search...')) ?>,
                    ajax: { url: <?= json_encode(buildUrl('api/account/search_employees.php')) ?>, dataType: 'json', delay: 300,
                            data: function (p) { return { q: p.term }; }, processResults: function (d) { return { results: d.results || [] }; }, cache: true }
                });
            }
            form.querySelectorAll('select.cpp-emp').forEach(initEmp);
            form.addEventListener('click', function (ev) {
                var add = ev.target.closest('.cpp-add');
                if (add) {
                    var tpl = document.getElementById('cppTpl_' + add.dataset.list);
                    var list = form.querySelector('.cpp-list[data-list="' + add.dataset.list + '"]');
                    if (!tpl || !list) return;
                    var row = tpl.content.firstElementChild.cloneNode(true);
                    list.appendChild(row);
                    var emp = row.querySelector('select.cpp-emp');
                    if (emp) initEmp(emp);
                    var first = row.querySelector('input, select');
                    if (first && !emp) first.focus();
                    return;
                }
                var rm = ev.target.closest('.cpp-remove');
                if (rm) {
                    var r = rm.closest('.cpp-row');
                    if (r) { if (window.jQuery) jQuery(r).find('select.cpp-emp.select2-hidden-accessible').select2('destroy'); r.remove(); }
                }
            });
            form.addEventListener('submit', function () {
                var b = form.querySelector('[type="submit"]');
                if (b) { b.disabled = true; b.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>' + <?= json_encode(t('Saving...')) ?>; }
            });
        })();
        </script>
        <?php
    }
}

if (!function_exists('cppRenderPrintModal')) {
    function cppRenderPrintModal(): void
    {
        $e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        $hide = [];
        if (!tenantFeatureEnabled('hr'))     $hide[] = 'staff';
        if (!tenantFeatureEnabled('assets')) $hide[] = 'equipment';
        ?>
        <div class="modal fade" id="cppPrintModal" tabindex="-1" aria-labelledby="cppPrintTitle" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-header bg-primary text-white">
                        <h5 class="modal-title" id="cppPrintTitle"><i class="bi bi-printer me-2"></i><?= $e(t('Print Company Profile')) ?></h5>
                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= $e(t('Close')) ?>"></button>
                    </div>
                    <div class="modal-body">
                        <div class="fw-semibold mb-1"><?= $e(t('Choose what to include')) ?></div>
                        <div class="form-check py-2 border-bottom">
                            <input class="form-check-input" type="checkbox" id="cppOptCover" checked disabled>
                            <label class="form-check-label d-flex justify-content-between" for="cppOptCover"><span><?= $e(t('Cover & who we are')) ?></span><span class="small text-muted"><?= $e(t('Always')) ?></span></label>
                        </div>
                        <?php foreach (cppSections() as $k => $label): if (in_array($k, $hide, true)) continue; ?>
                        <div class="form-check py-2 border-bottom">
                            <input class="form-check-input cpp-opt" type="checkbox" id="cppOpt_<?= $k ?>" value="<?= $k ?>" <?= $k === 'onhold' ? '' : 'checked' ?>>
                            <label class="form-check-label" for="cppOpt_<?= $k ?>"><?= $e(t($label)) ?></label>
                        </div>
                        <?php endforeach; ?>
                        <div class="d-flex align-items-center gap-3 mt-3">
                            <label for="cppPaper" class="form-label mb-0"><?= $e(t('Paper size')) ?></label>
                            <select id="cppPaper" class="form-select w-auto"><option value="a4">A4</option><option value="letter">Letter</option></select>
                        </div>
                        <p class="small text-muted mt-3 mb-0"><?= $e(t('Sections with nothing recorded are left out automatically, and the pages close up so there are no empty spaces.')) ?></p>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= $e(t('Cancel')) ?></button>
                        <button type="button" class="btn btn-primary" id="cppPrintGo"><i class="bi bi-printer me-1"></i><?= $e(t('Print / Save as PDF')) ?></button>
                    </div>
                </div>
            </div>
        </div>
        <script>
        (function () {
            var go = document.getElementById('cppPrintGo');
            if (!go) return;
            go.addEventListener('click', function () {
                var s = [];
                document.querySelectorAll('#cppPrintModal .cpp-opt:checked').forEach(function (c) { s.push(c.value); });
                var url = <?= json_encode(getUrl('company_profile_print')) ?> + '?s=' + encodeURIComponent(s.join(','))
                        + '&paper=' + encodeURIComponent(document.getElementById('cppPaper').value) + '&autoprint=1';
                window.open(url, '_blank');
                var m = bootstrap.Modal.getInstance(document.getElementById('cppPrintModal'));
                if (m) m.hide();
            });
        })();
        </script>
        <?php
    }
}
