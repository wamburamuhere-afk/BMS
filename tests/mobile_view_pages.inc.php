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
];
