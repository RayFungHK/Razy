# HTTP bridge (`RAZY-BRIDGE-HTTP-1`)

Bridge commands (`$agent->addBridgeCommand()`) are a module's machine door: another distributor, a worker or a
process in another language calls them, and the module's `__onBridgeCall($source, $command)` decides who may.
The CLI (`php Razy.phar bridge`) and MCP (`php Razy.phar mcp`) transports are local. This page describes the HTTP
transport, `Razy\Bridge\HttpEndpoint`, for callers on the network: every request is signed, bound to its method,
path and body bytes, and accepted once; every answer to an accepted request is signed too, bound to that request
(see "Response signature").

Code: `src/library/Razy/Bridge/` (the verifier is one file, `HttpVerifier.php`; the answer signature is
`ResponseSignature.php`). Tests: `tests/Bridge*Test.php` (verifier, clock, key, endpoint, answer signature, session,
nonce stores, file-store lock) with the dist in `tests/BridgeHttpFixture.php`.
Test vectors:
[`tests/fixtures/bridge-http/vectors.json`](../tests/fixtures/bridge-http/vectors.json).

## 1. Mount the endpoint

One module per dist mounts it, in `__onLoad` (it runs on a compiled boot too):

```php
use Razy\Bridge\BridgeKey;
use Razy\Bridge\HttpEndpoint;
use Razy\Bridge\HttpVerifier;
use Razy\Bridge\NonceStore\FileNonceStore;

public function __onLoad(Agent $agent): bool
{
    // Secrets come from the environment, never from a tracked file. Names are your choice.
    $keys = [
        new BridgeKey('k-2026a', (string) env('BRIDGE_KEY_2026A'), 'worker', ['vendor/notes:put', 'vendor/outbox:*']),
    ];
    $nonces = new FileNonceStore((string) env('BRIDGE_NONCE_DIR'));   // a private local directory, not under /data
    $agent->serveBridgeHttp(new HttpEndpoint(new HttpVerifier($keys, $nonces)));

    return true;
}
```

- The endpoint answers `POST /_razy/bridge` (dist-relative; `new HttpEndpoint($verifier, '/other/path')` to move
  it) in the dist's request-resolver stage: after the modules are ready, before the route table, CSRF and authz
  doors. Other paths go on to the routes. A resolver registered earlier by another module runs first, so it must
  let the bridge path through.
- It dispatches to the bridge commands of every loaded module of the dist through `Module::executeBridgeChecked()`:
  the same bridge registry and the same `__onBridgeCall()` gate as the MCP bridge. (The CLI `bridge` command is
  different: it runs API commands with shell trust, through `executeInternalChecked()`, and asks no gate.) The gate sees the key's
  `source`, never a name taken from the request.
- When the operator also sets `RAZY_BRIDGE_SECRET`, that in-process envelope check still runs; the endpoint signs
  it after the HTTP signature was verified, as the MCP bridge does.
- `HttpEndpoint` options: `maxBodyBytes` (default 1 MiB, at most 16 MiB), `onReject`, a
  `Closure(BridgeRejection): void` told why a request was refused, `maxResponseBytes` (default 1 MiB, 1 KiB-16 MiB;
  see "Response size") and `retryAfterSeconds` (default 2, 1-3600; see "Retry-After"). `$rejection->reason`,
  `->keyId` and `->kind` are safe to log; they never hold a header value, a body, a signature or a secret.
- **No PHP session.** The endpoint's path is registered with `RequestResolver::addSessionless()`, and the dist's
  `setSession()` skips `session_start()` for it: a bridge call, refused or not, sets no cookie, creates no session
  file and never waits on a session lock. Other paths of the dist are unchanged.
- Output a handler or its `__onError()` prints is captured in an output buffer and dropped, unless the handler
  closes that buffer itself (`ob_end_flush()`): handlers are trusted module code, so this is not checked.

### Keys

`new BridgeKey($id, $secret, $source, $allow)`:

| Field | Rule |
|---|---|
| `id` | 1-64 of `A-Z a-z 0-9 . _ @ -`; the caller names it in `X-Razy-Bridge-Key` |
| `secret` | at least 32 bytes (draw 32 random bytes and encode them); only the length is checked. It is not a property of the object: `var_export`, `(array)`, `var_dump`/`print_r` (`__debugInfo`) and `json_encode` show no secret, and `serialize`, `unserialize` and `clone` throw |
| `source` | same alphabet as `id`; the caller name `__onBridgeCall()` receives |
| `allow` | `<module code>:command` or `<module code>:*`, with module codes as the framework accepts them (`acme/notes.v2` too, never `../x`); an empty list reaches no module command; there is no global `*`. Every key may call the built-in `ping` (see 2), which runs no module code |

**Rotation:** list the new key beside the old one (two active keys), move every caller to the new id, then remove
the old key. A request signed with a removed key is refused.

### Nonce stores

The store must be shared by every process that answers the endpoint. Every verifier that shares a store must use
the **same skew**, and the clocks of their hosts must agree within it (see the nonce lifetime under 2).

