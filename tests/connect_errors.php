#!/usr/bin/env php
<?php
// Connection handling over native libpq service definitions (issue #17):
// the allowlist in pgsql_config.php is the authority, the service file only
// holds connection parameters, unsupported client parameters are rejected
// explicitly, values the client may send (user/password) cannot inject
// parameters, and diagnostics stay visible while secrets are redacted —
// in the response AND the server log.
// Run: php tests/connect_errors.php   (no PostgreSQL needed)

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
$save = "$temp/sessions";
check(mkdir($temp) !== false && mkdir($save) !== false, "cannot create $temp");
copy($root . '/pgsql.php', $temp . '/pgsql.php');
file_put_contents("$temp/pgsql_config.php", <<<'PHP'
<?php
// The allowlist: only these service names may be used, and only their
// presentation metadata lives here — connection parameters do not.
$pgsql_services = [
    'missing' => ['description' => 'points at a socket that does not exist'],
    'sneaky'  => ['description' => 'parameters contain known secrets'],
    'tcpfail' => ['description' => 'points at a closed TCP port'],
];
PHP);

// The service file is what an administrator would deploy; the test acts as
// the deployment for its own spawned server. 'unpublished' exists here but
// is deliberately NOT in the allowlist above.
file_put_contents("$temp/pg_service.conf", <<<'CONF'
[missing]
host=/tmp/pgsql-test-missing-socket
port=55439

[sneaky]
host=/tmp
port=55441
password=PROFILE_SECRET

[unpublished]
host=/tmp
port=55440

[tcpfail]
host=127.0.0.1
port=1
CONF);

$env = getenv();
$env['PGSERVICEFILE'] = "$temp/pg_service.conf";
$server = proc_open(
    [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $temp, '-d', "session.save_path=$save"],
    [1 => ['file', '/dev/null', 'w'], 2 => ['file', "$temp/server.log", 'w']],
    $pipes,
    null,
    $env
);
check(is_resource($server), 'cannot start the PHP built-in server');

/**
 * @param array|null $credentials null = omit credentials entirely
 * @return array{int, array|null, string} [HTTP status, decoded JSON body, session cookie value]
 */
