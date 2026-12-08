# RZ-HTTPS-REDIRECT: an HTTPS request is not redirected to plain HTTP

## Security: a redirect to plain HTTP now needs the opt-in
**A request that starts on `https://` and is redirected to `http://` now fails.** Until now it was followed without
any opt-in, so an archive, a package or a response could arrive in cleartext, and a redirected request could leave in
cleartext. Fix the server or the URL. For a trusted local mirror only, opt in as for a plain-HTTP URL.

| Path | Without the opt-in | Opt-in | What the caller sees |
|---|---|---|---|
| `HttpClient` (and what uses it: `OAuth2`, `Office365SSO`, `Security\OAuth\*` and the `oauth` module, `RepoInstaller`, `RepositoryManager`, `PackageManager\HttpTransport`, `install` / `search` / `pkg` / `sync` / `publish`) | every redirect must go to HTTPS, at every hop | `allowInsecureTransport(true)` or `RAZY_ALLOW_INSECURE_TRANSPORT` | `HttpTransportException`: `Insecure redirect refused (HTTPS required) for <METHOD> <host> — …` (errno `CURLE_UNSUPPORTED_PROTOCOL`), not retried |
| `SSE\StreamProxy` (`SSE::proxy()`) | every redirect must go to HTTPS, at every hop (since [RZ-SSE-HTTPS](RZ-SSE-HTTPS.md), as must the start URL) | `StreamProxy::allowInsecureTransport(true)` or `RAZY_ALLOW_INSECURE_TRANSPORT` | `RESULT_FAILED`; the warning reads `upstream <host> failed: insecure redirect refused (HTTPS required)` |
| `PackageRunner` dependency healthcheck | no redirect is followed | `RAZY_ALLOW_INSECURE_TRANSPORT` | unchanged: a 3xx never counted as healthy |
| `install` disclaimer / terms fetch on a PHP without curl | no redirect is followed | `RAZY_ALLOW_INSECURE_TRANSPORT` or `PackageManager::$allowInsecureTransport` | the file reads as missing |

- The message names the host of the URL the request started with, not the redirect target.
- PHP's stream wrapper cannot limit a redirect's protocol, so the last two follow no redirect at all, to HTTPS included.
- The healthcheck accepts a plain `http://` start URL without an opt-in, as before. `StreamProxy` needs the opt-in for
  one since [RZ-SSE-HTTPS](RZ-SSE-HTTPS.md).
- For `HttpClient`, `withCurlOption()` and `beforeSending()` cannot widen the redirect protocols without the opt-in
  (nor those of the start URL, since [RZ-HTTPS-START](RZ-HTTPS-START.md)).
  A caller's cURL callback that calls `curl_setopt()` during the transfer still can.
- With the opt-in on, and with `withoutRedirects()`, nothing changes.

## `PackageManager::$allowInsecureTransport`
`HttpClient` does not read this flag, neither for the URL a request starts with (as before) nor now for a redirect.
**If you set only the flag and a download is redirected from HTTPS to HTTP, it now fails:** set the variable.

## Where the reason is not shown
These already hid the reason of every transport failure, and do so for a refused redirect: `PackageManager\HttpTransport`
(`null` or `false`), `RepoInstaller`'s GitHub API lookups and existence checks (a custom URL reads as not accessible), the
`install` command's disclaimer / terms fetch (treated as no file), the `Office365SSO` profile photo (`null`) and the
GitHub provider's e-mail lookup.

## Not covered
- A custom `ClientInterface` or `PackageTransportInterface` decides its own redirects.
- `PackageManager\SmbTransport` reads through PHP stream wrappers with their defaults. It reaches HTTP only when it is
  constructed with something other than a UNC or `smb://` share path.
- `WebSocket\Client`, the mailer and the FTP / SFTP clients follow no redirects.
