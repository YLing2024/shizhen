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
/** Item listing page size cap. */
define('SZ_PAGE_MAX', 200);
/** Default page size when /api/items omits limit. */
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
/** OIDC id_token clock skew tolerance in seconds (modest host clock drift). */
define('SZ_OIDC_CLOCK_SKEW', 60);
/** Default local session lifetime in seconds (7 days, the deployment minimum). */
define('SZ_SESSION_TTL_DEFAULT', 7 * 86400);
/** Upper bound for local session lifetime overrides (10 years). */
define('SZ_SESSION_TTL_MAX', 10 * 365 * 86400);
/** Default JWKS cache lifetime in seconds (key rotation is picked up by TTL or kid miss). */
define('SZ_OIDC_JWKS_TTL_DEFAULT', 3600);
/** Maximum age of an in-flight OIDC authorization request (state lifetime). */
define('SZ_OIDC_FLOW_TTL', 600);

/**
 * Parses a boolean-ish configuration value.
 *
 * Returns true/false for explicit on/off spellings and null for "auto"
 * (used by session_cookie_secure to follow the request scheme). Invalid
 * values fall back to null so a typo never silently weakens/forces cookies.
 *
 * @param mixed $value Raw local-config or environment value.
 * @return ?bool Explicit boolean, or null for auto.
 */
function sz_parse_bool_auto(mixed $value): ?bool
{
    if (is_bool($value)) {
        return $value;
    }
    if (is_int($value)) {
        return $value === 1 ? true : ($value === 0 ? false : null);
    }
    if (!is_string($value)) {
        return null;
    }
    $v = strtolower(trim($value));
    if (in_array($v, ['1', 'true', 'on', 'yes'], true)) {
        return true;
    }
    if (in_array($v, ['0', 'false', 'off', 'no'], true)) {
        return false;
    }
    return null;
}

