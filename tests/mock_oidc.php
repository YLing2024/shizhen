<?php
/**
 * Minimal local OpenID Provider used by tests/oidc.php.
 *
 * Implements discovery, authorize, token (PKCE S256 + client_secret_post),
 * JWKS and an ES256-signed id_token. State (EC key, control overrides,
 * authorization codes, hit counters) lives under $MOCK_OIDC_STATE; it never
 * touches the network and only listens on 127.0.0.1 via the test server.
 */
declare(strict_types=1);

$stateDir = getenv('MOCK_OIDC_STATE');
if (!is_string($stateDir) || $stateDir === '' || !is_dir($stateDir)) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'mock state missing';
    exit;
}

/** Sends a JSON response and exits. */
function mock_oidc_json(int $status, array $data): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

/** Base64url-encodes without padding. */
function mock_oidc_b64url(string $bytes): string
{
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}

/** Converts a DER ECDSA signature into 64-byte raw R||S for JWS. */
function mock_oidc_der_to_raw(string $der): string
{
    $pos = 1;
    $len = strlen($der);
    $read = static function (string $data, int &$p, int $limit): int {
        $b = ord($data[$p++]);
        if ($b < 0x80) {
            return $b;
        }
        $n = $b & 0x7F;
        $v = 0;
        for ($i = 0; $i < $n; $i++) {
            $v = ($v << 8) | ord($data[$p++]);
        }
        return $v;
    };
    $seq = $read($der, $pos, $len);
    $parts = [];
    for ($i = 0; $i < 2; $i++) {
        if (ord($der[$pos++]) !== 0x02) {
            throw new RuntimeException('bad DER');
        }
        $n = $read($der, $pos, $len);
        $part = ltrim(substr($der, $pos, $n), "\x00");
        $pos += $n;
        $parts[] = str_pad($part, 32, "\x00", STR_PAD_LEFT);
    }
    return $parts[0] . $parts[1];
}

/** Increments a named hit counter under the state directory and returns it. */
function mock_oidc_bump(string $stateDir, string $name): int
{
    $file = $stateDir . '/hit-' . $name;
    $fp = fopen($file, 'c+');
    if ($fp === false) {
        return 0;
    }
    flock($fp, LOCK_EX);
    $raw = stream_get_contents($fp);
    $n = is_string($raw) ? (int)trim($raw) : 0;
    $n++;
    rewind($fp);
    ftruncate($fp, 0);
    fwrite($fp, (string)$n);
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
    return $n;
}

/** Loads a JSON state file as an array (empty on missing/corrupt). */
function mock_oidc_read(string $path): array
{
    $raw = @file_get_contents($path);
    $data = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
    return is_array($data) ? $data : [];
}

/** Persists a JSON state file. */
function mock_oidc_write(string $path, array $data): void
{
    file_put_contents($path, (string)json_encode($data, JSON_UNESCAPED_SLASHES), LOCK_EX);
}

$privatePem = @file_get_contents($stateDir . '/private.pem');
$privateKey = is_string($privatePem) ? openssl_pkey_get_private($privatePem) : false;
if ($privateKey === false) {
    mock_oidc_json(500, ['error' => 'server_error', 'error_description' => 'key missing']);
}
$cfg = mock_oidc_read($stateDir . '/config.json');
$clientId = (string)($cfg['client_id'] ?? 'shizhen-test');
$clientSecret = (string)($cfg['client_secret'] ?? 'test-secret');
$uriPath = parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$path = is_string($uriPath) ? rawurldecode($uriPath) : '/';
$host = (string)($_SERVER['HTTP_HOST'] ?? '127.0.0.1');
$issuer = 'http://' . $host;

$details = openssl_pkey_get_details($privateKey);
$ec = is_array($details) && isset($details['ec']) && is_array($details['ec']) ? $details['ec'] : [];
if (!isset($ec['x'], $ec['y'])) {
    mock_oidc_json(500, ['error' => 'server_error', 'error_description' => 'key invalid']);
}
$jwk = [
    'kty' => 'EC', 'crv' => 'P-256', 'use' => 'sig', 'alg' => 'ES256', 'kid' => 'test-key-1',
    'x' => mock_oidc_b64url($ec['x']),
    'y' => mock_oidc_b64url($ec['y']),
];

if ($path === '/.well-known/openid-configuration') {
    mock_oidc_json(200, [
        'issuer' => $issuer,
        'authorization_endpoint' => $issuer . '/authorize',
        'token_endpoint' => $issuer . '/token',
        'userinfo_endpoint' => $issuer . '/userinfo',
        'jwks_uri' => $issuer . '/jwks.json',
        'end_session_endpoint' => $issuer . '/end_session',
        'response_types_supported' => ['code'],
        'grant_types_supported' => ['authorization_code', 'refresh_token'],
        'code_challenge_methods_supported' => ['S256'],
        'token_endpoint_auth_methods_supported' => ['client_secret_basic', 'client_secret_post', 'none'],
        'id_token_signing_alg_values_supported' => ['ES256'],
        'scopes_supported' => ['openid', 'profile'],
        'claims_supported' => [
            'sub', 'iss', 'aud', 'exp', 'iat', 'jti', 'auth_time', 'nonce',
            'preferred_username', 'name', 'sid', 'remember',
        ],
    ]);
}

if ($path === '/jwks.json') {
    mock_oidc_bump($stateDir, 'jwks');
    mock_oidc_json(200, ['keys' => [$jwk]]);
}

