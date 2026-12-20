<?php
/**
 * Example local overrides for Shizhen (拾帧).
 *
 * Copy this file to lib/config.local.php (git-ignored) and replace the
 * placeholders. The file may be requested directly on misconfigured hosts, so
 * it refuses to run outside the front controller. Never commit real secrets.
 */
declare(strict_types=1);

if (!defined('SHIZHEN')) {
    http_response_code(404);
    exit;
}

return [
    // 'oidc' (default, direct standard OIDC login) or 'gateway' (legacy
    // reverse-proxy header auth only, no local sessions).
    'auth_mode' => 'oidc',

    // Shared secret injected by a legacy reverse proxy as X-Shizhen-Origin.
    // Required for gateway compatibility in either mode; an empty value means
    // bare X-Auth-User headers are never trusted.
    'origin_token' => '<replace-with-a-long-random-token>',

    // Optional header logout URL override; empty uses /logout in oidc mode
    // and /_auth/logout in gateway mode.
    'logout_url' => '',

    // Local session cookie options. session_cookie_secure null = automatic
    // (true only on HTTPS); set true/false in tests or unusual proxies.
    'session_cookie' => 'sz_session',
    'session_ttl' => 604800,
    'session_cookie_secure' => null,

    // OIDC client settings (placeholders only; production values come from
    // the identity provider and local deployment configuration).
    'oidc' => [
        'issuer' => 'https://auth.example.test',
        'client_id' => '<client-id>',
        'client_secret' => '<client-secret>',
        'redirect_uri' => 'https://img.example.test/oidc/callback',
        // Kept for provider-side configuration parity; local /logout does not
        // call end_session (single-site logout semantics).
        'post_logout_redirect_uri' => 'https://img.example.test/',
        // Empty array = accept any subject authenticated by the provider;
        // list exact `sub` values to restrict deployment to specific users.
        'allowed_subjects' => ['<subject>'],
    ],

    // Browser title / visible brand name.
    'title' => '拾帧',
];
