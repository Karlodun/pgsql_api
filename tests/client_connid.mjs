// Client-side connection routing test (issue #16 follow-up): the server is
// stubbed out, we assert which conn_id each call emits.
// Run: node tests/client_connid.mjs   (Node 18+, no PostgreSQL needed)

globalThis.window = {};
const calls = [];
globalThis.fetch = async (url, init) => {
  calls.push({ url: String(url), body: JSON.parse(init.body) });
  return new Response(JSON.stringify({ data: { conn_id: "SRV", roles: {} } }), { status: 200 });
};

await import("../pgsql.js");
const { Pgsql } = globalThis.window;

function check(cond, what) {
  if (!cond) {
    console.error("FAIL: " + what + " — emitted conn_id: " + JSON.stringify(calls.at(-1).body.conn_id));
    process.exit(1);
  }
}

const db = new Pgsql({ baseUrl: "http://test/pgsql.php" });

await db.connect("p", "u", "pw");                       // server returns conn_id SRV
check(db.connId === "SRV", "connect pins the returned conn_id");
check(calls.at(-1).body.service === "p" && calls.at(-1).body.profile_id === undefined,
  "connect addresses a service, not a profile");
check(calls.at(-1).body.credentials.user === "u" && calls.at(-1).body.credentials.password === "pw",
  "connect sends only user/password as credentials");

await db.query("select 1");
check(calls.at(-1).body.conn_id === "SRV", "query uses the pinned conn_id");

await db.query("select 1", { connId: "two" });          // THE regression case from the review
check(calls.at(-1).body.conn_id === "two", "query honors per-call opts.connId");

await db.setRole("r", { connId: "three" });
check(calls.at(-1).body.conn_id === "three", "setRole honors opts.connId");

await db.listRoles({ connId: "four" });
check(calls.at(-1).body.conn_id === "four", "listRoles honors opts.connId");

await db.setRole("r");
check(calls.at(-1).body.conn_id === "SRV", "without opts.connId the pinned id still applies");

await db.query("select 1", { connId: null });           // explicit null: no routing override
check(calls.at(-1).body.conn_id === "SRV", "opts.connId null falls back to the pinned id");

await db.logout();
check(calls.at(-1).body.conn_id === "SRV", "logout still names the connection it destroys");
check(db.connId === null, "logout clears the pinned conn_id");

console.log("client conn_id routing tests passed");
