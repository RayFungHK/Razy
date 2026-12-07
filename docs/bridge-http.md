# HTTP bridge (`RAZY-BRIDGE-HTTP-1`)

Bridge commands (`$agent->addBridgeCommand()`) are a module's machine door: another distributor, a worker or a
process in another language calls them, and the module's `__onBridgeCall($source, $command)` decides who may.
The CLI (`php Razy.phar bridge`) and MCP (`php Razy.phar mcp`) transports are local. This page describes the HTTP
transport, `Razy\Bridge\HttpEndpoint`, for callers on the network: every request is signed, bound to its method,
path and body bytes, and accepted once.

Code: `src/library/Razy/Bridge/` (the verifier is one file, `HttpVerifier.php`). Tests:
`tests/BridgeHttpVerifierTest.php`, `tests/BridgeHttpEndpointTest.php`, `tests/BridgeNonceStoreTest.php`. Test
vectors: [`tests/fixtures/bridge-http/vectors.json`](../tests/fixtures/bridge-http/vectors.json).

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
  the same registry and the same `__onBridgeCall()` gate as the CLI and MCP bridges. The gate sees the key's
  `source`, never a name taken from the request.
- When the operator also sets `RAZY_BRIDGE_SECRET`, that in-process envelope check still runs; the endpoint signs
  it after the HTTP signature was verified, as the MCP bridge does.
- `HttpEndpoint` options: `maxBodyBytes` (default 1 MiB, at most 16 MiB) and `onReject`, a
  `Closure(BridgeRejection): void` told why a request was refused. `$rejection->reason` and `->keyId` are safe to
  log; they never hold a header value, a body, a signature or a secret.

### Keys

`new BridgeKey($id, $secret, $source, $allow)`:

| Field | Rule |
|---|---|
| `id` | 1-64 of `A-Z a-z 0-9 . _ @ -`; the caller names it in `X-Razy-Bridge-Key` |
| `secret` | at least 32 bytes (draw 32 random bytes and encode them); never printed, dumped or serialized |
| `source` | same alphabet as `id`; the caller name `__onBridgeCall()` receives |
| `allow` | `vendor/module:command` or `vendor/module:*`; an empty list reaches nothing; there is no global `*` |

**Rotation:** list the new key beside the old one (two active keys), move every caller to the new id, then remove
the old key. A request signed with a removed key is refused.

### Nonce stores

The store must be shared by every process that answers the endpoint.

| Store | Use | Notes |
|---|---|---|
| `FileNonceStore($dir)` | one host, FPM or workers | one file per nonce created with `O_EXCL`; local disk, not NFS; directory private to the PHP user |
| `RedisNonceStore($redis)` | several hosts | `SET <prefix><sha256(id)> 1 NX EX <ttl>`; needs phpredis |
| `ArrayNonceStore()` | tests, one long-lived worker | per process only; bounded (default 100 000 live nonces), then refuses |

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
| `X-Razy-Bridge-Timestamp` | Unix seconds, `[0-9]{1,12}` |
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
| key id is known | 401 `unauthorized` |
| `abs(now - timestamp) <= skew` (default 60 s, at most 300) | 401 `unauthorized` |
| signature matches (`hash_equals`) | 401 `unauthorized` |
| nonce not used under this key while its timestamp is in the window | 401 `unauthorized` (store down: 503 `unavailable`) |
| body is `{module, command, args?}` with valid names | 400 `bad_body` |
| key allows `module:command` | 403 `forbidden` |
| module loaded and command registered | 404 `unknown_command` |
| `__onBridgeCall($source, $command)` | 403 `forbidden` |
| handler returns | 200 `{"ok": true, "data": <value>}`; it threw: 500 `command_failed` |

