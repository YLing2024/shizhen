<?php
/**
 * Runs the unit suite and then the real-HTTP integration suite as child PHP
 * processes, streaming their raw output and returning non-zero if any fail.
 */
declare(strict_types=1);

require __DIR__ . '/lib.php';

$root = dirname(__DIR__);
$suites = [
    ['tests/unit.php', 'unit'],
    ['tests/oidc.php', 'oidc'],
    ['tests/integration.php', 'integration'],
    ['tests/http.php', 'http'],
];
$failed = false;
foreach ($suites as [$script, $label]) {
    echo "== {$label} ==\n";
    [$code, $output] = run_php_process([$root . '/' . $script], $root);
    echo $output;
    if ($code !== 0) {
        fwrite(STDERR, "{$label} failed with exit code {$code}\n");
        $failed = true;
    }
}
exit($failed ? 1 : 0);
