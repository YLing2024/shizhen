<?php
/**
 * Media sniffing and derivative generation using GD and fileinfo only.
 *
 * No ffmpeg: video metadata/posters are captured in the browser and validated
 * here. Image thumbnails are WebP when GD supports it, otherwise JPEG with
 * alpha flattened onto the paper background. GIFs are intentionally not
 * thumbnailed (animation would be lost), so the original is served.
 */
declare(strict_types=1);

if (!defined('SHIZHEN')) {
    http_response_code(404);
    exit;
}

/**
 * Maps a sniffed MIME type to our canonical extension, or null if unsupported.
 * Filename extensions are never trusted on their own.
 */
function sz_mime_to_ext(string $mime): ?string
{
    return match (strtolower(trim(explode(';', $mime)[0]))) {
        'image/jpeg', 'image/pjpeg'   => 'jpg',
        'image/png'                   => 'png',
        'image/gif'                   => 'gif',
        'image/webp'                  => 'webp',
        'video/mp4', 'application/mp4' => 'mp4',
        'video/webm'                  => 'webm',
        'video/quicktime'             => 'mov',
        default                       => null,
    };
}

/** Canonicalises user extension aliases (jpeg -> jpg) for comparison/storage. */
function sz_canonical_ext(string $ext): string
{
    $ext = strtolower(trim($ext));
    return $ext === 'jpeg' ? 'jpg' : $ext;
}

/** Extension -> declared kind, used at init before bytes are sniffed. */
function sz_ext_kind(string $ext): ?string
{
    return match (sz_canonical_ext($ext)) {
        'jpg', 'png', 'gif', 'webp' => 'image',
        'mp4', 'webm', 'mov'        => 'video',
        default                     => null,
    };
}

/**
 * Generates a downscaled thumbnail for a still image.
 *
 * @param string $src      Path to the stored original.
 * @param string $destBase Destination path without extension.
 * @return ?string 'webp'/'jpg' on success, '' for GIFs (no thumb by policy),
 *                 null when the file cannot be decoded or written.
 */
function sz_make_image_thumb(string $src, string $destBase): ?string
{
    $info = @getimagesize($src);
    if ($info === false) {
        return null;
    }
    [$w, $h, $type] = $info;
    if ($w <= 0 || $h <= 0) {
        return null;
    }
    if ($type === IMAGETYPE_GIF) {
        return '';
    }
    if ($w * $h > SZ_MAX_PIXELS) {
        return null;
    }

    $srcImg = match ($type) {
        IMAGETYPE_JPEG => @imagecreatefromjpeg($src),
        IMAGETYPE_PNG  => @imagecreatefrompng($src),
        IMAGETYPE_WEBP => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($src) : false,
        default        => false,
    };
    if (!$srcImg instanceof GdImage) {
        return null;
    }
    if (!imageistruecolor($srcImg) && !imagepalettetotruecolor($srcImg)) {
        imagedestroy($srcImg);
        return null;
    }

    // JPEG EXIF orientation: rotate/flip the decoded pixels so the thumbnail
    // is upright even in clients that ignore EXIF. Parsed in pure PHP so the
    // exif extension is not a hard hosting requirement.
    if ($type === IMAGETYPE_JPEG) {
        $orientation = sz_jpeg_orientation($src);
        $srcImg = sz_apply_orientation($srcImg, $orientation);
        $w = imagesx($srcImg);
        $h = imagesy($srcImg);
    }

    $scale = min(1.0, SZ_THUMB_MAX / max($w, $h));
    $nw = max(1, (int)round($w * $scale));
    $nh = max(1, (int)round($h * $scale));
    $dst = imagecreatetruecolor($nw, $nh);
    if (!$dst instanceof GdImage) {
        imagedestroy($srcImg);
        return null;
    }

    $ext = function_exists('imagewebp') ? 'webp' : 'jpg';
    if ($ext === 'webp') {
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        $transparent = imagecolorallocatealpha($dst, 0, 0, 0, 127);
        imagefilledrectangle($dst, 0, 0, $nw, $nh, $transparent);
    } else {
        // JPEG cannot carry alpha: composite transparent images onto paper.
        imagealphablending($dst, true);
        $bg = imagecolorallocate($dst, 0xf6, 0xf4, 0xee);
        imagefilledrectangle($dst, 0, 0, $nw, $nh, (int)$bg);
    }
    imagecopyresampled($dst, $srcImg, 0, 0, 0, 0, $nw, $nh, $w, $h);
    imagedestroy($srcImg);

    $dest = $destBase . '.' . $ext;
    $ok = $ext === 'webp' ? @imagewebp($dst, $dest, 82) : @imagejpeg($dst, $dest, 85);
    imagedestroy($dst);
    if (!$ok) {
        if (is_file($dest)) {
            @unlink($dest);
        }
        return null;
    }
    return $ext;
}

