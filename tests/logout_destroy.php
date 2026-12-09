#!/usr/bin/env php
<?php
// Logout must not report success when the session handler cannot remove the
// server-side state (issue #11 follow-up). A session.save_path made read-only
// between requests makes session_destroy() fail on the unlink.
// Run: php tests/logout_destroy.php   (no PostgreSQL needed)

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

$temp = sys_get_temp_dir() . '/pgsql-logout-test-' . bin2hex(random_bytes(4));
$save = "$temp/sessions";
check(mkdir($temp) !== false && mkdir($save) !== false, "cannot create $temp");
copy(dirname(__DIR__) . '/pgsql.php', "$temp/pgsql.php");
file_put_contents("$temp/pgsql_config.php", "<?php\n\$pgsql_profiles = ['unused' => ['host' => ' nowhere']];\n");

$server = proc_open(
    [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $temp, '-d', "session.save_path=$save"],
    [1 => ['file', '/dev/null', 'w'], 2 => ['file', "$temp/server.log", 'w']],
    $pipes
);
check(is_resource($server), 'cannot start the PHP built-in server');

/**
 * @return array{int, array|null, string} [HTTP status, decoded body, set-cookie header value]
 */
function request(int $port, string $body, ?string $sid): array {
    $ctx = stream_context_create(['http' => [
        'method'        => 'POST',
        'header'        => "Content-Type: application/json\r\n" . ($sid ? "Cookie: $sid\r\n" : ''),
        'content'       => $body,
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
    $ready = false;
    for ($i = 0; $i < 100; $i++) {
        $conn = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
        if ($conn !== false) { fclose($conn); $ready = true; break; }
        usleep(50000);
    }
    check($ready, 'PHP server did not start');

    // establish a session
    [$status, $result, $cookie] = request($port, '{"action":"get_profiles"}', null);
    check($status === 200 && $cookie !== '' && $cookie !== 'PHPSESSID=deleted', 'no session cookie issued');
    $sid = $cookie;

    // break deletion: the files handler cannot unlink from a read-only directory
    check(chmod($save, 0500), 'cannot make the save_path read-only');
    [$status, $result, $cookie] = request($port, '{"action":"logout"}', $sid);
    check($status === 500, "destroy failure must be 500, got $status");
    check(is_array($result) && isset($result['error']) && str_contains($result['error'], 'destroy'),
        'destroy failure must return an error, got: ' . json_encode($result));
    check(!str_contains($cookie, 'deleted'), 'cookie must not be cleared after a failed logout');
    usleep(100000);
    $log = file_get_contents("$temp/server.log") ?: '';
    check(str_contains($log, 'session_destroy failed'), 'destroy failure was not logged');

    // repair and retry: the same session now logs out successfully
    check(chmod($save, 0700), 'cannot restore the save_path');
    [$status, $result, $cookie] = request($port, '{"action":"logout"}', $sid);
    check($status === 200, "logout after repair must be 200, got $status");
    check(is_array($result) && ($result['data']['logout'] ?? false) === true, 'logout did not confirm success');
    check(str_contains($cookie, 'deleted'), 'cookie must be cleared after a successful logout');

    // a repeat logout on the destroyed session is still an idempotent success
    [$status, $result, $cookie] = request($port, '{"action":"logout"}', $sid);
    check($status === 200, "repeated logout must be 200, got $status");

    echo "logout destroy-failure tests passed\n";
} finally {
    @chmod($save, 0700);
    proc_terminate($server);
    proc_close($server);
    foreach (glob("$temp/*/*") ?: [] as $f) @unlink($f);
    foreach (glob("$temp/*") ?: [] as $f) @unlink($f);
    @rmdir($save);
    @rmdir($temp);
}
