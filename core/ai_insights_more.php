<?php
/**
 * core/ai_insights_more.php — more read-only questions for the assistant (see core/ai_insights.php).
 *
 * Same contract as aiInsightRegistry(): name => description, params, run(args, PDO). Who may use
 * each one is decided in core/ai_access.php; every query here applies the project and shop scope
 * of the page that shows the same figures. Project costs come from the posted ledger.
 * Never returned: phone numbers, ID or bank details, one person's pay, or the reason for a leave.
 */

if (!function_exists('_aiRows')) {
    function _aiRows(PDO $pdo, string $sql, array $params = []): array
    {
        $s = $pdo->prepare($sql);
        $s->execute($params);
        return $s->fetchAll(PDO::FETCH_ASSOC);
    }
}

if (!function_exists('_aiNameArg')) {
    /** The name typed by the person, as a LIKE pattern, or null when none was given. */
    function _aiNameArg(array $a, string $key = 'name'): ?string
    {
        $v = $a[$key] ?? '';
        $v = is_scalar($v) ? trim(mb_substr((string)$v, 0, 100)) : '';
        return $v === '' ? null : '%' . addcslashes($v, '%_\\') . '%';
    }
}

if (!function_exists('_aiSupplierScope')) {
    /** Suppliers list rule: company-wide ones, plus those linked to the person's projects. Alias s. */
    function _aiSupplierScope(): string
    {
        if (_aiScope('s') === '') return '';
        $ids = array_filter(array_map('intval', (array)($_SESSION['scope']['projects'] ?? [])));
        $none = "(s.project_id IS NULL AND NOT EXISTS (SELECT 1 FROM supplier_projects x WHERE x.supplier_id = s.supplier_id))";
        if (!$ids) return " AND $none";
        $in = implode(',', $ids);
        return " AND ($none OR s.project_id IN ($in) OR EXISTS (SELECT 1 FROM supplier_projects x WHERE x.supplier_id = s.supplier_id AND x.project_id IN ($in)))";
    }
}

if (!function_exists('_aiOwedToSuppliersSql')) {
    /** Unpaid approved bills (alias si) — the same rule as the Payables Aging report. */
    function _aiOwedToSuppliersSql(): array
    {
        $left = "GREATEST(si.amount - COALESCE(si.wht_amount,0) - COALESCE(si.amount_paid,0), 0)";
        return [$left, "si.status IN ('approved','partial') AND $left > 0" . _aiScope('si') . _aiWhScope('si')];
    }
}

