<?php
/**
 * core/sms_events.php — the company's customer SMS events (sms_plan.md section C).
 *
 * The catalogue (which events exist, for which product, their placeholders and default EN/SW texts), the company's
 * switches (system_settings sms_event_<key>, all OFF by default), its own texts (sms_tpl_<key>_<lang>), the
 * customer-facing language (sms_lang; Smart POS companies default to Swahili, B9), the reminder days
 * (sms_credit_reminder_days) and customer opt-out (customers.sms_opt_out).
 * Settings are read fresh (never get_setting()'s request cache): a switch turned off must stop the next message.
 */
require_once __DIR__ . '/i18n_boot.php';

if (!function_exists('smsEventCatalogue')) {
    /**
     * key => [label, description, products (retail|restaurant|bms), placeholders, default en, default sw].
     * 'automatic' events need their switch; 'manual' ones (sale_receipt) are sent by staff on purpose.
     */
    function smsEventCatalogue(): array
    {
        return [
            'sale_receipt' => [
                'label' => 'Sale receipt', 'manual' => true,
                'description' => 'Sent by staff from a sale\'s record (never automatically).',
                'products' => ['retail', 'restaurant', 'bms'],
                'placeholders' => ['customer_name', 'receipt_no', 'amount', 'date', 'company_name'],
                'en' => 'Thank you {customer_name}. Receipt {receipt_no}: TSh {amount} on {date}.',
                'sw' => 'Asante {customer_name}. Risiti {receipt_no}: TSh {amount} tarehe {date}.',
            ],
            'credit_sale' => [
                'label' => 'Credit sale recorded', 'manual' => false,
                'description' => 'When a sale on credit (Mkopo) is recorded for a customer.',
                'products' => ['retail', 'restaurant', 'bms'],
                'placeholders' => ['customer_name', 'receipt_no', 'amount', 'paid', 'balance', 'date', 'company_name'],
                'en' => 'Dear {customer_name}, credit sale {receipt_no}: TSh {amount}, paid {paid}, balance TSh {balance}.',
                'sw' => 'Ndugu {customer_name}, mauzo ya mkopo {receipt_no}: TSh {amount}, umelipa {paid}, deni TSh {balance}.',
            ],
            'credit_reminder' => [
                'label' => 'Credit reminder', 'manual' => false,
                'description' => 'When a credit sale is still unpaid the chosen number of days after the sale (once per step).',
                'products' => ['retail', 'restaurant', 'bms'],
                'placeholders' => ['customer_name', 'receipt_no', 'balance', 'days', 'date', 'company_name'],
                'en' => 'Dear {customer_name}, a reminder: TSh {balance} is still owed on {receipt_no} ({days} days). Thank you.',
                'sw' => 'Ndugu {customer_name}, ukumbusho: deni la TSh {balance} kwa {receipt_no} bado halijalipwa (siku {days}). Asante.',
            ],
            'payment_received' => [
                'label' => 'Payment received', 'manual' => false,
                'description' => 'When a payment on a credit sale or an invoice is recorded.',
                'products' => ['retail', 'restaurant', 'bms'],
                'placeholders' => ['customer_name', 'amount', 'reference', 'balance', 'date', 'company_name'],
                'en' => 'Dear {customer_name}, we received TSh {amount} for {reference}. Balance: TSh {balance}. Thank you.',
                'sw' => 'Ndugu {customer_name}, tumepokea TSh {amount} kwa {reference}. Salio la deni: TSh {balance}. Asante.',
            ],
            'invoice_issued' => [
                'label' => 'Invoice issued', 'manual' => false,
                'description' => 'When an invoice is approved for a customer.',
                'products' => ['bms'],
                'placeholders' => ['customer_name', 'invoice_no', 'amount', 'due_date', 'company_name'],
                'en' => 'Dear {customer_name}, invoice {invoice_no} for TSh {amount} is due on {due_date}.',
                'sw' => 'Ndugu {customer_name}, ankara {invoice_no} ya TSh {amount} inatakiwa kulipwa tarehe {due_date}.',
            ],
            'invoice_overdue' => [
                'label' => 'Invoice overdue', 'manual' => false,
                'description' => 'When an invoice is past its due date (once per step).',
                'products' => ['bms'],
                'placeholders' => ['customer_name', 'invoice_no', 'balance', 'days', 'due_date', 'company_name'],
                'en' => 'Dear {customer_name}, invoice {invoice_no} is {days} days overdue. Balance: TSh {balance}.',
                'sw' => 'Ndugu {customer_name}, ankara {invoice_no} imepita siku {days} tangu tarehe ya kulipa. Deni: TSh {balance}.',
            ],
            'online_order_accepted' => [
                'label' => 'Online order accepted', 'manual' => false,
                'description' => 'When staff accept an order from the online shop or menu.',
                'products' => ['retail', 'restaurant'],
                'placeholders' => ['customer_name', 'order_no', 'amount', 'company_name'],
                'en' => 'Hello {customer_name}, your order {order_no} (TSh {amount}) has been accepted.',
                'sw' => 'Habari {customer_name}, oda yako {order_no} (TSh {amount}) imepokelewa.',
            ],
            'online_order_ready' => [
                'label' => 'Online order ready', 'manual' => false,
                'description' => 'When an online order is marked ready.',
                'products' => ['retail', 'restaurant'],
                'placeholders' => ['customer_name', 'order_no', 'company_name'],
                'en' => 'Hello {customer_name}, your order {order_no} is ready.',
                'sw' => 'Habari {customer_name}, oda yako {order_no} iko tayari.',
            ],
        ];
    }
}

