<?php
/**
 * HTTP primitives shared by pages, API endpoints and media serving.
 *
 * Covers JSON responses, gateway identity checks, same-origin POST checks,
 * string/name sanitising, security headers and byte-range file streaming.
 * No function here should ever echo exception details to the client.
 */
declare(strict_types=1);

if (!defined('SHIZHEN')) {
    http_response_code(404);
    exit;
}

/**
 * Emits the baseline security headers for HTML and media responses.
 * CSP blocks external scripts/fonts and framing; inline styles are allowed
 * because progress bars are sized through element.style in the UI.
 */
function sz_security_headers(): void
{
    if (headers_sent()) {
        return;
    }
    header_remove('X-Powered-By');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    header('X-Frame-Options: SAMEORIGIN');
    header("Content-Security-Policy: default-src 'self'; img-src 'self' data: blob:; media-src 'self' blob:; style-src 'self' 'unsafe-inline'; script-src 'self'; connect-src 'self'; object-src 'none'; base-uri 'none'; frame-ancestors 'self'; form-action 'self'");
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
}

/**
 * Sends a JSON response and terminates the request.
 *
 * @param array $data    Payload; callers include ok=true/false.
 * @param int   $status  HTTP status code.
 * @param array $headers Extra raw headers (e.g. Allow on 405).
 * @return never
 */
function sz_json(array $data, int $status = 200, array $headers = []): never
{
    http_response_code($status);
    header_remove('X-Powered-By');
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    foreach ($headers as $header) {
        header($header);
    }
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/**
 * Sends a JSON error envelope `{ok:false,error,...extra}`.
 *
 * @param string $message User-safe Chinese/English error message.
 * @param int    $status  HTTP status code.
 * @param array  $extra   Optional machine-readable fields.
 * @return never
 */
function sz_fail(string $message, int $status = 400, array $extra = []): never
{
    sz_json(['ok' => false, 'error' => $message] + $extra, $status);
}

/** Sends 405 with the allowed method list and terminates. */
function sz_method_not_allowed(string $allow): never
{
    sz_json(['ok' => false, 'error' => 'method not allowed'], 405, ['Allow: ' . $allow]);
}

/**
 * Reads a JSON request body capped at 2 MiB (a poster data URL is the largest
 * legitimate payload) and returns an associative array. Invalid JSON is
 * treated as an empty object so callers fail with their own 400 message.
 *
 * @return array<string, mixed>
 */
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
 * Returns the configured shared gateway token, or '' when not configured.
 * Empty means legacy/local mode: only X-Auth-User is checked.
 */
function sz_origin_token(): string
{
    return (string)(sz_config()['origin_token'] ?? '');
}

/** Checks the shared origin token when one is configured; true if absent config. */
function sz_origin_token_ok(): bool
{
    $token = sz_origin_token();
    if ($token === '') {
        return true;
    }
    $got = (string)($_SERVER['HTTP_X_SHIZHEN_ORIGIN'] ?? '');
    return $got !== '' && hash_equals($token, $got);
}

/**
 * Extracts the proxy-injected identity.
 *
 * The backing host may be reachable directly, so when an origin token is
 * configured a valid X-Shizhen-Origin header is required in addition to
 * X-Auth-User. Returns null on any auth failure; callers decide 401 vs 403.
 *
 * @return ?string Sanitised username, or null.
 */
function sz_user(): ?string
{
    $user = sz_require_user_header();
    if ($user === null) {
        return null;
    }
    if (!sz_origin_token_ok()) {
        return null;
    }
    return $user;
}

/** Returns the raw X-Auth-User value if syntactically valid, else null. */
function sz_require_user_header(): ?string
{
    $user = trim((string)($_SERVER['HTTP_X_AUTH_USER'] ?? ''));
    if ($user === '' || strlen($user) > 128 || preg_match('/[\x00-\x1F\x7F]/', $user)) {
        return null;
    }
    return $user;
}

/**
 * API auth guard. Missing/malformed X-Auth-User is 401; a configured origin
 * token that is missing or wrong is 403 (the request did not come through the
 * trusted gateway).
 *
 * @return string Authenticated username.
 * @return never Sends a JSON error response when unauthorised.
 */
function sz_require_user(): string
{
    $user = sz_require_user_header();
    if ($user === null) {
        sz_fail('authentication required', 401);
    }
    if (!sz_origin_token_ok()) {
        sz_fail('invalid gateway token', 403);
    }
    return $user;
}

/**
 * Rejects cross-origin browser POSTs by comparing the Origin header with the
 * request Host. Absent Origin (curl, same-origin navigation) is allowed;
 * literal "null" origins and malformed values are rejected.
 */
function sz_check_origin(): void
{
    $origin = trim((string)($_SERVER['HTTP_ORIGIN'] ?? ''));
    if ($origin === '') {
        return;
    }
    if (strtolower($origin) === 'null') {
        sz_fail('cross-origin request rejected', 403);
    }
    $parts = parse_url($origin);
    if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
        sz_fail('cross-origin request rejected', 403);
    }
    $scheme = strtolower((string)$parts['scheme']);
    if ($scheme !== 'http' && $scheme !== 'https') {
        sz_fail('cross-origin request rejected', 403);
    }
    $originHost = strtolower((string)$parts['host']);
    $originPort = isset($parts['port']) ? (int)$parts['port'] : ($scheme === 'https' ? 443 : 80);

    $selfRaw = trim((string)($_SERVER['HTTP_HOST'] ?? ''));
    if ($selfRaw === '' || preg_match('#[/\s@\\\\]#', $selfRaw)) {
        sz_fail('cross-origin request rejected', 403);
    }
    $selfParts = parse_url('http://' . $selfRaw);
    $selfHost = strtolower((string)($selfParts['host'] ?? ''));
    $selfPort = isset($selfParts['port']) ? (int)$selfParts['port'] : null;
    // Without TLS termination info, accept either default port for the host
    // when the Host header carries no explicit port.
    $portOk = $selfPort === null
        ? ($originPort === 80 || $originPort === 443)
        : ($selfPort === $originPort || ($selfPort === 443 && $originPort === 80) || ($selfPort === 80 && $originPort === 443));
    if ($selfHost === '' || !hash_equals($selfHost, $originHost) || !$portOk) {
        sz_fail('cross-origin request rejected', 403);
    }
}

