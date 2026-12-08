# RZ-BRIDGE-HTTP-FOLLOWUP (R1b): typed refusals, Retry-After, closed error codes, response cap, signed ping

All additive: every request that was answered before is answered the same way, and every vector in
`tests/fixtures/bridge-http/vectors.json` still passes unchanged (one sign and one verify vector are added).

## Added
- `Razy\Bridge\BridgeRefusal`: a handler (or `__onBridgeCall()`) throws it to refuse with a typed, non-leaky outcome.
  Closed kinds and statuses: `not_found` 404, `invalid_input` 422, `forbidden` 403, `conflict` 409, `too_large` 413,
  `unavailable` 503. The HTTP bridge answers exactly `{"ok":false,"error":"refused","kind":"<kind>"}`. The message is
  fixed by the kind; the cause (`$previous`) and trace stay on the server; there is no free-text field. An unknown
  kind throws `LogicException` (an ordinary failure, 500 `command_failed`). A refusal uses up the nonce.
  `BridgeRejection` gains the reasons `refused_by_command` (with `->kind`) and `result_too_large`, and
  `publicPayload()`.
- `HttpEndpoint` options `maxResponseBytes` (default 1 MiB, 1 KiB-16 MiB) and `retryAfterSeconds` (default 2,
  1-3600), appended after `onReject`. An answer over the cap is refused whole as 500 `result_too_large` (the command
  ran; never truncated). Every 503 carries `Retry-After`; every answer carries `Content-Length`.
- The built-in signed ping: `{"module":"razy","command":"ping"}` (no args) answers
  `{"ok":true,"data":{"protocol":"RAZY-BRIDGE-HTTP-1","now":<unix seconds>}}`. Authenticated like any call (signature,
  window, nonce); every valid key may ping whatever its allow-list (it runs no module code). Any other `razy` body is
  still `bad_body`. `HttpVerifier::now()` reads the verifier's clock.
- `HttpEndpoint::ERROR_CODES` and the closed, additive-only error-code table in `docs/bridge-http.md`, now including
  `unencodable_result` (500) and `result_too_large` (500); `BridgeHttpErrorCodesTest` fails when the endpoint, the
  constant and the table disagree.

## Changed
- Nothing on the wire for an existing request. A `{"module":"razy","command":"ping"}` body with no args, which was
  400 `bad_body`, is now the ping.

## Not covered
- The response is still not signed (a later change).
