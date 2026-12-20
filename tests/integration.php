<?php
/**
 * Real-HTTP integration suites against PHP's built-in server:
 *  1. full upload/list/serve/Range/delete lifecycle + auth + origin + media
 *  2. rejection cases (fake media, mismatch, pixel bomb, out-of-order)
 *  3. quota admission with in-flight upload bytes counted
 * Servers listen only on 127.0.0.1 on a free port near SHIZHEN_TEST_PORT
 * (default 18080) and write state to a throwaway temp directory.
 */
declare(strict_types=1);

require __DIR__ . '/lib.php';
require __DIR__ . '/http_lib.php';

$root = dirname(__DIR__);
const TEST_TOKEN = 'test-origin-token';

/** Headers normally injected by the trusted gateway for admin requests. */
function auth_headers(): array
{
    return [
        'X-Auth-User' => 'tester',
        'X-Shizhen-Origin' => TEST_TOKEN,
    ];
}

/** POSTs one chunk via multipart/form-data. */
function send_chunk(int $port, string $uploadId, int $index, string $bytes, ?array $headers = null): array
{
    [$body, $contentType] = multipart_body('chunk', 'chunk', $bytes);
    $h = $headers ?? auth_headers();
    $h['Content-Type'] = $contentType;
    return http_request(
        $port,
        'POST',
        '/api/admin/upload/chunk?upload_id=' . rawurlencode($uploadId) . '&index=' . $index,
        ['headers' => $h, 'body' => $body]
    );
}

/** Uploads a complete file through init/chunks/finish and asserts success. */
function upload_complete(int $port, string $name, string $bytes, array $finishExtra = []): array
{
    $initRes = http_json($port, 'POST', '/api/admin/upload/init', [
        'name' => $name,
        'size' => strlen($bytes),
    ], auth_headers());
    t_same(200, $initRes['status'], 'init failed: ' . $initRes['body']);
    $init = json_body($initRes);
    $uid = $init['upload_id'];
    $chunkSize = (int)$init['chunk_size'];
    for ($offset = 0, $i = 0; $offset < strlen($bytes); $offset += $chunkSize, $i++) {
        $part = substr($bytes, $offset, $chunkSize);
        $res = send_chunk($port, $uid, $i, $part);
        t_same(200, $res['status'], 'chunk failed: ' . $res['body']);
    }
    $finishBody = array_merge(['upload_id' => $uid], $finishExtra);
    $finishRes = http_json($port, 'POST', '/api/admin/upload/finish', $finishBody, auth_headers());
    t_same(200, $finishRes['status'], 'finish failed: ' . $finishRes['body']);
    return json_body($finishRes);
}

/** Deletes an item via the admin API and asserts success. */
function delete_item(int $port, string $id, ?string $origin = null): array
{
    $headers = auth_headers();
    if ($origin !== null) {
        $headers['Origin'] = $origin;
    }
    $res = http_json($port, 'POST', '/api/admin/delete', ['id' => $id], $headers);
    t_same(200, $res['status'], 'delete failed: ' . $res['body']);
    return json_body($res);
}

/** Decodes PNG/JPEG/WebP bytes with GD; throws when invalid. */
function decode_image(string $bytes): GdImage
{
    $img = @imagecreatefromstring($bytes);
    if (!$img instanceof GdImage) {
        throw new RuntimeException('image bytes could not be decoded');
    }
    return $img;
}

