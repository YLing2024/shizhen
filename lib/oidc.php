<?php
/**
 * OIDC authorization-code client for direct hosting (no Composer; ext-curl
 * preferred, PHP stream fallback only when ext-curl is unavailable).
 *
 * /login starts a PKCE(S256) flow; /oidc/callback exchanges the code, verifies
 * the ES256 id_token against a cached JWKS file under data/, enforces
 * iss/aud/exp/nonce/allowed_subjects, then creates a local session. State,
 * nonce and code_verifier live only in the native PHP session and are consumed
 * once. Failures log fixed server-side reasons and show a generic 401 page;
 * tokens, client secrets and stack traces are never logged or echoed.
 */
declare(strict_types=1);

if (!defined('SHIZHEN')) {
    http_response_code(404);
    exit;
}

/** Maximum bytes accepted for an HTTP response body from the provider (4 MiB). */
const SZ_OIDC_MAX_RESPONSE = 4 * 1024 * 1024;

/**
 * Installs or clears the process-local HTTP transport override for tests.
 *
 * The callable receives (method, url, headers, body) and must return
 * ['status'=>int, 'body'=>string, 'error'=>string]. Passing null restores
 * the real ext-curl transport. Production code never sets this.
 *
 * @param ?callable $transport Test double or null.
 */
function sz_oidc_set_http_transport(?callable $transport): void
{
    if ($transport === null) {
        unset($GLOBALS['__sz_oidc_http_transport']);
        return;
    }
    $GLOBALS['__sz_oidc_http_transport'] = $transport;
}

/**
 * Performs an outbound OIDC HTTP request (ext-curl, or a PHP stream
 * fallback when curl is missing; redirects are never followed).
 *
 * @param string      $method  GET or POST.
 * @param string      $url     Absolute http(s) endpoint from config/discovery.
 * @param list<string> $headers Raw header lines (no CRLF).
 * @param ?string     $body    Form-encoded body for POST (null/empty for none).
 * @return array{status:int,body:string,error:string} error is '' on transport success.
 */
function sz_oidc_http_request(string $method, string $url, array $headers = [], ?string $body = null): array
{
    $method = strtoupper($method);
    $override = $GLOBALS['__sz_oidc_http_transport'] ?? null;
    if (is_callable($override)) {
        try {
            $res = $override($method, $url, $headers, $body);
        } catch (Throwable $e) {
            error_log('shizhen oidc transport override failed');
            return ['status' => 0, 'body' => '', 'error' => 'transport exception'];
        }
        if (!is_array($res)) {
            return ['status' => 0, 'body' => '', 'error' => 'transport invalid response'];
        }
        return [
            'status' => (int)($res['status'] ?? 0),
            'body' => is_string($res['body'] ?? null) ? substr($res['body'], 0, SZ_OIDC_MAX_RESPONSE) : '',
            'error' => is_string($res['error'] ?? null) ? $res['error'] : '',
        ];
    }
    if ($method !== 'GET' && $method !== 'POST') {
        return ['status' => 0, 'body' => '', 'error' => 'unsupported method'];
    }
    $cleanHeaders = [];
    foreach ($headers as $header) {
        if (is_string($header) && !preg_match('/[\r\n]/', $header)) {
            $cleanHeaders[] = $header;
        }
    }
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        if ($ch === false) {
            return ['status' => 0, 'body' => '', 'error' => 'curl init failed'];
        }
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT => 'shizhen-oidc/1',
            CURLOPT_HTTPHEADER => $cleanHeaders,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        ];
        if ($method === 'GET') {
            $opts[CURLOPT_HTTPGET] = true;
        } else {
            $opts[CURLOPT_POST] = true;
            $opts[CURLOPT_POSTFIELDS] = $body ?? '';
        }
        if (!curl_setopt_array($ch, $opts)) {
            curl_close($ch);
            return ['status' => 0, 'body' => '', 'error' => 'curl setup failed'];
        }
        $raw = curl_exec($ch);
        if ($raw === false) {
            $err = curl_error($ch);
            curl_close($ch);
            return ['status' => 0, 'body' => '', 'error' => $err !== '' ? $err : 'curl request failed'];
        }
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return ['status' => $status, 'body' => substr((string)$raw, 0, SZ_OIDC_MAX_RESPONSE), 'error' => ''];
    }
    // Platform fallback for hosts without ext-curl (the target shared host
    // has curl, so production uses it above). PHP streams may be disabled by
    // allow_url_fopen; in that case we fail closed with a transport error.
    if (!sz_oidc_valid_endpoint($url)) {
        return ['status' => 0, 'body' => '', 'error' => 'invalid endpoint url'];
    }
    $http = [
        'method' => $method,
        'header' => implode("\r\n", $cleanHeaders) . "\r\nConnection: close\r\n",
        'ignore_errors' => true,
        'follow_location' => 0,
        'timeout' => 10,
        'protocol_version' => 1.1,
    ];
    if ($method === 'POST') {
        $http['content'] = $body ?? '';
        $http['header'] .= "Content-Length: " . strlen($body ?? '') . "\r\n";
    }
    $context = stream_context_create([
        'http' => $http,
        'ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'allow_self_signed' => false,
        ],
    ]);
    error_clear_last();
    $raw = @file_get_contents($url, false, $context, 0, SZ_OIDC_MAX_RESPONSE + 1);
    $rawHeaders = $http_response_header ?? [];
    if ($raw === false || !is_array($rawHeaders) || $rawHeaders === []) {
        $message = error_get_last()['message'] ?? 'stream request failed';
        return ['status' => 0, 'body' => '', 'error' => $message];
    }
    $status = 0;
    if (preg_match('#^HTTP/\S+\s+(\d+)#', (string)$rawHeaders[0], $m) === 1) {
        $status = (int)$m[1];
    }
    return ['status' => $status, 'body' => substr((string)$raw, 0, SZ_OIDC_MAX_RESPONSE), 'error' => ''];
}

