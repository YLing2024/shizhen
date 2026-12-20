<?php
/**
 * Real HTTP helpers for integration tests: spawn/stop the PHP built-in server
 * on a temporary data directory and talk to it with stream contexts (no curl
 * extension required, no external network). Callers must always pair
 * start_test_server() with stop_test_server() in a finally block so child
 * processes and temporary directories are cleaned up on failures too.
 */
declare(strict_types=1);

/** Finds the first bindable TCP port on 127.0.0.1 at or after $start. */
function find_free_port(int $start): int
{
    for ($port = $start; $port < $start + 50; $port++) {
        $sock = @stream_socket_server('tcp://127.0.0.1:' . $port, $errno, $errstr);
        if (is_resource($sock)) {
            fclose($sock);
            return $port;
        }
    }
    throw new RuntimeException('no free test port near ' . $start);
}

/**
 * Starts `php -S 127.0.0.1:<port>` with a router script (default
 * tests/router.php) and an isolated SHIZHEN_DATA_DIR; returns a handle for
 * stop_test_server().
 *
 * @param array<string, string> $env    Extra environment overrides.
 * @param ?string               $router Optional alternate router script path.
 * @return array{proc: resource, port: int, data: string, log: string}
 */
function start_test_server(string $root, int $port, array $env, ?string $router = null): array
{
    $dataDir = sys_get_temp_dir() . '/shizhen-test-' . bin2hex(random_bytes(5));
    if (!mkdir($dataDir, 0755, true) && !is_dir($dataDir)) {
        throw new RuntimeException('cannot create test data dir');
    }
    $log = $dataDir . '/server.log';
    $baseEnv = getenv();
    if (!is_array($baseEnv)) {
        $baseEnv = [];
    }
    foreach (array_keys($baseEnv) as $key) {
        if (str_starts_with((string)$key, 'SHIZHEN_')) {
            unset($baseEnv[$key]);
        }
    }
    $fullEnv = array_merge($baseEnv, $env, ['SHIZHEN_DATA_DIR' => $dataDir]);
    $cmd = [
        PHP_BINARY,
        '-d', 'upload_max_filesize=2M',
        '-d', 'post_max_size=4M',
        '-d', 'memory_limit=256M',
        '-S', '127.0.0.1:' . $port,
        '-t', $root,
        $router ?? ($root . '/tests/router.php'),
    ];
    $desc = [
        0 => ['file', '/dev/null', 'r'],
        1 => ['file', $log, 'a'],
        2 => ['file', $log, 'a'],
    ];
    $pipes = [];
    $proc = proc_open($cmd, $desc, $pipes, $root, $fullEnv);
    if (!is_resource($proc)) {
        remove_tree($dataDir);
        throw new RuntimeException('cannot start PHP built-in server');
    }
    $deadline = microtime(true) + 6.0;
    $ready = false;
    while (microtime(true) < $deadline) {
        $sock = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
        if (is_resource($sock)) {
            fclose($sock);
            $ready = true;
            break;
        }
        $status = proc_get_status($proc);
        if (!$status['running']) {
            break;
        }
        usleep(50000);
    }
    if (!$ready) {
        $logText = is_file($log) ? (string)file_get_contents($log) : '';
        @proc_terminate($proc, 9);
        @proc_close($proc);
        remove_tree($dataDir);
        throw new RuntimeException('PHP built-in server failed to start: ' . $logText);
    }
    return ['proc' => $proc, 'port' => $port, 'data' => $dataDir, 'log' => $log];
}

/** Stops a test server and removes its temporary data directory. */
function stop_test_server(array $server): void
{
    $proc = $server['proc'];
    if (is_resource($proc)) {
        @proc_terminate($proc);
        $deadline = microtime(true) + 2.0;
        while (microtime(true) < $deadline) {
            $status = proc_get_status($proc);
            if (!$status['running']) {
                break;
            }
            usleep(50000);
        }
        $status = proc_get_status($proc);
        if ($status['running']) {
            @proc_terminate($proc, 9);
        }
        @proc_close($proc);
    }
    remove_tree((string)$server['data']);
}

/**
 * Performs one HTTP request against the local test server.
 *
 * @param array{headers?: array, body?: ?string} $options
 * @return array{status:int, headers: array<string,string>, headers_raw: list<string>, body:string}
 */
function http_request(int $port, string $method, string $path, array $options = []): array
{
    $headers = $options['headers'] ?? [];
    $body = $options['body'] ?? null;
    $lines = [];
    foreach ($headers as $k => $v) {
        $lines[] = is_int($k) ? (string)$v : $k . ': ' . $v;
    }
    if (!preg_grep('/^Connection:/i', $lines)) {
        $lines[] = 'Connection: close';
    }
    $http = [
        'method' => $method,
        'ignore_errors' => true,
        'timeout' => 15,
        'protocol_version' => 1.1,
        'header' => implode("\r\n", $lines),
        'follow_location' => 0,
    ];
    if ($body !== null) {
        $http['content'] = $body;
    }
    $ctx = stream_context_create(['http' => $http]);
    error_clear_last();
    $raw = @file_get_contents('http://127.0.0.1:' . $port . $path, false, $ctx);
    $rawHeaders = $http_response_header ?? [];
    if (!is_array($rawHeaders) || !isset($rawHeaders[0])) {
        $msg = error_get_last()['message'] ?? 'no response';
        throw new RuntimeException("HTTP {$method} {$path} failed: {$msg}");
    }
    $status = 0;
    if (preg_match('#^HTTP/\S+\s+(\d+)#', (string)$rawHeaders[0], $m)) {
        $status = (int)$m[1];
    }
    $parsed = [];
    foreach (array_slice($rawHeaders, 1) as $line) {
        $pos = strpos($line, ':');
        if ($pos === false) {
            continue;
        }
        $parsed[strtolower(trim(substr($line, 0, $pos)))] = trim(substr($line, $pos + 1));
    }
    return [
        'status' => $status,
        'headers' => $parsed,
        'headers_raw' => $rawHeaders,
        'body' => is_string($raw) ? $raw : '',
    ];
}

/** Sends a JSON request body and returns the raw HTTP response array. */
function http_json(int $port, string $method, string $path, array $payload, array $headers = []): array
{
    $headers['Content-Type'] = 'application/json';
    return http_request($port, $method, $path, [
        'headers' => $headers,
        'body' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    ]);
}

/** Decodes an API response, asserting it is JSON, and returns the array. */
function json_body(array $response): array
{
    $ct = strtolower($response['headers']['content-type'] ?? '');
    if (!str_contains($ct, 'application/json')) {
        throw new RuntimeException('expected JSON content-type, got ' . $ct . ' body=' . substr($response['body'], 0, 160));
    }
    $data = json_decode($response['body'], true);
    if (!is_array($data)) {
        throw new RuntimeException('invalid JSON body: ' . substr($response['body'], 0, 160));
    }
    return $data;
}

/** Builds a single-file multipart/form-data POST body. */
function multipart_body(string $field, string $filename, string $content, string $type = 'application/octet-stream'): array
{
    $boundary = '----shizhen' . bin2hex(random_bytes(8));
    $body = '--' . $boundary . "\r\n"
        . 'Content-Disposition: form-data; name="' . $field . '"; filename="' . $filename . "\"\r\n"
        . 'Content-Type: ' . $type . "\r\n\r\n"
        . $content . "\r\n"
        . '--' . $boundary . "--\r\n";
    return [$body, 'multipart/form-data; boundary=' . $boundary];
}
