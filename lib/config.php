<?php
/**
 * Shizhen (拾帧) configuration and tunable limits.
 *
 * This file holds deployment-independent defaults; local secrets live in
 * config.local.php or environment variables and are safe to omit from git.
 * The SHIZHEN_* environment overrides exist for test harnesses and container
 * deployments; invalid values silently fall back to the defaults below so a
 * typo cannot disable quota or size checks.
 */
declare(strict_types=1);

if (!defined('SHIZHEN')) {
    http_response_code(404);
    exit;
}

/**
 * Reads a bounded integer from the environment.
 *
 * @param string $name    Environment variable name.
 * @param int    $default Value used when the variable is missing or invalid.
 * @param int    $min     Inclusive lower bound (values below are clamped).
 * @param int    $max     Inclusive upper bound (values above are clamped).
 * @return int Parsed and clamped value.
 */
function sz_env_int(string $name, int $default, int $min, int $max): int
{
    $raw = getenv($name);
    if (!is_string($raw) || !preg_match('/^\d+$/', trim($raw))) {
        return $default;
    }
    $value = (int)trim($raw);
    if ($value < $min) {
        return $min;
    }
    return $value > $max ? $max : $value;
}

/** Absolute repository root (parent of lib/). */
define('SZ_ROOT', dirname(__DIR__));

// Tests and local dev can point the writable state at a throwaway directory.
$dataDir = getenv('SHIZHEN_DATA_DIR');
define('SZ_DATA', is_string($dataDir) && $dataDir !== '' ? rtrim($dataDir, '/') : SZ_ROOT . '/data');
define('SZ_FILES', SZ_DATA . '/files');
define('SZ_THUMBS', SZ_DATA . '/thumbs');
define('SZ_POSTERS', SZ_DATA . '/posters');
define('SZ_TMP', SZ_DATA . '/tmp');
define('SZ_DB', SZ_DATA . '/host.sqlite');

/** Per-file ceiling in bytes. Chunked uploads make this independent of php post_max_size. */
define('SZ_MAX_UPLOAD', sz_env_int('SHIZHEN_MAX_UPLOAD', 300 * 1024 * 1024, 1024, 2 * 1024 * 1024 * 1024));
/** Soft quota in bytes for originals + derivatives (headroom under a 1 GB plan). */
define('SZ_QUOTA', sz_env_int('SHIZHEN_QUOTA', 950 * 1024 * 1024, 4096, 100 * 1024 * 1024 * 1024));
/** Chunk size in bytes. Kept well below the host's post_max_size (default 4 MiB). */
define('SZ_CHUNK', sz_env_int('SHIZHEN_CHUNK_BYTES', 4 * 1024 * 1024, 1024, 16 * 1024 * 1024));
/** Public gallery page size cap. */
define('SZ_PAGE_MAX', 200);
/** Default page size when /api/public/list omits limit. */
define('SZ_PAGE_DEFAULT', 48);
/** Longest edge of generated image thumbnails in pixels. */
define('SZ_THUMB_MAX', 960);
/** Largest accepted client-generated video poster data URL in bytes. */
define('SZ_POSTER_MAX_BYTES', 1200 * 1024);
/** Reject decompression-bomb images above this pixel count (60 MP ≈ 240 MB RGBA). */
define('SZ_MAX_PIXELS', sz_env_int('SHIZHEN_MAX_PIXELS', 60000000, 1, 100000000));
/** Abandoned chunked uploads older than this (seconds) are reaped. */
define('SZ_TMP_TTL', sz_env_int('SHIZHEN_TMP_TTL', 86400, 60, 30 * 86400));
/** Maximum concurrent in-flight upload sessions per deployment. */
define('SZ_MAX_PENDING', 16);

/**
 * Returns local config merged over defaults.
 *
 * config.local.php may return an array, e.g. ['origin_token' => '…'].
 * SHIZHEN_ORIGIN_TOKEN wins over the file so containers/CI can inject it.
 * The result is cached for the lifetime of the request.
 *
 * @return array{origin_token: string, title: string}
 */
function sz_config(): array
{
    static $cfg = null;
    if (is_array($cfg)) {
        return $cfg;
    }
    $cfg = [
        'origin_token' => '',
        'title' => '拾帧',
    ];
    $local = __DIR__ . '/config.local.php';
    if (is_file($local)) {
        $loaded = require $local;
        if (is_array($loaded)) {
            $cfg = array_merge($cfg, $loaded);
        }
    }
    $env = getenv('SHIZHEN_ORIGIN_TOKEN');
    if (is_string($env) && $env !== '') {
        $cfg['origin_token'] = $env;
    }
    $cfg['origin_token'] = (string)$cfg['origin_token'];
    return $cfg;
}
