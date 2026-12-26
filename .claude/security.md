# BMS — Security Standards (mandatory on every page & API)

## §18. Constant Conventions (Codes, Currency, Country, Helpers)

**Entity codes are company-prefixed, sequential, and gap-free** — format
`PREFIX-TYPE-NNNN` (e.g. `BFS-CUST-0001`, `BFS-INV-0042`). `PREFIX` is the
3-letter company tag from `system_settings.company_code_prefix` (auto-suggested
from the company name, admin-editable on the Company Profile page). `TYPE` is the
entity tag below; `NNNN` is a strictly sequential counter.

| Entity | Type tag | Example |
|---|---|---|
| Customer | `CUST` | `BFS-CUST-0001` |
| Supplier | `SUP` | `BFS-SUP-0042` |
| Sub-contractor | `SBC` | `BFS-SBC-0007` |
| NIP Product | `NIP` | `BFS-NIP-0128` |
| Invoice | `INV` | `BFS-INV-0001` |
| Purchase Order | `PO` | `BFS-PO-0001` |
| Delivery Note | `DN` | `BFS-DN-0001` |
| GRN | `GRN` | `BFS-GRN-0001` |
| Quotation | `QT` | `BFS-QT-0001` |

Generation pattern — **never use `MAX(id)+1` or `rand()`** (they leave gaps and
produce out-of-order numbers). Use the central generator:
```php
require_once __DIR__ . '/../core/code_generator.php';   // adjust depth

// On CREATE — allocate the next sequential code (inside the same txn as the insert):
$code = nextCode($pdo, 'CUST');                 // -> BFS-CUST-0001

// On EDIT — upgrade a still-editable legacy code to the new format (only if the
// record is not status-locked; the caller enforces that gate first). Bases the
// decision on the STORED code so an omitted form field can't burn a number:
$code = codeForEdit($pdo, 'CUST', $existingCode, 'CUST-\\d+', 'customers', $id);
```
Existing/posted codes are never touched: `journal_entries` link to sources by the
integer `entity_id`, not the display code, so re-coding never affects the GL or
reports. See `core/code_generator.php` and `company_code_prefix_plan.md`.

**Defaults on every new record:** `country='Tanzania'`, `currency='TZS'`, `year=date('Y')`, `status='active'`, `created_by=$_SESSION['user_id']`, `created_at=NOW()`

**Shared helpers — use these, never reimplement:**
| Helper | Purpose |
|---|---|
| `getUrl($path)` | Root-relative URL for `href`, `src`, `action` |
| `buildUrl($path)` | Full URL for JS AJAX `url:` |
| `safe_output($val, $default='N/A')` | Escape value for HTML |
| `safeOutput(val)` (JS) | Same, for template literals |
| `getSetting($key, $default='')` | Read from `system_settings` table |
| `logActivity($pdo, $uid, $msg)` | Activity log (every write) |
| `logAudit($pdo, $uid, $action, $data)` | Compliance audit trail (sensitive ops) |
| `registerFileInLibrary(...)` | Track uploaded files in the central document library |
| `canView/canCreate/canEdit/canDelete($pageKey)` | Permission checks |
| `isAuthenticated()` | Session check (in APIs) |
| `isAdmin()` | True for `role_id = 1` |
| `getCurrentUserId()` | Returns `$_SESSION['user_id']` or null |

---

## §19. File Upload Security — CRITICAL

**The gate (2026-12-26):** `roots.php` runs `bmsGuardUploads()` (`core/upload_guard.php`) on every
request, so programs and mismatched files are refused before any handler. A file type a new screen
needs must be in its lists. Photos shown to the public go through `core/photo_upload.php`
(redrawn, resized). Handlers still do the checks below, and never build a stored name from
`$_FILES[...]['name']` beyond its ending.

Extension-only checks are **NOT sufficient**. Every upload handler must do all five:

