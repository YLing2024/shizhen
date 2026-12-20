<?php
/**
 * Router for PHP's built-in server (local dev + integration tests).
 *
 * Mimics the production nginx rules: existing static files under the site
 * root are served directly, while /lib/ and /data/ are never exposed and all
 * other paths are handled by index.php (the front controller).
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$uriPath = parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$path = is_string($uriPath) ? rawurldecode($uriPath) : '/';
$blocked = $path === '/lib' || str_starts_with($path, '/lib/')
    || $path === '/data' || str_starts_with($path, '/data/')
    || str_contains($path, "\0")
    || preg_match('#(^|/)\.\.?(/|$)#', $path);
if (!$blocked && $path !== '/' && !str_ends_with($path, '/')) {
    $file = $root . $path;
    if (is_file($file)) {
        return false;
    }
}
require $root . '/index.php';
