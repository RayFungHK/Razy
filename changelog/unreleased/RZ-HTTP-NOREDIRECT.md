# RZ-HTTP-NOREDIRECT: HttpClient no-redirect mode and response size limit

## Added
- `HttpClient::withoutRedirects()` / `withRedirects()` / `getFollowRedirects()`. Without redirects a 3xx comes
  back as the response (status, headers including `Location`, body) and nothing is sent to its target.
- `HttpClient::maxResponseBytes(?int $bytes)` / `getMaxResponseBytes()`. A body larger than the limit aborts
  the transfer; a body of exactly the limit passes. Below 1: `InvalidArgumentException`; `null`: no limit.
- `Razy\Http\HttpResponseTooLargeException` (extends `HttpTransportException`), `getLimit(): int`.
- `Razy\Http\ControlsTransfer` (the trait that holds the above) and `Razy\Http\BoundedBodyWriter` (internal).

## Use
```php
$response = HttpClient::create()
    ->withoutRedirects()
    ->maxResponseBytes(65536)
    ->asForm()
    ->post($tokenUrl, $params);

if (!$response->successful()) {
    // a 3xx lands here; $response->throw() would let it through
}
```

## Rules
- Both modes are applied after `withCurlOption()` and `beforeSending()`, so an option set there does not undo
  them. A caller's own cURL callback (header, progress) that calls `curl_setopt()` during the transfer still can.
- The exception message names the method, the host and the limit, not the path, query or userinfo.
- The limit counts the body bytes delivered to the client, after content decoding. It does not count response
  headers (unless `CURLOPT_HEADER` puts them in the body), or bodies cURL discards: a followed redirect (pair it
  with `withoutRedirects()`) or an answered authentication challenge.
- With a `sink`, one attempt writes at most the limit to it; a partial file is left for the caller to discard. With `retry()` and a stream resource as the sink, each attempt writes after the one before, so the stream can end up holding more than the limit.
- While a limit is set, a caller's `CURLOPT_FILE` / `CURLOPT_WRITEFUNCTION` is replaced.
- An oversize response is not retried, and `afterResponse()` does not run for it.

## Compatibility
- Additive. By default redirects are still followed (at most 3; to plain `http` only with the opt-in since
  [RZ-HTTPS-REDIRECT](RZ-HTTPS-REDIRECT.md)) and the body has no limit.
- The framework's own callers, including the `oauth` module's token exchange, keep the default.
