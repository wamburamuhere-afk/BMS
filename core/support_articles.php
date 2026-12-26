<?php
/**
 * core/support_articles.php — help articles + categories (support_center_plan.md, Phase 2).
 *
 * Written once by BJP in the superadmin, stored in the control DB, shown to every tenant
 * in that tenant's own words: article text uses placeholders that are resolved per user
 * at render time —
 *   {nav:page_key}            → the real menu path ("Shop › Shops" / "Inventory › Warehouses")
 *   {ui:Label}                → a button or field, named exactly as on the reader's screen; {ui:A|B} = Smart BMS | shop wording
 *   {shop} {shops} {Shop} {Shops} → shop / warehouse wording (core/terminology.php rule)
 *
 * Body format (no HTML is ever stored or trusted — everything is escaped first):
 *   "1. step"  numbered steps      "- item"  bullet list
 *   "Tip: …"   tip box             **bold**  blank line = new paragraph
 */

require_once __DIR__ . '/support.php';
require_once __DIR__ . '/help_nav.php';
require_once __DIR__ . '/support_guides.php';

const SUPPORT_VIDEO_HOSTS = ['youtube.com', 'www.youtube.com', 'm.youtube.com', 'youtu.be', 'vimeo.com', 'www.vimeo.com', 'player.vimeo.com', 'loom.com', 'www.loom.com'];
const SUPPORT_CATEGORY_ICONS = ['book', 'rocket-takeoff', 'cart-check', 'box', 'shop', 'people', 'receipt', 'graph-up', 'gear', 'file-text', 'person-badge', 'cash-stack', 'truck', 'question-circle', 'play-circle', 'shield-check', 'cup-hot', 'briefcase'];

// ── Rendering ────────────────────────────────────────────────────────────────

if (!function_exists('supportResolveTerms')) {
    /** Replace {shop}-family placeholders. Input and output are plain text (escape afterwards). */
    function supportResolveTerms(string $s, array $ctx): string
    {
        $shop = !empty($ctx['shop']);
        $t = $ctx['t'] ?? fn($x) => $x;
        return strtr($s, [
            '{Shops}' => $t($shop ? 'Shops' : 'Warehouses'),
            '{shops}' => mb_strtolower($t($shop ? 'Shops' : 'Warehouses')),
            '{Shop}'  => $t($shop ? 'Shop' : 'Warehouse'),
            '{shop}'  => mb_strtolower($t($shop ? 'Shop' : 'Warehouse')),
        ]);
    }
}

if (!function_exists('supportUiLabel')) {
    /** "New Invoice" or "Warehouse wording|Shop wording" → the words on the reader's screen. */
    function supportUiLabel(string $label, array $ctx): string
    {
        $p = explode('|', $label, 2);
        $raw = isset($p[1]) && !empty($ctx['shop']) ? $p[1] : $p[0];
        $t = $ctx['t'] ?? null;
        return is_callable($t) ? (string)$t($raw) : $raw;
    }
}

if (!function_exists('supportInline')) {
    /** One line of body text → safe HTML (escape, then placeholders, then **bold**). */
    function supportInline(string $text, array $ctx): string
    {
        $text = supportResolveTerms($text, $ctx);
        $html = htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
        $html = preg_replace_callback('/\{nav:([a-z0-9_]{1,64})\}/', function ($m) use ($ctx) {
            $path = helpNavPath($m[1], $ctx);
            if ($path === null) {
                $cat = helpNavCatalog()[$m[1]] ?? null;
                $path = $cat ? helpNavLabel($cat['shop_label'] !== null ? [$cat['label'], $cat['shop_label']] : $cat['label'], $ctx) : $m[1];
            }
            return '<span class="help-path">' . htmlspecialchars($path, ENT_QUOTES, 'UTF-8') . '</span>';
        }, $html);
        $html = preg_replace_callback('/\{ui:([^{}]{1,120})\}/u', fn($m) => '<strong>'
            . htmlspecialchars(supportUiLabel(html_entity_decode($m[1], ENT_QUOTES, 'UTF-8'), $ctx), ENT_QUOTES, 'UTF-8') . '</strong>', $html);
        return preg_replace('/\*\*(.+?)\*\*/u', '<strong>$1</strong>', $html);
    }
}

if (!function_exists('supportRenderBody')) {
    function supportRenderBody(string $src, array $ctx): string
    {
        $lines = preg_split('/\r\n|\r|\n/', $src);
        $out = [];
        $list = null;   // 'ol' | 'ul'
        $para = [];
        $flushPara = function () use (&$para, &$out, $ctx) {
            if ($para) { $out[] = '<p>' . supportInline(implode(' ', $para), $ctx) . '</p>'; $para = []; }
        };
        $closeList = function () use (&$list, &$out) {
            if ($list) { $out[] = "</{$list}>"; $list = null; }
        };
        foreach ($lines as $raw) {
            $line = trim($raw);
            if ($line === '') { $flushPara(); $closeList(); continue; }
            if (preg_match('/^\d{1,2}[.)]\s+(.*)$/u', $line, $m)) {
                $flushPara();
                if ($list !== 'ol') { $closeList(); $out[] = '<ol>'; $list = 'ol'; }
                $out[] = '<li>' . supportInline($m[1], $ctx) . '</li>';
            } elseif (preg_match('/^[-*•]\s+(.*)$/u', $line, $m)) {
                $flushPara();
                if ($list !== 'ul') { $closeList(); $out[] = '<ul>'; $list = 'ul'; }
                $out[] = '<li>' . supportInline($m[1], $ctx) . '</li>';
            } elseif (preg_match('/^(Tip|Kidokezo)\s*:\s*(.*)$/iu', $line, $m)) {
                $flushPara(); $closeList();
                $out[] = '<div class="help-tip"><strong>' . htmlspecialchars(strcasecmp($m[1], 'Tip') === 0 ? ($ctx['t'] ?? fn($x) => $x)('Tip') : $m[1], ENT_QUOTES, 'UTF-8') . ':</strong> ' . supportInline($m[2], $ctx) . '</div>';
            } else {
                $closeList();
                $para[] = $line;
            }
        }
        $flushPara(); $closeList();
        return implode("\n", $out);
    }
}

