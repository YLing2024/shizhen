<?php
/**
 * End-to-end HTTP tests against the PHP built-in server with a throwaway
 * data directory. Covers the full chunked upload lifecycle, public media
 * Range responses, auth/origin guards, rejection paths and cleanup.
 *
 * The server listens on 127.0.0.1 only. Port selection honors SHIZHEN_PORT
 * when set (falling back to a nearby free port) and defaults to a random
 * high port; no external network or real domain is ever contacted.
 */
declare(strict_types=1);

require __DIR__ . '/lib.php';
require __DIR__ . '/http_lib.php';

$root = dirname(__DIR__);
$configuredPort = trim((string)(getenv('SHIZHEN_TEST_PORT') ?: getenv('SHIZHEN_PORT')));
if ($configuredPort !== '') {
    if (!preg_match('/^\d{1,5}$/', $configuredPort) || (int)$configuredPort < 1024 || (int)$configuredPort > 65535) {
        fwrite(STDERR, "http: SHIZHEN_TEST_PORT/SHIZHEN_PORT must be an integer in 1024..65535\n");
        exit(2);
    }
    $startPort = (int)$configuredPort;
} else {
    $startPort = random_int(18080, 48080);
}
$port = find_free_port($startPort);

const TEST_USER = 'tester';
const TEST_TOKEN = 'test-origin-token';
const TEST_CHUNK = 8192;

/** Returns the standard gateway headers for protected requests. */
function auth_headers(): array
{
    return ['X-Auth-User' => TEST_USER, 'X-Shizhen-Origin' => TEST_TOKEN];
}

/**
 * Sends one multipart chunk request and returns the raw HTTP response.
 */
function post_chunk(int $port, string $uploadId, int $index, string $bytes, array $headers): array
{
    [$body, $contentType] = multipart_body('chunk', 'chunk.bin', $bytes, 'application/octet-stream');
    $headers['Content-Type'] = $contentType;
    $path = '/api/admin/upload/chunk?upload_id=' . rawurlencode($uploadId) . '&index=' . $index;
    return http_request($port, 'POST', $path, ['headers' => $headers, 'body' => $body]);
}

/**
 * Uploads all fixed-size chunks for a session in order and returns the last
 * raw HTTP response. Used by rejection tests that only care about finish.
 */
function upload_all_chunks(int $port, string $uploadId, string $bytes, array $headers): array
{
    $last = null;
    $total = strlen($bytes);
    $index = 0;
    for ($offset = 0; $offset < $total; $offset += TEST_CHUNK, $index++) {
        $piece = substr($bytes, $offset, TEST_CHUNK);
        $last = post_chunk($port, $uploadId, $index, $piece, $headers);
        if ($last['status'] !== 200) {
            return $last;
        }
    }
    return $last ?? ['status' => 0, 'headers' => [], 'headers_raw' => [], 'body' => ''];
}

$server = start_test_server($root, $port, [
    'SHIZHEN_ORIGIN_TOKEN' => TEST_TOKEN,
    'SHIZHEN_CHUNK_BYTES'   => (string)TEST_CHUNK,
    'SHIZHEN_QUOTA'         => '262144',
    'SHIZHEN_MAX_PIXELS'    => '5000',
]);