/** Base64url encoding without padding (RFC 4648 §5), used for PKCE/JWT parts. */
function sz_oidc_b64url_encode(string $bytes): string
{
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}

/**
 * Strict base64url decoding for JWT/PKCE segments.
 * Returns null on invalid alphabet/padding/length so malformed tokens fail closed.
 */
function sz_oidc_b64url_decode(string $encoded): ?string
{
    if ($encoded === '' || preg_match('/[^A-Za-z0-9_-]/', $encoded)) {
        return null;
    }
    $pad = strlen($encoded) % 4;
    if ($pad === 1) {
        return null;
    }
    $decoded = base64_decode(strtr($encoded, '-_', '+/') . str_repeat('=', (4 - $pad) % 4), true);
    return is_string($decoded) ? $decoded : null;
}

/**
 * Encodes a 64-byte raw ES256 signature (R||S) as ASN.1 DER for openssl_verify.
 *
 * @param string $raw 64-byte raw signature.
 * @return string DER ECDSA signature.
 * @throws InvalidArgumentException When the raw signature length is not 64.
 */
function sz_oidc_ecdsa_raw_to_der(string $raw): string
{
    if (strlen($raw) !== 64) {
        throw new InvalidArgumentException('ES256 signature must be 64 bytes');
    }
    $parts = [];
    foreach ([substr($raw, 0, 32), substr($raw, 32, 32)] as $part) {
        $part = ltrim($part, "\x00");
        if ($part === '') {
            $part = "\x00";
        }
        if ((ord($part[0]) & 0x80) !== 0) {
            $part = "\x00" . $part;
        }
        $parts[] = "\x02" . chr(strlen($part)) . $part;
    }
    $seq = $parts[0] . $parts[1];
    return "\x30" . chr(strlen($seq)) . $seq;
}

/**
 * Converts an ASN.1 DER ECDSA P-256 signature back to 64-byte R||S.
 * Used by tests and key diagnostics; returns null on malformed DER.
 */
