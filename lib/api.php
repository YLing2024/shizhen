<?php
/**
 * JSON API dispatch and handlers: public listing, admin stats, chunked upload
 * (init/chunk/status/finish), deletion and public media serving.
 *
 * Error contract: every failure returns `{ok:false,error}` with an HTTP status
 * appropriate to the cause (400/401/403/404/405/409/413/415/429/500/507).
 * Upload handlers never reveal filesystem paths or exception traces.
 */
declare(strict_types=1);

if (!defined('SHIZHEN')) {
    http_response_code(404);
    exit;
}

/** Routes `/api/*` requests. Unknown paths return JSON 404. */
function sz_api_dispatch(string $method, string $path): void
{
    if ($path === '/api/public/list') {
        if ($method !== 'GET') {
            sz_method_not_allowed('GET');
        }
        sz_api_public_list();
    }

    if ($path === '/api/admin/stats') {
        if ($method !== 'GET') {
            sz_method_not_allowed('GET');
        }
        sz_require_user();
        sz_json(['ok' => true, 'stats' => sz_storage_stats()]);
    }

    if ($path === '/api/admin/upload/init') {
        if ($method !== 'POST') {
            sz_method_not_allowed('POST');
        }
        sz_require_user();
        sz_check_origin();
        sz_api_upload_init();
    }

    if ($path === '/api/admin/upload/chunk') {
        if ($method !== 'POST') {
            sz_method_not_allowed('POST');
        }
        sz_require_user();
        sz_check_origin();
        sz_api_upload_chunk();
    }

    if ($path === '/api/admin/upload/status') {
        if ($method !== 'GET') {
            sz_method_not_allowed('GET');
        }
        sz_require_user();
        sz_api_upload_status();
    }

    if ($path === '/api/admin/upload/finish') {
        if ($method !== 'POST') {
            sz_method_not_allowed('POST');
        }
        sz_require_user();
        sz_check_origin();
        sz_api_upload_finish();
    }

    if ($path === '/api/admin/delete') {
        if ($method !== 'POST') {
            sz_method_not_allowed('POST');
        }
        sz_require_user();
        sz_check_origin();
        sz_api_delete();
    }

    sz_fail('not found', 404);
}

/** Public gallery listing with validated pagination parameters. */
function sz_api_public_list(): never
{
    $limit = SZ_PAGE_DEFAULT;
    if (isset($_GET['limit']) && $_GET['limit'] !== '') {
        if (!preg_match('/^\d{1,4}$/', (string)$_GET['limit'])) {
            sz_fail('invalid limit', 400);
        }
        $limit = (int)$_GET['limit'];
        if ($limit < 1) {
            sz_fail('invalid limit', 400);
        }
    }
    $offset = 0;
    if (isset($_GET['offset']) && $_GET['offset'] !== '') {
        if (!preg_match('/^\d{1,10}$/', (string)$_GET['offset'])) {
            sz_fail('invalid offset', 400);
        }
        $offset = (int)$_GET['offset'];
    }
    $data = sz_list_items($limit, $offset);
    sz_json(['ok' => true] + $data);
}

/**
 * Creates an upload session and its empty temp part. Quota admission and the
 * in-flight row insert happen inside one BEGIN IMMEDIATE transaction so
 * concurrent inits cannot over-commit the quota.
 */
