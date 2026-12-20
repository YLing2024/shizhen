<?php
/**
 * OIDC protocol and local session tests.
 *
 * Unit layer runs without network using an injected HTTP transport and a
 * throwaway data directory; integration layer starts a local mock OIDC
 * provider and real PHP servers (all on 127.0.0.1).
 */
declare(strict_types=1);

require __DIR__ . '/lib.php';
require __DIR__ . '/http_lib.php';

$root = dirname(__DIR__);
$unitData = sys_get_temp_dir() . '/shizhen-oidc-unit-' . bin2hex(random_bytes(4));
if (!mkdir($unitData, 0755, true) && !is_dir($unitData)) {
    throw new RuntimeException('cannot create unit data dir');
}
putenv('SHIZHEN_DATA_DIR=' . $unitData);
foreach ([
    'SHIZHEN_ORIGIN_TOKEN', 'SHIZHEN_AUTH_MODE', 'SHIZHEN_SESSION_TTL',
    'SHIZHEN_SESSION_COOKIE', 'SHIZHEN_SESSION_COOKIE_SECURE',
    'SHIZHEN_OIDC_ISSUER', 'SHIZHEN_OIDC_CLIENT_ID', 'SHIZHEN_OIDC_CLIENT_SECRET',
    'SHIZHEN_OIDC_REDIRECT_URI', 'SHIZHEN_OIDC_POST_LOGOUT_REDIRECT_URI',
    'SHIZHEN_OIDC_ALLOWED_SUBJECTS',
] as $key) {
    putenv($key);
}
define('SHIZHEN', true);
require $root . '/lib/config.php';
require $root . '/lib/http.php';
require $root . '/lib/db.php';
require $root . '/lib/auth.php';
require $root . '/lib/oidc.php';

/** Generates a P-256 key pair and matching public JWK for token tests. */
function test_ec_keypair(string $kid = 'test-key-1'): array
{
    $priv = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    if ($priv === false) {
        throw new RuntimeException('cannot generate EC key');
    }
    $details = openssl_pkey_get_details($priv);
    $ec = is_array($details) && isset($details['ec']) && is_array($details['ec']) ? $details['ec'] : null;
    if ($ec === null || !isset($ec['x'], $ec['y'])) {
        throw new RuntimeException('EC details missing');
    }
    $jwk = [
        'kty' => 'EC', 'crv' => 'P-256', 'use' => 'sig', 'alg' => 'ES256', 'kid' => $kid,
        'x' => sz_oidc_b64url_encode($ec['x']),
        'y' => sz_oidc_b64url_encode($ec['y']),
    ];
    return [$priv, $jwk];
}

/** Signs an ES256 JWT with the test private key; supports bad alg/signature modes. */
function test_sign_jwt($priv, array $claims, string $kid = 'test-key-1', array $headerOverride = [], string $mode = 'ok'): string
{
    $header = array_merge(['alg' => 'ES256', 'typ' => 'JWT', 'kid' => $kid], $headerOverride);
    $input = sz_oidc_b64url_encode((string)json_encode($header, JSON_UNESCAPED_SLASHES))
        . '.' . sz_oidc_b64url_encode((string)json_encode($claims, JSON_UNESCAPED_SLASHES));
    if ($mode === 'bad_alg') {
        return $input . '.' . sz_oidc_b64url_encode(hash_hmac('sha256', $input, 'wrong', true));
    }
    openssl_sign($input, $der, $priv, OPENSSL_ALGO_SHA256);
    if ($mode === 'bad_signature') {
        $der[count(str_split($der)) - 1] = chr(ord(substr($der, -1)) ^ 0xFF);
    }
    $raw = sz_oidc_ecdsa_der_to_raw($der);
    if ($raw === null) {
        throw new RuntimeException('cannot convert signature');
    }
    return $input . '.' . sz_oidc_b64url_encode($raw);
}

/** Builds standard test claims for an ES256 id_token. */
function test_claims(string $issuer = 'https://auth.example.test', string $aud = 'shizhen-test', string $nonce = 'nonce-abc', int $now = 1800000000): array
{
    return [
        'iss' => $issuer,
        'aud' => $aud,
        'sub' => 'user-123',
        'nonce' => $nonce,
        'exp' => $now + 300,
        'iat' => $now,
        'preferred_username' => 'alice',
        'name' => 'Alice',
    ];
}