function request(int $port, array $body, ?string $sid, ?array $credentials = []): array {
    if ($credentials !== null) $body['credentials'] = $credentials;
    $ctx = stream_context_create(['http' => [
        'method'        => 'POST',
        'header'        => "Content-Type: application/json\r\n" . ($sid ? "Cookie: $sid\r\n" : ''),
        'content'       => json_encode($body),
        'ignore_errors' => true,
        'timeout'       => 5,
    ]]);
    $raw = file_get_contents("http://127.0.0.1:$port/pgsql.php", false, $ctx);
    check($raw !== false, 'request failed');
    $status = 0;
    $cookie = '';
    foreach ($http_response_header as $h) {
        if (preg_match('#^HTTP/\S+\s+(\d+)#', $h, $m)) $status = (int)$m[1];
        if (preg_match('#^Set-Cookie:\s*(PHPSESSID=[^;]+)#i', $h, $m)) $cookie = $m[1];
    }
    return [$status, json_decode($raw, true), $cookie];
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

    // unknown service name: not in the allowlist at all
    [$status, $result] = request($port, ['action' => 'connect', 'service' => 'nope'], null);
    check($status === 404, "unknown service: expected 404, got $status");
    check(($result['error'] ?? null) === 'Unknown service: nope', 'unknown service: unexpected error body');

    // existing in the service file but not published: the allowlist decides
    [$status, $result] = request($port, ['action' => 'connect', 'service' => 'unpublished'], null);
    check($status === 404, "unpublished service: expected 404, got $status");
    check(($result['error'] ?? null) === 'Unknown service: unpublished', 'unpublished service: unexpected error body');

    // unsupported client parameters are rejected explicitly — the issue #17 bypass
    [$status, $result] = request($port, ['action' => 'connect', 'service' => 'missing'],
        null, ['user' => 'x', 'password' => 'y', 'hostaddr' => '127.0.0.1']);
    check($status === 400, "hostaddr: expected 400, got $status");
    check(($result['error'] ?? null) === 'Unsupported connection parameter: hostaddr',
        'hostaddr: unexpected error body: ' . json_encode($result));
    check(!str_contains(json_encode($result), '127.0.0.1'), 'hostaddr: bypass attempt leaked into the response');

    // same for other destination parameters
    foreach (['host', 'port', 'dbname', 'sslmode', 'options', 'application_name'] as $p) {
        [$status, $result] = request($port, ['action' => 'connect', 'service' => 'missing'],
            null, ['user' => 'x', 'password' => 'y', $p => 'zzz']);
        check($status === 400 && str_contains($result['error'] ?? '', "Unsupported connection parameter: $p"),
            "parameter '$p' was not rejected explicitly");
    }

    // failing service keeps its diagnostics, the client password never appears
    [$status, $result] = request($port, ['action' => 'connect', 'service' => 'missing'],
        null, ['user' => 'test_user', 'password' => 'synthetic_password']);
    check($status === 502, "profile 'missing': expected 502, got $status");
    check(($result['error'] ?? null) === 'Could not connect to database', "profile 'missing': unexpected error body");
    check(isset($result['details']) && str_contains($result['details'], 'pgsql-test-missing-socket'),
        "profile 'missing': diagnostics lost");
    check(!str_contains(json_encode($result), 'synthetic_password'), "profile 'missing': password leaked");

    // secrets in the service definition's password field do not reach libpq
    // warnings, so they cannot leak through the diagnostics. Destination values
    // (host/port) DO appear in diagnostics — that is the documented visibility
    // of issue #13. PHP cannot redact what it never sees: it does not read
    // service files (issue #17).
    [$status, $result] = request($port, ['action' => 'connect', 'service' => 'sneaky'],
        null, ['user' => 'test_user', 'password' => 'CLIENT_OVERRIDE']);
    check($status === 502, "profile 'sneaky': expected 502, got $status");
    check(isset($result['details']) && str_contains($result['details'], '/tmp/'),
        "profile 'sneaky': diagnostics lost");
    check(!str_contains(json_encode($result), 'PROFILE_SECRET'), "profile 'sneaky': service secret leaked in the response");
    check(!str_contains(json_encode($result), 'CLIENT_OVERRIDE'), "profile 'sneaky': client password leaked");

    // a closed TCP port keeps its diagnostics too (TCP path over a service file)
    [$status, $result] = request($port, ['action' => 'connect', 'service' => 'tcpfail'],
        null, ['user' => 'u', 'password' => 'tcp_password_value']);
    check($status === 502, "profile 'tcpfail': expected 502, got $status");
    check(isset($result['details']) && str_contains($result['details'], '127.0.0.1') && str_contains($result['details'], 'port 1'),
        "profile 'tcpfail': diagnostics lost");

    // parameter injection through permitted values must not work: the whole
    // value is one quoted literal, so nothing after whitespace becomes a
    // conninfo parameter (no 'evil' host reaches libpq or the response)
    [$status, $result] = request($port, ['action' => 'connect', 'service' => 'missing'],
        null, ['user' => "x host=evil.example", 'password' => 'synthetic_password']);
    check($status === 502, "injection via user: expected 502, got $status");
    $dump = json_encode($result);
    check(!str_contains($dump, 'evil.example'), 'injection via user: injected host leaked into the response');
    check(isset($result['details']) && str_contains($result['details'], 'pgsql-test-missing-socket'),
        'injection via user: the real service destination was not used');

    // give error_log() a moment to land, then audit the server log
    usleep(100000);
    $log = file_get_contents("$temp/server.log") ?: '';
    check($log !== '', 'server log is empty — error_log() output was not captured');
    check(str_contains($log, 'pgsql_api: pg_connect failed'), 'connect failures were not logged');
    foreach (['synthetic_password', 'CLIENT_OVERRIDE', 'PROFILE_SECRET', 'evil.example'] as $leak) {
        check(!str_contains($log, $leak), "server log contains the secret '$leak'");
    }
    check(str_contains($log, 'pgsql-test-missing-socket'), 'server log lost the harmless diagnostics');

    // --- session-based paths ---

    // legacy session data (pre-service format: connections keyed with profile_id)
    // must not bypass the new restrictions — unusable with a clear error
    $legacy = bin2hex(random_bytes(16));
    file_put_contents("$save/sess_$legacy",
        'connections|a:1:{s:8:"oldconn1";a:3:{s:10:"profile_id";s:6:"sneaky";s:4:"user";s:2:"u1";s:8:"password";s:3:"p1w";}}default_connection|s:8:"oldconn1";');
    [$status, $result] = request($port, ['action' => 'query', 'sql' => 'select 1'], "PHPSESSID=$legacy");
    check($status === 404 && str_contains($result['error'] ?? '', 'legacy session format'),
        'legacy session data was not rejected with a clear error');

    // allowlist revalidation for stored connections: the record names a service
    // that exists in the service file but was removed from the allowlist
    $removed = bin2hex(random_bytes(16));
    file_put_contents("$save/sess_$removed",
        'connections|a:1:{s:8:"reconn02";a:3:{s:7:"service";s:11:"unpublished";s:4:"user";s:2:"u1";s:8:"password";s:14:"synthetic_cred";}}default_connection|s:8:"reconn02";');
    [$status, $result] = request($port, ['action' => 'query', 'sql' => 'select 1'], "PHPSESSID=$removed");
    check($status === 404 && ($result['error'] ?? null) === 'Unknown service: unpublished',
        'allowlist revalidation for stored connections failed: ' . json_encode($result));

    echo "connection error HTTP tests passed\n";
} finally {
    proc_terminate($server);
    proc_close($server);
    foreach (glob("$temp/*/*") ?: [] as $f) @unlink($f);
    foreach (glob("$temp/*") ?: [] as $f) @unlink($f);
    @rmdir("$temp/sessions");
    @rmdir($temp);
}