function sz_api_upload_init(): never
{
    $in = sz_json_body();
    $name = sz_clean_name((string)($in['name'] ?? ''));
    $size = (int)($in['size'] ?? 0);
    if ($name === '' || $size <= 0) {
        sz_fail('name and size are required', 400);
    }
    if ($size > SZ_MAX_UPLOAD) {
        sz_fail('文件超过 ' . sz_human_bytes(SZ_MAX_UPLOAD) . ' 上限', 413);
    }
    $ext = sz_canonical_ext(pathinfo($name, PATHINFO_EXTENSION));
    $kind = sz_ext_kind($ext);
    if ($kind === null) {
        sz_fail('只支持 jpg / png / gif / webp / mp4 / webm / mov', 415);
    }

    $pdo = sz_db();
    $uid = '';
    $part = '';
    $inTx = false;
    $pdo->exec('BEGIN IMMEDIATE');
    $inTx = true;
    try {
        sz_reap_uploads();
        $stats = sz_storage_stats();
        $pending = sz_pending_upload_bytes();
        if ($stats['used'] + $pending + $size > SZ_QUOTA) {
            $remain = max(0, SZ_QUOTA - $stats['used'] - $pending);
            $pdo->exec('ROLLBACK');
            $inTx = false;
            sz_fail('容量不够了（剩余 ' . sz_human_bytes($remain) . '）', 507);
        }
        $inFlight = (int)$pdo->query('SELECT COUNT(*) FROM uploads')->fetchColumn();
        if ($inFlight >= SZ_MAX_PENDING) {
            $pdo->exec('ROLLBACK');
            $inTx = false;
            sz_fail('同时进行的上传太多了，请稍后重试', 429);
        }
        $uid = sz_rand_hex(12);
        $part = SZ_TMP . '/' . $uid . '.part';
        if (@file_put_contents($part, '') === false) {
            $pdo->exec('ROLLBACK');
            $inTx = false;
            sz_fail('服务器无法创建临时文件', 500);
        }
        $st = $pdo->prepare('INSERT INTO uploads (id, name, kind, size, received, created_at) VALUES (?, ?, ?, ?, 0, ?)');
        $st->execute([$uid, $name, $kind, $size, time()]);
        $pdo->exec('COMMIT');
        $inTx = false;
    } catch (Throwable $e) {
        if ($inTx) {
            try {
                $pdo->exec('ROLLBACK');
            } catch (Throwable $rollbackError) {
                error_log('shizhen init rollback failed: ' . $rollbackError->getMessage());
            }
        }
        if ($part !== '' && is_file($part)) {
            @unlink($part);
        }
        throw $e;
    }

    sz_json([
        'ok'         => true,
        'upload_id'  => $uid,
        'chunk_size' => SZ_CHUNK,
        'upload'     => ['name' => $name, 'size' => $size, 'kind' => $kind],
    ]);
}

/**
 * Accepts one sequential chunk. A per-session exclusive lock covers the
 * offset check and append. Retries of an already-stored chunk (including a
 * short final chunk) are accepted idempotently with `already:true`; gaps and
 * skips return 409 with `expected_index`/`received` so the client can resume.
 */
