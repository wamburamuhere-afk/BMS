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