try {
    test_case('config defaults prefer oidc and 7-day sessions', function (): void {
        $cfg = sz_config();
        t_same('oidc', sz_auth_mode());
        t_same('sz_session', sz_session_cookie_name());
        t_same(7 * 86400, sz_session_ttl());
        t_same('/logout', sz_logout_url());
        t_same([], sz_oidc_config()['allowed_subjects']);
    });

    test_case('safe next rejects absolute and encoded redirect targets', function (): void {
        t_same('/', sz_safe_next(null));
        t_same('/admin', sz_safe_next('/admin'));
        t_same('/upload?x=1', sz_safe_next('/upload?x=1'));
        t_same('/', sz_safe_next(''));
        t_same('/', sz_safe_next(['/admin']));
        t_same('/', sz_safe_next('https://evil.example.test/'));
        t_same('/', sz_safe_next('//evil.example.test/'));
        t_same('/', sz_safe_next('/\\evil.example.test/'));
        t_same('/', sz_safe_next('/%5cevil.example.test/'));
        t_same('/', sz_safe_next('/%2f%2fevil.example.test/'));
        t_same('/', sz_safe_next("/admin\r\nLocation: https://evil.example.test"));
        t_same('/', sz_safe_next('/login'));
        t_same('/', sz_safe_next('/logout'));
        t_same('/', sz_safe_next('/oidc/callback'));
    });

    test_case('local sessions store only token hashes and enforce TTL', function (): void {
        $now = 1800000000;
        $token = sz_session_create('alice', 'Alice', $now, 604800);
        t_assert(preg_match('/^[a-f0-9]{64}$/', $token) === 1, 'token must be 32 bytes hex');
        $pdo = sz_db();
        $row = $pdo->query('SELECT * FROM sessions ORDER BY created_at DESC LIMIT 1')->fetch();
        t_assert(is_array($row), 'session row must exist');
        t_same(hash('sha256', $token), $row['token_hash']);
        t_assert($row['token_hash'] !== $token, 'plaintext token must not be stored');
        t_same('alice', $row['user']);
        t_same('Alice', $row['display']);
        t_same($now, (int)$row['created_at']);
        t_same($now + 604800, (int)$row['expires_at']);
        foreach ($row as $value) {
            t_assert((string)$value !== $token, 'token must not appear in any column');
        }

        $found = sz_session_lookup($token, $now + 10);
        t_assert(is_array($found), 'session should resolve before expiry');
        t_same('alice', $found['user']);
        t_same($now + 604800, (int)$row['created_at'] + 604800);

        // Boundary: expires_at <= now is expired, and lookup removes the row.
        t_same(null, sz_session_lookup($token, $now + 604800));
        t_same(0, (int)$pdo->query('SELECT COUNT(*) FROM sessions WHERE token_hash = ' . $pdo->quote(hash('sha256', $token)))->fetchColumn());
        t_same(null, sz_session_lookup('not-a-token', $now));
    });

    test_case('login cleanup deletes expired session rows and revoke removes live rows', function (): void {
        $old = sz_session_create('old', 'Old', 1000, 10);
        t_same(null, sz_session_lookup($old, 1020));
        $expiredToken = sz_session_create('expired', 'Expired', 1000, 5);
        $pdo = sz_db();
        $live = sz_session_create('bob', 'Bob', 2000, 100);
        $st = $pdo->prepare('SELECT COUNT(*) FROM sessions WHERE user = ?');
        $st->execute(['expired']);
        t_same(0, (int)$st->fetchColumn());
        t_same(0, (int)$pdo->query("SELECT COUNT(*) FROM sessions WHERE expires_at <= 2000")->fetchColumn());

        sz_session_revoke($live);
        t_same(null, sz_session_lookup($live, 2001));
        sz_session_revoke($expiredToken); // already gone, must be a no-op
        sz_session_revoke('bad');
    });

    test_case('ES256 JWK conversion and DER/raw signature roundtrip', function (): void {
        [$priv, $jwk] = test_ec_keypair();
        $pem = sz_oidc_jwk_to_pem($jwk);
        t_assert(is_string($pem) && str_contains($pem, 'BEGIN PUBLIC KEY'), 'pem expected');
        t_assert(sz_oidc_jwk_to_pem(['kty' => 'RSA']) === null, 'non-EC must fail');
        t_assert(sz_oidc_jwk_to_pem(['kty' => 'EC', 'crv' => 'P-384', 'x' => $jwk['x'], 'y' => $jwk['y']]) === null, 'wrong curve must fail');
        openssl_sign('payload', $der, $priv, OPENSSL_ALGO_SHA256);
        $raw = sz_oidc_ecdsa_der_to_raw($der);
        t_assert(is_string($raw) && strlen($raw) === 64, 'raw signature expected');
        t_assert(sz_oidc_verify_es256('payload', $raw, $jwk), 'roundtrip verify must succeed');
        t_assert(!sz_oidc_verify_es256('payload2', $raw, $jwk), 'tampered payload must fail');
        $bad = $raw;
        $bad[0] = chr(ord($bad[0]) ^ 0x01);
        t_assert(!sz_oidc_verify_es256('payload', $bad, $jwk), 'tampered signature must fail');
        t_assert(sz_oidc_ecdsa_der_to_raw('garbage') === null, 'garbage DER must fail');
    });

    test_case('JWKS is cached to data file, expires and refreshes on unknown kid', function (): void {
        @unlink(sz_oidc_jwks_path());
        $now = 1800000000;
        $issuer = 'https://auth.example.test';
        $jwksUri = $issuer . '/jwks.json';
        [$priv, $jwk] = test_ec_keypair('test-key-1');
        [$priv2, $jwk2] = test_ec_keypair('test-key-2');
        $servedKeys = [$jwk];
        $calls = 0;
        sz_oidc_set_http_transport(function (string $method, string $url) use (&$calls, &$servedKeys, $jwksUri): array {
            $calls++;
            if ($method !== 'GET' || $url !== $jwksUri) {
                return ['status' => 404, 'body' => '', 'error' => ''];
            }
            return ['status' => 200, 'body' => (string)json_encode(['keys' => $servedKeys]), 'error' => ''];
        });
        try {
            $claims = test_claims($issuer, 'shizhen-test', 'nonce-abc', $now);
            $token = test_sign_jwt($priv, $claims);
            $expected = ['issuer' => $issuer, 'client_id' => 'shizhen-test', 'nonce' => 'nonce-abc'];
            $verified = sz_oidc_verify_id_token($token, $jwksUri, $expected, $now);
            t_same('alice', $verified['preferred_username']);
            t_same(1, $calls, 'first verify fetches jwks');
            $cachePath = sz_oidc_jwks_path();
            t_assert(is_file($cachePath), 'jwks cache file must exist');
            $cache = json_decode((string)file_get_contents($cachePath), true);
            t_same($now, $cache['fetched_at'] ?? null);
            t_same($jwksUri, $cache['jwks_uri'] ?? null);

            sz_oidc_verify_id_token($token, $jwksUri, $expected, $now + 10);
            t_same(1, $calls, 'fresh cache must avoid refetch');

            // Expire the cache: fetched_at exactly TTL seconds behind now.
            $cache['fetched_at'] = $now + 10 - 3600;
            file_put_contents($cachePath, (string)json_encode($cache));
            sz_oidc_verify_id_token($token, $jwksUri, $expected, $now + 10);
            t_same(2, $calls, 'expired cache must refetch');

            // Key rotation: header kid unknown in fresh cache triggers one forced refresh.
            $servedKeys = [$jwk, $jwk2];
            $token2 = test_sign_jwt($priv2, $claims, 'test-key-2');
            sz_oidc_verify_id_token($token2, $jwksUri, $expected, $now + 10);
            t_same(3, $calls, 'unknown kid must force refresh');

            // Signature failure with a known kid must not loop into refetch.
            $badToken = test_sign_jwt($priv, $claims, 'test-key-1', [], 'bad_signature');
            $threw = false;
            try {
                sz_oidc_verify_id_token($badToken, $jwksUri, $expected, $now + 10);
            } catch (RuntimeException $e) {
                $threw = true;
                t_contains('signature invalid', $e->getMessage());
            }
            t_assert($threw, 'bad signature must be rejected');
            t_same(3, $calls, 'known kid signature failure must not refetch');
        } finally {
            sz_oidc_set_http_transport(null);
        }
    });

    test_case('id_token rejects bad claims, alg and signatures', function (): void {
        @unlink(sz_oidc_jwks_path());
        $now = 1800000000;
        $issuer = 'https://auth.example.test';
        $jwksUri = $issuer . '/jwks.json';
        [$priv, $jwk] = test_ec_keypair();
        sz_oidc_set_http_transport(static function () use ($jwk): array {
            return ['status' => 200, 'body' => (string)json_encode(['keys' => [$jwk]]), 'error' => ''];
        });
        try {
            $expected = ['issuer' => $issuer, 'client_id' => 'shizhen-test', 'nonce' => 'nonce-abc'];
            $validClaims = test_claims($issuer, 'shizhen-test', 'nonce-abc', $now);
            // Clock skew: 30s past exp is accepted, well past exp+skew rejected.
            $slightlyExpired = $validClaims;
            $slightlyExpired['exp'] = $now - 30;
            $claims = sz_oidc_verify_id_token(test_sign_jwt($priv, $slightlyExpired), $jwksUri, $expected, $now);
            t_same('user-123', $claims['sub']);

            $cases = [
                'wrong nonce' => [array_merge($validClaims, ['nonce' => 'other']), 'nonce mismatch'],
                'wrong aud' => [array_merge($validClaims, ['aud' => 'other-client']), 'aud mismatch'],
                'wrong iss' => [array_merge($validClaims, ['iss' => 'https://evil.example.test']), 'iss mismatch'],
                'expired' => [array_merge($validClaims, ['exp' => $now - 3600]), 'expired'],
                'missing sub' => [array_diff_key($validClaims, ['sub' => true]), 'sub missing'],
            ];
            foreach ($cases as $label => [$badClaims, $needle]) {
                $threw = false;
                try {
                    sz_oidc_verify_id_token(test_sign_jwt($priv, $badClaims), $jwksUri, $expected, $now);
                } catch (RuntimeException $e) {
                    $threw = true;
                    t_contains($needle, $e->getMessage(), $label);
                }
                t_assert($threw, $label . ' must be rejected');
            }

            $audArray = sz_oidc_verify_id_token(
                test_sign_jwt($priv, array_merge($validClaims, ['aud' => ['other', 'shizhen-test']])),
                $jwksUri,
                $expected,
                $now
            );
            t_same('user-123', $audArray['sub']);
            $badAzp = array_merge($validClaims, ['aud' => ['other', 'shizhen-test'], 'azp' => 'evil']);
            $threw = false;
            try {
                sz_oidc_verify_id_token(test_sign_jwt($priv, $badAzp), $jwksUri, $expected, $now);
            } catch (RuntimeException $e) {
                $threw = true;
                t_contains('azp mismatch', $e->getMessage());
            }
            t_assert($threw, 'bad azp must be rejected');

            $algToken = test_sign_jwt($priv, $validClaims, 'test-key-1', ['alg' => 'HS256'], 'bad_alg');
            $threw = false;
            try {
                sz_oidc_verify_id_token($algToken, $jwksUri, $expected, $now);
            } catch (RuntimeException $e) {
                $threw = true;
                t_contains('alg unsupported', $e->getMessage());
            }
            t_assert($threw, 'non-ES256 alg must be rejected');

            foreach (['bad_signature'] as $mode) {
                $threw = false;
                try {
                    sz_oidc_verify_id_token(test_sign_jwt($priv, $validClaims, 'test-key-1', [], $mode), $jwksUri, $expected, $now);
                } catch (RuntimeException $e) {
                    $threw = true;
                    t_contains('signature invalid', $e->getMessage());
                }
                t_assert($threw, 'bad signature must be rejected');
            }
            t_assert(sz_oidc_b64url_decode('a') === null, 'invalid base64url length must fail');
            t_assert(sz_oidc_b64url_decode('abcd=') === null, 'padding must be rejected');
        } finally {
            sz_oidc_set_http_transport(null);
        }
    });

    test_case('identity prefers preferred_username then name then sub', function (): void {
        t_same('alice', sz_oidc_identity_from_claims(['preferred_username' => ' alice ', 'name' => 'Alice', 'sub' => 'sub-1']));
        t_same('Alice', sz_oidc_identity_from_claims(['name' => "Alice", 'sub' => 'sub-1']));
        t_same('sub-1', sz_oidc_identity_from_claims(['sub' => 'sub-1']));
        t_same(128, sz_strlen(sz_oidc_identity_from_claims(['sub' => str_repeat('长', 200)])));
        $threw = false;
        try {
            sz_oidc_identity_from_claims(['preferred_username' => 123, 'name' => '']);
        } catch (RuntimeException $e) {
            $threw = true;
        }
        t_assert($threw, 'no usable identity must fail');
    });
} finally {
    remove_tree($unitData);
}