function sz_api_upload_chunk(): never
{
    $uid = (string)($_GET['upload_id'] ?? '');
    $indexRaw = (string)($_GET['index'] ?? '');
    if (!preg_match('/^[a-f0-9]{16,32}$/', $uid) || !preg_match('/^\d{1,6}$/', $indexRaw)) {
        sz_fail('bad upload reference', 400);
    }
    $index = (int)$indexRaw;
    $pdo = sz_db();
    $st = $pdo->prepare('SELECT * FROM uploads WHERE id = ?');
    $st->execute([$uid]);
    $up = $st->fetch();
    if (!$up) {
        sz_fail('upload session not found', 404);
    }
    $size = (int)$up['size'];
    $expected = $index * SZ_CHUNK;
    $part = SZ_TMP . '/' . $uid . '.part';

    $fp = @fopen($part, 'c+b');
    if ($fp === false) {
        sz_fail('cannot open temp file', 500);
    }
    $locked = false;
    $result = null;
    $failure = null;
    try {
        if (!flock($fp, LOCK_EX)) {
            $failure = ['cannot lock temp file', 500, []];
        } else {
            $locked = true;
            $stat = fstat($fp);
            $current = is_array($stat) ? (int)$stat['size'] : 0;
            $want = $expected < $size ? min(SZ_CHUNK, $size - $expected) : 0;

            if ($expected >= $size) {
                $failure = ['chunk out of order', 409, ['expected_index' => intdiv($size, SZ_CHUNK), 'received' => $current]];
            } elseif ($current > $expected) {
                // A complete copy of this chunk (which may be shorter at EOF)
                // is already on disk: treat the retry as idempotent success.
                if ($want > 0 && $current >= $expected + $want) {
                    $result = ['ok' => true, 'received' => $current, 'already' => true];
                } elseif ($current > $expected && $current < $expected + $want) {
                    // Recover a short partial write inside this chunk.
                    if (@ftruncate($fp, $expected)) {
                        $current = $expected;
                    } else {
                        $failure = ['chunk out of order', 409, ['expected_index' => intdiv($current, SZ_CHUNK), 'received' => $current]];
                    }
                } else {
                    $failure = ['chunk out of order', 409, ['expected_index' => intdiv($current, SZ_CHUNK), 'received' => $current]];
                }
            }
            if ($failure === null && $result === null && $current < $expected) {
                $failure = ['chunk out of order', 409, ['expected_index' => intdiv($current, SZ_CHUNK), 'received' => $current]];
            }
            if ($failure === null && $result === null) {
                if ($want <= 0) {
                    $failure = ['chunk out of order', 409, ['expected_index' => intdiv($size, SZ_CHUNK), 'received' => $current]];
                } else {
                    $file = $_FILES['chunk'] ?? null;
                    if (!is_array($file)) {
                        $failure = ['chunk missing', 400, []];
                    } else {
                        $err = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
                        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
                            $failure = ['chunk too large', 413, []];
                        } elseif ($err !== UPLOAD_ERR_OK) {
                            $failure = ['chunk missing', 400, []];
                        } else {
                            $tmp = (string)($file['tmp_name'] ?? '');
                            if ($tmp === '' || !is_uploaded_file($tmp)) {
                                $failure = ['chunk rejected', 400, []];
                            } else {
                                $chunkLen = (int)@filesize($tmp);
                                if ($chunkLen !== $want || $chunkLen <= 0) {
                                    $failure = ['chunk length mismatch', 400, ['expected_bytes' => $want, 'got' => $chunkLen]];
                                } else {
                                    $failure = sz_append_chunk($fp, $tmp, $expected, $chunkLen);
                                    if ($failure === null) {
                                        $newSize = $expected + $chunkLen;
                                        try {
                                            $pdo->prepare('UPDATE uploads SET received = ? WHERE id = ?')->execute([$newSize, $uid]);
                                        } catch (Throwable $dbError) {
                                            // File size is the source of truth; status can recover.
                                            error_log('shizhen chunk db update failed: ' . $dbError->getMessage());
                                        }
                                        $result = ['ok' => true, 'received' => $newSize];
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }
    } finally {
        if ($locked) {
            flock($fp, LOCK_UN);
        }
        fclose($fp);
    }

    if ($failure !== null) {
        sz_fail($failure[0], $failure[1], $failure[2] ?? []);
    }
    sz_json($result ?? ['ok' => true, 'received' => 0]);
}

/**
 * Appends a received chunk file at $offset. Returns a sz_fail() tuple on
 * failure (after truncating back to the original offset), or null on success.
 *
 * @return ?array{0:string,1:int,2?:array}
 */
function sz_append_chunk($fp, string $tmp, int $offset, int $chunkLen): ?array
{
    $in = @fopen($tmp, 'rb');
    if ($in === false) {
        return ['cannot read chunk', 500, []];
    }
    if (fseek($fp, $offset) !== 0) {
        fclose($in);
        return ['cannot seek temp file', 500, []];
    }
    $written = 0;
    while (!feof($in)) {
        $buf = fread($in, 65536);
        if ($buf === false) {
            break;
        }
        if ($buf === '') {
            continue;
        }
        $bufLen = strlen($buf);
        $sent = 0;
        while ($sent < $bufLen) {
            $n = @fwrite($fp, substr($buf, $sent));
            if ($n === false || $n === 0) {
                break 2;
            }
            $sent += $n;
            $written += $n;
        }
    }
    fclose($in);
    fflush($fp);
    if ($written !== $chunkLen) {
        @ftruncate($fp, $offset);
        return ['write failed', 500, []];
    }
    return null;
}

/** Returns the current temp-file progress for a session so clients can resume. */
function sz_api_upload_status(): never
{
    $uid = (string)($_GET['upload_id'] ?? '');
    if (!preg_match('/^[a-f0-9]{16,32}$/', $uid)) {
        sz_fail('bad upload reference', 400);
    }
    $pdo = sz_db();
    $st = $pdo->prepare('SELECT * FROM uploads WHERE id = ?');
    $st->execute([$uid]);
    $up = $st->fetch();
    if (!$up) {
        sz_fail('upload session not found', 404);
    }
    $part = SZ_TMP . '/' . $uid . '.part';
    clearstatcache(true, $part);
    $received = is_file($part) ? (int)filesize($part) : 0;
    $size = (int)$up['size'];
    sz_json([
        'ok'         => true,
        'upload_id'  => $uid,
        'received'   => $received,
        'size'       => $size,
        'chunk_size' => SZ_CHUNK,
        'complete'   => $received >= $size,
        'upload'     => ['name' => (string)$up['name'], 'size' => $size, 'kind' => (string)$up['kind']],
    ]);
}

/**
 * Completes an upload: verifies byte count, sniffs real MIME, rejects
 * extension/type mismatches, moves the temp file into data/files and records
 * metadata. Video poster/metadata failures are non-fatal by design.
 */
function sz_api_upload_finish(): never
{
    $in = sz_json_body();
    $uid = (string)($in['upload_id'] ?? '');
    if (!preg_match('/^[a-f0-9]{16,32}$/', $uid)) {
        sz_fail('bad upload reference', 400);
    }
    $pdo = sz_db();
    $st = $pdo->prepare('SELECT * FROM uploads WHERE id = ?');
    $st->execute([$uid]);
    $up = $st->fetch();
    if (!$up) {
        sz_fail('upload session not found', 404);
    }
    $part = SZ_TMP . '/' . $uid . '.part';
    clearstatcache(true, $part);
    if (!is_file($part)) {
        sz_fail('temp file missing', 400);
    }
    $actual = (int)filesize($part);
    $expectedSize = (int)$up['size'];
    if ($actual !== $expectedSize) {
        sz_fail('文件还没传完', 409, ['received' => $actual, 'expected' => $expectedSize]);
    }

    $mime = sz_finfo_mime($part);
    $ext = sz_mime_to_ext($mime);
    $declaredExt = sz_canonical_ext(pathinfo((string)$up['name'], PATHINFO_EXTENSION));
    $kind = $ext !== null ? sz_ext_kind($ext) : null;
    if ($ext === null || $kind === null || $ext !== $declaredExt || $kind !== (string)$up['kind']) {
        sz_discard_upload($pdo, $uid, $part);
        sz_fail('文件内容与扩展名不符，或不是受支持的媒体格式', 415);
    }

    $width = 0;
    $height = 0;
    if ($kind === 'image') {
        $info = @getimagesize($part);
        if ($info === false || (int)$info[0] <= 0 || (int)$info[1] <= 0) {
            sz_discard_upload($pdo, $uid, $part);
            sz_fail('无法解析图片内容', 415);
        }
        $width = (int)$info[0];
        $height = (int)$info[1];
        if ($width * $height > SZ_MAX_PIXELS) {
            sz_discard_upload($pdo, $uid, $part);
            sz_fail('图片尺寸过大', 413, ['max_pixels' => SZ_MAX_PIXELS]);
        }
    }

    do {
        $id = sz_rand_id(10);
    } while (sz_item_by_id($id) !== null || is_file(SZ_FILES . '/' . $id . '.' . $ext));

    $dest = SZ_FILES . '/' . $id . '.' . $ext;
    if (!@rename($part, $dest)) {
        sz_fail('无法保存文件', 500);
    }

    $duration = 0.0;
    $thumbExt = '';
    $posterExt = '';
    $title = sz_clean_title((string)($in['title'] ?? ''));
    try {
        if ($kind === 'image') {
            try {
                $thumb = sz_make_image_thumb($dest, SZ_THUMBS . '/' . $id);
                if (is_string($thumb)) {
                    $thumbExt = $thumb;
                }
            } catch (Throwable $thumbError) {
                // A thumbnail failure falls back to serving the original.
                error_log('shizhen thumbnail failed: ' . $thumbError->getMessage());
            }
        } else {
            $width = max(0, min(20000, (int)($in['width'] ?? 0)));
            $height = max(0, min(20000, (int)($in['height'] ?? 0)));
            $duration = (float)($in['duration'] ?? 0);
            if (!is_finite($duration) || $duration < 0 || $duration > 86400) {
                $duration = 0.0;
            }
            try {
                $posterExt = sz_save_poster((string)($in['poster'] ?? ''), SZ_POSTERS . '/' . $id);
            } catch (Throwable $posterError) {
                error_log('shizhen poster failed: ' . $posterError->getMessage());
                $posterExt = '';
            }
        }

        $inTx = false;
        $pdo->exec('BEGIN IMMEDIATE');
        $inTx = true;
        try {
            $stmt = $pdo->prepare(<<<SQL
                INSERT INTO items (id, kind, ext, mime, name, title, size, width, height, duration, thumb_ext, poster_ext, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                SQL);
            $stmt->execute([
                $id, $kind, $ext, $mime, (string)$up['name'], $title, $actual,
                $width, $height, $duration, $thumbExt, $posterExt, time(),
            ]);
            $pdo->prepare('DELETE FROM uploads WHERE id = ?')->execute([$uid]);
            $pdo->exec('COMMIT');
            $inTx = false;
        } catch (Throwable $e) {
            if ($inTx) {
                try {
                    $pdo->exec('ROLLBACK');
                } catch (Throwable $rollbackError) {
                    error_log('shizhen finish rollback failed: ' . $rollbackError->getMessage());
                }
            }
            throw $e;
        }
    } catch (Throwable $e) {
        sz_remove_file($dest);
        sz_remove_file(SZ_THUMBS . '/' . $id . '.webp');
        sz_remove_file(SZ_THUMBS . '/' . $id . '.jpg');
        sz_remove_file(SZ_POSTERS . '/' . $id . '.jpg');
        try {
            $pdo->prepare('DELETE FROM uploads WHERE id = ?')->execute([$uid]);
        } catch (Throwable $cleanupError) {
            error_log('shizhen upload cleanup failed: ' . $cleanupError->getMessage());
        }
        error_log('shizhen finish failed: ' . $e->getMessage());
        sz_fail('保存作品失败', 500);
    }

    $row = sz_item_by_id($id);
    if ($row === null) {
        sz_fail('保存作品失败', 500);
    }
    sz_json(['ok' => true, 'item' => sz_item_public($row)]);
}

/** Removes a rejected upload's temp file and session row (best effort, logged). */
function sz_discard_upload(PDO $pdo, string $uid, string $part): void
{
    if (is_file($part) && !@unlink($part)) {
        error_log('shizhen: could not remove rejected upload part');
    }
    try {
        $pdo->prepare('DELETE FROM uploads WHERE id = ?')->execute([$uid]);
    } catch (Throwable $e) {
        error_log('shizhen: could not delete rejected upload row: ' . $e->getMessage());
    }
}

/** Deletes an item row and its stored original/derivative files. */
function sz_api_delete(): never
{
    $in = sz_json_body();
    $id = (string)($in['id'] ?? '');
    $row = sz_item_by_id($id);
    if ($row === null) {
        sz_fail('not found', 404);
    }
    $pdo = sz_db();
    $pdo->prepare('DELETE FROM items WHERE id = ?')->execute([$row['id']]);
    sz_remove_file(SZ_FILES . '/' . $row['id'] . '.' . $row['ext']);
    if ($row['thumb_ext'] !== '') {
        sz_remove_file(SZ_THUMBS . '/' . $row['id'] . '.' . $row['thumb_ext']);
    }
    if ($row['poster_ext'] !== '') {
        sz_remove_file(SZ_POSTERS . '/' . $row['id'] . '.' . $row['poster_ext']);
    }
    sz_json(['ok' => true, 'deleted' => $row['id'], 'stats' => sz_storage_stats()]);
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
