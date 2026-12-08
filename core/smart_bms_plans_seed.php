<?php
require_once __DIR__ . '/i18n_boot.php'; // t() safety net (see core/i18n_boot.php)
// core/smart_bms_plans_seed.php
// The agreed Smart BMS plans (2026-12): seeded hidden, then published once under Smart BMS.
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
            $out['errors'][] = t('The service-plan tables are not set up.');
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

if (!function_exists('publishSmartBmsPlans')) {
    /**
     * Runs once (platform setting marker): puts the seeded plans under Smart BMS, shows the
     * priced ones, and hides the earlier "Basic". Later superadmin edits are never undone.
     * @return bool true when it did the work now
     */
    function publishSmartBmsPlans(): bool
    {
        require_once __DIR__ . '/platform_settings.php';
        if (!planCatalogReady() || !getPlatformProduct('bms_full')) return false;
        if (getPlatformSetting('smart_bms_plans_published') === '1') return false;
        $pdo = getControlPdo();
        $keys = array_keys(smartBmsPlanDefinitions());
        $in = implode(',', array_fill(0, count($keys), '?'));
        $st = $pdo->prepare("SELECT COUNT(*) FROM plans WHERE plan_key IN ($in)");
        $st->execute($keys);
        if ((int)$st->fetchColumn() !== count($keys)) return false;

        $pdo->beginTransaction();
        try {
            // Old public "Basic" stays active for the companies already on it; new customers no longer see it.
            $pdo->exec("UPDATE plans SET is_public = 0, is_popular = 0
                         WHERE product_key = 'bms_full' AND name = 'Basic' AND plan_key NOT LIKE 'smart-bms-%'");
            $pdo->exec("UPDATE plans SET is_popular = 0 WHERE product_key = 'bms_full'");
            $up = $pdo->prepare("UPDATE plans SET product_key = 'bms_full', tagline = COALESCE(tagline, description),
                                        is_public = ?, is_popular = ?
                                  WHERE plan_key = ? AND (product_key IS NULL OR product_key = '')");
            foreach ($keys as $k) {
                $up->execute([$k === 'smart-bms-enterprise' ? 0 : 1, $k === 'smart-bms-basic' ? 1 : 0, $k]);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        setPlatformSetting('smart_bms_plans_published', '1');
        return true;
    }
}
