<?php
// File: app/bms/tenders/tender_materials.php
// scope-audit: skip — tender materials schedule view; tenders reference customers (no direct project_id); deferred to Phase G-2
require_once __DIR__ . '/../../../roots.php';

autoEnforcePermission('tenders');
$can_edit = canEdit('tenders') || canCreate('tenders');

includeHeader();

$id = isset($_GET['id']) ? intval($_GET['id']) : 0;
$stmt = $pdo->prepare("SELECT tender_id, tender_no FROM tenders WHERE tender_id = ?");
$stmt->execute([$id]);
$tender = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$tender) {
    echo "<div class='container mt-5'><div class='alert alert-danger'>" . t('Tender not found.') . "</div></div>";
    includeFooter();
    exit;
}

$itemsStmt = $pdo->prepare("SELECT * FROM tender_materials WHERE tender_id = ? ORDER BY sort_order, material_id");
$itemsStmt->execute([$id]);
$items = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

$tenderNavActive = 'materials';
?>

<link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet" />
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" />

<div class="container-fluid px-4 mt-4 mb-5">
    <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center mb-3">
        <div class="mb-3 mb-md-0 text-center text-md-start">
            <h2 class="fw-bold text-primary"><i class="bi bi-boxes me-2"></i><?= t('Materials Schedule') ?></h2>
            <p class="text-muted small mb-0"><?= t('Tender No:') ?> <span class="fw-bold text-dark"><?= caseFormat($tender['tender_no']) ?></span></p>
        </div>
        <a href="<?= getUrl('tenders') ?>" class="btn btn-sm btn-outline-primary text-nowrap"><i class="bi bi-arrow-left"></i> <?= t('Back to List') ?></a>
    </div>

    <?php require __DIR__ . '/_tender_nav.php'; ?>

    <div id="materials-message" class="mb-3"></div>

    <p class="text-muted small"><?= t('Pricing estimate for materials this bid will need. Pick an existing catalogue item (including Non-Inventory Products) where one matches, or type a new name — either way it\'s linked to your project\'s material list automatically if this tender is won.') ?></p>

    <form id="materialsForm">
        <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
        <input type="hidden" name="tender_id" value="<?= (int)$id ?>">
        <input type="hidden" name="action" value="SAVE_MATERIALS">

        <div class="card border-0 shadow-sm mb-3">
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0 bms-cards-mobile">
                    <thead class="table-light">
                        <tr>
                            <th style="width:36px;">#</th>
                            <th><?= t('Material') ?></th>
                            <th><?= t('Specification') ?></th>
                            <th style="width:100px;"><?= t('Unit') ?></th>
                            <th style="width:110px;"><?= t('Qty') ?></th>
                            <th style="width:130px;"><?= t('Rate (TZS)') ?></th>
                            <th style="width:140px;" class="text-end"><?= t('Amount') ?></th>
                            <?php if ($can_edit): ?><th style="width:40px;"></th><?php endif; ?>
                        </tr>
                    </thead>
                    <tbody id="materialsBody">
                        <?php if (!$items): ?>
                        <tr class="text-muted"><td colspan="8"><?= t('No materials yet.') ?></td></tr>
                        <?php endif; ?>
                        <?php foreach ($items as $i => $item): $mid = $item['material_id']; ?>
                        <tr data-material-id="<?= $mid ?>">
                            <td><?= $i + 1 ?></td>
                            <td>
                                <select class="form-select form-select-sm material-select2" style="width:100%" data-material-id="<?= $mid ?>">
                                    <?php if ($item['material'] !== ''): ?>
                                    <option value="<?= (int)$item['product_id'] ?>" selected><?= caseFormat($item['material']) ?></option>
                                    <?php endif; ?>
                                </select>
                                <input type="hidden" name="items[<?= $mid ?>][product_id]" class="material-product-id" value="<?= (int)$item['product_id'] ?>">
                                <input type="hidden" name="items[<?= $mid ?>][material]" class="material-name" value="<?= safe_output($item['material'], '') ?>">
                            </td>
                            <td><input type="text" class="form-control form-control-sm" name="items[<?= $mid ?>][specification]" value="<?= safe_output($item['specification'], '') ?>" <?= $can_edit ? '' : 'readonly' ?>></td>
                            <td><input type="text" class="form-control form-control-sm" name="items[<?= $mid ?>][unit]" value="<?= safe_output($item['unit'], '') ?>" <?= $can_edit ? '' : 'readonly' ?>></td>
                            <td><input type="number" step="0.001" class="form-control form-control-sm mat-qty" name="items[<?= $mid ?>][qty]" value="<?= safe_output($item['qty'], '0') ?>" <?= $can_edit ? '' : 'readonly' ?>></td>
                            <td><input type="number" step="0.01" class="form-control form-control-sm mat-rate" name="items[<?= $mid ?>][rate]" value="<?= safe_output($item['rate'], '0') ?>" <?= $can_edit ? '' : 'readonly' ?>></td>
                            <td class="text-end mat-amount fw-bold"><?= number_format((float)$item['amount'], 2) ?></td>
                            <?php if ($can_edit): ?>
                            <td><button type="button" class="btn btn-sm btn-outline-danger" onclick="deleteMaterial(<?= $mid ?>)"><i class="bi bi-x"></i></button></td>
                            <?php endif; ?>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot>
                        <tr class="fw-bold">
                            <td colspan="6" class="text-end">TOTAL</td>
                            <td class="text-end" id="materialsTotal"><?= number_format(array_sum(array_column($items, 'amount')), 2) ?></td>
                            <?php if ($can_edit): ?><td></td><?php endif; ?>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </div>

        <?php if ($can_edit): ?>
        <div class="d-flex flex-wrap gap-2 mb-4">
            <button type="button" class="btn btn-outline-primary" onclick="addMaterial()"><i class="bi bi-plus-circle"></i> <?= t('Add Material') ?></button>
            <button type="submit" class="btn btn-primary"><i class="bi bi-check-circle"></i> <?= t('Save Schedule') ?></button>
        </div>
        <?php endif; ?>
    </form>