try {
    test_case('auth guards and public routes', function () use ($port): void {
        $noAuth = http_request($port, 'GET', '/api/admin/stats');
        t_same(401, $noAuth['status']);
        t_same('authentication required', json_body($noAuth)['error']);

        $userOnly = http_request($port, 'GET', '/api/admin/stats', [
            'headers' => ['X-Auth-User' => TEST_USER],
        ]);
        t_same(403, $userOnly['status']);
        t_same('invalid gateway token', json_body($userOnly)['error']);

        $wrongToken = http_request($port, 'GET', '/api/admin/stats', [
            'headers' => ['X-Auth-User' => TEST_USER, 'X-Shizhen-Origin' => 'wrong-token'],
        ]);
        t_same(403, $wrongToken['status']);

        $stats = http_request($port, 'GET', '/api/admin/stats', ['headers' => auth_headers()]);
        t_same(200, $stats['status']);
        $statsData = json_body($stats);
        t_same(true, $statsData['ok']);
        t_same(262144, $statsData['stats']['quota']);

        $itemsNoAuth = http_request($port, 'GET', '/api/items');
        t_same(401, $itemsNoAuth['status']);
        t_same('authentication required', json_body($itemsNoAuth)['error']);

        $itemsUserOnly = http_request($port, 'GET', '/api/items', [
            'headers' => ['X-Auth-User' => TEST_USER],
        ]);
        t_same(403, $itemsUserOnly['status']);
        t_same('invalid gateway token', json_body($itemsUserOnly)['error']);

        $items = http_request($port, 'GET', '/api/items', ['headers' => auth_headers()]);
        t_same(200, $items['status']);
        $itemsData = json_body($items);
        t_same(true, $itemsData['ok']);
        t_same([], $itemsData['items']);
        t_same(0, $itemsData['total']);
        t_same(48, $itemsData['limit']);
        t_same(0, $itemsData['offset']);
        t_same(false, $itemsData['has_more']);

        $removedList = http_request($port, 'GET', '/api/public/list');
        t_same(404, $removedList['status']);
        t_same(false, json_body($removedList)['ok']);

        $home = http_request($port, 'GET', '/');
        t_same(302, $home['status']);
        t_same('/login?next=%2F', $home['headers']['location'] ?? '');
        t_assert(!str_contains($home['body'], 'upload.js'), 'login redirect must not include upload script');

        $homeAuth = http_request($port, 'GET', '/', ['headers' => auth_headers()]);
        t_same(200, $homeAuth['status']);
        t_contains('拾帧', $homeAuth['body']);
        t_contains('href="/logout"', $homeAuth['body']);
        t_contains('page-upload', $homeAuth['body']);
        t_contains('upload.js', $homeAuth['body']);
        t_contains('id="drop"', $homeAuth['body']);
        t_contains('拖入文件，或点击选择', $homeAuth['body']);
        t_contains(TEST_USER, $homeAuth['body']);
        t_contains('Content-Security-Policy', implode("\n", $homeAuth['headers_raw']));

        $uploadPage = http_request($port, 'GET', '/upload');
        t_same(302, $uploadPage['status']);
        t_same('/login?next=%2Fupload', $uploadPage['headers']['location'] ?? '');
        $uploadPageAuth = http_request($port, 'GET', '/upload', ['headers' => auth_headers()]);
        t_same(200, $uploadPageAuth['status']);
        t_contains('上传', $uploadPageAuth['body']);
        t_contains('page-upload', $uploadPageAuth['body']);
        t_contains('upload.js', $uploadPageAuth['body']);
        t_contains('id="drop"', $uploadPageAuth['body']);

        $adminPage = http_request($port, 'GET', '/admin', ['headers' => auth_headers()]);
        t_same(200, $adminPage['status']);
        t_contains('管理', $adminPage['body']);

        $badMethod = http_request($port, 'POST', '/api/items', ['headers' => auth_headers()]);
        t_same(405, $badMethod['status']);
        t_contains('GET', $badMethod['headers']['allow'] ?? '');

        $badLimit = http_request($port, 'GET', '/api/items?limit=0', ['headers' => auth_headers()]);
        t_same(400, $badLimit['status']);
        t_same(false, json_body($badLimit)['ok']);

        $crossOrigin = http_json($port, 'POST', '/api/admin/upload/init', [
            'name' => 'x.png',
            'size' => 10,
        ], auth_headers() + ['Origin' => 'https://evil.example']);
        t_same(403, $crossOrigin['status']);
        t_same('cross-origin request rejected', json_body($crossOrigin)['error']);
    });

    test_case('upload lifecycle, media Range and delete', function () use ($port, $server): void {
        $bytes = fixture_png_alpha(80, 40);
        $size = strlen($bytes);
        t_assert($size > TEST_CHUNK, 'fixture should span multiple chunks');
        $headers = auth_headers();

        $init = http_json($port, 'POST', '/api/admin/upload/init', [
            'name' => '相册 第一帧.png',
            'size' => $size,
            'type' => 'image/png',
        ], $headers);
        t_same(200, $init['status']);
        $initData = json_body($init);
        t_same(true, $initData['ok']);
        t_same(TEST_CHUNK, $initData['chunk_size']);
        $uploadId = (string)$initData['upload_id'];
        t_assert(preg_match('/^[a-f0-9]{24}$/', $uploadId) === 1, 'upload id should be 24 hex chars');
        t_same('image', $initData['upload']['kind']);

        // Out-of-order: the first request must be index 0.
        $chunkCount = (int)ceil($size / TEST_CHUNK);
        $early = post_chunk($port, $uploadId, 1, substr($bytes, TEST_CHUNK, TEST_CHUNK), $headers);
        t_same(409, $early['status']);
        $earlyData = json_body($early);
        t_same(0, $earlyData['expected_index']);
        t_same(0, $earlyData['received']);

        $chunk0 = post_chunk($port, $uploadId, 0, substr($bytes, 0, TEST_CHUNK), $headers);
        t_same(200, $chunk0['status']);
        t_same(TEST_CHUNK, json_body($chunk0)['received']);

        $status = http_request($port, 'GET', '/api/admin/upload/status?upload_id=' . rawurlencode($uploadId), ['headers' => $headers]);
        t_same(200, $status['status']);
        $statusData = json_body($status);
        t_same(TEST_CHUNK, $statusData['received']);
        t_same($size, $statusData['size']);
        t_same(false, $statusData['complete']);

        for ($i = 1; $i < $chunkCount; $i++) {
            $piece = substr($bytes, $i * TEST_CHUNK, TEST_CHUNK);
            $res = post_chunk($port, $uploadId, $i, $piece, $headers);
            t_same(200, $res['status']);
            $resData = json_body($res);
            t_same(min($size, ($i + 1) * TEST_CHUNK), $resData['received']);
        }

        $statusDone = http_request($port, 'GET', '/api/admin/upload/status?upload_id=' . rawurlencode($uploadId), ['headers' => $headers]);
        t_same(200, $statusDone['status']);
        t_same(true, json_body($statusDone)['complete']);

        // Retransmitting the short final chunk is idempotent.
        $lastIndex = $chunkCount - 1;
        $lastPiece = substr($bytes, $lastIndex * TEST_CHUNK, TEST_CHUNK);
        $retry = post_chunk($port, $uploadId, $lastIndex, $lastPiece, $headers);
        t_same(200, $retry['status']);
        $retryData = json_body($retry);
        t_same(true, $retryData['already'] ?? false);
        t_same($size, $retryData['received']);

        $finish = http_json($port, 'POST', '/api/admin/upload/finish', [
            'upload_id' => $uploadId,
            'title' => '  第一帧 <图>  ',
        ], $headers);
        t_same(200, $finish['status']);
        $finishData = json_body($finish);
        t_same(true, $finishData['ok']);
        $item = $finishData['item'];
        $id = (string)$item['id'];
        t_assert(preg_match('/^[A-Za-z0-9]{10}$/', $id) === 1, 'item id should be 10 chars');
        t_same('image', $item['kind']);
        t_same('png', $item['ext']);
        t_same('image/png', $item['mime']);
        t_same(80, $item['width']);
        t_same(40, $item['height']);
        t_same($size, $item['size']);
        t_same('第一帧 图', $item['title']);
        t_same('/i/' . $id . '.png', $item['url']);
        t_same('/t/' . $id, $item['thumb']);

        $gone = http_request($port, 'GET', '/api/admin/upload/status?upload_id=' . rawurlencode($uploadId), ['headers' => $headers]);
        t_same(404, $gone['status']);

        $list = http_request($port, 'GET', '/api/items?limit=10&offset=0', ['headers' => $headers]);
        t_same(200, $list['status']);
        $listData = json_body($list);
        t_same(1, $listData['total']);
        t_same($id, $listData['items'][0]['id']);
        t_same('第一帧 图', $listData['items'][0]['title']);
        t_same(10, $listData['limit']);
        t_same(0, $listData['offset']);
        t_same(false, $listData['has_more']);

        $listNoAuth = http_request($port, 'GET', '/api/items?limit=10&offset=0');
        t_same(401, $listNoAuth['status']);
        t_same(false, json_body($listNoAuth)['ok']);

        $originalPath = '/i/' . $id . '.png';
        $full = http_request($port, 'GET', $originalPath);
        t_same(200, $full['status']);
        t_same($bytes, $full['body']);
        t_same('image/png', $full['headers']['content-type'] ?? '');
        t_contains('immutable', $full['headers']['cache-control'] ?? '');

        $partial = http_request($port, 'GET', $originalPath, ['headers' => ['Range' => 'bytes=0-15']]);
        t_same(206, $partial['status']);
        t_same('bytes 0-15/' . $size, $partial['headers']['content-range'] ?? '');
        t_same('16', $partial['headers']['content-length'] ?? '');
        t_same(substr($bytes, 0, 16), $partial['body']);

        $unsatisfiable = http_request($port, 'GET', $originalPath, ['headers' => ['Range' => 'bytes=999999-']]);
        t_same(416, $unsatisfiable['status']);
        t_same('bytes */' . $size, $unsatisfiable['headers']['content-range'] ?? '');
        t_same('0', $unsatisfiable['headers']['content-length'] ?? '');

        $redirect = http_request($port, 'GET', '/i/' . $id);
        t_same(301, $redirect['status']);
        t_contains($originalPath, $redirect['headers']['location'] ?? '');

        $thumb = http_request($port, 'GET', '/t/' . $id);
        t_same(200, $thumb['status']);
        t_assert(strlen($thumb['body']) > 0, 'thumbnail body should not be empty');
        t_contains('image/', $thumb['headers']['content-type'] ?? '');

        $delete = http_json($port, 'POST', '/api/admin/delete', ['id' => $id], $headers);
        t_same(200, $delete['status']);
        $deleteData = json_body($delete);
        t_same($id, $deleteData['deleted']);
        t_same(0, $deleteData['stats']['count']);

        $afterDelete = http_request($port, 'GET', $originalPath);
        t_same(404, $afterDelete['status']);
        $listAfter = json_body(http_request($port, 'GET', '/api/items', ['headers' => $headers]));
        t_same(0, $listAfter['total']);

        $deleteAgain = http_json($port, 'POST', '/api/admin/delete', ['id' => $id], $headers);
        t_same(404, $deleteAgain['status']);
        t_assert(!is_file($server['data'] . '/files/' . $id . '.png'), 'original file should be removed');
    });

    test_case('reject forged MIME and extension mismatch', function () use ($port, $server): void {
        $headers = auth_headers();

        $fake = "plain text pretending to be a png\n";
        $init = http_json($port, 'POST', '/api/admin/upload/init', [
            'name' => 'fake.png',
            'size' => strlen($fake),
        ], $headers);
        t_same(200, $init['status']);
        $uploadId = (string)json_body($init)['upload_id'];
        $chunk = post_chunk($port, $uploadId, 0, $fake, $headers);
        t_same(200, $chunk['status']);
        $finish = http_json($port, 'POST', '/api/admin/upload/finish', ['upload_id' => $uploadId], $headers);
        t_same(415, $finish['status']);
        t_same(false, json_body($finish)['ok']);
        t_assert(!is_file($server['data'] . '/tmp/' . $uploadId . '.part'), 'rejected temp part should be removed');
        $status = http_request($port, 'GET', '/api/admin/upload/status?upload_id=' . rawurlencode($uploadId), ['headers' => $headers]);
        t_same(404, $status['status']);

        $png = fixture_png_solid(8, 8);
        $init2 = http_json($port, 'POST', '/api/admin/upload/init', [
            'name' => 'wrong.jpg',
            'size' => strlen($png),
        ], $headers);
        t_same(200, $init2['status']);
        $uploadId2 = (string)json_body($init2)['upload_id'];
        t_same(200, post_chunk($port, $uploadId2, 0, $png, $headers)['status']);
        $finish2 = http_json($port, 'POST', '/api/admin/upload/finish', ['upload_id' => $uploadId2], $headers);
        t_same(415, $finish2['status']);
        $status2 = http_request($port, 'GET', '/api/admin/upload/status?upload_id=' . rawurlencode($uploadId2), ['headers' => $headers]);
        t_same(404, $status2['status']);
    });

    test_case('reject over quota, over pixels and unsupported extension', function () use ($port): void {
        $headers = auth_headers();

        $overQuota = http_json($port, 'POST', '/api/admin/upload/init', [
            'name' => 'huge.png',
            'size' => 300000,
        ], $headers);
        t_same(507, $overQuota['status']);
        $overData = json_body($overQuota);
        t_same(false, $overData['ok']);
        t_contains('容量', (string)$overData['error']);

        $unsupported = http_json($port, 'POST', '/api/admin/upload/init', [
            'name' => 'vector.svg',
            'size' => 100,
        ], $headers);
        t_same(415, $unsupported['status']);

        $big = fixture_jpeg_plain(100, 60);
        $init = http_json($port, 'POST', '/api/admin/upload/init', [
            'name' => 'big.jpg',
            'size' => strlen($big),
        ], $headers);
        t_same(200, $init['status']);
        $uploadId = (string)json_body($init)['upload_id'];
        $last = upload_all_chunks($port, $uploadId, $big, $headers);
        t_same(200, $last['status']);
        $finish = http_json($port, 'POST', '/api/admin/upload/finish', ['upload_id' => $uploadId], $headers);
        t_same(413, $finish['status']);
        $finishData = json_body($finish);
        t_same(false, $finishData['ok']);
        t_same(5000, $finishData['max_pixels'] ?? 0);
        $status = http_request($port, 'GET', '/api/admin/upload/status?upload_id=' . rawurlencode($uploadId), ['headers' => $headers]);
        t_same(404, $status['status']);
    });

    test_case('reject invalid chunk length and bad references', function () use ($port, $server): void {
        $headers = auth_headers();
        $bytes = fixture_png_alpha(80, 40);
        $size = strlen($bytes);

        $init = http_json($port, 'POST', '/api/admin/upload/init', [
            'name' => 'length.png',
            'size' => $size,
        ], $headers);
        t_same(200, $init['status']);
        $uploadId = (string)json_body($init)['upload_id'];

        $short = post_chunk($port, $uploadId, 0, substr($bytes, 0, 100), $headers);
        t_same(400, $short['status']);
        $shortData = json_body($short);
        t_same(false, $shortData['ok']);
        t_contains('length mismatch', (string)$shortData['error']);
        t_same(TEST_CHUNK, $shortData['expected_bytes']);
        t_same(100, $shortData['got']);

        $status = http_request($port, 'GET', '/api/admin/upload/status?upload_id=' . rawurlencode($uploadId), ['headers' => $headers]);
        t_same(200, $status['status']);
        t_same(0, json_body($status)['received']);

        $badRef = http_request($port, 'GET', '/api/admin/upload/status?upload_id=not-hex', ['headers' => $headers]);
        t_same(400, $badRef['status']);

        $missingChunkUrl = '/api/admin/upload/chunk?upload_id=' . rawurlencode($uploadId) . '&index=0';
        $missing = http_request($port, 'POST', $missingChunkUrl, ['headers' => $headers, 'body' => '']);
        t_same(400, $missing['status']);
        t_same('chunk missing', json_body($missing)['error']);
    });
} finally {
    stop_test_server($server);
}

exit(t_finish('http'));