function sz_oidc_ecdsa_der_to_raw(string $der): ?string
{
    $len = strlen($der);
    if ($len < 8 || ord($der[0]) !== 0x30) {
        return null;
    }
    $readLen = static function (string $data, int &$pos, int $limit): ?int {
        if ($pos >= $limit) {
            return null;
        }
        $b = ord($data[$pos++]);
        if ($b < 0x80) {
            return $b;
        }
        $bytes = $b & 0x7F;
        if ($bytes < 1 || $bytes > 4 || $pos + $bytes > $limit) {
            return null;
        }
        $value = 0;
        for ($i = 0; $i < $bytes; $i++) {
            $value = ($value << 8) | ord($data[$pos++]);
        }
        return $value;
    };
    $pos = 1;
    $seqLen = $readLen($der, $pos, $len);
    if ($seqLen === null || $pos + $seqLen !== $len) {
        return null;
    }
    $rawParts = [];
    for ($i = 0; $i < 2; $i++) {
        if ($pos >= $len || ord($der[$pos]) !== 0x02) {
            return null;
        }
        $pos++;
        $partLen = $readLen($der, $pos, $len);
        if ($partLen === null || $partLen < 1 || $pos + $partLen > $len) {
            return null;
        }
        $part = substr($der, $pos, $partLen);
        $pos += $partLen;
        $part = ltrim($part, "\x00");
        if (strlen($part) > 32) {
            return null;
        }
        $rawParts[] = str_pad($part, 32, "\x00", STR_PAD_LEFT);
    }
    if ($pos !== $len) {
        return null;
    }
    return $rawParts[0] . $rawParts[1];
}

/**
 * Builds the uncompressed P-256 SPKI PEM from a JWK.
 * Rejects non-EC keys, non-P-256 curves and coordinates that are not 32 bytes.
 *
 * @param array<string,mixed> $jwk Public JWK from /jwks.json.
 * @return ?string PEM public key or null when unsupported/invalid.
 */
function sz_oidc_jwk_to_pem(array $jwk): ?string
{
    if (($jwk['kty'] ?? null) !== 'EC' || ($jwk['crv'] ?? null) !== 'P-256') {
        return null;
    }
    $x = is_string($jwk['x'] ?? null) ? sz_oidc_b64url_decode($jwk['x']) : null;
    $y = is_string($jwk['y'] ?? null) ? sz_oidc_b64url_decode($jwk['y']) : null;
    if ($x === null || $y === null || strlen($x) !== 32 || strlen($y) !== 32) {
        return null;
    }
    $prefix = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200');
    if ($prefix === false) {
        return null;
    }
    $der = $prefix . "\x04" . $x . $y;
    return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
}

/**
 * Verifies an ES256 JWS signature (SHA-256 + P-256) against one JWK.
 * Returns false on any cryptographic/format failure; never throws for bad data.
 */
function sz_oidc_verify_es256(string $signingInput, string $rawSignature, array $jwk): bool
{
    if (!function_exists('openssl_verify') || strlen($rawSignature) !== 64) {
        return false;
    }
    $pem = sz_oidc_jwk_to_pem($jwk);
    if ($pem === null) {
        return false;
    }
    try {
        $der = sz_oidc_ecdsa_raw_to_der($rawSignature);
    } catch (InvalidArgumentException $e) {
        return false;
    }
    $key = @openssl_pkey_get_public($pem);
    if ($key === false) {
        return false;
    }
    $ok = @openssl_verify($signingInput, $der, $key, OPENSSL_ALGO_SHA256);
    return $ok === 1;
}

/**
 * Decodes a compact JWS into header/payload/signature parts without verifying.
 *
 * @param string $jwt Compact JWT string.
 * @return array{header:array<string,mixed>,payload:array<string,mixed>,signing_input:string,signature:string}
 * @throws RuntimeException When the token is malformed; messages are fixed and safe to log.
 */
function sz_oidc_decode_jwt(string $jwt): array
{
    $parts = explode('.', $jwt);
    if (count($parts) !== 3) {
        throw new RuntimeException('id_token malformed');
    }
    $headerRaw = sz_oidc_b64url_decode($parts[0]);
    $payloadRaw = sz_oidc_b64url_decode($parts[1]);
    $signature = sz_oidc_b64url_decode($parts[2]);
    if ($headerRaw === null || $payloadRaw === null || $signature === null) {
        throw new RuntimeException('id_token encoding invalid');
    }
    $header = json_decode($headerRaw, true);
    $payload = json_decode($payloadRaw, true);
    if (!is_array($header) || !is_array($payload)) {
        throw new RuntimeException('id_token json invalid');
    }
    return [
        'header' => $header,
        'payload' => $payload,
        'signing_input' => $parts[0] . '.' . $parts[1],
        'signature' => $signature,
    ];
}

/** Returns the absolute path of the JWKS cache file under data/. */
function sz_oidc_jwks_path(): string
{
    return SZ_DATA . '/oidc-jwks.json';
}