```php
// 1. Whitelist by extension
$ext = strtolower(pathinfo($_FILES['file']['name'], PATHINFO_EXTENSION));
$allowed_ext = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'jpg', 'jpeg', 'png', 'gif'];
if (!in_array($ext, $allowed_ext, true)) {
    throw new Exception('File type not allowed');
}

// 2. Whitelist by REAL MIME (magic bytes — never trust $_FILES['type'])
$finfo = new finfo(FILEINFO_MIME_TYPE);
$real_mime = $finfo->file($_FILES['file']['tmp_name']);
$allowed_mime = [
    'application/pdf', 'application/msword',
    'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    'application/vnd.ms-excel',
    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    'image/jpeg', 'image/png', 'image/gif'
];
if (!in_array($real_mime, $allowed_mime, true)) {
    throw new Exception('File content does not match allowed types');
}

// 3. Size limit
$max_size = 10 * 1024 * 1024;  // 10MB
if ($_FILES['file']['size'] > $max_size) {
    throw new Exception('File exceeds size limit');
}

// 4. Sanitised, non-guessable filename
$safe_name = bin2hex(random_bytes(16)) . '.' . $ext;

// 5. Store under uploads/ with .htaccess protection
$target = __DIR__ . '/../uploads/<entity>/' . $safe_name;
if (!is_dir(dirname($target))) mkdir(dirname($target), 0755, true);
if (!move_uploaded_file($_FILES['file']['tmp_name'], $target)) {
    throw new Exception('Upload failed');
}

registerFileInLibrary($pdo, 'uploads/<entity>/' . $safe_name, $_FILES['file']['name'],
    $_FILES['file']['size'], 'Description', 'tags,here', $_SESSION['user_id']);
logActivity($pdo, $_SESSION['user_id'], "Uploaded file: $safe_name");
```

**Required `.htaccess` inside every `uploads/` subfolder:**
```apache
<FilesMatch "\.(php|php5|phtml|pl|py|jsp|asp|sh|cgi)$">
    Require all denied
</FilesMatch>
Options -ExecCGI
RemoveHandler .php .phtml .php5
RemoveType .php .phtml .php5
```

**For sensitive documents** (contracts, IDs, payslips) — serve via a PHP gatekeeper, never link directly:
```php
// api/download_document.php
if (!isAuthenticated() || !canView('documents')) exit('Unauthorized');
$id = intval($_GET['id'] ?? 0);
// ... fetch row, check user has access to THIS specific document ...
header('Content-Type: ' . $row['mime']);
header('Content-Disposition: attachment; filename="' . $row['original_name'] . '"');
readfile(ROOT_DIR . '/' . $row['file_path']);
```

---

## §20. Authentication & Session Security

**Login flow rules:**
```php
if (password_verify($password, $user['password_hash'])) {
    session_regenerate_id(true);  // prevent session fixation
    $pdo->prepare("UPDATE users SET failed_attempts = 0, last_login = NOW() WHERE user_id = ?")
        ->execute([$user['user_id']]);
    $_SESSION['user_id'] = $user['user_id'];
} else {
    $pdo->prepare("UPDATE users SET failed_attempts = failed_attempts + 1,
                   locked_until = IF(failed_attempts >= 4, DATE_ADD(NOW(), INTERVAL 15 MINUTE), locked_until)
                   WHERE username = ?")->execute([$username]);
    logActivity($pdo, $user['user_id'] ?? 0, "Failed login for: $username");
}
```

**Required session cookie flags** (set in `roots.php` BEFORE `session_start()`):
```php
session_set_cookie_params([
    'lifetime' => 0,
    'path'     => '/',
    'domain'   => '',
    'secure'   => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on',
    'httponly' => true,
    'samesite' => 'Lax'
]);
ini_set('session.use_strict_mode', 1);
session_start();
```

**Password rules:**
- Minimum 8 characters, at least one letter and one digit
- Always hash with `password_hash($plain, PASSWORD_DEFAULT)`
- Always verify with `password_verify($plain, $hash)` — never `==` comparison
- Never log, echo, or email plaintext passwords

**Password reset:** token = `bin2hex(random_bytes(32))`, store hash only, expire after 30 minutes, single-use, always return the same generic message.

---

## §21. CSRF Protection — Required on All State-Changing Forms

**Helper** (add once to `helpers.php`):
```php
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
        echo json_encode(['success' => false, 'message' => 'Invalid CSRF token']);
        exit;
    }
}
```

**In every form:**
```html
<input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
```

**In every state-changing API:**
```php
if ($_SERVER['REQUEST_METHOD'] !== 'GET') csrf_check();
```