/** Returns the raw Set-Cookie header line for a cookie name, or null. */
function oidc_cookie_line(array $response, string $name): ?string
{
    foreach ($response['headers_raw'] as $line) {
        if (preg_match('/^Set-Cookie:\s*' . preg_quote($name, '/') . '=/i', (string)$line) === 1) {
            return (string)$line;
        }
    }
    return null;
}

/** Returns the decoded value of a Set-Cookie header, or null when absent. */
function oidc_cookie_value(array $response, string $name): ?string
{
    $line = oidc_cookie_line($response, $name);
    if ($line === null) {
        return null;
    }
    if (preg_match('/^Set-Cookie:\s*' . preg_quote($name, '/') . '=([^;]*)/i', $line, $m) !== 1) {
        return null;
    }
    return trim($m[1]);
}

/** Replaces one query parameter in a relative path-with-query. */
function oidc_replace_query_param(string $pathWithQuery, string $key, string $value): string
{
    $parts = parse_url($pathWithQuery);
    $query = [];
    parse_str((string)($parts['query'] ?? ''), $query);
    $query[$key] = $value;
    return (string)($parts['path'] ?? '/') . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
}

/**
 * Runs /login -> mock /authorize -> /oidc/callback against real local servers.
 * Options: next, tamperState, dropOidcCookie. Returns all raw responses.
 */