/**
 * Returns the provider JWKS keys, using a cached data/ file with TTL.
 *
 * Cache format: {fetched_at, jwks_uri, keys}. Fresh cache is reused only when
 * jwks_uri matches; stale/corrupt/missing cache refetches via ext-curl and
 * atomically replaces the file. A forced refresh bypasses the cache (unknown
 * kid / key rotation). Network/status failures throw fixed safe messages.
 *
 * @param string $jwksUri     JWKS endpoint from discovery.
 * @param bool   $forceRefresh Ignore fresh cache (single retry on kid miss).
 * @param ?int   $now         Unix seconds override for deterministic tests.
 * @return list<array<string,mixed>> JWK entries.
 */
function sz_oidc_jwks(string $jwksUri, bool $forceRefresh = false, ?int $now = null): array
{
    $now ??= time();
    $ttl = sz_oidc_config()['jwks_ttl'];
    $path = sz_oidc_jwks_path();
    sz_ensure_dirs();
    if (!$forceRefresh && is_file($path)) {
        $cachedRaw = @file_get_contents($path);
        $cached = is_string($cachedRaw) ? json_decode($cachedRaw, true) : null;
        if (is_array($cached)
            && ($cached['jwks_uri'] ?? null) === $jwksUri
            && is_array($cached['keys'] ?? null)
            && isset($cached['fetched_at']) && is_int($cached['fetched_at'])
            && $cached['fetched_at'] <= $now
            && ($now - $cached['fetched_at']) < $ttl
        ) {
            $keys = [];
            foreach ($cached['keys'] as $key) {
                if (is_array($key)) {
                    $keys[] = $key;
                }
            }
            if ($keys !== []) {
                return $keys;
            }
        }
    }
    $res = sz_oidc_http_request('GET', $jwksUri, ['Accept: application/json']);
    if ($res['error'] !== '') {
        throw new RuntimeException('jwks transport failed');
    }
    if ($res['status'] !== 200) {
        throw new RuntimeException('jwks http ' . $res['status']);
    }
    $doc = json_decode($res['body'], true);
    if (!is_array($doc) || !is_array($doc['keys'] ?? null)) {
        throw new RuntimeException('jwks malformed');
    }
    $keys = [];
    foreach ($doc['keys'] as $key) {
        if (is_array($key)) {
            $keys[] = $key;
        }
    }
    if ($keys === []) {
        throw new RuntimeException('jwks empty');
    }
    $payload = json_encode(['fetched_at' => $now, 'jwks_uri' => $jwksUri, 'keys' => $keys], JSON_UNESCAPED_SLASHES);
    if (is_string($payload)) {
        $tmp = $path . '.tmp.' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $payload, LOCK_EX) !== false) {
            if (!@rename($tmp, $path)) {
                @unlink($tmp);
                error_log('shizhen oidc: cannot replace jwks cache file');
            }
        } else {
            error_log('shizhen oidc: cannot write jwks cache temp file');
        }
    }
    return $keys;
}

/**
 * Validates required id_token claims against expected values.
 *
 * Checks iss exact match, aud (string or array) contains client_id, azp when
 * present equals client_id, exp with clock skew (accepts up to exp+skew),
 * nonce constant-time match, sub non-empty, and nbf when present. Throws a
 * RuntimeException with a fixed reason; never includes token contents.
 *
 * @param array<string,mixed> $claims   Decoded id_token payload.
 * @param array{issuer:string,client_id:string,nonce:string} $expected Expected values.
 * @param ?int                $now      Unix seconds override for tests.
 * @param int                 $skew     Allowed clock skew in seconds.
 */
