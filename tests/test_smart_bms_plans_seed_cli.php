<?php
// php tests/test_smart_bms_plans_seed_cli.php — the seeded Smart BMS plans.
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../core/control_db.php';
require_once __DIR__ . '/../core/smart_bms_plans_seed.php';

$fail = 0;
function ok(bool $c, string $m): void { global $fail; if (!$c) $fail++; echo ($c ? 'PASS ' : 'FAIL ') . $m . PHP_EOL; }

if (!controlDbReady() || !planCatalogReady()) { echo "Control database not set up here — skipped\n"; exit(0); }

seedSmartBmsPlans();
$again = seedSmartBmsPlans();
ok($again['created'] === [] && $again['errors'] === [] && count($again['skipped']) === 4, 'running it again adds nothing');

$defs = smartBmsPlanDefinitions();
ok(array_column($defs['smart-bms-starter']['prices'], 'price_tzs') === [60000, 171000, 324000, 612000], 'Starter prices');
ok(array_column($defs['smart-bms-basic']['prices'], 'price_tzs') === [140000, 399000, 756000, 1428000], 'Basic prices');
ok(array_column($defs['smart-bms-pro']['prices'], 'price_tzs') === [260000, 741000, 1404000, 2652000], 'Pro prices');
ok(count($defs['smart-bms-starter']['feature_keys']) === 7 && count($defs['smart-bms-basic']['feature_keys']) === 9
    && count($defs['smart-bms-pro']['feature_keys']) === 14, 'module counts 7 / 9 / 14');
foreach ($defs as $key => $d) {
    ok(!array_intersect($d['feature_keys'], ['crm', 'mobile_money', 'restaurant_pos']), "$key has no CRM, Mobile Money or Restaurant");
}
publishSmartBmsPlans();
ok(publishSmartBmsPlans() === false, 'publish runs only once');
$c = getControlPdo();
$rows = [];
foreach ($c->query("SELECT plan_key, product_key, is_public, is_popular FROM plans WHERE plan_key LIKE 'smart-bms-%'") as $r) $rows[$r['plan_key']] = $r;
foreach (['smart-bms-starter', 'smart-bms-basic', 'smart-bms-pro', 'smart-bms-enterprise'] as $k) {
    ok(($rows[$k]['product_key'] ?? '') === 'bms_full', "$k is a Smart BMS plan");
}
require_once __DIR__ . '/../core/landing_content.php';
$bms = null;
foreach (landingProducts(false) as $p) if ($p['key'] === 'bms_full') $bms = $p;
if ($bms === null) {
    echo "Smart BMS product is hidden here — pricing checks skipped
";
} else {
    $cards = array_column($bms['plans'], null, 'key');
    ok(isset($cards['smart-bms-starter'], $cards['smart-bms-basic'], $cards['smart-bms-pro']), 'Starter, Basic and Pro are on pricing');
    ok(!isset($cards['smart-bms-enterprise']) && ($bms['request']['price'] ?? '') === 'Price on request', 'Enterprise is a price-on-request card');
    ok(in_array('2 users', $cards['smart-bms-starter']['feats'] ?? [], true) && !in_array('Projects', $cards['smart-bms-starter']['feats'] ?? [], true)
        && count($cards['smart-bms-pro']['feats']) > count($cards['smart-bms-starter']['feats']), 'cards show users and their own modules');
}
exit($fail ? 1 : 0);