if (!function_exists('_aiProjectMoney')) {
    /**
     * Money per project from the posted ledger in [$f,$t]: project_id => category => amount.
     * Same signs as glProfitLoss().
     * @param int[] $ids
     */
    function _aiProjectMoney(PDO $pdo, array $ids, string $f, string $t): array
    {
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if (!$ids) return [];
        $rows = _aiRows($pdo, "
            SELECT je.project_id, at.category,
                   SUM(CASE WHEN jei.type = COALESCE(at.normal_side, 'debit') THEN jei.amount ELSE -jei.amount END) AS amt
              FROM journal_entry_items jei
              JOIN journal_entries je ON je.entry_id = jei.entry_id AND je.status = 'posted'
              JOIN accounts a         ON a.account_id = jei.account_id
              JOIN account_types at   ON at.type_id = a.account_type_id
             WHERE je.entry_date BETWEEN ? AND ? AND je.project_id IN (" . implode(',', $ids) . ")
               AND at.category IN ('revenue','other_income','cogs','expense','finance_cost')" . _aiJeScope() . "
          GROUP BY je.project_id, at.category", [$f, $t]);
        $out = [];
        foreach ($rows as $r) $out[(int)$r['project_id']][$r['category']] = (float)$r['amt'];
        return $out;
    }
}

if (!function_exists('_aiProjects')) {
    /** Projects this person may see, optionally by name or contract number. */
    function _aiProjects(PDO $pdo, ?string $like): array
    {
        $sql = "SELECT p.project_id, p.project_name, p.client_name, p.contract_sum, p.budget, p.status, p.start_date, p.deadline, p.progress_percent
                  FROM projects p WHERE 1=1" . _aiScope('p');
        $rows = _aiRows($pdo, $sql . ($like !== null ? " AND (p.project_name LIKE ? OR p.contract_number LIKE ?)" : '') . " ORDER BY p.project_id DESC",
                        $like !== null ? [$like, $like] : []);
        return $rows;
    }
}

if (!function_exists('_aiMoneyLine')) {
    /** Totals of one project from _aiProjectMoney(). */
    function _aiMoneyLine(array $m): array
    {
        $cost = ($m['cogs'] ?? 0) + ($m['expense'] ?? 0) + ($m['finance_cost'] ?? 0);
        $in   = ($m['revenue'] ?? 0) + ($m['other_income'] ?? 0);
        return ['total_costs' => round($cost, 2), 'income' => round($in, 2), 'profit' => round($in - $cost, 2)];
    }
}

if (!function_exists('_aiNoMatch')) {
    function _aiNoMatch(string $what, array $names = []): array
    {
        return ['found' => 0, 'note' => "No $what with that name is visible to this person. Say so, and suggest checking the spelling."]
             + ($names ? ['names_you_can_mention' => array_slice($names, 0, 15)] : []);
    }
}

if (!function_exists('aiInsightRegistryMore')) {
    function aiInsightRegistryMore(): array
    {
        $period = ['period' => 'as above', 'from' => 'optional', 'to' => 'optional'];
        return [
            // ── Projects ────────────────────────────────────────────────────────
            'project_expenses' => [
                'description' => 'Costs (expenses) of each project, or of ONE named project with its cost accounts, from the posted books; also income, profit and expenses still waiting for approval. All time unless a period is given.',
                'params' => ['project' => 'project name or contract number (optional)'] + $period,
                'run' => function (array $a, PDO $pdo) {
                    [$f, $t] = !empty($a['period']) || !empty($a['from']) ? _aiPeriod($a) : ['2000-01-01', date('Y-m-d')];
                    $like = _aiNameArg($a, 'project');
                    $ps = _aiProjects($pdo, $like);
                    if (!$ps) return $like !== null ? _aiNoMatch('project', array_column(_aiProjects($pdo, null), 'project_name')) : ['found' => 0];
                    $ids = array_map('intval', array_column($ps, 'project_id'));
                    $money = _aiProjectMoney($pdo, $ids, $f, $t);
                    $wait = [];
                    foreach (_aiRows($pdo, "SELECT e.project_id, SUM(e.amount) amt FROM expenses e
                                             WHERE e.status IN ('pending','reviewed') AND e.expense_date BETWEEN ? AND ? AND e.project_id IN (" . implode(',', $ids) . ")"
                                             . _aiWhScope('e') . " GROUP BY e.project_id", [$f, $t]) as $r) $wait[(int)$r['project_id']] = (float)$r['amt'];
                    $rows = []; $total = 0.0;
                    foreach ($ps as $p) {
                        $id = (int)$p['project_id'];
                        $m = _aiMoneyLine($money[$id] ?? []);
                        $total += $m['total_costs'];
                        $rows[] = ['project' => $p['project_name']] + $m + ['waiting_for_approval' => round($wait[$id] ?? 0, 2)];
                    }
                    usort($rows, fn($x, $y) => $y['total_costs'] <=> $x['total_costs']);
                    $out = ['period' => $f === '2000-01-01' ? 'all time' : "$f to $t", 'found' => count($rows), 'total_costs' => round($total, 2),
                            'projects' => array_slice($rows, 0, 20), 'note' => 'Costs are what is posted in the books. waiting_for_approval is NOT included in them.'];
                    if (count($ps) === 1) {
                        $pl = glProfitLoss($pdo, $f, $t, $ids[0], _aiJeScope());
                        $acc = array_merge($pl['cogs'], $pl['expense'], $pl['finance_cost']);
                        usort($acc, fn($x, $y) => $y['amount'] <=> $x['amount']);
                        $out['by_account'] = array_map(fn($l) => ['account' => $l['account_name'], 'amount' => $l['amount']], array_slice($acc, 0, 15));
                    }
                    return $out;
                },
            ],
            'project_details' => [
                'description' => 'One named project: status, progress, client, contract value, budget, deadline and days left.',
                'params' => ['project' => 'project name or contract number'],
                'run' => function (array $a, PDO $pdo) {
                    $like = _aiNameArg($a, 'project');
                    $ps = $like === null ? [] : _aiProjects($pdo, $like);
                    if (!$ps) return _aiNoMatch('project', array_column(_aiProjects($pdo, null), 'project_name'));
                    return ['found' => count($ps), 'projects' => array_map(fn($p) => [
                        'project' => $p['project_name'], 'status' => $p['status'], 'progress_percent' => (float)$p['progress_percent'], 'client' => $p['client_name'],
                        'contract_value' => (float)$p['contract_sum'], 'budget' => (float)$p['budget'], 'start' => $p['start_date'], 'deadline' => $p['deadline'],
                        'days_left' => $p['deadline'] ? (int)floor((strtotime($p['deadline']) - strtotime(date('Y-m-d'))) / 86400) : null,
                    ], array_slice($ps, 0, 5))];
                },
            ],

            // ── Selling ─────────────────────────────────────────────────────────
            'top_products' => [
                'description' => 'Best-selling products by quantity for a period (invoices plus shop sales).',
                'params' => ['limit' => 'default 5'] + $period,
                'run' => function (array $a, PDO $pdo) {
                    $n = max(1, min(20, (int)($a['limit'] ?? 5))); [$f, $t] = _aiPeriod($a);
                    // Two queries merged here: the item tables may not share one text collation.
                    $sold = array_merge(
                        _aiRows($pdo, "SELECT COALESCE(p.product_name, si.product_name) AS name, SUM(si.quantity) AS q, SUM(si.line_total) AS amt
                              FROM pos_sale_items si JOIN pos_sales ps ON ps.sale_id = si.sale_id LEFT JOIN products p ON p.product_id = si.product_id
                             WHERE DATE(ps.sale_date) BETWEEN ? AND ? AND ps.sale_status = 'completed'" . _aiScope('ps') . _aiWhScope('ps') . "
                          GROUP BY si.product_id, COALESCE(p.product_name, si.product_name)", [$f, $t]),
                        _aiRows($pdo, "SELECT COALESCE(p.product_name, NULLIF(ii.product_name, ''), ii.description) AS name, SUM(ii.quantity) AS q, SUM(ii.line_total) AS amt
                              FROM invoice_items ii JOIN invoices i ON i.invoice_id = ii.invoice_id LEFT JOIN products p ON p.product_id = ii.product_id
                             WHERE i.invoice_date BETWEEN ? AND ? AND i.status NOT IN ('cancelled','deleted')" . _aiScope('i') . _aiWhScope('i') . "
                          GROUP BY ii.product_id, COALESCE(p.product_name, NULLIF(ii.product_name, ''), ii.description)", [$f, $t]));
                    $by = [];
                    foreach ($sold as $r) {
                        $k = mb_strtolower(trim((string)$r['name']));
                        $by[$k] ??= ['name' => $r['name'], 'qty' => 0.0, 'sales' => 0.0];
                        $by[$k]['qty'] += (float)$r['q']; $by[$k]['sales'] += (float)$r['amt'];
                    }
                    usort($by, fn($x, $y) => [$y['qty'], $y['sales']] <=> [$x['qty'], $x['sales']]);
                    $rows = array_slice($by, 0, $n);
                    return ['period' => "$f to $t", 'top_products' => array_map(fn($r) => ['product' => $r['name'], 'quantity' => (float)$r['qty'], 'sales' => round((float)$r['sales'], 2)], $rows)];
                },
            ],
            'sales_by_shop' => [
                'description' => 'Sales total of each shop / warehouse for a period (invoices plus shop sales).',
                'params' => $period,
                'run' => function (array $a, PDO $pdo) {
                    [$f, $t] = _aiPeriod($a); [$u, $p] = _aiSalesRows($f, $t);
                    $rows = _aiRows($pdo, "SELECT w.warehouse_name AS shop, SUM(x.amt) sales, COUNT(*) n FROM ($u) x
                                             LEFT JOIN warehouses w ON w.warehouse_id = x.wid GROUP BY x.wid, w.warehouse_name ORDER BY sales DESC LIMIT 30", $p);
                    return ['period' => "$f to $t", 'shops' => array_map(fn($r) => ['shop' => $r['shop'] ?? t('No shop'), 'sales' => round((float)$r['sales'], 2), 'count' => (int)$r['n']], $rows)];
                },
            ],
            'sales_by_staff' => [
                'description' => 'Shop (POS) sales total of each staff member for a period.',
                'params' => $period,
                'run' => function (array $a, PDO $pdo) {
                    [$f, $t] = _aiPeriod($a);
                    $rows = _aiRows($pdo, "SELECT MAX(COALESCE(NULLIF(TRIM(CONCAT(COALESCE(u.first_name,''),' ',COALESCE(u.last_name,''))),''), u.username, ps.cashier_name)) AS name,
                                                  SUM(ps.grand_total) sales, COUNT(*) n
                                             FROM pos_sales ps LEFT JOIN users u ON u.user_id = ps.user_id
                                            WHERE DATE(ps.sale_date) BETWEEN ? AND ? AND ps.sale_status = 'completed'" . _aiScope('ps') . _aiWhScope('ps') . "
                                         GROUP BY ps.user_id ORDER BY sales DESC LIMIT 20", [$f, $t]);
                    return ['period' => "$f to $t", 'staff' => array_map(fn($r) => ['name' => $r['name'], 'sales' => round((float)$r['sales'], 2), 'count' => (int)$r['n']], $rows)];
                },
            ],
            'customer_info' => [
                'description' => 'One named customer: status, what they still owe and what they bought this year.',
                'params' => ['name' => 'customer name'],
                'run' => function (array $a, PDO $pdo) {
                    $like = _aiNameArg($a);
                    $cs = $like === null ? [] : _aiRows($pdo, "SELECT c.customer_id, c.customer_name, c.status FROM customers c
                        WHERE c.status <> 'deleted' AND (c.customer_name LIKE ? OR c.company_name LIKE ?)" . _aiScope('c') . " ORDER BY c.customer_name LIMIT 5", [$like, $like]);
                    if (!$cs) return _aiNoMatch('customer');
                    [$u, $p] = _aiSalesRows(date('Y-01-01'), date('Y-m-d'));
                    $out = [];
                    foreach ($cs as $c) {
                        $row = ['customer' => $c['customer_name'], 'status' => $c['status']];
                        $id = (int)$c['customer_id'];
                        if (aiInsightAllowed('top_debtors'))   $row['owes'] = round((float)_aiRows($pdo, "SELECT COALESCE(SUM(owed),0) v FROM (" . _aiBalances($pdo) . ") b WHERE b.cid = ?", [$id])[0]['v'], 2);
                        if (aiInsightAllowed('top_customers')) $row['bought_this_year'] = round((float)_aiRows($pdo, "SELECT COALESCE(SUM(amt),0) v FROM ($u) x WHERE x.cid = ?", array_merge($p, [$id]))[0]['v'], 2);
                        $out[] = $row;
                    }
                    return ['found' => count($out), 'customers' => $out];
                },
            ],

            // ── Stock ───────────────────────────────────────────────────────────
            'product_info' => [
                'description' => 'One named product: selling price and the stock in each shop / warehouse this person may see.',
                'params' => ['name' => 'product name, code or barcode'],
                'run' => function (array $a, PDO $pdo) {
                    $like = _aiNameArg($a);
                    $ps = $like === null ? [] : _aiRows($pdo, "SELECT p.product_id, p.product_name, p.selling_price, p.min_stock_level, p.is_service FROM products p
                        WHERE p.status = 'active' AND (p.product_name LIKE ? OR p.product_code LIKE ? OR p.sku LIKE ? OR p.barcode LIKE ?)" . _aiScope('p') . _aiWhScope('p') . "
                        ORDER BY p.product_name LIMIT 5", [$like, $like, $like, $like]);
                    if (!$ps) return _aiNoMatch('product');
                    $out = [];
                    foreach ($ps as $p) {
                        $row = ['product' => $p['product_name'], 'selling_price' => (float)$p['selling_price']];
                        if (!(int)$p['is_service']) {
                            $st = _aiRows($pdo, "SELECT w.warehouse_name AS shop, SUM(ps2.stock_quantity) q FROM product_stocks ps2 LEFT JOIN warehouses w ON w.warehouse_id = ps2.warehouse_id
                                                  WHERE ps2.product_id = ?" . _aiWhScope('ps2', true) . " GROUP BY ps2.warehouse_id, w.warehouse_name ORDER BY q DESC LIMIT 20", [(int)$p['product_id']]);
                            $row += ['stock_total' => (float)array_sum(array_column($st, 'q')), 'minimum' => (float)$p['min_stock_level'],
                                     'stock' => array_map(fn($r) => ['shop' => $r['shop'], 'quantity' => (float)$r['q']], $st)];
                        }
                        $out[] = $row;
                    }
                    return ['found' => count($out), 'products' => $out];
                },
            ],
            'stock_value' => [
                'description' => 'Value of the stock on hand at buying cost and at selling price (the same as the Inventory Report).',
                'params' => [],
                'run' => function (array $a, PDO $pdo) {
                    require_once __DIR__ . '/pos_nav.php';
                    require_once __DIR__ . '/restaurant_purchases.php';
                    $only = (!_aiNoUser() && posSimpleModeEnabled() && canView('restaurant_pos') && restaurantOnlyCompany($pdo)) ? ' AND ' . restaurantStockItemSql('p') : '';
                    $r = _aiRows($pdo, "SELECT COUNT(DISTINCT ps.product_id) n, COALESCE(SUM(ps.stock_quantity * p.cost_price),0) c, COALESCE(SUM(ps.stock_quantity * p.selling_price),0) s
                                          FROM product_stocks ps JOIN products p ON p.product_id = ps.product_id LEFT JOIN warehouses w ON w.warehouse_id = ps.warehouse_id
                                         WHERE p.status = 'active'" . $only . _aiWhScope('w'))[0];
                    return ['products' => (int)$r['n'], 'value_at_cost' => round((float)$r['c'], 2), 'value_at_selling_price' => round((float)$r['s'], 2)];
                },
            ],

            // ── Money out ───────────────────────────────────────────────────────
            'payables' => [
                'description' => 'What the company still owes suppliers and sub-contractors on approved bills, how much is overdue, and who is owed most.',
                'params' => ['limit' => 'default 5'],
                'run' => function (array $a, PDO $pdo) {
                    $n = max(1, min(20, (int)($a['limit'] ?? 5)));
                    [$left, $w] = _aiOwedToSuppliersSql();
                    $s = _aiRows($pdo, "SELECT COUNT(*) n, COALESCE(SUM($left),0) v, COALESCE(SUM(CASE WHEN COALESCE(si.due_date, si.date_raised) < CURDATE() THEN $left ELSE 0 END),0) o
                                          FROM supplier_invoices si WHERE $w")[0];
                    $top = _aiRows($pdo, "SELECT COALESCE(sc.supplier_name, s.supplier_name, 'Unknown') name, SUM($left) v FROM supplier_invoices si
                                            LEFT JOIN suppliers s ON s.supplier_id = si.supplier_id AND si.invoice_type = 'supplier'
                                            LEFT JOIN sub_contractors sc ON sc.supplier_id = si.supplier_id AND si.invoice_type = 'sub_contractor'
                                           WHERE $w GROUP BY 1 ORDER BY v DESC LIMIT $n");
                    return ['unpaid_bills' => (int)$s['n'], 'total_owed' => round((float)$s['v'], 2), 'overdue' => round((float)$s['o'], 2),
                            'top' => array_map(fn($r) => ['supplier' => $r['name'], 'owed' => round((float)$r['v'], 2)], $top)];
                },
            ],
            'supplier_info' => [
                'description' => 'One named supplier: status and what the company still owes them.',
                'params' => ['name' => 'supplier name'],
                'run' => function (array $a, PDO $pdo) {
                    $like = _aiNameArg($a);
                    $ss = $like === null ? [] : _aiRows($pdo, "SELECT s.supplier_id, s.supplier_name, s.status FROM suppliers s
                        WHERE s.status <> 'deleted' AND (s.supplier_name LIKE ? OR s.company_name LIKE ?)" . _aiSupplierScope() . " ORDER BY s.supplier_name LIMIT 5", [$like, $like]);
                    if (!$ss) return _aiNoMatch('supplier');
                    [$left, $w] = _aiOwedToSuppliersSql();
                    $see = aiInsightAllowed('payables');
                    return ['found' => count($ss), 'suppliers' => array_map(fn($s) => ['supplier' => $s['supplier_name'], 'status' => $s['status']]
                        + ($see ? ['we_owe' => round((float)_aiRows($pdo, "SELECT COALESCE(SUM($left),0) v FROM supplier_invoices si WHERE $w AND si.invoice_type = 'supplier' AND si.supplier_id = ?", [(int)$s['supplier_id']])[0]['v'], 2)] : []), $ss)];
                },
            ],
            'payment_vouchers_summary' => [
                'description' => 'Payment vouchers: number and value by status.',
                'params' => [],
                'run' => function (array $a, PDO $pdo) {
                    $sc = _aiNoUser() ? '' : scopeFilterSql('project', 'pv');
                    return ['by_status' => _aiRows($pdo, "SELECT pv.status, COUNT(*) n, COALESCE(SUM(pv.amount),0) value FROM payment_vouchers pv WHERE 1=1 $sc GROUP BY pv.status")];
                },
            ],

            // ── People ──────────────────────────────────────────────────────────
            'employee_info' => [
                'description' => 'One named employee: department, employment status and joining date. Pay, ID and contact details are never given.',
                'params' => ['name' => 'employee name'],
                'run' => function (array $a, PDO $pdo) {
                    $like = _aiNameArg($a);
                    $es = $like === null ? [] : _aiRows($pdo, "SELECT e.first_name, e.last_name, e.employment_status, COALESCE(d.department_name, e.department) dep, COALESCE(e.hire_date, e.joining_date) joined
                        FROM employees e LEFT JOIN departments d ON d.department_id = e.department_id
                       WHERE (CONCAT_WS(' ', e.first_name, NULLIF(e.middle_name,''), e.last_name) LIKE ? OR CONCAT_WS(' ', e.first_name, e.last_name) LIKE ?)" . _aiScope('e') . " LIMIT 5", [$like, $like]);
                    if (!$es) return _aiNoMatch('employee');
                    return ['found' => count($es), 'employees' => array_map(fn($e) => ['name' => trim($e['first_name'] . ' ' . $e['last_name']), 'department' => $e['dep'],
                            'employment_status' => $e['employment_status'], 'joined' => $e['joined']], array_slice($es, 0, 5))];
                },
            ],
            'attendance_today' => [
                'description' => 'Attendance recorded today: how many staff are present, absent, late and so on.',
                'params' => [],
                'run' => function (array $a, PDO $pdo) {
                    $sc = _aiScope('e');
                    return ['date' => date('Y-m-d'), 'active_staff' => (int)_aiRows($pdo, "SELECT COUNT(*) n FROM employees e WHERE e.status = 'active' $sc")[0]['n'],
                            'by_status' => _aiRows($pdo, "SELECT a.status, COUNT(*) n FROM attendance a JOIN employees e ON e.employee_id = a.employee_id WHERE a.attendance_date = CURDATE() $sc GROUP BY a.status ORDER BY n DESC")];
                },
            ],
            'staff_on_leave' => [
                'description' => 'Who is on approved leave today and until when.',
                'params' => [],
                'run' => function (array $a, PDO $pdo) {
                    $rows = _aiRows($pdo, "SELECT e.first_name, e.last_name, l.end_date FROM leaves l JOIN employees e ON e.employee_id = l.employee_id
                                            WHERE l.status = 'approved' AND CURDATE() BETWEEN l.start_date AND l.end_date" . _aiScope('e') . " ORDER BY l.end_date");
                    return ['on_leave_today' => count($rows), 'staff' => array_map(fn($r) => ['name' => trim($r['first_name'] . ' ' . $r['last_name']), 'until' => $r['end_date']], array_slice($rows, 0, 30))];
                },
            ],
            'contracts_expiring' => [
                'description' => 'Staff contracts ending in the next 60 days, or already past their end date.',
                'params' => [],
                'run' => function (array $a, PDO $pdo) {
                    $rows = _aiRows($pdo, "SELECT e.first_name, e.last_name, ec.end_date FROM employee_contracts ec JOIN employees e ON e.employee_id = ec.employee_id
                                            WHERE ec.status = 'active' AND ec.end_date IS NOT NULL AND DATEDIFF(ec.end_date, CURDATE()) <= 60" . _aiScope('e') . " ORDER BY ec.end_date");
                    return ['count' => count($rows), 'contracts' => array_map(fn($r) => ['name' => trim($r['first_name'] . ' ' . $r['last_name']), 'ends' => $r['end_date']], array_slice($rows, 0, 20))];
                },
            ],
            'meetings_upcoming' => [
                'description' => 'Scheduled meetings from today on (title, date and time).',
                'params' => [],
                'run' => function (array $a, PDO $pdo) {
                    return ['meetings' => _aiRows($pdo, "SELECT title, meeting_date AS date, start_time AS time FROM meetings WHERE status = 'scheduled' AND meeting_date >= CURDATE() ORDER BY meeting_date, start_time LIMIT 10")];
                },
            ],

            // ── Other modules ───────────────────────────────────────────────────
            'assets_summary' => [
                'description' => 'Company assets: number and purchase cost by status.',
                'params' => [],
                'run' => fn(array $a, PDO $pdo) => ['by_status' => _aiRows($pdo, "SELECT status, COUNT(*) n, COALESCE(SUM(cost),0) value FROM assets WHERE status <> 'deleted' GROUP BY status")],
            ],
            'tenders_summary' => [
                'description' => 'Tenders by status, and those whose submission deadline is in the next 30 days.',
                'params' => [],
                'run' => fn(array $a, PDO $pdo) => [
                    'by_status' => _aiRows($pdo, "SELECT status, COUNT(*) n FROM tenders GROUP BY status"),
                    'closing_soon' => _aiRows($pdo, "SELECT tender_no, LEFT(tender_description, 120) AS title, submission_deadline AS deadline FROM tenders
                                                      WHERE status NOT IN ('AWARDED','LOSS','END TENDER','cancelled') AND DATE(submission_deadline) BETWEEN CURDATE() AND CURDATE() + INTERVAL 30 DAY
                                                   ORDER BY submission_deadline LIMIT 10")],
            ],
            'crm_summary' => [
                'description' => 'CRM leads in each pipeline stage, with their value.',
                'params' => [],
                'run' => function (array $a, PDO $pdo) {
                    $rows = _aiRows($pdo, "SELECT COALESCE(ps.stage_name, 'No stage') stage, COUNT(*) n, COALESCE(SUM(cl.lead_value),0) value FROM crm_leads cl
                                             LEFT JOIN crm_pipeline_stages ps ON ps.stage_id = cl.pipeline_stage_id
                                            WHERE cl.status <> 'deleted'" . _aiScope('cl') . " GROUP BY ps.stage_id, ps.stage_name, ps.stage_order ORDER BY ps.stage_order");
                    return ['leads' => (int)array_sum(array_column($rows, 'n')), 'by_stage' => $rows];
                },
            ],
            'compliance_expiring' => [
                'description' => 'Compliance documents that expired or will expire in the next 60 days.',
                'params' => [],
                'run' => function (array $a, PDO $pdo) {
                    $rows = _aiRows($pdo, "SELECT document_name AS document, expiry_date AS expires FROM compliance_documents WHERE expiry_date IS NOT NULL AND DATEDIFF(expiry_date, CURDATE()) <= 60 ORDER BY expiry_date");
                    return ['count' => count($rows), 'documents' => array_slice($rows, 0, 20)];
                },
            ],
            'field_visits_summary' => [
                'description' => 'Customer visits for a period: visits, people met, trials given and how many joined (own visits only, unless administrator).',
                'params' => $period,
                'run' => function (array $a, PDO $pdo) {
                    require_once __DIR__ . '/field_reports.php';
                    [$f, $t] = _aiPeriod($a);
                    return ['period' => "$f to $t"] + frStats(frFetchVisits($pdo, $f, $t, _aiNoUser() ? null : frScopeUserId(null)));
                },
            ],

            // ── Restaurant ──────────────────────────────────────────────────────
            'restaurant_open_orders' => [
                'description' => 'Restaurant: tables with an order that is not paid yet.',
                'params' => [],
                'run' => function (array $a, PDO $pdo) {
                    require_once __DIR__ . '/restaurant_insights.php';
                    require_once __DIR__ . '/restaurant_access.php';
                    $rows = rdOpenOrders($pdo, rdRestaurantIds($pdo), 100);
                    $money = _aiNoUser() || raSeesMoney();
                    return ['open_orders' => count($rows)] + ($money ? ['total' => round((float)array_sum(array_column($rows, 'total_amount')), 2)] : [])
                         + ['orders' => array_map(fn($r) => ['table' => $r['table_number'], 'items' => (int)$r['item_count'], 'since' => substr((string)$r['held_at'], 0, 16)]
                            + ($money ? ['amount' => round((float)$r['total_amount'], 2)] : []), array_slice($rows, 0, 15))];
                },
            ],
            'restaurant_reservations' => [
                'description' => 'Restaurant: table reservations for today.',
                'params' => [],
                'run' => function (array $a, PDO $pdo) {
                    require_once __DIR__ . '/restaurant_insights.php';
                    $rows = _aiRows($pdo, "SELECT r.customer_name, r.reservation_time, r.party_size, t.table_number, r.status FROM restaurant_reservations r
                                             LEFT JOIN restaurant_tables t ON t.table_id = r.table_id
                                            WHERE r.warehouse_id IN (" . rdIn(rdRestaurantIds($pdo)) . ") AND DATE(r.reservation_time) = CURDATE() AND r.status IN ('booked','seated') ORDER BY r.reservation_time");
                    return ['reservations_today' => count($rows), 'list' => array_map(fn($r) => ['name' => $r['customer_name'], 'time' => substr((string)$r['reservation_time'], 11, 5),
                            'people' => (int)$r['party_size'], 'table' => $r['table_number'], 'status' => $r['status']], array_slice($rows, 0, 20))];
                },
            ],
            'restaurant_kitchen' => [
                'description' => 'Restaurant: orders waiting or being cooked in the kitchen now, by kitchen area.',
                'params' => [],
                'run' => function (array $a, PDO $pdo) {
                    require_once __DIR__ . '/restaurant_insights.php';
                    $k = rdKitchenLoad($pdo, rdRestaurantIds($pdo));
                    return ['in_kitchen' => $k['total'], 'areas' => $k['areas']];
                },
            ],
            'restaurant_best_dishes' => [
                'description' => 'Restaurant: dishes and drinks sold most, by number of plates, for a period.',
                'params' => ['limit' => 'default 5'] + $period,
                'run' => function (array $a, PDO $pdo) {
                    require_once __DIR__ . '/restaurant_insights.php';
                    $n = max(1, min(20, (int)($a['limit'] ?? 5))); [$f, $t] = _aiPeriod($a);
                    $rows = restaurantItemsSold($pdo, $f, $t, rdRestaurantIds($pdo));
                    return ['period' => "$f to $t", 'dishes' => array_map(fn($r) => ['dish' => $r['product_name'], 'sold' => (float)$r['qty']], array_slice($rows, 0, $n))];
                },
            ],
            'restaurant_waste' => [
                'description' => 'Restaurant: cooked food cancelled and stock spoiled in a period.',
                'params' => $period,
                'run' => function (array $a, PDO $pdo) {
                    require_once __DIR__ . '/restaurant_insights.php';
                    require_once __DIR__ . '/restaurant_cook_plan.php';
                    [$f, $t] = _aiPeriod($a); $in = rdIn(rdRestaurantIds($pdo));
                    $c = _aiRows($pdo, "SELECT p.product_name AS item, SUM(c.quantity) AS qty FROM restaurant_order_cancellations c LEFT JOIN products p ON p.product_id = c.product_id
                                         WHERE c.stage = 'after_kitchen' AND c.warehouse_id IN ($in) AND DATE(c.created_at) BETWEEN ? AND ? GROUP BY c.product_id, p.product_name ORDER BY qty DESC LIMIT 10", [$f, $t]);
                    $s = rcpReady($pdo) ? _aiRows($pdo, "SELECT p.product_name AS item, SUM(s.quantity) AS qty, s.unit FROM restaurant_spoilage s LEFT JOIN products p ON p.product_id = s.product_id
                                         WHERE s.warehouse_id IN ($in) AND DATE(s.created_at) BETWEEN ? AND ? GROUP BY s.product_id, p.product_name, s.unit ORDER BY qty DESC LIMIT 10", [$f, $t]) : [];
                    return ['period' => "$f to $t", 'cooked_then_cancelled' => $c, 'spoiled_stock' => $s];
                },
            ],
        ];
    }
}