if (!function_exists('supportRenderTitle')) {
    /** Title/category name → plain text (terms and nav paths resolved; caller escapes). */
    function supportTitleText(string $s, array $ctx): string
    {
        $s = supportResolveTerms(str_replace('**', '', $s), $ctx);
        $s = preg_replace_callback('/\{ui:([^{}]{1,120})\}/u', fn($m) => supportUiLabel($m[1], $ctx), $s);
        return preg_replace_callback('/\{nav:([a-z0-9_]{1,64})\}/', fn($m) => helpNavPath($m[1], $ctx) ?? $m[1], $s);
    }

    /** Title/category name → safe HTML. */
    function supportRenderTitle(string $s, array $ctx): string
    {
        return htmlspecialchars(supportTitleText($s, $ctx), ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('supportArticleLocalized')) {
    /** Pick the language + Simple Mode variant, English fallback. */
    function supportArticleLocalized(array $a, string $lang, bool $simple): array
    {
        $sw = $lang === 'sw';
        $title = ($sw && trim((string)$a['title_sw']) !== '') ? $a['title_sw'] : $a['title_en'];
        $body = null;
        if ($simple) {
            $body = ($sw && trim((string)$a['simple_body_sw']) !== '') ? $a['simple_body_sw']
                  : (trim((string)$a['simple_body_en']) !== '' ? $a['simple_body_en'] : null);
        }
        if ($body === null) {
            $body = ($sw && trim((string)$a['body_sw']) !== '') ? $a['body_sw'] : $a['body_en'];
        }
        return ['title' => (string)$title, 'body' => (string)$body];
    }
}

if (!function_exists('supportArticleVisible')) {
    /**
     * Untagged = general (everyone). Tagged = at least one of its pages is reachable from
     * THIS user's own menu (module + role + how the menu is laid out for this company), so
     * every "Open …" step in the article matches something the reader can actually click.
     */
    function supportArticleVisible(array $a, array $ctx): bool
    {
        $keys = is_array($a['page_keys'] ?? null) ? $a['page_keys'] : (json_decode((string)($a['page_keys'] ?? ''), true) ?: []);
        if (!$keys) return true;
        foreach ($keys as $k) {
            if (helpNavPath((string)$k, $ctx) !== null) return true;
        }
        return false;
    }
}

// ── Validation ───────────────────────────────────────────────────────────────

if (!function_exists('supportValidVideoUrl')) {
    function supportValidVideoUrl(string $url): bool
    {
        if ($url === '') return true;
        if (mb_strlen($url) > 500 || !filter_var($url, FILTER_VALIDATE_URL)) return false;
        $p = parse_url($url);
        return ($p['scheme'] ?? '') === 'https' && empty($p['user']) && empty($p['pass'])
            && in_array(strtolower($p['host'] ?? ''), SUPPORT_VIDEO_HOSTS, true);
    }
}

if (!function_exists('supportValidateArticle')) {
    /** @return array{ok:bool, errors:array, values:array} */
    function supportValidateArticle(array $in, ?PDO $pdo = null): array
    {
        $e = [];
        $s = fn(string $k, int $max) => trim((string)($in[$k] ?? ''));
        $v = [
            'title_en' => $s('title_en', 255), 'title_sw' => $s('title_sw', 255),
            'body_en' => $s('body_en', 20000), 'body_sw' => $s('body_sw', 20000),
            'simple_body_en' => $s('simple_body_en', 20000), 'simple_body_sw' => $s('simple_body_sw', 20000),
            'video_url' => $s('video_url', 500),
            'is_faq' => !empty($in['is_faq']) ? 1 : 0,
        ];
        $len = fn(string $k) => mb_strlen($v[$k]);
        if ($len('title_en') < 3 || $len('title_en') > 255) $e['title_en'] = 'Enter an English title (3–255 characters).';
        if ($len('title_sw') > 255) $e['title_sw'] = 'The Swahili title is too long (255 characters max).';
        if ($len('body_en') < 10) $e['body_en'] = 'Write the English steps (at least 10 characters).';
        foreach (['body_en', 'body_sw', 'simple_body_en', 'simple_body_sw'] as $k) {
            if ($len($k) > 20000) $e[$k] = 'This text is too long (20,000 characters max).';
        }
        if (!supportValidVideoUrl($v['video_url'])) $e['video_url'] = 'Use an https link from YouTube, Vimeo or Loom.';

        $catalog = helpNavCatalog();
        $keys = $in['page_keys'] ?? [];
        if (!is_array($keys)) $keys = array_filter(array_map('trim', explode(',', (string)$keys)));
        $keys = array_values(array_unique(array_map('strval', $keys)));
        foreach ($keys as $k) {
            if (!isset($catalog[$k])) { $e['page_keys'] = "Unknown page '" . mb_substr($k, 0, 40) . "'."; break; }
        }
        if (count($keys) > 10) $e['page_keys'] = 'Choose up to 10 pages.';
        $v['page_keys'] = $keys;

        // Every {nav:...} used in any text must be a known page too.
        foreach (['title_en', 'title_sw', 'body_en', 'body_sw', 'simple_body_en', 'simple_body_sw'] as $k) {
            if (preg_match_all('/\{nav:([^}]*)\}/', $v[$k], $mm)) {
                foreach ($mm[1] as $nk) {
                    if (!isset($catalog[$nk])) { $e[$k] = "Unknown page in {nav:" . mb_substr($nk, 0, 40) . "}."; break 2; }
                }
            }
        }

        $cat = $in['category_id'] ?? '';
        $v['category_id'] = ($cat === '' || $cat === null) ? null : (ctype_digit((string)$cat) ? (int)$cat : -1);
        if ($v['category_id'] === -1) {
            $e['category_id'] = 'Choose a valid category.';
        } elseif ($v['category_id'] !== null && $pdo) {
            $st = $pdo->prepare('SELECT 1 FROM support_categories WHERE id = ?');
            $st->execute([$v['category_id']]);
            if (!$st->fetchColumn()) $e['category_id'] = 'Choose a valid category.';
        }
        return ['ok' => !$e, 'errors' => $e, 'values' => $v];
    }
}

if (!function_exists('supportValidateCategory')) {
    function supportValidateCategory(array $in): array
    {
        $e = [];
        $v = [
            'name_en' => trim((string)($in['name_en'] ?? '')),
            'name_sw' => trim((string)($in['name_sw'] ?? '')),
            'icon' => trim((string)($in['icon'] ?? 'book')),
            'sort_order' => trim((string)($in['sort_order'] ?? '0')),
        ];
        if (mb_strlen($v['name_en']) < 2 || mb_strlen($v['name_en']) > 120) $e['name_en'] = 'Enter an English name (2–120 characters).';
        if (mb_strlen($v['name_sw']) > 120) $e['name_sw'] = 'The Swahili name is too long (120 characters max).';
        if (!in_array($v['icon'], SUPPORT_CATEGORY_ICONS, true)) $e['icon'] = 'Choose an icon from the list.';
        if (!preg_match('/^-?\d{1,4}$/', $v['sort_order'])) $e['sort_order'] = 'Order must be a whole number.';
        $v['sort_order'] = (int)$v['sort_order'];
        return ['ok' => !$e, 'errors' => $e, 'values' => $v];
    }
}

// ── Data access (control DB) ────────────────────────────────────────────────

if (!function_exists('supportCategories')) {
    function supportCategories(bool $activeOnly = false): array
    {
        $sql = 'SELECT c.*, (SELECT COUNT(*) FROM support_articles a WHERE a.category_id = c.id AND a.status <> \'archived\') AS article_count
                FROM support_categories c' . ($activeOnly ? ' WHERE c.is_active = 1' : '') . ' ORDER BY c.sort_order, c.name_en';
        return getControlPdo()->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    }
}

if (!function_exists('supportCategorySave')) {
    function supportCategorySave(array $v, ?int $id): int
    {
        $pdo = getControlPdo();
        if ($id) {
            $pdo->prepare('UPDATE support_categories SET name_en = ?, name_sw = ?, icon = ?, sort_order = ? WHERE id = ?')
                ->execute([$v['name_en'], $v['name_sw'] !== '' ? $v['name_sw'] : null, $v['icon'], $v['sort_order'], $id]);
            return $id;
        }
        $pdo->prepare('INSERT INTO support_categories (name_en, name_sw, icon, sort_order) VALUES (?, ?, ?, ?)')
            ->execute([$v['name_en'], $v['name_sw'] !== '' ? $v['name_sw'] : null, $v['icon'], $v['sort_order']]);
        return (int)$pdo->lastInsertId();
    }
}

if (!function_exists('supportCategorySetActive')) {
    function supportCategorySetActive(int $id, bool $active): bool
    {
        $pdo = getControlPdo();
        $chk = $pdo->prepare('SELECT 1 FROM support_categories WHERE id = ?');
        $chk->execute([$id]);
        if (!$chk->fetchColumn()) return false;
        $pdo->prepare('UPDATE support_categories SET is_active = ? WHERE id = ?')->execute([$active ? 1 : 0, $id]);
        return true;
    }
}

if (!function_exists('supportArticleGet')) {
    function supportArticleGet(int $id): ?array
    {
        $st = getControlPdo()->prepare('SELECT * FROM support_articles WHERE id = ?');
        $st->execute([$id]);
        $a = $st->fetch(PDO::FETCH_ASSOC);
        if (!$a) return null;
        $a['page_keys'] = json_decode((string)$a['page_keys'], true) ?: [];
        return $a;
    }
}

if (!function_exists('supportArticleSave')) {
    /** Insert or update; status only changes through supportArticleSetStatus() unless $status is given. */
    function supportArticleSave(array $v, ?int $id, int $actorId, ?string $status = null): int
    {
        $pdo = getControlPdo();
        $cols = [$v['category_id'], $v['title_en'], $v['title_sw'] ?: null, $v['body_en'], $v['body_sw'] ?: null,
                 $v['simple_body_en'] ?: null, $v['simple_body_sw'] ?: null, $v['video_url'] ?: null, $v['is_faq'],
                 json_encode(array_values($v['page_keys'])), $actorId];
        if ($id) {
            $pdo->prepare('UPDATE support_articles SET category_id = ?, title_en = ?, title_sw = ?, body_en = ?, body_sw = ?,
                           simple_body_en = ?, simple_body_sw = ?, video_url = ?, is_faq = ?, page_keys = ?, updated_by = ?
                           WHERE id = ?')->execute(array_merge($cols, [$id]));
        } else {
            $pdo->prepare('INSERT INTO support_articles (category_id, title_en, title_sw, body_en, body_sw, simple_body_en,
                           simple_body_sw, video_url, is_faq, page_keys, updated_by) VALUES (?,?,?,?,?,?,?,?,?,?,?)')->execute($cols);
            $id = (int)$pdo->lastInsertId();
        }
        if ($status !== null) supportArticleSetStatus($id, $status, $actorId);
        return $id;
    }
}

if (!function_exists('supportArticleSetStatus')) {
    function supportArticleSetStatus(int $id, string $status, int $actorId): bool
    {
        if (!in_array($status, ['draft', 'published', 'archived'], true)) return false;
        $st = getControlPdo()->prepare('UPDATE support_articles SET status = ?, updated_by = ? WHERE id = ?');
        $st->execute([$status, $actorId, $id]);
        return supportArticleGet($id) !== null;
    }
}

if (!function_exists('supportArticleList')) {
    /** Superadmin list. Filters: status (draft|published|archived|all; default excludes archived), category_id, q. */
    function supportArticleList(array $f = []): array
    {
        $where = []; $args = [];
        $status = (string)($f['status'] ?? '');
        if (in_array($status, ['draft', 'published', 'archived'], true)) { $where[] = 'a.status = ?'; $args[] = $status; }
        elseif ($status !== 'all') { $where[] = "a.status <> 'archived'"; }
        if (!empty($f['category_id']) && ctype_digit((string)$f['category_id'])) { $where[] = 'a.category_id = ?'; $args[] = (int)$f['category_id']; }
        $q = trim((string)($f['q'] ?? ''));
        if ($q !== '') { $where[] = '(a.title_en LIKE ? OR a.title_sw LIKE ?)'; $like = '%' . addcslashes($q, '%_\\') . '%'; $args[] = $like; $args[] = $like; }
        $sql = 'SELECT a.id, a.title_en, a.title_sw, a.status, a.is_faq, a.page_keys, a.video_url, a.views, a.helpful_yes, a.helpful_no,
                       a.updated_at, a.created_at, c.name_en AS category
                FROM support_articles a LEFT JOIN support_categories c ON c.id = a.category_id'
             . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY a.status = \'published\' DESC, COALESCE(a.updated_at, a.created_at) DESC LIMIT 500';
        $st = getControlPdo()->prepare($sql);
        $st->execute($args);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) $r['page_keys'] = json_decode((string)$r['page_keys'], true) ?: [];
        return $rows;
    }
}

// ── Tenant side (published + visible only) ───────────────────────────────────

const SUPPORT_SYNONYMS = [
    ['warehouse', 'warehouses', 'shop', 'shops', 'store', 'stores', 'branch', 'ghala', 'maghala', 'duka', 'maduka'],
    ['sell', 'sale', 'sales', 'pos', 'checkout', 'uza', 'mauzo'],
    ['invoice', 'invoices', 'bill', 'bills', 'ankara', 'bili'],
    ['quotation', 'quotations', 'quote', 'quotes', 'nukuu', 'proforma'],
    ['refund', 'return', 'returns', 'rudisha', 'marejesho'],
    ['salary', 'salaries', 'payroll', 'wage', 'wages', 'payslip', 'mshahara', 'mishahara'],
    ['pay', 'payment', 'payments', 'paid', 'lipa', 'malipo', 'kulipa'],
    ['credit', 'debt', 'debts', 'owe', 'owes', 'madeni', 'deni', 'mkopo', 'unamdai', 'wanakudai'],
    ['expense', 'expenses', 'cost', 'costs', 'spent', 'spend', 'matumizi', 'gharama', 'umetumia'],
    ['user', 'users', 'mtumiaji', 'watumiaji'],
    ['role', 'roles', 'permission', 'permissions', 'wadhifa', 'jukumu', 'majukumu', 'ruhusa'],
    ['password', 'nenosiri', 'login'],
    ['language', 'lugha', 'swahili', 'kiswahili'],
    ['product', 'products', 'item', 'items', 'bidhaa'],
    ['stock', 'inventory', 'stoo', 'stoki'],
    ['category', 'categories', 'kundi', 'makundi'],
    ['customer', 'customers', 'client', 'clients', 'mteja', 'wateja'],
    ['supplier', 'suppliers', 'vendor', 'vendors', 'msambazaji', 'wasambazaji'],
    ['project', 'projects', 'mradi', 'miradi'],
    ['tender', 'tenders', 'zabuni'],
    ['table', 'tables', 'meza'],
    ['kitchen', 'jikoni', 'jiko'],
    ['order', 'orders', 'oda', 'agizo'],
    ['menu', 'dish', 'dishes', 'food', 'chakula', 'vyakula', 'menyu'],
    ['split', 'gawanya', 'kugawanya'],
    ['reservation', 'reservations', 'reserve', 'booking', 'nafasi'],
    ['employee', 'employees', 'staff', 'worker', 'workers', 'mfanyakazi', 'wafanyakazi'],
    ['attendance', 'mahudhurio'],
    ['leave', 'leaves', 'likizo'],
    ['contract', 'contracts', 'mkataba', 'mikataba'],
    ['meeting', 'meetings', 'kikao', 'vikao', 'mkutano', 'mikutano'],
    ['training', 'trainings', 'mafunzo'],
    ['asset', 'assets', 'mali'],
    ['bank', 'benki'],
    ['account', 'accounts', 'akaunti'],
    ['transfer', 'move', 'hamisha'],
    ['budget', 'budgets', 'bajeti'],
    ['voucher', 'vouchers', 'vocha'],
    ['profit', 'loss', 'faida', 'hasara'],
    ['tax', 'vat', 'kodi'],
    ['report', 'reports', 'ripoti', 'taarifa'],
    ['approve', 'approval', 'idhinisha', 'kuidhinisha'],
    ['signature', 'sign', 'sahihi', 'saini'],
    ['stamp', 'muhuri'],
    ['document', 'documents', 'hati', 'nyaraka'],
    ['shift', 'shifts', 'zamu'],
];

/** Doing words: they help the order of the results, but a guide without them still matches. */
const SUPPORT_ACTION_WORDS = ['create', 'make', 'add', 'new', 'record', 'enter', 'register', 'start', 'open', 'run', 'process', 'set', 'prepare', 'issue', 'raise',
    'see', 'view', 'check', 'find', 'show', 'get', 'use', 'change', 'edit', 'ongeza', 'tengeneza', 'andaa', 'rekodi', 'sajili', 'anzisha', 'weka', 'jaza', 'fungua', 'ona', 'angalia',
    'pata', 'tumia', 'badilisha', 'hariri', 'mpya', 'fanya', 'apply', 'omba'];

if (!function_exists('supportPublishedArticles')) {
    /** Published articles whose category is shown (or none). Cached per request. */
    function supportPublishedArticles(): array
    {
        if (isset($GLOBALS['__support_published'])) return $GLOBALS['__support_published'];
        $rows = [];
        try {
            $rows = getControlPdo()->query("
                SELECT a.*, c.name_en AS cat_en, c.name_sw AS cat_sw, c.icon AS cat_icon, c.sort_order AS cat_sort
                FROM support_articles a LEFT JOIN support_categories c ON c.id = a.category_id
                WHERE a.status = 'published' AND (a.category_id IS NULL OR c.is_active = 1)
                ORDER BY a.views DESC, a.id")->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            error_log('supportPublishedArticles: ' . $e->getMessage());
        }
        foreach ($rows as &$r) $r['page_keys'] = json_decode((string)$r['page_keys'], true) ?: [];
        return $GLOBALS['__support_published'] = $rows;
    }
}

if (!function_exists('supportTenantList')) {
    /** Everything this user may read, localized, as plain-text titles (escape when printing). */
    function supportTenantList(array $ctx, string $lang): array
    {
        $out = [];
        foreach (supportPublishedArticles() as $a) {
            if (!supportArticleVisible($a, $ctx)) continue;
            $loc = supportArticleLocalized($a, $lang, !empty($ctx['simple']));
            $cat = $a['category_id'] ? (($lang === 'sw' && trim((string)$a['cat_sw']) !== '') ? $a['cat_sw'] : $a['cat_en']) : '';
            $out[] = [
                'id' => (int)$a['id'], 'title' => supportTitleText($loc['title'], $ctx),
                'category' => $cat !== '' ? supportTitleText($cat, $ctx) : '', 'category_id' => $a['category_id'] ? (int)$a['category_id'] : null,
                'category_icon' => $a['cat_icon'] ?? 'book', 'category_sort' => (int)($a['cat_sort'] ?? 999),
                'page_keys' => $a['page_keys'], 'is_faq' => (bool)$a['is_faq'], 'has_video' => trim((string)$a['video_url']) !== '',
                'views' => (int)$a['views'], '_body' => supportTitleText($loc['body'], $ctx),
            ];
        }
        return supportOrderForProduct($out, $ctx);
    }
}

if (!function_exists('supportOrderForProduct')) {
    /**
     * The guides people in THIS product need most come first: one per area in the order below, then the
     * second of each area, and so on. Views only decide between guides of the same area, so a guide that
     * is read a lot in Smart POS does not push Smart BMS guides down.
     */
    function supportOrderForProduct(array $list, array $ctx): array
    {
        $order = empty($ctx['simple'])
            ? ['invoices', 'quotations', 'purchase_orders', 'expenses', 'projects', 'payroll', 'received_invoices', 'products', 'grn', 'leaves', 'customers', 'income_statement',
               'payment_vouchers', 'employees', 'sales_orders', 'ar_aging', 'attendance', 'bank_accounts', 'receive_payment', 'system_settings', 'pos']
            : (!empty($ctx['restaurant'])
                ? ['rest_tables', 'rest_menu', 'rest_kitchen', 'rest_purchases', 'pos', 'rest_cooking', 'credit_customers', 'online_orders', 'rest_reservations', 'expenses', 'rest_sales']
                : ['pos', 'products', 'restock', 'expenses', 'customers', 'pos_profit_report', 'sales_report', 'suppliers', 'warehouses']);
        $rank = array_flip($order); $seen = [];
        foreach ($list as $i => &$a) {
            $k = (string)($a['page_keys'][0] ?? '');
            $n = $seen[$k] = ($seen[$k] ?? -1) + 1;
            $a['_order'] = isset($rank[$k]) ? $n * 100 + $rank[$k] : 100000 + $i;
        }
        unset($a);
        usort($list, fn($x, $y) => $x['_order'] <=> $y['_order']);
        return array_map(function ($a) { unset($a['_order']); return $a; }, $list);
    }
}

if (!function_exists('supportSearchTerms')) {
    /** Query → list of [words it can match, is it needed?]. Doing words ("create", "ongeza") are not needed. */
    function supportSearchTerms(string $q): array
    {
        $q = mb_strtolower(mb_substr($q, 0, 100));
        $words = preg_split('/[^\p{L}\p{N}]+/u', $q, -1, PREG_SPLIT_NO_EMPTY);
        $stop = ['how', 'do', 'does', 'did', 'i', 'we', 'to', 'the', 'a', 'an', 'my', 'our', 'me', 'us', 'in', 'on', 'of', 'for', 'from', 'with', 'is', 'are', 'can', 'what', 'where',
                 'which', 'and', 'or', 'please', 'help', 'want', 'much', 'many', 'jinsi', 'ya', 'kwa', 'na', 'la', 'wa', 'ku', 'za', 'cha', 'vya', 'ni', 'je', 'kwenye', 'katika',
                 'nataka', 'naomba', 'gani', 'vipi', 'wapi', 'namna', 'ninawezaje', 'nawezaje'];
        $groups = [];
        foreach (array_slice($words, 0, 10) as $w) {
            if (mb_strlen($w) < 2 || in_array($w, $stop, true)) continue;
            $root = str_starts_with($w, 'ku') && mb_strlen($w) > 5 ? mb_substr($w, 2) : $w;   // kuomba → omba
            $g = array_unique([$w, $root]);
            foreach (SUPPORT_SYNONYMS as $set) if (in_array($w, $set, true) || in_array($root, $set, true)) { $g = array_unique(array_merge([$w], $set)); break; }
            $groups[] = [array_values($g), !in_array($w, SUPPORT_ACTION_WORDS, true) && !in_array($root, SUPPORT_ACTION_WORDS, true)];
        }
        return $groups;
    }
}

if (!function_exists('supportTenantSearch')) {
    /**
     * Visible articles that match, best first: the reader's own word in the title counts most, then a word of
     * the same meaning in the title, then the text. All needed words must match; when no guide has them all,
     * those with at least half of them, one in the title.
     */
    function supportTenantSearch(string $q, array $ctx, string $lang): array
    {
        $groups = supportSearchTerms($q);
        if (!$groups) return [];
        $need = count(array_filter($groups, fn($g) => $g[1])) ?: 0;
        // A short word must start a word ("pos" is not in "deposit"); a longer one may be inside ("lipa" in "ulipaji").
        $in = fn(string $w, string $t) => mb_strlen($w) > 4 ? str_contains($t, $w) : (bool)preg_match('/(?<![\p{L}\p{N}])(?:ku)?' . preg_quote($w, '/') . '/u', $t);
        $full = []; $part = [];
        foreach (supportTenantList($ctx, $lang) as $i => $a) {
            $title = mb_strtolower($a['title']);
            $text = mb_strtolower($a['category'] . ' ' . $a['_body']);
            $score = 0; $hit = 0; $inTitle = 0;
            foreach ($groups as [$g, $needed]) {
                $best = 0;
                foreach ($g as $n => $w) {
                    $best = max($best, $in($w, $title) ? ($n === 0 ? 6 : 5) : ($in($w, $text) ? 1 : 0));
                }
                $score += $needed ? $best : min($best, 2);
                if ($best && ($needed || !$need)) { $hit++; if ($best >= 5) $inTitle++; }
            }
            $a['_score'] = $score; $a['_i'] = $i;
            if ($hit > 0 && $hit >= ($need ?: 1)) $full[] = $a;
            elseif ($hit * 2 >= $need && $inTitle > 0) $part[] = $a;
        }
        $hits = $full ?: $part;
        usort($hits, fn($x, $y) => [$y['_score'], $x['_i']] <=> [$x['_score'], $y['_i']]);
        return array_slice($hits, 0, 20);
    }
}

if (!function_exists('supportSearchNote')) {
    /** "This company calls them shops" style hint when the reader used the other wording. */
    function supportSearchNote(string $q, array $ctx): string
    {
        $l = mb_strtolower($q);
        $t = $ctx['t'] ?? fn($x) => $x;
        if (!empty($ctx['shop']) && preg_match('/warehouse|ghala/u', $l)) return $t('In this system warehouses are called shops.');
        if (empty($ctx['shop']) && preg_match('/\bshops?\b|duka/u', $l)) return $t('In this system shops are managed as warehouses.');
        return '';
    }
}

if (!function_exists('supportTenantArticle')) {
    /** One published article this user may read, rendered. Null when hidden or missing. */
    function supportTenantArticle(int $id, array $ctx, string $lang, ?string $currentKey = null): ?array
    {
        foreach (supportPublishedArticles() as $a) {
            if ((int)$a['id'] !== $id) continue;
            if (!supportArticleVisible($a, $ctx)) return null;
            $loc = supportArticleLocalized($a, $lang, !empty($ctx['simple']));
            $take = null;
            foreach ($a['page_keys'] as $k) {
                if ($k === $currentKey) continue;
                $path = helpNavPath($k, $ctx);
                $url = $path !== null ? helpNavUrl($k) : null;
                if ($url !== null && $path !== null) { $take = ['url' => $url, 'label' => $path]; break; }
            }
            $cat = $a['category_id'] ? (($lang === 'sw' && trim((string)$a['cat_sw']) !== '') ? $a['cat_sw'] : $a['cat_en']) : '';
            return [
                'id' => (int)$a['id'],
                'title' => supportTitleText($loc['title'], $ctx),
                'category' => $cat !== '' ? supportTitleText($cat, $ctx) : '',
                'html' => supportRenderBody($loc['body'], $ctx),
                'video_url' => supportValidVideoUrl((string)$a['video_url']) ? (string)$a['video_url'] : '',
                'take' => $take,
                'updated' => (string)($a['updated_at'] ?? $a['created_at']),
            ];
        }
        return null;
    }
}

if (!function_exists('supportArticleCountView')) {
    /** +1 view, once per article per session. */
    function supportArticleCountView(int $id): bool
    {
        $seen = $_SESSION['support_viewed'] ?? [];
        if (!empty($seen[$id])) return false;
        try {
            getControlPdo()->prepare("UPDATE support_articles SET views = views + 1 WHERE id = ? AND status = 'published'")->execute([$id]);
        } catch (Throwable $e) { error_log('supportArticleCountView: ' . $e->getMessage()); return false; }
        $seen[$id] = 1;
        $_SESSION['support_viewed'] = array_slice($seen, -200, null, true);
        return true;
    }
}

if (!function_exists('supportArticleVote')) {
    /** Helpful yes/no, once per article per session. Returns false when already voted. */
    function supportArticleVote(int $id, bool $helpful): bool
    {
        $voted = $_SESSION['support_voted'] ?? [];
        if (isset($voted[$id])) return false;
        $col = $helpful ? 'helpful_yes' : 'helpful_no';
        getControlPdo()->prepare("UPDATE support_articles SET {$col} = {$col} + 1 WHERE id = ? AND status = 'published'")->execute([$id]);
        $voted[$id] = $helpful ? 1 : 0;
        $_SESSION['support_voted'] = array_slice($voted, -200, null, true);
        return true;
    }
}

if (!function_exists('supportTenantProductKey')) {
    /** The signed-in company's product (bms_shop / bms_full / …) or null. */
    function supportTenantProductKey(): ?string
    {
        $tid = function_exists('bmsCurrentTenantId') ? bmsCurrentTenantId() : null;
        if (!$tid) return null;
        try {
            $st = getControlPdo()->prepare('SELECT p.product_key FROM tenants t JOIN plans p ON p.plan_key = t.plan WHERE t.id = ?');
            $st->execute([$tid]);
            $k = $st->fetchColumn();
            return $k !== false ? (string)$k : null;
        } catch (Throwable $e) {
            return null;
        }
    }
}

if (!function_exists('supportLogSearch')) {
    /** Remember a finished search (zero-result ones tell BJP what to write). Once per query per 10 minutes per session. */
    function supportLogSearch(string $q, int $results): bool
    {
        $norm = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $q)));
        if (mb_strlen($norm) < 2) return false;
        $norm = mb_substr($norm, 0, 255);
        $recent = array_filter($_SESSION['support_searched'] ?? [], fn($t) => $t > time() - 600);
        if (isset($recent[$norm])) return false;
        try {
            $tid = function_exists('bmsCurrentTenantId') ? bmsCurrentTenantId() : null;
            getControlPdo()->prepare('INSERT INTO support_search_log (tenant_id, query, results_count, product_key) VALUES (?, ?, ?, ?)')
                ->execute([$tid, $norm, $results, supportTenantProductKey()]);
        } catch (Throwable $e) { error_log('supportLogSearch: ' . $e->getMessage()); return false; }
        $recent[$norm] = time();
        $_SESSION['support_searched'] = array_slice($recent, -50, null, true);
        return true;
    }
}

