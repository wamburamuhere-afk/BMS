<?php
// File: pos_scripts_new.php - JavaScript for new POS
?>
<script src="<?= getUrl('assets/js/warehouse-project-filter.js') ?>"></script>
<script>
let cart = [];
let saleVatRate = 0; // POS VAT: cashier-selected per sale — 0 = No Tax, 18 = VAT 18% (never auto-applied)
let currentProduct = null;
let categories = [];
let currentReceiptNumber = '<?= generate_receipt_number() ?>';
let products    = [];
let allProducts = [];  // full catalog, never filtered — scanner always searches here
let currentDiscountPercentage = 0;
let currentShiftId = '<?= $shift_id ?>';
let currentShiftActive = <?= $shift_active ? 'true' : 'false' ?>;
// Record Old Sale mode: { at: 'YYYY-MM-DD HH:MM', label: '<which shift>' } while on, else null.
let oldSale = null;
let isSplitPayment = false;
let splitAmounts = { cash: 0, mobile: 0, bank: 0, card: 0 };
let posDiscountType = '<?= get_setting('pos_discount_type', 'percentage') ?>'; // 'percentage' or 'fixed'
let posShowAllProducts = false; // Simple Mode "Show all" — lifts the default grid cap for this page view
let posSelectedPriceGroupId = 0; // Phase 14 (pos_upgrade_plan.md §8) — 0 = no group chosen, plain selling_price
const POS_WHOLESALE_GROUP_ID = <?php require_once __DIR__ . '/../../../core/pos_price_groups.php'; echo (int)(wholesalePriceGroupId($GLOBALS['pdo']) ?? 0); ?>; // wholesale online orders load on this list
// Selling settings (2026-11-14): the price list the till opens on and returns to for a walk-in
// (Retail unless the company chose Wholesale); a Restaurant-only shop always sells at Retail.
const POS_DEFAULT_PRICE_GROUP_ID = <?= (int)($pos_default_group_id ?? 0) ?>;
const POS_RETAIL_PRICE_GROUP_ID  = <?= (int)($pos_retail_group_id ?? 0) ?>;
let posLastRestOnly = null; // last shop kind applyPosModeUi() saw (null = not yet)
function posDefaultGroupForShop() {
    return (typeof posRestaurantOnlyShop === 'function' && posRestaurantOnlyShop()) ? POS_RETAIL_PRICE_GROUP_ID : POS_DEFAULT_PRICE_GROUP_ID;
}
const POS_DENOMINATIONS = <?= json_encode($pos_denomination_list) ?>; // Phase 20 (pos_upgrade_plan.md §8)
const POS_AUTO_PRINT_RECEIPT = <?= get_setting('pos_auto_print_receipt', '0') === '1' ? 'true' : 'false' ?>; // Phase 10 (pos_upgrade_plan.md §7)
const POS_CURRENCY = <?= json_encode($currency) ?>; // Phase 11 (pos_upgrade_plan.md §7) — was hardcoded 'TZS' everywhere
const POS_MIN_PRICE_OFF = <?php require_once __DIR__ . '/../../../core/pos_min_price.php'; echo posMinPriceOff() ? 'true' : 'false'; ?>; // Smart POS: no minimum selling price (core/pos_min_price.php)
function posMinOf(p) { return POS_MIN_PRICE_OFF ? 0 : (parseFloat(p && p.min_selling_price) || 0); }
const POS_SIMPLE_MODE = <?= posSimpleModeEnabled() ? 'true' : 'false' ?>; // pos_credit_receivables_plan.md Phase 1 — due-date popup on credit sales is Simple-POS-only
const POS_LOYALTY_REDEEM_VALUE = <?= (float)getSetting('pos_loyalty_redeem_value', '50') ?>; // currency value of 1 point — preview only, server re-validates

// Phase 30 (pos_upgrade_plan.md §9) — Restaurant module state. All null/false
// for a plain retail sale, which is byte-for-byte how every function below
// already behaves when these stay unset.
let currentTableId = null;
let currentTableLabel = '';
let currentHoldId = null;         // the pos_held_sales row backing the open table order, once one exists
let rofLocked = {};               // product_id → kitchen quantity this person may not take off (rofLoadStrip, rofMayReduce)
let modifierGroupsCache = null;   // full modifier_groups+options catalog, fetched once and reused
// restaurant_plan.md Phase 2 — dine_in / take_away / delivery; '' = not chosen (sent as nothing,
// exactly like before). Only a restaurant/hybrid shop ever sets it.
let currentOrderType = '';
// restaurant_plan.md Phase 4 — split bill in progress: { original: [...], remainder: [...] }.
let rsSplit = null;
// Restaurant simplicity pass — the waiter's till shows the Menu by default (not every retail product).
// Only a restaurant/hybrid shop ever uses these; a retail shop never turns Menu mode on.
let posMenuOnly = true;
let posMenuCategoryIds = null;    // category ids that hold Menu items, from the last full Menu load
function posMenuModeOn() { return posRestaurantActive() && (posMenuOnly || posRestaurantOnlyShop()); }
// A plain Restaurant shop (not Hybrid, not Retail): Menu only, and none of the retail-only controls.
function posRestaurantOnlyShop() { return !!POS_REST_ONLY[parseInt($('#posWarehouseId').val() || 0, 10)]; }

// ══════════════════════ TRANSLATED STRINGS (t()) ══════════════════════
// True for admins / users granted every shop: they may load products with no shop chosen.
const POS_ALL_SHOPS = <?= json_encode(function_exists('hasAllWarehouseAccess') ? hasAllWarehouseAccess() : true) ?>;
const PT = {
    service: <?= json_encode(t('Service')) ?>,
    lowStock: <?= json_encode(t('LOW STOCK')) ?>,
    projectStock: <?= json_encode(t('PROJECT STOCK')) ?>,
    qtyLabel: <?= json_encode(t('Qty:')) ?>,
    noProductsFound: <?= json_encode(t('No products found')) ?>,
    tryDifferentSearch: <?= json_encode(t('Try a different search or category')) ?>,
    errorLoadingProducts: <?= json_encode(t('Error loading products')) ?>,
    chooseShopTitle: <?= json_encode(wLabel('Choose your warehouse', 'Choose your shop', true)) ?>,
    chooseShopHelp: <?= json_encode(wLabel('Pick a warehouse above to see its products and stock.', 'Pick a shop above to see its products and stock.', true)) ?>,
    statusLabel: <?= json_encode(t('Status:')) ?>,
    retry: <?= json_encode(t('Retry')) ?>,
    noSku: <?= json_encode(t('No SKU')) ?>,
    stockLabel: <?= json_encode(t('Stock:')) ?>,
    quantityLabel: <?= json_encode(t('Quantity')) ?>,
    addToCart: <?= json_encode(t('Add to Cart')) ?>,
    allShort: <?= json_encode(t('All')) ?>,
    searchMenu: <?= json_encode(t('Search the menu...')) ?>,
    menuEmpty: <?= json_encode(t('Your menu is empty. Add dishes and drinks in Menu.')) ?>,
    openMenu: <?= json_encode(t('Open Menu')) ?>,
    cancel: <?= json_encode(t('Cancel')) ?>,
    error: <?= json_encode(t('Error')) ?>,
    serverError: <?= json_encode(t('Server error.')) ?>,
    remove: <?= json_encode(t('Remove')) ?>,
    clearCartTitle: <?= json_encode(t('Clear Cart?')) ?>,
    clearCartText: <?= json_encode(t('Are you sure you want to remove all items?')) ?>,
    yesClearIt: <?= json_encode(t('Yes, clear it!')) ?>,
    loyaltyDiscountLabel: <?= json_encode(t('Loyalty discount:')) ?>,
    serialTrackedLabel: <?= json_encode(t('Serial / IMEI numbers (select one per unit)')) ?>,
    noSerialsAvailable: <?= json_encode(wLabel('No serial numbers available in this warehouse.', 'No serial numbers available in this shop.', true)) ?>,
    selectAtLeastOneSerial: <?= json_encode(t('Select at least one serial number.')) ?>,
    loadingSerials: <?= json_encode(t('Loading serial numbers...')) ?>,
    emptyCartTitle: <?= json_encode(t('Empty Cart')) ?>,
    emptyCartText: <?= json_encode(t('Add items to cart before processing payment.')) ?>,
    noActiveShiftTitle: <?= json_encode(t('No Active Shift')) ?>,
    noActiveShiftText: <?= json_encode(t('Please start a shift first.')) ?>,
    startShift: <?= json_encode(t('Start Shift')) ?>,
    warehouseRequiredTitle: <?= json_encode(wLabel('Warehouse required', 'Shop required', true)) ?>,
    warehouseRequiredText: <?= json_encode(wLabel('Please select a warehouse before processing the sale.', 'Please select a shop before processing the sale.', true)) ?>,
    insufficientPaymentTitle: <?= json_encode(t('Insufficient Payment')) ?>,
    insufficientPaymentText: <?= json_encode(t('Amount tendered is less than total amount.')) ?>,
    customerRequiredTitle: <?= json_encode(t('Customer required')) ?>,
    customerRequiredText: <?= json_encode(t('Select a customer to record a credit (pay-later) sale.')) ?>,
    processing: <?= json_encode(t('Processing...')) ?>,
    creditDueDateTitle: <?= json_encode(t('When will this be paid back?')) ?>,
    creditPaidAllTitle: <?= json_encode(t('This is paid in full')) ?>,
    creditPaidAllText: <?= json_encode(t('The amount is the whole total or more. If the customer paid everything, choose Cash, Mobile or Bank instead.')) ?>,
    creditDueDateText: <?= json_encode(t('Set a due date for this credit sale so it can be tracked.')) ?>,
    creditDueDateConfirm: <?= json_encode(t('Confirm Credit Sale')) ?>,
    creditDueDateRequired: <?= json_encode(t('Please choose a due date.')) ?>,
    creditDueDatePast: <?= json_encode(t('Due date cannot be in the past.')) ?>,
    earnedPts: <?= json_encode(t('Earned %d pt(s).')) ?>,
    redeemedPts: <?= json_encode(t('Redeemed %d pt(s).')) ?>,
    saleCompleted: <?= json_encode(t('Sale Completed!')) ?>,
    receiptHash: <?= json_encode(t('Receipt #')) ?>,
    printAgain: <?= json_encode(t('Print Again')) ?>,
    printReceipt: <?= json_encode(t('Print Receipt')) ?>,
    nextCustomer: <?= json_encode(t('Next Customer')) ?>,
    paymentFailed: <?= json_encode(t('Payment Failed')) ?>,
    genericErrorRetry: <?= json_encode(t('An error occurred. Please try again.')) ?>,
    processPaymentBtn: <?= json_encode(t('PROCESS PAYMENT')) ?>,
    addItemsBeforeHold: <?= json_encode(t('Add items to cart before holding sale.')) ?>,
    holdSaleTitle: <?= json_encode(t('Hold Sale')) ?>,
    holdReferenceLabel: <?= json_encode(t('Hold Reference (optional)')) ?>,
    holdReferencePlaceholder: <?= json_encode(t('e.g., Customer name or phone')) ?>,
    saleHeld: <?= json_encode(t('Sale Held')) ?>,
    saleHeldText: <?= json_encode(t('Sale has been held successfully.')) ?>,
    noHeldSalesFound: <?= json_encode(t('No held sales found')) ?>,
    walkIn: <?= json_encode(t('Walk-in')) ?>,
    walkInCustomer: <?= json_encode(t('Walk-in Customer')) ?>,
    load: <?= json_encode(t('Load')) ?>,
    loadHeldSaleTitle: <?= json_encode(t('Load Held Sale?')) ?>,
    loadHeldSaleText: <?= json_encode(t('Current cart will be replaced. Continue?')) ?>,
    yesLoadIt: <?= json_encode(t('Yes, Load it')) ?>,
    onlineOrder: <?= json_encode(t('Online order')) ?>,
    onlineOtherShop: <?= json_encode(t('This online order is for %s. Switch the till to that shop to complete it.')) ?>,
    loaded: <?= json_encode(t('Loaded')) ?>,
    saleLoadedSuccessfully: <?= json_encode(t('Sale loaded successfully')) ?>,
    failedToLoadSaleData: <?= json_encode(t('Failed to load sale data')) ?>,
    deleteHeldSaleTitle: <?= json_encode(t('Delete Held Sale?')) ?>,
    cannotRevertText: <?= json_encode(t("You won't be able to revert this!")) ?>,
    yesDeleteIt: <?= json_encode(t('Yes, delete it!')) ?>,
    deletedBang: <?= json_encode(t('Deleted!')) ?>,
    heldSaleDeleted: <?= json_encode(t('Held sale has been deleted.')) ?>,
    failedToDeleteSale: <?= json_encode(t('Failed to delete sale')) ?>,
    loadingRegisters: <?= json_encode(t('Loading registers...')) ?>,
    inUseBySince: <?= json_encode(t('in use by %s since %s')) ?>,
    noRegistersNote: <?= json_encode(t('No registers configured yet — a default register will be created automatically.')) ?>,
    posSimpleMode: <?= json_encode(posSimpleModeEnabled()) ?>,
    starting: <?= json_encode(t('Starting...')) ?>,
    shiftStarted: <?= json_encode(t('Shift Started')) ?>,
    shiftStartedText: <?= json_encode(t('Shift %s started on %s.')) ?>,
    registerWord: <?= json_encode(t('register')) ?>,
    failedToStartShift: <?= json_encode(t('Failed to start shift:')) ?>,
    closing: <?= json_encode(t('Closing...')) ?>,
    shiftEnded: <?= json_encode(t('Shift Ended')) ?>,
    shiftClosedSuccessfully: <?= json_encode(t('Shift closed successfully!')) ?>,
    expectedLabel: <?= json_encode(t('Expected:')) ?>,
    actualLabel: <?= json_encode(t('Actual:')) ?>,
    differenceLabel: <?= json_encode(t('Difference:')) ?>,
    totalSalesLabel: <?= json_encode(t('Total Sales:')) ?>,
    viewZReport: <?= json_encode(t('View Z-Report')) ?>,
    close: <?= json_encode(t('Close')) ?>,
    endShift: <?= json_encode(t('End Shift')) ?>,
    failedToCloseShift: <?= json_encode(t('Failed to close shift:')) ?>,
    cashDrawerTitle: <?= json_encode(t('Cash Drawer')) ?>,
    cashDrawerHtml1: <?= json_encode(t('A web browser cannot send a direct "open drawer" signal.')) ?>,
    cashDrawerHtml2: <?= json_encode(t("If your cash drawer is wired to your receipt printer's kick port, it opens automatically every time a receipt prints — including just now, if one did.")) ?>,
    discountRange: <?= json_encode(t('Discount must be between 0 and 100%')) ?>,
    discountApplied: <?= json_encode(t('Discount Applied')) ?>,
    discountAppliedText: <?= json_encode(t('%d% discount has been applied to this sale.')) ?>,
    addItemsFirst: <?= json_encode(t('Add items to cart first.')) ?>,
    balanceMismatch: <?= json_encode(t('Balance Mismatch')) ?>,
    splitMustEqualTotal: <?= json_encode(t('Total split amounts must equal the total payable (%s)')) ?>,
    addItemsBeforeDiscount: <?= json_encode(t('Add items to cart before applying discount.')) ?>,
    discountAmountLabel: <?= json_encode(t('Discount Amount (%s)')) ?>,
    discountPercentageLabel: <?= json_encode(t('Discount Percentage (%)')) ?>,
    selectAllProducts: <?= json_encode(t('Select All Products')) ?>,
    minSellingPriceInfo: <?= json_encode(t('Min Selling Price: %s (Max: %s%%)')) ?>,
    flexibleAmount: <?= json_encode(t('Flexible Amount')) ?>,
    invalidDiscount: <?= json_encode(t('Invalid Discount')) ?>,
    discountCannotBeNegative: <?= json_encode(t('Discount cannot be negative.')) ?>,
    percentageCannotExceed100: <?= json_encode(t('Percentage cannot be greater than 100.')) ?>,
    noSelection: <?= json_encode(t('No Selection')) ?>,
    selectAtLeastOneProduct: <?= json_encode(t('Please select at least one product to discount.')) ?>,
    priceBelowMinimum: <?= json_encode(t('%s: Price %s is below minimum %s')) ?>,
    resultingPriceNegative: <?= json_encode(t('%s: Resulting price cannot be negative.')) ?>,
    priceValidationFailed: <?= json_encode(t('Price Validation Failed')) ?>,
    otherItemsUpdatedNote: <?= json_encode(t('Note: Other valid items were updated.')) ?>,
    ok: <?= json_encode(t('OK')) ?>,
    successfullyUpdatedItems: <?= json_encode(t('Successfully updated %d items.')) ?>,
    cartQtyLabel: <?= json_encode(t('cart qty:')) ?>,
    barcodeNotFound: <?= json_encode(t('Barcode not found')) ?>,
    handPriceWarn: <?= json_encode(t('Price typed by hand — remove and add again')) ?>,
    discountPermissionDenied: <?= json_encode(t('You do not have permission to apply a discount.')) ?>,
    unitLabel: <?= json_encode(t('Unit')) ?>,
    overrideAndProceed: <?= json_encode(t('Override and Proceed')) ?>,
    availableCredit: <?= json_encode(t('Available Credit')) ?>,
    outstandingLabel: <?= json_encode(t('Outstanding')) ?>,
    totalLabel: <?= json_encode(t('Total:')) ?>,
    shareViaWhatsApp: <?= json_encode(t('Share via WhatsApp')) ?>,
    whatsappNumberLabel: <?= json_encode(t('WhatsApp number (with country code)')) ?>,
    invalidWhatsappNumber: <?= json_encode(t('Please enter a valid phone number.')) ?>,
    // Phase 30 (pos_upgrade_plan.md §9) — Restaurant module strings.
    selectTable: <?= json_encode(t('Select Table')) ?>,
    loadingTables: <?= json_encode(t('Loading tables...')) ?>,
    noTablesSetUp: <?= json_encode(wLabel('No tables set up for this warehouse yet. Ask an admin to add floors and tables under Restaurant > Floors & Tables.', 'No tables set up for this shop yet. Ask an admin to add floors and tables under Restaurant > Floors & Tables.', true)) ?>,
    tableLabel: <?= json_encode(t('Table')) ?>,
    dineInTable: <?= json_encode(t('Dine-in: Table %s')) ?>,
    sentToKitchen: <?= json_encode(t('Sent to the kitchen.')) ?>,
    sendToKitchenFailed: <?= json_encode(t('Could not send this order to the kitchen.')) ?>,
    addItemsBeforeKitchen: <?= json_encode(t('Add items to the order before sending to the kitchen.')) ?>,
    selectTableFirst: <?= json_encode(t('Select a table first.')) ?>,
    // restaurant_plan.md Phase 2
    chooseTable: <?= json_encode(t('Choose table')) ?>,
    openOrder: <?= json_encode(t('open order')) ?>,
    savedToTable: <?= json_encode(t('Saved to table %s.')) ?>,
    addNote: <?= json_encode(t('Add note')) ?>,
    madeToOrder: <?= json_encode(t('made to order')) ?>,
    kitchenSlipReady: <?= json_encode(t('Kitchen slip ready')) ?>,
    splitPickOne: <?= json_encode(t('Choose at least one item to pay now.')) ?>,
    splitNote: <?= json_encode(t('Paying part of the bill — %d item(s) stay on the table.')) ?>,
    splitKept: <?= json_encode(t('The rest of the bill stays on table %s.')) ?>,
    printKitchenSlip: <?= json_encode(t('Print kitchen slip')) ?>,
    itemNoteTitle: <?= json_encode(t('Note for the kitchen')) ?>,
    itemNotePlaceholder: <?= json_encode(t('e.g. less salt, no chilli')) ?>,
    save: <?= json_encode(t('Save')) ?>,
    tableNotInShop: <?= json_encode(t('This table belongs to a different shop than the one you are selling in.')) ?>,
    modifiersLabel: <?= json_encode(t('Options')) ?>,
    modifierRequired: <?= json_encode(t('"%s" is required.')) ?>,
    modifierMinMax: <?= json_encode(t('Choose between %min% and %max% option(s) for "%group%".')) ?>,
    // Phase 31 (pos_upgrade_plan.md §8) — Product Variants strings.
    variantsLabel: <?= json_encode(t('Variants')) ?>,
    selectVariant: <?= json_encode(t('Select Variant')) ?>,
    loadingVariants: <?= json_encode(t('Loading variants...')) ?>,
    noVariantsAvailable: <?= json_encode(t('No variants available.')) ?>,
    // Mobile product-grid render cap.
    showingFirstNProducts: <?= json_encode(t('Showing %shown% of %total% products — search to find more.')) ?>,
    showAllProducts: <?= json_encode(t('Show all %total% products')) ?>,
    prevPage: <?= json_encode(t('Previous')) ?>,
    nextPage: <?= json_encode(t('Next')) ?>,
    productPages: <?= json_encode(t('Product pages')) ?>,
    pageOfTotal: <?= json_encode(t('%from%–%to% of %total% products')) ?>,
    addedToCart: <?= json_encode(t('Added to cart')) ?>,
    wholeNumbersOnly: <?= json_encode(t('%s is sold in whole numbers. Enter a quantity without decimals.')) ?>
};

// 2026-11-03 (core/pos_quantity.php) — goods sold by measure (kg, litre, metre …) can be
// sold in parts: type 0.5 or 0.25 straight into the quantity box. + / − still add or take
// away exactly 1. Goods counted one by one stay whole numbers. The server checks the same
// list again, so the screen is a help, never the only guard.
<?php require_once ROOT_DIR . '/core/pos_quantity.php'; ?>
const POS_DECIMAL_UNITS = <?= json_encode(posDecimalUnits()) ?>;
function posUnitAllowsDecimal(unit) {
    const u = String(unit || '').trim().toLowerCase().replace(/\.+$/, '');
    return u !== '' && POS_DECIMAL_UNITS.indexOf(u) !== -1;
}
/** A cart line may hold a fraction when its unit is sold by measure (never a serial-tracked line). */
function posLineAllowsDecimal(item) {
    if (!item || item.serial_numbers) return false;
    return posUnitAllowsDecimal(item.unit_label || item.unit);
}
/** Round a quantity to 3 decimal places, so 0.1 + 1 never shows as 1.0999999. */
function posRoundQty(n) {
    return Math.round((parseFloat(n) || 0) * 1000) / 1000;
}
/** Quantity as people read it: 1 → "1", 0.5 → "0.5", 1500 → "1,500". */
function posFmtQty(n) {
    return posRoundQty(n).toLocaleString('en-US', { maximumFractionDigits: 3 });
}
/**
 * Read a typed quantity. Returns the clean number, or null when it can't be used
 * (empty, 0, negative, or a fraction on a whole-number item — a short note says why).
 */
function posReadTypedQty(value, allowDecimal, productName) {
    const n = posRoundQty(String(value === undefined || value === null ? '' : value).replace(',', '.'));
    if (!(n > 0)) return null;
    if (!allowDecimal && n !== Math.round(n)) {
        Swal.fire({ toast: true, position: 'top-end', icon: 'info', timer: 2600, showConfirmButton: false,
            titleText: PT.wholeNumbersOnly.replace('%s', caseFormatJs(productName || '')) });
        return null;
    }
    return n;
}

// Prices are never changed at the till (2026-11-10, owner's decision): a lower price for one customer is a
// Discount (its own right, the toolbar button gated in pos.php); the price itself is changed only where it is
// stored — the product, or the batch inside the shop. api/pos/process_sale.php refuses a hand-typed price.

// Phase 15 (pos_upgrade_plan.md §8) — safeOutput() is a per-page LOCAL JS
// convention in this codebase (each page defines its own copy, never a
// global header.php helper — see tests/test_pos_phase8_registers_cli.php
// §3d, a regression guard added after a real ReferenceError bug). Needed
// here for the unit-conversion cart badge / dropdown labels.
function safeOutput(str) {
    if (str === null || str === undefined) return '';
    return String(str)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}

// "Add Product" shortcut — opens the full product registration page, tagged
// to redirect back here (not to the general Products list) once saved.
function openNewProductPage() {
    const returnUrl = <?= json_encode(getUrl('pos')) ?>;
    window.location.href = <?= json_encode(getUrl('product_create')) ?> + '?return=' + encodeURIComponent(returnUrl);
}

// "Add Product" shortcut — the Receive Stock window (shared with the Receive Stock page).
<?php include __DIR__ . '/restock_modal_js.php'; ?>

// Phase 10 (pos_upgrade_plan.md §7) — Select2 AJAX customer search. $parent is
// set only while the field sits inside the phone cart sheet: the sheet's focus
// trap would otherwise block typing in a dropdown attached to <body>.
function initCustomerSelect($parent) {
    const $s = $('#customerSelect');
    if ($s.hasClass('select2-hidden-accessible')) $s.select2('destroy');
    const opts = {
        theme: 'bootstrap-5', width: '100%', placeholder: <?= json_encode(t('Walk-in Customer')) ?>, allowClear: true,
        ajax: {
            url: '<?= buildUrl('/api/pos/search_customers.php') ?>',
            dataType: 'json', delay: 300, cache: true,
            data: p => ({ q: p.term })
        }
    };
    if ($parent) opts.dropdownParent = $parent;
    $s.select2(opts);
}

