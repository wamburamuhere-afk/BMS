<?php
// File: product_edit.php
ob_start();
require_once 'header.php';

// Phase 5d — enforce view permission first (admin auto-bypass), then check edit
autoEnforcePermission('products');

// Check if product ID is provided
if (!isset($_GET['id'])) {
    bmsFlashRedirect(getUrl('products'), 'error', t('Invalid Product ID'));
    exit();
}

$product_id = intval($_GET['id']);

// Check user role for product editing permissions
requireEditPermission('products');

// Get current user info
$user_id = $_SESSION['user_id'];

// Get product details
try {
    $stmt = $pdo->prepare("SELECT * FROM products WHERE product_id = ?");
    $stmt->execute([$product_id]);
    $product = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$product) {
        bmsFlashRedirect(getUrl('products'), 'error', t('Product not found'));
        exit();
    }

    // The form shows (and re-posts) the wholesale price POS really charges — the
    // Wholesale price-group override — so saving other fields never writes a
    // stale legacy value back over it (api/update_product.php syncs the group).
    require_once ROOT_DIR . '/core/pos_price_groups.php';
    $product['wholesale_price'] = number_format(effectiveWholesalePrice($pdo, (int)$product_id, $product['wholesale_price']) ?? 0, 2, '.', '');

    // Phase D — project-scope gate
    $prod_project_id = $product['project_id'] ?? null;
    if (!empty($prod_project_id) && function_exists('userCan') && !userCan('project', (int)$prod_project_id)) {
        bmsFlashRedirect(getUrl('products'), 'error', t('Access denied: this product is not in your project scope'));
        exit();
    }

} catch (PDOException $e) {
    bmsFlashRedirect(getUrl('products'), 'error', t('Database error'));
    exit();
}

// Get data for dropdowns
try {
    $categories = $pdo->query("SELECT category_id, category_name, parent_id FROM categories WHERE status = 'active' AND type = 'product' ORDER BY category_name")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $categories = [];
}

try {
    $brands = $pdo->query("SELECT brand_id, brand_name FROM brands WHERE status = 'active' ORDER BY brand_name")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $brands = [];
}

try {
    $tax_rates = $pdo->query("SELECT rate_id, rate_name, rate_percentage FROM tax_rates WHERE status = 'active' ORDER BY rate_name")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $tax_rates = [];
}

try {
    // Shared helper — also respects the user's direct warehouse grant
    // (Phase 6, pos_upgrade_plan.md), not just project membership.
    require_once ROOT_DIR . '/core/warehouse_scope.php';
    $warehouses = warehousesForSelect($pdo);
} catch (PDOException $e) {
    $warehouses = [];
}

// Simple POS (products_simple_pos_plan.md §5): the same fields hidden on
// Create are hidden here too — but since Edit deals with an EXISTING record,
// every hidden field round-trips its current value via a hidden input
// instead of being omitted, so saving never silently clears real data.
$simpleProductForm = posSimpleModeEnabled() && !advancedProductEnabled();
$showShopPicker = count($warehouses) > 1;

