<?php
/**
 * core/digital_stamp.php — Digital Stamp shared helpers (digital_stamp_plan.md).
 *
 * Rights (all pass for admins, all closed when E-Signature is switched off for
 * the company, because canView()/canCreate()/canEdit() check the module first):
 *   digital_stamp         view   → open the page, see own history
 *                         create → stamp documents (default size only)
 *   digital_stamp_manage  view   → see the Stamp Library and everyone's history
 *                         edit   → add/edit/archive stamps, choose who may use
 *                                  them, resize stamps on documents
 *   digital_stamp_verify  view   → "Check a copy"
 *
 * Every check is made fresh on each call (never cache a page's $is_admin).
 */

if (!function_exists('dstCanOpen')) {
    function dstCanOpen(): bool    { return function_exists('canView') && canView('digital_stamp'); }
    function dstCanStamp(): bool   { return dstCanOpen() && canCreate('digital_stamp'); }
    function dstCanSeeLibrary(): bool { return function_exists('canView') && canView('digital_stamp_manage'); }
    function dstCanManage(): bool  { return dstCanSeeLibrary() && canEdit('digital_stamp_manage'); }
    function dstCanResize(): bool  { return dstCanManage(); }
    function dstCanSeeAllHistory(): bool { return dstCanSeeLibrary(); }
    function dstCanVerify(): bool  { return function_exists('canView') && canView('digital_stamp_verify'); }
}

if (!function_exists('dstDenyAllGuard')) {
    /**
     * Stamp images and stamped files are never served straight from disk:
     * only through the authenticated API. The standard uploads guard denies
     * executables only, so it is replaced here with a deny-everything rule.
     */
    function dstDenyAllGuard(string $dir): void
    {
        $dir  = rtrim($dir, '/\\');
        $rule = "# Digital Stamp — files are served only through api/stamp/ (authenticated).\n"
              . "Require all denied\n"
              . "Options -Indexes\n";
        $ht = $dir . '/.htaccess';
        if (!is_file($ht) || @file_get_contents($ht) !== $rule) {
            if (@file_put_contents($ht, $rule) === false) {
                throw new RuntimeException('Could not protect the Digital Stamp storage folder.');
            }
        }
        if (!is_file($dir . '/index.html')) @file_put_contents($dir . '/index.html', '');
    }
}

if (!function_exists('dstStorageDir')) {
    /**
     * Absolute, protected folder for this company's stamps or stamped files.
     * $kind: 'stamps' (library images) or 'documents' (originals + stamped).
     */
    function dstStorageDir(string $kind): string
    {
        if (!in_array($kind, ['stamps', 'documents'], true)) {
            throw new InvalidArgumentException('Unknown Digital Stamp storage: ' . $kind);
        }
        $root = bmsUploadsDir('digital_stamp');
        dstDenyAllGuard($root);
        $dir = bmsUploadsDir('digital_stamp/' . $kind);
        dstDenyAllGuard($dir);
        return $dir;
    }
}

if (!function_exists('dstStorageRel')) {
    /** Relative path stored in the database for a file inside dstStorageDir($kind). */
    function dstStorageRel(string $kind, string $filename): string
    {
        return bmsUploadsRel('digital_stamp/' . $kind) . basename($filename);
    }
}

if (!function_exists('dstAbsPath')) {
    /**
     * Absolute path for a stored relative path, refusing anything outside this
     * company's Digital Stamp folder (no "..", no other company's prefix).
     */
    function dstAbsPath(string $rel): ?string
    {
        $rel  = str_replace('\\', '/', $rel);
        $base = bmsUploadsRel('digital_stamp');
        if ($rel === '' || strpos($rel, '..') !== false || strpos($rel, $base) !== 0) return null;
        $abs = (defined('ROOT_DIR') ? ROOT_DIR : dirname(__DIR__)) . '/' . $rel;
        return is_file($abs) ? $abs : null;
    }
}

// ── Stamp Library helpers (Phase 2) ──────────────────────────────────────────

if (!function_exists('dstKinds')) {
    function dstKinds(): array
    {
        return ['seal' => 'Company seal', 'paid' => 'Paid', 'received' => 'Received', 'approved' => 'Approved', 'other' => 'Other'];
    }
    function dstDateFormats(): array
    {
        return ['d/m/Y' => '31/12/2026', 'd-m-Y' => '31-12-2026', 'd.m.Y' => '31.12.2026', 'Y-m-d' => '2026-12-31', 'd M Y' => '31 Dec 2026'];
    }
}

if (!function_exists('dstAcceptUpload')) {
    /**
     * Move an uploaded file. Web requests accept only real uploads
     * (is_uploaded_file); the CLI test helper's simulated uploads are allowed
     * only from the command line.
     */
    function dstAcceptUpload(string $tmp, string $dest): bool
    {
        if (is_uploaded_file($tmp)) return move_uploaded_file($tmp, $dest);
        if (PHP_SAPI === 'cli' && !empty($GLOBALS['__dst_test_upload']) && is_file($tmp)) return rename($tmp, $dest);
        return false;
    }
}

if (!function_exists('dstGetStamp')) {
    function dstGetStamp(PDO $pdo, int $id): ?array
    {
        $st = $pdo->prepare("SELECT * FROM company_stamps WHERE stamp_id = ?");
        $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }
}

if (!function_exists('dstUserMayUse')) {
    /** May the signed-in user stamp with this stamp? (fresh rights check) */
    function dstUserMayUse(PDO $pdo, array $stamp): bool
    {
        if (($stamp['status'] ?? '') !== 'active' || !dstCanStamp()) return false;
        if (($stamp['use_scope'] ?? 'all') === 'all' || isAdmin() || dstCanManage()) return true;
        $st = $pdo->prepare("SELECT 1 FROM company_stamp_users WHERE stamp_id = ? AND user_id = ?");
        $st->execute([(int)$stamp['stamp_id'], (int)($_SESSION['user_id'] ?? 0)]);
        return (bool)$st->fetchColumn();
    }
}