$(document).ready(function() {
    // Phase 10 (pos_upgrade_plan.md §7) — Select2 AJAX customer search, replacing
    // the old plain <select> hard-limited to 50 rows with no search at all.
    initCustomerSelect();

    // "Add Product" shortcut — the Receive Stock window (only rendered when the
    // cashier holds pos_restock; restock_modal.php's own PHP gate). After a save
    // it closes and the product grid reloads with the new stock.
    initRestockModal(function () {
        $('#restockProductModal').modal('hide');
        if (typeof loadProducts === 'function') loadProducts();
    });

    // Phase 11 (pos_upgrade_plan.md §7) — show the selected customer's loyalty
    // balance and cap how many points they can redeem. Walk-in (no selection)
    // hides the section — points can't be earned/redeemed without a customer.
    $('#customerSelect').on('select2:select', function (e) {
        const points = e.params.data.loyalty_points || 0;
        $('#loyaltyAvailablePoints').text(points.toLocaleString());
        $('#redeemPointsInput').attr('max', points).val(0);
        $('#loyaltyPointsSection').removeClass('d-none');
        // Phase 14 (pos_upgrade_plan.md §8) — auto-apply this customer's price
        // tier if they have one set; the cashier can still change it manually.
        if ($('#posPriceGroupId').length && e.params.data.default_price_group_id) {
            $('#posPriceGroupId').val(e.params.data.default_price_group_id).trigger('change');
        }
        // Phase 19 (pos_upgrade_plan.md §8) — show available credit so a
        // cashier can see it before attempting a credit sale, not just after
        // being blocked. Server independently re-validates at checkout regardless.
        const limit = parseFloat(e.params.data.credit_limit) || 0;
        const outstanding = parseFloat(e.params.data.outstanding_balance) || 0;
        const available = limit - outstanding;
        if (limit > 0) {
            $('#customerCreditInfo').removeClass('d-none').html(
                `<i class="bi bi-credit-card"></i> ${PT.availableCredit}: <strong class="${available <= 0 ? 'text-danger' : 'text-success'}">${POS_CURRENCY} ${available.toLocaleString()}</strong>` +
                (outstanding > 0 ? ` <span class="text-muted">(${PT.outstandingLabel}: ${POS_CURRENCY} ${outstanding.toLocaleString()})</span>` : '')
            );
        } else {
            $('#customerCreditInfo').addClass('d-none').html('');
        }
        calculateCartTotal();
    }).on('select2:clear select2:unselect', function () {
        $('#loyaltyPointsSection').addClass('d-none');
        $('#redeemPointsInput').val(0);
        $('#customerCreditInfo').addClass('d-none').html('');
        // Back to the till's default price list for a walk-in / cleared customer —
        // Selling settings (Retail, or Wholesale when chosen); Retail on a Restaurant-only shop.
        if ($('#posPriceGroupId').length) {
            $('#posPriceGroupId').val(String(posDefaultGroupForShop() || $('#posPriceGroupId option:first').val())).trigger('change');
        }
        calculateCartTotal();
    });

    // Phase 10 (pos_upgrade_plan.md §7) — inline "+ New Customer" quick-add.
    $('#btnQuickAddCustomer').on('click', function () {
        $('#qac_name, #qac_phone').val('');
        new bootstrap.Modal(document.getElementById('quickAddCustomerModal')).show();
    });
    $('#btnSaveQuickCustomer').on('click', function () {
        const name = $('#qac_name').val().trim();
        if (!name) { Swal.fire(<?= json_encode(t('Name required')) ?>, <?= json_encode(t("Please enter the customer's name.")) ?>, 'warning'); return; }
        const btn = $(this);
        btn.prop('disabled', true);
        $.post('<?= buildUrl('/api/quick_add_customer.php') ?>', {
            customer_name: name, phone: $('#qac_phone').val().trim()
        }, function (res) {
            if (res.success) {
                bootstrap.Modal.getInstance(document.getElementById('quickAddCustomerModal')).hide();
                setCustomerSelection(res.customer_id, name);
                saveCartToStorage();
                Swal.fire({ icon: 'success', title: <?= json_encode(t('Customer Added')) ?>, text: <?= json_encode(t('%s has been added and selected.')) ?>.replace('%s', name), timer: 1800, showConfirmButton: false });
            } else {
                Swal.fire(<?= json_encode(t('Error')) ?>, res.message, 'error');
            }
        }, 'json').always(() => btn.prop('disabled', false));
    });

    // Load cart from localStorage
    loadCartFromStorage();

    // Phase 6 (pos_upgrade_plan.md): the dropdown's <option> list is already
    // narrowed server-side to this cashier's own warehouse assignment. If
    // that leaves exactly one choice, lock it — no illusion of a choice that
    // isn't really there. More than one (e.g. a supervisor covering several
    // warehouses) stays a real dropdown, just constrained to their set.
    //
    // Shop scope (2026-09-16): a shift opened on a shop-assigned register
    // takes priority over both of the above — the shop is a fact of the
    // shift itself (stamped at Open Shift, cash_register_shifts.warehouse_id),
    // not a per-sale choice, so it's always locked regardless of how many
    // warehouses this cashier could otherwise pick from.
    (function () {
        if (POS_SHIFT_WAREHOUSE_ID) {
            $('#posWarehouseId').val(String(POS_SHIFT_WAREHOUSE_ID)).prop('disabled', true);
            return;
        }
        const $realOptions = $('#posWarehouseId option').filter(function () { return $(this).val() !== ''; });
        if ($realOptions.length === 1) {
            $('#posWarehouseId').val($realOptions.first().val()).prop('disabled', true);
        } else if ($realOptions.length > 1 && POS_SIMPLE_MODE) {
            // Simple Mode: reopen on the shop this user last sold from, if it's still theirs.
            const key = 'pos_last_shop_' + POS_USER_ID;
            let last = null;
            try { last = localStorage.getItem(key); } catch (e) {}
            if (last && $realOptions.filter(function () { return $(this).val() === last; }).length) {
                $('#posWarehouseId').val(last);
            }
            $('#posWarehouseId').on('change', function () {
                try { localStorage.setItem(key, $(this).val() || ''); } catch (e) {}
            });
        } else if ($realOptions.length === 0) {
            $('#posWarehouseId').after(
                '<div class="text-danger small mt-1" id="posNoWarehouseWarning">' +
                '<i class="bi bi-exclamation-triangle"></i> ' + <?= json_encode(wLabel('No warehouse is assigned to your account — contact an administrator.', 'No shop is assigned to your account — contact an administrator.', true)) ?> + '</div>'
            );
        }
    })();

    // Phase 14 (pos_upgrade_plan.md §8) — selling price tiers. Only rendered
    // when more than one active group exists (see pos.php); sync the initial
    // selection and reload the product grid (with its resolved
    // effective_price) whenever the cashier changes it. Existing cart lines
    // keep the price they were added at — only new additions use the new
    // group, matching how a real till behaves.
    if ($('#posPriceGroupId').length) {
        posSelectedPriceGroupId = parseInt($('#posPriceGroupId').val()) || 0;
        $('#posPriceGroupId').on('change', function () {
            posSelectedPriceGroupId = parseInt($(this).val()) || 0;
            loadProducts();
        });
    }

    // Shared Project → Warehouse cascade (assets/js/warehouse-project-filter.js):
    // no project -> only warehouses not assigned to any project;
    // project selected -> only that project's warehouses.
    //
    // Shop scope (2026-09-16): skipped entirely while POS_SHIFT_WAREHOUSE_ID
    // is locked — the shop is a fixed fact of the shift, not something a
    // Project change should ever show/hide or clear. Binding it anyway would
    // let the cascade hide the locked <option> the moment the cashier picks a
    // project whose warehouses don't include this shop, even though the
    // select stays disabled at that value.
    if (!POS_SHIFT_WAREHOUSE_ID) {
        bindWarehouseToProject({
            project:    '#posProjectId',
            warehouse:  '#posWarehouseId',
            onFiltered: function () { loadProducts(); }
        });
    } else {
        // Shop is fixed, but a Project change must still refresh the product
        // grid (project_id is part of the product query) — just without the
        // cascade's warehouse show/hide logic touching the locked select.
        $('#posProjectId').on('change', function () { loadProducts(); });
    }

    // VAT selector — two options only (No Tax / VAT 18%), cashier-chosen. Sync with
    // any restored cart, then apply the chosen rate to every line on change.
    if (cart.length) {
        saleVatRate = (parseFloat(cart[0].tax_rate) === 18) ? 18 : 0;
        cart.forEach(item => { item.tax_rate = saleVatRate; });
    }
    $('#saleVatSelect').val(String(saleVatRate));
    $('#saleVatSelect').on('change', function() {
        saleVatRate = (parseFloat($(this).val()) === 18) ? 18 : 0;
        cart.forEach(item => { item.tax_rate = saleVatRate; });
        updateCartDisplay();
        saveCartToStorage();
    });

    if (POS_SIMPLE_MODE) {
        // Pinned cart panel sits right under the fixed site header (.header-wrapper).
        const syncPosTop = function () {
            const h = document.querySelector('.header-wrapper');
            document.documentElement.style.setProperty('--pos-top', (h ? h.offsetHeight : 0) + 'px');
        };
        syncPosTop();
        $(window).on('resize', syncPosTop);
    }

    // Older links (?restock=1) still open the Receive Stock window here;
    // the menus now go to the Receive Stock page instead.
    if (new URLSearchParams(location.search).get('restock') === '1' && document.getElementById('restockProductModal')) {
        openRestockProductModal();
    }

    // Load initial data
    loadCategories();
    loadProducts();
    
    // Live search with debouncing
    let searchTimeout;
    $('#productSearch').on('keyup', function(e) {
        clearTimeout(searchTimeout);
        const searchTerm = $(this).val().trim();
        
        // Search after 500ms of no typing
        searchTimeout = setTimeout(function() {
            console.log('Live search:', searchTerm);
            loadProducts('all', searchTerm);
        }, 500);
        
        // Immediate search on Enter
        if (e.key === 'Enter') {
            clearTimeout(searchTimeout);
            searchProducts();
        }
    });
    
    // Payment method change
    $('input[name="paymentMethod"]').change(function() {
        const method = $(this).val();
        $('#cashPaymentSection').toggle(method === 'cash');
        // 2026-11-17 — credit: the part paid now, how, and the balance owed.
        $('#creditPaymentSection').toggle(method === 'credit');
        if (method === 'credit') { $('#creditPaidNow').val('0'); updateCreditSummary(); }
        if (method === 'cash') {
            const currentTotal = parseFloat($('#cartTotal').text().replace(POS_CURRENCY + ' ', '').replace(/,/g, '')) || 0;
            if (currentTotal > 0) $('#amountTendered').val(currentTotal.toFixed(2));
            calculateChange();
        } else if (method === 'credit') {
            // Clear any cash amount so credit sales are never recorded as cash receipts
            $('#amountTendered').val('0');
            calculateChange();
        }
    });
    
    // Calculate difference when ending cash changes
    $('#endingCash').on('input', function() {
        const ending = parseFloat($(this).val()) || 0;
        const calculated = <?= $cash_balance ?>;
        const difference = ending - calculated;
        $('#cashDifference').text(POS_CURRENCY + ' ' + difference.toFixed(2));
    });
    
    // Keyboard shortcuts
    $(document).keydown(function(e) {
        if (e.key === 'F1') {
            e.preventDefault();
            $('#productSearch').focus();
        } else if (e.key === 'F2') {
            e.preventDefault();
            clearCart();
        } else if (e.key === 'F3') {
            e.preventDefault();
            processPayment();
        } else if (e.key === 'F9') {
            e.preventDefault();
            showHeldSales();
        } else if (e.key === 'Escape') {
            e.preventDefault();
            $('#productSearch').val('');
            loadProducts();
        }
    });
});

// Phase 10 (pos_upgrade_plan.md §7) — the customer <select> is now Select2-in-
// AJAX-mode, so it has no static <option> list to pick from any more. Setting
// .val(id) alone can't show the right label for an id Select2 has never seen
// (e.g. restoring from localStorage, or loading a held sale) — this creates a
// real <option> with the correct text first, then selects it and refreshes
// the visible Select2 widget via 'change'.
function setCustomerSelection(id, text) {
    const $sel = $('#customerSelect');
    if (!id) { $sel.val('').trigger('change'); return; }
    if (!$sel.find(`option[value="${id}"]`).length) {
        $sel.append(new Option(text || (<?= json_encode(t('Customer #')) ?> + id), id, true, true));
    } else {
        $sel.val(id);
    }
    $sel.trigger('change');
}

// Save/Load cart from localStorage.
// The browser keeps ONE cart per device, and a restaurant tablet is shared by the waiter and the cashier.
// So the cart is saved with WHO made it and WHICH table/held order it belongs to (2026-11-10):
//  - another person's cart is never shown (it was showing up as a new walk-in sale → paid twice);
//  - a table's order lives on its table on the server: it is never brought back as a loose walk-in sale.
//    Only items not yet saved to their table come back, and only when that same table is opened again.
function saveCartToStorage() {
    try {
        localStorage.setItem('pos_cart', JSON.stringify({
            v: 2, user: POS_USER_ID, table: currentTableId || null, hold: currentHoldId || null, items: cart
        }));
        localStorage.setItem('pos_customer', $('#customerSelect').val() || '');
        localStorage.setItem('pos_customer_name', $('#customerSelect option:selected').text() || '');
    } catch (e) {
        console.error('Error saving cart:', e);
    }
}

/** What may come back from storage for THIS person on THIS screen: the items, or null (nothing). Pure — tested. */
function posStoredCartFor(saved, userId, urlTable) {
    if (!saved || typeof saved !== 'object' || Array.isArray(saved)) return null;   // old format: owner unknown
    if (saved.v !== 2 || String(saved.user) !== String(userId)) return null;          // someone else's cart
    const items = Array.isArray(saved.items) ? saved.items : [];
    if (saved.hold) return null;                                                     // saved on its table — the server has it
    if (saved.table) return String(saved.table) === String(urlTable || '') ? items : null;   // unsaved table items: only on that table
    return items;
}

function loadCartFromStorage() {
    try {
        const raw = localStorage.getItem('pos_cart');
        const savedCustomer = localStorage.getItem('pos_customer');
        const savedCustomerName = localStorage.getItem('pos_customer_name');
        if (!raw) return;
        const urlTable = new URLSearchParams(window.location.search).get('table');
        const items = posStoredCartFor(JSON.parse(raw), POS_USER_ID, urlTable);
        if (items === null) { clearCartStorage(); return; }   // not this person's, or it belongs on a table
        cart = items;
        updateCartDisplay();
        if (savedCustomer) {
            setCustomerSelection(savedCustomer, savedCustomerName);
        }
    } catch (e) {
        console.error('Error loading cart:', e);
        cart = [];
        clearCartStorage();
    }
}

function clearCartStorage() {
    try {
        localStorage.removeItem('pos_cart');
        localStorage.removeItem('pos_customer');
        localStorage.removeItem('pos_customer_name');
    } catch (e) {
        console.error('Error clearing cart storage:', e);
    }
}

function loadCategories() {
    $.ajax({
        url: '<?= buildUrl('/api/get_categories.php') ?>',
        type: 'GET',
        data: { type: 'product', status: 'active' },
        dataType: 'json',
        success: function(response) {
            if (response.success) {
                categories = response.data;
                const container = $('#categoryButtons');
                
                // Add category buttons with data-category attribute
                categories.slice(0, 8).forEach(category => {
                    container.append(`
                        <button type="button" class="btn btn-sm btn-outline-secondary"
                                data-category="${category.category_id}"
                                onclick="loadProductsByCategory(${category.category_id})">
                            ${caseFormatJs(category.category_name)}
                        </button>
                    `);
                });
            }
        },
        error: function(xhr, status, error) {
            console.error('Error loading categories:', error);
        }
    });
}

let loadProductsXhr = null; // To track and abort previous requests

function loadProducts(categoryId = 'all', searchTerm = '') {
    if (loadProductsXhr) loadProductsXhr.abort(); // Abort previous request before starting new one

    applyPosModeUi(); // Phase 30 (pos_upgrade_plan.md §9)

    $('#loadingProducts').show();
    $('#productGrid').empty();

    // No shop chosen yet, by someone who may only see their own shops: the
    // product API would refuse (403) and show a red error. Ask for the shop instead.
    const $shopSel = $('#posWarehouseId');
    if (!$shopSel.val() && !POS_ALL_SHOPS && $shopSel.find('option').filter(function () { return this.value !== ''; }).length > 1) {
        $('#loadingProducts').hide();
        $shopSel.addClass('pos-shop-needed').one('change', function () { $(this).removeClass('pos-shop-needed'); });
        $('#productGrid').html(`
            <div class="col-12 text-center py-5">
                <i class="bi bi-shop" style="font-size: 3rem; color: #0d6efd;"></i>
                <h5 class="mt-3">${PT.chooseShopTitle}</h5>
                <p class="text-muted">${PT.chooseShopHelp}</p>
            </div>
        `);
        return;
    }

    console.log('=== LOADING PRODUCTS ===');
    console.log('Category:', categoryId);
    console.log('Search:', searchTerm);
    
    const apiUrl = '<?= buildUrl('/api/pos/simple_products.php') ?>';
    const warehouseId = $('#posWarehouseId').val();
    const projectId = $('#posProjectId').val();
    
    loadProductsXhr = $.ajax({
        url: apiUrl,
        url: apiUrl,
        type: 'GET',
        data: {
            category: categoryId !== 'all' ? categoryId : '',
            search: searchTerm,
            warehouse_id: warehouseId,
            project_id: projectId,
            price_group_id: posSelectedPriceGroupId || '',
            menu_only: posMenuModeOn() ? 1 : ''   // restaurant shops only; '' (ignored) everywhere else
        },
        dataType: 'json',
        success: function(response) {
            // Menu view with nothing on the Menu yet: show the products instead of an empty till.
            if (posRestaurantOnlyShop() && !searchTerm && (categoryId === 'all' || categoryId === '' || categoryId === undefined)
                && response.success && !(response.data && response.data.length > 0)) {
                // A Restaurant shop with nothing on its Menu yet: say so (never fall back to retail products).
                $('#loadingProducts').hide();
                $('#productGrid').html('<div class="col-12 text-center py-5"><i class="bi bi-journal-richtext" style="font-size:3rem;color:#0d6efd"></i><h5 class="mt-3">' + PT.menuEmpty + '</h5><a class="btn btn-primary mt-2" href="<?= getUrl('restaurant/menu') ?>">' + PT.openMenu + '</a></div>');
                return;
            }
            if (posMenuModeOn() && !posRestaurantOnlyShop() && !searchTerm && (categoryId === 'all' || categoryId === '' || categoryId === undefined)
                && !(response.success && response.data && response.data.length > 0)) {
                posMenuOnly = false;
                $('#posViewAll').prop('checked', true);
                loadProducts();
                return;
            }
            console.log('=== API RESPONSE ===');
            console.log('Success:', response.success);
            console.log('Data:', response.data);
            console.log('Count:', response.data ? response.data.length : 0);
            
            $('#loadingProducts').hide();
            
            if (response.success && response.data && response.data.length > 0) {
                products = response.data;
                // Keep a full-catalog copy for the barcode scanner so it can find
                // any product even when the grid is filtered to one category.
                if (categoryId === 'all' || categoryId === '' || categoryId === undefined) {
                    if (posMenuModeOn()) {
                        // Menu view: build the Menu's own category chips; leave the scanner's catalog alone.
                        if (!searchTerm) {
                            posMenuCategoryIds = [...new Set(response.data.map(p => parseInt(p.category_id, 10)))];
                            posRenderMenuChips('all');
                        }
                    } else {
                        allProducts = response.data;
                    }
                }
                const grid = $('#productGrid');
                grid.empty();

                // Default render cap: show only the first N products when
                // no search term and no specific category is active. Mobile
                // uses a smaller default (10) so the grid loads fast and fits
                // the screen; desktop keeps the larger default (20). Both are
                // configurable in POS Settings. Typing a search or tapping a
                // category reveals the full matching set immediately.
                const DEFAULT_DISPLAY_LIMIT = window.innerWidth < 768
                    ? <?= (int)get_setting('pos_products_display_limit_mobile', '10') ?>
                    : <?= (int)get_setting('pos_products_display_limit', '20') ?>;
                // Simple Mode on phones: page through the current (filtered) list,
                // DEFAULT_DISPLAY_LIMIT tiles per page, instead of capping it.
                if (POS_SIMPLE_MODE && window.innerWidth < 768) {
                    posPager.list = response.data;
                    posPager.size = Math.max(1, DEFAULT_DISPLAY_LIMIT);
                    posRenderPage(1, false);
                    return;
                }

                const isDefaultView = !searchTerm && (categoryId === 'all' || categoryId === '' || categoryId === undefined);
                const capped = isDefaultView && !posShowAllProducts && response.data.length > DEFAULT_DISPLAY_LIMIT;
                const renderList = capped ? response.data.slice(0, DEFAULT_DISPLAY_LIMIT) : response.data;

                console.log('Rendering', renderList.length, 'of', products.length, 'products...');

                renderList.forEach(product => grid.append(posProductTileHtml(product)));

                if (capped && POS_SIMPLE_MODE) {
                    grid.append(`
                        <div class="col-12 text-center py-2">
                            <button type="button" class="btn btn-outline-primary" onclick="posShowAllProducts = true; loadProducts();">
                                <i class="bi bi-grid-3x3-gap me-1"></i>${PT.showAllProducts.replace('%total%', response.data.length)}
                            </button>
                        </div>
                    `);
                } else if (capped) {
                    grid.append(`
                        <div class="col-12 text-center py-2">
                            <small class="text-muted">${PT.showingFirstNProducts.replace('%shown%', renderList.length).replace('%total%', response.data.length)}</small>
                        </div>
                    `);
                }

                console.log('Products rendered successfully!');
            } else {
                console.warn('No products in response');
                $('#productGrid').html(`
                    <div class="col-12 text-center py-5">
                        <i class="bi bi-search" style="font-size: 3rem; color: #6c757d;"></i>
                        <h5 class="mt-3 text-muted">${PT.noProductsFound}</h5>
                        <p class="text-muted">${PT.tryDifferentSearch}</p>
                    </div>
                `);
            }
        },
        error: function(xhr, status, error) {
            console.error('=== API ERROR ===');
            console.error('Status:', status);
            console.error('Error:', error);
            console.error('Response:', xhr.responseText);
            console.error('Status Code:', xhr.status);
            
            $('#loadingProducts').hide();
            $('#productGrid').html(`
                <div class="col-12 text-center py-5">
                    <i class="bi bi-exclamation-triangle" style="font-size: 3rem; color: #dc3545;"></i>
                    <h5 class="mt-3 text-danger">${PT.errorLoadingProducts}</h5>
                    <p class="text-muted">${PT.statusLabel} ${xhr.status} - ${error}</p>
                    <button class="btn btn-primary" onclick="loadProducts()">${PT.retry}</button>
                </div>
            `);
        }
    });
}

// One product tile (shared by the full grid and the phone pager).
function posProductTileHtml(product) {
    const isService = product.is_service == 1 || product.is_service == '1';
    // restaurant_plan.md Phase 2 — on a restaurant shop a no-stock item is a dish.
    const isDish = isService && posRestaurantActive();
    const projectStock = parseFloat(product.project_stock) || 0;
    
    // Determine image content
    let imageContent;
    if (product.image_url) {
        let imgPath = product.image_url;
        if (!imgPath.startsWith('http') && !imgPath.startsWith('/')) {
             imgPath = '../../../' + product.image_url; 
        }
        imageContent = `<img src="${imgPath}" alt="${caseFormatJs(product.product_name)}" style="height: 100%; max-width: 100%; object-fit: contain;">`;
    } else {
        imageContent = `<i class="bi ${isDish ? 'bi-egg-fried' : (isService ? 'bi-briefcase' : 'bi-box-seam')}" style="font-size: 3rem; color: #0d6efd;"></i>`;
    }

    // Phase 31 (pos_upgrade_plan.md §8) — a variant parent (variant_count > 0)
    // renders as ONE tile; tapping it opens the variant picker instead of
    // going straight to quick-view/add-to-cart. A plain, non-variant product
    // (variant_count is always 0 unless pos_advanced is entitled) behaves
    // byte-for-byte as before.
    const variantCount = parseInt(product.variant_count) || 0;
    const tileClickHandler = variantCount > 0
        ? `openVariantPicker(${product.product_id})`
        : (POS_SIMPLE_MODE ? `posTapProduct(${product.product_id})` : `showProductQuickView(${product.product_id})`);

    const card = `
        <div class="col-6 col-sm-6 col-md-6 col-lg-4 col-xl-3">
            <div class="card product-card h-100 ${projectStock > 0 ? 'border-info shadow-sm' : ''}" onclick="${tileClickHandler}">
                <div class="card-body text-center p-2">
                    <div class="mb-2" style="height: 80px; display: flex; align-items: center; justify-content: center; overflow: hidden; position: relative;">
                        ${imageContent}
                        ${!isService && product.stock_quantity <= 10 ? '<span class="badge bg-danger position-absolute top-0 end-0" style="font-size: 8px;">' + PT.lowStock + '</span>' : ''}
                        ${projectStock > 0 ? '<span class="badge bg-info position-absolute top-0 start-0" style="font-size: 8px;"><i class="bi bi-star-fill"></i> ' + PT.projectStock + '</span>' : ''}
                        ${variantCount > 0 ? '<span class="badge bg-primary position-absolute bottom-0 end-0" style="font-size: 8px;"><i class="bi bi-diagram-2"></i> ' + variantCount + ' ' + PT.variantsLabel + '</span>' : ''}
                    </div>
                    ${isDish ? '' : (isService ? '<span class="badge bg-info text-white mb-1">' + PT.service + '</span>' : '')}
                    <h6 class="card-title mb-1 small text-truncate fw-bold" title="${caseFormatJs(product.product_name)}">${caseFormatJs(product.product_name)}</h6>
                    ${POS_SIMPLE_MODE ? '' : `<p class="card-text text-muted small mb-1">${product.sku || ''}</p>`}
                    <p class="card-text fw-bold text-primary mb-1">${POS_CURRENCY} ${parseFloat(product.effective_price ?? product.selling_price).toLocaleString()}</p>
                    ${!isService ? `<p class="card-text small ${product.stock_quantity <= 10 ? 'text-danger fw-bold' : 'text-muted'}">
                        ${PT.qtyLabel} ${product.stock_quantity}
                    </p>` : (isDish ? '<p class="card-text small text-muted">' + PT.madeToOrder + '</p>' : '<p class="card-text small text-muted"><i class="bi bi-infinity"></i> ' + PT.service + '</p>')}
                </div>
            </div>
        </div>
    `;
    return card;
}

// Simple Mode phone pager: the loaded (already filtered) list, posPager.size per page.
const posPager = { list: [], size: 10, page: 1 };

// Pager items. level 0: first, last, current ±1 with "…" gaps;
// level 1: current ±1 only; level 2: also arrow-only Previous/Next.
function posPagerItems(pages, level) {
    const p = posPager.page;
    const nums = [...new Set(level === 0 ? [1, pages, p - 1, p, p + 1] : [p - 1, p, p + 1])]
        .filter(n => n >= 1 && n <= pages).sort((a, b) => a - b);
    const item = (label, target, opts) => `<li class="page-item${opts.active ? ' active' : ''}${opts.disabled ? ' disabled' : ''}">`
        + (opts.disabled || opts.active || target === null
            ? `<span class="page-link"${opts.title ? ` title="${opts.title}"` : ''}>${label}</span>`
            : `<a class="page-link" href="#" data-page="${target}"${opts.title ? ` title="${opts.title}" aria-label="${opts.title}"` : ''}>${label}</a>`) + '</li>';
    let html = item(level < 2 ? '&lsaquo; ' + PT.prevPage : '&lsaquo;', p - 1, { disabled: p === 1, title: PT.prevPage });
    nums.forEach((n, i) => {
        if (i > 0 && n - nums[i - 1] > 1) html += item('&hellip;', null, { disabled: true });
        html += item(n, n, { active: n === p });
    });
    html += item(level < 2 ? PT.nextPage + ' &rsaquo;' : '&rsaquo;', p + 1, { disabled: p === pages, title: PT.nextPage });
    return html;
}

function posRenderPage(page, scroll) {
    const pages = Math.max(1, Math.ceil(posPager.list.length / posPager.size));
    posPager.page = Math.min(Math.max(1, page), pages);
    const start = (posPager.page - 1) * posPager.size;
    const grid = $('#productGrid');
    grid.empty();
    posPager.list.slice(start, start + posPager.size).forEach(p => grid.append(posProductTileHtml(p)));

    if (pages > 1) {
        grid.append(`<div class="col-12 py-2"><nav aria-label="${PT.productPages}"><ul class="pagination justify-content-center flex-nowrap mb-0" id="posProductPager">${posPagerItems(pages, 0)}</ul></nav>`
            + `<div class="text-center text-muted small mt-1">${PT.pageOfTotal.replace('%from%', start + 1).replace('%to%', Math.min(start + posPager.size, posPager.list.length)).replace('%total%', posPager.list.length)}</div></div>`);
        // Always one row: compact step by step until it fits the screen width.
        const ul = document.getElementById('posProductPager');
        for (let level = 1; level <= 2 && ul && ul.scrollWidth > ul.clientWidth + 1; level++) {
            ul.innerHTML = posPagerItems(pages, level);
        }
    }
    if (scroll) {
        const top = document.getElementById('productGrid').getBoundingClientRect().top + window.scrollY - 140;
        window.scrollTo({ top: Math.max(0, top), behavior: 'smooth' });
    }
}

$(document).on('click', '#posProductPager a[data-page]', function (e) {
    e.preventDefault();
    posRenderPage(parseInt($(this).data('page'), 10), true);
});

function loadProductsByCategory(categoryId) {
    console.log('Loading category:', categoryId);
    
    // Update active button
    $('#categoryButtons button').removeClass('active btn-primary').addClass('btn-outline-secondary');
    
    // Find and activate the clicked button
    if (categoryId === 'all') {
        $('#categoryButtons button:first').removeClass('btn-outline-secondary').addClass('active btn-primary');
    } else {
        $('#categoryButtons button').each(function() {
            if ($(this).data('category') == categoryId) {
                $(this).removeClass('btn-outline-secondary').addClass('active btn-primary');
            }
        });
    }
    
    // Clear search when changing category
    $('#productSearch').val('');
    
    // Load products for this category
    loadProducts(categoryId, '');
}

