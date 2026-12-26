<?php
/**
 * core/online_order_guard_schema.php — schema for the fake-order protection of the retail online
 * shop (core/online_order_guard.php): the tidy phone number and the connection on each order, and
 * the numbers a shop has blocked. One body for the tenant migration and its legacy-database twin.
 * Additive and idempotent.
 */
require_once __DIR__ . '/online_order_guard.php';

if (!function_exists('onlineOrderGuardEnsureSchema')) {
    /** @param callable(string):void $log */
    function onlineOrderGuardEnsureSchema(PDO $pdo, callable $log): bool
    {
        if (!$pdo->query("SHOW TABLES LIKE 'restaurant_online_orders'")->fetch()) {
            $log('  ~ restaurant_online_orders absent — nothing to do.');
            return false;
        }
        foreach (['phone_key' => "`phone_key` VARCHAR(20) NULL DEFAULT NULL", 'net_hash' => "`net_hash` CHAR(64) NULL DEFAULT NULL"] as $col => $ddl) {
            if ($pdo->query("SHOW COLUMNS FROM restaurant_online_orders LIKE '$col'")->fetch()) { $log("  ~ restaurant_online_orders.$col already exists."); continue; }
            $pdo->exec("ALTER TABLE restaurant_online_orders ADD COLUMN $ddl");
            $log("  + restaurant_online_orders.$col added.");
        }
        foreach (['idx_roo_phone' => '(`warehouse_id`, `phone_key`, `status`)', 'idx_roo_net' => '(`warehouse_id`, `net_hash`, `created_at`)'] as $idx => $cols) {
            if ($pdo->query("SHOW INDEX FROM restaurant_online_orders WHERE Key_name = '$idx'")->fetch()) { $log("  ~ index $idx already exists."); continue; }
            $pdo->exec("ALTER TABLE restaurant_online_orders ADD INDEX `$idx` $cols");
            $log("  + index $idx added.");
        }

        // Shop orders sent before today: fill in the tidy number, so they count and old buyers are known.
        $rows = $pdo->query("SELECT order_id, customer_phone FROM restaurant_online_orders
                              WHERE phone_key IS NULL AND customer_phone IS NOT NULL AND order_type IN ('shop_pickup','shop_delivery')")->fetchAll(PDO::FETCH_ASSOC);
        $up = $pdo->prepare("UPDATE restaurant_online_orders SET phone_key = ?, updated_at = updated_at WHERE order_id = ?");
        $n = 0;
        foreach ($rows as $r) {
            $key = rsPhoneKey((string)$r['customer_phone']);
            if ($key !== '') { $up->execute([$key, (int)$r['order_id']]); $n++; }
        }
        $log("  + $n earlier order(s) given their tidy phone number.");

        // Last, so rsGuardReady() turns on only when everything above is in place.
        $pdo->exec("CREATE TABLE IF NOT EXISTS `online_blocked_numbers` (
            `block_id`      INT NOT NULL AUTO_INCREMENT,
            `warehouse_id`  INT NOT NULL,
            `phone_key`     VARCHAR(20) NOT NULL,
            `customer_name` VARCHAR(60) NULL DEFAULT NULL,
            `order_code`    VARCHAR(20) NULL DEFAULT NULL,
            `blocked_by`    INT NOT NULL,
            `blocked_at`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`block_id`),
            UNIQUE KEY `uq_obn_shop_phone` (`warehouse_id`, `phone_key`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $log('  + online_blocked_numbers ready.');
        return true;
    }
}
