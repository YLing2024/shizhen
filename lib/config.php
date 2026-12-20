<?php
/**
 * Shizhen (拾帧) configuration.
 *
 * Everything here is deployment-independent. Local secrets (if any) live in
 * config.local.php or environment variables; this file is safe to commit.
 */
declare(strict_types=1);

if (!defined('SHIZHEN')) {
    http_response_code(404);
    exit;
}

const SZ_ROOT    = __DIR__ . '/..';
const SZ_DATA    = SZ_ROOT . '/data';
const SZ_FILES   = SZ_DATA . '/files';
const SZ_THUMBS  = SZ_DATA . '/thumbs';
const SZ_POSTERS = SZ_DATA . '/posters';
const SZ_TMP     = SZ_DATA . '/tmp';
const SZ_DB      = SZ_DATA . '/host.sqlite';

/** Per-file ceiling. Chunked uploads make this independent of php post_max_size. */
const SZ_MAX_UPLOAD = 300 * 1024 * 1024;
/** Soft quota for originals + derivatives (leaves headroom under a 1 GB hosting plan). */
const SZ_QUOTA = 950 * 1024 * 1024;
/** Chunk size for uploads. Must stay below the host's post_max_size. */
const SZ_CHUNK = 4 * 1024 * 1024;
/** Public page size for the gallery API. */
const SZ_PAGE_MAX = 200;
/** Longest edge of generated image thumbnails. */
const SZ_THUMB_MAX = 960;
/** Longest edge of video posters (client sends them, server clamps merely by size). */
const SZ_POSTER_MAX_BYTES = 1200 * 1024;
/** Reject decompression-bomb images above this pixel count. */
const SZ_MAX_PIXELS = 60000000;
/** Abandoned chunked uploads older than this are reaped. */
const SZ_TMP_TTL = 86400;

/**
 * Returns local config merged over defaults.
 * config.local.php may return an array, e.g. ['origin_token' => '…'].
 * SHIZHEN_ORIGIN_TOKEN env wins so containers/CI can inject it.
 */
function sz_config(): array
{
    static $cfg = null;
    if ($cfg !== null) {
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
    return $cfg;
}