// Restaurant simplicity pass — the Menu view's own group chips: only groups that hold Menu items
// (not the shop's 30 retail categories). Never used on a retail shop.
function posRenderMenuChips(activeId) {
    const strip = $('#menuCategoryButtons');
    if (!strip.length) return;
    const ids = posMenuCategoryIds || [];
    const allLabel = PT.allShort;
    let html = `<button type="button" class="btn btn-sm ${activeId === 'all' ? 'btn-primary active' : 'btn-outline-secondary'}" onclick="loadMenuCategory('all')">${safeOutput(allLabel)}</button>`;
    ids.forEach(function (id) {
        const cat = categories.find(c => parseInt(c.category_id, 10) === id);
        if (!cat) return;
        html += `<button type="button" class="btn btn-sm ${activeId === id ? 'btn-primary active' : 'btn-outline-secondary'}" onclick="loadMenuCategory(${id})">${caseFormatJs(cat.category_name)}</button>`;
    });
    strip.html(html);
}
function loadMenuCategory(categoryId) {
    $('#productSearch').val('');
    if (categoryId !== 'all') posRenderMenuChips(categoryId);
    loadProducts(categoryId, '');
}
// Menu | All products switch (restaurant/hybrid shops only — the row stays hidden on a retail shop).
$(document).on('change', 'input[name="posView"]', function () {
    posMenuOnly = (this.value === 'menu');
    posShowAllProducts = false;
    $('#productSearch').val('');
    if (!posMenuOnly) {
        $('#categoryButtons button').removeClass('active btn-primary').addClass('btn-outline-secondary');
        $('#categoryButtons button:first').removeClass('btn-outline-secondary').addClass('active btn-primary');
    }
    loadProducts('all', '');
});

function searchProducts() {
    const searchTerm = $('#productSearch').val().trim();
    console.log('Manual search:', searchTerm);
    
    // Reset category to "All" when searching
    $('#categoryButtons button').removeClass('active btn-primary').addClass('btn-outline-secondary');
    $('#categoryButtons button:first').removeClass('btn-outline-secondary').addClass('active btn-primary');
    if (posMenuModeOn()) posRenderMenuChips('all');

    loadProducts('all', searchTerm);
}

let currentProductUnits = []; // Phase 15 (pos_upgrade_plan.md §8) — this product's extra selling units
let currentProductSerials = []; // Phase 26 (pos_upgrade_plan.md §9) — this product's in_stock serials in the current warehouse
let selectedSerials = [];       // the cashier's checked subset for the line about to be added
let currentProductModifierGroups = []; // Phase 30 (pos_upgrade_plan.md §9) — full group+option defs linked to this product
let selectedModifierOptions = [];      // the cashier's checked options for the line about to be added

// Simple Mode: a tap adds 1 of the base unit straight to the cart. Anything that
// needs a choice — serials, extra selling units, restaurant modifiers — or whose
// unit list is unknown (unit_count null) still opens the quick-view popup.
function posTapProduct(productId) {
    const product = products.find(p => p.product_id == productId);
    if (!product) return;
    const restaurantShop = POS_RESTAURANT_ENABLED
        && (POS_WAREHOUSE_MODES[parseInt($('#posWarehouseId').val() || 0, 10)] || 'retail') !== 'retail';
    const unitCount = (product.unit_count === null || product.unit_count === undefined) ? -1 : parseInt(product.unit_count, 10);
    // Restaurant shop: the popup is only for items that have add-on groups (or whose count is unknown) —
    // every other dish/drink is one tap. A retail shop never reaches the add-on check.
    const modCount = (product.modifier_group_count === null || product.modifier_group_count === undefined) ? -1 : parseInt(product.modifier_group_count, 10);
    const restaurantNeedsPopup = restaurantShop && modCount !== 0;
    const needsPopup = product.track_serials == 1 || restaurantNeedsPopup || unitCount !== 0;
    if (needsPopup) {
        showProductQuickView(productId);
        return;
    }

    const price = parseFloat(product.effective_price ?? product.selling_price) || 0;
    // Same merge rule as addToCart(): only a plain base-unit line, never one
    // carrying a unit, serials or modifiers.
    const existing = cart.find(item => item.product_id == product.product_id
        && !item.unit_label && !item.serial_numbers && !item.modifiers);
    if (existing) {
        existing.quantity = posRoundQty(existing.quantity + 1);
    } else {
        cart.push({
            product_id: product.product_id,
            product_name: product.product_name,
            sku: product.sku,
            unit: product.unit || '', // decides whether 0.5 may be typed (posLineAllowsDecimal)
            price: price,
            quantity: 1,
            tax_rate: saleVatRate,
            min_selling_price: posMinOf(product),
            discount_type: 'percentage',
            discount_value: 0,
            discount_percent: 0,
            discounted_price: price
        });
    }
    updateCartDisplay();
    saveCartToStorage();

    const qty = existing ? existing.quantity : 1;
    Swal.fire({
        toast: true, position: 'top-end', icon: 'success', timer: 1200, showConfirmButton: false,
        titleText: caseFormatJs(product.product_name) + ' × ' + qty, // titleText, not title: product names are user input
        text: PT.addedToCart
    });
}

function showProductQuickView(productId) {
    const product = products.find(p => p.product_id == productId);
    if (!product) return;

    currentProduct = product;
    currentProductUnits = [];
    currentProductSerials = [];
    selectedSerials = [];
    currentProductModifierGroups = [];
    selectedModifierOptions = [];
    const isSerialTracked = currentProduct.is_service != 1 && currentProduct.track_serials == 1;
    // Phase 30 (pos_upgrade_plan.md §9) — only a restaurant/hybrid warehouse
    // with the entitlement ever fetches/shows modifier groups; a plain retail
    // sale never triggers the extra lookups below.
    // restaurant_plan.md Phase 2 — dishes are no-stock items, so on a restaurant shop
    // they get add-ons too (before, is_service excluded every dish).
    const showModifiers = posRestaurantActive();

    const html = `
        <h6>${caseFormatJs(currentProduct.product_name)}</h6>
        <p class="text-muted small mb-2">${currentProduct.sku || PT.noSku}</p>
        <p class="text-success fw-bold" id="quickViewPrice">${POS_CURRENCY} ${parseFloat(currentProduct.effective_price ?? currentProduct.selling_price).toLocaleString()}</p>
        ${currentProduct.is_service != 1 ? `<p class="small ${currentProduct.stock_quantity <= 10 ? 'text-danger' : 'text-muted'}">
            ${PT.stockLabel} ${currentProduct.stock_quantity}
        </p>` : '<p class="small text-muted"><i class="bi bi-infinity"></i> ' + PT.service + '</p>'}

        <div class="mb-3 d-none" id="quickViewUnitWrap">
            <label class="form-label">${PT.unitLabel}</label>
            <select class="form-select" id="quickViewUnit" onchange="updateQuickViewUnitPrice()"></select>
        </div>

        <div class="mb-3 ${isSerialTracked ? 'd-none' : ''}" id="quickViewQtyWrap">
            <label class="form-label">${PT.quantityLabel}</label>
            <div class="input-group">
                <button class="btn btn-outline-secondary" type="button" onclick="adjustQuantity(-1)">-</button>
                <input type="number" class="form-control text-center" id="quickViewQty"
                       value="1" min="0" step="any" inputmode="${posUnitAllowsDecimal(currentProduct.unit) ? 'decimal' : 'numeric'}">
                <button class="btn btn-outline-secondary" type="button" onclick="adjustQuantity(1)">+</button>
            </div>
        </div>

        <div class="mb-3 ${isSerialTracked ? '' : 'd-none'}" id="quickViewSerialWrap">
            <label class="form-label d-flex justify-content-between">
                <span>${PT.serialTrackedLabel}</span>
                <span class="badge bg-primary" id="quickViewSerialCount">0</span>
            </label>
            <div class="border rounded p-2" style="max-height:180px;overflow-y:auto;" id="quickViewSerialList">
                <div class="text-muted small">${PT.loadingSerials}</div>
            </div>
        </div>

        <div class="mb-3 d-none" id="quickViewModifiersWrap">
            <label class="form-label">${PT.modifiersLabel}</label>
            <div id="quickViewModifiersList"></div>
        </div>

        <div class="d-grid gap-2">
            <button class="btn btn-primary" onclick="addToCart()">
                <i class="bi bi-cart-plus"></i> ${PT.addToCart}
            </button>
            <button class="btn btn-outline-secondary" data-bs-dismiss="modal">
                ${PT.cancel}
            </button>
        </div>
    `;

    $('#quickViewContent').html(html);

    // Fast-service shortcut: type the quantity, hit Enter, item's in the
    // cart — no need to reach for the mouse to click "Add to Cart" for the
    // common case. Not wired for serial-tracked products: those need the
    // cashier to pick specific serials from a checklist, not just a
    // quantity, so #quickViewQty stays hidden and this handler is moot for
    // them regardless.
    $('#quickViewQty').off('keydown').on('keydown', function (e) {
        if (e.key === 'Enter') {
            e.preventDefault();
            addToCart();
        }
    });

    // Proper way to handle focus in Bootstrap modals to avoid aria-hidden issues
    $('#productQuickView').off('shown.bs.modal').on('shown.bs.modal', function () {
        if (!isSerialTracked) $('#quickViewQty').focus().select();
    });

    $('#productQuickView').modal('show');

    // Phase 26 (pos_upgrade_plan.md §9) — fetch this product's in_stock
    // serials for the currently selected warehouse. Mirrors the unit-fetch
    // pattern immediately below.
    if (isSerialTracked) {
        const warehouseId = $('#posWarehouseId').val();
        $.getJSON('<?= buildUrl('/api/pos/get_available_serials.php') ?>', { product_id: productId, warehouse_id: warehouseId }, function (res) {
            if (currentProduct.product_id != productId) return; // modal moved on already
            currentProductSerials = (res.success && res.data) ? res.data : [];
            renderSerialPicker();
        }).fail(function () {
            if (currentProduct.product_id != productId) return;
            currentProductSerials = [];
            renderSerialPicker();
        });
    }

    // Phase 30 (pos_upgrade_plan.md §9) — fetch this product's linked
    // modifier groups (if any) only when the warehouse is restaurant/hybrid
    // and the tenant is entitled; a plain retail sale never issues either
    // of the two calls below.
    if (showModifiers) {
        $.getJSON('<?= buildUrl('api/restaurant/get_product_modifier_groups.php') ?>', { product_id: productId }, function (linkRes) {
            if (currentProduct.product_id != productId) return;
            const linkedIds = (linkRes.success && linkRes.data) ? linkRes.data.map(g => g.group_id) : [];
            if (!linkedIds.length) return;
            ensureModifierGroupsCache(function (allGroups) {
                if (currentProduct.product_id != productId) return;
                currentProductModifierGroups = allGroups.filter(g => linkedIds.includes(g.group_id) && g.status === 'active');
                if (currentProductModifierGroups.length) {
                    $('#quickViewModifiersWrap').removeClass('d-none');
                    renderModifierPicker();
                }
            });
        });
    }

    // Phase 15 (pos_upgrade_plan.md §8) — fetch this product's extra selling
    // units (base unit is always implicitly available and needs no dropdown
    // entry when it's the only option).
    if (currentProduct.is_service != 1) {
        $.getJSON('<?= buildUrl('/api/pos/get_product_units.php') ?>', { product_id: productId }, function (res) {
            if (currentProduct.product_id != productId) return; // modal moved on already
            currentProductUnits = (res.success && res.data) ? res.data : [];
            if (!currentProductUnits.length) return;

            const sel = $('#quickViewUnit');
            sel.empty();
            sel.append(`<option value="">${safeOutput(currentProduct.unit || '')} (x1)</option>`);
            currentProductUnits.forEach(u => {
                sel.append(`<option value="${safeOutput(u.unit_label)}">${safeOutput(u.unit_label)} (x${u.base_unit_multiplier})</option>`);
            });
            $('#quickViewUnitWrap').removeClass('d-none');
        });
    }
}

// Phase 15 (pos_upgrade_plan.md §8) — live price preview as the cashier
// switches units; the server independently re-resolves this at checkout,
// this is display-only.
function updateQuickViewUnitPrice() {
    const label = $('#quickViewUnit').val();
    const basePrice = parseFloat(currentProduct.effective_price ?? currentProduct.selling_price) || 0;
    if (!label) {
        $('#quickViewPrice').text(POS_CURRENCY + ' ' + basePrice.toLocaleString());
        return;
    }
    const u = currentProductUnits.find(x => x.unit_label === label);
    if (!u) return;
    const perUnitPrice = (u.unit_price_override !== null && u.unit_price_override !== undefined)
        ? parseFloat(u.unit_price_override)
        : basePrice * parseFloat(u.base_unit_multiplier);
    $('#quickViewPrice').text(POS_CURRENCY + ' ' + perUnitPrice.toLocaleString());
}

// Phase 26 (pos_upgrade_plan.md §9) — renders the checkbox list of in_stock
// serials; the running "selected" count IS the line's quantity (a serial is
// qty-always-1), so there is no separate quantity input for these lines.
function renderSerialPicker() {
    const list = $('#quickViewSerialList');
    if (!currentProductSerials.length) {
        list.html(`<div class="text-muted small">${PT.noSerialsAvailable}</div>`);
        $('#quickViewSerialCount').text('0');
        return;
    }
    let html = '';
    currentProductSerials.forEach(sn => {
        const id = 'serial_' + safeOutput(sn).replace(/[^a-zA-Z0-9]/g, '_');
        html += `
            <div class="form-check">
                <input class="form-check-input serial-check" type="checkbox" value="${safeOutput(sn)}" id="${id}" onchange="toggleSerialSelection(this)">
                <label class="form-check-label small" for="${id}">${safeOutput(sn)}</label>
            </div>`;
    });
    list.html(html);
    $('#quickViewSerialCount').text(selectedSerials.length);
}

function toggleSerialSelection(checkbox) {
    const sn = checkbox.value;
    if (checkbox.checked) {
        if (!selectedSerials.includes(sn)) selectedSerials.push(sn);
    } else {
        selectedSerials = selectedSerials.filter(s => s !== sn);
    }
    $('#quickViewSerialCount').text(selectedSerials.length);
}

function adjustQuantity(amount) {
    // + / − move by exactly 1. A part quantity (0.5 kg) keeps its part: 0.5 → 1.5 → 0.5;
    // it never goes to 0 or below. A whole-number item never goes under 1.
    const input = $('#quickViewQty');
    const current = posRoundQty(input.val()) || 1;
    const next = posRoundQty(current + amount);
    if (next > 0) input.val(next);
}

// ─────────────────── Phase 30 (pos_upgrade_plan.md §9) — modifiers ───────────────────
function renderModifierPicker() {
    let html = '';
    currentProductModifierGroups.forEach(g => {
        const inputType = g.selection_type === 'single' ? 'radio' : 'checkbox';
        const name = 'mod_group_' + g.group_id;
        html += `<div class="border rounded p-2 mb-2">
            <div class="small fw-bold mb-1">${safeOutput(g.name)} ${g.is_required == 1 ? '<span class="text-danger">*</span>' : ''}</div>`;
        (g.options || []).filter(o => o.status === 'active').forEach(o => {
            const adj = parseFloat(o.price_adjustment) || 0;
            const adjLabel = adj !== 0 ? ` (${adj > 0 ? '+' : ''}${adj.toLocaleString()})` : '';
            const id = `modopt_${g.group_id}_${o.option_id}`;
            html += `<div class="form-check">
                <input class="form-check-input" type="${inputType}" name="${name}" id="${id}"
                       onchange="toggleModifierOption(${g.group_id}, ${o.option_id}, ${JSON.stringify(o.name).replace(/&/g, '&amp;').replace(/"/g, '&quot;')}, ${adj}, '${g.selection_type}', '${inputType}')">
                <label class="form-check-label small" for="${id}">${safeOutput(o.name)}${adjLabel}</label>
            </div>`;
        });
        html += `</div>`;
    });
    $('#quickViewModifiersList').html(html);
}

function toggleModifierOption(groupId, optionId, optionName, priceAdjustment, selectionType, inputType) {
    if (inputType === 'radio') {
        // A single-select group: this new choice replaces any prior one from
        // the same group (the browser already visually unchecks siblings —
        // this keeps selectedModifierOptions in sync with that).
        selectedModifierOptions = selectedModifierOptions.filter(o => o.group_id !== groupId);
        selectedModifierOptions.push({ group_id: groupId, option_id: optionId, option_name: optionName, price_adjustment: priceAdjustment });
        return;
    }
    const existingIdx = selectedModifierOptions.findIndex(o => o.option_id === optionId);
    if (existingIdx >= 0) {
        selectedModifierOptions.splice(existingIdx, 1);
    } else {
        const group = currentProductModifierGroups.find(g => g.group_id === groupId);
        const countInGroup = selectedModifierOptions.filter(o => o.group_id === groupId).length;
        if (group && group.max_select > 0 && countInGroup >= group.max_select) {
            Swal.fire({ icon: 'warning', title: PT.error, text: PT.modifierMinMax.replace('%group%', group.name).replace('%min%', group.min_select).replace('%max%', group.max_select) });
            // Revert the checkbox the browser already ticked.
            $(`#modopt_${groupId}_${optionId}`).prop('checked', false);
            return;
        }
        selectedModifierOptions.push({ group_id: groupId, option_id: optionId, option_name: optionName, price_adjustment: priceAdjustment });
    }
}

// Returns true if every required group has at least one selection (and every
// group respects its own min_select); shows the specific error otherwise.
function validateModifierSelections() {
    for (const g of currentProductModifierGroups) {
        const count = selectedModifierOptions.filter(o => o.group_id === g.group_id).length;
        if (g.is_required == 1 && count === 0) {
            Swal.fire({ icon: 'warning', title: PT.error, text: PT.modifierRequired.replace('%s', g.name) });
            return false;
        }
        if (count > 0 && g.min_select > 0 && count < g.min_select) {
            Swal.fire({ icon: 'warning', title: PT.error, text: PT.modifierMinMax.replace('%group%', g.name).replace('%min%', g.min_select).replace('%max%', g.max_select) });
            return false;
        }
    }
    return true;
}

function addToCart() {
    if (!currentProduct) return;

    const isSerialTracked = currentProduct.is_service != 1 && currentProduct.track_serials == 1;
    if (isSerialTracked && selectedSerials.length === 0) {
        Swal.fire({ icon: 'warning', title: PT.error, text: PT.selectAtLeastOneSerial });
        return;
    }
    if (currentProductModifierGroups.length && !validateModifierSelections()) {
        return;
    }

    // Phase 26 (pos_upgrade_plan.md §9) — a serial-tracked line's quantity IS
    // the count of serials picked; there is no separate quantity input for it.
    // A typed part quantity (0.5 kg) is kept as typed; a fraction on a whole-number item,
    // 0 or a negative number is refused here (and again by the server).
    const typedQty = String($('#quickViewQty').val() || '').trim();
    const quickViewUnitLabel = $('#quickViewUnit').length ? ($('#quickViewUnit').val() || '') : '';
    const quantity = isSerialTracked ? selectedSerials.length
        : (typedQty === '' ? 1 : posReadTypedQty(typedQty, posUnitAllowsDecimal(quickViewUnitLabel || currentProduct.unit), currentProduct.product_name));
    if (quantity === null) { $('#quickViewQty').focus().select(); return; }
    const basePrice = parseFloat(currentProduct.effective_price ?? currentProduct.selling_price) || 0;
    // Phase 30 (pos_upgrade_plan.md §9) — chosen modifier options are priced
    // into the line client-side for display; process_sale.php independently
    // re-resolves the same option_ids server-side (never trusts this client
    // total) and folds its own validated sum into the line's true price, so
    // a tampered request can't under/over price a modifier.
    const modifierAdjustmentTotal = selectedModifierOptions.reduce((sum, o) => sum + (parseFloat(o.price_adjustment) || 0), 0);
    const hasModifiers = selectedModifierOptions.length > 0;

    // Phase 15 (pos_upgrade_plan.md §8) — unit conversion. An empty
    // selection = base unit, unchanged behaviour. item.price/quantity stay
    // "per whatever unit is on this line" so every existing cart/discount/
    // receipt calculation (price × quantity) keeps working unmodified; the
    // server independently re-resolves the true base-unit price/quantity
    // from unit_label at checkout — never trusts this client-side figure.
    const unitLabel = $('#quickViewUnit').length ? ($('#quickViewUnit').val() || '') : '';
    let linePrice = basePrice;
    if (unitLabel) {
        const u = currentProductUnits.find(x => x.unit_label === unitLabel);
        if (u) {
            linePrice = (u.unit_price_override !== null && u.unit_price_override !== undefined)
                ? parseFloat(u.unit_price_override)
                : basePrice * parseFloat(u.base_unit_multiplier);
        }
    }

    linePrice += modifierAdjustmentTotal;

    // A different unit of the same product is a DIFFERENT cart line — 2
    // pieces and 3 cartons of the same item can't be merged into one qty.
    // A serial-tracked or modifier-carrying line is ALSO never merged — each
    // Add to Cart click carries its own distinct serial set or option
    // choices, so two additions of the "same" product must stay two separate
    // lines rather than silently summing unrelated selections into one qty.
    const existingItem = (!isSerialTracked && !hasModifiers)
        ? cart.find(item => item.product_id == currentProduct.product_id && (item.unit_label || '') === unitLabel)
        : null;

    if (existingItem) {
        existingItem.quantity = posRoundQty(existingItem.quantity + quantity);
    } else {
        cart.push({
            product_id: currentProduct.product_id,
            product_name: currentProduct.product_name,
            sku: currentProduct.sku,
            unit: currentProduct.unit || '', // decides whether 0.5 may be typed (posLineAllowsDecimal)
            // Phase 14 (pos_upgrade_plan.md §8) — the chosen price group's
            // override when one exists for this product, else plain
            // selling_price (effective_price === selling_price when no group
            // is active — simple_products.php guarantees this).
            price: linePrice,
            quantity: quantity,
            unit_label: unitLabel || undefined, // Phase 15 — resolved server-side, this is display + payload only
            tax_rate: saleVatRate, // cashier-selected VAT (0 or 18), not auto-applied from the product
            min_selling_price: posMinOf(currentProduct),
            discount_type: 'percentage', // Default to percentage
            discount_value: 0,
            discount_percent: 0,
            discounted_price: linePrice,
            // Phase 26 (pos_upgrade_plan.md §9) — the specific serials this
            // line will consume; re-validated server-side at checkout.
            serial_numbers: isSerialTracked ? selectedSerials.slice() : undefined,
            // Phase 30 (pos_upgrade_plan.md §9) — the chosen modifier options
            // for this line; process_sale.php re-resolves name/price_adjustment
            // server-side from option_id and never trusts these client values
            // for anything beyond display/record-keeping.
            modifiers: hasModifiers ? selectedModifierOptions.slice() : undefined
        });
    }

    updateCartDisplay();
    saveCartToStorage();
    $('#productQuickView').modal('hide');
}

function updateCartDisplay() {
    const cartBody = $('#cartBody');
    const emptyCart = $('#emptyCart');
    const cartTable = $('#cartTable');
    
    if (cart.length === 0) {
        cartBody.empty();
        cartTable.hide();
        emptyCart.show();
        $('#cartItemCount').text('0');
    } else {
        emptyCart.hide();
        cartTable.show();
        cartBody.empty();
        
        cart.forEach((item, index) => {
            // Rounded to the cent for display: 3,000 × 0.5 = 1,500 (never 1,499.9999).
            const itemTotal = Math.round(item.discounted_price * item.quantity * 100) / 100;
            const originalTotal = item.price * item.quantity;
            
            let priceDisplay = item.price.toLocaleString();
            let discountBadge = '';
            
            // Flexible check for discount existence
            if (item.discounted_price < item.price) {
                priceDisplay = `
                    <span class="text-decoration-line-through text-muted small">${item.price.toLocaleString()}</span><br>
                    <span class="text-danger small">${item.discounted_price.toLocaleString()}</span>
                `;
                
                if (item.discount_type === 'fixed') {
                     // Fixed Amount Logic: Show exact amount off
                     const amount = item.price - item.discounted_price;
                     // Clean up potential float issues for display
                     const cleanAmount = parseFloat(amount.toFixed(2));
                     if (cleanAmount > 0) {
                        discountBadge = `<br><span class="badge bg-danger">-${cleanAmount.toLocaleString()}</span>`;
                     }
                } else {
                     // Percentage Logic (Default): Show percent off
                     if (item.discount_percent > 0) {
                        discountBadge = `<br><span class="badge bg-danger">-${item.discount_percent}%</span>`;
                     }
                }
            }

            const row = `
                <tr>
                    <td>
                        <strong class="small">${caseFormatJs(item.product_name)}</strong>
                        ${item.unit_label ? `<br><span class="badge bg-light text-dark border">${safeOutput(item.unit_label)}</span>` : ''}
                        ${!item.unit_label && posLineAllowsDecimal(item) ? `<br><span class="small text-muted">${item.price.toLocaleString()} / ${safeOutput(item.unit)}</span>` : ''}
                        ${item.modifiers && item.modifiers.length ? `<br><span class="small text-muted">${item.modifiers.map(m => safeOutput(m.option_name)).join(', ')}</span>` : ''}
                        ${posRestaurantActive() ? `<br><button type="button" class="btn btn-link btn-sm p-0 text-decoration-none rs-note" onclick="editItemNote(${index})"><i class="bi bi-chat-left-text me-1"></i>${item.note ? safeOutput(item.note) : PT.addNote}</button>` : ''}
                        ${discountBadge}
                    </td>
                    <td class="text-end">
                        <span class="small">${priceDisplay}</span>
                        ${item.manual_price_override ? `<br><span class="small text-danger pos-hand-price"><i class="bi bi-exclamation-triangle me-1"></i>${PT.handPriceWarn}</span>` : ''}
                    </td>
                    <td class="text-center" style="padding: 0.25rem;">
                        ${item.serial_numbers ?
                            // Phase 26 (pos_upgrade_plan.md §9) — a serial-tracked
                            // line's quantity IS its picked serial count; editing it
                            // here would desync from serial_numbers, so it's
                            // read-only (remove and re-add to change the selection).
                            `<span class="badge bg-secondary" title="${safeOutput(item.serial_numbers.join(', '))}">${posFmtQty(item.quantity)}</span>` :
                            `<div class="d-flex align-items-center justify-content-center" style="gap: 2px;">
                                <button class="btn btn-outline-secondary" onclick="updateCartQuantity(${index}, -1)"
                                        ${(rofLocked[item.product_id] || 0) > 0 && rofProductQty(item.product_id, -1) - 1 < (rofLocked[item.product_id] || 0) - 1e-9 ? `disabled title="${safeOutput(ROF_T.lockedTitle)}"` : ''}
                                        style="padding: 2px 4px; font-size: 10px; line-height: 1; min-width: 18px;">-</button>
                                <input type="number" class="form-control text-center${posLineAllowsDecimal(item) ? ' pos-qty-part' : ''}"
                                       style="width: ${posLineAllowsDecimal(item) ? 46 : 35}px; padding: 2px; font-size: 11px; height: 22px;"
                                       value="${posRoundQty(item.quantity)}" min="0" step="any"
                                       inputmode="${posLineAllowsDecimal(item) ? 'decimal' : 'numeric'}"
                                       onfocus="this.select()"
                                       oninput="updateCartQuantityLive(${index}, this)"
                                       onchange="updateCartQuantityInput(${index}, this.value)">
                                <button class="btn btn-outline-secondary" onclick="updateCartQuantity(${index}, 1)"
                                        style="padding: 2px 4px; font-size: 10px; line-height: 1; min-width: 18px;">+</button>
                            </div>`
                        }
                    </td>
                    <td class="text-end">
                        <strong class="small text-success">${itemTotal.toLocaleString()}</strong>
                    </td>
                    <td class="text-center">
                        ${(rofLocked[item.product_id] || 0) > 0 && rofProductQty(item.product_id, index) < (rofLocked[item.product_id] || 0) - 1e-9
                            ? `<i class="bi bi-lock text-muted" style="font-size: 14px;" title="${safeOutput(ROF_T.lockedTitle)}"></i>`
                            : `<button class="btn btn-sm btn-link text-danger p-0" onclick="removeFromCart(${index})"
                                style="font-size: 14px;" title="${PT.remove}">
                            <i class="bi bi-trash"></i>
                        </button>`}
                    </td>
                </tr>
            `;
            cartBody.append(row);
        });
        
        $('#cartItemCount').text(cart.length);
    }

    calculateCartTotal();
    updateMobileCartFab();
}