if (!function_exists('smsSettingFresh')) {
    /** A company setting read straight from system_settings (null when absent). */
    function smsSettingFresh(PDO $pdo, string $key): ?string
    {
        try {
            $st = $pdo->prepare('SELECT setting_value FROM system_settings WHERE setting_key = ? LIMIT 1');
            $st->execute([$key]);
            $v = $st->fetchColumn();
            return $v === false ? null : (string)$v;
        } catch (Throwable $e) {
            return null;
        }
    }
}

if (!function_exists('smsSettingPut')) {
    function smsSettingPut(PDO $pdo, string $key, string $value): void
    {
        $pdo->prepare('INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')
            ->execute([$key, $value]);
    }
}

if (!function_exists('smsIsSmartPos')) {
    /** Smart POS company? (core/pos_nav.php is not loaded in command-line runs such as the SMS worker.) */
    function smsIsSmartPos(): bool
    {
        if (!function_exists('posSimpleModeEnabled') && is_file(__DIR__ . '/pos_nav.php')) require_once __DIR__ . '/pos_nav.php';
        return function_exists('posSimpleModeEnabled') && posSimpleModeEnabled();
    }
}

if (!function_exists('smsCompanyLang')) {
    /** The language customer messages go out in: the company's choice, else Swahili for Smart POS, English otherwise. */
    function smsCompanyLang(PDO $pdo): string
    {
        $v = smsSettingFresh($pdo, 'sms_lang');
        if ($v === 'en' || $v === 'sw') return $v;
        return smsIsSmartPos() ? 'sw' : 'en';
    }
}

if (!function_exists('smsCompanyProducts')) {
    /** Which event products apply to this company: Smart POS → retail/restaurant; full BMS → all. */
    function smsCompanyProducts(): array
    {
        if (smsIsSmartPos()) return ['retail', 'restaurant'];
        return ['retail', 'restaurant', 'bms'];
    }
}

if (!function_exists('smsEventsForCompany')) {
    /** The catalogue entries this company can use. */
    function smsEventsForCompany(): array
    {
        $mine = smsCompanyProducts();
        return array_filter(smsEventCatalogue(), static fn($e) => (bool)array_intersect($e['products'], $mine));
    }
}

