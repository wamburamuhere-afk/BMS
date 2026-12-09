<?php
/**
 * Pages fixed for the phone view (mobile_view_plan.md), used by
 * tests/test_mobile_view_cli.php.
 * file => [ [needle inside the <table …> tag (id or a unique attribute), phone class], … ]
 */
return [
    // Phase S (owner-approved Smart POS changes, plan §S.2)
    'app/bms/pos/zreport.php'                         => [['zr-stack', 'zr-stack']],
    'app/constant/settings/pos_config_settings.php'   => [['id="registersTable"', 'bms-cards-mobile']],
    // Phase 1 (plan §2)
    'app/constant/accounts/edit_journal.php'          => [['id="debitTable"', 'bms-stack-mobile'], ['id="creditTable"', 'bms-stack-mobile']],
    'app/bms/operations/project_financial_report.php' => [['table-striped', 'bms-cards-mobile']],
    // Phase 2 (plan §3): item-line forms
    'app/bms/invoice/invoice_create.php' => [['id="itemsTable"', 'bms-stack-mobile']],
    'app/bms/invoice/invoice_edit.php' => [['id="itemsTable"', 'bms-stack-mobile']],
    'app/bms/sales/sales_order_create.php' => [['id="itemsTable"', 'bms-stack-mobile']],
    'app/bms/sales/sales_order_edit.php' => [['id="itemsTable"', 'bms-stack-mobile']],
    'app/bms/sales/lpo/lpo_create.php' => [['id="itemsTable"', 'bms-stack-mobile']],
    'app/bms/purchase/purchase_order_create.php' => [['id="itemsTable"', 'bms-stack-mobile']],
    'app/bms/purchase/rfq_create.php' => [['id="itemsTable"', 'bms-stack-mobile']],
    'app/bms/grn/grn_create.php' => [['id="itemsTable"', 'bms-stack-mobile']],
    'app/bms/grn/grn_edit.php' => [['id="itemsTable"', 'bms-stack-mobile']],
    'app/bms/grn/dn_create.php' => [['id="dnItemsTable"', 'bms-stack-mobile']],
    'app/bms/grn/dn_outbound.php' => [['id="dnItemsTable"', 'bms-stack-mobile']],
    'app/bms/sales/credit_notes/credit_note_create.php' => [['id="cnItems"', 'bms-stack-mobile']],
    'app/bms/sales/credit_notes/credit_note_edit.php' => [['table align-middle', 'bms-stack-mobile']],
    'app/bms/purchase/debit_notes/debit_note_create.php' => [['table align-middle', 'bms-stack-mobile']],
    'app/bms/purchase/debit_notes/debit_note_edit.php' => [['table align-middle', 'bms-stack-mobile']],
    'app/bms/sales/quotations/quotation_form.php' => [['id="itemsTable"', 'bms-stack-mobile']],
    'app/bms/purchase/edit_nip_materials.php' => [['id="editNipCompTableMain"', 'bms-stack-mobile']],
    'app/constant/accounts/receive_payment.php' => [['id="allocTable"', 'bms-stack-mobile']],
    // Phase 3 (plan §4): document views, read-only item/ledger lists as phone cards
    'app/bms/invoice/invoice_view.php' => [['table table-hover align-middle mb-0', 'bms-cards-mobile']],
    'app/bms/sales/sales_order_view.php' => [['table table-hover align-middle mb-0', 'bms-cards-mobile']],
    'app/bms/sales/quotations/quotation_view.php' => [['table table-hover align-middle mb-0', 'bms-cards-mobile']],
    'app/bms/sales/credit_notes/credit_note_view.php' => [['table align-middle mb-0', 'bms-cards-mobile']],
    'app/bms/sales/sales_returns/sales_return_view.php' => [['table align-middle mb-0', 'bms-cards-mobile']],
    'app/bms/purchase/debit_notes/debit_note_view.php' => [['table align-middle mb-0', 'bms-cards-mobile']],
    'app/bms/grn/grn_view.php' => [['table table-hover align-middle mb-0', 'bms-cards-mobile']],
    'app/bms/grn/dn_view.php' => [['table table-hover align-middle mb-0', 'bms-cards-mobile']],
    'app/bms/purchase/purchase_return_view.php' => [['table table-hover align-middle border-top', 'bms-cards-mobile']],
    'app/bms/tenders/tender_materials.php' => [['table table-sm align-middle mb-0', 'bms-cards-mobile']],
    'app/constant/accounts/cash_register_details.php' => [['table table-hover align-middle mb-0', 'bms-cards-mobile']],
    'app/constant/accounts/journal_details.php' => [['table table-hover align-middle mb-0', 'bms-cards-mobile']],
    // Phase 3b: project_view (JS-built tables are matched by the class next to the table tag)
    'app/bms/operations/project_view.php' => [['id="planningTable"', 'bms-stack-mobile']],
    'includes/project_view/scripts/pv_js_15.php' => [['table-hover align-middle border', 'bms-stack-mobile'], ['table-hover align-middle border', 'bms-cards-mobile']],
    'includes/project_view/scripts/pv_js_09.php' => [['table-hover align-middle border', 'bms-cards-mobile']],
    // Phase 4/5 (superadmin pages)
    'app/superadmin/support.php' => [['table table-hover align-middle', 'bms-cards-mobile']],
    'app/superadmin/activity.php' => [['id="activityTable"', 'bms-cards-mobile']],
    'app/superadmin/backups.php' => [['id="backupTable"', 'bms-cards-mobile'], ['id="failTable"', 'bms-cards-mobile']],
    'app/bms/operations/project_budget_report.php' => [['table bms-cards-mobile', 'bms-cards-mobile']],
    'app/constant/settings/ai_settings.php' => [['table table-sm table-hover mb-0 align-middle', 'bms-cards-mobile']],
    // Phase 4/5 (main app pages)
    'app/bms/tenders/tenders.php' => [['id="tender_staff_table"', 'bms-cards-mobile']],
    'app/constant/accounts/budget.php' => [['id="budgetItemsTable"', 'bms-stack-mobile']],
    'app/constant/document/e_signatures.php' => [['id="documentsSelectTable"', 'bms-cards-mobile']],
    'app/constant/settings/user_roles.php' => [['id="accessLogTable"', 'bms-cards-mobile'], ['table table-hover table-sm align-middle mb-0', 'bms-fit-mobile']],
    'app/bms/pos/statutory_remittances.php' => [['table table-hover align-middle mb-0', 'bms-cards-mobile']],
    'app/bms/tenders/tender_view.php' => [['table table-hover align-middle mb-0', 'bms-cards-mobile'], ['table table-sm table-hover mb-0', 'bms-cards-mobile']],
    'app/constant/accounts/reconciliation_details.php' => [['id="matchTable"', 'bms-cards-mobile'], ['id="adjTable"', 'bms-cards-mobile']],
    'app/bms/pos/payroll_settings.php' => [['table table-striped table-hover', 'bms-cards-mobile']],
    'app/bms/invoice/reps/daily_sales.php' => [['table-stabilized', 'bms-cards-mobile']],
    'app/bms/invoice/reps/sales_customer.php' => [['table table-hover align-middle mb-0', 'bms-cards-mobile']],
    'app/bms/invoice/reps/stock_value.php' => [['table table-hover align-middle mb-0', 'bms-cards-mobile']],
    'app/bms/invoice/reps/low_stock.php' => [['table table-hover align-middle mb-0', 'bms-cards-mobile']],
    'app/bms/purchase/view_material_list.php' => [['id="viewMatTable"', 'bms-cards-mobile']],
    'app/constant/accounts/account_details.php' => [['table table-sm align-middle mb-0', 'bms-cards-mobile'], ['table table-hover align-middle mb-0', 'bms-cards-mobile']],
    // Phase 6 sweep
    'app/bms/purchase/purchase_returns.php' => [['id="returnItemsTable"', 'bms-stack-mobile'], ['id="editReturnItemsTable"', 'bms-stack-mobile']],
    'app/bms/invoice/received_invoices.php' => [['id="itemsTable"', 'bms-stack-mobile']],
];
