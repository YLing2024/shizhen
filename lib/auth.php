<?php
/**
 * Authentication modes, local session storage and request guards.
 *
 * Two auth modes share one identity resolver:
 *  - oidc (default): local session cookie first, then optional gateway headers
 *    when origin_token is configured;
 *  - gateway: only header identity, never reads or writes local sessions.
 *
 * Invariants: plaintext session tokens only exist in the cookie; SQLite
 * stores SHA-256 hex digests. Bare X-Auth-User headers are never trusted when
 * origin_token is empty. All timestamps are Unix seconds (UTC).
 */
declare(strict_types=1);

if (!defined('SHIZHEN')) {
    http_response_code(404);
    exit;
}

/**
 * Returns the active auth mode from config ('oidc' or 'gateway').
 * Values are normalised by sz_config(); anything unexpected falls back to oidc.
 */
function sz_auth_mode(): string
{
    return sz_config()['auth_mode'] === 'gateway' ? 'gateway' : 'oidc';
}

/**
 * Returns normalised OIDC settings.
 *
 * allowed_subjects is a list of non-empty subject strings (empty means any
 * authenticated subject); scopes default to "openid profile"; jwks_ttl is in
 * seconds and at least 1.
 *
 * @return array{issuer:string,client_id:string,client_secret:string,redirect_uri:string,post_logout_redirect_uri:string,allowed_subjects:list<string>,scopes:string,jwks_ttl:int}
 */
function sz_oidc_config(): array
{
    $oidc = sz_config()['oidc'] ?? [];
    $allowed = $oidc['allowed_subjects'] ?? [];
    if (!is_array($allowed)) {
        $allowed = [];
    }
    $list = [];
    foreach ($allowed as $subject) {
        if (is_string($subject) && $subject !== '') {
            $list[] = $subject;
        }
    }
    return [
        'issuer' => (string)($oidc['issuer'] ?? ''),
        'client_id' => (string)($oidc['client_id'] ?? ''),
        'client_secret' => (string)($oidc['client_secret'] ?? ''),
        'redirect_uri' => (string)($oidc['redirect_uri'] ?? ''),
        'post_logout_redirect_uri' => (string)($oidc['post_logout_redirect_uri'] ?? ''),
        'allowed_subjects' => array_values(array_unique($list)),
        'scopes' => (string)($oidc['scopes'] ?? 'openid profile'),
        'jwks_ttl' => max(1, (int)($oidc['jwks_ttl'] ?? SZ_OIDC_JWKS_TTL_DEFAULT)),
    ];
}

/**
 * Returns the header logout URL for the active mode.
 *
 * OIDC mode uses the local /logout route. Gateway mode keeps the legacy
 * /_auth/logout unless an explicit local logout_url override is configured.
 */
function sz_logout_url(): string
{
    $cfg = sz_config();
    $custom = trim((string)($cfg['logout_url'] ?? ''));
    if ($custom !== '' && $custom[0] === '/' && !preg_match('/[\x00-\x1F\x7F\s]/', $custom)) {
        return $custom;
    }
    return sz_auth_mode() === 'gateway' ? '/_auth/logout' : '/logout';
}

/**
 * Sanitises a post-login `next` target to a same-site relative path.
 *
 * Rejects absolute URLs, scheme-relative `//host`, backslashes (raw or
 * percent-encoded), control characters, and auth routes that would loop.
 * Invalid or non-string input yields $default; the return value is always
 * safe to place in Location as a root-relative path.
 *
 * @param mixed  $next    Raw query value (may be an array from PHP parsing).
 * @param string $default Fallback relative path.
 * @return string Safe root-relative path (optionally with query string).
 */
