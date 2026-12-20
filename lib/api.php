<?php
/**
 * JSON API handlers: public gallery listing, admin stats, chunked uploads,
 * and deletion. Auth comes from the reverse proxy (X-Auth-User) and is
 * verified against the shared origin token.
 */
declare(strict_types=1);

if (!defined('SHIZHEN')) {
    http_response_code(404);
    exit;
}

function sz_api_dispatch(string $method, string $path): void
{
    if ($path === '/api/public/list') {
        if ($method !== 'GET') {
            sz_fail('method not allowed', 405);
        }
        $limit = (int)($_GET['limit'] ?? 48);
        $offset = (int)($_GET['offset'] ?? 0);
        $data = sz_list_items($limit, $offset);
        sz_json(['ok' => true] + $data);
    }

    if ($path === '/api/admin/stats') {
        if ($method !== 'GET') {
            sz_fail('method not allowed', 405);
        }
        sz_require_user();
        sz_json(['ok' => true, 'stats' => sz_storage_stats()]);
    }

    if ($path === '/api/admin/upload/init') {
        if ($method !== 'POST') {
            sz_fail('method not allowed', 405);
        }
        sz_require_user();
        sz_check_origin();
        sz_api_upload_init();
    }

    if ($path === '/api/admin/upload/chunk') {
        if ($method !== 'POST') {
            sz_fail('method not allowed', 405);
        }
        sz_require_user();
        sz_check_origin();
        sz_api_upload_chunk();
    }

    if ($path === '/api/admin/upload/finish') {
        if ($method !== 'POST') {
            sz_fail('method not allowed', 405);
        }
        sz_require_user();
        sz_check_origin();
        sz_api_upload_finish();
    }

    if ($path === '/api/admin/delete') {
        if ($method !== 'POST') {
            sz_fail('method not allowed', 405);
        }
        sz_require_user();
        sz_check_origin();
        sz_api_delete();
    }

    sz_fail('not found', 404);
}