// + / − always move by exactly 1. A part quantity keeps its part (0.5 → 1.5 → 0.5) and
// never goes to 0 or below — removing a line is the trash button's job. A whole-number
// line never goes under 1, exactly as before.
// Role based (2026-11-10): food the kitchen already has that this person may not cancel (rofMayCancel — e.g. a
// waiter, once the cashier confirmed it) cannot be taken off the cart either: the till does not offer it, and
// the server refuses it too ("Only the cashier can remove food the kitchen already has").
function rofProductQty(productId, skipIndex) {
    return cart.reduce((s, c, i) => s + (i !== skipIndex && String(c.product_id) === String(productId) ? (parseFloat(c.quantity) || 0) : 0), 0);
}
/** May line `index` become `newQty`? Shows why not. Pure check + message. */
function rofMayReduce(index, newQty) {
    const it = cart[index];
    if (!it) return true;
    const locked = rofLocked[it.product_id] || 0;
    if (!locked || rofProductQty(it.product_id, index) + newQty + 1e-9 >= locked) return true;
    Swal.fire({ icon: 'info', title: ROF_T.lockedTitle, text: ROF_T.lockedText.replace('%s', caseFormatJs(it.product_name)) });
    return false;
}

function updateCartQuantity(index, change) {
    if (cart[index]) {
        const newQuantity = posRoundQty(cart[index].quantity + change);
        if (newQuantity > 0 && !rofMayReduce(index, newQuantity)) return;
        if (newQuantity > 0) {
            cart[index].quantity = newQuantity;
            updateCartDisplay();
            saveCartToStorage();
        }
    }
}

// A typed quantity: 0.5 / 0.25 for goods sold by measure, whole numbers for the rest.
// Anything that can't be used (empty, 0, negative, a fraction on a whole item) puts the
// old quantity back instead of silently changing it to 1.
function updateCartQuantityInput(index, value) {
    const item = cart[index];
    if (!item) return;
    const quantity = posReadTypedQty(value, posLineAllowsDecimal(item), item.product_name);
    if (quantity !== null && !rofMayReduce(index, quantity)) { updateCartDisplay(); return; }
    if (quantity !== null) item.quantity = quantity;
    updateCartDisplay();
    saveCartToStorage();
}

// Live update while typing: only refreshes the row total + cart total,
// never rebuilds the DOM (which would destroy the cursor position).
// onchange handles validation toasts and the full redraw on blur/Enter.
function updateCartQuantityLive(index, inputEl) {
    const item = cart[index];
    if (!item) return;
    const raw = String(inputEl.value).replace(',', '.');
    if (!raw || raw.endsWith('.') || raw === '0') return; // mid-type, wait
    const n = posRoundQty(raw);
    if (!(n > 0)) return;
    if (!posLineAllowsDecimal(item) && n !== Math.round(n)) return; // onchange will warn
    item.quantity = n;
    const row = inputEl.closest('tr');
    if (row) {
        const cell = row.querySelector('strong.text-success');
        if (cell) cell.textContent = (n * item.discounted_price).toLocaleString();
    }
    calculateCartTotal();
}

function removeFromCart(index) {
    if (!rofMayReduce(index, 0)) return;
    cart.splice(index, 1);
    updateCartDisplay();
    saveCartToStorage();
}

function clearCart() {
    if (cart.length === 0) return;
    
    Swal.fire({
        title: PT.clearCartTitle,
        text: PT.clearCartText,
        icon: 'warning',
        showCancelButton: true,
        confirmButtonColor: '#d33',
        confirmButtonText: PT.yesClearIt
    }).then((result) => {
        if (result.isConfirmed) {
            cart = [];
            currentDiscountPercentage = 0; // Reset global discount if any
            updateCartDisplay();
            clearCartStorage();
        }
    });
}

function calculateCartTotal() {
    let subtotal = 0;
    let totalTax = 0;
    
    cart.forEach(item => {
        const itemTotal = item.discounted_price * item.quantity;
        subtotal += itemTotal;
        
        // Per-product tax calculation
        const itemTax = itemTotal * (item.tax_rate / 100);
        totalTax += itemTax;
    });

    let total = subtotal + totalTax;

    // Phase 11 (pos_upgrade_plan.md §7) — loyalty point redemption preview.
    // Client-side only, for display; process_sale.php re-validates the real
    // balance and computes the authoritative discount server-side.
    const redeemPts = parseInt($('#redeemPointsInput').val()) || 0;
    const $preview = $('#loyaltyDiscountPreview');
    if (redeemPts > 0 && total > 0) {
        const loyaltyDiscount = Math.min(redeemPts * POS_LOYALTY_REDEEM_VALUE, total);
        total -= loyaltyDiscount;
        $preview.text(PT.loyaltyDiscountLabel + ' -' + POS_CURRENCY + ' ' + loyaltyDiscount.toLocaleString('en-US', {minimumFractionDigits: 2})).removeClass('d-none');
    } else {
        $preview.addClass('d-none');
    }

    $('#cartSubtotal').text(POS_CURRENCY + ' ' + subtotal.toLocaleString('en-US', {minimumFractionDigits: 2}));
    $('#cartTax').text(POS_CURRENCY + ' ' + totalTax.toLocaleString('en-US', {minimumFractionDigits: 2}));
    $('#cartTotal').text(POS_CURRENCY + ' ' + total.toLocaleString('en-US', {minimumFractionDigits: 2}));
    $('#posPayTotal').text($('#cartTotal').text()); // Simple Mode pinned Pay bar

    // Auto-fill amount tendered when cash is selected
    if ($('input[name="paymentMethod"]:checked').val() === 'cash' && total > 0) {
        $('#amountTendered').val(total.toFixed(2));
    }

    // Hide discount row as we now handle per-item discount
    $('#discountRow').hide();

    updateCreditSummary();
    
    return total;
}

// 2026-11-17 — credit sale: Total / Paid now / Balance due, live (pos.php #creditPaymentSection).
function posCartTotalNow() {
    return parseFloat($('#cartTotal').text().replace(POS_CURRENCY + ' ', '').replace(/,/g, '')) || 0;
}
function updateCreditSummary() {
    if (!$('#creditPaymentSection').length) return;
    const total = posCartTotalNow();
    const paid  = Math.max(0, parseFloat($('#creditPaidNow').val()) || 0);
    const shown = Math.min(paid, total);
    const fmt = n => POS_CURRENCY + ' ' + n.toLocaleString('en-US', { maximumFractionDigits: 2 });
    $('#creditSumTotal').text(fmt(total));
    $('#creditSumPaid').text(fmt(shown));
    $('#creditSumBalance').text(fmt(Math.max(0, total - shown)));
    $('#creditPaidTooMuch').toggleClass('d-none', !(total > 0 && paid >= total - 0.01));
}
$(document).on('input change', '#creditPaidNow', updateCreditSummary);

function calculateChange() {
    const total = parseFloat($('#cartTotal').text().replace(POS_CURRENCY + ' ', '').replace(/,/g, '')) || 0;
    const tendered = parseFloat($('#amountTendered').val()) || 0;
    const change = tendered - total;
    
    if (change >= 0) {
        $('#changeAlert').show();
        $('#changeAmount').text(POS_CURRENCY + ' ' + change.toLocaleString('en-US', {minimumFractionDigits: 2}));
    } else {
        $('#changeAlert').hide();
    }
}

function processPayment() {
    // restaurant_order_flow_plan.md — a waiter never takes money (the server refuses too).
    if (POS_FLOW.on && !POS_FLOW.pay) {
        Swal.fire({ icon: 'info', title: ROF_T.cashierPays });
        return;
    }
    if (cart.length === 0) {
        Swal.fire({
            icon: 'warning',
            title: PT.emptyCartTitle,
            text: PT.emptyCartText,
            timer: 2000
        });
        return;
    }

    <?php if (!$shift_active): ?>
    // An old sale goes into the shift that covered its own time, so it does
    // not need a shift open today.
    if (!oldSale) {
        Swal.fire({
            icon: 'warning',
            title: PT.noActiveShiftTitle,
            text: PT.noActiveShiftText,
            showConfirmButton: true,
            confirmButtonText: PT.startShift
        }).then((result) => {
            if (result.isConfirmed) {
                startShift();
            }
        });
        return;
    }
    <?php endif; ?>

    // Warehouse is compulsory — a sale must come out of a specific warehouse's stock.
    const warehouseId = $('#posWarehouseId').val();
    if (!warehouseId) {
        Swal.fire({ icon: 'warning', title: PT.warehouseRequiredTitle, text: PT.warehouseRequiredText });
        $('#posWarehouseId').focus();
        return;
    }

    const paymentMethod = $('input[name="paymentMethod"]:checked').val();
    const customerId = $('#customerSelect').val();
    const total = parseFloat($('#cartTotal').text().replace(POS_CURRENCY + ' ', '').replace(/,/g, '')) || 0;
    
    if (paymentMethod === 'cash') {
        const tendered = parseFloat($('#amountTendered').val()) || 0;
        if (tendered < total) {
            Swal.fire({
                icon: 'error',
                title: PT.insufficientPaymentTitle,
                text: PT.insufficientPaymentText,
                timer: 2000
            });
            return;
        }
    }

    // Credit sale — money owed by the customer, settled later. Requires a named
    // customer (cannot put a walk-in on account). Any amount typed in the tendered
    // box is treated as a deposit paid now; the rest becomes the balance due.
    if (paymentMethod === 'credit' && (!customerId || customerId === '')) {
        Swal.fire({ icon: 'warning', title: PT.customerRequiredTitle, text: PT.customerRequiredText });
        return;
    }
    // 2026-11-17 — the part paid now must be less than the total (paid in full = not a credit sale).
    if (paymentMethod === 'credit' && !isSplitPayment) {
        const paidNow = parseFloat($('#creditPaidNow').val()) || 0;
        if (paidNow < 0) { $('#creditPaidNow').val('0'); }
        if (paidNow >= total - 0.01 && total > 0) {
            Swal.fire({ icon: 'warning', title: PT.creditPaidAllTitle, text: PT.creditPaidAllText });
            return;
        }
    }

    // pos_credit_receivables_plan.md Phase 1 — Simple POS only. Once a
    // customer is on record for a credit sale, capture WHEN it's expected
    // back before the sale finalizes — nothing downstream (aging list,
    // customer's Madeni tab, dashboard card, due-date reminders) has a date
    // to work from otherwise. Advanced/full POS is untouched: no popup, sale
    // proceeds exactly as it always has, due_date stays null server-side.
    if (POS_SIMPLE_MODE && paymentMethod === 'credit' && customerId) {
        const todayStr = new Date().toISOString().slice(0, 10);
        const defaultDueStr = new Date(Date.now() + 30 * 24 * 60 * 60 * 1000).toISOString().slice(0, 10);
        Swal.fire({
            icon: 'question',
            title: PT.creditDueDateTitle,
            text: PT.creditDueDateText,
            input: 'date',
            inputValue: defaultDueStr,
            inputAttributes: { min: todayStr },
            showCancelButton: true,
            confirmButtonText: PT.creditDueDateConfirm,
            cancelButtonText: PT.cancel,
            inputValidator: (value) => {
                if (!value) return PT.creditDueDateRequired;
                if (value < todayStr) return PT.creditDueDatePast;
                return null;
            }
        }).then((result) => {
            if (!result.isConfirmed) return; // cashier backed out — sale not submitted, nothing changed
            finalizePosSale(result.value);
        });
        return;
    }

    finalizePosSale(null);

    // Everything from here down only runs via finalizePosSale() above — kept
    // as a nested function (not a separate top-level one) so it can close
    // over cart/customerId/warehouseId/paymentMethod/total/isSplitPayment/
    // splitAmounts/currentTableId without re-deriving or re-passing all of
    // them.
    function finalizePosSale(dueDate) {
    // Calculate totals based on per-item data
    let subtotal = 0;
    let totalDiscount = 0;
    let totalTax = 0;
    
    cart.forEach(item => {
        const itemOriginalTotal = item.price * item.quantity;
        const itemDiscountedTotal = item.discounted_price * item.quantity;
        const itemTax = itemDiscountedTotal * (item.tax_rate / 100);
        
        subtotal += itemOriginalTotal;
        totalDiscount += (itemOriginalTotal - itemDiscountedTotal);
        totalTax += itemTax;
    });
    
    let calculatedTotal = (subtotal - totalDiscount) + totalTax;

    // Phase 11 (pos_upgrade_plan.md §7) — fold the loyalty redemption preview
    // into the total BEFORE computing amount_tendered/change_given below, so
    // the change due a cashier sees (and the amount_paid/change_given sent to
    // the server) reflects what the customer actually owes after redeeming
    // points — not the pre-discount total. The server independently
    // re-validates and applies the real discount regardless of this value.
    const redeemPointsRequested = parseInt($('#redeemPointsInput').val()) || 0;
    if (redeemPointsRequested > 0) {
        calculatedTotal = Math.max(0, calculatedTotal - Math.min(redeemPointsRequested * POS_LOYALTY_REDEEM_VALUE, calculatedTotal));
    }

    // Calculate global percentage for records if needed (weighted average or just 0)
    // We will send 0 as global percentage since we use itemized discounts
    const globalDiscountPercent = 0;

    const paymentData = {
        receipt_number: currentReceiptNumber,
        customer_id: customerId || null,
        warehouse_id: warehouseId,
        project_id: $('#posProjectId').val() || null,
        price_group_id: posSelectedPriceGroupId || null,
        items: cart,
        subtotal: subtotal,
        discount_percentage: globalDiscountPercent,
        discount_amount: totalDiscount,
        tax: totalTax,
        total: calculatedTotal,
        payment_method: isSplitPayment ? 'split' : paymentMethod,
        split_details: isSplitPayment ? splitAmounts : null,
        amount_tendered: isSplitPayment ? calculatedTotal : (paymentMethod === 'cash' ? parseFloat($('#amountTendered').val()) || calculatedTotal : calculatedTotal),
        change_given: isSplitPayment ? 0 : (paymentMethod === 'cash' ? (parseFloat($('#amountTendered').val()) || calculatedTotal) - calculatedTotal : 0),
        // How much is actually collected now. Credit: deposit typed in the tendered
        // box (0 = full credit). Everything else: paid in full.
        amount_paid: (paymentMethod === 'credit')
            ? Math.min(Math.max(0, parseFloat($('#creditPaidNow').val()) || 0), calculatedTotal)
            : calculatedTotal,
        // 2026-11-17 — how the part paid now on a credit sale came in.
        deposit_method: (paymentMethod === 'credit') ? ($('input[name="creditPaidMethod"]:checked').val() || 'cash') : undefined,
        redeem_points: redeemPointsRequested,
        // Phase 30 (pos_upgrade_plan.md §9) — additive/optional; undefined for
        // every plain retail sale, which process_sale.php treats identically
        // to how it behaved before this phase.
        table_id: currentTableId || undefined,
        // restaurant_plan.md Phase 2 — take_away / delivery from the order bar (restaurant shops only).
        sale_type: currentTableId ? 'dine_in' : ((posRestaurantActive() && currentOrderType) ? currentOrderType : undefined),
        // restaurant_plan.md Phase 4 — paying part of a table's bill keeps the table open.
        keep_table: (currentTableId && rsSplit && rsSplit.remainder.length) ? 1 : undefined,
        // pos_credit_receivables_plan.md Phase 1 — Simple POS credit sales
        // only; undefined/null for every other sale, which process_sale.php
        // treats identically to how it behaved before this phase.
        due_date: dueDate || null
    };

    // Record Old Sale: the server numbers the receipt on the sale's own day and
    // picks the shift that covered that time; the cashier confirms first.
    if (oldSale) {
        delete paymentData.receipt_number;
        delete paymentData.table_id;
        delete paymentData.sale_type;
        paymentData.old_sale = 1;
        paymentData.sold_at = oldSale.at;
        paymentData.client_uuid = oldSaleUuid();
        confirmOldSale(paymentData, function () {
            $('#processPaymentBtn').prop('disabled', true).html('<span class="spinner-border spinner-border-sm"></span> ' + PT.processing);
            submitPayment(paymentData);
        });
        return;
    }

    $('#processPaymentBtn').prop('disabled', true).html('<span class="spinner-border spinner-border-sm"></span> ' + PT.processing);

    submitPayment(paymentData);
    } // end finalizePosSale()
}

// Phase 19 (pos_upgrade_plan.md §8) — extracted so a blocked credit-limit
// sale can be retried once with override_credit_limit=1 after a manager
// confirms, without duplicating the whole request-building step above.
function submitPayment(paymentData) {
    $.ajax({
        url: '<?= buildUrl('/api/pos/process_sale.php') ?>',
        type: 'POST',
        data: JSON.stringify(paymentData),
        contentType: 'application/json',
        dataType: 'json',
        success: function(response) {
            if (response.success) {
                // The sale is saved on the server, so forget the browser's saved copy of this cart NOW, not when the
                // "Sale Completed" popup closes. Otherwise a refresh / closed tab / lost power while the popup is showing
                // brings the PAID order back into the cart on the next open, ready to be charged again (2026-11-02).
                // The in-memory cart stays until the popup closes: the WhatsApp receipt below is built from it.
                clearCartStorage();
                // Phase 10 (pos_upgrade_plan.md §7) — "Automatically print the
                // receipt" POS setting: skip waiting for the button click.
                if (POS_AUTO_PRINT_RECEIPT) { printReceipt(response.sale_id); }
                // Phase 11 (pos_upgrade_plan.md §7) — surface what the loyalty
                // program actually did, since it's silent otherwise.
                let loyaltyMsg = '';
                if (response.loyalty_points_earned > 0) loyaltyMsg += ' ' + PT.earnedPts.replace('%d', response.loyalty_points_earned);
                if (response.loyalty_points_redeemed > 0) loyaltyMsg += ' ' + PT.redeemedPts.replace('%d', response.loyalty_points_redeemed);
                // Phase 22 (pos_upgrade_plan.md §8) — build the WhatsApp share
                // text from the cart BEFORE it's cleared below (no gateway —
                // a plain wa.me deep-link the cashier's own device opens).
                // The server's number is the real one (an old sale is numbered on its own day).
                const savedReceipt = response.receipt_number || currentReceiptNumber;
                // restaurant_plan.md Phase 4 — split bill: the unpaid items go straight back on the table.
                if (paymentData.keep_table && rsSplit && rsSplit.remainder.length) {
                    saveRemainderToTable(rsSplit.remainder, paymentData.table_id, currentTableLabel, parseInt(paymentData.warehouse_id, 10));
                }
                rsSplit = null;
                // restaurant_plan.md Phase 3 — a paid take-away / delivery order goes to the kitchen.
                if (posRestaurantActive() && POS_KITCHEN_MODE !== 'none' && response.sale_id
                    && (paymentData.sale_type === 'take_away' || paymentData.sale_type === 'delivery')) {
                    sendSaleToKitchen(response.sale_id, parseInt(paymentData.warehouse_id, 10));
                }
                const whatsappReceiptText = buildWhatsAppReceiptText(savedReceipt);
                const oldSaleMsg = response.is_old_sale ? ' ' + OLD_SALE_T.recordedFor.replace('%s', oldSaleLongDate(response.sale_date)) : '';

                Swal.fire({
                    icon: 'success',
                    title: response.is_old_sale ? OLD_SALE_T.saved : PT.saleCompleted,
                    text: PT.receiptHash + savedReceipt + oldSaleMsg + loyaltyMsg,
                    showCancelButton: true,
                    showDenyButton: true,
                    confirmButtonText: POS_AUTO_PRINT_RECEIPT ? PT.printAgain : PT.printReceipt,
                    denyButtonText: PT.shareViaWhatsApp,
                    cancelButtonText: PT.nextCustomer,
                    reverseButtons: true
                }).then((result) => {
                    if (result.isConfirmed) {
                        printReceipt(response.sale_id);
                    } else if (result.isDenied) {
                        shareReceiptViaWhatsApp(whatsappReceiptText);
                    }

                    // === RESET FOR NEXT CUSTOMER ===
                    // 1. Clear Cart
                    cart = [];
                    updateCartDisplay();
                    clearCartStorage();

                    // 1b. Phase 30 (pos_upgrade_plan.md §9) — the bill just
                    // closed frees the table server-side (process_sale.php);
                    // mirror that client-side so the next sale on this
                    // terminal starts as an ordinary walk-in, not still
                    // pinned to the table that was just paid out.
                    clearTableSelection();
                    // restaurant_plan.md Phase 2 — next order starts on the shop's default type.
                    if (posRestaurantActive()) { setOrderType(''); applyPosModeUi(); }

                    // 2. Clear Payment Inputs
                    $('#amountTendered').val('0');
                    $('#creditPaidNow').val('0');
                    $('#creditPaidCash').prop('checked', true);
                    $('#changeAlert').hide();
                    
                    // 3. Reset Customer to Walk-in (value "")
                    setCustomerSelection('', '');
                    $('#redeemPointsInput').val(0);
                    $('#loyaltyPointsSection').addClass('d-none');
                    
                    // 4. Generate New Receipt Number for next sale
                    generateNewReceipt();
                    
                    // 5. Reset Payment Method to Cash (Default)
                    $('input[name="paymentMethod"][value="cash"]').prop('checked', true).trigger('change');

                    // 6. Reset Discount & Split
                    currentDiscountPercentage = 0;
                    isSplitPayment = false;
                    splitAmounts = { cash: 0, mobile: 0, bank: 0, card: 0 };
                    calculateCartTotal();

                    // 7. Update Cash Balance UI
                    updateCashBalanceUI();
                });
            } else if (response.error_code === 'credit_limit_exceeded' && response.can_override) {
                // Phase 19 (pos_upgrade_plan.md §8) — a manager (canEdit('pos'),
                // re-checked fresh server-side on the retry) may explicitly
                // override a blocked credit sale.
                Swal.fire({
                    icon: 'warning',
                    title: PT.paymentFailed,
                    text: response.message,
                    showCancelButton: true,
                    confirmButtonText: PT.overrideAndProceed,
                    cancelButtonText: PT.cancel
                }).then(r => {
                    if (r.isConfirmed) {
                        paymentData.override_credit_limit = 1;
                        submitPayment(paymentData);
                    } else {
                        $('#processPaymentBtn').prop('disabled', false).html(payButtonHtml());
                    }
                });
                return;
            } else {
                Swal.fire({
                    icon: 'error',
                    title: PT.paymentFailed,
                    text: response.message
                });
            }
            $('#processPaymentBtn').prop('disabled', false).html(payButtonHtml());
        },
        error: function(xhr) {
            let msg = PT.genericErrorRetry;
            let resp = null;
            try {
                resp = JSON.parse(xhr.responseText);
                if (resp && resp.message) msg = resp.message;
            } catch (e) {}
            // restaurant_order_flow_plan.md — food not served yet / cooked food left off the bill (HTTP 409).
            if (resp && typeof rofHandlePayError === 'function' && rofHandlePayError(resp, paymentData)) return;
            // process_sale answers a blocked credit sale with HTTP 409, which lands
            // here rather than in success: — offer the manager override from here too.
            if (resp && resp.error_code === 'credit_limit_exceeded' && resp.can_override) {
                Swal.fire({
                    icon: 'warning',
                    title: PT.paymentFailed,
                    text: resp.message,
                    showCancelButton: true,
                    confirmButtonText: PT.overrideAndProceed,
                    cancelButtonText: PT.cancel
                }).then(r => {
                    if (r.isConfirmed) {
                        paymentData.override_credit_limit = 1;
                        submitPayment(paymentData);
                    } else {
                        $('#processPaymentBtn').prop('disabled', false).html(payButtonHtml());
                    }
                });
                return;
            }
            Swal.fire({
                icon: 'error',
                title: PT.error,
                text: msg
            });
            $('#processPaymentBtn').prop('disabled', false).html(payButtonHtml());
        }
    });
}

// Phase 22 (pos_upgrade_plan.md §8) — a free, real WhatsApp receipt share:
// no gateway, no new dependency, just a wa.me deep-link with the receipt
// text URL-encoded — opens the cashier's own WhatsApp Web/app to send it.
function buildWhatsAppReceiptText(receiptNumber) {
    let lines = [];
    lines.push(<?= json_encode(t('Receipt #')) ?> + receiptNumber);
    cart.forEach(item => {
        const total = (Math.round(item.discounted_price * item.quantity * 100) / 100).toLocaleString();
        lines.push(`${applyCaseModeJs(item.product_name)} x${posFmtQty(item.quantity)} = ${POS_CURRENCY} ${total}`);
    });
    const total = $('#cartTotal').text().trim();
    lines.push('---');
    lines.push(<?= json_encode(t('TOTAL:')) ?> + ' ' + total);
    lines.push(<?= json_encode(t('THANK YOU')) ?>);
    return lines.join('\n');
}

// Normalizes a raw phone number into the pure-digits, full international
// format wa.me requires. Found live in the customers table: numbers are
// stored in every shape imaginable — '+255 723 578 982', '0723578982',
// '255759086682' — and wa.me silently fails to resolve a local-trunk '0...'
// number (it just reopens WhatsApp's own contact picker instead of the
// chat), which is exactly the "have to type it again" symptom this fixes.
// Tanzania-specific fallback (255) since that's this deployment's market;
// a number that's already in full international form passes through as-is.
function normalizeWhatsAppPhone(raw) {
    if (!raw) return '';
    let digits = String(raw).replace(/[^\d+]/g, '');
    if (digits.startsWith('+')) digits = digits.slice(1);
    if (digits.startsWith('0') && digits.length >= 9) digits = '255' + digits.slice(1);
    return /^\d{9,15}$/.test(digits) ? digits : '';
}

function shareReceiptViaWhatsApp(text) {
    const selectedCustomer = $('#customerSelect').select2('data')[0];
    const phone = normalizeWhatsAppPhone(selectedCustomer ? selectedCustomer.phone : '');

    if (phone) {
        // A known, valid number on file — open straight into that chat,
        // ready to send. No extra BMS-side prompt in between.
        window.open('https://wa.me/' + phone + '?text=' + encodeURIComponent(text), '_blank');
        return;
    }

    // No usable phone on file for this customer (or no customer selected at
    // all — a walk-in sale) — the only case that still asks.
    Swal.fire({
        title: PT.shareViaWhatsApp,
        input: 'text',
        inputLabel: PT.whatsappNumberLabel,
        inputPlaceholder: <?= tj('2557XXXXXXXX') ?>,
        showCancelButton: true,
        confirmButtonText: PT.shareViaWhatsApp,
        cancelButtonText: PT.cancel
    }).then(r => {
        if (!r.isConfirmed || !r.value) return;
        const typed = normalizeWhatsAppPhone(r.value);
        if (!typed) {
            Swal.fire({ icon: 'error', title: PT.shareViaWhatsApp, text: PT.invalidWhatsappNumber });
            return;
        }
        window.open('https://wa.me/' + typed + '?text=' + encodeURIComponent(text), '_blank');
    });
}

function printReceipt(saleId) {
    window.open('<?= getUrl('pos/print-receipt') ?>?id=' + saleId, '_blank');
}

// ═══════════════ Phase 30 (pos_upgrade_plan.md §9) — Restaurant module ═══════════════
// All of this is additive: a plain 'retail' warehouse never calls into any of
// it, because applyPosModeUi() below hides every entry point (the Table and
// Send-to-Kitchen buttons) unless the selected warehouse's pos_mode !== 'retail'
// and the tenant holds the restaurant_pos entitlement. "Hybrid" warehouses are
// treated as "both modes usable side by side" — a cashier who never opens the
// table picker gets a completely ordinary retail sale; one who does gets a
// table-addressed order. This is a deliberate simplification of the plan's
// separate "Choose POS Mode" step for hybrid warehouses: the same end state
// (both modes available) with materially less new UI-state-machine surface.

