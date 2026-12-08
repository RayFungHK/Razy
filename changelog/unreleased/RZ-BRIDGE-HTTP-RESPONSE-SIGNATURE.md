# RZ-BRIDGE-HTTP-RESPONSE-SIGNATURE (R1c): signed answers for the HTTP bridge

Additive: no status, body or existing header of any answer changes, and every vector in
`tests/fixtures/bridge-http/vectors.json` still passes unchanged (`response` and `response_verify` lists are added).
A client that ignores the new header works as before.

## Added
- `X-Razy-Bridge-Response-Signature` on every answer to a request the verifier accepted (signature valid, nonce used
  by this request, timestamp still in the window): lowercase hex HMAC-SHA256, under the key that signed the request,
  of `RAZY-BRIDGE-HTTP-1-RESPONSE \n key id \n request nonce \n request signature \n status \n hex(sha256(body))`.
  Signed: 200 (results and the ping), 400 `bad_body`, 403 `forbidden`, 404 `unknown_command`, every `refused` kind,
  500 `command_failed` / `unencodable_result` / `result_too_large`. Not signed: 405, 400 `malformed_request`, 415,
  413, every 401, and the nonce store's 503 `unavailable` (no key proved, or the request was not accepted), so one
  nonce gets at most one signed answer. The answer is signed last, in `HttpEndpoint::handle()`, after the answer door
  and the response cap.
- `Razy\Bridge\ResponseSignature`: `VERSION`, `HEADER`, `canonical()`, `verify()` for PHP clients (constant time;
  false for a missing or malformed signature) and `sign()` (internal, used by the endpoint).
- `docs/bridge-http.md` "Response signature": the text, which answers are signed and why, what a client does with an
  unsigned answer (untrusted, outcome unknown), what a signature gives and does not give, and the Python reference
  `sign_response` / `verify_response`.

## Not covered
- Confidentiality (use TLS), the answer's headers (`Retry-After`, `Content-Type`, `X-Error-Id`, ...), delivery (an
  answer can still be dropped), and non-repudiation (the key is shared with the caller).