function sz_api_upload_init(): never
{
    $in = sz_json_body();
    $name = sz_clean_name((string)($in['name'] ?? ''));
    $size = (int)($in['size'] ?? 0);
    if ($name === '' || $size <= 0) {
        sz_fail('name and size are required', 400);
    }
    if ($size > SZ_MAX_UPLOAD) {
        sz_fail('文件超过 300 MB 上限', 413);
    }
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    $kind = sz_ext_kind($ext);
    if ($kind === null) {
        sz_fail('只支持 jpg / png / gif / webp / mp4 / webm / mov', 415);
    }

    sz_reap_uploads();
    $pdo = sz_db();
    $stats = sz_storage_stats();
    $pending = (int)$pdo->query('SELECT COALESCE(SUM(size), 0) FROM uploads')->fetchColumn();
    if ($stats['used'] + $pending + $size > SZ_QUOTA) {
        sz_fail('容量不够了（剩余 ' . sz_human_bytes(max(0, SZ_QUOTA - $stats['used'] - $pending)) . '）', 507);
    }
    $inFlight = (int)$pdo->query('SELECT COUNT(*) FROM uploads')->fetchColumn();
    if ($inFlight >= 16) {
        sz_fail('同时进行的上传太多了，请稍后重试', 429);
    }

    $uid = sz_rand_hex(12);
    $part = SZ_TMP . '/' . $uid . '.part';
    if (@file_put_contents($part, '') === false) {
        sz_fail('服务器无法创建临时文件', 500);
    }
    $st = $pdo->prepare('INSERT INTO uploads (id, name, kind, size, received, created_at) VALUES (?, ?, ?, ?, 0, ?)');
    $st->execute([$uid, $name, $kind, $size, time()]);

    sz_json([
        'ok'         => true,
        'upload_id'  => $uid,
        'chunk_size' => SZ_CHUNK,
        'upload'     => ['name' => $name, 'size' => $size, 'kind' => $kind],
    ]);
}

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
    $part = SZ_TMP . '/' . $uid . '.part';
    clearstatcache(true, $part);
    $current = is_file($part) ? (int)filesize($part) : 0;
    $expected = $index * SZ_CHUNK;

    if ($current > $expected) {
        // Retry of a chunk that is already stored: report success idempotently
        // only when this entire chunk is present; a gap means out-of-order.
        if ($current >= $expected + SZ_CHUNK) {
            sz_json(['ok' => true, 'received' => $current, 'already' => true]);
        }
        sz_fail('chunk out of order', 409, ['expected_index' => intdiv($current, SZ_CHUNK), 'received' => $current]);
    }
    if ($current < $expected) {
        sz_fail('chunk out of order', 409, ['expected_index' => intdiv($current, SZ_CHUNK), 'received' => $current]);
    }

    if (!isset($_FILES['chunk']) || !is_array($_FILES['chunk']) || ($_FILES['chunk']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        sz_fail('chunk missing', 400);
    }
    $tmp = $_FILES['chunk']['tmp_name'];
    if (!is_uploaded_file($tmp)) {
        sz_fail('chunk rejected', 400);
    }
    $chunkLen = (int)filesize($tmp);
    $remaining = (int)$up['size'] - $expected;
    $want = min(SZ_CHUNK, max(0, $remaining));
    if ($chunkLen !== $want || $chunkLen <= 0) {
        sz_fail('chunk length mismatch', 400, ['expected_bytes' => $want, 'got' => $chunkLen]);
    }

    $fp = fopen($part, 'ab');
    if ($fp === false) {
        sz_fail('cannot open temp file', 500);
    }
    if (!flock($fp, LOCK_EX)) {
        fclose($fp);
        sz_fail('cannot lock temp file', 500);
    }
    $in = fopen($tmp, 'rb');
    $written = 0;
    if ($in !== false) {
        while (!feof($in)) {
            $buf = fread($in, 1048576);
            if ($buf === false) {
                break;
            }
            $written += (int)fwrite($fp, $buf);
        }
        fclose($in);
    }
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
    if ($written !== $chunkLen) {
        sz_fail('write failed', 500);
    }
    $pdo->prepare('UPDATE uploads SET received = ? WHERE id = ?')->execute([$current + $chunkLen, $uid]);
    sz_json(['ok' => true, 'received' => $current + $chunkLen]);
}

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
    if ($actual !== (int)$up['size']) {
        sz_fail('文件还没传完', 409, ['received' => $actual, 'expected' => (int)$up['size']]);
    }

    $mime = sz_finfo_mime($part);
    $ext = sz_mime_to_ext($mime);
    if ($ext === null) {
        @unlink($part);
        $pdo->prepare('DELETE FROM uploads WHERE id = ?')->execute([$uid]);
        sz_fail('文件内容不是受支持的图片或视频格式', 415, ['mime' => $mime]);
    }
    $kind = sz_ext_kind($ext);
    if ($kind === null) {
        @unlink($part);
        $pdo->prepare('DELETE FROM uploads WHERE id = ?')->execute([$uid]);
        sz_fail('unsupported media type', 415);
    }

    do {
        $id = sz_rand_id(10);
    } while (sz_item_by_id($id) !== null || is_file(SZ_FILES . '/' . $id . '.' . $ext));

    $dest = SZ_FILES . '/' . $id . '.' . $ext;
    if (!@rename($part, $dest)) {
        sz_fail('无法保存文件', 500);
    }

    $width = 0;
    $height = 0;
    $duration = 0.0;
    $thumbExt = '';
    $posterExt = '';
    $title = sz_clean_name((string)($in['title'] ?? ''));
    $title = mb_substr($title, 0, 120, 'UTF-8');

    try {
        if ($kind === 'image') {
            $info = @getimagesize($dest);
            if ($info === false) {
                throw new RuntimeException('invalid image');
            }
            [$width, $height] = [(int)$info[0], (int)$info[1]];
            if ($width * $height > SZ_MAX_PIXELS) {
                throw new RuntimeException('image too large');
            }
            $t = sz_make_image_thumb($dest, SZ_THUMBS . '/' . $id);
            if (is_string($t)) {
                $thumbExt = $t;
            }
            // Video fields never apply; force zero for consistency.
            $duration = 0.0;
        } else {
            $width = max(0, min(20000, (int)($in['width'] ?? 0)));
            $height = max(0, min(20000, (int)($in['height'] ?? 0)));
            $duration = (float)($in['duration'] ?? 0);
            if (!is_finite($duration) || $duration < 0 || $duration > 86400) {
                $duration = 0.0;
            }
            $posterExt = sz_save_poster((string)($in['poster'] ?? ''), SZ_POSTERS . '/' . $id);
        }

        $stmt = $pdo->prepare(<<<SQL
            INSERT INTO items (id, kind, ext, mime, name, title, size, width, height, duration, thumb_ext, poster_ext, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            SQL);
        $stmt->execute([
            $id, $kind, $ext, $mime, (string)$up['name'], $title, $actual,
            $width, $height, $duration, $thumbExt, $posterExt, time(),
        ]);
    } catch (Throwable $e) {
        @unlink($dest);
        foreach ([SZ_THUMBS . '/' . $id . '.webp', SZ_THUMBS . '/' . $id . '.jpg', SZ_POSTERS . '/' . $id . '.jpg'] as $f) {
            @unlink($f);
        }
        $pdo->prepare('DELETE FROM uploads WHERE id = ?')->execute([$uid]);
        error_log('shizhen finish failed: ' . $e->getMessage());
        sz_fail('处理文件失败（可能不是有效的媒体文件）', 400);
    }

    $pdo->prepare('DELETE FROM uploads WHERE id = ?')->execute([$uid]);
    $row = sz_item_by_id($id);
    sz_json(['ok' => true, 'item' => sz_item_public($row)]);
}

