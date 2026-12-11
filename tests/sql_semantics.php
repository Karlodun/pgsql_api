#!/usr/bin/env php
<?php
// Multi-statement semantics regression test (follow-up review of issue #12):
// the sync API returned the LAST result of a statement string and failed the
// whole call on the FIRST failing statement — pg_run() must keep that parity.
// Runs against a local PostgreSQL via socket peer auth; SKIPS if none is
// reachable. Run: php tests/sql_semantics.php

declare(strict_types=1);

function check(bool $cond, string $what): void {
    if (!$cond) {
        fwrite(STDERR, "FAIL: $what\n");
        exit(1);
    }
}

$pick = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
check($pick !== false, "cannot bind a probe socket: $errstr");
preg_match('/:(\d+)$/', (string)stream_socket_get_name($pick, false), $m);
$port = (int)($m[1] ?? 0);
fclose($pick);

$temp = sys_get_temp_dir() . '/pgsql-sql-semantics-' . bin2hex(random_bytes(4));
check(mkdir($temp) !== false, "cannot create $temp");
copy(dirname(__DIR__) . '/pgsql.php', "$temp/pgsql.php");
file_put_contents("$temp/pgsql_config.php", "<?php\n\$pgsql_services = ['local' => ['description' => 'test target']];\n");

// The service definition: local default is a unix socket + peer auth (no host,
// no user — the least assumption that works on any standard local cluster).
// CI overrides via PGSQL_TEST_* env vars (TCP + password against a service
// container). This test is the deployment for its own spawned server.
$svc = '[local]' . "\n" . 'dbname=' . (getenv('PGSQL_TEST_DBNAME') ?: 'postgres') . "\n";
foreach (['host' => 'PGSQL_TEST_HOST', 'port' => 'PGSQL_TEST_PORT', 'user' => 'PGSQL_TEST_USER', 'password' => 'PGSQL_TEST_PASSWORD'] as $key => $env) {
    $v = getenv($env);
    if ($v !== false && $v !== '') $svc .= "$key=$v\n";
}
file_put_contents("$temp/pg_service.conf", $svc);