function posShopMode() {
    return POS_WAREHOUSE_MODES[parseInt($('#posWarehouseId').val() || 0, 10)] || 'retail';
}
// True only on a Restaurant/Hybrid shop of a Restaurant POS tenant — every
// restaurant_plan.md Phase 2 addition below is behind this.
function posRestaurantActive() {
    return POS_RESTAURANT_ENABLED && posShopMode() !== 'retail';
}

function applyPosModeUi() {
    const mode = posShopMode();
    const show = posRestaurantActive();
    // Menu | All products switch, and the Menu's own group chips in place of the retail categories.
    $('#posMenuSwitchRow').toggleClass('d-none', !show);
    $('#menuCategoryButtons').toggleClass('d-none', !posMenuModeOn());
    $('#categoryButtons').toggleClass('d-none', posMenuModeOn());
    // Restaurant-only shop: no Menu | All products choice, and none of the retail-only controls.
    const restOnly = posRestaurantOnlyShop();
    $('#posMenuSwitchGroup').toggleClass('pos-rest-hide', restOnly);
    $('.pos-restock-btn, #addProductDropdown, #scannerReadyBadge, button[onclick="holdSale()"], button[onclick="showHeldSales()"], #loyaltyPointsSection').toggleClass('pos-rest-hide', restOnly);
    $('#posPriceGroupId').closest('.mb-2').toggleClass('pos-rest-hide', restOnly);
    // The list is hidden on a Restaurant-only shop, so it must not stay on Wholesale there; back on a
    // retail shop it returns to the default. Only when the shop kind changes — a cashier's own switch
    // between Retail and Wholesale on the same shop is never undone.
    if ($('#posPriceGroupId').length && posLastRestOnly !== restOnly) {
        const first = posLastRestOnly === null;
        posLastRestOnly = restOnly;
        if (restOnly || (!first && !$('#customerSelect').val())) {
            const want = String(posDefaultGroupForShop() || $('#posPriceGroupId option:first').val());
            if ($('#posPriceGroupId').val() !== want) $('#posPriceGroupId').val(want).trigger('change');
        }
    }
    const $srch = $('#productSearch');
    if ($srch.length) {
        if ($srch.data('origPlaceholder') === undefined) $srch.data('origPlaceholder', $srch.attr('placeholder'));
        $srch.attr('placeholder', restOnly ? PT.searchMenu : $srch.data('origPlaceholder'));
    }
    // The order bar (Dine in / Take away / Delivery + table) replaces the small table icon.
    const hasBar = $('#restaurantOrderBar').length > 0;
    $('#restaurantTableBtn').toggleClass('d-none', !show || hasBar);
    $('#restaurantOrderBar').toggleClass('d-none', !show);
    if (show && !currentOrderType && mode === 'restaurant') setOrderType('dine_in');
    if (!show) {
        setOrderType('');
        // Warehouse changed away from a restaurant/hybrid one — drop any
        // selected table so a stale table_id from a different warehouse can
        // never ride along on the next sale.
        clearTableSelection();
    } else {
        $('#sendToKitchenBtn').toggleClass('d-none', !currentTableId || POS_KITCHEN_MODE === 'none');
        // Order types switched off in Selling Settings are not offered.
        ['take_away', 'delivery'].forEach(function (t) {
            // restaurant_order_flow_plan.md — take-away / delivery are paid first: not offered to a waiter (no Pay).
            const on = POS_ORDER_TYPES.indexOf(t) > -1 && (!POS_FLOW.on || POS_FLOW.pay);
            $(`input[name="rsOrderType"][value="${t}"]`).toggleClass('d-none', !on).next('label').toggleClass('d-none', !on);
        });
    }
}

function clearTableSelection() {
    currentTableId = null;
    currentTableLabel = '';
    currentHoldId = null;
    $('#restaurantTableIndicator').addClass('d-none');
    $('#sendToKitchenBtn').addClass('d-none');
    $('#rsTableLabel').text(PT.chooseTable);
    $('#rsTableBtn').removeClass('btn-primary text-white').addClass('btn-outline-primary');
    $('#rsSaveTableBtn').addClass('d-none');
    $('#rsSplitRow').addClass('d-none');
    rsSplit = null;
    $('#rsSplitNote').addClass('d-none');
    $('#rsSplitBtn').removeClass('d-none');
    if (typeof rofHideStrip === 'function') rofHideStrip();
}

// restaurant_plan.md Phase 2 — Dine in / Take away / Delivery.
function setOrderType(type) {
    currentOrderType = type || '';
    $('input[name="rsOrderType"]').prop('checked', false);
    if (currentOrderType) $(`input[name="rsOrderType"][value="${currentOrderType}"]`).prop('checked', true);
    // A table only belongs to a dine-in order.
    $('#rsTableRow').toggleClass('d-none', !!currentOrderType && currentOrderType !== 'dine_in');
    if (currentOrderType && currentOrderType !== 'dine_in' && currentTableId) clearTableSelection();
}
$(document).on('change', 'input[name="rsOrderType"]', function () { setOrderType(this.value); });

// restaurant_plan.md Phase 2 — arriving from the Tables screen (?table=ID): open that
// table's order once the till knows its shop. Never crosses shops.
$(function () {
    // ?ot=take_away|delivery from the Tables screen's Take away button.
    if (POS_OPEN_ORDER_TYPE) {
        const applyOt = function (n) {
            if (!parseInt($('#posWarehouseId').val() || 0, 10) && n < 20) { setTimeout(function () { applyOt(n + 1); }, 250); return; }
            if (posRestaurantActive()) setOrderType(POS_OPEN_ORDER_TYPE);
        };
        setTimeout(function () { applyOt(0); }, 400);
    }
    if (!POS_OPEN_TABLE || !POS_OPEN_TABLE.id) return;
    const tryOpen = function (attempt) {
        const wid = parseInt($('#posWarehouseId').val() || 0, 10);
        if (!wid && attempt < 20) { setTimeout(function () { tryOpen(attempt + 1); }, 250); return; }
        if (!wid) return;
        if (POS_OPEN_TABLE.wid && wid !== POS_OPEN_TABLE.wid) { Swal.fire({ icon: 'warning', title: PT.tableNotInShop }); return; }
        if (!posRestaurantActive()) return;
        selectTable(POS_OPEN_TABLE.id, wid, POS_OPEN_TABLE.label || ('#' + POS_OPEN_TABLE.id));
    };
    setTimeout(function () { tryOpen(0); }, 300);
});

// restaurant_plan.md Phase 4 — split bill by items.
function openSplitBill() {
    if (!currentTableId || !cart.length) { Swal.fire({ icon: 'warning', title: PT.selectTableFirst }); return; }
    if (rsSplit) return;
    let html = '';
    cart.forEach((it, i) => {
        html += `<div class="d-flex align-items-center gap-2 py-2 border-bottom">
            <div class="flex-grow-1 min-w-0"><div class="fw-semibold text-truncate">${caseFormatJs(it.product_name)}</div>
                <div class="small text-muted">${posFmtQty(it.quantity)} × ${Number(it.discounted_price).toLocaleString()}</div></div>
            <div class="input-group input-group-sm flex-shrink-0" style="width:120px;">
                <button class="btn btn-outline-secondary" type="button" onclick="rsSplitStep(${i}, -1)">−</button>
                <input type="number" class="form-control text-center rs-split-qty" data-i="${i}" min="0" max="${it.quantity}" value="0" oninput="rsSplitTotal()">
                <button class="btn btn-outline-secondary" type="button" onclick="rsSplitStep(${i}, 1)">+</button>
            </div></div>`;
    });
    $('#rsSplitLines').html(html);
    rsSplitTotal();
    new bootstrap.Modal(document.getElementById('rsSplitModal')).show();
}
function rsSplitStep(i, d) {
    const el = $(`.rs-split-qty[data-i="${i}"]`);
    el.val(Math.max(0, Math.min(cart[i].quantity, (parseFloat(el.val()) || 0) + d)));
    rsSplitTotal();
}
function rsSplitTotal() {
    let t = 0;
    $('.rs-split-qty').each(function () {
        const it = cart[$(this).data('i')];
        const q = Math.max(0, Math.min(it.quantity, parseFloat($(this).val()) || 0));
        t += q * it.discounted_price;
    });
    $('#rsSplitTotal').text(POS_CURRENCY + ' ' + t.toLocaleString());
}
function applySplitBill() {
    const original = JSON.parse(JSON.stringify(cart));
    const payNow = [], remainder = [];
    $('.rs-split-qty').each(function () {
        const it = original[$(this).data('i')];
        const q = Math.max(0, Math.min(it.quantity, parseFloat($(this).val()) || 0));
        if (q > 0) payNow.push(Object.assign({}, it, { quantity: q }));
        if (it.quantity - q > 0) remainder.push(Object.assign({}, it, { quantity: it.quantity - q }));
    });
    if (!payNow.length) { Swal.fire({ icon: 'info', title: PT.splitPickOne }); return; }
    bootstrap.Modal.getInstance(document.getElementById('rsSplitModal'))?.hide();
    if (!remainder.length) return; // everything chosen = a normal full payment
    rsSplit = { original: original, remainder: remainder };
    cart = payNow;
    updateCartDisplay();
    saveCartToStorage();
    $('#rsSplitNoteText').text(PT.splitNote.replace('%d', remainder.reduce((n, i) => n + i.quantity, 0)));
    $('#rsSplitNote').removeClass('d-none');
    $('#rsSplitBtn, #rsSaveTableBtn').addClass('d-none');
}
function cancelSplitBill() {
    if (!rsSplit) return;
    cart = rsSplit.original;
    rsSplit = null;
    updateCartDisplay();
    saveCartToStorage();
    $('#rsSplitNote').addClass('d-none');
    $('#rsSplitBtn, #rsSaveTableBtn').removeClass('d-none');
}
function saveRemainderToTable(items, tableId, label, warehouseId) {
    $.ajax({
        url: '<?= buildUrl('/api/pos/hold_sale.php') ?>', type: 'POST', contentType: 'application/json', dataType: 'json',
        data: JSON.stringify({
            reference: PT.tableLabel + ' ' + label, customer_id: null, items: items,
            subtotal: items.reduce((s, i) => s + (i.price * i.quantity), 0),
            tax: items.reduce((s, i) => s + (i.discounted_price * i.quantity) * ((parseFloat(i.tax_rate) || 0) / 100), 0),
            warehouse_id: warehouseId, table_id: tableId,
            loaded_hold_id: currentHoldId || null   // online orders: lets the server keep lines accepted since this was loaded
        }),
        success: function (res) {
            if (res.success) Swal.fire({ toast: true, position: 'top', icon: 'info', title: PT.splitKept.replace('%s', label), timer: 2600, showConfirmButton: false });
            else Swal.fire({ icon: 'error', title: PT.error, text: res.message });
        },
        error: () => Swal.fire({ icon: 'error', title: PT.error, text: PT.serverError })
    });
}

// restaurant_plan.md Phase 3 — kitchen slip (printer mode). Uses an already-open window when
// given (opened inside a click); otherwise opens one and offers a link if the browser blocks it.
function openKitchenSlip(params, win) {
    const url = '<?= buildUrl('api/restaurant/kitchen_slip.php') ?>?' + $.param(params);
    if (win && !win.closed) { win.location.href = url; return; }
    const w = window.open(url, '_blank', 'width=420,height=640');
    if (!w) Swal.fire({ icon: 'info', title: PT.kitchenSlipReady, html: `<a href="${url}" target="_blank" class="btn btn-primary"><i class="bi bi-printer me-1"></i>${PT.printKitchenSlip}</a>` });
}
function sendSaleToKitchen(saleId, warehouseId) {
    $.post('<?= buildUrl('api/restaurant/send_to_kitchen.php') ?>', { sale_id: saleId, warehouse_id: warehouseId, _csrf: <?= json_encode(csrf_token()) ?> }, function (res) {
        if (res.success && POS_KITCHEN_MODE === 'printer') openKitchenSlip({ sale_id: saleId, warehouse_id: warehouseId });
    }, 'json');
}

// Kitchen note per item ("less salt, extra chilli") — restaurant shops only.
function editItemNote(index) {
    const item = cart[index];
    if (!item) return;
    Swal.fire({
        title: PT.itemNoteTitle, input: 'text', inputValue: item.note || '',
        inputPlaceholder: PT.itemNotePlaceholder, inputAttributes: { maxlength: 200 },
        showCancelButton: true, confirmButtonText: PT.save, cancelButtonText: PT.cancel, confirmButtonColor: '#0d6efd'
    }).then(r => {
        if (!r.isConfirmed) return;
        item.note = (r.value || '').trim();
        updateCartDisplay();
        saveCartToStorage();
    });
}

// Keep the order open on its table (pay later). One open order per table:
// hold_sale.php replaces the table's previous held order.
function saveOrderToTable() {
    if (!currentTableId) { Swal.fire({ icon: 'warning', title: PT.selectTableFirst }); return; }
    if (cart.length === 0) { Swal.fire({ icon: 'warning', title: PT.emptyCartTitle, text: PT.addItemsBeforeHold }); return; }
    // A kitchen screen / printer: the order is saved AND sent in one tap ("Send order") — a waiter who saved
    // used to think it was sent while it never reached the cashier or the kitchen (2026-11-10).
    if (posRestaurantActive() && POS_KITCHEN_MODE !== 'none') { sendCurrentOrderToKitchen(true); return; }
    const btn = $('#rsSaveTableBtn'); const orig = btn.html();
    btn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm"></span>');
    const label = currentTableLabel;
    const payload = {
        reference: PT.tableLabel + ' ' + label,
        customer_id: $('#customerSelect').val() || null,
        items: cart,
        subtotal: cart.reduce((s, i) => s + (i.price * i.quantity), 0),
        tax: cart.reduce((s, i) => s + (i.discounted_price * i.quantity) * ((parseFloat(i.tax_rate) || 0) / 100), 0),
        warehouse_id: parseInt($('#posWarehouseId').val(), 10),
        table_id: currentTableId,
        loaded_hold_id: currentHoldId || null   // online orders: lets the server keep lines accepted since this was loaded
    };
    const doSave = function () { $.ajax({
        url: '<?= buildUrl('/api/pos/hold_sale.php') ?>', type: 'POST', contentType: 'application/json', dataType: 'json',
        data: JSON.stringify(payload),
        success: function (res) {
            if (!res.success && res.error_code === 'cancel_needs_reason') {   // restaurant_order_flow_plan.md — cooked food removed
                rofAskReason(res.message).then(r => { if (r) { payload.cancel_reason = r; btn.prop('disabled', true); doSave(); } });
                return;
            }
            if (!res.success) { Swal.fire({ icon: 'error', title: PT.error, text: res.message }); return; }
            cart = [];
            updateCartDisplay();
            clearCartStorage();
            clearTableSelection();
            setCustomerSelection('', '');
            Swal.fire({ icon: 'success', title: PT.savedToTable.replace('%s', label), timer: 1600, showConfirmButton: false });
        },
        error: () => Swal.fire({ icon: 'error', title: PT.error, text: PT.serverError }),
        complete: () => btn.prop('disabled', false).html(orig)
    }); };
    doSave();
}

function openTablePicker() {
    const wid = parseInt($('#posWarehouseId').val() || 0, 10);
    if (!wid) {
        Swal.fire({ icon: 'warning', title: PT.warehouseRequiredTitle, text: PT.warehouseRequiredText });
        return;
    }
    $('#tablePickerBody').html('<div class="text-center py-4"><div class="spinner-border text-primary"></div><div class="small text-muted mt-2">' + PT.loadingTables + '</div></div>');
    new bootstrap.Modal(document.getElementById('tablePickerModal')).show();

    $.getJSON('<?= buildUrl('api/restaurant/get_floors.php') ?>', { warehouse_id: wid }, function (fres) {
        if (!fres.success || !fres.data.length) {
            $('#tablePickerBody').html('<div class="alert alert-info mb-0">' + PT.noTablesSetUp + '</div>');
            return;
        }
        let pending = fres.data.length;
        const sections = {};
        fres.data.forEach(floor => {
            $.getJSON('<?= buildUrl('api/restaurant/get_tables.php') ?>', { warehouse_id: wid, floor_id: floor.floor_id }, function (tres) {
                sections[floor.floor_id] = renderTablePickerFloor(floor, tres.success ? tres.data : [], wid);
                pending--;
                if (pending === 0) {
                    let out = '';
                    fres.data.forEach(f => { out += sections[f.floor_id]; });
                    $('#tablePickerBody').html(out || '<div class="alert alert-info mb-0">' + PT.noTablesSetUp + '</div>');
                }
            });
        });
    }).fail(function () {
        $('#tablePickerBody').html('<div class="alert alert-danger mb-0">' + PT.serverError + '</div>');
    });
}

function renderTablePickerFloor(floor, tables, warehouseId) {
    const colors = { available: '#198754', occupied: '#dc3545', reserved: '#fd7e14', cleaning: '#6c757d' };
    let cards = '';
    tables.forEach(t => {
        // Same rule as the Tables board: busy only while the table holds an open order
        // (a table someone merely opened, or one left "occupied" by mistake, is free).
        if (t.has_open_order !== undefined) {
            t.status = (t.has_open_order == 1) ? 'occupied' : (t.status === 'occupied' ? 'available' : t.status);
        }
        const color = colors[t.status] || '#6c757d';
        cards += `
        <div class="col-6 col-md-3">
            <div class="card border-0 shadow-sm text-center p-2" style="cursor:pointer;border-top:4px solid ${color} !important;"
                 onclick="selectTable(${t.table_id}, ${warehouseId}, ${JSON.stringify(t.table_number).replace(/"/g, '&quot;')})">
                <div class="fw-bold">${safeOutput(t.table_number)}</div>
                <div class="small text-muted">${t.seats} <?= t('seats') ?></div>
                <span class="badge mt-1" style="background:${color};color:#fff;">${safeOutput(t.status)}</span>
            </div>
        </div>`;
    });
    return `<div class="mb-3"><h6 class="small text-muted">${safeOutput(floor.name)}</h6><div class="row g-2">${cards}</div></div>`;
}

function selectTable(tableId, warehouseId, tableNumber) {
    bootstrap.Modal.getInstance(document.getElementById('tablePickerModal'))?.hide();

    $.getJSON('<?= buildUrl('/api/pos/get_held_sales.php') ?>', { table_id: tableId, warehouse_id: warehouseId }, function (res) {
        currentTableId = tableId;
        currentTableLabel = tableNumber;
        currentHoldId = null;

        const existing = (res.success && res.data && res.data.length) ? res.data[0] : null;
        if (existing) {
            try {
                cart = JSON.parse(existing.items_data);
                currentHoldId = existing.hold_id;
                if (existing.customer_id) setCustomerSelection(existing.customer_id, applyCaseModeJs(existing.customer_name));
            } catch (e) {
                console.error('Error restoring table order', e);
                cart = [];
            }
        }
        // A table with no open order is a NEW order: keep whatever the waiter already added
        // (before, choosing the table silently emptied the cart). A table WITH an open order
        // still loads that order, exactly as before.

        updateCartDisplay();
        saveCartToStorage();
        $('#restaurantTableIndicatorText').text(PT.dineInTable.replace('%s', tableNumber));
        $('#restaurantTableIndicator').removeClass('d-none');
        $('#sendToKitchenBtn').toggleClass('d-none', POS_KITCHEN_MODE === 'none');
        // restaurant_plan.md Phase 2 — the order bar shows the table and offers "Save to table".
        if (currentOrderType !== 'dine_in') setOrderType('dine_in');
        $('#rsTableLabel').text(PT.tableLabel + ' ' + tableNumber + (existing ? ' · ' + PT.openOrder : ''));
        $('#rsTableBtn').removeClass('btn-outline-primary').addClass('btn-primary text-white');
        $('#rsSaveTableBtn').removeClass('d-none');
        $('#rsSplitRow').removeClass('d-none');
        // A table becomes occupied when its order is saved (hold_sale.php) — not merely by being
        // opened, which left tables stuck "occupied" with no order and disagreeing with the board.
        rofLoadStrip();   // restaurant_order_flow_plan.md — what the kitchen has for this table
    }).fail(function () {
        Swal.fire({ icon: 'error', title: PT.error, text: PT.serverError });
    });
}

/**
 * Save the table's order and send what the kitchen does not have yet.
 * leaveAfter (the "Send order" button): then the table is closed on this screen, as a save does — the order
 * lives on its table; the chef-hat button (leaveAfter false) sends and stays on the table.
 */
function sendCurrentOrderToKitchen(leaveAfter) {
    leaveAfter = leaveAfter === true;
    if (!currentTableId) {
        Swal.fire({ icon: 'warning', title: PT.error, text: PT.selectTableFirst });
        return;
    }
    if (cart.length === 0) {
        Swal.fire({ icon: 'warning', title: PT.emptyCartTitle, text: PT.addItemsBeforeKitchen });
        return;
    }

    const wid = parseInt($('#posWarehouseId').val() || 0, 10);
    const btn = leaveAfter ? $('#rsSaveTableBtn') : $('#sendToKitchenBtn');
    const origHtml = btn.html();
    const tableLabel = currentTableLabel;
    // restaurant_plan.md Phase 3 — printer mode: open the slip window now, inside the click.
    const slipWin = (POS_KITCHEN_MODE === 'printer') ? window.open('', '_blank', 'width=420,height=640') : null;
    btn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm"></span>');

    // Every "Send to Kitchen" press re-persists the table's current cart as a
    // fresh held sale, then points the kitchen ticket at it. A prior held
    // row for this table (if any) is left as-is rather than deleted here —
    // delete_held_sale.php enforces per-owner ownership, so a different
    // staff member picking up someone else's table couldn't clear it anyway.
    // Known, documented limitation: a table revisited many times across
    // different cashiers can accumulate stale 'held' rows that are never
    // loaded again (get_held_sales.php always returns only the newest one).
    // This does not affect stock, cash, or the GL — purely a tidiness gap.
    const holdData = {
        reference: <?= tj('Table ') ?> + currentTableLabel,
        customer_id: $('#customerSelect').val() || null,
        items: cart,
        subtotal: cart.reduce((sum, item) => sum + (item.price * item.quantity), 0),
        tax: cart.reduce((sum, item) => sum + (item.discounted_price * item.quantity) * ((parseFloat(item.tax_rate) || 0) / 100), 0),
        warehouse_id: wid,
        table_id: currentTableId,
        loaded_hold_id: currentHoldId || null   // online orders: lets the server keep lines accepted since this was loaded
    };

    const doHold = function () { $.ajax({
        url: '<?= buildUrl('/api/pos/hold_sale.php') ?>',
        type: 'POST',
        data: JSON.stringify(holdData),
        contentType: 'application/json',
        dataType: 'json',
        success: function (holdRes) {
            if (!holdRes.success) {
                if (holdRes.error_code === 'cancel_needs_reason') {   // a cooked dish was removed: the cashier says why
                    rofAskReason(holdRes.message).then(r => {
                        if (r) { holdData.cancel_reason = r; doHold(); }
                        else { if (slipWin) slipWin.close(); btn.prop('disabled', false).html(origHtml); }
                    });
                    return;
                }
                if (slipWin) slipWin.close();
                Swal.fire({ icon: 'error', title: PT.sendToKitchenFailed, text: holdRes.message });
                btn.prop('disabled', false).html(origHtml);
                return;
            }
            currentHoldId = holdRes.hold_id;
            // restaurant_order_flow_plan.md — only what the kitchen does not have yet is sent; in the team
            // flow a waiter's order waits for the cashier; removing cooked food asks the cashier for a reason.
            const doSend = function (reason) {
                $.post('<?= buildUrl('api/restaurant/send_to_kitchen.php') ?>', {
                    hold_id: currentHoldId, warehouse_id: wid, reason: reason || '', _csrf: <?= json_encode(csrf_token()) ?>
                }, function (res) {
                    if (res.success) {
                        const printNow = POS_KITCHEN_MODE === 'printer' && res.status === 'queued' && (res.ticket_ids || []).length;
                        if (printNow) openKitchenSlip({ ticket_ids: res.ticket_ids.join(','), warehouse_id: wid }, slipWin);
                        else if (slipWin) slipWin.close();
                        if (leaveAfter) {   // "Send order": saved on its table and sent — this screen is free for the next order
                            cart = []; updateCartDisplay(); clearCartStorage(); clearTableSelection(); setCustomerSelection('', '');
                            Swal.fire({ icon: 'success', title: res.nothing_new ? PT.savedToTable.replace('%s', tableLabel) : (res.status === 'pending' ? ROF_T.sentToCashier : PT.sentToKitchen),
                                        text: res.nothing_new ? res.message : PT.savedToTable.replace('%s', tableLabel), timer: 1800, showConfirmButton: false });
                            return;
                        }
                        if (res.nothing_new) Swal.fire({ icon: 'info', title: res.message, timer: 1800, showConfirmButton: false });
                        else Swal.fire({ icon: 'success', title: res.status === 'pending' ? ROF_T.sentToCashier : PT.sentToKitchen, timer: 1600, showConfirmButton: false });
                        rofLoadStrip();
                    } else if (res.error_code === 'cancel_needs_reason') {
                        if (slipWin) slipWin.close();
                        rofAskReason(res.message).then(r => { if (r) doSend(r); });
                    } else {
                        if (slipWin) slipWin.close();
                        Swal.fire({ icon: 'error', title: PT.sendToKitchenFailed, text: res.message });
                        rofLoadStrip();
                    }
                }, 'json').fail(function () {
                    if (slipWin) slipWin.close();
                    Swal.fire({ icon: 'error', title: PT.sendToKitchenFailed, text: PT.serverError });
                }).always(function () {
                    btn.prop('disabled', false).html(origHtml);
                });
            };
            doSend('');
        },
        error: function () {
            if (slipWin) slipWin.close();
            Swal.fire({ icon: 'error', title: PT.sendToKitchenFailed, text: PT.serverError });
            btn.prop('disabled', false).html(origHtml);
        }
    }); };
    doHold();
}

// ───────────── restaurant_order_flow_plan.md — Waiter → Cashier → Kitchen → Waiter → Bill ─────────────
const ROF_T = {
    lockedTitle: <?= json_encode(t('The kitchen already has this')) ?>,
    lockedText: <?= json_encode(t('Only the cashier can remove food the kitchen already has: %s.')) ?>,
    cashierPays: <?= json_encode(t('The cashier takes payment. Save the order to its table and send it.')) ?>,
    sentToCashier: <?= json_encode(t('Sent to the cashier to confirm.')) ?>,
    reasonTitle: <?= json_encode(t('Why is it cancelled?')) ?>,
    reasonPh: <?= json_encode(t('e.g. customer changed their mind')) ?>,
    reasonNeeded: <?= json_encode(t('Write a short reason.')) ?>,
    ok: <?= json_encode(t('OK')) ?>, cancel: <?= json_encode(t('Cancel')) ?>, error: <?= json_encode(t('Error')) ?>,
    status: {
        pending: <?= json_encode(t('Waiting for cashier')) ?>, queued: <?= json_encode(t('In the kitchen')) ?>,
        preparing: <?= json_encode(t('Cooking')) ?>, ready: <?= json_encode(t('Ready')) ?>, served: <?= json_encode(t('Served')) ?>
    },
    received: <?= json_encode(t('Received')) ?>,
    cancelLineQ: <?= json_encode(t('Cancel %s?')) ?>,
    cancelLineStarted: <?= json_encode(t('The kitchen has already started. It will be recorded as waste.')) ?>,
    cancelOrderQ: <?= json_encode(t('Cancel this table\'s whole order?')) ?>,
    cancelOrderNote: <?= json_encode(t('Food not started is simply cancelled. Food already cooked is recorded as waste. The table becomes free.')) ?>,
    yesCancel: <?= json_encode(t('Yes, cancel')) ?>,
    noOrders: <?= json_encode(t('No orders are waiting.')) ?>,
    confirm: <?= json_encode(t('Confirm to kitchen')) ?>,
    giveBack: <?= json_encode(t('Return to waiter')) ?>,
    returnTitle: <?= json_encode(t('Why are you returning this order?')) ?>,
    returnPh: <?= json_encode(t('e.g. out of chips today')) ?>,
    by: <?= json_encode(t('by')) ?>, min: <?= json_encode(t('min')) ?>,
    notServed: <?= json_encode(t('Food not served yet')) ?>,
    markServedPay: <?= json_encode(t('Mark all served and pay')) ?>,
};
let rofStripTimer = null;
const rofUrl = <?= json_encode(buildUrl('api/restaurant/order_flow.php')) ?>;
const rofCsrf = <?= json_encode(csrf_token()) ?>;
const rofWid = () => parseInt($('#posWarehouseId').val() || 0, 10);
const rofQty = q => (Math.round(parseFloat(q) * 1000) / 1000).toString();