function oidc_login_flow(int $appPort, int $mockPort, array $options = []): array
{
    $next = $options['next'] ?? null;
    $loginPath = '/login' . ($next !== null ? '?next=' . rawurlencode((string)$next) : '');
    $begin = http_request($appPort, 'GET', $loginPath);
    t_same(302, $begin['status'], 'login redirect: ' . $begin['body']);
    $location = (string)($begin['headers']['location'] ?? '');
    $oidcLine = oidc_cookie_line($begin, 'sz_oidc');
    t_assert($oidcLine !== null, 'oidc handshake cookie expected');
    t_assert(preg_match('/HttpOnly/i', $oidcLine) === 1, 'oidc cookie HttpOnly');
    t_assert(preg_match('/SameSite=Lax/i', $oidcLine) === 1, 'oidc cookie SameSite');
    t_assert(preg_match('/Path=\//i', $oidcLine) === 1, 'oidc cookie Path');
    $oidcCookie = oidc_cookie_value($begin, 'sz_oidc');
    t_assert(is_string($oidcCookie) && $oidcCookie !== '', 'oidc cookie value');

    $parts = parse_url($location);
    t_same('http', $parts['scheme'] ?? null, 'authorize scheme');
    t_same('127.0.0.1', $parts['host'] ?? null, 'authorize host');
    t_same($mockPort, (int)($parts['port'] ?? 0), 'authorize port');
    t_same('/authorize', $parts['path'] ?? null, 'authorize path');
    parse_str((string)($parts['query'] ?? ''), $query);
    t_same('code', $query['response_type'] ?? null);
    t_same('shizhen-test', $query['client_id'] ?? null);
    t_same('http://127.0.0.1:' . $appPort . '/oidc/callback', $query['redirect_uri'] ?? null);
    t_assert(str_contains((string)($query['scope'] ?? ''), 'openid'), 'scope includes openid');
    t_assert(preg_match('/^[A-Za-z0-9_-]{32,}$/', (string)($query['state'] ?? '')) === 1, 'state entropy');
    t_assert(preg_match('/^[A-Za-z0-9_-]{32,}$/', (string)($query['nonce'] ?? '')) === 1, 'nonce entropy');
    t_same('S256', $query['code_challenge_method'] ?? null);
    t_assert(preg_match('/^[A-Za-z0-9_-]{43}$/', (string)($query['code_challenge'] ?? '')) === 1, 'PKCE S256 challenge');

    $authorizePath = (string)($parts['path'] ?? '/authorize') . '?' . (string)($parts['query'] ?? '');
    $authorize = http_request($mockPort, 'GET', $authorizePath);
    t_same(302, $authorize['status'], 'mock authorize: ' . $authorize['body']);
    $callbackLocation = (string)($authorize['headers']['location'] ?? '');
    $cbParts = parse_url($callbackLocation);
    t_same('127.0.0.1', $cbParts['host'] ?? null, 'callback host');
    t_same($appPort, (int)($cbParts['port'] ?? 0), 'callback port');
    t_same('/oidc/callback', $cbParts['path'] ?? null, 'callback path');
    parse_str((string)($cbParts['query'] ?? ''), $cbQuery);
    t_assert(isset($cbQuery['code'], $cbQuery['state']), 'callback code/state');
    t_same($query['state'], $cbQuery['state'], 'state roundtrip');

    $callbackPath = '/oidc/callback?' . (string)($cbParts['query'] ?? '');
    if (isset($options['tamperState'])) {
        $callbackPath = oidc_replace_query_param($callbackPath, 'state', (string)$options['tamperState']);
    }
    if (!empty($options['dropOidcCookie'])) {
        $callback = http_request($appPort, 'GET', $callbackPath);
    } else {
        $callback = http_request($appPort, 'GET', $callbackPath, [
            'headers' => ['Cookie' => 'sz_oidc=' . $oidcCookie],
        ]);
    }
    return [
        'begin' => $begin,
        'query' => $query,
        'authorize' => $authorize,
        'callback_path' => $callbackPath,
        'callback' => $callback,
        'oidc_cookie' => $oidcCookie,
    ];
}

/** Writes the mock provider control file (empty array resets defaults). */
function oidc_control(string $stateDir, array $control): void
{
    file_put_contents($stateDir . '/control.json', (string)json_encode($control, JSON_UNESCAPED_SLASHES), LOCK_EX);
}