function sz_oidc_validate_claims(array $claims, array $expected, ?int $now = null, int $skew = SZ_OIDC_CLOCK_SKEW): void
{
    $now ??= time();
    $issuer = (string)($expected['issuer'] ?? '');
    $clientId = (string)($expected['client_id'] ?? '');
    $nonce = (string)($expected['nonce'] ?? '');
    if ($issuer === '' || $clientId === '' || $nonce === '') {
        throw new RuntimeException('expected claims incomplete');
    }
    $iss = $claims['iss'] ?? null;
    if (!is_string($iss) || !hash_equals($issuer, $iss)) {
        throw new RuntimeException('id_token iss mismatch');
    }
    $aud = $claims['aud'] ?? null;
    $audOk = false;
    if (is_string($aud)) {
        $audOk = hash_equals($clientId, $aud);
    } elseif (is_array($aud)) {
        foreach ($aud as $entry) {
            if (is_string($entry) && hash_equals($clientId, $entry)) {
                $audOk = true;
                break;
            }
        }
    }
    if (!$audOk) {
        throw new RuntimeException('id_token aud mismatch');
    }
    if (isset($claims['azp']) && (!is_string($claims['azp']) || !hash_equals($clientId, $claims['azp']))) {
        throw new RuntimeException('id_token azp mismatch');
    }
    $exp = $claims['exp'] ?? null;
    if ((!is_int($exp) && !is_float($exp)) || !is_finite((float)$exp)) {
        throw new RuntimeException('id_token exp invalid');
    }
    if ($now > $exp + $skew) {
        throw new RuntimeException('id_token expired');
    }
    $tokenNonce = $claims['nonce'] ?? null;
    if (!is_string($tokenNonce) || !hash_equals($nonce, $tokenNonce)) {
        throw new RuntimeException('id_token nonce mismatch');
    }
    $sub = $claims['sub'] ?? null;
    if (!is_string($sub) || trim($sub) === '' || strlen($sub) > 512) {
        throw new RuntimeException('id_token sub missing');
    }
    if (isset($claims['nbf'])) {
        $nbf = $claims['nbf'];
        if ((!is_int($nbf) && !is_float($nbf)) || !is_finite((float)$nbf)) {
            throw new RuntimeException('id_token nbf invalid');
        }
        if ($now + $skew < $nbf) {
            throw new RuntimeException('id_token not yet valid');
        }
    }
}

/**
 * Verifies an id_token signature and claims and returns its payload.
 *
 * Requires alg=ES256, resolves keys from the JWKS cache, retries once with a
 * forced refresh when the header kid is unknown (rotation), and only then
 * validates claims. Throws fixed-message RuntimeException on any failure.
 *
 * @param string $idToken  Compact JWS from the token endpoint.
 * @param string $jwksUri  JWKS endpoint from discovery.
 * @param array{issuer:string,client_id:string,nonce:string} $expected Expected claims.
 * @param ?int   $now      Unix seconds override for tests.
 * @param int    $skew     Allowed clock skew in seconds.
 * @return array<string,mixed> Verified claims.
 */
function sz_oidc_verify_id_token(
    string $idToken,
    string $jwksUri,
    array $expected,
    ?int $now = null,
    int $skew = SZ_OIDC_CLOCK_SKEW
): array {
    $now ??= time();
    $jwt = sz_oidc_decode_jwt($idToken);
    if (($jwt['header']['alg'] ?? '') !== 'ES256') {
        throw new RuntimeException('id_token alg unsupported');
    }
    if (strlen($jwt['signature']) !== 64) {
        throw new RuntimeException('id_token signature malformed');
    }
    $kid = $jwt['header']['kid'] ?? null;
    if ($kid !== null && !is_string($kid)) {
        throw new RuntimeException('id_token kid invalid');
    }
    $verifyWith = static function (array $keys) use ($jwt, $kid): array {
        $kidSeen = false;
        $candidates = [];
        foreach ($keys as $key) {
            if (!is_array($key) || ($key['kty'] ?? '') !== 'EC' || ($key['crv'] ?? '') !== 'P-256') {
                continue;
            }
            if (isset($key['use']) && $key['use'] !== 'sig') {
                continue;
            }
            if ($kid !== null) {
                if (isset($key['kid']) && $key['kid'] === $kid) {
                    $kidSeen = true;
                    $candidates[] = $key;
                }
            } else {
                $kidSeen = true;
                $candidates[] = $key;
            }
        }
        foreach ($candidates as $key) {
            if (sz_oidc_verify_es256($jwt['signing_input'], $jwt['signature'], $key)) {
                return [true, $kidSeen];
            }
        }
        return [false, $kidSeen];
    };
    $keys = sz_oidc_jwks($jwksUri, false, $now);
    [$ok, $kidSeen] = $verifyWith($keys);
    if (!$ok && !$kidSeen) {
        $keys = sz_oidc_jwks($jwksUri, true, $now);
        [$ok] = $verifyWith($keys);
    }
    if (!$ok) {
        throw new RuntimeException('id_token signature invalid');
    }
    sz_oidc_validate_claims($jwt['payload'], $expected, $now, $skew);
    return $jwt['payload'];
}