// ── BJP's own guides (core/support_guides.php) in the database ──────────────

/** The first 16 guides, for a new installation (supportSeedDefaults()). */
const SUPPORT_STARTER_TITLES = ['Find your way around', 'Change your password', 'Sell items and give a receipt', 'Sell on credit (on account)', 'Return an item a customer brought back',
    'Hold a sale and finish it later', 'Add a product', 'Receive new stock', 'Add a new {shop}', 'Move stock between {shops}', 'Add a customer', 'Add a supplier',
    'Record a business expense', 'See your sales for a day or a month', 'See how much profit you made', 'Add a user and choose their role'];

/** Fingerprints (supportGuideHash()) of the guide texts shipped before 2026-12-26, when no fingerprint was kept yet. */
const SUPPORT_GUIDES_FIRST_TEXTS = [
    '0452b4993f536d4a552a8d01db3a3fd9', '0f0fa1966718d6c4d4bda3ec3b9b66ab', '15b6360c7183e9ad95eb69da072cd6fc', '1a223b09c23e9885ab9a610c38e3cc9c',
    '1a275f59c972323b67fc13a11d8836e2', '210ef6b637b3b305ba2fca8009b8eefb', '4ae18ef0f0ddd79ac7209df012ea966b', '4b7eefaa92bbe9c82e12bb003401ce8e',
    '508b745dcb1435cde533f2ec54bad3df', '533791dfcd0872f0538949a93c13839b', '5b631ca9497e065a59d1baba5e16c424', '5c97814c6369079a71f2a832ae1dc536',
    '67af27ff10861cccc45b721d9693f629', '69c3c8add620155d1c6a7b3f58ea19b6', '69ea8cfee7ded44d226a80447bc78fc1', '6cbaeba66cfd182d68080aec51ed7894',
    '6cc977e0da5d245e8db12b1e97e020bd', '6ec4d8a256bdeca010be80be6351111a', '7113aaab07a1c310c7e840d58c8f19e5', '71e7234614df4de32e01fccecb57b6ee',
    '73b53bddb342f20db9af2f6eeba1932b', '761012cf6ce7a1a0d739c6f0549fa3c5', '82ee06b1a8e0f36bd634d6bd837b1db1', '8461d1029dae037e1cc3affab416a30b',
    '85bf2adfca6ea920b5a1053176dca848', '9077885e45ed742a1dc795160d0de71d', '9d943df1101b81329968b8d74c679b05', 'a1d2796d28f849eac10cc584992a2026',
    'a804cf9a47d90aa3a73a3ed1d04adce7', 'ab1ac459ed8aacfa9f318471247bc8f8', 'b145988bc2be495f4f49a03c5b284c7b', 'b331030db48ea500ed70a6b72781fbfa',
    'bd8b63fc0550ddc33d6624fc883f7b53', 'c5ddf948acc0efd5ae8b89d7b07eca5c', 'c63c19e9978668497b232f55d05fa6be', 'c7eb1531ac978724b07519ae86c77149',
    'd0ece088a772c14d52c19a07a88f89bf', 'd1af97553b835014cb6d5a00a933efc1', 'd1c81a2131d4cbbdd82de15833153591', 'd3ba81e15b8287657c48cfe3da03b38e',
    'd50f62896d9fca4cab927d8826f712f0', 'd680a63b6c762ae1fefa80d0e25b37e1', 'db5e0ca993c15a39480a5d254fc8e844', 'ddce1b64c3ee18c281507be07b0a4e4e',
    'ea9f6ca43ab773631cc80ef41b593e5b', 'f90e50692632deda5dabbe797c1115c5', 'fbc1a35ed7b7d71eefdb3783ee4b1cea',
];