/** A short reason, asked with SweetAlert. Resolves the reason, or null when backed out. */
function rofAskReason(text, title, placeholder) {
    return Swal.fire({
        icon: 'warning', title: title || ROF_T.reasonTitle, text: text || '', input: 'text',
        inputPlaceholder: placeholder || ROF_T.reasonPh, inputAttributes: { maxlength: 200 },
        showCancelButton: true, confirmButtonText: ROF_T.ok, cancelButtonText: ROF_T.cancel, confirmButtonColor: '#0d6efd',
        inputValidator: v => (!v || !v.trim()) ? ROF_T.reasonNeeded : null
    }).then(r => (r.isConfirmed ? r.value.trim() : null));
}

function rofHideStrip() {
    if (rofStripTimer) { clearInterval(rofStripTimer); rofStripTimer = null; }
    if (Object.keys(rofLocked).length) { rofLocked = {}; updateCartDisplay(); }
    $('#rofStrip').addClass('d-none'); $('#rofStripLines').empty(); $('#rofCancelOrderBtn').addClass('d-none');
}

function rofMayCancel(l, R) {
    const started = ['preparing', 'ready', 'served'].indexOf(l.status) > -1;
    if (!R.confirm_required) return R.take;
    if (started) return R.approve_cancel;
    return R.cancel_unstarted || (l.status === 'pending' && l.mine);
}

/** The open table's kitchen lines: status, Received (ready food), ✕ cancel. Refreshes every 15 s. */
function rofLoadStrip() {
    if (!POS_FLOW.on || POS_FLOW.kitchen_mode === 'none' || !currentTableId) { rofHideStrip(); return; }
    const tid = currentTableId;
    $.getJSON(rofUrl, { action: 'view', warehouse_id: rofWid(), table_id: tid }, function (res) {
        if (currentTableId !== tid) return;
        if (!res.success) { rofHideStrip(); return; }
        const R = res.rights || POS_FLOW;
        // what this person may not take off (kitchen lines they may not cancel) — the cart greys those out
        const locked = {};
        (res.lines || []).forEach(l => { if (!rofMayCancel(l, R)) locked[l.product_id] = (locked[l.product_id] || 0) + (parseFloat(l.qty) || 0); });
        if (JSON.stringify(locked) !== JSON.stringify(rofLocked)) { rofLocked = locked; updateCartDisplay(); }
        let html = '';
        (res.lines || []).forEach(l => {
            const recv = (l.status === 'ready' && R.take)
                ? `<button type="button" class="rof-btn" onclick="rofReceived(${l.ticket_id})"><i class="bi bi-check2 me-1"></i>${ROF_T.received}</button>` : '';
            const x = rofMayCancel(l, R)
                ? `<button type="button" class="rof-btn rof-btn-x" title="${safeOutput(ROF_T.cancel)}" onclick='rofCancelLine(${l.item_id}, ${JSON.stringify(l.name)}, ${l.qty}, ${JSON.stringify(l.status)})'><i class="bi bi-x-lg"></i></button>` : '';
            html += `<div class="rof-line"><div class="rof-name"><b>${rofQty(l.qty)} ×</b> ${safeOutput(caseFormatJs(l.name))}${l.note ? `<div class="rof-note">${safeOutput(l.note)}</div>` : ''}</div>
                <span class="rof-chip rof-chip-${l.status}">${ROF_T.status[l.status] || l.status}</span>${recv}${x}</div>`;
        });
        const canCancelOrder = !!currentHoldId && (R.confirm_required ? R.cancel_unstarted : R.take);
        $('#rofCancelOrderBtn').toggleClass('d-none', !canCancelOrder);
        $('#rofStripLines').html(html);
        $('#rofStrip').toggleClass('d-none', !html && !canCancelOrder);
    });
    if (!rofStripTimer) rofStripTimer = setInterval(function () { if (!document.hidden && currentTableId) rofLoadStrip(); }, 15000);
}

function rofPost(data, done) {
    $.post(rofUrl, Object.assign({ _csrf: rofCsrf }, data), function (res) { done(res); }, 'json')
        .fail(() => Swal.fire({ icon: 'error', title: ROF_T.error, text: PT.serverError }));
}

function rofReceived(ticketId) {
    rofPost({ action: 'received', ticket_id: ticketId }, function (res) {
        if (res.success) Swal.fire({ toast: true, position: 'top', icon: 'success', title: res.message, timer: 1500, showConfirmButton: false });
        else Swal.fire({ icon: 'error', title: ROF_T.error, text: res.message });
        rofLoadStrip();
    });
}

/** Reload the table's saved order into the cart (the server changed it). */
function rofReloadTable() {
    if (!currentTableId) return;
    selectTable(currentTableId, rofWid(), currentTableLabel);
}

function rofCancelLine(itemId, name, qty, status) {
    const started = ['preparing', 'ready', 'served'].indexOf(status) > -1;
    const go = function (reason) {
        rofPost({ action: 'cancel_line', item_id: itemId, qty: qty, reason: reason || '' }, function (res) {
            if (res.success) {
                Swal.fire({ toast: true, position: 'top', icon: 'success', title: res.message, timer: 1800, showConfirmButton: false });
                rofReloadTable();
            } else if (res.error_code === 'cancel_needs_reason') {
                rofAskReason(res.message).then(r => { if (r) go(r); });
            } else {
                Swal.fire({ icon: 'error', title: ROF_T.error, text: res.message });
            }
        });
    };
    const q = ROF_T.cancelLineQ.replace('%s', rofQty(qty) + ' × ' + caseFormatJs(name));
    if (started && POS_FLOW.confirm_required) { rofAskReason(ROF_T.cancelLineStarted, q).then(r => { if (r) go(r); }); return; }
    Swal.fire({ icon: 'warning', title: q, text: started ? ROF_T.cancelLineStarted : '', showCancelButton: true,
        confirmButtonText: ROF_T.yesCancel, cancelButtonText: ROF_T.cancel, confirmButtonColor: '#dc3545' })
        .then(r => { if (r.isConfirmed) go(''); });
}

function rofCancelOrder() {
    if (!currentTableId) return;
    const tid = currentTableId;
    rofAskReason(ROF_T.cancelOrderNote, ROF_T.cancelOrderQ, ROF_T.reasonPh).then(reason => {
        if (!reason) return;
        rofPost({ action: 'cancel_order', warehouse_id: rofWid(), table_id: tid, reason: reason }, function (res) {
            if (!res.success) { Swal.fire({ icon: 'error', title: ROF_T.error, text: res.message }); return; }
            cart = []; updateCartDisplay(); clearCartStorage(); clearTableSelection(); setCustomerSelection('', '');
            Swal.fire({ icon: 'success', title: res.message, timer: 1800, showConfirmButton: false });
        });
    });
}

// ── The cashier's waiting orders ──
function rofPollCount() {
    if (!(POS_FLOW.on && POS_FLOW.confirm_required && POS_FLOW.confirm)) return;
    $.getJSON(rofUrl, { action: 'count' }, function (res) {
        const n = res.success ? (res.count || 0) : 0;
        $('#rofConfirmCount').text(n);
        $('#rofConfirmBtn').toggleClass('d-none', n === 0 || !posRestaurantActive());
    });
}

function rofOpenConfirm() {
    if (!rofWid()) return;
    $('#rofConfirmBody').html('<div class="text-center py-4"><div class="spinner-border text-primary"></div></div>');
    const m = bootstrap.Modal.getOrCreateInstance(document.getElementById('rofConfirmModal'));
    m.show();
    $.getJSON(rofUrl, { action: 'pending', warehouse_id: rofWid() }, function (res) {
        if (!res.success) { $('#rofConfirmBody').html(`<div class="alert alert-danger mb-0">${safeOutput(res.message)}</div>`); return; }
        if (!res.data.length) { $('#rofConfirmBody').html(`<div class="text-center text-muted py-4">${ROF_T.noOrders}</div>`); return; }
        let html = '';
        res.data.forEach(o => {
            const items = o.items.map(i => `<div class="small"><b>${rofQty(i.qty)} ×</b> ${safeOutput(caseFormatJs(i.name))}${i.note ? ` <span class="text-muted">— ${safeOutput(i.note)}</span>` : ''}</div>`).join('');
            const key = JSON.stringify({ table_id: o.table_id, hold_id: o.hold_id });
            html += `<div class="rof-order">
                <div class="d-flex justify-content-between align-items-start gap-2 mb-1">
                    <div><div class="fw-bold">${safeOutput(o.label)}</div>
                    <div class="small text-muted">${o.waiter ? ROF_T.by + ' ' + safeOutput(o.waiter) + ' · ' : ''}${o.minutes} ${ROF_T.min}</div></div>
                    <div class="fw-bold text-primary text-nowrap">${POS_CURRENCY} ${Number(o.value).toLocaleString()}</div>
                </div>
                ${items}
                <div class="d-flex gap-2 mt-2">
                    <button type="button" class="btn btn-sm btn-primary flex-fill" onclick='rofConfirmOrder(${key})'><i class="bi bi-check2-circle me-1"></i>${ROF_T.confirm}</button>
                    <button type="button" class="btn btn-sm btn-outline-secondary flex-fill" onclick='rofReturnOrder(${key})'><i class="bi bi-arrow-return-left me-1"></i>${ROF_T.giveBack}</button>
                </div></div>`;
        });
        $('#rofConfirmBody').html(html);
    });
}

function rofConfirmOrder(k) {
    const slipWin = POS_KITCHEN_MODE === 'printer' ? window.open('', '_blank', 'width=420,height=640') : null;
    rofPost(Object.assign({ action: 'confirm', warehouse_id: rofWid() }, k.table_id ? { table_id: k.table_id } : { hold_id: k.hold_id }), function (res) {
        if (res.success && slipWin && (res.ticket_ids || []).length) openKitchenSlip({ ticket_ids: res.ticket_ids.join(','), warehouse_id: rofWid() }, slipWin);
        else if (slipWin) slipWin.close();
        if (!res.success) Swal.fire({ icon: 'error', title: ROF_T.error, text: res.message });
        else Swal.fire({ toast: true, position: 'top', icon: 'success', title: res.message, timer: 1600, showConfirmButton: false });
        rofOpenConfirm(); rofPollCount(); rofLoadStrip();
    });
}

function rofReturnOrder(k) {
    rofAskReason('', ROF_T.returnTitle, ROF_T.returnPh).then(reason => {
        if (!reason) return;
        rofPost(Object.assign({ action: 'return', warehouse_id: rofWid(), reason: reason }, k.table_id ? { table_id: k.table_id } : { hold_id: k.hold_id }), function (res) {
            if (!res.success) Swal.fire({ icon: 'error', title: ROF_T.error, text: res.message });
            rofOpenConfirm(); rofPollCount(); rofLoadStrip();
        });
    });
}

/** Payment refused by the kitchen rules (HTTP 409). Returns true when handled here. */
function rofHandlePayError(resp, paymentData) {
    const restore = () => $('#processPaymentBtn').html(payButtonHtml()).prop('disabled', false);   // keeps the mode's label
    if (resp.error_code === 'kitchen_not_served') {
        if (resp.can_mark_served) {
            Swal.fire({ icon: 'warning', title: ROF_T.notServed, text: resp.message, showCancelButton: true,
                confirmButtonText: ROF_T.markServedPay, cancelButtonText: ROF_T.cancel, confirmButtonColor: '#0d6efd' })
                .then(r => { if (r.isConfirmed) { paymentData.kitchen_served_ok = 1; submitPayment(paymentData); } else restore(); });
        } else {
            Swal.fire({ icon: 'info', title: ROF_T.notServed, text: resp.message });
            restore();
        }
        return true;
    }
    if (resp.error_code === 'cancel_needs_reason') {
        rofAskReason(resp.message).then(r => { if (r) { paymentData.cancel_reason = r; submitPayment(paymentData); } else restore(); });
        return true;
    }
    if (resp.error_code === 'cancel_needs_approval' || resp.error_code === 'cancel_not_allowed') {
        Swal.fire({ icon: 'error', title: ROF_T.error, text: resp.message });
        restore();
        return true;
    }
    return false;
}

$(function () {
    if (!POS_FLOW.on) return;
    // A waiter cannot take take-away / delivery money: those order types are the cashier's.
    if (!POS_FLOW.pay) {
        ['take_away', 'delivery'].forEach(function (t) {
            $(`input[name="rsOrderType"][value="${t}"]`).addClass('d-none').next('label').addClass('d-none');
        });
    }
    if (POS_FLOW.confirm_required && POS_FLOW.confirm) {
        setTimeout(rofPollCount, 800);
        setInterval(function () { if (!document.hidden) rofPollCount(); }, 20000);
        // From the "order waiting for the cashier" notification: pos?confirm_orders=1
        if (new URLSearchParams(location.search).get('confirm_orders') === '1') {
            const open = function (n) { if (!rofWid() && n < 20) { setTimeout(function () { open(n + 1); }, 250); return; } rofOpenConfirm(); };
            setTimeout(function () { open(0); }, 500);
            if (typeof bmsCleanQuery === 'function') bmsCleanQuery(['confirm_orders']);
        }
    }
});

// ─────────────────────────── Modifier groups ───────────────────────────
// Fetched once per page load (a small, company-wide catalog, same "load once,
// reuse" treatment Phase 15 already gives core/pos_price_groups.php's units).
function ensureModifierGroupsCache(callback) {
    if (modifierGroupsCache !== null) { callback(modifierGroupsCache); return; }
    $.getJSON('<?= buildUrl('api/restaurant/get_modifier_groups.php') ?>', function (res) {
        modifierGroupsCache = (res.success && res.data) ? res.data : [];
        callback(modifierGroupsCache);
    }).fail(function () {
        modifierGroupsCache = [];
        callback(modifierGroupsCache);
    });
}

// ═══════════════ Phase 31 (pos_upgrade_plan.md §8) — Product Variants ═══════════════
// A variant is a normal product_id by the time it reaches addToCart()/
// process_sale.php — this picker's only job is letting the cashier resolve
// "which specific child" before the existing showProductQuickView()/
// addToCart() flow takes over unchanged.
function openVariantPicker(parentId) {
    const warehouseId = $('#posWarehouseId').val();
    const projectId = $('#posProjectId').val();
    $('#variantPickerBody').html('<div class="text-center py-4"><div class="spinner-border text-primary"></div><div class="small text-muted mt-2">' + PT.loadingVariants + '</div></div>');
    new bootstrap.Modal(document.getElementById('variantPickerModal')).show();

    $.getJSON('<?= buildUrl('/api/pos/simple_products.php') ?>', {
        parent_product_id: parentId,
        warehouse_id: warehouseId,
        project_id: projectId,
        price_group_id: posSelectedPriceGroupId || ''
    }, function (res) {
        if (!res.success || !res.data.length) {
            $('#variantPickerBody').html('<div class="alert alert-info mb-0">' + PT.noVariantsAvailable + '</div>');
            return;
        }
        let html = '<div class="row g-2">';
        res.data.forEach(v => {
            const attrs = v.variant_attributes ? JSON.parse(v.variant_attributes) : {};
            const attrLabel = Object.entries(attrs).map(([k, val]) => `${k}: ${val}`).join(', ');
            const outOfStock = !v.is_service && parseFloat(v.stock_quantity) <= 0;
            html += `
            <div class="col-6 col-md-4">
                <div class="card border-0 shadow-sm text-center p-2 ${outOfStock ? 'opacity-50' : ''}"
                     style="cursor:${outOfStock ? 'not-allowed' : 'pointer'};"
                     ${outOfStock ? '' : `onclick="bootstrap.Modal.getInstance(document.getElementById('variantPickerModal')).hide(); showProductQuickView(${v.product_id});"`}>
                    <div class="fw-bold small">${safeOutput(attrLabel)}</div>
                    <div class="text-primary fw-bold">${POS_CURRENCY} ${parseFloat(v.effective_price ?? v.selling_price).toLocaleString()}</div>
                    ${!v.is_service ? `<div class="small text-muted">${PT.qtyLabel} ${v.stock_quantity}</div>` : ''}
                </div>
            </div>`;
        });
        html += '</div>';
        $('#variantPickerBody').html(html);
    }).fail(function () {
        $('#variantPickerBody').html('<div class="alert alert-danger mb-0">' + PT.serverError + '</div>');
    });
}

function holdSale() {
    if (oldSale) {
        Swal.fire({ icon: 'info', text: OLD_SALE_T.noHold });
        return;
    }
    if (cart.length === 0) {
        Swal.fire({
            icon: 'warning',
            title: PT.emptyCartTitle,
            text: PT.addItemsBeforeHold,
            timer: 2000
        });
        return;
    }

    const customerId = $('#customerSelect').val();
    const customerName = $('#customerSelect option:selected').text();

    Swal.fire({
        title: PT.holdSaleTitle,
        input: 'text',
        inputLabel: PT.holdReferenceLabel,
        inputPlaceholder: PT.holdReferencePlaceholder,
        showCancelButton: true,
        confirmButtonText: PT.holdSaleTitle,
        inputValue: customerName !== PT.walkInCustomer ? customerName : ''
    }).then((result) => {
        if (result.isConfirmed) {
            const holdData = {
                reference: result.value,
                customer_id: customerId || null,
                items: cart,
                subtotal: cart.reduce((sum, item) => sum + (item.price * item.quantity), 0),
                tax: cart.reduce((sum, item) => sum + (item.discounted_price * item.quantity) * ((parseFloat(item.tax_rate) || 0) / 100), 0),
                // Phase 30 (pos_upgrade_plan.md §9) — additive/optional; undefined for
                // every plain retail hold, which behaves exactly as before.
                warehouse_id: currentTableId ? parseInt($('#posWarehouseId').val()) : undefined,
                table_id: currentTableId || undefined
            };
            
            $.ajax({
                url: '<?= buildUrl('/api/pos/hold_sale.php') ?>',
                type: 'POST',
                data: JSON.stringify(holdData),
                contentType: 'application/json',
                dataType: 'json',
                success: function(response) {
                    if (response.success) {
                        Swal.fire({
                            icon: 'success',
                            title: PT.saleHeld,
                            text: PT.saleHeldText,
                            timer: 1500
                        });
                        cart = [];
                        updateCartDisplay();
                        clearCartStorage();
                        generateNewReceipt();
                    } else {
                        Swal.fire({
                            icon: 'error',
                            title: PT.error,
                            text: response.message
                        });
                    }
                }
            });
        }
    });
}

function showHeldSales() {
    $.ajax({
        url: '<?= buildUrl('/api/pos/get_held_sales.php') ?>',
        type: 'GET',
        dataType: 'json',
        success: function(response) {
            if (response.success) {
                const tbody = $('#heldSalesBody');
                tbody.empty();

                const cards = $('#heldSalesCards');
                cards.empty();

                if (response.data.length === 0) {
                    const empty = `<div class="text-center text-muted py-4">${PT.noHeldSalesFound}</div>`;
                    tbody.html(`<tr><td colspan="6" class="text-center text-muted">${PT.noHeldSalesFound}</td></tr>`);
                    cards.html(empty);
                } else {
                    response.data.forEach(sale => {
                        const isOnline = !!sale.online_order_id;
                        // Online orders: a badge + the shop; they are removed on Online orders (the customer is told), never with the bin here.
                        const ref = safeOutput(sale.hold_reference || 'HOLD-' + sale.hold_id)
                            + (isOnline ? ` <span class="badge bg-primary-subtle text-primary-emphasis">${PT.onlineOrder}</span>`
                                        + (sale.warehouse_name ? `<div class="small text-muted">${safeOutput(sale.warehouse_name)}</div>` : '') : '');
                        const cust = safeOutput(sale.customer_name ? caseFormatJs(sale.customer_name) : PT.walkIn);
                        const qty  = JSON.parse(sale.items_data).length;
                        const amt  = POS_CURRENCY + ' ' + parseFloat(sale.total_amount).toLocaleString();
                        const time = new Date(sale.held_at).toLocaleTimeString();

                        // Desktop table row
                        tbody.append(`
                            <tr>
                                <td>${ref}</td>
                                <td>${cust}</td>
                                <td>${qty}</td>
                                <td>${amt}</td>
                                <td>${time}</td>
                                <td>
                                    <button class="btn btn-sm btn-primary" onclick="loadHeldSale(${sale.hold_id})">
                                        <i class="bi bi-arrow-clockwise"></i> ${PT.load}
                                    </button>
                                    ${isOnline ? '' : `<button class="btn btn-sm btn-danger" onclick="deleteHeldSale(${sale.hold_id})">
                                        <i class="bi bi-trash"></i>
                                    </button>`}
                                </td>
                            </tr>
                        `);

                        // Mobile card
                        cards.append(`
                            <div class="card mb-2 shadow-sm border-0">
                                <div class="card-body p-3">
                                    <div class="d-flex justify-content-between align-items-start mb-1">
                                        <span class="fw-bold">${ref}</span>
                                        <small class="text-muted">${time}</small>
                                    </div>
                                    <div class="text-muted small mb-1">${cust}</div>
                                    <div class="d-flex justify-content-between align-items-center">
                                        <span class="small">${qty} ${qty === 1 ? PT.item || 'item' : PT.items || 'items'} &nbsp;·&nbsp; <strong>${amt}</strong></span>
                                    </div>
                                </div>
                                <div class="card-footer bg-white border-top p-2 d-flex gap-2">
                                    <button class="btn btn-primary flex-fill" onclick="loadHeldSale(${sale.hold_id})">
                                        <i class="bi bi-arrow-clockwise me-1"></i> ${PT.load}
                                    </button>
                                    ${isOnline ? '' : `<button class="btn btn-outline-danger" onclick="deleteHeldSale(${sale.hold_id})">
                                        <i class="bi bi-trash"></i>
                                    </button>`}
                                </div>
                            </div>
                        `);
                    });
                }
                
                $('#heldSalesModal').modal('show');
            }
        }
    });
}


function loadHeldSale(holdId) {
    $.ajax({
        url: '<?= buildUrl('/api/pos/get_held_sales.php') ?>',
        type: 'GET',
        dataType: 'json',
        success: function(response) {
            if (response.success) {
                const sale = response.data.find(s => s.hold_id == holdId);
                if (sale) {
                    Swal.fire({
                        title: PT.loadHeldSaleTitle,
                        text: PT.loadHeldSaleText,
                        icon: 'question',
                        showCancelButton: true,
                        confirmButtonText: PT.yesLoadIt,
                        cancelButtonText: PT.cancel
                    }).then((result) => {
                        if (result.isConfirmed && sale.online_order_id) {
                            loadOnlineHeldSale(sale);
                        } else if (result.isConfirmed) {
                            // Parse items and load into cart
                            try {
                                cart = JSON.parse(sale.items_data);
                                
                                // Restore customer if saved
                                if (sale.customer_id) {
                                    setCustomerSelection(sale.customer_id, applyCaseModeJs(sale.customer_name));
                                }
                                
                                updateCartDisplay();
                                saveCartToStorage();
                                $('#heldSalesModal').modal('hide');
                                
                                Swal.fire({
                                    icon: 'success',
                                    title: PT.loaded,
                                    text: PT.saleLoadedSuccessfully,
                                    timer: 1000,
                                    showConfirmButton: false
                                });

                                // Optionally delete the held sale after loading
                                deleteHeldSale(holdId, true); // true = silent delete
                            } catch (e) {
                                console.error('Error parsing cart data', e);
                                Swal.fire(PT.error, PT.failedToLoadSaleData, 'error');
                            }
                        }
                    });
                }
            }
        }
    });
}

// An accepted online order (online menu / online shop): only at its own shop, claimed on the
// server first so two tills can never open the same order, then loaded with its customer and
// the price list it was ordered at (wholesale orders switch the till to the Wholesale list).
function loadOnlineHeldSale(sale) {
    let tillShop = String($('#posWarehouseId').val() || '');
    // No shop picked on the till yet: pick the order's own shop (the sale must take that shop's stock).
    if (sale.warehouse_id && !tillShop && $('#posWarehouseId option[value="' + sale.warehouse_id + '"]').length && !$('#posWarehouseId').prop('disabled')) {
        $('#posWarehouseId').val(String(sale.warehouse_id)).trigger('change');
        tillShop = String(sale.warehouse_id);
    }
    if (sale.warehouse_id && tillShop && String(sale.warehouse_id) !== tillShop) {
        Swal.fire({ icon: 'warning', title: PT.onlineOrder, text: PT.onlineOtherShop.replace('%s', sale.warehouse_name || '') });
        return;
    }
    $.ajax({
        url: '<?= buildUrl('/api/pos/delete_held_sale.php') ?>',
        type: 'POST',
        data: JSON.stringify({ hold_id: sale.hold_id, loaded: 1 }),
        contentType: 'application/json',
        dataType: 'json',
        success: function (res) {
            if (!res.success) { Swal.fire(PT.error, res.message, 'error'); showHeldSales(); return; }
            try { cart = JSON.parse(sale.items_data); } catch (e) { Swal.fire(PT.error, PT.failedToLoadSaleData, 'error'); return; }
            const wholesale = cart.some(it => it.online_price_type === 'wholesale');
            const groupId = wholesale ? POS_WHOLESALE_GROUP_ID : 0;
            if ($('#posPriceGroupId').length) {
                const target = groupId && $('#posPriceGroupId option[value="' + groupId + '"]').length ? String(groupId) : $('#posPriceGroupId option:first').val();
                if ($('#posPriceGroupId').val() !== target) $('#posPriceGroupId').val(target).trigger('change');
            } else {
                posSelectedPriceGroupId = groupId;
            }
            if (sale.customer_id) setCustomerSelection(sale.customer_id, applyCaseModeJs(sale.customer_name));
            updateCartDisplay();
            saveCartToStorage();
            $('#heldSalesModal').modal('hide');
            Swal.fire({ icon: 'success', title: PT.loaded, text: PT.saleLoadedSuccessfully, timer: 1000, showConfirmButton: false });
        },
        error: function () { Swal.fire(PT.error, PT.failedToLoadSaleData, 'error'); }
    });
}

function deleteHeldSale(holdId, silent = false) {
    if (!silent) {
        Swal.fire({
            title: PT.deleteHeldSaleTitle,
            text: PT.cannotRevertText,
            icon: 'warning',
            showCancelButton: true,
            confirmButtonColor: '#d33',
            confirmButtonText: PT.yesDeleteIt
        }).then((result) => {
            if (result.isConfirmed) {
                performDelete(holdId, false);
            }
        });
    } else {
        performDelete(holdId, true);
    }
}

function performDelete(holdId, silent) {
    $.ajax({
        url: '<?= buildUrl('/api/pos/delete_held_sale.php') ?>',
        type: 'POST',
        data: JSON.stringify({ hold_id: holdId }),
        contentType: 'application/json',
        dataType: 'json',
        success: function(response) {
            if (response.success) {
                if (!silent) {
                    Swal.fire(
                        PT.deletedBang,
                        PT.heldSaleDeleted,
                        'success'
                    );
                    showHeldSales(); // Refresh list
                }
            } else {
                if (!silent) Swal.fire(PT.error, response.message, 'error');
            }
        },
        error: function() {
            if (!silent) Swal.fire(PT.error, PT.failedToDeleteSale, 'error');
        }
    });
}

