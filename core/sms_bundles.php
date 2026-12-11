<?php
/**
 * core/sms_bundles.php — SMS bundles sold on BJP's own invoices (sms_plan.md B2, phase 4).
 *
 * A BJP service is marked as an SMS bundle with "SMS per unit" (vendor_sms_bundles, BJP's database). When an
 * invoice with such a line is FULLY paid, core/vendor_bridge.php calls vsbApplyInvoice(): the customer's linked
 * company gets quantity × SMS-per-unit, once — the wallet refuses a second credit with the same reference (the
 * invoice number). The price recorded is what BJP actually charged per SMS; below cost + margin it is not given
 * and the super admin is alerted. A voided payment only raises an alert, never an automatic take-back.
 */
require_once __DIR__ . '/i18n_boot.php';
require_once __DIR__ . '/service_price_terms.php';

if (!function_exists('vsbReady')) {
    function vsbReady(PDO $pdo): bool
    {
        static $ready = false;   // only a positive answer is cached
        if (!$ready) {
            try { $ready = (bool)$pdo->query("SHOW TABLES LIKE 'vendor_sms_bundles'")->fetch(); } catch (Throwable $e) { return false; }
        }
        return $ready;
    }
}

if (!function_exists('vsbParts')) {
    /** SMS per unit for a service, or null when it is not an SMS bundle. */
    function vsbParts(PDO $pdo, int $productId): ?int
    {
        if (!vsbReady($pdo)) return null;
        $st = $pdo->prepare('SELECT parts_per_unit FROM vendor_sms_bundles WHERE product_id = ?');
        $st->execute([$productId]);
        $v = $st->fetchColumn();
        return $v === false ? null : (int)$v;
    }
}

if (!function_exists('vsbSet')) {
    /**
     * Mark (parts > 0) or unmark (null / 0) a service as an SMS bundle. A service cannot be both a system
     * subscription and an SMS bundle (one paid invoice would mean two different things).
     * @throws InvalidArgumentException
     */
    function vsbSet(PDO $pdo, int $productId, ?int $parts, int $userId): void
    {
        if (!vsbReady($pdo)) return;
        if ($parts === null || $parts === 0) {
            $pdo->prepare('DELETE FROM vendor_sms_bundles WHERE product_id = ?')->execute([$productId]);
            return;
        }
        if ($parts < 1 || $parts > 1000000) throw new InvalidArgumentException(t('SMS per unit: a whole number from 1 to 1,000,000.'));
        if (vssIsSubscription($pdo, $productId)) {
            throw new InvalidArgumentException(t('A service cannot be both a BMS system subscription and an SMS bundle.'));
        }
        $pdo->prepare('INSERT INTO vendor_sms_bundles (product_id, parts_per_unit, created_by) VALUES (?, ?, ?)
                       ON DUPLICATE KEY UPDATE parts_per_unit = VALUES(parts_per_unit)')->execute([$productId, $parts, $userId]);
    }
}

if (!function_exists('vsbInvoiceLines')) {
    /** The invoice's SMS bundle lines with their SMS per unit. */
    function vsbInvoiceLines(PDO $pdo, int $invoiceId): array
    {
        if (!vsbReady($pdo)) return [];
        $st = $pdo->prepare('SELECT ii.invoice_item_id, ii.product_name, ii.quantity, ii.line_total, b.parts_per_unit
                               FROM invoice_items ii JOIN vendor_sms_bundles b ON b.product_id = ii.product_id
                              WHERE ii.invoice_id = ?');
        $st->execute([$invoiceId]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }
}

if (!function_exists('vsbApplyInvoice')) {
    /**
     * Give the SMS for a fully paid invoice's bundle lines to one company. Never throws.
     * $inv: invoice_number, customer_id. $tenant: id, subdomain.
     * @return array{state:string, message:string, parts?:int}  done | alerted | retry
     */
    function vsbApplyInvoice(array $inv, array $lines, array $tenant): array
    {
        require_once __DIR__ . '/sms_wallet.php';
        $ref = (string)$inv['invoice_number'];
        $cid = (int)$inv['customer_id'];
        $tid = (int)$tenant['id'];
        $parts = 0; $amount = 0.0;
        foreach ($lines as $l) {
            $qty = (float)$l['quantity'];
            if ($qty <= 0 || abs($qty - round($qty)) > 0.0001) {
                vbAlert($tid, $cid, $ref, 'apply_failed', "Invoice $ref is paid, but the SMS bundle \"{$l['product_name']}\" has a fractional quantity, so no SMS were given. Give them by hand on the SMS page.");
                return ['state' => 'alerted', 'message' => 'SMS bundle with a fractional quantity'];
            }
            $parts += (int)round($qty) * (int)$l['parts_per_unit'];
            $amount += (float)$l['line_total'];
        }
        if ($parts < 1) return ['state' => 'done', 'message' => 'no SMS to give'];
        if ($parts > 1000000) {
            vbAlert($tid, $cid, $ref, 'apply_failed', "Invoice $ref is paid for $parts SMS, more than one give allows (1,000,000). Give them by hand in parts.");
            return ['state' => 'alerted', 'message' => 'too many SMS for one give'];
        }
        $price = round($amount / $parts, 4);
        try {
            $g = smsWalletGive($tid, $parts, $ref, "BJP invoice $ref — paid in full", 'BJP invoice bridge', $price);
        } catch (Throwable $e) {
            return ['state' => 'retry', 'message' => 'SMS wallet unavailable: ' . mb_substr($e->getMessage(), 0, 200)];
        }
        if (!$g['ok'] && !empty($g['duplicate'])) return ['state' => 'done', 'message' => 'SMS already given', 'parts' => $parts];
        if (!$g['ok']) {
            $m = (string)$g['message'];
            // Not enough free SMS in the BMS allocation, NextSMS short of BMS's allocation, or its balance unreadable:
            // retried by the cron once SMS are allocated or NextSMS is topped up.
            $retry = stripos($m, 'free to give') !== false || stripos($m, 'cannot be read') !== false
                  || stripos($m, 'topped up') !== false;
            vbAlert($tid, $cid, $ref, 'apply_failed', "Invoice $ref is paid for $parts SMS for {$tenant['subdomain']}, but they could not be given: $m");
            return ['state' => $retry ? 'retry' : 'alerted', 'message' => $m];
        }
        // Buying SMS from BJP is BJP's own decision to let the company send: switch it on.
        smsWalletSetEnabled($tid, true);
        return ['state' => 'done', 'message' => "gave $parts SMS to {$tenant['subdomain']}", 'parts' => $parts];
    }
}