/**
 * Picks the display/user identifier from verified claims.
 *
 * Priority: preferred_username, then name, then sub. Trims whitespace,
 * strips control characters and caps at 128 UTF-8 characters.
 *
 * @param array<string,mixed> $claims Verified id_token claims.
 * @return string Non-empty sanitised identifier.
 * @throws RuntimeException When no usable claim exists.
 */
function sz_oidc_identity_from_claims(array $claims): string
{
    foreach (['preferred_username', 'name', 'sub'] as $key) {
        $value = $claims[$key] ?? null;
        if (!is_string($value)) {
            continue;
        }
        $value = trim($value);
        $value = preg_replace('/[\x00-\x1F\x7F]/', '', $value) ?? '';
        if ($value === '') {
            continue;
        }
        if (sz_strlen($value) > 128) {
            $value = sz_substr($value, 0, 128);
        }
        return $value;
    }
    throw new RuntimeException('identity claim missing');
}

/**
 * Checks that an endpoint URL from discovery is an absolute http(s) URL.
 * Guards against file:// or malformed endpoints being passed to curl.
 */
function sz_oidc_valid_endpoint(mixed $url): bool
{
    if (!is_string($url) || $url === '') {
        return false;
    }
    $parts = parse_url($url);
    if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
        return false;
    }
    return in_array(strtolower((string)$parts['scheme']), ['http', 'https'], true);
}

/**
 * Fetches and validates OpenID Provider discovery metadata.
 *
 * Requires issuer match and absolute http(s) authorization/token/jwks URLs.
 * Network errors throw fixed safe messages; the caller logs the category.
 *
 * @param string $issuer Configured issuer URL (no trailing-slash dependency).
 * @return array{authorization_endpoint:string,token_endpoint:string,jwks_uri:string}
 */
function sz_oidc_discover(string $issuer): array
{
    $issuer = trim($issuer);
    if ($issuer === '') {
        throw new RuntimeException('issuer not configured');
    }
    $url = rtrim($issuer, '/') . '/.well-known/openid-configuration';
    $res = sz_oidc_http_request('GET', $url, ['Accept: application/json']);
    if ($res['error'] !== '') {
        throw new RuntimeException('discovery transport failed');
    }
    if ($res['status'] !== 200) {
        throw new RuntimeException('discovery http ' . $res['status']);
    }
    $doc = json_decode($res['body'], true);
    if (!is_array($doc)) {
        throw new RuntimeException('discovery malformed');
    }
    if (($doc['issuer'] ?? null) !== $issuer) {
        throw new RuntimeException('discovery issuer mismatch');
    }
    $out = [];
    foreach (['authorization_endpoint', 'token_endpoint', 'jwks_uri'] as $key) {
        $value = $doc[$key] ?? null;
        if (!sz_oidc_valid_endpoint($value)) {
            throw new RuntimeException('discovery missing ' . $key);
        }
        $out[$key] = (string)$value;
    }
    return [
        'authorization_endpoint' => $out['authorization_endpoint'],
        'token_endpoint' => $out['token_endpoint'],
        'jwks_uri' => $out['jwks_uri'],
    ];
}

/**
 * Starts the native PHP session used only for the OIDC handshake.
 *
 * Separate cookie name (sz_oidc), HttpOnly, SameSite=Lax, Secure per scheme
 * or config override, strict mode and cookies only. Must run before output.
 *
 * @throws RuntimeException When PHP sessions are disabled/unavailable.
 */
