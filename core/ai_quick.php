<?php
/**
 * core/ai_quick.php — quick questions for "Ask Smart POS / Ask Smart BMS".
 *
 * One click, one real answer from this company's own data: no AI call, no cost, and it
 * works even when AI is not set up. A question appears only when aiInsightStatus() says
 * 'ok' (module on, company switch on, this person permitted), and the same check runs again
 * when the answer is asked for, so a tampered or stale page gets nothing extra.
 *
 * 'q'   question (English key of lang/sw.php)     'fn' data question in core/ai_insights.php
 * 'a'   its arguments                             'say' result → plain text ("- " starts a list line)
 * 're'  words that mean this question when it is typed and AI cannot answer (English | Swahili)
 */
require_once __DIR__ . '/ai_insights.php';

if (!function_exists('aqMoney')) {
    function aqMoney($v): string { return trim((string)getSetting('currency', 'TZS')) . ' ' . number_format((float)$v, abs((float)$v - round((float)$v)) >= 0.005 ? 2 : 0); }
}
if (!function_exists('aqNum')) {
    function aqNum($v): string { return rtrim(rtrim(number_format((float)$v, 2), '0'), '.'); }
}
if (!function_exists('aqDate')) {
    function aqDate($d): string { $x = $d ? strtotime((string)$d) : false; return $x ? date('d/m/Y', $x) : '-'; }
}
if (!function_exists('aqList')) {
    /** Heading plus list lines, or the "nothing yet" sentence. */
    function aqList(string $head, array $lines, string $none): string
    {
        return $lines ? '**' . $head . "**\n- " . implode("\n- ", $lines) : $none;
    }
}
if (!function_exists('aqTop')) {
    /** ['Name: value', …] from rows. */
    function aqTop(array $rows, string $name, callable $value): array
    {
        return array_map(fn($r) => (string)($r[$name] ?? '-') . ': ' . $value($r), $rows);
    }
}
if (!function_exists('aqStatus')) {
    /** by_status rows → lines. */
    function aqStatus(array $rows, string $col = 'status'): array
    {
        return array_map(fn($r) => t(ucfirst(str_replace('_', ' ', mb_strtolower((string)($r[$col] ?? '-'))))) . ': ' . (int)$r['n']
            . (isset($r['value']) && (float)$r['value'] > 0 ? ' (' . aqMoney($r['value']) . ')' : ''), $rows);
    }
}

