<?php
declare(strict_types=1);

session_set_cookie_params([
    'httponly' => true,
    'secure' => true,
    'samesite' => 'Strict',
]);

// Reject session ids supplied by the request: PHP generates its own, an id from
// a request only ever resumes an already initialized session (session fixation
// hardening; login additionally regenerates the id at first connect).
ini_set('session.use_strict_mode', '1');

session_start();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once __DIR__ . '/pgsql_config.php';

// The allowlist of libpq service names this installation exposes (see the
// comment in pgsql_config.php). An absent entry means "nothing exposed".
$pgsql_services ??= [];

$_SESSION['connections'] ??= [];
$_SESSION['default_connection'] ??= null;

function j($x): void {
    echo json_encode($x, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function fail(string $msg, int $http = 400, array $extra = []): void {
    http_response_code($http);
    j(['error' => $msg] + $extra);
}

function pg_fail($pg, string $fallback, int $http = 400): void {
    $e = pg_last_error($pg) ?: $fallback;
    @pg_close($pg);
    fail($e, $http);
}

// Map an SQLSTATE to an HTTP status. Deliberately conservative: only codes we
// understand get special treatment, everything else counts as the client's
// input problem — the SQL is the client's by design. This is an aid, not a
// complete taxonomy (agreed in issue #12: keep PostgreSQL errors transparent
// and do not blanket-classify them).
function pg_http_for(?string $state): int {
    if ($state === null || strlen($state) < 2) return 400;
    if (substr($state, 0, 2) === '28') return 401;  // invalid authorization specification / password
    if ($state === '42501') return 403;             // insufficient_privilege
    if (substr($state, 0, 2) === '08') return 502;  // connection exception — database went away
    $c = $state[0];
    if ($c === '5' || $c === 'X') return 500;       // server-side: resources (53), operator (57), system (58), internal (XX)
    return 400;                                     // syntax, undefined objects, data/integrity — the client's SQL
}

// Run one statement and, on PostgreSQL error, fail with the SQLSTATE-aware status.
// Uses the async API: a failed pg_query() leaves no result object to read the
// SQLSTATE from, while pg_send_query() -> pg_get_result() yields one.
// Multi-statement strings keep the sync API's semantics: every result is drained,
// the FIRST failing statement fails the request (the server skips the rest), and
// with no error the LAST successful result is returned — pg_query() also returned
// only the last one. Reading just the first pg_get_result() would swallow errors
// of later statements and change multi-statement outcomes. COPY is the one
// exception to draining — see the comment inside the loop.
function pg_run($pg, string $sql, ?array $params = null) {
    $sent = $params === null ? @pg_send_query($pg, $sql) : @pg_send_query_params($pg, $sql, $params);
    if (!$sent) pg_fail($pg, 'Query failed', 502);

    $effective = null; // last successful result
    $error = null;     // first failure
    while (($r = @pg_get_result($pg)) !== false) {
        $status = pg_result_status($r);
        // COPY (TO STDOUT / FROM STDIN) moves the protocol into a streaming
        // sub-protocol. pg_get_result() never leaves it: it repeats the COPY
        // status forever, so a plain drain loop spins at 100% CPU (DoS, issue
        // #12) — and once in copy mode NOTHING else releases the connection
        // either: this PHP binding has no PQgetCopyData to consume the stream,
        // pg_close(), pg_cancel_query() and even request shutdown hang, and
        // server-side cancel/terminate do not change the client state either
        // (all verified against PostgreSQL 16). pg_connection_reset() —
        // PQreset: drop the socket, reconnect with the same conninfo — is the
        // one call that provably leaves copy mode and returns a working
        // connection; stateless per-request connections make that reconnect
        // free of side effects. The JSON API cannot stream COPY data by
        // design, so the request fails deliberately instead.
        if ($status === PGSQL_COPY_IN || $status === PGSQL_COPY_OUT) {
            @pg_connection_reset($pg);
            if ($error === null) {
                $error = ['state' => null, 'msg' => 'COPY ' . ($status === PGSQL_COPY_IN ? 'from stdin' : 'to stdout')
                    . ' streams data outside the SQL result protocol and is not supported by this API'];
            }
            pg_free_result($r);
            continue;
        }
        if ($status === PGSQL_TUPLES_OK || $status === PGSQL_COMMAND_OK) {
            if ($effective !== null) pg_free_result($effective);
            $effective = $r;
            continue;
        }
        if ($error === null) {
            if ($status === PGSQL_EMPTY_QUERY) {
                $error = ['state' => null, 'msg' => 'Empty query']; // the sync API failed on these too
            } else {
                $error = [
                    'state' => pg_result_error_field($r, PGSQL_DIAG_SQLSTATE) ?: null,
                    'msg'   => trim(pg_result_error($r)) ?: pg_last_error($pg) ?: 'Query failed',
                ];
            }
        }
        pg_free_result($r);
    }

    if ($error !== null) {
        @pg_close($pg);
        fail($error['msg'], pg_http_for($error['state']), $error['state'] ? ['sqlstate' => $error['state']] : []);
    }
    if ($effective === null) pg_fail($pg, 'Query failed', 502); // e.g. connection lost mid-flight
    return $effective;
}

function random_conn_id(int $len = 4, int $tries = 10): string {
    // Human-friendly, URL-safe alphabet (no 0/O, no I/l/1)
    $alphabet = '23456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz_';
    $max = strlen($alphabet) - 1;

    for ($t = 0; $t < $tries; $t++) {
        $bytes = random_bytes($len);
        $id = '';

        for ($i = 0; $i < $len; $i++) {
            $id .= $alphabet[ord($bytes[$i]) % ($max + 1)];
        }

        if (!isset($_SESSION['connections'][$id])) {
            return $id;
        }
    }

    // If we are here — something is seriously wrong
    fail('Unable to generate unique connection id after '
        . $tries . ' attempts. Increase id length or check session state.', 500);
}

function pg_service_connection(string $service, array $credentials, array $services): mixed
{
    // The allowlist is the authority on what this installation exposes. It is
    // revalidated on EVERY connection, including reconnects from stored session
    // state, so a service removed from the config stops working immediately
    // and existing-but-unpublished services are unreachable (issue #17).
    if (!isset($services[$service]) || !is_array($services[$service])) {
        fail('Unknown service: ' . $service, 404);
    }

    // libpq resolves the service definition; the only client-controlled values
    // are the login role and its password. Explicit parameters override the
    // service file's entries, so per-user PostgreSQL authentication is
    // preserved. Everything else about the destination (host, port, dbname,
    // sslmode, ...) is the administrator's service configuration and can never
    // arrive from the client — there is no parameter merging here anymore.
    $quote = static function (string $v): string {
        // libpq conninfo quoting: a value with whitespace, quotes or backslashes
        // becomes a single-quoted literal with escaped backslashes and quotes,
        // so no value can smuggle additional parameters into the conninfo.
        return preg_match('/[\s\'\\\\]/', $v)
            ? "'" . str_replace(["\\", "'"], ["\\\\", "\\'"], $v) . "'"
            : $v;
    };

    $parts = ['service=' . $quote($service)];
    foreach (['user', 'password'] as $field) {
        $v = $credentials[$field] ?? null;
        if (is_string($v) && $v !== '') $parts[] = $field . '=' . $quote($v);
    }

    // Capture the warning from this attempt: there is no connection object for
    // pg_last_error() when pg_connect() fails, and a default connection could be stale.
    $warning = null;
    $conninfo = implode(' ', $parts);
    set_error_handler(static function (int $severity, string $message) use (&$warning): bool {
        if ($severity !== E_WARNING) return false;
        $warning = $message;
        return true;
    }, E_WARNING);
    try {
        $pg = pg_connect($conninfo, PGSQL_CONNECT_FORCE_NEW);
    } finally {
        restore_error_handler();
    }
    if (!$pg) {
        $details = is_string($warning) && $warning !== '' ? $warning : 'pg_connect() failed';
        // Redact every secret we know about BEFORE the message reaches the log
        // or the client. The diagnostic itself stays visible (maintainer
        // decision on issue #13: do not replace it with a generic error) —
        // only the secret substrings are masked.
        $secret = $credentials['password'] ?? '';
        if (is_string($secret) && $secret !== '') $details = str_replace($secret, '[redacted]', $details);
        // an echoed conninfo string carries password=... as well
        $details = preg_replace("/password=(?:'[^']*'|[^'\s]*)/", 'password=[redacted]', $details) ?? $details;
        error_log('pgsql_api: pg_connect failed: ' . $details);
        fail('Could not connect to database', 502, ['details' => $details]);
    }
    return $pg;
}


// CSRF: only JSON bodies are accepted. A cross-site page cannot send
// Content-Type: application/json without a CORS preflight, which this script never approves.
$ctype = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0]));
if ($ctype !== 'application/json') fail('Content-Type must be application/json', 415);

