<?php
/**
 * Verifies docs/API.md and lib/api.php expose the same /api routes.
 *
 * Extracts route/method pairs from the `if ($path === '/api/...')` blocks in
 * sz_api_dispatch() and compares them with `### `METHOD /api/...`` headings in
 * the API document (query strings in headings are ignored). Exits non-zero
 * when either side has a route the other lacks.
 *
 * Usage: php scripts/check-api-docs.php [source.php] [docs/API.md]
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$sourcePath = $argv[1] ?? $root . '/lib/api.php';
$docsPath = $argv[2] ?? $root . '/docs/API.md';

if (!is_file($sourcePath) || !is_file($docsPath)) {
    fwrite(STDERR, "check-api-docs: missing source or docs file\n");
    exit(2);
}

$source = (string)file_get_contents($sourcePath);
$docs = (string)file_get_contents($docsPath);

$sourceRoutes = [];
if (preg_match_all(
    "/if \(\\\$path === '([^']+)'\) \{\s*if \(\\\$method !== '([A-Z]+)'\)/",
    $source,
    $matches,
    PREG_SET_ORDER
)) {
    foreach ($matches as $m) {
        if (str_starts_with($m[1], '/api/')) {
            $sourceRoutes[] = $m[2] . ' ' . $m[1];
        }
    }
}

$docRoutes = [];
if (preg_match_all('/^### `([A-Z]+)(?:\|[A-Z]+)*\s+(\/api\/[^\s`?]+)(?:\?[^`\s]*)?`/m', $docs, $matches, PREG_SET_ORDER)) {
    foreach ($matches as $m) {
        $docRoutes[] = $m[1] . ' ' . $m[2];
    }
}

$sourceSet = array_values(array_unique($sourceRoutes));
$docSet = array_values(array_unique($docRoutes));
sort($sourceSet);
sort($docSet);

$missingInDocs = array_values(array_diff($sourceSet, $docSet));
$missingInSource = array_values(array_diff($docSet, $sourceSet));

if ($sourceSet === [] || $docSet === []) {
    fwrite(STDERR, "check-api-docs: extracted an empty route set (source=" . count($sourceSet) . ", docs=" . count($docSet) . ")\n");
    exit(1);
}

if ($missingInDocs !== [] || $missingInSource !== []) {
    fwrite(STDERR, "check-api-docs: route mismatch\n");
    foreach ($missingInDocs as $route) {
        fwrite(STDERR, "  undocumented route: $route\n");
    }
    foreach ($missingInSource as $route) {
        fwrite(STDERR, "  documented but not implemented: $route\n");
    }
    exit(1);
}

echo "check-api-docs: ok (" . count($sourceSet) . " routes)\n";
foreach ($sourceSet as $route) {
    echo "  $route\n";
}
exit(0);