if (!function_exists('aiQuickRegistry')) {
    function aiQuickRegistry(): array
    {
        $sales = fn($d) => $d['revenue'] > 0
            ? strtr(t('You sold {0}.'), ['{0}' => '**' . aqMoney($d['revenue']) . '**']) . "\n- " . t('Number of sales') . ': ' . ($d['invoice_count'] + $d['pos_sale_count'])
            : t('No sales recorded yet for this period.');
        $status = fn(string $head, string $none) => fn($d) => aqList(t($head), aqStatus($d['by_status']), t($none));
        return [
            'sales_today' => ['q' => 'How much have I sold today?', 'fn' => 'revenue', 'a' => ['period' => 'today'], 'say' => $sales, 're' => 'sold? today|sales today|today.?s sales|mauzo ya leo|nimeuza.*leo'],
            'sales_month' => ['q' => 'What are my sales this month?', 'fn' => 'revenue', 'a' => ['period' => 'this_month'], 'say' => $sales, 're' => '(sales|revenue|sold)|mauzo|mapato|nimeuza'],
            'profit_month' => ['q' => 'What is my profit this month?', 'fn' => 'profit', 'a' => ['period' => 'this_month'], 're' => 'profit|faida|hasara',
                'say' => fn($d) => strtr(t($d['profit'] < 0 ? 'This month you made a loss of {0}.' : 'Your profit this month is {0}.'), ['{0}' => '**' . aqMoney(abs($d['profit'])) . '**'])
                    . "\n- " . t('Sales') . ': ' . aqMoney($d['revenue'] + $d['other_income']) . "\n- " . t('Cost of goods sold') . ': ' . aqMoney($d['cost_of_goods_sold']) . "\n- " . t('Expenses') . ': ' . aqMoney($d['expenses'] + $d['finance_costs'])],
            'owes_me' => ['q' => 'Who owes me the most?', 'fn' => 'top_debtors', 'a' => ['limit' => 5], 're' => 'owe[sd]?.*me|debt|receivable|credit customer|deni|madeni|wanaonidai|nawadai',
                'say' => fn($d) => aqList(t('Customers who owe you the most'), aqTop($d['top_debtors'], 'customer', fn($r) => aqMoney($r['owed'])), t('No customer owes you money.'))],
            'expenses_month' => ['q' => 'How much did I spend this month?', 'fn' => 'expenses_total', 'a' => ['period' => 'this_month'], 're' => 'expense|spen[dt]|matumizi|gharama',
                'say' => fn($d) => $d['expenses'] + $d['finance_costs'] <= 0 ? t('No expenses recorded this month.')
                    : strtr(t('Expenses this month: {0}'), ['{0}' => '**' . aqMoney($d['expenses'] + $d['finance_costs']) . '**']) . "\n- " . implode("\n- ", aqTop(array_slice($d['by_account'], 0, 5), 'account', fn($r) => aqMoney($r['amount'])))],
            'low_stock' => ['q' => 'Which products are running low?', 'fn' => 'low_stock', 'a' => ['limit' => 10], 're' => 'low (on )?stock|running (low|out)|reorder|zinakaribia kuisha|zimeisha|pungufu',
                'say' => fn($d) => aqList(strtr(t('Products to restock: {0}'), ['{0}' => (string)$d['below_minimum_count']]), aqTop($d['items'], 'product', fn($r) => strtr(t('{0} left (minimum {1})'), ['{0}' => aqNum($r['stock']), '{1}' => aqNum($r['minimum'])])), t('No product is below its minimum stock.'))],
            'top_products' => ['q' => 'What are my best-selling products?', 'fn' => 'top_products', 'a' => ['limit' => 5, 'period' => 'this_month'], 're' => '(best|top|most).*(product|item|sell|sold)|bidhaa.*(zinazouzwa|bora)',
                'say' => fn($d) => aqList(t('Best sellers this month'), aqTop($d['top_products'], 'product', fn($r) => aqNum($r['quantity']) . ' (' . aqMoney($r['sales']) . ')'), t('No sales recorded yet for this period.'))],
            'top_customers' => ['q' => 'Who are my best customers?', 'fn' => 'top_customers', 'a' => ['limit' => 5, 'period' => 'this_year'], 're' => '(best|top).*customer|wateja bora',
                'say' => fn($d) => aqList(t('Best customers this year'), aqTop($d['top_customers'], 'customer', fn($r) => aqMoney($r['sales'])), t('No sales recorded yet for this period.'))],
            'sales_by_shop' => ['q' => 'Which shop sold the most this month?', 'fn' => 'sales_by_shop', 'a' => ['period' => 'this_month'], 're' => '(which|each|per|by).*(shop|branch|warehouse)|duka (gani|lipi)|kila duka',
                'say' => fn($d) => aqList(t('Sales by shop this month'), aqTop($d['shops'], 'shop', fn($r) => aqMoney($r['sales'])), t('No sales recorded yet for this period.'))],
            'sales_by_staff' => ['q' => 'Who sold the most today?', 'fn' => 'sales_by_staff', 'a' => ['period' => 'today'], 're' => '(who|staff|cashier|user).*(sold|sales)|muuzaji|nani.*(ameuza|kauza)',
                'say' => fn($d) => aqList(t('Sales by staff today'), aqTop($d['staff'], 'name', fn($r) => aqMoney($r['sales'])), t('No sales recorded yet today.'))],
            'stock_value' => ['q' => 'What is my stock worth?', 'fn' => 'stock_value', 'a' => [], 're' => 'stock.*(value|worth)|(value|worth).*stock|thamani.*(stoo|stoku|bidhaa)',
                'say' => fn($d) => strtr(t('Products in stock: {0}'), ['{0}' => (string)$d['products']]) . "\n- " . t('At buying price') . ': ' . aqMoney($d['value_at_cost']) . "\n- " . t('At selling price') . ': ' . aqMoney($d['value_at_selling_price'])],
            'approvals' => ['q' => 'What is waiting for my approval?', 'fn' => 'pending_approvals', 'a' => [], 're' => 'approv|idhini',
                'say' => function ($d) {
                    $n = ['purchase_orders_awaiting' => 'Purchase Orders', 'sales_orders_awaiting' => 'Sales Orders', 'quotations_awaiting' => 'Quotations', 'expenses_awaiting' => 'Expenses',
                          'payment_vouchers_awaiting' => 'Payment Vouchers', 'supplier_bills_awaiting' => 'Supplier bills', 'leave_requests_awaiting' => 'Leave requests'];
                    $l = []; foreach ($d as $k => $v) if ($v > 0) $l[] = t($n[$k]) . ': ' . $v;
                    return aqList(t('Waiting for approval'), $l, t('Nothing is waiting for approval.'));
                }],

            // ── Smart BMS modules ───────────────────────────────────────────────
            'project_costs' => ['q' => 'How much has each project spent?', 'fn' => 'project_expenses', 'a' => [], 're' => 'projects?.*(expense|cost|spen[dt]|profit)|(expense|cost|spen[dt]|profit).*project|(gharama|matumizi|faida).*mradi|(gharama|matumizi).*miradi|mradi.*(gharama|matumizi|tumia)',
                'say' => fn($d) => aqList(t('Project expenses to date'), aqTop(array_slice($d['projects'] ?? [], 0, 10), 'project', fn($r) => aqMoney($r['total_costs']) . ($r['waiting_for_approval'] > 0 ? ' (' . strtr(t('{0} waiting for approval'), ['{0}' => aqMoney($r['waiting_for_approval'])]) . ')' : '')), t('No projects yet.'))],
            'projects' => ['q' => 'How are my projects doing?', 'fn' => 'projects_summary', 'a' => [], 're' => 'project|mradi|miradi',
                'say' => fn($d) => !$d['project_count'] ? t('No projects yet.') : strtr(t('Projects: {0}, active: {1}, contract value: {2}.'), ['{0}' => (string)$d['project_count'], '{1}' => (string)$d['active_projects'], '{2}' => aqMoney($d['total_contract_value'])])
                    . "\n- " . implode("\n- ", array_map(fn($r) => $r['name'] . ': ' . t(ucfirst(str_replace('_', ' ', (string)$r['status']))), array_slice($d['projects'], 0, 8)))],
            'cash' => ['q' => 'How much money do I have in cash and bank?', 'fn' => 'cash_position', 'a' => [], 're' => 'cash|bank|fedha|benki',
                'say' => fn($d) => strtr(t('Total in cash and bank: {0}'), ['{0}' => '**' . aqMoney($d['total_cash']) . '**']) . ($d['accounts'] ? "\n- " . implode("\n- ", aqTop(array_slice($d['accounts'], 0, 10), 'account', fn($r) => aqMoney($r['balance']))) : '')],
            'overdue_invoices' => ['q' => 'Which invoices are overdue?', 'fn' => 'ar_aging_summary', 'a' => [], 're' => 'overdue|aging|ankara.*(zilizochelewa|zilizopita)',
                'say' => function ($d) {
                    $l = []; foreach (['1_30' => '1-30', '31_60' => '31-60', '61_90' => '61-90', 'over_90' => '90+'] as $k => $n) if ($d[$k] > 0) $l[] = strtr(t('{0} days late'), ['{0}' => $n]) . ': ' . aqMoney($d[$k]);
                    return aqList(t('Overdue invoices'), $l, t('No invoice is overdue.'));
                }],
            'invoices' => ['q' => 'How are my invoices this month?', 'fn' => 'invoice_status_counts', 'a' => ['period' => 'this_month'], 're' => 'invoice|ankara',
                'say' => fn($d) => aqList(t('Invoices this month'), aqStatus(array_map(fn($r) => $r + ['value' => $r['total']], $d['by_status'])), t('No invoices this month.'))],
            'we_owe' => ['q' => 'How much do we owe suppliers?', 'fn' => 'payables', 'a' => ['limit' => 5], 're' => '(we|i) owe|payable|supplier.*(owe|bill)|tunadaiwa|nadaiwa|wasambazaji.*(deni|dai)',
                'say' => fn($d) => $d['total_owed'] <= 0 ? t('You do not owe suppliers anything.') : strtr(t('You owe suppliers {0}, of which {1} is overdue.'), ['{0}' => '**' . aqMoney($d['total_owed']) . '**', '{1}' => aqMoney($d['overdue'])]) . "\n- " . implode("\n- ", aqTop($d['top'], 'supplier', fn($r) => aqMoney($r['owed'])))],
            'purchase_orders' => ['q' => 'What is the status of my purchase orders?', 'fn' => 'purchase_orders_summary', 'a' => [], 'say' => $status('Purchase Orders', 'No purchase orders yet.'), 're' => 'purchase order|\blpo\b|oda za (ununuzi|manunuzi)'],
            'quotations' => ['q' => 'What is the status of my quotations?', 'fn' => 'quotations_summary', 'a' => [], 'say' => $status('Quotations', 'No quotations yet.'), 're' => 'quotation|nukuu'],
            'sales_orders' => ['q' => 'What is the status of my sales orders?', 'fn' => 'sales_orders_summary', 'a' => [], 'say' => $status('Sales Orders', 'No sales orders yet.'), 're' => 'sales order|oda za mauzo'],
            'vouchers' => ['q' => 'What is the status of my payment vouchers?', 'fn' => 'payment_vouchers_summary', 'a' => [], 'say' => $status('Payment Vouchers', 'No payment vouchers yet.'), 're' => 'voucher|vocha'],
            'on_leave' => ['q' => 'Who is on leave today?', 'fn' => 'staff_on_leave', 'a' => [], 're' => 'on leave|likizo',
                'say' => fn($d) => aqList(t('On leave today'), aqTop($d['staff'], 'name', fn($r) => strtr(t('until {0}'), ['{0}' => aqDate($r['until'])])), t('Nobody is on leave today.'))],
            'attendance' => ['q' => 'How many staff are present today?', 'fn' => 'attendance_today', 'a' => [], 're' => 'attendance|present|absent|mahudhurio|wamefika',
                'say' => fn($d) => aqList(t('Attendance today'), aqStatus($d['by_status']), t('No attendance recorded today.'))],
            'staff_count' => ['q' => 'How many staff do I have?', 'fn' => 'employees_summary', 'a' => [], 're' => '(how many|number of).*(staff|employee|worker)|wafanyakazi (wangapi|ni)',
                'say' => fn($d) => strtr(t('You have {0} active staff.'), ['{0}' => '**' . $d['active_employees'] . '**'])],
            'payroll' => ['q' => 'How much is payroll this month?', 'fn' => 'payroll_summary', 'a' => ['period' => 'this_month'], 're' => 'payroll|salar|wage|mshahara|mishahara',
                'say' => fn($d) => !$d['payslips'] ? t('No payroll for this month yet.') : strtr(t('Payroll this month: {0} staff'), ['{0}' => (string)$d['payslips']]) . "\n- " . t('Gross pay') . ': ' . aqMoney($d['gross_total']) . "\n- " . t('Net pay') . ': ' . aqMoney($d['net_total'])],
            'contracts' => ['q' => 'Which staff contracts are ending soon?', 'fn' => 'contracts_expiring', 'a' => [], 're' => 'contracts?.*(end|expir)|mikataba',
                'say' => fn($d) => aqList(t('Contracts ending within 60 days'), aqTop($d['contracts'], 'name', fn($r) => aqDate($r['ends'])), t('No staff contract ends within 60 days.'))],
            'leads' => ['q' => 'How many leads do I have?', 'fn' => 'crm_summary', 'a' => [], 're' => '\bleads?\b|pipeline|\bcrm\b',
                'say' => fn($d) => aqList(t('Leads by stage'), aqStatus($d['by_stage'], 'stage'), t('No leads yet.'))],
            'tenders' => ['q' => 'Which tenders close soon?', 'fn' => 'tenders_summary', 'a' => [], 're' => 'tender|zabuni',
                'say' => fn($d) => aqList(t('Tenders closing within 30 days'), array_map(fn($r) => trim($r['tender_no'] . ' ' . $r['title']) . ': ' . aqDate($r['deadline']), $d['closing_soon']), t('No tender closes within 30 days.'))],
            'assets' => ['q' => 'What assets do we have?', 'fn' => 'assets_summary', 'a' => [], 'say' => $status('Assets', 'No assets recorded yet.'), 're' => '\bassets?\b|mali za kampuni'],
            'visits' => ['q' => 'How many customers did we visit this month?', 'fn' => 'field_visits_summary', 'a' => ['period' => 'this_month'], 're' => 'visit|tembelea|ziara',
                'say' => fn($d) => !$d['visits'] ? t('No customer visits this month.') : strtr(t('Visits this month: {0}'), ['{0}' => '**' . $d['visits'] . '**']) . "\n- " . t('People met') . ': ' . $d['people'] . "\n- " . t('Trials given') . ': ' . $d['trials'] . "\n- " . t('Joined') . ': ' . $d['joined']],
            'compliance' => ['q' => 'Which compliance documents expire soon?', 'fn' => 'compliance_expiring', 'a' => [], 're' => 'complian|licen[cs]e|leseni',
                'say' => fn($d) => aqList(t('Expired or expiring within 60 days'), aqTop($d['documents'], 'document', fn($r) => aqDate($r['expires'])), t('No document expires within 60 days.'))],
            'meetings' => ['q' => 'What meetings are coming up?', 'fn' => 'meetings_upcoming', 'a' => [], 're' => 'meeting|mkutano|mikutano|kikao',
                'say' => fn($d) => aqList(t('Coming meetings'), aqTop($d['meetings'], 'title', fn($r) => aqDate($r['date']) . ' ' . substr((string)$r['time'], 0, 5)), t('No meetings are planned.'))],

            // ── Restaurant ──────────────────────────────────────────────────────
            'open_orders' => ['q' => 'Which tables have not paid yet?', 'fn' => 'restaurant_open_orders', 'a' => [], 're' => 'tables?.*(open|paid|pay|order)|open (order|bill)|meza.*(hazijalip|haijalip|lipa)|bili',
                'say' => fn($d) => aqList(strtr(t('Tables with an open bill: {0}'), ['{0}' => (string)$d['open_orders']]) . (isset($d['total']) ? ' (' . aqMoney($d['total']) . ')' : ''),
                    array_map(fn($r) => t('Table') . ' ' . $r['table'] . ': ' . (isset($r['amount']) ? aqMoney($r['amount']) : strtr(t('{0} items'), ['{0}' => (string)$r['items']])), $d['orders']), t('No table has an open bill.'))],
            'kitchen' => ['q' => 'How many orders are in the kitchen?', 'fn' => 'restaurant_kitchen', 'a' => [], 're' => 'kitchen|jikoni',
                'say' => fn($d) => !$d['in_kitchen'] ? t('The kitchen has no waiting orders.') : aqList(strtr(t('Orders in the kitchen: {0}'), ['{0}' => (string)$d['in_kitchen']]), aqTop($d['areas'], 'name', fn($r) => (string)$r['n']), '')],
            'best_dishes' => ['q' => 'Which dishes sell the most?', 'fn' => 'restaurant_best_dishes', 'a' => ['limit' => 5, 'period' => 'this_month'], 're' => 'dish|food|menu|chakula|vyakula',
                'say' => fn($d) => aqList(t('Best-selling dishes this month'), aqTop($d['dishes'], 'dish', fn($r) => aqNum($r['sold'])), t('No sales recorded yet for this period.'))],
            'reservations' => ['q' => 'Who has reserved a table today?', 'fn' => 'restaurant_reservations', 'a' => [], 're' => 'reserv|booking|booked|weka nafasi|nafasi',
                'say' => fn($d) => aqList(t('Reservations today'), array_map(fn($r) => $r['time'] . ' ' . $r['name'] . ', ' . strtr(t('{0} people'), ['{0}' => (string)$r['people']]) . ($r['table'] ? ', ' . t('Table') . ' ' . $r['table'] : ''), $d['list']), t('No reservations today.'))],
            'waste' => ['q' => 'What food was wasted this month?', 'fn' => 'restaurant_waste', 'a' => ['period' => 'this_month'], 're' => 'wast|spoil|haribika|taka',
                'say' => fn($d) => aqList(t('Waste this month'), array_merge(aqTop($d['cooked_then_cancelled'], 'item', fn($r) => aqNum($r['qty']) . ' (' . t('cooked, then cancelled') . ')'),
                    aqTop($d['spoiled_stock'], 'item', fn($r) => trim(aqNum($r['qty']) . ' ' . $r['unit']) . ' (' . t('spoiled') . ')')), t('No waste recorded this month.'))],
        ];
    }
}

