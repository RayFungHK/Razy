# RZ-SSE-HTTPS: the SSE stream proxy needs HTTPS or the opt-in

## Security, behaviour change: a plain-HTTP upstream stops working
**If `StreamProxy::relay()` or `SSE::proxy()` points at an `http://` upstream, or at one written without a scheme, an
internal or `localhost` server included, those calls now fail unless you opt in.** Until now the request left in
cleartext with the headers the application passed, usually an API key, and with its body.

What to do, for each upstream:

- **It has HTTPS:** write the scheme, `https://host/…`. Check values that come from configuration or an environment
  variable, such as `ai.internal:8080`.
- **It has no HTTPS and is a trusted local server:** write `http://` and opt in on that instance:

  ```php
  (new StreamProxy($sse))->allowInsecureTransport()->relay('http://127.0.0.1:8080/stream', $headers);
  ```

- **You call the deprecated `SSE::proxy()`:** it has no per-call opt-in. Move to `StreamProxy` as above.
- `RAZY_ALLOW_INSECURE_TRANSPORT=1` also allows it, but for the whole process, `HttpClient` requests and package
  downloads included. Prefer the per-instance opt-in. `PackageManager::$allowInsecureTransport` does not apply.

Search your code for `->relay(` and `->proxy(` before you upgrade.

## What the caller sees
`relay()` returns `RESULT_FAILED` (`SSE::proxy()` returns nothing) and the client gets `event: error` /
`data: upstream unavailable`. When the start URL is refused, no connection is opened. The warning log reads:

`SSE stream proxy: upstream <host> failed: insecure transport refused (HTTPS required) — allowInsecureTransport(true) / RAZY_ALLOW_INSECURE_TRANSPORT=1 only for a trusted local server`

It names the host only, or `(unknown host)` when the URL has none that is safe to print, as with a URL without a scheme.
A malformed value such as `//host/…` fails with cURL's malformed-URL error instead; nothing is sent either way.

When a redirect to plain HTTP is refused, the HTTPS upstream has already received the request; nothing is sent to the
redirect target. That warning reads `upstream <host> failed: insecure redirect refused (HTTPS required)`.

## Added
- `Razy\SSE\StreamProxy::allowInsecureTransport(bool $allow = true): static`: permits plain HTTP for that instance, as
  the start URL and as a redirect target.

## Changed
- Without the opt-in, redirects must stay on HTTPS at every hop (before: from the first HTTPS hop on). With the opt-in,
  from either source, `http` and `https` are both allowed, as with the environment variable before.

## Not covered
- The `PackageRunner` dependency healthcheck still accepts a plain start URL without the opt-in. It sends no
  body and no headers of the application, but a `user:password@` in its URL goes out as Basic authentication.
- A proxy is reached as it is configured: with a plain-HTTP proxy, the target host and any proxy credentials are sent
  to it in cleartext before the TLS connection is set up.
