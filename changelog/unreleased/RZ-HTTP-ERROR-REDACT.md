# RZ-HTTP-ERROR-REDACT: errors name a URL by its host only

## Security
Exception messages, warnings, error notifications and stack frames could carry a whole URL, with
`user:password@`, a secret in the path or query. These end up in logs.

## Changed (message text)
Exception classes and codes are unchanged. Do not match on the old text.

| Where | Before | Now |
|---|---|---|
| `HttpClient` transport failure | `HTTP transport failure for GET <url>: <curl_error()>` | `HTTP transport failure for GET <host>: <curl_strerror()>` |
| `HttpClient` plain HTTP refused | `Insecure transport rejected (HTTPS required): <url> — …` | `Insecure transport rejected (HTTPS required) for <host> — …` |
| `HttpClient` sink | `Cannot open download sink: <sink>` | `Cannot open download sink for GET <host>` |
| `SSE\StreamProxy` warning | `upstream <scheme://host:port/path> failed: cURL error N: <curl_error()>` | `upstream <host> failed: cURL error N: <curl_strerror()>` |
| `PackageVerifier::assertSecureUrl()` | `… rejected (HTTPS required): <url> — …` | `… rejected (HTTPS required) for <host> — …` |
| `WebSocket\Client` URL without a host | `Invalid WebSocket URL: <url>` | `Invalid WebSocket URL for the request` |
| `OAuth2::setAuthorizeUrl()` / `setTokenUrl()` warning | `… should use HTTPS: <url>` | `… should use HTTPS (host: <host>)` |
| `RepositoryManager` / `RepoInstaller` error and warning notifications | the URL as the second value | the host |
| CLI publisher trust lines (`search`, `install`, `pkg`, `sync`) | the repository URL | the host |

- The wrappers that re-raise a transport failure (`OAuth2`, `Office365SSO`, `Security\OAuth\OAuth2`,
  the providers) carry the new text and the same previous exception.
- libcurl's detailed error text (`curl_error()`) is no longer used, because it can quote the URL. The generic
  text for the error number takes its place, so a certificate or resolver detail is no longer in the message.
- URL parameters on these paths (with the `$query` and `$options` arrays that become part of a URL, and the
  sink) are `#[SensitiveParameter]`: a stack trace shows `Object(SensitiveParameterValue)` for them. Without
  that, `zend.exception_ignore_args=Off` put the URL in the trace that `ErrorReporter` writes.
- A URL without a printable host reads `the request` (`a repository`, `(unknown host)` or `none` in some places).
  Two repositories on one host now look alike in these lines.

## Limits
- A URL with a literal `@` after its authority reads `the request`: `parse_url()` would take a part of a
  credential with an unencoded `/`, `?` or `#` for the host. A path such as `/@scope/name` loses its host name too.
- Not errors, and unchanged: `RepositoryManager`'s `Fetching index` and `Index signature verified` notifications
  (its two UNVERIFIED warnings, also sent as `TYPE_INFO`, name the host), `RepoInstaller` `TYPE_INFO` /
  `TYPE_DOWNLOAD_START`, `PackageManager` `TYPE_DOWNLOAD`, and the CLI progress lines that print a repository
  or download URL.
- Unchanged: OAuth errors that quote the server's response body or `error_description`.
- A custom `ClientInterface` is responsible for its own messages.
