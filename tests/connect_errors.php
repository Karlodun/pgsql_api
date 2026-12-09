#!/usr/bin/env php
<?php
// Exercises connection failure responses via PHP's built-in HTTP server:
// diagnostics stay visible (client response AND server log), secrets never do.
// Run: php tests/connect_errors.php

declare(strict_types=1);

function check(bool $cond, string $what): void {
    if (!$cond) {
        fwrite(STDERR, "FAIL: $what\n");
        exit(1);
    }
}

// pick a free port for the built-in server
$pick = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
check($pick !== false, "cannot bind a probe socket: $errstr");
preg_match('/:(\d+)$/', (string)stream_socket_get_name($pick, false), $m);
$port = (int)($m[1] ?? 0);
fclose($pick);
check($port > 0, 'cannot determine a free port');

// pgsql.php is require'd from its own directory, so give the test an isolated copy
$root = dirname(__DIR__);
$temp = sys_get_temp_dir() . '/pgsql-connect-test-' . bin2hex(random_bytes(4));
check(mkdir($temp) !== false, "cannot create $temp");
copy($root . '/pgsql.php', $temp . '/pgsql.php');
file_put_contents($temp . '/pgsql_config.php', <<<'PHP'
<?php
$pgsql_profiles = [
    'missing' => ['host' => '/tmp/pgsql-test-missing-socket', 'port' => 55439],
    'hidden' => ['host' => '/tmp', 'port' => 'PROFILE_SECRET', 'password' => 'PROFILE_SECRET'],
    'client_secret' => ['host' => '/tmp', 'port' => 'CLIENT_SECRET'],
];
PHP);

$server = proc_open(
    [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $temp],
    [1 => ['file', '/dev/null', 'w'], 2 => ['file', "$temp/server.log", 'w']],
    $pipes
);
check(is_resource($server), 'cannot start the PHP built-in server');

/**
 * @return array{int, array|null} [HTTP status, decoded JSON body]
 */
function request(int $port, string $profile, string $password = 'synthetic_password'): array {
    $body = json_encode([
        'action'      => 'connect',
        'profile_id'  => $profile,
        'credentials' => ['user' => 'test_user', 'password' => $password],
    ]);
    $ctx = stream_context_create(['http' => [
        'method'        => 'POST',
        'header'        => "Content-Type: application/json\r\n",
        'content'       => $body,
        'ignore_errors' => true,
        'timeout'       => 5,
    ]]);
    $raw = file_get_contents("http://127.0.0.1:$port/pgsql.php", false, $ctx);
    check($raw !== false, "request for profile '$profile' failed");
    $status = 0;
    foreach ($http_response_header as $h) {
        if (preg_match('#^HTTP/\S+\s+(\d+)#', $h, $m)) $status = (int)$m[1];
    }
    return [$status, json_decode($raw, true)];
}

try {
    // wait for the server to accept connections
    $ready = false;
    for ($i = 0; $i < 100; $i++) {
        $conn = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
        if ($conn !== false) { fclose($conn); $ready = true; break; }
        usleep(50000);
    }
    check($ready, 'PHP server did not start');

    // failing host keeps its diagnostics, the client password never appears
    [$status, $result] = request($port, 'missing');
    check($status === 502, "profile 'missing': expected 502, got $status");
    check(($result['error'] ?? null) === 'Could not connect to database', "profile 'missing': unexpected error body");
    check(isset($result['details']) && str_contains($result['details'], 'pgsql-test-missing-socket'),
        "profile 'missing': diagnostics lost");
    check(!str_contains(json_encode($result), 'synthetic_password'), "profile 'missing': password leaked");

    // profile and client secrets are redacted from the details — the rest of
    // the diagnostic survives (no wholesale generic replacement)
    foreach ([['hidden', 'CLIENT_OVERRIDE', 'PROFILE_SECRET'], ['client_secret', 'CLIENT_SECRET', 'CLIENT_SECRET']] as [$profile, $password, $secret]) {
        [$status, $result] = request($port, $profile, $password);
        check($status === 502, "profile '$profile': expected 502, got $status");
        check(($result['error'] ?? null) === 'Could not connect to database', "profile '$profile': unexpected error body");
        check(isset($result['details']) && str_contains($result['details'], '[redacted]'),
            "profile '$profile': secret was not redacted in the response");
        check(!str_contains(json_encode($result), $secret), "profile '$profile': secret leaked in the response");
    }

    // give error_log() a moment to land, then audit the server log
    usleep(100000);
    $log = file_get_contents("$temp/server.log") ?: '';
    check($log !== '', 'server log is empty — error_log() output was not captured');
    check(str_contains($log, 'pgsql_api: pg_connect failed'), 'connect failures were not logged');
    foreach (['synthetic_password', 'CLIENT_OVERRIDE', 'PROFILE_SECRET', 'CLIENT_SECRET'] as $leak) {
        check(!str_contains($log, $leak), "server log contains the secret '$leak'");
    }
    check(str_contains($log, '[redacted]'), 'server log shows the redaction marker');
    check(str_contains($log, 'pgsql-test-missing-socket'), 'server log lost the harmless diagnostics');

    echo "connection error HTTP tests passed\n";
} finally {
    proc_terminate($server);
    proc_close($server);
    foreach (glob("$temp/*") ?: [] as $f) @unlink($f);
    @rmdir($temp);
}
