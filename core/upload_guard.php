<?php
/**
 * core/upload_guard.php — the one gate every uploaded file passes (.claude/security.md §19).
 *
 * roots.php calls bmsGuardUploads() on every web request, before any handler runs. So a file
 * that could run on the server (photo.php, an image with code inside saved as .phtml …) is
 * refused for ALL upload screens, including ones written later, and nothing is half-saved.
 * Handlers keep their own narrower rules (types, size, quota).
 *
 * Two more layers stand behind it: the root .htaccess never runs or serves a program under
 * uploads/, and photos shown to the public are redrawn (core/photo_upload.php).
 *
 * No other dependency than t(), so actions/register_tenant.php (no roots.php) can use it too.
 */

/** File endings a company may upload. Anything else is refused. */
const BMS_UPLOAD_IMAGES = ['jpg', 'jpeg', 'jfif', 'png', 'gif', 'webp', 'bmp'];
const BMS_UPLOAD_OTHERS = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'odt', 'ods', 'odp', 'rtf', 'txt', 'csv',
                           'heic', 'heif', 'tif', 'tiff', 'svg', 'zip', 'rar', '7z', 'dwg', 'dxf', 'mpp', 'msg', 'eml', 'xlsm'];

if (!function_exists('bmsUploadFlatten')) {
    /** $_FILES in any shape (one file, name[], name[a][b]) → a flat list of name/tmp_name/error. */
    function bmsUploadFlatten(array $files): array
    {
        $out = [];
        $walk = function ($name, $tmp, $err) use (&$walk, &$out): void {
            if (is_array($name)) {
                foreach ($name as $k => $v) $walk($v, $tmp[$k] ?? '', $err[$k] ?? UPLOAD_ERR_NO_FILE);
                return;
            }
            $out[] = ['name' => (string)$name, 'tmp_name' => (string)$tmp, 'error' => (int)$err];
        };
        foreach ($files as $f) {
            if (is_array($f) && isset($f['name'])) $walk($f['name'], $f['tmp_name'] ?? '', $f['error'] ?? UPLOAD_ERR_NO_FILE);
        }
        return $out;
    }
}

if (!function_exists('bmsUploadProblem')) {
    /**
     * Why this file may not be uploaded, in plain words, or null when it is fine.
     * $extraExt: endings allowed for one screen only (backup restore: sql).
     */
    function bmsUploadProblem(string $name, string $tmp, array $extraExt = []): ?string
    {
        $base  = basename(str_replace('\\', '/', $name));
        $label = mb_strimwidth(preg_replace('/[^\P{C}]+/u', '', $base) ?? '', 0, 80, '…');
        $bad   = sprintf(t('"%s" cannot be uploaded. Use a PDF, Word, Excel or image file.'), $label);

        // A program ending anywhere in the name (photo.php, photo.php.jpg, .htaccess) is never a document.
        if ($base === '' || $base[0] === '.' || strpbrk($name, "\0\r\n") !== false
            || preg_match('/\.(php\d*|phtml?|phar|pht|phps|shtml?|cgi|htaccess|htpasswd)(\.|\s|$)/i', $base)) {
            return $bad;
        }
        $ext = strtolower(pathinfo($base, PATHINFO_EXTENSION));
        if ($ext !== '' && !in_array($ext, array_merge(BMS_UPLOAD_IMAGES, BMS_UPLOAD_OTHERS, $extraExt), true)) return $bad;

        if (!is_file($tmp)) return null;   // nothing arrived: the handler reports it
        if (filesize($tmp) === 0) return null;
        $mime  = function_exists('finfo_open') ? (string)(new finfo(FILEINFO_MIME_TYPE))->file($tmp) : '';
        $head  = (string)file_get_contents($tmp, false, null, 0, 1024);
        $isPic = @getimagesize($tmp) !== false;
        $isPdf = strpos($head, '%PDF-') !== false;
        $mismatch = sprintf(t('"%s" is not a real %s file. Please choose another file.'), $label, strtoupper($ext));

        if ($ext === '') return $isPic || $isPdf ? null : $bad;               // e.g. a camera "blob"
        if (in_array($ext, BMS_UPLOAD_IMAGES, true)) return $isPic ? null : $mismatch;
        if ($ext === 'pdf') return $isPdf ? null : $mismatch;
        if ($ext === 'svg') {
            // Drawn inside a page an SVG cannot run anything; opened by itself its scripts would.
            $svg = (string)file_get_contents($tmp);
            return stripos($svg, '<svg') !== false
                && !preg_match('/<\s*(?:[\w-]+:)?(script|foreignObject|iframe|object|embed)|\bon[a-z]+\s*=|javascript:|<!ENTITY/i', $svg) ? null : $bad;
        }
        // Programs renamed to a document ending.
        if (preg_match('~^(text/x-php|text/x-shellscript|application/x-(httpd-php|php|executable|pie-executable|sharedlib|dosexec|mach-binary|msdownload))$~', $mime)
            || preg_match('/^\s*(<\?php|#!\s*\/)/i', $head)) {
            return $mismatch;
        }
        return null;
    }
}