// Phase 30 (pos_upgrade_plan.md §9) — Kitchen station + Modifier Groups,
// only relevant behind the restaurant_pos entitlement. Kitchen stations are
// warehouse-scoped but products are a company-wide catalog, so every
// station across every restaurant/hybrid warehouse the user can see is
// offered, labeled with its own warehouse — the admin picks the one
// specific station this product routes to.
$restaurant_pos_entitled = canView('restaurant_pos');
$kitchen_stations = [];
$modifier_groups = [];
$product_modifier_group_ids = [];
if ($restaurant_pos_entitled) {
    try {
        require_once ROOT_DIR . '/core/restaurant_scope.php';
        $restaurant_warehouses = restaurantWarehousesForSelect($pdo);
        if (!empty($restaurant_warehouses)) {
            $whIds = array_map(fn($w) => (int)$w['warehouse_id'], $restaurant_warehouses);
            $ph = implode(',', array_fill(0, count($whIds), '?'));
            $stmt = $pdo->prepare("
                SELECT ks.station_id, ks.name, w.warehouse_name
                FROM kitchen_stations ks
                JOIN warehouses w ON w.warehouse_id = ks.warehouse_id
                WHERE ks.warehouse_id IN ($ph) AND ks.status = 'active'
                ORDER BY w.warehouse_name, ks.name
            ");
            $stmt->execute($whIds);
            $kitchen_stations = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
        $modifier_groups = $pdo->query("SELECT group_id, name FROM modifier_groups WHERE status = 'active' ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
        $linkStmt = $pdo->prepare("SELECT group_id FROM product_modifier_groups WHERE product_id = ?");
        $linkStmt->execute([$product_id]);
        $product_modifier_group_ids = array_map('intval', $linkStmt->fetchAll(PDO::FETCH_COLUMN));
    } catch (PDOException $e) {
        $kitchen_stations = [];
        $modifier_groups = [];
    }
}

// Phase 31 (pos_upgrade_plan.md §8) — Product Variants. A variant is a
// normal products row (parent_product_id + variant_attributes JSON), so
// this is just two extra lookups: is THIS product itself a variant child
// (show read-only parent info, no generator), or does it have variant
// children of its own (show them + the attribute-builder generator)?
$pos_advanced_entitled = canView('pos_advanced');
$variant_parent = null;
$variant_children = [];
if ($pos_advanced_entitled && !$product['is_service']) {
    try {
        if (!empty($product['parent_product_id'])) {
            $pStmt = $pdo->prepare("SELECT product_id, product_name FROM products WHERE product_id = ?");
            $pStmt->execute([(int)$product['parent_product_id']]);
            $variant_parent = $pStmt->fetch(PDO::FETCH_ASSOC);
        } else {
            $cStmt = $pdo->prepare("
                SELECT product_id, product_name, sku, selling_price, cost_price, status, variant_attributes
                FROM products WHERE parent_product_id = ? ORDER BY product_name
            ");
            $cStmt->execute([$product_id]);
            $variant_children = $cStmt->fetchAll(PDO::FETCH_ASSOC);
        }
    } catch (PDOException $e) {
        $variant_parent = null;
        $variant_children = [];
    }
}

// Fetch current stock per warehouse for this product
$stock_per_warehouse = [];
try {
    $stmt = $pdo->prepare("SELECT warehouse_id, stock_quantity FROM product_stocks WHERE product_id = ?");
    $stmt->execute([$product_id]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $stock_per_warehouse[$row['warehouse_id']] = $row['stock_quantity'];
    }
} catch (PDOException $e) {
    $stock_per_warehouse = [];
}

// Get measurement units
try {
    $units = $pdo->query("SELECT * FROM measurement_units WHERE status = 'active' ORDER BY unit_name")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $units = [];
}

// Helper function
function build_category_tree($categories, $parent_id = 0, $depth = 0, $selected_id = 0) {
    $html = '';
    foreach ($categories as $category) {
        if ($category['parent_id'] == $parent_id) {
            $indent = str_repeat('&nbsp;&nbsp;&nbsp;', $depth);
            $selected = ($category['category_id'] == $selected_id) ? 'selected' : '';
            $html .= '<option value="' . $category['category_id'] . '" ' . $selected . '>' 
                   . $indent . htmlspecialchars($category['category_name']) . '</option>';
            $html .= build_category_tree($categories, $category['category_id'], $depth + 1, $selected_id);
        }
    }
    return $html;
}

// Parse dimensions
$dimensions = explode('×', str_replace(' cm', '', $product['dimensions'] ?? ''));
$dim_length = $dimensions[0] ?? 0;
$dim_width = $dimensions[1] ?? 0;
$dim_height = $dimensions[2] ?? 0;
?>

<script>
const IS_EDIT = true;
const PRODUCT_ID = <?= $product_id ?>;
const RECIPE_STRINGS = {
    recipeLabel: <?= json_encode(t('This is a Recipe (Ingredients)')) ?>,
    comboLabel: <?= json_encode(t('This is a Combo / Bundle Product')) ?>,
    recipeHint: <?= json_encode(t('A recipe has no stock of its own — selling it decrements each ingredient\'s stock instead, all at once.')) ?>,
    comboHint: <?= json_encode(t('A combo has no stock of its own — selling it decrements each component product\'s stock instead, all at once.')) ?>,
    recipeComponents: <?= json_encode(t('Recipe Ingredients')) ?>,
    comboComponents: <?= json_encode(t('Combo Components')) ?>,
};

// Phase 30 (pos_upgrade_plan.md §9) — purely cosmetic relabel of the
// existing Phase 23 combo section when a kitchen station is assigned; the
// underlying is_combo mechanism and its component table are unchanged.
function onKitchenStationChange() {
    const isRecipe = !!$('#kitchen_station_select').val();
    $('#comboToggleLabel').text(isRecipe ? RECIPE_STRINGS.recipeLabel : RECIPE_STRINGS.comboLabel);
    $('#comboToggleHint').text(isRecipe ? RECIPE_STRINGS.recipeHint : RECIPE_STRINGS.comboHint);
    $('#comboComponentsLabel').text(isRecipe ? RECIPE_STRINGS.recipeComponents : RECIPE_STRINGS.comboComponents);
}

// Phase 31 (pos_upgrade_plan.md §8) — Product Variants attribute-builder.
// Purely client-side row bookkeeping; the actual cartesian-product
// generation happens server-side in api/generate_product_variants.php,
// which never trusts anything from here beyond the attribute name/value
// strings themselves.
let variantAttrRowSeq = 0;
function addVariantAttributeRow(name = '', values = '') {
    const rowId = 'va-row-' + (variantAttrRowSeq++);
    const row = $(`
        <div class="row g-2 mb-2 align-items-end" id="${rowId}">
            <div class="col-sm-3">
                <label class="form-label small"><?= json_encode(t('Attribute name')) ?></label>
                <input type="text" class="form-control form-control-sm va-name" placeholder="<?= t('e.g. Size') ?>">
            </div>
            <div class="col-sm-7">
                <label class="form-label small"><?= json_encode(t('Values (comma separated)')) ?></label>
                <input type="text" class="form-control form-control-sm va-values" placeholder="<?= t('e.g. S, M, L') ?>">
            </div>
            <div class="col-sm-2">
                <button type="button" class="btn btn-sm btn-outline-danger w-100" onclick="$('#${rowId}').remove()">
                    <i class="bi bi-trash"></i>
                </button>
            </div>
        </div>
    `);
    row.find('.va-name').val(name);
    row.find('.va-values').val(values);
    $('#variantAttributeRows').append(row);
}

function generateProductVariants(btn) {
    const attributes = {};
    $('#variantAttributeRows > div').each(function () {
        const name = $(this).find('.va-name').val().trim();
        const values = $(this).find('.va-values').val().split(',').map(v => v.trim()).filter(v => v.length);
        if (name && values.length) attributes[name] = values;
    });
    if (Object.keys(attributes).length === 0) {
        $('#variantGenerateMsg').html('<div class="alert alert-warning py-2 mb-0"><?= json_encode(t('Add at least one attribute type with at least one value.')) ?></div>');
        return;
    }

    const orig = btn.innerHTML;
    btn.disabled = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> <?= json_encode(t('Generating...')) ?>';

    $.ajax({
        url: '<?= buildUrl('api/generate_product_variants.php') ?>',
        type: 'POST',
        data: {
            parent_product_id: PRODUCT_ID,
            attributes: JSON.stringify(attributes),
            base_price: $('#variantBasePrice').val(),
            base_cost: $('#variantBaseCost').val(),
            _csrf: <?= json_encode(csrf_token()) ?>
        },
        dataType: 'json',
        success: function (res) {
            if (res.success) {
                Swal.fire({ icon: 'success', title: res.message, timer: 1800, showConfirmButton: false })
                    .then(() => location.reload());
            } else {
                $('#variantGenerateMsg').html('<div class="alert alert-danger py-2 mb-0">' + safeOutput(res.message) + '</div>');
                btn.disabled = false; btn.innerHTML = orig;
            }
        },
        error: function () {
            $('#variantGenerateMsg').html('<div class="alert alert-danger py-2 mb-0"><?= json_encode(t('Server error.')) ?></div>');
            btn.disabled = false; btn.innerHTML = orig;
        }
    });
}

$(document).ready(function() {
    $('.select2-static').each(function() {
        $(this).select2({ theme: 'bootstrap-5', placeholder: <?= tj('Select...') ?>, allowClear: true, width: '100%' });
    });

    // Phase 15 (pos_upgrade_plan.md §8) — Selling Units grid.
    if ($('#sellingUnitsBody').length) {
        loadSellingUnits();
    }

    // Phase 23 (pos_upgrade_plan.md §8) — Combo Components grid.
    if ($('#is_combo_toggle').is(':checked')) {
        loadComboComponents();
    }

    $('#comboComponentModal').on('shown.bs.modal', function () {
        if (!$('#cc_component_select').hasClass('select2-hidden-accessible')) {
            $('#cc_component_select').select2({
                theme: 'bootstrap-5', dropdownParent: $('#comboComponentModal'),
                placeholder: <?= json_encode(t('Search product by name or SKU')) ?>,
                minimumInputLength: 1, width: '100%',
                ajax: {
                    url: '<?= buildUrl('api/search_products.php') ?>',
                    dataType: 'json', delay: 300, cache: true,
                    data: p => ({ q: p.term }),
                    processResults: data => ({ results: data.results })
                }
            });
        }
    });

    $('#comboComponentForm').on('submit', function (e) {
        e.preventDefault();
        const btn = $(this).find('[type="submit"]');
        const orig = btn.html();
        btn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm"></span> ' + <?= json_encode(t('Processing...')) ?>);
        $.ajax({
            url: '<?= buildUrl('api/save_combo_component.php') ?>',
            type: 'POST',
            data: $(this).serialize(),
            dataType: 'json',
            success: function (res) {
                if (res.success) {
                    bootstrap.Modal.getInstance(document.getElementById('comboComponentModal')).hide();
                    loadComboComponents();
                    Swal.fire({ icon: 'success', title: <?= json_encode(t('Saved!')) ?>, text: res.message, timer: 1500, showConfirmButton: false });
                } else {
                    $('#combo-component-message').html('<div class="alert alert-danger py-2 mb-0">' + res.message + '</div>');
                }
            },
            error: function () { $('#combo-component-message').html('<div class="alert alert-danger py-2 mb-0">' + <?= json_encode(t('Server error.')) ?> + '</div>'); },
            complete: function () { btn.prop('disabled', false).html(orig); }
        });
    });

    $('#comboComponentModal').on('hidden.bs.modal', function () {
        $('#comboComponentForm')[0].reset();
        $('#cc_id').val('');
        $('#combo-component-message').html('');
        if ($('#cc_component_select').hasClass('select2-hidden-accessible')) $('#cc_component_select').val(null).trigger('change');
    });

    $('#sellingUnitForm').on('submit', function (e) {
        e.preventDefault();
        const btn = $(this).find('[type="submit"]');
        const orig = btn.html();
        btn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm"></span> ' + <?= json_encode(t('Processing...')) ?>);
        $.ajax({
            url: '<?= buildUrl('api/save_product_unit.php') ?>',
            type: 'POST',
            data: $(this).serialize(),
            dataType: 'json',
            success: function (res) {
                if (res.success) {
                    bootstrap.Modal.getInstance(document.getElementById('sellingUnitModal')).hide();
                    loadSellingUnits();
                    Swal.fire({ icon: 'success', title: <?= json_encode(t('Saved!')) ?>, text: res.message, timer: 1500, showConfirmButton: false });
                } else {
                    $('#selling-unit-message').html('<div class="alert alert-danger py-2 mb-0">' + res.message + '</div>');
                }
            },
            error: function () { $('#selling-unit-message').html('<div class="alert alert-danger py-2 mb-0">' + <?= json_encode(t('Server error.')) ?> + '</div>'); },
            complete: function () { btn.prop('disabled', false).html(orig); }
        });
    });

    $('#sellingUnitModal').on('hidden.bs.modal', function () {
        $('#sellingUnitForm')[0].reset();
        $('#su_id').val('');
        $('#selling-unit-message').html('');
        $('#sellingUnitModalTitle').text(<?= json_encode(t('Add Selling Unit')) ?>);
    });
});

function openAddSellingUnitModal() {
    new bootstrap.Modal(document.getElementById('sellingUnitModal')).show();
}

function editSellingUnit(id, unitLabel, multiplier, priceOverride) {
    $('#sellingUnitModalTitle').text(<?= json_encode(t('Edit Selling Unit')) ?>);
    $('#su_id').val(id);
    $('#su_unit_label').val(unitLabel);
    $('#su_multiplier').val(multiplier);
    $('#su_price').val(priceOverride !== null ? priceOverride : '');
    new bootstrap.Modal(document.getElementById('sellingUnitModal')).show();
}

function loadSellingUnits() {
    $.getJSON('<?= buildUrl('api/get_product_units.php') ?>', { product_id: PRODUCT_ID }, function (res) {
        if (!res.success || !res.data.length) {
            $('#sellingUnitsBody').html('<tr><td colspan="4" class="text-center text-muted py-3">' + <?= json_encode(t('No records found')) ?> + '</td></tr>');
            return;
        }
        let html = '';
        res.data.forEach(u => {
            html += `<tr>
                <td>${safeOutput(u.unit_label)}</td>
                <td>${u.base_unit_multiplier}</td>
                <td>${u.unit_price_override !== null ? Number(u.unit_price_override).toLocaleString() : '<span class="text-muted">—</span>'}</td>
                <td class="text-center">
                    <div class="dropdown">
                        <button class="btn btn-sm btn-outline-secondary" type="button" data-bs-toggle="dropdown"><i class="bi bi-three-dots"></i></button>
                        <ul class="dropdown-menu dropdown-menu-end">
                            <li><button class="dropdown-item" onclick="editSellingUnit(${u.id}, ${JSON.stringify(u.unit_label)}, ${u.base_unit_multiplier}, ${u.unit_price_override})"><i class="bi bi-pencil me-2"></i>${<?= json_encode(t('Edit')) ?>}</button></li>
                            <li><button class="dropdown-item text-danger" onclick="deleteSellingUnit(${u.id})"><i class="bi bi-trash me-2"></i>${<?= json_encode(t('Remove')) ?>}</button></li>
                        </ul>
                    </div>
                </td>
            </tr>`;
        });
        $('#sellingUnitsBody').html(html);
    });
}

function openAddComboComponentModal() {
    new bootstrap.Modal(document.getElementById('comboComponentModal')).show();
}

function loadComboComponents() {
    $.getJSON('<?= buildUrl('api/get_combo_components.php') ?>', { product_id: PRODUCT_ID }, function (res) {
        if (!res.success || !res.data.length) {
            $('#comboComponentsBody').html('<tr><td colspan="3" class="text-center text-muted py-3">' + <?= json_encode(t('No records found')) ?> + '</td></tr>');
            return;
        }
        let html = '';
        res.data.forEach(c => {
            html += `<tr>
                <td>${safeOutput(c.product_name)} <small class="text-muted">${safeOutput(c.sku || '')}</small></td>
                <td>${c.qty_per_unit}</td>
                <td class="text-center">
                    <button class="btn btn-sm btn-outline-danger" onclick="deleteComboComponent(${c.id})"><i class="bi bi-trash"></i></button>
                </td>
            </tr>`;
        });
        $('#comboComponentsBody').html(html);
    });
}

function deleteComboComponent(id) {
    Swal.fire({
        title: <?= json_encode(t('Delete?')) ?>,
        icon: 'warning', showCancelButton: true, confirmButtonColor: '#dc3545',
        confirmButtonText: <?= json_encode(t('Yes, Delete')) ?>
    }).then(r => {
        if (!r.isConfirmed) return;
        $.post('<?= buildUrl('api/delete_combo_component.php') ?>', { id: id, _csrf: <?= json_encode(csrf_token()) ?> }, function (res) {
            if (res.success) { loadComboComponents(); }
            else { Swal.fire({ icon: 'error', title: <?= json_encode(t('Error')) ?>, text: res.message }); }
        }, 'json');
    });
}

function deleteSellingUnit(id) {
    Swal.fire({
        title: <?= json_encode(t('Delete?')) ?>,
        icon: 'warning', showCancelButton: true, confirmButtonColor: '#dc3545',
        confirmButtonText: <?= json_encode(t('Yes, Delete')) ?>
    }).then(r => {
        if (!r.isConfirmed) return;
        $.post('<?= buildUrl('api/delete_product_unit.php') ?>', { id: id, _csrf: <?= json_encode(csrf_token()) ?> }, function (res) {
            if (res.success) { loadSellingUnits(); }
            else { Swal.fire({ icon: 'error', title: <?= json_encode(t('Error')) ?>, text: res.message }); }
        }, 'json');
    });
}
</script>

<style>
/* Mobile Responsive Adjustments */
@media (max-width: 768px) {
    .container-fluid {
        padding-left: 10px !important;
        padding-right: 10px !important;
        overflow-x: hidden !important;
    }
    
    h2 { font-size: 1.25rem !important; }
    
    .card-body {
        padding: 1rem !important;
    }
    
    .nav-pills.custom-tabs {
        display: flex !important;
        flex-wrap: wrap !important;
    }
    
    .nav-pills.custom-tabs .nav-item {
        flex: 1 0 0 !important;
        max-width: 25% !important;
    }
    
    .nav-pills.custom-tabs .nav-link {
        padding: 0.65rem 0.2rem !important;
        font-size: 0.65rem !important;
        word-break: break-word !important;
        display: flex !important;
        flex-direction: column !important;
        align-items: center !important;
        justify-content: center !important;
        min-height: 55px !important;
        border-bottom: 2px solid #eee !important;
        line-height: 1.1 !important;
    }
    
    .nav-pills.custom-tabs .nav-link i {
        font-size: 1rem !important;
        margin-right: 0 !important;
        margin-bottom: 4px !important;
    }
    
    .nav-pills.custom-tabs .nav-link.active {
        border-bottom: 2px solid var(--primary) !important;
    }
}
</style>

<div class="container-fluid mt-4">
    <!-- Page Header -->
    <div class="row mb-4">
        <div class="col-12">
            <div class="d-flex justify-content-between align-items-center bg-primary p-3 rounded shadow-sm">
                <div>
                    <h2 class="fw-bold text-white mb-0"><i class="bi bi-pencil-square text-white"></i> <?= t('Edit') ?> <?= $product['is_service'] == 1 ? t('Service') : t('Product') ?></h2>
                    <p class="text-white mb-0 opacity-75"><?= $product['is_service'] == 1 ? t('Update service information and details') : t('Update product information and details') ?></p>
                </div>
                <!-- Desktop Actions -->
                <div class="d-none d-md-flex gap-2">
                    <a href="<?= $product['is_service'] == 1 ? getUrl('services') : getUrl('products') ?>" class="btn btn-light border px-4">
                        <i class="bi bi-arrow-left"></i> <?= t('Back') ?>
                    </a>
                    <button type="submit" form="productForm" class="btn btn-primary px-4 shadow-sm">
                        <i class="bi bi-check-circle"></i> <?= $product['is_service'] == 1 ? t('Update Service') : t('Update Product') ?>
                    </button>
                </div>

                <!-- Mobile Actions (Dropdown) -->
                <div class="d-flex d-md-none ms-auto">
                    <div class="dropdown">
                        <button class="btn btn-light btn-sm dropdown-toggle shadow-sm px-3 fw-bold" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                            <i class="bi bi-gear-fill me-1"></i> <?= t('Actions') ?>
                        </button>
                        <ul class="dropdown-menu dropdown-menu-end shadow border-0" style="z-index: 1060;">
                            <li>
                                <a class="dropdown-item py-2" href="<?= $product['is_service'] == 1 ? getUrl('services') : getUrl('products') ?>">
                                    <i class="bi bi-arrow-left text-secondary me-2"></i> <?= $product['is_service'] == 1 ? t('Back to Services') : t('Back to List') ?>
                                </a>
                            </li>
                            <li><hr class="dropdown-divider"></li>
                            <li>
                                <button type="button" class="dropdown-item py-2 text-primary fw-bold" onclick="$('#productForm').submit()">
                                    <i class="bi bi-check-circle me-2"></i> <?= $product['is_service'] == 1 ? t('Update Service') : t('Update Product') ?>
                                </button>
                            </li>
                        </ul>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Main Navigation Tabs -->
    <div class="card border-0 shadow-sm overflow-hidden mb-4">
        <?php if (!$simpleProductForm): ?>
        <div class="card-header bg-white p-0 border-bottom">
            <ul class="nav nav-pills custom-tabs nav-justified" id="productTabs" role="tablist">
                <li class="nav-item" role="presentation">
                    <button class="nav-link active py-3 rounded-0" id="general-tab" data-bs-toggle="tab" data-bs-target="#general" type="button" role="tab">
                        <i class="bi bi-info-circle me-2"></i> <?= t('General Info') ?>
                    </button>
                </li>
                <li class="nav-item" role="presentation">
                    <button class="nav-link py-3 rounded-0" id="pricing-tab" data-bs-toggle="tab" data-bs-target="#pricing" type="button" role="tab">
                        <i class="bi bi-cash-stack me-2"></i> <?= t('Pricing & Profit') ?>
                    </button>
                </li>
                <li class="nav-item" role="presentation">
                    <button class="nav-link py-3 rounded-0" id="inventory-tab" data-bs-toggle="tab" data-bs-target="#inventory" type="button" role="tab">
                        <i class="bi bi-boxes me-2"></i> <?= t('Inventory & Stock') ?>
                    </button>
                </li>
                <li class="nav-item" role="presentation">
                    <button class="nav-link py-3 rounded-0" id="advanced-tab" data-bs-toggle="tab" data-bs-target="#advanced" type="button" role="tab">
                        <i class="bi bi-gear me-2"></i> <?= t('Advanced Details') ?>
                    </button>
                </li>
            </ul>
        </div>
        <?php endif; ?>

        <div class="card-body p-4 pt-5">
            <div id="form-message" class="mb-4"></div>

            <form id="productForm" enctype="multipart/form-data">

                <input type="hidden" name="is_service" value="<?= $product['is_service'] ? '1' : '0' ?>">
                <input type="hidden" name="track_inventory" value="<?= $product['track_inventory'] ? '1' : '0' ?>">

                <?php if ($simpleProductForm): ?>
                <!-- Simple POS — single-section Edit Product form, mirrors product_create.php's
                     simple section field-for-field (products_simple_pos_plan.md §5). Wholesale
                     Price and a relabeled "Retail Price" now both show here AND on Create, in the
                     same 3-column Buying/Wholesale/Retail layout as the POS Restock modal
                     (2026-09-18 request). Every field the full form collects but this one doesn't
                     still round-trips via a hidden input below, so update_product.php's
                     full-overwrite update never silently wipes it. -->
                <div class="row g-4">
                    <div class="col-md-8">
                        <div class="row g-3">
                            <div class="col-md-12">
                                <label for="product_name" class="form-label fw-bold"><?= t('Product Name') ?> <span class="text-danger">*</span></label>
                                <input type="text" class="form-control form-control-lg bg-light border-0 py-3" id="product_name" name="product_name"
                                       placeholder="<?= t('e.g. Royco Soup Cubes') ?>" value="<?= safe_output($product['product_name']) ?>" required>
                            </div>

                            <div class="col-md-12 mt-4">
                                <label for="category_id" class="form-label fw-bold"><?= t('Category') ?></label>
                                <div class="input-group">
                                    <select class="form-select bg-light border-0 py-2 select2-static" id="category_id" name="category_id">
                                        <option value=""><?= t('Select Category') ?></option>
                                        <?= build_category_tree($categories, 0, 0, $product['category_id']) ?>
                                    </select>
                                    <button type="button" class="btn btn-outline-primary border-0 bg-light-primary" onclick="showQuickCategoryModal()">
                                        <i class="bi bi-plus-lg"></i>
                                    </button>
                                </div>
                            </div>

                            <!-- Buying / Wholesale / Retail — same 3-column layout as the POS Restock modal -->
                            <div class="col-md-4 mt-4">
                                <label for="cost_price" class="form-label fw-bold"><?= t('Buying Price') ?> <span class="text-danger">*</span></label>
                                <div class="input-group">
                                    <span class="input-group-text bg-white border-0"><?= htmlspecialchars(bmsCompanyCurrency()) ?></span>
                                    <input type="number" class="form-control bg-light border-0" id="cost_price" name="cost_price"
                                           min="0" step="0.01" value="<?= $product['cost_price'] ?>" required onkeyup="calculateMarkup()">
                                </div>
                            </div>
                            <div class="col-md-4 mt-4">
                                <label for="wholesale_price" class="form-label fw-bold"><?= t('Wholesale Price') ?></label>
                                <div class="input-group">
                                    <span class="input-group-text bg-white border-0"><?= htmlspecialchars(bmsCompanyCurrency()) ?></span>
                                    <input type="number" class="form-control bg-light border-0" id="wholesale_price" name="wholesale_price"
                                           min="0" step="0.01" value="<?= $product['wholesale_price'] ?>">
                                </div>
                            </div>
                            <div class="col-md-4 mt-4">
                                <label for="selling_price" class="form-label fw-bold"><?= t('Retail Price') ?> <span class="text-danger">*</span></label>
                                <div class="input-group border border-primary rounded-3 overflow-hidden shadow-sm">
                                    <span class="input-group-text bg-white border-0 text-primary fw-bold"><?= htmlspecialchars(bmsCompanyCurrency()) ?></span>
                                    <input type="number" class="form-control border-0 fw-bold" id="selling_price" name="selling_price"
                                           min="0" step="0.01" value="<?= $product['selling_price'] ?>" required onkeyup="calculateMarkup(); calculateMinSellingPrice();">
                                </div>
                            </div>
                            <input type="hidden" id="discount_rate" name="discount_rate" value="<?= $product['discount_rate'] ?>">
                            <input type="hidden" id="min_selling_price" name="min_selling_price" value="<?= $product['min_selling_price'] ?>">

                            <div class="col-md-6 mt-4">
                                <label for="unit" class="form-label fw-bold"><?= t('Unit of Measure') ?> <span class="text-danger">*</span></label>
                                <div class="input-group">
                                    <input type="text" class="form-control bg-light border-0 py-2" name="unit" id="unit" list="unit_list"
                                           placeholder="<?= t('e.g. pcs, kg, Box') ?>" required value="<?= safe_output($product['unit']) ?>" onchange="updateUnitLabels()">
                                    <datalist id="unit_list">
                                        <?php foreach ($units as $u): ?>
                                            <option value="<?= htmlspecialchars($u['unit_code']) ?>"><?= htmlspecialchars($u['unit_name']) ?></option>
                                        <?php endforeach; ?>
                                    </datalist>
                                    <button class="btn btn-outline-primary border-0 bg-light" type="button" onclick="showQuickAddUnit()" title="<?= t('Add to Database') ?>">
                                        <i class="bi bi-plus-lg"></i>
                                    </button>
                                </div>
                            </div>

                            <?php if (!$product['is_service'] && !empty($warehouses) && !$showShopPicker): ?>
                            <div class="col-md-6 mt-4">
                                <label class="form-label fw-bold"><?= t('Stock Quantity') ?></label>
                                <div class="input-group">
                                    <input type="number" class="form-control bg-light border-0"
                                           name="stock[<?= (int)$warehouses[0]['warehouse_id'] ?>]"
                                           value="<?= $stock_per_warehouse[$warehouses[0]['warehouse_id']] ?? 0 ?>"
                                           placeholder="0" min="0">
                                    <span class="input-group-text unit-label"><?= htmlspecialchars($product['unit']) ?></span>
                                </div>
                            </div>
                            <?php elseif (!$product['is_service'] && !empty($warehouses)): ?>
                            <div class="col-md-12 mt-4 p-3 bg-white border rounded">
                                <h6 class="fw-bold border-bottom pb-2 mb-3 text-primary">
                                    <i class="bi bi-box-seam me-2"></i> <?= wLabel('CURRENT STOCK (Per Warehouse)', 'CURRENT STOCK (Per Shop)') ?>
                                </h6>
                                <p class="text-muted small mb-3"><?= wLabel('Edit stock quantities per warehouse below. Changes are recorded as stock adjustments automatically.', 'Edit stock quantities per shop below. Changes are recorded as stock adjustments automatically.') ?></p>
                                <div class="table-responsive">
                                    <table class="table table-sm table-hover border">
                                        <thead class="table-light">
                                            <tr>
                                                <th><?= wLabel('Store / Warehouse Name', 'Shop Name') ?></th>
                                                <th style="width:200px;" class="text-center"><?= t('Available Quantity') ?></th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($warehouses as $wh): ?>
                                            <tr>
                                                <td class="align-middle fw-semibold"><?= caseFormat($wh['warehouse_name']) ?></td>
                                                <td>
                                                    <div class="input-group input-group-sm">
                                                        <input type="number" class="form-control text-center"
                                                               name="stock[<?= $wh['warehouse_id'] ?>]"
                                                               value="<?= $stock_per_warehouse[$wh['warehouse_id']] ?? 0 ?>"
                                                               placeholder="0" min="0">
                                                        <span class="input-group-text unit-label"><?= htmlspecialchars($product['unit']) ?></span>
                                                    </div>
                                                </td>
                                            </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                            <?php endif; ?>

                            <!-- 2026-09-18 request: a real, optional "Low Stock" threshold —
                                 previously hidden entirely for Simple POS. Maps to
                                 min_stock_level, the exact column dashboard.php's own System
                                 Alerts widget + "Low Stock" KPI card already compare available
                                 stock against — so setting this is what actually turns that
                                 notification on for this product (0 = off, matching before). -->
                            <div class="col-md-6 mt-4">
                                <label for="min_stock_level" class="form-label fw-bold small text-muted"><?= t('Low Stock Alert') ?></label>
                                <div class="input-group">
                                    <input type="number" class="form-control bg-light border-0" id="min_stock_level" name="min_stock_level" min="0" step="0.001" value="<?= $product['min_stock_level'] ?>">
                                    <span class="input-group-text bg-light unit-label"><?= htmlspecialchars($product['unit']) ?></span>
                                </div>
                                <small class="text-muted"><?= t('Get notified when stock falls to or below this level. Leave 0 for no alert.') ?></small>
                            </div>
                        </div>
                    </div>

                    <div class="col-md-4 border-start ps-xxl-5">
                        <div class="mb-4">
                            <label class="form-label fw-bold"><?= t('Product Image') ?></label>
                            <div id="imagePreview" class="border rounded-4 p-3 mb-3 d-flex align-items-center justify-content-center <?= !empty($product['image_url']) ? 'bg-white' : 'bg-light shadow-inner' ?>" style="height: 220px;">
                                <?php if (!empty($product['image_url'])): ?>
                                <div class="position-relative w-100 h-100 d-flex align-items-center justify-content-center">
                                    <img src="<?= safe_output($product['image_url']) ?>" class="img-fluid rounded shadow-sm" style="max-height: 100%; object-fit: contain;">
                                    <button type="button" class="btn btn-danger btn-sm position-absolute top-0 end-0 m-2 rounded-circle" onclick="removeImage(event)">
                                        <i class="bi bi-x"></i>
                                    </button>
                                </div>
                                <?php else: ?>
                                <div class="text-center opacity-50">
                                    <i class="bi bi-image-fill display-3"></i>
                                    <p class="small mt-2"><?= t('Drop here or Click to Upload') ?></p>
                                </div>
                                <?php endif; ?>
                            </div>
                            <input type="file" class="form-control visually-hidden" id="product_image" name="product_image"
                                   accept="image/*" onchange="previewImage(event)">
                            <button type="button" class="btn btn-light border w-100 rounded-pill py-2" onclick="document.getElementById('product_image').click()">
                                <i class="bi bi-upload me-1"></i> <?= t('Choose Image') ?>
                            </button>
                        </div>

                        <div class="mb-3 p-3 bg-light rounded-4">
                            <label class="form-label fw-bold"><?= t('Status') ?></label>
                            <div class="d-flex flex-column gap-2">
                                <div class="form-check custom-radio">
                                    <input class="form-check-input" type="radio" name="status" id="status_active" value="active" <?= $product['status'] == 'active' ? 'checked' : '' ?>>
                                    <label class="form-check-label" for="status_active"><?= t('Active') ?> <span class="text-muted small">(<?= t('Visible in Sales') ?>)</span></label>
                                </div>
                                <div class="form-check custom-radio">
                                    <input class="form-check-input" type="radio" name="status" id="status_inactive" value="inactive" <?= $product['status'] == 'inactive' ? 'checked' : '' ?>>
                                    <label class="form-check-label" for="status_inactive"><?= t('Inactive') ?> <span class="text-muted small">(<?= t('Draft') ?>)</span></label>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <input type="hidden" name="sku" value="<?= safe_output($product['sku']) ?>">
                <input type="hidden" name="barcode" value="<?= safe_output($product['barcode']) ?>">
                <input type="hidden" name="barcode_symbology" value="<?= safe_output($product['barcode_symbology'] ?: 'CODE128') ?>">
                <input type="hidden" name="description" value="<?= safe_output($product['description']) ?>">
                <input type="hidden" name="tax_id" value="<?= safe_output($product['tax_id']) ?>">
                <?php if ($product['is_taxable']): ?>
                <input type="hidden" name="is_taxable" value="1">
                <?php endif; ?>
                <input type="hidden" name="reorder_level" value="<?= $product['reorder_level'] ?>">
                <input type="hidden" name="max_stock_level" value="<?= $product['max_stock_level'] ?>">
                <input type="hidden" id="weight" name="weight" value="<?= $product['weight'] ?>">
                <input type="hidden" id="dim_length" name="dim_length" value="<?= $dim_length ?>">
                <input type="hidden" id="dim_width" name="dim_width" value="<?= $dim_width ?>">
                <input type="hidden" id="dim_height" name="dim_height" value="<?= $dim_height ?>">
                <?php if (!empty($product['is_combo'])): ?>
                <input type="hidden" name="is_combo" value="1">
                <?php endif; ?>
                <input type="hidden" name="brand_id" value="<?= safe_output($product['brand_id']) ?>">
                <input type="hidden" name="manufacturer" value="<?= safe_output($product['manufacturer']) ?>">
                <input type="hidden" name="model" value="<?= safe_output($product['model']) ?>">
                <input type="hidden" name="serial_number" value="<?= safe_output($product['serial_number']) ?>">
                <input type="hidden" name="warranty_period" value="<?= $product['warranty_period'] ?>">
                <input type="hidden" name="warranty_unit" value="<?= safe_output($product['warranty_unit'] ?? '') ?>">
                <input type="hidden" name="guarantee_period" value="<?= safe_output($product['guarantee_period'] ?? '', '') ?>">
                <input type="hidden" name="guarantee_unit" value="<?= safe_output($product['guarantee_unit'] ?? '') ?>">
                <input type="hidden" name="expiry_days" value="<?= $product['expiry_days'] ?>">

                <div class="d-flex justify-content-end mt-5 pt-4 border-top">
                    <button type="submit" class="btn btn-success px-5 py-2 rounded-pill shadow-sm fw-bold">
                        <i class="bi bi-check-circle-fill me-1"></i> <?= $product['is_service'] == 1 ? t('Update Service') : t('Update Product') ?>
                    </button>
                </div>
                <?php else: ?>
                <div class="tab-content" id="productTabContent">

                    <!-- Tab 1: General Information -->
                    <div class="tab-pane fade show active" id="general" role="tabpanel">

                        <div class="row g-4">
                            <div class="col-md-8">
                                <div class="row g-3">
                                    <div class="col-md-12">
                                        <label for="product_name" class="form-label fw-bold"><?= t('Product Name') ?> <span class="text-danger">*</span></label>
                                        <input type="text" class="form-control form-control-lg bg-light border-0 py-3" id="product_name" name="product_name"
                                               placeholder="<?= t('e.g. Samsung Galaxy S21') ?>" value="<?= safe_output($product['product_name']) ?>" required>
                                    </div>

                                    <?php if (!$simpleProductForm): ?>
                                    <div class="col-md-6 mt-4">
                                        <label for="sku" class="form-label fw-bold text-muted small uppercase"><?= t('SKU (Internal Code)') ?></label>
                                        <div class="input-group">
                                            <input type="text" class="form-control bg-light border-0" id="sku" name="sku"
                                                   value="<?= safe_output($product['sku']) ?>">
                                            <button type="button" class="btn btn-outline-secondary border-0 bg-light" onclick="generateNewSKU()">
                                                <i class="bi bi-arrow-repeat"></i>
                                            </button>
                                        </div>
                                    </div>

                                    <div class="col-md-6 mt-4">
                                        <label for="barcode" class="form-label fw-bold text-muted small"><?= t('Barcode (Universal Code)') ?></label>
                                        <div class="input-group">
                                            <input type="text" class="form-control bg-light border-0" id="barcode" name="barcode"
                                                   value="<?= safe_output($product['barcode']) ?>">
                                            <button type="button" class="btn btn-outline-secondary border-0 bg-light" onclick="generateNewBarcode()">
                                                <i class="bi bi-upc"></i>
                                            </button>
                                        </div>
                                        <!-- Phase 25 (pos_upgrade_plan.md §9) — pure additive tag on the existing
                                             single barcode column; zero behaviour change unless a product explicitly
                                             picks a symbology other than the default CODE128. Format names (Code 128,
                                             UPC-A, EAN-13, etc.) are industry-standard technical terms, not translated. -->
                                        <label for="barcode_symbology" class="form-label fw-normal text-muted mt-2 mb-1" style="font-size:0.75rem"><?= t('Barcode Symbology') ?></label>
                                        <select class="form-select form-select-sm bg-light border-0" id="barcode_symbology" name="barcode_symbology">
                                            <?php
                                                $symbologies = ['CODE128' => 'Code 128', 'CODE39' => 'Code 39', 'UPC_A' => 'UPC-A', 'UPC_E' => 'UPC-E', 'EAN_8' => 'EAN-8', 'EAN_13' => 'EAN-13'];
                                                $current_symbology = $product['barcode_symbology'] ?? 'CODE128';
                                                foreach ($symbologies as $val => $label):
                                            ?>
                                                <option value="<?= $val ?>" <?= $current_symbology === $val ? 'selected' : '' ?>><?= htmlspecialchars($label) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <?php else: ?>
                                    <!-- Simple POS: SKU/Barcode hidden from the form, but the existing value
                                         still round-trips on save — hiding a field must never silently wipe
                                         data update_product.php would otherwise null out (products_simple_pos_plan.md §5). -->
                                    <input type="hidden" name="sku" value="<?= safe_output($product['sku']) ?>">
                                    <input type="hidden" name="barcode" value="<?= safe_output($product['barcode']) ?>">
                                    <input type="hidden" name="barcode_symbology" value="<?= safe_output($product['barcode_symbology'] ?: 'CODE128') ?>">
                                    <?php endif; ?>

                                    <div class="col-md-12 mt-4">
                                        <label for="category_id" class="form-label fw-bold"><?= t('Category') ?></label>
                                        <div class="input-group">
                                            <select class="form-select bg-light border-0 py-2 select2-static" id="category_id" name="category_id">
                                                <option value=""><?= t('Select Category') ?></option>
                                                <?= build_category_tree($categories, 0, 0, $product['category_id']) ?>
                                            </select>
                                            <button type="button" class="btn btn-outline-primary border-0 bg-light-primary" onclick="showQuickCategoryModal()">
                                                <i class="bi bi-plus-lg"></i>
                                            </button>
                                        </div>
                                    </div>

                                    <?php if (!$simpleProductForm): ?>
                                    <div class="col-md-12 mt-4">
                                        <label for="description" class="form-label fw-bold"><?= t('Detailed Description') ?></label>
                                        <textarea class="form-control bg-light border-0" id="description" name="description"
                                                  rows="4" placeholder="<?= t('Mention key features, specifications or other details...') ?>"><?= safe_output($product['description']) ?></textarea>
                                    </div>
                                    <?php else: ?>
                                    <input type="hidden" name="description" value="<?= safe_output($product['description']) ?>">
                                    <?php endif; ?>
                                </div>
                            </div>

                            <div class="col-md-4 border-start ps-xxl-5">
                                <div class="mb-4">
                                    <label class="form-label fw-bold"><?= t('Product Image') ?></label>
                                    <div id="imagePreview" class="border rounded-4 p-3 mb-3 d-flex align-items-center justify-content-center <?= !empty($product['image_url']) ? 'bg-white' : 'bg-light shadow-inner' ?>" style="height: 250px;">
                                        <?php if (!empty($product['image_url'])): ?>
                                        <div class="position-relative w-100 h-100 d-flex align-items-center justify-content-center">
                                            <img src="<?= safe_output($product['image_url']) ?>" class="img-fluid rounded shadow-sm" style="max-height: 100%; object-fit: contain;">
                                            <button type="button" class="btn btn-danger btn-sm position-absolute top-0 end-0 m-2 rounded-circle" onclick="removeImage(event)">
                                                <i class="bi bi-x"></i>
                                            </button>
                                        </div>
                                        <?php else: ?>
                                        <div class="text-center opacity-50">
                                            <i class="bi bi-image-fill display-3"></i>
                                            <p class="small mt-2"><?= t('Drop here or Click to Upload') ?></p>
                                        </div>
                                        <?php endif; ?>
                                    </div>
                                    <input type="file" class="form-control visually-hidden" id="product_image" name="product_image"
                                           accept="image/*" onchange="previewImage(event)">
                                    <button type="button" class="btn btn-light border w-100 rounded-pill py-2" onclick="document.getElementById('product_image').click()">
                                        <i class="bi bi-upload me-1"></i> <?= t('Choose Image') ?>
                                    </button>
                                </div>

                                <div class="mb-3 p-3 bg-light rounded-4">
                                    <label class="form-label fw-bold"><?= t('Status') ?></label>
                                    <div class="d-flex flex-column gap-2">
                                        <div class="form-check custom-radio">
                                            <input class="form-check-input" type="radio" name="status" id="status_active" value="active" <?= $product['status'] == 'active' ? 'checked' : '' ?>>
                                            <label class="form-check-label" for="status_active"><?= t('Active') ?> <span class="text-muted small">(<?= t('Visible in Sales') ?>)</span></label>
                                        </div>
                                        <div class="form-check custom-radio">
                                            <input class="form-check-input" type="radio" name="status" id="status_inactive" value="inactive" <?= $product['status'] == 'inactive' ? 'checked' : '' ?>>
                                            <label class="form-check-label" for="status_inactive"><?= t('Inactive') ?> <span class="text-muted small">(<?= t('Draft') ?>)</span></label>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Tab Footer -->
                        <div class="d-flex justify-content-end mt-5 pt-4 border-top">
                            <button type="button" class="btn btn-primary px-5 py-2 rounded-pill shadow-sm" onclick="$('#pricing-tab').tab('show')">
                                <?= t('Next: Pricing') ?> <i class="bi bi-arrow-right ms-2"></i>
                            </button>
                        </div>
                    </div>

                    <!-- Tab 2: Pricing & Profit -->
                    <div class="tab-pane fade" id="pricing" role="tabpanel">
                        <div class="row g-4">
                            <div class="col-md-6 mb-4">
                                <div class="p-4 bg-light rounded-4 border-0 h-100">
                                    <h6 class="fw-bold mb-4 border-bottom pb-2"><i class="bi bi-currency-dollar me-2 text-success"></i> <?= t('Sales Pricing') ?></h6>

                                    <div class="mb-3">
                                        <label for="cost_price" class="form-label fw-bold"><?= t('Cost Price / Purchase Price') ?> <span class="text-danger">*</span></label>
                                        <div class="input-group input-group-lg">
                                            <span class="input-group-text bg-white border-0"><?= htmlspecialchars(bmsCompanyCurrency()) ?></span>
                                            <input type="number" class="form-control border-0" id="cost_price" name="cost_price"
                                                   min="0" step="0.01" value="<?= $product['cost_price'] ?>" required onkeyup="calculateMarkup()">
                                        </div>
                                    </div>

                                    <div class="mb-3">
                                        <label for="selling_price" class="form-label fw-bold"><?= t('Standard Selling Price') ?> <span class="text-danger">*</span></label>
                                        <div class="input-group input-group-lg">
                                            <span class="input-group-text bg-success text-white fw-bold"><?= htmlspecialchars(bmsCompanyCurrency()) ?></span>
                                            <input type="number" class="form-control border-0 fw-bold" id="selling_price" name="selling_price"
                                                   min="0" step="0.01" value="<?= $product['selling_price'] ?>" required onkeyup="calculateMarkup(); calculateMinSellingPrice();">
                                        </div>
                                    </div>

                                    <?php if (!$simpleProductForm): ?>
                                    <div class="row">
                                        <div class="col-md-6 mb-3">
                                            <label for="wholesale_price" class="form-label fw-bold small text-muted"><?= t('Wholesale Price') ?></label>
                                            <div class="input-group">
                                                <span class="input-group-text bg-info text-white"><?= htmlspecialchars(bmsCompanyCurrency()) ?></span>
                                                <input type="number" class="form-control border-0" id="wholesale_price" name="wholesale_price"
                                                       min="0" step="0.01" value="<?= $product['wholesale_price'] ?>">
                                            </div>
                                        </div>
                                        <div class="col-md-6 mb-3">
                                            <label for="discount_rate" class="form-label fw-bold small text-muted"><?= t('Max Discount %') ?></label>
                                            <div class="input-group">
                                                <input type="number" class="form-control bg-white border-0" id="discount_rate" name="discount_rate"
                                                       min="0" max="100" step="0.01" value="<?= $product['discount_rate'] ?>" onkeyup="calculateMinSellingPrice()">
                                                <span class="input-group-text border-0 bg-white">%</span>
                                            </div>
                                        </div>
                                    </div>
                                    <?php else: ?>
                                    <input type="hidden" name="wholesale_price" value="<?= $product['wholesale_price'] ?>">
                                    <!-- id kept so calculateMinSellingPrice() (fired by the still-visible
                                         selling_price field's onkeyup) recomputes from the real stored
                                         discount rate instead of treating it as 0 — same formula normal
                                         mode already uses, just with no UI to change the rate. -->
                                    <input type="hidden" id="discount_rate" name="discount_rate" value="<?= $product['discount_rate'] ?>">
                                    <?php endif; ?>
                                </div>
                            </div>

                            <div class="col-md-6 mb-4">
                                <div class="p-4 bg-soft-primary rounded-4 border-0 h-100 shadow-inner">
                                    <h6 class="fw-bold mb-4 border-bottom pb-2"><i class="bi bi-graph-up-arrow me-2 text-primary"></i> <?= t('Profit Calculation') ?></h6>

                                    <div class="row">
                                        <div class="col-md-6 mb-4">
                                            <div class="card border-0 shadow-sm rounded-4 text-center p-3">
                                                <label class="form-label text-muted small fw-bold mb-1 uppercase"><?= t('Markup Percentage') ?></label>
                                                <div class="d-flex align-items-center justify-content-center">
                                                    <input type="text" class="form-control-plaintext text-center fw-bold fs-3 border-0" id="markup_percentage" value="0.00" readonly style="width: 100px;">
                                                    <span class="fw-bold fs-3">%</span>
                                                </div>
                                            </div>
                                        </div>
                                        <div class="col-md-6 mb-4">
                                            <div class="card border-0 shadow-sm rounded-4 text-center p-3">
                                                <label class="form-label text-muted small fw-bold mb-1 uppercase"><?= t('Estimated Profit') ?></label>
                                                <div class="d-flex align-items-center justify-content-center">
                                                    <span class="fw-bold fs-5 me-1"><?= htmlspecialchars(bmsCompanyCurrency()) ?></span>
                                                    <input type="text" class="form-control-plaintext text-center fw-bold fs-3 border-0" id="profit_margin" value="0.00" readonly style="width: 130px;">
                                                </div>
                                            </div>
                                        </div>
                                    </div>

                                    <?php if (!$simpleProductForm): ?>
                                    <div class="mb-3">
                                        <label class="form-label fw-bold small text-muted"><?= t('Tax Configuration') ?></label>
                                        <select class="form-select border-0 bg-white py-2 shadow-sm select2-static" id="tax_id" name="tax_id">
                                            <option value=""><?= t('No Tax (Default)') ?></option>
                                            <?php foreach ($tax_rates as $tax): ?>
                                                <option value="<?= $tax['rate_id'] ?>" <?= $product['tax_id'] == $tax['rate_id'] ? 'selected' : '' ?>>
                                                    <?= htmlspecialchars($tax['rate_name']) ?> (<?= $tax['rate_percentage'] ?>%)
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                        <div class="form-check mt-2">
                                            <input class="form-check-input" type="checkbox" name="is_taxable" value="1" id="edit_is_taxable" <?= $product['is_taxable'] ? 'checked' : '' ?>>
                                            <label class="form-check-label small" for="edit_is_taxable"><?= t('Calculate tax for this item') ?></label>
                                        </div>
                                    </div>

                                    <div class="mb-3 mt-4">
                                        <label class="form-label fw-bold small text-muted"><?= t('Min Selling Price') ?></label>
                                        <div class="input-group">
                                            <span class="input-group-text bg-danger text-white"><?= htmlspecialchars(bmsCompanyCurrency()) ?></span>
                                            <input type="number" class="form-control" id="min_selling_price" name="min_selling_price"
                                                   value="<?= $product['min_selling_price'] ?>" step="0.01">
                                        </div>
                                        <small class="text-muted"><?= t('Auto-calculated but can be overridden') ?></small>
                                    </div>
                                    <?php else: ?>
                                    <input type="hidden" name="tax_id" value="<?= safe_output($product['tax_id']) ?>">
                                    <?php if ($product['is_taxable']): ?>
                                    <!-- update_product.php reads is_taxable by PRESENCE (isset), same as an
                                         HTML checkbox — only emit this hidden input when it was actually on,
                                         or a false-valued hidden input would incorrectly still count as "on". -->
                                    <input type="hidden" name="is_taxable" value="1">
                                    <?php endif; ?>
                                    <input type="hidden" id="min_selling_price" name="min_selling_price" value="<?= $product['min_selling_price'] ?>">
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>

                        <!-- Tab Footer -->
                        <div class="d-flex justify-content-between mt-5 pt-4 border-top">
                            <button type="button" class="btn btn-light px-4 py-2 rounded-pill border" onclick="$('#general-tab').tab('show')">
                                <i class="bi bi-arrow-left me-2"></i> <?= t('Previous') ?>
                            </button>
                            <button type="button" class="btn btn-primary px-5 py-2 rounded-pill shadow-sm" onclick="$('#inventory-tab').tab('show')">
                                <?= t('Next: Inventory') ?> <i class="bi bi-arrow-right ms-2"></i>
                            </button>
                        </div>
                    </div>

                    <!-- Tab 3: Inventory & Stock -->
                    <div class="tab-pane fade" id="inventory" role="tabpanel">
                        <div class="row g-4">
                            <div class="col-md-7">
                                <div class="card border border-light rounded-4 h-100 shadow-sm">
                                    <div class="card-header bg-white border-0 pt-4 px-4">
                                        <h6 class="fw-bold mb-0 text-dark"><i class="bi bi-shield-check me-2 text-primary"></i> <?= t('Stock Control') ?></h6>
                                    </div>
                                    <div class="card-body p-4">
                                        <div class="row g-3">
                                            <div class="col-md-6">
                                                <label for="unit" class="form-label fw-bold"><?= t('Unit of Measure') ?> <span class="text-danger">*</span></label>
                                                <div class="input-group">
                                                    <input type="text" class="form-control bg-light border-0 py-2" name="unit" id="unit" list="unit_list"
                                                           placeholder="<?= t('e.g. pcs, kg, Box') ?>" required value="<?= safe_output($product['unit']) ?>" onchange="updateUnitLabels()">
                                                    <datalist id="unit_list">
                                                        <?php foreach ($units as $u): ?>
                                                            <option value="<?= htmlspecialchars($u['unit_code']) ?>"><?= htmlspecialchars($u['unit_name']) ?></option>
                                                        <?php endforeach; ?>
                                                    </datalist>
                                                    <button class="btn btn-outline-primary border-0 bg-light" type="button" onclick="showQuickAddUnit()" title="<?= t('Add to Database') ?>">
                                                        <i class="bi bi-plus-lg"></i>
                                                    </button>
                                                </div>
                                            </div>
                                        </div><!-- end row -->
                                        <?php if (!$simpleProductForm): ?>
                                        <div class="row g-3 mt-1" id="inventoryOnlySection">
                                            <div class="col-md-4 mt-4">
                                                <label for="reorder_level" class="form-label fw-bold small text-muted"><?= t('Reorder Alert Level') ?></label>
                                                <input type="number" class="form-control bg-light border-0 py-2" id="reorder_level" name="reorder_level"
                                                       min="0" step="0.001" value="<?= $product['reorder_level'] ?>">
                                            </div>

                                            <div class="col-md-4 mt-4">
                                                <label for="min_stock_level" class="form-label fw-bold small text-muted"><?= t('Safety Stock (Min)') ?></label>
                                                <input type="number" class="form-control bg-light border-0 py-2" id="min_stock_level" name="min_stock_level"
                                                       min="0" step="0.001" value="<?= $product['min_stock_level'] ?>">
                                            </div>

                                            <div class="col-md-4 mt-4">
                                                <label for="max_stock_level" class="form-label fw-bold small text-muted"><?= t('Max Stock Level') ?></label>
                                                <input type="number" class="form-control bg-light border-0 py-2" id="max_stock_level" name="max_stock_level"
                                                       min="0" step="0.001" value="<?= $product['max_stock_level'] ?>">
                                            </div>
                                        </div>
                                        <?php else: ?>
                                        <input type="hidden" name="reorder_level" value="<?= $product['reorder_level'] ?>">
                                        <input type="hidden" name="min_stock_level" value="<?= $product['min_stock_level'] ?>">
                                        <input type="hidden" name="max_stock_level" value="<?= $product['max_stock_level'] ?>">
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>

                            <?php if (!$simpleProductForm): ?>
                            <div class="col-md-5">
                                <div class="p-4 bg-light rounded-4 h-100">
                                    <h6 class="fw-bold mb-4"><i class="bi bi-rulers me-2 text-secondary"></i> <?= t('Physical Specifications') ?></h6>

                                    <div class="mb-4">
                                        <label for="weight" class="form-label fw-bold small"><?= t('Weight (Gross)') ?></label>
                                        <div class="input-group py-1">
                                            <input type="number" class="form-control bg-white border-0 py-2 px-3" id="weight" name="weight"
                                                   min="0" step="0.001" value="<?= $product['weight'] ?>">
                                            <span class="input-group-text bg-white border-0 fw-bold">kg</span>
                                        </div>
                                    </div>

                                    <div class="mb-3">
                                        <label class="form-label fw-bold small"><?= t('Dimensions (Length × Width × Height)') ?></label>
                                        <div class="row g-2">
                                            <div class="col-4">
                                                <div class="input-group shadow-sm rounded-3 overflow-hidden">
                                                    <span class="input-group-text bg-white border-0 small text-muted">L</span>
                                                    <input type="number" class="form-control border-0 text-center py-2" id="dim_length" name="dim_length" onchange="updateDimensions()" value="<?= $dim_length ?>" placeholder="0">
                                                </div>
                                            </div>
                                            <div class="col-4">
                                                <div class="input-group shadow-sm rounded-3 overflow-hidden">
                                                    <span class="input-group-text bg-white border-0 small text-muted">W</span>
                                                    <input type="number" class="form-control border-0 text-center py-2" id="dim_width" name="dim_width" onchange="updateDimensions()" value="<?= $dim_width ?>" placeholder="0">
                                                </div>
                                            </div>
                                            <div class="col-4">
                                                <div class="input-group shadow-sm rounded-3 overflow-hidden">
                                                    <span class="input-group-text bg-white border-0 small text-muted">H</span>
                                                    <input type="number" class="form-control border-0 text-center py-2" id="dim_height" name="dim_height" onchange="updateDimensions()" value="<?= $dim_height ?>" placeholder="0">
                                                </div>
                                            </div>
                                        </div>
                                        <input type="hidden" id="dimensions" name="dimensions" value="<?= safe_output($product['dimensions']) ?>">
                                        <div class="text-end mt-2">
                                            <span class="text-muted extra-small"><?= t('Metric: Centimeters (cm)') ?></span>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <?php else: ?>
                            <input type="hidden" id="weight" name="weight" value="<?= $product['weight'] ?>">
                            <input type="hidden" id="dim_length" name="dim_length" value="<?= $dim_length ?>">
                            <input type="hidden" id="dim_width" name="dim_width" value="<?= $dim_width ?>">
                            <input type="hidden" id="dim_height" name="dim_height" value="<?= $dim_height ?>">
                            <?php endif; ?>
                        </div>

                        <?php if (!$product['is_service'] && !$simpleProductForm): ?>
                        <!-- Phase 15 (pos_upgrade_plan.md §8) — Selling Units (unit conversion at the register) -->
                        <div class="col-md-12 mt-4 p-3 bg-white border rounded">
                            <div class="d-flex justify-content-between align-items-center border-bottom pb-2 mb-3">
                                <h6 class="fw-bold mb-0 text-primary">
                                    <i class="bi bi-boxes me-2"></i> <?= t('Selling Units') ?>
                                </h6>
                                <button type="button" class="btn btn-sm btn-outline-primary" onclick="openAddSellingUnitModal()">
                                    <i class="bi bi-plus-circle me-1"></i> <?= t('Add Selling Unit') ?>
                                </button>
                            </div>
                            <p class="text-muted small mb-3">
                                <?= t('Sell this product in more than one unit at the register — e.g. a "Carton" of 12, sold and priced independently of the base unit above.') ?>
                            </p>
                            <div class="table-responsive">
                                <table class="table table-sm table-hover border" id="sellingUnitsTable">
                                    <thead class="table-light">
                                        <tr>
                                            <th><?= t('Unit') ?></th>
                                            <th><?= sprintf(t('= how many %s'), caseFormat($product['unit'])) ?></th>
                                            <th><?= t('Price per unit (optional)') ?></th>
                                            <th style="width:60px;"></th>
                                        </tr>
                                    </thead>
                                    <tbody id="sellingUnitsBody">
                                        <tr><td colspan="4" class="text-center text-muted py-3"><?= t('Loading...') ?></td></tr>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                        <?php endif; ?>

                        <?php if (!$product['is_service'] && !$simpleProductForm): ?>
                        <!-- Phase 23 (pos_upgrade_plan.md §8) — Combo/Bundle Product.
                             Phase 30 (§9) relabels this "Recipe (Ingredients)" when the
                             product also has a kitchen_station_id — purely cosmetic;
                             it's the exact same is_combo mechanism either way, so a
                             recipe-based dish needs zero new code in process_sale.php. -->
                        <div class="col-md-12 mt-4 p-3 bg-white border rounded">
                            <div class="form-check form-switch mb-2">
                                <input class="form-check-input" type="checkbox" id="is_combo_toggle" name="is_combo"
                                       value="1" <?= !empty($product['is_combo']) ? 'checked' : '' ?>
                                       onchange="$('#comboComponentsSection').toggleClass('d-none', !this.checked); if (this.checked) loadComboComponents();">
                                <label class="form-check-label fw-bold text-primary" for="is_combo_toggle">
                                    <i class="bi bi-boxes me-1" id="comboToggleIcon"></i> <span id="comboToggleLabel"><?= !empty($product['kitchen_station_id']) ? t('This is a Recipe (Ingredients)') : t('This is a Combo / Bundle Product') ?></span>
                                </label>
                            </div>
                            <p class="text-muted small mb-3" id="comboToggleHint">
                                <?= !empty($product['kitchen_station_id'])
                                    ? t('A recipe has no stock of its own — selling it decrements each ingredient\'s stock instead, all at once.')
                                    : t('A combo has no stock of its own — selling it decrements each component product\'s stock instead, all at once.') ?>
                            </p>
                            <div id="comboComponentsSection" class="<?= !empty($product['is_combo']) ? '' : 'd-none' ?>">
                                <div class="d-flex justify-content-between align-items-center mb-2">
                                    <strong class="small" id="comboComponentsLabel"><?= !empty($product['kitchen_station_id']) ? t('Recipe Ingredients') : t('Combo Components') ?></strong>
                                    <button type="button" class="btn btn-sm btn-outline-primary" onclick="openAddComboComponentModal()">
                                        <i class="bi bi-plus-circle me-1"></i> <?= t('Add Component') ?>
                                    </button>
                                </div>
                                <div class="table-responsive">
                                    <table class="table table-sm table-hover border" id="comboComponentsTable">
                                        <thead class="table-light">
                                            <tr>
                                                <th><?= t('Component Product') ?></th>
                                                <th><?= t('Quantity') ?></th>
                                                <th style="width:60px;"></th>
                                            </tr>
                                        </thead>
                                        <tbody id="comboComponentsBody">
                                            <tr><td colspan="3" class="text-center text-muted py-3"><?= t('Loading...') ?></td></tr>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>
                        <?php elseif ($simpleProductForm && !empty($product['is_combo'])): ?>
                        <!-- update_product.php reads is_combo by PRESENCE (isset), same as an
                             HTML checkbox — only emit this when it was actually on, matching
                             the is_taxable fix above. -->
                        <input type="hidden" name="is_combo" value="1">
                        <?php endif; ?>

                        <?php if (!$product['is_service'] && canView('pos_advanced')): ?>
                        <!-- Phase 26 (pos_upgrade_plan.md §9) — serial/IMEI-level stock
                             tracking. Individual serials are captured at GRN receiving
                             (Purchase > GRN), not here — this is only the on/off switch. -->
                        <div class="col-md-12 mt-4 p-3 bg-white border rounded">
                            <div class="form-check form-switch mb-2">
                                <input class="form-check-input" type="checkbox" id="track_serials_toggle" name="track_serials"
                                       value="1" <?= !empty($product['track_serials']) ? 'checked' : '' ?>>
                                <label class="form-check-label fw-bold text-primary" for="track_serials_toggle">
                                    <i class="bi bi-upc-scan me-1"></i> <?= t('Track by Serial / IMEI Number') ?>
                                </label>
                            </div>
                            <p class="text-muted small mb-0">
                                <?= t('Each unit of this product is sold as a specific, traceable serial/IMEI number instead of a plain quantity. Serial numbers are entered when receiving stock via GRN.') ?>
                            </p>
                        </div>
                        <?php endif; ?>

                        <?php if (!$product['is_service'] && $restaurant_pos_entitled): ?>
                        <!-- Phase 30 (pos_upgrade_plan.md §9) — Kitchen Station + Modifier Groups. -->
                        <div class="col-md-12 mt-4 p-3 bg-white border rounded">
                            <h6 class="fw-bold border-bottom pb-2 mb-3 text-primary">
                                <i class="bi bi-egg-fried me-1"></i> <?= t('Restaurant') ?>
                            </h6>
                            <div class="mb-3">
                                <label class="form-label"><?= t('Kitchen Station') ?></label>
                                <select class="form-select select2-static" name="kitchen_station_id" id="kitchen_station_select" onchange="onKitchenStationChange()">
                                    <option value=""><?= t('— None (not routed to a kitchen) —') ?></option>
                                    <?php foreach ($kitchen_stations as $ks): ?>
                                    <option value="<?= (int)$ks['station_id'] ?>" <?= (int)($product['kitchen_station_id'] ?? 0) === (int)$ks['station_id'] ? 'selected' : '' ?>>
                                        <?= caseFormat($ks['name']) ?> (<?= caseFormat($ks['warehouse_name']) ?>)
                                    </option>
                                    <?php endforeach; ?>
                                </select>
                                <small class="text-muted"><?= wLabel('Routes this item to a kitchen queue when sold in a restaurant/hybrid warehouse. Setting this also relabels the Combo section above to "Recipe (Ingredients)".', 'Routes this item to a kitchen queue when sold in a restaurant/hybrid shop. Setting this also relabels the Combo section above to "Recipe (Ingredients)".') ?></small>
                            </div>
                            <div class="mb-2">
                                <label class="form-label"><?= t('Modifier Groups') ?></label>
                                <select class="form-select select2-static" id="modifier_groups_select" multiple style="width:100%">
                                    <?php foreach ($modifier_groups as $mg): ?>
                                    <option value="<?= (int)$mg['group_id'] ?>" <?= in_array((int)$mg['group_id'], $product_modifier_group_ids, true) ? 'selected' : '' ?>>
                                        <?= caseFormat($mg['name']) ?>
                                    </option>
                                    <?php endforeach; ?>
                                </select>
                                <small class="text-muted">
                                    <?= t('Add-on/option groups (e.g. Size, Toppings) offered when this item is sold.') ?>
                                    <?= t('Modifier groups are managed from Restaurant > Modifier Group.') ?>
                                </small>
                            </div>
                        </div>
                        <?php endif; ?>

                        <?php if ($pos_advanced_entitled && !$product['is_service'] && $variant_parent): ?>
                        <!-- Phase 31 (pos_upgrade_plan.md §8) — this product IS a variant child.
                             Read-only info; the generator only lives on the parent. -->
                        <div class="col-md-12 mt-4 p-3 bg-white border rounded">
                            <h6 class="fw-bold border-bottom pb-2 mb-3 text-primary">
                                <i class="bi bi-diagram-2 me-1"></i> <?= t('Product Variant') ?>
                            </h6>
                            <p class="mb-2">
                                <?= t('This is a variant of') ?>
                                <a href="<?= getUrl('product_edit') ?>?id=<?= (int)$variant_parent['product_id'] ?>"><?= caseFormat($variant_parent['product_name']) ?></a>.
                            </p>
                            <?php
                            $va = json_decode($product['variant_attributes'] ?? '{}', true) ?: [];
                            foreach ($va as $attrName => $attrValue):
                            ?>
                            <span class="badge bg-light text-dark border me-1"><?= caseFormat($attrName) ?>: <?= caseFormat($attrValue) ?></span>
                            <?php endforeach; ?>
                        </div>
                        <?php elseif ($pos_advanced_entitled && !$product['is_service']): ?>
                        <!-- Phase 31 (pos_upgrade_plan.md §8) — Product Variants (size/color matrix).
                             A variant is a normal products row; generating a matrix here just bulk-creates
                             child rows via api/generate_product_variants.php, then the admin fine-tunes
                             each one (price/cost/sku/stock) through this same edit page, per child. -->
                        <div class="col-md-12 mt-4 p-3 bg-white border rounded">
                            <h6 class="fw-bold border-bottom pb-2 mb-3 text-primary">
                                <i class="bi bi-diagram-2 me-1"></i> <?= t('Product Variants') ?>
                            </h6>

                            <?php if (!empty($variant_children)): ?>
                            <div class="table-responsive mb-3">
                                <table class="table table-sm table-hover border">
                                    <thead class="table-light">
                                        <tr>
                                            <th><?= t('Variant') ?></th>
                                            <th><?= t('Attributes') ?></th>
                                            <th class="text-end"><?= t('Price') ?></th>
                                            <th><?= t('Status') ?></th>
                                            <th class="text-end"><?= t('Actions') ?></th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($variant_children as $vc): $vAttrs = json_decode($vc['variant_attributes'] ?? '{}', true) ?: []; ?>
                                        <tr>
                                            <td><?= caseFormat($vc['product_name']) ?></td>
                                            <td>
                                                <?php foreach ($vAttrs as $an => $av): ?>
                                                <span class="badge bg-light text-dark border me-1"><?= caseFormat($an) ?>: <?= caseFormat($av) ?></span>
                                                <?php endforeach; ?>
                                            </td>
                                            <td class="text-end"><?= number_format((float)$vc['selling_price'], 2) ?></td>
                                            <td><span class="badge bg-<?= $vc['status'] === 'active' ? 'success' : 'secondary' ?>"><?= caseFormat($vc['status']) ?></span></td>
                                            <td class="text-end">
                                                <a class="btn btn-sm btn-outline-primary" href="<?= getUrl('product_edit') ?>?id=<?= (int)$vc['product_id'] ?>">
                                                    <i class="bi bi-pencil"></i> <?= t('Edit') ?>
                                                </a>
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                            <?php endif; ?>

                            <p class="text-muted small mb-2"><?= t('Define attribute types (e.g. Size, Color) and their values, then generate every combination as its own sellable product — stock, batches, serials and pricing all track the specific variant, not this parent.') ?></p>
                            <div id="variantAttributeRows"></div>
                            <button type="button" class="btn btn-sm btn-outline-primary mb-3" onclick="addVariantAttributeRow()">
                                <i class="bi bi-plus-circle me-1"></i> <?= t('Add Attribute Type') ?>
                            </button>
                            <div class="row g-2 mb-2">
                                <div class="col-sm-4">
                                    <label class="form-label small"><?= t('Base Selling Price (optional — defaults to this product\'s own price)') ?></label>
                                    <input type="number" step="0.01" class="form-control form-control-sm" id="variantBasePrice">
                                </div>
                                <div class="col-sm-4">
                                    <label class="form-label small"><?= t('Base Cost Price (optional)') ?></label>
                                    <input type="number" step="0.01" class="form-control form-control-sm" id="variantBaseCost">
                                </div>
                            </div>
                            <div id="variantGenerateMsg" class="mb-2"></div>
                            <button type="button" class="btn btn-primary btn-sm" onclick="generateProductVariants(this)">
                                <i class="bi bi-magic me-1"></i> <?= t('Generate Variants') ?>
                            </button>
                        </div>
                        <?php endif; ?>

                        <?php if (!$product['is_service'] && !empty($warehouses) && $simpleProductForm && !$showShopPicker): ?>
                        <!-- Simple POS, exactly one shop in scope: one quantity field, no table chrome.
                             Gated on $simpleProductForm too — a normal tenant that merely happens to
                             have one warehouse still gets the full table, unchanged. -->
                        <div class="col-md-6 mt-4">
                            <label class="form-label fw-bold"><?= t('Stock Quantity') ?></label>
                            <div class="input-group">
                                <input type="number" class="form-control bg-light border-0"
                                       name="stock[<?= (int)$warehouses[0]['warehouse_id'] ?>]"
                                       value="<?= $stock_per_warehouse[$warehouses[0]['warehouse_id']] ?? 0 ?>"
                                       placeholder="0" min="0">
                                <span class="input-group-text unit-label"><?= htmlspecialchars($product['unit']) ?></span>
                            </div>
                        </div>
                        <?php elseif (!$product['is_service'] && !empty($warehouses)): ?>
                        <div class="col-md-12 mt-4 p-3 bg-white border rounded">
                            <h6 class="fw-bold border-bottom pb-2 mb-3 text-primary">
                                <i class="bi bi-box-seam me-2"></i> <?= wLabel('CURRENT STOCK (Per Warehouse)', 'CURRENT STOCK (Per Shop)') ?>
                            </h6>
                            <p class="text-muted small mb-3"><?= wLabel('Edit stock quantities per warehouse below. Changes are recorded as stock adjustments automatically.', 'Edit stock quantities per shop below. Changes are recorded as stock adjustments automatically.') ?></p>
                            <div class="table-responsive">
                                <table class="table table-sm table-hover border">
                                    <thead class="table-light">
                                        <tr>
                                            <th><?= wLabel('Store / Warehouse Name', 'Shop Name') ?></th>
                                            <th style="width:200px;" class="text-center"><?= t('Available Quantity') ?></th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($warehouses as $wh): ?>
                                        <tr>
                                            <td class="align-middle fw-semibold"><?= caseFormat($wh['warehouse_name']) ?></td>
                                            <td>
                                                <div class="input-group input-group-sm">
                                                    <input type="number" class="form-control text-center"
                                                           name="stock[<?= $wh['warehouse_id'] ?>]"
                                                           value="<?= $stock_per_warehouse[$wh['warehouse_id']] ?? 0 ?>"
                                                           placeholder="0" min="0">
                                                    <span class="input-group-text unit-label"><?= htmlspecialchars($product['unit']) ?></span>
                                                </div>
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                        <?php endif; ?>

                        <!-- Tab Footer -->
                        <div class="d-flex justify-content-between mt-5 pt-4 border-top">
                            <button type="button" class="btn btn-light px-4 py-2 rounded-pill border" onclick="$('#pricing-tab').tab('show')">
                                <i class="bi bi-arrow-left me-2"></i> <?= t('Previous') ?>
                            </button>
                            <?php if ($simpleProductForm): ?>
                            <!-- Simple POS: this is the last visible tab (Advanced Details is
                                 hidden), so this is where the Update button lives, not "Next". -->
                            <button type="submit" class="btn btn-success px-5 py-2 rounded-pill shadow-sm fw-bold">
                                <i class="bi bi-check-circle-fill me-1"></i> <?= $product['is_service'] == 1 ? t('Update Service') : t('Update Product') ?>
                            </button>
                            <?php else: ?>
                            <button type="button" class="btn btn-primary px-5 py-2 rounded-pill shadow-sm" onclick="$('#advanced-tab').tab('show')">
                                <?= t('Next: Additional') ?> <i class="bi bi-arrow-right ms-2"></i>
                            </button>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- Tab 4: Advanced Details -->
                    <div class="tab-pane fade" id="advanced" role="tabpanel">
                        <?php if (!$simpleProductForm): ?>
                        <div class="row g-4">
                            <div class="col-md-6 mb-4">
                                <div class="p-4 bg-light rounded-4 h-100 border border-light">
                                    <h6 class="fw-bold mb-4 border-bottom pb-2 text-dark"><i class="bi bi-truck me-2 text-info"></i> <?= t('Supply Chain') ?></h6>

                                    <div class="mb-4">
                                        <label for="brand_id" class="form-label fw-bold small"><?= t('Brand') ?></label>
                                        <div class="input-group">
                                            <select class="form-select border-0 py-2 shadow-sm select2-static" id="brand_id" name="brand_id">
                                                <option value=""><?= t('Select Brand') ?></option>
                                                <?php foreach ($brands as $brand): ?>
                                                    <option value="<?= $brand['brand_id'] ?>" <?= $product['brand_id'] == $brand['brand_id'] ? 'selected' : '' ?>>
                                                        <?= htmlspecialchars($brand['brand_name']) ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                            <button type="button" class="btn btn-white border shadow-sm ms-2 rounded" onclick="showQuickBrandModal()">
                                                <i class="bi bi-plus-lg"></i>
                                            </button>
                                        </div>
                                    </div>

                                    <div class="mb-3">
                                        <label for="manufacturer" class="form-label fw-bold small"><?= t('Manufacturer (Optional)') ?></label>
                                        <input type="text" class="form-control border-0 py-2 shadow-sm" id="manufacturer" name="manufacturer"
                                               placeholder="<?= t('Manufacturer name') ?>" value="<?= safe_output($product['manufacturer']) ?>">
                                    </div>
                                </div>
                            </div>

                            <div class="col-md-6 mb-4">
                                <div class="p-4 bg-light rounded-4 h-100 border border-light">
                                    <h6 class="fw-bold mb-4 border-bottom pb-2 text-dark"><i class="bi bi-patch-check me-2 text-success"></i> <?= t('Other Details') ?></h6>

                                    <div class="row g-3">
                                        <div class="col-md-6">
                                            <label for="model" class="form-label fw-bold small"><?= t('Model / Series') ?></label>
                                            <input type="text" class="form-control border-0 shadow-sm" id="model" name="model" value="<?= safe_output($product['model']) ?>">
                                        </div>
                                        <div class="col-md-6">
                                            <label for="serial_number" class="form-label fw-bold small"><?= t('Serial Number') ?></label>
                                            <input type="text" class="form-control border-0 shadow-sm" id="serial_number" name="serial_number" value="<?= safe_output($product['serial_number']) ?>">
                                        </div>
                                        <div class="col-md-3 mt-4">
                                            <label for="warranty_period" class="form-label fw-bold small"><?= t('Warranty') ?></label>
                                            <input type="number" class="form-control border-0 shadow-sm" id="warranty_period" name="warranty_period" min="0" value="<?= $product['warranty_period'] ?>">
                                        </div>
                                        <div class="col-md-3 mt-4">
                                            <label for="warranty_unit" class="form-label fw-bold small text-muted">&nbsp;</label>
                                            <?php $warranty_unit = $product['warranty_unit'] ?? ''; ?>
                                            <select class="form-select border-0 shadow-sm" id="warranty_unit" name="warranty_unit">
                                                <option value=""><?= t('Unit...') ?></option>
                                                <option value="days" <?= $warranty_unit === 'days' ? 'selected' : '' ?>><?= t('Days') ?></option>
                                                <option value="months" <?= $warranty_unit === 'months' ? 'selected' : '' ?>><?= t('Months') ?></option>
                                                <option value="years" <?= $warranty_unit === 'years' ? 'selected' : '' ?>><?= t('Years') ?></option>
                                            </select>
                                        </div>
                                        <!-- Phase 25 (pos_upgrade_plan.md §9) — guarantee is a distinct concept
                                             from warranty (e.g. a manufacturer warranty vs. a store's own money-back
                                             guarantee window); new columns, both nullable, zero effect until set. -->
                                        <div class="col-md-3 mt-4">
                                            <label for="guarantee_period" class="form-label fw-bold small"><?= t('Guarantee') ?></label>
                                            <input type="number" class="form-control border-0 shadow-sm" id="guarantee_period" name="guarantee_period" min="0" value="<?= safe_output($product['guarantee_period'] ?? '', '') ?>">
                                        </div>
                                        <div class="col-md-3 mt-4">
                                            <label for="guarantee_unit" class="form-label fw-bold small text-muted">&nbsp;</label>
                                            <?php $guarantee_unit = $product['guarantee_unit'] ?? ''; ?>
                                            <select class="form-select border-0 shadow-sm" id="guarantee_unit" name="guarantee_unit">
                                                <option value=""><?= t('Unit...') ?></option>
                                                <option value="days" <?= $guarantee_unit === 'days' ? 'selected' : '' ?>><?= t('Days') ?></option>
                                                <option value="months" <?= $guarantee_unit === 'months' ? 'selected' : '' ?>><?= t('Months') ?></option>
                                                <option value="years" <?= $guarantee_unit === 'years' ? 'selected' : '' ?>><?= t('Years') ?></option>
                                            </select>
                                        </div>
                                        <div class="col-md-6 mt-4">
                                            <label for="expiry_days" class="form-label fw-bold small text-muted"><?= t('Shelf Life (Days)') ?></label>
                                            <input type="number" class="form-control border-0 shadow-sm" id="expiry_days" name="expiry_days" min="0" value="<?= $product['expiry_days'] ?>">
                                        </div>
                                    </div>

                                </div>
                            </div>
                        </div>

                        <!-- Phase 25 (pos_upgrade_plan.md §9) — promotional pricing manager.
                             Resolved ahead of price-group tiers by resolveGroupPrices(); a promo
                             row only makes sense once the product itself already exists. -->
                        <div class="row g-4">
                            <div class="col-12 mb-4">
                                <div class="p-4 bg-light rounded-4 border border-light">
                                    <div class="d-flex justify-content-between align-items-center border-bottom pb-2 mb-3">
                                        <h6 class="fw-bold mb-0 text-dark"><i class="bi bi-tags me-2 text-danger"></i> <?= t('Promotional Pricing') ?></h6>
                                        <button type="button" class="btn btn-sm btn-outline-danger rounded-pill px-3" onclick="showAddPromoModal()">
                                            <i class="bi bi-plus-lg me-1"></i> <?= t('Add Promotion') ?>
                                        </button>
                                    </div>
                                    <div id="promoListContainer">
                                        <div class="text-muted small py-2"><?= t('Loading...') ?></div>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <?php else: ?>
                        <!-- Simple POS: the whole Advanced Details tab is hidden, but every field
                             here round-trips its existing value so saving never wipes it
                             (products_simple_pos_plan.md §5). Promotional Pricing rows are saved
                             through their own AJAX endpoint, not this form, so there's nothing to
                             preserve there — hiding the manager UI alone is safe. -->
                        <input type="hidden" name="brand_id" value="<?= safe_output($product['brand_id']) ?>">
                        <input type="hidden" name="manufacturer" value="<?= safe_output($product['manufacturer']) ?>">
                        <input type="hidden" name="model" value="<?= safe_output($product['model']) ?>">
                        <input type="hidden" name="serial_number" value="<?= safe_output($product['serial_number']) ?>">
                        <input type="hidden" name="warranty_period" value="<?= $product['warranty_period'] ?>">
                        <input type="hidden" name="warranty_unit" value="<?= safe_output($product['warranty_unit'] ?? '') ?>">
                        <input type="hidden" name="guarantee_period" value="<?= safe_output($product['guarantee_period'] ?? '', '') ?>">
                        <input type="hidden" name="guarantee_unit" value="<?= safe_output($product['guarantee_unit'] ?? '') ?>">
                        <input type="hidden" name="expiry_days" value="<?= $product['expiry_days'] ?>">
                        <?php endif; ?>

                        <?php if (!$simpleProductForm): ?>
                        <!-- Tab Footer -->
                        <div class="d-flex justify-content-between mt-5 pt-4 border-top">
                            <button type="button" class="btn btn-light px-4 py-2 rounded-pill border" onclick="$('#inventory-tab').tab('show')">
                                <i class="bi bi-arrow-left me-2"></i> <?= t('Previous') ?>
                            </button>
                            <div class="d-flex gap-2">
                                <button type="submit" class="btn btn-success px-5 py-2 rounded-pill shadow-sm fw-bold">
                                    <i class="bi bi-check-circle-fill me-1"></i> <?= $product['is_service'] == 1 ? t('Update Service') : t('Update Product') ?>
                                </button>
                            </div>
                        </div>
                        <?php endif; ?>
                    </div>

                </div>
                <?php endif; ?>

                <input type="hidden" name="updated_by" value="<?= $user_id ?>">
            </form>
        </div>
    </div>
</div>

<!-- Phase 15 (pos_upgrade_plan.md §8) — Add/Edit Selling Unit Modal -->
<div class="modal fade" id="sellingUnitModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title"><i class="bi bi-boxes me-1"></i> <span id="sellingUnitModalTitle"><?= t('Add Selling Unit') ?></span></h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <form id="sellingUnitForm" autocomplete="off">
                <div class="modal-body">
                    <input type="hidden" id="su_id" name="id">
                    <input type="hidden" name="product_id" value="<?= (int)$product_id ?>">
                    <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                    <div id="selling-unit-message" class="mb-2"></div>
                    <div class="mb-3">
                        <label class="form-label"><?= t('Unit label') ?> <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" id="su_unit_label" name="unit_label" placeholder="<?= t('e.g. Carton, Box, Dozen') ?>" required maxlength="50">
                    </div>
                    <div class="mb-3">
                        <label class="form-label"><?= sprintf(t('= how many %s'), caseFormat($product['unit'])) ?> <span class="text-danger">*</span></label>
                        <input type="number" class="form-control" id="su_multiplier" name="base_unit_multiplier" min="0.0001" step="0.0001" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label"><?= t('Price per unit (optional)') ?></label>
                        <input type="number" class="form-control" id="su_price" name="unit_price_override" min="0" step="0.01" placeholder="<?= t('Leave blank to use the base price × quantity') ?>">
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= t('Cancel') ?></button>
                    <button type="submit" class="btn btn-primary"><i class="bi bi-check-circle me-1"></i> <?= t('Save') ?></button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Phase 23 (pos_upgrade_plan.md §8) — Add/Edit Combo Component Modal -->
<div class="modal fade" id="comboComponentModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title"><i class="bi bi-boxes me-1"></i> <?= t('Add Component') ?></h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <form id="comboComponentForm" autocomplete="off">
                <div class="modal-body">
                    <input type="hidden" id="cc_id" name="id">
                    <input type="hidden" name="product_id" value="<?= (int)$product_id ?>">
                    <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                    <div id="combo-component-message" class="mb-2"></div>
                    <div class="mb-3">
                        <label class="form-label"><?= t('Component Product') ?> <span class="text-danger">*</span></label>
                        <select class="form-select" id="cc_component_select" name="component_product_id" style="width:100%" required></select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label"><?= t('Quantity') ?> <span class="text-danger">*</span></label>
                        <input type="number" class="form-control" id="cc_qty_per_unit" name="qty_per_unit" min="0.0001" step="0.0001" required>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= t('Cancel') ?></button>
                    <button type="submit" class="btn btn-primary"><i class="bi bi-check-circle me-1"></i> <?= t('Save') ?></button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Barcode Scanner Modal -->
<div class="modal fade" id="barcodeScannerModal" tabindex="-1" aria-labelledby="barcodeScannerModalLabel" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header bg-info text-white">
                <h5 class="modal-title" id="barcodeScannerModalLabel">
                    <i class="bi bi-upc"></i> <?= t('Scan Barcode') ?>
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= htmlspecialchars(t('Close')) ?>"></button>
            </div>
            <div class="modal-body">
                <div class="text-center mb-3">
                    <div id="scannerContainer" class="border rounded p-3" style="height: 300px;">
                        <div class="d-flex align-items-center justify-content-center h-100">
                            <div class="text-center">
                                <i class="bi bi-camera" style="font-size: 3rem; color: #6c757d;"></i>
                                <p class="mt-2 text-muted"><?= t('Click to start camera') ?></p>
                                <button type="button" class="btn btn-primary mt-2" onclick="startBarcodeScanner()">
                                    <i class="bi bi-camera-video"></i> <?= t('Start Scanner') ?>
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="input-group">
                    <input type="text" class="form-control" id="manualBarcodeInput" placeholder="<?= t('Or enter barcode manually') ?>">
                    <button class="btn btn-outline-secondary" type="button" onclick="useManualBarcode()">
                        <i class="bi bi-check"></i> <?= t('Use') ?>
                    </button>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Quick Category Modal -->
<div class="modal fade" id="quickCategoryModal" tabindex="-1" aria-labelledby="quickCategoryModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-sm">
        <div class="modal-content">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title" id="quickCategoryModalLabel">
                    <i class="bi bi-plus-circle"></i> <?= t('Quick Add Category') ?>
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= htmlspecialchars(t('Close')) ?>"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label"><?= t('Category Name') ?></label>
                    <input type="text" class="form-control" id="quickCategoryName" placeholder="<?= t('Enter category name') ?>">
                </div>
                <div class="mb-3">
                    <label class="form-label"><?= t('Parent Category') ?></label>
                    <select class="form-select" id="quickCategoryParent">
                        <option value="0"><?= t('None (Top Level)') ?></option>
                        <?= build_category_tree($categories, 0, 0, 0) ?>
                    </select>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= t('Cancel') ?></button>
                <button type="button" class="btn btn-primary" onclick="saveQuickCategory()"><?= t('Add Category') ?></button>
            </div>
        </div>
    </div>
</div>

<!-- Quick Brand Modal -->
<div class="modal fade" id="quickBrandModal" tabindex="-1" aria-labelledby="quickBrandModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-sm">
        <div class="modal-content">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title" id="quickBrandModalLabel">
                    <i class="bi bi-plus-circle"></i> <?= t('Quick Add Brand') ?>
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= htmlspecialchars(t('Close')) ?>"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label"><?= t('Brand Name') ?> <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" id="quickBrandName" placeholder="<?= t('Enter brand name') ?>">
                </div>
                <div class="mb-3">
                    <label class="form-label"><?= t('Website (Optional)') ?></label>
                    <input type="url" class="form-control" id="quickBrandWebsite" placeholder="https://example.com">
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= t('Cancel') ?></button>
                <button type="button" class="btn btn-primary" onclick="saveQuickBrand()"><?= t('Add Brand') ?></button>
            </div>
        </div>
    </div>
</div>

<!-- Phase 25 (pos_upgrade_plan.md §9) — Add Promotion modal -->
<div class="modal fade" id="addPromoModal" tabindex="-1" aria-labelledby="addPromoModalLabel" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header bg-danger text-white">
                <h5 class="modal-title" id="addPromoModalLabel">
                    <i class="bi bi-tags"></i> <?= t('Add Promotion') ?>
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= htmlspecialchars(t('Close')) ?>"></button>
            </div>
            <form id="addPromoForm" autocomplete="off">
                <div class="modal-body">
                    <div id="addPromoMessage" class="mb-2"></div>
                    <div class="mb-3">
                        <label class="form-label fw-bold"><?= t('Promo Price') ?> <span class="text-danger">*</span></label>
                        <input type="number" step="0.01" min="0.01" class="form-control" id="promoPrice" required>
                    </div>
                    <div class="row g-2">
                        <div class="col-6">
                            <label class="form-label fw-bold"><?= t('Starts') ?> <span class="text-danger">*</span></label>
                            <input type="datetime-local" class="form-control" id="promoStartsAt" required>
                        </div>
                        <div class="col-6">
                            <label class="form-label fw-bold"><?= t('Ends') ?> <span class="text-danger">*</span></label>
                            <input type="datetime-local" class="form-control" id="promoEndsAt" required>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= t('Cancel') ?></button>
                    <button type="submit" class="btn btn-danger"><?= t('Save Promotion') ?></button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
// Phase 25 (pos_upgrade_plan.md §9) — Promotional Pricing manager.
const PROMO_I18N = <?= json_encode([
    'no_promotions' => t('No promotions yet for this product.'),
    'active' => t('Active'),
    'inactive' => t('Inactive'),
    'scheduled' => t('Scheduled'),
    'expired' => t('Expired'),
    'deactivate' => t('Deactivate'),
    'reactivate' => t('Reactivate'),
    'confirm_deactivate' => t('Deactivate this promotion?'),
    'load_failed' => t('Could not load promotions.'),
    'saving' => t('Saving...'),
], JSON_UNESCAPED_UNICODE) ?>;

function promoSafeOutput(s) {
    return s == null ? '' : String(s).replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
}

function showAddPromoModal() {
    $('#addPromoForm')[0].reset();
    $('#addPromoMessage').html('');
    new bootstrap.Modal(document.getElementById('addPromoModal')).show();
}

function loadPromotions() {
    if (typeof PRODUCT_ID === 'undefined' || !PRODUCT_ID) {
        $('#promoListContainer').html('<div class="text-muted small py-2">' + PROMO_I18N.no_promotions + '</div>');
        return;
    }
    $.getJSON('<?= buildUrl('api/get_product_promotions.php') ?>', { product_id: PRODUCT_ID }, function (res) {
        if (!res.success) { $('#promoListContainer').html('<div class="text-danger small">' + PROMO_I18N.load_failed + '</div>'); return; }
        renderPromotions(res.data || []);
    }).fail(function () {
        $('#promoListContainer').html('<div class="text-danger small">' + PROMO_I18N.load_failed + '</div>');
    });
}

function renderPromotions(rows) {
    if (!rows.length) {
        $('#promoListContainer').html('<div class="text-muted small py-2">' + PROMO_I18N.no_promotions + '</div>');
        return;
    }
    const now = new Date();
    let html = '<div class="table-responsive"><table class="table table-sm align-middle mb-0">' +
        '<thead><tr><th><?= t('Price') ?></th><th><?= t('Starts') ?></th><th><?= t('Ends') ?></th><th><?= t('Status') ?></th><th class="text-end"><?= t('Actions') ?></th></tr></thead><tbody>';
    rows.forEach(function (r) {
        let statusLabel, statusClass;
        if (r.status !== 'active') { statusLabel = PROMO_I18N.inactive; statusClass = 'secondary'; }
        else if (r.is_currently_active) { statusLabel = PROMO_I18N.active; statusClass = 'success'; }
        else if (new Date(r.starts_at) > now) { statusLabel = PROMO_I18N.scheduled; statusClass = 'info'; }
        else { statusLabel = PROMO_I18N.expired; statusClass = 'dark'; }

        html += '<tr>' +
            '<td class="fw-bold">' + Number(r.price).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + '</td>' +
            '<td>' + promoSafeOutput(r.starts_at) + '</td>' +
            '<td>' + promoSafeOutput(r.ends_at) + '</td>' +
            '<td><span class="badge bg-' + statusClass + '">' + statusLabel + '</span></td>' +
            '<td class="text-end">' +
                (r.status === 'active'
                    ? '<button type="button" class="btn btn-sm btn-outline-secondary" onclick="togglePromo(' + r.promo_id + ', \'inactive\')">' + PROMO_I18N.deactivate + '</button>'
                    : '<button type="button" class="btn btn-sm btn-outline-success" onclick="togglePromo(' + r.promo_id + ', \'active\')">' + PROMO_I18N.reactivate + '</button>') +
            '</td>' +
        '</tr>';
    });
    html += '</tbody></table></div>';
    $('#promoListContainer').html(html);
}

function togglePromo(id, newStatus) {
    if (newStatus === 'inactive' && !confirm(PROMO_I18N.confirm_deactivate)) return;
    $.post('<?= buildUrl('api/toggle_product_promotion.php') ?>', { id: id, status: newStatus, _csrf: <?= json_encode(csrf_token()) ?> }, function (res) {
        if (res.success) { loadPromotions(); } else { Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: res.message }); }
    }, 'json');
}

$(document).on('submit', '#addPromoForm', function (e) {
    e.preventDefault();
    const btn = $(this).find('[type="submit"]');
    const orig = btn.html();
    btn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm"></span> ' + PROMO_I18N.saving);

    $.post('<?= buildUrl('api/save_product_promotion.php') ?>', {
        product_id: PRODUCT_ID,
        price: $('#promoPrice').val(),
        starts_at: $('#promoStartsAt').val(),
        ends_at: $('#promoEndsAt').val(),
        _csrf: <?= json_encode(csrf_token()) ?>
    }, function (res) {
        if (res.success) {
            bootstrap.Modal.getInstance(document.getElementById('addPromoModal')).hide();
            loadPromotions();
        } else {
            $('#addPromoMessage').html('<div class="alert alert-danger py-2 mb-0">' + promoSafeOutput(res.message) + '</div>');
        }
    }, 'json').fail(function () {
        $('#addPromoMessage').html('<div class="alert alert-danger py-2 mb-0"><?= t('Server error.') ?></div>');
    }).always(function () {
        btn.prop('disabled', false).html(orig);
    });
});

$(document).ready(function () { loadPromotions(); });
</script>

<?php include 'product_create_footer.php'; ?>