/** Reads a mock provider hit counter. */
function oidc_hits(string $stateDir, string $name): int
{
    $file = $stateDir . '/hit-' . $name;
    return is_file($file) ? (int)trim((string)file_get_contents($file)) : 0;
}

/** Opens the app server SQLite DB for assertions. */
function oidc_pdo(array $server): PDO
{
    $pdo = new PDO('sqlite:' . $server['data'] . '/host.sqlite', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA busy_timeout = 5000');
    return $pdo;
}

$basePort = (int)(getenv('SHIZHEN_TEST_PORT') ?: 18080) + 20;
$mockPort = find_free_port($basePort);
$mockState = sys_get_temp_dir() . '/shizhen-mock-oidc-' . bin2hex(random_bytes(4));
if (!mkdir($mockState, 0755, true) && !is_dir($mockState)) {
    throw new RuntimeException('cannot create mock oidc state dir');
}
$servers = [];
$mockServer = null;
try {
    [$mockKey, ] = test_ec_keypair();
    openssl_pkey_export($mockKey, $mockPem);
    file_put_contents($mockState . '/private.pem', $mockPem);
    file_put_contents($mockState . '/config.json', (string)json_encode([
        'client_id' => 'shizhen-test',
        'client_secret' => 'test-secret',
    ]));
    oidc_control($mockState, []);
    file_put_contents($mockState . '/codes.json', '{}');

    $mockServer = start_test_server($root, $mockPort, ['MOCK_OIDC_STATE' => $mockState], $root . '/tests/mock_oidc.php');
    $issuer = 'http://127.0.0.1:' . $mockPort;

    $appPort = find_free_port($mockPort + 1);
    $appServer = start_test_server($root, $appPort, [
        'SHIZHEN_OIDC_ISSUER' => $issuer,
        'SHIZHEN_OIDC_CLIENT_ID' => 'shizhen-test',
        'SHIZHEN_OIDC_CLIENT_SECRET' => 'test-secret',
        'SHIZHEN_OIDC_REDIRECT_URI' => 'http://127.0.0.1:' . $appPort . '/oidc/callback',
        'SHIZHEN_OIDC_ALLOWED_SUBJECTS' => 'user-123',
        'SHIZHEN_ORIGIN_TOKEN' => 'gateway-token',
    ]);
    $servers[] = $appServer;
    $state = new stdClass();
    $state->cookie = '';
    $state->loginResult = null;

    test_case('OIDC flow succeeds, stores only session hash and sets cookie', function () use ($appPort, $mockPort, $appServer, $mockState, &$state): void {
        oidc_control($mockState ?? '', []);
        $flow = oidc_login_flow($appPort, $mockPort, ['next' => '/admin']);
        $callback = $flow['callback'];
        t_same(302, $callback['status'], 'callback should redirect: ' . $callback['body']);
        t_same('/admin', $callback['headers']['location'] ?? null, 'next redirect');
        $line = oidc_cookie_line($callback, 'sz_session');
        t_assert($line !== null, 'sz_session Set-Cookie expected');
        t_assert(preg_match('/HttpOnly/i', $line) === 1, 'session cookie HttpOnly');
        t_assert(preg_match('/SameSite=Lax/i', $line) === 1, 'session cookie SameSite=Lax');
        t_assert(preg_match('/Path=\//i', $line) === 1, 'session cookie Path=/');
        t_assert(preg_match('/;\s*Secure(?:;|$)/i', $line) !== 1, 'session cookie must not be Secure over http');
        t_assert(str_contains($line, 'Max-Age=604800') || str_contains($line, 'max-age=604800'), 'session TTL 7 days in cookie');
        $token = oidc_cookie_value($callback, 'sz_session');
        t_assert(is_string($token) && preg_match('/^[a-f0-9]{64}$/', $token) === 1, 'session token 32 bytes hex');
        $state->cookie = $token;
        $state->loginResult = $flow;

        $pdo = oidc_pdo($appServer);
        $rows = $pdo->query('SELECT * FROM sessions')->fetchAll();
        t_same(1, count($rows), 'one session row');
        $row = $rows[0];
        t_same(hash('sha256', $token), $row['token_hash'], 'stored token hash');
        t_assert($row['token_hash'] !== $token, 'plaintext token must not be stored');
        t_same('alice', $row['user']);
        t_same(604800, (int)$row['expires_at'] - (int)$row['created_at'], '7-day TTL');
        foreach ($row as $value) {
            t_assert((string)$value !== $token, 'token must not appear in any column');
        }
        t_assert(is_file($appServer['data'] . '/oidc-jwks.json'), 'jwks cache file expected');

        $cookieHeader = ['Cookie' => 'sz_session=' . $token];
        $home = http_request($appPort, 'GET', '/', ['headers' => $cookieHeader]);
        t_same(200, $home['status']);
        t_contains('alice', $home['body']);
        t_contains('href="/logout"', $home['body']);
        t_assert(!str_contains($home['body'], 'href="/_auth/logout"'), 'oidc mode must link to /logout');
        t_contains('upload.js', $home['body']);
        t_same(200, http_request($appPort, 'GET', '/admin', ['headers' => $cookieHeader])['status']);
        $items = http_request($appPort, 'GET', '/api/items', ['headers' => $cookieHeader]);
        t_same(200, $items['status']);
        t_same(true, json_body($items)['ok']);
        t_same(200, http_request($appPort, 'GET', '/api/admin/stats', ['headers' => $cookieHeader])['status']);
    });

    test_case('open redirect next values fall back to root', function () use ($appPort, $mockPort, $mockState): void {
        oidc_control($mockState ?? '', []);
        foreach (['https://evil.example.test/x', '//evil.example.test/', '/\\evil.example.test'] as $target) {
            $flow = oidc_login_flow($appPort, $mockPort, ['next' => $target]);
            t_same(302, $flow['callback']['status'], 'callback status');
            t_same('/', $flow['callback']['headers']['location'] ?? null, 'unsafe next must fall back to /');
        }
    });

    test_case('state mismatch, missing cookie and provider error fail with readable 401', function () use ($appPort, $mockPort, $appServer, $mockState): void {
        oidc_control($mockState ?? '', []);
        $pdo = oidc_pdo($appServer);
        $before = (int)$pdo->query('SELECT COUNT(*) FROM sessions')->fetchColumn();
        $tokenHits = oidc_hits($mockState ?? '', 'token');
        $flow = oidc_login_flow($appPort, $mockPort, ['tamperState' => 'wrong-state']);
        $res = $flow['callback'];
        t_same(401, $res['status']);
        t_contains('text/html', $res['headers']['content-type'] ?? '');
        t_contains('登录未完成', $res['body']);
        t_contains('重新登录', $res['body']);
        t_assert(!str_contains($res['body'], 'eyJ'), 'error page must not echo tokens');
        t_assert(oidc_cookie_line($res, 'sz_session') === null, 'no session cookie on failure');
        t_same($before, (int)$pdo->query('SELECT COUNT(*) FROM sessions')->fetchColumn(), 'no session row on failure');
        t_same($tokenHits, oidc_hits($mockState ?? '', 'token'), 'state mismatch must not call token endpoint');

        $missingCookie = oidc_login_flow($appPort, $mockPort, ['dropOidcCookie' => true]);
        t_same(401, $missingCookie['callback']['status']);
        t_assert(oidc_cookie_line($missingCookie['callback'], 'sz_session') === null, 'no session cookie without flow');

        $log = (string)file_get_contents($appServer['log']);
        t_contains('shizhen oidc callback: state mismatch', $log);
        t_assert(!str_contains($log, 'test-secret'), 'client secret must not be logged');
        t_assert(!str_contains($log, 'eyJ'), 'jwt must not be logged');
    });

    test_case('id_token failures reject with 401 and no session', function () use ($appPort, $mockPort, $appServer, $mockState): void {
        $pdo = oidc_pdo($appServer);
        $cases = [
            'bad signature' => [['mode' => 'bad_signature'], 'signature invalid'],
            'wrong nonce' => [['nonce' => 'wrong-nonce'], 'nonce mismatch'],
            'wrong aud' => [['audience' => 'other-client'], 'aud mismatch'],
            'wrong iss' => [['issuer' => 'https://evil.example.test'], 'iss mismatch'],
            'expired' => [['exp_offset' => -3600], 'expired'],
            'bad alg' => [['mode' => 'bad_alg'], 'alg unsupported'],
            'subject not allowed' => [['sub' => 'intruder'], 'subject not allowed'],
        ];
        foreach ($cases as $label => [$control, $needle]) {
            oidc_control($mockState ?? '', $control);
            $before = (int)$pdo->query('SELECT COUNT(*) FROM sessions')->fetchColumn();
            $flow = oidc_login_flow($appPort, $mockPort);
            $res = $flow['callback'];
            t_same(401, $res['status'], $label . ': expected 401');
            t_contains('text/html', $res['headers']['content-type'] ?? '', $label . ': html error page');
            t_contains('登录未完成', $res['body'], $label);
            t_assert(oidc_cookie_line($res, 'sz_session') === null, $label . ': no session cookie');
            t_same($before, (int)$pdo->query('SELECT COUNT(*) FROM sessions')->fetchColumn(), $label . ': no session row');
            $log = (string)file_get_contents($appServer['log']);
            t_contains('shizhen oidc id_token:', $log, $label . ': server log stage');
            t_contains($needle, $log, $label . ': server log reason');
            t_assert(!str_contains($log, 'test-secret'), $label . ': secret not logged');
            t_assert(!str_contains($log, 'eyJ'), $label . ': token not logged');
        }
        oidc_control($mockState ?? '', []);
    });

    test_case('JWKS cache avoids refetch and expired cache refetches', function () use ($appPort, $mockPort, $appServer, $mockState): void {
        oidc_control($mockState ?? '', []);
        $hits = oidc_hits($mockState ?? '', 'jwks');
        t_assert($hits >= 1, 'initial login fetched jwks');
        $flow = oidc_login_flow($appPort, $mockPort);
        t_same(302, $flow['callback']['status']);
        t_same($hits, oidc_hits($mockState ?? '', 'jwks'), 'fresh cache reused');

        $cachePath = $appServer['data'] . '/oidc-jwks.json';
        $cache = json_decode((string)file_get_contents($cachePath), true);
        t_assert(is_array($cache), 'cache json');
        $cache['fetched_at'] = 1; // definitely older than the TTL
        file_put_contents($cachePath, (string)json_encode($cache, JSON_UNESCAPED_SLASHES));
        $flow2 = oidc_login_flow($appPort, $mockPort);
        t_same(302, $flow2['callback']['status']);
        t_same($hits + 1, oidc_hits($mockState ?? '', 'jwks'), 'expired cache refetched');
        $fresh = json_decode((string)file_get_contents($cachePath), true);
        t_assert(is_array($fresh) && (int)$fresh['fetched_at'] > 1, 'cache fetched_at updated');
    });

    test_case('missing, expired and logged-out sessions are rejected', function () use ($appPort, $mockPort, $appServer, $mockState): void {
        oidc_control($mockState ?? '', []);
        $unknown = str_repeat('a', 64);
        $res = http_request($appPort, 'GET', '/', ['headers' => ['Cookie' => 'sz_session=' . $unknown]]);
        t_same(302, $res['status']);
        t_same('/login?next=%2F', $res['headers']['location'] ?? null);
        $api = http_request($appPort, 'GET', '/api/items', ['headers' => ['Cookie' => 'sz_session=' . $unknown]]);
        t_same(401, $api['status']);
        t_same(['ok' => false, 'error' => 'authentication required'], json_body($api));

        $flow = oidc_login_flow($appPort, $mockPort);
        t_same(302, $flow['callback']['status']);
        $token = oidc_cookie_value($flow['callback'], 'sz_session');
        t_assert(is_string($token) && $token !== '', 'fresh token');
        $pdo = oidc_pdo($appServer);
        $pdo->prepare('UPDATE sessions SET expires_at = 1 WHERE token_hash = ?')->execute([hash('sha256', $token)]);
        $cookie = ['Cookie' => 'sz_session=' . $token];
        $apiExpired = http_request($appPort, 'GET', '/api/items', ['headers' => $cookie]);
        t_same(401, $apiExpired['status']);
        t_same('authentication required', json_body($apiExpired)['error']);
        $pageExpired = http_request($appPort, 'GET', '/admin', ['headers' => $cookie]);
        t_same(302, $pageExpired['status']);
        t_same('/login?next=%2Fadmin', $pageExpired['headers']['location'] ?? null);
        $st = $pdo->prepare('SELECT COUNT(*) FROM sessions WHERE token_hash = ?');
        $st->execute([hash('sha256', $token)]);
        t_same(0, (int)$st->fetchColumn(), 'expired session row removed');

        $flow2 = oidc_login_flow($appPort, $mockPort);
        t_same(302, $flow2['callback']['status']);
        $token2 = oidc_cookie_value($flow2['callback'], 'sz_session');
        t_assert(is_string($token2) && $token2 !== '', 'token for logout');
        $logout = http_request($appPort, 'GET', '/logout', ['headers' => ['Cookie' => 'sz_session=' . $token2]]);
        t_same(302, $logout['status']);
        t_same('/login', $logout['headers']['location'] ?? null);
        $clearLine = oidc_cookie_line($logout, 'sz_session');
        t_assert($clearLine !== null, 'logout clears cookie');
        t_assert(str_contains($clearLine, 'sz_session=deleted') || str_contains($clearLine, 'sz_session=;'), 'cookie expired on logout');
        t_assert(preg_match('/Max-Age=0/i', $clearLine) === 1, 'logout Max-Age=0');
        $st2 = $pdo->prepare('SELECT COUNT(*) FROM sessions WHERE token_hash = ?');
        $st2->execute([hash('sha256', $token2)]);
        t_same(0, (int)$st2->fetchColumn(), 'logout deletes session row');
        $afterLogout = http_request($appPort, 'GET', '/api/items', ['headers' => ['Cookie' => 'sz_session=' . $token2]]);
        t_same(401, $afterLogout['status']);
    });

    test_case('session cookie grants API and public media access', function () use ($appPort, $mockPort, $mockState): void {
        oidc_control($mockState ?? '', []);
        $flow = oidc_login_flow($appPort, $mockPort, ['next' => '/']);
        t_same(302, $flow['callback']['status']);
        $token = oidc_cookie_value($flow['callback'], 'sz_session');
        t_assert(is_string($token) && $token !== '', 'session token');
        $cookie = ['Cookie' => 'sz_session=' . $token];
        $png = fixture_png_solid(8, 8);
        $init = http_json($appPort, 'POST', '/api/admin/upload/init', [
            'name' => 'session-public.png',
            'size' => strlen($png),
        ], $cookie);
        t_same(200, $init['status'], 'init via session: ' . $init['body']);
        $initData = json_body($init);
        $uid = (string)$initData['upload_id'];
        [$body, $ct] = multipart_body('chunk', 'chunk', $png);
        $chunk = http_request($appPort, 'POST', '/api/admin/upload/chunk?upload_id=' . rawurlencode($uid) . '&index=0', [
            'headers' => $cookie + ['Content-Type' => $ct],
            'body' => $body,
        ]);
        t_same(200, $chunk['status'], 'chunk via session: ' . $chunk['body']);
        $finish = http_json($appPort, 'POST', '/api/admin/upload/finish', [
            'upload_id' => $uid,
        ], $cookie);
        t_same(200, $finish['status'], 'finish via session: ' . $finish['body']);
        $item = json_body($finish)['item'];
        $id = (string)$item['id'];
        t_same('/i/' . $id . '.png', $item['url'] ?? null);
        t_assert(!array_key_exists('private', $item), 'items must not expose a private flag');
        $media = http_request($appPort, 'GET', '/i/' . $id . '.png', ['headers' => $cookie]);
        t_same(200, $media['status']);
        t_same($png, $media['body']);
        $publicMedia = http_request($appPort, 'GET', '/i/' . $id . '.png');
        t_same(200, $publicMedia['status'], 'uploaded media is publicly accessible');
        t_same($png, $publicMedia['body']);
        $list = http_request($appPort, 'GET', '/api/items', ['headers' => $cookie]);
        t_same(200, $list['status']);
        t_same(true, json_body($list)['ok']);
        $del = http_json($appPort, 'POST', '/api/admin/delete', ['id' => $id], $cookie);
        t_same(200, $del['status']);
    });

    test_case('gateway headers remain compatible and local session wins', function () use ($appPort, $mockPort, $mockState): void {
        oidc_control($mockState ?? '', []);
        $headers = ['X-Auth-User' => 'gateway-user', 'X-Shizhen-Origin' => 'gateway-token'];
        $home = http_request($appPort, 'GET', '/', ['headers' => $headers]);
        t_same(200, $home['status']);
        t_contains('gateway-user', $home['body']);
        t_contains('href="/logout"', $home['body']);
        $api = http_request($appPort, 'GET', '/api/items', ['headers' => $headers]);
        t_same(200, $api['status']);
        t_same(true, json_body($api)['ok']);

        $forged = http_request($appPort, 'GET', '/api/items', ['headers' => ['X-Auth-User' => 'evil']]);
        t_same(403, $forged['status']);
        t_same('invalid gateway token', json_body($forged)['error']);
        $forgedPage = http_request($appPort, 'GET', '/', ['headers' => ['X-Auth-User' => 'evil']]);
        t_same(302, $forgedPage['status']);
        t_same('/login?next=%2F', $forgedPage['headers']['location'] ?? null);
        t_same(403, http_request($appPort, 'GET', '/api/items', ['headers' => ['X-Auth-User' => 'evil', 'X-Shizhen-Origin' => 'wrong']])['status']);

        $flow = oidc_login_flow($appPort, $mockPort);
        t_same(302, $flow['callback']['status']);
        $token = oidc_cookie_value($flow['callback'], 'sz_session');
        t_assert(is_string($token) && $token !== '', 'session token');
        $both = http_request($appPort, 'GET', '/', [
            'headers' => ['Cookie' => 'sz_session=' . $token] + $headers,
        ]);
        t_same(200, $both['status']);
        t_contains('alice', $both['body']);
        t_assert(!str_contains($both['body'], 'gateway-user'), 'local session must win over headers');
    });

    // Second app server: empty allowed_subjects, custom cookie name, forced
    // Secure, custom TTL, and no origin_token (bare X-Auth-User must fail).
    $app2Port = find_free_port($appPort + 1);
    $app2 = start_test_server($root, $app2Port, [
        'SHIZHEN_OIDC_ISSUER' => $issuer,
        'SHIZHEN_OIDC_CLIENT_ID' => 'shizhen-test',
        'SHIZHEN_OIDC_CLIENT_SECRET' => 'test-secret',
        'SHIZHEN_OIDC_REDIRECT_URI' => 'http://127.0.0.1:' . $app2Port . '/oidc/callback',
        'SHIZHEN_SESSION_COOKIE' => 'custom_sess',
        'SHIZHEN_SESSION_COOKIE_SECURE' => '1',
        'SHIZHEN_SESSION_TTL' => '691200',
    ]);
    $servers[] = $app2;

    test_case('empty allowed_subjects accepts any user; cookie options are configurable', function () use ($app2Port, $mockPort, $app2, $mockState): void {
        oidc_control($mockState ?? '', ['sub' => 'someone-else', 'preferred_username' => 'bob', 'name' => 'Bob']);
        $flow = oidc_login_flow($app2Port, $mockPort);
        t_same(302, $flow['callback']['status'], 'empty allowed_subjects accepts any sub');
        $line = oidc_cookie_line($flow['callback'], 'custom_sess');
        t_assert($line !== null, 'custom cookie name');
        t_assert(preg_match('/;\s*Secure(?:;|$)/i', $line) === 1, 'secure override sets Secure');
        t_assert(preg_match('/HttpOnly/i', $line) === 1, 'custom cookie HttpOnly');
        t_assert(preg_match('/SameSite=Lax/i', $line) === 1, 'custom cookie SameSite=Lax');
        t_assert(preg_match('/Path=\//i', $line) === 1, 'custom cookie Path=/');
        $token = oidc_cookie_value($flow['callback'], 'custom_sess');
        $pdo = oidc_pdo($app2);
        $row = $pdo->query('SELECT * FROM sessions')->fetch();
        t_same(hash('sha256', (string)$token), $row['token_hash']);
        t_same('bob', $row['user']);
        t_same(691200, (int)$row['expires_at'] - (int)$row['created_at'], 'custom TTL');

        $bare = http_request($app2Port, 'GET', '/api/items', ['headers' => ['X-Auth-User' => 'bob']]);
        t_same(401, $bare['status']);
        t_same('authentication required', json_body($bare)['error']);
        $barePage = http_request($app2Port, 'GET', '/', ['headers' => ['X-Auth-User' => 'bob']]);
        t_same(302, $barePage['status']);
        t_same('/login?next=%2F', $barePage['headers']['location'] ?? null);
        oidc_control($mockState ?? '', []);
    });

    // Gateway-mode server: headers only, legacy logout link, no local sessions.
    $gwPort = find_free_port($app2Port + 1);
    $gwServer = start_test_server($root, $gwPort, [
        'SHIZHEN_AUTH_MODE' => 'gateway',
        'SHIZHEN_ORIGIN_TOKEN' => 'gateway-token',
    ]);
    $servers[] = $gwServer;

    test_case('gateway mode uses headers only and legacy logout link', function () use ($gwPort): void {
        $headers = ['X-Auth-User' => 'legacy', 'X-Shizhen-Origin' => 'gateway-token'];
        $home = http_request($gwPort, 'GET', '/', ['headers' => $headers]);
        t_same(200, $home['status']);
        t_contains('legacy', $home['body']);
        t_contains('href="/_auth/logout"', $home['body']);
        t_assert(!str_contains($home['body'], 'href="/logout"'), 'gateway mode must not link to local /logout');
        t_same(200, http_request($gwPort, 'GET', '/api/items', ['headers' => $headers])['status']);

        $login = http_request($gwPort, 'GET', '/login');
        t_same(302, $login['status']);
        t_same('/_auth/login', $login['headers']['location'] ?? null);
        $logout = http_request($gwPort, 'GET', '/logout');
        t_same(302, $logout['status']);
        t_same('/_auth/logout', $logout['headers']['location'] ?? null);

        t_same(401, http_request($gwPort, 'GET', '/api/items')['status']);
        t_same(403, http_request($gwPort, 'GET', '/api/items', ['headers' => ['X-Auth-User' => 'legacy']])['status']);
        $page = http_request($gwPort, 'GET', '/admin');
        t_same(302, $page['status']);
        t_same('/login?next=%2Fadmin', $page['headers']['location'] ?? null);
    });
} finally {
    foreach ($servers as $server) {
        stop_test_server($server);
    }
    if ($mockServer !== null) {
        stop_test_server($mockServer);
    }
    remove_tree($mockState);
}

exit(t_finish('oidc'));
