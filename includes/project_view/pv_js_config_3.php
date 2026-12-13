<?php
// File: includes/project_view/pv_js_config_3.php
// Values from PHP that the project details page scripts
// assets/js/project_view/pv_js_13 to 16.js need. The scripts are plain static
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
PV_T["View Details"] = <?= tj('View Details') ?>;
PV_T["Edit"] = <?= tj('Edit') ?>;
PV_T["Delete"] = <?= tj('Delete') ?>;
PV_T["Activate"] = <?= tj('Activate') ?>;
PV_T["Suspend"] = <?= tj('Suspend') ?>;
PV_T["Blacklist"] = <?= tj('Blacklist') ?>;
PV_T["View Orders"] = <?= tj('View Orders') ?>;
PV_T["View Payments"] = <?= tj('View Payments') ?>;
PV_T["Remove from Project"] = <?= tj('Remove from Project') ?>;
PV_T["Mark Reviewed"] = <?= tj('Mark Reviewed') ?>;
PV_T["Approve"] = <?= tj('Approve') ?>;
PV_T["Review"] = <?= tj('Review') ?>;
PV_T["Create Invoice"] = <?= tj('Create Invoice') ?>;
PV_T["View History"] = <?= tj('View History') ?>;
PV_T["View"] = <?= tj('View') ?>;
PV_T["Reject"] = <?= tj('Reject') ?>;
PV_T["View Payslip"] = <?= tj('View Payslip') ?>;
PV_CFG.baseUrl = '<?= rtrim(getUrl(''), '/') ?>';
PV_CFG.projWarehouses = <?= json_encode($proj_warehouses) ?>;
PV_CFG.projectId_sq = '<?= $project_id ?>';
PV_CFG.currencyHtml_tpl = `<?= htmlspecialchars(bmsCompanyCurrency()) ?>`;
PV_CFG.projectId_tpl = `<?= $project_id ?>`;
PV_CFG.projectId = <?= $project_id ?>;
PV_CFG.urlSubContractorsView = `<?= getUrl('sub_contractors/view') ?>`;
PV_CFG.urlSubContractors = `<?= getUrl('sub_contractors') ?>`;
PV_CFG.projectNameJson = <?= json_encode($project_name) ?>;
PV_CFG.contractNoJson = <?= json_encode($contract_no ?? '') ?>;
PV_CFG.printedByJson = <?= json_encode(trim(($_SESSION['first_name'] ?? '') . ' ' . ($_SESSION['last_name'] ?? '')) . ' — ' . ucwords($_SESSION['user_role'] ?? 'Staff')) ?>;
PV_CFG.currencyHtml = '<?= htmlspecialchars(bmsCompanyCurrency()) ?>';
PV_CFG.apiSuppliersGetProjectPayments = '<?= buildUrl('api/suppliers/get_project_payments.php') ?>';
PV_CFG.apiSuppliersGetProjectPayment = '<?= buildUrl('api/suppliers/get_project_payment.php') ?>';
PV_CFG.apiSuppliersUpdateProjectPayment = '<?= buildUrl('api/suppliers/update_project_payment.php') ?>';
PV_CFG.csrfToken = '<?= csrf_token() ?>';
PV_CFG.apiSuppliersDeleteProjectPayment = '<?= buildUrl('api/suppliers/delete_project_payment.php') ?>';
PV_CFG.apiSuppliersChangePaymentStatus = '<?= buildUrl('api/suppliers/change_payment_status.php') ?>';
PV_CFG.apiSuppliersAddProjectPayment = '<?= buildUrl('api/suppliers/add_project_payment.php') ?>';
PV_CFG.isAdmin = <?= isAdmin() ? 'true' : 'false' ?>;
PV_CFG.currencySymbolHtml_tpl = `<?= htmlspecialchars(bmsCurrencySymbol()) ?>`;
</script>
