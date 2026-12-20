<?php
/**
 * Shizhen (拾帧) front controller and view renderer.
 *
 * nginx rewrites every non-file request to index.php; routing uses the
 * decoded REQUEST_URI path. API paths hand off to lib/api.php, media paths to
 * sz_serve_item(), auth routes to lib/oidc.php + lib/auth.php, and protected
 * HTML pages render views inside the shared chrome after a session/header
 * guard. Internal exceptions are logged server-side and returned generic.
 */
declare(strict_types=1);

if (!defined('SHIZHEN')) {
    http_response_code(404);
    exit;
}

require __DIR__ . '/config.php';
require __DIR__ . '/http.php';
require __DIR__ . '/db.php';
require __DIR__ . '/auth.php';
require __DIR__ . '/oidc.php';
require __DIR__ . '/media.php';
require __DIR__ . '/serve.php';
require __DIR__ . '/api.php';

date_default_timezone_set('Asia/Shanghai');

set_exception_handler(function (Throwable $e): void {
    error_log('shizhen unhandled: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    if (!headers_sent()) {
        http_response_code(500);
        sz_security_headers();
    }
    $rawPath = (string)($_SERVER['REQUEST_URI'] ?? '/');
    $path = parse_url($rawPath, PHP_URL_PATH);
    $isApi = is_string($path) && (str_starts_with($path, '/api/') || $path === '/api');
    if (!headers_sent()) {
        header('Cache-Control: no-store');
    }
    if ($isApi) {
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode(['ok' => false, 'error' => 'internal error'], JSON_UNESCAPED_UNICODE);
    } else {
        if (!headers_sent()) {
            header('Content-Type: text/plain; charset=utf-8');
        }
        echo '500 · 服务器出了点问题，请稍后再试';
    }
});

/**
 * Renders an HTML view with header/footer chrome and exits.
 *
 * @param string $view  View basename under lib/views/ (validated).
 * @param array  $vars  pageTitle, active, user, scripts, bodyClass, status.
 * @return never
 */
function sz_render(string $view, array $vars = []): never
{
    if (!preg_match('/^[a-z]+$/', $view) || !is_file(__DIR__ . '/views/' . $view . '.php')) {
        throw new RuntimeException('unknown view');
    }
    $pageTitle = (string)($vars['pageTitle'] ?? '拾帧');
    $active = (string)($vars['active'] ?? '');
    $user = $vars['user'] ?? null;
    $scripts = is_array($vars['scripts'] ?? null) ? $vars['scripts'] : [];
    $bodyClass = (string)($vars['bodyClass'] ?? '');
    $status = (int)($vars['status'] ?? 0);
    if ($status >= 400 && $status < 600) {
        http_response_code($status);
    }
    extract(array_diff_key($vars, array_flip(['pageTitle', 'active', 'user', 'scripts', 'bodyClass', 'status'])), EXTR_SKIP);
    sz_security_headers();
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    require __DIR__ . '/views/header.php';
    require __DIR__ . '/views/' . $view . '.php';
    require __DIR__ . '/views/footer.php';
    exit;
}

/** Returns a cache-busted root-relative asset URL. */
function sz_asset(string $path): string
{
    if (!preg_match('/^[A-Za-z0-9._-]+$/', $path)) {
        return '/assets/';
    }
    $file = SZ_ROOT . '/assets/' . $path;
    $ver = is_file($file) ? (string)filemtime($file) : '0';
    return '/assets/' . $path . '?v=' . $ver;
}

/** Routes a request to API, auth, media, or one of the two HTML pages. */
function sz_dispatch(): void
{
    $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    $uri = (string)($_SERVER['REQUEST_URI'] ?? '/');
    $path = parse_url($uri, PHP_URL_PATH);
    $path = is_string($path) ? rawurldecode($path) : '/';
    if ($path === '' || str_contains($path, "\0")) {
        $path = $path === '' ? '/' : '/__invalid__';
    }

    if ($path === '/api' || str_starts_with($path, '/api/')) {
        sz_api_dispatch($method, $path);
    }

    if ($method !== 'GET' && $method !== 'HEAD') {
        http_response_code(405);
        header('Allow: GET, HEAD');
        sz_security_headers();
        header('Content-Type: text/plain; charset=utf-8');
        echo '405 · method not allowed';
        exit;
    }

    // Auth routes are publicly reachable (no session required); each handler
    // is responsible for its own state/redirect semantics.
    if ($path === '/login') {
        sz_handle_login();
    }
    if ($path === '/oidc/callback') {
        sz_handle_oidc_callback();
    }
    if ($path === '/logout') {
        sz_handle_logout();
    }

    if ($path === '/favicon.ico') {
        header('Location: /assets/favicon.svg', true, 301);
        exit;
    }

    if (preg_match('#^/i/([A-Za-z0-9]{6,32})(?:\.([A-Za-z0-9]{1,6}))?$#', $path, $m)) {
        sz_serve_item($m[1], $m[2] ?? null, 'raw');
    }
    if (preg_match('#^/t/([A-Za-z0-9]{6,32})(?:\.([A-Za-z0-9]{1,6}))?$#', $path, $m)) {
        sz_serve_item($m[1], $m[2] ?? null, 'thumb');
    }

    // Both `/` and `/upload` render the upload page; unauthenticated visitors
    // are sent to /login?next=<relative path> instead of a public listing or
    // 403 page. /admin uses the same guard.
    if ($path === '/' || $path === '/upload') {
        $query = (string)($_SERVER['QUERY_STRING'] ?? '');
        $identity = sz_require_page_user($path . ($query !== '' ? '?' . $query : ''));
        sz_render('upload', [
            'pageTitle' => '上传 · 拾帧',
            'active'    => 'upload',
            'user'      => $identity['display'],
            'scripts'   => ['upload.js'],
            'bodyClass' => 'page-upload',
        ]);
    }
    if ($path === '/admin') {
        $query = (string)($_SERVER['QUERY_STRING'] ?? '');
        $identity = sz_require_page_user($path . ($query !== '' ? '?' . $query : ''));
        sz_render('admin', [
            'pageTitle' => '管理 · 拾帧',
            'active'    => 'admin',
            'user'      => $identity['display'],
            'scripts'   => ['admin.js'],
            'bodyClass' => 'page-admin',
        ]);
    }

    sz_render('notfound', ['pageTitle' => '404 · 拾帧', 'active' => '', 'scripts' => [], 'status' => 404]);
}