$in = json_decode(file_get_contents('php://input'), true);
if (!is_array($in)) fail('Request body must be a JSON object');
$action = $in['action'] ?? null;

if (!$action) fail('Missing action');

if ('get_services' === $action) {
    session_write_close(); // no session state needed: release the lock
    $out = [];
    foreach ($pgsql_services as $service_id => $meta) {
        $out[$service_id] = [
            'name' => $meta['name'] ?? $service_id,
            'class' => $meta['class'] ?? null,
            'description' => $meta['description'] ?? null,
        ];
    }
    j(['data' => $out]);
}

// Full logout: destroys the whole PHP session server-side — including every stored
// connection and its credentials — and clears the session cookie. By owner decision
// logout is a complete session teardown, not a per-connection disconnect.
// Notes:
// - requests already in flight have read the session earlier and run to completion
//   under the credentials they started with; they are not revoked by logout.
// - the PHP session is expected to be owned by pgsql_api; if it were shared with
//   other applications on the same host, they would be logged out as well.
if ('logout' === $action) {
    // Capture the id BEFORE the destroy attempt: PHP clears it even when the
    // deletion fails, and the id is the only handle for matching the failure
    // in the log (as a non-reversible fingerprint).
    $sid = session_id();
    $_SESSION = [];
    if (!@session_destroy()) {
        // A failed deletion leaves the stored credentials in place and the
        // session potentially usable with the still-valid cookie: report the
        // failure instead of confirming a logout that did not happen. A
        // write-back of the emptied data cannot help — it hits the same
        // permission gate that blocked the deletion (verified: the session
        // file survives unchanged after a failed destroy, even at shutdown).
        error_log('pgsql_api: session_destroy failed (session fingerprint '
            . substr(hash('sha256', (string)$sid), 0, 12) . ')');
        fail('Session could not be destroyed', 500);
    }
    if (ini_get('session.use_cookies')) {
        $cp = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires'  => time() - 42000,
            'path'     => $cp['path'],
            'domain'   => $cp['domain'],
            'secure'   => $cp['secure'],
            'httponly' => $cp['httponly'],
            'samesite' => $cp['samesite'],
        ]);
    }
    j(['data' => ['logout' => true]]);
}