if ($path === '/authorize') {
    mock_oidc_bump($stateDir, 'authorize');
    $params = $_GET;
    $required = ['client_id', 'redirect_uri', 'state', 'nonce', 'code_challenge'];
    foreach ($required as $key) {
        if (!is_string($params[$key] ?? null) || $params[$key] === '') {
            mock_oidc_json(400, ['error' => 'invalid_request', 'error_description' => 'missing ' . $key]);
        }
    }
    if (($params['response_type'] ?? '') !== 'code' || ($params['client_id'] ?? '') !== $clientId
        || ($params['code_challenge_method'] ?? '') !== 'S256'
    ) {
        mock_oidc_json(400, ['error' => 'invalid_request', 'error_description' => 'bad authorization request']);
    }
    $code = bin2hex(random_bytes(16));
    $codes = mock_oidc_read($stateDir . '/codes.json');
    $codes[$code] = [
        'client_id' => $clientId,
        'redirect_uri' => (string)$params['redirect_uri'],
        'nonce' => (string)$params['nonce'],
        'challenge' => (string)$params['code_challenge'],
        'created_at' => time(),
    ];
    mock_oidc_write($stateDir . '/codes.json', $codes);
    $sep = str_contains((string)$params['redirect_uri'], '?') ? '&' : '?';
    $location = (string)$params['redirect_uri'] . $sep
        . http_build_query(['code' => $code, 'state' => (string)$params['state']], '', '&', PHP_QUERY_RFC3986);
    http_response_code(302);
    header('Cache-Control: no-store');
    header('Location: ' . $location);
    exit;
}

if ($path === '/token') {
    mock_oidc_bump($stateDir, 'token');
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        mock_oidc_json(405, ['error' => 'invalid_request', 'error_description' => 'POST required']);
    }
    $in = $_POST;
    if ($in === []) {
        parse_str((string)file_get_contents('php://input'), $in);
    }
    $code = is_string($in['code'] ?? null) ? $in['code'] : '';
    $codes = mock_oidc_read($stateDir . '/codes.json');
    $entry = is_array($codes[$code] ?? null) ? $codes[$code] : null;
    if ($entry === null) {
        mock_oidc_json(400, ['error' => 'invalid_grant', 'error_description' => 'unknown code']);
    }
    $verifier = is_string($in['code_verifier'] ?? null) ? $in['code_verifier'] : '';
    $challenge = mock_oidc_b64url(hash('sha256', $verifier, true));
    if (($in['grant_type'] ?? '') !== 'authorization_code'
        || ($in['client_id'] ?? '') !== $entry['client_id']
        || ($in['client_secret'] ?? '') !== $clientSecret
        || ($in['redirect_uri'] ?? '') !== $entry['redirect_uri']
        || $verifier === ''
        || !hash_equals((string)$entry['challenge'], $challenge)
    ) {
        mock_oidc_json(400, ['error' => 'invalid_grant', 'error_description' => 'token request rejected']);
    }
    unset($codes[$code]);
    mock_oidc_write($stateDir . '/codes.json', $codes);

    $control = mock_oidc_read($stateDir . '/control.json');
    $mode = is_string($control['mode'] ?? null) ? $control['mode'] : 'ok';
    $now = time();
    $claims = [
        'iss' => is_string($control['issuer'] ?? null) ? $control['issuer'] : $issuer,
        'aud' => is_string($control['audience'] ?? null) ? $control['audience'] : $entry['client_id'],
        'sub' => is_string($control['sub'] ?? null) ? $control['sub'] : 'user-123',
        'exp' => $now + (isset($control['exp_offset']) ? (int)$control['exp_offset'] : 300),
        'iat' => $now,
        'auth_time' => $now - 5,
        'jti' => bin2hex(random_bytes(8)),
        'nonce' => is_string($control['nonce'] ?? null) ? $control['nonce'] : (string)$entry['nonce'],
        'sid' => 'mock-sid-1',
        'remember' => true,
    ];
    $preferred = array_key_exists('preferred_username', $control) ? $control['preferred_username'] : 'alice';
    $name = array_key_exists('name', $control) ? $control['name'] : 'Alice';
    if (is_string($preferred) && $preferred !== '') {
        $claims['preferred_username'] = $preferred;
    }
    if (is_string($name) && $name !== '') {
        $claims['name'] = $name;
    }
    $kid = is_string($control['kid'] ?? null) ? $control['kid'] : 'test-key-1';
    $header = ['alg' => 'ES256', 'typ' => 'JWT', 'kid' => $kid];
    if ($mode === 'bad_alg') {
        $header['alg'] = 'HS256';
    }
    $input = mock_oidc_b64url((string)json_encode($header, JSON_UNESCAPED_SLASHES))
        . '.' . mock_oidc_b64url((string)json_encode($claims, JSON_UNESCAPED_SLASHES));
    if ($mode === 'bad_alg') {
        $signature = hash_hmac('sha256', $input, 'mock-secret', true);
    } else {
        openssl_sign($input, $der, $privateKey, OPENSSL_ALGO_SHA256);
        $signature = mock_oidc_der_to_raw($der);
        if ($mode === 'bad_signature') {
            $signature[0] = chr(ord($signature[0]) ^ 0xFF);
        }
    }
    $idToken = $input . '.' . mock_oidc_b64url($signature);
    mock_oidc_json(200, [
        'access_token' => 'mock-access-' . bin2hex(random_bytes(8)),
        'token_type' => 'Bearer',
        'expires_in' => 300,
        'refresh_token' => 'mock-refresh-' . bin2hex(random_bytes(8)),
        'id_token' => $idToken,
    ]);
}

if ($path === '/userinfo' || $path === '/end_session') {
    mock_oidc_json(200, []);
}

mock_oidc_json(404, ['error' => 'not_found']);
