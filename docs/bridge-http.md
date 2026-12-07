# HTTP bridge (`RAZY-BRIDGE-HTTP-1`)

Bridge commands (`$agent->addBridgeCommand()`) are a module's machine door: another distributor, a worker or a
process in another language calls them, and the module's `__onBridgeCall($source, $command)` decides who may.
The CLI (`php Razy.phar bridge`) and MCP (`php Razy.phar mcp`) transports are local. This page describes the HTTP
transport, `Razy\Bridge\HttpEndpoint`, for callers on the network: every request is signed, bound to its method,
path and body bytes, and accepted once.

Code: `src/library/Razy/Bridge/` (the verifier is one file, `HttpVerifier.php`). Tests: `tests/Bridge*Test.php`
(verifier, clock, key, endpoint, session, nonce stores, file-store lock) with the dist in `tests/BridgeHttpFixture.php`.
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
- `HttpEndpoint` options: `maxBodyBytes` (default 1 MiB, at most 16 MiB) and `onReject`, a
  `Closure(BridgeRejection): void` told why a request was refused. `$rejection->reason` and `->keyId` are safe to
  log; they never hold a header value, a body, a signature or a secret.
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
| `allow` | `<module code>:command` or `<module code>:*`, with module codes as the framework accepts them (`acme/notes.v2` too, never `../x`); an empty list reaches nothing; there is no global `*` |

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

Every answer is JSON, `Cache-Control: no-store`. A refusal is `{"ok": false, "error": "<code>"}`. The four
authentication failures share one answer, so a caller cannot tell which check failed; `onReject` gets the reason.
Handler output is dropped (see 1).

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

## 3. Reference signer and verifier (Python, standard library only)

This is how a Python caller signs; the verifier half is there to check an implementation against the vectors.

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
```

Calling the endpoint:

```python
import json, urllib.request
body = json.dumps({"module": "vendor/notes", "command": "put", "args": ["n-1", "Hello"]}).encode()
headers = sign("k-2026a", secret, "POST", "/_razy/bridge", body)
req = urllib.request.Request("https://php-host.internal/_razy/bridge", data=body, headers=headers, method="POST")
answer = json.load(urllib.request.urlopen(req, timeout=5))
```

**Test vectors** ([`vectors.json`](../tests/fixtures/bridge-http/vectors.json)), produced with the code above and
checked byte for byte by `BridgeHttpVerifierTest`: `sign` gives, for each request, the body hash, the canonical
text and the signature; `verify` gives requests with the clock (`now`) and the expected result of each in order
(the key id, or the rejection reason). An implementation passes when it reproduces both lists.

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
| Session side effects | No PHP session on the bridge path: no cookie, no session file, no session lock; the mark belongs to the mounted path and moves with it | `testTheBridgePathStartsNoSessionAndOtherPathsDo` and `testAMovedEndpointTakesItsMarkAlong` (a child process with a real `session_start()`), `testASessionlessMarkBelongsToItsOwnerAndGoesWithItsResolver`, `testSessionlessPathsAreExactAndIgnoreOneTrailingSlash` |

Not covered here: the **response** is not signed (use TLS, or a private network, between the hosts); one key shared
by two endpoints with the same path lets a captured request run once on each (use one key per endpoint).
