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

if (!function_exists('smsCompanyLang')) {
    /** The language customer messages go out in: the company's choice, else Swahili for Smart POS, English otherwise. */
    function smsCompanyLang(PDO $pdo): string
    {
        $v = smsSettingFresh($pdo, 'sms_lang');
        if ($v === 'en' || $v === 'sw') return $v;
        return (function_exists('posSimpleModeEnabled') && posSimpleModeEnabled()) ? 'sw' : 'en';
    }
}

if (!function_exists('smsCompanyProducts')) {
    /** Which event products apply to this company: Smart POS → retail/restaurant; full BMS → all. */
    function smsCompanyProducts(): array
    {
        if (function_exists('posSimpleModeEnabled') && posSimpleModeEnabled()) return ['retail', 'restaurant'];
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
