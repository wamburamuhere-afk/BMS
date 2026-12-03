<?php
// php scripts/seed_smart_bms_plans.php — add the Smart BMS plans (safe to run again).
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../core/control_db.php';
require_once __DIR__ . '/../core/smart_bms_plans_seed.php';

$r = seedSmartBmsPlans();
echo 'Created: ' . (implode(', ', $r['created']) ?: 'none') . PHP_EOL;
echo 'Already there: ' . (implode(', ', $r['skipped']) ?: 'none') . PHP_EOL;
foreach ($r['errors'] as $e) echo 'ERROR ' . $e . PHP_EOL;
exit($r['errors'] ? 1 : 0);
