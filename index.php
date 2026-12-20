<?php
/**
 * Shizhen (拾帧) — a small image & video library for shared hosting.
 *
 * Entry point. nginx rewrites non-file paths here; routing lives in
 * lib/bootstrap.php.
 */
declare(strict_types=1);

define('SHIZHEN', true);
require __DIR__ . '/lib/bootstrap.php';
sz_dispatch();