function sz_safe_next(mixed $next, string $default = '/'): string
{
    if (!is_string($next)) {
        return $default;
    }
    $next = trim($next);
    if ($next === '' || strlen($next) > 512 || $next[0] !== '/' || str_starts_with($next, '//')) {
        return $default;
    }
    if (preg_match('/[\x00-\x1F\x7F\\\\]/', $next)) {
        return $default;
    }
    $parts = parse_url($next);
    if (!is_array($parts)
        || isset($parts['scheme']) || isset($parts['host']) || isset($parts['port'])
        || isset($parts['user']) || isset($parts['pass'])
    ) {
        return $default;
    }
    $path = (string)($parts['path'] ?? '');
    if ($path === '' || $path[0] !== '/' || $path === '/login' || $path === '/logout' || $path === '/oidc/callback') {
        return $default;
    }
    // Decode repeatedly so double-encoded slashes/backslashes cannot smuggle
    // a scheme-relative or backslash-normalised target past the checks above.
    $decoded = $path;
    for ($i = 0; $i < 3; $i++) {
        $again = rawurldecode($decoded);
        if ($again === $decoded) {
            break;
        }
        $decoded = $again;
    }
    if (str_starts_with($decoded, '//') || str_contains($decoded, '\\')
        || preg_match('/[\x00-\x1F\x7F]/', $decoded)
    ) {
        return $default;
    }
    return $next;
}

/** Returns the configured session cookie name (default sz_session). */
function sz_session_cookie_name(): string
{
    $name = (string)(sz_config()['session_cookie'] ?? 'sz_session');
    return preg_match('/^[A-Za-z0-9_-]{1,64}$/', $name) ? $name : 'sz_session';
}

/** Returns the configured local session TTL in seconds (default 7 days). */
function sz_session_ttl(): int
{
    $ttl = (int)(sz_config()['session_ttl'] ?? SZ_SESSION_TTL_DEFAULT);
    return max(1, min(SZ_SESSION_TTL_MAX, $ttl));
}

/**
 * Returns true when the current request reached PHP over HTTPS.
 * Checks the standard HTTPS/SERVER_PORT/REQUEST_SCHEME server variables;
 * deployments behind a TLS-terminating proxy should pass HTTPS/REQUEST_SCHEME
 * to fastcgi or force session_cookie_secure explicitly.
 */
function sz_request_is_https(): bool
{
    $https = $_SERVER['HTTPS'] ?? '';
    if (is_string($https) && $https !== '' && strtolower($https) !== 'off' && $https !== '0') {
        return true;
    }
    if ((string)($_SERVER['SERVER_PORT'] ?? '') === '443') {
        return true;
    }
    return strtolower((string)($_SERVER['REQUEST_SCHEME'] ?? '')) === 'https';
}

/**
 * Returns whether the session cookie should carry the Secure attribute.
 *
 * Uses the explicit session_cookie_secure config override when set (true or
 * false) and otherwise follows the request scheme so production HTTPS is
 * secure while local HTTP development/tests can still store the cookie.
 */
function sz_session_cookie_secure(): bool
{
    $override = sz_config()['session_cookie_secure'] ?? null;
    if (is_bool($override)) {
        return $override;
    }
    return sz_request_is_https();
}

/**
 * Hashes a session bearer token for storage/lookup.
 * SHA-256 hex is sufficient here because tokens carry 256 bits of entropy;
 * plaintext tokens must never be persisted or logged.
 */
function sz_session_token_hash(string $token): string
{
    return hash('sha256', $token);
}

/**
 * Creates a local session row and returns the plaintext bearer token.
 *
 * Deletes expired rows first (login-time cleanup) as required by the session
 * retention policy. Throws PDOException when SQLite fails; callers surface a
 * generic server error. Token is 32 random bytes rendered as 64 hex chars.
 *
 * @param string   $user    Stored identifier (already length/sanity checked).
 * @param string   $display Display label stored with the session.
 * @param ?int     $now     Unix seconds override for deterministic tests.
 * @param ?int     $ttl     Lifetime seconds override; defaults to config TTL.
 * @return string Plaintext token to place in the HttpOnly cookie.
 */
function sz_session_create(string $user, string $display, ?int $now = null, ?int $ttl = null): string
{
    $now ??= time();
    $ttl = $ttl === null ? sz_session_ttl() : max(1, min(SZ_SESSION_TTL_MAX, $ttl));
    $token = bin2hex(random_bytes(32));
    $hash = sz_session_token_hash($token);
    $pdo = sz_db();
    $pdo->prepare('DELETE FROM sessions WHERE expires_at <= ?')->execute([$now]);
    $st = $pdo->prepare('INSERT INTO sessions (token_hash, user, display, created_at, expires_at) VALUES (?, ?, ?, ?, ?)');
    $st->execute([$hash, $user, $display, $now, $now + $ttl]);
    return $token;
}

