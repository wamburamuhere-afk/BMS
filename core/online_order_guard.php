<?php
/**
 * core/online_order_guard.php — protects a shop's online orders from bots and fake orders.
 *
 *   - limits per phone number and per internet connection (the device limit is in rsCheckLimits),
 *   - the numbers a shop has blocked,
 *   - "known buyers": when many orders wait, a number that has bought here before still gets in.
 *
 * Retail shop orders only. Everything is per shop. When the tables are not there yet (a company
 * whose migration has not run) the shop keeps working with the device limit alone.
 */
require_once __DIR__ . '/online_customer.php';

const RS_OPEN_PER_PHONE   = 3;    // open orders per phone number in one shop
const RS_HOURLY_PER_PHONE = 6;    // orders per phone number per hour (also cancelled ones)
const RS_WAITING_PER_NET  = 10;   // waiting orders per internet connection: many honest people can share one
const RS_HOURLY_PER_NET   = 30;   // orders per internet connection per hour

if (!function_exists('rsPhoneKey')) {
    /** One number, one key: 0759…, 759…, 255759…, +255 0759… and 00255759… are the same. '' = no number. */
    function rsPhoneKey(?string $phone): string
    {
        $d = preg_replace('/\D+/', '', (string)$phone) ?? '';
        if (str_starts_with($d, '00') && ltrim($d, '0') !== '') $d = ltrim($d, '0');
        if (strlen($d) === 13 && str_starts_with($d, '2550')) $d = '255' . substr($d, 4);
        return substr(ocNormalisePhone($d), 0, 20);
    }
}

if (!function_exists('rsNetHash')) {
    /** The internet connection, for limits only: a salted hash, the address itself is never stored. */
    function rsNetHash(PDO $pdo, ?string $ip = null): string
    {
        $ip = $ip ?? (string)($_SERVER['REMOTE_ADDR'] ?? '');
        $bin = @inet_pton($ip);
        // One IPv6 home or phone owns a whole /64, so the last half says nothing about who it is.
        if ($bin !== false && strlen($bin) === 16) $ip = bin2hex(substr($bin, 0, 8));
        return hash_hmac('sha256', 'net|' . $ip, roSecret($pdo));
    }
}

if (!function_exists('rsGuardReady')) {
    function rsGuardReady(PDO $pdo): bool
    {
        static $ready = null;
        if ($ready !== null) return $ready;
        try { $ready = (bool)$pdo->query("SHOW TABLES LIKE 'online_blocked_numbers'")->fetch(); }
        catch (Throwable $e) { $ready = false; }
        return $ready;
    }
}

if (!function_exists('rsIsBlocked')) {
    function rsIsBlocked(PDO $pdo, int $warehouseId, string $phoneKey): bool
    {
        if ($phoneKey === '' || !rsGuardReady($pdo)) return false;
        $st = $pdo->prepare("SELECT 1 FROM online_blocked_numbers WHERE warehouse_id = ? AND phone_key = ?");
        $st->execute([$warehouseId, $phoneKey]);
        return (bool)$st->fetchColumn();
    }
}

if (!function_exists('rsIsKnownBuyer')) {
    /** Has this number paid for something in this shop before — online or at the till? */
    function rsIsKnownBuyer(PDO $pdo, int $warehouseId, string $phoneKey): bool
    {
        if ($phoneKey === '' || !rsGuardReady($pdo)) return false;
        $st = $pdo->prepare("SELECT 1 FROM restaurant_online_orders WHERE warehouse_id = ? AND phone_key = ? AND status = 'completed' LIMIT 1");
        $st->execute([$warehouseId, $phoneKey]);
        if ($st->fetchColumn()) return true;
        $ids = array_map(fn($c) => (int)$c['customer_id'], ocCandidatesByPhone($pdo, $phoneKey));
        if (!$ids) return false;
        $st = $pdo->prepare("SELECT 1 FROM pos_sales WHERE warehouse_id = ? AND sale_status = 'completed' AND customer_id IN (" . implode(',', $ids) . ") LIMIT 1");
        $st->execute([$warehouseId]);
        return (bool)$st->fetchColumn();
    }
}

