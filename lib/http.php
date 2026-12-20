<?php
/**
 * HTTP helpers: JSON responses, auth-header checks, static media serving
 * with byte ranges.
 */
declare(strict_types=1);

if (!defined('SHIZHEN')) {
    http_response_code(404);
    exit;
}

function sz_security_headers(): void
{
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    header('X-Frame-Options: SAMEORIGIN');
    header("Content-Security-Policy: default-src 'self'; img-src 'self' data: blob:; media-src 'self' blob:; style-src 'self' 'unsafe-inline'; script-src 'self'; connect-src 'self'; base-uri 'none'; frame-ancestors 'self'");
}

function sz_json(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function sz_fail(string $message, int $status = 400, array $extra = []): never
{
    sz_json(['ok' => false, 'error' => $message] + $extra, $status);
}

/** Reads a JSON request body (bounded). Returns [] on empty/invalid. */
function sz_json_body(): array
{
    $raw = file_get_contents('php://input', false, null, 0, 2 * 1024 * 1024);
    if ($raw === false || $raw === '') {
        return [];
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

/**
 * Identity injected by the reverse proxy. Never trust X-Auth-User without the
 * shared origin token when one is configured: the backing host is reachable
 * directly, so the header alone would be forgeable.
 */
function sz_user(): ?string
{
    $user = trim((string)($_SERVER['HTTP_X_AUTH_USER'] ?? ''));
    if ($user === '' || strlen($user) > 128) {
        return null;
    }
    $token = (string)(sz_config()['origin_token'] ?? '');
    if ($token !== '') {
        $got = (string)($_SERVER['HTTP_X_SHIZHEN_ORIGIN'] ?? '');
        if (!hash_equals($token, $got)) {
            return null;
        }
    }
    return $user;
}

function sz_require_user(): string
{
    $user = sz_user();
    if ($user === null) {
        sz_fail('authentication required', 401);
    }
    return $user;
}

/** Rejects cross-origin browser POSTs. Absent Origin (curl, same-origin GET) is allowed. */
function sz_check_origin(): void
{
    $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
    if ($origin === '') {
        return;
    }
    $host = parse_url($origin, PHP_URL_HOST);
    $port = parse_url($origin, PHP_URL_PORT);
    $self = (string)($_SERVER['HTTP_HOST'] ?? '');
    $selfHost = preg_replace('/:\d+$/', '', $self);
    $built = $host . ($port ? ':' . $port : '');
    if ($host === null || (!hash_equals($selfHost, (string)$host) && !hash_equals($self, $built))) {
        sz_fail('cross-origin request rejected', 403);
    }
}

/** Makes sure an uploads/tmp dir exists and is writable. */
function sz_ensure_dirs(): void
{
    foreach ([SZ_DATA, SZ_FILES, SZ_THUMBS, SZ_POSTERS, SZ_TMP] as $dir) {
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException('cannot create data directory');
        }
    }
    // The data dir sits inside the web root; refuse to serve a listing if the
    // web server is ever misconfigured.
    $htaccess = SZ_DATA . '/.htaccess';
    if (!is_file($htaccess)) {
        @file_put_contents($htaccess, "Require all denied\nDeny from all\n");
    }
}

/** Best-effort sanitisation of an uploaded display name. */
function sz_clean_name(string $name): string
{
    $name = basename(str_replace('\\', '/', $name));
    $name = preg_replace('/[\x00-\x1F\x7F]/u', '', $name) ?? '';
    $name = trim($name);
    if (mb_strlen($name, 'UTF-8') > 180) {
        $name = mb_substr($name, 0, 180, 'UTF-8');
    }
    return $name;
}

/** Random URL-safe identifier (no vowels to avoid accidental words). */
function sz_rand_id(int $len = 10): string
{
    $alphabet = '23456789bcdfghjkmnpqrstvwxzBCDFGHJKLMNPQRSTVWXZ';
    $out = '';
    $max = strlen($alphabet) - 1;
    $bytes = random_bytes($len * 2);
    for ($i = 0; $i < $len; $i++) {
        $out .= $alphabet[ord($bytes[$i]) % ($max + 1)];
    }
    return $out;
}

function sz_rand_hex(int $bytes = 12): string
{
    return bin2hex(random_bytes($bytes));
}

/**
 * Streams a file with Range support so <video> seeking works. Range handling
 * is intentionally minimal but RFC-able: single range, bytes=start-end,
 * bytes=start-, bytes=-suffix.
 */
function sz_serve_file(string $path, string $mime, ?string $downloadName = null, bool $inline = true): never
{
    if (!is_file($path) || !is_readable($path)) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'not found';
        exit;
    }

    $size = filesize($path);
    $start = 0;
    $end = $size > 0 ? $size - 1 : 0;
    $partial = false;
    $range = (string)($_SERVER['HTTP_RANGE'] ?? '');

    if ($range !== '' && $size > 0) {
        if (!preg_match('/^bytes=(\d*)-(\d*)$/i', trim($range), $m)
            || ($m[1] === '' && $m[2] === '')) {
            http_response_code(416);
            header("Content-Range: bytes */$size");
            exit;
        }
        if ($m[1] === '') {
            // suffix range: last N bytes
            $suffix = (int)$m[2];
            if ($suffix <= 0) {
                http_response_code(416);
                header("Content-Range: bytes */$size");
                exit;
            }
            $start = max(0, $size - $suffix);
            $end = $size - 1;
        } else {
            $start = (int)$m[1];
            $end = $m[2] === '' ? $size - 1 : min((int)$m[2], $size - 1);
        }
        if ($start > $end || $start >= $size) {
            http_response_code(416);
            header("Content-Range: bytes */$size");
            exit;
        }
        $partial = true;
    }

    $length = $end - $start + 1;
    http_response_code($partial ? 206 : 200);
    header('Content-Type: ' . $mime);
    header('Accept-Ranges: bytes');
    header('Content-Length: ' . $length);
    header('Cache-Control: public, max-age=31536000, immutable');
    header('X-Content-Type-Options: nosniff');
    if ($partial) {
        header("Content-Range: bytes $start-$end/$size");
    }
    if ($downloadName !== null) {
        $safe = preg_replace('/[\\\\\/"\r\n]+/', '_', $downloadName) ?? 'download';
        $fallback = preg_replace('/[^\x20-\x7E]/', '_', $safe) ?: 'download';
        $disposition = $inline ? 'inline' : 'attachment';
        header("Content-Disposition: $disposition; filename=\"$fallback\"; filename*=UTF-8''" . rawurlencode($safe));
    } else {
        header('Content-Disposition: inline');
    }

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') {
        exit;
    }

    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    set_time_limit(0);
    $fp = fopen($path, 'rb');
    if ($fp === false) {
        exit;
    }
    fseek($fp, $start);
    $remaining = $length;
    while ($remaining > 0 && !feof($fp)) {
        $read = fread($fp, (int)min(65536, $remaining));
        if ($read === false || $read === '') {
            break;
        }
        echo $read;
        $remaining -= strlen($read);
        flush();
    }
    fclose($fp);
    exit;
}

function sz_mime_for_ext(string $ext): string
{
    return match (strtolower($ext)) {
        'jpg', 'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'mp4' => 'video/mp4',
        'webm' => 'video/webm',
        'mov' => 'video/quicktime',
        default => 'application/octet-stream',
    };
}

/** Recursive directory size in bytes (best-effort, ignores errors). */
function sz_dir_size(string $dir): int
{
    if (!is_dir($dir)) {
        return 0;
    }
    $total = 0;
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::LEAVES_ONLY
    );
    foreach ($it as $file) {
        /** @var SplFileInfo $file */
        if ($file->isFile()) {
            $total += $file->getSize();
        }
    }
    return $total;
}