if (!function_exists('smsEventTemplate')) {
    /** The company's text for an event in a language, or the default. */
    function smsEventTemplate(PDO $pdo, string $event, string $lang): string
    {
        $cat = smsEventCatalogue()[$event] ?? null;
        if (!$cat) return '';
        $lang = $lang === 'sw' ? 'sw' : 'en';
        $own = smsSettingFresh($pdo, "sms_tpl_{$event}_{$lang}");
        return ($own !== null && trim($own) !== '') ? $own : $cat[$lang];
    }
}

if (!function_exists('smsRenderTemplate')) {
    /** Fill {placeholders}; any left unfilled are removed so a customer never sees "{balance}". */
    function smsRenderTemplate(string $tpl, array $vars): string
    {
        $out = $tpl;
        foreach ($vars as $k => $v) $out = str_replace('{' . $k . '}', (string)$v, $out);
        $out = (string)preg_replace('/\{[a-z_]+\}/', '', $out);
        return trim((string)preg_replace('/[ \t]{2,}/', ' ', $out));
    }
}

if (!function_exists('smsValidateTemplate')) {
    /** Null if fine, else why: not empty, at most 3 parts' worth (459 chars), only known placeholders. */
    function smsValidateTemplate(string $event, string $tpl): ?string
    {
        $cat = smsEventCatalogue()[$event] ?? null;
        if (!$cat) return 'Unknown message.';
        $tpl = trim($tpl);
        if ($tpl === '') return 'The text cannot be empty.';
        if (mb_strlen($tpl) > 459) return 'The text is too long (459 characters at most).';
        preg_match_all('/\{([a-z_]+)\}/', $tpl, $m);
        $bad = array_diff(array_unique($m[1]), $cat['placeholders']);
        if ($bad) return 'Unknown placeholder(s): {' . implode('}, {', $bad) . '}.';
        return null;
    }
}

if (!function_exists('smsReminderDays')) {
    /** The steps (days after the sale) a credit reminder goes out, e.g. [7, 14, 30]. Default [7]. */
    function smsReminderDays(PDO $pdo): array
    {
        return smsReminderDaysParse((string)(smsSettingFresh($pdo, 'sms_credit_reminder_days') ?? '7')) ?: [7];
    }
}

if (!function_exists('smsReminderDaysParse')) {
    /** "14, 7,7 30" → [7, 14, 30]: 1-365, unique, sorted, at most five. */
    function smsReminderDaysParse(string $raw): array
    {
        $days = array_values(array_unique(array_filter(array_map('intval', preg_split('/[\s,]+/', $raw) ?: []), static fn($d) => $d >= 1 && $d <= 365)));
        sort($days);
        return array_slice($days, 0, 5);
    }
}

if (!function_exists('smsCustomerOptedOut')) {
    function smsCustomerOptedOut(PDO $pdo, int $customerId): bool
    {
        try {
            $st = $pdo->prepare('SELECT sms_opt_out FROM customers WHERE customer_id = ?');
            $st->execute([$customerId]);
            return (int)$st->fetchColumn() === 1;
        } catch (Throwable $e) {
            return false;
        }
    }
}

// ─────────────────────────────────────────────────────────────── firing (phase 6) ──

if (!function_exists('smsMoney')) {
    /** 12500 → "12,500"; 12500.5 → "12,500.50". */
    function smsMoney($v): string
    {
        $v = round((float)$v, 2);
        return number_format($v, abs($v - round($v)) < 0.005 ? 0 : 2);
    }
}

if (!function_exists('smsEventSwitchedOn')) {
    /** The company's switch for $event (read fresh). Manual events (sale_receipt) have no switch. */
    function smsEventSwitchedOn(PDO $pdo, string $event): bool
    {
        return smsSettingFresh($pdo, 'sms_event_' . $event) === '1';
    }
}

