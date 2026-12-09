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
| `pgsql_config.php` | Connection profiles |
| `tests/connect_errors.php` | HTTP test for connection-failure handling |

## Setup

1. Serve `pgsql.php` with a PHP web server (PHP 8+, `pgsql` extension, HTTPS — the
   session cookie is `Secure`-only).
2. Define your connection profiles in `pgsql_config.php`.
3. Include `pgsql.js` in your page.

```html
<script src="pgsql.js"></script>
```

The client finds `pgsql.php` next to its own `<script src>` location; override with
`new Pgsql({ baseUrl: ... })`.

### Profiles (`pgsql_config.php`)

A profile may set any PostgreSQL conninfo key — e.g. `service`, `host`, `hostaddr`,
`port`, `dbname`, `user`, `password`, `sslmode`, `connect_timeout`, `options`,
`application_name`. Anything a profile omits can be supplied per connect call by the
client (typically `user` and `password`); profile values win over client values.
Omitting `host` uses the Unix socket (e.g. peer auth).

```php
<?php
$pgsql_profiles = [
    'dev_local' => [
        'host' => 'localhost',
        'dbname' => 'dev',
        'port' => 5432,
        'class' => 'dev',                       // optional display fields:
        'description' => 'Localhost dev db',    // name, class, description
    ],
];
```

## Client API (`pgsql.js`)

```js
const db = new Pgsql();                       // or createPgsql()
await db.connect('dev_local', user, password); // returns {conn_id, session_user, current_role}
const res = await db.query('select * from t where id = $1', { params: [42] });
await db.setRole('reporting_role');            // null switches back to the login role
const roles = await db.listRoles();            // {all_roles: [...], current_roles: [...]}
const profiles = await db.getProfiles();
await db.logout();
```

- The first `connect()` becomes the default connection; pass `conn_id` to address
  others (`query(sql, { connId })`, `connect(profile, user, pw, { connId })`).
- `connect()` pins the returned `conn_id` client-side; `logout()` clears it.
- Errors throw with `e.status` (HTTP code) and `e.payload` (server body).
- `opts.signal` (AbortSignal) is forwarded to `fetch()` on every call.

## Server actions (HTTP contract)

One endpoint, `POST` with `Content-Type: application/json`:

```json
{"action": "get_profiles"}
{"action": "connect", "profile_id": "dev_local", "credentials": {"user": "...", "password": "..."}}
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
| 404 | Unknown `profile_id` or connection id |
| 415 | Content-Type is not `application/json` |
| 500 | Server-side PostgreSQL failure (resources, operator intervention, system, internal) |
| 502 | Could not connect to PostgreSQL / connection lost (SQLSTATE class 08) |

Behavior notes:

- Connections are **stateless**: opened per request, closed afterwards. Therefore
  transactions, temp tables, and prepared statements only live within one request.
- `params` are bound with `pg_query_params` — values never become part of the SQL
  string (booleans → `'t'/'f'`, arrays → JSON, `null` → SQL NULL).
- Multi-statement strings keep the classic semantics: the first failing statement
  fails the request (the server skips the rest), otherwise the **last** statement's
  result is returned — `SELECT 1; SELECT 2` answers `2`, and `SELECT 1; SELECT 1/0`
  is an error.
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

## Events (near real-time updates)

Change notifications for many clients without keeping database connections open:
a registry table (`notify.registry`), a change log (`notify.event`) filled by a
generic trigger, and `notifyd`, a small Rust daemon with one `LISTEN` connection.
Clients poll it every ~30 s and can keep an SSE stream open for instant hints,
then re-read the data through `pgsql.php` with their own role — RLS stays in
charge.

```js
const feed = db.events({ onEvents: evs => ..., onReset: () => reloadAll() });
await feed.start();
```

Requires `sql/notify.sql` on the database, a running `notifyd`, and a profile with
`events_url` (+ `PGSQL_EVENT_SECRET` on the PHP side; `event_token` responds 501
until both are in place). See [docs/EVENTS.md](docs/EVENTS.md) (Russian) —
requirements, design, API contract, deployment.

## Security

pgsql_api extends PostgreSQL's own authentication surface to the browser; the PHP
layer adds no permission logic of its own (push-down):

- `pg_hba.conf` decides who can get in — default-deny, superusers included; this API
  performs no role-attribute checks in PHP (owner decision, issue #15). GRANTs and
  RLS decide what a connected role may do: anyone reaching the endpoint may send
  arbitrary SQL from the browser console, by design.
- Profiles pin the target: their values win over client input, so `user`/`dbname`/
  `host` can be locked server-side; by convention profiles carry no passwords.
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