function sz_api_delete(): never
{
    $in = sz_json_body();
    $id = (string)($in['id'] ?? '');
    $row = sz_item_by_id($id);
    if ($row === null) {
        sz_fail('not found', 404);
    }
    @unlink(SZ_FILES . '/' . $row['id'] . '.' . $row['ext']);
    if ($row['thumb_ext'] !== '') {
        @unlink(SZ_THUMBS . '/' . $row['id'] . '.' . $row['thumb_ext']);
    }
    if ($row['poster_ext'] !== '') {
        @unlink(SZ_POSTERS . '/' . $row['id'] . '.' . $row['poster_ext']);
    }
    sz_db()->prepare('DELETE FROM items WHERE id = ?')->execute([$row['id']]);
    sz_json(['ok' => true, 'deleted' => $row['id'], 'stats' => sz_storage_stats()]);
}

function sz_serve_item(string $id, ?string $requestedExt, string $mode): never
{
    $row = sz_item_by_id($id);
    if ($row === null) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'not found';
        exit;
    }

    if ($mode === 'thumb') {
        if ($row['kind'] === 'image') {
            if ($row['thumb_ext'] !== '' && is_file(SZ_THUMBS . '/' . $row['id'] . '.' . $row['thumb_ext'])) {
                sz_serve_file(SZ_THUMBS . '/' . $row['id'] . '.' . $row['thumb_ext'], sz_mime_for_ext($row['thumb_ext']));
            }
            sz_serve_file(SZ_FILES . '/' . $row['id'] . '.' . $row['ext'], $row['mime']);
        }
        if ($row['poster_ext'] !== '' && is_file(SZ_POSTERS . '/' . $row['id'] . '.' . $row['poster_ext'])) {
            sz_serve_file(SZ_POSTERS . '/' . $row['id'] . '.' . $row['poster_ext'], sz_mime_for_ext($row['poster_ext']));
        }
        http_response_code(404);
        exit;
    }

    if ($requestedExt === null || strtolower($requestedExt) !== $row['ext']) {
        header('Location: /i/' . $row['id'] . '.' . $row['ext'], true, 301);
        exit;
    }
    if (!is_file(SZ_FILES . '/' . $row['id'] . '.' . $row['ext'])) {
        http_response_code(404);
        exit;
    }
    $download = isset($_GET['dl']);
    $baseName = $row['name'];
    $downloadName = null;
    if ($download) {
        $stem = pathinfo($baseName, PATHINFO_FILENAME);
        $stem = $stem !== '' ? $stem : $row['id'];
        $downloadName = $stem . '.' . $row['ext'];
    }
    sz_security_headers();
    sz_serve_file(SZ_FILES . '/' . $row['id'] . '.' . $row['ext'], $row['mime'], $downloadName, !$download);
}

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