| Store | Use | Notes |
|---|---|---|
| `FileNonceStore($dir)` | one host, FPM or workers | see below; local disk, not NFS |
| `RedisNonceStore($redis)` | several hosts | `SET <prefix><sha256(id)> 1 NX EX <ttl>`; needs phpredis; see below |
| `ArrayNonceStore()` | tests, one long-lived worker | per process only; bounded (default 100 000 live nonces), then refuses |

`FileNonceStore`:
- `$dir` must be an existing absolute directory that is not the filesystem root and not world-writable (a mode
  check on POSIX only), or the constructor throws `ConfigurationException`. Keep it private to the PHP user (0700) and outside any served or
  shared folder.
- A claim is one file, `sha256(id)`, created with `O_EXCL`, mode 0600, holding `<expiry>\n`. A short or failed
  write throws `NonceStoreException`.
- Taking over an expired claim and the periodic sweep run under an exclusive `flock` on `$dir/.lock` (created 0600).
  Under the lock a claim file cannot vanish or be replaced, so a takeover deletes only a file it has just read as
  expired, and when it finds no file it only creates (`O_EXCL`): of the processes claiming one nonce, one wins.
- A claim waits for the lock at most `$lockWaitMs` (third argument, default 2000 ms, 1-60000) and then fails closed
  (503). The lock is taken in two cases, so latency can differ from the claim path:
  - **Claim path:** a claim whose file already exists (a replay, or a nonce used again after its claim expired) takes
    the lock **before** it checks the expiry, so even an unexpired replay can wait for it. A claim that creates its
    file (a first claim) does not take the lock for itself.
  - **Sweep path:** after a first claim has created its file, `maybeSweep()` runs on average once every `$sweepEvery`
    claims (default 1000). When selected, the sweep takes `.lock` synchronously and scans the directory before the
    call returns, so even a **fresh** claim can wait for the lock and then for the pass (about 3 s per 100 000
    files; the wait for the lock is capped by `$lockWaitMs`, the pass itself is not).
- A sweep is best effort. If it cannot get the lock in time (or cannot open `.lock`), the exception is swallowed
  and **not** returned as 503: the claim file is already written, so the call is accepted and the next selected
  claim retries. Only a failure on the claim path (lock not free in time, a lock file that cannot be opened, an
  expired file that cannot be removed, a directory that is not writable) refuses the request with 503. A 503 from
  the nonce store therefore means a claim failed, never a sweep; a sweep that keeps failing shows only as a
  growing directory and as slow requests while it waits (up to `$lockWaitMs`).
- A file that is empty, cut short or not in that shape counts as **used** (fail closed). The sweep removes it only
  when its mtime is older than `FileNonceStore::STALE_SECONDS` (1 hour), long after any window.

`RedisNonceStore`:
- The Redis **instance** must run `maxmemory-policy noeviction`. Eviction is per instance, not per database: a
  separate database is evicted with the rest, an instance that holds only nonces evicts nonces, and every
  `volatile-*` policy evicts them too (they have a TTL). An evicted nonce can be replayed while its timestamp is in
  the window. With `noeviction` a full server refuses writes: the claim fails closed (503).
- A `false` from `SET NX` counts as a replay only when phpredis reports no error; a server error (`OOM`, `READONLY`)
  throws `NonceStoreException`, as does a connection failure.
- Tests: `testRedisStoreAgainstARealServer` runs when `REDIS_HOST` / `REDIS_PORT` reach a server and skips
  otherwise. The hosted `redis-integration` job does not select the Redis store tests yet; adding
  `BridgeNonceStoreTest::testRedis` to its `--filter` is a workflow change.

A store that cannot answer throws `NonceStoreException` and the request is refused with 503: the bridge never runs
a call it could not check. Only a request with a valid signature writes to the store.

## 2. Protocol

**Request:** `POST <path>`, no query string, `Content-Type: application/json`, the JSON body

```json
{"module": "vendor/notes", "command": "put", "args": ["n-1", {"title": "Hello"}]}
```

(`args` optional; a JSON array binds positionally, a JSON object binds by parameter name; no other top-level field
is accepted, `source` included) and four headers:

| Header | Value |
|---|---|
| `X-Razy-Bridge-Key` | key id, `[A-Za-z0-9._@-]{1,64}` |
| `X-Razy-Bridge-Timestamp` | Unix seconds, `0\|[1-9][0-9]{0,11}` (no leading zero, so one request has one spelling) |
| `X-Razy-Bridge-Nonce` | `[A-Za-z0-9_-]{16,128}`; use 16 random bytes in hex, new for every request |
| `X-Razy-Bridge-Signature` | lowercase hex HMAC-SHA256, `[0-9a-f]{64}` |

**Signature:** HMAC-SHA256 under the key's secret of these seven lines joined by `\n` (no trailing newline):

```text
RAZY-BRIDGE-HTTP-1
POST
<path as sent, e.g. /_razy/bridge or /api/_razy/bridge>
<key id>
<timestamp>
<nonce>
<lowercase hex SHA-256 of the exact body bytes>
```

Hashing the body bytes means no JSON canonical form is needed: send the bytes you signed. Every value is matched
against its whole pattern first, so none can add a line.

**Checks, in order** (the first failure answers):