**In header.php** (exposes token to JS for AJAX without forms):
```php
const CSRF_TOKEN = '<?= csrf_token() ?>';
$.ajaxSetup({ headers: { 'X-CSRF-Token': CSRF_TOKEN } });
```

---

## §22. Access Control Depth (RBAC)

**Standard role matrix:**
| Role | Typical access |
|---|---|
| **Super Admin** (role_id=1) | All permissions (bypasses checks via `isAdmin()`) |
| **Manager** | Full CRUD on operational modules; approve/review; no user/settings management |
| **Accountant** | Full CRUD on accounts, invoices, expenses; post/void; read-only on customers/suppliers |
| **Sales** | CRUD on quotations, sales orders, customers; read-only on stock |
| **Procurement** | CRUD on PO, GRN, suppliers; read-only on accounts |
| **Storekeeper** | Stock movements, GRN, DN; read-only on PO |
| **HR** | Employees, leaves, payroll; no access to accounts |
| **Auditor** | Read-only across the whole system; full access to audit logs |
| **Field Officer** | Operations module only (projects, progress reports, inspections) |

**Row-level access:** append `AND created_by = ?` when role scope is `'own'`.

**Two-factor authentication (2FA)** for Admin/Accountant/Auditor:
- TOTP via `pragmarx/google2fa` (acceptable Composer package)
- Store `totp_secret` + `totp_enabled` per user
- On login: if `totp_enabled`, redirect to second-step page after password verification

---

## §23. Project-Scope Enforcement — MANDATORY wherever data links to a project

If a table has a `project_id` (or any project relationship) — invoices, sales_orders,
purchase_orders, GRN, deliveries, expenses, journal_entries, progress reports, etc. —
**a non-admin must never see data for a project they are not assigned to.** This is a
data-confidentiality rule, not just a UI nicety: it applies to every list, report,
summary total, chart, and export built on that table.

**Helpers** (`core/project_scope.php`):
| Helper | Use |
|---|---|
| `scopeFilterSqlNullable('project', $alias)` | Appends ` AND (alias.project_id IN (...) OR alias.project_id IS NULL)` for non-admins (includes untagged/company-wide rows); `''` for admins; ` AND 0 ` if the user has no projects. Use for **list/report queries**. |
| `scopeFilterSql('project', $alias)` | Strict variant — assigned projects only, **excludes** NULL. Use to populate the **project dropdown** (only in-scope projects). |
| `userCan('project', $id)` | True if the user may access that specific project (admins always true). Use to **guard a chosen project_id** before querying. |

**Rules:**
1. **Dropdowns show in-scope projects only** — build the project `<select>` with
   `scopeFilterSql('project', 'projects')`, so a non-admin can't even pick a project
   they don't own.
2. **A chosen `project_id` is verified before use** — `if ($pid !== null && !userCan('project', $pid)) { 403; }` — so a hand-crafted request can't read another project's data.
3. **No project chosen → default-scope the query** — append `scopeFilterSqlNullable('project', $alias)` to the WHERE so totals, **charts**, and rows all reflect only the user's projects (+ untagged). The same `$where_sql` must feed every query (summary, each chart, detail rows) so they can never disagree.
4. **Admins** get an empty clause from the helpers → they see everything.

**Pattern (report API):**
```php
require_once __DIR__ . '/../../core/project_scope.php';
$project_id = (isset($_GET['project_id']) && $_GET['project_id'] !== '') ? (int)$_GET['project_id'] : null;
if ($project_id !== null && !userCan('project', $project_id)) {
    http_response_code(403);
    echo json_encode(['success'=>false,'message'=>'Access denied: this project is not in your assigned scope.']);
    exit;
}
$where = ["i.invoice_date BETWEEN ? AND ?"]; $params = [$from, $to]; $scope = '';
if ($project_id !== null) { $where[] = "i.project_id = ?"; $params[] = $project_id; }
else                      { $scope  = scopeFilterSqlNullable('project', 'i'); }
$where_sql = implode(' AND ', $where) . $scope;   // feeds summary + charts + rows
```

**Reference implementation:** `api/account/get_sales_report.php` + `app/constant/reports/sales_report.php`.