if (!function_exists('aiQuickOrder')) {
    /** The most useful first, per product: 'rest' | 'shop' | 'bms'. */
    function aiQuickOrder(string $product): array
    {
        return [
            'rest' => ['sales_today', 'open_orders', 'best_dishes', 'kitchen', 'owes_me', 'expenses_month', 'profit_month', 'low_stock', 'reservations', 'waste', 'sales_by_staff', 'sales_month', 'sales_by_shop', 'stock_value', 'approvals'],
            'shop' => ['sales_today', 'owes_me', 'low_stock', 'expenses_month', 'profit_month', 'top_products', 'sales_by_shop', 'sales_by_staff', 'stock_value', 'open_orders', 'best_dishes', 'sales_month', 'top_customers', 'approvals', 'kitchen', 'reservations', 'waste'],
            'bms'  => ['sales_month', 'project_costs', 'owes_me', 'cash', 'approvals', 'we_owe', 'expenses_month', 'profit_month', 'low_stock', 'on_leave', 'projects', 'overdue_invoices', 'purchase_orders', 'leads', 'payroll', 'tenders',
                       'visits', 'attendance', 'invoices', 'quotations', 'sales_orders', 'vouchers', 'contracts', 'compliance', 'assets', 'meetings', 'top_products', 'top_customers', 'sales_by_shop', 'sales_by_staff', 'stock_value', 'staff_count', 'sales_today'],
        ][$product] ?? [];
    }
}