/** Main lifecycle, auth, origin and media suite. */
function run_main_suite(string $root, int $basePort): void
{
    $port = find_free_port($basePort);
    $server = start_test_server($root, $port, [
        'SHIZHEN_CHUNK_BYTES' => '1024',
        'SHIZHEN_ORIGIN_TOKEN' => TEST_TOKEN,
        'SHIZHEN_MAX_UPLOAD' => (string)(2 * 1024 * 1024),
        'SHIZHEN_QUOTA' => (string)(20 * 1024 * 1024),
    ]);
    try {
        $state = new stdClass();
        $state->item = null;
        $state->png = null;

        test_case('auth, protected pages and HTML shells', function () use ($port): void {
            $r = http_request($port, 'GET', '/api/admin/stats');
            t_same(401, $r['status']);
            t_same(false, json_body($r)['ok']);

            $r = http_request($port, 'GET', '/api/admin/stats', ['headers' => ['X-Auth-User' => 'tester']]);
            t_same(403, $r['status']);
            t_same('invalid gateway token', json_body($r)['error']);

            $r = http_request($port, 'GET', '/api/admin/stats', ['headers' => ['X-Shizhen-Origin' => TEST_TOKEN]]);
            t_same(401, $r['status']);

            $r = http_request($port, 'GET', '/api/admin/stats', ['headers' => ['X-Auth-User' => 'tester', 'X-Shizhen-Origin' => 'wrong']]);
            t_same(403, $r['status']);

            $r = http_request($port, 'GET', '/api/admin/stats', ['headers' => auth_headers()]);
            t_same(200, $r['status']);
            t_same(0, json_body($r)['stats']['count']);

            $r = http_request($port, 'GET', '/api/items');
            t_same(401, $r['status']);
            t_same(false, json_body($r)['ok']);

            $r = http_request($port, 'GET', '/api/items', ['headers' => ['X-Auth-User' => 'tester']]);
            t_same(403, $r['status']);
            t_same('invalid gateway token', json_body($r)['error']);

            $r = http_request($port, 'GET', '/api/items', ['headers' => ['X-Auth-User' => 'ignored', 'X-Shizhen-Origin' => 'bogus']]);
            t_same(403, $r['status']);

            $r = http_request($port, 'GET', '/api/items', ['headers' => auth_headers()]);
            t_same(200, $r['status']);
            t_same([], json_body($r)['items']);

            $r = http_request($port, 'GET', '/api/public/list');
            t_same(404, $r['status']);
            t_same(false, json_body($r)['ok']);

            $r = http_request($port, 'GET', '/');
            t_same(302, $r['status']);
            t_same('/login?next=%2F', $r['headers']['location'] ?? '');
            t_assert(!str_contains($r['body'], 'upload.js'), 'login redirect must not include upload script');
            t_assert(!str_contains($r['body'], '这个页面属于私人管理区'), 'old forbidden page should be gone');

            $r = http_request($port, 'GET', '/', ['headers' => auth_headers()]);
            t_same(200, $r['status']);
            t_contains('page-upload', $r['body']);
            t_contains('href="/logout"', $r['body']);
            t_assert(!str_contains($r['body'], '/_auth/login'), 'legacy login link must be gone');
            t_assert(!str_contains($r['body'], '/_auth/logout'), 'legacy logout link must be gone in oidc mode');
            t_contains('upload.js', $r['body']);
            t_contains('id="drop"', $r['body']);
            t_contains('拖入文件，或点击选择', $r['body']);
            t_contains('tester', $r['body']);
            t_assert(!str_contains($r['body'], 'gallery.js'), 'gallery script must not be loaded');
            t_assert(!str_contains($r['body'], '图库'), 'gallery copy must be gone');

            $r = http_request($port, 'GET', '/upload');
            t_same(302, $r['status']);
            t_same('/login?next=%2Fupload', $r['headers']['location'] ?? '');

            $r = http_request($port, 'GET', '/admin', ['headers' => ['X-Auth-User' => 'tester']]);
            t_same(302, $r['status']);
            t_same('/login?next=%2Fadmin', $r['headers']['location'] ?? '');

            $r = http_request($port, 'GET', '/upload', ['headers' => auth_headers()]);
            t_same(200, $r['status']);
            t_contains('upload.js', $r['body']);
            t_contains('id="drop"', $r['body']);
            t_contains('page-upload', $r['body']);

            $r = http_request($port, 'GET', '/admin', ['headers' => auth_headers()]);
            t_same(200, $r['status']);
            t_contains('admin.js', $r['body']);
            t_contains('id="admin-list"', $r['body']);

            $r = http_request($port, 'GET', '/api/unknown', ['headers' => auth_headers()]);
            t_same(404, $r['status']);
            t_same(false, json_body($r)['ok']);

            $r = http_request($port, 'GET', '/no-such-page');
            t_same(404, $r['status']);
            t_contains('404', $r['body']);
        });

        test_case('methods, Origin checks, traversal and direct lib/data access', function () use ($port): void {
            $r = http_request($port, 'POST', '/api/items', ['headers' => auth_headers()]);
            t_same(405, $r['status']);
            t_contains('GET', $r['headers']['allow'] ?? '');

            $r = http_request($port, 'GET', '/api/public/list');
            t_same(404, $r['status']);
            t_same(false, json_body($r)['ok']);
            $r = http_request($port, 'POST', '/api/public/list');
            t_same(404, $r['status']);
            t_same(false, json_body($r)['ok']);

            $r = http_request($port, 'GET', '/api/admin/delete', ['headers' => auth_headers()]);
            t_same(405, $r['status']);
            t_contains('POST', $r['headers']['allow'] ?? '');

            $r = http_json($port, 'POST', '/api/admin/delete', ['id' => 'missingid'], auth_headers() + ['Origin' => 'https://evil.example']);
            t_same(403, $r['status']);
            t_same('cross-origin request rejected', json_body($r)['error']);

            $sameOrigin = 'http://127.0.0.1:' . $port;
            $r = http_json($port, 'POST', '/api/admin/delete', ['id' => 'missingid'], auth_headers() + ['Origin' => $sameOrigin]);
            t_same(404, $r['status']);
            $r = http_json($port, 'POST', '/api/admin/delete', ['id' => 'missingid'], auth_headers());
            t_same(404, $r['status']);

            $r = http_request($port, 'GET', '/api/items?limit=abc', ['headers' => auth_headers()]);
            t_same(400, $r['status']);
            $r = http_request($port, 'GET', '/api/items?limit=0', ['headers' => auth_headers()]);
            t_same(400, $r['status']);
            $r = http_request($port, 'GET', '/api/items?offset=-1', ['headers' => auth_headers()]);
            t_same(400, $r['status']);
            $r = http_request($port, 'GET', '/api/items?limit=0');
            t_same(401, $r['status']);

            $r = http_request($port, 'GET', '/lib/api.php');
            t_same(404, $r['status']);
            t_assert(!str_contains($r['body'], 'sz_api_dispatch'), 'php source must not leak');
            $r = http_request($port, 'GET', '/data/host.sqlite');
            t_same(404, $r['status']);
            $r = http_request($port, 'GET', '/i/..%2f..%2fetc%2fpasswd');
            t_same(404, $r['status']);
            $r = http_request($port, 'GET', '/assets/app.css');
            t_same(200, $r['status']);
            t_contains('--paper', $r['body']);
        });

        test_case('chunked upload lifecycle with idempotent final chunk retry', function () use ($port, &$state): void {
            $png = fixture_png_alpha(80, 40);
            t_assert(strlen($png) > 3000, 'fixture should span multiple chunks');
            $state->png = $png;

            $initRes = http_json($port, 'POST', '/api/admin/upload/init', [
                'name' => '<script>测试.png',
                'size' => strlen($png),
                'type' => 'image/png',
            ], auth_headers() + ['Origin' => 'http://127.0.0.1:' . $port]);
            t_same(200, $initRes['status'], $initRes['body']);
            $init = json_body($initRes);
            t_assert(preg_match('/^[a-f0-9]{24}$/', $init['upload_id']) === 1, 'upload id format');
            t_same(1024, $init['chunk_size']);
            t_same('script测试.png', $init['upload']['name']);
            $uid = $init['upload_id'];
            $chunkSize = 1024;
            $total = strlen($png);
            $count = (int)ceil($total / $chunkSize);
            $lastLen = $total - ($count - 1) * $chunkSize;
            t_assert($lastLen < $chunkSize, 'last chunk should be short for this fixture');

            $r = send_chunk($port, $uid, 1, substr($png, $chunkSize, $chunkSize));
            t_same(409, $r['status']);
            $err = json_body($r);
            t_same(0, $err['expected_index']);
            t_same(0, $err['received']);

            $r = http_request($port, 'POST', '/api/admin/upload/chunk?upload_id=..%2F..%2Fetc&index=0', [
                'headers' => auth_headers(),
                'body' => '',
            ]);
            t_same(400, $r['status']);

            $r = send_chunk($port, $uid, 0, 'x');
            t_same(400, $r['status']);
            t_same(1024, json_body($r)['expected_bytes']);

            $r = send_chunk($port, $uid, 0, substr($png, 0, $chunkSize));
            t_same(200, $r['status']);
            t_same($chunkSize, json_body($r)['received']);

            $status = http_request($port, 'GET', '/api/admin/upload/status?upload_id=' . $uid, ['headers' => auth_headers()]);
            t_same(200, $status['status']);
            t_same($chunkSize, json_body($status)['received']);
            t_same(false, json_body($status)['complete']);

            for ($i = 1; $i < $count; $i++) {
                $part = substr($png, $i * $chunkSize, $i === $count - 1 ? $lastLen : $chunkSize);
                $r = send_chunk($port, $uid, $i, $part);
                t_same(200, $r['status'], 'chunk ' . $i . ' failed: ' . $r['body']);
                t_same(min($total, ($i + 1) * $chunkSize), json_body($r)['received']);
            }

            $lastPart = substr($png, ($count - 1) * $chunkSize);
            $retryLast = send_chunk($port, $uid, $count - 1, $lastPart);
            t_same(200, $retryLast['status'], $retryLast['body']);
            t_same(true, json_body($retryLast)['already']);
            t_same($total, json_body($retryLast)['received']);

            $retryFirst = send_chunk($port, $uid, 0, substr($png, 0, $chunkSize));
            t_same(200, $retryFirst['status']);
            t_same(true, json_body($retryFirst)['already']);

            $status = http_request($port, 'GET', '/api/admin/upload/status?upload_id=' . $uid, ['headers' => auth_headers()]);
            t_same(true, json_body($status)['complete']);

            $finishRes = http_json($port, 'POST', '/api/admin/upload/finish', [
                'upload_id' => $uid,
                'title' => '  标题 <b>粗</b>  ',
            ], auth_headers());
            t_same(200, $finishRes['status'], $finishRes['body']);
            $item = json_body($finishRes)['item'];
            $state->item = $item;
            t_assert(preg_match('/^[A-Za-z0-9]{10}$/', $item['id']) === 1, 'public id format');
            t_same('script测试.png', $item['name']);
            t_assert(!str_contains($item['title'], '<') && !str_contains($item['title'], '>'), 'title markup stripped');
            t_contains('标题', $item['title']);
            t_same('image', $item['kind']);
            t_same('png', $item['ext']);
            t_same($total, $item['size']);
            t_same(80, $item['width']);
            t_same(40, $item['height']);
            t_same(0.0, (float)$item['duration']);
            t_same('/t/' . $item['id'], $item['thumb']);

            $status = http_request($port, 'GET', '/api/admin/upload/status?upload_id=' . $uid, ['headers' => auth_headers()]);
            t_same(404, $status['status']);
        });

        test_case('item listing, media serving, thumbnails, Range, HEAD and download', function () use ($port, &$state): void {
            $item = $state->item;
            $png = $state->png;
            $id = $item['id'];

            $list = http_request($port, 'GET', '/api/items?limit=10&offset=0', ['headers' => auth_headers()]);
            t_same(200, $list['status']);
            $data = json_body($list);
            t_same(1, $data['total']);
            t_same($id, $data['items'][0]['id']);
            t_same(10, $data['limit']);
            t_same(0, $data['offset']);
            t_same(false, $data['has_more']);

            $orig = http_request($port, 'GET', '/i/' . $id . '.png');
            t_same(200, $orig['status']);
            t_same($png, $orig['body']);
            t_same('image/png', $orig['headers']['content-type'] ?? '');
            t_same('nosniff', $orig['headers']['x-content-type-options'] ?? '');
            t_same('bytes', $orig['headers']['accept-ranges'] ?? '');
            t_contains('immutable', $orig['headers']['cache-control'] ?? '');
            t_same((string)strlen($png), $orig['headers']['content-length'] ?? '');
            t_contains('inline', $orig['headers']['content-disposition'] ?? '');

            $redirect = http_request($port, 'GET', '/i/' . $id);
            t_same(301, $redirect['status']);
            t_same('/i/' . $id . '.png', $redirect['headers']['location'] ?? '');

            $thumb = http_request($port, 'GET', '/t/' . $id);
            t_same(200, $thumb['status']);
            $thumbType = $thumb['headers']['content-type'] ?? '';
            t_assert(in_array($thumbType, ['image/webp', 'image/jpeg'], true), 'unexpected thumb type ' . $thumbType);
            $img = decode_image($thumb['body']);
            t_same(80, imagesx($img));
            t_same(40, imagesy($img));
            imagedestroy($img);

            $partial = http_request($port, 'GET', '/i/' . $id . '.png', ['headers' => ['Range' => 'bytes=0-3']]);
            t_same(206, $partial['status']);
            t_same('bytes 0-3/' . strlen($png), $partial['headers']['content-range'] ?? '');
            t_same('4', $partial['headers']['content-length'] ?? '');
            t_same(substr($png, 0, 4), $partial['body']);

            $suffix = http_request($port, 'GET', '/i/' . $id . '.png', ['headers' => ['Range' => 'bytes=-4']]);
            t_same(206, $suffix['status']);
            t_same(substr($png, -4), $suffix['body']);

            $openEnded = http_request($port, 'GET', '/i/' . $id . '.png', ['headers' => ['Range' => 'bytes=10-']]);
            t_same(206, $openEnded['status']);
            t_same('bytes 10-' . (strlen($png) - 1) . '/' . strlen($png), $openEnded['headers']['content-range'] ?? '');
            t_same(substr($png, 10), $openEnded['body']);

            $badRange = http_request($port, 'GET', '/i/' . $id . '.png', ['headers' => ['Range' => 'bytes=' . strlen($png) . '-']]);
            t_same(416, $badRange['status']);
            t_same('bytes */' . strlen($png), $badRange['headers']['content-range'] ?? '');
            t_same('', $badRange['body']);

            $junkRange = http_request($port, 'GET', '/i/' . $id . '.png', ['headers' => ['Range' => 'bytes=xyz']]);
            t_same(416, $junkRange['status']);

            $head = http_request($port, 'HEAD', '/i/' . $id . '.png');
            t_same(200, $head['status']);
            t_same((string)strlen($png), $head['headers']['content-length'] ?? '');
            t_same('', $head['body']);

            $headRange = http_request($port, 'HEAD', '/i/' . $id . '.png', ['headers' => ['Range' => 'bytes=0-3']]);
            t_same(206, $headRange['status']);
            t_same('4', $headRange['headers']['content-length'] ?? '');
            t_same('', $headRange['body']);

            $dl = http_request($port, 'GET', '/i/' . $id . '.png?dl=1');
            t_same(200, $dl['status']);
            t_same($png, $dl['body']);
            $disp = $dl['headers']['content-disposition'] ?? '';
            t_contains('attachment;', $disp);
            t_contains("filename*=UTF-8''", $disp);
        });

        test_case('delete removes row and files, and stats update', function () use ($port, &$state): void {
            $item = $state->item;
            $id = $item['id'];
            $deleted = delete_item($port, $id, 'http://127.0.0.1:' . $port);
            t_same($id, $deleted['deleted']);
            t_same(0, $deleted['stats']['count']);
            t_same(0, $deleted['stats']['used']);

            t_same(404, http_request($port, 'GET', '/i/' . $id . '.png')['status']);
            t_same(404, http_request($port, 'GET', '/t/' . $id)['status']);
            $list = json_body(http_request($port, 'GET', '/api/items', ['headers' => auth_headers()]));
            t_same(0, $list['total']);
            $again = http_json($port, 'POST', '/api/admin/delete', ['id' => $id], auth_headers());
            t_same(404, $again['status']);
        });

        test_case('video poster, invalid poster/metadata non-blocking', function () use ($port): void {
            $mp4 = fixture_mp4();
            $posterBytes = fixture_jpeg_plain(64, 48);
            $posterUrl = 'data:image/jpeg;base64,' . base64_encode($posterBytes);
            $withPoster = upload_complete($port, 'clip.mp4', $mp4, [
                'title' => '片段',
                'width' => 1920,
                'height' => 1080,
                'duration' => 12.5,
                'poster' => $posterUrl,
            ])['item'];
            t_same('video', $withPoster['kind']);
            t_same('mp4', $withPoster['ext']);
            t_same(1920, $withPoster['width']);
            t_same(1080, $withPoster['height']);
            t_same(12.5, (float)$withPoster['duration']);
            t_same('/t/' . $withPoster['id'], $withPoster['thumb']);
            $posterRes = http_request($port, 'GET', '/t/' . $withPoster['id']);
            t_same(200, $posterRes['status']);
            t_same('image/jpeg', $posterRes['headers']['content-type'] ?? '');
            t_same("\xFF\xD8\xFF", substr($posterRes['body'], 0, 3));
            $range = http_request($port, 'GET', '/i/' . $withPoster['id'] . '.mp4', ['headers' => ['Range' => 'bytes=0-3']]);
            t_same(206, $range['status']);

            $broken = upload_complete($port, 'broken.mp4', $mp4, [
                'width' => -5,
                'height' => 'not-a-number',
                'duration' => -10,
                'poster' => 'data:image/png;base64,AAAA',
            ])['item'];
            t_same('video', $broken['kind']);
            t_same(0, $broken['width']);
            t_same(0, $broken['height']);
            t_same(0.0, (float)$broken['duration']);
            t_same(null, $broken['thumb']);
            t_same(404, http_request($port, 'GET', '/t/' . $broken['id'])['status']);

            delete_item($port, $withPoster['id']);
            delete_item($port, $broken['id']);
        });

        test_case('GIF original fallback and EXIF-oriented JPEG thumbnail', function () use ($port, $server): void {
            $gif = fixture_gif(16, 16);
            $gifItem = upload_complete($port, 'anim.gif', $gif)['item'];
            t_same('image', $gifItem['kind']);
            t_same('gif', $gifItem['ext']);
            t_same('/i/' . $gifItem['id'] . '.gif', $gifItem['thumb']);
            t_assert(!is_file($server['data'] . '/thumbs/' . $gifItem['id'] . '.webp'), 'gif should not get webp thumb');
            t_assert(!is_file($server['data'] . '/thumbs/' . $gifItem['id'] . '.jpg'), 'gif should not get jpg thumb');
            $gifThumb = http_request($port, 'GET', '/t/' . $gifItem['id']);
            t_same(200, $gifThumb['status']);
            t_same('image/gif', $gifThumb['headers']['content-type'] ?? '');
            t_same($gif, $gifThumb['body']);

            $exif = fixture_jpeg_exif(160, 80, 6);
            $exifItem = upload_complete($port, 'photo.jpg', $exif)['item'];
            t_same(160, $exifItem['width']);
            t_same(80, $exifItem['height']);
            t_same('/t/' . $exifItem['id'], $exifItem['thumb']);
            $exifThumb = http_request($port, 'GET', '/t/' . $exifItem['id']);
            t_same(200, $exifThumb['status']);
            $img = decode_image($exifThumb['body']);
            t_same(80, imagesx($img));
            t_same(160, imagesy($img));
            imagedestroy($img);

            delete_item($port, $gifItem['id']);
            delete_item($port, $exifItem['id']);
        });
    } finally {
        stop_test_server($server);
    }
}