function sz_oidc_session_start(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    if (session_status() === PHP_SESSION_DISABLED) {
        throw new RuntimeException('php sessions disabled');
    }
    session_name('sz_oidc');
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'domain' => '',
        'secure' => sz_session_cookie_secure(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    if (!@session_start()) {
        throw new RuntimeException('cannot start php session');
    }
}

/**
 * Destroys the native OIDC handshake session and clears its sz_oidc cookie.
 * Never touches the sz_session cookie (different name/attributes).
 */
function sz_oidc_session_destroy(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return;
    }
    $_SESSION = [];
    if (!headers_sent() && ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires' => time() - 3600,
            'path' => $params['path'] !== '' ? $params['path'] : '/',
            'domain' => (string)($params['domain'] ?? ''),
            'secure' => (bool)($params['secure'] ?? false),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
    session_destroy();
}

/**
 * Emits a minimal readable HTML error page with security headers and exits.
 * Messages must be generic (never include tokens, claims, URLs or traces).
 *
 * @param int    $status  HTTP status code.
 * @param string $title   Page title/heading.
 * @param string $message User-safe Chinese message.
 * @return never
 */
function sz_oidc_error_page(int $status, string $title, string $message): never
{
    http_response_code($status);
    sz_security_headers();
    if (!headers_sent()) {
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
    }
    $t = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
    $m = htmlspecialchars($message, ENT_QUOTES, 'UTF-8');
    echo '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>' . $t . '</title></head><body><main>'
        . '<h1>' . $t . '</h1><p>' . $m . '</p><p><a href="/login">重新登录</a></p>'
        . '</main></body></html>';
    exit;
}

/**
 * Logs a fixed failure reason server-side and terminates with a generic page.
 * Callers pass category/reason literals only, never tokens or secrets.
 *
 * @param string $stage  Internal stage label (login/callback/token/id_token).
 * @param string $reason Fixed non-sensitive reason.
 * @param int    $status HTTP status (401 for callback auth failures).
 * @return never
 */
function sz_oidc_fail(string $stage, string $reason, int $status = 401): never
{
    error_log('shizhen oidc ' . $stage . ': ' . $reason);
    sz_oidc_error_page($status, '登录未完成', '登录验证失败，请返回重新登录。');
}

/**
 * GET /login: builds PKCE(S256)+state+nonce handshake and redirects to the
 * provider's authorization endpoint. Saves flow data in the native session.
 * In gateway mode redirects to the legacy /_auth/login endpoint.
 */
function sz_handle_login(): never
{
    if (sz_auth_mode() !== 'oidc') {
        if (!headers_sent()) {
            http_response_code(302);
            sz_security_headers();
            header('Cache-Control: no-store');
            header('Location: /_auth/login');
        }
        exit;
    }
    $next = sz_safe_next($_GET['next'] ?? null, '/');
    $oidc = sz_oidc_config();
    if ($oidc['issuer'] === '' || $oidc['client_id'] === '' || $oidc['redirect_uri'] === '') {
        error_log('shizhen oidc login: oidc config incomplete');
        sz_oidc_error_page(500, '登录暂不可用', '登录配置未完成，请联系管理员。');
    }
    try {
        $discovery = sz_oidc_discover($oidc['issuer']);
    } catch (Throwable $e) {
        error_log('shizhen oidc login: discovery failed: ' . $e->getMessage());
        sz_oidc_error_page(502, '登录暂不可用', '认证服务暂时不可用，请稍后再试。');
    }
    $state = sz_oidc_b64url_encode(random_bytes(32));
    $nonce = sz_oidc_b64url_encode(random_bytes(32));
    $verifier = sz_oidc_b64url_encode(random_bytes(48));
    $challenge = sz_oidc_b64url_encode(hash('sha256', $verifier, true));
    try {
        sz_oidc_session_start();
    } catch (Throwable $e) {
        error_log('shizhen oidc login: php session unavailable');
        sz_oidc_error_page(500, '登录暂不可用', '登录会话无法建立，请稍后再试。');
    }
    $_SESSION['oidc'] = [
        'state' => $state,
        'nonce' => $nonce,
        'code_verifier' => $verifier,
        'next' => $next,
        'token_endpoint' => $discovery['token_endpoint'],
        'jwks_uri' => $discovery['jwks_uri'],
        'created_at' => time(),
    ];
    session_write_close();
    $params = [
        'response_type' => 'code',
        'client_id' => $oidc['client_id'],
        'redirect_uri' => $oidc['redirect_uri'],
        'scope' => $oidc['scopes'],
        'state' => $state,
        'nonce' => $nonce,
        'code_challenge' => $challenge,
        'code_challenge_method' => 'S256',
    ];
    $sep = str_contains($discovery['authorization_endpoint'], '?') ? '&' : '?';
    $url = $discovery['authorization_endpoint'] . $sep . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    http_response_code(302);
    sz_security_headers();
    header('Cache-Control: no-store');
    header('Location: ' . $url);
    exit;
}

/**
 * GET /oidc/callback: validates state, exchanges code with PKCE, verifies
 * id_token (ES256/JWKS, iss/aud/exp/nonce/allowed_subjects), creates a local
 * session + sz_session cookie and redirects to the sanitised next path.
 * All auth failures terminate with a generic 401 HTML page and a fixed log.
 */
function sz_handle_oidc_callback(): never
{
    if (sz_auth_mode() !== 'oidc') {
        sz_oidc_fail('callback', 'auth mode is gateway', 403);
    }
    try {
        sz_oidc_session_start();
    } catch (Throwable $e) {
        sz_oidc_fail('callback', 'session unavailable');
    }
    $flow = $_SESSION['oidc'] ?? null;
    unset($_SESSION['oidc']);
    sz_oidc_session_destroy();
    if (!is_array($flow)) {
        sz_oidc_fail('callback', 'missing flow state');
    }
    foreach (['state', 'nonce', 'code_verifier', 'token_endpoint', 'jwks_uri', 'next'] as $key) {
        if (!isset($flow[$key]) || !is_string($flow[$key]) || $flow[$key] === '') {
            sz_oidc_fail('callback', 'incomplete flow state');
        }
    }
    if (isset($_GET['error'])) {
        sz_oidc_fail('callback', 'provider error response');
    }
    $incomingState = $_GET['state'] ?? null;
    if (!is_string($incomingState) || $incomingState === '' || !hash_equals($flow['state'], $incomingState)) {
        sz_oidc_fail('callback', 'state mismatch');
    }
    if ((int)($flow['created_at'] ?? 0) <= 0 || time() - (int)$flow['created_at'] > SZ_OIDC_FLOW_TTL) {
        sz_oidc_fail('callback', 'flow expired');
    }
    $code = $_GET['code'] ?? null;
    if (!is_string($code) || $code === '' || strlen($code) > 4096) {
        sz_oidc_fail('callback', 'authorization code missing');
    }
    if (!sz_oidc_valid_endpoint($flow['token_endpoint']) || !sz_oidc_valid_endpoint($flow['jwks_uri'])) {
        sz_oidc_fail('callback', 'flow endpoints invalid');
    }
    $oidc = sz_oidc_config();
    if ($oidc['issuer'] === '' || $oidc['client_id'] === '' || $oidc['redirect_uri'] === '') {
        sz_oidc_fail('callback', 'oidc config incomplete', 500);
    }
    $params = [
        'grant_type' => 'authorization_code',
        'code' => $code,
        'redirect_uri' => $oidc['redirect_uri'],
        'client_id' => $oidc['client_id'],
        'code_verifier' => $flow['code_verifier'],
    ];
    if ($oidc['client_secret'] !== '') {
        $params['client_secret'] = $oidc['client_secret'];
    }
    $tokenBody = http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    $res = sz_oidc_http_request(
        'POST',
        $flow['token_endpoint'],
        ['Accept: application/json', 'Content-Type: application/x-www-form-urlencoded'],
        $tokenBody
    );
    if ($res['error'] !== '') {
        sz_oidc_fail('token', 'transport failed');
    }
    if ($res['status'] !== 200) {
        sz_oidc_fail('token', 'http ' . $res['status']);
    }
    $tokenResponse = json_decode($res['body'], true);
    $idToken = is_array($tokenResponse) ? ($tokenResponse['id_token'] ?? null) : null;
    if (!is_string($idToken) || $idToken === '') {
        sz_oidc_fail('token', 'missing id_token');
    }
    try {
        $claims = sz_oidc_verify_id_token($idToken, $flow['jwks_uri'], [
            'issuer' => $oidc['issuer'],
            'client_id' => $oidc['client_id'],
            'nonce' => $flow['nonce'],
        ]);
    } catch (Throwable $e) {
        sz_oidc_fail('id_token', $e->getMessage());
    }
    $subject = (string)($claims['sub'] ?? '');
    if ($oidc['allowed_subjects'] !== [] && !in_array($subject, $oidc['allowed_subjects'], true)) {
        sz_oidc_fail('id_token', 'subject not allowed');
    }
    try {
        $user = sz_oidc_identity_from_claims($claims);
    } catch (Throwable $e) {
        sz_oidc_fail('id_token', 'identity claim missing');
    }
    try {
        $token = sz_session_create($user, $user);
    } catch (Throwable $e) {
        error_log('shizhen oidc callback: session create failed');
        sz_oidc_error_page(500, '登录暂不可用', '登录会话无法保存，请稍后再试。');
    }
    sz_session_set_cookie($token);
    $next = sz_safe_next($flow['next'], '/');
    if (!headers_sent()) {
        http_response_code(302);
        sz_security_headers();
        header('Cache-Control: no-store');
        header('Location: ' . $next);
    }
    exit;
}
