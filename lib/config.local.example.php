<?php
/**
 * Example local overrides for Shizhen (拾帧).
 *
 * Copy this file to lib/config.local.php (git-ignored) and replace the token.
 * config.local.php may be requested directly on misconfigured hosts, so it
 * refuses to run outside the front controller.
 */
declare(strict_types=1);

if (!defined('SHIZHEN')) {
    http_response_code(404);
    exit;
}

return [
    // Shared secret injected by the reverse proxy as X-Shizhen-Origin.
    // Use a long random value; leave empty only for local development.
    'origin_token' => '<replace-with-a-long-random-token>',
    // Browser title / visible brand name.
    'title' => '拾帧',
];