if (!function_exists('supportGuideRow')) {
    /** A guide from core/support_guides.php as the text columns of support_articles. */
    function supportGuideRow(array $g): array
    {
        return ['title_en' => $g[2], 'title_sw' => $g[3], 'body_en' => $g[4], 'body_sw' => $g[5], 'simple_body_en' => $g[6] ?: null, 'simple_body_sw' => $g[7] ?: null];
    }

    /** Fingerprint of the text of one article, to tell our own text from text BJP changed in the superadmin. */
    function supportGuideHash(array $r): string
    {
        return md5(implode("\x1f", array_map(fn($k) => trim(str_replace("\r", '', (string)($r[$k] ?? ''))),
            ['title_en', 'title_sw', 'body_en', 'body_sw', 'simple_body_en', 'simple_body_sw'])));
    }
}

if (!function_exists('supportGuideCategoryId')) {
    /** The id of one of our categories, added when missing. */
    function supportGuideCategoryId(PDO $pdo, string $db, string $key): int
    {
        $c = supportGuideCategories()[$key];
        $st = $pdo->prepare("SELECT id FROM `{$db}`.`support_categories` WHERE name_en = ? ORDER BY id LIMIT 1");
        $st->execute([$c[0]]);
        if ($id = $st->fetchColumn()) return (int)$id;
        $pdo->prepare("INSERT INTO `{$db}`.`support_categories` (name_en, name_sw, icon, sort_order) VALUES (?,?,?,?)")->execute($c);
        return (int)$pdo->lastInsertId();
    }
}

