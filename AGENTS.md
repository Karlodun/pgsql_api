# AGENTS.md — Guidance for AI tools working on pgsql_api

## What this project is

One PHP endpoint (`pgsql.php`) plus one browser client (`pgsql.js`). JavaScript >
AJAX > PHP > PostgreSQL. No framework, no build step, no dependencies.

**Push-down design — do not "fix" it:** PostgreSQL owns authentication,
authorization, and data access. The API deliberately transports arbitrary SQL; there
is no parallel ACL or validation layer in PHP. That is a decision, not an omission
(its consequences are documented in the README and issue #15). Restricting SQL or
adding permission logic here changes the design — ask the owner first.

## Architecture facts (keep them true)

- Connection parameters live in the PHP session; actual DB connections are
  **stateless** — opened per request, closed afterwards. Consequences: no
  cross-request transactions, no cross-request temp tables.
- `set_role` is validated with a real `SET ROLE`, then stored in the session and
  re-applied before every request as a separate statement. It is a convenience
  default, **not** a security boundary (client SQL may contain its own `SET ROLE`).
- `logout` destroys the **entire** PHP session (all connections, all credentials) and
  clears the cookie. Never weaken it to a per-connection disconnect (owner decision).
  If `session_destroy()` fails, logout responds 500 and clears nothing — the
  credentials may remain in place (same permission gate), and success is only ever
  reported for a confirmed teardown. Capture the session id **before** the destroy
  attempt for the log fingerprint: PHP clears it even on failure.
- Statements run through `pg_run()`, which reads the SQLSTATE from the result even
  on failure and maps it conservatively (28→401, 42501→403, 08→502, classes
  53/57/58/XX→500, else 400; see `pg_http_for()`). Do not blanket-classify SQL
  errors; keep the message verbatim and include the SQLSTATE.
- `pg_run()` **drains every result** of the statement string: the first failing
  statement fails the request, otherwise the LAST successful result is returned
  (parity with the sync API). Never read just the first `pg_get_result()` — that
  swallowed errors of later statements and changed multi-statement outcomes;
  `tests/sql_semantics.php` guards this (self-skips without a local PostgreSQL).
  COPY is the one exception to draining: `COPY TO STDOUT/FROM STDIN` moves the
  protocol into a streaming mode the drain loop cannot leave (the loop would
  spin at 100% CPU — DoS, issue #12). On a COPY status `pg_run()` calls
  `pg_connection_reset()` — the only verified working exit (closing, canceling,
  consuming and even server-side cancel/terminate all hang or never release the
  client) — and fails the request deliberately.
- `connect` performs **no role-attribute checks** in PHP: whether a role — superuser
  included — may authenticate is decided by PostgreSQL itself (`pg_hba.conf`,
  service definitions, role grants). Owner decision 2026-12-09; do not add PHP-side
  rejects for superuser or other role attributes.
- **The connection destination comes exclusively from libpq service definitions**
  (issue #17, owner decision 2026-12-11): the client names a service from the
  allowlist in `pgsql_config.php` and may send only `user` and `password`; anything
  else is rejected explicitly. PHP never locates, reads, parses or writes service
  files, and never merges arbitrary client parameters into the conninfo — do not
  reintroduce a profile/parameter-merging abstraction. The allowlist is
  revalidated on every connection, including stored-session reconnects; legacy
  session records are unusable by design.
- Query errors are returned verbatim to the client (the client wrote the SQL);
  `pg_connect` diagnostics are scrubbed for secrets and logged server-side.
- Errors use `fail()` / `pg_fail()` with proper HTTP status codes (see README).
- Only `application/json` bodies are accepted (CSRF); the session id is regenerated
  on first successful connect.

## Server actions (the whole contract)

`get_services`, `connect`, `set_role`, `list_roles`, `query` (with `params` for
`pg_query_params`), `logout`.

## Code style

- Match the surrounding code: minimal, procedural, inline comments explain *why*.
  This project favors small flat scripts over structure for its own sake — apply
  SOLID/modularity where it serves readability, don't introduce classes and layers
  per checklist.
- PHP 8+, `declare(strict_types=1)`; client is plain ES6+.
- Respect existing behavior: changes must stay backward-compatible for old configs
  and old client calls unless the owner agrees otherwise.
- If an error is identified, fix it before adding features.

## Testing

```bash
php tests/connect_errors.php    # connect failures: diagnostics visible, secrets redacted
php tests/logout_destroy.php    # logout failure semantics
node tests/client_connid.mjs    # client conn_id routing
php tests/sql_semantics.php     # multi-statement + COPY semantics over HTTP
```

The first three run without a live PostgreSQL; `sql_semantics.php` self-skips
unless a local cluster is reachable via socket/peer auth (CI provides one). For
manual end-to-end checks use `php -S` plus a database reachable via
`pgsql_config.php`. Update or add tests in
the same change when behavior changes — every fix above carries its regression
test.

## Documentation

`README.md` is the single source of truth for users. **`SECURITY.md` is the
authoritative record of the threat model and all security decisions** (including
the accepted residual risk on issue #11 and the rejected alternatives) — security
relevant changes update it in the same change. When a change alters behavior,
update the README in the same change. This file (AGENTS.md) is for AI contributors;
keep it consistent with the code.

## Open threads

- Issue #11 (plaintext credentials in session): open by owner decision.
- Issues #15/#16: security model documentation / docs consistency.
- PR #9 (`feature/event-layer`): unmerged; its pgsql.php fixes are already in main,
  the Rust daemon (`notifyd/`) has never been compiled — needs `cargo build && cargo
  test` before any merge.