if (!function_exists('aiQuickProduct')) {
    function aiQuickProduct(): string
    {
        global $pdo;
        require_once __DIR__ . '/pos_nav.php';
        if (!posSimpleModeEnabled()) return 'bms';
        return _aiRestaurantOn() && canView('restaurant_pos') && restaurantOnlyCompany($pdo) ? 'rest' : 'shop';
    }
}

if (!function_exists('aiQuickList')) {
    /**
     * The quick questions this person may use now: those about the page they are on first
     * (at most two), then the most useful for their product.
     * @return array<int,array{key:string,q:string}>
     */
    function aiQuickList(?string $pageKey = null): array
    {
        $reg = aiQuickRegistry();
        $keys = aiQuickOrder(aiQuickProduct());
        foreach (array_keys($reg) as $k) if (!in_array($k, $keys, true)) $keys[] = $k;   // anything not ranked still shows, last
        $keys = array_values(array_filter($keys, fn($k) => aiInsightAllowed($reg[$k]['fn'])));
        if ($pageKey) {
            $rules = aiInsightRules();
            $here = array_slice(array_values(array_filter($keys, function ($k) use ($reg, $rules, $pageKey) {
                $r = $rules[$reg[$k]['fn']];
                $on = $r['on'] ?? [];
                foreach ($r['pages'] ?? [] as $p) $on = array_merge($on, explode('+', $p));
                return in_array($pageKey, $on, true);
            })), 0, 2);
            $keys = array_values(array_unique(array_merge($here, $keys)));
        }
        return array_map(fn($k) => ['key' => $k, 'q' => t($reg[$k]['q'])], $keys);
    }
}