/**
 * Creates data directories and Apache deny rules. The data directory lives
 * under the site root on shared hosting, so a stray Apache request must not
 * be able to list or download SQLite/media files.
 */
function sz_ensure_dirs(): void
{
    foreach ([SZ_DATA, SZ_FILES, SZ_THUMBS, SZ_POSTERS, SZ_TMP] as $dir) {
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException('cannot create data directory');
        }
    }
    $htaccess = SZ_DATA . '/.htaccess';
    if (!is_file($htaccess)) {
        $rules = "Require all denied\nDeny from all\nOptions -Indexes\n";
        if (@file_put_contents($htaccess, $rules) === false) {
            error_log('shizhen: could not write data/.htaccess deny rules');
        }
    }
}

/**
 * Replaces invalid UTF-8 sequences so names can always be JSON-encoded and
 * truncated without corrupting a multibyte character.
 */
function sz_utf8_scrub(string $s): string
{
    if (preg_match('//u', $s)) {
        return $s;
    }
    if (function_exists('iconv')) {
        $fixed = @iconv('UTF-8', 'UTF-8//IGNORE', $s);
        if (is_string($fixed)) {
            $s = $fixed;
        }
    }
    return preg_match('//u', $s) ? $s : (preg_replace('/[^\x20-\x7E]/', '', $s) ?? '');
}

/** UTF-8 character length without requiring mbstring on the host. */
function sz_strlen(string $s): int
{
    if (function_exists('mb_strlen')) {
        return (int)mb_strlen($s, 'UTF-8');
    }
    $n = preg_match_all('/./us', $s);
    return $n === false ? strlen($s) : $n;
}

/** UTF-8 character-safe substring without requiring mbstring on the host. */
function sz_substr(string $s, int $start, ?int $length = null): string
{
    if (function_exists('mb_substr')) {
        return (string)mb_substr($s, $start, $length, 'UTF-8');
    }
    $chars = preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY);
    if (!is_array($chars)) {
        return substr($s, $start, $length === null ? null : $length);
    }
    $slice = array_slice($chars, $start, $length);
    return implode('', $slice);
}