/**
 * Applies the 8 EXIF orientation transforms to a GD image, returning the
 * (possibly new) image. Unknown values leave the image untouched.
 */
function sz_apply_orientation(GdImage $img, int $orientation): GdImage
{
    switch ($orientation) {
        case 2:
            imageflip($img, IMG_FLIP_HORIZONTAL);
            break;
        case 3:
            $rot = imagerotate($img, 180, 0);
            if ($rot instanceof GdImage) {
                imagedestroy($img);
                $img = $rot;
            }
            break;
        case 4:
            imageflip($img, IMG_FLIP_VERTICAL);
            break;
        case 5:
            imageflip($img, IMG_FLIP_HORIZONTAL);
            $rot = imagerotate($img, 90, 0);
            if ($rot instanceof GdImage) {
                imagedestroy($img);
                $img = $rot;
            }
            break;
        case 6:
            $rot = imagerotate($img, -90, 0);
            if ($rot instanceof GdImage) {
                imagedestroy($img);
                $img = $rot;
            }
            break;
        case 7:
            imageflip($img, IMG_FLIP_HORIZONTAL);
            $rot = imagerotate($img, -90, 0);
            if ($rot instanceof GdImage) {
                imagedestroy($img);
                $img = $rot;
            }
            break;
        case 8:
            $rot = imagerotate($img, 90, 0);
            if ($rot instanceof GdImage) {
                imagedestroy($img);
                $img = $rot;
            }
            break;
    }
    return $img;
}

/**
 * Reads the EXIF orientation tag (0x0112) from a JPEG without the exif
 * extension. Walks JPEG markers, locates the APP1 Exif segment and parses
 * IFD0 in both little- and big-endian TIFF byte orders. Falls back to 1.
 */
function sz_jpeg_orientation(string $path): int
{
    $fp = @fopen($path, 'rb');
    if ($fp === false) {
        return 1;
    }
    try {
        if (fread($fp, 2) !== "\xFF\xD8") {
            return 1;
        }
        while (!feof($fp)) {
            $byte = fgetc($fp);
            if ($byte !== "\xFF") {
                continue;
            }
            $marker = fgetc($fp);
            while ($marker === "\xFF") {
                $marker = fgetc($fp);
            }
            if ($marker === false) {
                break;
            }
            $m = ord($marker);
            if ($m === 0xD8 || $m === 0x01 || ($m >= 0xD0 && $m <= 0xD7)) {
                continue;
            }
            if ($m === 0xD9 || $m === 0xDA) {
                break;
            }
            $lenBytes = fread($fp, 2);
            if (!is_string($lenBytes) || strlen($lenBytes) < 2) {
                break;
            }
            $len = unpack('n', $lenBytes)[1];
            if ($len < 2) {
                break;
            }
            $payloadLen = $len - 2;
            if ($m === 0xE1 && $payloadLen > 6 && $payloadLen <= 1024 * 1024) {
                $payload = fread($fp, $payloadLen);
                if (is_string($payload) && str_starts_with($payload, "Exif\0\0")) {
                    $orientation = sz_parse_exif_orientation(substr($payload, 6));
                    if ($orientation >= 1 && $orientation <= 8) {
                        return $orientation;
                    }
                }
            } elseif (fseek($fp, $payloadLen, SEEK_CUR) !== 0) {
                break;
            }
        }
    } finally {
        fclose($fp);
    }
    return 1;
}

/** Parses the orientation tag from a TIFF header/IFD0 blob (see sz_jpeg_orientation). */
function sz_parse_exif_orientation(string $tiff): int
{
    $len = strlen($tiff);
    if ($len < 8) {
        return 1;
    }
    $endian = substr($tiff, 0, 2);
    if ($endian !== 'II' && $endian !== 'MM') {
        return 1;
    }
    $le = $endian === 'II';
    $u16 = static function (string $s, int $off, bool $little): int {
        $a = ord($s[$off]);
        $b = ord($s[$off + 1]);
        return $little ? ($a | ($b << 8)) : (($a << 8) | $b);
    };
    $u32 = static function (string $s, int $off, bool $little): int {
        $b = [$s[$off], $s[$off + 1], $s[$off + 2], $s[$off + 3]];
        $v = $little
            ? (ord($b[0]) | (ord($b[1]) << 8) | (ord($b[2]) << 16) | (ord($b[3]) << 24))
            : ((ord($b[0]) << 24) | (ord($b[1]) << 16) | (ord($b[2]) << 8) | ord($b[3]));
        return (int)$v;
    };
    if ($u16($tiff, 2, $le) !== 42) {
        return 1;
    }
    $ifdOffset = $u32($tiff, 4, $le);
    if ($ifdOffset < 8 || $ifdOffset + 2 > $len) {
        return 1;
    }
    $count = $u16($tiff, $ifdOffset, $le);
    $maxEntries = intdiv($len - ($ifdOffset + 2), 12);
    $count = min($count, max(0, $maxEntries));
    for ($i = 0; $i < $count; $i++) {
        $pos = $ifdOffset + 2 + $i * 12;
        $tag = $u16($tiff, $pos, $le);
        $type = $u16($tiff, $pos + 2, $le);
        $n = $u32($tiff, $pos + 4, $le);
        if ($tag === 0x0112 && $type === 3 && $n >= 1) {
            $value = $u16($tiff, $pos + 8, $le);
            return $value >= 1 && $value <= 8 ? $value : 1;
        }
    }
    return 1;
}