if (!function_exists('aiQuickAnswer')) {
    /** @return array{ok:bool,text:string,reason?:string} */
    function aiQuickAnswer(string $key, array $args = []): array
    {
        $def = aiQuickRegistry()[$key] ?? null;
        if ($def === null) return ['ok' => false, 'reason' => 'unknown', 'text' => t('I cannot answer that yet.')];
        $r = aiRunInsight($def['fn'], $args + $def['a']);   // checks module, switch and permission again
        if (!$r['ok']) return ['ok' => false, 'reason' => $r['reason'] ?? 'error', 'text' => (string)$r['error']];
        try {
            return ['ok' => true, 'text' => $def['say']($r['data'])];
        } catch (Throwable $e) {
            error_log('aiQuickAnswer ' . $key . ': ' . $e->getMessage());
            return ['ok' => false, 'reason' => 'error', 'text' => t('Could not get that answer right now. Please try again.')];
        }
    }
}

if (!function_exists('aiQuickMatch')) {
    /** The quick question a typed question means, for when AI cannot answer. Specific ones are tried first. */
    function aiQuickMatch(string $text): ?string
    {
        $reg = aiQuickRegistry();
        $first = ['project_costs', 'open_orders', 'kitchen', 'reservations', 'waste', 'we_owe', 'owes_me', 'sales_by_staff', 'sales_by_shop', 'best_dishes', 'top_products', 'top_customers', 'overdue_invoices',
                  'purchase_orders', 'sales_orders', 'stock_value', 'low_stock', 'sales_today', 'projects'];
        $refused = null;
        foreach (array_unique(array_merge($first, array_keys($reg))) as $k) {
            if (!preg_match('~' . $reg[$k]['re'] . '~iu', $text)) continue;
            if (aiInsightAllowed($reg[$k]['fn'])) return $k;
            $refused ??= $k;    // keep looking for one this person may use, else explain why not
            if (in_array($k, ['project_costs', 'we_owe', 'owes_me'], true)) return $k;   // never swap these for a more general figure
        }
        return $refused;
    }
}

if (!function_exists('aiQuickTyped')) {
    /**
     * Answer a typed question without AI, or null when nothing fits. The question it was taken for is
     * shown first, so a general figure is never mistaken for a narrower one. When the text names one of
     * the person's own projects, the answer is about that project only.
     */
    function aiQuickTyped(string $text): ?array
    {
        global $pdo;
        $key = aiQuickMatch($text);
        if (($key === null || in_array($key, ['project_costs', 'projects', 'expenses_month', 'profit_month'], true)) && aiInsightAllowed('project_expenses')) {
            $names = array_filter(array_column(_aiProjects($pdo, null), 'project_name'), fn($n) => mb_strlen(trim((string)$n)) >= 3 && mb_stripos($text, trim((string)$n)) !== false);
            if ($names) {
                usort($names, fn($a, $b) => mb_strlen($b) <=> mb_strlen($a));   // the fullest name wins
                return aiQuickAnswer('project_costs', ['project' => trim($names[0])]) + ['key' => 'project_costs'];
            }
        }
        if ($key === null) return null;
        $r = aiQuickAnswer($key) + ['key' => $key];
        if ($r['ok']) $r['text'] = t(aiQuickRegistry()[$key]['q']) . "\n" . $r['text'];
        return $r;
    }
}
