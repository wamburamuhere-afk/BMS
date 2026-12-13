<?php
require_once __DIR__ . '/core/i18n_boot.php'; // t() safety net (see core/i18n_boot.php)
// helpers.php

// Company operating currency (TZS default; KES/BIF/RWF/SSP/USD) — used by format_currency() below.
require_once __DIR__ . '/core/currency.php';

function calculateTotalInterest($amount, $rate, $term, $formula) {
    switch ($formula) {
        case 'Flat Rate':
            return $amount * ($rate / 100) * ($term / 12);

        case 'Reducing Balance':
        case 'EMI':
        default:
            $monthlyRate = $rate / 100 / 12;
            if ($monthlyRate == 0) return 0; // no interest case
            $emi = ($amount * $monthlyRate) / (1 - pow(1 + $monthlyRate, -$term));
            $totalPayment = $emi * $term;
            return $totalPayment - $amount;
    }
}

function addMonthsWithAnchor(DateTime $date, int $months, int $anchorDay): DateTime
{
    // Always move from first of month to avoid overflow
    $base = new DateTime($date->format('Y-m-01'));
    $base->add(new DateInterval("P{$months}M"));

    $lastDay = (int)$base->format('t');

    // Use anchor day if possible, otherwise last day of month
    $day = min($anchorDay, $lastDay);

    $base->setDate(
        (int)$base->format('Y'),
        (int)$base->format('m'),
        $day
    );

    return $base;
}