if (!function_exists('smsEventFire')) {
    /**
     * Queue one customer message for an automatic event. Call it AFTER the business transaction committed: it never
     * throws and never undoes anything. Returns what happened, for tests and logs:
     * 'off' (switch off) · 'no_phone' · 'opted_out' · 'duplicate' (already queued for this dedupe key) ·
     * 'refused' (company not switched on, no wallet…) · 'queued' · 'error'.
     *
     * $o: customer_id?, phone? (else the customer's mobile/phone), vars (placeholders), context_id?, warehouse_id?,
     *     dedupe_key (required: the same event for the same record must never be sent twice), created_by?
     */
    function smsEventFire(PDO $pdo, string $event, array $o): string
    {
        try {
            $cat = smsEventCatalogue()[$event] ?? null;
            if (!$cat || !empty($cat['manual'])) return 'off';
            // An event of another product (invoices in a Smart POS company) never fires, even if a switch is left on.
            if (!isset(smsEventsForCompany()[$event])) return 'off';
            if (!smsEventSwitchedOn($pdo, $event)) return 'off';
            $cid = (int)($o['customer_id'] ?? 0);
            $phone = trim((string)($o['phone'] ?? ''));
            $name = '';
            if ($cid > 0) {
                $st = $pdo->prepare("SELECT customer_name, COALESCE(NULLIF(mobile, ''), phone) AS phone, sms_opt_out FROM customers WHERE customer_id = ?");
                $st->execute([$cid]);
                $c = $st->fetch(PDO::FETCH_ASSOC);
                if ($c) {
                    if ((int)$c['sms_opt_out'] === 1) return 'opted_out';
                    if ($phone === '') $phone = (string)$c['phone'];
                    $name = (string)$c['customer_name'];
                }
            }
            require_once __DIR__ . '/sms.php';
            if ($phone === '' || smsNormalizeMsisdn($phone) === '') return 'no_phone';
            $vars = (array)($o['vars'] ?? []) + ['customer_name' => $name !== '' ? $name : '', 'company_name' => smsCompanyDisplayName()];
            if (trim((string)$vars['customer_name']) === '') $vars['customer_name'] = smsCompanyLang($pdo) === 'sw' ? 'Mteja' : 'Customer';
            $body = smsRenderTemplate(smsEventTemplate($pdo, $event, smsCompanyLang($pdo)), $vars);
            $id = queueSms($pdo, $phone, $body, [
                'context_type' => $event, 'context_id' => $o['context_id'] ?? null, 'customer_id' => $cid ?: null,
                'warehouse_id' => $o['warehouse_id'] ?? null, 'created_by' => $o['created_by'] ?? null,
                'dedupe_key' => mb_substr('ev:' . (string)$o['dedupe_key'], 0, 191),
            ]);
            if ($id > 0) return 'queued';
            return !empty($GLOBALS['__sms_outbox_duplicate']) ? 'duplicate' : 'refused';
        } catch (Throwable $e) {
            error_log("smsEventFire($event): " . $e->getMessage());
            return 'error';
        }
    }
}

if (!function_exists('smsCompanyDisplayName')) {
    function smsCompanyDisplayName(): string
    {
        $n = function_exists('get_setting') ? trim((string)get_setting('company_name', '')) : '';
        return $n;
    }
}

if (!function_exists('smsScanHourOk')) {
    /** Scheduled customer messages (reminders, overdue) go out only 08:00-19:59, never at night. */
    function smsScanHourOk(?int $hour = null): bool
    {
        $h = $hour ?? (int)date('G');
        return $h >= 8 && $h < 20;
    }
}

if (!function_exists('smsStepReached')) {
    /** The largest reminder step (days) reached, or 0. Only that one is sent: switching on late never floods. */
    function smsStepReached(int $days, array $steps): int
    {
        $best = 0;
        foreach ($steps as $s) if ($days >= $s) $best = max($best, (int)$s);
        return $best;
    }
}