| Check | Answer |
|---|---|
| method is POST | 405 `method_not_allowed` |
| no query string or fragment | 400 `malformed_request` |
| `Content-Type` is `application/json` (parameters allowed) | 415 `unsupported_media_type` |
| body at most `maxBodyBytes` (at most that + 1 byte is read) | 413 `body_too_large` |
| headers and path match their patterns | 400 `malformed_request` |
| `abs(now - timestamp) <= skew` (default 60 s, at most 300) | 401 `unauthorized` |
| key id is known, and the signature matches (`hash_equals`) | 401 `unauthorized` |
| nonce not used under this key while its timestamp is in the window | 401 `unauthorized` (store down: 503 `unavailable`) |
| body is `{module, command, args?}` with valid names | 400 `bad_body` |
| key allows `module:command` | 403 `forbidden` |
| module loaded and command registered | 404 `unknown_command` |
| `__onBridgeCall($source, $command)` | 403 `forbidden` |
| handler returns | 200 `{"ok": true, "data": <value>}`; it threw: 500 `command_failed` |
| handler (or `__onBridgeCall()`) threw a `BridgeRefusal` | its kind's status, `refused` with `kind` (see below) |
| the answer is at most `maxResponseBytes` | 500 `result_too_large` (the command ran) |

The built-in `ping` leaves this order after the body check: it skips the allow-list, the module lookup and the gate.

Every answer is JSON, `Cache-Control: no-store`, with a `Content-Length`. Every answer from `bad_body` down this
table (the request was accepted) also carries `X-Razy-Bridge-Response-Signature`; the answers above it do not (see
"Response signature"). A refusal is
`{"ok": false, "error": "<code>"}` (a typed refusal adds `"kind"`). The four authentication failures share one
answer, so a caller cannot tell which check failed; `onReject` gets the reason. Handler output is dropped (see 1).

### Error codes (closed)

The `error` of a refusal is one of these, and nothing else. The list is closed and only grows: a new code is added
here, in `HttpEndpoint::ERROR_CODES`, and in the CHANGELOG, and an existing code never changes its meaning or its
status. A client maps a code it does not know to its own "bad answer" (and fails closed); it never guesses.
Every answer leaves through one method, `HttpEndpoint::answer()`, which turns an `error` outside
`HttpEndpoint::ERROR_CODES` into 500 `command_failed`, so an unlisted code cannot reach a client. Beside it,
`BridgeHttpErrorCodesTest` fails when the endpoint can answer a code that is not in this table (or the other way
round), and when an `error` in the endpoint is not written as a literal from the list.

| Error | Status | Meaning | Client action |
|---|---|---|---|
| `method_not_allowed` | 405 | not `POST` | fix the client |
| `malformed_request` | 400 | query string, a header or the path outside its pattern, a header missing | fix the client |
| `unsupported_media_type` | 415 | `Content-Type` is not `application/json` | fix the client |
| `body_too_large` | 413 | body over `maxBodyBytes` | send less |
| `unauthorized` | 401 | unknown key, bad signature, timestamp out of the window, or a used nonce (one answer) | check key, secret and clock (`ping`); never retry the same bytes |
| `unavailable` | 503 | the nonce store could not answer; the call did not run | retry later (sign again), fail closed meanwhile |
| `bad_body` | 400 | the signed body is not a call | fix the client |
| `forbidden` | 403 | the key's allow-list or `__onBridgeCall()` refused | do not retry |
| `unknown_command` | 404 | module not loaded or command not registered (one answer) | do not retry |
| `refused` | 404 / 422 / 403 / 409 / 413 / 503 (by `kind`) | the command refused with a typed outcome | by `kind` (below) |
| `command_failed` | 500 | the command threw an ordinary exception | treat as a server fault; a write may have happened |
| `unencodable_result` | 500 | the command returned a value JSON cannot encode | treat as a server fault; the command ran |
| `result_too_large` | 500 | the command's answer is over `maxResponseBytes`; it is never cut | treat as a server fault; the command ran |

### Typed refusals

A handler refuses with an outcome the caller can act on by throwing `Razy\Bridge\BridgeRefusal`:

```php
throw new BridgeRefusal(BridgeRefusal::NOT_FOUND);                 // or ->CONFLICT, ...
throw new BridgeRefusal(BridgeRefusal::UNAVAILABLE, $dbException);  // the cause stays in the server log
```

The answer is exactly `{"ok": false, "error": "refused", "kind": "<kind>"}` with the kind's status:

| `kind` | Status | Use it when | Why this status |
|---|---|---|---|
| `not_found` | 404 | the thing the arguments name does not exist | the usual "no such resource"; the `error` (`refused`, not `unknown_command`) tells it from a missing command |
| `invalid_input` | 422 | the arguments are valid JSON but not acceptable | 400 already means the bridge envelope is wrong (`malformed_request`, `bad_body`); 422 is "understood, not acceptable" |
| `forbidden` | 403 | the command refuses this caller or this target | the usual "refused for who you are" |
| `conflict` | 409 | the call conflicts with the current state | the usual "state conflict" |
| `too_large` | 413 | the input is larger than the command accepts | "request too large", as `body_too_large`, but decided by the command |
| `unavailable` | 503 | a dependency of the command (a database) is down; nothing was changed | "try again later"; it carries `Retry-After` |