function createRepaymentSchedule(
    $pdo,
    $loan_id,
    $amount,
    $rate,
    $term, // months
    $repayment_cycle_id,
    $start_date,
    $formula,
    $grace_period = 0
) {
    if (!is_numeric($amount) || $amount <= 0) {
        throw new Exception(t('Invalid loan amount'));
    }

    // Normalize rate
    $rate = str_replace(['%', 'M', 'P'], '', (string)$rate);
    if (!is_numeric($rate)) {
        throw new Exception(t('Invalid interest rate'));
    }
    $rate = (float)$rate;
    if ($rate > 1) $rate /= 100;

    if (!is_numeric($term) || $term <= 0) {
        throw new Exception(t('Invalid loan term'));
    }

    // Get repayment cycle
    $stmt = $pdo->prepare("SELECT cycle FROM repayment_cycles WHERE id = ?");
    $stmt->execute([$repayment_cycle_id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row) {
        throw new Exception(t('Invalid repayment cycle'));
    }

    $cycle = strtolower($row['cycle']);

    // Anchor date
    $start = new DateTime($start_date);
    $anchorDay = (int)$start->format('d'); // NEVER changes
    $balance = (float)$amount;

    /**
     * SAFE MONTH ADDER WITH ANCHOR DAY
     */
    $addMonthsWithAnchor = function (DateTime $date, int $months) use ($anchorDay) {
        $base = new DateTime($date->format('Y-m-01'));
        $base->add(new DateInterval("P{$months}M"));

        $lastDay = (int)$base->format('t');
        $day = min($anchorDay, $lastDay);

        $base->setDate(
            (int)$base->format('Y'),
            (int)$base->format('m'),
            $day
        );

        return $base;
    };

    /**
     * NUMBER OF PAYMENTS (FINANCIAL LOGIC)
     */
    switch ($cycle) {
        case 'weekly':
            $num_payments = $term * 4;
            $stepDays = 7;
            $stepMonths = 0;
            break;

        case 'bi-weekly':
            $num_payments = $term * 2;
            $stepDays = 14;
            $stepMonths = 0;
            break;

        case 'monthly':
            $num_payments = $term;
            $stepMonths = 1;
            $stepDays = 0;
            break;

        case 'quarterly':
            $num_payments = ceil($term / 3);
            $stepMonths = 3;
            $stepDays = 0;
            break;

        case 'semi-annual':
            $num_payments = ceil($term / 6);
            $stepMonths = 6;
            $stepDays = 0;
            break;

        case 'annual':
            $num_payments = ceil($term / 12);
            $stepMonths = 12;
            $stepDays = 0;
            break;

        default:
            throw new Exception(t('Unsupported repayment cycle'));
    }

    /**
     * INTEREST RATE PER PERIOD
     */
    $monthlyRate = $rate / 12;

    if ($stepDays > 0) {
        // Financial weeks
        $periodicRate = $monthlyRate * ($stepDays / 28); // 4 weeks = 28 days
    } else {
        $periodicRate = $monthlyRate * $stepMonths;
    }

    /**
     * FIRST PAYMENT DATE
     */
    if ($stepDays > 0) {
        $payment_date = clone $start;
        $payment_date->add(new DateInterval("P{$stepDays}D"));
    } else {
        $payment_date = $addMonthsWithAnchor($start, $stepMonths);
    }

    if ($grace_period > 0) {
        $payment_date->add(new DateInterval("P{$grace_period}D"));
    }

    /**
     * PAYMENT AMOUNT
     */
    if ($formula === 'Flat Rate') {
        $principal = $amount / $num_payments;
        $flat_interest = ($amount * $rate * ($term / 12)) / $num_payments;
        $payment_amount = $principal + $flat_interest;
    } else {
        $payment_amount = ($amount * $periodicRate) /
            (1 - pow(1 + $periodicRate, -$num_payments));
    }

    /**
     * INSERT STATEMENT
     */
    $stmt = $pdo->prepare("
        INSERT INTO loan_repayment_schedule (
            loan_id,
            payment_number,
            due_date,
            principal_amount,
            interest_amount,
            total_amount,
            remaining_balance,
            status,
            created_at
        ) VALUES (?, ?, ?, ?, ?, ?, ?, 'pending', NOW())
    ");

    /**
     * GENERATE SCHEDULE
     */
    for ($i = 1; $i <= $num_payments; $i++) {

        if ($formula === 'Flat Rate') {
            $interest = $flat_interest;
            $principal_payment = $principal;
        } else {
            $interest = $balance * $periodicRate;
            $principal_payment = $payment_amount - $interest;
        }

        if ($i === $num_payments) {
            $principal_payment = $balance;
            $payment_amount = $principal_payment + $interest;
        }

        $remaining_balance = $balance - $principal_payment;

        $stmt->execute([
            $loan_id,
            $i,
            $payment_date->format('Y-m-d'),
            round($principal_payment, 2),
            round($interest, 2),
            round($payment_amount, 2),
            round($remaining_balance, 2)
        ]);

        // Next due date
        if ($stepDays > 0) {
            $payment_date->add(new DateInterval("P{$stepDays}D"));
        } else {
            $payment_date = $addMonthsWithAnchor($payment_date, $stepMonths);
        }

        $balance = $remaining_balance;
    }

    return true;
}

// ── CSRF ────────────────────────────────────────────────────────────────────
function csrf_token() {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrf_check() {
    $token = $_POST['_csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!hash_equals($_SESSION['csrf_token'] ?? '', $token)) {
        http_response_code(419);
        if (!headers_sent()) header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => t('Invalid CSRF token. Please refresh and try again.')]);
        exit;
    }
}
// ────────────────────────────────────────────────────────────────────────────

/**
 * Check whether a new/edited received-invoice amount would push the cumulative
 * invoiced total above the PO's grand_total.
 *
 * @param  PDO       $pdo
 * @param  int       $po_id       PO being invoiced against
 * @param  float     $new_amount  Proposed invoice amount
 * @param  int|null  $exclude_id  Invoice ID to exclude from the SUM (when editing)
 * @return array{ok:bool, message:string, po_total:float, invoiced:float, after:float}
 */
function ri_check_po_cap(PDO $pdo, int $po_id, float $new_amount, ?int $exclude_id = null): array {
    $po = $pdo->prepare("SELECT order_number, grand_total FROM purchase_orders WHERE purchase_order_id = ?");
    $po->execute([$po_id]);
    $poRow = $po->fetch(PDO::FETCH_ASSOC);
    if (!$poRow) {
        return ['ok' => false, 'message' => t('Linked PO not found'), 'po_total' => 0, 'invoiced' => 0, 'after' => 0];
    }
    $sql    = "SELECT COALESCE(SUM(amount),0) FROM supplier_invoices WHERE po_id = ? AND status != 'deleted'";
    $params = [$po_id];
    if ($exclude_id !== null && $exclude_id > 0) { $sql .= " AND id != ?"; $params[] = $exclude_id; }
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $invoiced = (float)$st->fetchColumn();
    $total    = (float)$poRow['grand_total'];
    $after    = $invoiced + $new_amount;

    if ($after > $total + 0.001) {
        $over = $after - $total;
        $fmt  = fn($n) => 'TZS ' . number_format($n, 0);
        return [
            'ok'       => false,
            'message'  => strtr(t('This invoice ({0}) plus previous invoices ({1}) totals {2}, which exceeds PO {3} total of {4} by {5}. Return the invoice to the supplier for correction.'), ['{0}' => $fmt($new_amount), '{1}' => $fmt($invoiced), '{2}' => $fmt($after), '{3}' => $poRow['order_number'], '{4}' => $fmt($total), '{5}' => $fmt($over)]),
            'po_total' => $total,
            'invoiced' => $invoiced,
            'after'    => $after,
        ];
    }
    return ['ok' => true, 'message' => '', 'po_total' => $total, 'invoiced' => $invoiced, 'after' => $after];
}

/**
 * PO billing summary — how much of a PO has been invoiced and how much remains.
 * Single source of truth for the "billed / remaining" indicator and for deciding
 * what a PO→invoice conversion should bill. Uses the SAME rule as the cap
 * (status != 'deleted', i.e. every live supplier invoice — pending or approved —
 * counts; only deleted/cancelled is excluded).
 *
 * @return array{po_total:float, billed:float, remaining:float,
 *                billing_status:string, billed_pct:float}
 *         billing_status ∈ {not_billed, partly_billed, fully_billed}
 */
function ri_po_billing(PDO $pdo, int $po_id): array {
    $st = $pdo->prepare("SELECT grand_total FROM purchase_orders WHERE purchase_order_id = ?");
    $st->execute([$po_id]);
    $total = (float)($st->fetchColumn() ?: 0);

    $bs = $pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM supplier_invoices WHERE po_id = ? AND status != 'deleted'");
    $bs->execute([$po_id]);
    $billed = (float)$bs->fetchColumn();

    $remaining = round($total - $billed, 2);
    if ($remaining < 0) $remaining = 0.0;   // over-billed safety (the cap should prevent this)

    $status = ($billed <= 0.001)
        ? 'not_billed'
        : (($remaining <= 0.001) ? 'fully_billed' : 'partly_billed');

    return [
        'po_total'       => round($total, 2),
        'billed'         => round($billed, 2),
        'remaining'      => $remaining,
        'billing_status' => $status,
        'billed_pct'     => $total > 0 ? round($billed / $total * 100, 1) : 0.0,
    ];
}

function logActivity($pdo, $user_id, $action, $description = null) {
    $stmt = $pdo->prepare("
        INSERT INTO activity_logs (user_id, action, ip_address, user_agent, description, created_at)
        VALUES (?, ?, ?, ?, ?, NOW())
    ");
    
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    $agent = $_SERVER['HTTP_USER_AGENT'] ?? 'unknown';
    
    $stmt->execute([$user_id, $action, $ip, $agent, $description]);
}

/**
 * Log audit trail
 * @param PDO $pdo Database connection
 * @param int $user_id User ID
 * @param string $action Action performed
 * @param array $data Additional data (entity_type, entity_id, old_values, new_values)
 * @return bool Success status
 */
function logAudit($pdo, $user_id, $action, $data = []) {
    try {
        $ip_address = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
        $user_agent = $_SERVER['HTTP_USER_AGENT'] ?? 'unknown';
        
        $stmt = $pdo->prepare("
            INSERT INTO audit_logs (
                user_id, action, activity_type, entity_type, entity_id, 
                description, old_values, new_values, ip_address, user_agent, created_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
        ");
        
        return $stmt->execute([
            $user_id,
            $action,
            $data['activity_type'] ?? $action, // Fallback to action if activity_type not provided
            $data['entity_type'] ?? null,
            $data['entity_id'] ?? null,
            $data['description'] ?? null,
            isset($data['old_values']) ? json_encode($data['old_values']) : null,
            isset($data['new_values']) ? json_encode($data['new_values']) : null,
            $ip_address,
            $user_agent
        ]);
        
    } catch (PDOException $e) {
        // Fallback to error log if audit logging fails
        error_log("Audit log failed: " . $e->getMessage());
        return false;
    }
}

function generateReceipt($payment_id) {
    return "receipts/receipt_$payment_id.pdf";
}

function get_status_badge($status) {
    switch (strtolower($status ?? '')) {
        case 'awarded':
        case 'opening':
        case 'evaluation':
        case 'active':
        case 'approved':
        case 'completed':
        case 'success':
        case 'present':
            return 'success';
        case 'pending':
        case 'waiting':
        case 'invitation':
        case 'submission':
        case 'post-qualification':
        case 'negotiation':
        case 'suspended':
        case 'probation':
            return 'info';
        case 'loss':
        case 'end tender':
        case 'rejected':
        case 'cancelled':
        case 'absent':
            return 'danger';
        case 'inactive':
        case 'draft':
        case 'closed':
        case 'resigned':
        case 'contract':
        case 'holiday':
        case 'other':
            return 'secondary';
        case 'void':
        case 'disputed':
            return 'danger';
        case 'paid':
        case 'info':
        case 'on_leave':
        case 'taken':
        case 'half_day':
        case 'reversed':
            return 'info';
        case 'partial':
        case 'partially_paid':
        case 'partially_delivered':
        case 'processing':
        case 'received':
        case 'leave':
            return 'primary';
        case 'ordered':
            return 'info';
        case 'maintenance':
        case 'late':
            return 'warning';
        case 'disposed':
        case 'written_off':
            return 'danger';
        case 'delivered':
        case 'shipped':
        case 'posted':
        case 'reconciled':
            return 'success';
        case 'weekend':
            return 'dark';
        default:
            return 'secondary';
    }
}

function get_attendance_badge($status) {
    switch ($status) {
        case 'present': return 'success';
        case 'absent': return 'danger';
        case 'late': return 'warning';
        case 'half_day': return 'info';
        case 'leave': return 'primary';
        case 'holiday': return 'secondary';
        case 'weekend': return 'dark';
        default: return 'secondary';
    }
}

function get_type_badge($type) {
    switch (strtolower($type ?? '')) {
        case 'annual': return 'primary';
        case 'sick': return 'info';
        case 'maternity': return 'success';
        case 'paternity': return 'primary';
        case 'casual': return 'warning';
        case 'emergency': return 'danger';
        case 'study': return 'dark';
        case 'unpaid': return 'secondary';
        default: return 'secondary';
    }
}

function calculate_leave_days($start_date, $end_date) {
    if (empty($start_date) || empty($end_date)) return 0;
    
    $start = new DateTime($start_date);
    $end = new DateTime($end_date);
    $end->modify('+1 day'); // Include end date
    
    $interval = $start->diff($end);
    return $interval->days;
}

function calculate_age($birth_date) {
    if (empty($birth_date)) return 'N/A';
    $birth = new DateTime($birth_date);
    $today = new DateTime();
    $age = $today->diff($birth);
    return $age->y;
}

function format_phone($phone) {
    $phone = preg_replace('/[^0-9]/', '', $phone);
    if (strlen($phone) == 9) {
        return '255' . $phone;
    }
    return $phone;
}

function get_variance_color($variance) {
    if ($variance > 0) return 'success'; // Under budget
    if ($variance < 0) return 'danger';  // Over budget
    return 'info'; // On budget
}

// $currency omitted (245 of 248 call sites) → the company's operating currency, so a
// TZS company still gets exactly "TSh 1,234.00". An explicit code keeps working as before.
function format_currency($amount, $currency = null) {
    return bmsCurrencySymbol($currency === null || $currency === '' ? null : (string)$currency)
        . number_format((float)$amount, 2);
}

function safe_output($value, $default = 'N/A') {
    return ($value !== null && $value !== '') ? htmlspecialchars((string)$value) : $default;
}

function format_date($date, $format = 'd M Y') {
    if (!$date) return 'N/A';
    return date($format, strtotime($date));
}

if (!function_exists('generate_receipt_number')) {
    function generate_receipt_number() {
        return 'RCP-' . date('Ymd') . '-' . rand(1000, 9999);
    }
}

if (!function_exists('format_number')) {
    function format_number($number, $decimals = 2) {
        return number_format((float)$number, $decimals);
    }
}

if (!function_exists('format_qty')) {
    /** A quantity as it was entered: 1 → "1", 1.5 → "1.5", 0.125 → "0.125" (never "1.000"). */
    function format_qty($qty) {
        $s = number_format((float)$qty, 3);
        return strpos($s, '.') === false ? $s : rtrim(rtrim($s, '0'), '.');
    }
}

if (!function_exists('get_setting')) {
    function get_setting($key, $default = '') {
        global $pdo;
        static $settings_cache = null;

        if ($settings_cache === null) {
            $settings_cache = [];
            // No tenant database connected in this process (e.g. the superadmin
            // panel, which deliberately never opens one) — there is no
            // system_settings to read. Fall through to $default rather than
            // calling a method on null, which throws an uncaught Error (not an
            // Exception) that the catch below cannot see.
            if ($pdo instanceof PDO) {
                try {
                    $stmt = $pdo->query("SELECT setting_key, setting_value FROM system_settings");
                    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                        $settings_cache[$row['setting_key']] = $row['setting_value'];
                    }
                } catch (Exception $e) {
                    // Silently fail if table doesn't exist yet
                }
            }
        }

        return $settings_cache[$key] ?? $default;
    }
}

if (!function_exists('save_setting')) {
    function save_setting($key, $value) {
        global $pdo;
        try {
            $stmt = $pdo->prepare("
                INSERT INTO system_settings (setting_key, setting_value, updated_at) 
                VALUES (?, ?, NOW()) 
                ON DUPLICATE KEY UPDATE setting_value = ?, updated_at = NOW()
            ");
            return $stmt->execute([$key, $value, $value]);
        } catch (Exception $e) {
            error_log("Error saving setting $key: " . $e->getMessage());
            return false;
        }
    }
}

if (!function_exists('getSetting')) {
    function getSetting($key, $default = '') {
        return get_setting($key, $default);
    }
}

/**
 * Register any uploaded file into the Docs > Library (documents table).
 *
 * @param PDO    $pdo           Active database connection
 * @param string $file_path     Relative path where the file was saved (e.g. 'uploads/tenders/file.pdf')
 * @param string $original_name Original file name as uploaded by user
 * @param int    $file_size     File size in bytes
 * @param string $document_name Human-readable title for the document
 * @param string $tags          Comma-separated tags (e.g. 'tender,submission')
 * @param int    $user_id       ID of the user performing the upload
 * @return int|null             Inserted document ID, or null on failure
 */
if (!function_exists('registerFileInLibrary')) {
    function registerFileInLibrary(PDO $pdo, string $file_path, string $original_name, int $file_size, string $document_name, string $tags = '', int $user_id = 0, ?int $project_id = null, string $access_level = 'private'): ?int {
        try {
            $file_ext = strtolower(pathinfo($original_name, PATHINFO_EXTENSION));
            $stmt = $pdo->prepare("
                INSERT INTO documents
                    (document_name, description, file_path, original_filename,
                     file_size, file_type, category_id, version, tags, access_level, project_id, uploaded_by, uploaded_at)
                VALUES (?, ?, ?, ?, ?, ?, NULL, '1.0', ?, ?, ?, ?, NOW())
            ");
            $stmt->execute([
                $document_name,
                '',               // description — blank, editable later from Library
                $file_path,
                $original_name,
                $file_size,
                $file_ext,
                $tags,
                $access_level,    // Dynamic access level (public/private/restricted)
                $project_id,      // links document to the correct project
                $user_id
            ]);
            return (int)$pdo->lastInsertId();
        } catch (Exception $e) {
            // Non-fatal: log but don't break main upload flow
            error_log('[registerFileInLibrary] ' . $e->getMessage());
            return null;
        }
    }
}

/**
 * Recalculate and synchronize project progress based on milestone performance reports.
 *
 * $storedValue (optional): the projects.progress_percent the caller already
 * read. When given, the UPDATE is skipped if the recalculated value is the
 * same — opening the project details page then no longer writes on every
 * view. The write itself must stay: milestone edits (save_milestones.php,
 * save_scopes.php, delete_scope_addendum.php) don't re-sync, and this is what
 * brings the stored value — read by the Projects list, export, print and the
 * Company Profile — up to date. Callers that pass nothing (save_progress_report)
 * keep the old always-write behaviour.
 *
 * $computed (optional, by reference): set to true when a value was calculated
 * from milestones, false on the early "no project / no milestones" return
 * (which writes nothing, as before).
 */
if (!function_exists('syncProjectProgress')) {
    function syncProjectProgress(PDO $pdo, $projectId, $storedValue = null, &$computed = null) {
        $computed = false;
        if (!$projectId) return 0;
        
        $stmtAct = $pdo->prepare("
            SELECT d.milestone_id, SUM(d.actual_value) as annual_act
            FROM project_progress_reports pr
            JOIN project_progress_report_details d ON pr.id = d.report_id
            WHERE pr.project_id = ? AND pr.report_type = 'daily' 
            GROUP BY d.milestone_id
        ");
        $stmtAct->execute([$projectId]);
        $act_map = $stmtAct->fetchAll(PDO::FETCH_KEY_PAIR);
        
        $stmtM = $pdo->prepare("SELECT id, parent_id, weight_percent, scope FROM project_milestones WHERE project_id = ? AND scope_type = 'milestone'");
        $stmtM->execute([$projectId]);
        $m_list = $stmtM->fetchAll(PDO::FETCH_ASSOC);
        
        if (empty($m_list)) return 0;

        $m_tree = [];
        foreach($m_list as $m) {
            $m['children'] = [];
            $m['act'] = (float)($act_map[$m['id']] ?? 0);
            $m_tree[$m['id']] = $m;
        }

        $roots = [];
        foreach($m_tree as &$m) {
            if ($m['parent_id'] && isset($m_tree[$m['parent_id']])) {
                $m_tree[$m['parent_id']]['children'][] = &$m;
            } else {
                $roots[] = &$m;
            }
        }
        unset($m);

        // Closure-based recursion
        $recurse = function ($m, $rootWeight, $self) {
            if (count($m['children']) > 0) {
                $sumP = 0;
                foreach($m['children'] as $c) {
                    $sumP += $self($c, $rootWeight, $self);
                }
                return $sumP / count($m['children']);
            } else {
                $scope = (float)$m['scope'];
                return ($scope > 0) ? ($m['act'] / $scope) * $rootWeight : 0;
            }
        };

        $finalP = 0;
        foreach($roots as $r) {
            $rootW = (float)$r['weight_percent'];
            $finalP += $recurse($r, $rootW, $recurse);
        }

        $finalP = round(min(100, $finalP), 2);
        $computed = true;

        $unchanged = ($storedValue !== null && $storedValue !== ''
            && round((float)$storedValue, 2) === (float)$finalP);
        if (!$unchanged) {
            $pdo->prepare("UPDATE projects SET progress_percent = ? WHERE project_id = ?")->execute([$finalP, $projectId]);
        }
        
        return $finalP;
    }
}

/**
 * Format bytes to human readable format
 */
if (!function_exists('format_bytes')) {
    function format_bytes($bytes, $precision = 2) {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $bytes = max($bytes, 0);
        $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
        $pow = min($pow, count($units) - 1);
        $bytes /= pow(1024, $pow);
        return round($bytes, $precision) . ' ' . $units[$pow];
    }
}

/**
 * DataTables page size for a server-side list. "All" sends -1, which would
 * build LIMIT x, -1 (invalid SQL) — any value below 1 means every row.
 */
if (!function_exists('dt_page_length')) {
    function dt_page_length($length, $default = 10) {
        if ($length === null || $length === '') {
            return (int)$default;
        }
        $n = (int)$length;
        return $n < 1 ? 1000000000 : $n;
    }
}