$env = getenv();
$env['PGSERVICEFILE'] = "$temp/pg_service.conf";
$server = proc_open(
    [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $temp],
    [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
    $pipes,
    null,
    $env
);
check(is_resource($server), 'cannot start the PHP built-in server');

/**
 * @return array{int, array|null} [HTTP status, decoded JSON body]
 */
function query(int $port, string $sid, string $sql): array {
    $ctx = stream_context_create(['http' => [
        'method'        => 'POST',
        'header'        => "Content-Type: application/json\r\nCookie: $sid\r\n",
        'content'       => json_encode(['action' => 'query', 'sql' => $sql]),
        'ignore_errors' => true,
        'timeout'       => 5,
    ]]);
    $raw = file_get_contents("http://127.0.0.1:$port/pgsql.php", false, $ctx);
    check($raw !== false, 'request failed');
    $status = 0;
    foreach ($http_response_header as $h) {
        if (preg_match('#^HTTP/\S+\s+(\d+)#', $h, $m)) $status = (int)$m[1];
    }
    return [$status, json_decode($raw, true)];
}

try {
    $ready = false;
    for ($i = 0; $i < 100; $i++) {
        $conn = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
        if ($conn !== false) { fclose($conn); $ready = true; break; }
        usleep(50000);
    }
    check($ready, 'PHP server did not start');

    // connect; skip the whole test when no local PostgreSQL accepts us
    $ctx = stream_context_create(['http' => [
        'method'        => 'POST',
        'header'        => "Content-Type: application/json\r\n",
        'content'       => '{"action":"connect","service":"local"}',
        'ignore_errors' => true,
        'timeout'       => 5,
    ]]);
    $raw = @file_get_contents("http://127.0.0.1:$port/pgsql.php", false, $ctx);
    $status = 0;
    foreach ($http_response_header ?? [] as $h) {
        if (preg_match('#^HTTP/\S+\s+(\d+)#', $h, $m)) $status = (int)$m[1];
    }
    if ($status !== 200) {
        proc_terminate($server);
        proc_close($server);
        foreach (glob("$temp/*") ?: [] as $f) @unlink($f);
        @rmdir($temp);
        echo "skipped: no local PostgreSQL reachable for socket/peer auth (connect returned $status)\n";
        exit(0);
    }
    // the LAST Set-Cookie wins: the first connect regenerates the session id
    $sid = '';
    foreach ($http_response_header as $h) {
        if (preg_match('#^Set-Cookie:\s*(PHPSESSID=[^;]+)#i', $h, $m)) $sid = $m[1];
    }
    check($sid !== '' && $sid !== 'PHPSESSID=deleted', 'no session cookie issued on connect');

    // last result wins (sync parity — the reviewed regression case)
    [$status, $result] = query($port, $sid, 'SELECT 1; SELECT 2');
    check($status === 200, "multi-SELECT: expected 200, got $status: " . json_encode($result));
    check(($result['data'][0]['?column?'] ?? null) === '2',
        "multi-SELECT must return the LAST result (2), got: " . json_encode($result['data'] ?? null));

    // an error in a later statement fails the whole call (sync parity)
    [$status, $result] = query($port, $sid, 'SELECT 1; SELECT 1/0');
    check($status === 400, "SELECT 1; SELECT 1/0: expected 400, got $status: " . json_encode($result));
    check(($result['sqlstate'] ?? null) === '22012', 'division by zero must surface with SQLSTATE 22012');

    // first-statement failure still fails (server skips the rest)
    [$status, $result] = query($port, $sid, 'SELECT 1/0; SELECT 2');
    check($status === 400 && ($result['sqlstate'] ?? null) === '22012',
        'first-statement failure must fail the request');

    // single statements unchanged, trailing semicolon harmless
    [$status, $result] = query($port, $sid, 'SELECT 41 + 1');
    check($status === 200 && ($result['data'][0]['?column?'] ?? null) === '42', 'plain SELECT broke');
    [$status, $result] = query($port, $sid, 'SELECT 42;');
    check($status === 200 && ($result['data'][0]['?column?'] ?? null) === '42', 'trailing semicolon broke');

    // empty query fails like the sync API did
    [$status, $result] = query($port, $sid, ';');
    check($status === 400, "empty query: expected 400, got $status");

    // COPY (issue #12): TO STDOUT / FROM STDIN move the protocol into streaming
    // mode and used to spin the worker at 100% CPU forever (Starframe's report).
    // The request must fail deliberately — quickly, i.e. before query()'s 5 s
    // HTTP timeout, which is exactly what catches a hung worker here.
    [$status, $result] = query($port, $sid, 'copy (select generate_series(1,3)) to stdout');
    check($status === 400, "COPY to stdout: expected 400, got $status: " . json_encode($result));
    check(isset($result['error']) && str_contains($result['error'], 'COPY'),
        'COPY to stdout must report the deliberate error, got: ' . json_encode($result));

    [$status, $result] = query($port, $sid, 'create temp table copy_probe(a int); copy copy_probe from stdin');
    check($status === 400, "COPY from stdin: expected 400, got $status: " . json_encode($result));

    // the worker must still serve queries after the COPY attempts: a fresh
    // request hangs (and fails the timeout) if the reset did not free it
    [$status, $result] = query($port, $sid, 'SELECT 41 + 1 AS v');
    check($status === 200 && ($result['data'][0]['v'] ?? null) === '42',
        'server unusable after COPY attempt: ' . json_encode($result));

    // COPY inside a multi-statement string fails the request like any error
    [$status, $result] = query($port, $sid, 'SELECT 1; copy (select 2) to stdout');
    check($status === 400, 'COPY inside multi-statement: expected 400, got ' . $status);

    echo "multi-statement semantics tests passed\n";
} finally {
    proc_terminate($server);
    proc_close($server);
    foreach (glob("$temp/*") ?: [] as $f) @unlink($f);
    @rmdir($temp);
}
