# RZ-HTTPS-START: without the opt-in, no `HttpClient` request starts on plain HTTP

## Security, behaviour change: a scheme-less `baseUrl` stops working
**If your application calls `baseUrl('api.example.com')`, those requests now fail. Write the scheme:
`baseUrl('https://api.example.com')`.** cURL read the value as plain HTTP, so the request, its headers and its body
left in cleartext without any opt-in. Check values that come from configuration or an environment variable, such as
`api.internal:8080`.

For a server that has no HTTPS, a trusted local one only, write `http://` and opt in with
`allowInsecureTransport(true)` on that client, or `RAZY_ALLOW_INSECURE_TRANSPORT=1`.
`PackageManager::$allowInsecureTransport` does not apply to `HttpClient`.

Two other requests that were sent in cleartext without the opt-in now fail too:

| Request | What the caller sees (`HttpTransportException`) | cURL errno |
|---|---|---|
| a URL without a scheme, from `baseUrl()` | `HTTP transport failure for <METHOD> the request: Unsupported protocol` | `CURLE_UNSUPPORTED_PROTOCOL` |
| `http:///host/…` (three slashes), as the URL or in `baseUrl()` | `Insecure transport rejected (HTTPS required) for the request — …` | 0 |
| a `beforeSending()` callback that sets `CURLOPT_URL` to a plain-HTTP or scheme-less URL | `HTTP transport failure for <METHOD> <host>: Unsupported protocol`, naming the host of the URL before the callback | `CURLE_UNSUPPORTED_PROTOCOL` |

- Without the opt-in the client limits cURL to HTTPS after `withCurlOption()` and `beforeSending()`, so neither can
  widen it. A subclass that overrides `assertSecureTransport()` to let a plain URL through is limited as well.
- With the opt-in on, nothing changes.

## `ArchiveSafety::isSecureUrl()`
A URL that `parse_url()` cannot parse is no longer taken for a local path: the scheme is read as written. So
`http:///host/…` needs the opt-in, and an unparseable URL with a scheme other than `https`, `http`, `ftp`, `sftp`,
`smb` or `file` is refused, `phar:///…` included (`phar://…` already was). This reaches the URL checks of
`RepoInstaller`, `RepositoryManager`, `PackageManager` and the `install` / `pkg` / `sync` commands.

A value without a scheme still passes, because those callers also take local paths (a Windows drive path such as
`C:\...` is read as scheme `c` and refused, as before). **If you call `isSecureUrl()` or
`PackageVerifier::assertSecureUrl()` before sending a request with your own client, limit that client to HTTPS:** a
pass does not mean the value will be sent over TLS.

## Not covered
- `SSE\StreamProxy` (`SSE::proxy()`) and the `PackageRunner` dependency healthcheck still accept a plain start URL
  without the opt-in. `StreamProxy` also sends a scheme-less URL as plain HTTP. **It sends the caller's headers with
  it: do not send credentials through `StreamProxy` to anything but an `https://` upstream.** A fix is to follow.
- A custom `ClientInterface` or `PackageTransportInterface` decides its own protocols, as does a subclass that
  overrides `executeRequest()`.
- A caller's cURL callback that calls `curl_setopt()` while the request runs can still widen the protocols.
- A proxy is reached as it is configured: with a plain-HTTP proxy, the target host and any proxy credentials are
  sent to it in cleartext before the TLS connection is set up.
- `ftp://`, `sftp://` and `smb://` URLs pass `isSecureUrl()` as before, as do UNC share paths. `WebSocket\Client`,
  the mailer and the FTP / SFTP clients have their own transport settings.
