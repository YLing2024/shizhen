<?php
/**
 * Shizhen (拾帧) front controller. Every non-file request is rewritten here
 * by nginx (`try_files … /index.php?$query_string`); routing uses REQUEST_URI.
 */
declare(strict_types=1);

if (!defined('SHIZHEN')) {
    http_response_code(404);
    exit;
}

require __DIR__ . '/config.php';
require __DIR__ . '/http.php';
require __DIR__ . '/db.php';
require __DIR__ . '/media.php';
require __DIR__ . '/api.php';

date_default_timezone_set('Asia/Shanghai');

set_exception_handler(function (Throwable $e): void {
    error_log('shizhen unhandled: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    $isApi = str_starts_with((string)($_SERVER['REQUEST_URI'] ?? ''), '/api/');
    http_response_code(500);
    if ($isApi) {
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode(['ok' => false, 'error' => 'internal error'], JSON_UNESCAPED_UNICODE);
    } else {
        if (!headers_sent()) {
            header('Content-Type: text/plain; charset=utf-8');
        }
        echo '500 · something went wrong';
    }
});

/** Renders a view with the shared chrome. */
function sz_render(string $view, array $vars = []): never
{
    $pageTitle = $vars['pageTitle'] ?? '拾帧';
    $active = $vars['active'] ?? '';
    $user = $vars['user'] ?? null;
    $scripts = $vars['scripts'] ?? [];
    $bodyClass = $vars['bodyClass'] ?? '';
    extract($vars, EXTR_SKIP);
    sz_security_headers();
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    require __DIR__ . '/views/header.php';
    require __DIR__ . '/views/' . $view . '.php';
    require __DIR__ . '/views/footer.php';
    exit;
}

function sz_asset(string $path): string
{
    $file = SZ_ROOT . '/assets/' . $path;
    $ver = is_file($file) ? (string)filemtime($file) : '0';
    return '/assets/' . $path . '?v=' . $ver;
}

function sz_dispatch(): void
{
    $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    $uri = (string)($_SERVER['REQUEST_URI'] ?? '/');
    $path = parse_url($uri, PHP_URL_PATH);
    $path = is_string($path) ? rawurldecode($path) : '/';
    if ($path === '') {
        $path = '/';
    }

    if (str_starts_with($path, '/api/')) {
        sz_api_dispatch($method, $path);
    }

    if ($method !== 'GET' && $method !== 'HEAD') {
        http_response_code(405);
        header('Allow: GET, HEAD');
        exit;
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

    if ($path === '/' || $path === '') {
        sz_render('gallery', [
            'pageTitle' => '拾帧',
            'active'    => 'gallery',
            'scripts'   => ['gallery.js'],
            'bodyClass' => 'page-gallery',
        ]);
    }
    if ($path === '/upload') {
        $user = sz_user();
        if ($user === null) {
            sz_render('forbidden', ['pageTitle' => '需要登录 · 拾帧', 'active' => '', 'scripts' => []]);
        }
        sz_render('upload', [
            'pageTitle' => '上传 · 拾帧',
            'active'    => 'upload',
            'user'      => $user,
            'scripts'   => ['upload.js'],
            'bodyClass' => 'page-upload',
        ]);
    }
    if ($path === '/admin') {
        $user = sz_user();
        if ($user === null) {
            sz_render('forbidden', ['pageTitle' => '需要登录 · 拾帧', 'active' => '', 'scripts' => []]);
        }
        sz_render('admin', [
            'pageTitle' => '管理 · 拾帧',
            'active'    => 'admin',
            'user'      => $user,
            'scripts'   => ['admin.js'],
            'bodyClass' => 'page-admin',
        ]);
    }

    http_response_code(404);
    sz_render('notfound', ['pageTitle' => '404 · 拾帧', 'active' => '', 'scripts' => []]);
}
