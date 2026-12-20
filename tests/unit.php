<?php
/**
 * Unit tests for pure helpers: MIME/extension mapping, name/title cleaning,
 * Range parsing, Content-Disposition, EXIF parsing and GD thumbnails.
 * Runs without network or database; temporary files live in sys_get_temp_dir.
 */
declare(strict_types=1);

require __DIR__ . '/lib.php';

define('SHIZHEN', true);
$root = dirname(__DIR__);
require $root . '/lib/config.php';
require $root . '/lib/http.php';
require $root . '/lib/media.php';

$tmp = sys_get_temp_dir() . '/shizhen-unit-' . bin2hex(random_bytes(4));
mkdir($tmp, 0755, true);

try {
    test_case('mime to ext mapping', function (): void {
        t_same('jpg', sz_mime_to_ext('image/jpeg'));
        t_same('jpg', sz_mime_to_ext('IMAGE/JPEG; charset=binary'));
        t_same('png', sz_mime_to_ext('image/png'));
        t_same('gif', sz_mime_to_ext('image/gif'));
        t_same('webp', sz_mime_to_ext('image/webp'));
        t_same('mp4', sz_mime_to_ext('video/mp4'));
        t_same('mp4', sz_mime_to_ext('application/mp4'));
        t_same('webm', sz_mime_to_ext('video/webm'));
        t_same('mov', sz_mime_to_ext('video/quicktime'));
        t_same(null, sz_mime_to_ext('text/plain'));
        t_same(null, sz_mime_to_ext('application/octet-stream'));
    });

    test_case('extension kind and canonicalisation', function (): void {
        t_same('image', sz_ext_kind('jpg'));
        t_same('image', sz_ext_kind('JPEG'));
        t_same('video', sz_ext_kind('mov'));
        t_same(null, sz_ext_kind('svg'));
        t_same('jpg', sz_canonical_ext('JPEG'));
        t_same('png', sz_canonical_ext('png'));
    });

    test_case('name cleaning strips paths, controls and angle brackets', function (): void {
        t_same('passwd', sz_clean_name('../../etc/passwd'));
        t_same('b.png', sz_clean_name('..\\..\\b.png'));
        t_same('abscriptx.png', sz_clean_name("a\0b\n<script>x.png"));
        t_same('script.png', sz_clean_name('<script>x</script>.png'));
        t_same('', sz_clean_name('   '));
        t_same('', sz_clean_name('..'));
        t_same('', sz_clean_name('.'));
        $long = str_repeat('a', 300) . '.png';
        $clean = sz_clean_name($long);
        t_assert(sz_strlen($clean) <= 180, 'long name should be capped');
        t_assert(str_ends_with($clean, '.png'), 'extension should be preserved');
        $utf = sz_clean_name("测试\u{202E}\u{2066}图.png");
        t_same('测试图.png', $utf);
    });

    test_case('title cleaning is bounded and rejects markup', function (): void {
        t_same('标题 b粗/b', sz_clean_title('  标题 <b>粗</b>  '));
        $t = sz_clean_title(str_repeat('长', 200));
        t_same(120, sz_strlen($t));
        t_same('', sz_clean_title("\x00\n<>"));
    });

    test_case('range parser handles 206 and 416 cases', function (): void {
        t_same(['status' => 'none', 'start' => 0, 'end' => 99], sz_parse_range('', 100));
        t_same(['status' => 'partial', 'start' => 0, 'end' => 3], sz_parse_range('bytes=0-3', 100));
        t_same(['status' => 'partial', 'start' => 10, 'end' => 99], sz_parse_range('bytes=10-', 100));
        t_same(['status' => 'partial', 'start' => 0, 'end' => 99], sz_parse_range('bytes=0-999', 100));
        t_same(['status' => 'partial', 'start' => 96, 'end' => 99], sz_parse_range('bytes=-4', 100));
        t_same(['status' => 'partial', 'start' => 0, 'end' => 99], sz_parse_range('bytes=-500', 100));
        t_same('unsatisfiable', sz_parse_range('bytes=100-', 100)['status']);
        t_same('unsatisfiable', sz_parse_range('bytes=5-3', 100)['status']);
        t_same('unsatisfiable', sz_parse_range('bytes=-0', 100)['status']);
        t_same('unsatisfiable', sz_parse_range('bytes=abc', 100)['status']);
        t_same('unsatisfiable', sz_parse_range('bytes=0-1,3-4', 100)['status']);
        t_same('unsatisfiable', sz_parse_range('bytes=0-1', 0)['status']);
        t_same(['status' => 'none', 'start' => 0, 'end' => 0], sz_parse_range('', 0));
    });

    test_case('content disposition escapes names and CRLF', function (): void {
        $inline = sz_content_disposition('测试 图.png', true);
        t_contains('inline;', $inline);
        t_contains("filename*=UTF-8''", $inline);
        t_contains(rawurlencode('测试 图.png'), $inline);
        $attach = sz_content_disposition("evil\"\r\nX: y.png", false);
        t_contains('attachment;', $attach);
        t_assert(!str_contains($attach, "\r") && !str_contains($attach, "\n"), 'CRLF must be stripped');
        t_assert(!str_contains($attach, 'evil"'), 'quote must be stripped from fallback');
    });

    test_case('EXIF orientation parser supports both byte orders', function (): void {
        $le = "II*\0" . pack('V', 8) . pack('v', 1) . pack('vvVvv', 0x0112, 3, 1, 6, 0) . pack('V', 0);
        t_same(6, sz_parse_exif_orientation($le));
        $be = "MM\x00*" . pack('N', 8) . pack('n', 1) . pack('nnNnn', 0x0112, 3, 1, 8, 0) . pack('N', 0);
        t_same(8, sz_parse_exif_orientation($be));
        t_same(1, sz_parse_exif_orientation('not-a-tiff'));
        $invalid = "II*\0" . pack('V', 8) . pack('v', 1) . pack('vvVvv', 0x0112, 3, 1, 9, 0) . pack('V', 0);
        t_same(1, sz_parse_exif_orientation($invalid));
    });

    test_case('random IDs are URL safe and non-trivial', function (): void {
        $a = sz_rand_id(10);
        $b = sz_rand_id(10);
        t_same(10, strlen($a));
        t_assert(preg_match('/^[A-Za-z0-9]{10}$/', $a) === 1, 'unexpected ID alphabet');
        t_assert($a !== $b, 'two random IDs collided');
        t_assert(preg_match('/^[a-f0-9]{24}$/', sz_rand_hex(12)) === 1, 'unexpected hex ID');
    });

    test_case('thumbnail clamps the long edge to SZ_THUMB_MAX', function () use ($tmp): void {
        $src = $tmp . '/big.png';
        file_put_contents($src, fixture_png_solid(1200, 600));
        $ext = sz_make_image_thumb($src, $tmp . '/bigthumb');
        t_assert($ext === 'webp' || $ext === 'jpg', 'expected thumbnail extension');
        $thumbPath = $tmp . '/bigthumb.' . $ext;
        t_assert(is_file($thumbPath), 'thumbnail file should exist');
        $info = getimagesize($thumbPath);
        t_assert(is_array($info), 'thumbnail should be decodable');
        t_same(960, $info[0]);
        t_same(480, $info[1]);
    });

    test_case('PNG transparency is preserved in webp or flattened onto paper', function () use ($tmp): void {
        $src = $tmp . '/alpha.png';
        file_put_contents($src, fixture_png_alpha(80, 40));
        $ext = sz_make_image_thumb($src, $tmp . '/alphathumb');
        t_assert(is_string($ext) && $ext !== '', 'thumbnail expected');
        $img = @imagecreatefromstring((string)file_get_contents($tmp . '/alphathumb.' . $ext));
        t_assert($img instanceof GdImage, 'thumbnail decode failed');
        t_same(80, imagesx($img));
        t_same(40, imagesy($img));
        $left = imagecolorat($img, 0, 0);
        $right = imagecolorat($img, 70, 20);
        if ($ext === 'webp') {
            t_assert((($left >> 24) & 0x7F) >= 120, 'left half should remain transparent');
            t_same(0, ($right >> 24) & 0x7F, 'right half should be opaque');
        } else {
            $r = ($left >> 16) & 0xFF;
            $g = ($left >> 8) & 0xFF;
            $b = $left & 0xFF;
            t_assert($r > 220 && $g > 220 && $b > 200, 'JPEG fallback should composite onto paper');
        }
        imagedestroy($img);
    });

    test_case('GIF images intentionally skip thumbnailing', function () use ($tmp): void {
        $src = $tmp . '/anim.gif';
        file_put_contents($src, fixture_gif());
        t_same('', sz_make_image_thumb($src, $tmp . '/animthumb'));
        t_assert(!is_file($tmp . '/animthumb.webp') && !is_file($tmp . '/animthumb.jpg'), 'no thumb should be written');
    });

    test_case('EXIF orientation rotates thumbnail dimensions', function () use ($tmp): void {
        $src = $tmp . '/exif.jpg';
        file_put_contents($src, fixture_jpeg_exif(160, 80, 6));
        t_same(6, sz_jpeg_orientation($src));
        $ext = sz_make_image_thumb($src, $tmp . '/exifthumb');
        t_assert($ext === 'webp' || $ext === 'jpg', 'expected thumbnail');
        $info = getimagesize($tmp . '/exifthumb.' . $ext);
        t_assert(is_array($info), 'thumbnail should decode');
        t_same(80, $info[0], 'orientation 6 swaps width');
        t_same(160, $info[1], 'orientation 6 swaps height');
    });

    test_case('doc checker accepts docs/API.md and fails on drift', function () use ($root, $tmp): void {
        [$code, $out] = run_php_process(['scripts/check-api-docs.php', $root . '/lib/api.php', $root . '/docs/API.md'], $root);
        t_same(0, $code, 'docs check should pass: ' . $out);

        $docs = (string)file_get_contents($root . '/docs/API.md');
        $drifted = str_replace('### `POST /api/admin/delete`', '### `POST /api/admin/removed`', $docs);
        $driftDoc = $tmp . '/API.drift.md';
        file_put_contents($driftDoc, $drifted);
        [$badCode, $badOut] = run_php_process(['scripts/check-api-docs.php', $root . '/lib/api.php', $driftDoc], $root);
        t_assert($badCode !== 0, 'doc checker must fail when route names differ');
        t_contains('route mismatch', $badOut);
        t_contains('undocumented route: POST /api/admin/delete', $badOut);
        t_contains('documented but not implemented: POST /api/admin/removed', $badOut);

        $extraDoc = $tmp . '/API.extra.md';
        file_put_contents($extraDoc, $docs . "\n### `POST /api/admin/extra`\n");
        [$extraCode, $extraOut] = run_php_process(['scripts/check-api-docs.php', $root . '/lib/api.php', $extraDoc], $root);
        t_assert($extraCode !== 0, 'doc checker must fail on extra documented route');
        t_contains('documented but not implemented: POST /api/admin/extra', $extraOut);
    });
} finally {
    remove_tree($tmp);
}

exit(t_finish('unit'));
