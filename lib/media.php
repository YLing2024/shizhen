<?php
/**
 * Media inspection and derivative generation (GD only, no external binaries).
 */
declare(strict_types=1);

if (!defined('SHIZHEN')) {
    http_response_code(404);
    exit;
}

/** Maps a real, sniffed MIME to our canonical extension. */
function sz_mime_to_ext(string $mime): ?string
{
    return match (strtolower(trim(explode(';', $mime)[0]))) {
        'image/jpeg', 'image/pjpeg' => 'jpg',
        'image/png'                 => 'png',
        'image/gif'                 => 'gif',
        'image/webp'                => 'webp',
        'video/mp4', 'application/mp4' => 'mp4',
        'video/webm'                => 'webm',
        'video/quicktime'           => 'mov',
        default                     => null,
    };
}

/** Extension → expected kind. Used at init time before the real MIME is known. */
function sz_ext_kind(string $ext): ?string
{
    return match (strtolower($ext)) {
        'jpg', 'jpeg', 'png', 'gif', 'webp' => 'image',
        'mp4', 'webm', 'mov'                => 'video',
        default                             => null,
    };
}

/**
 * Generates a downscaled thumbnail for a still image.
 * Returns the thumbnail extension ('webp' or 'jpg'), '' for GIFs (kept as-is),
 * or null when no thumbnail could be produced (caller may fall back to original).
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
    if (($w * $h) > SZ_MAX_PIXELS) {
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

    // Respect camera EXIF orientation for JPEGs when the extension is present.
    $orientation = 1;
    if ($type === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
        $exif = @exif_read_data($src);
        if (is_array($exif) && isset($exif['Orientation'])) {
            $orientation = (int)$exif['Orientation'];
        }
    }
    if (in_array($orientation, [2, 3, 4, 5, 6, 7, 8], true)) {
        $rotated = match ($orientation) {
            3, 4 => imagerotate($srcImg, 180, 0),
            6, 7 => imagerotate($srcImg, -90, 0),
            5, 8 => imagerotate($srcImg, 90, 0),
            default => null,
        };
        // Flips (2,4,5,7) are approximated by rotation only; acceptable for thumbs.
        if ($rotated instanceof GdImage) {
            imagedestroy($srcImg);
            $srcImg = $rotated;
            $w = imagesx($srcImg);
            $h = imagesy($srcImg);
        }
    }

    $scale = min(1.0, SZ_THUMB_MAX / max($w, $h));
    $nw = max(1, (int)round($w * $scale));
    $nh = max(1, (int)round($h * $scale));
    $dst = imagecreatetruecolor($nw, $nh);
    if (!$dst instanceof GdImage) {
        imagedestroy($srcImg);
        return null;
    }
    imagealphablending($dst, false);
    imagesavealpha($dst, true);
    $transparent = imagecolorallocatealpha($dst, 0, 0, 0, 127);
    imagefilledrectangle($dst, 0, 0, $nw, $nh, $transparent);
    imagecopyresampled($dst, $srcImg, 0, 0, 0, 0, $nw, $nh, $w, $h);
    imagedestroy($srcImg);

    $ext = function_exists('imagewebp') ? 'webp' : 'jpg';
    $dest = $destBase . '.' . $ext;
    $ok = $ext === 'webp' ? @imagewebp($dst, $dest, 82) : @imagejpeg($dst, $dest, 85);
    imagedestroy($dst);
    if (!$ok) {
        @unlink($dest);
        return null;
    }
    return $ext;
}

/**
 * Stores a client-provided poster (data URL) for a video. The poster is
 * produced in the browser because the host has no ffmpeg.
 * Returns the extension ('jpg') or '' when nothing usable arrived.
 */
function sz_save_poster(string $dataUrl, string $destBase): string
{
    if ($dataUrl === '' || strlen($dataUrl) > SZ_POSTER_MAX_BYTES) {
        return '';
    }
    if (!preg_match('#^data:image/jpeg;base64,([A-Za-z0-9+/=\s]+)$#', $dataUrl, $m)) {
        return '';
    }
    $bin = base64_decode(preg_replace('/\s+/', '', $m[1]) ?? '', true);
    if ($bin === false || strlen($bin) < 512) {
        return '';
    }
    $info = @getimagesizefromstring($bin);
    if ($info === false || $info[2] !== IMAGETYPE_JPEG) {
        return '';
    }
    if (($info[0] * $info[1]) > SZ_MAX_PIXELS) {
        return '';
    }
    $dest = $destBase . '.jpg';
    if (@file_put_contents($dest, $bin) === false) {
        return '';
    }
    return 'jpg';
}

function sz_finfo_mime(string $path): string
{
    if (function_exists('finfo_open')) {
        $f = finfo_open(FILEINFO_MIME_TYPE);
        if ($f !== false) {
            $mime = finfo_file($f, $path);
            finfo_close($f);
            if (is_string($mime)) {
                return strtolower($mime);
            }
        }
    }
    return 'application/octet-stream';
}