/** Rejection cases plus in-flight quota accounting on separate servers. */
function run_reject_and_quota_suites(string $root, int $basePort): void
{
    $port = find_free_port($basePort);
    $server = start_test_server($root, $port, [
        'SHIZHEN_CHUNK_BYTES' => '1024',
        'SHIZHEN_ORIGIN_TOKEN' => TEST_TOKEN,
        'SHIZHEN_MAX_UPLOAD' => '100000',
        'SHIZHEN_QUOTA' => (string)(10 * 1024 * 1024),
        'SHIZHEN_MAX_PIXELS' => '1000',
    ]);
    try {
        test_case('rejects oversized, empty, unsupported and missing fields', function () use ($port, $server): void {
            $r = http_json($port, 'POST', '/api/admin/upload/init', ['name' => 'a.png', 'size' => 100001], auth_headers());
            t_same(413, $r['status']);
            $r = http_json($port, 'POST', '/api/admin/upload/init', ['name' => 'a.png', 'size' => 0], auth_headers());
            t_same(400, $r['status']);
            $r = http_json($port, 'POST', '/api/admin/upload/init', ['name' => '', 'size' => 10], auth_headers());
            t_same(400, $r['status']);
            $r = http_json($port, 'POST', '/api/admin/upload/init', ['name' => 'notes.txt', 'size' => 10], auth_headers());
            t_same(415, $r['status']);
            $r = http_json($port, 'POST', '/api/admin/upload/init', ['name' => 'noext', 'size' => 10], auth_headers());
            t_same(415, $r['status']);

            $r = http_request($port, 'GET', '/api/items', ['headers' => auth_headers()]);
            t_same(200, $r['status']);
            $htaccess = $server['data'] . '/.htaccess';
            t_assert(is_file($htaccess), 'data/.htaccess should be created');
            t_contains('Require all denied', (string)file_get_contents($htaccess));
        });

        test_case('rejects text disguised as jpg and deletes the session', function () use ($port): void {
            $bytes = '<?php echo "not an image"; ?>' . str_repeat('x', 40);
            $initRes = http_json($port, 'POST', '/api/admin/upload/init', ['name' => 'fake.jpg', 'size' => strlen($bytes)], auth_headers());
            t_same(200, $initRes['status']);
            $uid = json_body($initRes)['upload_id'];
            $chunk = send_chunk($port, $uid, 0, $bytes);
            t_same(200, $chunk['status']);
            $finish = http_json($port, 'POST', '/api/admin/upload/finish', ['upload_id' => $uid], auth_headers());
            t_same(415, $finish['status']);
            t_same(false, json_body($finish)['ok']);
            $status = http_request($port, 'GET', '/api/admin/upload/status?upload_id=' . $uid, ['headers' => auth_headers()]);
            t_same(404, $status['status']);
            t_same(0, json_body(http_request($port, 'GET', '/api/items', ['headers' => auth_headers()]))['total']);
        });

        test_case('rejects extension/content mismatch and pixel bombs', function () use ($port): void {
            $png = fixture_png_solid(10, 10);
            $initRes = http_json($port, 'POST', '/api/admin/upload/init', ['name' => 'fake.jpg', 'size' => strlen($png)], auth_headers());
            t_same(200, $initRes['status']);
            $uid = json_body($initRes)['upload_id'];
            t_same(200, send_chunk($port, $uid, 0, $png)['status']);
            $finish = http_json($port, 'POST', '/api/admin/upload/finish', ['upload_id' => $uid], auth_headers());
            t_same(415, $finish['status']);
            t_same(404, http_request($port, 'GET', '/api/admin/upload/status?upload_id=' . $uid, ['headers' => auth_headers()])['status']);

            $huge = fixture_png_solid(40, 40, 9); // 1600 px > SZ_MAX_PIXELS(1000), compressed < chunk
            $initRes = http_json($port, 'POST', '/api/admin/upload/init', ['name' => 'bomb.png', 'size' => strlen($huge)], auth_headers());
            t_same(200, $initRes['status']);
            $uid = json_body($initRes)['upload_id'];
            t_same(200, send_chunk($port, $uid, 0, $huge)['status']);
            $finish = http_json($port, 'POST', '/api/admin/upload/finish', ['upload_id' => $uid], auth_headers());
            t_same(413, $finish['status']);
            t_same(404, http_request($port, 'GET', '/api/admin/upload/status?upload_id=' . $uid, ['headers' => auth_headers()])['status']);
        });

        test_case('rejects out-of-order and incomplete chunks without corrupting state', function () use ($port): void {
            $initRes = http_json($port, 'POST', '/api/admin/upload/init', ['name' => 'big.png', 'size' => 2048], auth_headers());
            t_same(200, $initRes['status']);
            $uid = json_body($initRes)['upload_id'];

            $early = send_chunk($port, $uid, 1, str_repeat('b', 1024));
            t_same(409, $early['status']);
            t_same(0, json_body($early)['expected_index']);

            $finish = http_json($port, 'POST', '/api/admin/upload/finish', ['upload_id' => $uid], auth_headers());
            t_same(409, $finish['status']);
            $finishData = json_body($finish);
            t_same(0, $finishData['received']);
            t_same(2048, $finishData['expected']);

            $emptyChunk = send_chunk($port, $uid, 0, '');
            t_same(400, $emptyChunk['status']);

            $first = send_chunk($port, $uid, 0, str_repeat('a', 1024));
            t_same(200, $first['status']);
            $finish2 = http_json($port, 'POST', '/api/admin/upload/finish', ['upload_id' => $uid], auth_headers());
            t_same(409, $finish2['status']);
            t_same(1024, json_body($finish2)['received']);
        });
    } finally {
        stop_test_server($server);
    }

    $quotaPort = find_free_port($port + 1);
    $quotaServer = start_test_server($root, $quotaPort, [
        'SHIZHEN_CHUNK_BYTES' => '1024',
        'SHIZHEN_MAX_UPLOAD' => '100000',
        'SHIZHEN_QUOTA' => '50000',
        'SHIZHEN_ORIGIN_TOKEN' => TEST_TOKEN,
    ]);
    try {
        test_case('in-flight uploads count toward quota through gateway auth', function () use ($quotaPort): void {
            $r = http_request($quotaPort, 'GET', '/api/admin/stats');
            t_same(401, $r['status']);
            $r = http_request($quotaPort, 'GET', '/api/admin/stats', ['headers' => ['X-Auth-User' => 'local']]);
            t_same(403, $r['status']);
            $r = http_request($quotaPort, 'GET', '/api/admin/stats', ['headers' => auth_headers()]);
            t_same(200, $r['status']);

            $headers = auth_headers();
            $r = http_json($quotaPort, 'POST', '/api/admin/upload/init', ['name' => 'a.png', 'size' => 30000], $headers);
            t_same(200, $r['status']);
            $r = http_json($quotaPort, 'POST', '/api/admin/upload/init', ['name' => 'b.png', 'size' => 25000], $headers);
            t_same(507, $r['status']);
            $r = http_json($quotaPort, 'POST', '/api/admin/upload/init', ['name' => 'c.png', 'size' => 20000], $headers);
            t_same(200, $r['status']);
            $r = http_json($quotaPort, 'POST', '/api/admin/upload/init', ['name' => 'd.png', 'size' => 1], $headers);
            t_same(507, $r['status']);
        });
    } finally {
        stop_test_server($quotaServer);
    }
}

$basePort = (int)(getenv('SHIZHEN_TEST_PORT') ?: 18080);
run_main_suite($root, $basePort);
run_reject_and_quota_suites($root, $basePort + 2);
exit(t_finish('integration'));
