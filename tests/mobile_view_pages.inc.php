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
];