/**
 * Sanitises an uploaded display filename: strips directory components,
 * control/bidi characters and angle brackets (defence in depth; the UI uses
 * textContent), trims whitespace and limits length while preserving the
 * extension. Returns '' when nothing usable remains.
 */
function sz_clean_name(string $name): string
{
    $name = sz_utf8_scrub($name);
    $name = str_replace('\\', '/', $name);
    $name = basename($name);
    $name = preg_replace('/[\x00-\x1F\x7F\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $name) ?? '';
    $name = str_replace(['<', '>'], '', $name);
    $name = trim($name);
    if ($name === '' || $name === '.' || $name === '..') {
        return '';
    }
    $max = 180;
    if (sz_strlen($name) > $max) {
        $ext = pathinfo($name, PATHINFO_EXTENSION);
        if ($ext !== '' && sz_strlen($ext) <= 16) {
            $stem = pathinfo($name, PATHINFO_FILENAME);
            $room = $max - sz_strlen($ext) - 1;
            $name = sz_substr($stem, 0, max(1, $room)) . '.' . $ext;
        } else {
            $name = sz_substr($name, 0, $max);
        }
    }
    return $name;
}

/**
 * Sanitises a free-form title (no path stripping, but same control-character
 * and angle-bracket rules) and caps it at $max UTF-8 characters.
 */
function sz_clean_title(string $title, int $max = 120): string
{
    $title = sz_utf8_scrub($title);
    $title = preg_replace('/[\x00-\x1F\x7F\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $title) ?? '';
    $title = str_replace(['<', '>'], '', $title);
    $title = trim($title);
    if (sz_strlen($title) > $max) {
        $title = sz_substr($title, 0, $max);
    }
    return $title;
}

/**
 * Random URL-safe public identifier. Uses random_int() over a no-vowel
 * alphabet (~46 symbols) so IDs are unpredictable and shareable.
 */
function sz_rand_id(int $len = 10): string
{
    $alphabet = '23456789bcdfghjkmnpqrstvwxzBCDFGHJKLMNPQRSTVWXZ';
    $max = strlen($alphabet) - 1;
    $out = '';
    for ($i = 0; $i < $len; $i++) {
        $out .= $alphabet[random_int(0, $max)];
    }
    return $out;
}

/** Hex random identifier (bytes of entropy), used for upload session IDs. */
function sz_rand_hex(int $bytes = 12): string
{
    return bin2hex(random_bytes($bytes));
}

/**
 * Parses a single HTTP Range header against a resource size.
 *
 * Supported forms: `bytes=start-end`, `bytes=start-`, `bytes=-suffix`.
 * Multi-range and malformed headers are treated as unsatisfiable (the caller
 * answers 416), matching the deliberately minimal media-serving contract.
 *
 * @param string $range Raw Range header value (empty means no range).
 * @param int    $size  Resource size in bytes.
 * @return array{status: string, start: int, end: int} status is
 *         none|partial|unsatisfiable; start/end are inclusive byte offsets.
 */
function sz_parse_range(string $range, int $size): array
{
    $range = trim($range);
    if ($range === '') {
        return ['status' => 'none', 'start' => 0, 'end' => $size > 0 ? $size - 1 : 0];
    }
    if ($size <= 0) {
        return ['status' => 'unsatisfiable', 'start' => 0, 'end' => 0];
    }
    if (!preg_match('/^bytes=(\d*)-(\d*)$/i', $range, $m) || ($m[1] === '' && $m[2] === '')) {
        return ['status' => 'unsatisfiable', 'start' => 0, 'end' => 0];
    }
    if ($m[1] === '') {
        $suffix = (int)$m[2];
        if ($suffix <= 0) {
            return ['status' => 'unsatisfiable', 'start' => 0, 'end' => 0];
        }
        $start = max(0, $size - $suffix);
        $end = $size - 1;
        return ['status' => 'partial', 'start' => $start, 'end' => $end];
    }
    $start = (int)$m[1];
    $end = $m[2] === '' ? $size - 1 : min((int)$m[2], $size - 1);
    if ($start >= $size || $start > $end) {
        return ['status' => 'unsatisfiable', 'start' => 0, 'end' => 0];
    }
    return ['status' => 'partial', 'start' => $start, 'end' => $end];
}

/**
 * Builds an RFC 6266 Content-Disposition value with an ASCII fallback and a
 * UTF-8 filename*. Strips path separators, quotes and CR/LF to prevent header
 * injection.
 */
function sz_content_disposition(string $filename, bool $inline): string
{
    $clean = preg_replace('/[\x00-\x1F\x7F"\\\\\/]+/u', '_', $filename) ?? 'download';
    $clean = trim($clean);
    if ($clean === '') {
        $clean = 'download';
    }
    $fallback = preg_replace('/[^\x20-\x7E]/', '_', $clean) ?? 'download';
    $fallback = str_replace(['"', '\\', '/'], '_', $fallback);
    if ($fallback === '' || trim($fallback, '_') === '') {
        $fallback = 'download';
    }
    $type = $inline ? 'inline' : 'attachment';
    return $type . '; filename="' . $fallback . '"; filename*=UTF-8\'\'' . rawurlencode($clean);
}

/**
 * Streams a file with single-range support, HEAD handling and immutable
 * cache headers. Exits after writing. 416 responses include Content-Range.
 *
 * @param string      $path         Absolute path under data/.
 * @param string      $mime         Canonical MIME type from the DB/helpers.
 * @param ?string     $downloadName Original filename for Content-Disposition; null omits filename.
 * @param bool        $inline       True for inline display, false for attachment.
 * @return never
 */
function sz_serve_file(string $path, string $mime, ?string $downloadName = null, bool $inline = true): never
{
    if (!is_file($path) || !is_readable($path)) {
        sz_send_not_found();
    }
    $fp = @fopen($path, 'rb');
    if ($fp === false) {
        sz_send_not_found();
    }
    $size = (int)filesize($path);
    $range = sz_parse_range((string)($_SERVER['HTTP_RANGE'] ?? ''), $size);

    if ($range['status'] === 'unsatisfiable') {
        fclose($fp);
        http_response_code(416);
        header('Content-Range: bytes */' . $size);
        header('Content-Length: 0');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        exit;
    }

    $partial = $range['status'] === 'partial';
    $start = $range['start'];
    $end = $range['end'];
    $length = $size > 0 ? $end - $start + 1 : 0;

    http_response_code($partial ? 206 : 200);
    header('Content-Type: ' . $mime);
    header('Accept-Ranges: bytes');
    header('Content-Length: ' . $length);
    // Public IDs are random and never overwritten, so long immutable caching
    // is safe; a deleted item simply yields 404 on the next uncached request.
    header('Cache-Control: public, max-age=31536000, immutable');
    header('X-Content-Type-Options: nosniff');
    if ($partial) {
        header("Content-Range: bytes $start-$end/$size");
    }
    if ($downloadName !== null) {
        header('Content-Disposition: ' . sz_content_disposition($downloadName, $inline));
    } else {
        header('Content-Disposition: inline');
    }

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') {
        fclose($fp);
        exit;
    }

    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    set_time_limit(0);
    if ($length > 0) {
        if (fseek($fp, $start) !== 0) {
            fclose($fp);
            exit;
        }
        $remaining = $length;
        while ($remaining > 0 && !feof($fp)) {
            if (connection_aborted()) {
                break;
            }
            $read = fread($fp, (int)min(65536, $remaining));
            if ($read === false || $read === '') {
                break;
            }
            echo $read;
            $remaining -= strlen($read);
            flush();
        }
    }
    fclose($fp);
    exit;
}

/** Sends a small security-hardened 404 for media/item lookups. */
function sz_send_not_found(): never
{
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo 'not found';
    exit;
}

/** Maps canonical/tolerated extensions to MIME types. */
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

/**
 * Recursive directory size in bytes. Returns 0 when the directory is absent;
 * unreadable entries are skipped rather than failing the stats request.
 */
function sz_dir_size(string $dir): int
{
    if (!is_dir($dir)) {
        return 0;
    }
    $total = 0;
    try {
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
    } catch (UnexpectedValueException $e) {
        error_log('shizhen: cannot scan ' . $dir . ': ' . $e->getMessage());
    }
    return $total;
}
