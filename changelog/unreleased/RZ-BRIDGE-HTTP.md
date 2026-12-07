# RZ-BRIDGE-HTTP (v3-R1): an HTTP transport for bridge commands, with single-use nonces

## Added
- `Razy\Bridge\HttpEndpoint`, mounted with `$agent->serveBridgeHttp($endpoint)`: answers signed
  `POST /_razy/bridge` calls (path configurable) in the request-resolver stage and runs them through
  `Module::executeBridgeChecked()`, the same bridge registry and `__onBridgeCall()` gate as the CLI and MCP bridges.
  JSON in, JSON out; refusals are typed (`Razy\Bridge\BridgeRejection`) and answer one public code per class
  (all authentication failures are `401 unauthorized`).
- `Razy\Bridge\HttpVerifier` (one file): HMAC-SHA256 over the method, path, key id, timestamp, nonce and SHA-256 of
  the body bytes; strict header patterns; clock window (default 60 s, 1-300); `hash_equals`; the nonce is used up
  only after a valid signature. Several active keys at once (rotation).
- `Razy\Bridge\BridgeKey`: id, secret (32 bytes or more, never dumped or serialized), the `source` the module gate
  sees, and a per-key `module:command` / `module:*` allow-list.
- Nonce stores behind `Razy\Bridge\NonceStore\NonceStoreInterface`: `ArrayNonceStore` (one process, bounded),
  `FileNonceStore` (one host, `O_EXCL` files), `RedisNonceStore` (phpredis, `SET NX EX`). A store that cannot
  answer fails closed (503).
- `Razy\Bridge\HttpSigner` (PHP caller side), `Module::executeBridgeChecked()` /
  `CommandRegistry::executeBridgeChecked()` (`ok | denied | unknown | failed`, like `executeChecked()`),
  `BridgeSignature::verifyMeta()`, `RequestBody::rawUpTo()`.
- `docs/bridge-http.md`: the protocol, a standard-library Python signer and verifier, the threat list, and test
  vectors in `tests/fixtures/bridge-http/vectors.json`.

## Changed
- `Module::executeBridgeCommand()` now returns `executeBridgeChecked()['value']`; behaviour is unchanged (the
  `RAZY_BRIDGE_SECRET` envelope check moved into `BridgeSignature::verifyMeta()` and still runs before
  `__onBridgeCall()`; an exception from `__onError()` still propagates on this path).

## Not changed
- The CLI `bridge` command and the MCP bridge (local, operator trust). `BridgeSignature` envelopes still have no
  nonce store; network callers use the HTTP transport.