if (!function_exists('dstCleanupTemp')) {
    /** Remove processed-but-never-saved stamp images older than two hours. */
    function dstCleanupTemp(): void
    {
        foreach (glob(dstStorageDir('stamps') . 'tmp_*') ?: [] as $f) {
            if (is_file($f) && filemtime($f) < time() - 7200) @unlink($f);
        }
    }
}

if (!function_exists('dstMaxSharpWidthMm')) {
    /**
     * The widest a stamp can print and still look sharp: at least 200 dots per inch.
     * Rounded down to the nearest 0.5 mm (the form's step).
     */
    function dstMaxSharpWidthMm(int $imgW): float
    {
        return floor($imgW * 25.4 / 200 * 2) / 2;
    }
}

if (!function_exists('dstValidateStampInput')) {
    /**
     * Check the Library form. Returns [clean values, error message|null].
     * $imgW/$imgH = the cleaned image's pixel size (keeps the stamp's shape).
     */
    function dstValidateStampInput(PDO $pdo, array $in, int $imgW, int $imgH, ?int $editId = null): array
    {
        $v = [];
        $v['name'] = trim((string)($in['name'] ?? ''));
        if ($v['name'] === '' || mb_strlen($v['name']) > 120) return [null, t('Give the stamp a name (up to 120 characters).')];
        $dup = $pdo->prepare("SELECT COUNT(*) FROM company_stamps WHERE status = 'active' AND name = ? AND stamp_id <> ?");
        $dup->execute([$v['name'], (int)$editId]);
        if ($dup->fetchColumn()) return [null, t('Another active stamp already has this name.')];

        $v['kind'] = (string)($in['kind'] ?? 'seal');
        if (!isset(dstKinds()[$v['kind']])) return [null, t('Choose what kind of stamp this is.')];

        $wmm = filter_var($in['width_mm'] ?? null, FILTER_VALIDATE_FLOAT);
        if ($wmm === false || $wmm < 10 || $wmm > 200) return [null, t('The real width must be between 10 and 200 mm.')];
        $sharp = dstMaxSharpWidthMm($imgW);
        if ($wmm > $sharp) return [null, sprintf(t('This photo is only sharp up to %s mm wide. Enter a smaller width, or add a clearer, closer photo of the stamp.'), rtrim(rtrim(number_format($sharp, 1, '.', ''), '0'), '.'))];
        $hmm = round($wmm * $imgH / max(1, $imgW), 2);
        if ($hmm < 5 || $hmm > 200) return [null, t('With this width the stamp would be taller than 200 mm. Enter a smaller width.')];
        $v['width_mm'] = round($wmm, 2); $v['height_mm'] = $hmm;

        $op = filter_var($in['default_opacity'] ?? 100, FILTER_VALIDATE_INT);
        if ($op === false || $op < 60 || $op > 100) return [null, t('Ink strength must be between 60 and 100.')];
        $v['default_opacity'] = $op;

        $ink = strtolower(trim((string)($in['ink_color'] ?? '')));
        if (!preg_match('/^#[0-9a-f]{6}$/', $ink)) return [null, t('The ink colour is not valid.')];
        $v['ink_color'] = $ink;

        $v['date_format'] = (string)($in['date_format'] ?? 'd/m/Y');
        if (!isset(dstDateFormats()[$v['date_format']])) return [null, t('Choose a date format from the list.')];

        $box = [];
        foreach (['date_box_x', 'date_box_y', 'date_box_w', 'date_box_h'] as $k) {
            $raw = $in[$k] ?? '';
            $box[$k] = ($raw === '' || $raw === null) ? null : filter_var($raw, FILTER_VALIDATE_FLOAT);
        }
        $given = array_filter($box, fn($x) => $x !== null);
        if ($given && count($given) < 4) return [null, t('The date area is incomplete. Draw it again or remove it.')];
        if (count($given) === 4) {
            foreach ($box as $x) if ($x === false || $x < 0 || $x > 1) return [null, t('The date area must lie inside the stamp.')];
            if ($box['date_box_w'] < 0.05 || $box['date_box_h'] < 0.03) {
                return [null, t('The date area is too small. Draw it larger.')];
            }
            if ($box['date_box_x'] + $box['date_box_w'] > 1.0001 || $box['date_box_y'] + $box['date_box_h'] > 1.0001) {
                return [null, t('The date area must lie inside the stamp.')];
            }
            foreach ($box as $k => $x) $v[$k] = round($x, 4);
        } else {
            foreach ($box as $k => $x) $v[$k] = null;
        }

        $v['use_scope'] = (string)($in['use_scope'] ?? 'all');
        if (!in_array($v['use_scope'], ['all', 'chosen'], true)) return [null, t('Choose who may use this stamp.')];
        $ids = array_values(array_unique(array_filter(array_map('intval', (array)($in['user_ids'] ?? [])))));
        if ($v['use_scope'] === 'chosen') {
            if (!$ids) return [null, t('Choose at least one person who may use this stamp.')];
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $chk = $pdo->prepare("SELECT user_id FROM users WHERE is_active = 1 AND user_id IN ($ph)");
            $chk->execute($ids);
            $found = array_map('intval', $chk->fetchAll(PDO::FETCH_COLUMN));
            if (count($found) !== count($ids)) return [null, t('One of the chosen people is not an active user.')];
            $v['user_ids'] = $found;
        } else {
            $v['user_ids'] = [];
        }
        return [$v, null];
    }
}