- **Closed.** A kind outside the list makes the constructor throw a `LogicException`, which is an ordinary failure:
  500 `command_failed`. A refusal cannot be unserialized (`LogicException`), and one built without its constructor
  (reflection), which has no kind, is also 500 `command_failed`.
- **Not leaky.** The message is fixed by the kind (`Bridge call refused: <kind>.`), and only the kind leaves the
  server: not the message, not the cause (`$previous`), not a trace. There is no free-text field, because a string
  a handler builds could carry a secret. The controller's `__onError()` still sees the refusal, like any exception
  a handler throws: the default one writes **one error record per refusal** (with the trace and the cause) to the
  server log, expected outcomes such as `not_found` included. `onReject` gets a `BridgeRejection` with reason
  `refused_by_command` and the `kind`, and no cause.
- **Headers.** A refusal carries exactly the headers of a successful answer (`Content-Type`, `Content-Length`,
  `Cache-Control`, `X-Content-Type-Options` and the dist's security headers), plus `Retry-After` on 503. The
  `X-Error-Id` the default `__onError()` renderer adds is removed: it names the log record that holds the cause.
  (`command_failed` keeps its `X-Error-Id`, as before: an operator needs it to find an unexpected failure, and the
  record it names is the same server log.)
- **After the signature.** A refusal is an answer to a verified call: its nonce is used, and a replay is 401.
- Any other exception stays 500 `command_failed`, as before.

### Retry-After

Every 503 carries `Retry-After: <seconds>` (an integer, the endpoint's `retryAfterSeconds`, default 2). There are two
causes, and both mean the same to a client: **retry later, and fail closed until then.**

- `unavailable`: the nonce store could not answer; the call did not run.
- `refused` with kind `unavailable`: the command's own dependency is down; the command says nothing was changed.

A retry is a new request: sign it again with a new nonce (a nonce is single-use).

### Response size

An answer is at most `maxResponseBytes` (default 1 MiB, like the request; 1 KiB-16 MiB), measured on the whole
encoded JSON body. A result over the cap is refused whole as 500 `result_too_large`, never cut: the command has run,
so a client treats it as a server fault and does not repeat a write blindly. **A command that wrote before its
answer went over the cap has already run:** a retry is a new request with a new nonce, and it is not idempotent.
Every answer states its `Content-Length`, so a client can refuse an over-long answer before reading it.

The cap is on by default for every mount. There is no "no cap" value; to widen it, mount with
`maxResponseBytes: HttpEndpoint::MAX_RESPONSE_LIMIT` (16 MiB), and return larger data some other way.

### Built-in ping

A signed call that needs no module, for a client's boot and readiness checks:

```json
{"module": "razy", "command": "ping"}
```

(`args` absent, `[]` or `{}`; `"args": null` is `bad_body`.) `razy` has no slash, so no module can have that code. It is sent and signed like any
call (path, the four headers, a new nonce) and answers

```json
{"ok": true, "data": {"protocol": "RAZY-BRIDGE-HTTP-1", "now": 1800000007}}
```

where `now` is the endpoint's clock in Unix seconds. A 200 means the key, the secret, the clock and the nonce store
all work; compare `now` with your clock to see your drift. A 401 means the key, the secret or the clock is wrong
(one answer, as for any call); a 503 means the nonce store is down.

**Every valid key may ping, whatever its allow-list**, because a ping runs no module code, reaches no module gate
and changes nothing but its own nonce. It tells a key holder only what any of its calls already tells it: that the
key works, the protocol name and the server time. It is not a door to a module: any other `razy` body
(`args`, another command, another spelling) is `bad_body`, as before. `RAZY_BRIDGE_SECRET` guards the in-process
door of a module command, so a ping, which calls none, does not use it.

**Nonce lifetime.** A nonce is kept until `timestamp + 2 * skew + 1`. One verifier accepts the timestamp until
`timestamp + skew` by its own clock; a second verifier on the same store whose clock is up to `skew` behind accepts
it for `skew` seconds longer. The store must outlive both. Hosts whose clocks differ by more than the skew are not
supported (keep them on NTP), and neither are verifiers on one store with different skews: a verifier with a small
skew keeps a nonce for a short time, and one with a larger skew would then accept the replay.

**Stalls.** The verifier reads its clock before the checks and again after the nonce claim, and refuses (401) when
the timestamp has left the window in between. A verifier that stalled (a lock wait, a pause) longer than the nonce
lifetime could otherwise claim a nonce whose earlier claim had just expired.

**Unknown key ids.** An unknown key id is checked under a throwaway key, so it costs the same HMAC as a known key
with a bad signature and gets the same answer. What still differs: the key-table lookup (a PHP array lookup,
nanoseconds), and a valid signature then waits on the nonce store, which an attacker without a key cannot reach.
The HMAC itself costs the same for any key, scaling only with the body size the caller chose.

### Response signature

An answer to an accepted request carries one more header:

| Header | Value |
|---|---|
| `X-Razy-Bridge-Response-Signature` | lowercase hex HMAC-SHA256, `[0-9a-f]{64}` |

**Signature:** HMAC-SHA256, under the secret of **the key that signed the request**, of these six lines joined by
`\n` (no trailing newline):

```text
RAZY-BRIDGE-HTTP-1-RESPONSE
<key id of the request>
<nonce of the request, as sent>
<X-Razy-Bridge-Signature of the request, as sent>
<HTTP status, e.g. 200>
<lowercase hex SHA-256 of the exact answer body bytes>
```

- **Own label.** The first line is not the request's `RAZY-BRIDGE-HTTP-1` (and the text has six lines, not seven), so
  a request signature never verifies as an answer signature, and an answer signature never verifies as a request.
- **Bound to the request.** The request's signature covers its method, path, key, timestamp, nonce and body hash, so
  the answer is bound to that exact request, not only to its nonce: an answer cannot be passed off as the answer to
  another request, even one that reused the nonce.
- **Rotation.** With several active keys, the answer is signed with the key the request named and the verifier
  accepted. After that key is removed, its requests are refused (401, unsigned).

**Which answers are signed:** every answer given **after the verifier accepted the request** (its signature is
valid, its nonce was used by this request, its timestamp is still in the window), and no other:

| Answer | Signed | Why |
|---|---|---|
| 200 (a result, the ping), 400 `bad_body`, 403 `forbidden`, 404 `unknown_command`, `refused` (every kind, its 503 too), 500 `command_failed` / `unencodable_result` / `result_too_large` | yes | the request was accepted; this is its one answer |
| 405, 400 `malformed_request`, 415, 413 | no | refused before any key is looked at |
| 401 `unauthorized` (every cause) | no | unknown key, bad signature or clock: no key is proved. A replay, or a verifier that stalled past the window: the key is known, but this request was not accepted, and a replay's nonce already has its signed answer |
| 503 `unavailable` (nonce store down) | no | the nonce was not recorded, so the same bytes can still be accepted later and get the signed answer; one nonce gets at most one signed answer |

So an answer for a key that cannot be proved cannot be signed, and an unauthenticated answer carries no signature at
all, rather than a signature a client might half-trust.

**What a client does** (the reference `verify_response` is in 3; compare in constant time, `hmac.compare_digest`):

1. Read the status and the body bytes (after the HTTP library has removed chunking and any `Content-Encoding`).
2. Recompute the text above with the key id, nonce and signature **it sent**, and compare with the header.
3. **Valid:** the status and the body are what the endpoint answered to this request.
4. **Missing or not valid:** the answer is untrusted. Treat it like a lost answer: the outcome is **unknown** (the
   command may have run). Do not act on its body, and do not take an unsigned 4xx or 503 as proof that nothing ran.
   A retry is a new request with a new nonce, and a write is not idempotent unless the command makes it so. Over a
   network nobody can tamper with, an unsigned 401 / 400 / 503 is the endpoint's own answer and still means what the
   error table says; over one that can be tampered with, the client cannot tell it from a forged one.

**What a signed answer gives:** integrity of the status and the body bytes, an origin (a holder of the key's secret),
and the binding to the one request it answers.

**What it does not give:**

- **Confidentiality.** The body is readable on the wire, and so is the request. Use TLS (or a private network) when
  arguments or results must stay secret; the signature does not replace it.
- **The headers.** `Retry-After`, `Content-Type`, `Content-Length`, `Cache-Control`, `X-Content-Type-Options`,
  `X-Error-Id` and the dist's security headers are not signed. A client lets none of them change what the signed body
  says: it bounds `Retry-After` itself, parses the signed bytes as JSON whatever `Content-Type` says, and reads only
  the signed bytes (a body longer or shorter than the one signed fails the check).
- **Delivery.** A man in the middle can still drop or delay an answer, or send an unsigned one; the client then has
  no trusted answer (outcome unknown, as above).
- **Freshness of the answer beyond the binding.** The answer is tied to the request's nonce and signature, nothing
  more: a client that sends the same request bytes twice can be given either answer. Draw a new nonce for every request.
- **A proof to anyone else.** The key is shared: the caller holding it could make such a signature itself. And one
  key used by two endpoints with the same path lets a captured request run, and be answered with a signature, once
  on each (use one key per endpoint).

**Edge cases:**

- **Response cap.** The answer signed is the one that leaves: for an over-cap result, the 500 `result_too_large`.
  The 200 that was refused is never signed.
- **Signed last.** `HttpEndpoint::handle()` signs after every other decision (the answer door, the cap, the
  refusal headers), on a `Response` that cannot be changed afterwards; what a handler or its `__onError()` printed
  was dropped before. Bytes added after that (a proxy rewriting the JSON, a shutdown function printing) make the
  check fail: the client fails closed.
- **`HEAD` and other methods** are 405, unsigned. **An empty body** never comes from the endpoint; the text is still
  defined for it (the SHA-256 of no bytes), and a vector covers it.
- **Content-Length and chunking.** The hash is over the body bytes, not over a framing: a chunked or compressed
  transfer verifies once decoded.

PHP clients: `ResponseSignature::verify($key, $requestHeaders, $status, $body, $signatureHeader)` (constant time;
false for a missing or malformed signature).

## 3. Reference signer and verifier (Python, standard library only)

This is how a Python caller signs a request and checks an answer; the request verifier and `sign_response` are
there to check an implementation against the vectors.

```python
"""Reference signer/verifier for RAZY-BRIDGE-HTTP-1 (docs/bridge-http.md). Standard library only."""
import hashlib
import hmac
import re
import secrets
import time

VERSION = "RAZY-BRIDGE-HTTP-1"
H_KEY, H_TS, H_NONCE, H_SIG = (
    "X-Razy-Bridge-Key", "X-Razy-Bridge-Timestamp", "X-Razy-Bridge-Nonce", "X-Razy-Bridge-Signature")
PATTERNS = {
    H_KEY: re.compile(r"[A-Za-z0-9._@-]{1,64}"),
    H_TS: re.compile(r"0|[1-9][0-9]{0,11}"),
    H_NONCE: re.compile(r"[A-Za-z0-9_-]{16,128}"),
    H_SIG: re.compile(r"[0-9a-f]{64}"),
}
PATH = re.compile(r"/[\x21-\x7e]{0,2047}")
DECOY = secrets.token_bytes(32)


def canonical(method: str, path: str, key_id: str, ts: int, nonce: str, body: bytes) -> bytes:
    parts = [VERSION, method, path, key_id, str(ts), nonce, hashlib.sha256(body).hexdigest()]
    return "\n".join(parts).encode("ascii")


def sign(key_id: str, secret: bytes, method: str, path: str, body: bytes,
         ts: int | None = None, nonce: str | None = None) -> dict[str, str]:
    ts = int(time.time()) if ts is None else ts
    nonce = secrets.token_hex(16) if nonce is None else nonce
    mac = hmac.new(secret, canonical(method, path, key_id, ts, nonce, body), hashlib.sha256).hexdigest()
    return {"Content-Type": "application/json", H_KEY: key_id, H_TS: str(ts), H_NONCE: nonce, H_SIG: mac}


class Rejected(Exception):
    pass


def verify(keys: dict[str, bytes], seen: dict[str, int], method: str, path: str,
           headers: dict[str, str], body: bytes, now: int, skew: int = 60) -> str:
    """Return the key id that signed the request, or raise Rejected(reason). `seen` stands in for the nonce store."""
    if any(not PATTERNS[h].fullmatch(headers.get(h, "")) for h in PATTERNS) or not PATH.fullmatch(path):
        raise Rejected("malformed_request")
    key_id, ts, nonce = headers[H_KEY], int(headers[H_TS]), headers[H_NONCE]
    if abs(now - ts) > skew:
        raise Rejected("timestamp_out_of_window")
    # an unknown key id still pays for one HMAC, so it answers as slowly as a bad signature
    secret = keys.get(key_id, DECOY)
    expected = hmac.new(secret, canonical(method, path, key_id, ts, nonce, body), hashlib.sha256).hexdigest()
    matches = hmac.compare_digest(expected, headers[H_SIG])
    if key_id not in keys:
        raise Rejected("unknown_key")
    if not matches:
        raise Rejected("bad_signature")
    slot = f"{key_id}:{nonce}"
    if seen.get(slot, 0) > now:
        raise Rejected("nonce_reused")
    # every verifier sharing the store accepts ts up to ts + skew by its own clock, and those
    # clocks may differ by up to skew: keep the nonce until ts + 2 * skew + 1
    seen[slot] = ts + 2 * skew + 1
    return key_id


RESPONSE_VERSION = "RAZY-BRIDGE-HTTP-1-RESPONSE"
H_RESPONSE_SIG = "X-Razy-Bridge-Response-Signature"


def response_canonical(key_id: str, nonce: str, request_sig: str, status: int, body: bytes) -> bytes:
    parts = [RESPONSE_VERSION, key_id, nonce, request_sig, str(status), hashlib.sha256(body).hexdigest()]
    return "\n".join(parts).encode("ascii")


def sign_response(secret: bytes, request_headers: dict[str, str], status: int, body: bytes) -> str:
    """What the endpoint puts in X-Razy-Bridge-Response-Signature (for the vectors)."""
    text = response_canonical(request_headers[H_KEY], request_headers[H_NONCE], request_headers[H_SIG], status, body)
    return hmac.new(secret, text, hashlib.sha256).hexdigest()


def verify_response(secret: bytes, request_headers: dict[str, str], status: int, body: bytes,
                    signature: str | None) -> bool:
    """True only when the answer was signed for the request sent with request_headers; False = untrusted."""
    if signature is None or not PATTERNS[H_SIG].fullmatch(signature):
        return False
    return hmac.compare_digest(sign_response(secret, request_headers, status, body), signature)
```

Calling the endpoint:

```python
import json, urllib.error, urllib.request
body = json.dumps({"module": "vendor/notes", "command": "put", "args": ["n-1", "Hello"]}).encode()
headers = sign("k-2026a", secret, "POST", "/_razy/bridge", body)
req = urllib.request.Request("https://php-host.internal/_razy/bridge", data=body, headers=headers, method="POST")
try:
    res = urllib.request.urlopen(req, timeout=5)
except urllib.error.HTTPError as err:   # a 4xx / 5xx answer: a signed refusal is checked the same way
    res = err
with res:
    status, raw = res.status, res.read()
    trusted = verify_response(secret, headers, status, raw, res.headers.get(H_RESPONSE_SIG))
answer = json.loads(raw) if trusted else None   # None: untrusted, outcome unknown
```

**Test vectors** ([`vectors.json`](../tests/fixtures/bridge-http/vectors.json)), produced with the code above and
checked byte for byte by `BridgeHttpVerifierTest`: `sign` gives, for each request, the body hash, the canonical
text and the signature; `verify` gives requests with the clock (`now`) and the expected result of each in order
(the key id, or the rejection reason). An implementation passes when it reproduces both lists. The vector
"built-in ping" signs the ping body of 2. `response` gives, for answers to requests of `sign`, the canonical text and
the signature (`sign_response`, checked by `BridgeHttpResponseSignatureTest`, and the ping answer is the endpoint's
own); `response_verify` gives answers that `verify_response` must accept (`true`) or refuse (`false`).

## 4. Threats

| Threat | Mitigation | Proved by |
|---|---|---|
| Replay | Single-use nonce per key, kept until `timestamp + 2 * skew + 1`, past every window of every verifier sharing the store; the file store takes over an expired claim under a lock; a damaged claim file counts as used | `testReplayInsideTheWindowIsRefused`, `testReplayedRequestIsRefusedAndDoesNotRunTwice`, `testNonceOutlivesTheWindowSoAReplayCanNeverBeFresh`, `testReplayIsRefusedOnASecondVerifierWhoseClockIsBehindOnATtlStore`, `testFileStoreTakeoverOfAnExpiredClaimHasOneWinnerUnderConcurrency` (12 processes x 150 rounds), `testATakeoverThatFindsNoFileNeverRemovesAFreshClaim` (the gap held open for 300 ms), `testAClaimPathThatCannotBeCreatedIsAStoreFailureNotAReplay`, `testFileStoreReadsACutShortOrEmptyClaimAsUsedForever`, `testFileStoreShortWriteThrowsAndLeavesTheNonceUsed`, `testRedisFalseWithAServerErrorIsAnOutageNotAReplay`, `testRedisAnswerThatIsNeitherTrueNorFalseIsAnOutage`, vectors "replay of the same request", "replay near the end of the window" |
| Reordering | Not prevented: each request stands alone inside the window. A caller that needs order puts a sequence in `args` and the command checks it | (documented limit) |
| Body tamper | SHA-256 of the exact body bytes is signed | `testAnyChangeAfterSigningBreaksTheSignature` (body), vector "body changed by one byte" |
| Method / path / key swap | Method, path and key id are signed | `testAnyChangeAfterSigningBreaksTheSignature` (method, path, key id), vector "path changed" |
| Header injection | Each header, and the path, must match its whole pattern (`/D`: no trailing newline; no leading zero in the timestamp) before use; nothing from the request is echoed | `testHeadersOutsideTheirPatternAreRefusedBeforeAnyKeyWork` (a trailing newline on each header), `testPathWithControlOrSpaceCharactersIsRefused`, vectors "newline in a header", "leading zero in the timestamp" |
| Timing | `hash_equals` on the signature; an unknown key id does the same HMAC under a throwaway key; one public answer for every authentication failure (what remains: see 2) | `testSignatureIsComparedInConstantTime`, `testUnknownKeyIdGoesThroughTheClockAndMacWorkOfAKnownOne`, `testRejectionHidesWhichAuthenticationCheckFailed`, vector "unknown key id outside the window" |
| Nonce store exhaustion / DoS | Size limit before hashing; only a validly signed request writes a nonce; entries expire; the array store is bounded and refuses when full; a store that fails refuses (503) | `testOversizedBodyIsRefusedBeforeVerification`, `testAnyChangeAfterSigningBreaksTheSignature` (store stays empty), `testArrayStoreIsBoundedAndFailsClosedWhenFull`, `testStoreThatCannotAnswerFailsClosed`, `testFileStoreThatCannotWriteFailsClosed`, `testFileStoreRefusesADirectoryThatIsNotAnAbsoluteExistingOne`, `testTheLockFileIsPrivate`, `testAHeldLockMakesATakeoverFailClosedWithinItsLimit`, `testAFailedSweepDoesNotRefuseAClaimThatWasWritten`, `testJsonNestingIsBoundedAtTheDocumentedDepth` |
| Clock skew | Window default 60 s, configurable 1-300 s; both directions; hosts sharing a store use one skew and agree within it; the clock is read again after the claim | `testExpiredAndFutureTimestampsAreRefused`, `testAStallAfterTheChecksRefusesTheRequestAndKeepsTheNonceUsed`, vectors "timestamp too old / too far ahead / edge of the window" |
| Key leak / rotation | Per-key secrets of at least 32 bytes, two active keys for rotation, removal ends a key; secrets never printed, dumped, serialized or put in a message | `testTwoActiveKeysRotate`, `testWrongSecretAndUnknownKeyAreRefused`, `testSecretNeverLeavesTheKey`, `testVerifierConfigurationIsChecked` |
| Downgrade to unsigned | No unsigned mode: a verifier needs a key; a request without the headers is refused; the dist's `RAZY_BRIDGE_SECRET` check still runs | `testVerifierConfigurationIsChecked` (no key), `testRequestsThatAreNotWellFormedBridgeCalls` (no signature), `testDistSecretGateStillHoldsAndTheEndpointPassesIt`, `testBridgeCheckedSaysWhyThereIsNoValue` |
| Confused deputy | The caller name is the key's `source`, never the body; a per-key allow-list is checked before the module; `__onBridgeCall()` still decides; unknown module and unknown command look the same | `testCommandOutsideTheKeyAllowListIsForbiddenBeforeTheModule`, `testSignedCallRunsThroughTheModuleGateWithTheKeySource`, `testSignedBodiesThatAreNotCallsAreRefused` (`source` in body), `testModuleGateDenialIsForbidden`, `testUnknownCommandAndUnknownModuleLookTheSame` |
| Error leak | Handler output and the error page are dropped; an `__onError()` that throws is contained; the result is encoded inside the same buffer, so a `jsonSerialize()` that prints or throws gives the bridge's own JSON; failure is `command_failed` | `testFailingHandlerAnswersJsonWithoutItsMessageOrTrace`, `testControllerErrorHookThatThrowsStillAnswersJson`, `testAResultWhoseSerializerThrowsOrPrintsStillAnswersTheBridgeJson` |
| Leak through a refusal | A typed refusal answers only its kind; its message is fixed, its cause and trace stay on the server; there is no free-text field | `testARefusalLeaksNeitherItsMessageNorItsCause`, `testARefusalCarriesExactlyTheHeadersOfAnAnswerAndNoErrorId`, `testAKindOutsideTheListAndAnOrdinaryExceptionStayCommandFailed`, `testARefusalWithoutAValidKindIsAnOrdinaryFailure` |
| Ambiguous failures | The error codes are a closed, additive-only list with one status each (by `kind` for `refused`); every 503 means retry later and carries `Retry-After` | `testTheDocumentedTableIsExactlyWhatTheEndpointCanAnswer`, `testTheAnswerDoorTurnsACodeOutsideTheListIntoCommandFailed`, `testEveryErrorInTheEndpointIsALiteralFromTheClosedList`, `testEachRefusalKindAnswersItsStatusAndOnlyItsKind`, `testEvery503CarriesRetryAfterAndNoOtherAnswerDoes` |
| Oversized answer | An answer over `maxResponseBytes` is refused whole (never cut); every answer has a `Content-Length` | `testAResultOverTheResponseCapIsRefusedWholeAfterTheCommandRan`, `testEveryAnswerStatesItsContentLength` |
| Ping as a side door | The ping is authenticated like any call, uses a nonce, runs no module code and answers only the protocol and the clock; every other `razy` body stays `bad_body` | `testAPingIsAuthenticatedLikeAnyCall`, `testNothingElseUnderTheBuiltInNameIsACall`, `testThePingAnswersThroughAMountedDist` |
| Forged or altered answer | Every answer to an accepted request is signed under the request's key over the request's nonce and signature, the status and the body hash; an unsigned answer is untrusted (outcome unknown) | `testEveryAnswerAfterTheRequestWasAcceptedIsSigned`, `testTheSignatureBindsTheStatusTheBodyAndTheRequest`, `testTheOverCapAnswerIsSignedAsTheAnswerThatLeft`, response vectors "status changed", "body changed by one byte" |
| Answer swapped between requests | The request's nonce and signature are signed into the answer | `testTheSignatureBindsTheStatusTheBodyAndTheRequest` (another request, same nonce), response vectors "answer of another request", "other nonce" |
| Request signature passed off as an answer signature (or the reverse) | Own first line `RAZY-BRIDGE-HTTP-1-RESPONSE` and six lines, so the two texts never match | `testARequestSignatureNeverVerifiesAsAnAnswer`, response vector "request label" |
| Signed refusal of an unauthenticated or replayed request | Only an accepted request gets a signed answer, so one nonce has at most one; 401, the store's 503 and every check before the key carry no signature | `testAnswersBeforeTheRequestWasAcceptedCarryNoSignature` |
| Rotation confusion | Signed with the key the request named | `testRotationSignsWithTheKeyThatVerifiedTheRequest` |
| Session side effects | No PHP session on the bridge path: no cookie, no session file, no session lock; the mark belongs to the mounted path and moves with it | `testTheBridgePathStartsNoSessionAndOtherPathsDo` and `testAMovedEndpointTakesItsMarkAlong` (a child process with a real `session_start()`), `testASessionlessMarkBelongsToItsOwnerAndGoesWithItsResolver`, `testSessionlessPathsAreExactAndIgnoreOneTrailingSlash` |

Not covered here: the request and the answer are signed, not encrypted, and the answer's headers are not signed (use
TLS, or a private network, between the hosts); an answer can still be dropped, and an unsigned one is untrusted (see
"Response signature"); one key shared by two endpoints with the same path lets a captured request run once on each,
and each signs its answer (use one key per endpoint).