/**
 * Looks up a local session by plaintext token.
 *
 * Returns null for malformed tokens, unknown hashes, or expired rows; an
 * expired row is deleted opportunistically. Never returns the token itself.
 *
 * @param string $token Plaintext cookie token.
 * @param ?int   $now   Unix seconds override for deterministic tests.
 * @return ?array{user:string,display:string,token_hash:string}
 */
function sz_session_lookup(string $token, ?int $now = null): ?array
{
    if (preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
        return null;
    }
    $now ??= time();
    $hash = sz_session_token_hash($token);
    $st = sz_db()->prepare('SELECT user, display, expires_at FROM sessions WHERE token_hash = ?');
    $st->execute([$hash]);
    $row = $st->fetch();
    if (!is_array($row)) {
        return null;
    }
    if ((int)$row['expires_at'] <= $now) {
        sz_session_revoke($token);
        return null;
    }
    return [
        'user' => (string)$row['user'],
        'display' => (string)$row['display'],
        'token_hash' => $hash,
    ];
}

/**
 * Deletes one local session row by plaintext token (logout/expiry).
 * Malformed tokens are a no-op; SQLite errors propagate to the caller.
 */
function sz_session_revoke(string $token): void
{
    if (preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
        return;
    }
    sz_db()->prepare('DELETE FROM sessions WHERE token_hash = ?')->execute([sz_session_token_hash($token)]);
}

/** Reads and validates the session token from the request cookie, or null. */
function sz_session_cookie_token(): ?string
{
    $value = $_COOKIE[sz_session_cookie_name()] ?? null;
    if (!is_string($value) || preg_match('/^[a-f0-9]{64}$/', $value) !== 1) {
        return null;
    }
    return $value;
}

/**
 * Sends the local session cookie (HttpOnly, SameSite=Lax, Path=/, Secure per
 * config/HTTPS) with Max-Age matching the session TTL.
 */