if (!function_exists('supportSeedDefaults')) {
    /** The first guides, as drafts. Idempotent: only seeds an empty table. Returns [categoriesAdded, articlesAdded]. */
    function supportSeedDefaults(PDO $pdo, string $db): array
    {
        $count = fn(string $t) => (int)$pdo->query("SELECT COUNT(*) FROM `{$db}`.`{$t}`")->fetchColumn();
        $catBefore = $count('support_categories');
        if ($catBefore === 0) foreach (['start', 'sell', 'stock', 'shops', 'people', 'exp', 'rep', 'set'] as $k) supportGuideCategoryId($pdo, $db, $k);
        $n = 0;
        if ($count('support_articles') === 0) {
            foreach (supportGuides() as $g) {
                if (!in_array($g[2], SUPPORT_STARTER_TITLES, true)) continue;
                supportGuideInsert($pdo, $db, $g, 'draft');
                $n++;
            }
        }
        return [$count('support_categories') - $catBefore, $n];
    }

    function supportGuideInsert(PDO $pdo, string $db, array $g, string $status): void
    {
        $row = supportGuideRow($g);
        $pdo->prepare("INSERT INTO `{$db}`.`support_articles` (category_id, page_keys, status, guide_key, guide_hash, " . implode(', ', array_keys($row)) . ')
                       VALUES (?,?,?,?,?,?,?,?,?,?,?)')
            ->execute(array_merge([supportGuideCategoryId($pdo, $db, $g[0]), json_encode($g[1]), $status, $g[2], supportGuideHash($row)], array_values($row)));
    }
}

if (!function_exists('supportSyncGuides')) {
    /**
     * Bring our guides (core/support_guides.php) into the database. Runs on every deploy.
     *  - a guide that is not there yet is added and published;
     *  - our own text is replaced by the new text; a guide BJP edited or translated keeps its text;
     *  - a draft nobody has touched is published; one BJP archived, or set back to draft, stays so.
     * @return array{added:int, updated:int, published:int}
     */
    function supportSyncGuides(PDO $pdo, string $db): array
    {
        $n = ['added' => 0, 'updated' => 0, 'published' => 0];
        $a = "`{$db}`.`support_articles`"; $c = "`{$db}`.`support_categories`";
        // The first name of this category held projects, buying and staff together; now each has its own.
        [$en, $sw] = supportGuideCategories()['proj'];
        $st = $pdo->prepare("SELECT COUNT(*) FROM {$c} WHERE name_en = ?"); $st->execute([$en]);
        if (!$st->fetchColumn()) $pdo->prepare("UPDATE {$c} SET name_en = ?, name_sw = ? WHERE name_en = 'Projects, buying & staff'")->execute([$en, $sw]);
        $proj = supportGuideCategoryId($pdo, $db, 'proj');

        $find = $pdo->prepare("SELECT * FROM {$a} WHERE guide_key = ? OR (guide_key IS NULL AND title_en = ?) ORDER BY guide_key IS NULL, id LIMIT 1");
        foreach (supportGuides() as $g) {
            $row = supportGuideRow($g); $hash = supportGuideHash($row);
            $find->execute([$g[2], $g[2]]);
            $old = $find->fetch(PDO::FETCH_ASSOC);
            if (!$old) { supportGuideInsert($pdo, $db, $g, 'published'); $n['added']++; continue; }
            $now = supportGuideHash($old);
            $ours = $now === $old['guide_hash'] || $now === $hash || in_array($now, SUPPORT_GUIDES_FIRST_TEXTS, true);
            $set = [];
            if ($old['guide_key'] === null) $set['guide_key'] = $g[2];
            if ($ours) {
                if ($now !== $hash) { $set += $row; $n['updated']++; }
                if ($old['guide_hash'] !== $hash) $set['guide_hash'] = $hash;
                if ((json_decode((string)$old['page_keys'], true) ?: []) !== $g[1] && $now !== $hash) $set['page_keys'] = json_encode($g[1]);
                if ((int)$old['category_id'] === $proj && $g[0] !== 'proj' && $old['guide_key'] === null) $set['category_id'] = supportGuideCategoryId($pdo, $db, $g[0]);
            }
            if ($old['status'] === 'draft' && $old['updated_by'] === null) { $set['status'] = 'published'; $n['published']++; }
            if ($set) $pdo->prepare("UPDATE {$a} SET " . implode(', ', array_map(fn($k) => "{$k} = ?", array_keys($set))) . ' WHERE id = ?')
                          ->execute(array_merge(array_values($set), [(int)$old['id']]));
        }
        return $n;
    }
}
