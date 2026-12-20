<?php
/**
 * Minimal test harness (assertions, subprocess helper) and binary media
 * fixtures generated with GD at runtime. Shared by unit/integration suites.
 * Fixtures are deterministic in size/shape and never touch the network.
 */
declare(strict_types=1);

$GLOBALS['__sz_failures'] = 0;
$GLOBALS['__sz_passes'] = 0;

/** Runs one named test case; failures are reported and counted, not fatal. */
function test_case(string $name, callable $fn): void
{
    try {
        $fn();
        $GLOBALS['__sz_passes']++;
        echo "ok - {$name}\n";
    } catch (Throwable $e) {
        $GLOBALS['__sz_failures']++;
        echo "not ok - {$name}: " . $e->getMessage() . "\n";
        if ($e->getPrevious()) {
            echo "  caused by: " . $e->getPrevious()->getMessage() . "\n";
        }
    }
}

/** Throws when $cond is falsy. */
function t_assert(bool $cond, string $message = 'assertion failed'): void
{
    if (!$cond) {
        throw new RuntimeException($message);
    }
}

/** Throws unless actual === expected (strict). */
function t_same($expected, $actual, string $message = ''): void
{
    if ($expected !== $actual) {
        $prefix = $message !== '' ? $message . ': ' : '';
        throw new RuntimeException($prefix . 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

/** Throws unless $haystack contains $needle. */
function t_contains(string $needle, string $haystack, string $message = ''): void
{
    if (!str_contains($haystack, $needle)) {
        $prefix = $message !== '' ? $message . ': ' : '';
        throw new RuntimeException($prefix . 'missing ' . var_export($needle, true) . ' in ' . substr($haystack, 0, 200));
    }
}

/** Prints suite summary and returns a process exit code. */
function t_finish(string $suite): int
{
    $fail = (int)$GLOBALS['__sz_failures'];
    $pass = (int)$GLOBALS['__sz_passes'];
    echo "{$suite}: {$pass} passed, {$fail} failed\n";
    return $fail === 0 ? 0 : 1;
}

/** Runs a PHP script without a shell and returns [exitCode, combinedOutput]. */
function run_php_process(array $args, string $cwd): array
{
    $cmd = array_merge([PHP_BINARY], $args);
    $proc = proc_open($cmd, [
        0 => ['file', '/dev/null', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ], $pipes, $cwd);
    if (!is_resource($proc)) {
        throw new RuntimeException('cannot start subprocess');
    }
    $out = stream_get_contents($pipes[1]) ?: '';
    $err = stream_get_contents($pipes[2]) ?: '';
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    return [$code, $out . $err];
}

/** Recursively deletes a temporary directory. */
function remove_tree(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $file) {
        /** @var SplFileInfo $file */
        if ($file->isDir()) {
            @rmdir($file->getPathname());
        } else {
            @unlink($file->getPathname());
        }
    }
    @rmdir($dir);
}

/** Generates an opaque JPEG (with optional EXIF orientation injected). */
function fixture_jpeg_plain(int $w = 64, int $h = 48): string
{
    $img = imagecreatetruecolor($w, $h);
    if (!$img instanceof GdImage) {
        throw new RuntimeException('GD imagecreatefailed');
    }
    imagefilledrectangle($img, 0, 0, $w, $h, (int)imagecolorallocate($img, 220, 208, 190));
    imagefilledrectangle($img, 4, 4, $w - 5, $h - 5, (int)imagecolorallocate($img, 60, 70, 80));
    imagefilledrectangle($img, 10, 10, $w - 11, $h - 11, (int)imagecolorallocate($img, 180, 60, 40));
    ob_start();
    imagejpeg($img, null, 90);
    $bytes = (string)ob_get_clean();
    imagedestroy($img);
    return $bytes;
}

/**
 * Generates a JPEG with an EXIF APP1 segment carrying the given orientation
 * (1..8), inserted right after SOI so a parser sees it before image data.
 */
function fixture_jpeg_exif(int $w = 160, int $h = 80, int $orientation = 6): string
{
    $img = imagecreatetruecolor($w, $h);
    if (!$img instanceof GdImage) {
        throw new RuntimeException('GD imagecreatefailed');
    }
    $bg = (int)imagecolorallocate($img, 210, 200, 180);
    imagefilledrectangle($img, 0, 0, $w, $h, $bg);
    // Asymmetric bands so a rotation changes the thumbnail aspect ratio.
    for ($x = 0; $x < $w; $x += 8) {
        $c = (int)imagecolorallocate($img, ($x * 7) % 256, ($x * 13) % 256, ($x * 29) % 256);
        imagefilledrectangle($img, $x, 0, $x + 3, $h - 1, $c);
    }
    ob_start();
    imagejpeg($img, null, 92);
    $jpeg = (string)ob_get_clean();
    imagedestroy($img);

    $tiff = "II*\0"
        . pack('V', 8)
        . pack('v', 1)
        . pack('vvVvv', 0x0112, 3, 1, $orientation, 0)
        . pack('V', 0);
    $payload = "Exif\0\0" . $tiff;
    $app1 = "\xFF\xE1" . pack('n', strlen($payload) + 2) . $payload;
    return substr($jpeg, 0, 2) . $app1 . substr($jpeg, 2);
}

/** Generates a noisy PNG with a transparent left half and opaque right half. */
function fixture_png_alpha(int $w = 80, int $h = 40): string
{
    $img = imagecreatetruecolor($w, $h);
    if (!$img instanceof GdImage) {
        throw new RuntimeException('GD imagecreatefailed');
    }
    imagealphablending($img, false);
    imagesavealpha($img, true);
    $transparent = (int)imagecolorallocatealpha($img, 0, 0, 0, 127);
    imagefilledrectangle($img, 0, 0, $w - 1, $h - 1, $transparent);
    mt_srand(4242);
    for ($y = 0; $y < $h; $y++) {
        for ($x = intdiv($w, 2); $x < $w; $x++) {
            $c = (int)imagecolorallocatealpha($img, mt_rand(80, 255), mt_rand(20, 120), mt_rand(20, 120), 0);
            imagesetpixel($img, $x, $y, $c);
        }
    }
    ob_start();
    imagepng($img, null, 0);
    $bytes = (string)ob_get_clean();
    imagedestroy($img);
    return $bytes;
}

/** Generates an opaque solid PNG of the requested dimensions. */
function fixture_png_solid(int $w, int $h, int $compression = 0): string
{
    $img = imagecreatetruecolor($w, $h);
    if (!$img instanceof GdImage) {
        throw new RuntimeException('GD imagecreatefailed');
    }
    imagefilledrectangle($img, 0, 0, $w - 1, $h - 1, (int)imagecolorallocate($img, 30, 90, 150));
    ob_start();
    imagepng($img, null, $compression);
    $bytes = (string)ob_get_clean();
    imagedestroy($img);
    return $bytes;
}

/** Generates a small single-frame GIF. */
function fixture_gif(int $w = 16, int $h = 16): string
{
    if (!function_exists('imagegif')) {
        throw new RuntimeException('GD GIF support missing');
    }
    $img = imagecreate($w, $h);
    if (!$img instanceof GdImage) {
        throw new RuntimeException('GD imagecreatefailed');
    }
    $bg = (int)imagecolorallocate($img, 246, 244, 238);
    $fg = (int)imagecolorallocate($img, 22, 21, 15);
    imagefilledrectangle($img, 0, 0, $w - 1, $h - 1, $bg);
    imagefilledrectangle($img, 3, 3, $w - 4, $h - 4, $fg);
    ob_start();
    imagegif($img);
    $bytes = (string)ob_get_clean();
    imagedestroy($img);
    return $bytes;
}

/** Minimal MP4 container bytes recognised as video/mp4 by fileinfo. */
function fixture_mp4(): string
{
    return "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom"
        . "\x00\x00\x00\x08free"
        . str_repeat("\x01\x02\x03\x04", 64);
}