if (!function_exists('smsEventsScan')) {
    /**
     * Credit reminders and overdue invoices, at most once an hour per company and only in sending hours.
     * Each (record, step) is queued once ever (dedupe key). $force skips the hourly gate (tests, by hand).
     * Returns ['ran' => bool, 'credit_reminder' => n queued, 'invoice_overdue' => n queued, 'reason' => ''].
     */
    function smsEventsScan(PDO $pdo, bool $force = false): array
    {
        $out = ['ran' => false, 'credit_reminder' => 0, 'invoice_overdue' => 0, 'reason' => ''];
        $cr = smsEventSwitchedOn($pdo, 'credit_reminder');
        $io = smsEventSwitchedOn($pdo, 'invoice_overdue') && isset(smsEventsForCompany()['invoice_overdue']);
        if (!$cr && !$io) { $out['reason'] = 'off'; return $out; }
        if (!$force) {
            if (!smsScanHourOk()) { $out['reason'] = 'outside sending hours'; return $out; }
            $hourKey = date('Y-m-d H');
            if (smsSettingFresh($pdo, 'sms_scan_last_hour') === $hourKey) { $out['reason'] = 'already ran this hour'; return $out; }
            smsSettingPut($pdo, 'sms_scan_last_hour', $hourKey);
        }
        $out['ran'] = true;
        $steps = smsReminderDays($pdo);
        if ($cr) {
            try {
                require_once __DIR__ . '/pos_credit_aging.php';
                foreach (posCreditOpenSales($pdo) as $r) {
                    if (empty($r['customer_id']) || $r['balance_due'] <= 0.01 || $r['days_elapsed'] > 400) continue;
                    $step = smsStepReached((int)$r['days_elapsed'], $steps);
                    if (!$step) continue;
                    $res = smsEventFire($pdo, 'credit_reminder', [
                        'customer_id' => (int)$r['customer_id'], 'context_id' => (int)$r['sale_id'], 'warehouse_id' => $r['warehouse_id'] ?: null,
                        'dedupe_key' => "credit_reminder:{$r['sale_id']}:$step",
                        'vars' => ['receipt_no' => $r['receipt_number'], 'balance' => smsMoney($r['balance_due']), 'days' => (int)$r['days_elapsed'],
                                   'date' => date('d/m/Y', strtotime((string)$r['sale_date']))],
                    ]);
                    if ($res === 'queued') $out['credit_reminder']++;
                    if ($res === 'refused') break;     // the company cannot send now: stop, the next hour tries again
                }
            } catch (Throwable $e) {
                error_log('smsEventsScan credit: ' . $e->getMessage());
            }
        }
        if ($io) {
            try {
                $st = $pdo->query("SELECT invoice_id, invoice_number, customer_id, warehouse_id, due_date, grand_total - COALESCE(paid_amount, 0) AS balance,
                                          DATEDIFF(CURDATE(), due_date) AS days
                                     FROM invoices
                                    WHERE status IN ('approved','sent','partial','overdue') AND customer_id IS NOT NULL
                                      AND due_date < CURDATE() AND due_date >= CURDATE() - INTERVAL 400 DAY
                                      AND grand_total - COALESCE(paid_amount, 0) > 0.01
                                    ORDER BY due_date LIMIT 2000");
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $step = smsStepReached((int)$r['days'], $steps);
                    if (!$step) continue;
                    $res = smsEventFire($pdo, 'invoice_overdue', [
                        'customer_id' => (int)$r['customer_id'], 'context_id' => (int)$r['invoice_id'], 'warehouse_id' => $r['warehouse_id'] ?: null,
                        'dedupe_key' => "invoice_overdue:{$r['invoice_id']}:$step",
                        'vars' => ['invoice_no' => $r['invoice_number'], 'balance' => smsMoney($r['balance']), 'days' => (int)$r['days'],
                                   'due_date' => date('d/m/Y', strtotime((string)$r['due_date']))],
                    ]);
                    if ($res === 'queued') $out['invoice_overdue']++;
                    if ($res === 'refused') break;
                }
            } catch (Throwable $e) {
                error_log('smsEventsScan invoices: ' . $e->getMessage());
            }
        }
        return $out;
    }
}

