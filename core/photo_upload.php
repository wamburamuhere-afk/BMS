<?php
/**
 * core/photo_upload.php — product and party photos, saved safely and small.
 *
 * Every photo is redrawn as a new picture: anything hidden in the file (program code, the place
 * where a phone took it) is gone, it stands the right way up, and it is at most
 * BMS_PHOTO_MAX_SIDE pixels so pages open quickly. The name and ending come from the server.
 */
require_once __DIR__ . '/tenant_bootstrap.php';

const BMS_PHOTO_MAX_SIDE   = 1600;
const BMS_PHOTO_MAX_BYTES  = 2097152;    // 2 MB, as on every product form
const BMS_PHOTO_MAX_PIXELS = 50000000;   // a small file can unpack into a picture that fills the memory

if (!function_exists('bmsMoveUploadedPhoto')) {
    /** The only call that touches PHP's upload machinery; a CLI test defines its own copy first. */
    function bmsMoveUploadedPhoto(string $tmp, string $dest): bool
    {
        return is_uploaded_file($tmp) && move_uploaded_file($tmp, $dest);
    }
}

if (!function_exists('bmsRedrawPhoto')) {
    /** Redraw the picture in place, in its own format. False when it is not a readable photo. */
    function bmsRedrawPhoto(string $file, int $maxSide = BMS_PHOTO_MAX_SIDE): bool
    {
        $info = @getimagesize($file);
        if (!$info || $info[0] < 1 || $info[1] < 1 || $info[0] * $info[1] > BMS_PHOTO_MAX_PIXELS) return false;
        $type = $info[2];
        $open = [IMAGETYPE_JPEG => 'imagecreatefromjpeg', IMAGETYPE_PNG => 'imagecreatefrompng', IMAGETYPE_GIF => 'imagecreatefromgif', IMAGETYPE_WEBP => 'imagecreatefromwebp'][$type] ?? null;
        if ($open === null || !function_exists($open)) return false;

        // About 5 bytes a pixel while it is open; give this request room for a big phone photo.
        $need  = (int)($info[0] * $info[1] * 5 + 64 * 1048576);
        $limit = ini_get('memory_limit');
        $have  = $limit === '-1' ? PHP_INT_MAX : (int)$limit * (['k' => 1024, 'm' => 1048576, 'g' => 1073741824][strtolower(substr((string)$limit, -1))] ?? 1);
        if ($have < $need + memory_get_usage()) @ini_set('memory_limit', (string)($need + memory_get_usage()));

        $turn = 0;
        if ($type === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
            $exif = @exif_read_data($file);
            $turn = [3 => 180, 6 => 270, 8 => 90][(int)($exif['Orientation'] ?? 1)] ?? 0;
        }
        $src = @$open($file);
        if (!$src) return false;
        $w = imagesx($src); $h = imagesy($src);
        $scale = min(1, $maxSide / max($w, $h));
        $nw = max(1, (int)round($w * $scale)); $nh = max(1, (int)round($h * $scale));
        $new = imagecreatetruecolor($nw, $nh);
        if ($type !== IMAGETYPE_JPEG) {   // keep a see-through background
            imagealphablending($new, false);
            imagesavealpha($new, true);
            imagefill($new, 0, 0, imagecolorallocatealpha($new, 255, 255, 255, 127));
        }
        imagecopyresampled($new, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
        imagedestroy($src);
        if ($turn && ($r = imagerotate($new, $turn, 0))) { imagedestroy($new); $new = $r; }

        $part = $file . '.part';
        if ($type === IMAGETYPE_GIF) {   // GIF has one see-through colour, not degrees of it: mark those pixels first
            $w = imagesx($new); $h = imagesy($new); $seen = false;
            for ($y = 0; $y < $h; $y++) for ($x = 0; $x < $w; $x++) {
                if (((imagecolorat($new, $x, $y) >> 24) & 127) > 63) { imagesetpixel($new, $x, $y, 0xFF00FE); $seen = true; }
            }
            imagetruecolortopalette($new, false, 255);
            if ($seen) imagecolortransparent($new, imagecolorclosest($new, 255, 0, 254));
        }
        $ok = match ($type) {
            IMAGETYPE_JPEG => imagejpeg($new, $part, 85),
            IMAGETYPE_PNG  => imagepng($new, $part, 6),
            IMAGETYPE_GIF  => imagegif($new, $part),
            IMAGETYPE_WEBP => imagewebp($new, $part, 85),
        };
        imagedestroy($new);
        if (!$ok || !is_file($part) || filesize($part) === 0 || !@rename($part, $file)) { @unlink($part); return false; }
        @chmod($file, 0644);
        return true;
    }
}

if (!function_exists('bmsStoreProductPhoto')) {
    /**
     * Save an uploaded product photo ($_FILES entry) in this company's own folder and return its
     * web path, or null when none was sent. InvalidArgumentException = a message for the user.
     */
    function bmsStoreProductPhoto(PDO $pdo, ?array $f): ?string
    {
        if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return null;
        if (is_array($f['error'])) throw new InvalidArgumentException(t('The photo could not be uploaded. Please try again.'));
        if (in_array($f['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) throw new InvalidArgumentException(t('The photo is too large. The maximum is 2 MB.'));
        if ($f['error'] !== UPLOAD_ERR_OK || !is_file((string)$f['tmp_name'])) throw new InvalidArgumentException(t('The photo could not be uploaded. Please try again.'));
        $size = (int)filesize($f['tmp_name']);
        if ($size > BMS_PHOTO_MAX_BYTES) throw new InvalidArgumentException(sprintf(t('The photo is too large (%s MB). The maximum is 2 MB.'), round($size / 1048576, 1)));
        $info = @getimagesize($f['tmp_name']);
        $ext  = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_GIF => 'gif', IMAGETYPE_WEBP => 'webp'][$info[2] ?? 0] ?? null;
        if ($ext === null) throw new InvalidArgumentException(t('Invalid file type. Only JPG, PNG, GIF, and WebP images are allowed.'));
        if (function_exists('assertUploadWithinQuota')) assertUploadWithinQuota($pdo, $size);

        $name = bin2hex(random_bytes(16)) . '.' . $ext;
        $dest = bmsUploadsDir('products') . $name;
        if (!bmsMoveUploadedPhoto((string)$f['tmp_name'], $dest)) throw new InvalidArgumentException(t('The photo could not be uploaded. Please try again.'));
        if (!bmsRedrawPhoto($dest)) {
            @unlink($dest);
            throw new InvalidArgumentException(t('This photo could not be read. Please choose another one.'));
        }
        return bmsUploadsRel('products') . $name;
    }
}

if (!function_exists('bmsDeleteProductPhoto')) {
    /** Remove a photo file nobody uses any more — only inside an uploads/…/products/ folder. */
    function bmsDeleteProductPhoto(PDO $pdo, ?string $rel): void
    {
        $rel = str_replace('\\', '/', trim((string)$rel));
        if (strpos($rel, '..') !== false || !preg_match('#^uploads/(?:t\d+/)?products/[A-Za-z0-9._-]+$#', $rel)) return;
        $st = $pdo->prepare('SELECT 1 FROM products WHERE image_url = ? LIMIT 1');
        $st->execute([$rel]);
        if ($st->fetchColumn()) return;
        $abs = dirname(__DIR__) . '/' . $rel;
        if (is_file($abs)) @unlink($abs);
    }
}