function startShift() {
    if (PT.posSimpleMode) {
        // Simple POS — no register dropdown; server auto-assigns the one default
        // register. Just open the modal directly with no AJAX prefetch.
        $('#startShiftModal').modal('show');
        return;
    }

    // Full POS — fetch available registers and populate the dropdown.
    const $reg = $('#startShiftRegister');
    if ($reg.hasClass('select2-hidden-accessible')) $reg.select2('destroy');
    $reg.html('<option value="">' + PT.loadingRegisters + '</option>');

    $.getJSON('<?= buildUrl('/api/pos/get_registers.php') ?>', { active_only: 1 }, function (res) {
        $reg.empty();
        if (res.success && res.data.length) {
            res.data.forEach(r => {
                // Built via .text() (auto-escaping), not string-concatenated HTML —
                // this page has no output-escaping JS helper of its own (that's a
                // per-page local convention elsewhere, not something pos.php defines).
                const label = r.register_name + ' (' + r.register_code + ')';
                const opt = $('<option>').val(r.register_id).text(label);
                if (r.active_shift_id) {
                    // Busy till — disable it up front instead of letting the cashier
                    // pick it and only find out after submitting (open_shift.php's
                    // "already in an active shift with another cashier" guard still
                    // backstops this server-side for the rare simultaneous-click race).
                    opt.prop('disabled', true)
                       .text(label + ' — ' + PT.inUseBySince.replace('%s', r.active_cashier_name).replace('%s', r.active_shift_started_label));
                }
                $reg.append(opt);
            });
            const firstFree = $reg.find('option:not(:disabled)').first().val();
            if (firstFree) $reg.val(firstFree);
        } else {
            // No registers configured yet — hide the field; open_shift.php will
            // auto-create a default "Main Register" on the server side.
            $reg.closest('.mb-3, .row, div').first().hide();
            $('#startShiftModal').find('.no-register-note').remove();
            $reg.closest('form, .modal-body').prepend(
                '<p class="text-muted small no-register-note mb-3"><i class="bi bi-info-circle me-1"></i>' + PT.noRegistersNote + '</p>'
            );
        }
        $reg.select2({ theme: 'bootstrap-5', dropdownParent: $('#startShiftModal'), width: '100%' });
        $('#startShiftModal').modal('show');
    }).fail(function () {
        // On network failure also hide the register row — server will auto-assign
        $reg.closest('.mb-3, .row, div').first().hide();
        $reg.select2({ theme: 'bootstrap-5', dropdownParent: $('#startShiftModal'), width: '100%' });
        $('#startShiftModal').modal('show');
    });
}

// Phase 20 (pos_upgrade_plan.md §8) — cash denomination counting. Renders
// once per container (idempotent — checks for existing rows first), sums
// live into the target cash input as counts change, and exposes the current
// breakdown via jQuery .data() for the submit handlers below to read.
function renderDenomGrid(containerId) {
    const $container = $('#' + containerId);
    if ($container.find('tr').length) return; // already rendered
    const targetInput = $container.data('target-input');

    let html = '<table class="table table-sm"><tbody>';
    POS_DENOMINATIONS.forEach(v => {
        html += `<tr>
            <td class="align-middle small">${POS_CURRENCY} ${v.toLocaleString()}</td>
            <td style="width:90px;"><input type="number" class="form-control form-control-sm denom-count" data-value="${v}" min="0" step="1" value=""></td>
            <td class="align-middle text-end small denom-subtotal" style="width:110px;">—</td>
        </tr>`;
    });
    html += `</tbody><tfoot><tr><th colspan="2" class="text-end small">${PT.totalLabel}</th><th class="text-end denom-total">${POS_CURRENCY} 0</th></tr></tfoot></table>`;
    $container.html(html);

    $container.on('input', '.denom-count', function () {
        let total = 0;
        const breakdown = [];
        $container.find('.denom-count').each(function () {
            const value = parseFloat($(this).data('value'));
            const count = parseInt($(this).val()) || 0;
            const sub = value * count;
            $(this).closest('tr').find('.denom-subtotal').text(count > 0 ? (POS_CURRENCY + ' ' + sub.toLocaleString()) : '—');
            total += sub;
            if (count > 0) breakdown.push({ value: value, count: count });
        });
        $container.find('.denom-total').text(POS_CURRENCY + ' ' + total.toLocaleString());
        $container.data('breakdown', breakdown);
        if (targetInput) $('#' + targetInput).val(total);
    });
}

function confirmStartShift() {
    const openingCash = parseFloat($('#openingCash').val()) || 0;
    // Simple POS has no register dropdown — server auto-assigns
    const registerId = PT.posSimpleMode ? null : ($('#startShiftRegister').val() || null);

    console.log('=== STARTING SHIFT ===');
    console.log('Opening Cash:', openingCash, 'Register:', registerId);

    // Disable button to prevent double-click
    const btn = event.target;
    $(btn).prop('disabled', true).text(PT.starting);

    $.ajax({
        url: '<?= buildUrl('/api/pos/open_shift.php') ?>',
        type: 'POST',
        data: Object.assign(
            { opening_cash: openingCash,
              denominations: JSON.stringify($('#openDenomGrid').data('breakdown') || []) },
            registerId ? { register_id: registerId } : {}
        ),
        dataType: 'json',
        success: function(response) {
            console.log('=== SHIFT RESPONSE ===');
            console.log(response);
            
            if (response.success) {
                $('#startShiftModal').modal('hide');
                Swal.fire({
                    icon: 'success',
                    title: PT.shiftStarted,
                    text: PT.shiftStartedText.replace('%s', response.shift_code).replace('%s', response.register_name || PT.registerWord),
                    timer: 2000,
                    showConfirmButton: false
                }).then(() => {
                    location.reload();
                });
            } else {
                Swal.fire({
                    icon: 'error',
                    title: PT.error,
                    text: response.message
                });
                $(btn).prop('disabled', false).text(PT.startShift);
            }
        },
        error: function(xhr, status, error) {
            console.error('=== SHIFT ERROR ===');
            console.error('Status:', status);
            console.error('Error:', error);
            console.error('Response:', xhr.responseText);

            Swal.fire({
                icon: 'error',
                title: PT.error,
                text: PT.failedToStartShift + ' ' + error
            });
            $(btn).prop('disabled', false).text(PT.startShift);
        }
    });
}

function endShift() {
    $('#endShiftModal').modal('show');
}

function confirmEndShift() {
    const endingCash = parseFloat($('#endingCash').val()) || 0;
    const notes = $('#shiftNotes').val();

    console.log('=== ENDING SHIFT ===');
    console.log('Ending Cash:', endingCash);
    console.log('Notes:', notes);

    // Disable button
    const btn = event.target;
    $(btn).prop('disabled', true).text(PT.closing);
    
    $.ajax({
        url: '<?= buildUrl('/api/pos/close_shift.php') ?>',
        type: 'POST',
        data: {
            ending_cash: endingCash,
            notes: notes,
            // Phase 20 (pos_upgrade_plan.md §8) — only sent if the cashier
            // actually used the optional denomination grid.
            denominations: JSON.stringify($('#closeDenomGrid').data('breakdown') || [])
        },
        dataType: 'json',
        success: function(response) {
            console.log('=== CLOSE SHIFT RESPONSE ===');
            console.log(response);
            
            if (response.success) {
                $('#endShiftModal').modal('hide');
                Swal.fire({
                    icon: 'success',
                    title: PT.shiftEnded,
                    html: `
                        <p>${PT.shiftClosedSuccessfully}</p>
                        <p><strong>${PT.expectedLabel}</strong> ${POS_CURRENCY} ${response.expected_cash.toLocaleString()}</p>
                        <p><strong>${PT.actualLabel}</strong> ${POS_CURRENCY} ${response.ending_cash.toLocaleString()}</p>
                        <p><strong>${PT.differenceLabel}</strong> ${POS_CURRENCY} ${response.cash_difference.toLocaleString()}</p>
                        <p><strong>${PT.totalSalesLabel}</strong> ${POS_CURRENCY} ${(response.total_sales || 0).toLocaleString()}</p>
                    `,
                    showCancelButton: true,
                    confirmButtonText: PT.viewZReport,
                    cancelButtonText: PT.close
                }).then((result) => {
                    if (result.isConfirmed) {
                        window.open('<?= getUrl('pos/zreport') ?>?shift_id=' + response.shift_id, '_blank');
                    }
                    location.reload();
                });
            } else {
                Swal.fire({
                    icon: 'error',
                    title: PT.error,
                    text: response.message
                });
                $(btn).prop('disabled', false).text(PT.endShift);
            }
        },
        error: function(xhr, status, error) {
            console.error('=== CLOSE SHIFT ERROR ===');
            console.error('Status:', status);
            console.error('Error:', error);
            console.error('Response:', xhr.responseText);

            Swal.fire({
                icon: 'error',
                title: PT.error,
                text: PT.failedToCloseShift + ' ' + error
            });
            $(btn).prop('disabled', false).text(PT.endShift);
        }
    });
}

function openCashDrawer() {
    // Phase 10 (pos_upgrade_plan.md §7) — a browser cannot send a raw hardware
    // "open drawer" command; that needs either a native print-bridge or
    // WebUSB (Chrome-only, HTTPS-only — unusable on a plain-HTTP LAN
    // deployment). This used to claim success and do nothing at all. Most
    // thermal receipt printers with a drawer wired to their kick port (RJ11)
    // open it automatically on every print job — which already happens for
    // free whenever a receipt prints — so this is now honest about that
    // instead of pretending to have opened anything itself.
    Swal.fire({
        icon: 'info',
        title: PT.cashDrawerTitle,
        html: PT.cashDrawerHtml1 + '<br><br>' + PT.cashDrawerHtml2,
    });
}

function openDiscountModal() {
    $('#discountPercentage').val(currentDiscountPercentage);
    $('#discountModal').modal('show');
}

function applyDiscount() {
    const val = parseFloat($('#discountPercentage').val()) || 0;
    if (val < 0 || val > 100) {
        Swal.fire(PT.error, PT.discountRange, 'error');
        return;
    }
    currentDiscountPercentage = val;
    calculateCartTotal();
    $('#discountModal').modal('hide');
    Swal.fire({
        icon: 'success',
        title: PT.discountApplied,
        text: PT.discountAppliedText.replace('%d', currentDiscountPercentage),
        timer: 1500,
        showConfirmButton: false
    });
}

function openSplitPaymentModal() {
    if (cart.length === 0) {
        Swal.fire(PT.emptyCartTitle, PT.addItemsFirst, 'warning');
        return;
    }
    const total = calculateCartTotal();
    $('#splitTotalDisplay').text(POS_CURRENCY + ' ' + total.toLocaleString());
    $('#splitRemaining').text(POS_CURRENCY + ' ' + total.toLocaleString());
    $('.split-amount').val(0);
    $('#splitPaymentModal').modal('show');
}

function calculateSplitRemaining() {
    const total = parseFloat($('#cartTotal').text().replace(POS_CURRENCY + ' ', '').replace(/,/g, '')) || 0;
    let paid = 0;
    $('.split-amount').each(function() {
        paid += parseFloat($(this).val()) || 0;
    });
    const remaining = total - paid;
    $('#splitRemaining').text(POS_CURRENCY + ' ' + remaining.toLocaleString());
    if (remaining < 0) {
        $('#splitRemaining').addClass('text-danger');
    } else {
        $('#splitRemaining').removeClass('text-danger');
    }
}

function processSplitPayment() {
    const total = parseFloat($('#cartTotal').text().replace(POS_CURRENCY + ' ', '').replace(/,/g, '')) || 0;
    let paid = 0;
    splitAmounts = {
        cash: parseFloat($('#splitCash').val()) || 0,
        mobile: parseFloat($('#splitMobile').val()) || 0,
        bank: parseFloat($('#splitBank').val()) || 0,
        card: parseFloat($('#splitCard').val()) || 0
    };
    
    Object.values(splitAmounts).forEach(v => paid += v);

    if (Math.abs(paid - total) > 0.1) {
        Swal.fire(PT.balanceMismatch, PT.splitMustEqualTotal.replace('%s', POS_CURRENCY + ' ' + total.toLocaleString()), 'error');
        return;
    }

    isSplitPayment = true;
    $('#splitPaymentModal').modal('hide');
    processPayment();
}

function openDiscountModal() {
    if (cart.length === 0) {
        Swal.fire({
            icon: 'warning',
            title: PT.emptyCartTitle,
            text: PT.addItemsBeforeDiscount,
            timer: 2000
        });
        return;
    }

    const container = $('#discountProductList');
    container.empty();

    // Configure Modal based on Setting
    const discountPresets = $('#discountPresets');
    const discountIcon = $('#discountIcon');

    if (posDiscountType === 'fixed') {
        $('#discountLabel').text(PT.discountAmountLabel.replace('%s', POS_CURRENCY));
        $('#discountSuffix').text(POS_CURRENCY);
        $('#discountValue').removeAttr('max');
        discountPresets.addClass('d-none');
        discountIcon.removeClass('bi-percent').addClass('bi-cash');
    } else {
        $('#discountLabel').text(PT.discountPercentageLabel);
        $('#discountSuffix').text('%');
        $('#discountValue').attr('max', '100');
        discountPresets.removeClass('d-none');
        discountIcon.removeClass('bi-cash').addClass('bi-percent');
    }

    // Create a "Select All" option
    container.append(`
        <div class="list-group-item bg-light">
            <div class="form-check">
                <input class="form-check-input" type="checkbox" id="selectAllDiscounts" onchange="toggleAllDiscounts(this)">
                <label class="form-check-label fw-bold" for="selectAllDiscounts">
                    ${PT.selectAllProducts}
                </label>
            </div>
        </div>
    `);

    cart.forEach((item, index) => {
        const isChecked = item.discount_percent > 0 ? 'checked' : '';
        
        let minPriceInfo = '';
        if (posDiscountType === 'percentage' && !POS_MIN_PRICE_OFF) {
             const priceDiff = item.price - item.min_selling_price;
             const maxDiscount = priceDiff > 0 ? Math.floor((priceDiff / item.price) * 100) : 0;
             minPriceInfo = `<small class="text-muted">
                            ${PT.minSellingPriceInfo.replace('%s', item.min_selling_price.toLocaleString()).replace('%s%%', maxDiscount + '%')}
                        </small>`;
        } else {
             // For fixed amount, show minimal info or nothing as requested ("flexible")
             minPriceInfo = `<small class="text-success"><i class="bi bi-unlock"></i> ${PT.flexibleAmount}</small>`;
        }
        
        container.append(`
            <div class="list-group-item">
                <div class="form-check">
                    <input class="form-check-input discount-item-check" type="checkbox" 
                           value="${index}" id="discount_item_${index}" ${isChecked}>
                    <label class="form-check-label w-100" for="discount_item_${index}">
                        <div class="d-flex justify-content-between align-items-center">
                            <span>${caseFormatJs(item.product_name)}</span>
                            <span class="badge bg-secondary">${item.price.toLocaleString()}</span>
                        </div>
                        ${minPriceInfo}
                    </label>
                </div>
            </div>
        `);
    });

    $('#discountValue').val(0);
    $('#discountModal').modal('show');
}

function toggleAllDiscounts(source) {
    $('.discount-item-check').prop('checked', source.checked);
}

function applyProductDiscount() {
    const value = parseFloat($('#discountValue').val()) || 0;
    
    if (value < 0) {
        Swal.fire({
            icon: 'error',
            title: PT.invalidDiscount,
            text: PT.discountCannotBeNegative
        });
        return;
    }

    if (posDiscountType === 'percentage' && value > 100) {
        Swal.fire({
            icon: 'error',
            title: PT.invalidDiscount,
            text: PT.percentageCannotExceed100
        });
        return;
    }

    const selectedIndices = [];
    $('.discount-item-check:checked').each(function() {
        selectedIndices.push(parseInt($(this).val()));
    });

    if (selectedIndices.length === 0) {
        Swal.fire({
            icon: 'warning',
            title: PT.noSelection,
            text: PT.selectAtLeastOneProduct
        });
        return;
    }

    let errorMessages = [];
    let updatedCount = 0;

    selectedIndices.forEach(index => {
        const item = cart[index];
        let newPrice = item.price;
        let percentage = 0;

        if (posDiscountType === 'fixed') {
             // Fixed Amount Logic
             newPrice = item.price - value;
             if (item.price > 0) {
                 percentage = ((item.price - newPrice) / item.price) * 100;
             }
        } else {
             // Percentage Logic
             newPrice = item.price * (1 - (value / 100));
             percentage = value;
        }
        
        // Validation: Check min selling price
        // Adjust epsilon for potential float issues
        // Validation
        let isValid = true;
        
        // Enforce Min Selling Price ONLY for Percentage Mode
        if (posDiscountType === 'percentage') {
            if (value > 0 && newPrice < (item.min_selling_price - 0.01)) {
                errorMessages.push(PT.priceBelowMinimum.replace('%s', caseFormatJs(item.product_name)).replace('%s', newPrice.toLocaleString()).replace('%s', item.min_selling_price.toLocaleString()));
                isValid = false;
            }
        }

        // Basic limit for fixed (can't be negative)
        if (newPrice < 0) {
             errorMessages.push(PT.resultingPriceNegative.replace('%s', caseFormatJs(item.product_name)));
             isValid = false;
        }

        if (isValid) {
            item.discount_type = posDiscountType;
            item.discount_value = value;
            item.discount_percent = parseFloat(percentage.toFixed(2));
            item.discounted_price = newPrice;
            updatedCount++;
        }
    });

    if (errorMessages.length > 0) {
        Swal.fire({
            icon: 'error',
            title: PT.priceValidationFailed,
            html: errorMessages.join('<br>') + '<br><br>' + PT.otherItemsUpdatedNote,
            confirmButtonText: PT.ok
        });
    } else {
        Swal.fire({
            icon: 'success',
            title: PT.discountApplied,
            text: PT.successfullyUpdatedItems.replace('%d', updatedCount),
            timer: 1500,
            showConfirmButton: false
        });
        $('#discountModal').modal('hide');
    }

    updateCartDisplay();
    saveCartToStorage();
}

function generateNewReceipt() {
    $.get('<?= buildUrl('/api/pos/generate_receipt_number.php') ?>', function(res) {
        if (res.success) {
            currentReceiptNumber = res.receipt_number;
        } else {
            // Fallback
            currentReceiptNumber = 'POS-' + Date.now().toString().slice(-10);
        }
        // In old-sale mode the number is given by the server on save, dated on the sale's day.
        $('#receiptNumber').text(oldSale ? OLD_SALE_T.receiptLater.replace('%s', oldSaleShortDate(oldSale.at)) : currentReceiptNumber);
    });
}

function updateCashBalanceUI() {
    if (!currentShiftId) return;
    
    $.ajax({
        url: '<?= buildUrl('/app/bms/pos/api/pos_controller.php') ?>',
        type: 'GET',
        data: { 
            action: 'get_cash_balance', 
            shift_id: currentShiftId 
        },
        dataType: 'json',
        success: function(response) {
            if (response.success) {
                $('.cash-balance-display').text(POS_CURRENCY + ' ' + response.data.balance);
            }
        },
        error: function(err) {
            console.error('Failed to update cash balance:', err);
        }
    });
}

// ── Barcode Scanner Interceptor ──────────────────────────────────────────────
// USB/Bluetooth barcode scanners behave as keyboards: they send all characters
// in a burst (< 80 ms total), then fire Enter. We distinguish this from normal
// human typing (> 100 ms per keystroke) using a timing buffer.
(function () {
    'use strict';

    let _scanBuffer = '';
    let _scanTimer  = null;
    const SCAN_MAX_MS = 80;

    // ── Audio feedback (Web Audio API — no library needed) ───────────────────
    function _beep(freq, durationMs, type) {
        try {
            const AudioCtx = window.AudioContext || window.webkitAudioContext;
            if (!AudioCtx) return;
            const ctx  = new AudioCtx();
            const osc  = ctx.createOscillator();
            const gain = ctx.createGain();
            osc.connect(gain);
            gain.connect(ctx.destination);
            osc.type            = type || 'square';
            osc.frequency.value = freq;
            gain.gain.setValueAtTime(0.25, ctx.currentTime);
            gain.gain.exponentialRampToValueAtTime(0.001, ctx.currentTime + durationMs / 1000);
            osc.start();
            osc.stop(ctx.currentTime + durationMs / 1000);
        } catch (e) { /* audio is non-critical */ }
    }
    function scanSuccess() { _beep(880,  80,  'square');   }
    function scanError()   { _beep(200, 300, 'sawtooth'); }

    // ── Visual feedback — flash the POS header bar ───────────────────────────
    function flashHeader(cssColour, ms) {
        const bar = document.getElementById('posHeaderBar');
        if (!bar) return;
        bar.style.transition       = 'background-color 0.08s';
        bar.style.backgroundColor  = cssColour;
        setTimeout(function () {
            bar.style.backgroundColor = '';
            setTimeout(function () { bar.style.transition = ''; }, 200);
        }, ms || 400);
    }

    // ── Non-blocking toast notification ─────────────────────────────────────
    function scanToast(html, isError) {
        const id = 'posScanToast_' + Date.now();
        const el = document.createElement('div');
        el.id = id;
        el.setAttribute('aria-live', 'assertive');
        el.style.cssText = [
            'position:fixed', 'top:70px', 'right:16px',
            'z-index:99999',  'min-width:240px', 'max-width:320px'
        ].join(';');
        el.innerHTML = '<div class="toast show border-0 shadow ' +
            (isError ? 'bg-danger' : 'bg-success') +
            ' text-white">' +
            '<div class="toast-body d-flex align-items-start gap-2" style="font-size:0.85rem">' +
            html + '</div></div>';
        document.body.appendChild(el);
        setTimeout(function () {
            if (document.getElementById(id)) el.remove();
        }, 3000);
    }

    // ── Add product to cart (scanner path — no modal, no click required) ─────
    function scanAddToCart(product) {
        // Phase 14 (pos_upgrade_plan.md §8) — same price-group resolution as
        // the click-to-cart path (addToCart()), so a scanned item respects
        // the active price group too.
        const price    = parseFloat(product.effective_price ?? product.selling_price) || 0;
        const existing = cart.find(function (item) {
            return item.product_id == product.product_id;
        });

        if (existing) {
            existing.quantity = posRoundQty(existing.quantity + 1);
        } else {
            cart.push({
                product_id:        product.product_id,
                product_name:      product.product_name,
                sku:               product.sku || '',
                unit:              product.unit || '',
                price:             price,
                quantity:          1,
                tax_rate:          saleVatRate,
                min_selling_price: posMinOf(product),
                discount_type:     'percentage',
                discount_value:    0,
                discount_percent:  0,
                discounted_price:  price
            });
        }

        updateCartDisplay();
        saveCartToStorage();

        const newQty = existing ? existing.quantity : 1;
        const fmtPrice = price.toLocaleString('en-US');
        scanToast(
            '<i class="bi bi-check-circle-fill me-1" style="margin-top:2px;flex-shrink:0"></i>' +
            '<span><strong>' + caseFormatJs(product.product_name) + '</strong><br>' +
            '<small>' + POS_CURRENCY + ' ' + fmtPrice + ' &mdash; ' + PT.cartQtyLabel + ' ' + newQty + '</small></span>',
            false
        );
    }

    // ── Core barcode lookup ──────────────────────────────────────────────────
    function handleBarcodeScanned(code) {
        if (!code || code.length < 3) return;
        if (posRestaurantOnlyShop()) return;   // a Restaurant shop sells from its Menu — no barcode scanning

        // Search allProducts first (full catalog, unaffected by category filter).
        // Fall back to products[] if allProducts hasn't been populated yet.
        var catalog = (allProducts && allProducts.length > 0) ? allProducts : products;

        if (!catalog || catalog.length === 0) {
            console.warn('[Scanner] Products not yet loaded — scan ignored:', code);
            return;
        }

        const needle = code.toLowerCase();
        const found  = catalog.find(function (p) {
            return (p.barcode && p.barcode.toLowerCase() === needle) ||
                   (p.sku     && p.sku.toLowerCase()     === needle);
        });

        const scanNotFound = function () {
            scanError();
            flashHeader('#dc3545', 600);
            scanToast(
                '<i class="bi bi-exclamation-triangle-fill me-1" style="margin-top:2px;flex-shrink:0"></i>' +
                '<span>' + PT.barcodeNotFound + '<br><small><code>' + code + '</code></small></span>',
                true
            );
            console.warn('[Scanner] Not found:', code);
        };

        if (found) {
            scanSuccess();
            flashHeader('#198754', 400);
            scanAddToCart(found);
            console.info('[Scanner] Found:', found.product_name, '— code:', code);
        } else if (posMenuModeOn()) {
            // Restaurant shop in Menu view: the code may belong to a shop product that is not on the
            // Menu — look past the Menu view before saying "not found". (Never runs on a retail shop.)
            $.getJSON('<?= buildUrl('/api/pos/simple_products.php') ?>', { search: code, warehouse_id: $('#posWarehouseId').val() }, function (r) {
                const hit = (r && r.success && r.data || []).find(function (p) {
                    return (p.barcode && p.barcode.toLowerCase() === needle) || (p.sku && p.sku.toLowerCase() === needle);
                });
                if (hit) { scanSuccess(); flashHeader('#198754', 400); scanAddToCart(hit); }
                else scanNotFound();
            }).fail(scanNotFound);
        } else {
            scanNotFound();
        }
    }

    // ── Focus management ─────────────────────────────────────────────────────
    // Keep the hidden input focused so some scanner configs that require a
    // focused field still work. Re-focus after clicking non-interactive areas.
    function reFocusHidden() {
        var h = document.getElementById('hiddenScanInput');
        if (h && document.activeElement !== h) h.focus({ preventScroll: true });
    }

    // Mobile/touch view only: focusing the hidden input made the on-screen
    // keyboard pop up after every product tap. inputmode="none" keeps the field
    // focusable for scanners but tells the device not to show its keyboard.
    // Desktop is left unchanged.
    function isMobilePosView() {
        return window.innerWidth < 992 ||
               (window.matchMedia && window.matchMedia('(pointer: coarse)').matches);
    }
    function applyScanInputMode() {
        var h = document.getElementById('hiddenScanInput');
        if (!h) return;
        if (isMobilePosView()) h.setAttribute('inputmode', 'none');
        else h.removeAttribute('inputmode');
    }
    applyScanInputMode();
    document.addEventListener('DOMContentLoaded', applyScanInputMode);
    window.addEventListener('resize', applyScanInputMode);

    // Show the "SCANNER READY" badge once DOM is ready
    document.addEventListener('DOMContentLoaded', function () {
        var badge = document.getElementById('scannerReadyBadge');
        if (badge) badge.style.display = '';
        reFocusHidden();
    });
    // If DOM is already ready (script runs after DOMContentLoaded)
    if (document.readyState !== 'loading') {
        setTimeout(function () {
            var badge = document.getElementById('scannerReadyBadge');
            if (badge) badge.style.display = '';
            reFocusHidden();
        }, 0);
    }

    // Inputs where scanner should NOT intercept (cashier is typing there)
    var INTERACTIVE_IDS = [
        'productSearch', 'amountTendered', 'openingCash', 'endingCash',
        'quickViewQty', 'modal_barcode', 'edit_barcode', 'customerSearch'
    ];

    document.addEventListener('keydown', function (e) {
        var active = document.activeElement;
        var tag    = active ? active.tagName : '';
        var id     = active ? (active.id || '') : '';

        // If focus is in a real user input (not the hidden scanner field), skip
        if ((tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT') &&
             id !== 'hiddenScanInput') {
            return;
        }

        // Skip modifier combos — scanners never produce those
        if (e.ctrlKey || e.altKey || e.metaKey) return;

        // F-key passthrough (handled by the existing shortcuts block above)
        if (e.key.length > 1 && e.key !== 'Enter') return;

        if (e.key === 'Enter') {
            clearTimeout(_scanTimer);
            var code = _scanBuffer.trim();
            _scanBuffer = '';
            if (code.length >= 3) {
                handleBarcodeScanned(code);
            }
            return;
        }

        if (e.key.length === 1) {
            _scanBuffer += e.key;
            clearTimeout(_scanTimer);
            // If Enter does not arrive within SCAN_MAX_MS the burst ended without
            // Enter — discard (shouldn't normally happen with a scanner).
            _scanTimer = setTimeout(function () { _scanBuffer = ''; }, SCAN_MAX_MS);
        }
    });

    // Re-focus hidden input when user clicks on non-interactive areas of the POS
    document.addEventListener('click', function (e) {
        var tag = e.target ? e.target.tagName : '';
        if (['INPUT', 'TEXTAREA', 'SELECT', 'BUTTON', 'A', 'LABEL'].indexOf(tag) === -1) {
            setTimeout(reFocusHidden, 150);
        }
    });

    // Also re-focus when a Bootstrap modal closes (the modal steals focus)
    document.addEventListener('hidden.bs.modal', function () {
        setTimeout(reFocusHidden, 200);
    });

    // Expose for CLI/browser testing
    window._posHandleScan    = handleBarcodeScanned;
    window._posScanAddToCart = scanAddToCart;
})();

// ── Mobile Cart FAB sync ─────────────────────────────────────────────────────
// Called at the end of updateCartDisplay() (after calculateCartTotal() so that
// #cartTotal already holds the formatted string we can copy directly).
// Shows the FAB when cart has items, hides it when empty. Rebuilds the compact
// item list inside the offcanvas and mirrors the total from #cartTotal so the
// two totals are always identical without duplicating the tax/loyalty logic.
function updateMobileCartFab() {
    const count = cart.length;
    if (count === 0) {
        $('#mobileCartFab').hide();
        // Last line removed from inside the open sheet: close it rather than leave a stale list.
        const sheet = document.getElementById('mobileCartOffcanvas');
        if (sheet && sheet.classList.contains('show')) bootstrap.Offcanvas.getOrCreateInstance(sheet).hide();
        return;
    }

    // Show FAB and sync badge counts
    $('#mobileCartFab').show();
    $('#mobileCartBadge, #mobileCartOffcanvasCount').text(count);

    // Build compact item rows for the offcanvas body
    let html = '';
    cart.forEach(function(item, index) {
        const lineTotal = (Math.round(item.discounted_price * item.quantity * 100) / 100)
            .toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2});
        const hasDiscount = item.discounted_price < item.price;
        const priceStr = hasDiscount
            ? '<span class="text-decoration-line-through text-muted me-1">' + item.price.toLocaleString() + '</span>'
              + '<span class="text-danger">' + item.discounted_price.toLocaleString() + '</span>'
            : item.discounted_price.toLocaleString();
        if (POS_SIMPLE_MODE) {
            // Same handlers as the desktop cart table; serial lines keep a read-only qty.
            const qtyCtl = item.serial_numbers
                ? '<span class="badge bg-secondary fs-6">' + posFmtQty(item.quantity) + '</span>'
                : '<button type="button" class="btn btn-outline-secondary pos-sheet-btn" onclick="updateCartQuantity(' + index + ', -1)" aria-label="-">&minus;</button>'
                  // Typeable qty. Goods sold by measure (kg, litre …) get a keypad with "." so 0.5 can
                  // be typed; the rest keep the plain number keypad. Empty/0 reverts — removing is the
                  // trash button's job.
                  + '<input type="number" class="form-control fw-bold text-center pos-sheet-qty" min="0" step="any"'
                  +   (posLineAllowsDecimal(item) ? ' inputmode="decimal"' : ' inputmode="numeric" pattern="[0-9]*"')
                  +   ' value="' + posRoundQty(item.quantity) + '" aria-label="' + PT.quantityLabel + '"'
                  +   ' onfocus="this.select()"'
                  +   ' onkeydown="if(event.key===\'Enter\'){event.preventDefault();this.blur();}"'
                  +   ' onchange="updateCartQuantityInput(' + index + ', this.value)">'
                  + '<button type="button" class="btn btn-outline-secondary pos-sheet-btn" onclick="updateCartQuantity(' + index + ', 1)" aria-label="+">+</button>';
            html += '<div class="py-2 border-bottom">'
                + '<div class="d-flex justify-content-between align-items-start">'
                +   '<div class="fw-semibold" style="min-width:0;flex:1;padding-right:8px;font-size:0.95rem;">' + safeOutput(caseFormatJs(item.product_name))
                +     (item.unit_label ? ' <span class="badge bg-light text-dark border">' + safeOutput(item.unit_label) + '</span>' : '')
                +     (!item.unit_label && posLineAllowsDecimal(item) ? ' <span class="badge bg-light text-dark border">' + safeOutput(item.price.toLocaleString() + ' / ' + item.unit) + '</span>' : '') + '</div>'
                +   '<div class="fw-bold text-end" style="white-space:nowrap;font-size:0.95rem;">' + POS_CURRENCY + ' ' + lineTotal + '</div>'
                + '</div>'
                + '<div class="d-flex justify-content-between align-items-center mt-1">'
                +   '<div class="text-muted" style="font-size:0.85rem;">' + priceStr + '</div>'
                +   '<div class="d-flex align-items-center gap-1">' + qtyCtl
                +     '<button type="button" class="btn btn-outline-danger pos-sheet-btn ms-2" onclick="removeFromCart(' + index + ')" aria-label="' + PT.remove + '"><i class="bi bi-trash"></i></button>'
                +   '</div>'
                + '</div>'
                + '</div>';
            return;
        }
        html += '<div class="d-flex justify-content-between align-items-center py-2 border-bottom">'
            + '<div style="min-width:0;flex:1;padding-right:10px;">'
            +   '<div class="fw-semibold text-truncate" style="font-size:0.82rem;">' + safeOutput(item.product_name) + '</div>'
            +   '<div class="text-muted" style="font-size:0.72rem;">' + priceStr + ' &times; ' + posFmtQty(item.quantity) + '</div>'
            + '</div>'
            + '<div class="fw-bold text-end" style="font-size:0.82rem;white-space:nowrap;">'
            +   POS_CURRENCY + ' ' + lineTotal
            + '</div>'
            + '</div>';
    });
    $('#mobileCartOffcanvasItems').html(html);

    // Mirror the total already computed by calculateCartTotal() — always in sync
    $('#mobileCartOffcanvasTotal').text($('#cartTotal').text());
}