if (!function_exists('smsInvoiceIssued')) {
    /** invoice_issued for one invoice (after approval). */
    function smsInvoiceIssued(PDO $pdo, int $invoiceId, ?int $by = null): string
    {
        try {
            $st = $pdo->prepare('SELECT invoice_id, invoice_number, customer_id, warehouse_id, grand_total, due_date FROM invoices WHERE invoice_id = ?');
            $st->execute([$invoiceId]);
            $i = $st->fetch(PDO::FETCH_ASSOC);
            if (!$i || !$i['customer_id']) return 'no_phone';
            return smsEventFire($pdo, 'invoice_issued', [
                'customer_id' => (int)$i['customer_id'], 'context_id' => $invoiceId, 'warehouse_id' => $i['warehouse_id'] ?: null, 'created_by' => $by,
                'dedupe_key' => "invoice_issued:$invoiceId",
                'vars' => ['invoice_no' => $i['invoice_number'], 'amount' => smsMoney($i['grand_total']),
                           'due_date' => $i['due_date'] ? date('d/m/Y', strtotime((string)$i['due_date'])) : '-'],
            ]);
        } catch (Throwable $e) {
            error_log('smsInvoiceIssued: ' . $e->getMessage());
            return 'error';
        }
    }
}

if (!function_exists('smsInvoicePaymentReceived')) {
    /**
     * payment_received for an invoice payment or a receipt across invoices (after commit).
     * $invoiceIds: the invoices it paid; balance = what is still owed on them.
     */
    function smsInvoicePaymentReceived(PDO $pdo, int $paymentId, string $paymentNumber, float $amount, array $invoiceIds, ?int $by = null): string
    {
        try {
            $ids = array_values(array_filter(array_map('intval', $invoiceIds)));
            if (!$ids) return 'no_phone';
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $st = $pdo->prepare("SELECT customer_id, MAX(warehouse_id) AS warehouse_id, GROUP_CONCAT(invoice_number ORDER BY invoice_id SEPARATOR ', ') AS nums,
                                        SUM(GREATEST(grand_total - COALESCE(paid_amount, 0), 0)) AS balance
                                   FROM invoices WHERE invoice_id IN ($ph) GROUP BY customer_id");
            $st->execute($ids);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
            if (count($rows) !== 1 || !$rows[0]['customer_id']) return 'no_phone';
            $r = $rows[0];
            return smsEventFire($pdo, 'payment_received', [
                'customer_id' => (int)$r['customer_id'], 'context_id' => $paymentId, 'warehouse_id' => $r['warehouse_id'] ?: null, 'created_by' => $by,
                'dedupe_key' => "payment_received:pay:$paymentId",
                'vars' => ['amount' => smsMoney($amount), 'reference' => count($ids) === 1 ? (string)$r['nums'] : $paymentNumber,
                           'balance' => smsMoney($r['balance']), 'date' => date('d/m/Y')],
            ]);
        } catch (Throwable $e) {
            error_log('smsInvoicePaymentReceived: ' . $e->getMessage());
            return 'error';
        }
    }
}

if (!function_exists('smsOnlineOrderEvent')) {
    /** online_order_accepted / online_order_ready for one online order (after commit). $to: 'accepted' | 'ready'. */
    function smsOnlineOrderEvent(PDO $pdo, int $orderId, string $to, ?int $by = null): string
    {
        try {
            $event = $to === 'ready' ? 'online_order_ready' : 'online_order_accepted';
            $st = $pdo->prepare('SELECT order_id, order_code, customer_id, customer_name, customer_phone, warehouse_id, subtotal FROM restaurant_online_orders WHERE order_id = ?');
            $st->execute([$orderId]);
            $o = $st->fetch(PDO::FETCH_ASSOC);
            if (!$o) return 'no_phone';
            $vars = ['order_no' => $o['order_code'], 'amount' => smsMoney($o['subtotal'])];
            if (trim((string)$o['customer_name']) !== '') $vars['customer_name'] = (string)$o['customer_name'];
            return smsEventFire($pdo, $event, [
                'customer_id' => (int)($o['customer_id'] ?? 0), 'phone' => (string)$o['customer_phone'], 'context_id' => $orderId,
                'warehouse_id' => $o['warehouse_id'] ?: null, 'created_by' => $by, 'dedupe_key' => "$event:$orderId", 'vars' => $vars,
            ]);
        } catch (Throwable $e) {
            error_log('smsOnlineOrderEvent: ' . $e->getMessage());
            return 'error';
        }
    }
}
