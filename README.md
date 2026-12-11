# pgsql_api

A lightweight JavaScript API for PostgreSQL: a browser client talks to a single PHP
endpoint, which connects to PostgreSQL per request.

```
JS (pgsql.js)  >  AJAX  >  PHP (pgsql.php)  >  PostgreSQL
```

**Push-down design:** PostgreSQL owns authentication, authorization, and data access.
The API deliberately transports arbitrary SQL — there is no parallel permission layer
in PHP. PostgreSQL decides what a client may do. See [Security](#security).

## Files

| File | Purpose |
|---|---|
| `pgsql.php` | The PHP endpoint (no framework, no dependencies) |
| `pgsql.js` | Browser client (`Pgsql` class, no build step) |
| `pgsql_config.php` | Allowlist of exposed libpq service names |
| `tests/connect_errors.php` | HTTP test for connection-failure handling |

## Setup

1. Serve `pgsql.php` with a PHP web server (PHP 8+, `pgsql` extension, HTTPS — the
   session cookie is `Secure`-only).
2. Define libpq service definitions for your databases in the PostgreSQL client
   configuration (a file named by `PGSERVICEFILE`, `~/.pg_service.conf`, or the
   system-wide `pg_service.conf`) — as the administrator.
3. Expose the service names you want in `pgsql_config.php`.
4. Include `pgsql.js` in your page.

```html
<script src="pgsql.js"></script>
```

The client finds `pgsql.php` next to its own `<script src>` location; override with
`new Pgsql({ baseUrl: ... })`.

### Services (`pgsql_config.php` + service definitions)

Connections use **native libpq service definitions**. All connection parameters —
`host`, `hostaddr`, `port`, `dbname`, `sslmode`, `options`, … — live in the
PostgreSQL client configuration and are managed by the administrator; pgsql_api
never locates, reads, parses or writes service files. The client names a service
and authenticates with `user`/`password`; every other connection parameter is
rejected explicitly (issue #17).

```php
<?php
// pgsql_config.php — the allowlist + presentation metadata only:
$pgsql_services = [
    'dev_local' => [
        'class' => 'dev',                       // optional display fields:
        'description' => 'Localhost dev db',    // name, class, description
    ],
];
```

```ini
# the administrator's service definition (e.g. ~/.pg_service.conf):
[dev_local]
host=localhost
port=5432
dbname=dev
```

Reference: [libpq service files](https://www.postgresql.org/docs/current/libpq-pgservice.html).

## Client API (`pgsql.js`)

```js
const db = new Pgsql();                       // or createPgsql()
await db.connect('dev_local', user, password); // returns {conn_id, session_user, current_role}
const res = await db.query('select * from t where id = $1', { params: [42] });
await db.setRole('reporting_role');            // null switches back to the login role
const roles = await db.listRoles();            // {all_roles: [...], current_roles: [...]}
const services = await db.getServices();
await db.logout();
```

- The first `connect()` becomes the default connection; pass `conn_id` to address
  others (`query(sql, { connId })`, `connect(service, user, pw, { connId })`).
- `connect()` pins the returned `conn_id` client-side; `logout()` clears it.
- Errors throw with `e.status` (HTTP code) and `e.payload` (server body).
- `opts.signal` (AbortSignal) is forwarded to `fetch()` on every call.

## Server actions (HTTP contract)

One endpoint, `POST` with `Content-Type: application/json`:

```json
{"action": "get_services"}
{"action": "connect", "service": "dev_local", "credentials": {"user": "...", "password": "..."}}
{"action": "set_role", "role": "some_role"}
{"action": "list_roles"}
{"action": "query", "sql": "select * from t where id = $1", "params": [42]}
{"action": "logout"}
```

Successful responses are `{ "data": ... , "meta": ... }`; errors are
`{ "error": "...", "details"?: "...", "sqlstate"?: "XXXXX" }` with a fitting HTTP
status. PostgreSQL errors are returned verbatim (the client wrote the SQL); when
the SQLSTATE is known, it is included and mapped conservatively:

| Status | Meaning |
|---|---|
| 400 | Missing/invalid input, or SQL PostgreSQL rejected (syntax, unknown objects, data/integrity errors) |
| 401 | PostgreSQL rejected the credentials (SQLSTATE class 28) |
| 403 | Insufficient privilege (42501), e.g. a denied `SET ROLE` |
| 404 | Unknown `service` or connection id |
| 415 | Content-Type is not `application/json` |
| 500 | Server-side PostgreSQL failure (resources, operator intervention, system, internal) |
| 502 | Could not connect to PostgreSQL / connection lost (SQLSTATE class 08) |

Behavior notes:

- Connections are **stateless**: opened per request, closed afterwards. Therefore
  transactions, temp tables, and prepared statements only live within one request.
- The connection target is built exclusively from the service definition plus the
  submitted `user`/`password`. Explicit client values override the service
  definition's own entries (documented libpq precedence), so per-user PostgreSQL
  authentication is preserved. Any other client-supplied connection parameter is
  rejected with 400 (issue #17).
- `params` are bound with `pg_query_params` — values never become part of the SQL
  string (booleans → `'t'/'f'`, arrays → JSON, `null` → SQL NULL).
- Multi-statement strings keep the classic semantics: the first failing statement
  fails the request (the server skips the rest), otherwise the **last** statement's
  result is returned — `SELECT 1; SELECT 2` answers `2`, and `SELECT 1; SELECT 1/0`
  is an error.
- `COPY ... TO STDOUT` / `FROM STDIN` are not supported (issue #12): they stream
  data outside the SQL result protocol, which a JSON response cannot carry. Such
  statements fail the request with 400 and a deliberate error message; the
  connection is reset, so the worker stays healthy. Server-side `COPY TO/FROM`
  files and programs is untouched — PostgreSQL's role system governs it
  (see SECURITY.md). Bulk data flows belong to dedicated tooling (e.g. PGIngest's
  file-based `\copy`), not to this API.
- `set_role` runs `SET ROLE` first; PostgreSQL decides, and only success is stored in
  the session. It is re-applied as a separate statement before every subsequent
  request. This is a **convenience default, not a security boundary** — arbitrary SQL
  may contain its own `SET ROLE` (push-down).
- Query errors return PostgreSQL's message verbatim (the client wrote the SQL).
  Connection-failure details are sent with 502; secrets (passwords, a conninfo
  string) are redacted from those details **before** they reach the server log or
  the response — the rest of the diagnostic stays visible.
- `logout` destroys the **entire** PHP session server-side — all connections and
  their credentials — and clears the session cookie. If the session handler cannot
  remove the server-side state, logout responds 500 and clears nothing rather than
  claiming success. Requests already in flight are not revoked.

## Security

pgsql_api extends PostgreSQL's own authentication surface to the browser; the PHP
layer adds no permission logic of its own (push-down):

- `pg_hba.conf` decides who can get in — default-deny, superusers included; this API
  performs no role-attribute checks in PHP (owner decision, issue #15). GRANTs and
  RLS decide what a connected role may do: anyone reaching the endpoint may send
  arbitrary SQL from the browser console, by design.
- **Service definitions pin the target** (issue #17): the client names a service
  from the installation allowlist and may send only `user` and `password` — every
  other connection parameter is rejected explicitly, so a client cannot redirect
  the connection via `hostaddr`, `port`, `options`, … Service definitions are
  administrator-managed libpq configuration; explicit client `user`/`password`
  override the definition's own entries, preserving per-user authentication.
- CSRF: only `application/json` bodies are accepted, cookies are `SameSite=Strict`,
  and the session id is regenerated at the first successful `connect`
  (`session.use_strict_mode` is enabled).
- Database credentials are stored in plaintext in the PHP session — an accepted
  residual risk (issue #11). The reasoning, the rejected alternatives (split-key
  encryption, per-request passwords, persistent connections), and the criteria for
  revisiting are documented in SECURITY.md, as are error/SQLSTATE transparency and
  secret redaction in logs.

**Full threat model, decision trail, and the deployment hardening checklist:
[SECURITY.md](SECURITY.md).** Keep this section in sync with it.

## Testing

```bash
php tests/connect_errors.php    # connect failures: diagnostics visible, secrets redacted (also in the log)
php tests/logout_destroy.php    # logout must not confirm a session it could not destroy
node tests/client_connid.mjs    # client connection routing (conn_id per call/pinned)
```

The PHP tests need the `pgsql` extension and spin up throwaway built-in servers; the
Node test needs Node 18+. No running PostgreSQL is required. For manual end-to-end
checks: `php -S 127.0.0.1:8080` in the repo root plus a database reachable via
`pgsql_config.php`.

## License

MIT