Every answer is JSON, `Cache-Control: no-store`. A refusal is `{"ok": false, "error": "<code>"}`. The four
authentication failures share one answer, so a caller cannot tell which check failed; `onReject` gets the reason.
Output a handler or its `__onError()` prints is dropped. A nonce is kept until `timestamp + skew + 1`, so a replay
is refused for as long as its timestamp could still pass.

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
    H_TS: re.compile(r"[0-9]{1,12}"),
    H_NONCE: re.compile(r"[A-Za-z0-9_-]{16,128}"),
    H_SIG: re.compile(r"[0-9a-f]{64}"),
}
PATH = re.compile(r"/[\x21-\x7e]{0,2047}")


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
    if key_id not in keys:
        raise Rejected("unknown_key")
    if abs(now - ts) > skew:
        raise Rejected("timestamp_out_of_window")
    expected = hmac.new(keys[key_id], canonical(method, path, key_id, ts, nonce, body), hashlib.sha256).hexdigest()
    if not hmac.compare_digest(expected, headers[H_SIG]):
        raise Rejected("bad_signature")
    slot = f"{key_id}:{nonce}"
    if seen.get(slot, 0) > now:
        raise Rejected("nonce_reused")
    seen[slot] = ts + skew + 1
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
| Replay | Single-use nonce per key, kept until the timestamp leaves the window | `testReplayInsideTheWindowIsRefused`, `testReplayedRequestIsRefusedAndDoesNotRunTwice`, `testNonceOutlivesTheWindowSoAReplayCanNeverBeFresh`, vector "replay of the same request" |
| Reordering | Not prevented: each request stands alone inside the window. A caller that needs order puts a sequence in `args` and the command checks it | (documented limit) |
| Body tamper | SHA-256 of the exact body bytes is signed | `testAnyChangeAfterSigningBreaksTheSignature` (body), vector "body changed by one byte" |
| Method / path / key swap | Method, path and key id are signed | `testAnyChangeAfterSigningBreaksTheSignature` (method, path, key id), vector "path changed" |
| Header injection | Each header, and the path, must match its whole pattern (`/D`: no trailing newline) before use; nothing from the request is echoed | `testHeadersOutsideTheirPatternAreRefusedBeforeAnyKeyWork`, `testPathWithControlOrSpaceCharactersIsRefused`, vector "newline in a header" |
| Timing | `hash_equals` on the signature; one public answer for every authentication failure | `testSignatureIsComparedInConstantTime`, `testRejectionHidesWhichAuthenticationCheckFailed` |
| Nonce store exhaustion / DoS | Size limit before hashing; only a validly signed request writes a nonce; entries expire; the array store is bounded and refuses when full; a store that fails refuses (503) | `testOversizedBodyIsRefusedBeforeVerification`, `testAnyChangeAfterSigningBreaksTheSignature` (store stays empty), `testArrayStoreIsBoundedAndFailsClosedWhenFull`, `testStoreThatCannotAnswerFailsClosed`, `testFileStoreThatCannotWriteFailsClosed` |
| Clock skew | Window default 60 s, configurable 1-300 s; both directions | `testExpiredAndFutureTimestampsAreRefused`, vectors "timestamp too old / too far ahead / edge of the window" |
| Key leak / rotation | Per-key secrets of at least 32 bytes, two active keys for rotation, removal ends a key; secrets never printed, dumped, serialized or put in a message | `testTwoActiveKeysRotate`, `testWrongSecretAndUnknownKeyAreRefused`, `testSecretNeverLeavesTheKey`, `testVerifierConfigurationIsChecked` |
| Downgrade to unsigned | No unsigned mode: a verifier needs a key; a request without the headers is refused; the dist's `RAZY_BRIDGE_SECRET` check still runs | `testVerifierConfigurationIsChecked` (no key), `testRequestsThatAreNotWellFormedBridgeCalls` (no signature), `testDistSecretGateStillHoldsAndTheEndpointPassesIt`, `testBridgeCheckedSaysWhyThereIsNoValue` |
| Confused deputy | The caller name is the key's `source`, never the body; a per-key allow-list is checked before the module; `__onBridgeCall()` still decides; unknown module and unknown command look the same | `testCommandOutsideTheKeyAllowListIsForbiddenBeforeTheModule`, `testSignedCallRunsThroughTheModuleGateWithTheKeySource`, `testSignedBodiesThatAreNotCallsAreRefused` (`source` in body), `testModuleGateDenialIsForbidden`, `testUnknownCommandAndUnknownModuleLookTheSame` |
| Error leak | Handler output and the error page are dropped; failure is `command_failed` | `testFailingHandlerAnswersJsonWithoutItsMessageOrTrace` |

Not covered here: the **response** is not signed (use TLS, or a private network, between the hosts); one key shared
by two endpoints with the same path lets a captured request run once on each (use one key per endpoint).