</div>

<script>
const MATERIALS_API = '<?= buildUrl('api/tender_materials.php') ?>';
const TENDER_ID = <?= (int)$id ?>;

function materialsMessage(type, text) {
    $('#materials-message').html(`<div class="alert alert-${type} py-2">${text}</div>`);
}

function initMaterialSelect2($el) {
    $el.select2({
        theme: 'bootstrap-5',
        placeholder: <?= tj('Type or pick a material...') ?>,
        allowClear: true,
        width: '100%',
        tags: true,
        ajax: {
            url: MATERIALS_API,
            dataType: 'json',
            delay: 250,
            data: params => ({ action: 'SEARCH_PRODUCTS', term: params.term || '' }),
            processResults: data => ({
                results: (data.products || []).map(p => ({ id: p.product_id, text: p.product_name }))
            })
        }
    }).on('change', function () {
        // Deliberately NOT select2:select/select2:unselect — confirmed live
        // (browser click-through) that Select2 4.1.0-rc.0 does not fire
        // select2:select at all when the chosen option is a newly-created
        // tag (only when picking a real ajax-returned result), even though
        // the value/display update correctly. `change` + `.select2('data')`
        // is Select2's own documented robust pattern for exactly this
        // inconsistency — it fires for every value change regardless of how
        // the option originated.
        const row = $(this).closest('tr');
        const selected = $(this).select2('data')[0];
        if (!selected) {
            row.find('.material-product-id').val('');
            row.find('.material-name').val('');
            return;
        }
        // A real catalogue hit has a numeric id from the DB and no newTag
        // flag; a free-typed tag's id equals its own text (Select2's tag
        // behaviour) and carries newTag === true — only the former is a
        // real product_id.
        const isCatalogueItem = !selected.newTag && selected.id && String(parseInt(selected.id, 10)) === String(selected.id);
        row.find('.material-product-id').val(isCatalogueItem ? selected.id : '');
        row.find('.material-name').val(selected.text);
    });
}

function recalcMaterialsTotal() {
    let total = 0;
    document.querySelectorAll('#materialsBody tr[data-material-id]').forEach(tr => {
        const qty = parseFloat(tr.querySelector('.mat-qty')?.value || 0);
        const rate = parseFloat(tr.querySelector('.mat-rate')?.value || 0);
        const amount = qty * rate;
        tr.querySelector('.mat-amount').textContent = amount.toLocaleString(undefined, {minimumFractionDigits:2, maximumFractionDigits:2});
        total += amount;
    });
    document.getElementById('materialsTotal').textContent = total.toLocaleString(undefined, {minimumFractionDigits:2, maximumFractionDigits:2});
}

document.addEventListener('input', function (e) {
    if (e.target.matches('.mat-qty, .mat-rate')) recalcMaterialsTotal();
});

function addMaterial() {
    $.post(MATERIALS_API, { action: 'ADD_ITEM', tender_id: TENDER_ID, _csrf: '<?= csrf_token() ?>' }, function (res) {
        if (res.success) { location.reload(); } else { materialsMessage('danger', res.message); }
    }, 'json');
}

function deleteMaterial(materialId) {
    $.post(MATERIALS_API, { action: 'DELETE_ITEM', tender_id: TENDER_ID, material_id: materialId, _csrf: '<?= csrf_token() ?>' }, function (res) {
        if (res.success) { location.reload(); } else { materialsMessage('danger', res.message); }
    }, 'json');
}

function syncMaterialHiddenFieldsFromSelect2() {
    // Belt-and-suspenders: force every row's hidden fields to match its
    // Select2's actual current selection right before submit, instead of
    // relying solely on the 'change' handler having fired during
    // interaction. Confirmed live (browser click-through) that Select2
    // 4.1.0-rc.0 can leave a newly-created tag selected on screen without
    // ever emitting select2:select/select2:unselect/change for it — this
    // re-derives the truth from .select2('data') at the one moment that
    // actually matters, so a missed event can never silently save a blank
    // material name.
    $('.material-select2').each(function () {
        const row = $(this).closest('tr');
        const selected = $(this).select2('data')[0];
        if (!selected) {
            row.find('.material-product-id').val('');
            row.find('.material-name').val('');
            return;
        }
        const isCatalogueItem = !selected.newTag && selected.id && String(parseInt(selected.id, 10)) === String(selected.id);
        row.find('.material-product-id').val(isCatalogueItem ? selected.id : '');
        row.find('.material-name').val(selected.text);
    });
}

$('#materialsForm').on('submit', function (e) {
    e.preventDefault();
    syncMaterialHiddenFieldsFromSelect2();
    const $btn = $(this).find('[type="submit"]');
    const orig = $btn.html();
    $btn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm"></span> '+<?= tj('Saving...') ?>+'');

    $.ajax({
        url: MATERIALS_API,
        method: 'POST',
        data: $(this).serialize(),
        dataType: 'json',
        success: function (res) {
            if (res.success) { materialsMessage('success', res.message); recalcMaterialsTotal(); }
            else { materialsMessage('danger', res.message); }
        },
        error: function () { materialsMessage('danger', 'Server error. Please try again.'); },
        complete: function () { $btn.prop('disabled', false).html(orig); }
    });
});

$(document).ready(function () {
    $('.material-select2').each(function () { initMaterialSelect2($(this)); });
    recalcMaterialsTotal();
});
</script>

<?php includeFooter(); ?>
