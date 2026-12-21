<?php
/**
 * Shared by the integration tests in this folder: assertions, HTTP requests,
 * local PHP servers and the check on the database reserved for tests.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$processes = [];
$checks = 0;

/** TEST_DATABASE_URL, only if it is a loopback database reserved for tests. */
function testDatabaseUrl(): string
{
    $testUrl = getenv('TEST_DATABASE_URL') ?: '';
    $parts = parse_url($testUrl);
    if (!is_array($parts)
        || !in_array($parts['host'] ?? '', ['localhost', '127.0.0.1', '[::1]'], true)
        || !preg_match('~^/newsletter_test(?:_[a-z0-9_]+)?$~', $parts['path'] ?? '')
    ) {
        fwrite(STDERR, "Set TEST_DATABASE_URL to a loopback PostgreSQL database named newsletter_test.\n");
        exit(2);
    }
    return $testUrl;
}

function check(bool $condition, string $message): void
{
    global $checks;
    if (!$condition) {
        throw new RuntimeException($message);
    }
    $checks++;
    echo "  OK $message\n";
}

function inputValue(string $html, string $name): string
{
    preg_match('/name="' . preg_quote($name, '/') . '"\s+(?:[^>]*?\s)?value="([^"]*)"/', $html, $match);
    return html_entity_decode($match[1] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function request(string $url, ?array $body = null, ?string $cookieJar = null, array $headers = [], bool $json = true): array
{
    $handle = curl_init($url);
    curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_HTTPHEADER => $headers]);
    if ($body !== null) {
        curl_setopt($handle, CURLOPT_POST, true);
        if ($json) {
            curl_setopt($handle, CURLOPT_HTTPHEADER, array_merge($headers, ['Content-Type: application/json']));
            curl_setopt($handle, CURLOPT_POSTFIELDS, json_encode($body));
        } else {
            curl_setopt($handle, CURLOPT_POSTFIELDS, http_build_query($body));
        }
    }
    if ($cookieJar !== null) {
        curl_setopt($handle, CURLOPT_COOKIEFILE, $cookieJar);
        curl_setopt($handle, CURLOPT_COOKIEJAR, $cookieJar);
    }
    $raw = curl_exec($handle);
    if ($raw === false) {
        throw new RuntimeException('Local HTTP request failed: ' . curl_error($handle));
    }
    $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    return ['status' => $status, 'raw' => $raw, 'data' => json_decode($raw, true)];
}

function server(string $router, string $cwd, string $log): string
{
    global $processes;
    $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
    if (!$socket) {
        throw new RuntimeException('Unable to allocate local test port.');
    }
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $process = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=1', '-S', $address, $router], [
        0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a'],
    ], $pipes, $cwd, null, ['bypass_shell' => true]);
    if (!is_resource($process)) {
        throw new RuntimeException('Unable to launch local test server.');
    }
    fclose($pipes[0]);
    $processes[] = $process;
    for ($i = 0; $i < 40; $i++) {
        $connection = @stream_socket_client('tcp://' . $address, $errno, $error, 0.1);
        if ($connection) {
            fclose($connection);
            return 'http://' . $address;
        }
        usleep(50000);
    }
    throw new RuntimeException('Local test server did not start.');
}

function stopServers(): void
{
    global $processes;
    foreach (array_reverse($processes) as $process) {
        proc_terminate($process);
        proc_close($process);
    }
    $processes = [];
}