if ('connect' === $action) {
    if (!isset($in['service']) || !is_string($in['service'])) fail('Missing service');
    $in['conn_id'] ??= random_conn_id(4);
    $c = $in['credentials'] ?? [];
    if (!is_array($c)) fail('credentials must be an object');

    // Issue #17: the service name is the only destination choice the client
    // makes, and user/password are the only values it authenticates with.
    // Unsupported connection parameters are rejected explicitly instead of
    // being ignored — silent acceptance would hide bypass attempts.
    foreach (array_keys($c) as $k) {
        if (!in_array($k, ['user', 'password'], true)) fail('Unsupported connection parameter: ' . $k);
    }
    $c = [
        'service'  => $in['service'],
        'user'     => isset($c['user']) ? (string)$c['user'] : null,
        'password' => isset($c['password']) ? (string)$c['password'] : null,
    ];

    $pg = pg_service_connection($c['service'], $c, $pgsql_services);

    $res_dbrole = pg_run($pg, "select session_user, current_role");

    $val_dbrole = pg_fetch_assoc($res_dbrole) ?: []; pg_free_result($res_dbrole);

    // first successful login in this session: new session id (session fixation)
    if (!$_SESSION['connections']) session_regenerate_id(true);

    $_SESSION['connections'][$in['conn_id']] = array_merge(
        $c,
        $val_dbrole
        );

    $_SESSION['default_connection'] ??= $in['conn_id'];
    session_write_close();

    @pg_close($pg);

    j([ 'data' => array_merge( ['conn_id' => $in['conn_id']], $val_dbrole ) ]);
}


