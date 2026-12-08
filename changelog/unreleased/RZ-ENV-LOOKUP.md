# RZ-ENV-LOOKUP: library code reads the environment without a global `env()`

## Security: `RAZY_ALLOW_INSECURE_TRANSPORT` now takes effect, and only as `1` or `true`
**If you set this variable to `1` or `true` and saw no effect, you will now get plain HTTP.** Check every
environment, `.env` file and deployment manifest before you upgrade, and remove it unless a trusted local mirror
needs it.

`HttpClient` and `PackageVerifier` asked for a global `env()` that does not exist, so they ignored the variable and
refused plain HTTP. They now read it. It is process-wide: it covers every `HttpClient` request (OAuth token calls
included, with their secrets), repository lookups, archive and dist downloads and the `install` / `search` /
`pkg` / `sync` downloads.

Every reader now uses one strict rule, `ArchiveSafety::insecureTransportOptIn()`:

| Value | Plain HTTP |
|---|---|
| `1`, `true` (any letter case) | allowed |
| anything else: unset, empty, `0`, `false`, `no`, `off`, `yes`, `on`, `(true)`, a value with spaces around it, any other text | refused |

**Stricter than before for `PackageManager`'s dist-URL check**, which already read the variable and allowed any
value PHP treats as true (`no`, `off`, `yes`, `(true)`, other text). If you relied on such a value there, set `1`.

Limit: the static flag `PackageManager::$allowInsecureTransport` is unchanged. The package and repository checks
honour it, but `HttpClient` does not read it: a download that goes through `HttpClient` still needs the variable (or
`allowInsecureTransport()` on that client), even when the flag let the URL check pass.

The variable is read from a loaded `.env` file, `$_ENV`, `$_SERVER` and the process environment, in that order.

## Fixed
- `RepoInstaller` threw `Error: Call to undefined function env()` on every archive download, unless
  `PackageManager::$allowInsecureTransport` was already `true`.

## Changed
- `RAZY_REGISTRY_PUBKEY` and `RAZY_REGISTRY_SIGNKEY` are now read from `$_ENV` and `$_SERVER` too (before: the
  process environment only). A value there wins over the process environment.
- `RAZY_BRIDGE_SECRET` is read as written, as before, with one difference: the secret `0` now enables
  enforcement (it was read as unset).
- The `oauth` module reads its state secret and the variables named by `client_id_env` / `client_secret_env` from
  `$_ENV` and `$_SERVER` too (before: the process environment only); a value there wins over the process environment. Values are not
  cast, and surrounding whitespace is trimmed as before.
- A global `env()` declared by an application or another library is no longer consulted for any of these
  variables. If yours supplied one of them from somewhere else (a bridge secret, say), set it in the environment.
