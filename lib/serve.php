<?php
/**
 * Media serving for `/i/<id>.<ext>` and `/t/<id>`.
 *
 * Resolves item metadata from SQLite and streams originals/thumbnails/posters
 * with Range support and immutable cache headers. Paths are built only from
 * validated DB IDs and canonical extensions (no user-controlled path parts).
 */
declare(strict_types=1);

if (!defined('SHIZHEN')) {
    http_response_code(404);
    exit;
}

/** Logs and ignores unlink failures; missing files are not an error. */
function sz_remove_file(string $path): void
{
    if (is_file($path) && !@unlink($path)) {
        error_log('shizhen: could not delete ' . basename($path));
    }
}

/** Serves `/i/<id>.<ext>` originals and `/t/<id>` thumbnails/posters. */
function sz_serve_item(string $id, ?string $requestedExt, string $mode): never
{
    $row = sz_item_by_id($id);
    if ($row === null) {
        sz_send_not_found();
    }

    if ($mode === 'thumb') {
        if ($row['kind'] === 'image') {
            if ($row['thumb_ext'] !== '') {
                $thumbPath = SZ_THUMBS . '/' . $row['id'] . '.' . $row['thumb_ext'];
                if (is_file($thumbPath)) {
                    sz_security_headers();
                    sz_serve_file($thumbPath, sz_mime_for_ext($row['thumb_ext']));
                }
            }
            $origPath = SZ_FILES . '/' . $row['id'] . '.' . $row['ext'];
            if (is_file($origPath)) {
                sz_security_headers();
                sz_serve_file($origPath, $row['mime']);
            }
            sz_send_not_found();
        }
        if ($row['kind'] === 'video' && $row['poster_ext'] !== '') {
            $posterPath = SZ_POSTERS . '/' . $row['id'] . '.' . $row['poster_ext'];
            if (is_file($posterPath)) {
                sz_security_headers();
                sz_serve_file($posterPath, sz_mime_for_ext($row['poster_ext']));
            }
        }
        sz_send_not_found();
    }

    if ($requestedExt === null || strtolower($requestedExt) !== $row['ext']) {
        header('Location: /i/' . $row['id'] . '.' . $row['ext'], true, 301);
        exit;
    }
    $path = SZ_FILES . '/' . $row['id'] . '.' . $row['ext'];
    if (!is_file($path)) {
        sz_send_not_found();
    }
    $download = isset($_GET['dl']) && $_GET['dl'] !== '0' && $_GET['dl'] !== '';
    $downloadName = null;
    if ($download) {
        $stem = pathinfo($row['name'], PATHINFO_FILENAME);
        $stem = $stem !== '' ? $stem : $row['id'];
        $downloadName = $stem . '.' . $row['ext'];
    }
    sz_security_headers();
    sz_serve_file($path, $row['mime'], $downloadName, !$download);
}

/** Human-readable byte size used in quota errors (binary units). */
function sz_human_bytes(int $bytes): string
{
    if ($bytes >= 1073741824) {
        return number_format($bytes / 1073741824, 2) . ' GB';
    }
    if ($bytes >= 1048576) {
        return number_format($bytes / 1048576, 1) . ' MB';
    }
    if ($bytes >= 1024) {
        return number_format($bytes / 1024, 0) . ' KB';
    }
    return $bytes . ' B';
}
