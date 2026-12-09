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

// Event layer settings (optional, see docs/EVENTS.md). Old configs without them keep working.
$pgsql_events = ($pgsql_events ?? []) + [
    'secret' => getenv('PGSQL_EVENT_SECRET') ?: null, // shared HMAC secret with notifyd
    'ttl'    => 300,                                  // token lifetime, seconds
];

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

function b64url(string $s): string {
    return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
}

// Run one statement and, on PostgreSQL error, fail with the SQLSTATE-aware status.
// Uses the async API: a failed pg_query() leaves no result object to read the
// SQLSTATE from, while pg_send_query() -> pg_get_result() yields one.
// Multi-statement strings keep the sync API's semantics: every result is drained,
// the FIRST failing statement fails the request (the server skips the rest), and
// with no error the LAST successful result is returned — pg_query() also returned
// only the last one. Reading just the first pg_get_result() would swallow errors
// of later statements and change multi-statement outcomes.
function pg_run($pg, string $sql, ?array $params = null) {
    $sent = $params === null ? @pg_send_query($pg, $sql) : @pg_send_query_params($pg, $sql, $params);
    if (!$sent) pg_fail($pg, 'Query failed', 502);

    $effective = null; // last successful result
    $error = null;     // first failure
    while (($r = @pg_get_result($pg)) !== false) {
        $status = pg_result_status($r);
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

function pg_connection(array $connection, array $profile): mixed
{
    $p = array_merge($connection, $profile);

    $keys = ['service','host','hostaddr','port','dbname','user','password','sslmode','connect_timeout','options','application_name'];

    $parts = [];
    foreach ($keys as $k) {
        if (!isset($p[$k]) || $p[$k] === '') continue;
        $v = (string)$p[$k];
        if (preg_match('/[\s\'\\\\]/', $v)) $v = "'" . str_replace(["\\","'"], ["\\\\","\\'"], $v) . "'";
        $parts[] = $k . '=' . $v;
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
        foreach ([$connection['password'] ?? '', $profile['password'] ?? ''] as $secret) {
            if (is_string($secret) && $secret !== '') $details = str_replace($secret, '[redacted]', $details);
        }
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

if ('get_profiles' === $action) {
    session_write_close(); // no session state needed: release the lock
    $out = [];
    foreach ($pgsql_profiles as $profile_id => $p) {
        $out[$profile_id] = [
            'name' => $p['name'] ?? $profile_id,
            'class' => $p['class'] ?? null,
            'description' => $p['description'] ?? null,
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
    $_SESSION = [];
    // If the handler cannot remove the server-side state, an old cookie could
    // keep working: refuse to confirm a logout that did not happen. The
    // emptied $_SESSION is written back on shutdown, so a mere deletion
    // failure still wipes the stored connections and credentials.
    if (!@session_destroy()) {
        // The session id is the session key and may still be usable after a
        // failed deletion — log only a non-reversible fingerprint of it.
        error_log('pgsql_api: session_destroy failed (session fingerprint '
            . substr(hash('sha256', (string)session_id()), 0, 12) . ')');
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
    if (!isset($in['profile_id']) || !is_string($in['profile_id'])) fail('Missing profile_id');
    $in['conn_id'] ??= random_conn_id(4);
    $c = $in['credentials'] ?? [];
    if (!is_array($c)) fail('credentials must be an object');
    // limiting app_name to 64 chars:
    if (isset($c['application_name'])) $c['application_name'] = substr((string)$c['application_name'], 0, 64);

    $p = $pgsql_profiles[$in['profile_id']] ?? null;
    if (!is_array($p)) fail('Unknown profile_id: ' . $in['profile_id'], 404);

    $pg = pg_connection($c, $p);

    $res_dbrole = pg_run($pg, "select session_user, current_role");

    $val_dbrole = pg_fetch_assoc($res_dbrole) ?: []; pg_free_result($res_dbrole);

    // first successful login in this session: new session id (session fixation)
    if (!$_SESSION['connections']) session_regenerate_id(true);

    $_SESSION['connections'][$in['conn_id']] = array_merge(
        $c,
        ['profile_id'   => $in['profile_id']],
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
$p = $pgsql_profiles[$c['profile_id']] ?? null; //profile
if (!is_array($p)) fail('Unknown profile_id: ' . ($c['profile_id'] ?? ''), 404);

// Only set_role writes to the session. Everything else releases the session lock now,
// so independent requests of one browser run in parallel.
if ('set_role' !== $action) session_write_close();

$pg = pg_connection($c, $p);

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

// Token for the event daemon (notifyd). What the client may see is decided by
// the database: notify.claims() runs under the user's current role.
if ('event_token' === $action) {
    if (empty($pgsql_events['secret'])) { @pg_close($pg); fail('Event layer is not configured', 501); }
    if (empty($p['events_url'])) { @pg_close($pg); fail('Profile has no events_url', 501); }

    $row = pg_fetch_assoc(pg_run($pg, 'select session_user as sub, current_user as role, notify.claims()::text as claims')) ?: [];
    @pg_close($pg);

    $now = time();
    $claims = [
        'aud'    => $p['events_aud'] ?? $c['profile_id'],
        'sub'    => $row['sub'],
        'role'   => $row['role'],
        'topics' => json_decode($row['claims'] ?? null, true) ?: new stdClass(),
        'iat'    => $now,
        'exp'    => $now + (int)$pgsql_events['ttl'],
    ];
    $head = b64url(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
    $body = b64url(json_encode($claims, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $sig  = b64url(hash_hmac('sha256', "$head.$body", $pgsql_events['secret'], true));

    j(['data' => ['token' => "$head.$body.$sig", 'url' => $p['events_url'], 'exp' => $claims['exp']]]);
}

@pg_close($pg);
fail('Invalid action: ' . $action);