function sz_session_set_cookie(string $token, ?int $ttl = null): void
{
    $ttl = $ttl === null ? sz_session_ttl() : max(1, min(SZ_SESSION_TTL_MAX, $ttl));
    $name = sz_session_cookie_name();
    if (headers_sent()) {
        error_log('shizhen: cannot set session cookie, headers already sent');
        return;
    }
    setcookie($name, $token, [
        'expires' => time() + $ttl,
        'path' => '/',
        'secure' => sz_session_cookie_secure(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    $_COOKIE[$name] = $token;
}

/** Expires the local session cookie with the same path/security attributes. */
function sz_session_clear_cookie(): void
{
    $name = sz_session_cookie_name();
    if (!headers_sent()) {
        setcookie($name, '', [
            'expires' => time() - 3600,
            'path' => '/',
            'secure' => sz_session_cookie_secure(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
    unset($_COOKIE[$name]);
}

/**
 * Returns the raw X-Auth-User value if syntactically valid, else null.
 * Validation only: trusting it still requires a configured origin_token.
 */
function sz_require_user_header(): ?string
{
    $user = trim((string)($_SERVER['HTTP_X_AUTH_USER'] ?? ''));
    if ($user === '' || strlen($user) > 128 || preg_match('/[\x00-\x1F\x7F]/', $user)) {
        return null;
    }
    return $user;
}

/** Returns the configured shared gateway token, or '' when disabled/unset. */
function sz_origin_token(): string
{
    return (string)(sz_config()['origin_token'] ?? '');
}

/**
 * Checks X-Shizhen-Origin against a configured origin_token.
 * Returns false when no token is configured: callers must not treat bare
 * X-Auth-User as trusted in that case.
 */
function sz_origin_token_ok(): bool
{
    $token = sz_origin_token();
    if ($token === '') {
        return false;
    }
    $got = (string)($_SERVER['HTTP_X_SHIZHEN_ORIGIN'] ?? '');
    return $got !== '' && hash_equals($token, $got);
}

/**
 * Returns the gateway identity from headers, or null.
 * Requires a syntactically valid X-Auth-User, a non-empty configured
 * origin_token, and a matching X-Shizhen-Origin.
 */
function sz_gateway_user(): ?string
{
    $user = sz_require_user_header();
    if ($user === null) {
        return null;
    }
    if (sz_origin_token() === '' || !sz_origin_token_ok()) {
        return null;
    }
    return $user;
}

/**
 * Resolves the current identity for pages/API/media.
 *
 * In oidc mode a valid local session wins; otherwise (and in gateway mode)
 * only a properly signed gateway header pair is accepted. Returns null when
 * unauthenticated or when a forged bare X-Auth-User is present.
 *
 * @return ?array{user:string,display:string,source:string}
 */
function sz_identity(): ?array
{
    if (sz_auth_mode() === 'oidc') {
        $token = sz_session_cookie_token();
        if ($token !== null) {
            $session = sz_session_lookup($token);
            if ($session !== null) {
                return [
                    'user' => $session['user'],
                    'display' => $session['display'] !== '' ? $session['display'] : $session['user'],
                    'source' => 'session',
                ];
            }
        }
    }
    $gateway = sz_gateway_user();
    if ($gateway !== null) {
        return ['user' => $gateway, 'display' => $gateway, 'source' => 'gateway'];
    }
    return null;
}

/**
 * Returns the authenticated username, or null.
 * Compatibility wrapper used by views and callers that only
 * need the user label. Session identity is preferred in oidc mode.
 */
function sz_user(): ?string
{
    $identity = sz_identity();
    return $identity === null ? null : $identity['user'];
}

/**
 * API auth guard. Returns the authenticated username or terminates with JSON.
 *
 * Failure contract: missing/invalid credentials or an ignored bare
 * X-Auth-User (origin_token empty) → 401 authentication required; a valid
 * X-Auth-User paired with a missing/wrong X-Shizhen-Origin while an
 * origin_token is configured → 403 invalid gateway token.
 */
function sz_require_user(): string
{
    $identity = sz_identity();
    if ($identity !== null) {
        return $identity['user'];
    }
    if (sz_require_user_header() !== null && sz_origin_token() !== '') {
        sz_fail('invalid gateway token', 403);
    }
    sz_fail('authentication required', 401);
}

/**
 * Redirects an unauthenticated page request to /login?next=<relative path>.
 * Terminates immediately with 302; $next is passed through sz_safe_next().
 *
 * @param string $next Requested relative path (path + optional query).
 * @return never
 */
function sz_redirect_login(string $next): never
{
    $safe = sz_safe_next($next, '/');
    if (!headers_sent()) {
        http_response_code(302);
        sz_security_headers();
        header('Cache-Control: no-store');
        header('Location: /login?next=' . rawurlencode($safe));
    }
    exit;
}

/**
 * Page auth guard: returns the identity for authenticated requests, else
 * redirects to /login with a safe next parameter (never renders a 403 page).
 *
 * @param string $next Requested relative path for post-login return.
 * @return array{user:string,display:string,source:string}
 */
function sz_require_page_user(string $next): array
{
    $identity = sz_identity();
    if ($identity !== null) {
        return $identity;
    }
    sz_redirect_login($next);
}

/**
 * Handles GET /logout: revokes the local session row, clears the cookie and
 * redirects to /login (oidc mode) or the configured gateway logout URL.
 * Does not call the provider's end_session endpoint by design so other sites
 * sharing the identity provider keep their sessions.
 */
function sz_handle_logout(): never
{
    $token = sz_session_cookie_token();
    if ($token !== null) {
        sz_session_revoke($token);
    }
    sz_session_clear_cookie();
    $target = sz_auth_mode() === 'gateway' ? sz_logout_url() : '/login';
    if (!headers_sent()) {
        http_response_code(302);
        sz_security_headers();
        header('Cache-Control: no-store');
        header('Location: ' . $target);
    }
    exit;
}