// all following actions can only happen if we have a valid connection. we pick a connection id:
$conn_id = $in['conn_id'] ?? $_SESSION['default_connection'];
// handling missing or broken connections:
if (!isset($_SESSION['connections'][$conn_id])) fail('Connection not found: ' . $conn_id, 404);

$c = $_SESSION['connections'][$conn_id]; //connection
// Legacy session records (pre-service profiles) carry no service name: they
// must not bypass the current restrictions, so they are unusable — reconnect.
if (!isset($c['service']) || !is_string($c['service'])) fail('Connection not found (legacy session format): ' . $conn_id, 404);

// Only set_role writes to the session. Everything else releases the session lock now,
// so independent requests of one browser run in parallel.
if ('set_role' !== $action) session_write_close();

// The allowlist is revalidated inside — a service removed from the config
// stops working here as well.
$pg = pg_service_connection($c['service'], $c, $pgsql_services);

// Switching the current role. PostgreSQL decides whether the switch is allowed;
// it is checked with SET ROLE right now and only then stored in the session,
// so upcoming queries actually run under this role. This is a convenience
// default only, not a security boundary: the client may send its own SET ROLE
// inside arbitrary SQL (push-down — PostgreSQL decides, see issue #15).
if ('set_role' === $action) {
    if (!array_key_exists('role', $in)) fail('Missing role');
    $role = $in['role'] ?? $c['session_user']; // null = back to the login role
    // insufficient_privilege (42501) -> 403, an unknown role name (22023) -> 400
    pg_run($pg, 'SET ROLE ' . pg_escape_identifier($pg, (string)$role));
    $_SESSION['connections'][$conn_id]['current_role'] = (string)$role;
    session_write_close();
    @pg_close($pg);
    j(['data' => ['current_role' => (string)$role]]);
}

// changing current role for upcoming queries, if we have one.
// Re-applied per request because connections are stateless. Convenience
// default only, not a security boundary (see comment at set_role above).
$role = $c['current_role'] ?? null;
if ($role) {
    pg_run($pg, 'SET ROLE ' . pg_escape_identifier($pg, (string)$role));
}

if ('list_roles' === $action) {
    $res = pg_run($pg, "
        SELECT json_build_object(
            'all_roles',
                json_agg(r.rolname ORDER BY r.rolname)
                    FILTER (WHERE pg_has_role(session_user, r.oid, 'USAGE')),
            'current_roles',
                json_agg(r.rolname ORDER BY r.rolname)
                    FILTER (WHERE pg_has_role(current_user, r.oid, 'USAGE'))
        ) AS roles
        FROM pg_roles r
    ");

    $row = pg_fetch_assoc($res);
    @pg_close($pg);
    j(['data' => $row['roles']]);
} 

if ('query' === $action) {
    if (!isset($in['sql']) || !is_string($in['sql'])) fail('Missing sql');

    // params: optional list for $1, $2, ... placeholders — values never become part of the SQL string
    if (isset($in['params'])) {
        if (!is_array($in['params']) || !array_is_list($in['params'])) fail('params must be an array');
        $params = array_map(fn($v) => is_bool($v) ? ($v ? 't' : 'f') : (is_array($v) ? json_encode($v) : $v), $in['params']);
        $res = pg_run($pg, $in['sql'], $params);
    } else {
        $res = pg_run($pg, $in['sql']);
    }

    $rows = pg_fetch_all($res);
    $meta = ['affected_rows' => pg_affected_rows($res)];

    @pg_close($pg);

    j(['data' => $rows ?: [], 'meta' => $meta]);
}

fail('Invalid action: ' . $action);