// ── Simple Mode: the phone cart sheet carries the real payment controls ─────
// While the sheet is open, the VAT/total block, the customer/payment fields and
// the Pay/Split block are MOVED (not copied) into it, then put back on close —
// so every existing id, handler and validation keeps working unchanged.
const posSheet = { moved: [], open: false, pending: null };

function posSheetMoveIn() {
    if (!POS_SIMPLE_MODE || posSheet.moved.length || window.innerWidth >= 768) return;
    const extra = document.getElementById('mobileSheetExtra');
    const foot  = document.getElementById('mobileSheetFooterSlot');
    [['.pos-cart-summary', extra], ['.pos-pay-fields', extra], ['.pos-pay-actions', foot]].forEach(function (pair) {
        const el = document.querySelector('#pos-container ' + pair[0]);
        if (!el) return;
        const home = document.createComment('pos-sheet-home');
        el.parentNode.insertBefore(home, el);
        pair[1].appendChild(el);
        posSheet.moved.push({ el: el, home: home });
    });
    if (!posSheet.moved.length) return;
    $('#mobileSheetDefaultFooter').addClass('d-none');
    initCustomerSelect($('#mobileCartOffcanvas'));
}

function posSheetMoveOut() {
    if (!posSheet.moved.length) return;
    posSheet.moved.forEach(function (m) {
        m.home.parentNode.insertBefore(m.el, m.home);
        m.home.remove();
    });
    posSheet.moved = [];
    $('#mobileSheetDefaultFooter').removeClass('d-none');
    initCustomerSelect();
}

// Lift the cart button above the phone bottom menu instead of covering it.
function posPlaceCartFab() {
    const fab = document.getElementById('mobileCartFab');
    const nav = document.querySelector('.bms-bnav');
    if (!fab) return;
    const navOn = nav && window.getComputedStyle(nav).display !== 'none';
    fab.style.bottom = (navOn ? nav.offsetHeight + 14 : 24) + 'px';
}

$(function () {
    posPlaceCartFab();
    $(window).on('resize', posPlaceCartFab);

    const sheet = document.getElementById('mobileCartOffcanvas');
    if (!sheet || !POS_SIMPLE_MODE) return;
    sheet.addEventListener('show.bs.offcanvas', function () {
        posSheet.open = true;
        posSheetMoveIn();
        $('#mobileCartFab').css('visibility', 'hidden'); // it sat on top of the Pay button
    });
    sheet.addEventListener('hidden.bs.offcanvas', function () {
        posSheet.open = false;
        posSheetMoveOut();
        $('#mobileCartFab').css('visibility', '');
        // Replay a Pay/Split/Add-customer tap only now, with every control back in
        // the page. (jQuery's copy of this event fires before this native listener,
        // so replaying from a jQuery handler re-hit the still-moved button.)
        const pending = posSheet.pending;
        posSheet.pending = null;
        if (pending) pending.click();
    });

    // Pay, Split and Add-customer open a SweetAlert/modal. The sheet's focus trap
    // would block typing in those, so close the sheet first, then run the click.
    sheet.addEventListener('click', function (e) {
        const btn = e.target.closest('.pos-pay-actions button, #btnQuickAddCustomer');
        if (!btn || !posSheet.moved.length || !sheet.contains(btn)) return;
        e.preventDefault();
        e.stopPropagation();
        posSheet.pending = btn;
        bootstrap.Offcanvas.getOrCreateInstance(sheet).hide();
    }, true);
});

// ── Record Old Sale (Rekodi Mauzo ya Zamani) ─────────────────────────────────
// A small header button opens a pop-up (a bottom sheet on phones) to pick when
// the sale happened. While the mode is on the header shows a chip with that
// time, the cart is labelled as an old sale, and Pay saves it for that day after
// a confirmation. Server side: core/pos_old_sales.php and process_sale.php
// (old_sale + sold_at); the preview comes from api/pos/old_sale_context.php.
const OLD_SALE_T = {
    recordedFor: <?= json_encode(t('Recorded for %s.')) ?>,
    saved: <?= json_encode(t('Old sale saved')) ?>,
    noHold: <?= json_encode(t('Hold is not available while recording an old sale.')) ?>,
    receiptLater: <?= json_encode(t('Given on save, dated %s')) ?>,
    title: <?= json_encode(t('Old Sale Entry')) ?>,
    current: <?= json_encode(t('Current Sale')) ?>,
    note: <?= json_encode(t('Recording an old sale for %s.')) ?>,
    payBtn: <?= json_encode(t('SAVE OLD SALE')) ?>,
    checking: <?= json_encode(t('Checking…')) ?>,
    confirmTitle: <?= json_encode(t('Confirm old sale')) ?>,
    when: <?= json_encode(t('Sale date and time')) ?>,
    shift: <?= json_encode(t('Shift')) ?>,
    total: <?= json_encode(t('Total')) ?>,
    payment: <?= json_encode(t('Payment')) ?>,
    dated: <?= json_encode(t('Stock, books and bank are dated %s.')) ?>,
    similar: <?= json_encode(t('A sale with the same total is already recorded that day:')) ?>,
    similarHint: <?= json_encode(t('Continue only if this is a different sale.')) ?>,
    confirmBtn: <?= json_encode(t('Confirm and save')) ?>,
    back: <?= json_encode(t('Back')) ?>,
    exited: <?= json_encode(t("Back to today's sales")) ?>,
    offline: <?= json_encode(t('Recording an old sale needs an internet connection.')) ?>,
    weekdays: <?= json_encode([t('Sunday'), t('Monday'), t('Tuesday'), t('Wednesday'), t('Thursday'), t('Friday'), t('Saturday')]) ?>,
    sheetOff: <?= json_encode(t('Record Old Sale')) ?>,
    sheetOffHelp: <?= json_encode(t('A sale from an earlier day you forgot to enter')) ?>,
    sheetOn: <?= json_encode(t('Old sale: %s')) ?>,
    sheetOnHelp: <?= json_encode(t('Tap to change the date or time')) ?>,
    stripOn: <?= json_encode(t('Recording old sale: %s')) ?>,
    today: <?= json_encode(t('Today')) ?>,
    yesterday: <?= json_encode(t('Yesterday')) ?>,
    daysAgo: <?= json_encode(t('%d days ago')) ?>,
    maxDays: <?= (int)($old_sale_max_days ?? 30) ?>,
    methods: <?= json_encode($payment_methods + ['split' => t('Split Payment')]) ?>
};
const OLD_SALE_CONTEXT_URL = '<?= buildUrl('/api/pos/old_sale_context.php') ?>';
let oldSalePreviewTimer = null;
let oldSalePreviewSeq = 0;

function oldSalePad(n) { return (n < 10 ? '0' : '') + n; }
function oldSaleYmd(d) { return d.getFullYear() + '-' + oldSalePad(d.getMonth() + 1) + '-' + oldSalePad(d.getDate()); }
function oldSaleShortDate(at) {
    const p = String(at).split(/[ T]/), d = p[0].split('-');
    return d[2] + '/' + d[1] + ' · ' + (p[1] || '').slice(0, 5);
}
function oldSaleLongDate(at) {
    const p = String(at).split(/[ T]/), d = p[0].split('-').map(Number);
    const wd = OLD_SALE_T.weekdays[new Date(d[0], d[1] - 1, d[2]).getDay()];
    return wd + ' ' + oldSalePad(d[2]) + '/' + oldSalePad(d[1]) + '/' + d[0] + ', ' + (p[1] || '').slice(0, 5);
}
function oldSaleEsc(s) { return $('<div>').text(String(s)).html(); }
function oldSaleUuid() {
    if (window.crypto && typeof crypto.randomUUID === 'function') return crypto.randomUUID();
    return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, function (c) {
        const r = Math.random() * 16 | 0;
        return (c === 'x' ? r : (r & 0x3 | 0x8)).toString(16);
    });
}
function payButtonHtml() {
    return oldSale
        ? '<i class="bi bi-clock-history"></i> ' + oldSaleEsc(OLD_SALE_T.payBtn)
        : '<i class="bi bi-check-circle"></i> ' + PT.processPaymentBtn;
}

function toggleOldSalePopover() {
    const $pop = $('#oldSalePopover');
    if (!$pop.length) return;
    if (!$pop.hasClass('d-none')) { closeOldSalePopover(); return; }

    const yesterday = new Date(); yesterday.setDate(yesterday.getDate() - 1);
    $('#oldSaleDate').val(oldSale ? oldSale.at.slice(0, 10) : oldSaleYmd(yesterday));
    $('#oldSaleTime').val(oldSale ? oldSale.at.slice(11, 16) : '12:00');
    oldSaleRenderPicker();
    oldSaleShowPicker(false);
    $pop.removeClass('d-none');
    $('#oldSaleBtn, #oldSaleChip .pos-old-sale-chip-open').attr('aria-expanded', 'true');
    if (window.innerWidth < 768 && !$('.pos-old-sale-backdrop').length) {
        $('<div class="pos-old-sale-backdrop"></div>').appendTo('body').on('click', closeOldSalePopover);
    }
    refreshOldSalePreview();
    $('#oldSaleWhenBtn').trigger('focus');
}

function closeOldSalePopover() {
    $('#oldSalePopover').addClass('d-none');
    $('.pos-old-sale-backdrop').remove();
    $('#oldSaleBtn, #oldSaleChip .pos-old-sale-chip-open').attr('aria-expanded', 'false');
}

// Days back from today for a Y-m-d date (0 = today, 1 = yesterday).
function oldSaleDaysBack(ymd) {
    const p = String(ymd).split('-').map(Number), today = new Date();
    const a = new Date(p[0], p[1] - 1, p[2]), b = new Date(today.getFullYear(), today.getMonth(), today.getDate());
    return Math.round((b - a) / 86400000);
}
function oldSaleDayName(n) { return n === 0 ? OLD_SALE_T.today : n === 1 ? OLD_SALE_T.yesterday : OLD_SALE_T.daysAgo.replace('%d', n); }
function oldSaleDayDate(d) { return OLD_SALE_T.weekdays[d.getDay()] + ' ' + oldSalePad(d.getDate()) + '/' + oldSalePad(d.getMonth() + 1); }

// The "When" field text plus the day list (today back to maxDays days ago,
// as the server allows) and the time list (every 30 minutes; a saved
// off-grid time is added to the list).
function oldSaleRenderPicker() {
    const date = $('#oldSaleDate').val(), time = $('#oldSaleTime').val();
    let days = '';
    for (let n = 0; n <= OLD_SALE_T.maxDays; n++) {
        const d = new Date(); d.setDate(d.getDate() - n);
        const ymd = oldSaleYmd(d);
        days += '<li><button type="button" data-date="' + ymd + '" class="' + (ymd === date ? 'active' : '') + '">' +
            oldSaleEsc(oldSaleDayName(n)) + '<small>' + oldSaleEsc(oldSaleDayDate(d)) + '</small></button></li>';
    }
    const slots = [];
    for (let h = 0; h < 24; h++) { slots.push(oldSalePad(h) + ':00', oldSalePad(h) + ':30'); }
    if (time && slots.indexOf(time) < 0) { slots.push(time); slots.sort(); }
    const times = slots.map(function (t) {
        return '<li><button type="button" data-time="' + t + '" class="' + (t === time ? 'active' : '') + '">' + t + '</button></li>';
    }).join('');
    $('#oldSaleDayList').html(days);
    $('#oldSaleTimeList').html(times);

    const n = date ? oldSaleDaysBack(date) : 0;
    const p = String(date).split('-').map(Number);
    $('#oldSaleWhenText').text(date && time
        ? oldSaleDayName(n) + ', ' + oldSaleDayDate(new Date(p[0], p[1] - 1, p[2])) + ' · ' + time : '');
}

function oldSaleShowPicker(show) {
    $('#oldSalePicker').toggleClass('d-none', !show);
    $('#oldSaleWhenBtn').attr('aria-expanded', show ? 'true' : 'false');
    if (!show) return;
    // Bring the chosen day and time into view.
    $('#oldSalePicker ul').each(function () {
        const on = $(this).find('button.active').get(0);
        if (on) this.scrollTop = on.parentNode.offsetTop - this.clientHeight / 2 + on.offsetHeight / 2;
    });
}

function toggleOldSalePicker() { oldSaleShowPicker($('#oldSalePicker').hasClass('d-none')); }

function refreshOldSalePreview() {
    clearTimeout(oldSalePreviewTimer);
    const date = $('#oldSaleDate').val(), time = $('#oldSaleTime').val();
    const $out = $('#oldSalePreview'), $go = $('#oldSaleStartBtn');
    $go.prop('disabled', true);
    if (!date || !time) { $out.text(''); return; }
    $out.removeClass('text-danger text-primary').addClass('text-muted').text(OLD_SALE_T.checking);
    const seq = ++oldSalePreviewSeq;
    oldSalePreviewTimer = setTimeout(function () {
        $.getJSON(OLD_SALE_CONTEXT_URL, { sold_at: date + ' ' + time, warehouse_id: $('#posWarehouseId').val() || '' })
            .done(function (res) {
                if (seq !== oldSalePreviewSeq) return;   // a newer choice is already being checked
                if (!res.success || res.error) {
                    $out.removeClass('text-muted text-primary').addClass('text-danger').text(res.error || res.message || PT.serverError);
                    return;
                }
                $out.removeClass('text-muted text-danger').addClass('text-primary').text(res.shift.label);
                $go.data('label', res.shift.label).prop('disabled', false);
            })
            .fail(function (xhr) {
                if (seq !== oldSalePreviewSeq) return;
                let msg = PT.serverError;
                try { msg = JSON.parse(xhr.responseText).message || msg; } catch (e) {}
                $out.removeClass('text-muted text-primary').addClass('text-danger').text(msg);
            });
    }, 250);
}

function startOldSaleMode() {
    const date = $('#oldSaleDate').val(), time = $('#oldSaleTime').val();
    if (!date || !time) return;
    oldSale = { at: date + ' ' + time, label: $('#oldSaleStartBtn').data('label') || '' };
    closeOldSalePopover();
    applyOldSaleUi();
    Swal.fire({ toast: true, position: 'top-end', icon: 'info', timer: 2600, showConfirmButton: false,
                title: OLD_SALE_T.note.replace('%s', oldSaleLongDate(oldSale.at)) });
}

function exitOldSaleMode() {
    oldSale = null;
    closeOldSalePopover();
    applyOldSaleUi();
    Swal.fire({ toast: true, position: 'top-end', icon: 'success', timer: 2000, showConfirmButton: false, title: OLD_SALE_T.exited });
}

function applyOldSaleUi() {
    const on = !!oldSale;
    $('#oldSaleBtn').toggleClass('d-none', on);
    $('#oldSaleChip').toggleClass('d-none', !on);
    // Phones' Actions sheet: the old-sale row shows the chosen time, plus a way out.
    $('#posActOldSale').toggleClass('pos-act-on', on);
    $('#posActOldSaleTitle').text(on ? OLD_SALE_T.sheetOn.replace('%s', oldSaleLongDate(oldSale.at)) : OLD_SALE_T.sheetOff);
    $('#posActOldSaleHelp').text(on ? OLD_SALE_T.sheetOnHelp : OLD_SALE_T.sheetOffHelp);
    $('#posActOldSaleExit').toggleClass('d-none', !on);
    $('#posOldSaleStrip').toggleClass('d-none', !on);
    $('#posOldSaleStripText').text(on ? OLD_SALE_T.stripOn.replace('%s', oldSaleLongDate(oldSale.at)) : '');
    $('#oldSaleChipText').text(on ? oldSaleShortDate(oldSale.at) : '');
    $('#cartHeaderTop').parent().toggleClass('pos-old-sale-head', on);
    $('#cartTitleText, #mobileCartTitleText').text(on ? OLD_SALE_T.title : OLD_SALE_T.current);
    $('#cartTitleIcon').attr('class', on ? 'bi bi-clock-history' : 'bi bi-cart3');
    $('#oldSaleCartNote').toggleClass('d-none', !on)
        .text(on ? OLD_SALE_T.note.replace('%s', oldSaleLongDate(oldSale.at)) + (oldSale.label ? ' ' + oldSale.label : '') : '');
    $('#receiptNumber').text(on ? OLD_SALE_T.receiptLater.replace('%s', oldSaleShortDate(oldSale.at)) : currentReceiptNumber);
    const $pay = $('#processPaymentBtn');
    if (!$pay.prop('disabled')) $pay.html(payButtonHtml());
    $('#mobilePayBtn').html(on
        ? '<i class="bi bi-clock-history me-1"></i>' + oldSaleEsc(OLD_SALE_T.payBtn)
        : '<i class="bi bi-check-circle me-1"></i>' + PT.processPaymentBtn);
}

// Shows what will be saved, and warns about a likely double entry, before the
// sale is sent. proceed() is only called when the cashier confirms.
function confirmOldSale(paymentData, proceed) {
    if (navigator.onLine === false) {
        Swal.fire({ icon: 'error', title: PT.error, text: OLD_SALE_T.offline });
        return;
    }
    $.getJSON(OLD_SALE_CONTEXT_URL, { sold_at: oldSale.at, warehouse_id: paymentData.warehouse_id || '', total: paymentData.total })
        .done(function (res) {
            if (!res.success || res.error) {
                Swal.fire({ icon: 'error', title: PT.error, text: res.error || res.message || PT.serverError });
                return;
            }
            const money = POS_CURRENCY + ' ' + Number(paymentData.total).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
            const method = OLD_SALE_T.methods[paymentData.payment_method] || paymentData.payment_method;
            const row = function (k, v) {
                return '<tr><th class="text-muted fw-normal pe-3 py-1 align-top">' + oldSaleEsc(k) + '</th><td class="py-1">' + v + '</td></tr>';
            };
            let html = '<table class="table table-sm mb-2 text-start small"><tbody>' +
                row(OLD_SALE_T.when, oldSaleEsc(oldSaleLongDate(oldSale.at))) +
                row(OLD_SALE_T.shift, oldSaleEsc(res.shift.label)) +
                row(OLD_SALE_T.total, '<strong>' + oldSaleEsc(money) + '</strong>') +
                row(OLD_SALE_T.payment, oldSaleEsc(method)) +
                '</tbody></table>' +
                '<div class="small text-muted text-start">' + oldSaleEsc(OLD_SALE_T.dated.replace('%s', oldSale.at.slice(8, 10) + '/' + oldSale.at.slice(5, 7) + '/' + oldSale.at.slice(0, 4))) + '</div>';
            if (res.similar && res.similar.length) {
                html += '<div class="alert alert-warning small text-start mt-2 mb-0">' + oldSaleEsc(OLD_SALE_T.similar) + '<ul class="mb-1 mt-1">' +
                    res.similar.map(function (s) { return '<li>' + oldSaleEsc(s.receipt_number + ' · ' + s.time) + '</li>'; }).join('') +
                    '</ul>' + oldSaleEsc(OLD_SALE_T.similarHint) + '</div>';
            }
            Swal.fire({
                icon: 'question', title: OLD_SALE_T.confirmTitle, html: html,
                showCancelButton: true, confirmButtonText: OLD_SALE_T.confirmBtn, cancelButtonText: OLD_SALE_T.back,
                confirmButtonColor: '#0d6efd', focusCancel: !!(res.similar && res.similar.length)
            }).then(function (r) { if (r.isConfirmed) proceed(); });
        })
        .fail(function (xhr) {
            let msg = PT.serverError;
            try { msg = JSON.parse(xhr.responseText).message || msg; } catch (e) {}
            Swal.fire({ icon: 'error', title: PT.error, text: msg });
        });
}

// Phones: a row in the Actions sheet runs the same function as the desktop
// button, once the sheet has finished closing (so its backdrop and focus
// handling never clash with the next pop-up or dialog).
function posAction(fn) {
    const el = document.getElementById('posActionsSheet');
    const sheet = el && window.bootstrap ? bootstrap.Offcanvas.getInstance(el) : null;
    if (!sheet || !el.classList.contains('show')) { fn(); return; }
    el.addEventListener('hidden.bs.offcanvas', function () { fn(); }, { once: true });
    sheet.hide();
}
// The floating cart button sits above Bootstrap panels; hide it while the sheet is open.
$(function () {
    $('#posActionsSheet')
        .on('show.bs.offcanvas', function () { document.body.classList.add('pos-actions-open'); })
        .on('hidden.bs.offcanvas', function () { document.body.classList.remove('pos-actions-open'); });
});

$(function () {
    if (!$('#oldSaleWrap').length) return;
    $('#oldSaleDayList').on('click', 'button', function () {
        $('#oldSaleDate').val($(this).data('date'));
        oldSaleRenderPicker();
        refreshOldSalePreview();
    });
    $('#oldSaleTimeList').on('click', 'button', function () {
        $('#oldSaleTime').val($(this).data('time'));
        oldSaleRenderPicker();
        oldSaleShowPicker(false);
        refreshOldSalePreview();
    });
    // Close the pop-up on a click outside it, or with Escape.
    $(document).on('mousedown', function (e) {
        if (!$('#oldSalePopover').hasClass('d-none') && !$(e.target).closest('#oldSaleWrap').length && !$(e.target).hasClass('pos-old-sale-backdrop')) {
            closeOldSalePopover();
        }
    });
    $(document).on('keydown', function (e) {
        if (e.key === 'Escape' && !$('#oldSalePopover').hasClass('d-none')) closeOldSalePopover();
    });
});
</script>
