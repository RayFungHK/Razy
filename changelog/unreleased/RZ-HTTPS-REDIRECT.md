# RZ-HTTPS-REDIRECT: an HTTPS request is not redirected to plain HTTP

## Security: a redirect to plain HTTP now needs the opt-in
**A request that starts on `https://` and is redirected to `http://` now fails.** Until now it was followed without
any opt-in, so an archive, a package or a response could arrive in cleartext, and a redirected request could leave in
cleartext. Fix the server or the URL. For a trusted local mirror only, opt in as for a plain-HTTP URL.

| Path | Without the opt-in | Opt-in | What the caller sees |
|---|---|---|---|
| `HttpClient` (and what uses it: `OAuth2`, `Office365SSO`, `Security\OAuth\*` and the `oauth` module, `RepoInstaller`, `RepositoryManager`, `PackageManager\HttpTransport`, `install` / `search` / `pkg` / `sync` / `publish`) | every redirect must go to HTTPS, at every hop | `allowInsecureTransport(true)` or `RAZY_ALLOW_INSECURE_TRANSPORT` | `HttpTransportException`: `Insecure redirect refused (HTTPS required) for <METHOD> <host> — …` (errno `CURLE_UNSUPPORTED_PROTOCOL`), not retried |
| `SSE\StreamProxy` (`SSE::proxy()`) | an `https` upstream may only redirect to HTTPS | `RAZY_ALLOW_INSECURE_TRANSPORT` | `RESULT_FAILED`; the warning reads `upstream <host> failed: insecure redirect refused (HTTPS required)` |
| `PackageRunner` dependency healthcheck | an `https` URL follows no redirect | `RAZY_ALLOW_INSECURE_TRANSPORT` | unchanged: a 3xx never counted as healthy |
| `install` disclaimer / terms fetch on a PHP without curl | an `https` URL follows no redirect | `RAZY_ALLOW_INSECURE_TRANSPORT` or `PackageManager::$allowInsecureTransport` | the file reads as missing |

- The message names the host of the URL the request started with, not the redirect target.
- PHP's stream wrapper cannot limit a redirect's protocol, so the last two follow no redirect at all, to HTTPS included.
- `StreamProxy`, the healthcheck and the curl-less fetch accept a plain `http://` start URL without an opt-in, as
  before; such a request has no HTTPS to leave, and its redirects are unchanged.
- For `HttpClient`, `withCurlOption()` and `beforeSending()` cannot widen the redirect protocols without the opt-in.
  A caller's cURL callback that calls `curl_setopt()` during the transfer still can.
- With the opt-in on, and with `withoutRedirects()`, nothing changes.

## `PackageManager::$allowInsecureTransport`
`HttpClient` does not read this flag, neither for the URL a request starts with (as before) nor now for a redirect.
**If you set only the flag and a download is redirected from HTTPS to HTTP, it now fails:** set the variable.

## Where the reason is not shown
These already reduced every transport failure to a plain failure, and do so for a refused redirect:
`PackageManager\HttpTransport` (`false`), `RepoInstaller`'s existence checks (a custom URL reads as not accessible)
and the `install` command's disclaimer / terms fetch (treated as no file).

## Not covered
- A custom `ClientInterface` or `PackageTransportInterface` decides its own redirects.
- `PackageManager\SmbTransport` reads through PHP stream wrappers with their defaults. It reaches HTTP only when it is
  constructed with something other than a UNC or `smb://` share path.
- `WebSocket\Client`, the mailer and the FTP / SFTP clients follow no redirects.
