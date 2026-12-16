<?php
// File: includes/project_view/pv_js_config_1.php
// Values from PHP that the project details page scripts
// assets/js/project_view/pv_js_01 to 11.js need. The scripts are plain static
// files so the browser can keep them between visits; anything that differs per
// user, project or language is printed here instead and read as PV_CFG.name
// (or PV_T["text"] for a translated label). Each value is printed inside the
// same kind of quotes it used to have inside the script, so the browser reads
// exactly the same text as before. Included by app/bms/operations/project_view.php
// right before those scripts; keep it in that spot so the PHP variables match.
?>
<script>
window.PV_CFG = window.PV_CFG || {};
window.PV_T = window.PV_T || {};
PV_CFG.canTransferStock = <?php require_once ROOT_DIR . '/core/warehouse_scope.php'; echo transferStockAvailable($pdo) ? 'true' : 'false'; ?>;
PV_T["View"] = <?= tj('View') ?>;
PV_T["Download"] = <?= tj('Download') ?>;
PV_T["Edit"] = <?= tj('Edit') ?>;
PV_T["Comments & Access"] = <?= tj('Comments & Access') ?>;
PV_T["Delete"] = <?= tj('Delete') ?>;
PV_T["View Details"] = <?= tj('View Details') ?>;
PV_T["Edit Order"] = <?= tj('Edit Order') ?>;
PV_T["Change Status"] = <?= tj('Change Status') ?>;
PV_T["Approve Order"] = <?= tj('Approve Order') ?>;
PV_T["Create Invoice"] = <?= tj('Create Invoice') ?>;
PV_T["Cancel Order"] = <?= tj('Cancel Order') ?>;
PV_T["View/Download Attachment"] = <?= tj('View/Download Attachment') ?>;
PV_T["Mark Reviewed"] = <?= tj('Mark Reviewed') ?>;
PV_T["Approve"] = <?= tj('Approve') ?>;
PV_T["Record Payment"] = <?= tj('Record Payment') ?>;
PV_T["Mark as Reviewed"] = <?= tj('Mark as Reviewed') ?>;
PV_T["Cancel Voucher"] = <?= tj('Cancel Voucher') ?>;
PV_T["Print Voucher"] = <?= tj('Print Voucher') ?>;
PV_T["Print Order"] = <?= tj('Print Order') ?>;
PV_T["Submit for Review"] = <?= tj('Submit for Review') ?>;
PV_T["View / Print"] = <?= tj('View / Print') ?>;
PV_T["Move to Pending"] = <?= tj('Move to Pending') ?>;
PV_T["Edit GRN"] = <?= tj('Edit GRN') ?>;
PV_T["Print GRN"] = <?= tj('Print GRN') ?>;
PV_T["Print"] = <?= tj('Print') ?>;
PV_T["Create Purchase Order"] = <?= tj('Create Purchase Order') ?>;
PV_T["Review"] = <?= tj('Review') ?>;
PV_T["Edit Detail"] = <?= tj('Edit Detail') ?>;
PV_T["Pay"] = <?= tj('Pay') ?>;
PV_T["Reject"] = <?= tj('Reject') ?>;
PV_T["Edit Warehouse"] = <?= tj('Edit Warehouse') ?>;
PV_T["Manage Locations"] = <?= tj('Manage Locations') ?>;
PV_T["Transfer Stock"] = <?= tj('Transfer Stock') ?>;
PV_T["Edit Invoice"] = <?= tj('Edit Invoice') ?>;
PV_T["Print Invoice"] = <?= tj('Print Invoice') ?>;
PV_T["Add Sub-Milestone"] = <?= tj('Add Sub-Milestone') ?>;
PV_T["Edit Supplier"] = <?= tj('Edit Supplier') ?>;
PV_T["View Orders"] = <?= tj('View Orders') ?>;
PV_T["New Order"] = <?= tj('New Order') ?>;
PV_T["Deactivate"] = <?= tj('Deactivate') ?>;
PV_T["Activate"] = <?= tj('Activate') ?>;
PV_T["Suspend"] = <?= tj('Suspend') ?>;
PV_T["Blacklist"] = <?= tj('Blacklist') ?>;
PV_T["Remove Project Link"] = <?= tj('Remove Project Link') ?>;
PV_T["Delete Supplier"] = <?= tj('Delete Supplier') ?>;
PV_T["Payroll"] = <?= tj('Payroll') ?>;
PV_T["Remove from Project"] = <?= tj('Remove from Project') ?>;
PV_T["Inactivate Staff"] = <?= tj('Inactivate Staff') ?>;
PV_T["Unlock for Editing"] = <?= tj('Unlock for Editing') ?>;
PV_T["Add Sub-task"] = <?= tj('Add Sub-task') ?>;
PV_T["Delete Phase"] = <?= tj('Delete Phase') ?>;
PV_T["Editing Mode Active"] = <?= tj('Editing Mode Active') ?>;
PV_T["Main Phases"] = <?= tj('Main Phases') ?>;
PV_T["Full Details"] = <?= tj('Full Details') ?>;
PV_T["Export PDF"] = <?= tj('Export PDF') ?>;
PV_T["Print Schedule"] = <?= tj('Print Schedule') ?>;
PV_CFG.projectId = <?= $project_id ?>;
PV_CFG.scId = <?= $sc_id ?>;
PV_CFG.scMode = <?= $sc_mode ? 'true' : 'false' ?>;
PV_CFG.supplierMode = <?= $supplier_mode ? 'true' : 'false' ?>;
PV_CFG.viewSupplierId = <?= $view_supplier_id ?>;
PV_CFG.userFullName = "<?= ucwords(($_SESSION['first_name'] ?? '') . ' ' . ($_SESSION['last_name'] ?? '')) ?>";
PV_CFG.userRole = "<?= ucwords($_SESSION['user_role'] ?? 'Staff') ?>";
PV_CFG.companyNameHtml = "<?= htmlspecialchars($company_name) ?>";
PV_CFG.companyLogoHtml = "<?= htmlspecialchars($company_logo) ?>";
PV_CFG.urlProjects = '<?= getUrl("projects") ?>';
PV_CFG.urlApiOperationsDeleteProjectDoc = '<?= getUrl("api/operations/delete_project_doc") ?>';
PV_CFG.apiOperationsGetProjectInventory = '<?= buildUrl('api/operations/get_project_inventory.php') ?>';
PV_CFG.currencyHtml = '<?= htmlspecialchars(bmsCompanyCurrency()) ?>';
PV_CFG.currencyHtml_tpl = `<?= htmlspecialchars(bmsCompanyCurrency()) ?>`;
PV_CFG.apiReceivedInvoices = '<?= buildUrl('api/received_invoices.php') ?>';
PV_CFG.urlReceivedInvoicesView = '<?= getUrl('received_invoices_view') ?>';
PV_CFG.urlReceivedInvoices = '<?= getUrl('received_invoices') ?>';
PV_CFG.csrfToken = '<?= csrf_token() ?>';
PV_CFG.riCanEdit = <?= json_encode($ri_can_edit) ?>;
PV_CFG.riCanDelete = <?= json_encode($ri_can_delete) ?>;
PV_CFG.riCanReview = <?= json_encode($ri_can_review) ?>;
PV_CFG.riCanApprove = <?= json_encode($ri_can_approve) ?>;
PV_CFG.projectId_tpl = `<?= $project_id ?>`;
PV_CFG.urlDnCreate = '<?= getUrl('dn_create') ?>';
PV_CFG.urlDoView = `<?= getUrl('do_view') ?>`;
PV_CFG.urlDnView = `<?= getUrl('dn_view') ?>`;
PV_CFG.urlDnCreate_tpl = `<?= getUrl('dn_create') ?>`;
PV_CFG.urlApiDeleteDn = '<?= getUrl("api/delete_dn") ?>';
PV_CFG.urlDebitNoteCreate = '<?= getUrl('debit_note_create') ?>';
PV_CFG.apiPurchaseDeleteDebitNote = '<?= buildUrl('api/purchase/delete_debit_note.php') ?>';
PV_CFG.urlRfqCreate = '<?= getUrl('rfq_create') ?>';
PV_CFG.projectId_sq = '<?= $project_id ?>';
PV_CFG.urlPurchaseOrderCreate = `<?= getUrl('purchase_order_create') ?>`;
PV_CFG.urlRfqView = `<?= getUrl('rfq_view') ?>`;
PV_CFG.urlRfqCreate_tpl = `<?= getUrl('rfq_create') ?>`;
PV_CFG.urlPrintRfq = '<?= getUrl('print_rfq') ?>';
PV_CFG.apiApproveRfq = '<?= buildUrl('api/approve_rfq') ?>';
PV_CFG.apiDeleteRfq = '<?= buildUrl('api/delete_rfq') ?>';
PV_CFG.urlExpensesDetails = `<?= getUrl('expenses/details') ?>`;
PV_CFG.urlBudgetDetails = '<?= getUrl('budget/details') ?>';
PV_CFG.urlApiGetAdjustment = '<?= getUrl("api/get_adjustment") ?>';
PV_CFG.urlStockAdjustments = `<?= getUrl('stock_adjustments') ?>`;
PV_CFG.urlInvoiceCreate = `<?= getUrl('invoice_create') ?>`;
PV_CFG.urlSalesOrderCreate = `<?= getUrl('sales_order_create') ?>`;
PV_CFG.urlApiOperationsGetReturnSuppliers = '<?= getUrl('api/operations/get_return_suppliers') ?>';
PV_CFG.urlApiOperationsGetReturnGrns = '<?= getUrl('api/operations/get_return_grns') ?>';
PV_CFG.urlApiOperationsGetGrnItems = '<?= getUrl('api/operations/get_grn_items') ?>';
PV_CFG.urlApiOperationsSaveGoodsReturn = '<?= getUrl('api/operations/save_goods_return') ?>';
PV_CFG.urlProjectFinancialReport = '<?= getUrl("project-financial-report") ?>';
PV_CFG.urlApiGetNipMaterialsFormData = '<?= getUrl('api/get_nip_materials_form_data') ?>';
PV_CFG.currencySymbolHtml = '<?= htmlspecialchars(bmsCurrencySymbol()) ?>';
PV_CFG.baseUrl = '<?= rtrim(getUrl(''), '/') ?>';
PV_CFG.companyNameSlashed = '<?= addslashes($company_name) ?>';
PV_CFG.companyLogoUrlSlashed = '<?= !empty($company_logo) ? addslashes(getUrl($company_logo)) : '' ?>';
PV_CFG.userFullNameSlashed = '<?= addslashes(trim(($_SESSION['first_name'] ?? '') . ' ' . ($_SESSION['last_name'] ?? ''))) ?>';
PV_CFG.userRoleSlashed = '<?= addslashes(ucwords($_SESSION['user_role'] ?? 'Staff')) ?>';
PV_CFG.projNipProducts = <?= json_encode(array_values($proj_nip_products)) ?>;
PV_CFG.urlViewMaterialList = '<?= getUrl('view_material_list') ?>';
PV_CFG.projectNameHtml = '<?= htmlspecialchars($project_name ?? '') ?>';
PV_CFG.currentYear = '<?= date('Y') ?>';
PV_CFG.urlApiGetNipComponents = '<?= getUrl('api/get_nip_components') ?>';
PV_CFG.urlApiUpdateNipStatus = '<?= getUrl('api/update_nip_status') ?>';
PV_CFG.urlApiUpdateNipProduct = '<?= getUrl('api/update_nip_product') ?>';
PV_CFG.subContractorsList = <?= json_encode(array_map(fn($s) => ['id' => $s['supplier_id'], 'name' => $s['supplier_name']], $sub_contractors)) ?>;
PV_CFG.suppliersList = <?= json_encode(array_map(fn($s) => ['id' => $s['supplier_id'], 'name' => $s['supplier_name']], $all_suppliers)) ?>;
PV_CFG.staffList = <?= json_encode(array_map(fn($e) => ['id' => $e['employee_id'], 'name' => trim($e['first_name'] . ' ' . $e['last_name'])], $all_employees)) ?>;
PV_CFG.apiAccountUpdateExpense = '<?= buildUrl('api/account/update_expense.php') ?>';
PV_CFG.urlPaymentVoucherPrint = '<?= getUrl('payment_voucher_print') ?>';
PV_CFG.apiAccountGetVoucherPayments = '<?= buildUrl('api/account/get_voucher_payments.php') ?>';
PV_CFG.urlPrintPurchaseOrder = '<?= getUrl("print-purchase-order") ?>';
PV_CFG.urlAppBmsOperationsProjectProgressReport = '<?= getUrl("app/bms/operations/project_progress_report.php") ?>';
PV_CFG.urlProjectBudgetReport = '<?= getUrl("project-budget-report") ?>';
PV_CFG.currencyUnitWordHtml = '<?= htmlspecialchars(bmsCurrencyUnitWord()) ?>';
PV_CFG.companyLogoUrl = "<?= !empty($company_logo) ? getUrl($company_logo) : '' ?>";
PV_CFG.companyNameUpper = "<?= strtoupper($company_name) ?>";
PV_CFG.contractNoUpper = "<?= strtoupper($contract_no) ?>";
PV_CFG.urlSuppliers = `<?= getUrl('suppliers') ?>`;
PV_CFG.urlEmployees = `<?= getUrl('employees') ?>`;
PV_CFG.companyNameHtml_tpl = `<?= htmlspecialchars($company_name) ?>`;
PV_CFG.contractNoHtml = `<?= htmlspecialchars($contract_no) ?>`;
PV_CFG.projectNameHtml_tpl = `<?= htmlspecialchars($project_name) ?>`;
PV_CFG.taxRates = [
<?php foreach ($tax_rates as $t): ?>
    {id:'<?= $t['rate_id'] ?>', rate:'<?= $t['rate_percentage'] ?>', text:'<?= htmlspecialchars($t['rate_name']) ?> (<?= $t['rate_percentage'] ?>%)'},
<?php endforeach; ?>
];
PV_CFG.printLogoBlock = `                    <?php if(!empty($company_logo)): ?>
                    <div style="margin-bottom: 10px;">
                        <img src="<?= getUrl($company_logo) ?>" alt="Logo" style="max-height: 80px; width: auto;">
                    </div>
                    <?php endif; ?>
`;
</script>
