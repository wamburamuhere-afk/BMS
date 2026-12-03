<?php
// core/smart_bms_plans_seed.php
// The agreed Smart BMS plans (2026-12). Seeded hidden and WITHOUT a product on purpose:
// a bms_full plan gets every default-on module whatever is ticked on it
// (platformProductProfile), so a product would erase the difference between plans.
// A plan that already exists (by plan_key) is never touched: superadmin edits win.

require_once __DIR__ . '/plans.php';

if (!function_exists('smartBmsPlanDefinitions')) {
    function smartBmsPlanDefinitions(): array
    {
        $starter = ['finance', 'sales', 'procurement', 'warehouses', 'pos', 'communication', 'documents'];
        $basic   = array_merge($starter, ['hr', 'assets']);
        $pro     = array_merge($basic, ['projects', 'tenders', 'compliance', 'esignature', 'field_reports']);

        $prices = function (array $amounts): array {
            $rows = [];
            foreach ([[1, 'month'], [3, 'month'], [6, 'month'], [1, 'year']] as $i => [$value, $unit]) {
                if (!isset($amounts[$i])) continue;
                $rows[] = ['duration_value' => $value, 'duration_unit' => $unit, 'price_tzs' => $amounts[$i], 'is_default' => $i === 0];
            }
            return $rows;
        };

        return [
            'smart-bms-starter' => ['name' => 'Starter', 'description' => 'For small businesses getting organised.',
                'max_users' => 2, 'tier_rank' => 10, 'feature_keys' => $starter,
                'prices' => $prices([60000, 171000, 324000, 612000])],
            'smart-bms-basic' => ['name' => 'Basic', 'description' => 'For growing businesses with several staff.',
                'max_users' => 5, 'tier_rank' => 20, 'feature_keys' => $basic,
                'prices' => $prices([140000, 399000, 756000, 1428000])],
            'smart-bms-pro' => ['name' => 'Pro', 'description' => 'For established companies running every department.',
                'max_users' => 10, 'tier_rank' => 30, 'feature_keys' => $pro,
                'prices' => $prices([260000, 741000, 1404000, 2652000])],
            // Price on request: no price rows; users and anything extra are agreed per customer.
            'smart-bms-enterprise' => ['name' => 'Enterprise', 'description' => 'Price on request. Tailored to your business.',
                'max_users' => null, 'tier_rank' => 40, 'feature_keys' => array_merge($pro, ['ai_assistant', 'pos_advanced']),
                'prices' => []],
        ];
    }
}

if (!function_exists('seedSmartBmsPlans')) {
    /** @return array{created:string[], skipped:string[], errors:string[]} */
    function seedSmartBmsPlans(): array
    {
        $out = ['created' => [], 'skipped' => [], 'errors' => []];
        if (!planCatalogReady()) {
            $out['errors'][] = 'The service-plan tables are not set up.';
            return $out;
        }
        $pdo = getControlPdo();
        $exists = $pdo->prepare("SELECT 1 FROM plans WHERE plan_key = ?");
        $rekey  = $pdo->prepare("UPDATE plans SET plan_key = ? WHERE id = ?");

        $order = 0;
        foreach (smartBmsPlanDefinitions() as $key => $def) {
            $order++;
            $exists->execute([$key]);
            if ($exists->fetchColumn()) { $out['skipped'][] = $key; continue; }

            // createPlan() derives the key from the name, which could collide with an older plan.
            $pdo->beginTransaction();
            try {
                $r = createPlan($def + ['max_storage_mb' => null, 'max_shops' => null, 'product_key' => '',
                    'is_public' => false, 'sort_order' => $order]);
                if (!$r['ok']) throw new RuntimeException((string)$r['error']);
                $rekey->execute([$key, $r['id']]);
                $pdo->commit();
                $out['created'][] = $key;
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $out['errors'][] = "$key: " . $e->getMessage();
            }
        }
        return $out;
    }
}