/**
 * Validates and stores a client-provided video poster (JPEG data URL).
 * Re-encodes through GD to strip metadata/trailing payload and clamps the
 * longest edge to SZ_THUMB_MAX. Returns 'jpg' or '' when unusable; never
 * throws, because poster failure must not block an upload.
 */
function sz_save_poster(string $dataUrl, string $destBase): string
{
    if ($dataUrl === '' || strlen($dataUrl) > SZ_POSTER_MAX_BYTES) {
        return '';
    }
    if (!preg_match('#^data:image/jpeg;base64,([A-Za-z0-9+/=\s]+)$#', $dataUrl, $m)) {
        return '';
    }
    $b64 = preg_replace('/\s+/', '', $m[1]) ?? '';
    $bin = base64_decode($b64, true);
    if ($bin === false || strlen($bin) < 128) {
        return '';
    }
    $info = @getimagesizefromstring($bin);
    if ($info === false || $info[2] !== IMAGETYPE_JPEG || $info[0] <= 0 || $info[1] <= 0) {
        return '';
    }
    if ($info[0] * $info[1] > SZ_MAX_PIXELS) {
        return '';
    }
    $img = @imagecreatefromstring($bin);
    if (!$img instanceof GdImage) {
        return '';
    }
    if (!imageistruecolor($img) && !imagepalettetotruecolor($img)) {
        imagedestroy($img);
        return '';
    }
    $w = imagesx($img);
    $h = imagesy($img);
    $scale = min(1.0, SZ_THUMB_MAX / max($w, $h));
    $nw = max(1, (int)round($w * $scale));
    $nh = max(1, (int)round($h * $scale));
    $dst = imagecreatetruecolor($nw, $nh);
    if (!$dst instanceof GdImage) {
        imagedestroy($img);
        return '';
    }
    imagefill($dst, 0, 0, (int)imagecolorallocate($dst, 0xf6, 0xf4, 0xee));
    imagecopyresampled($dst, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);
    imagedestroy($img);
    $dest = $destBase . '.jpg';
    $ok = @imagejpeg($dst, $dest, 82);
    imagedestroy($dst);
    if (!$ok) {
        if (is_file($dest)) {
            @unlink($dest);
        }
        return '';
    }
    return 'jpg';
}

/**
 * Detects MIME from file contents. Uses fileinfo when available and falls
 * back to magic-byte checks so shared hosts without the extension still
 * reject disguised text files.
 */
function sz_finfo_mime(string $path): string
{
    if (function_exists('finfo_open')) {
        $f = @finfo_open(FILEINFO_MIME_TYPE);
        if ($f !== false) {
            $mime = @finfo_file($f, $path);
            finfo_close($f);
            if (is_string($mime) && $mime !== '' && $mime !== 'application/octet-stream') {
                return strtolower($mime);
            }
        }
    }
    return sz_magic_mime($path);
}

/** Fallback content sniffing for the supported image/video containers. */
function sz_magic_mime(string $path): string
{
    $fp = @fopen($path, 'rb');
    if ($fp === false) {
        return 'application/octet-stream';
    }
    $head = fread($fp, 64);
    fclose($fp);
    if (!is_string($head) || $head === '') {
        return 'application/octet-stream';
    }
    if (str_starts_with($head, "\xFF\xD8\xFF")) {
        return 'image/jpeg';
    }
    if (str_starts_with($head, "\x89PNG\r\n\x1A\n")) {
        return 'image/png';
    }
    if (str_starts_with($head, 'GIF87a') || str_starts_with($head, 'GIF89a')) {
        return 'image/gif';
    }
    if (strlen($head) >= 12 && substr($head, 0, 4) === 'RIFF' && substr($head, 8, 4) === 'WEBP') {
        return 'image/webp';
    }
    if (strlen($head) >= 12 && substr($head, 4, 4) === 'ftyp') {
        $brand = substr($head, 8, 4);
        return $brand === 'qt  ' ? 'video/quicktime' : 'video/mp4';
    }
    if (str_starts_with($head, "\x1A\x45\xDF\xA3") && stripos($head, 'webm') !== false) {
        return 'video/webm';
    }
    return 'application/octet-stream';
}
