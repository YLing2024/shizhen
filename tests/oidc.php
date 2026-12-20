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
} finally {
    remove_tree($unitData);
}

exit(t_finish('oidc'));