/**
 * Returns local config merged over defaults and environment overrides.
 *
 * config.local.php may return an array with origin_token, auth_mode, oidc
 * settings and session options. SHIZHEN_* environment variables win over
 * the file so test harnesses and deployments can inject settings; invalid
 * values fall back to safe defaults (auth_mode defaults to oidc). The result
 * is cached for the lifetime of the request.
 *
 * @return array<string, mixed> Normalised config array.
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
        'auth_mode' => 'oidc',
        'logout_url' => '',
        'session_cookie' => 'sz_session',
        'session_ttl' => SZ_SESSION_TTL_DEFAULT,
        'session_cookie_secure' => null,
        'oidc' => [
            'issuer' => '',
            'client_id' => '',
            'client_secret' => '',
            'redirect_uri' => '',
            'post_logout_redirect_uri' => '',
            'allowed_subjects' => [],
            'scopes' => 'openid profile',
            'jwks_ttl' => SZ_OIDC_JWKS_TTL_DEFAULT,
        ],
    ];
    $local = __DIR__ . '/config.local.php';
    if (is_file($local)) {
        $loaded = require $local;
        if (is_array($loaded)) {
            $localOidc = $loaded['oidc'] ?? null;
            unset($loaded['oidc']);
            $cfg = array_merge($cfg, $loaded);
            if (is_array($localOidc)) {
                $cfg['oidc'] = array_merge($cfg['oidc'], $localOidc);
            }
        }
    }

    // Normalise file-provided values before environment overrides.
    $mode = is_string($cfg['auth_mode']) ? strtolower(trim($cfg['auth_mode'])) : 'oidc';
    $cfg['auth_mode'] = in_array($mode, ['oidc', 'gateway'], true) ? $mode : 'oidc';
    $cookie = is_string($cfg['session_cookie']) ? trim($cfg['session_cookie']) : '';
    $cfg['session_cookie'] = preg_match('/^[A-Za-z0-9_-]{1,64}$/', $cookie) ? $cookie : 'sz_session';
    $ttl = $cfg['session_ttl'];
    $cfg['session_ttl'] = is_int($ttl) || (is_string($ttl) && ctype_digit($ttl))
        ? max(1, min(SZ_SESSION_TTL_MAX, (int)$ttl))
        : SZ_SESSION_TTL_DEFAULT;
    $cfg['session_cookie_secure'] = sz_parse_bool_auto($cfg['session_cookie_secure']);
    $cfg['logout_url'] = is_string($cfg['logout_url']) ? trim($cfg['logout_url']) : '';

    $env = getenv('SHIZHEN_ORIGIN_TOKEN');
    if (is_string($env) && $env !== '') {
        $cfg['origin_token'] = $env;
    }
    $env = getenv('SHIZHEN_AUTH_MODE');
    if (is_string($env)) {
        $mode = strtolower(trim($env));
        if (in_array($mode, ['oidc', 'gateway'], true)) {
            $cfg['auth_mode'] = $mode;
        }
    }
    $cfg['session_ttl'] = sz_env_int('SHIZHEN_SESSION_TTL', (int)$cfg['session_ttl'], 1, SZ_SESSION_TTL_MAX);
    $env = getenv('SHIZHEN_SESSION_COOKIE');
    if (is_string($env) && preg_match('/^[A-Za-z0-9_-]{1,64}$/', trim($env))) {
        $cfg['session_cookie'] = trim($env);
    }
    $env = getenv('SHIZHEN_SESSION_COOKIE_SECURE');
    if (is_string($env) && trim($env) !== '') {
        $parsed = sz_parse_bool_auto($env);
        if ($parsed !== null) {
            $cfg['session_cookie_secure'] = $parsed;
        }
    }
    $oidcEnvMap = [
        'SHIZHEN_OIDC_ISSUER' => 'issuer',
        'SHIZHEN_OIDC_CLIENT_ID' => 'client_id',
        'SHIZHEN_OIDC_CLIENT_SECRET' => 'client_secret',
        'SHIZHEN_OIDC_REDIRECT_URI' => 'redirect_uri',
        'SHIZHEN_OIDC_POST_LOGOUT_REDIRECT_URI' => 'post_logout_redirect_uri',
    ];
    foreach ($oidcEnvMap as $name => $key) {
        $env = getenv($name);
        if (is_string($env) && $env !== '') {
            $cfg['oidc'][$key] = $env;
        }
    }
    $allowedEnv = getenv('SHIZHEN_OIDC_ALLOWED_SUBJECTS');
    if (is_string($allowedEnv)) {
        $list = [];
        foreach (explode(',', $allowedEnv) as $subject) {
            $subject = trim($subject);
            if ($subject !== '') {
                $list[] = $subject;
            }
        }
        $cfg['oidc']['allowed_subjects'] = array_values(array_unique($list));
    }
    $rawAllowed = $cfg['oidc']['allowed_subjects'] ?? [];
    if (is_string($rawAllowed)) {
        $rawAllowed = explode(',', $rawAllowed);
    }
    if (!is_array($rawAllowed)) {
        $rawAllowed = [];
    }
    $allowed = [];
    foreach ($rawAllowed as $subject) {
        if (is_string($subject) || is_int($subject)) {
            $subject = trim((string)$subject);
            if ($subject !== '') {
                $allowed[] = $subject;
            }
        }
    }
    $cfg['oidc']['allowed_subjects'] = array_values(array_unique($allowed));
    $cfg['oidc']['issuer'] = trim((string)($cfg['oidc']['issuer'] ?? ''));
    $cfg['oidc']['client_id'] = trim((string)($cfg['oidc']['client_id'] ?? ''));
    $cfg['oidc']['client_secret'] = (string)($cfg['oidc']['client_secret'] ?? '');
    $cfg['oidc']['redirect_uri'] = trim((string)($cfg['oidc']['redirect_uri'] ?? ''));
    $cfg['oidc']['post_logout_redirect_uri'] = trim((string)($cfg['oidc']['post_logout_redirect_uri'] ?? ''));
    $scopes = trim((string)($cfg['oidc']['scopes'] ?? ''));
    $cfg['oidc']['scopes'] = $scopes !== '' ? $scopes : 'openid profile';
    $jwksTtl = $cfg['oidc']['jwks_ttl'] ?? SZ_OIDC_JWKS_TTL_DEFAULT;
    $cfg['oidc']['jwks_ttl'] = (is_int($jwksTtl) || (is_string($jwksTtl) && ctype_digit($jwksTtl)))
        ? max(1, (int)$jwksTtl)
        : SZ_OIDC_JWKS_TTL_DEFAULT;
    $cfg['origin_token'] = (string)$cfg['origin_token'];
    $cfg['title'] = (string)$cfg['title'];
    return $cfg;
}