if (!function_exists('bmsUploadReadableName')) {
    /** The user's file name reduced to letters, digits and dashes plus its ending, for screens that show it. */
    function bmsUploadReadableName(string $name): string
    {
        $base = trim(preg_replace('/[^A-Za-z0-9]+/', '-', pathinfo($name, PATHINFO_FILENAME)) ?? '', '-');
        $ext  = preg_replace('/[^a-z0-9]/', '', strtolower(pathinfo($name, PATHINFO_EXTENSION)));
        return (substr($base, 0, 40) ?: 'file') . ($ext !== '' ? '.' . $ext : '');
    }
}

if (!function_exists('bmsGuardUploads')) {
    /** Check every file of this request; the first bad one ends the request with a clear message. */
    function bmsGuardUploads(): void
    {
        if (PHP_SAPI === 'cli' || empty($_FILES)) return;
        $path  = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        $extra = preg_match('~/api/backup_actions(\.php)?$~', $path) ? ['sql'] : [];
        foreach (bmsUploadFlatten($_FILES) as $f) {
            if ($f['error'] !== UPLOAD_ERR_OK) continue;
            $why = bmsUploadProblem($f['name'], $f['tmp_name'], $extra);
            if ($why === null) continue;
            error_log('Upload refused on ' . $path . ' by user ' . (int)($_SESSION['user_id'] ?? 0) . ': ' . json_encode(mb_substr($f['name'], 0, 120)));
            bmsRefuseUpload($why, strpos($path, '/api/mobile/') !== false);
        }
    }

    /** The screens read {success:false,message}; the phone app reads the 422; a plain form gets a small page. */
    function bmsRefuseUpload(string $why, bool $mobile = false): void
    {
        while (ob_get_level() > 0) ob_end_clean();
        $xhr  = strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';
        $form = !$mobile && !$xhr && stripos((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'text/html') !== false;
        if ($form) {
            http_response_code(422);
            header('Content-Type: text/html; charset=utf-8');
            $e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
            echo '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>'
               . $e(t('File not accepted')) . '</title></head><body style="font-family:system-ui,sans-serif;background:#f8f9fa;margin:0;padding:40px 16px">'
               . '<div style="max-width:480px;margin:auto;background:#fff;border:1px solid #dbe4f3;border-radius:12px;padding:24px">'
               . '<h1 style="font-size:1.25rem;margin:0 0 8px">' . $e(t('File not accepted')) . '</h1><p>' . $e($why) . '</p><p>' . $e(t('Nothing was saved.')) . '</p>'
               . '<a href="javascript:history.back()" style="display:inline-block;background:#0d6efd;color:#fff;padding:10px 18px;border-radius:6px;text-decoration:none">'
               . $e(t('Go back')) . '</a></div></body></html>';
            exit;
        }
        http_response_code($mobile ? 422 : 200);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'status' => 'error', 'message' => $why], JSON_UNESCAPED_UNICODE);
        exit;
    }
}
