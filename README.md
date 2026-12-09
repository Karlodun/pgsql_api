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

### Trust model

pgsql_api extends PostgreSQL's own authentication surface to the browser. The PHP
layer adds no permission logic of its own (push-down) — three PostgreSQL mechanisms
do the real work:

- **`pg_hba.conf` decides who can get in.** Which roles may authenticate from the
  web server's address, with which method, is PostgreSQL's own access control —
  including for superusers. This API intentionally performs no role-attribute checks
  in PHP; if your pg_hba only has lines for your application roles, superusers
  cannot enter from the web server (no matching line means denied).
- **GRANTs and RLS decide what a connected role may do.** Anyone who reaches the
  endpoint may send any SQL from the browser console — by design. Treat the PHP
  layer as authentication plumbing, not as an application firewall.
- **Profiles pin the target.** Profile values win over client input: set `user`
  (and `dbname`, `host`) in a profile to lock connects to one role and database no
  matter what the client sends; combine with pg_hba for the source address.

### Consequences to take seriously

- A role that may authenticate through this API and holds `superuser`,
  `pg_execute_server_program`, `pg_read_server_files` or `pg_write_server_files`
  can read and execute on the database server (e.g. `COPY ... TO/FROM PROGRAM`).
  Granting those attributes is a server-trust decision, not a web-app decision.
- `SECURITY DEFINER` functions run with their owner's rights for everyone holding
  `EXECUTE` — audit those grants; arbitrary SQL will call them.
- Triggers with side effects (notifications, external calls) fire under the sending
  role's privileges, whenever that role reaches the table.
- Database credentials are stored **in plaintext in the PHP session** (deliberate
  owner decision, tracked in issue #11). Protect session storage: dedicated
  `session.save_path`, restrictive file permissions, short session lifetime, and
  include session files in your threat model for backups.
- CSRF: only `application/json` bodies are accepted and cookies are `SameSite=Strict`,
  so cross-site pages cannot drive the API. The session id is regenerated on the first
  successful `connect` (fixation).
- **Rate limiting belongs outside PHP**: a stateless PHP counter is per-session and
  bypassable. Use your reverse proxy (`limit_req`) and/or PostgreSQL-side measures
  (`auth_delay`, fail2ban on connection logs).
- `pgsql.php` expects to own the PHP session; other apps on the same host would share
  (and be logged out by) `logout`.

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