if (!function_exists('rsOrderLock')) {
    /**
     * Run $fn while no other order for this shop is being checked and saved. Without it, many
     * orders sent at the same moment would all pass the limits before any of them is counted.
     * @throws RoUserError when the shop stays busy
     */
    function rsOrderLock(PDO $pdo, int $warehouseId, callable $fn)
    {
        $name = 'rsord_' . substr(sha1((string)$pdo->query("SELECT DATABASE()")->fetchColumn()), 0, 16) . '_' . $warehouseId;
        $st = $pdo->prepare("SELECT GET_LOCK(?, 5)");
        $st->execute([$name]);
        if ((int)$st->fetchColumn() !== 1) throw new RoUserError(t('The shop is very busy right now. Please try again in a few minutes.'));
        try {
            return $fn();
        } finally {
            try { $pdo->prepare("DO RELEASE_LOCK(?)")->execute([$name]); } catch (Throwable $e) { /* freed when the connection closes */ }
        }
    }
}

if (!function_exists('rsBlockedNumbers')) {
    /** @return array<int, array{id:int, phone:string, name:string, code:string, at:string, by:string}> newest first */
    function rsBlockedNumbers(PDO $pdo, int $warehouseId): array
    {
        if (!rsGuardReady($pdo)) return [];
        $st = $pdo->prepare("SELECT b.block_id, b.phone_key, b.customer_name, b.order_code, b.blocked_at,
                                    TRIM(CONCAT(COALESCE(u.first_name,''), ' ', COALESCE(u.last_name,''))) AS by_name
                               FROM online_blocked_numbers b LEFT JOIN users u ON u.user_id = b.blocked_by
                              WHERE b.warehouse_id = ? ORDER BY b.block_id DESC LIMIT 500");
        $st->execute([$warehouseId]);
        return array_map(fn($r) => ['id' => (int)$r['block_id'], 'phone' => (string)$r['phone_key'], 'name' => (string)$r['customer_name'],
                                    'code' => (string)$r['order_code'], 'at' => (string)$r['blocked_at'], 'by' => (string)$r['by_name']], $st->fetchAll(PDO::FETCH_ASSOC));
    }
}

if (!function_exists('rsBlockNumber')) {
    /**
     * Block the number behind an order, and reject the orders it still has waiting in this shop.
     * Accepted orders are left alone: staff already said yes to those.
     * @param array $o a restaurant_online_orders row   @return array{phone:string, new:bool, rejected:int[]}
     */
    function rsBlockNumber(PDO $pdo, array $o, int $userId): array
    {
        $wid = (int)$o['warehouse_id'];
        $key = rsPhoneKey((string)$o['customer_phone']);
        if ($key === '') throw new RuntimeException(t('This order has no phone number.'));
        $st = $pdo->prepare("INSERT IGNORE INTO online_blocked_numbers (warehouse_id, phone_key, customer_name, order_code, blocked_by, blocked_at) VALUES (?, ?, ?, ?, ?, NOW())");
        $st->execute([$wid, $key, mb_substr((string)$o['customer_name'], 0, 60), (string)$o['order_code'], $userId]);
        $new = $st->rowCount() === 1;
        $st = $pdo->prepare("SELECT order_id FROM restaurant_online_orders WHERE warehouse_id = ? AND phone_key = ? AND status = 'pending'
                                AND order_type IN ('shop_pickup','shop_delivery') FOR UPDATE");
        $st->execute([$wid, $key]);
        $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        if ($ids) {
            $pdo->prepare("UPDATE restaurant_online_orders SET status = 'rejected', reject_reason = ?, handled_by = ? WHERE order_id IN (" . implode(',', $ids) . ")")
                ->execute([t('We cannot take this order online. Please call the shop.'), $userId]);
        }
        return ['phone' => $key, 'new' => $new, 'rejected' => $ids];
    }
}
