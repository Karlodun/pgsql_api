# Security — threat model, decisions, and hardening

This document is the authoritative record of pgsql_api's security model. `README.md`
carries the quick facts and links here; `AGENTS.md` tells contributors to keep both
in sync. Decision dates refer to 2026-12-09.

## Reporting

Please do **not** open public issues for exploitable findings. Use GitHub's private
vulnerability reporting on this repository, or contact the maintainer directly.
Hardening discussions and threat-model questions are welcome as normal issues
(#11 and #15 are the standing examples).

## Trust model (summary)

pgsql_api extends PostgreSQL's own authentication surface to the browser. The PHP
layer adds **no permission logic of its own** (push-down design):

- **`pg_hba.conf` decides who can get in.** Which roles may authenticate from the
  web server's address, with which method. pg_hba is default-deny: a role without a
  matching line cannot enter from the web server. This applies to superusers like
  to any other role — the API performs no role-attribute checks in PHP
  (owner decision, issue #15).
- **GRANTs and RLS decide what a connected role may do.** Anyone who reaches the
  endpoint may send arbitrary SQL from the browser console — by design. The PHP
  layer is authentication plumbing, not an application firewall.
- **Service definitions pin the target.** The client names a libpq service from the
  installation allowlist and may send only `user` and `password`; every other
  connection parameter (`hostaddr`, `port`, `dbname`, `sslmode`, `options`, …) is
  rejected explicitly, so a client cannot redirect the connection or scan internal
  destinations through connection errors (owner decision, issue #17). Explicit
  client `user`/`password` override the service definition's own entries
  (documented libpq precedence) — per-user authentication is preserved; service
  definitions may carry their own credentials, and the administrator is responsible
  for keeping them trusted, for the process environment, and for file permissions.
- Predefined-command designs (PostgREST-style RPC-only) would contradict the
  push-down decision and are not pursued.

## Threat model — attacker bands

| Attacker | Gets | Governing controls |
|---|---|---|
| Unauthenticated network client | Nothing without valid DB credentials | pg_hba (default-deny), SCRAM/peer auth |
| Cross-site page (CSRF) | Cannot drive the API | `Content-Type: application/json` only; `SameSite=Strict` cookies |
| XSS in the client app | Can act as the logged-in user (same as any session cookie app) | Inherent to session-cookie apps; the DB password itself never returns to the browser after `connect` |
| Passive file read on the server (LFI, shared-host neighbor, misconfiguration) | Session files — including stored DB credentials in plaintext | See "Credentials in the session" below; save_path isolation, permissions, short lifetime |
| Backup theft | Nothing, under the deployment assumption (sessions live on tmpfs and are never backed up; service definitions are administrator-managed files) | Must be **verified per deployment**, see checklist |
| Code execution on the server | Everything the service can do — including the plaintext credentials in process memory | Out of scope for any storage-side crypto (see below); the real boundaries are pg_hba, network segmentation, and DB-level privileges |

## Credentials in the PHP session — the issue #11 decision

**State (accepted residual risk, owner decision 2026-12-09):** `connect` stores
`user` and `password` in `$_SESSION['connections'][$conn_id]`. Because connections
are stateless — opened per request and closed afterwards — PHP needs the plaintext
password at every `pg_connect()`. Whoever can read files (or process memory) on the
server gets those credentials; that exposure is consciously accepted, mitigated by
deployment hardening (checklist below), **not** by cryptography.

The reasoning, so it does not get relitigated without new facts:

- **Storage-side cryptography cannot defend this architecture.** Any scheme still
  has PHP hold the plaintext at request time; an attacker with code execution on
  the server reads it in process memory regardless of how the session file is
  encrypted. "Full compromise" is therefore out of scope for every variant below —
  the discussion is strictly about the *passive file read* band.
- **Per-request password from the browser — rejected.** Moves the secret into JS
  memory and every hop; XSS reads the plaintext password instead of an opaque
  cookie. Maintainer decision (issue #11).
- **Persistent connections / connection pool per user — rejected.** Resource usage
  at the intended scale, and transaction-mode pooling would destroy the
  session-scoped features the design exists for (`SET ROLE`, temp tables,
  per-request SQL). Maintainer decision.
- **Encryption with a key on the same server — rejected.** The key sits next to the
  ciphertext; it adds little beyond the passive-read band and nothing at all
  against full compromise.
- **Split key (decryption key only in the client's cookie) — considered, rejected
  by the owner.** It genuinely protects the passive-read band (the server only ever
  holds ciphertext, the key lives solely in an HttpOnly cookie). But the key
  transits PHP memory on every request, so once an attacker is *on* the server the
  key is intercepted within one request — "encrypt" then only helps if a captured
  key compromises nothing (forward secrecy), which in this architecture can only be
  built via **credential rotation** (see below). The owner judged that combination
  too costly for the value; revisit only if the passive-read band becomes real
  (shared hosting, untrusted backup chains — currently ruled out by deployment,
  see checklist).
- **Credentials in APCu (shared memory) instead of session files — deferred, with a
  clear criterion.** Defeats file-read and backup theft entirely (memory is not a
  file), fails equally against code execution. Costs: PHP restart logs everyone
  out; single-server only. Adopt if a production deployment turns out **not** to
  run sessions on tmpfs.
- **Per-session throwaway DB roles / password rotation (`ALTER ROLE` on logout) —
  the only true forward-secrecy fix** (a captured credential dies with the
  session). Explicitly deferred: it needs a privileged rotation service, role
  churn, pg_hba handling for dynamic roles, and breaks simultaneous logins of one
  role. Revisit on compliance or concrete multi-tenant requirements.
- **Profiles carry no passwords by convention**, so session files are the only
  plaintext credential store in the project. Do not "fix" #11 by moving passwords
  into service definitions — that would trade one plaintext location for another and weaken
  the pinning story.

## Deployment hardening checklist

Verify per deployment; the development box satisfies these by default (/tmp is
tmpfs), production must be checked explicitly:

1. **HTTPS only.** The session cookie is `Secure`-only and will not travel over
   plain HTTP.
2. **Session storage.** Prefer tmpfs for `session.save_path` (dedicated directory,
   `0700`, owned by the PHP user). Check: `findmnt -no TARGET,FSTYPE <save_path>`.
   If it is *not* tmpfs, treat the passive-read band as open and evaluate the APCu
   variant above.
3. **Swap caveat.** tmpfs pages can be swapped out; plaintext session data can
   reach disk through swap. Use encrypted swap or no swap, or accept it explicitly.
4. **No backups of session storage.** Deployment assumption: session directories
   are excluded from backups. Backing them up would re-introduce the at-rest band.
5. **Short session lifetime.** `session.gc_maxlifetime` well below default
   (the cookie itself is session-scoped and dies with the browser).
6. **Session fixation.** `session.use_strict_mode = 1` is set in code; the id is
   regenerated at the first successful `connect`. Do not remove either.
7. **Rate limiting belongs outside PHP** — a stateless PHP counter is per-session
   and bypassable. Reverse proxy (`limit_req`) and/or PostgreSQL side
   (`auth_delay`, fail2ban on connection logs).
8. **pg_hba.** Only the roles that legitimately need the web server's address;
   SCRAM-SHA-256; no `trust` for network lines. Role attributes are server-trust
   decisions: connecting `superuser`/`pg_execute_server_program`/
   `pg_read_server_files`/`pg_write_server_files` roles through this API enables
   `COPY ... TO/FROM PROGRAM` and server file access — grant only knowingly.
9. **`SECURITY DEFINER` functions.** Arbitrary SQL will call them; audit their
   `EXECUTE` grants.
10. **Service definitions (issue #17).** The service file (`pg_service.conf`,
    `PGSERVICEFILE`) is the connection target authority: keep it root- or
    admin-owned with restrictive permissions, only define services that should be
    reachable from the web server, and remember that clients may still override
    `user`/`password` from it. pgsql_api reads no service files itself; the PHP
    process environment (`PGSERVICEFILE`, `PGSYSCONFDIR`, `PGPASSFILE`) determines
    what libpq resolves — for each PHP pool/user separately.
11. **Session ownership.** pgsql_api expects to own the PHP session; other apps on
    the same host would share (and be logged out by) `logout`.

## Error handling and information disclosure

- SQL errors are returned verbatim with their SQLSTATE (issues #12/#13: the client
  wrote the SQL — transparency beats generic messages; HTTP status supplements,
  never replaces, the diagnostic). Mapping in `pg_http_for()`: 28→401, 42501→403,
  08→502, classes 53/57/58/XX→500, else 400 — deliberately conservative.
- Connection-failure diagnostics are preserved, but known secrets (client password,
  the client password and `password=` patterns) are redacted **before** the message
  reaches the server log or the response (issue #13). The log is asserted in tests.
- `logout` reports success only for a confirmed session teardown; destroy failure
  responds 500 and clears nothing — the stored credentials then remain in place,
  since they sit behind the same permission gate as the failed deletion (issue #11
  follow-up; verified in `tests/logout_destroy.php`). Requests already in flight
  are not revoked — documented limitation. Failure log entries carry a SHA-256
  fingerprint of the session id, captured before the destroy attempt (PHP clears
  the id even on failure).
- The session id is regenerated at the first successful `connect`; connection ids
  are short random tokens used only within the authenticated session.

## COPY streaming — the issue #12 DoS decision

**Vector** (reported by Starframe, 2026-12-09): the multi-statement drain loop
in `pg_run()` (afe926c) never exits on `COPY ... TO STDOUT` / `FROM STDIN`.
Those statements move the wire protocol into a streaming sub-protocol;
`pg_get_result()` then repeats the COPY status forever — a worker spins at
100% CPU per such request. DoS class, one authenticated request per wedged
worker.

**Why ordinary escapes do not work** (all verified against PostgreSQL 16,
2026-12-11): the PHP binding has no `PQgetCopyData`, so the stream cannot be
consumed (`pg_consume_input`/`pg_connection_busy` never leave copy mode);
`pg_cancel_query()` hangs; `pg_close()` hangs; abandoning the connection hangs
the worker at request shutdown; server-side `pg_cancel_backend()` and even
`pg_terminate_backend()` succeed on the server but the client state does not
change. Once the COPY status is observed, the only verified recovery is
`pg_connection_reset()` (PQreset: drop the socket, reconnect with the same
conninfo) — it leaves copy mode immediately and returns a working connection;
stateless per-request connections make the reconnect free of side effects.

**Decision:** on a COPY status `pg_run()` resets the connection and fails the
request deliberately (400, explicit message; a COPY inside a multi-statement
string fails the whole request like any error). No SQL-text screening is added
— COPY streaming is rejected at the protocol level only, keeping the push-down
design intact. Streaming COPY to browser clients remains unsupported by
design: bulk flows belong to server-side tooling (e.g. PGIngest's file-based
`\copy`, executed by psql under its own role), where PostgreSQL's role system
is the authority. Guarded by `tests/sql_semantics.php` (a hung worker fails the
suite's HTTP timeout).

## Verification

- `php tests/connect_errors.php` — diagnostics visible, secrets redacted in
  response **and** server log.
- `php tests/logout_destroy.php` — logout refuses success when the session cannot
  be destroyed; idempotent on success.
- `node tests/client_connid.mjs` — client connection routing (conn_id per call vs.
  pinned), no PostgreSQL required.
- `php tests/sql_semantics.php` — multi-statement parity and the COPY
  reset-then-fail behavior over HTTP against a local cluster (self-skips without
  one; CI provides a container).
- Manual end-to-end: `php -S` plus a database reachable via `pgsql_config.php`.
