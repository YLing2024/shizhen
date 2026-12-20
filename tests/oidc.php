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

exit(t_finish('oidc'));
